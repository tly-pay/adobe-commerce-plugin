<?php

declare(strict_types=1);

namespace TlyPay\Payment\Model;

use InvalidArgumentException;

/**
 * Freezes one Quote request before a Public API Payment creation call.
 *
 * An embedded intent carries the Store View Origin and the order success URL, so the Widget can
 * open the Payment on this site; a hosted intent carries only the order success URL, which the
 * Hosted Checkout page offers once the Payment is paid. A hosted intent saved before hosted
 * Payments carried it has neither and is replayed that way.
 */
final readonly class PaymentIntent
{
    public string $requestHash;

    public function __construct(
        public int $websiteId,
        public int $storeViewId,
        public int $quoteId,
        public string $reservedOrderId,
        public StoreView $store,
        public string $amountRaw,
        public ?string $checkoutOrigin = null,
        public ?string $returnUrl = null
    ) {
        if ($websiteId < 1 || $storeViewId < 1 || $quoteId < 1
            || preg_match('/\A[\x21-\x7e]{1,64}\z/D', $reservedOrderId) !== 1) {
            throw new InvalidArgumentException('Invalid Magento Quote Payment identity');
        }
        $this->requestHash = self::hashRequest($reservedOrderId, $store->sourceCurrency,
            $amountRaw, $checkoutOrigin, $returnUrl);
    }

    public static function hashRequest(string $orderRef, string $currency, string $amountRaw,
        ?string $checkoutOrigin, ?string $returnUrl): string
    {
        if ($orderRef === '' || strlen($orderRef) > 64
            || preg_match('/\A[\x21-\x7e]+\z/D', $orderRef) !== 1
            || preg_match('/\A[A-Z]{3}\z/D', $currency) !== 1
            || preg_match('/\A[1-9][0-9]{0,77}\z/D', $amountRaw) !== 1) {
            throw new InvalidArgumentException('Invalid frozen Quote Payment request');
        }
        if ($checkoutOrigin !== null && $returnUrl === null) {
            throw new InvalidArgumentException('Invalid frozen Checkout Origin');
        }
        if ($returnUrl === null) {
            return self::hash($orderRef, $currency, $amountRaw, []);
        }
        if ($checkoutOrigin === null) {
            $url = parse_url($returnUrl);
            if (strlen($returnUrl) > 2048 || !is_array($url) || ($url['scheme'] ?? null) !== 'https'
                || !is_string($url['host'] ?? null) || isset($url['user']) || isset($url['pass'])
                || str_contains($returnUrl, '#')) {
                throw new InvalidArgumentException('Invalid frozen return URL');
            }
            return self::hash($orderRef, $currency, $amountRaw, ['return_url' => $returnUrl]);
        }
        $url = parse_url($checkoutOrigin);
        if (!is_array($url) || ($url['scheme'] ?? null) !== 'https'
            || !is_string($url['host'] ?? null)
            || filter_var($url['host'], FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false
            || filter_var($url['host'], FILTER_VALIDATE_IP) !== false
            || isset($url['user']) || isset($url['pass']) || isset($url['query'])
            || isset($url['fragment']) || isset($url['port'])
            || (isset($url['path']) && $url['path'] !== '' && $url['path'] !== '/')) {
            throw new InvalidArgumentException('Invalid frozen Checkout Origin');
        }
        if (strlen($returnUrl) > 2048 || !str_starts_with($returnUrl, $checkoutOrigin . '/')
            || str_contains($returnUrl, '#')) {
            throw new InvalidArgumentException('Invalid frozen return URL');
        }
        return self::hash($orderRef, $currency, $amountRaw,
            ['checkout_origin' => $checkoutOrigin, 'return_url' => $returnUrl]);
    }

    /** @param array<string, string> $checkout */
    private static function hash(string $orderRef, string $currency, string $amountRaw, array $checkout): string
    {
        return hash('sha256', json_encode([
            'order_ref' => $orderRef,
            'source_amount' => ['kind' => 'fiat', 'currency' => $currency, 'amount_raw' => $amountRaw],
        ] + $checkout, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }
}
