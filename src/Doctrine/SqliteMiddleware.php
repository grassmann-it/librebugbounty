<?php

declare(strict_types=1);

namespace App\Doctrine;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\API\SQLite\ExceptionConverter;
use Doctrine\DBAL\Driver\Middleware;
use Psr\Log\LoggerInterface;

final class SqliteMiddleware implements Middleware
{
    private readonly int $busyTimeoutMs;

    public function __construct(
        int $busyTimeoutMs,
        private readonly bool $walEnabled,
        private readonly LoggerInterface $logger,
        private readonly bool $nativeTransactions = false,
    ) {
        $this->busyTimeoutMs = max(1000, min($busyTimeoutMs, 60000));
    }

    public function wrap(Driver $driver): Driver
    {
        // Both SQLite drivers use this converter, including when wrapped by Doctrine's logger or profiler.
        if (!$driver->getExceptionConverter() instanceof ExceptionConverter) {
            return $driver;
        }

        return new SqliteDriver($driver, $this->busyTimeoutMs, $this->walEnabled, $this->logger, $this->nativeTransactions);
    }
}
