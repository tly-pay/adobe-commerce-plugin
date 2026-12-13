<?php

declare(strict_types=1);

namespace TlyPay\Payment\Model;

use Magento\Framework\App\ResourceConnection;
use RuntimeException;

/**
 * Keeps the durable Payment creation intents of Magento Quotes and binds their public Payment IDs.
 *
 * An intent is committed before `POST /v1/payments` with a random Idempotency-Key and the exact
 * request fields, including the Website `client_ref`, so the same request can always be replayed.
 * It stays `creating` until a create response binds its Payment ID (`bound`) or TLY Pay
 * definitively rejects it (`failed`). A Quote has one live Payment: a retry with the same request
 * reuses its intent. A failed intent, which has no Payment, lets the Quote reserve its next attempt;
 * so does a Payment that no order took and that closed without funds (retired: `expired` or
 * `cancelled` without an order). A changed request of a bound intent without an order is reported
 * as `PaymentIntentChanged`, so its Payment is cancelled first; any other changed request fails
 * closed.
 *
 * `retry_after` holds every automatic request of an intent after a `Retry-After` answer or while
 * its Store is unavailable; `next_poll_at` spaces the status checks of bound orders, and
 * `manual_review` marks a Payment whose status was recorded without changing its order.
 */
final readonly class PaymentIntentRepository
{
    public const CREATING = 'creating';
    public const BOUND = 'bound';
    public const FAILED = 'failed';
    /** How long a closed Payment is still checked for late funds after its last status change. */
    public const LATE_FUNDS_SECS = 7 * 86400;

    public function __construct(private ResourceConnection $resources)
    {
    }

    /** @return array<string, mixed> */
    public function reserve(PaymentIntent $intent, string $clientRef): array
    {
        if (preg_match(ClientRefRepository::PATTERN, $clientRef) !== 1) {
            throw new RuntimeException('Invalid Website client_ref');
        }
        $saved = $this->reusable($intent, $clientRef);
        if ($saved !== null) {
            return $saved;
        }
        $db = $this->resources->getConnection();
        $table = $this->resources->getTableName('tly_pay_payment');
        $attempt = 1 + (int) $db->fetchOne('SELECT COALESCE(MAX(`attempt`), 0) FROM `' . $table . '` '
            . 'WHERE `website_id` = :website_id AND `quote_id` = :quote_id', [
                'website_id' => $intent->websiteId, 'quote_id' => $intent->quoteId,
            ]);
        try {
            $db->insert($table, [
                'website_id' => $intent->websiteId,
                'store_view_id' => $intent->storeViewId,
                'quote_id' => $intent->quoteId,
                'attempt' => $attempt,
                'tly_store_id' => $intent->store->storeId,
                'reserved_order_id' => $intent->reservedOrderId,
                'idempotency_key' => bin2hex(random_bytes(16)),
                'request_hash' => $intent->requestHash,
                'source_amount' => $intent->amountRaw,
                'source_currency' => $intent->store->sourceCurrency,
                'source_decimals' => $intent->store->sourceDecimals,
                'checkout_origin' => $intent->checkoutOrigin,
                'return_url' => $intent->returnUrl,
                'client_ref' => $clientRef,
                'status_version' => 0,
                'recovery_state' => self::CREATING,
                'created_at' => gmdate('Y-m-d H:i:s'),
            ]);
        } catch (\Exception $e) {
            // A concurrent checkout of the same Quote request inserted its intent first.
            return $this->reusable($intent, $clientRef) ?? throw $e;
        }
        $saved = $this->get($intent->websiteId, $intent->quoteId, $attempt);
        if ($saved === null || !self::matches($saved, $intent) || $saved['client_ref'] !== $clientRef) {
            throw new RuntimeException('Quote Payment intent conflicts with current checkout');
        }
        return $saved;
    }

    /** @return array<string, mixed>|null */
    public function get(int $websiteId, int $quoteId, int $attempt): ?array
    {
        if ($websiteId < 1 || $quoteId < 1 || $attempt < 1) {
            throw new RuntimeException('Invalid Quote Payment identity');
        }
        $db = $this->resources->getConnection();
        $table = $this->resources->getTableName('tly_pay_payment');
        $row = $db->fetchRow('SELECT `entity_id`, `website_id`, `store_view_id`, `quote_id`, `attempt`, '
            . '`tly_store_id`, `reserved_order_id`, `idempotency_key`, `request_hash`, '
            . '`source_amount`, `source_currency`, `source_decimals`, `checkout_origin`, `return_url`, '
            . '`client_ref`, `payment_id`, `order_id`, `status`, `status_version`, `recovery_state`, '
            . '`recovery_err`, `retry_after`, `next_poll_at`, `manual_review`, `created_at`, `updated_at` '
            . 'FROM `' . $table . '` '
            . 'WHERE `website_id` = :website_id AND `quote_id` = :quote_id AND `attempt` = :attempt', [
                'website_id' => $websiteId, 'quote_id' => $quoteId, 'attempt' => $attempt,
            ]);
        if ($row === false) {
            return null;
        }
        $storeViewId = filter_var($row['store_view_id'] ?? null, FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]);
        $entityId = filter_var($row['entity_id'] ?? null, FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]);
        $decimals = filter_var($row['source_decimals'] ?? null, FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 0, 'max_range' => 18]]);
        $orderId = $row['order_id'] === null ? null : filter_var($row['order_id'],
            FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ((int) ($row['website_id'] ?? 0) !== $websiteId
            || (int) ($row['quote_id'] ?? 0) !== $quoteId
            || (int) ($row['attempt'] ?? 0) !== $attempt
            || $entityId === false || $storeViewId === false || $decimals === false
            || $orderId === false
            || !is_string($row['tly_store_id'] ?? null)
            || preg_match('/\As[0-9a-z]{16}t\z/D', $row['tly_store_id']) !== 1
            || !is_string($row['reserved_order_id'] ?? null)
            || !is_string($row['idempotency_key'] ?? null)
            || preg_match('/\A[0-9a-f]{32}\z/D', $row['idempotency_key']) !== 1
            || !is_string($row['request_hash'] ?? null)
            || preg_match('/\A[0-9a-f]{64}\z/D', $row['request_hash']) !== 1
            || !is_string($row['source_amount'] ?? null)
            || !is_string($row['source_currency'] ?? null)
            || ($row['checkout_origin'] !== null && !is_string($row['checkout_origin']))
            || ($row['return_url'] !== null && !is_string($row['return_url']))
            || ($row['payment_id'] !== null
                && (!is_string($row['payment_id'])
                    || preg_match('/\Ac[0-9a-z]{20}o\z/D', $row['payment_id']) !== 1))
            || !is_string($row['client_ref'] ?? null)
            || preg_match(ClientRefRepository::PATTERN, $row['client_ref']) !== 1
            || !in_array($row['recovery_state'] ?? null, [self::CREATING, self::BOUND, self::FAILED], true)
            || ($row['payment_id'] === null) === ($row['recovery_state'] === self::BOUND)
            || ($row['recovery_err'] === null) === ($row['recovery_state'] === self::FAILED)
            || ($row['recovery_err'] !== null && (!is_string($row['recovery_err'])
                || preg_match('/\A[a-z0-9_]{1,64}\z/D', $row['recovery_err']) !== 1))
            || ($orderId !== null && $row['payment_id'] === null)) {
            throw new RuntimeException('Stored Quote Payment intent is invalid');
        }
        try {
            $expected = PaymentIntent::hashRequest($row['reserved_order_id'],
                $row['source_currency'], $row['source_amount'], $row['checkout_origin'],
                $row['return_url']);
        } catch (\InvalidArgumentException $e) {
            throw new RuntimeException('Stored Quote Payment intent is invalid', 0, $e);
        }
        if (!hash_equals($row['request_hash'], $expected)) {
            throw new RuntimeException('Stored Quote Payment request changed');
        }
        $row['website_id'] = $websiteId;
        $row['entity_id'] = $entityId;
        $row['store_view_id'] = $storeViewId;
        $row['quote_id'] = $quoteId;
        $row['attempt'] = $attempt;
        $row['source_decimals'] = $decimals;
        $row['order_id'] = $orderId;
        $row['status_version'] = (int) ($row['status_version'] ?? 0);
        $row['retry_after'] = (int) ($row['retry_after'] ?? 0);
        $row['next_poll_at'] = (int) ($row['next_poll_at'] ?? 0);
        $row['manual_review'] = (int) ($row['manual_review'] ?? 0) === 1;
        return $row;
    }

    /** @return array<string, mixed>|null */
    public function getByPaymentId(int $websiteId, string $paymentId): ?array
    {
        if ($websiteId < 1 || preg_match('/\Ac[0-9a-z]{20}o\z/D', $paymentId) !== 1) {
            throw new RuntimeException('Invalid Website Payment identity');
        }
        $db = $this->resources->getConnection();
        $table = $this->resources->getTableName('tly_pay_payment');
        $row = $db->fetchRow('SELECT `quote_id`, `attempt` FROM `' . $table . '` '
            . 'WHERE `website_id` = :website_id AND `payment_id` = :payment_id', [
                'website_id' => $websiteId, 'payment_id' => $paymentId,
            ]);
        if ($row === false) {
            return null;
        }
        $quoteId = filter_var($row['quote_id'] ?? null, FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]);
        $attempt = filter_var($row['attempt'] ?? null, FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]);
        if ($quoteId === false || $attempt === false) {
            throw new RuntimeException('Stored Website Payment identity is invalid');
        }
        $saved = $this->get($websiteId, $quoteId, $attempt);
        if ($saved === null || $saved['payment_id'] !== $paymentId) {
            throw new RuntimeException('Website Payment association changed');
        }
        return $saved;
    }

    /** @return array<string, mixed>|null The association bound to a Magento order; an order has at most one. */
    public function getByOrderId(int $orderId): ?array
    {
        if ($orderId < 1) {
            throw new RuntimeException('Invalid Magento Order identity');
        }
        return $this->load('WHERE `order_id` = :order_id', ['order_id' => $orderId])[0] ?? null;
    }

    /** @return array<string, mixed>|null */
    public function getById(int $entityId): ?array
    {
        $row = $this->resources->getConnection()->fetchRow('SELECT `website_id`, `quote_id`, `attempt` FROM `'
            . $this->resources->getTableName('tly_pay_payment') . '` WHERE `entity_id` = :entity_id',
            ['entity_id' => $entityId]);
        if ($row === false) {
            return null;
        }
        $saved = $this->get((int) $row['website_id'], (int) $row['quote_id'], (int) $row['attempt']);
        if ($saved === null || $saved['entity_id'] !== $entityId) {
            throw new RuntimeException('Quote Payment intent changed');
        }
        return $saved;
    }

    /**
     * Locks one association row in the open transaction and returns its applied status, version
     * and review mark, so concurrent deliveries of one Payment apply each version once and never
     * move it backwards.
     *
     * @return array{status: string|null, status_version: int, manual_review: bool, order_id: int|null}
     */
    public function lockState(int $entityId): array
    {
        $row = $this->resources->getConnection()->fetchRow('SELECT `status`, `status_version`, `manual_review`, '
            . '`order_id` FROM `' . $this->resources->getTableName('tly_pay_payment')
            . '` WHERE `entity_id` = :entity_id FOR UPDATE', ['entity_id' => $entityId]);
        if ($row === false) {
            throw new RuntimeException('Quote Payment intent is unavailable');
        }
        return [
            'status' => is_string($row['status']) ? $row['status'] : null,
            'status_version' => (int) $row['status_version'],
            'manual_review' => (int) $row['manual_review'] === 1,
            'order_id' => $row['order_id'] === null ? null : (int) $row['order_id'],
        ];
    }

    /**
     * Records an authoritative status. Only a newer version moves it, or an `expired` status at the
     * version of the `open` one it replaces (TLY Pay shows the deadline without a new version).
     * A review mark is never cleared.
     */
    public function recordStatus(int $entityId, string $status, int $version, bool $review = false): void
    {
        $this->resources->getConnection()->query('UPDATE `'
            . $this->resources->getTableName('tly_pay_payment') . '` SET `status` = :status, '
            . '`status_version` = :version, `updated_at` = :updated_at'
            . ($review ? ', `manual_review` = 1' : '')
            . ' WHERE `entity_id` = :entity_id AND (`status_version` < :version'
            . ($status === 'expired' ? " OR (`status_version` = :version AND `status` = 'open')" : '') . ')', [
                'status' => $status, 'version' => $version, 'updated_at' => gmdate('Y-m-d H:i:s'),
                'entity_id' => $entityId,
            ]);
    }

    /**
     * Claims bound orders whose status is due for a check, for the scheduled reconciliation. An
     * open, partially paid or review Payment is checked every `openDelaySecs`; a closed one keeps
     * being checked for late funds for seven days after its last status change, less often as it
     * ages. A Payment waiting for `Retry-After` is skipped.
     *
     * @return list<array<string, mixed>>
     */
    public function pollDue(int $now, int $openDelaySecs, int $limit): array
    {
        if ($limit < 1 || $limit > 100 || $openDelaySecs < 1) {
            throw new RuntimeException('Invalid Payment reconciliation batch');
        }
        $db = $this->resources->getConnection();
        $table = $this->resources->getTableName('tly_pay_payment');
        $due = [];
        foreach ($this->load('WHERE `recovery_state` = :bound AND `order_id` IS NOT NULL '
            . 'AND `retry_after` <= :now AND `next_poll_at` <= :now AND `created_at` <= :created_before '
            . "AND (`status` IS NULL OR `status` IN ('open', 'partially_paid', 'review_required') "
            . 'OR COALESCE(`updated_at`, `created_at`) >= :late_after) '
            . 'ORDER BY `next_poll_at`, `created_at`, `entity_id` LIMIT ' . $limit, [
                'bound' => self::BOUND, 'now' => $now,
                'created_before' => gmdate('Y-m-d H:i:s', $now - $openDelaySecs),
                'late_after' => gmdate('Y-m-d H:i:s', $now - self::LATE_FUNDS_SECS),
            ]) as $saved) {
            $delay = $openDelaySecs;
            if (!in_array($saved['status'], [null, 'open', 'partially_paid', 'review_required'], true)) {
                $age = $now - (int) strtotime(($saved['updated_at'] ?? $saved['created_at']) . ' UTC');
                $delay = min(86400, max(3600, intdiv($age, 4)));
            }
            // Concurrent cron runs claim each check once.
            if ($db->query('UPDATE `' . $table . '` SET `next_poll_at` = :next WHERE `entity_id` = :entity_id '
                . 'AND `next_poll_at` = :claimed', [
                    'next' => $now + $delay, 'entity_id' => $saved['entity_id'], 'claimed' => $saved['next_poll_at'],
                ])->rowCount() === 1) {
                $due[] = $saved;
            }
        }
        return $due;
    }

    /**
     * Holds the automatic requests of an intent until a time: `Retry-After`, or an hour while its
     * Store is unavailable. A later hold is never shortened.
     *
     * @param array<string, mixed> $saved
     */
    public function defer(array $saved, int $until): void
    {
        $this->resources->getConnection()->query('UPDATE `'
            . $this->resources->getTableName('tly_pay_payment') . '` SET `retry_after` = :until '
            . 'WHERE `entity_id` = :entity_id AND `retry_after` < :until',
            ['until' => $until, 'entity_id' => $saved['entity_id']]);
    }

    /** @param array<string, mixed> $saved The stored hold, read again: another request may have set it. */
    public function waitingUntil(array $saved, int $now): ?int
    {
        $until = (int) $this->resources->getConnection()->fetchOne('SELECT `retry_after` FROM `'
            . $this->resources->getTableName('tly_pay_payment') . '` WHERE `entity_id` = :entity_id',
            ['entity_id' => $saved['entity_id']]);
        return $until > $now ? $until : null;
    }

    /** @param array<string, mixed> $saved */
    public function waiting(array $saved, int $now): bool
    {
        return $this->waitingUntil($saved, $now) !== null;
    }

    /**
     * Whether another attempt of the same Quote received funds or was held for review: a second
     * funded Payment for one order needs a person.
     *
     * @param array<string, mixed> $saved
     */
    public function otherFunded(array $saved): bool
    {
        return (int) $this->resources->getConnection()->fetchOne('SELECT COUNT(*) FROM `'
            . $this->resources->getTableName('tly_pay_payment') . '` WHERE `website_id` = :website_id '
            . 'AND `quote_id` = :quote_id AND `entity_id` <> :entity_id AND (`manual_review` = 1 '
            . "OR `status` IN ('partially_paid', 'paid', 'overpaid', 'review_required'))", [
                'website_id' => $saved['website_id'], 'quote_id' => $saved['quote_id'],
                'entity_id' => $saved['entity_id'],
            ]) > 0;
    }

    /**
     * Lists the `creating` intents of this Website for one order number, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function creatingForOrderRef(int $websiteId, string $orderRef): array
    {
        if ($websiteId < 1 || $orderRef === '') {
            throw new RuntimeException('Invalid Website order reference');
        }
        return $this->load('WHERE `website_id` = :website_id AND `reserved_order_id` = :order_ref '
            . 'AND `recovery_state` = :creating ORDER BY `created_at` DESC, `entity_id` DESC', [
                'website_id' => $websiteId, 'order_ref' => $orderRef, 'creating' => self::CREATING,
            ]);
    }

    /**
     * Lists `creating` intents created at or before a UTC time, least recently tried first.
     *
     * @return list<array<string, mixed>>
     */
    public function dueCreating(string $createdBefore, int $limit, int $now): array
    {
        if ($limit < 1 || $limit > 100
            || preg_match('/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/D', $createdBefore) !== 1) {
            throw new RuntimeException('Invalid Payment recovery batch');
        }
        return $this->load('WHERE `recovery_state` = :creating AND `created_at` <= :created_before '
            . 'AND `retry_after` <= :now '
            . 'ORDER BY COALESCE(`updated_at`, `created_at`), `entity_id` LIMIT ' . $limit, [
                'creating' => self::CREATING, 'created_before' => $createdBefore, 'now' => $now,
            ]);
    }

    public function bindOrder(OrderAssociation $association): void
    {
        $saved = $this->getByPaymentId($association->websiteId, $association->paymentId);
        if ($saved === null || $saved['quote_id'] !== $association->quoteId
            || !self::matchesOrder($saved, $association)) {
            throw new RuntimeException('Magento Order differs from Quote Payment intent');
        }
        $db = $this->resources->getConnection();
        $table = $this->resources->getTableName('tly_pay_payment');
        $db->query('UPDATE `' . $table . '` SET `order_id` = :order_id, `updated_at` = :updated_at '
            . 'WHERE `entity_id` = :entity_id AND `website_id` = :website_id '
            . 'AND `quote_id` = :quote_id AND `store_view_id` = :store_view_id '
            . 'AND `reserved_order_id` = :reserved_order_id '
            . 'AND `source_amount` = :source_amount AND `source_currency` = :source_currency '
            . 'AND `source_decimals` = :source_decimals '
            . 'AND `request_hash` = :request_hash '
            . 'AND `payment_id` = :payment_id AND `order_id` IS NULL', [
                'order_id' => $association->orderId, 'updated_at' => gmdate('Y-m-d H:i:s'),
                'entity_id' => $saved['entity_id'],
                'website_id' => $association->websiteId, 'quote_id' => $association->quoteId,
                'store_view_id' => $association->storeViewId,
                'reserved_order_id' => $association->reservedOrderId,
                'source_amount' => $association->amountRaw,
                'source_currency' => $association->currency,
                'source_decimals' => $saved['source_decimals'],
                'request_hash' => $saved['request_hash'],
                'payment_id' => $association->paymentId,
            ]);
        $bound = $this->getByPaymentId($association->websiteId, $association->paymentId);
        if ($bound === null || !self::matchesOrder($bound, $association)
            || $bound['order_id'] !== $association->orderId) {
            throw new RuntimeException('Magento Order Payment association conflicts');
        }
    }

    /**
     * Binds the Payment ID that TLY Pay returned for this intent's Idempotency-Key.
     *
     * Only a `creating` intent without a Payment ID changes; binding the same ID again is a no-op,
     * while another bound ID or a failed intent is an integrity error that never overwrites it.
     *
     * @param array<string, mixed> $saved
     */
    public function bindPaymentId(array $saved, string $paymentId): void
    {
        if (preg_match('/\Ac[0-9a-z]{20}o\z/D', $paymentId) !== 1) {
            throw new RuntimeException('Invalid Quote Payment association');
        }
        $db = $this->resources->getConnection();
        $table = $this->resources->getTableName('tly_pay_payment');
        $db->query('UPDATE `' . $table . '` SET `payment_id` = :payment_id, '
            . '`recovery_state` = :bound, `retry_after` = 0, `updated_at` = :updated_at '
            . 'WHERE `entity_id` = :entity_id AND `idempotency_key` = :idempotency_key '
            . 'AND `recovery_state` = :creating AND `payment_id` IS NULL', [
                'payment_id' => $paymentId, 'bound' => self::BOUND,
                'updated_at' => gmdate('Y-m-d H:i:s'), 'entity_id' => $saved['entity_id'],
                'idempotency_key' => $saved['idempotency_key'], 'creating' => self::CREATING,
            ]);
        $bound = $this->get($saved['website_id'], $saved['quote_id'], $saved['attempt']);
        if ($bound === null || $bound['entity_id'] !== $saved['entity_id']
            || $bound['idempotency_key'] !== $saved['idempotency_key']
            || $bound['payment_id'] !== $paymentId) {
            throw new RuntimeException('Payment association conflicts with Quote intent');
        }
    }

    /**
     * Ends a `creating` intent that can never be bound, keeping its reason.
     *
     * @param array<string, mixed> $saved
     */
    public function fail(array $saved, string $err): void
    {
        if (preg_match('/\A[a-z0-9_]{1,64}\z/D', $err) !== 1) {
            throw new RuntimeException('Invalid Payment intent failure');
        }
        $this->resources->getConnection()->query('UPDATE `'
            . $this->resources->getTableName('tly_pay_payment') . '` '
            . 'SET `recovery_state` = :failed, `recovery_err` = :err, `updated_at` = :updated_at '
            . 'WHERE `entity_id` = :entity_id AND `recovery_state` = :creating '
            . 'AND `payment_id` IS NULL', [
                'failed' => self::FAILED, 'err' => $err, 'updated_at' => gmdate('Y-m-d H:i:s'),
                'entity_id' => $saved['entity_id'], 'creating' => self::CREATING,
            ]);
    }

    /**
     * Records a recovery attempt time on a `creating` intent, so a batch tries others first.
     *
     * @param array<string, mixed> $saved
     */
    public function touch(array $saved): void
    {
        $this->resources->getConnection()->query('UPDATE `'
            . $this->resources->getTableName('tly_pay_payment') . '` SET `updated_at` = :updated_at '
            . 'WHERE `entity_id` = :entity_id AND `recovery_state` = :creating', [
                'updated_at' => gmdate('Y-m-d H:i:s'), 'entity_id' => $saved['entity_id'],
                'creating' => self::CREATING,
            ]);
    }

    /**
     * Returns the Quote's live intent when it has the same request, or null when none is live:
     * every attempt failed or closed without funds before an order took it.
     *
     * @return array<string, mixed>|null
     * @throws PaymentIntentChanged When the live intent is bound to a Payment no order took yet.
     */
    private function reusable(PaymentIntent $intent, string $clientRef): ?array
    {
        foreach ($this->load('WHERE `website_id` = :website_id AND `quote_id` = :quote_id '
            . 'AND `recovery_state` <> :failed AND NOT (`order_id` IS NULL AND `manual_review` = 0 '
            . "AND COALESCE(`status`, '') IN ('expired', 'cancelled')) ORDER BY `attempt` DESC", [
                'website_id' => $intent->websiteId, 'quote_id' => $intent->quoteId,
                'failed' => self::FAILED,
            ]) as $saved) {
            if (!self::matches($saved, $intent) || $saved['client_ref'] !== $clientRef) {
                if ($saved['recovery_state'] === self::BOUND && $saved['order_id'] === null
                    && $saved['status'] === null && !$saved['manual_review']) {
                    throw new PaymentIntentChanged($saved);
                }
                throw new RuntimeException('Quote Payment intent conflicts with current checkout');
            }
            return $saved;
        }
        return null;
    }

    /**
     * Loads validated intents selected by a fixed condition.
     *
     * @param array<string, mixed> $bind
     * @return list<array<string, mixed>>
     */
    private function load(string $condition, array $bind): array
    {
        $rows = $this->resources->getConnection()->fetchAll('SELECT `website_id`, `quote_id`, `attempt` '
            . 'FROM `' . $this->resources->getTableName('tly_pay_payment') . '` ' . $condition, $bind);
        $intents = [];
        foreach ($rows as $row) {
            $ids = array_map(static fn(mixed $value): int|false => filter_var($value,
                FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]),
                [$row['website_id'] ?? null, $row['quote_id'] ?? null, $row['attempt'] ?? null]);
            if (in_array(false, $ids, true)) {
                throw new RuntimeException('Stored Quote Payment identity is invalid');
            }
            $intents[] = $this->get(...$ids) ?? throw new RuntimeException('Quote Payment intent changed');
        }
        return $intents;
    }

    /** @param array<string, mixed> $saved */
    private static function matches(array $saved, PaymentIntent $intent): bool
    {
        return $saved['store_view_id'] === $intent->storeViewId
            && $saved['tly_store_id'] === $intent->store->storeId
            && $saved['reserved_order_id'] === $intent->reservedOrderId
            && $saved['source_amount'] === $intent->amountRaw
            && $saved['source_currency'] === $intent->store->sourceCurrency
            && $saved['source_decimals'] === $intent->store->sourceDecimals
            && $saved['checkout_origin'] === $intent->checkoutOrigin
            && $saved['return_url'] === $intent->returnUrl
            && $saved['request_hash'] === $intent->requestHash;
    }

    /** @param array<string, mixed> $saved */
    private static function matchesOrder(array $saved, OrderAssociation $association): bool
    {
        return $saved['store_view_id'] === $association->storeViewId
            && $saved['reserved_order_id'] === $association->reservedOrderId
            && $saved['payment_id'] === $association->paymentId
            && $saved['source_currency'] === $association->currency
            && $saved['source_amount'] === $association->amountRaw;
    }
}
