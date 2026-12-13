<?php

declare(strict_types=1);

namespace TlyPay\Payment\Block\Adminhtml;

use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use TlyPay\Payment\Model\AdminOrders;
use TlyPay\Payment\Model\AdminWebsites;
use TlyPay\Payment\Model\CheckoutAppearance;
use TlyPay\Payment\Model\CheckoutIcons;
use TlyPay\Payment\Model\CheckoutMode;
use TlyPay\Payment\Model\CheckoutPreview;
use TlyPay\Payment\Model\ConnectionRepository;
use TlyPay\Payment\Model\ConnectionService;
use TlyPay\Payment\Model\Release;
use TlyPay\Payment\Model\SiteMode;

/**
 * Sales > TLY Pay: the branded header with the connection status of the selected Website and
 * Connect TLY Pay until it is connected (Open TLY Pay account afterwards), the Orders and Settings
 * tabs, and the Settings panels (connection, checkout mode, checkout appearance and the collapsed
 * Advanced panel with the installation's site and, for a saved connection, Disconnect).
 */
class Page extends Template
{
    public const WINDOW_NAME = 'tlypay-mg-connect';
    public const CHANNEL = 'tlypay-mg-connect';
    public const STORAGE_KEY = 'tlypay-mg-connect-result';

    /** @var array<string, mixed>|null */
    private ?array $connection = null;
    private ?int $websiteId = null;

