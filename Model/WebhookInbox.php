<?php

declare(strict_types=1);

namespace TlyPay\Payment\Model;

use Magento\Framework\App\ResourceConnection;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Verifies signed bytes and durably accepts one Payment-bound Webhook Event.
 *
 * Every Endpoint of the TLY Pay Store receives every Payment Event, so ownership is decided after
 * signature verification: a `client_ref` of another installation is ignored; without a marker only
 * a known Payment ID is accepted. This Website's marker with an unknown Payment ID replays the
 * `creating` Quote intents of its order number, newest first, until one binds that Payment, which is
 * then processed as usual; a replay without a definite outcome makes the Event retryable, and an
 * Event that no intent binds is logged and ignored. The replays of one delivery share a deadline of
 * `REPLAY_SECS` and stop at an intent that waits for `Retry-After` or its Store, so TLY Pay retries
 * the delivery later. Ignored Events are not stored. An owned
 * Event whose Payment permanently differs from the frozen Quote is stored once as finished with
 * the `manual_review` outcome and `payment_association_mismatch` diagnostic, and logged as an error,
 * because retrying it can never succeed.
 */
final readonly class WebhookInbox
{
    public const IGNORED = 'ignored';
    public const STORED = 'stored';
    public const DUPLICATE = 'duplicate';
    public const REVIEW = 'review';
    public const ASSOCIATION_MISMATCH = 'payment_association_mismatch';
    private const REPLAY_SECS = 5;

    public function __construct(
        private ResourceConnection $resources,
        private PaymentIntentRepository $intents,
        private ClientRefRepository $clientRefs,
        private PaymentCreationService $creation,
        private LoggerInterface $logger
    ) {
    }

    /** @param array{event_id: string, timestamp: string, signature: string} $headers
     *  @param list<string> $secrets
     *  @return self::IGNORED|self::STORED|self::DUPLICATE|self::REVIEW
     */
    public function receive(int $websiteId, string $selector, string $body, array $headers,
        array $secrets, int $nowSecs, int $toleranceSecs): string
    {
        if ($websiteId < 1 || preg_match('/\A[0-9a-f]{32}\z/D', $selector) !== 1
            || !is_string($headers['event_id'] ?? null)
            || !is_string($headers['timestamp'] ?? null)
            || !is_string($headers['signature'] ?? null)) {
            throw new RuntimeException('Invalid Webhook route');
        }
        $event = SignedWebhook::verify($body, $headers['event_id'], $headers['timestamp'],
            $headers['signature'], $secrets, $nowSecs, $toleranceSecs);
        $data = $event['data'];
        $clientRef = $data['client_ref'] ?? null;
        if ($clientRef !== null && $clientRef !== $this->clientRefs->find($websiteId)) {
            return self::IGNORED;
        }
        $association = $this->intents->getByPaymentId($websiteId, $data['payment_id']);
        if ($association === null) {
            if ($clientRef === null) {
                return self::IGNORED;
            }
            $association = $this->recover($websiteId, $data);
        }
        if ($association === null) {
            $this->logger->warning('TLY Pay Webhook names an unknown Payment of this Website', [
                'website_id' => $websiteId, 'event_id' => $event['event_id'],
                'payment_id' => $data['payment_id'],
            ]);
            return self::IGNORED;
        }
        SignedWebhook::payment($event);
        $source = $data['source_amount'];
        $matches = $data['order_ref'] === $association['reserved_order_id']
            && $source['currency'] === $association['source_currency']
            && $source['amount_raw'] === $association['source_amount']
            && $source['decimals'] === $association['source_decimals'];
        $db = $this->resources->getConnection();
        $table = $this->resources->getTableName('tly_pay_webhook_event');
        $digest = hash('sha256', $body);
        try {
            $db->insert($table, [
                'website_id' => $websiteId,
                'endpoint_selector' => $selector,
                'event_id' => $event['event_id'],
                'payment_assoc_id' => $association['entity_id'],
                'body_digest' => $digest,
                'signed_version' => $data['status_version'],
                'signed_status' => $data['status'],
                'created_at' => gmdate('Y-m-d H:i:s'),
            ] + ($matches ? ['processing_state' => 'pending'] : [
                'processing_state' => 'done', 'outcome' => 'manual_review',
                'diag_code' => self::ASSOCIATION_MISMATCH, 'updated_at' => gmdate('Y-m-d H:i:s'),
            ]));
        } catch (\Exception $e) {
            $existing = $db->fetchRow('SELECT `website_id`, `payment_assoc_id`, `body_digest`, '
                . '`signed_version`, `signed_status` FROM `' . $table . '` '
                . 'WHERE `endpoint_selector` = :selector AND `event_id` = :event_id', [
                    'selector' => $selector, 'event_id' => $event['event_id'],
                ]);
            if ($existing === false) {
                throw $e;
            }
            if ((int) $existing['website_id'] !== $websiteId
                || (int) $existing['payment_assoc_id'] !== $association['entity_id']
                || !is_string($existing['body_digest'])
                || !hash_equals($existing['body_digest'], $digest)
                || (int) $existing['signed_version'] !== $data['status_version']
                || $existing['signed_status'] !== $data['status']) {
                throw new RuntimeException('Webhook Event ID conflicts with prior delivery', 0, $e);
            }
            return self::DUPLICATE;
        }
        if ($matches) {
            return self::STORED;
        }
        $this->logger->error('TLY Pay Webhook Payment differs from its frozen Magento Quote', [
            'website_id' => $websiteId, 'event_id' => $event['event_id'],
            'payment_id' => $data['payment_id'],
        ]);
        return self::REVIEW;
    }

    /**
     * Replays this Website's `creating` intents of the Event's order number until one binds its
     * Payment ID.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>|null
     */
    private function recover(int $websiteId, array $data): ?array
    {
        if (!is_string($data['order_ref'] ?? null) || $data['order_ref'] === '') {
            return null;
        }
        $pending = false;
        $deadline = microtime(true) + self::REPLAY_SECS;
        foreach ($this->intents->creatingForOrderRef($websiteId, $data['order_ref']) as $saved) {
            if ($this->intents->waiting($saved, time()) || microtime(true) >= $deadline) {
                $pending = true;
                break;
            }
            [$state, $paymentId] = $this->creation->recover($saved, $deadline);
            if ($paymentId === $data['payment_id']) {
                return $this->intents->getByPaymentId($websiteId, $paymentId);
            }
            if ($state === PaymentIntentRepository::CREATING) {
                $pending = true;
                // A rate limit or an unavailable Store answers every other replay the same way.
                if ($this->intents->waiting($saved, time())) {
                    break;
                }
            }
        }
        // Another delivery or the recovery cron may have bound it meanwhile.
        $bound = $this->intents->getByPaymentId($websiteId, $data['payment_id']);
        if ($bound !== null) {
            return $bound;
        }
        if ($pending) {
            throw new RuntimeException('Webhook Payment awaits its Magento Quote association');
        }
        return null;
    }
}
