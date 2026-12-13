<?php

declare(strict_types=1);

namespace TlyPay\Payment\Gateway;

use Magento\Framework\UrlInterface;
use Magento\Payment\Gateway\Config\ValueHandlerInterface;
use RuntimeException;

/** Supplies Magento's post-order redirect without exposing the Payment ID in the URL. */
class OrderRedirectHandler implements ValueHandlerInterface
{
    public function __construct(private readonly UrlInterface $urls)
    {
    }

    public function handle(array $subject, $storeId = null): string
    {
        if (($subject['field'] ?? null) !== 'order_place_redirect_url'
            || ($storeId !== null && (!is_int($storeId) || $storeId < 1))) {
            throw new RuntimeException('Invalid Magento Payment redirect request');
        }
        $options = ['_secure' => true];
        if ($storeId !== null) {
            $options['_scope'] = $storeId;
        }
        return $this->urls->getUrl('tlypay/payment/start', $options);
    }
}
