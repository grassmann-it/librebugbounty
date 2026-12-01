<?php

declare(strict_types=1);

namespace App\Tests\Pipeline\A3;

use App\Pipeline\Operator\BundleCandidate;
use App\Pipeline\Operator\ForeignClaimRegistry;
use App\Pipeline\Operator\OperatorDirectory;
use App\Pipeline\Operator\OperatorEvidence;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20261126030000;
use Psr\Log\NullLogger;

final class OperatorFixture implements ForeignClaimRegistry
{
    public \DateTimeImmutable $now;
    public array $foreign = [];
    public array $checks = [];
    public bool $available = true;
    private bool $locked = false;

    public function __construct(private readonly int $lookupDelay = 0)
    {
        $this->now = new \DateTimeImmutable('2026-11-26T10:00:00Z');
    }

    public function synchronized(callable $operation): mixed
    {
        $this->locked = true;
        try {
            return $operation();
        } finally {
            $this->locked = false;
        }
    }

    public function conflict(array $resourceKeys): ?string
    {
        if (!$this->locked || !$this->available) {
            throw new \RuntimeException('Foreign registry unavailable.');
        }
        if ($this->lookupDelay > 0) {
            usleep($this->lookupDelay);
        }
        $this->checks[] = $resourceKeys;
        foreach ($resourceKeys as $key) {
            if (isset($this->foreign[$key])) {
                return $this->foreign[$key];
            }
        }
        return null;
    }

    public static function connection(string $path): Connection
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $path]);
        $db->executeStatement('PRAGMA foreign_keys = ON');
        $db->executeStatement('PRAGMA busy_timeout = 3000');

        return $db;
    }

    public static function migrate(Connection $db, bool $down = false): void
    {
        require_once dirname(__DIR__, 3).'/migrations/Version20261126030000.php';
        $migration = new Version20261126030000($db, new NullLogger());
        $schema = new Schema();
        if ($down) {
            $migration->down($schema);
        } else {
            $migration->up($schema);
        }

        foreach ($migration->getSql() as $query) {
            $db->executeStatement($query->getStatement());
        }
    }

    public function evidence(string $host, string $span = 'address', ?\DateTimeImmutable $expiresAt = null): OperatorEvidence
    {
        return new OperatorEvidence($host, 'https://'.strtolower(rtrim($host, '.')).'/legal', $span,
            hash('sha256', 'synthetic public source on '.$host), $this->now, $expiresAt);
    }

    public function operator(OperatorDirectory $directory, string $key, string $host, string $country = 'DE'): string
    {
        $ref = $directory->recordSeat($key, 'Company '.$key, 'Fixture Road 1', $country, $this->evidence($host))['operatorRef'];
        $directory->recordHost($ref, 'operator', $this->evidence($host, 'operator'));

        return $ref;
    }

    public static function candidate(
        string $finding,
        string $host,
        bool $inScope = true,
        string $guard = 'pass',
        string $gate = 'eligible',
        string $original = '',
    ): BundleCandidate {
        return new BundleCandidate($finding, $host, 'scope:'.$finding, $inScope, $guard, $gate, 2,
            hash('sha256', 'snapshot of '.$finding), hash('sha256', $original ?: 'original of '.$finding));
    }
}
