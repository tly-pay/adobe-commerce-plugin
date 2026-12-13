<?php

declare(strict_types=1);

namespace TlyPay\Payment\Model;

use Magento\Csp\Api\PolicyCollectorInterface;

/**
 * Adds the WidgetCsp sources to the CSP of the current response once the checkout page asked for
 * them (Block/Checkout/WidgetPolicy). Registered with Magento's CompositePolicyCollector, so the
 * sources are collected when the header is rendered and nowhere else.
 *
 * Magento's DynamicCollector is not used on purpose: its BlockCache stores every policy collected so
 * far with each block cached later in the page, and pages that load such a block replay them, which
 * would carry the Widget's sources to pages that never run it.
 */
class WidgetCspCollector implements PolicyCollectorInterface
{
    private bool $allowed = false;

    public function __construct(private readonly SiteMode $site)
    {
    }

    /** Lets the current response run the embedded Widget. */
    public function allowWidget(): void
    {
        $this->allowed = true;
    }

    public function collect(array $defaultPolicies = []): array
    {
        if (!$this->allowed) {
            return $defaultPolicies;
        }
        return array_merge($defaultPolicies, WidgetCsp::policies($this->site->release()));
    }
}
