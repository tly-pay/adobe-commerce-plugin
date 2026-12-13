<?php

declare(strict_types=1);

namespace TlyPay\Payment\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Encryption\EncryptorInterface;
use RuntimeException;

/**
 * Keeps one Website's TLY Pay connection as a single encrypted Website-scoped config value.
 *
 * One value makes every save atomic: a reader never sees a new API Key beside an old Endpoint or
 * Secret. It is read and written directly in `core_config_data`, so the hourly connection check
 * does not flush Magento's config cache. The Website `client_ref` and the checkout mode live
 * outside this value, so Disconnect keeps them.
 *
 * A connection records the API Origin it was made with. One saved for the other site of the
 * Advanced switch stays saved but reads as not connected, so a new connection on the current site
 * replaces it without the Store binding of the other site.
 */
class ConnectionRepository
{
    public const PATH = 'payment/tly_pay_connection/data';
    private const DEFAULTS = [
        'api_origin' => '',
        'api_key' => '',
        'endpoint_ref' => '',
        'webhook_secret' => '',
        'pending_webhook_secret' => '',
        'store_view_id' => 0,
        'selector' => '',
        'webhook_url' => '',
        'store_ref' => '',
        'display_name' => '',
        'currency' => '',
        'decimals' => 0,
        'store_status' => '',
        'ready' => false,
        'payments_ready' => false,
        'payment_assets' => [],
        'last_err' => '',
        'next_check_at' => 0,
        'validated_at' => 0,
        // Idempotency-Key of an unfinished repair of the disabled Endpoint; a lost reply replays.
        'repair_key' => '',
    ];

    /** @var array<int, array<string, mixed>> Connections read in this request, cleared on every write. */
    private array $loaded = [];

    public function __construct(
        private readonly ResourceConnection $resources,
        private readonly EncryptorInterface $encryptor,
        private readonly SiteMode $site
    ) {
    }

    /**
     * Returns the saved connection; checkout asks once per payment method check, so a read is kept
     * for the request. `fresh` rereads it, as a check does before it replaces the saved value.
     *
     * @return array<string, mixed>
     */
    public function get(int $websiteId, bool $fresh = false): array
    {
        if ($fresh || !isset($this->loaded[$websiteId])) {
            $this->loaded[$websiteId] = $this->read($websiteId);
        }
        return $this->onOtherSite($this->loaded[$websiteId]) ? self::DEFAULTS : $this->loaded[$websiteId];
    }

    /** Whether the Website keeps a connection of the other site, unused until it connects again. */
    public function hasOtherSite(int $websiteId): bool
    {
        return $this->onOtherSite($this->read($websiteId));
    }

    /** @param array<string, mixed> $connection */
    private function onOtherSite(array $connection): bool
    {
        $origin = $this->site->release()?->apiOrigin;
        return $connection['api_key'] !== '' && $origin !== null && $connection['api_origin'] !== $origin;
    }

    /** @return array<string, mixed> */
    private function read(int $websiteId, bool $lock = false): array
    {
        $value = $this->resources->getConnection()->fetchOne('SELECT `value` FROM `'
            . $this->table() . '` WHERE `scope` = :scope AND `scope_id` = :scope_id AND `path` = :path'
            . ($lock ? ' FOR UPDATE' : ''), [
                'scope' => 'websites', 'scope_id' => self::website($websiteId), 'path' => self::PATH,
            ]);
        if (!is_string($value) || $value === '') {
            return self::DEFAULTS;
        }
        $data = json_decode($this->encryptor->decrypt($value), true, 8);
        return self::normalize(is_array($data) ? $data : []);
    }

