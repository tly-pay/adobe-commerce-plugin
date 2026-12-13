<?php

declare(strict_types=1);

namespace TlyPay\Payment\Model;

use RuntimeException;

/** A signed connection check that is malformed or names another Endpoint; retrying cannot fix it. */
final class InvalidConnectionCheck extends RuntimeException
{
}
