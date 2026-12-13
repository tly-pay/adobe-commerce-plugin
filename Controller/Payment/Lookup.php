<?php

declare(strict_types=1);

namespace TlyPay\Payment\Controller\Payment;

use DateTimeImmutable;
use DateTimeZone;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Throwable;
use TlyPay\Payment\Model\PaymentContinuationService;
use TlyPay\Payment\Model\SiteMode;

/** Resolves a fragment token only for the same saved checkout Order. */
class Lookup implements HttpPostActionInterface
{
    public function __construct(
        private readonly RequestInterface $request,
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
        $result->setHeader('X-Server-Time',
            (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.v\Z'), true);
        $token = $this->request->getParam('token');
        if (!is_string($token) || preg_match('/\A[0-9a-f]{64}\z/D', $token) !== 1) {
            return $result->setHttpResponseCode(404)->setData([]);
        }
        try {
            $paymentId = $this->continuation->resolve($token);
            $release = $this->site->release() ?? throw new \RuntimeException('Release is unavailable');
            return $result->setData(['payment_id' => $paymentId,
                'hosted_url' => $release->hostedCheckoutUrl($paymentId)]);
        } catch (Throwable) {
            return $result->setHttpResponseCode(404)->setData([]);
        }
    }
}
