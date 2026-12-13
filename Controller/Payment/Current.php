<?php

declare(strict_types=1);

namespace TlyPay\Payment\Controller\Payment;

use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Throwable;
use TlyPay\Payment\Model\PaymentContinuationService;
use TlyPay\Payment\Model\SiteMode;

/**
 * Returns the Payment of the checkout Session's just placed Order to the embedded checkout, which
 * opens it in the Widget, and its Hosted Checkout URL as the fallback. Form-key protected POST.
 */
class Current implements HttpPostActionInterface
{
    public function __construct(
        private readonly JsonFactory $results,
        private readonly PaymentContinuationService $continuation,
        private readonly SiteMode $site
    ) {
    }

    public function execute(): Json
    {
        $result = $this->results->create();
        $result->setHeader('Cache-Control', 'no-store', true);
        $result->setHeader('Referrer-Policy', 'no-referrer', true);
        try {
            $payment = $this->continuation->payment();
            $release = $this->site->release() ?? throw new \RuntimeException('Release is unavailable');
            return $result->setData([
                'payment_id' => $payment['payment_id'],
                'embedded' => $payment['embedded'],
                'hosted_url' => $release->hostedCheckoutUrl($payment['payment_id']),
            ]);
        } catch (Throwable) {
            return $result->setHttpResponseCode(404)->setData([]);
        }
    }
}
