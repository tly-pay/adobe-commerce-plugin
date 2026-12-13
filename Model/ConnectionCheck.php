<?php

declare(strict_types=1);

namespace TlyPay\Payment\Model;

use JsonException;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ProductMetadataInterface;
use Magento\Store\Model\ScopeInterface;

/**
 * Answers TLY Pay's signed connection check (`endpoint.ping`), which TLY Pay sends once to the
 * Website Webhook when a connection is established. The answer reports this module, the Magento
 * version and whether the merchant's Enabled switch of crypto payment is on for the Website, and
 * carries an acknowledgment signed with the Secret that verified the request, which proves that this
 * module, not a cache or a security page, answered. Nothing is stored and the inbox is not touched.
 */
class ConnectionCheck
{
    public const ACK_HEADER = 'X-TLY-Webhook-Ack';
    /** The native Enabled switch of the payment method (Stores > Configuration > Payment Methods). */
    public const ACTIVE_PATH = 'payment/tly_pay/active';

    public function __construct(
        private readonly ProductMetadataInterface $product,
        private readonly ScopeConfigInterface $config
    ) {
    }

    /** The exact answer to a verified check of `$eventId`, signed with the verifying `$secret`. */
    public function answer(int $websiteId, string $eventId, string $timestamp, string $secret): ConnectionCheckAnswer
    {
        $body = self::body($eventId, self::moduleVersion(), (string) $this->product->getVersion(),
            $this->config->isSetFlag(self::ACTIVE_PATH, ScopeInterface::SCOPE_WEBSITE, $websiteId));
        return new ConnectionCheckAnswer($body, self::ack($secret, $timestamp, $eventId, $body));
    }

    /** `{"event_id","platform","plugin_version","platform_version","gateway_enabled"}`, in this order. */
    public static function body(string $eventId, string $pluginVersion, string $platformVersion,
        bool $gatewayEnabled): string
    {
        return json_encode([
            'event_id' => $eventId,
            'platform' => Release::PLATFORM,
            'plugin_version' => $pluginVersion,
            'platform_version' => $platformVersion,
            'gateway_enabled' => $gatewayEnabled,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    /**
     * `v1=` and the lowercase hex HMAC-SHA256 over `<request timestamp>.<event id>.<exact answer body>`,
     * keyed with the Secret that verified the request.
     */
    public static function ack(string $secret, string $timestamp, string $eventId, string $body): string
    {
        return 'v1=' . hash_hmac('sha256', $timestamp . '.' . $eventId . '.' . $body, $secret);
    }

    /** The version of the installed module files, from their `composer.json`; empty when unreadable. */
    public static function moduleVersion(): string
    {
        $file = dirname(__DIR__) . '/composer.json';
        $raw = is_file($file) ? file_get_contents($file) : false;
        try {
            $manifest = is_string($raw) ? json_decode($raw, true, 8, JSON_THROW_ON_ERROR) : null;
        } catch (JsonException) {
            $manifest = null;
        }
        return is_array($manifest) && is_string($manifest['version'] ?? null) ? $manifest['version'] : '';
    }
}
