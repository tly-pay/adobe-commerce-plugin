<?php

declare(strict_types=1);

namespace TlyPay\Payment\Model;

use Magento\Framework\App\Cache\Type\Config as ConfigCache;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ReinitableConfigInterface;
use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Store\Model\ScopeInterface;

/**
 * The Website checkout mode: `embedded` (default) opens the Widget on the checkout page, `hosted`
 * sends the customer to the Hosted Checkout page. Hosted is also the fallback when the Widget
 * cannot load or open in time.
 */
class CheckoutMode
{
    public const EMBEDDED = 'embedded';
    public const HOSTED = 'hosted';
    public const PATH = 'payment/tly_pay/checkout_mode';

    public function __construct(
        private readonly ReinitableConfigInterface $config,
        private readonly WriterInterface $writer,
        private readonly TypeListInterface $cacheTypes
    ) {
    }

    public function forWebsite(int $websiteId): string
    {
        $value = $this->config->getValue(self::PATH, ScopeInterface::SCOPE_WEBSITE, $websiteId);
        return $value === self::HOSTED ? self::HOSTED : self::EMBEDDED;
    }

    public function save(int $websiteId, string $mode): void
    {
        if (!in_array($mode, [self::EMBEDDED, self::HOSTED], true) || $websiteId < 1) {
            throw new ConnectionError('checkout_mode_invalid');
        }
        $this->writer->save(self::PATH, $mode, ScopeInterface::SCOPE_WEBSITES, $websiteId);
        $this->cacheTypes->cleanType(ConfigCache::TYPE_IDENTIFIER);
        $this->config->reinit();
    }
}
