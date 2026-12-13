<?php

declare(strict_types=1);

namespace TlyPay\Payment\Model;

use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

/**
 * Creates the Payment of a frozen Quote request and recovers a lost create response by replay.
 *
 * The intent is committed before every `POST /v1/payments`. A response binds the returned Payment
 * ID; a definitive rejection (a 4xx other than 401, 403, 408, 425, or 429, including a 409
 * idempotency conflict) fails the intent; any other outcome leaves it `creating`, because a replay
 * with the same Idempotency-Key and request returns the same Payment. A replay is sent only to the
 * TLY Pay Store that created the intent; a connection to another Store fails it with
 * `store_changed` instead.
 *
 * `Retry-After` holds every automatic request of the intent until then, and a Website without a
 * usable connection (none, or an API Key TLY Pay rejects) holds it for an hour. Checkout never
 * hands an order a Payment that closed without funds: when no order took the Quote's Payment and
 * it expired or was cancelled, or the Quote changed while it was open (it is cancelled first),
 * the Quote continues with a new attempt.
 */
final readonly class PaymentCreationService
{
    /** How long a Website without a usable connection holds the automatic requests of an intent. */
    public const STORE_UNAVAILABLE_SECS = 3600;

    public function __construct(
        private PaymentIntentRepository $intents,
        private ClientRefRepository $clientRefs,
        private WebsiteConnectionService $connections,
        private LoggerInterface $logger
    ) {
    }

    /** @return array<string, mixed> */
    public function createOrRecover(PaymentIntent $intent, PublicApiClient $api): array
    {
        $clientRef = $this->clientRefs->ensure($intent->websiteId);
        for ($round = 0; ; $round++) {
            try {
                $saved = $this->intents->reserve($intent, $clientRef);
            } catch (PaymentIntentChanged $changed) {
                if ($round > 0) {
                    throw $changed;
                }
                $this->retireChanged($changed->saved, $api);
                continue;
            }
            if ($this->intents->waiting($saved, time())) {
                throw new ConnectionError('rate_limited', true);
            }
            $paymentId = $saved['payment_id'] ?? $this->send($saved, $api);
            $payment = $this->read($saved, $api, $paymentId);
            $source = $payment['source_amount'];
            if ($payment['order_ref'] !== $intent->reservedOrderId
                || $source['kind'] !== 'fiat'
                || $source['currency'] !== $intent->store->sourceCurrency
                || $source['amount_raw'] !== $intent->amountRaw
                || $source['decimals'] !== $intent->store->sourceDecimals) {
                throw new RuntimeException('Payment differs from frozen Magento Quote');
            }
            if (!in_array($payment['status'], ['expired', 'cancelled'], true)) {
                return $payment;
            }
            if ($round > 0 || $saved['order_id'] !== null) {
                throw new RuntimeException('Payment is no longer open');
            }
            // No order took this Payment and it closed without funds: the Quote pays with a new one.
            $this->intents->recordStatus($saved['entity_id'], $payment['status'], $payment['status_version']);
        }
    }

    /**
     * Cancels the open Payment of a Quote that changed before an order took it and retires it. A
     * Payment that has received funds meanwhile stays, and the changed Quote is refused.
     *
     * @param array<string, mixed> $saved
     */
    private function retireChanged(array $saved, PublicApiClient $api): void
    {
        if ($this->intents->waiting($saved, time())) {
            throw new ConnectionError('rate_limited', true);
        }
        $payment = $this->read($saved, $api, $saved['payment_id']);
        if ($payment['status'] === 'open') {
            try {
                $payment = $api->cancelPayment($saved['payment_id']);
            } catch (ApiError $err) {
                $this->deferAfter($saved, $err);
                if ($err->httpStatus !== 409) {
                    throw $err;
                }
                // The Payment left `open` meanwhile.
                $payment = $this->read($saved, $api, $saved['payment_id']);
            }
        }
        if (!in_array($payment['status'], ['expired', 'cancelled'], true)) {
            throw new RuntimeException('Quote Payment intent conflicts with current checkout');
        }
        $this->intents->recordStatus($saved['entity_id'], $payment['status'], $payment['status_version']);
    }

    /**
     * @param array<string, mixed> $saved
     * @return array<string, mixed>
     */
    private function read(array $saved, PublicApiClient $api, string $paymentId): array
    {
        try {
            return $api->getPayment($paymentId);
        } catch (ApiError $err) {
            $this->deferAfter($saved, $err);
            throw $err;
        }
    }

    /** @param array<string, mixed> $saved */
    private function deferAfter(array $saved, ApiError $err): void
    {
        if ($err->retryAfterSecs !== null) {
            $this->intents->defer($saved, time() + $err->retryAfterSecs);
        } elseif (in_array($err->httpStatus, [401, 403], true)) {
            $this->intents->defer($saved, time() + self::STORE_UNAVAILABLE_SECS);
        }
    }

    /**
     * Replays one `creating` intent and returns its resulting state and bound Payment ID. An
     * intent that waits for `Retry-After` or its Store stays `creating` without a request.
     *
     * @param array<string, mixed> $saved
     * @param float|null $deadline Unix time by which the replay must have finished.
     * @return array{string, string|null}
     */
    public function recover(array $saved, ?float $deadline = null): array
    {
        if ($saved['recovery_state'] !== PaymentIntentRepository::CREATING) {
            return [$saved['recovery_state'], $saved['payment_id']];
        }
        if ($this->intents->waiting($saved, time())) {
            return [PaymentIntentRepository::CREATING, null];
        }
        $this->intents->touch($saved);
        try {
            // Not the intent's currency: a Store that changed its pricing currency still replays the
            // requests created before, which keep their own currency.
            $connection = $this->connections->forReplay($saved['store_view_id']);
            if ($connection->websiteId !== $saved['website_id']) {
                throw new RuntimeException('Magento Store View changed Website');
            }
        } catch (ConnectionError $e) {
            // No connection that replays Payments: wait for the merchant instead of retrying each run.
            $this->intents->defer($saved, time() + self::STORE_UNAVAILABLE_SECS);
            return $this->unfinished($saved, $e);
        } catch (Throwable $e) {
            // A rejected Store lookup says nothing about the creation request; recovery retries it.
            return $this->unfinished($saved, $e);
        }
        if ($connection->store->storeId !== $saved['tly_store_id']) {
            $this->intents->fail($saved, 'store_changed');
            $this->logger->warning('TLY Pay Payment intent of an earlier Store is not replayed', [
                'website_id' => $saved['website_id'], 'quote_id' => $saved['quote_id'],
                'attempt' => $saved['attempt'],
            ]);
            return [PaymentIntentRepository::FAILED, null];
        }
        try {
            return [PaymentIntentRepository::BOUND, $this->send($saved,
                $deadline === null ? $connection->api : $connection->api->until($deadline))];
        } catch (RejectedApiRequest) {
            // send() failed the intent: TLY Pay definitively rejected the creation request.
            return [PaymentIntentRepository::FAILED, null];
        } catch (Throwable $e) {
            return $this->unfinished($saved, $e);
        }
    }

    /**
     * @param array<string, mixed> $saved
     * @return array{string, null}
     */
    private function unfinished(array $saved, Throwable $e): array
    {
        $this->logger->warning('TLY Pay Payment creation replay did not complete', [
            'website_id' => $saved['website_id'], 'quote_id' => $saved['quote_id'],
            'attempt' => $saved['attempt'],
            'reason' => $e instanceof ApiError || $e instanceof ConnectionError ? $e->publicCode : 'unavailable',
        ]);
        return [PaymentIntentRepository::CREATING, null];
    }

    /** @param array<string, mixed> $saved */
    private function send(array $saved, PublicApiClient $api): string
    {
        $context = ['website_id' => $saved['website_id'], 'quote_id' => $saved['quote_id'],
            'attempt' => $saved['attempt']];
        try {
            $paymentId = $api->createPayment($saved['reserved_order_id'], $saved['source_currency'],
                $saved['source_amount'], $saved['checkout_origin'], $saved['return_url'],
                $saved['client_ref'], $saved['idempotency_key']);
        } catch (RejectedApiRequest $e) {
            // A 409 means the stored request no longer matches its key, which is a local defect.
            $this->intents->fail($saved, 'rejected_' . $e->status);
            $this->logger->error('TLY Pay rejected a Magento Payment creation request',
                $context + ['status' => $e->status]);
            throw $e;
        } catch (ApiError $e) {
            $this->deferAfter($saved, $e);
            throw $e;
        }
        try {
            $this->intents->bindPaymentId($saved, $paymentId);
        } catch (RuntimeException $e) {
            $this->logger->error('TLY Pay Payment ID conflicts with its Magento Quote intent',
                $context + ['payment_id' => $paymentId]);
            throw $e;
        }
        return $paymentId;
    }
}
