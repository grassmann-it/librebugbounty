<?php

declare(strict_types=1);

namespace App\Service;

use Doctrine\DBAL\Exception\LockWaitTimeoutException;

/** Retry one unit of work while another writer holds the SQLite lock longer than the busy timeout. */
final class SqliteBusyRetry
{
    public const BACKOFF = [5, 15, 45];

    /** @var callable(int):void */
    private $sleep;

    /** @param list<int> $backoff seconds before each further attempt */
    public function __construct(private readonly array $backoff = self::BACKOFF, ?callable $sleep = null)
    {
        $this->sleep = $sleep ?? static function (int $seconds): void { sleep($seconds); };
    }

    public static function isBusy(\Throwable $error): bool
    {
        for ($e = $error; $e !== null; $e = $e->getPrevious()) {
            if ($e instanceof LockWaitTimeoutException || preg_match('/SQLITE_BUSY|database is locked/i', $e->getMessage())) return true;
        }
        return false;
    }

    /**
     * @template T
     * @param callable():T $work
     * @param callable(int):void $beforeRetry called with the attempt number before each retry
     * @return array{0:bool,1:T|null} [completed, result]; false after the last busy attempt
     */
    public function run(callable $work, ?callable $beforeRetry = null): array
    {
        for ($attempt = 0; ; ++$attempt) {
            try {
                // The preparation for a retry can meet the same lock.
                if ($attempt > 0 && $beforeRetry) $beforeRetry($attempt);
                return [true, $work()];
            } catch (\Throwable $error) {
                if (!self::isBusy($error)) throw $error;
                if ($attempt >= count($this->backoff)) return [false, null];
                ($this->sleep)($this->backoff[$attempt]);
            }
        }
    }
}
