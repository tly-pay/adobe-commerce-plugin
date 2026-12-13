<?php

declare(strict_types=1);

namespace TlyPay\Payment\Model;

use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Saves, validates and periodically rechecks one Website's TLY Pay connection.
 *
 * A check reads `GET /v1/store` (status, currency, `payments_ready`, `payment_assets`), verifies
 * the saved Webhook Secrets and synchronizes rotated Secrets through the platform connection
 * route. Only a definitive rejection (credentials, Store, currency, Endpoint binding, callback
 * URL) withdraws the payment method; a transient failure (429, 5xx, timeout, network) keeps the
 * stored readiness, records the code for the Admin page and schedules the next check after
 * `Retry-After` or the packaged recovery delay. A Store without a verified wallet stays connected
 * but hidden at checkout ("Wallet setup needed") and recovers on the next check.
 *
 * A pricing change of the Store (another currency, or crypto pricing) withdraws new Payments but
 * still verifies and synchronizes the Webhook Secrets, so earlier Payments keep their signed
 * updates. A disabled Endpoint of the saved connection is restored with a new signing Secret
 * without another authorization. Every check saves only over the snapshot it started from, so a
 * reconnect or Disconnect that finished meanwhile is never overwritten.
 */
class ConnectionService
{
    private const PRICING_ERRORS = ['currency_mismatch', 'fiat_required'];
    public const CHECK_INTERVAL_SECS = 3600;
    private const MIN_EARLY_CHECK_SECS = 30;
    private const MAX_EARLY_CHECK_SECS = 3600;

    public function __construct(
        private readonly ConnectionRepository $repository,
        private readonly ApiClientFactory $clients,
        private readonly WebsiteWebhookBindingService $bindings,
        private readonly StoreManagerInterface $stores
    ) {
    }

    /**
     * Validates exchanged credentials with the callback binding chosen when the connection started,
     * then saves them; the previous connection stays untouched on any failure.
     *
     * @param array<string, string> $credentials Exchange response.
     * @param array{store_view_id: int, selector: string, webhook_url: string} $binding
     * @param callable(): bool $authorized Whether the authorization may still be saved after validation.
     * @throws ConnectionError
     */
    public function save(int $websiteId, array $credentials, array $binding, int $now, callable $authorized): void
    {
        $candidate = array_replace($this->repository->get($websiteId, true), [
            'api_key' => (string) ($credentials['api_key'] ?? ''),
            'endpoint_ref' => (string) ($credentials['webhook_endpoint_id'] ?? ''),
            'webhook_secret' => (string) ($credentials['webhook_secret'] ?? ''),
            'pending_webhook_secret' => (string) ($credentials['pending_webhook_secret'] ?? ''),
            'store_view_id' => $binding['store_view_id'],
            'selector' => $binding['selector'],
            'webhook_url' => $binding['webhook_url'],
            'repair_key' => '',
        ]);
        self::validateShapes($candidate);
        $candidate = $this->validate($websiteId, $candidate, $now);
        if (!$authorized()) {
            throw new ConnectionError('connection_expired');
        }
        $this->repository->save($websiteId, $candidate);
    }

    /** Rechecks a saved connection without discarding it; see the class description. */
    public function refresh(int $websiteId, int $now): void
    {
        $current = $this->repository->get($websiteId, true);
        if ($current['api_key'] === '') {
            return;
        }
        try {
            self::validateShapes($current);
            $candidate = $this->validate($websiteId, $current, $now);
        } catch (ConnectionError $err) {
            if ($err->publicCode === 'webhook_endpoint_inactive' && !$err->retryable && !$err->rejected()) {
                $this->repair($websiteId, $current, $now);
                return;
            }
            if (!in_array($err->publicCode, self::PRICING_ERRORS, true)) {
                $this->recordFailedCheck($websiteId, $current, $err, $now);
                return;
            }
            // Earlier Payments still need signed updates after a pricing switch.
            $candidate = array_replace($current, ['ready' => false, 'last_err' => $err->publicCode,
                'next_check_at' => $now + self::CHECK_INTERVAL_SECS]);
        }
        if (!$this->repository->replace($websiteId, $current, $candidate)) {
            return;
        }
        try {
            $this->synchronizeFrom($websiteId, $candidate);
        } catch (ConnectionError $err) {
            $this->recordFailedCheck($websiteId, $candidate, $err, $now);
        }
    }

