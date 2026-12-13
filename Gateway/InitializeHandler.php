<?php

declare(strict_types=1);

namespace TlyPay\Payment\Gateway;

use Magento\Framework\DataObject;
use Magento\Payment\Gateway\Data\PaymentDataObjectInterface;
use Magento\Payment\Gateway\Response\HandlerInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment;
use RuntimeException;

/** Records the public Payment ID and keeps the new Order awaiting payment. */
class InitializeHandler implements HandlerInterface
{
    public function handle(array $handlingSubject, array $response): void
    {
        $data = $handlingSubject['payment'] ?? null;
        $state = $handlingSubject['stateObject'] ?? null;
        $paymentId = $response['payment_id'] ?? null;
        if (!$data instanceof PaymentDataObjectInterface
            || !$data->getPayment() instanceof Payment
            || !$state instanceof DataObject
            || !is_string($paymentId)
            || preg_match('/\Ac[0-9a-z]{20}o\z/D', $paymentId) !== 1) {
            throw new RuntimeException('Magento Payment response is unavailable');
        }
        $payment = $data->getPayment();
        $currentId = $payment->getTransactionId();
        $lastId = $payment->getLastTransId();
        if (($currentId !== null && $currentId !== '' && $currentId !== $paymentId)
            || ($lastId !== null && $lastId !== '' && $lastId !== $paymentId)) {
            throw new RuntimeException('Magento Payment identity changed');
        }
        $payment->setTransactionId($paymentId);
        $payment->setLastTransId($paymentId);
        $payment->setIsTransactionPending(true);
        $state->setData('state', Order::STATE_PENDING_PAYMENT);
    }
}
