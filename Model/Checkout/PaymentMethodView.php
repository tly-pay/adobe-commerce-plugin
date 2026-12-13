<?php

declare(strict_types=1);

namespace TlyPay\Payment\Model\Checkout;

use Magento\Framework\View\Asset\Repository as AssetRepository;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Throwable;
use TlyPay\Payment\Model\CheckoutAppearance;
use TlyPay\Payment\Model\CheckoutMode;
use TlyPay\Payment\Model\ConnectionRepository;
use TlyPay\Payment\Model\ConnectionService;
use TlyPay\Payment\Model\SiteMode;

/**
 * What checkout shows for crypto payment: the payment method row of the Website's checkout
 * appearance (the title, the selected checkout icons and, when the merchant shows them, the coin
 * names under the title) and the Widget settings of the embedded checkout. The Luma checkout and
 * the settings panel preview render the same row.
 */
class PaymentMethodView
{
    public const METHOD_CODE = 'tly_pay';
    private const PAID_STATUSES = ['paid', 'overpaid'];

    public function __construct(
        private readonly StoreManagerInterface $stores,
        private readonly ConnectionRepository $repository,
        private readonly ConnectionService $service,
        private readonly CheckoutMode $modes,
        private readonly CheckoutAppearance $appearance,
        private readonly AssetRepository $assets,
        private readonly SiteMode $site
    ) {
    }

    /**
     * The method title wherever Magento shows it for a Store View: the title its Website's merchant
     * set, or the translated default. Outside a Website (the Admin scope, an unknown Store View)
     * it is the default.
     */
    public function title(?int $storeViewId = null): string
    {
        try {
            $store = $storeViewId === null ? $this->stores->getStore() : $this->stores->getStore($storeViewId);
        } catch (Throwable) {
            return CheckoutAppearance::defaultTitle();
        }
        return $store instanceof Store ? $this->appearance->title((int) $store->getWebsiteId())
            : CheckoutAppearance::defaultTitle();
    }

    /** Whether the Store View may offer crypto payment now: ready for Payments in its currency. */
    public function available(?int $storeViewId = null): bool
    {
        $store = $storeViewId === null ? $this->stores->getStore() : $this->stores->getStore($storeViewId);
        return $store instanceof Store && (int) $store->getWebsiteId() > 0
            && $this->service->paymentsReady((int) $store->getWebsiteId(), (string) $store->getCurrentCurrencyCode());
    }

    /** @return array<string, mixed> The checkout view of the current Store View, or [] when unavailable. */
    public function forCurrentStore(): array
    {
        $store = $this->stores->getStore();
        $release = $this->site->release();
        if (!$store instanceof Store || $release === null || !$this->available((int) $store->getId())) {
            return [];
        }
        $websiteId = (int) $store->getWebsiteId();
        $embedded = $this->modes->forWebsite($websiteId) === CheckoutMode::EMBEDDED;
        return $this->row($websiteId) + [
            'hint' => $embedded
                ? (string) __('Place your order, then complete payment in the TLY Pay window on this page.')
                : (string) __('Place your order, then complete payment on the TLY Pay payment page.'),
            'mode' => $embedded ? CheckoutMode::EMBEDDED : CheckoutMode::HOSTED,
            'widgetScript' => $release->widgetScriptUrl(),
            'timeoutMs' => $release->widgetActionTimeoutSecs * 1000,
            'paidStatuses' => self::PAID_STATUSES,
            'closedNotices' => self::closedNotices(),
        ];
    }

    /**
     * What the customer reads when the payment window closes on a Payment that cannot be continued:
     * none of them offers to pay again into the same Payment.
     *
     * @return array<string, string>
     */
    public static function closedNotices(): array
    {
        return [
            'partially_paid' => (string) __('Only part of the payment arrived. Do not send the rest to the same address. Contact the store for help.'),
            'expired' => (string) __('This payment expired. Do not send funds to it. Place a new order to pay again.'),
            'cancelled' => (string) __('This payment was cancelled. Do not send funds to it. Place a new order to pay again.'),
            'review_required' => (string) __('The store needs to review your payment. Do not pay again. Contact the store for help.'),
        ];
    }

    /**
     * The payment method row of a Website with storefront artwork URLs: the title, the text under
     * it ('' while the coin names are not shown) and the icons, each the bundled artwork of its mark
     * or the generic coin, named by the mark's label. The settings panel preview passes its unsaved
     * controls; a null argument keeps the saved value.
     *
     * @param list<string>|null $marks Checkout icons.
     * @param bool|null $coinNames Whether the coin names are shown under the title.
     * @param string|null $title Title text as entered.
     * @return array{title: string, description: string, icons: list<array{src: string, alt: string}>}
     */
    public function row(int $websiteId, ?array $marks = null, ?bool $coinNames = null, ?string $title = null): array
    {
        $row = $this->appearance->row($websiteId, $this->repository->get($websiteId)['payment_assets'],
            $marks, $coinNames, $title);
        return [
            'title' => $row['title'],
            'description' => $row['description'],
            'icons' => array_map(fn(array $icon): array => [
                'src' => $this->assets->getUrlWithParams('TlyPay_Payment::images/coins/' . $icon['file'], ['_secure' => true]),
                'alt' => $icon['label'],
            ], $row['icons']),
        ];
    }
}
