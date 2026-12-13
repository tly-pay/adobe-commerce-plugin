<?php

declare(strict_types=1);

namespace TlyPay\Payment\Gateway;

use Magento\Payment\Gateway\Validator\Result;
use Magento\Payment\Gateway\Validator\ValidatorInterface;

/** Keeps the gateway handoff limited to one public Payment identity. */
class InitializeValidator implements ValidatorInterface
{
    public function validate(array $validationSubject): Result
    {
        $response = $validationSubject['response'] ?? null;
        return new Result(is_array($response)
            && array_keys($response) === ['payment_id', 'status']
            && is_string($response['payment_id'])
            && preg_match('/\Ac[0-9a-z]{20}o\z/D', $response['payment_id']) === 1
            && is_string($response['status'])
            && in_array($response['status'], [
                'open', 'partially_paid', 'paid', 'overpaid', 'expired', 'cancelled',
                'review_required',
            ], true));
    }
}
