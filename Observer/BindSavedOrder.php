<?php

declare(strict_types=1);

namespace TlyPay\Payment\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use TlyPay\Payment\Model\FiatAmount;
use TlyPay\Payment\Model\OrderAssociation;
use TlyPay\Payment\Model\PaymentIntentRepository;
use RuntimeException;

/** Binds the saved Order only after Magento assigns its canonical Order ID. */
class BindSavedOrder implements ObserverInterface
{
    private const METHOD_CODE = 'tly_pay';

    public function __construct(
        private readonly StoreManagerInterface $stores,
        private readonly PaymentIntentRepository $intents
    ) {
    }

    public function execute(Observer $observer): void
    {
        $order = $observer->getEvent()->getOrder();
        if (!$order instanceof Order) {
            return;
        }
        $payment = $order->getPayment();
        if (!$payment instanceof Payment || $payment->getMethod() !== self::METHOD_CODE) {
            return;
        }
        $quoteId = (int) $order->getQuoteId();
        $storeViewId = (int) $order->getStoreId();
        $orderId = (int) $order->getId();
        $reservedOrderId = $order->getIncrementId();
        $paymentId = $payment->getLastTransId();
        $currency = $order->getOrderCurrencyCode();
        if ($quoteId < 1 || $storeViewId < 1 || $orderId < 1
            || !is_string($reservedOrderId) || !is_string($paymentId)
            || !is_string($currency)) {
            throw new RuntimeException('Saved Magento Order has no Payment identity');
        }
        $store = $this->stores->getStore($storeViewId);
        if (!$store instanceof Store || (int) $store->getId() !== $storeViewId) {
            throw new RuntimeException('Saved Magento Order Store View is unavailable');
        }
        $websiteId = (int) $store->getWebsiteId();
        $saved = $this->intents->getByPaymentId($websiteId, $paymentId);
        if ($saved === null) {
            throw new RuntimeException('Saved Magento Order has no Quote Payment intent');
        }
        $total = $order->getGrandTotal();
        if (!is_int($total) && !is_float($total) && !is_string($total)) {
            throw new RuntimeException('Saved Magento Order total is invalid');
        }
        $amountRaw = FiatAmount::fromOrderTotal($total, $saved['source_decimals']);
        $this->intents->bindOrder(new OrderAssociation($websiteId, $storeViewId, $quoteId,
            $orderId, $reservedOrderId, $paymentId, $currency, $amountRaw));
    }
}
