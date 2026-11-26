<?php

declare(strict_types=1);

namespace App\Repository;

use App\Service\AssessmentHistoryProjection;
use App\Service\FindingAssessmentEvents;

use Doctrine\DBAL\Connection;

/** Scalar reads only: no entities, browser work, artifacts or writes. */
final class StatisticsRepository
{
    public function __construct(private readonly Connection $connection)
    {
    }

    /** @return array{activity: ?string, assessment: ?string} */
    public function coverageDates(): array
    {
        $dates = FindingAssessmentEvents::datesSql($this->connection);
        $activity = $this->connection->fetchNumeric(
            'SELECT MIN(COALESCE(f.submitted_at, f.created_at)), MIN(f.contacted_at), '
            .implode(', ', array_map(static fn (string $date): string => "MIN($date)", $dates)).' FROM finding f',
        );
        $activity = array_values(array_filter($activity, is_string(...)));
        usort($activity, static fn (string $a, string $b): int => strtotime($a) <=> strtotime($b));
        $assessment = $this->connection->fetchOne('SELECT MIN(a.assessed_at) FROM finding_assessment a INNER JOIN finding f ON f.id = a.finding_id WHERE '.AssessmentHistoryProjection::activeSql($this->connection));

        return [
            'activity' => $activity[0] ?? null,
            'assessment' => is_string($assessment) ? $assessment : null,
        ];
    }

    /** Current active cases by claim and state; a case can occur in several claim groups. */
    public function claimCounts(string $tld = ''): array
    {
        if (!\App\Service\CribrumClaimService::available($this->connection)) {
            return [];
        }
        $counts = [];
        foreach ($this->connection->iterateAssociative(
            'SELECT fc.claim, fc.state, d.hostname FROM finding_claim fc INNER JOIN finding f ON f.id = fc.finding_id '
            .'INNER JOIN domain d ON d.id = f.domain_id WHERE '.FindingReadRepository::ACTIVE,
        ) as $row) {
            if ($tld !== '' && \App\Value\HostnameTld::key($row['hostname']) !== $tld) continue;
            $counts[$row['claim']][$row['state']] = ($counts[$row['claim']][$row['state']] ?? 0) + 1;
        }
        $result = [];
        foreach (\App\Entity\FindingClaim::CLAIMS as $claim) {
            foreach (\App\Entity\FindingClaim::STATES as $state) {
                if (isset($counts[$claim][$state])) {
                    $result[] = ['claim' => $claim, 'state' => $state, 'count' => $counts[$claim][$state]];
                }
            }
        }

        return $result;
    }

    /** @return iterable<array<string, mixed>> */
    public function caseFacts(): iterable
    {
        $dates = [];
        foreach (FindingAssessmentEvents::datesSql($this->connection) as $alias => $date) {
            $dates[] = "$date AS $alias";
        }
        return $this->connection->iterateAssociative(
            'SELECT f.id, d.hostname, f.status, f.review_state, f.manual_assessment, f.discard_reason, '
            .'COALESCE(f.submitted_at, f.created_at) AS reported_at, '
            .'f.contacted_at, '
            .implode(', ', $dates).', '
            .'CASE WHEN '.\App\Service\FindingWorkPolicy::contactAllowedSql($this->connection).' THEN 1 ELSE 0 END AS contact_work_allowed, '
            .'CASE WHEN '.FindingReadRepository::ACTIVE.' THEN 1 ELSE 0 END AS active, '
            .'CASE WHEN '.FindingReadRepository::DUPLICATES.' THEN 1 ELSE 0 END AS duplicate '
            .'FROM finding f INNER JOIN domain d ON d.id = f.domain_id',
        );
    }
}
