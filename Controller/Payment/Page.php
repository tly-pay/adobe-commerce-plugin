<?php

declare(strict_types=1);

namespace TlyPay\Payment\Controller\Payment;

use DateTimeImmutable;
use DateTimeZone;
use Magento\Csp\Api\CspAwareActionInterface;
use Magento\Framework\View\Result\Page as PageResult;
use Magento\Framework\View\Result\PageFactory;
use Magento\Framework\App\Action\HttpGetActionInterface;
use TlyPay\Payment\Model\SiteMode;
use TlyPay\Payment\Model\WidgetCsp;

/** Renders the local Widget page without embedding a Payment ID or token. */
class Page implements HttpGetActionInterface, CspAwareActionInterface
{
    public function __construct(
        private readonly PageFactory $pages,
        private readonly SiteMode $site
    ) {
    }

    /** Extends only this page's CSP; an incomplete release leaves it unchanged and the page fails closed. */
    public function modifyCsp(array $appliedPolicies): array
    {
        return array_merge($appliedPolicies, WidgetCsp::policies($this->site->release()));
    }

    public function execute(): PageResult
    {
        $page = $this->pages->create();
        $page->setHeader('Cache-Control', 'no-store', true);
        $page->setHeader('Referrer-Policy', 'no-referrer', true);
        $page->setHeader('X-Server-Time',
            (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.v\Z'), true);
        $page->getConfig()->getTitle()->set(__('Complete payment'));
        return $page;
    }
}
