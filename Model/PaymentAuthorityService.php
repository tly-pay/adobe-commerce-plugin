<?php

declare(strict_types=1);

namespace TlyPay\Payment\Model;

/**
 * Reads the authoritative Payment of one Website association and checks it against the frozen
 * Quote request and, for a signed Event, its status version.
 *
 * The read uses the saved Website connection whatever its wallet readiness, so a Payment keeps
 * updating its order while checkout is hidden. While the Website is disconnected, connected to
 * another TLY Pay Store, or its API Key is rejected, the Payment waits for the Store that created
 * it (`store_unavailable`, an hour) instead of failing; `Retry-After` holds it the same way.
 */
class PaymentAuthorityService
{
    public function __construct(
        private readonly ConnectionRepository $connections,
        private readonly ApiClientFactory $clients,
        private readonly PaymentIntentRepository $intents
    ) {
    }

    /**
     * The API client of the connection that may act on the association's Payment.
     *
     * @param array<string, mixed> $association
     * @throws ConnectionError `store_unavailable` while that Store is not connected.
     */
    public function client(array $association): PublicApiClient
    {
        $connection = $this->connections->get($association['website_id']);
        if ($connection['api_key'] === '' || $connection['store_ref'] !== $association['tly_store_id']
            || $connection['last_err'] === 'store_identity_mismatch') {
            $this->intents->defer($association, time() + PaymentCreationService::STORE_UNAVAILABLE_SECS);
            throw ConnectionError::storeUnavailable();
        }
        return $this->clients->create($connection['api_key']);
    }

    /**
     * Holds the association after an API failure; a rejected API Key waits like a disconnect.
     *
     * @param array<string, mixed> $association
     */
    public function failed(array $association, ApiError $err): ConnectionError
    {
        if (in_array($err->httpStatus, [401, 403], true)) {
            $this->intents->defer($association, time() + PaymentCreationService::STORE_UNAVAILABLE_SECS);
            return ConnectionError::storeUnavailable();
        }
        if ($err->retryAfterSecs !== null) {
            $this->intents->defer($association, time() + $err->retryAfterSecs);
        }
        return ConnectionError::fromApi($err);
    }

    /**
     * @param array<string, mixed> $association A bound Payment intent.
     * @return array<string, mixed>
     * @throws ConnectionError `payment_authority_mismatch` is definitive; `store_unavailable`,
     *     `payment_authority_stale` and API failures may succeed later.
     */
    public function read(array $association, ?string $signedStatus, int $signedVersion): array
    {
        $paymentId = $association['payment_id'] ?? null;
        if (!is_string($paymentId) || $signedVersion < 0) {
            throw new ConnectionError('payment_association_missing');
        }
        $api = $this->client($association);
        try {
            $payment = $api->getPayment($paymentId);
        } catch (ApiError $err) {
            throw $this->failed($association, $err);
        }
        $source = $payment['source_amount'];
        if ($payment['order_ref'] !== $association['reserved_order_id']
            || $source['kind'] !== 'fiat'
            || $source['currency'] !== $association['source_currency']
            || $source['amount_raw'] !== $association['source_amount']
            || $source['decimals'] !== $association['source_decimals']) {
            throw new ConnectionError('payment_authority_mismatch');
        }
        if ($payment['status_version'] < $signedVersion) {
            throw new ConnectionError('payment_authority_stale', true);
        }
        // At the deadline TLY Pay shows an open Payment as expired without a new version.
        if ($payment['status_version'] === $signedVersion && $signedStatus !== null
            && $payment['status'] !== $signedStatus && !($signedStatus === 'open' && $payment['status'] === 'expired')) {
            throw new ConnectionError('payment_authority_mismatch');
        }
        return $payment;
    }
}
