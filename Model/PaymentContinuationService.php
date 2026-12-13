<?php

declare(strict_types=1);

namespace TlyPay\Payment\Model;

use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\UrlInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use RuntimeException;

/**
 * Restricts payment continuation to the checkout Session's saved payable Order.
 *
 * The embedded checkout reads the Payment of that Order to open the Widget on the checkout page;
 * the start route sends a hosted Payment to the Hosted Checkout page and an embedded one to the
 * local Widget page with a short-lived fragment token.
 */
final readonly class PaymentContinuationService
{
    public function __construct(
        private CheckoutSession $checkout,
        private OrderRepositoryInterface $orders,
        private StoreManagerInterface $stores,
        private PaymentIntentRepository $intents,
        private ReturnTokenRepository $tokens
    ) {
    }

    public function issue(): string
    {
        [$websiteId, $orderId, $paymentId] = $this->current();
        return $this->tokens->issue($websiteId, $orderId, $paymentId);
    }

    /** @return array{payment_id: string, embedded: bool} The Payment of the Session's saved Order. */
    public function payment(): array
    {
        [, , $paymentId, $embedded] = $this->current();
        return ['payment_id' => $paymentId, 'embedded' => $embedded];
    }

    public function resolve(string $token): string
    {
        [$websiteId, $orderId, $paymentId] = $this->current();
        $resolved = $this->tokens->resolve($websiteId, $orderId, $token);
        if ($resolved !== $paymentId) {
            throw new RuntimeException('Magento Payment continuation changed');
        }
        return $resolved;
    }

    /** @return array{int, int, string, bool} */
    private function current(): array
    {
        $orderId = filter_var($this->checkout->getLastOrderId(), FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]);
        $quoteId = filter_var($this->checkout->getLastSuccessQuoteId(), FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]);
        if ($orderId === false || $quoteId === false) {
            throw new RuntimeException('Magento checkout Session has no saved Order');
        }
        $order = $this->orders->get($orderId);
        if (!$order instanceof Order || (int) $order->getId() !== $orderId
            || (int) $order->getQuoteId() !== $quoteId
            || !in_array($order->getState(), [Order::STATE_PENDING_PAYMENT,
                Order::STATE_PAYMENT_REVIEW], true)) {
            throw new RuntimeException('Magento Order is not awaiting payment');
        }
        $payment = $order->getPayment();
        $paymentId = $payment instanceof Payment ? $payment->getLastTransId() : null;
        $storeViewId = (int) $order->getStoreId();
        $store = $storeViewId > 0 ? $this->stores->getStore($storeViewId) : null;
        $currentStore = $this->stores->getStore();
        if (!$payment instanceof Payment || $payment->getMethod() !== 'tly_pay'
            || !is_string($paymentId)
            || preg_match('/\Ac[0-9a-z]{20}o\z/D', $paymentId) !== 1
            || !$store instanceof Store || (int) $store->getId() !== $storeViewId
            || (int) $currentStore->getId() !== $storeViewId
            || (int) $store->getWebsiteId() < 1) {
            throw new RuntimeException('Magento Order Payment is unavailable');
        }
        $websiteId = (int) $store->getWebsiteId();
        $association = $this->intents->getByPaymentId($websiteId, $paymentId);
        $currency = $order->getOrderCurrencyCode();
        $total = $order->getGrandTotal();
        $incrementId = $order->getIncrementId();
        $baseUrl = $store->getBaseUrl(UrlInterface::URL_TYPE_WEB, true);
        if ($association === null || $association['order_id'] !== $orderId
            || $association['quote_id'] !== $quoteId
            || $association['store_view_id'] !== $storeViewId
            || !is_string($currency) || $currency !== $association['source_currency']
            || !is_string($incrementId) || $incrementId !== $association['reserved_order_id']
            || (!is_int($total) && !is_float($total) && !is_string($total))
            || !is_string($baseUrl)) {
            throw new RuntimeException('Magento Order differs from frozen Payment');
        }
        $url = parse_url($baseUrl);
        if (!is_array($url) || ($url['scheme'] ?? null) !== 'https'
            || !is_string($url['host'] ?? null)
            || isset($url['user']) || isset($url['pass']) || isset($url['query'])
            || isset($url['fragment']) || (isset($url['port']) && $url['port'] !== 443)
            || filter_var($url['host'], FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false
            || filter_var($url['host'], FILTER_VALIDATE_IP) !== false
            || ($association['checkout_origin'] !== null
                && 'https://' . strtolower(rtrim($url['host'], '.')) !== $association['checkout_origin'])
            || FiatAmount::fromOrderTotal($total, $association['source_decimals'])
                !== $association['source_amount']) {
            throw new RuntimeException('Magento Order differs from frozen Payment');
        }
        return [$websiteId, $orderId, $paymentId, $association['checkout_origin'] !== null];
    }
}
