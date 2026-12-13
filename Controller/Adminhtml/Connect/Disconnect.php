<?php

declare(strict_types=1);

namespace TlyPay\Payment\Controller\Adminhtml\Connect;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use TlyPay\Payment\Model\AdminWebsites;
use TlyPay\Payment\Model\ConnectFlow;

/** Forgets the Website connection after a confirmed Admin request. */
class Disconnect extends Action implements HttpPostActionInterface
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
        if ($this->getRequest()->getParam('confirm') !== '1') {
            return $this->finish($websiteId, 'disconnect_unconfirmed');
        }
        $this->flow->disconnect($websiteId);
        return $this->finish($websiteId, 'disconnected');
    }
}
