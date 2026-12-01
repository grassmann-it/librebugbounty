<?php

namespace App\Repository;

use App\Entity\Finding;
use App\Entity\ScreenshotJob;
use App\Service\ReviewDispositionService;
use App\Value\FindingStatus;
use App\Value\ScreenshotJobStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Doctrine\ORM\Query;

/** @extends ServiceEntityRepository<ScreenshotJob> */
final class ScreenshotJobRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ScreenshotJob::class);
    }

    public function findActiveForFinding(Finding $finding): ?ScreenshotJob
    {
        return $this->findOneBy(['activeKey' => $finding->getId()]);
    }

    /** @return list<ScreenshotJob> */
    public function findRecentByFinding(Finding $finding, ?int $limit = 20, bool $refresh = false): array
    {
        $query = $this->createQueryBuilder('j')
            ->andWhere('j.finding = :finding')
            ->setParameter('finding', $finding)
            ->orderBy('j.requestedAt', 'DESC')
            ->addOrderBy('j.id', 'DESC');
        if ($limit !== null) {
            $query->setMaxResults($limit);
        }

        $result = $query->getQuery();
        if ($refresh) $result->setHint(Query::HINT_REFRESH, true);
        return $result->getResult();
    }

    /** @param list<string> $ids @return array<string, ScreenshotJob> */
    public function latestCurrentForFindings(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $connection = $this->getEntityManager()->getConnection();
        $byFinding = array_filter($connection->fetchAllKeyValue(
            "SELECT f.id, (SELECT j.id FROM screenshot_job j WHERE j.finding_id = f.id
                AND COALESCE(json_extract(CASE WHEN json_valid(j.capture_metadata) THEN j.capture_metadata ELSE '{}' END, '$.pocUrl'), j.url) = COALESCE(f.poc_url, f.url)
                AND COALESCE(json_extract(CASE WHEN json_valid(j.capture_metadata) THEN j.capture_metadata ELSE '{}' END, '$.queuedPocRevision'), 0) = f.poc_revision
                ORDER BY j.requested_at DESC, j.rowid DESC LIMIT 1)
             FROM finding f WHERE f.id IN (SELECT value FROM json_each(:ids))",
            ['ids' => json_encode($ids, JSON_THROW_ON_ERROR)],
        ));
        if ($byFinding === []) {
            return [];
        }
        $findingsByJob = array_flip($byFinding);
        $result = [];
        foreach ($this->findBy(['id' => array_keys($findingsByJob)]) as $job) {
            $result[$findingsByJob[$job->getId()]] = $job;
        }

        return $result;
    }

    public function claimNext(): ?ScreenshotJob
    {
        $connection = $this->getEntityManager()->getConnection();
        return $connection->transactional(function () use ($connection): ?ScreenshotJob {
            // Snapshot the disposition together with the claim, before a
            // defer/resume can interleave between eligibility and capture.
            $connection->executeStatement('UPDATE screenshot_job SET attempts = attempts WHERE 1 = 0');
            return $this->claimNextWithWriter();
        });
    }

    private function claimNextWithWriter(): ?ScreenshotJob
    {
        $connection = $this->getEntityManager()->getConnection();
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $id = $connection->fetchOne(
                // UUIDs are random and requested_at only has second precision. This is a
                // SQLite rowid table, so rowid is the durable insertion-order tie-breaker.
                'SELECT j.id FROM screenshot_job j INNER JOIN finding f ON f.id = j.finding_id WHERE j.status = :status AND '.$this->normalFindingSql().' ORDER BY j.requested_at ASC, j.rowid ASC LIMIT 1',
                ['status' => ScreenshotJobStatus::QUEUED] + self::normalFindingParameters(),
            );
            if (!is_string($id) || $id === '') {
                return null;
            }

            $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
            $updated = $connection->executeStatement(
                // Recheck the persisted finding when claiming: it may have been
                // discarded after selection, even if a managed entity is stale.
                'UPDATE screenshot_job SET status = :running, started_at = :now, attempts = attempts + 1, updated_at = :now WHERE id = :id AND status = :queued AND EXISTS (SELECT 1 FROM finding f WHERE f.id = screenshot_job.finding_id AND '.$this->normalFindingSql().')',
                [
                    'running' => ScreenshotJobStatus::RUNNING,
                    'queued' => ScreenshotJobStatus::QUEUED,
                    'now' => $now,
                    'id' => $id,
                ] + self::normalFindingParameters(),
            );
            if ($updated === 1) {
                $job = $this->find($id);
                if ($job instanceof ScreenshotJob) {
                    $this->getEntityManager()->refresh($job);
                    $revision = ReviewDispositionService::available($connection)
                        ? (int) $connection->fetchOne('SELECT revision FROM finding_review_disposition WHERE finding_id = ?', [$job->getFinding()->getId()])
                        : 0;
                    $metadata = array_merge($job->getCaptureMetadata() ?? [], ['captureDispositionRevision' => $revision]);
                    $connection->executeStatement('UPDATE screenshot_job SET capture_metadata = ? WHERE id = ?', [json_encode($metadata, JSON_THROW_ON_ERROR), $id]);
                    $this->getEntityManager()->refresh($job);
                }

                return $job;
            }
        }

        return null;
    }

    public function failRepeatedlyInterrupted(int $maxAttempts = 3): int
    {
        $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
        $failed = $this->getEntityManager()->getConnection()->executeStatement(
            'UPDATE screenshot_job SET status = :failed, active_key = NULL, finished_at = :now, error_message = :error, updated_at = :now WHERE status = :running AND attempts >= :max_attempts',
            [
                'failed' => ScreenshotJobStatus::FAILED,
                'running' => ScreenshotJobStatus::RUNNING,
                'error' => sprintf('Screenshot worker stopped %d times while processing this job; manual retry is required.', $maxAttempts),
                'now' => $now,
                'max_attempts' => $maxAttempts,
            ],
        );
        if ($failed > 0) {
            $this->getEntityManager()->clear();
        }

        return $failed;
    }

    public function recoverInterrupted(int $maxAttempts = 3): int
    {
        $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');

        $recovered = $this->getEntityManager()->getConnection()->executeStatement(
            'UPDATE screenshot_job SET status = :queued, started_at = NULL, error_message = :error, updated_at = :now WHERE status = :running AND attempts < :max_attempts',
            [
                'queued' => ScreenshotJobStatus::QUEUED,
                'running' => ScreenshotJobStatus::RUNNING,
                'error' => 'Previous screenshot worker stopped before completing this job; queued again.',
                'now' => $now,
                'max_attempts' => $maxAttempts,
            ],
        );
        if ($recovered > 0) {
            $this->getEntityManager()->clear();
        }

        return $recovered;
    }

    public function countByStatus(string $status): int
    {
        return (int) $this->getEntityManager()->getConnection()->fetchOne(
            'SELECT COUNT(j.id) FROM screenshot_job j INNER JOIN finding f ON f.id = j.finding_id WHERE j.status = :status AND '.$this->normalFindingSql(),
            ['status' => $status] + self::normalFindingParameters(),
        );
    }

    /** @return array{queued: int, running: int, failed: int} Read-only counters displayed in the inventory. */
    public function inventoryCounts(): array
    {
        $counts = [ScreenshotJobStatus::QUEUED => 0, ScreenshotJobStatus::RUNNING => 0, ScreenshotJobStatus::FAILED => 0];
        $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            'SELECT j.status, COUNT(j.id) AS total FROM screenshot_job j INNER JOIN finding f ON f.id = j.finding_id'
            .' WHERE j.status IN (:queued, :running, :failed) AND '.$this->normalFindingSql().' GROUP BY j.status',
            ['queued' => ScreenshotJobStatus::QUEUED, 'running' => ScreenshotJobStatus::RUNNING, 'failed' => ScreenshotJobStatus::FAILED] + self::normalFindingParameters(),
        );
        foreach ($rows as $row) {
            $counts[$row['status']] = (int) $row['total'];
        }

        return $counts;
    }

    private function normalFindingSql(): string
    {
        return '(f.manual_assessment IS NULL OR f.manual_assessment <> :discarded) AND f.status NOT IN (:duplicate, :discarded) AND '.\App\Service\FindingWorkPolicy::checksAllowedSql($this->getEntityManager()->getConnection())
            .' AND '.ReviewDispositionService::activeSql($this->getEntityManager()->getConnection());
    }

    /** @return array<string, string> */
    private static function normalFindingParameters(): array
    {
        return ['duplicate' => FindingStatus::DUPLICATE, 'discarded' => FindingStatus::DISCARDED];
    }
}
