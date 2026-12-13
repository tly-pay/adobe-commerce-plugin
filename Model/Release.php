<?php

declare(strict_types=1);

namespace TlyPay\Payment\Model;

use InvalidArgumentException;

/**
 * Public release constants that `tools/package.py` writes into `etc/release.json` of the package:
 * the API, app and Checkout Origins, the Test site Origins (from the fixed `release/test-site.json`)
 * and the timing limits.
 *
 * The source tree has no release file and no site host name. A missing or invalid file is an
 * incomplete installation: connection, checkout and notification processing stay unavailable (fail
 * closed), and nothing falls back to a default Origin. current() is the Standard site; forSite()
 * carries the Test site Origins as its Origins in test mode (see SiteMode).
 */
final class Release
{
    public const FILE = __DIR__ . '/../etc/release.json';
    /** HTTPS Origins without a path. */
    public const ORIGINS = ['api_origin', 'console_origin', 'widget_origin'];
    /** The packaged Test site Origins, one per entry of ORIGINS. */
    public const TEST_ORIGINS = ['test_api_origin', 'test_console_origin', 'test_widget_origin'];
    public const SITE_STANDARD = 'standard';
    public const SITE_TEST = 'test';
    /** Integer constants and their inclusive ranges, mirrored by tools/package.py. */
    public const LIMITS = [
        'connection_ttl_secs' => [60, 3600],
        'payment_recovery_delay_secs' => [30, 86400],
        'widget_action_timeout_secs' => [5, 120],
    ];
    public const PLATFORM = 'adobe-commerce';
    private const WIDGET_SCRIPT_PATH = '/widget/crypto-pay.js';

    private static ?string $file = null;
    private static ?self $current = null;
    private static bool $loaded = false;

    private function __construct(
        public readonly string $apiOrigin,
        /** The registered TLY Pay app Origin: connection consent page and Payment links. */
        public readonly string $consoleOrigin,
        /** Checkout Origin: Widget script and Hosted Checkout page. */
        public readonly string $widgetOrigin,
        /** Lifetime of a pending account connection. */
        public readonly int $connectionTtlSecs,
        /** Age after which a scheduled recovery replays a creating Payment intent. */
        public readonly int $paymentRecoveryDelaySecs,
        /** Deadline for loading and opening the Widget before the Hosted fallback. */
        public readonly int $widgetActionTimeoutSecs,
        /** @var list<string> The Test site Origins in the order of ORIGINS. */
        private readonly array $testOrigins
    ) {
    }

    /** Returns the packaged release, or null for an incomplete installation. */
    public static function current(): ?self
    {
        if (!self::$loaded) {
            self::$current = self::load(self::$file ?? self::FILE);
            self::$loaded = true;
        }
        return self::$current;
    }

    /** Points the loader at another release file; tests use a fixture. */
    public static function useFile(?string $file): void
    {
        self::$file = $file;
        self::$loaded = false;
    }

    public static function load(string $file): ?self
    {
        $raw = is_file($file) ? file_get_contents($file) : false;
        $values = is_string($raw) ? json_decode($raw, true, 4) : null;
        $names = array_merge(self::ORIGINS, array_keys(self::LIMITS));
        if (!is_array($values) || array_is_list($values)) {
            return null;
        }
        $keys = array_keys($values);
        sort($keys);
        $expected = array_merge($names, self::TEST_ORIGINS);
        sort($expected);
        if ($keys !== $expected) {
            return null;
        }
        foreach ([...self::ORIGINS, ...self::TEST_ORIGINS] as $name) {
            if (!self::origin($values[$name])) {
                return null;
            }
        }
        foreach (self::LIMITS as $name => [$min, $max]) {
            if (!is_int($values[$name]) || $values[$name] < $min || $values[$name] > $max) {
                return null;
            }
        }
        return new self(...array_map(static fn(string $name): mixed => $values[$name], $names),
            testOrigins: array_map(static fn(string $name): string => $values[$name], self::TEST_ORIGINS));
    }

    /** This release with the Origins of a site mode: the Test site Origins for `test`, else itself. */
    public function forSite(string $mode): self
    {
        if ($mode !== self::SITE_TEST) {
            return $this;
        }
        return new self(...$this->testOrigins, connectionTtlSecs: $this->connectionTtlSecs,
            paymentRecoveryDelaySecs: $this->paymentRecoveryDelaySecs,
            widgetActionTimeoutSecs: $this->widgetActionTimeoutSecs, testOrigins: $this->testOrigins);
    }

    /** The fixed Widget v1 script URL of this release. */
    public function widgetScriptUrl(): string
    {
        return $this->widgetOrigin . self::WIDGET_SCRIPT_PATH;
    }

    /** The exact Hosted Checkout URL `<widget origin>/#payment_id=<id>` of one Payment. */
    public function hostedCheckoutUrl(string $paymentId): string
    {
        if (preg_match('/\Ac[0-9a-z]{20}o\z/D', $paymentId) !== 1) {
            throw new InvalidArgumentException('Invalid Payment ID');
        }
        return $this->widgetOrigin . '/#payment_id=' . rawurlencode($paymentId);
    }

    /** The Payment detail URL in the merchant's TLY Pay. */
    public function consolePaymentUrl(string $paymentId): string
    {
        if (preg_match('/\Ac[0-9a-z]{20}o\z/D', $paymentId) !== 1) {
            throw new InvalidArgumentException('Invalid Payment ID');
        }
        return $this->consoleOrigin . '/payments/detail?resource=payments&ref=' . rawurlencode($paymentId);
    }

    /** The TLY Pay consent page of this platform. */
    public function connectUrl(): string
    {
        return $this->consoleOrigin . '/connect/' . self::PLATFORM;
    }

    /** An exact https Origin with a public host name and nothing after it. */
    private static function origin(mixed $value): bool
    {
        if (!is_string($value) || preg_match('#\Ahttps://[a-z0-9.-]+\z#D', $value) !== 1) {
            return false;
        }
        $host = substr($value, strlen('https://'));
        return filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false
            && filter_var($host, FILTER_VALIDATE_IP) === false
            && str_contains($host, '.');
    }
}
