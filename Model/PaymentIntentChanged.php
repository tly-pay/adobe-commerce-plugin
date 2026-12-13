<?php

declare(strict_types=1);

namespace TlyPay\Payment\Model;

use RuntimeException;

/**
 * The Quote changed after its Payment was created and before an order took it: placing the order
 * again first cancels that Payment, then starts a new attempt for the changed Quote.
 */
final class PaymentIntentChanged extends RuntimeException
{
    /** @param array<string, mixed> $saved The bound intent without an order. */
    public function __construct(public readonly array $saved)
    {
        parent::__construct('Quote Payment intent conflicts with current checkout');
    }
}