    /**
     * Restores the disabled Endpoint of the saved connection: the same URL and Endpoint ID only, so
     * no other consent is needed. The Idempotency-Key is saved first; a lost reply replays it.
     *
     * @param array<string, mixed> $current
     */
    private function repair(int $websiteId, array $current, int $now): void
    {
        $disabled = array_replace($current, ['ready' => false, 'last_err' => 'webhook_endpoint_inactive',
            'next_check_at' => $now + self::CHECK_INTERVAL_SECS,
            'repair_key' => $current['repair_key'] !== '' ? $current['repair_key'] : bin2hex(random_bytes(32))]);
        if (!$this->repository->replace($websiteId, $current, $disabled)) {
            return;
        }
        try {
            $result = $this->clients->create($current['api_key'])
                ->repairEndpoint($current['webhook_url'], $disabled['repair_key']);
        } catch (ApiError $err) {
            $this->recordFailedCheck($websiteId, $disabled, ConnectionError::fromApi($err), $now);
            return;
        }
        if ($result['resource_id'] !== $disabled['endpoint_ref']) {
            $next = array_replace($disabled, ['last_err' => 'webhook_endpoint_mismatch', 'repair_key' => '']);
        } elseif (!isset($result['secret'])) {
            // The recovery window of the first request passed; the next check asks with a new key.
            $next = array_replace($disabled, ['repair_key' => bin2hex(random_bytes(32)), 'next_check_at' => $now]);
        } else {
            // The next check verifies the new Secret before checkout offers TLY Pay again.
            $next = array_replace($disabled, ['webhook_secret' => $result['secret'],
                'pending_webhook_secret' => '', 'repair_key' => '', 'next_check_at' => $now]);
        }
        $this->repository->replace($websiteId, $disabled, $next);
    }

    /** Whether the scheduled check of a saved connection is due. */
    public function due(int $websiteId, int $now): bool
    {
        $connection = $this->repository->get($websiteId);
        return $connection['api_key'] !== '' && $connection['next_check_at'] <= $now;
    }

    /**
     * Saves the Endpoint's authoritative Secrets before acknowledging them to TLY Pay.
     *
     * @throws ConnectionError
     */
    public function synchronize(int $websiteId): void
    {
        $current = $this->repository->get($websiteId, true);
        if (!$this->synchronizeFrom($websiteId, $current)) {
            throw new ConnectionError('persistence_failed', true);
        }
    }

    /**
     * Synchronizes from one snapshot; false when another save replaced it first. `current` ends as
     * the snapshot the acknowledgement ran on.
     *
     * @param array<string, mixed> $current
     * @throws ConnectionError
     */
    private function synchronizeFrom(int $websiteId, array &$current): bool
    {
        $proof = $current['pending_webhook_secret'] !== '' ? $current['pending_webhook_secret']
            : $current['webhook_secret'];
        try {
            $api = $this->clients->create($current['api_key']);
            $result = $api->synchronizeConnection($current['endpoint_ref'], $current['webhook_url'],
                $proof, false);
            $candidate = array_replace($current, $result);
            self::validateShapes($candidate);
            if (!$this->repository->replace($websiteId, $current, $candidate)) {
                return false;
            }
            $current = $candidate;
            $proof = $candidate['pending_webhook_secret'] !== '' ? $candidate['pending_webhook_secret']
                : $candidate['webhook_secret'];
            $api->synchronizeConnection($candidate['endpoint_ref'], $candidate['webhook_url'], $proof, true);
        } catch (ApiError $err) {
            throw ConnectionError::fromApi($err);
        }
        return true;
    }

    /**
     * Forgets the local connection after an explicit Admin decision. Payment and notification
     * tables, the `client_ref` and the checkout mode are kept; Payments of the old binding resume
     * only when the same Store is connected again.
     */
    public function disconnect(int $websiteId): void
    {
        $this->repository->delete($websiteId);
    }

    /** Whether the saved connection was validated and the installation is complete. */
    public function gatewayReady(int $websiteId): bool
    {
        $connection = $this->repository->get($websiteId);
        return $connection['ready'] === true
            && Release::current() !== null
            && $connection['store_status'] === 'active'
            && $connection['api_key'] !== ''
            && $connection['endpoint_ref'] !== ''
            && $connection['webhook_secret'] !== ''
            && preg_match('/\A[A-Z]{3}\z/D', $connection['currency']) === 1;
    }

