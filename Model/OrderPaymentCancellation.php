<?php

declare(strict_types=1);

namespace TlyPay\Payment\Model;

use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Cancels the open TLY Pay Payment of an order cancelled in Magento, so the order does not stay
 * payable, and applies the result through the existing sync.
 *
 * A Payment that received funds or is closed is left as it is and its status applied; a 409 (the
 * Payment left `open` meanwhile) is not an error. A Payment of another TLY Pay Store than the
 * Website's connection waits for that Store, and one waiting for `Retry-After` waits too. Failures
 * are logged and never undo the cancellation: the recovery cron tries again while the order stays
 * cancelled and the Payment open, and the merchant can still cancel the Payment in TLY Pay.
 */
class OrderPaymentCancellation
{
    public function __construct(
        private readonly PaymentIntentRepository $intents,
        private readonly PaymentAuthorityService $authority,
        private readonly PaymentSynchronizer $synchronizer,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * @return string|null The Payment status that was found or set (`conflict` for a 409), or null
     *     when the order has no TLY Pay Payment, it waits, or the attempt failed.
     */
    public function cancelForOrder(int $orderId): ?string
    {
        try {
            $association = $this->intents->getByOrderId($orderId);
            if ($association === null || $association['payment_id'] === null
                || $this->intents->waiting($association, time())) {
                return null;
            }
            try {
                $api = $this->authority->client($association);
            } catch (ConnectionError) {
                // Waiting for the Store that created the Payment is not a failure.
                return null;
            }
            $payment = $this->authority->read($association, null, 0);
            if ($payment['status'] !== 'open') {
                $this->synchronizer->apply($association, $payment);
                return $payment['status'];
            }
            try {
                $status = $api->cancelPayment($association['payment_id'])['status'];
            } catch (ApiError $err) {
                if ($err->httpStatus !== 409) {
                    throw $this->authority->failed($association, $err);
                }
                $status = 'conflict';
            }
        } catch (Throwable $e) {
            $this->logger->warning('TLY Pay Payment of a cancelled order was not cancelled', [
                'order_id' => $orderId, 'reason' => self::reason($e),
            ]);
            return null;
        }
        try {
            $this->synchronizer->synchronize($association);
        } catch (Throwable $e) {
            // The notification and the recovery cron apply the new status later.
            $this->logger->warning('TLY Pay Payment of a cancelled order was cancelled but its status is not applied yet', [
                'order_id' => $orderId, 'reason' => self::reason($e),
            ]);
        }
        return $status;
    }

    private static function reason(Throwable $e): string
    {
        return $e instanceof ApiError || $e instanceof ConnectionError ? $e->publicCode : $e::class;
    }
}
