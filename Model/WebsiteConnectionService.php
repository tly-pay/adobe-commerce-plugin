<?php

declare(strict_types=1);

namespace TlyPay\Payment\Model;

use Magento\Framework\UrlInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use RuntimeException;

/**
 * Resolves the saved Website connection of one Store View before a Payment request.
 *
 * It reads only the connection the periodic check validated, so checkout makes no extra Store
 * request; the connection must be ready for Payments in the checkout currency. New Payments carry
 * the order success page as their return URL; the Website checkout mode decides whether they also
 * carry the embedded Checkout Origin.
 */
class WebsiteConnectionService
{
    public function __construct(
        private readonly StoreManagerInterface $stores,
        private readonly ConnectionRepository $repository,
        private readonly ConnectionService $service,
        private readonly ApiClientFactory $clients,
        private readonly CheckoutMode $modes
    ) {
    }

    public function forStoreView(int $storeViewId, string $currency): WebsiteConnection
    {
        return $this->resolve($storeViewId, $currency);
    }

    /**
     * The saved connection a `creating` Payment intent is replayed through. It must be ready for
     * Payments like checkout, or withdrawn from new Payments only because the Store's pricing
     * changed: TLY Pay lets a Store change its pricing currency, and a replay sends the frozen
     * request in the currency it was created in. The caller checks that the Store is still the
     * intent's.
     */
    public function forReplay(int $storeViewId): WebsiteConnection
    {
        return $this->resolve($storeViewId, null);
    }

    /** @param string|null $currency The checkout currency, or null for the Store's current one. */
    private function resolve(int $storeViewId, ?string $currency): WebsiteConnection
    {
        if ($storeViewId < 1 || ($currency !== null && preg_match('/\A[A-Z]{3}\z/D', $currency) !== 1)) {
            throw new RuntimeException('Invalid Magento Store View connection');
        }
        $store = $this->stores->getStore($storeViewId);
        if (!$store instanceof Store) {
            throw new RuntimeException('Magento Store View is unavailable');
        }
        $websiteId = (int) $store->getWebsiteId();
        if ((int) $store->getId() !== $storeViewId || $websiteId < 1
            || (int) $store->getIsActive() !== 1) {
            throw new RuntimeException('Magento Store View is unavailable');
        }
        if ($currency === null ? !$this->service->replayReady($websiteId)
            : !$this->service->paymentsReady($websiteId, $currency)) {
            throw new ConnectionError('connection_not_ready');
        }
        $connection = $this->repository->get($websiteId);
        $baseUrl = $store->getBaseUrl(UrlInterface::URL_TYPE_WEB, true);
        if (!is_string($baseUrl)) {
            throw new RuntimeException('Magento Store View base URL is unavailable');
        }
        $view = StoreView::fromConnection($connection, $baseUrl, $currency ?? $connection['currency']);
        $embedded = $this->modes->forWebsite($websiteId) === CheckoutMode::EMBEDDED;
        return new WebsiteConnection($websiteId, $storeViewId, $view,
            $this->clients->create($connection['api_key']),
            $embedded ? $view->checkoutOrigin : null,
            $store->getUrl('checkout/onepage/success', ['_secure' => true, '_nosid' => true]));
    }
}
