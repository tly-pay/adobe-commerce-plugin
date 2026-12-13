<?php

declare(strict_types=1);

namespace TlyPay\Payment\Model;

use Magento\Framework\App\Cache\Type\Config as ConfigCache;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ReinitableConfigInterface;
use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Store\Model\ScopeInterface;

/**
 * The Website checkout icons: the coin marks shown next to the crypto payment title. The options
 * are the catalog of coins TLY Pay supports, followed by any other mark the connected Store accepts
 * and any other selected mark. Each payable asset of the Store maps to a mark (`USDT0` uses `usdt`,
 * any other symbol its lowercase symbol), so assets sharing a mark show one icon. The selection is
 * saved as a JSON list next to the checkout mode: while never saved it is every mark the Store
 * accepts, and a saved empty list shows no icons. Checkout shows every selected mark in option
 * order, whether or not the Store accepts it.
 */
class CheckoutIcons
{
    public const PATH = 'payment/tly_pay/checkout_icons';
    /** The coins TLY Pay supports, in the order checkout shows their icons; `usdt` also covers USDT0. */
    public const CATALOG = ['usdt', 'usdc', 'dai', 'eth', 'btc', 'bnb', 'pol', 'trx', 'ltc'];
    public const ICON_DIR = __DIR__ . '/../view/base/web/images/coins/';
    /** Symbols that use another asset's mark, as the platform's icon keys do: USDT0 (Arbitrum One) is Tether USD. */
    private const ASSET_MARKS = ['USDT0' => 'usdt'];
    private const MARK_PATTERN = '/\A[a-z0-9_]{1,32}\z/D';

    public function __construct(
        private readonly ReinitableConfigInterface $config,
        private readonly WriterInterface $writer,
        private readonly TypeListInterface $cacheTypes
    ) {
    }

    /** @return list<string>|null The saved selection, which may be empty, or null while none was saved. */
    public function saved(int $websiteId): ?array
    {
        $value = $this->config->getValue(self::PATH, ScopeInterface::SCOPE_WEBSITE, $websiteId);
        $marks = is_string($value) ? json_decode($value, true, 2) : null;
        return is_array($marks) && array_is_list($marks) ? self::sanitize($marks) : null;
    }

    /**
     * The selected marks: the saved selection, or every mark the Store accepts while none was saved.
     *
     * @param list<array{symbol: string, name: string, networks: list<string>}> $assets
     * @return list<string>
     */
    public function forWebsite(int $websiteId, array $assets): array
    {
        return $this->saved($websiteId) ?? self::accepted($assets);
    }

    /** Replaces the selection with the given marks after sanitizing. @param array<mixed> $marks */
    public function save(int $websiteId, array $marks): void
    {
        if ($websiteId < 1) {
            throw new ConnectionError('checkout_icons_invalid');
        }
        $this->writer->save(self::PATH, json_encode(self::sanitize($marks), JSON_THROW_ON_ERROR),
            ScopeInterface::SCOPE_WEBSITES, $websiteId);
        $this->cacheTypes->cleanType(ConfigCache::TYPE_IDENTIFIER);
        $this->config->reinit();
    }

    /** @param array<mixed> $marks @return list<string> Valid marks, lowercase, first occurrence kept. */
    public static function sanitize(array $marks): array
    {
        $clean = [];
        foreach ($marks as $mark) {
            $mark = is_string($mark) ? strtolower(trim($mark)) : '';
            if (preg_match(self::MARK_PATTERN, $mark) === 1 && !in_array($mark, $clean, true)) {
                $clean[] = $mark;
            }
        }
        return $clean;
    }

    public static function mark(string $symbol): string
    {
        return self::ASSET_MARKS[strtoupper($symbol)] ?? strtolower($symbol);
    }

    /**
     * The marks the Store accepts now, in option order: catalog marks first, then the others in
     * Store order. This is the selection while none was saved and the one Sync saves.
     *
     * @param list<array{symbol: string, name: string, networks: list<string>}> $assets
     * @return list<string>
     */
    public static function accepted(array $assets): array
    {
        $marks = self::sanitize(array_map(static fn(array $asset): string => self::mark($asset['symbol']), $assets));
        return array_values(array_intersect(array_unique(array_merge(self::CATALOG, $marks)), $marks));
    }

    /**
     * The options in the order checkout shows them: the catalog, then the other marks the Store
     * accepts in Store order, then other chosen marks, so every chosen mark stays listed and can be
     * unchecked. Each option carries its uppercase label (`USDT` also stands for USDT0), the bundled
     * artwork file of its mark or the generic coin, and whether the Store accepts it now.
     *
     * @param list<array{symbol: string, name: string, networks: list<string>}> $assets
     * @param array<mixed> $chosen
     * @return list<array{mark: string, label: string, file: string, accepted: bool}>
     */
    public static function options(array $assets, array $chosen = []): array
    {
        $accepted = self::accepted($assets);
        $options = [];
        foreach (array_unique(array_merge(self::CATALOG, $accepted, self::sanitize($chosen))) as $mark) {
            $options[] = [
                'mark' => $mark,
                'label' => strtoupper($mark),
                'file' => is_file(self::ICON_DIR . $mark . '.svg') ? $mark . '.svg' : 'coin.svg',
                'accepted' => in_array($mark, $accepted, true),
            ];
        }
        return $options;
    }

    /**
     * The icons checkout shows: every option the selection names, in option order.
     *
     * @param list<array{symbol: string, name: string, networks: list<string>}> $assets
     * @param list<string> $selection
     * @return list<array{mark: string, label: string, file: string, accepted: bool}>
     */
    public static function shown(array $assets, array $selection): array
    {
        return array_values(array_filter(self::options($assets, $selection),
            static fn(array $option): bool => in_array($option['mark'], $selection, true)));
    }
}
