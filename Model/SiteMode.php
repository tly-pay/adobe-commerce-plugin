<?php

declare(strict_types=1);

namespace TlyPay\Payment\Model;

use Magento\Framework\App\Cache\Type\Config as ConfigCache;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ReinitableConfigInterface;
use Magento\Framework\App\Config\Storage\WriterInterface;

/**
 * The TLY Pay site of the whole installation, chosen under Settings > Advanced: `standard` (the
 * default, also for a missing or unknown value) uses the packaged Origins, `test` the packaged Test
 * site Origins. Every Origin use goes through release(). Changing the site keeps the saved Website
 * connections; a connection saved for the other site is not used until the Website connects again.
 */
class SiteMode
{
    public const PATH = 'payment/tly_pay_installation/site_mode';

    public function __construct(
        private readonly ReinitableConfigInterface $config,
        private readonly WriterInterface $writer,
        private readonly TypeListInterface $cacheTypes
    ) {
    }

    public function get(): string
    {
        return $this->config->getValue(self::PATH, 'default', 0) === Release::SITE_TEST
            ? Release::SITE_TEST : Release::SITE_STANDARD;
    }

    /** @throws ConnectionError `site_invalid` for anything but Standard or Test. */
    public function save(string $mode): void
    {
        if (!in_array($mode, [Release::SITE_STANDARD, Release::SITE_TEST], true)) {
            throw new ConnectionError('site_invalid');
        }
        $this->writer->save(self::PATH, $mode, 'default', 0);
        $this->cacheTypes->cleanType(ConfigCache::TYPE_IDENTIFIER);
        $this->config->reinit();
    }

    /** The packaged release with the Origins of this site, or null for an incomplete installation. */
    public function release(): ?Release
    {
        return Release::current()?->forSite($this->get());
    }
}
