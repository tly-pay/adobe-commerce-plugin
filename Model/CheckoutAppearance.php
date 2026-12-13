<?php

declare(strict_types=1);

namespace TlyPay\Payment\Model;

use Magento\Framework\App\Config\ReinitableConfigInterface;
use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Store\Model\ScopeInterface;

/**
 * The Website checkout appearance of crypto payment: the title, the checkout icons and the optional
 * sentence that names the coins under the title. The three settings live next to the checkout mode.
 *
 * - The title is stored only when the merchant set one that differs from the default; otherwise the
 *   translated "Crypto payment" is used. It is plain text of at most TITLE_MAX_LENGTH characters.
 * - The coin names are off unless saved on. On, the sentence always agrees with the icons: it names
 *   the labels of the icons shown, or of the coins the Store accepts while no icon is selected, and
 *   stays generic while the Store accepts none either.
 */
class CheckoutAppearance
{
    public const TITLE_PATH = 'payment/tly_pay/checkout_title';
    public const COIN_NAMES_PATH = 'payment/tly_pay/checkout_coin_names';
    /** Longest title a merchant may set, in characters. */
    public const TITLE_MAX_LENGTH = 40;

    public function __construct(
        private readonly ReinitableConfigInterface $config,
        private readonly WriterInterface $writer,
        private readonly CheckoutIcons $icons
    ) {
    }

    /** The translated default title, used while the merchant set none. */
    public static function defaultTitle(): string
    {
        return (string) __('Crypto payment');
    }

    /**
     * The custom title to store for a merchant's text: plain text on one line of at most
     * TITLE_MAX_LENGTH characters, or '' when it is empty or equals the default title, which then
     * stays translated.
     */
    public static function sanitizeTitle(string $title): string
    {
        if (!mb_check_encoding($title, 'UTF-8')) {
            return '';
        }
        $text = (string) preg_replace('/[\p{Cc}\p{Zl}\p{Zp}\s]+/u', ' ', strip_tags($title));
        $text = trim(mb_substr(trim($text), 0, self::TITLE_MAX_LENGTH, 'UTF-8'));
        return $text === self::defaultTitle() ? '' : $text;
    }

    /** The title of the payment method for a Website: the merchant's text as entered, or the default. */
    public function title(int $websiteId): string
    {
        $saved = $websiteId < 1 ? null
            : $this->config->getValue(self::TITLE_PATH, ScopeInterface::SCOPE_WEBSITE, $websiteId);
        $custom = is_string($saved) ? self::sanitizeTitle($saved) : '';
        return $custom === '' ? self::defaultTitle() : $custom;
    }

    /** Whether the coin names are shown under the title; off unless saved on. */
    public function showsCoinNames(int $websiteId): bool
    {
        return $websiteId > 0
            && $this->config->getValue(self::COIN_NAMES_PATH, ScopeInterface::SCOPE_WEBSITE, $websiteId) === '1';
    }

    /**
     * Saves the title, the coin names switch and the checkout icons of a Website. An empty or
     * default title deletes the stored one.
     *
     * @param array<mixed> $marks
     */
    public function save(int $websiteId, array $marks, string $title, bool $coinNames): void
    {
        if ($websiteId < 1) {
            throw new ConnectionError('checkout_icons_invalid');
        }
        $custom = self::sanitizeTitle($title);
        if ($custom === '') {
            $this->writer->delete(self::TITLE_PATH, ScopeInterface::SCOPE_WEBSITES, $websiteId);
        } else {
            $this->writer->save(self::TITLE_PATH, $custom, ScopeInterface::SCOPE_WEBSITES, $websiteId);
        }
        $this->writer->save(self::COIN_NAMES_PATH, $coinNames ? '1' : '0', ScopeInterface::SCOPE_WEBSITES, $websiteId);
        // Saving the icons also refreshes the config cache for the two values above.
        $this->icons->save($websiteId, $marks);
    }

    /**
     * The payment method row checkout shows for a Website. The settings panel preview passes its
     * unsaved controls; a null argument keeps the saved value, and nothing is saved.
     *
     * @param list<array{symbol: string, name: string, networks: list<string>}> $assets Payable assets of the Store.
     * @param list<string>|null $marks Checkout icons.
     * @param bool|null $coinNames Whether the coin names are shown under the title.
     * @param string|null $title Title text as entered.
     * @return array{title: string, description: string, names: string,
     *     icons: list<array{mark: string, label: string, file: string, accepted: bool}>}
     *     `names` is the coin names sentence; `description` is that sentence when it is shown, else ''.
     */
    public function row(int $websiteId, array $assets, ?array $marks = null, ?bool $coinNames = null,
        ?string $title = null): array
    {
        $icons = CheckoutIcons::shown($assets, $marks ?? $this->icons->forWebsite($websiteId, $assets));
        $custom = $title === null ? '' : self::sanitizeTitle($title);
        $names = self::coinNamesText(array_column($icons, 'label'), $assets);
        return [
            'title' => $title === null ? $this->title($websiteId) : ($custom === '' ? self::defaultTitle() : $custom),
            'description' => ($coinNames ?? $this->showsCoinNames($websiteId)) ? $names : '',
            'names' => $names,
            'icons' => $icons,
        ];
    }

    /**
     * The sentence that names the coins: the given labels of the icons shown, else the labels of
     * the coins the Store accepts, else the generic sentence.
     *
     * @param list<string> $labels
     * @param list<array{symbol: string, name: string, networks: list<string>}> $assets
     */
    public static function coinNamesText(array $labels, array $assets): string
    {
        if ($labels === []) {
            $labels = array_map('strtoupper', CheckoutIcons::accepted($assets));
        }
        return $labels === [] ? (string) __('Pay with supported crypto assets through TLY Pay Checkout.')
            : (string) __('Pay with %1.', self::listText($labels));
    }

    /**
     * Joins every item with translatable joiners: "A", "A and B", "A, B, and C".
     *
     * @param list<string> $items
     */
    public static function listText(array $items): string
    {
        $last = array_pop($items);
        if ($last === null || $items === []) {
            return (string) $last;
        }
        if (count($items) === 1) {
            return (string) __('%1 and %2', $items[0], $last);
        }
        $text = array_shift($items);
        foreach ($items as $item) {
            $text = (string) __('%1, %2', $text, $item);
        }
        return (string) __('%1, and %2', $text, $last);
    }

    /**
     * The joiners of listText() in the current locale, for the settings panel script.
     *
     * @return array{between: string, betweenLastTwo: string, betweenOnlyTwo: string}
     */
    public static function listJoiners(): array
    {
        $joiner = static fn(string $text): string => explode("\x1f", $text)[1] ?? ', ';
        return [
            'between' => $joiner((string) __('%1, %2', "\x1f", "\x1f")),
            'betweenLastTwo' => $joiner((string) __('%1, and %2', "\x1f", "\x1f")),
            'betweenOnlyTwo' => $joiner((string) __('%1 and %2', "\x1f", "\x1f")),
        ];
    }
}
