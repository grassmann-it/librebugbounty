<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Finding;
use Doctrine\DBAL\Connection;

final class DisclosurePilotSql
{
    public const NO_EVIDENCE = 'cribrum_sql_no_evidence';

    public static function claimSql(): string
    {
        $current = CribrumFindingQuery::claimCurrentSql('c');
        $diagnostic = CribrumDiagnosticHints::hasCodeSql('c', 'sql_error_observed');
        return "SELECT json_object('claim',c.claim,'revision',c.revision) FROM finding_claim c
            WHERE c.finding_id=f.id AND f.manual_assessment IS NULL AND f.status IN ('new','verified')
                AND COALESCE(f.review_state,'')<>'confirmed_fixed'
                AND c.source='classifier' AND c.state='confirmed' AND $current
                AND (c.claim='sql_injection' OR $diagnostic)
            ORDER BY c.claim='sql_injection' DESC LIMIT 1";
    }

    public static function allowsSnapshot(array $snapshot): bool
    {
        foreach ($snapshot['selection'] ?? [] as $selection) {
            if (($selection['mode'] ?? null) === 'exclude'
                && in_array($selection['component'] ?? null, ['sqli_suspected','sql_error_observation'], true)) return false;
        }
        return !in_array('manual_excluded', $snapshot['reasonCodes'] ?? [], true)
            && ($snapshot['gate'] === 'eligible'
                || ($snapshot['gate'] === 'no_mail' && $snapshot['reasonCodes'] === ['context_only']));
    }

    public static function components(array $components, string $claim): array
    {
        $components = array_filter($components, static fn (array $component): bool =>
            $component['code'] !== ($claim === 'sql_injection' ? 'sqli_suspected' : 'sql_error_observation'));
        $components[] = [
            'code' => $claim === 'sql_injection' ? 'sqli_confirmed' : 'sql_error_confirmed',
            'certainty' => 'confirmed',
        ];
        return array_values($components);
    }

    /** Resolve a successful countercheck only in the explicit context of its own run. */
    public static function approval(Connection $db, Finding $finding, string $runId): array
    {
        $id = $finding->getId();
        $claim = self::claimSql();
        $row = $db->fetchAssociative("SELECT r.details,p.snapshot_sha256,($claim) AS sql_claim,f.url,f.poc_url,
                f.poc_revision,f.method,f.payload,f.expected_evidence,f.request_params
            FROM disclosure_stage_run r JOIN finding f ON f.id=:finding
            JOIN finding_report_current p ON p.finding_id=f.id AND p.is_current=1
            WHERE r.id=:run AND json_extract(r.details,'$.pilotSql')=1 AND (r.finding_id=f.id OR EXISTS(
                SELECT 1 FROM json_each(r.details,'$.members') WHERE key=f.id))",
            ['run'=>$runId, 'finding'=>$id]);
        $check = $row ? json_decode($row['details'], true, flags: JSON_THROW_ON_ERROR)['sqlChecks'][$id] ?? [] : [];
        $claim = json_decode($row['sql_claim'] ?? 'null', true, flags: JSON_THROW_ON_ERROR);
        if (empty($check['evidence']) || $check['claim'] !== ($claim['claim'] ?? null) || $check['revision'] !== $claim['revision']
            || $check['snapshot'] !== $row['snapshot_sha256']
            || $check['observationId'] !== FindingAnalysisObservation::currentId($db, $id, $row)) {
            throw new EmailPreparationException('projection_ineligible', 'The selected findings are not ready for an email. Review the case first.');
        }
        return $check;
    }
}
