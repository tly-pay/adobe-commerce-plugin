<?php

declare(strict_types=1);

namespace TlyPay\Payment\Gateway;

use Magento\Payment\Gateway\Config\ValueHandlerInterface;
use Magento\Payment\Gateway\ConfigInterface;
use TlyPay\Payment\Model\Checkout\PaymentMethodView;

/**
 * The `active` value of the payment method: the merchant's Enabled switch and a Website connection
 * that is ready for Payments in the Store View currency. A connected Store without a verified
 * wallet, an incomplete installation or a definitively rejected connection hides the method.
 */
class ActiveHandler implements ValueHandlerInterface
{
    public function __construct(
        private readonly ConfigInterface $config,
        private readonly PaymentMethodView $view
    ) {
    }

    public function handle(array $subject, $storeId = null): bool
    {
        $id = $storeId === null ? null : (int) $storeId;
        return (bool) $this->config->getValue('active', $id) && $this->view->available($id);
    }
}
