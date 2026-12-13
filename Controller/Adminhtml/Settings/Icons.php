<?php

declare(strict_types=1);

namespace TlyPay\Payment\Controller\Adminhtml\Settings;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use TlyPay\Payment\Controller\Adminhtml\Connect\FinishesConnection;
use TlyPay\Payment\Model\AdminWebsites;
use TlyPay\Payment\Model\CheckoutAppearance;
use TlyPay\Payment\Model\ConnectionError;

/**
 * Saves the Website checkout appearance: the checkout icons, the title and the coin names switch.
 * The form always posts `checkout_icons_submitted`, so a submission without any `checkout_icons[]`
 * saves an empty selection; the checked marks replace the selection exactly. An unchecked switch
 * posts nothing and saves it off.
 */
class Icons extends Action implements HttpPostActionInterface
{
    use FinishesConnection;

    public const ADMIN_RESOURCE = 'TlyPay_Payment::tlypay';

    public function __construct(
        Context $context,
        private readonly CheckoutAppearance $appearance,
        private readonly AdminWebsites $websites
    ) {
        parent::__construct($context);
    }

    public function execute(): Redirect
    {
        $websiteId = $this->websites->resolve($this->getRequest()->getParam('website'));
        $marks = $this->getRequest()->getParam('checkout_icons') ?? [];
        $title = $this->getRequest()->getParam('checkout_title') ?? '';
        if ($this->getRequest()->getParam('checkout_icons_submitted') !== '1' || !is_array($marks) || !is_string($title)) {
            return $this->finish($websiteId, 'checkout_icons_invalid');
        }
        try {
            $this->appearance->save($websiteId, $marks, $title,
                $this->getRequest()->getParam('checkout_coin_names') === '1');
        } catch (ConnectionError $err) {
            return $this->finish($websiteId, $err->publicCode);
        }
        return $this->finish($websiteId, 'checkout_icons_saved');
    }
}
