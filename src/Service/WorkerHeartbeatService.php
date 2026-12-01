<?php

namespace App\Service;

use Doctrine\DBAL\Connection;

/** Per-worker liveness, written independently of the ORM unit of work. */
final class WorkerHeartbeatService
{
    public const RECHECK = 'recheck';
    public const SCREENSHOT = 'screenshot';
    public const REPORT = 'report';
    public const UPDATE = 'update';
    private const MIN_TOUCH_SECONDS = 15;

    public function __construct(private readonly Connection $connection)
    {
    }

    public function touch(string $kind, ?\DateTimeImmutable $at = null, string $workerId = 'default'): void
    {
        $this->write($kind, $workerId, $at ?? new \DateTimeImmutable(), false);
    }

    public function touchIfDue(string $kind, ?\DateTimeImmutable $at = null, string $workerId = 'default'): bool
    {
        return $this->write($kind, $workerId, $at ?? new \DateTimeImmutable(), true);
    }

    public function lastSeen(string $kind, string $workerId = 'default'): ?\DateTimeImmutable
    {
        return $this->read($kind, $workerId)['lastSeen'];
    }

    /** @return array{lastSeen: ?\DateTimeImmutable, startedAt: ?\DateTimeImmutable, generation: ?string} */
    public function read(string $kind, string $workerId): array
    {
        $value = $this->connection->fetchOne('SELECT value FROM setting WHERE id = ?', [$this->key($kind, $workerId)]);
        $signal = is_string($value) && str_starts_with($value, '{') ? json_decode($value, true) : ['seen' => $value];
        $generation = $signal['generation'] ?? null;

        return [
            'lastSeen' => self::date($signal['seen'] ?? null),
            'startedAt' => self::date($signal['start'] ?? null),
            'generation' => is_string($generation) && preg_match('/^[a-f0-9]{64}$/D', $generation) ? $generation : null,
        ];
    }

    public function signal(string $kind, string $workerId, \DateTimeImmutable $at, \DateTimeImmutable $startedAt, string $generation): void
    {
        $this->write($kind, $workerId, $at, false, ['start' => $startedAt->format(DATE_ATOM), 'generation' => $generation]);
    }

    public function ageSeconds(string $kind, ?\DateTimeImmutable $now = null, string $workerId = 'default'): ?int
    {
        $seen = $this->lastSeen($kind, $workerId);
        return $seen === null ? null : max(0, ($now ?? new \DateTimeImmutable())->getTimestamp() - $seen->getTimestamp());
    }

    private static function date(mixed $value): ?\DateTimeImmutable
    {
        if (!is_string($value) || $value === '') {
            return null;
        }
        try {
            return new \DateTimeImmutable($value);
        } catch (\Exception) {
            return null;
        }
    }

    private function write(string $kind, string $workerId, \DateTimeImmutable $at, bool $rateLimited, array $runtime = []): bool
    {
        $at = $at->setTimezone(new \DateTimeZone('UTC'));
        // Atomic upsert also covers simultaneous first starts. No ORM flush,
        // cached Setting entity, or unrelated pending changes are involved.
        $sql = 'INSERT INTO setting (id, value, updated_at) VALUES (:id, :value, :updated)'
            .' ON CONFLICT (id) DO UPDATE SET value = excluded.value, updated_at = excluded.updated_at';
        $seen = $at->format(DATE_ATOM);
        $value = $runtime === [] ? $seen : json_encode(['seen' => $seen] + $runtime, JSON_THROW_ON_ERROR);
        $parameters = ['id' => $this->key($kind, $workerId), 'value' => $value, 'updated' => $at->format('Y-m-d H:i:s')];
        if ($rateLimited) {
            $sql .= ' WHERE setting.value IS NULL OR setting.updated_at <= :cutoff';
            $parameters['cutoff'] = $at->modify('-'.self::MIN_TOUCH_SECONDS.' seconds')->format('Y-m-d H:i:s');
        }

        return $this->connection->executeStatement($sql, $parameters) > 0;
    }

    private function key(string $kind, string $workerId): string
    {
        if (!in_array($kind, [self::RECHECK, self::SCREENSHOT, self::REPORT, self::UPDATE], true)
            || preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $workerId) !== 1) {
            throw new \InvalidArgumentException('Invalid heartbeat worker identity.');
        }

        return 'worker.heartbeat.'.$kind.'.'.$workerId;
    }
}
