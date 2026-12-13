<?php

declare(strict_types=1);

namespace TlyPay\Payment\Block\Payment;

use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\View\Element\Template;
use Magento\Framework\View\Element\Template\Context;
use RuntimeException;
use TlyPay\Payment\Model\Checkout\PaymentMethodView;
use TlyPay\Payment\Model\Release;
use TlyPay\Payment\Model\SiteMode;

/** Supplies only release Widget settings and same-origin lookup and retry URLs to the page. */
class Launch extends Template
{
    public function __construct(
        Context $context,
        private readonly FormKey $formKey,
        private readonly SiteMode $site,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function getWidgetScript(): string
    {
        return $this->release()->widgetScriptUrl();
    }

    public function getActionTimeoutMs(): int
    {
        return $this->release()->widgetActionTimeoutSecs * 1000;
    }

    public function getLookupUrl(): string
    {
        return $this->getUrl('tlypay/payment/lookup', ['_secure' => true]);
    }

    public function getFormKeyValue(): string
    {
        return $this->formKey->getFormKey();
    }

    /** Start reissues a fragment token for the same checkout Session Order. */
    public function getStartUrl(): string
    {
        return $this->getUrl('tlypay/payment/start', ['_secure' => true]);
    }

    /** The order success page, after a paid Widget close. */
    public function getSuccessUrl(): string
    {
        return $this->getUrl('checkout/onepage/success', ['_secure' => true]);
    }

    public function getHomeUrl(): string
    {
        return $this->getUrl('', ['_secure' => true]);
    }

    /** Start sets this flag when its checkout Session no longer has a payable Order. */
    /** @return array<string, string> The guidance for Payments that cannot be continued, as checkout shows it. */
    public function getClosedNotices(): array
    {
        return PaymentMethodView::closedNotices();
    }

    public function isUnavailable(): bool
    {
        return $this->getRequest()->getParam('unavailable') === '1';
    }

    private function release(): Release
    {
        return $this->site->release() ?? throw new RuntimeException('Magento Widget release is unavailable');
    }
}
