<?php

declare(strict_types=1);

namespace TlyPay\Payment\Model;

/**
 * Selects the bound Endpoint, verifies signed bytes, and persists the Event.
 *
 * After the route, timestamp and signature checks, a connection check (`endpoint.ping`) naming this
 * Website's Endpoint is answered without touching the inbox, and a signed event type this version
 * does not know is acknowledged and ignored, so a newer sender never counts against this store.
 */
class WebhookIntakeService
{
    /** Signed timestamps older or newer than this are rejected, as in every TLY Pay plugin. */
    public const TIMESTAMP_TOLERANCE_SECS = 300;

    public function __construct(
        private readonly WebsiteWebhookBindingService $bindings,
        private readonly WebhookInbox $inbox,
        private readonly ConnectionCheck $check
    ) {
    }

    /** @param array{event_id: string, timestamp: string, signature: string} $headers
     *  @return WebhookInbox::IGNORED|WebhookInbox::STORED|WebhookInbox::DUPLICATE|WebhookInbox::REVIEW
     *      |ConnectionCheckAnswer The inbox outcome, or the answer to a connection check.
     *  @throws InvalidConnectionCheck A malformed check or one that names another Endpoint.
     */
    public function receive(int $websiteId, string $selector, string $requestUrl,
        string $body, array $headers, int $nowSecs): string|ConnectionCheckAnswer
    {
        $binding = $this->bindings->forRequest($websiteId, $selector, $requestUrl);
        $secret = SignedWebhook::authenticate($body, $headers['event_id'], $headers['timestamp'],
            $headers['signature'], $binding->secrets, $nowSecs, self::TIMESTAMP_TOLERANCE_SECS);
        $type = SignedWebhook::type($body);
        if ($type === SignedWebhook::ENDPOINT_PING) {
            if (!hash_equals($binding->endpointId, SignedWebhook::ping($body, $headers['event_id']))) {
                throw new InvalidConnectionCheck('Connection check names another Webhook Endpoint');
            }
            return $this->check->answer($binding->websiteId, $headers['event_id'], $headers['timestamp'],
                $secret);
        }
        if ($type !== null && $type !== SignedWebhook::PAYMENT_UPDATED) {
            return WebhookInbox::IGNORED;
        }
        return $this->inbox->receive($binding->websiteId, $binding->selector, $body,
            $headers, $binding->secrets, $nowSecs, self::TIMESTAMP_TOLERANCE_SECS);
    }
}
