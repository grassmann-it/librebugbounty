<?php

namespace App\Service;

use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Output\OutputInterface;

/** Lifecycle checks at task boundaries for a single console worker process. */
final class WorkerRuntime
{
    private string $generation;
    private \DateTimeImmutable $startedAt;
    private ?array $identity = null;
    private ?string $schemaState = null;
    private int $nextHeartbeat = 0;
    private int $heartbeatInterval = 15;
    private bool $restart = false;

    public function __construct(
        private readonly CodeGeneration $code,
        private readonly MigrationStatus $migrations,
        private readonly WorkerHeartbeatService $heartbeats,
        private readonly WorkerFailure $failures,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function start(string $kind, string $id, bool $continuous, bool $legacyReportHeartbeat = false): void
    {
        $this->startedAt = new \DateTimeImmutable();
        $this->generation = $this->code->current();
        $this->identity = $continuous ? [$kind, $id] : null;
        $this->schemaState = null;
        $slowHeartbeat = $continuous && $kind === WorkerHeartbeatService::REPORT && !$legacyReportHeartbeat;
        $this->heartbeatInterval = $slowHeartbeat ? 60 : 15;
        $this->nextHeartbeat = $slowHeartbeat ? $this->startedAt->getTimestamp() + random_int(0, 15) : 0;
        $this->restart = false;
    }

    public function shouldRestart(OutputInterface $output): bool
    {
        if ($this->restart) return true;
        if ($this->code->current() !== $this->generation) {
            $this->restart = true;
            $output->writeln('Code generation changed. Exiting before claiming another task.');

            return true;
        }

        // Even an idle daemon's heartbeat writes to SQLite. The migration
        // ledger is readable while an atomic upgrade is still in progress.
        if ($this->identity !== null && time() >= $this->nextHeartbeat && $this->schemaReady($output)) {
            $now = new \DateTimeImmutable();
            $this->nextHeartbeat = $now->getTimestamp() + $this->heartbeatInterval;
            try {
                [$kind, $id] = $this->identity;
                $this->heartbeats->signal($kind, $id, $now, $this->startedAt, $this->generation);
            } catch (\Throwable $error) {
                $this->failures->record('Worker heartbeat', $error);
            }
        }

        return false;
    }

    public function schemaReady(OutputInterface $output): bool
    {
        try {
            $pending = $this->migrations->pending();
        } catch (\Throwable $error) {
            if ($this->schemaState !== 'unavailable') {
                $output->writeln('Cannot verify database migrations. Worker tasks are paused.');
                $this->failures->record('Verify worker migrations', $error);
            }
            $this->schemaState = 'unavailable';

            return false;
        }

        if ($pending > 0 && $this->schemaState !== 'pending') {
            $output->writeln(sprintf('Waiting for %d pending database migration(s).', $pending));
            $this->logger->notice('[worker] Waiting for {count} pending database migration(s).', ['count' => $pending]);
        }
        $this->schemaState = $pending > 0 ? 'pending' : 'ready';

        return $pending === 0;
    }

    /** Return false if a deploy or shutdown interrupted the wait. */
    public function idle(int $microseconds, callable $stopping, OutputInterface $output): bool
    {
        while (!$stopping() && !$this->shouldRestart($output)) {
            if ($microseconds <= 0) {
                return true;
            }
            $chunk = min(2_000_000, $microseconds);
            usleep($chunk);
            $microseconds -= $chunk;
        }

        return false;
    }
}
