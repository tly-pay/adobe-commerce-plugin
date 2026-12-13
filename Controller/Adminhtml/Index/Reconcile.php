<?php

declare(strict_types=1);

namespace TlyPay\Payment\Controller\Adminhtml\Index;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Throwable;
use TlyPay\Payment\Model\AdminWebsites;
use TlyPay\Payment\Model\ConnectionError;
use TlyPay\Payment\Model\PaymentIntentRepository;
use TlyPay\Payment\Model\PaymentSynchronizer;

/** Reads the live Payment of one order and applies a newer status after an explicit Admin request. */
class Reconcile extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'TlyPay_Payment::tlypay';

    public function __construct(
        Context $context,
        private readonly AdminWebsites $websites,
        private readonly PaymentIntentRepository $intents,
        private readonly PaymentSynchronizer $synchronizer
    ) {
        parent::__construct($context);
    }

    public function execute(): Redirect
    {
        $websiteId = $this->websites->resolve($this->getRequest()->getParam('website'));
        $entityId = (int) filter_var($this->getRequest()->getParam('payment'), FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1, 'default' => 0]]);
        try {
            $association = $entityId > 0 ? $this->intents->getById($entityId) : null;
            if ($association === null || $association['website_id'] !== $websiteId || $association['payment_id'] === null) {
                $result = 'reconcile_unavailable';
            } elseif ($this->intents->waiting($association, time())) {
                // TLY Pay asked to wait (Retry-After); a request now would be refused again.
                $result = 'reconcile_waiting';
            } else {
                $result = match ($this->synchronizer->synchronize($association)) {
                    'applied' => 'reconcile_applied',
                    'manual_review' => 'reconcile_review',
                    default => 'reconcile_current',
                };
            }
        } catch (ConnectionError $err) {
            $result = $err->publicCode === 'store_unavailable' ? 'store_unavailable' : 'reconcile_failed';
        } catch (Throwable) {
            $result = 'reconcile_failed';
        }
        $redirect = $this->resultRedirectFactory->create();
        $redirect->setPath('tlypay/index/index', ['_query' => [
            'website' => $websiteId, 'payment' => $entityId, 'tly_result' => $result,
        ]]);
        return $redirect;
    }
}
