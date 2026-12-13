<?php

declare(strict_types=1);

namespace TlyPay\Payment\Model;

use Magento\Framework\App\ResourceConnection;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Processes stored Webhook Events: reads the authoritative Payment for the signed version and
 * applies it to the Magento order.
 *
 * The Webhook route processes an Event right after storing it and answers `204` once it is done;
 * a failure that may pass (TLY Pay unreachable, a newer version not visible yet, the order not
 * bound yet, a lock timeout) keeps it pending with a retry time and answers `503`, so both TLY Pay
 * and the recovery cron retry it. A definitive mismatch finishes it as `manual_review`.
 *
 * An Event whose Payment waits for `Retry-After` or for the Store that created it (the Website is
 * disconnected, connected to another Store, or its API Key is rejected) is postponed until then
 * without counting a retry, and is never sent to manual review for that.
 */
class WebhookProcessor
{
    public const PENDING = 'pending';
    public const DONE = 'done';

    public function __construct(
        private readonly ResourceConnection $resources,
        private readonly PaymentIntentRepository $intents,
        private readonly PaymentSynchronizer $synchronizer,
        private readonly LoggerInterface $logger
    ) {
    }

    /** Processes the stored Event of one Endpoint delivery; true once it no longer needs a retry. */
    public function processDelivery(string $selector, string $eventId, int $now): bool
    {
        $row = $this->db()->fetchRow('SELECT * FROM `' . $this->table() . '` '
            . 'WHERE `endpoint_selector` = :selector AND `event_id` = :event_id',
            ['selector' => $selector, 'event_id' => $eventId]);
        return $row !== false && $this->process($row, $now);
    }

    /** Processes pending Events whose retry time has come, oldest first. */
    public function processDue(int $now, int $limit): void
    {
        foreach ($this->db()->fetchAll('SELECT * FROM `' . $this->table() . '` WHERE `processing_state` = :pending '
            . 'AND (`next_retry_at` IS NULL OR `next_retry_at` <= :now) ORDER BY `entity_id` LIMIT ' . max(1, min($limit, 100)),
            ['pending' => self::PENDING, 'now' => gmdate('Y-m-d H:i:s', $now)]) as $row) {
            $this->process($row, $now);
        }
    }

    /**
     * The notifications of one Payment association, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function history(int $associationId): array
    {
        return $this->db()->fetchAll('SELECT `event_id`, `signed_status`, `signed_version`, `processing_state`, '
            . '`retry_count`, `outcome`, `diag_code`, `created_at`, `updated_at` FROM `' . $this->table() . '` '
            . 'WHERE `payment_assoc_id` = :id ORDER BY `entity_id` DESC LIMIT 50', ['id' => $associationId]);
    }

    /** The number of Events of a Website that are waiting for a retry. */
    public function pendingCount(int $websiteId): int
    {
        return (int) $this->db()->fetchOne('SELECT COUNT(*) FROM `' . $this->table() . '` '
            . 'WHERE `website_id` = :website_id AND `processing_state` = :pending',
            ['website_id' => $websiteId, 'pending' => self::PENDING]);
    }

    /** @param array<string, mixed> $row */
    private function process(array $row, int $now): bool
    {
        if ($row['processing_state'] !== self::PENDING) {
            return true;
        }
        try {
            $association = $this->intents->getById((int) $row['payment_assoc_id'])
                ?? throw new ConnectionError('payment_association_missing');
            $until = $this->intents->waitingUntil($association, $now);
            if ($until !== null) {
                $this->postpone($row, $until, 'waiting', $now);
                return false;
            }
            $outcome = $this->synchronizer->synchronize($association, (string) $row['signed_status'],
                (int) $row['signed_version']);
        } catch (Throwable $e) {
            $code = $e instanceof ConnectionError || $e instanceof ApiError ? $e->publicCode : 'processing_failed';
            if (($e instanceof ConnectionError || $e instanceof ApiError) && $e->retryable
                && $e->retryAfterSecs !== null) {
                // Waiting for the Store or for Retry-After is not a failed attempt.
                $this->postpone($row, $now + $e->retryAfterSecs, $code, $now);
                return false;
            }
            if (($e instanceof ConnectionError || $e instanceof ApiError) && !$e->retryable) {
                $this->logger->error('TLY Pay Webhook Event needs manual review', [
                    'event_id' => $row['event_id'], 'reason' => $code,
                ]);
                $this->finish($row, 'manual_review', $code);
                return true;
            }
            $delay = Release::current()?->paymentRecoveryDelaySecs ?? 300;
            $this->db()->query('UPDATE `' . $this->table() . '` SET `retry_count` = `retry_count` + 1, '
                . '`next_retry_at` = :next, `diag_code` = :code, `updated_at` = :now WHERE `entity_id` = :id '
                . 'AND `processing_state` = :pending', [
                    'next' => gmdate('Y-m-d H:i:s', $now + $delay), 'code' => $code,
                    'now' => gmdate('Y-m-d H:i:s', $now), 'id' => $row['entity_id'], 'pending' => self::PENDING,
                ]);
            return false;
        }
        $this->finish($row, $outcome, null);
        return true;
    }

    /** @param array<string, mixed> $row */
    private function postpone(array $row, int $until, string $code, int $now): void
    {
        $this->db()->query('UPDATE `' . $this->table() . '` SET `next_retry_at` = :next, `diag_code` = :code, '
            . '`updated_at` = :now WHERE `entity_id` = :id AND `processing_state` = :pending', [
                'next' => gmdate('Y-m-d H:i:s', $until), 'code' => $code,
                'now' => gmdate('Y-m-d H:i:s', $now), 'id' => $row['entity_id'], 'pending' => self::PENDING,
            ]);
    }

    /** @param array<string, mixed> $row */
    private function finish(array $row, string $outcome, ?string $code): void
    {
        $this->db()->query('UPDATE `' . $this->table() . '` SET `processing_state` = :done, `outcome` = :outcome, '
            . '`diag_code` = :code, `next_retry_at` = NULL, `updated_at` = :now WHERE `entity_id` = :id', [
                'done' => self::DONE, 'outcome' => $outcome, 'code' => $code,
                'now' => gmdate('Y-m-d H:i:s'), 'id' => $row['entity_id'],
            ]);
    }

    private function db()
    {
        return $this->resources->getConnection();
    }

    private function table(): string
    {
        return $this->resources->getTableName('tly_pay_webhook_event');
    }
}
