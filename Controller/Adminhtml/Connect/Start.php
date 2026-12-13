<?php

declare(strict_types=1);

namespace TlyPay\Payment\Controller\Adminhtml\Connect;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use TlyPay\Payment\Model\AdminWebsites;
use TlyPay\Payment\Model\ConnectFlow;
use TlyPay\Payment\Model\ConnectionError;

/** Starts a Website connection after an explicit Admin action and opens the TLY Pay consent page. */
class Start extends Action implements HttpGetActionInterface
{
    use FinishesConnection;

    public const ADMIN_RESOURCE = 'TlyPay_Payment::tlypay';

    public function __construct(
        Context $context,
        private readonly ConnectFlow $flow,
        private readonly AdminWebsites $websites
    ) {
        parent::__construct($context);
    }

    public function execute(): Redirect
    {
        $websiteId = $this->websites->resolve($this->getRequest()->getParam('website'));
        $popup = $this->getRequest()->getParam('popup') === '1';
        $attempt = $this->getRequest()->getParam('attempt');
        $attempt = is_string($attempt) ? $attempt : '';
        try {
            $url = $this->flow->start($websiteId, (int) $this->_auth->getUser()->getId(), $popup, time(), $attempt);
        } catch (ConnectionError $err) {
            return $this->finish($websiteId, $err->publicCode, '', $popup, $attempt);
        }
        $result = $this->resultRedirectFactory->create();
        $result->setUrl($url);
        $result->setHeader('Cache-Control', 'no-store', true);
        return $result;
    }
}
