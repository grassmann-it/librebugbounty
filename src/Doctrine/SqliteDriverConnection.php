<?php

declare(strict_types=1);

namespace App\Doctrine;

use Doctrine\DBAL\Driver\{AbstractException, Exception, Result, Statement};
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractStatementMiddleware;
use SQLite3;

final class SqliteDriverConnection extends AbstractConnectionMiddleware
{
    private bool $deferNextTransaction = false;

    public function exec(string $sql): int|string
    {
        try {
            return parent::exec($sql);
        } catch (Exception $error) {
            throw self::withNativeCode($error, $this->getNativeConnection());
        }
    }

    public function query(string $sql): Result
    {
        try {
            return parent::query($sql);
        } catch (Exception $error) {
            throw self::withNativeCode($error, $this->getNativeConnection());
        }
    }

    public function prepare(string $sql): Statement
    {
        $native = $this->getNativeConnection();
        try {
            $statement = parent::prepare($sql);
        } catch (Exception $error) {
            throw self::withNativeCode($error, $native);
        }
        if (!$native instanceof SQLite3) return $statement;

        return new class($statement, $native) extends AbstractStatementMiddleware {
            public function __construct(Statement $statement, private readonly SQLite3 $native)
            {
                parent::__construct($statement);
            }

            public function execute(): Result
            {
                try {
                    return parent::execute();
                } catch (Exception $error) {
                    throw SqliteDriverConnection::withNativeCode($error, $this->native);
                }
            }
        };
    }

    public static function withNativeCode(Exception $error, mixed $native): Exception
    {
        if ((int) $error->getCode() !== 0 || !$native instanceof SQLite3) return $error;
        // The SQLite3 extension can omit the result code from the thrown exception.
        return new class($error->getMessage(), $error->getSQLState(), $native->lastExtendedErrorCode(), $error) extends AbstractException {};
    }

    public function deferNextTransaction(): void
    {
        $this->deferNextTransaction = true;
    }

    public function beginTransaction(): void
    {
        $sql = $this->deferNextTransaction ? 'BEGIN DEFERRED' : 'BEGIN IMMEDIATE';
        $this->deferNextTransaction = false;
        $this->exec($sql);
    }

    public function commit(): void
    {
        // The transaction was opened through SQL, so close it through SQL as well.
        $this->exec('COMMIT');
    }

    public function rollBack(): void
    {
        $this->exec('ROLLBACK');
    }
}
