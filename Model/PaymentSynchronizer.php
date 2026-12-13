<?php

declare(strict_types=1);

namespace TlyPay\Payment\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment;
use Throwable;

/**
 * Applies the authoritative Payment status to its Magento order.
 *
 * The association row is locked and only a newer status version is applied, in the same database
 * transaction as the order save, so concurrent deliveries apply each version once. Effects use
 * Magento's own APIs: paid and overpaid register the capture notification (invoice, processing);
 * partially paid and review required hold an unpaid order in payment review; expired and cancelled
 * cancel an unpaid order. A paid order is never cancelled or moved back; each change adds an order
 * comment.
 *
 * A status that would need a person to decide is recorded with the manual review mark and an
 * order comment, and the order itself is left unchanged: funds or review after the Payment closed,
 * after an earlier review or on a cancelled order; a close after funds; funds on an order already
 * paid otherwise; an order whose total or currency no longer matches the Payment; a second funded
 * attempt of the same Quote; and every later status of a Payment already held for review. A late
 * status of an attempt that no order took and that closed without funds is recorded the same way.
 */
class PaymentSynchronizer
{
    public const METHOD_CODE = 'tly_pay';
    private const FUNDS = ['partially_paid', 'paid', 'overpaid'];
    private const CLOSED = ['expired', 'cancelled'];

    public function __construct(
        private readonly ResourceConnection $resources,
        private readonly PaymentIntentRepository $intents,
        private readonly PaymentAuthorityService $authority,
        private readonly OrderRepositoryInterface $orders
    ) {
    }

    /**
     * Reads the authoritative Payment and applies it.
     *
     * @param array<string, mixed> $association
     * @return 'applied'|'current'|'manual_review'
     */
    public function synchronize(array $association, ?string $signedStatus = null, int $signedVersion = 0): string
    {
        return $this->apply($association, $this->authority->read($association, $signedStatus, $signedVersion));
    }

    /**
     * @param array<string, mixed> $association
     * @param array<string, mixed> $payment Authoritative Payment of the association.
     * @return 'applied'|'current'|'manual_review'
     */
    public function apply(array $association, array $payment): string
    {
        $status = $payment['status'];
        $version = $payment['status_version'];
        $db = $this->resources->getConnection();
        $db->beginTransaction();
        try {
            $stored = $this->intents->lockState($association['entity_id']);
            $expiry = $version === $stored['status_version'] && $stored['status'] === 'open' && $status === 'expired';
            if ($version < $stored['status_version'] || ($version === $stored['status_version'] && !$expiry)) {
                $db->commit();
                return 'current';
            }
            if ($stored['order_id'] === null) {
                if ($stored['status'] === null) {
                    // The order is bound right after Magento saves it; a notification can arrive first.
                    throw new ConnectionError('payment_order_pending', true);
                }
                // A retired attempt: no order took it. Funds on it need a person.
                $review = !in_array($status, self::CLOSED, true);
                $this->intents->recordStatus($association['entity_id'], $status, $version, $review);
                $db->commit();
                return $review ? 'manual_review' : 'applied';
            }
            $order = $this->orders->get($stored['order_id']);
            if (!$order instanceof Order || !$order->getPayment() instanceof Payment
                || $order->getPayment()->getMethod() !== self::METHOD_CODE
                || $order->getIncrementId() !== $association['reserved_order_id']) {
                throw new ConnectionError('payment_order_mismatch');
            }
            if ($this->held($association, $stored, $order, $status)) {
                $order->addCommentToStatusHistory(__('TLY Pay reports the payment as %1, which needs a manual review. Check the payment, order total and currency before fulfilling this order. The order was left unchanged.', $status));
                $this->orders->save($order);
                $this->intents->recordStatus($association['entity_id'], $status, $version, true);
                $db->commit();
                return 'manual_review';
            }
            $this->transition($order, $status, $association['payment_id']);
            $this->orders->save($order);
            $this->intents->recordStatus($association['entity_id'], $status, $version);
            $db->commit();
        } catch (Throwable $e) {
            $db->rollBack();
            throw $e;
        }
        return 'applied';
    }

