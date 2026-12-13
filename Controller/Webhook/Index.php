<?php

declare(strict_types=1);

namespace TlyPay\Payment\Controller\Webhook;

use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\Result\RawFactory;
use InvalidArgumentException;
use Throwable;
use TlyPay\Payment\Model\ConnectionCheck;
use TlyPay\Payment\Model\ConnectionCheckAnswer;
use TlyPay\Payment\Model\InvalidConnectionCheck;
use TlyPay\Payment\Model\InvalidWebhookPayment;
use TlyPay\Payment\Model\SignedWebhook;
use TlyPay\Payment\Model\WebhookInbox;
use TlyPay\Payment\Model\WebhookProcessor;
use TlyPay\Payment\Model\WebsiteWebhookBindingService;
use TlyPay\Payment\Model\WebhookIntakeService;

/**
 * The registered Webhook route: GET proves the exact Website URL; POST verifies and stores a signed
 * Event, then applies it to the order at once. Done or ignored Events answer `204`, Events that wait
 * for a retry answer `503`, so TLY Pay delivers them again, and TLY Pay's connection check is
 * answered with `200` and its signed answer.
 */
class Index implements HttpGetActionInterface, HttpPostActionInterface, CsrfAwareActionInterface
{
    public function __construct(
        private readonly Http $request,
        private readonly RawFactory $results,
        private readonly WebsiteWebhookBindingService $bindings,
        private readonly WebhookIntakeService $intake,
        private readonly WebhookProcessor $processor
    ) {
    }

    public function execute(): Raw
    {
        $result = $this->results->create();
        $result->setHeader('Cache-Control', 'no-store', true);
        $website = $this->request->getParam('website');
        $selector = $this->request->getParam('selector');
        $host = $this->request->getHttpHost(false);
        $uri = $this->request->getRequestUri();
        $websiteId = is_string($website) || is_int($website)
            ? filter_var((string) $website, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
            : false;
        if ($websiteId === false || !is_string($selector) || !is_string($host)
            || !is_string($uri) || $uri === '' || $uri[0] !== '/') {
            return $result->setHttpResponseCode(404);
        }
        try {
            $url = $this->request->getScheme() . '://' . $host . $uri;
            $this->bindings->forProbe($websiteId, $selector, $url);
        } catch (Throwable) {
            return $result->setHttpResponseCode(404);
        }
        if ($this->request->isGet()) {
            $result->setHeader('X-TLY-Webhook-Route', 'ready', true);
            return $result->setHttpResponseCode(204);
        }
        $length = $this->request->getHeader('Content-Length');
        if ($length !== false && (!is_string($length)
            || preg_match('/\A(?:0|[1-9][0-9]*)\z/D', $length) !== 1
            || strlen($length) > 10 || (int) $length > SignedWebhook::MAX_BODY_BYTES)) {
            return $result->setHttpResponseCode(413);
        }
        $body = $this->request->getContent();
        if (!is_string($body) || strlen($body) > SignedWebhook::MAX_BODY_BYTES) {
            return $result->setHttpResponseCode(413);
        }
        $eventId = $this->request->getHeader('X-TLY-Webhook-Id');
        $timestamp = $this->request->getHeader('X-TLY-Webhook-Timestamp');
        $signature = $this->request->getHeader('X-TLY-Webhook-Signature');
        if (!is_string($eventId) || !is_string($timestamp) || !is_string($signature)) {
            return $result->setHttpResponseCode(401);
        }
        try {
            $outcome = $this->intake->receive($websiteId, $selector, $url, $body,
                ['event_id' => $eventId, 'timestamp' => $timestamp,
                    'signature' => $signature], time());
        } catch (InvalidArgumentException) {
            return $result->setHttpResponseCode(401);
        } catch (InvalidWebhookPayment | InvalidConnectionCheck) {
            // A signed Event of a known Payment with invalid Payment fields, or a malformed
            // connection check, never becomes valid.
            return $result->setHttpResponseCode(400);
        } catch (Throwable) {
            return $result->setHttpResponseCode(503);
        }
        if ($outcome instanceof ConnectionCheckAnswer) {
            // Sent byte for byte: the acknowledgment signs this exact body.
            $result->setHeader('Content-Type', 'application/json', true);
            $result->setHeader(ConnectionCheck::ACK_HEADER, $outcome->ack, true);
            $result->setContents($outcome->body);
            return $result->setHttpResponseCode(200);
        }
        // Events of other installations or unknown Payments are acknowledged without storage, and an
        // Event stored for manual review is final.
        if (in_array($outcome, [WebhookInbox::IGNORED, WebhookInbox::REVIEW], true)) {
            return $result->setHttpResponseCode(204);
        }
        try {
            $done = $this->processor->processDelivery($selector, $eventId, time());
        } catch (Throwable) {
            $done = false;
        }
        return $result->setHttpResponseCode($done ? 204 : 503);
    }

    public function createCsrfValidationException(RequestInterface $request): ?InvalidRequestException
    {
        return null;
    }

    public function validateForCsrf(RequestInterface $request): ?bool
    {
        return true;
    }
}
