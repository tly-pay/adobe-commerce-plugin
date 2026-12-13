<?php

declare(strict_types=1);

namespace TlyPay\Payment\Block\Checkout;

use Magento\Framework\View\Element\AbstractBlock;
use Magento\Framework\View\Element\Context;
use TlyPay\Payment\Model\Checkout\PaymentMethodView;
use TlyPay\Payment\Model\CheckoutMode;
use TlyPay\Payment\Model\WidgetCspCollector;

/**
 * Lets the checkout page run the Widget it preloads in embedded mode: while crypto payment is offered
 * there, WidgetCspCollector adds the sources of WidgetCsp, with the Checkout Origin of the
 * installation's site, to this response's CSP. Renders nothing.
 */
class WidgetPolicy extends AbstractBlock
{
    public function __construct(
        Context $context,
        private readonly WidgetCspCollector $policies,
        private readonly PaymentMethodView $view,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    protected function _toHtml(): string
    {
        if (($this->view->forCurrentStore()['mode'] ?? null) === CheckoutMode::EMBEDDED) {
            $this->policies->allowWidget();
        }
        return '';
    }
}
