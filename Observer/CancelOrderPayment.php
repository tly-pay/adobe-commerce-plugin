<?php

declare(strict_types=1);

namespace TlyPay\Payment\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment;
use Magento\Sales\Model\ResourceModel\Order as OrderResource;
use TlyPay\Payment\Model\OrderPaymentCancellation;
use TlyPay\Payment\Model\PaymentSynchronizer;

/**
 * A cancelled order must not stay payable: once Magento has committed the cancellation
 * (`order_cancel_after`, then the order save), its open TLY Pay Payment is cancelled (see
 * `OrderPaymentCancellation`). A rolled-back cancellation cancels nothing.
 */
class CancelOrderPayment implements ObserverInterface
{
    public function __construct(
        private readonly OrderResource $orderResource,
        private readonly OrderPaymentCancellation $cancellation
    ) {
    }

    public function execute(Observer $observer): void
    {
        $order = $observer->getEvent()->getOrder();
        if (!$order instanceof Order || !$order->getPayment() instanceof Payment
            || $order->getPayment()->getMethod() !== PaymentSynchronizer::METHOD_CODE) {
            return;
        }
        $orderId = (int) $order->getId();
        if ($orderId < 1) {
            return;
        }
        $this->orderResource->addCommitCallback(function () use ($orderId): void {
            $this->cancellation->cancelForOrder($orderId);
        });
    }
}
