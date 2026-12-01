<?php

namespace App\Repository;

use App\Entity\Domain;
use App\Entity\Finding;
use App\Entity\GmailDraftFollowUp;
use App\Service\GmailDraftTracking;
use App\Value\EvidenceKind;
use App\Value\FindingStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\Query\Expr\Join;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Finding>
 */
class FindingRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Finding::class);
    }

    public function findOneByDomainAndUrl(Domain $domain, string $url): ?Finding
    {
        return $this->createQueryBuilder('f')
            ->andWhere('f.domain = :domain')
            ->andWhere('f.url = :url')
            ->setParameter('domain', $domain)
            ->setParameter('url', $url)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    public function countAllFindings(): int
    {
        return $this->countByCriteria(null, null, null);
    }

    /**
     * @param list<string> $statuses
     */
    public function countByStatuses(array $statuses): int
    {
        if ($statuses === []) {
            return 0;
        }

        $qb = $this->createQueryBuilder('f')->select('COUNT(f.id)');
        $conditions = [];
        $normalStatuses = array_values(array_diff($statuses, [FindingStatus::DUPLICATE, FindingStatus::DISCARDED]));
        if ($normalStatuses !== []) {
            $conditions[] = '(f.status IN (:statuses) AND '.self::nonDiscardedCondition('f').')';
            $qb->setParameter('statuses', $normalStatuses);
            $this->setDiscardedParameters($qb);
        }
        if (in_array(FindingStatus::DUPLICATE, $statuses, true)) {
            $conditions[] = '(f.status = :duplicateStatus OR (f.manualAssessment = :discardedAssessment AND f.discardReason = :duplicateStatus))';
            $qb->setParameter('duplicateStatus', FindingStatus::DUPLICATE)
                ->setParameter('discardedAssessment', 'discarded');
        }
        if (in_array(FindingStatus::DISCARDED, $statuses, true)) {
            $conditions[] = self::discardedCondition('f');
            $this->setDiscardedParameters($qb);
        }
        $qb->andWhere(implode(' OR ', $conditions));

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    public function countByBucket(string $bucket): int
    {
        return $this->countByCriteria(null, null, $bucket);
    }

    /**
     * @return list<Finding>
     */
    public function findByDomainAndStatus(?Domain $domain = null, ?string $status = null, ?string $type = null, ?string $severity = null): array
    {
        $qb = $this->createQueryBuilder('f')
            ->addSelect('d')
            ->innerJoin('f.domain', 'd')
            ->orderBy('f.submittedAt', 'DESC')
            ->addOrderBy('f.createdAt', 'DESC');

        if ($domain) {
            $qb->andWhere('f.domain = :domain')->setParameter('domain', $domain);
        }

        $this->applyReadableStatus($qb, $status);

        if ($type) {
            $qb->andWhere('f.type = :type')->setParameter('type', $type);
        }

        if ($severity) {
            $qb->andWhere('f.severity = :severity')->setParameter('severity', $severity);
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * @return list<Finding>
     */
    public function findPageByDomainAndStatus(?string $domainQuery = null, ?string $status = null, ?string $bucket = null, int $limit = 50, int $offset = 0): array
    {
        return $this->buildListQuery($domainQuery, $status, $bucket, $limit, $offset)->getQuery()->getResult();
    }

    public function countByDomainAndStatus(?string $domainQuery = null, ?string $status = null, ?string $bucket = null): int
    {
        return $this->countByCriteria($domainQuery, $status, $bucket);
    }

    public function countUncheckedFindings(): int
    {
        return $this->countByBucket('unchecked');
    }

    private function buildListQuery(?string $domainQuery, ?string $status, ?string $bucket, int $limit, int $offset)
    {
        $qb = $this->createQueryBuilder('f')
            ->addSelect('d')
            ->innerJoin('f.domain', 'd')
            ->orderBy('f.submittedAt', 'DESC')
            ->addOrderBy('f.createdAt', 'DESC')
            ->setMaxResults($limit)
            ->setFirstResult(max(0, $offset));

        $this->applyFilters($qb, $domainQuery, $status, $bucket);

        return $qb;
    }

    private function countByCriteria(?string $domainQuery, ?string $status, ?string $bucket): int
    {
        $qb = $this->createQueryBuilder('f')
            ->select('COUNT(f.id)')
            ->innerJoin('f.domain', 'd');

        $this->applyFilters($qb, $domainQuery, $status, $bucket);

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    private function applyFilters(QueryBuilder $qb, ?string $domainQuery, ?string $status, ?string $bucket): void
    {
        $domainQuery = $domainQuery !== null ? trim($domainQuery) : null;
        if ($domainQuery !== null && $domainQuery !== '') {
            $qb->andWhere('LOWER(d.hostname) LIKE :domainQuery')
                ->setParameter('domainQuery', '%'.strtolower($domainQuery).'%');
        }

        $this->applyReadableStatus($qb, $status);

        if ($bucket === null || $bucket === '') {
            return;
        }

        match ($bucket) {
            'open' => $qb->andWhere('f.status IN (:openStatuses)')
                ->andWhere('(f.reviewState IS NULL OR f.reviewState = :manuallyCheckedReviewState)')
                ->andWhere('f.lastRetestedAt IS NOT NULL')
                ->setParameter('openStatuses', FindingStatus::openValues())
                ->setParameter('manuallyCheckedReviewState', \App\Value\ReviewState::MANUALLY_CHECKED),
            'fixed' => $qb->andWhere('f.status = :fixedStatus')
                ->setParameter('fixedStatus', FindingStatus::FIXED),
            'manual_review' => $qb->andWhere('f.reviewState = :manualReviewState')
                ->setParameter('manualReviewState', 'manual_checking'),
            'unchecked' => $qb->andWhere('f.lastRetestedAt IS NULL'),
            default => throw new \InvalidArgumentException(sprintf('Unsupported bucket "%s".', $bucket)),
        };
    }

    /**
     * @return list<Finding>
     */
    public function findOpenFindingsWithoutEvidence(int $limit = 20): array
    {
        $qb = $this->createQueryBuilder('f')
            ->select('DISTINCT f')
            ->addSelect('d')
            ->innerJoin('f.domain', 'd')
            ->leftJoin('f.evidence', 'e')
            ->andWhere('f.status IN (:statuses)')
            ->andWhere('e.id IS NULL')
            ->setParameter('statuses', FindingStatus::openValues())
            ->setMaxResults($limit)
            ->orderBy('f.submittedAt', 'ASC')
            ->addOrderBy('f.createdAt', 'ASC');
        $this->excludeDiscarded($qb);

        return $qb->getQuery()->getResult();
    }

    public function countOpenFindingsForDomain(Domain $domain): int
    {
        $qb = $this->createQueryBuilder('f')
            ->select('COUNT(f.id)')
            ->andWhere('f.domain = :domain')
            ->andWhere('f.status IN (:statuses)')
            ->andWhere('(f.reviewState IS NULL OR f.reviewState = :manuallyCheckedReviewState)')
            ->setParameter('domain', $domain)
            ->setParameter('statuses', FindingStatus::openValues())
            ->setParameter('manuallyCheckedReviewState', \App\Value\ReviewState::MANUALLY_CHECKED);
        $this->excludeDiscarded($qb);

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    /**
     * @return list<Finding>
     */
    public function findDueForRetest(?\DateTimeImmutable $olderThan = null, ?Domain $domain = null, ?string $status = null, int $limit = 20): array
    {
        $olderThan ??= new \DateTimeImmutable('-30 days');

        $qb = $this->createQueryBuilder('f')
            ->addSelect('d')
            ->innerJoin('f.domain', 'd')
            ->andWhere('f.status IN (:statuses)')
            ->andWhere('(f.lastRetestedAt IS NULL OR f.lastRetestedAt <= :olderThan)')
            ->setParameter('statuses', FindingStatus::openValues())
            ->setParameter('olderThan', $olderThan)
            ->setMaxResults($limit)
            ->orderBy('f.lastRetestedAt', 'ASC')
            ->addOrderBy('f.submittedAt', 'ASC')
            ->addOrderBy('f.createdAt', 'ASC');

        if ($domain) {
            $qb->andWhere('f.domain = :domain')->setParameter('domain', $domain);
        }

        if ($status) {
            $qb->andWhere('f.status = :status')->setParameter('status', $status);
        }

        $this->excludeDiscarded($qb);
        $this->excludeWorkRestricted($qb);

        return $qb->getQuery()->getResult();
    }

    /**
     * Findings whose scheduled stock recheck is due, oldest first.
     *
     * @return list<Finding>
     */
    public function findDueForRecheck(\DateTimeImmutable $now, int $limit = 25, bool $requestedOnly = false): array
    {
        $qb = $this->createQueryBuilder('f')
            ->addSelect('d')
            ->innerJoin('f.domain', 'd')
            ->andWhere('f.nextDueAt IS NOT NULL')
            ->andWhere('f.nextDueAt <= :now')
            ->setParameter('now', $now)
            ->setMaxResults($limit)
            ->orderBy('f.nextDueAt', 'ASC')
            ->addOrderBy('f.createdAt', 'ASC');
        if ($requestedOnly) {
            if (!GmailDraftTracking::available($this->getEntityManager()->getConnection())) return [];
            $qb->andWhere('EXISTS (SELECT gr.attemptId FROM '.GmailDraftFollowUp::class.' gr WHERE gr.finding = f AND gr.retestRequestedAt IS NOT NULL)');
        }
        $this->excludeWorkRestricted($qb);
        return $qb->getQuery()->getResult();
    }

    /**
     * @return list<Finding>
     */
    public function findAllForBrowserRetest(?Domain $domain = null, ?string $status = null, int $limit = 1000): array
    {
        $qb = $this->createQueryBuilder('f')
            ->addSelect('d')
            ->innerJoin('f.domain', 'd')
            ->orderBy('f.submittedAt', 'ASC')
            ->addOrderBy('f.createdAt', 'ASC')
            ->setMaxResults($limit);

        if ($domain) {
            $qb->andWhere('f.domain = :domain')->setParameter('domain', $domain);
        }

        if ($status) {
            $qb->andWhere('f.status = :status')->setParameter('status', $status);
        }

        $this->excludeDiscarded($qb);
        $this->excludeWorkRestricted($qb);

        return $qb->getQuery()->getResult();
    }

    /**
     * @return list<Finding>
     */
    public function findAllWithoutScreenshotEvidence(?Domain $domain = null, ?string $status = null, int $limit = 1000): array
    {
        return $this->findAllWithoutScreenshotEvidenceByStatuses($domain, $status !== null ? [$status] : [], $limit);
    }

    /**
     * @param list<string> $statuses
     * @return list<Finding>
     */
    public function findAllWithoutScreenshotEvidenceByStatuses(?Domain $domain = null, array $statuses = [], int $limit = 1000): array
    {
        $qb = $this->createQueryBuilder('f')
            ->distinct()
            ->addSelect('d')
            ->innerJoin('f.domain', 'd')
            ->leftJoin('f.evidence', 'e', Join::WITH, 'e.kind = :screenshotKind')
            ->andWhere('e.id IS NULL')
            ->setParameter('screenshotKind', EvidenceKind::SCREENSHOT)
            ->orderBy('f.submittedAt', 'ASC')
            ->addOrderBy('f.createdAt', 'ASC')
            ->setMaxResults($limit);

        if ($domain) {
            $qb->andWhere('f.domain = :domain')->setParameter('domain', $domain);
        }

        $statuses = array_values(array_filter($statuses, static fn (string $status): bool => $status !== ''));
        if ($statuses !== []) {
            $qb->andWhere('f.status IN (:statuses)')->setParameter('statuses', $statuses);
        }

        $this->excludeDiscarded($qb);
        $this->excludeWorkRestricted($qb);

        return $qb->getQuery()->getResult();
    }

    /**
     * @return list<Finding>
     */
    public function findAllOrdered(int $limit = 1000): array
    {
        $qb = $this->createQueryBuilder('f')
            ->addSelect('d')
            ->innerJoin('f.domain', 'd')
            ->orderBy('f.submittedAt', 'ASC')
            ->addOrderBy('f.createdAt', 'ASC')
            ->setMaxResults($limit);
        $this->excludeDiscarded($qb);
        $this->excludeDeferred($qb);

        return $qb->getQuery()->getResult();
    }

    private function excludeDeferred(QueryBuilder $qb): void
    {
        if (!\App\Service\ReviewDispositionService::available($this->getEntityManager()->getConnection())) return;
        $qb->andWhere('NOT EXISTS (SELECT rd.revision FROM App\\Entity\\ReviewDisposition rd WHERE rd.finding = f AND rd.state = :deferredReviewState)')->setParameter('deferredReviewState', 'deferred');
    }

    private function excludeWorkRestricted(QueryBuilder $qb): void
    {
        $this->excludeDeferred($qb);
        if (!\App\Service\FindingWorkPolicy::available($this->getEntityManager()->getConnection())) return;
        $qb->leftJoin(\App\Entity\FindingFollowUp::class, 'fw', Join::WITH, 'fw.finding = f')
            ->leftJoin(\App\Entity\DomainWorkRestriction::class, 'dw', Join::WITH, 'dw.hostname = LOWER(d.hostname)')
            ->andWhere("(fw.pursuit IS NULL OR fw.pursuit <> 'closed') AND (fw.checksBlocked IS NULL OR fw.checksBlocked = false)")
            ->andWhere('(dw.checksBlocked IS NULL OR dw.checksBlocked = false)');
    }

    private function applyReadableStatus(QueryBuilder $qb, ?string $status): void
    {
        if ($status === FindingStatus::DISCARDED) {
            $qb->andWhere(self::discardedCondition('f'));
            $this->setDiscardedParameters($qb);

            return;
        }
        if ($status === FindingStatus::DUPLICATE) {
            $qb->andWhere('f.status = :status OR (f.manualAssessment = :discardedAssessment AND f.discardReason = :status)')
                ->setParameter('status', $status)
                ->setParameter('discardedAssessment', 'discarded');

            return;
        }

        $this->excludeDiscarded($qb);
        if ($status !== null && $status !== '') {
            $qb->andWhere('f.status = :status')->setParameter('status', $status);
        }
    }

    private function excludeDiscarded(QueryBuilder $qb): void
    {
        $qb->andWhere(self::nonDiscardedCondition('f'));
        $this->setDiscardedParameters($qb);
    }

    private function setDiscardedParameters(QueryBuilder $qb): void
    {
        $qb->setParameter('discardedAssessment', 'discarded')
            ->setParameter('discardedStatuses', [FindingStatus::DUPLICATE, FindingStatus::DISCARDED]);
    }

    private static function nonDiscardedCondition(string $alias): string
    {
        return sprintf('(%1$s.manualAssessment IS NULL OR %1$s.manualAssessment <> :discardedAssessment) AND %1$s.status NOT IN (:discardedStatuses)', $alias);
    }

    private static function discardedCondition(string $alias): string
    {
        return sprintf('%1$s.manualAssessment = :discardedAssessment OR %1$s.status IN (:discardedStatuses)', $alias);
    }
}
