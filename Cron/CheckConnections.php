<?php

declare(strict_types=1);

namespace TlyPay\Payment\Cron;

use Psr\Log\LoggerInterface;
use Throwable;
use TlyPay\Payment\Model\ConnectionRepository;
use TlyPay\Payment\Model\ConnectionService;

/**
 * Rechecks every saved Website connection whose next check is due: hourly after a success, and
 * earlier after a transient failure (after `Retry-After` or the packaged recovery delay).
 */
class CheckConnections
{
    public function __construct(
        private readonly ConnectionRepository $repository,
        private readonly ConnectionService $service,
        private readonly LoggerInterface $logger
    ) {
    }

    public function execute(): void
    {
        $now = time();
        foreach ($this->repository->websiteIds() as $websiteId) {
            try {
                if ($this->service->due($websiteId, $now)) {
                    $this->service->refresh($websiteId, $now);
                }
            } catch (Throwable $e) {
                $this->logger->warning('TLY Pay connection check did not complete', [
                    'website_id' => $websiteId, 'exception' => $e::class,
                ]);
            }
        }
    }
}
