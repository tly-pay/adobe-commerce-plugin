<?php

declare(strict_types=1);

namespace TlyPay\Payment\Gateway;

use Magento\Payment\Gateway\Data\PaymentDataObjectInterface;
use Magento\Payment\Gateway\Request\BuilderInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment;
use RuntimeException;

/** Reads the reserved order identity before Magento saves the Order. */
class InitializeRequestBuilder implements BuilderInterface
{
    public function build(array $buildSubject): array
    {
        $data = $buildSubject['payment'] ?? null;
        if (!$data instanceof PaymentDataObjectInterface
            || !$data->getPayment() instanceof Payment) {
            throw new RuntimeException('Magento Order Payment is unavailable');
        }
        $order = $data->getPayment()->getOrder();
        if (!$order instanceof Order) {
            throw new RuntimeException('Magento Order is unavailable');
        }
        $storeViewId = (int) $order->getStoreId();
        $quoteId = (int) $order->getQuoteId();
        $reservedOrderId = $order->getIncrementId();
        $currency = $order->getOrderCurrencyCode();
        $total = $order->getGrandTotal();
        if ($storeViewId < 1 || $quoteId < 1
            || !is_string($reservedOrderId) || $reservedOrderId === ''
            || !is_string($currency) || preg_match('/\A[A-Z]{3}\z/D', $currency) !== 1
            || (!is_int($total) && !is_float($total) && !is_string($total))) {
            throw new RuntimeException('Magento Order is not ready for payment');
        }
        return [
            'store_view_id' => $storeViewId,
            'quote_id' => $quoteId,
            'reserved_order_id' => $reservedOrderId,
            'currency' => $currency,
            'total' => $total,
        ];
    }
}