    /**
     * Whether a ready connection may also create Payments: the Store has a verified wallet with an
     * enabled network and, when given, the checkout currency is the Store currency.
     */
    public function paymentsReady(int $websiteId, ?string $currency = null): bool
    {
        $connection = $this->repository->get($websiteId);
        return $this->gatewayReady($websiteId) && $connection['payments_ready'] === true
            && ($currency === null || $connection['currency'] === $currency);
    }

    /**
     * Whether the saved connection still reopens and replays the Payments it created: it is ready,
     * or the check withdrew it from new Payments only because the Store's pricing changed. A
     * Payment keeps the currency it was created in.
     */
    public function replayReady(int $websiteId): bool
    {
        $connection = $this->repository->get($websiteId);
        return $connection['payments_ready'] === true && $connection['store_status'] === 'active'
            && $connection['api_key'] !== '' && $connection['endpoint_ref'] !== ''
            && Release::current() !== null
            && ($connection['ready'] === true || in_array($connection['last_err'], self::PRICING_ERRORS, true));
    }

    /** The currency the Store View must share with the TLY Pay Store. */
    public function storeViewCurrency(int $storeViewId): string
    {
        $store = $this->stores->getStore($storeViewId);
        $currency = $store instanceof Store ? $store->getDefaultCurrencyCode() : null;
        if (!is_string($currency) || preg_match('/\A[A-Z]{3}\z/D', $currency) !== 1) {
            throw new ConnectionError('store_view_unavailable');
        }
        return $currency;
    }

    /**
     * Validates the Store and the saved Endpoint Secrets of a candidate connection.
     *
     * @param array<string, mixed> $candidate
     * @return array<string, mixed>
     * @throws ConnectionError
     */
    private function validate(int $websiteId, array $candidate, int $now): array
    {
        if ($candidate['api_key'] === '') {
            throw new ConnectionError('api_key_required');
        }
        if ($candidate['endpoint_ref'] === '' || $candidate['webhook_secret'] === '') {
            throw new ConnectionError('webhook_endpoint_id_required');
        }
        $this->bindings->expectedUrl($websiteId, $candidate['store_view_id'], $candidate['selector'],
            $candidate['webhook_url']);
        $currency = $this->storeViewCurrency($candidate['store_view_id']);
        $api = $this->clients->create($candidate['api_key']);
        try {
            $store = $api->getStore();
        } catch (ApiError $err) {
            throw self::fromApi($err);
        }
        $profile = self::store($store, $currency, $candidate['store_ref']);
        if ($candidate['repair_key'] !== '') {
            // A repair is unfinished: its new Secret may have been issued but not received.
            throw new ConnectionError('webhook_endpoint_inactive');
        }
        try {
            $this->verifySecret($api, $candidate['endpoint_ref'], $candidate['webhook_secret'], 'active');
        } catch (ConnectionError $err) {
            if ($err->publicCode !== 'webhook_secret_invalid' || $candidate['pending_webhook_secret'] === '') {
                throw $err;
            }
            // The merchant confirmed the rotation after this site saved the pending Secret.
            $this->verifySecret($api, $candidate['endpoint_ref'], $candidate['pending_webhook_secret'], 'active');
            $candidate['webhook_secret'] = $candidate['pending_webhook_secret'];
            $candidate['pending_webhook_secret'] = '';
        }
        if ($candidate['pending_webhook_secret'] !== '') {
            $this->verifySecret($api, $candidate['endpoint_ref'], $candidate['pending_webhook_secret'], 'pending');
        }
        return array_replace($candidate, $profile, [
            'ready' => true,
            'last_err' => '',
            'validated_at' => $now,
            'next_check_at' => $now + self::CHECK_INTERVAL_SECS,
        ]);
    }

    /**
     * Validates an exact Store response for the Store View currency.
     *
     * @param array<string, mixed> $store
     * @return array<string, mixed> The saved Store profile.
     * @throws ConnectionError
     */
    private static function store(array $store, string $currency, string $storeRef): array
    {
        $source = is_array($store['primary_source'] ?? null) ? $store['primary_source'] : [];
        $assets = ConnectionRepository::normalizeAssets($store['payment_assets'] ?? null);
        if (!is_string($store['store_id'] ?? null)
            || preg_match('/\As[0-9a-z]{16}t\z/D', $store['store_id']) !== 1
            || !is_string($store['display_name'] ?? null) || !is_string($store['status'] ?? null)
            || !is_bool($store['payments_ready'] ?? null) || $assets === null
            || !is_string($source['kind'] ?? null) || !is_string($source['ref'] ?? null)
            || !is_int($source['decimals'] ?? null) || $source['decimals'] < 0 || $source['decimals'] > 18) {
            throw new ConnectionError('invalid_store_context');
        }
        // Identity first: a pricing error must not hide that the API Key now opens another Store.
        if ($storeRef !== '' && $storeRef !== $store['store_id']) {
            throw new ConnectionError('store_identity_mismatch');
        }
        if ($store['status'] !== 'active') {
            throw new ConnectionError('store_inactive');
        }
        if ($source['kind'] !== 'fiat') {
            throw new ConnectionError('fiat_required');
        }
        if (strtoupper($source['ref']) !== $currency) {
            throw new ConnectionError('currency_mismatch');
        }
        return [
            'store_ref' => $store['store_id'],
            'display_name' => $store['display_name'],
            'currency' => $currency,
            'decimals' => $source['decimals'],
            'store_status' => $store['status'],
            'payments_ready' => $store['payments_ready'],
            'payment_assets' => $assets,
        ];
    }

