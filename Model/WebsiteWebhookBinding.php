<?php

declare(strict_types=1);

namespace TlyPay\Payment\Model;

/** One verified Website Endpoint and its bounded signature candidates. */
final readonly class WebsiteWebhookBinding
{
    /** @param list<string> $secrets */
    public function __construct(
        public int $websiteId,
        public int $storeViewId,
        public string $endpointId,
        public string $selector,
        public string $url,
        public array $secrets
    ) {
    }
}
