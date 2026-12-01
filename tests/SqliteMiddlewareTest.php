<?php

declare(strict_types=1);

namespace App\Tests;

use App\Doctrine\SqliteConnection;
use App\Doctrine\SqliteMiddleware;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\Migrations\DependencyFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class SqliteMiddlewareTest extends KernelTestCase
{
    public function testKernelConfiguresFileConnectionsByDefault(): void
    {
        self::bootKernel();
        $connection = self::getContainer()->get(Connection::class);
        self::assertSame(APP_TEST_ROOT.'/database.sqlite', $connection->getParams()['path'] ?? null);

        self::assertInstanceOf(SqliteConnection::class, $connection);
        self::assertSame(10000, (int) $connection->fetchOne('PRAGMA busy_timeout'));
        self::assertSame('wal', $connection->fetchOne('PRAGMA journal_mode'));
        self::assertSame(1, (int) $connection->fetchOne('PRAGMA synchronous'));
        self::assertSame(2, (int) $connection->fetchOne('PRAGMA temp_store'));
    }

    public function testMigrationsUseConfiguredTimeoutAndNativeTransactionState(): void
    {
        self::bootKernel();
        $migrations = self::getContainer()->get('doctrine.migrations.dependency_factory');
        self::assertInstanceOf(DependencyFactory::class, $migrations);
        self::assertTrue($migrations->getConfiguration()->isAllOrNothing());
        $db = $migrations->getConnection();
        self::assertSame(10000, (int) $db->fetchOne('PRAGMA busy_timeout'));
        $db->beginTransaction();
        try {
            self::assertTrue($db->getNativeConnection()->inTransaction());
        } finally {
            $db->rollBack();
        }
    }

    #[DataProvider('sqliteDrivers')]
    public function testImmediateBeginWaitsForAnotherWriterAndCanBeRetried(string $driver): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with(
            self::stringContains('SQLITE_BUSY'),
            self::callback(static fn (array $context): bool => $context['timeout_ms'] === 1000),
        );
        $config = new Configuration();
        $config->setMiddlewares([new SqliteMiddleware(1, true, $logger)]);
        $params = ['driver' => $driver, 'path' => APP_TEST_ROOT.'/wal-'.$driver.'.sqlite', 'wrapperClass' => SqliteConnection::class];
        $connection = DriverManager::getConnection($params, $config);
        $blocker = DriverManager::getConnection($params, $config);

        try {
            self::assertSame(1000, (int) $connection->fetchOne('PRAGMA busy_timeout'));
            self::assertSame('wal', $connection->fetchOne('PRAGMA journal_mode'));
            $connection->executeStatement('CREATE TABLE sample (value INTEGER)');

            // BEGIN alone must hold the writer lock. A deferred read can still see a snapshot.
            $blocker->beginTransaction();
            self::assertSame(0, SqliteConnection::readTransactional($connection, static fn (Connection $db): int =>
                (int) $db->fetchOne('SELECT COUNT(*) FROM sample')
            ));
            $started = hrtime(true);
            try {
                $connection->beginTransaction();
                self::fail('BEGIN IMMEDIATE unexpectedly acquired a second writer lock.');
            } catch (LockWaitTimeoutException) {
                self::assertGreaterThanOrEqual(900, (hrtime(true) - $started) / 1_000_000);
                self::assertSame(0, $connection->getTransactionNestingLevel());
            }
            $blocker->rollBack();

            $connection->beginTransaction();
            $connection->insert('sample', ['value' => 1]);
            $connection->beginTransaction();
            $connection->insert('sample', ['value' => 2]);
            $connection->rollBack();
            $connection->transactional(static fn (Connection $db) => $db->insert('sample', ['value' => 3]));
            $connection->commit();

            self::assertSame([1, 3], array_map('intval', $blocker->fetchFirstColumn('SELECT value FROM sample ORDER BY value')));
        } finally {
            $connection->close();
            $blocker->close();
        }
    }

    public function testBlockedWalActivationLeavesTheRollbackJournalUsable(): void
    {
        $params = ['driver' => 'pdo_sqlite', 'path' => APP_TEST_ROOT.'/blocked-wal.sqlite'];
        $blocker = DriverManager::getConnection($params);
        $blocker->executeStatement('CREATE TABLE sample (value INTEGER)');
        $blocker->beginTransaction();
        $blocker->insert('sample', ['value' => 1]);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with(self::stringContains('Could not enable SQLite WAL'));
        $config = new Configuration();
        $config->setMiddlewares([new SqliteMiddleware(1000, true, $logger)]);
        $connection = DriverManager::getConnection($params, $config);

        try {
            self::assertSame('delete', $connection->fetchOne('PRAGMA journal_mode'));
            self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM sample'));
            self::assertSame(2, (int) $connection->fetchOne('PRAGMA synchronous'));
        } finally {
            $blocker->rollBack();
            $blocker->close();
            $connection->close();
        }
    }

    public function testNonBusyBeginFailureResetsDbalNesting(): void
    {
        $config = new Configuration();
        $config->setMiddlewares([new SqliteMiddleware(1, false, new NullLogger())]);
        $connection = DriverManager::getConnection([
            'driver' => 'pdo_sqlite', 'path' => APP_TEST_ROOT.'/failed-begin.sqlite', 'wrapperClass' => SqliteConnection::class,
        ], $config);
        $native = $connection->getNativeConnection();
        $native->exec('BEGIN');
        try {
            $connection->beginTransaction();
            self::fail('SQLite must reject a second outer BEGIN.');
        } catch (\Doctrine\DBAL\Exception\DriverException $error) {
            self::assertNotInstanceOf(LockWaitTimeoutException::class, $error);
            self::assertFalse($connection->isTransactionActive());
            self::assertFalse($connection->isConnected());
        } finally {
            $native->exec('ROLLBACK');
        }

        $connection->beginTransaction();
        self::assertTrue($connection->isTransactionActive());
        $connection->rollBack();
    }

    public function testFailedCommitReleasesTheWriterAndPreservesTheOriginalError(): void
    {
        $params = ['driver' => 'pdo_sqlite', 'path' => APP_TEST_ROOT.'/failed-commit.sqlite'];
        $config = new Configuration();
        $config->setMiddlewares([new SqliteMiddleware(1, false, new NullLogger())]);
        $writer = DriverManager::getConnection($params + ['wrapperClass' => SqliteConnection::class], $config);
        $reader = DriverManager::getConnection($params);
        $writer->executeStatement('CREATE TABLE sample (value INTEGER)');
        $reader->beginTransaction();
        $reader->fetchOne('SELECT COUNT(*) FROM sample');

        try {
            $writer->transactional(static fn (Connection $db) => $db->insert('sample', ['value' => 1]));
            self::fail('COMMIT unexpectedly succeeded with an open reader.');
        } catch (LockWaitTimeoutException) {
            self::assertFalse($writer->isTransactionActive());
            self::assertFalse($writer->isConnected());
        } finally {
            $reader->rollBack();
        }

        self::assertSame(0, (int) $writer->fetchOne('SELECT COUNT(*) FROM sample'));
        $writer->transactional(static fn (Connection $db) => $db->insert('sample', ['value' => 2]));
        self::assertSame(2, (int) $reader->fetchOne('SELECT value FROM sample'));
    }

    #[DataProvider('sqliteDrivers')]
    public function testMemoryConnectionsSkipWalAndClampTimeout(string $driver): void
    {
        $config = new Configuration();
        $config->setMiddlewares([new SqliteMiddleware(90000, true, new NullLogger())]);
        $connection = DriverManager::getConnection(['driver' => $driver, 'memory' => true], $config);

        self::assertSame('memory', $connection->fetchOne('PRAGMA journal_mode'));
        self::assertSame(60000, (int) $connection->fetchOne('PRAGMA busy_timeout'));
    }

    public static function sqliteDrivers(): iterable
    {
        yield 'PDO SQLite' => ['pdo_sqlite'];
        if (extension_loaded('sqlite3')) {
            yield 'SQLite3' => ['sqlite3'];
        }
    }
}
