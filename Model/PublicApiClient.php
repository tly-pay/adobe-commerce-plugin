<?php

declare(strict_types=1);

namespace TlyPay\Payment\Model;

use InvalidArgumentException;
use JsonException;
use Magento\Framework\HTTP\Client\Curl;

/**
 * Bounded Public API transport for one Website connection.
 *
 * Every failure is an `ApiError`: a transport failure is `upstream_unavailable`, a 408, 425, 429
 * or 5xx answer is retryable and carries its `Retry-After`, and a 4xx other than 401, 403, 408,
 * 425 and 429 is a `RejectedApiRequest` that a replay cannot change.
 */
final class PublicApiClient
{
    public const TIMEOUT_SECS = 20;
    private const MAX_RESPONSE_BYTES = 65536;
    private const MAX_RETRY_AFTER_SECS = 86400;

    /** Unix time (with fractions) by which every request of this client must have finished. */
    private ?float $deadline = null;

    public function __construct(
        private readonly Curl $http,
        private readonly string $apiOrigin,
        private readonly string $apiKey
    ) {
        if (preg_match('#\Ahttps://[a-z0-9.-]+\z#D', $apiOrigin) !== 1
            || ($apiKey !== '' && preg_match('/\A[\x21-\x7e]+\z/D', $apiKey) !== 1)) {
            throw new InvalidArgumentException('Invalid Store API connection');
        }
    }

    /** A client whose requests share one deadline, as the replays of one Webhook delivery do. */
    public function until(float $deadline): self
    {
        $client = clone $this;
        $client->deadline = $deadline;
        return $client;
    }

    /** @return array<string, mixed> */
    public function getStore(): array
    {
        return $this->requestJson('GET', '/v1/store');
    }

    /**
     * Sends one frozen Payment request; a replay with the same key returns the same Payment.
     * Embedded intents carry the Checkout Origin and a return URL on it; hosted intents carry only
     * the return URL, or nothing when saved before hosted Payments returned to the store.
     */
    public function createPayment(string $orderRef, string $currency, string $amountRaw,
        ?string $checkoutOrigin, ?string $returnUrl, string $clientRef, string $idempotencyKey): string
    {
        if ($orderRef === '' || trim($orderRef) === '' || strlen($orderRef) > 255
            || preg_match('/\A[A-Z]{3}\z/D', $currency) !== 1
            || ($checkoutOrigin !== null && preg_match('/\Ahttps:\/\/[^\/?#]+\z/D', $checkoutOrigin) !== 1)
            || ($checkoutOrigin !== null && $returnUrl === null)
            || ($returnUrl !== null && (strlen($returnUrl) > 2048 || ($checkoutOrigin === null
                ? preg_match('/\Ahttps:\/\/[^\/?#@]+\/[^#]*\z/D', $returnUrl) !== 1
                : !str_starts_with($returnUrl, $checkoutOrigin . '/'))))
            || preg_match(ClientRefRepository::PATTERN, $clientRef) !== 1
            || preg_match('/\A[1-9][0-9]{0,77}\z/D', $amountRaw) !== 1
            || $idempotencyKey === '' || strlen($idempotencyKey) > 255
            || preg_match('/\A[\x21-\x7e]+\z/D', $idempotencyKey) !== 1) {
            throw new InvalidArgumentException('Invalid Payment creation request');
        }
        $body = [
            'order_ref' => $orderRef,
            'source_amount' => [
                'kind' => 'fiat',
                'currency' => $currency,
                'amount_raw' => $amountRaw,
            ],
            'client_ref' => $clientRef,
        ];
        if ($checkoutOrigin !== null) {
            $body['checkout_origin'] = $checkoutOrigin;
        }
        if ($returnUrl !== null) {
            $body['return_url'] = $returnUrl;
        }
        $response = $this->requestJson('POST', '/v1/payments', $body, $idempotencyKey);
        if (!is_string($response['payment_id'] ?? null)
            || preg_match('/\Ac[0-9a-z]{20}o\z/D', $response['payment_id']) !== 1) {
            throw new ApiError('invalid_response', false);
        }
        return $response['payment_id'];
    }

    /** @return array<string, mixed> */
    public function getPayment(string $paymentId): array
    {
        self::requirePaymentId($paymentId);
        return PaymentView::validate($this->requestJson('GET', '/v1/payments/' . $paymentId), $paymentId);
    }

    /**
     * Cancels an open Payment; the answer must show it cancelled or expired. TLY Pay answers 409
     * when the Payment is no longer open.
     *
     * @return array<string, mixed>
     */
    public function cancelPayment(string $paymentId): array
    {
        self::requirePaymentId($paymentId);
        $view = PaymentView::validate($this->requestJson('POST', '/v1/payments/' . $paymentId . '/cancel'), $paymentId);
        if ($view['status'] !== 'cancelled' && $view['status'] !== 'expired') {
            throw new ApiError('invalid_response', false);
        }
        return $view;
    }

