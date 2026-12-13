<?php

declare(strict_types=1);

namespace TlyPay\Payment\Controller\Payment;

use DateTimeImmutable;
use DateTimeZone;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\UrlInterface;
use Throwable;
use TlyPay\Payment\Model\PaymentContinuationService;
use TlyPay\Payment\Model\SiteMode;

/**
 * Where the Luma checkout continues after placing the order when it does not open the Widget on the
 * checkout page (hosted mode, or the order's Payment could not be read there): a hosted Payment goes
 * to the Hosted Checkout page, an embedded one to the local Widget page with a fragment token, and a
 * Session without a payable Order to that page's unavailable state.
 */
class Start implements HttpGetActionInterface
{
    public function __construct(
        private readonly PaymentContinuationService $continuation,
        private readonly RedirectFactory $redirects,
        private readonly UrlInterface $urls,
        private readonly SiteMode $site
    ) {
    }

    public function execute()
    {
        try {
            $payment = $this->continuation->payment();
            $release = $this->site->release() ?? throw new \RuntimeException('Release is unavailable');
            $target = $payment['embedded']
                ? $this->urls->getUrl('tlypay/payment/page', ['_secure' => true]) . '#token=' . $this->continuation->issue()
                : $release->hostedCheckoutUrl($payment['payment_id']);
        } catch (Throwable) {
            $target = $this->urls->getUrl('tlypay/payment/page',
                ['_secure' => true, '_query' => ['unavailable' => '1']]);
        }
        $result = $this->redirects->create();
        $result->setUrl($target);
        $result->setHeader('Cache-Control', 'no-store', true);
        $result->setHeader('Referrer-Policy', 'no-referrer', true);
        $result->setHeader('X-Server-Time',
            (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.v\Z'), true);
        return $result;
    }
}
