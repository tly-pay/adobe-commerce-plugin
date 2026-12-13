<?php

declare(strict_types=1);

namespace TlyPay\Payment\Model;

use RuntimeException;

/** A signed Event of a known local Payment carries invalid Payment fields; retrying cannot fix it. */
final class InvalidWebhookPayment extends RuntimeException
{
}
