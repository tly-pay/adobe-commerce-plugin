<?php

declare(strict_types=1);

namespace TlyPay\Payment\Model;

use InvalidArgumentException;

/** The connected fiat TLY Pay Store as seen from one HTTPS Magento Store View. */
final readonly class StoreView
{
    private function __construct(
        public string $storeId,
        public string $sourceCurrency,
        public int $sourceDecimals,
        /** The Store View Origin, which the embedded Widget may open the Payment from. */
        public string $checkoutOrigin
    ) {
    }

    /**
     * Builds the binding from a saved connection, the Store View secure base URL and its currency.
     *
     * @param array<string, mixed> $connection
     */
    public static function fromConnection(array $connection, string $baseUrl, string $currency): self
    {
        if (!is_string($connection['store_ref'] ?? null)
            || preg_match('/\As[0-9a-z]{16}t\z/D', $connection['store_ref']) !== 1
            || !is_int($connection['decimals'] ?? null)
            || $connection['decimals'] < 0 || $connection['decimals'] > 18
            || preg_match('/\A[A-Z]{3}\z/D', $currency) !== 1) {
            throw new InvalidArgumentException('TLY Store is not ready for this Store View');
        }
        if (($connection['currency'] ?? null) !== $currency) {
            throw new InvalidArgumentException('TLY Store currency differs from Store View');
        }
        return new self($connection['store_ref'], $currency, $connection['decimals'],
            self::origin($baseUrl));
    }

    /** Returns the `https://host` Origin of a public HTTPS Store View URL. */
    public static function origin(string $baseUrl): string
    {
        $url = parse_url($baseUrl);
        if (!is_array($url) || ($url['scheme'] ?? null) !== 'https'
            || !is_string($url['host'] ?? null)
            || isset($url['user']) || isset($url['pass'])
            || isset($url['query']) || isset($url['fragment'])
            || (isset($url['port']) && $url['port'] !== 443)) {
            throw new InvalidArgumentException('Store View base URL must use HTTPS');
        }
        $host = strtolower(rtrim($url['host'], '.'));
        if (filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false
            || filter_var($host, FILTER_VALIDATE_IP) !== false || !str_contains($host, '.')) {
            throw new InvalidArgumentException('Store View base URL must use a public host name');
        }
        return 'https://' . $host;
    }
}
