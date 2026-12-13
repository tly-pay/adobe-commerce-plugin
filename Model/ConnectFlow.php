<?php

declare(strict_types=1);

namespace TlyPay\Payment\Model;

use InvalidArgumentException;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Connects one Magento Website to the merchant's TLY Pay account.
 *
 * Start keeps a random state and PKCE verifier in the Admin session for the packaged connection
 * TTL and opens `<console>/connect/adobe-commerce` with the frontend callback
 * `<Store View link base>tlypay/connect/callback` and the Webhook URL of the Website's default
 * Store View. The callback redirects into the Admin, where the code is exchanged at
 * `POST /v1/plugins/adobe-commerce/exchange` with the installed API Key for lost-response
 * recovery. Exchanged credentials are kept with the pending state until the connection validates,
 * so Retry repeats only the validation; a rejected authorization or binding drops the state.
 *
 * An authorization belongs to the site (API Origin) it started on and expires at its fixed
 * deadline; `Retry-After` holds Retry until then. A popup starts with a public tab nonce as the
 * first 16 state characters, so only the tab that opened it accepts its result.
 */
class ConnectFlow
{
    public function __construct(
        private readonly PendingAuthorizationStore $pending,
        private readonly ConnectionRepository $repository,
        private readonly ConnectionService $service,
        private readonly ApiClientFactory $clients,
        private readonly StoreManagerInterface $stores,
        private readonly SiteMode $site
    ) {
    }

