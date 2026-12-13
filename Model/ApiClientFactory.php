<?php

declare(strict_types=1);

namespace TlyPay\Payment\Model;

use Magento\Framework\HTTP\Client\CurlFactory;

/** Builds Public API clients for the API Origin of the installation's site. */
class ApiClientFactory
{
    public function __construct(
        private readonly CurlFactory $curlFactory,
        private readonly SiteMode $site
    ) {
    }

    /** @throws ConnectionError `connection_unavailable` for an incomplete installation. */
    public function create(string $apiKey): PublicApiClient
    {
        $release = $this->site->release() ?? throw new ConnectionError('connection_unavailable');
        return new PublicApiClient($this->curlFactory->create(), $release->apiOrigin, $apiKey);
    }
}
