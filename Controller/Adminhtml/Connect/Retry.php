<?php

declare(strict_types=1);

namespace TlyPay\Payment\Controller\Adminhtml\Connect;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use TlyPay\Payment\Model\AdminWebsites;
use TlyPay\Payment\Model\ConnectFlow;
use TlyPay\Payment\Model\ConnectionError;

/** Repeats the exchange or validation of a pending authorization with the same proof. */
class Retry extends Action implements HttpPostActionInterface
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
        $state = $this->getRequest()->getParam('state');
        try {
            $outcome = $this->flow->retry(is_string($state) ? $state : '',
                (int) $this->_auth->getUser()->getId(), time());
        } catch (ConnectionError $err) {
            $outcome = ['result' => $err->publicCode, 'retry' => '', 'popup' => false, 'website_id' => 0];
        }
        $websiteId = $outcome['website_id'] > 0 ? $outcome['website_id']
            : $this->websites->resolve($this->getRequest()->getParam('website'));
        return $this->finish($websiteId, $outcome['result'], $outcome['retry']);
    }
}
