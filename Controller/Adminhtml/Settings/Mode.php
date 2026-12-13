<?php

declare(strict_types=1);

namespace TlyPay\Payment\Controller\Adminhtml\Settings;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use TlyPay\Payment\Controller\Adminhtml\Connect\FinishesConnection;
use TlyPay\Payment\Model\AdminWebsites;
use TlyPay\Payment\Model\CheckoutMode;
use TlyPay\Payment\Model\ConnectionError;

/** Saves the Website checkout mode chosen on the option cards. */
class Mode extends Action implements HttpPostActionInterface
{
    use FinishesConnection;

    public const ADMIN_RESOURCE = 'TlyPay_Payment::tlypay';

    public function __construct(
        Context $context,
        private readonly CheckoutMode $modes,
        private readonly AdminWebsites $websites
    ) {
        parent::__construct($context);
    }

    public function execute(): Redirect
    {
        $websiteId = $this->websites->resolve($this->getRequest()->getParam('website'));
        $mode = $this->getRequest()->getParam('checkout_mode');
        try {
            $this->modes->save($websiteId, is_string($mode) ? $mode : '');
        } catch (ConnectionError $err) {
            return $this->finish($websiteId, $err->publicCode);
        }
        return $this->finish($websiteId, 'checkout_mode_saved');
    }
}
