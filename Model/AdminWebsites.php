<?php

declare(strict_types=1);

namespace TlyPay\Payment\Model;

use Magento\Store\Model\StoreManagerInterface;

/** Resolves the Website an Admin TLY Pay page or action works on. */
class AdminWebsites
{
    public function __construct(private readonly StoreManagerInterface $stores)
    {
    }

    /** @return list<array{id: int, name: string}> */
    public function all(): array
    {
        $websites = [];
        foreach ($this->stores->getWebsites() as $website) {
            $websites[] = ['id' => (int) $website->getId(), 'name' => (string) $website->getName()];
        }
        return $websites;
    }

    /** The requested Website when it exists, else the Website of the default Store View. */
    public function resolve(mixed $requested): int
    {
        $id = filter_var($requested, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id !== false && in_array($id, array_column($this->all(), 'id'), true)) {
            return $id;
        }
        return (int) $this->stores->getDefaultStoreView()?->getWebsiteId();
    }
}