    /**
     * Saves a connection; a new one (no API Origin yet) records the API Origin of the current site.
     *
     * @param array<string, mixed> $connection
     */
    public function save(int $websiteId, array $connection): void
    {
        unset($this->loaded[$websiteId]);
        if (($connection['api_origin'] ?? '') === '') {
            $connection['api_origin'] = $this->site->release()?->apiOrigin ?? '';
        }
        $this->resources->getConnection()->insertOnDuplicate($this->table(), [
            'scope' => 'websites',
            'scope_id' => self::website($websiteId),
            'path' => self::PATH,
            'value' => $this->encryptor->encrypt(json_encode(self::normalize($connection),
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)),
        ], ['value']);
    }

    /**
     * Saves `next` only while the stored connection still equals `expected`, the snapshot a check
     * started from. A reconnect, Disconnect or another check that finished first wins.
     *
     * @param array<string, mixed> $expected
     * @param array<string, mixed> $next
     */
    public function replace(int $websiteId, array $expected, array $next): bool
    {
        $db = $this->resources->getConnection();
        $db->beginTransaction();
        try {
            if ($this->read($websiteId, true) !== self::normalize($expected)) {
                $db->rollBack();
                return false;
            }
            $this->save($websiteId, $next);
            $db->commit();
        } catch (\Throwable $err) {
            $db->rollBack();
            throw $err;
        }
        return true;
    }

    public function delete(int $websiteId): void
    {
        unset($this->loaded[$websiteId]);
        $this->resources->getConnection()->query('DELETE FROM `' . $this->table() . '` '
            . 'WHERE `scope` = :scope AND `scope_id` = :scope_id AND `path` = :path', [
                'scope' => 'websites', 'scope_id' => self::website($websiteId), 'path' => self::PATH,
            ]);
    }

    /** @return list<int> Websites with a saved connection. */
    public function websiteIds(): array
    {
        $ids = $this->resources->getConnection()->fetchCol('SELECT `scope_id` FROM `' . $this->table()
            . '` WHERE `scope` = :scope AND `path` = :path ORDER BY `scope_id`', [
                'scope' => 'websites', 'path' => self::PATH,
            ]);
        return array_values(array_filter(array_map('intval', $ids), static fn(int $id): bool => $id > 0));
    }

    /**
     * Returns the exact `payment_assets` list of the Store Contract, or null when its shape is wrong.
     * Unknown keys are dropped; an empty list is valid and means no asset is payable yet.
     *
     * @return list<array{symbol: string, name: string, networks: list<string>}>|null
     */
    public static function normalizeAssets(mixed $value): ?array
    {
        if (!is_array($value) || !array_is_list($value)) {
            return null;
        }
        $assets = [];
        foreach ($value as $asset) {
            if (!is_array($asset) || !is_string($asset['symbol'] ?? null) || $asset['symbol'] === ''
                || !is_string($asset['name'] ?? null)
                || !is_array($asset['networks'] ?? null) || !array_is_list($asset['networks'])
                || array_filter($asset['networks'], 'is_string') !== $asset['networks']) {
                return null;
            }
            $assets[] = ['symbol' => $asset['symbol'], 'name' => $asset['name'],
                'networks' => $asset['networks']];
        }
        return $assets;
    }

    /** @param array<string, mixed> $value @return array<string, mixed> */
    private static function normalize(array $value): array
    {
        $connection = self::DEFAULTS;
        foreach (self::DEFAULTS as $key => $default) {
            if (!array_key_exists($key, $value)) {
                continue;
            }
            $connection[$key] = match (true) {
                is_array($default) => self::normalizeAssets($value[$key]) ?? [],
                is_bool($default) => $value[$key] === true,
                is_int($default) => is_int($value[$key]) ? $value[$key] : 0,
                default => is_string($value[$key]) ? $value[$key] : '',
            };
        }
        return $connection;
    }

    private function table(): string
    {
        return $this->resources->getTableName('core_config_data');
    }

    private static function website(int $websiteId): int
    {
        if ($websiteId < 1) {
            throw new RuntimeException('Invalid Magento Website');
        }
        return $websiteId;
    }
}
