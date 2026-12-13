<?php

declare(strict_types=1);

namespace TlyPay\Payment\Model;

use RuntimeException;

/** A failed Public API request: a stable public code, its retry classification and `Retry-After`. */
class ApiError extends RuntimeException
{
    public function __construct(
        public readonly string $publicCode,
        public readonly bool $retryable,
        public readonly ?int $httpStatus = null,
        public readonly ?int $retryAfterSecs = null
    ) {
        parent::__construct('TLY Pay request failed: ' . $publicCode);
    }
}