    /**
     * Returns the Endpoint status and the TLY Pay role (`active` or `pending`) of a Secret that
     * belongs to it.
     *
     * @return array{status: string, secret_kind: string}
     */
    public function verifyEndpointBinding(string $endpointId, string $secret): array
    {
        if (preg_match('/\Aw[0-9a-z]{16}e\z/D', $endpointId) !== 1
            || preg_match('/\Awhsec_[A-Za-z0-9_-]{26,250}\z/D', $secret) !== 1) {
            throw new InvalidArgumentException('Invalid Webhook Endpoint binding');
        }
        $response = $this->requestJson('POST', '/v1/webhook-endpoints/' . $endpointId . '/verify',
            ['secret' => $secret]);
        if (!self::hasFields($response, ['resource_id', 'status', 'secret_kind'])
            || $response['resource_id'] !== $endpointId
            || !in_array($response['status'], ['active', 'disabled'], true)
            || !in_array($response['secret_kind'], ['active', 'pending'], true)) {
            throw new ApiError('invalid_webhook_binding', false);
        }
        return ['status' => $response['status'], 'secret_kind' => $response['secret_kind']];
    }

    /**
     * Restores a disabled Endpoint of an authorized connection: TLY Pay finds the Endpoint of the
     * URL, re-enables it and issues a new signing Secret. The same Idempotency-Key replays a lost
     * response; after the recovery window the reply carries only the Endpoint ID.
     *
     * @return array{resource_id: string, secret?: string}
     */
    public function repairEndpoint(string $url, string $idempotencyKey): array
    {
        if (!str_starts_with($url, 'https://') || preg_match('/\A[0-9a-f]{64}\z/D', $idempotencyKey) !== 1) {
            throw new InvalidArgumentException('Invalid Webhook Endpoint repair');
        }
        $response = $this->requestJson('POST', '/v1/webhook-endpoints', ['url' => $url], $idempotencyKey);
        if (!is_string($response['resource_id'] ?? null)
            || preg_match('/\Aw[0-9a-z]{16}e\z/D', $response['resource_id']) !== 1
            || (array_key_exists('secret', $response) && (!is_string($response['secret'])
                || preg_match('/\Awhsec_[A-Za-z0-9_-]{26,250}\z/D', $response['secret']) !== 1))) {
            throw new ApiError('invalid_webhook_response', false);
        }
        return array_intersect_key($response, ['resource_id' => true, 'secret' => true]);
    }

    /**
     * Exchanges a proof-bound authorization code for the connection credentials. The installed API
     * Key lets TLY Pay return the same credentials after a lost response.
     *
     * @return array{api_key: string, webhook_endpoint_id: string, webhook_secret: string, pending_webhook_secret: string}
     */
    public function exchangeConnection(string $code, string $verifier, string $redirectUri,
        string $existingApiKey): array
    {
        $response = $this->requestJson('POST', '/v1/plugins/' . Release::PLATFORM . '/exchange', [
            'code' => $code,
            'code_verifier' => $verifier,
            'redirect_uri' => $redirectUri,
            'existing_api_key' => $existingApiKey,
        ], null, false);
        foreach (['api_key', 'webhook_endpoint_id', 'webhook_secret', 'pending_webhook_secret'] as $field) {
            if (!is_string($response[$field] ?? null)
                || ($field !== 'pending_webhook_secret' && $response[$field] === '')) {
                throw new ApiError('invalid_response', false);
            }
        }
        return array_intersect_key($response, array_flip([
            'api_key', 'webhook_endpoint_id', 'webhook_secret', 'pending_webhook_secret',
        ]));
    }

    /**
     * Reads the Endpoint's current Secrets with a proof of one of them; `acknowledge` confirms that
     * this site saved a rotated Secret.
     *
     * @return array{webhook_secret: string, pending_webhook_secret: string}
     */
    public function synchronizeConnection(string $endpointId, string $url, string $secret,
        bool $acknowledge): array
    {
        $response = $this->requestJson('POST', '/v1/plugins/' . Release::PLATFORM . '/connection', [
            'webhook_endpoint_id' => $endpointId,
            'webhook_url' => $url,
            'secret' => $secret,
            'acknowledge' => $acknowledge,
        ]);
        if (!is_string($response['webhook_secret'] ?? null) || $response['webhook_secret'] === ''
            || !is_string($response['pending_webhook_secret'] ?? null)) {
            throw new ApiError('invalid_webhook_response', false);
        }
        return ['webhook_secret' => $response['webhook_secret'],
            'pending_webhook_secret' => $response['pending_webhook_secret']];
    }

