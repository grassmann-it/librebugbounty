<?php

declare(strict_types=1);

namespace App\Doctrine;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\API\ExceptionConverter;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Exception;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\DBAL\Query;
use Psr\Log\LoggerInterface;
use SensitiveParameter;

final class SqliteDriver extends AbstractDriverMiddleware
{
    private bool $readOnly = false;

    public function restrictToReadOnly(): void
    {
        $this->readOnly = true;
    }

    public function __construct(
        Driver $driver,
        private readonly int $busyTimeoutMs,
        private readonly bool $walEnabled,
        private readonly LoggerInterface $logger,
        private readonly bool $nativeTransactions,
    ) {
        parent::__construct($driver);
    }

    public function connect(#[SensitiveParameter] array $params): Connection
    {
        if ($this->readOnly) {
            if (($params['driver'] ?? null) !== 'pdo_sqlite' || !is_file($params['path'] ?? '')) {
                throw new \DomainException('unavailable');
            }
            $params['driverOptions'] = SqliteConnection::readOnlyOptions() + ($params['driverOptions'] ?? []);
        }
        $connection = parent::connect($params);
        if ($this->readOnly) {
            $connection->exec('PRAGMA query_only=ON');
        }
        $this->setPragma($connection, 'busy_timeout', (string) $this->busyTimeoutMs);
        if ($this->nativeTransactions) {
            // Doctrine Migrations needs PDO to track its transaction, and
            // migration status reads must not try to change the journal mode.
            return $connection;
        }
        $path = $params['path'] ?? '';
        if (!$this->readOnly && $this->walEnabled && !($params['memory'] ?? false) && $path !== '' && $path !== ':memory:') {
            if ($this->enableWal($connection)) {
                $this->setPragma($connection, 'synchronous', 'NORMAL');
            }
        }
        $this->setPragma($connection, 'temp_store', 'MEMORY');

        return new SqliteDriverConnection($connection);
    }

    public function getExceptionConverter(): ExceptionConverter
    {
        return new class(parent::getExceptionConverter(), $this->busyTimeoutMs, $this->logger) implements ExceptionConverter {
            public function __construct(
                private readonly ExceptionConverter $converter,
                private readonly int $busyTimeoutMs,
                private readonly LoggerInterface $logger,
            ) {
            }

            public function convert(Exception $exception, ?Query $query): DriverException
            {
                $code = (int) $exception->getCode();
                if (SqliteDriver::isLockCode($code)) {
                    $this->logger->error('SQLite operation failed with SQLITE_BUSY or SQLITE_LOCKED (configured busy_timeout {timeout_ms} ms).', [
                        'timeout_ms' => $this->busyTimeoutMs,
                        'sqlite_code' => $code,
                    ]);
                    return new LockWaitTimeoutException($exception, $query);
                }

                $converted = $this->converter->convert($exception, $query);
                // DBAL's fallback converter also recognises locks from the message alone.
                return $converted instanceof LockWaitTimeoutException ? new DriverException($exception, $query) : $converted;
            }
        };
    }

    public static function isLockCode(int $code): bool
    {
        // Extended SQLite result codes retain the primary result in the low byte.
        return in_array($code & 0xff, [5, 6], true);
    }

    private function setPragma(Connection $connection, string $pragma, string $value): void
    {
        try {
            $connection->exec('PRAGMA '.$pragma.' = '.$value);
        } catch (Exception $error) {
            $this->logger->error('Could not set SQLite PRAGMA {pragma}: {reason}', [
                'pragma' => $pragma,
                'reason' => $error->getMessage(),
            ]);
        }
    }

    private function enableWal(Connection $connection): bool
    {
        try {
            $mode = $this->journalMode($connection);
            if ($mode === 'wal' || $mode === 'memory') {
                return $mode === 'wal';
            }

            $connection->exec('PRAGMA journal_mode = WAL');
            $mode = $this->journalMode($connection);
            if ($mode !== 'wal') {
                $this->logger->error('Could not enable SQLite WAL. Journal mode is {mode}.', ['mode' => $mode ?: 'unknown']);
            }
            return $mode === 'wal';
        } catch (\Exception $error) {
            $this->logger->error('Could not enable SQLite WAL: {reason}', ['reason' => $error->getMessage()]);
            return false;
        }
    }

    private function journalMode(Connection $connection): string
    {
        $result = $connection->query('PRAGMA journal_mode');
        try {
            return strtolower((string) $result->fetchOne());
        } finally {
            $result->free();
        }
    }
}
