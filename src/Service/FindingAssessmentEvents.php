<?php

declare(strict_types=1);

namespace App\Service;

use Doctrine\DBAL\Connection;

/** The first recorded event of each source, correlated with finding f. */
final class FindingAssessmentEvents
{
    public static function datesSql(Connection $connection): array
    {
        $active = AssessmentHistoryProjection::activeSql($connection);
        $manual = static fn (string $assessment): string =>
            "(SELECT MIN(a.assessed_at) FROM finding_assessment a WHERE a.finding_id = f.id AND a.assessment = '$assessment' AND $active)";
        $automaticConfirmed = 'SELECT NULL AS at';
        $automaticFixed = 'NULL';
        if ($connection->fetchOne("SELECT 1 FROM sqlite_master WHERE name = 'retest_run'")) {
            $valid = PocObservation::validSql('r');
            $raw = "CASE WHEN json_valid(r.raw_result) THEN r.raw_result ELSE '{}' END";
            $automaticConfirmed = "SELECT r.finished_at AS at FROM retest_run r WHERE r.finding_id = f.id
                AND r.mode = 'browser' AND r.result = 'still_vulnerable' AND $valid AND COALESCE(json_extract($raw, '$.recovery'), 0) = 0";
            $automaticFixed = "(SELECT MIN(r.finished_at) FROM retest_run r WHERE r.finding_id = f.id AND r.mode = 'browser'
                AND json_extract($raw, '$.inconclusiveTransition.decision') = 'fixed' AND $valid)";
        }
        if (CribrumClaimService::available($connection)) {
            $automaticConfirmed .= " UNION ALL SELECT c.updated_at FROM finding_claim c
                WHERE c.finding_id = f.id AND c.state = 'confirmed' AND c.source = 'classifier'";
            if ($connection->fetchOne("SELECT 1 FROM sqlite_master WHERE name = 'finding_claim_revision'")) {
                $automaticConfirmed .= " UNION ALL SELECT h.created_at FROM finding_claim_revision h
                    WHERE h.finding_id = f.id AND h.state = 'confirmed' AND h.source = 'classifier'";
            }
        }
        $cribrumConfirmed = 'NULL';
        if ($connection->fetchOne("SELECT 1 FROM sqlite_master WHERE name = 'finding_report_revision'")) {
            $snapshot = "CASE WHEN json_valid(r.snapshot_json) THEN r.snapshot_json ELSE '{}' END";
            $cribrumConfirmed = "(SELECT MIN(strftime('%Y-%m-%dT%H:%M:%SZ', json_extract($snapshot, '$.decidedAt')))
                FROM finding_report_revision r WHERE r.finding_id = f.id AND (
                    EXISTS (SELECT 1 FROM json_each($snapshot, '$.components') WHERE type = 'object' AND json_extract(value, '$.certainty') = 'confirmed')
                    OR EXISTS (SELECT 1 FROM json_each($snapshot, '$.tags') WHERE value IN ('xss_execution_confirmed', 'xss_confirmed', 'execution_observed'))
                ))";
        }

        return [
            'confirmed_at' => $manual('confirmed'),
            'fixed_at' => $manual('fixed'),
            'automatic_confirmed_at' => "(SELECT MIN(at) FROM ($automaticConfirmed))",
            'automatic_fixed_at' => $automaticFixed,
            'cribrum_confirmed_at' => $cribrumConfirmed,
        ];
    }
}
