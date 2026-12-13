<?php

declare(strict_types=1);

namespace TlyPay\Payment\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Throwable;

/**
 * The data of the Orders tab: the Website's Payment associations from the local tables with status
 * filters and pagination, and one association's detail with its Magento order, the live status
 * from TLY Pay and the notification history.
 */
class AdminOrders
{
    public const PER_PAGE = 20;
    /** Filter keys and the list buckets they include; an empty list means every association. */
    public const FILTERS = [
        'all' => [],
        'open' => ['open'],
        'paid' => ['paid'],
        'attention' => ['partially_paid', 'overpaid', 'review_required'],
        'closed' => ['expired', 'cancelled'],
        'creating' => ['creating'],
    ];
    /**
     * The list bucket of a row: `creating` before a Payment is bound, `review_required` while it
     * needs a manual review, else its applied status.
     */
    private const BUCKET = "CASE WHEN `payment_id` IS NULL THEN 'creating' WHEN `manual_review` = 1 THEN 'review_required' "
        . "ELSE COALESCE(`status`, 'open') END";

    public function __construct(
        private readonly ResourceConnection $resources,
        private readonly PaymentIntentRepository $intents,
        private readonly WebhookProcessor $notifications,
        private readonly ConnectionRepository $connections,
        private readonly ApiClientFactory $clients,
        private readonly OrderRepositoryInterface $orders
    ) {
    }

    /** @return array<string, int> Associations per bucket. */
    public function counts(int $websiteId): array
    {
        $counts = [];
        foreach ($this->resources->getConnection()->fetchAll('SELECT ' . self::BUCKET . ' AS `bucket`, COUNT(*) AS `total` '
            . 'FROM `' . $this->table() . '` WHERE `website_id` = :website_id GROUP BY `bucket`',
            ['website_id' => $websiteId]) as $row) {
            $counts[(string) $row['bucket']] = (int) $row['total'];
        }
        return $counts;
    }

    /** @param array<string, int> $counts */
    public static function filterTotal(array $counts, string $filter): int
    {
        $buckets = self::FILTERS[$filter] ?? [];
        return array_sum($buckets === [] ? $counts : array_intersect_key($counts, array_flip($buckets)));
    }

    /**
     * One page of the filtered list, newest first.
     *
     * @return array{rows: list<array<string, mixed>>, total: int, pages: int, page: int, filter: string, counts: array<string, int>}
     */
    public function page(int $websiteId, string $filter, int $page): array
    {
        $filter = array_key_exists($filter, self::FILTERS) ? $filter : 'all';
        $counts = $this->counts($websiteId);
        $total = self::filterTotal($counts, $filter);
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        $page = min(max(1, $page), $pages);
        $bind = ['website_id' => $websiteId];
        $where = '`website_id` = :website_id';
        $buckets = self::FILTERS[$filter];
        if ($buckets !== []) {
            $names = [];
            foreach ($buckets as $index => $bucket) {
                $names[] = ':bucket' . $index;
                $bind['bucket' . $index] = $bucket;
            }
            $where .= ' AND ' . self::BUCKET . ' IN (' . implode(', ', $names) . ')';
        }
        $rows = $this->resources->getConnection()->fetchAll('SELECT `entity_id`, `order_id`, `reserved_order_id`, '
            . '`payment_id`, `status`, `status_version`, `recovery_state`, `recovery_err`, `manual_review`, `source_amount`, '
            . '`source_currency`, `source_decimals`, `checkout_origin`, `created_at`, `updated_at` FROM `'
            . $this->table() . '` WHERE ' . $where . ' ORDER BY `entity_id` DESC LIMIT ' . self::PER_PAGE
            . ' OFFSET ' . (($page - 1) * self::PER_PAGE), $bind);
        return ['rows' => $rows, 'total' => $total, 'pages' => $pages, 'page' => $page, 'filter' => $filter,
            'counts' => $counts];
    }

    /**
     * One association of the Website with its order, live status and notifications.
     *
     * @return array{row: array<string, mixed>, order: Order|null, live: array<string, mixed>|null, live_state: string, history: list<array<string, mixed>>|null}|null
     */
    public function detail(int $websiteId, int $entityId): ?array
    {
        $row = $this->intents->getById($entityId);
        if ($row === null || $row['website_id'] !== $websiteId) {
            return null;
        }
        $order = null;
        if ($row['order_id'] !== null) {
            try {
                $order = $this->orders->get($row['order_id']);
            } catch (Throwable) {
                $order = null;
            }
        }
        $live = null;
        $liveState = '';
        $history = [];
        if ($row['payment_id'] !== null) {
            $connection = $this->connections->get($websiteId);
            // Only the Store that created the Payment can read it.
            if ($connection['api_key'] === '' || $connection['store_ref'] !== $row['tly_store_id']
                || $connection['last_err'] === 'store_identity_mismatch') {
                $liveState = 'disconnected';
            } else {
                try {
                    $live = $this->clients->create($connection['api_key'])->getPayment($row['payment_id']);
                } catch (Throwable) {
                    $liveState = 'unavailable';
                }
            }
            try {
                $history = $this->notifications->history($entityId);
            } catch (Throwable) {
                $history = null;
            }
        }
        return ['row' => $row, 'order' => $order instanceof Order ? $order : null, 'live' => $live,
            'live_state' => $liveState, 'history' => $history];
    }

    public function pendingNotifications(int $websiteId): int
    {
        return $this->notifications->pendingCount($websiteId);
    }

    /** Formats a raw fiat amount, such as `1250` with 2 decimals, as `12.50 USD`. */
    public static function amount(string $raw, int $decimals, string $currency): string
    {
        if (preg_match('/\A[0-9]+\z/D', $raw) !== 1) {
            return $raw . ' ' . $currency;
        }
        $padded = str_pad($raw, $decimals + 1, '0', STR_PAD_LEFT);
        $whole = $decimals === 0 ? $padded : substr($padded, 0, -$decimals);
        return ($decimals === 0 ? $whole : $whole . '.' . substr($padded, -$decimals)) . ' ' . $currency;
    }

    private function table(): string
    {
        return $this->resources->getTableName('tly_pay_payment');
    }
}
