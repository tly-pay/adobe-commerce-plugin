<?php

declare(strict_types=1);

namespace TlyPay\Payment\Controller\Adminhtml\Index;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\View\Result\Page;
use Magento\Framework\View\Result\PageFactory;
use Throwable;
use TlyPay\Payment\Model\AdminWebsites;
use TlyPay\Payment\Model\ConnectionService;

/** The Settings tab; opening it rechecks the Website connection. */
class Settings extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'TlyPay_Payment::tlypay';

    public function __construct(
        Context $context,
        private readonly PageFactory $pages,
        private readonly AdminWebsites $websites,
        private readonly ConnectionService $service
    ) {
        parent::__construct($context);
    }

    public function execute(): Page
    {
        $websiteId = $this->websites->resolve($this->getRequest()->getParam('website'));
        try {
            $this->service->refresh($websiteId, time());
        } catch (Throwable) {
            // The panels show the stored state; the scheduled check tries again.
        }
        $page = $this->pages->create();
        $page->setActiveMenu('TlyPay_Payment::tlypay');
        $page->getConfig()->getTitle()->prepend(__('TLY Pay'));
        return $page;
    }
}
