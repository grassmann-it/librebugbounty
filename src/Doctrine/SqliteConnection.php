<?php

declare(strict_types=1);

namespace App\Doctrine;

use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\ConnectionLost;

final class SqliteConnection extends Connection
{
    public static function openReadOnly(Connection $connection): Connection
    {
        $path = $connection->getParams()['path'] ?? null;
        if (!is_string($path) || !is_file($path)) throw new \DomainException('The configured SQLite database file could not be found.');
        return DriverManager::getConnection(['driver'=>'pdo_sqlite', 'path'=>$path,
            'driverOptions'=>self::readOnlyOptions() + [\PDO::ATTR_TIMEOUT=>20]]);
    }

    public static function readOnlyOptions(): array
    {
        $openFlags = class_exists(\Pdo\Sqlite::class) ? \Pdo\Sqlite::ATTR_OPEN_FLAGS : \PDO::SQLITE_ATTR_OPEN_FLAGS;
        $readOnly = class_exists(\Pdo\Sqlite::class) ? \Pdo\Sqlite::OPEN_READONLY : \PDO::SQLITE_OPEN_READONLY;
        return [$openFlags=>$readOnly];
    }

    public function restrictToReadOnly(): void
    {
        $driver = $this->getDriver();
        if ($this->isConnected() || !$driver instanceof SqliteDriver) throw new \DomainException('unavailable');
        $driver->restrictToReadOnly();
    }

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
        } catch (\Throwable $error) {
            if (!$wasActive && $this->_conn instanceof SqliteDriverConnection) {
                // DBAL increments its nesting level before sending BEGIN.
                $this->close();
            }

            throw $error;
        }
    }
    public function commit(): void
    {
        $driver = $this->_conn;
        $outer = $this->getTransactionNestingLevel() === 1;
        try {
            parent::commit();
        } catch (\Throwable $error) {
            if ($outer && $driver instanceof SqliteDriverConnection && $this->_conn === $driver) {
                try {
                    if ($this->isTransactionActive()) {
                        $this->rollBack();
                    } else {
                        $driver->rollBack();
                    }
                } catch (\Throwable) {
                    // COMMIT may already have ended the native transaction.
                } finally {
                    $this->close();
                }
            }

            throw $error;
        }
    }

    public function transactional(Closure $func): mixed
    {
        if (!$this->connect() instanceof SqliteDriverConnection) {
            return parent::transactional($func);
        }

        $this->beginTransaction();
        $level = $this->getTransactionNestingLevel();
        try {
            $result = $func($this);
            $this->commit();

            return $result;
        } catch (ConnectionLost $error) {
            throw $error;
        } catch (\Throwable $error) {
            // An outer COMMIT failure has already rolled back and closed.
            if ($this->getTransactionNestingLevel() >= $level) {
                $this->rollBack();
            }
            throw $error;
        }
    }

}
