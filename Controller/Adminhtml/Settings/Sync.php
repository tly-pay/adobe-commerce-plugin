<?php

declare(strict_types=1);

namespace TlyPay\Payment\Controller\Adminhtml\Settings;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Throwable;
use TlyPay\Payment\Controller\Adminhtml\Connect\FinishesConnection;
use TlyPay\Payment\Model\AdminWebsites;
use TlyPay\Payment\Model\CheckoutIcons;
use TlyPay\Payment\Model\ConnectionError;
use TlyPay\Payment\Model\ConnectionRepository;
use TlyPay\Payment\Model\ConnectionService;

/**
 * Sync with TLY Pay store: re-reads the Store through the connection check, then saves the coins it
 * accepts now as the Website checkout icons. A failed check reports its result code and keeps the
 * previous selection. The title and the coin names switch are not changed.
 */
class Sync extends Action implements HttpPostActionInterface
{
    use FinishesConnection;

    public const ADMIN_RESOURCE = 'TlyPay_Payment::tlypay';

    public function __construct(
        Context $context,
        private readonly ConnectionService $service,
        private readonly ConnectionRepository $repository,
        private readonly CheckoutIcons $icons,
        private readonly AdminWebsites $websites
    ) {
        parent::__construct($context);
    }

    public function execute(): Redirect
    {
        $websiteId = $this->websites->resolve($this->getRequest()->getParam('website'));
        // Without credentials the check cannot run; it would report the same code.
        if ($this->repository->get($websiteId)['api_key'] === '') {
            return $this->finish($websiteId, 'api_key_required');
        }
        try {
            $this->service->refresh($websiteId, time());
            $connection = $this->repository->get($websiteId, true);
            if ($connection['api_key'] === '' || $connection['last_err'] !== '') {
                return $this->finish($websiteId, $connection['last_err'] !== '' ? $connection['last_err'] : 'api_key_required');
            }
            $this->icons->save($websiteId, CheckoutIcons::accepted($connection['payment_assets']));
        } catch (ConnectionError $err) {
            return $this->finish($websiteId, $err->publicCode);
        } catch (Throwable) {
            return $this->finish($websiteId, 'persistence_failed');
        }
        return $this->finish($websiteId, 'checkout_icons_synced');
    }
}
