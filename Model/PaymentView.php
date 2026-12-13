<?php

declare(strict_types=1);

namespace TlyPay\Payment\Model;

use DateTimeImmutable;
use RuntimeException;

/** Validates an authoritative fiat Payment before Magento consumes it; unknown fields are ignored. */
final class PaymentView
{
    /** @param array<string, mixed> $view @return array<string, mixed> */
    public static function validate(array $view, string $paymentId): array
    {
        if (!self::hasFields($view, [
            'payment_id', 'order_ref', 'status', 'status_version', 'source_amount',
            'created_at', 'activated_at', 'payment_expires_at', 'updated_at',
        ]) || ($view['payment_id'] ?? null) !== $paymentId
            || preg_match('/\Ac[0-9a-z]{20}o\z/D', $paymentId) !== 1
            || ($view['order_ref'] !== null && !is_string($view['order_ref']))
            || !in_array($view['status'], [
                'open', 'partially_paid', 'paid', 'overpaid', 'expired', 'cancelled', 'review_required',
            ], true)
            || !is_int($view['status_version']) || $view['status_version'] < 1
            || !is_array($view['source_amount'])
            || !self::hasFields($view['source_amount'], ['kind', 'currency', 'amount_raw', 'decimals'])
            || $view['source_amount']['kind'] !== 'fiat'
            || !is_string($view['source_amount']['currency'])
            || preg_match('/\A[A-Z]{3}\z/D', $view['source_amount']['currency']) !== 1
            || !is_string($view['source_amount']['amount_raw'])
            || preg_match('/\A[1-9][0-9]{0,77}\z/D', $view['source_amount']['amount_raw']) !== 1
            || !is_int($view['source_amount']['decimals'])
            || $view['source_amount']['decimals'] < 0 || $view['source_amount']['decimals'] > 18
            || !self::validTime($view['created_at'])
            || ($view['activated_at'] !== null && !self::validTime($view['activated_at']))
            || !self::validTime($view['payment_expires_at'])
            || !self::validTime($view['updated_at'])
            || (($view['client_ref'] ?? null) !== null && !is_string($view['client_ref']))) {
            throw new RuntimeException('Invalid authoritative Payment response');
        }
        return $view;
    }

    private static function validTime(mixed $value): bool
    {
        if (!is_string($value)
            || preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}(?:\.[0-9]+)?(?:Z|[+-][0-9]{2}:[0-9]{2})\z/D', $value) !== 1) {
            return false;
        }
        try {
            new DateTimeImmutable($value);
            $errors = DateTimeImmutable::getLastErrors();
            return $errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0);
        } catch (\Exception) {
            return false;
        }
    }

    /** @param array<mixed> $value @param list<string> $required */
    private static function hasFields(array $value, array $required): bool
    {
        if (array_is_list($value)) {
            return false;
        }
        foreach ($required as $name) {
            if (!array_key_exists($name, $value)) {
                return false;
            }
        }
        return true;
    }
}
