<?php

declare(strict_types=1);

namespace TlyPay\Payment\Cron;

use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Psr\Log\LoggerInterface;
use Throwable;
use TlyPay\Payment\Model\OrderPaymentCancellation;
use TlyPay\Payment\Model\PaymentCreationService;
use TlyPay\Payment\Model\PaymentIntentRepository;
use TlyPay\Payment\Model\PaymentSynchronizer;
use TlyPay\Payment\Model\Release;
use TlyPay\Payment\Model\WebhookProcessor;

/**
 * Completes what a request could not, once the packaged Payment recovery delay has passed: replays
 * Payment creations whose response was lost, retries stored notifications, and reconciles orders
 * whose Payment can still change, so an order updates even when notifications do not arrive. A
 * closed Payment is still checked for late funds for seven days, and the open Payment of an order
 * cancelled in Magento is cancelled again until TLY Pay confirms it. Intents waiting for
 * `Retry-After` or their Store are skipped.
 */
class RecoverPayments
{
    private const BATCH = 20;

    public function __construct(
        private readonly PaymentIntentRepository $intents,
        private readonly PaymentCreationService $creation,
        private readonly WebhookProcessor $processor,
        private readonly PaymentSynchronizer $synchronizer,
        private readonly OrderPaymentCancellation $cancellation,
        private readonly OrderRepositoryInterface $orders,
        private readonly LoggerInterface $logger
    ) {
    }

    public function execute(): void
    {
        $release = Release::current();
        if ($release === null) {
            return;
        }
        $now = time();
        $before = gmdate('Y-m-d H:i:s', $now - $release->paymentRecoveryDelaySecs);
        foreach ($this->intents->dueCreating($before, self::BATCH, $now) as $saved) {
            $this->attempt(fn() => $this->creation->recover($saved), (int) $saved['entity_id']);
        }
        $this->attempt(fn() => $this->processor->processDue($now, self::BATCH * 2), 0);
        foreach ($this->intents->pollDue($now, $release->paymentRecoveryDelaySecs, self::BATCH) as $association) {
            $this->attempt(function () use ($association): void {
                if (in_array($association['status'], [null, 'open'], true)
                    && $this->orders->get($association['order_id'])->getState() === Order::STATE_CANCELED) {
                    $this->cancellation->cancelForOrder($association['order_id']);
                    return;
                }
                $this->synchronizer->synchronize($association);
            }, (int) $association['entity_id']);
        }
    }

    private function attempt(callable $step, int $associationId): void
    {
        try {
            $step();
        } catch (Throwable $e) {
            $this->logger->warning('TLY Pay Payment recovery step did not complete', [
                'association_id' => $associationId, 'exception' => $e::class,
            ]);
        }
    }
}
