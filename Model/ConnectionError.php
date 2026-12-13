<?php

declare(strict_types=1);

namespace TlyPay\Payment\Model;

use RuntimeException;

/**
 * A connection check or authorization failure with a stable code for the Admin feedback.
 *
 * `retryable` means the same check may succeed later without any change (an outage, a lost
 * response, 429); only a non-retryable failure withdraws the payment method.
 */
final class ConnectionError extends RuntimeException
{
    private bool $rejected = false;

    public function __construct(
        public readonly string $publicCode,
        public readonly bool $retryable = false,
        public readonly ?int $retryAfterSecs = null
    ) {
        parent::__construct('TLY Pay connection failed: ' . $publicCode);
    }

    public static function fromApi(ApiError $err, ?string $code = null): self
    {
        $failure = new self($code ?? $err->publicCode, $err->retryable, $err->retryAfterSecs);
        $failure->rejected = $err instanceof RejectedApiRequest;
        return $failure;
    }

    /** Whether TLY Pay definitively rejected the request (a 4xx a replay cannot change). */
    public function rejected(): bool
    {
        return $this->rejected;
    }

    /**
     * A Payment waits for the connection of the TLY Pay Store that created it: the Website is
     * disconnected, connected to another Store, or its API Key is rejected. Waiting is not a failure.
     */
    public static function storeUnavailable(): self
    {
        return new self('store_unavailable', true, 3600);
    }
}
