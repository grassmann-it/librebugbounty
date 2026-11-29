<?php

namespace App\Repository;

use App\Entity\Finding;
use App\Entity\RetestRun;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\Query;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<RetestRun>
 */
class RetestRunRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, RetestRun::class);
    }

    /**
     * @return list<RetestRun>
     */
    public function findRecentByFinding(Finding $finding, int $limit = 5, bool $refresh = false): array
    {
        // SQLite datetimes have second precision. Persisted insertion order
        // resolves ties without treating random UUIDs as a time sequence.
        $ids = $this->getEntityManager()->getConnection()->fetchFirstColumn(
            'SELECT id FROM retest_run WHERE finding_id = ? ORDER BY COALESCE(finished_at, started_at) DESC, rowid DESC LIMIT '.max(0, $limit),
            [$finding->getId()],
        );
        if ($ids === []) {
            return [];
        }
        $byId = [];
        $runs = $refresh
            ? $this->createQueryBuilder('r')->where('r.id IN (:ids)')->setParameter('ids', $ids)
                ->getQuery()->setHint(Query::HINT_REFRESH, true)->getResult()
            : $this->findBy(['id' => $ids]);
        foreach ($runs as $run) {
            $byId[$run->getId()] = $run;
        }

        return array_values(array_map(static fn (string $id): RetestRun => $byId[$id], $ids));
    }

    /** @param list<string> $knownObservationIds IDs recorded when the manual decision was made, not a claim of sighting. */
    public function hasObservationAfterAssessment(Finding $finding, array $knownObservationIds): bool
    {
        $currentIds = $this->getEntityManager()->getConnection()->fetchFirstColumn(
            'SELECT latest.id FROM retest_run latest INNER JOIN finding f ON f.id = latest.finding_id WHERE latest.finding_id = ? AND '.\App\Service\PocObservation::currentSql($this->getEntityManager()->getConnection()), [$finding->getId()],
        );

        return array_diff($currentIds, $knownObservationIds) !== [];
    }

    public function deleteByFinding(Finding $finding): int
    {
        return $this->createQueryBuilder('r')
            ->delete()
            ->andWhere('r.finding = :finding')
            ->setParameter('finding', $finding)
            ->getQuery()
            ->execute();
    }
}
