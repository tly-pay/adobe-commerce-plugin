<?php

declare(strict_types=1);

namespace TlyPay\Payment\Model;

use InvalidArgumentException;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use RuntimeException;

/**
 * Selects one exact Website Endpoint without querying the Public API.
 *
 * The callback URL is frozen at connection from the secure Store View link URL, which includes the
 * rewrite entry point and Store code; a later change to it breaks delivery and needs a reconnect.
 */
class WebsiteWebhookBindingService
{
    public function __construct(
        private readonly ConnectionRepository $connections,
        private readonly StoreManagerInterface $stores
    ) {
    }

    public function forRequest(int $websiteId, string $selector,
        string $requestUrl): WebsiteWebhookBinding
    {
        $storeViewId = $this->forProbe($websiteId, $selector, $requestUrl);
        $connection = $this->connections->get($websiteId);
        $current = $connection['webhook_secret'];
        $pending = $connection['pending_webhook_secret'];
        if (preg_match('/\Aw[0-9a-z]{16}e\z/D', $connection['endpoint_ref']) !== 1
            || preg_match('/\Awhsec_[A-Za-z0-9_-]{26,250}\z/D', $current) !== 1
            || ($pending !== '' && preg_match('/\Awhsec_[A-Za-z0-9_-]{26,250}\z/D', $pending) !== 1)) {
            throw new RuntimeException('Magento Webhook Endpoint binding is unavailable');
        }
        $secrets = [$current];
        if ($pending !== '' && $pending !== $current) {
            $secrets[] = $pending;
        }
        return new WebsiteWebhookBinding($websiteId, $storeViewId, $connection['endpoint_ref'],
            $selector, $requestUrl, $secrets);
    }

    /** Proves the saved Store View route; the Webhook GET answers readiness with it. */
    public function forProbe(int $websiteId, string $selector, string $requestUrl): int
    {
        if ($websiteId < 1 || preg_match('/\A[0-9a-f]{32}\z/D', $selector) !== 1
            || strlen($requestUrl) > 2048) {
            throw new RuntimeException('Unknown Magento Webhook Endpoint');
        }
        $connection = $this->connections->get($websiteId);
        if ($connection['selector'] !== $selector) {
            throw new RuntimeException('Unknown Magento Webhook Endpoint');
        }
        $storeViewId = $connection['store_view_id'];
        if ($storeViewId < 1 || $connection['webhook_url'] !== $requestUrl) {
            throw new RuntimeException('Magento Webhook route is unavailable');
        }
        $this->expectedUrl($websiteId, $storeViewId, $selector, $requestUrl);
        return $storeViewId;
    }

    /**
     * Checks that the Store View still builds the saved callback URL.
     *
     * @throws ConnectionError `webhook_url_changed` or `webhook_host_mismatch`, both definitive.
     */
    public function expectedUrl(int $websiteId, int $storeViewId, string $selector, string $url): void
    {
        $store = $this->stores->getStore($storeViewId);
        if (!$store instanceof Store || (int) $store->getId() !== $storeViewId
            || (int) $store->getWebsiteId() !== $websiteId
            || (int) $store->getIsActive() !== 1) {
            throw new ConnectionError('store_view_unavailable');
        }
        $linkBaseUrl = $store->getBaseUrl(UrlInterface::URL_TYPE_LINK, true);
        $webBaseUrl = $store->getBaseUrl(UrlInterface::URL_TYPE_WEB, true);
        try {
            $expected = is_string($linkBaseUrl)
                ? WebhookCallbackUrl::forStoreView($linkBaseUrl, $websiteId, $selector) : null;
        } catch (InvalidArgumentException) {
            $expected = null;
        }
        if ($expected !== $url) {
            throw new ConnectionError('webhook_url_changed');
        }
        if (!is_string($webBaseUrl)
            || parse_url($linkBaseUrl, PHP_URL_HOST) !== parse_url($webBaseUrl, PHP_URL_HOST)) {
            throw new ConnectionError('webhook_host_mismatch');
        }
    }
}