    /** Reads a `Retry-After` header as a nonnegative delay; unparseable values are ignored. */
    public static function retryAfterSecs(mixed $header, int $now): ?int
    {
        if (is_array($header)) {
            $header = $header[0] ?? null;
        }
        if (!is_string($header) || trim($header) === '') {
            return null;
        }
        $value = trim($header);
        if (preg_match('/\A[0-9]{1,10}\z/D', $value) === 1) {
            return min((int) $value, self::MAX_RETRY_AFTER_SECS);
        }
        $at = strtotime($value);
        return $at === false ? null : min(max(0, $at - $now), self::MAX_RETRY_AFTER_SECS);
    }

    /** @param array<string, mixed>|null $payload @return array<string, mixed> */
    private function requestJson(string $method, string $path, ?array $payload = null,
        ?string $idempotencyKey = null, bool $authorized = true): array
    {
        if ($authorized && $this->apiKey === '') {
            throw new ApiError('api_key_required', false);
        }
        $headers = ['Accept' => 'application/json'];
        if ($authorized) {
            $headers['Authorization'] = 'Bearer ' . $this->apiKey;
        }
        if ($payload !== null) {
            $headers['Content-Type'] = 'application/json';
        }
        if ($idempotencyKey !== null) {
            $headers['Idempotency-Key'] = $idempotencyKey;
        }
        $body = '';
        $timeoutMs = self::TIMEOUT_SECS * 1000;
        if ($this->deadline !== null) {
            $timeoutMs = min($timeoutMs, (int) floor(($this->deadline - microtime(true)) * 1000));
            if ($timeoutMs < 1) {
                throw new ApiError('upstream_unavailable', true);
            }
        }
        $this->http->setHeaders($headers);
        $this->http->setTimeout(self::TIMEOUT_SECS);
        $this->http->setOptions([
            CURLOPT_TIMEOUT_MS => $timeoutMs,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT_MS => $timeoutMs,
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body): int {
                if (strlen($body) + strlen($chunk) > self::MAX_RESPONSE_BYTES) {
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ]);
        try {
            $url = $this->apiOrigin . $path;
            if ($method === 'GET' && $payload === null) {
                $this->http->get($url);
            } elseif ($method === 'POST') {
                $this->http->post($url, $payload === null ? ''
                    : json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
            } else {
                throw new InvalidArgumentException('Invalid Public API request');
            }
        } catch (InvalidArgumentException $e) {
            throw $e;
        } catch (\Exception) {
            throw new ApiError('upstream_unavailable', true);
        }
        $status = $this->http->getStatus();
        if ($status !== 200) {
            $error = json_decode($body, true, 4);
            $code = is_array($error) && is_string($error['err'] ?? null)
                && preg_match('/\A[a-z0-9_]{1,64}\z/D', $error['err']) === 1 ? $error['err'] : null;
            if ($status >= 400 && $status < 500 && !in_array($status, [401, 403, 408, 425, 429], true)) {
                throw new RejectedApiRequest($status, $code ?? 'request_rejected');
            }
            if ($status === 401 || $status === 403) {
                throw new ApiError($code ?? ($status === 401 ? 'unauthorized' : 'forbidden'), false, $status);
            }
            // Other answers leave the outcome unknown: a replay with the same key may still succeed.
            throw new ApiError($code ?? 'unavailable', true, $status,
                self::retryAfterSecs($this->header('retry-after'), time()));
        }
        try {
            $view = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new ApiError('invalid_response', false, $status);
        }
        if (!is_array($view) || array_is_list($view)) {
            throw new ApiError('invalid_response', false, $status);
        }
        return $view;
    }

    private function header(string $name): mixed
    {
        foreach ($this->http->getHeaders() as $key => $value) {
            if (is_string($key) && strcasecmp($key, $name) === 0) {
                return $value;
            }
        }
        return null;
    }

    /** Requires every listed field; unknown additional fields are ignored for forward compatibility.
     *  @param array<mixed> $value @param list<string> $required */
    public static function hasFields(array $value, array $required): bool
    {
        if (array_is_list($value)) {
            return false;
        }
        foreach ($required as $name) {
            if (!array_key_exists($name, $value)) {
                return false;
            }
        }
        return true;
    }

    private static function requirePaymentId(string $paymentId): void
    {
        if (preg_match('/\Ac[0-9a-z]{20}o\z/D', $paymentId) !== 1) {
            throw new InvalidArgumentException('Invalid Payment ID');
        }
    }
}