    /**
     * Returns the TLY Pay consent URL for a new authorization of the Website.
     *
     * @throws ConnectionError
     */
    public function start(int $websiteId, int $userId, bool $popup, int $now, string $attempt = ''): string
    {
        $release = $this->site->release() ?? throw new ConnectionError('connection_unavailable');
        if ($websiteId < 1 || $userId < 1) {
            throw new ConnectionError('store_view_unavailable');
        }
        $store = $this->stores->getWebsite($websiteId)->getDefaultStore();
        if (!$store instanceof Store || (int) $store->getId() < 1 || (int) $store->getIsActive() !== 1
            || (int) $store->getWebsiteId() !== $websiteId) {
            throw new ConnectionError('store_view_unavailable');
        }
        $storeViewId = (int) $store->getId();
        $linkBase = $store->getBaseUrl(UrlInterface::URL_TYPE_LINK, true);
        $webBase = $store->getBaseUrl(UrlInterface::URL_TYPE_WEB, true);
        $saved = $this->repository->get($websiteId);
        $selector = $saved['store_view_id'] === $storeViewId && $saved['selector'] !== ''
            ? $saved['selector'] : bin2hex(random_bytes(16));
        try {
            $webhookUrl = WebhookCallbackUrl::forStoreView((string) $linkBase, $websiteId, $selector);
            $callbackUrl = WebhookCallbackUrl::connectCallback((string) $linkBase);
        } catch (InvalidArgumentException) {
            throw new ConnectionError('https_required');
        }
        if (!is_string($webBase) || parse_url($webBase, PHP_URL_HOST) !== parse_url($linkBase, PHP_URL_HOST)) {
            throw new ConnectionError('webhook_host_mismatch');
        }
        $currency = $this->service->storeViewCurrency($storeViewId);
        // Only the public tab nonce is echoed; the server keeps at least 160 random state bits.
        $attempt = $popup && preg_match('/\A[0-9a-f]{16}\z/D', $attempt) === 1 ? $attempt : '';
        $state = $attempt . substr(self::randomToken(), strlen($attempt));
        $verifier = self::randomToken();
        $this->pending->put($state, [
            'api_origin' => $release->apiOrigin,
            'retry_at' => 0,
            'website_id' => $websiteId,
            'user_id' => $userId,
            'verifier' => $verifier,
            'expires_at' => $now + $release->connectionTtlSecs,
            'popup' => $popup,
            'store_view_id' => $storeViewId,
            'selector' => $selector,
            'webhook_url' => $webhookUrl,
            'redirect_uri' => $callbackUrl,
        ]);
        return $release->connectUrl() . '?' . http_build_query([
            'state' => $state,
            'code_challenge' => self::base64Url(hash('sha256', $verifier, true)),
            'redirect_uri' => $callbackUrl,
            'webhook_url' => $webhookUrl,
            'currency' => $currency,
            'bound_store_id' => $saved['store_ref'],
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Exchanges a returned code and saves the validated connection. Without a pending authorization
     * (expired, used, replaced or another Admin's) the window it ran in is unknown (popup null): the
     * Settings page lets the browser decide.
     *
     * @return array{result: string, retry: string, popup: bool|null, website_id: int}
     */
    public function complete(string $state, string $code, int $userId, int $now): array
    {
        $pending = $this->pendingFor($state, $userId, $now);
        if ($pending === null) {
            return ['result' => 'connection_expired', 'retry' => '', 'popup' => null, 'website_id' => 0];
        }
        if ($code === '') {
            $this->pending->delete($state);
            return self::outcome('connection_cancelled', $pending);
        }
        if (preg_match('/\Apca1\.[A-Za-z0-9._-]{1,512}\z/D', $code) !== 1
            || (isset($pending['code']) && !hash_equals($pending['code'], $code))) {
            return self::outcome('connection_expired', $pending);
        }
        if (!isset($pending['code'])) {
            // The authorization keeps the deadline it started with.
            $pending['code'] = $code;
            $this->pending->update($state, $pending);
        }
        return $this->finish($state, $pending, $now);
    }

    /**
     * Repeats exchange or validation with the same proof-bound authorization.
     *
     * @return array{result: string, retry: string, popup: bool, website_id: int}
     */
    public function retry(string $state, int $userId, int $now): array
    {
        $pending = $this->pendingFor($state, $userId, $now);
        if ($pending === null || !isset($pending['code'])) {
            return self::outcome('connection_expired');
        }
        $pending['popup'] = false;
        return $this->finish($state, $pending, $now);
    }

    /** Forgets the Website's connection and any authorization in progress. */
    public function disconnect(int $websiteId): void
    {
        $this->pending->clearWebsite($websiteId);
        $this->service->disconnect($websiteId);
    }

    /**
     * Classifies a failure as worth another attempt with the same proof: an outage, a lost
     * response or a check the merchant can correct in TLY Pay keeps the retry; a rejected
     * authorization or binding is final and needs a new connection.
     */
    public static function retryable(ApiError|ConnectionError $err): bool
    {
        if (str_starts_with($err->publicCode, 'platform_')
            || in_array($err->publicCode, ['unauthorized', 'forbidden', 'not_found'], true)) {
            return false;
        }
        return !($err instanceof RejectedApiRequest) && !($err instanceof ConnectionError && $err->rejected());
    }

    /** @param array<string, mixed> $pending @return array{result: string, retry: string, popup: bool, website_id: int} */
    private function finish(string $state, array $pending, int $now): array
    {
        $websiteId = $pending['website_id'];
        $started = time();
        $current = fn(): bool => $this->current($state, $pending, $now + time() - $started);
        if ($pending['retry_at'] > $now) {
            return self::outcome('upstream_unavailable', $pending, $state);
        }
        try {
            if (!isset($pending['credentials'])) {
                $pending['credentials'] = $this->clients->create('')->exchangeConnection($pending['code'],
                    $pending['verifier'], $pending['redirect_uri'], $this->repository->get($websiteId)['api_key']);
                $this->pending->update($state, $pending);
            }
            if (!$current()) {
                return self::outcome('connection_expired', $pending);
            }
            $this->service->save($websiteId, $pending['credentials'], [
                'store_view_id' => $pending['store_view_id'],
                'selector' => $pending['selector'],
                'webhook_url' => $pending['webhook_url'],
            ], $now, $current);
            $this->service->synchronize($websiteId);
        } catch (ApiError|ConnectionError $err) {
            if (!self::retryable($err)) {
                $this->pending->delete($state);
                return self::outcome($err->publicCode, $pending);
            }
            if ($err->publicCode === 'connection_expired') {
                return self::outcome('connection_expired', $pending);
            }
            if ($err->retryAfterSecs !== null && $current()) {
                $pending['retry_at'] = $now + min(3600, $err->retryAfterSecs);
                $this->pending->update($state, $pending);
            }
            return self::outcome($err->publicCode, $pending, $state);
        }
        $this->pending->delete($state);
        return self::outcome('saved', $pending);
    }

    /**
     * Whether the authorization may still be saved: it is the Website's active one, before its
     * deadline, and on the site it started on.
     *
     * @param array<string, mixed> $pending
     */
    private function current(string $state, array $pending, int $now): bool
    {
        return $this->pending->isActive($state, $pending['website_id']) && $pending['expires_at'] > $now
            && $pending['api_origin'] === $this->site->release()?->apiOrigin;
    }

    /** @return array<string, mixed>|null */
    private function pendingFor(string $state, int $userId, int $now): ?array
    {
        if (preg_match('/\A[A-Za-z0-9_-]{43}\z/D', $state) !== 1) {
            return null;
        }
        $pending = $this->pending->get($state);
        if ($pending === null || !is_int($pending['website_id'] ?? null)
            || ($pending['user_id'] ?? null) !== $userId
            || !is_int($pending['expires_at'] ?? null) || $pending['expires_at'] <= $now
            || !is_int($pending['retry_at'] ?? null)
            || ($pending['api_origin'] ?? null) !== $this->site->release()?->apiOrigin
            || !$this->pending->isActive($state, $pending['website_id'])) {
            return null;
        }
        return $pending;
    }

    /** @param array<string, mixed>|null $pending @return array{result: string, retry: string, popup: bool, website_id: int} */
    private static function outcome(string $result, ?array $pending = null, string $retry = ''): array
    {
        return [
            'result' => $result,
            'retry' => $retry,
            'popup' => ($pending['popup'] ?? false) === true,
            'website_id' => (int) ($pending['website_id'] ?? 0),
        ];
    }

    private static function randomToken(): string
    {
        return self::base64Url(random_bytes(32));
    }

    private static function base64Url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
