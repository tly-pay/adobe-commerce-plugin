<?php

declare(strict_types=1);

namespace TlyPay\Payment\Model;

use InvalidArgumentException;

/**
 * Builds the registered queryless frontend URLs from Magento's secure Store View link base:
 * the Webhook `tlypay/webhook/index/website/{id}/selector/{32 hex}` and the connection callback
 * `tlypay/connect/callback`. Both share the Store View Origin, as the platform registry requires.
 */
final class WebhookCallbackUrl
{
    public const CONNECT_PATH = 'tlypay/connect/callback';

    public static function forStoreView(string $linkBaseUrl, int $websiteId,
        string $selector): string
    {
        if ($websiteId < 1 || preg_match('/\A[0-9a-f]{32}\z/D', $selector) !== 1) {
            throw new InvalidArgumentException('Invalid Magento Webhook callback base URL');
        }
        return self::base($linkBaseUrl) . self::path($websiteId, $selector);
    }

    /** The account connection callback, which redirects into the Admin. */
    public static function connectCallback(string $linkBaseUrl): string
    {
        return self::base($linkBaseUrl) . self::CONNECT_PATH;
    }

    /** Returns the link base a saved callback URL was built from, or an empty string. */
    public static function linkBase(string $callbackUrl, int $websiteId, string $selector): string
    {
        $path = self::path($websiteId, $selector);
        return str_ends_with($callbackUrl, $path) ? substr($callbackUrl, 0, -strlen($path)) : '';
    }

    private static function base(string $linkBaseUrl): string
    {
        $url = parse_url($linkBaseUrl);
        if (!is_array($url) || ($url['scheme'] ?? null) !== 'https'
            || !is_string($url['host'] ?? null)
            || filter_var($url['host'], FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false
            || filter_var($url['host'], FILTER_VALIDATE_IP) !== false
            || !str_contains($url['host'], '.')
            || isset($url['user']) || isset($url['pass'])
            || isset($url['query']) || isset($url['fragment'])
            || (isset($url['port']) && $url['port'] !== 443)
            || !str_ends_with($linkBaseUrl, '/')) {
            throw new InvalidArgumentException('Invalid Magento Webhook callback base URL');
        }
        return $linkBaseUrl;
    }

    private static function path(int $websiteId, string $selector): string
    {
        return 'tlypay/webhook/index/website/' . $websiteId . '/selector/' . $selector;
    }
}
