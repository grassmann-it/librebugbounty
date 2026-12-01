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
        $rows = self::currentRowsSql($connection, distinctManual: true);
        $codes = self::claimCodesSql();
        $states = "'rejected', 'resolved', 'stale'";
        $rank = EvidenceState::rankSql('state');
        $effective = EvidenceState::rankedStateSql('MAX('.$rank.')');

        // Keep the recorded terminal state available for a claim without current evidence.
        return "SELECT code, COALESCE(NULLIF($effective, 'unknown'), MAX(CASE WHEN state IN ($states) THEN state END)) AS state"
            ." FROM (SELECT code, state FROM ($rows)"
            ." UNION ALL SELECT claim, state FROM finding_claim WHERE finding_id = f.id AND state IN ($states))"
            ." WHERE code IN ($codes) GROUP BY code";
    }

    /**
     * Strongest current machine claim and, separately, a current WAF block.
     *
     * @return array<string, array{state: string, evidence_at: ?string}>
     */
    public function machineEvidence(string $findingId): array
    {
        return $this->machineEvidenceForFindings([$findingId])[$findingId] ?? [];
    }

    /** @param list<string> $ids */
    public function machineEvidenceForFindings(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $sql = self::machineEvidenceSql($this->connection);
        $rows = $this->connection->fetchAllKeyValue(
            "SELECT f.id, $sql FROM finding f WHERE f.id IN (SELECT value FROM json_each(:ids))",
            ['ids' => json_encode($ids, JSON_THROW_ON_ERROR)],
        );

        return array_map(static fn (string $row): array => json_decode($row, true, flags: JSON_THROW_ON_ERROR), $rows);
    }

    /** Scalar expression for the same machine evidence on a finding aliased f. */
    public static function machineEvidenceSql(Connection $connection): string
    {
        if (!CribrumClaimService::available($connection)) {
            return "'{}'";
        }

        $rows = self::currentRowsSql($connection, machineOnly: true);
        $codes = self::claimCodesSql();
        $rank = EvidenceState::rankSql('state');
        $bucket = "CASE WHEN code = 'waf_block' THEN 'waf' ELSE 'claim' END";

        return "(SELECT json_group_object(bucket, json_object('state', state, 'evidence_at', evidence_at)) FROM (
                SELECT $bucket AS bucket, state, evidence_at, ROW_NUMBER() OVER (
                    PARTITION BY $bucket
                    ORDER BY $rank DESC, julianday(evidence_at) IS NULL, julianday(evidence_at), code
                ) AS position
                FROM ($rows) WHERE (code IN ($codes) AND $rank > 0) OR code = 'waf_block'
            ) WHERE position = 1)";
    }

    private static function currentRowsSql(Connection $connection, bool $machineOnly = false, bool $distinctManual = false): string
    {
        $reports = (bool) $connection->fetchOne("SELECT 1 FROM sqlite_master WHERE name = 'finding_report_current'");
        $observations = (bool) $connection->fetchOne("SELECT 1 FROM sqlite_master WHERE name = 'http_observation'");

        return CribrumFindingQuery::badgeRows('f', $reports, observationsAvailable: $observations, machineOnly: $machineOnly, distinctManual: $distinctManual);
    }

    private static function claimCodesSql(): string
    {
        return implode(', ', array_map(static fn (string $code): string => "'$code'", FindingClaim::CLAIMS));
    }
}
