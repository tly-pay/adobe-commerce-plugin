<?php

declare(strict_types=1);

namespace TlyPay\Payment\Model;

/**
 * The validated Public API connection for one Magento Website and Store View. It carries the return
 * URL that new Payments are created with and, in embedded mode, their Checkout Origin.
 */
final readonly class WebsiteConnection
{
    public function __construct(
        public int $websiteId,
        public int $storeViewId,
        public StoreView $store,
        public PublicApiClient $api,
        public ?string $checkoutOrigin = null,
        public ?string $returnUrl = null
    ) {
    }
}
