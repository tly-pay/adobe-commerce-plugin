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

/**
 * Completes the authorization that the frontend callback hands over.
 *
 * The request is a cross-site GET without the Admin URL secret key, so this action is public for
 * the key check only; it still requires the signed-in Admin and the ACL, and the state is bound to
 * the Admin session that started the connection.
 */
class Complete extends Action implements HttpGetActionInterface
{
    use FinishesConnection;

    public const ADMIN_RESOURCE = 'TlyPay_Payment::tlypay';

    protected $_publicActions = ['complete'];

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
        $code = $this->getRequest()->getParam('code');
        try {
            $outcome = $this->flow->complete(is_string($state) ? $state : '', is_string($code) ? $code : '',
                (int) $this->_auth->getUser()->getId(), time());
        } catch (ConnectionError $err) {
            $outcome = ['result' => $err->publicCode, 'retry' => '', 'popup' => false, 'website_id' => 0];
        }
        $websiteId = $outcome['website_id'] > 0 ? $outcome['website_id'] : $this->websites->resolve(null);
        return $this->finish($websiteId, $outcome['result'], $outcome['retry'], $outcome['popup'],
            is_string($state) ? substr($state, 0, 16) : '');
    }
}
