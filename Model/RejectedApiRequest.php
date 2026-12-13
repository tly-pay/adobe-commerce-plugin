<?php

declare(strict_types=1);

namespace TlyPay\Payment\Model;

/** TLY Pay definitively rejected a Public API request: a 4xx other than 401, 403, 408, 425, or 429. */
final class RejectedApiRequest extends ApiError
{
    public function __construct(public readonly int $status, string $publicCode = 'request_rejected')
    {
        parent::__construct($publicCode, false, $status);
    }
}
