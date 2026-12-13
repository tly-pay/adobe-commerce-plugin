<?php

declare(strict_types=1);

namespace TlyPay\Payment\Model;

use Magento\Framework\App\ResourceConnection;
use RuntimeException;

/**
 * Keeps one Website's `client_ref`, the TLY Pay Payment marker of this installation.
 *
 * It lives at Website scope outside the connection group, so Endpoint setup and API Key changes
 * keep it; the first writer wins, so concurrent first uses agree on one value.
 */
final readonly class ClientRefRepository
{
    public const PATH = 'payment/tly_pay_installation/client_ref';
    public const PATTERN = '/\Amg_[0-9a-z]{20}\z/D';

    public function __construct(private ResourceConnection $resources)
    {
    }

    public function find(int $websiteId): ?string
    {
        if ($websiteId < 1) {
            throw new RuntimeException('Invalid Magento Website');
        }
        $value = $this->resources->getConnection()->fetchOne('SELECT `value` FROM `'
            . $this->resources->getTableName('core_config_data') . '` '
            . 'WHERE `scope` = :scope AND `scope_id` = :scope_id AND `path` = :path', [
                'scope' => 'websites', 'scope_id' => $websiteId, 'path' => self::PATH,
            ]);
        if ($value === false || $value === null) {
            return null;
        }
        if (!is_string($value) || preg_match(self::PATTERN, $value) !== 1) {
            throw new RuntimeException('Stored Magento client_ref is invalid');
        }
        return $value;
    }

    public function ensure(int $websiteId): string
    {
        $saved = $this->find($websiteId);
        if ($saved !== null) {
            return $saved;
        }
        $alphabet = '0123456789abcdefghijklmnopqrstuvwxyz';
        $value = 'mg_';
        for ($i = 0; $i < 20; ++$i) {
            $value .= $alphabet[random_int(0, 35)];
        }
        $this->resources->getConnection()->query('INSERT IGNORE INTO `'
            . $this->resources->getTableName('core_config_data') . '` '
            . '(`scope`, `scope_id`, `path`, `value`) VALUES (:scope, :scope_id, :path, :value)', [
                'scope' => 'websites', 'scope_id' => $websiteId, 'path' => self::PATH,
                'value' => $value,
            ]);
        return $this->find($websiteId) ?? throw new RuntimeException('Magento client_ref was not saved');
    }
}
