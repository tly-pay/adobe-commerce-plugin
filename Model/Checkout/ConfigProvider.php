<?php

declare(strict_types=1);

namespace TlyPay\Payment\Model\Checkout;

use Magento\Checkout\Model\ConfigProviderInterface;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\UrlInterface;

/** Supplies `window.checkoutConfig.payment.tly_pay` to the Luma checkout renderer. */
class ConfigProvider implements ConfigProviderInterface
{
    public function __construct(
        private readonly PaymentMethodView $view,
        private readonly UrlInterface $urls,
        private readonly FormKey $formKey
    ) {
    }

    public function getConfig(): array
    {
        $view = $this->view->forCurrentStore();
        if ($view === []) {
            return [];
        }
        return ['payment' => [PaymentMethodView::METHOD_CODE => $view + [
            'currentUrl' => $this->urls->getUrl('tlypay/payment/current', ['_secure' => true]),
            'startUrl' => $this->urls->getUrl('tlypay/payment/start', ['_secure' => true]),
            'successUrl' => $this->urls->getUrl('checkout/onepage/success', ['_secure' => true]),
            'formKey' => $this->formKey->getFormKey(),
        ]]];
    }
}
