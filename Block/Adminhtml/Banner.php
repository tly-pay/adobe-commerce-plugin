<?php

declare(strict_types=1);

namespace TlyPay\Payment\Block\Adminhtml;

use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use Magento\Store\Model\StoreManagerInterface;
use TlyPay\Payment\Model\ConnectionRepository;

/** The Dashboard onboarding banner, shown until a Website is connected to TLY Pay. */
class Banner extends Template
{
    public function __construct(
        Context $context,
        private readonly ConnectionRepository $repository,
        private readonly StoreManagerInterface $stores,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function isVisible(): bool
    {
        return $this->repository->websiteIds() === [];
    }

    public function getLogoUrl(): string
    {
        return $this->getViewFileUrl('TlyPay_Payment::images/tly-pay-mark.svg');
    }

    public function getConnectScriptUrl(): string
    {
        return $this->getViewFileUrl('TlyPay_Payment::js/admin-connect.js');
    }

    public function getSettingsUrl(): string
    {
        return $this->getUrl('tlypay/index/settings', ['_query' => ['website' => $this->websiteId()]]);
    }

    /** The full-page start, which the connection script opens in a popup instead. */
    public function getStartUrl(): string
    {
        return $this->getUrl('tlypay/connect/start', ['_query' => ['website' => $this->websiteId()]]);
    }

    public function getConnectConfig(): string
    {
        return (string) json_encode([
            'connectUrl' => $this->getUrl('tlypay/connect/start',
                ['_query' => ['website' => $this->websiteId(), 'popup' => '1']]),
            'settingsUrl' => $this->getSettingsUrl(),
            'windowName' => Page::WINDOW_NAME,
            'features' => 'popup,width=520,height=720',
            'channel' => Page::CHANNEL,
            'storageKey' => Page::STORAGE_KEY,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    private function websiteId(): int
    {
        return (int) $this->stores->getDefaultStoreView()?->getWebsiteId();
    }

    protected function _toHtml(): string
    {
        return $this->isVisible() ? parent::_toHtml() : '';
    }
}
