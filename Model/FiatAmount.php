<?php

declare(strict_types=1);

namespace TlyPay\Payment\Model;

use InvalidArgumentException;

/** Converts a Magento order total only when it is exact at the Store source precision. */
final class FiatAmount
{
    public static function fromOrderTotal(int|float|string $total, int $decimals): string
    {
        if ($decimals < 0 || $decimals > 18
            || (is_float($total) && !is_finite($total))) {
            throw new InvalidArgumentException('Invalid Magento fiat total');
        }
        $value = (string) $total;
        if (strlen($value) > 100
            || preg_match('/\A(0|[1-9][0-9]*)(?:\.([0-9]+))?\z/D', $value, $parts) !== 1) {
            throw new InvalidArgumentException('Invalid Magento fiat total');
        }
        $fraction = rtrim($parts[2] ?? '', '0');
        if (strlen($fraction) > $decimals) {
            throw new InvalidArgumentException('Magento total exceeds Store source precision');
        }
        $raw = ltrim($parts[1] . str_pad($fraction, $decimals, '0'), '0');
        if (preg_match('/\A[1-9][0-9]{0,77}\z/D', $raw) !== 1) {
            throw new InvalidArgumentException('Invalid Magento fiat total');
        }
        return $raw;
    }
}
