<?php

namespace App\Service;

use App\Doctrine\SqliteConnection;
use App\Dto\FindingReadFilter;
use App\Dto\StudioExportOptions;
use App\Entity\Finding;
use App\Value\ReviewState;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Uid\Uuid;

final class FindingBatchService
{
    public const ACTIONS = ['screenshot', 'recheck_due', 'cribrum_reclassify', 'defer', 'export'];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly FindingWorkPolicy $workPolicy,
        private readonly ReviewDispositionService $dispositions,
        private readonly CribrumReclassifyService $cribrum,
        private readonly StudioExportProfileService $exports,
        private readonly LoggerInterface $logger,
    ) {}

    /** @param list<string> $ids */
    public function apply(string $action, array $ids, string $reason): array
    {
        $connection = $this->entityManager->getConnection();
        if (in_array($action, ['screenshot', 'recheck_due'], true)) {
            $existing = $this->existingIds($connection, $ids);

            return $this->forEachId($ids, static fn (string $id): array => isset($existing[$id])
                ? ['skipped', 'action_unavailable'] : ['skipped', 'not_found']);
        }
        if (!in_array($action, ['defer', 'cribrum_reclassify'], true)) {
            throw new \InvalidArgumentException('Unsupported inventory batch action.');
        }

        return $this->forEachId($ids, function (string $id) use ($connection, $action, $reason): array {
            try {
                return $connection->transactional(function () use ($connection, $id, $action, $reason): array {
                    // Reserve the SQLite writer before evaluating policy or
                    // disposition. Each finding commits independently.
                    if ($connection->executeStatement('UPDATE finding SET id = id WHERE id = ?', [$id]) !== 1) {
                        return ['skipped', 'not_found'];
                    }
                    $finding = $this->entityManager->find(Finding::class, $id);
                    $this->entityManager->refresh($finding);

                    if ($finding->isDiscarded()) {
                        return ['skipped', 'archived'];
                    }
                    if (ReviewDispositionService::isDeferred($connection, $id)) {
                        return ['skipped', 'already_deferred'];
                    }
                    if ($finding->getFixedReviewDueAt() !== null || $finding->getReviewState() === ReviewState::MANUAL_CHECKING) {
                        return ['skipped', 'review_protected'];
                    }
                    if (!$this->workPolicy->checksAllowed($finding)) {
                        return ['skipped', 'checks_blocked'];
                    }
                    if ($finding->hasProtectedAssessment()) {
                        return ['skipped', 'review_protected'];
                    }
                    if ($action === 'defer') {
                        $this->dispositions->deferFromInventory($id, $reason);

                        return ['applied', 'deferred'];
                    }

                    $summary = $this->cribrum->reclassify($id);
                    if ($summary['errors'] !== []) {
                        throw new \RuntimeException('Stored evidence could not be reclassified.');
                    }

                    return $summary['processed'] > 0
                        ? ['applied', 'reclassified'] : ['skipped', 'no_observation'];
                });
            } catch (\Throwable $error) {
                $this->logger->error('Inventory batch action failed.', [
                    'action' => $action, 'findingId' => $id, 'exception' => $error,
                ]);

                return ['failed', 'operation_failed'];
            }
        });
    }

    /**
     * @param list<string> $ids
     * @param callable(list<array{id: string, status: string, reason: string}>): void $start
     * @param callable(string): void $write
     */
    public function writeExport(array $ids, callable $start, callable $write): void
    {
        $connection = $this->entityManager->getConnection();
        SqliteConnection::readTransactional($connection, function () use ($connection, $ids, $start, $write): void {
            $existing = $this->existingIds($connection, $ids);
            $start($this->forEachId($ids, static fn (string $id): array => isset($existing[$id])
                ? ['applied', 'exported'] : ['skipped', 'not_found']));
            $this->exports->writeJson(new StudioExportOptions(
                filter: new FindingReadFilter(scope: 'all', selectedIds: array_keys($existing)),
                profile: 'state',
                includeRequestData: true,
                includeAssessment: true,
                includeContact: true,
                includePrivateNotes: false,
                screenshotMode: 'none',
            ), $write);
        });
    }

    /** @param list<string> $ids @return array<string, true> */
    private function existingIds(Connection $connection, array $ids): array
    {
        $ids = array_values(array_unique(array_map('strtolower', array_filter($ids, Uuid::isValid(...)))));

        return array_fill_keys($connection->fetchFirstColumn(
            'SELECT f.id FROM finding f INNER JOIN domain d ON d.id = f.domain_id
             WHERE f.id IN (SELECT value FROM json_each(?)) ORDER BY f.id',
            [json_encode($ids, JSON_THROW_ON_ERROR)],
        ), true);
    }

    /**
     * @param list<string> $ids
     * @param callable(string): array{string, string} $apply
     * @return list<array{id: string, status: string, reason: string}>
     */
    private function forEachId(array $ids, callable $apply): array
    {
        $seen = [];
        $results = [];
        foreach ($ids as $id) {
            $canonical = strtolower($id);
            if (!Uuid::isValid($id)) {
                [$status, $reason] = ['skipped', 'invalid_id'];
            } elseif (isset($seen[$canonical])) {
                [$status, $reason] = ['skipped', 'duplicate_id'];
            } else {
                $seen[$canonical] = true;
                [$status, $reason] = $apply($canonical);
            }
            $results[] = ['id' => $id, 'status' => $status, 'reason' => $reason];
        }

        return $results;
    }
}
