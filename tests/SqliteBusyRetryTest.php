<?php

declare(strict_types=1);

namespace App\Tests;

use App\Service\SqliteBusyRetry;
use PHPUnit\Framework\TestCase;

final class SqliteBusyRetryTest extends TestCase
{
    public function testBusyWorkIsRetriedWithBackoffAndPreparedBeforeEachRetry(): void
    {
        $sleeps = $prepared = [];
        $calls = 0;
        $retry = new SqliteBusyRetry([5, 15, 45], static function (int $s) use (&$sleeps): void { $sleeps[] = $s; });
        $result = $retry->run(static function () use (&$calls): string {
            if (++$calls < 3) throw new \RuntimeException('wrapped', 0, new \RuntimeException('SQLSTATE[HY000]: General error: 5 database is locked'));
            return 'done';
        }, static function (int $attempt) use (&$prepared): void { $prepared[] = $attempt; });
        self::assertSame([true, 'done'], $result);
        self::assertSame([5, 15], $sleeps);
        self::assertSame([1, 2], $prepared);
    }

    public function testPersistentBusyIsSkippedAfterTheLastAttempt(): void
    {
        $sleeps = [];
        $calls = 0;
        $retry = new SqliteBusyRetry([5, 15, 45], static function (int $s) use (&$sleeps): void { $sleeps[] = $s; });
        self::assertSame([false, null], $retry->run(static function () use (&$calls): never {
            ++$calls;
            throw new \RuntimeException('SQLite operation failed with SQLITE_BUSY');
        }));
        self::assertSame(4, $calls);
        self::assertSame([5, 15, 45], $sleeps);
    }

    public function testOtherErrorsAreNotRetried(): void
    {
        $retry = new SqliteBusyRetry([5], static function (): void { self::fail('No sleep expected.'); });
        $this->expectExceptionMessage('constraint failed');
        $retry->run(static fn () => throw new \RuntimeException('UNIQUE constraint failed'));
    }
}
