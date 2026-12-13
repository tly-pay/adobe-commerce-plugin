<?php

declare(strict_types=1);

namespace TlyPay\Payment\Model;

use Magento\Framework\App\ResourceConnection;
use RuntimeException;

/** Grants short-lived access to the public Payment ID for one saved Magento Order. */
final readonly class ReturnTokenRepository
{
    /** The fragment token only bridges one redirect to the local payment page. */
    public const TTL_SECS = 900;

    public function __construct(
        private ResourceConnection $resources,
        private PaymentIntentRepository $intents
    ) {
    }

    public function issue(int $websiteId, int $orderId, string $paymentId): string
    {
        if ($websiteId < 1 || $orderId < 1
            || preg_match('/\Ac[0-9a-z]{20}o\z/D', $paymentId) !== 1) {
            throw new RuntimeException('Invalid Magento Payment continuation');
        }
        $association = $this->intents->getByPaymentId($websiteId, $paymentId);
        if ($association === null || $association['order_id'] !== $orderId) {
            throw new RuntimeException('Magento Order Payment association is unavailable');
        }
        $ttl = self::TTL_SECS;
        $token = bin2hex(random_bytes(32));
        $hash = hash('sha256', $token);
        $db = $this->resources->getConnection();
        $table = $this->resources->getTableName('tly_pay_payment');
        $db->query('UPDATE `' . $table . '` SET `return_token_hash` = :hash, '
            . '`return_expires_at` = :expires, `updated_at` = :updated '
            . 'WHERE `entity_id` = :entity_id AND `website_id` = :website_id '
            . 'AND `order_id` = :order_id AND `payment_id` = :payment_id '
            . "AND (`status` IS NULL OR `status` IN ('open', 'partially_paid'))", [
                'hash' => $hash,
                'expires' => gmdate('Y-m-d H:i:s', time() + $ttl),
                'updated' => gmdate('Y-m-d H:i:s'),
                'entity_id' => $association['entity_id'],
                'website_id' => $websiteId,
                'order_id' => $orderId,
                'payment_id' => $paymentId,
            ]);
        if ($this->resolve($websiteId, $orderId, $token) !== $paymentId) {
            throw new RuntimeException('Magento Payment continuation could not be saved');
        }
        return $token;
    }

    public function resolve(int $websiteId, int $orderId, string $token): string
    {
        if ($websiteId < 1 || $orderId < 1
            || preg_match('/\A[0-9a-f]{64}\z/D', $token) !== 1) {
            throw new RuntimeException('Invalid Magento Payment continuation token');
        }
        $db = $this->resources->getConnection();
        $table = $this->resources->getTableName('tly_pay_payment');
        $matches = $db->fetchAll('SELECT `payment_id` FROM `' . $table . '` '
            . 'WHERE `website_id` = :website_id AND `order_id` = :order_id '
            . 'AND `return_token_hash` = :hash AND `return_expires_at` > :now '
            . "AND (`status` IS NULL OR `status` IN ('open', 'partially_paid')) LIMIT 2", [
                'website_id' => $websiteId,
                'order_id' => $orderId,
                'hash' => hash('sha256', $token),
                'now' => gmdate('Y-m-d H:i:s'),
            ]);
        if (count($matches) !== 1 || !is_string($matches[0]['payment_id'] ?? null)
            || preg_match('/\Ac[0-9a-z]{20}o\z/D', $matches[0]['payment_id']) !== 1) {
            throw new RuntimeException('Magento Payment continuation is unavailable');
        }
        return $matches[0]['payment_id'];
    }
}
