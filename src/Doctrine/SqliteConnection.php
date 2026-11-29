<?php

declare(strict_types=1);

namespace App\Doctrine;

use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;

final class SqliteConnection extends Connection
{
    /** Open a read snapshot without reserving SQLite's writer lock. */
    public static function readTransactional(Connection $connection, Closure $operation): mixed
    {
        if ($connection instanceof self && $connection->isAutoCommit() && !$connection->isTransactionActive()) {
            $driverConnection = $connection->connect();
            if ($driverConnection instanceof SqliteDriverConnection) {
                $driverConnection->deferNextTransaction();
            }
        }

        return $connection->transactional($operation);
    }

    public function beginTransaction(): void
    {
        $wasActive = $this->isTransactionActive();
        try {
            parent::beginTransaction();
        } catch (LockWaitTimeoutException $error) {
            if (!$wasActive && $this->_conn instanceof SqliteDriverConnection) {
                // DBAL increments its nesting level before BEGIN. A busy BEGIN opened no transaction.
                $this->close();
            }

            throw $error;
        }
    }
}
