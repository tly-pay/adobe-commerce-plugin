<?php

declare(strict_types=1);

namespace TlyPay\Payment\Controller\Adminhtml\Index;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\View\Result\Page;
use Magento\Framework\View\Result\PageFactory;

/** The Orders tab, the default TLY Pay page; it reads only local tables. */
class Index extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'TlyPay_Payment::tlypay';

    public function __construct(Context $context, private readonly PageFactory $pages)
    {
        parent::__construct($context);
    }

    public function execute(): Page
    {
        $page = $this->pages->create();
        $page->setActiveMenu('TlyPay_Payment::tlypay');
        $page->getConfig()->getTitle()->prepend(__('TLY Pay'));
        return $page;
    }
}
