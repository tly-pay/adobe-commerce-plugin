<?php

declare(strict_types=1);

namespace TlyPay\Payment\Model;

use InvalidArgumentException;

/** The saved Magento Order that must match its frozen Quote Payment intent. */
final readonly class OrderAssociation
{
    public function __construct(
        public int $websiteId,
        public int $storeViewId,
        public int $quoteId,
        public int $orderId,
        public string $reservedOrderId,
        public string $paymentId,
        public string $currency,
        public string $amountRaw
    ) {
        if ($websiteId < 1 || $storeViewId < 1 || $quoteId < 1 || $orderId < 1
            || preg_match('/\A[\x21-\x7e]{1,64}\z/D', $reservedOrderId) !== 1
            || preg_match('/\Ac[0-9a-z]{20}o\z/D', $paymentId) !== 1
            || preg_match('/\A[A-Z]{3}\z/D', $currency) !== 1
            || preg_match('/\A[1-9][0-9]{0,77}\z/D', $amountRaw) !== 1) {
            throw new InvalidArgumentException('Invalid Magento Order Payment association');
        }
    }
}