    public function __construct(
        Context $context,
        private readonly AdminWebsites $websites,
        private readonly ConnectionRepository $repository,
        private readonly ConnectionService $service,
        private readonly CheckoutMode $checkoutMode,
        private readonly CheckoutIcons $checkoutIcons,
        private readonly CheckoutAppearance $appearance,
        private readonly CheckoutPreview $preview,
        private readonly AdminOrders $orders,
        private readonly SiteMode $site,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function getTab(): string
    {
        return $this->getData('tab') === 'settings' ? 'settings' : 'orders';
    }

    /** @return list<array{id: int, name: string}> */
    public function getWebsites(): array
    {
        return $this->websites->all();
    }

    /** The selected Website: the `website` parameter when it names one, else the default Website. */
    public function getWebsiteId(): int
    {
        return $this->websiteId ??= $this->websites->resolve($this->getRequest()->getParam('website'));
    }

    /** @return array<string, mixed> */
    public function getConnection(): array
    {
        return $this->connection ??= $this->repository->get($this->getWebsiteId());
    }

    public function isComplete(): bool
    {
        return Release::current() !== null;
    }

    public function isConfigured(): bool
    {
        return $this->getConnection()['api_key'] !== '';
    }

    /** `wallet` (connected, wallet setup missing), `ready`, `attention` (saved but withdrawn) or `off`. */
    public function getState(): string
    {
        $websiteId = $this->getWebsiteId();
        if ($this->service->gatewayReady($websiteId)) {
            return $this->service->paymentsReady($websiteId) ? 'ready' : 'wallet';
        }
        return $this->isConfigured() ? 'attention' : 'off';
    }

    /** @return array{0: string, 1: string} Pill kind and label. */
    public function getStatus(): array
    {
        return match ($this->getState()) {
            'wallet' => ['pending', (string) __('Wallet setup needed')],
            'ready' => ['ok', (string) __('Connected')],
            'attention' => ['warn', (string) __('Needs attention')],
            default => ['off', (string) __('Not connected')],
        };
    }

    /** The code of the latest failed check, shown while the connection is still ready as a notice. */
    public function getLastErr(): string
    {
        return $this->getConnection()['last_err'];
    }

    /** The non-sensitive feedback code of the last action. */
    public function getResult(): string
    {
        $result = $this->getRequest()->getParam('tly_result');
        return is_string($result) && preg_match('/\A[a-z0-9_]{1,64}\z/D', $result) === 1 ? $result : '';
    }

    /** The pending authorization a Retry may complete. */
    public function getRetryState(): string
    {
        $retry = $this->getRequest()->getParam('tly_retry');
        return is_string($retry) && preg_match('/\A[A-Za-z0-9_-]{43}\z/D', $retry) === 1 ? $retry : '';
    }

    public function getConsoleOrigin(): string
    {
        return $this->site->release()?->consoleOrigin ?? '';
    }

    public function getLogoUrl(): string
    {
        return $this->getViewFileUrl('TlyPay_Payment::images/tly-pay-mark.svg');
    }

    public function getConnectScriptUrl(): string
    {
        return $this->getViewFileUrl('TlyPay_Payment::js/admin-connect.js');
    }

    public function getTabUrl(string $tab, array $query = []): string
    {
        return $this->getUrl($tab === 'settings' ? 'tlypay/index/settings' : 'tlypay/index/index',
            ['_query' => ['website' => $this->getWebsiteId()] + $query]);
    }

    public function getActionUrl(string $route): string
    {
        return $this->getUrl($route, ['_query' => ['website' => $this->getWebsiteId()]]);
    }

    /** The public configuration of the popup connection script. */
    public function getConnectConfig(): string
    {
        return (string) json_encode([
            'connectUrl' => $this->getUrl('tlypay/connect/start',
                ['_query' => ['website' => $this->getWebsiteId(), 'popup' => '1']]),
            'settingsUrl' => $this->getTabUrl('settings'),
            'windowName' => self::WINDOW_NAME,
            'features' => 'popup,width=520,height=720',
            'channel' => self::CHANNEL,
            'storageKey' => self::STORAGE_KEY,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    /** Whether the selected Website keeps a connection of the other site, which is not used. */
    public function hasOtherSiteConnection(): bool
    {
        return $this->repository->hasOtherSite($this->getWebsiteId());
    }

    public function getSiteMode(): string
    {
        return $this->site->get();
    }

    /** @return array<string, array{label: string, description: string}> */
    public function getSiteModes(): array
    {
        return [
            Release::SITE_STANDARD => ['label' => (string) __('Standard'), 'description' => (string) __('The default TLY Pay site.')],
            Release::SITE_TEST => ['label' => (string) __('Test'), 'description' => (string) __('The shared test site.')],
        ];
    }

    public function getCheckoutMode(): string
    {
        return $this->checkoutMode->forWebsite($this->getWebsiteId());
    }

    /** @return array<string, array{label: string, description: string}> */
    public function getCheckoutModes(): array
    {
        return [
            CheckoutMode::EMBEDDED => [
                'label' => (string) __('Embedded checkout'),
                'description' => (string) __('The payment window opens on your checkout page; customers stay on your store.'),
            ],
            CheckoutMode::HOSTED => [
                'label' => (string) __('Hosted checkout page'),
                'description' => (string) __('Customers are sent to the TLY Pay payment page and return to your store after paying.'),
            ],
        ];
    }

    /** @return list<array{symbol: string, name: string, networks: list<string>}> Payable assets of the connected Store. */
    private function getPaymentAssets(): array
    {
        return $this->isConfigured() ? $this->getConnection()['payment_assets'] : [];
    }

    /** Whether the Store accepts a coin, so the checkout appearance can be chosen. */
    public function hasCheckoutIcons(): bool
    {
        return CheckoutIcons::accepted($this->getPaymentAssets()) !== [];
    }

    /** @return list<string> The selected checkout icons of the Website. */
    public function getCheckoutIcons(): array
    {
        return $this->checkoutIcons->forWebsite($this->getWebsiteId(), $this->getPaymentAssets());
    }

    /**
     * The checkout icon options in the order checkout shows them, with their Admin artwork, whether
     * the Store accepts them and whether they are selected.
     *
     * @return list<array{mark: string, label: string, src: string, accepted: bool, checked: bool}>
     */
    public function getCheckoutIconOptions(): array
    {
        $chosen = $this->getCheckoutIcons();
        return array_map(fn(array $option): array => [
            'mark' => $option['mark'],
            'label' => $option['label'],
            'src' => $this->getViewFileUrl('TlyPay_Payment::images/coins/' . $option['file']),
            'accepted' => $option['accepted'],
            'checked' => in_array($option['mark'], $chosen, true),
        ], CheckoutIcons::options($this->getPaymentAssets(), $chosen));
    }

    /**
     * The options in the two groups of the panel, keyed by their position in checkout order; a
     * group without options is left out.
     *
     * @return array<string, array{title: string, options: array<int, array<string, mixed>>}>
     */
    public function getCheckoutIconGroups(): array
    {
        $options = $this->getCheckoutIconOptions();
        return array_filter([
            'accepted' => [
                'title' => (string) __('Accepted by your TLY Pay store'),
                'options' => array_filter($options, static fn(array $option): bool => $option['accepted']),
            ],
            'other' => [
                'title' => (string) __('Not enabled in your store yet'),
                'options' => array_filter($options, static fn(array $option): bool => !$option['accepted']),
            ],
        ], static fn(array $group): bool => $group['options'] !== []);
    }

    /** @return list<string> Labels of the selected icons the Store does not accept, named by the note. */
    public function getUnacceptedCheckoutIcons(): array
    {
        return array_column(array_filter($this->getCheckoutIconOptions(),
            static fn(array $option): bool => $option['checked'] && !$option['accepted']), 'label');
    }

    /** @param list<string> $items */
    public function formatList(array $items): string
    {
        return CheckoutAppearance::listText($items);
    }

    /**
     * The saved payment method row for the plain preview and the text settings: the title, the coin
     * names sentence, whether it is shown, and the icons with their Admin artwork.
     *
     * @return array{title: string, names: string, showsNames: bool, icons: list<array{src: string, alt: string}>}
     */
    public function getCheckoutRow(): array
    {
        $row = $this->appearance->row($this->getWebsiteId(), $this->getPaymentAssets());
        return [
            'title' => $row['title'],
            'names' => $row['names'],
            'showsNames' => $row['description'] !== '',
            'icons' => array_map(fn(array $icon): array => [
                'src' => $this->getViewFileUrl('TlyPay_Payment::images/coins/' . $icon['file']),
                'alt' => $icon['label'],
            ], $row['icons']),
        ];
    }

    public function getDefaultCheckoutTitle(): string
    {
        return CheckoutAppearance::defaultTitle();
    }

    public function getCheckoutTitleMaxLength(): int
    {
        return CheckoutAppearance::TITLE_MAX_LENGTH;
    }

    /**
     * Copy of the checkout appearance panel that its script also needs, so the server-rendered
     * note and summary and their live updates use the same strings and list joiners. `%1` stays
     * in place for the script to fill.
     *
     * @return array<string, string>
     */
    public function getAppearanceText(): array
    {
        return [
            'unsaved' => (string) __('Unsaved changes'),
            'syncing' => (string) __('Syncing...'),
            'noteOne' => (string) __('%1 isn\'t enabled in your TLY Pay store yet. Customers will see the icon but can\'t pay with it.'),
            'noteMany' => (string) __('%1 aren\'t enabled in your TLY Pay store yet. Customers will see the icons but can\'t pay with them.'),
            'coinNames' => (string) __('Pay with %1.'),
            'adds' => (string) __('Adds "%1"'),
            'namesShown' => (string) __('coin names shown'),
            'namesHidden' => (string) __('coin names hidden'),
            'siteTheme' => (string) __('Your site\'s theme'),
            'defaultLook' => (string) __('Default storefront look'),
        ] + CheckoutAppearance::listJoiners();
    }

    /**
     * The public configuration of the checkout appearance script: its copy and the storefront
     * preview URL of the selected Website with a short-lived token, or '' when none can be issued.
     */
    public function getAppearanceConfig(): string
    {
        return (string) json_encode([
            'previewUrl' => $this->preview->url($this->getWebsiteId(), time()),
            'text' => $this->getAppearanceText(),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    public function getAppearanceScriptUrl(): string
    {
        return $this->getViewFileUrl('TlyPay_Payment::js/admin-appearance.js');
    }

    public function getWalletSetupText(): string
    {
        return (string) __('Your store is connected. Finish the wallet setup in TLY Pay to start accepting payments; crypto payment stays hidden at checkout until then.');
    }

    public function getUnverifiedText(): string
    {
        return (string) __('TLY Pay could not be verified just now; checkout stays available and the next check runs automatically.');
    }

    /** The association whose detail the Orders tab shows, or 0 for the list. */
    public function getDetailId(): int
    {
        $id = filter_var($this->getRequest()->getParam('payment'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        return $id === false ? 0 : $id;
    }

    /** @return array{rows: list<array<string, mixed>>, total: int, pages: int, page: int, filter: string, counts: array<string, int>} */
    public function getOrdersPage(): array
    {
        $filter = $this->getRequest()->getParam('status');
        $page = filter_var($this->getRequest()->getParam('p'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        return $this->orders->page($this->getWebsiteId(), is_string($filter) ? $filter : 'all', $page === false ? 1 : $page);
    }

    /** @return array<string, mixed>|null */
    public function getOrderDetail(): ?array
    {
        return $this->orders->detail($this->getWebsiteId(), $this->getDetailId());
    }

    public function getPendingNotifications(): int
    {
        return $this->orders->pendingNotifications($this->getWebsiteId());
    }

    /** @return array<string, string> Filter keys and labels in display order. */
    public function getFilters(): array
    {
        return [
            'all' => (string) __('All'),
            'open' => (string) __('Open'),
            'paid' => (string) __('Paid'),
            'attention' => (string) __('Needs attention'),
            'closed' => (string) __('Closed'),
            'creating' => (string) __('Creating'),
        ];
    }

    /** @param array<string, int> $counts */
    public function getFilterTotal(array $counts, string $filter): int
    {
        return AdminOrders::filterTotal($counts, $filter);
    }

    /** @param array<string, mixed> $row @return array{0: string, 1: string} The status badge of a list row. */
    public function getBadge(array $row): array
    {
        if ($row['payment_id'] === null) {
            return $row['recovery_state'] === 'failed'
                ? ['warn', (string) __('Creation failed')] : ['warn', (string) __('Creating')];
        }
        $badge = $this->getStatusBadge((string) ($row['status'] ?? 'open'));
        if ((int) ($row['manual_review'] ?? 0) === 1) {
            return ['pending', $badge[1] . ' - ' . __('Manual review needed')];
        }
        return $badge;
    }

    /**
     * Whether TLY Pay reports a status this store has not applied: a newer version, or the
     * deadline that shows an open Payment as expired at the same version.
     *
     * @param array<string, mixed> $row @param array<string, mixed> $live
     */
    public function isStale(array $row, array $live): bool
    {
        return $live['status_version'] > $row['status_version']
            || ($live['status_version'] === $row['status_version'] && ($row['status'] ?? 'open') === 'open'
                && $live['status'] === 'expired');
    }

    /** @return array{0: string, 1: string} */
    public function getStatusBadge(string $status): array
    {
        return match ($status) {
            'paid' => ['ok', (string) __('Paid')],
            'partially_paid' => ['pending', (string) __('Partially paid')],
            'overpaid' => ['pending', (string) __('Overpaid')],
            'review_required' => ['pending', (string) __('Review required')],
            'expired' => ['muted', (string) __('Expired')],
            'cancelled' => ['muted', (string) __('Cancelled')],
            default => ['off', (string) __('Open')],
        };
    }

    /** @param array<string, mixed> $row */
    public function getAmount(array $row): string
    {
        return AdminOrders::amount((string) $row['source_amount'], (int) $row['source_decimals'], (string) $row['source_currency']);
    }

    /** @param array<string, mixed> $row */
    public function getCheckoutLabel(array $row): string
    {
        return $row['checkout_origin'] === null ? (string) __('Hosted') : (string) __('Embedded');
    }

    public function getConsolePaymentUrl(string $paymentId): string
    {
        return $this->site->release()?->consolePaymentUrl($paymentId) ?? '';
    }

    public function getOrderUrl(int $orderId): string
    {
        return $this->getUrl('sales/order/view', ['order_id' => $orderId]);
    }

    public function getDetailUrl(int $entityId): string
    {
        return $this->getTabUrl('orders', ['payment' => $entityId]);
    }

    public function getListUrl(string $filter, int $page = 1): string
    {
        $query = $filter === 'all' ? [] : ['status' => $filter];
        return $this->getTabUrl('orders', $page > 1 ? $query + ['p' => $page] : $query);
    }

    /** Formats a stored UTC time or an API timestamp as `Y-m-d H:i UTC`. */
    public function formatUtcTime(?string $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }
        try {
            return (new \DateTimeImmutable($value, new \DateTimeZone('UTC')))
                ->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i') . ' UTC';
        } catch (\Exception) {
            return $value;
        }
    }

    /** @return array{0: string, 1: string}|null Message kind and copy of one feedback code. */
    public function getFeedback(string $code): ?array
    {
        if ($code === '') {
            return null;
        }
        $success = ['saved', 'disconnected', 'checkout_mode_saved', 'checkout_icons_saved', 'checkout_icons_synced', 'site_saved',
            'reconcile_applied', 'reconcile_current'];
        return [in_array($code, $success, true) ? 'success' : 'error', $this->feedbackText($code)];
    }

    private function feedbackText(string $code): string
    {
        $currency = (string) __('Use the same fiat currency as the default currency of the default Store View and your TLY Pay store, then reconnect.');
        $invalid = (string) __('TLY Pay returned an invalid response. The previous configuration was kept.');
        return match ($code) {
            'platform_store_inactive' => (string) __('Activate your store in TLY Pay, then reconnect.'),
            'platform_currency_mismatch', 'fiat_required', 'currency_mismatch' => $currency,
            'platform_webhook_mismatch' => (string) __('In TLY Pay, open Integrations > Webhooks and enable the payment notification endpoint for this Website. Then reconnect TLY Pay.'),
            'connection_unavailable' => (string) __('Connection is unavailable. Install the current TLY Pay module release.'),
            'connection_expired' => (string) __('This connection request expired. Select Connect TLY Pay to start again.'),
            'connection_cancelled' => (string) __('The connection was cancelled. Your existing configuration was kept.'),
            'saved' => (string) __('TLY Pay was connected and validated.'),
            'disconnected' => (string) __('TLY Pay was disconnected. Connect an account to accept payments again.'),
            'disconnect_unconfirmed' => (string) __('Confirm that you understand the consequences before disconnecting.'),
            'checkout_mode_saved' => (string) __('Checkout mode saved.'),
            'checkout_mode_invalid' => (string) __('Choose a valid checkout mode.'),
            'checkout_icons_saved' => (string) __('Checkout appearance saved.'),
            'checkout_icons_invalid' => (string) __('Checkout icons could not be saved. Reload this page and try again.'),
            'checkout_icons_synced' => (string) __('Checkout icons now match the coins your TLY Pay store accepts.'),
            'site_saved' => (string) __('Site saved. Reconnect.'),
            'site_invalid' => (string) __('Choose Standard or Test.'),
            'reconcile_applied' => (string) __('The latest payment status from TLY Pay was applied to this order.'),
            'reconcile_current' => (string) __('This order already has the latest payment status from TLY Pay.'),
            'reconcile_unavailable' => (string) __('This order has no TLY Pay payment to reconcile yet.'),
            'reconcile_failed' => (string) __('Reconciliation did not complete. Try again in a few minutes.'),
            'reconcile_review' => (string) __('The latest payment status from TLY Pay needs a manual review. The order was left unchanged.'),
            'store_unavailable' => (string) __('This payment belongs to a TLY Pay store that is not connected to this Website. Connect that store to update the order.'),
            'api_key_required' => (string) __('Authorize the connection again to obtain valid payment credentials.'),
            'invalid_api_key' => (string) __('The payment credential is invalid. Authorize the connection again.'),
            'unauthorized' => (string) __('Payment credentials were rejected. Reconnect TLY Pay to authorize this Website again.'),
            'forbidden' => (string) __('Payment permissions are missing. Reconnect TLY Pay and approve the requested permissions.'),
            'store_inactive' => (string) __('Your store is inactive in TLY Pay. Activate it in your account, then reload this page.'),
            'store_identity_mismatch' => (string) __('This authorization belongs to a different TLY Pay store than the one connected to this Website. Disconnect TLY Pay before connecting a different store. The previous configuration was kept.'),
            'store_view_unavailable' => (string) __('The default Store View of this Website is disabled or has no valid default currency. Enable it, then reload this page.'),
            'webhook_endpoint_id_required' => (string) __('The payment notification connection is incomplete. Authorize the connection again.'),
            'webhook_endpoint_mismatch' => (string) __('The payment notification endpoint for this Website was not found in TLY Pay. Reconnect TLY Pay to restore it.'),
            'webhook_secret_invalid' => (string) __('Payment notification credentials have changed. Reconnect TLY Pay to synchronize them.'),
            'webhook_endpoint_inactive' => (string) __('Payment notifications are paused. Refresh the connection status. If notifications stay paused, reconnect TLY Pay.'),
            'reconcile_waiting' => (string) __('TLY Pay asked this store to wait before checking this payment again. Try again in a few minutes.'),
            'invalid_webhook_endpoint_id', 'duplicate_webhook_secret', 'invalid_webhook_binding',
            'invalid_webhook_secret', 'invalid_store_context', 'invalid_webhook_response',
            'invalid_response' => $invalid,
            'https_required' => (string) __('TLY Pay must reach your store over public HTTPS to send payment notifications, so local or IP addresses such as http://127.0.0.1 cannot be connected. Set the Secure Base URL and Secure Base Link URL of the default Store View to a public https:// URL, then connect again.'),
            'webhook_route_invalid' => (string) __('The payment notification URL of this Website is invalid. Reconnect TLY Pay.'),
            'webhook_url_changed' => (string) __('The URL of the default Store View changed after the connection, so payment notifications cannot be delivered. Reconnect TLY Pay to register the current URL.'),
            'webhook_host_mismatch' => (string) __('The Secure Base Link URL and Secure Base URL of the default Store View use different hosts, so payment notifications cannot be delivered. Use the same host for both under Base URLs (Secure), then connect again.'),
            'unavailable' => (string) __('TLY Pay is temporarily unavailable. Your credentials are saved. Reload this page to check again.'),
            'upstream_unavailable' => (string) __('Your Magento server could not reach TLY Pay at %1. Check that the hosting firewall allows outbound HTTPS and that the server certificates are current, then try again. The previous configuration was kept.',
                (string) parse_url($this->site->release()?->apiOrigin ?? '', PHP_URL_HOST)),
            'persistence_failed' => (string) __('Magento could not save the configuration. Try again; the previous configuration was kept.'),
            default => (string) __('TLY Pay could not validate the connection. Reload this page to check again. If the problem continues, reconnect TLY Pay.'),
        };
    }
}
