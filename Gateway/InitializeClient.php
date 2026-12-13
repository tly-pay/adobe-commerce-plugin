<?php

declare(strict_types=1);

namespace TlyPay\Payment\Gateway;

use Magento\Payment\Gateway\Command\CommandException;
use Magento\Payment\Gateway\Http\ClientInterface;
use Magento\Payment\Gateway\Http\TransferInterface;
use RuntimeException;
use TlyPay\Payment\Model\FiatAmount;
use TlyPay\Payment\Model\PaymentCreationService;
use TlyPay\Payment\Model\PaymentIntent;
use TlyPay\Payment\Model\WebsiteConnectionService;

/** Reserves one Quote intent, then creates or recovers its authoritative Payment. */
class InitializeClient implements ClientInterface
{
    public function __construct(
        private readonly WebsiteConnectionService $connections,
        private readonly PaymentCreationService $creation
    ) {
    }

    public function placeRequest(TransferInterface $transferObject): array
    {
        $request = $transferObject->getBody();
        if (!is_array($request) || array_keys($request) !== [
            'store_view_id', 'quote_id', 'reserved_order_id', 'currency', 'total',
        ] || !is_int($request['store_view_id']) || !is_int($request['quote_id'])
            || !is_string($request['reserved_order_id']) || !is_string($request['currency'])
            || (!is_int($request['total']) && !is_float($request['total'])
                && !is_string($request['total']))) {
            throw new RuntimeException('Invalid Magento Payment request');
        }
        try {
            $connection = $this->connections->forStoreView(
                $request['store_view_id'], $request['currency']);
            $amountRaw = FiatAmount::fromOrderTotal($request['total'],
                $connection->store->sourceDecimals);
            $intent = new PaymentIntent($connection->websiteId, $connection->storeViewId,
                $request['quote_id'], $request['reserved_order_id'], $connection->store, $amountRaw,
                $connection->checkoutOrigin, $connection->returnUrl);
            $payment = $this->creation->createOrRecover($intent, $connection->api);
        } catch (\Exception $e) {
            throw new CommandException(__('Unable to start payment. Please try again or contact the store.'), $e);
        }
        return ['payment_id' => $payment['payment_id'], 'status' => $payment['status']];
    }
}
