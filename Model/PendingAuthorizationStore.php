<?php

declare(strict_types=1);

namespace TlyPay\Payment\Model;

use Magento\Backend\Model\Session;

/**
 * Keeps pending account authorizations in the server-side Admin session.
 *
 * The session binds each authorization to the Admin who started it; the browser only carries the
 * random state. One authorization per Website is active, so a newer tab cancels an older one.
 */
class PendingAuthorizationStore
{
    private const KEY = 'tly_pay_connect';

    public function __construct(private readonly Session $session)
    {
    }

    /** @return array<string, mixed>|null */
    public function get(string $state): ?array
    {
        $pending = $this->data()['pending'][self::hash($state)] ?? null;
        return is_array($pending) ? $pending : null;
    }

    /** @param array<string, mixed> $pending */
    public function put(string $state, array $pending): void
    {
        $data = $this->data();
        $previous = $data['active'][$pending['website_id']] ?? null;
        if (is_string($previous) && $previous !== self::hash($state)) {
            unset($data['pending'][$previous]);
        }
        $data['pending'][self::hash($state)] = $pending;
        $data['active'][$pending['website_id']] = self::hash($state);
        $this->session->setData(self::KEY, $data);
    }

    /** @param array<string, mixed> $pending */
    public function update(string $state, array $pending): void
    {
        $data = $this->data();
        if (!isset($data['pending'][self::hash($state)])) {
            throw new ConnectionError('connection_expired');
        }
        $data['pending'][self::hash($state)] = $pending;
        $this->session->setData(self::KEY, $data);
    }

    public function isActive(string $state, int $websiteId): bool
    {
        return ($this->data()['active'][$websiteId] ?? null) === self::hash($state);
    }

    /** Clears one finished authorization without cancelling a newer one. */
    public function delete(string $state): void
    {
        $data = $this->data();
        $hash = self::hash($state);
        $websiteId = $data['pending'][$hash]['website_id'] ?? null;
        unset($data['pending'][$hash]);
        if (is_int($websiteId) && ($data['active'][$websiteId] ?? null) === $hash) {
            unset($data['active'][$websiteId]);
        }
        $this->session->setData(self::KEY, $data);
    }

    /** Drops the active authorization of a Website, as Disconnect does. */
    public function clearWebsite(int $websiteId): void
    {
        $data = $this->data();
        $hash = $data['active'][$websiteId] ?? null;
        if (is_string($hash)) {
            unset($data['pending'][$hash]);
        }
        unset($data['active'][$websiteId]);
        $this->session->setData(self::KEY, $data);
    }

    /** @return array{pending: array<string, array<string, mixed>>, active: array<int, string>} */
    private function data(): array
    {
        $data = $this->session->getData(self::KEY);
        return [
            'pending' => is_array($data['pending'] ?? null) ? $data['pending'] : [],
            'active' => is_array($data['active'] ?? null) ? $data['active'] : [],
        ];
    }

    private static function hash(string $state): string
    {
        return hash('sha256', $state);
    }
}
