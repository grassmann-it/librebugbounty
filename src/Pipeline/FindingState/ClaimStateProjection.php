<?php

declare(strict_types=1);

namespace App\Pipeline\FindingState;

use App\Entity\FindingClaim;
use App\Repository\FindingReadRepository;
use App\Service\CribrumClaimService;
use App\Service\CribrumFindingQuery;
use App\Value\HostnameTld;
use Doctrine\DBAL\Connection;

/** Effective evidence state, once per finding and canonical claim. */
final class ClaimStateProjection
{
    public function __construct(private readonly Connection $connection)
    {
    }

    /** @return list<array{claim: string, state: string, count: int}> */
    public function counts(string $tld = ''): array
    {
        if (!CribrumClaimService::available($this->connection)) {
            return [];
        }

        $rows = self::rowsSql($this->connection);
        $counts = [];
        foreach ($this->connection->iterateAssociative(
            'SELECT p.key AS claim, p.value AS state, d.hostname FROM finding f JOIN domain d ON d.id = f.domain_id '
            .'JOIN json_each((SELECT json_group_object(code, state) FROM ('.$rows.'))) p '
            .'WHERE '.FindingReadRepository::ACTIVE.' AND p.value IS NOT NULL',
        ) as $row) {
            if ($tld !== '' && HostnameTld::key($row['hostname']) !== $tld) {
                continue;
            }
            $counts[$row['claim']][$row['state']] = ($counts[$row['claim']][$row['state']] ?? 0) + 1;
        }

        $result = [];
        foreach (FindingClaim::CLAIMS as $claim) {
            foreach (FindingClaim::STATES as $state) {
                if (isset($counts[$claim][$state])) {
                    $result[] = ['claim' => $claim, 'state' => $state, 'count' => $counts[$claim][$state]];
                }
            }
        }

        return $result;
    }

    public static function rowsSql(Connection $connection): string
    {
        $reports = (bool) $connection->fetchOne("SELECT 1 FROM sqlite_master WHERE name = 'finding_report_current'");
        $observations = (bool) $connection->fetchOne("SELECT 1 FROM sqlite_master WHERE name = 'http_observation'");
        $rows = CribrumFindingQuery::badgeRows('f', $reports, observationsAvailable: $observations);
        $codes = implode(', ', array_map(static fn (string $code): string => "'$code'", FindingClaim::CLAIMS));
        $states = "'rejected', 'resolved', 'stale'";
        $rank = EvidenceState::rankSql('state');
        $effective = EvidenceState::rankedStateSql('MAX('.$rank.')');

        // Keep the recorded terminal state available for a claim without current evidence.
        return "SELECT code, COALESCE(NULLIF($effective, 'unknown'), MAX(CASE WHEN state IN ($states) THEN state END)) AS state"
            ." FROM (SELECT code, state FROM ($rows)"
            ." UNION ALL SELECT claim, state FROM finding_claim WHERE finding_id = f.id AND state IN ($states))"
            ." WHERE code IN ($codes) GROUP BY code";
    }
}
