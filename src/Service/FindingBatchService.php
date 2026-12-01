<?php

namespace App\Service;

use App\Doctrine\SqliteConnection;
use App\Dto\FindingReadFilter;
use App\Dto\StudioExportOptions;
use App\Entity\Finding;
use App\Value\ReviewState;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\LoggerInterface;
use Symfony\Component\Uid\Uuid;

final class FindingBatchService
{
    public const ACTIONS = ['board_add', 'screenshot', 'recheck_due', 'cribrum_reclassify', 'defer', 'export'];

    public function __construct(
        private readonly ManagerRegistry $doctrine,
        private readonly FindingWorkPolicy $workPolicy,
        private readonly ContactWorklist $board,
        private readonly ReviewDispositionService $dispositions,
        private readonly CribrumReclassifyService $cribrum,
        private readonly StudioExportProfileService $exports,
        private readonly LoggerInterface $logger,
    ) {}

    /** @param list<string> $ids */
    public function apply(string $action, array $ids, string $reason): array
    {
        $connection = $this->entityManager()->getConnection();
        if (in_array($action, ['screenshot', 'recheck_due'], true)) {
            $existing = $this->existingIds($connection, $ids);

            return $this->forEachId($ids, static fn (string $id): array => isset($existing[$id])
                ? ['skipped', 'action_unavailable'] : ['skipped', 'not_found']);
        }
        if (!in_array($action, ['board_add', 'defer', 'cribrum_reclassify'], true)) {
            throw new \InvalidArgumentException('Unsupported inventory batch action.');
        }

        return $this->forEachId($ids, function (string $id) use ($action, $reason): array {
            $manager = $this->entityManager();
            $connection = $manager->getConnection();
            try {
                if ($action === 'cribrum_reclassify') {
                    return $this->reclassify($manager, $id);
                }

                return $connection->transactional(function () use ($manager, $connection, $id, $action, $reason): array {
                    if ($connection->executeStatement('UPDATE finding SET id = id WHERE id = ?', [$id]) !== 1) {
                        return ['skipped', 'not_found'];
                    }
                    $finding = $manager->find(Finding::class, $id);
                    $manager->refresh($finding);
                    $blocked = $this->batchBlocker($connection, $finding, $action);
                    if ($blocked !== null) {
                        return ['skipped', $blocked];
                    }
                    if ($action === 'board_add') {
                        return $this->addToBoard($connection, $id);
                    }
                    $this->dispositions->deferFromInventory($id, $reason);

                    return ['applied', 'deferred'];
                });
            } catch (\Throwable $error) {
                $this->logger->error('Inventory batch action failed.', [
                    'action' => $action, 'findingId' => $id, 'exception' => $error,
                ]);

                return ['failed', 'operation_failed'];
            } finally {
                if ($manager->isOpen()) {
                    $manager->clear();
                } else {
                    $this->doctrine->resetManager();
                }
            }
        });
    }

    private function entityManager(): EntityManagerInterface
    {
        $manager = $this->doctrine->getManager();
        \assert($manager instanceof EntityManagerInterface);
        return $manager;
    }

    private function reclassify(EntityManagerInterface $manager, string $id): array
    {
        $connection = $manager->getConnection();
        $finding = $manager->find(Finding::class, $id);
        if ($finding !== null) {
            $manager->refresh($finding);
        }
        $blocked = $this->batchBlocker($connection, $finding, 'cribrum_reclassify');
        if ($blocked !== null) {
            return ['skipped', $blocked];
        }

        $summary = $this->cribrum->reclassify($id, beforePersist: function (?Finding $current) use ($connection, &$blocked): bool {
            $blocked = $this->batchBlocker($connection, $current, 'cribrum_reclassify');
            return $blocked === null;
        });
        if ($summary['errors'] !== []) {
            throw new \RuntimeException('Stored evidence could not be reclassified.');
        }
        if ($blocked !== null) {
            return ['skipped', $blocked];
        }

        return $summary['processed'] > 0 ? ['applied', 'reclassified'] : ['skipped', 'no_observation'];
    }

    private function batchBlocker(Connection $connection, ?Finding $finding, string $action): ?string
    {
        if ($finding === null) {
            return 'not_found';
        }
        if ($finding->isDiscarded()) {
            return 'archived';
        }
        if (ReviewDispositionService::isDeferred($connection, $finding->getId())) {
            return 'already_deferred';
        }
        if ($finding->getFixedReviewDueAt() !== null || $finding->getReviewState() === ReviewState::MANUAL_CHECKING) {
            return 'review_protected';
        }
        if ($action !== 'board_add') {
            if (!$this->workPolicy->checksAllowed($finding)) {
                return 'checks_blocked';
            }
            if ($finding->hasProtectedAssessment()) {
                return 'review_protected';
            }
        }

        return null;
    }

    /**
     * @param list<string> $ids
     * @param callable(list<array{id: string, status: string, reason: string}>): void $start
     * @param callable(string): void $write
     */
    public function writeExport(array $ids, callable $start, callable $write): void
    {
        $connection = $this->entityManager()->getConnection();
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

    /** @return array{string, string} */
    private function addToBoard(Connection $connection, string $id): array
    {
        if (!$this->board->available()) {
            throw new \LogicException('The contact worklist is unavailable.');
        }
        if (!ContactWorklist::openForFirstContact($connection, $id)) {
            return ['skipped', 'contact_unavailable'];
        }
        return match ($this->board->addResult($id)) {
            'added' => ['applied', 'board_added'],
            'present' => ['skipped', 'already_on_board'],
            'unavailable' => throw new \UnexpectedValueException('Contact worklist membership could not be saved.'),
        };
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
