<?php

declare(strict_types=1);

namespace TlyPay\Payment\Controller\Preview;

use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\View\Result\PageFactory;
use Magento\Store\Model\StoreManagerInterface;
use Throwable;
use TlyPay\Payment\Model\Checkout\PaymentMethodView;
use TlyPay\Payment\Model\CheckoutIcons;
use TlyPay\Payment\Model\CheckoutPreview;

/**
 * The storefront preview of the payment method row for the checkout appearance panel:
 * `tlypay/preview/index?token=<token>&marks=<mark>,<mark>&names=<0|1>&title=<text>`.
 *
 * It renders the row Luma checkout shows (title, checkout icons, coin names) on the layout handle
 * `tlypay_preview_index`, so the storefront theme styles it, for the panel to embed in a frame. Only
 * a token the Settings tab issued for the Website of the current Store View is accepted. Each of
 * `marks`, `names` and `title` replaces the saved value when present: an empty `marks` shows no
 * icons, `names` shows or hides the coin names, and `title` is sanitized like the saved title.
 * Only saved settings and the stored connection are read: there is no cart, no order and no TLY Pay
 * request, and nothing is saved. Every answer is uncacheable and excluded from indexing.
 */
class Index implements HttpGetActionInterface
{
    public const BLOCK = 'tlypay.checkout.preview';
    private const MAX_PARAM_BYTES = 1024;

    public function __construct(
        private readonly RequestInterface $request,
        private readonly PageFactory $pages,
        private readonly RawFactory $raws,
        private readonly CheckoutPreview $preview,
        private readonly PaymentMethodView $view,
        private readonly StoreManagerInterface $stores
    ) {
    }

    public function execute(): ResultInterface
    {
        $token = $this->request->getParam('token');
        $websiteId = is_string($token) ? $this->preview->verify($token, time()) : null;
        if ($websiteId === null || !$this->servesWebsite($websiteId)) {
            return $this->refuse(403);
        }
        $marks = $this->request->getParam('marks');
        $names = $this->request->getParam('names');
        $title = $this->request->getParam('title');
        $chosen = null;
        if ($marks !== null) {
            $chosen = !is_string($marks) || strlen($marks) > self::MAX_PARAM_BYTES ? null
                : ($marks === '' ? [] : explode(',', $marks));
            // Only marks as the panel sends them; anything else keeps the fallback of the frame.
            if ($chosen === null || CheckoutIcons::sanitize($chosen) !== $chosen) {
                return $this->refuse(400);
            }
        }
        if (!in_array($names, [null, '0', '1'], true)
            || ($title !== null && (!is_string($title) || strlen($title) > self::MAX_PARAM_BYTES))) {
            return $this->refuse(400);
        }
        $page = $this->pages->create();
        $block = $page->getLayout()->getBlock(self::BLOCK);
        if (!is_object($block)) {
            return $this->refuse(404);
        }
        $block->setData('row', $this->view->row($websiteId, $chosen, $names === null ? null : $names === '1', $title));
        $page->getConfig()->getTitle()->set(__('Checkout preview'));
        return $this->protect($page);
    }

    /** Whether the current Store View belongs to the Website the token was issued for. */
    private function servesWebsite(int $websiteId): bool
    {
        try {
            return (int) $this->stores->getStore()->getWebsiteId() === $websiteId;
        } catch (Throwable) {
            return false;
        }
    }

    /** An empty answer; the panel keeps its plain preview when the frame holds no row. */
    private function refuse(int $status): ResultInterface
    {
        $result = $this->raws->create();
        $result->setHttpResponseCode($status);
        $result->setHeader('Content-Type', 'text/plain; charset=utf-8', true);
        $result->setContents('');
        return $this->protect($result);
    }

    private function protect(ResultInterface $result): ResultInterface
    {
        $result->setHeader('Cache-Control', 'no-store', true);
        $result->setHeader('Referrer-Policy', 'no-referrer', true);
        $result->setHeader('X-Robots-Tag', 'noindex, nofollow', true);
        return $result;
    }
}
