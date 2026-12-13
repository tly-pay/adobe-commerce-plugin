<?php

declare(strict_types=1);

namespace TlyPay\Payment\Gateway;

use Magento\Payment\Gateway\Config\ValueHandlerInterface;
use TlyPay\Payment\Model\Checkout\PaymentMethodView;

/**
 * The method title wherever Magento asks the payment method for it (checkout, orders, emails): the
 * title the merchant set for the Website of the Store View, or the translated default "Crypto
 * payment", without a brand.
 */
class TitleHandler implements ValueHandlerInterface
{
    public function __construct(private readonly PaymentMethodView $view)
    {
    }

    public function handle(array $subject, $storeId = null): string
    {
        return $this->view->title($storeId === null ? null : (int) $storeId);
    }
}
