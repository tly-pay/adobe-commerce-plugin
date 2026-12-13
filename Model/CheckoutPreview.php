<?php

declare(strict_types=1);

namespace TlyPay\Payment\Model;

use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Throwable;

/**
 * Access to the storefront preview of the payment method row (`tlypay/preview/index`), which the
 * checkout appearance panel shows in a frame with the storefront theme.
 *
 * The Admin session does not exist on the storefront, so the Settings tab, which only an Admin with
 * the TLY Pay resource can open, issues a token for the selected Website and the storefront route
 * accepts nothing else. A token is `<expiry>.<website id>.<signature>`: an HMAC-SHA256 over the
 * expiry and the Website, keyed with a key derived from the Magento encryption key (`crypt/key`),
 * valid for TTL_SECS. Without an encryption key no token is issued and none verifies.
 */
class CheckoutPreview
{
    public const ROUTE = 'tlypay/preview/index';
    public const TTL_SECS = 900;
    /** Magento's Store View request parameter (`StoreManagerInterface::PARAM_NAME`). */
    private const STORE_PARAM = '___store';
    private const KEY_CONTEXT = 'tly_pay_checkout_preview_v1';
    private const TOKEN_PATTERN = '/\A([1-9][0-9]{9})\.([1-9][0-9]{0,9})\.([A-Za-z0-9_-]{43})\z/D';

    public function __construct(
        private readonly DeploymentConfig $deployment,
        private readonly StoreManagerInterface $stores
    ) {
    }

    /**
     * The preview URL of a Website's default Store View with a fresh token, or '' when it cannot be
     * offered. It is built from the secure Store View link base, like the other frontend URLs the
     * Admin hands out, and names the Store View for Websites whose Store Views share one base URL.
     * The panel appends `marks`, `names` and `title`.
     */
    public function url(int $websiteId, int $now): string
    {
        $token = $this->issue($websiteId, $now);
        if ($token === '') {
            return '';
        }
        try {
            $store = $this->stores->getWebsite($websiteId)->getDefaultStore();
            if (!$store instanceof Store) {
                return '';
            }
            $base = (string) $store->getBaseUrl(UrlInterface::URL_TYPE_LINK, true);
            return $base === '' ? '' : $base . self::ROUTE . '/?' . http_build_query([
                'token' => $token, self::STORE_PARAM => (string) $store->getCode(),
            ]);
        } catch (Throwable) {
            return '';
        }
    }

    /** A token for the Website that expires TTL_SECS after `now`, or '' without an encryption key. */
    public function issue(int $websiteId, int $now): string
    {
        $key = $this->key();
        if ($key === null || $websiteId < 1) {
            return '';
        }
        $expiry = $now + self::TTL_SECS;
        return $expiry . '.' . $websiteId . '.' . self::sign($key, $expiry, $websiteId);
    }

    /** The Website a token was issued for, or null when it is malformed, forged or expired. */
    public function verify(string $token, int $now): ?int
    {
        $key = $this->key();
        if ($key === null || preg_match(self::TOKEN_PATTERN, $token, $parts) !== 1) {
            return null;
        }
        $expiry = (int) $parts[1];
        $websiteId = (int) $parts[2];
        if (!hash_equals(self::sign($key, $expiry, $websiteId), $parts[3])
            || $expiry < $now || $expiry > $now + self::TTL_SECS) {
            return null;
        }
        return $websiteId;
    }

    private static function sign(string $key, int $expiry, int $websiteId): string
    {
        return rtrim(strtr(base64_encode(hash_hmac('sha256', $expiry . '.' . $websiteId, $key, true)), '+/', '-_'), '=');
    }

    /** The signing key, separated from every other use of the encryption key; null without one. */
    private function key(): ?string
    {
        try {
            $secret = $this->deployment->get('crypt/key');
        } catch (Throwable) {
            return null;
        }
        return is_string($secret) && trim($secret) !== ''
            ? hash_hmac('sha256', self::KEY_CONTEXT, trim($secret), true) : null;
    }
}
