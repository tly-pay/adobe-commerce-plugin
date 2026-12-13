<?php

declare(strict_types=1);

namespace TlyPay\Payment\Controller\Adminhtml\Settings;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use TlyPay\Payment\Controller\Adminhtml\Connect\FinishesConnection;
use TlyPay\Payment\Model\AdminWebsites;
use TlyPay\Payment\Model\ConnectionError;
use TlyPay\Payment\Model\SiteMode;

/** Saves the installation's site chosen under Advanced; saved connections stay. */
class Site extends Action implements HttpPostActionInterface
{
    use FinishesConnection;

    public const ADMIN_RESOURCE = 'TlyPay_Payment::tlypay';

    public function __construct(
        Context $context,
        private readonly SiteMode $site,
        private readonly AdminWebsites $websites
    ) {
        parent::__construct($context);
    }

    public function execute(): Redirect
    {
        $websiteId = $this->websites->resolve($this->getRequest()->getParam('website'));
        $mode = $this->getRequest()->getParam('site_mode');
        try {
            $this->site->save(is_string($mode) ? $mode : '');
        } catch (ConnectionError $err) {
            return $this->finish($websiteId, $err->publicCode);
        }
        return $this->finish($websiteId, 'site_saved');
    }
}