    /** @throws ConnectionError On ownership, Secret, status or response mismatch. */
    private function verifySecret(PublicApiClient $api, string $endpointRef, string $secret,
        string $expectedKind): void
    {
        try {
            $result = $api->verifyEndpointBinding($endpointRef, $secret);
        } catch (ApiError $err) {
            throw $err->publicCode === 'not_found'
                ? ConnectionError::fromApi($err, 'webhook_endpoint_mismatch') : self::fromApi($err);
        }
        if ($result['secret_kind'] !== $expectedKind) {
            throw new ConnectionError('invalid_webhook_binding');
        }
        if ($result['status'] !== 'active') {
            throw new ConnectionError('webhook_endpoint_inactive');
        }
    }

    /** An error code alone cannot prove that the saved Endpoint is disabled; only its status can. */
    private static function fromApi(ApiError $err): ConnectionError
    {
        return ConnectionError::fromApi($err,
            $err->publicCode === 'webhook_endpoint_inactive' ? 'invalid_webhook_binding' : null);
    }

    /** @param array<string, mixed> $candidate @throws ConnectionError */
    private static function validateShapes(array $candidate): void
    {
        $key = $candidate['api_key'];
        if ($key !== '' && (strlen($key) !== 41 || !str_starts_with($key, 'tly_live_'))) {
            throw new ConnectionError('invalid_api_key');
        }
        if ($candidate['endpoint_ref'] !== ''
            && preg_match('/\Aw[0-9a-z]{16}e\z/D', $candidate['endpoint_ref']) !== 1) {
            throw new ConnectionError('invalid_webhook_endpoint_id');
        }
        foreach (['webhook_secret', 'pending_webhook_secret'] as $field) {
            if ($candidate[$field] !== ''
                && preg_match('/\Awhsec_[A-Za-z0-9_-]{26,250}\z/D', $candidate[$field]) !== 1) {
                throw new ConnectionError('invalid_webhook_secret');
            }
        }
        if ($candidate['pending_webhook_secret'] !== ''
            && hash_equals($candidate['webhook_secret'], $candidate['pending_webhook_secret'])) {
            throw new ConnectionError('duplicate_webhook_secret');
        }
        if ($candidate['store_view_id'] < 1 || preg_match('/\A[0-9a-f]{32}\z/D', $candidate['selector']) !== 1) {
            throw new ConnectionError('webhook_route_invalid');
        }
    }

    /**
     * A definitive rejection withdraws the payment method; a transient failure keeps it and moves
     * the next check earlier, honoring `Retry-After` within a sane range.
     *
     * @param array<string, mixed> $connection
     */
    private function recordFailedCheck(int $websiteId, array $expected, ConnectionError $err, int $now): void
    {
        $connection = $expected;
        // An outage does not erase a known pricing change or Store switch.
        if (!$err->retryable || !in_array($connection['last_err'],
            [...self::PRICING_ERRORS, 'store_identity_mismatch'], true)) {
            $connection['last_err'] = $err->publicCode;
        }
        if (!$err->retryable) {
            $connection['ready'] = false;
            $connection['next_check_at'] = $now + self::CHECK_INTERVAL_SECS;
        } else {
            $delay = $err->retryAfterSecs === null
                ? (Release::current()?->paymentRecoveryDelaySecs ?? self::MIN_EARLY_CHECK_SECS)
                : min(max($err->retryAfterSecs, self::MIN_EARLY_CHECK_SECS), self::MAX_EARLY_CHECK_SECS);
            $connection['next_check_at'] = $now + $delay;
        }
        $this->repository->replace($websiteId, $expected, $connection);
    }
}