    /**
     * Whether the status needs a person instead of an automatic order change; see the class
     * description.
     *
     * @param array<string, mixed> $association
     * @param array{status: string|null, manual_review: bool} $stored
     */
    private function held(array $association, array $stored, Order $order, string $status): bool
    {
        $previous = $stored['status'];
        $funds = in_array($status, [...self::FUNDS, 'review_required'], true);
        if ($stored['manual_review']
            || (in_array($status, self::CLOSED, true) && in_array($previous, [...self::FUNDS, 'review_required'], true))) {
            return true;
        }
        if (!$funds) {
            return false;
        }
        $paid = (float) $order->getBaseTotalDue() <= 0;
        return in_array($previous, [...self::CLOSED, 'review_required'], true)
            || $order->getState() === Order::STATE_CANCELED
            || ($paid && !in_array($previous, ['paid', 'overpaid'], true))
            || !$this->matchesOrder($association, $order)
            || $this->intents->otherFunded($association);
    }

    /** @param array<string, mixed> $association */
    private function matchesOrder(array $association, Order $order): bool
    {
        $total = $order->getGrandTotal();
        try {
            $amount = is_int($total) || is_float($total) || is_string($total)
                ? FiatAmount::fromOrderTotal($total, $association['source_decimals']) : null;
        } catch (\InvalidArgumentException) {
            $amount = null;
        }
        return $amount === $association['source_amount']
            && $order->getOrderCurrencyCode() === $association['source_currency'];
    }

    private function transition(Order $order, string $status, string $paymentId): void
    {
        $unpaid = (float) $order->getBaseTotalDue() > 0;
        $cancelled = $order->getState() === Order::STATE_CANCELED;
        switch ($status) {
            case 'paid':
            case 'overpaid':
                if ($unpaid && !$cancelled) {
                    if ($order->getState() === Order::STATE_PAYMENT_REVIEW) {
                        // Magento invoices no order in payment review; the capture moves it to processing.
                        $order->setState(Order::STATE_PENDING_PAYMENT);
                        $order->setStatus($order->getConfig()->getStateDefaultStatus(Order::STATE_PENDING_PAYMENT));
                    }
                    $payment = $order->getPayment();
                    $payment->setIsTransactionPending(false);
                    $payment->setTransactionId($paymentId);
                    $payment->setIsTransactionClosed(true);
                    $payment->registerCaptureNotification($order->getBaseGrandTotal(), true);
                    $order->addCommentToStatusHistory(__('TLY Pay confirmed the payment %1.', $paymentId));
                }
                if ($status === 'overpaid') {
                    $order->addCommentToStatusHistory(__('TLY Pay reports an overpayment. Review the Payment in TLY Pay.'));
                }
                return;
            case 'partially_paid':
            case 'review_required':
                if ($unpaid && !$cancelled && $order->getState() !== Order::STATE_PAYMENT_REVIEW) {
                    $order->setState(Order::STATE_PAYMENT_REVIEW);
                    $order->setStatus($order->getConfig()->getStateDefaultStatus(Order::STATE_PAYMENT_REVIEW));
                }
                $order->addCommentToStatusHistory(match (true) {
                    $status === 'partially_paid' => __('TLY Pay received a partial payment. Fulfillment stays on hold until the payment completes.'),
                    $unpaid => __('TLY Pay requires review before fulfillment.'),
                    default => __('TLY Pay requires review. The paid order status was kept.'),
                });
                return;
            case 'expired':
            case 'cancelled':
                if ($unpaid && $order->canCancel()) {
                    $order->registerCancellation((string) __('TLY Pay reports that the unpaid Payment is no longer payable.'));
                }
                return;
            default:
                return;
        }
    }
}
