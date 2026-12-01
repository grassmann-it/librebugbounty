<?php

declare(strict_types=1);

namespace App\Service;

use App\Doctrine\SqliteConnection;
use App\Entity\Finding;
use App\Repository\FindingRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

final class DisclosureStageOverview
{
    public const PATH = '/ai/workflow';
    public const SEGMENTS = ['research', 'decision', 'draft', 'review', 'gmail', 'filed'];
    public const TLDS = ['dach', 'benelux', 'nordics', 'generic', 'other'];
    public const STATES = ['running', 'waiting', 'blocked', 'budget', 'done', 'deferred', 'replacement_pending'];

    private const RUNS = <<<'SQL'
        WITH RECURSIVE run_cases AS (
            SELECT rowid AS ref, finding_id FROM disclosure_stage_run
            UNION ALL
            SELECT s.rowid, m.key FROM disclosure_stage_run s, json_each(s.details, '$.members') m
        ), latest AS (
            SELECT finding_id, MAX(ref) AS ref FROM run_cases GROUP BY finding_id
        ), runs AS (
            SELECT s.*, s.rowid AS ref, d.hostname,l.ref IS NOT NULL AS is_current,
                CASE
                    WHEN s.stage=5 AND (s.state='done' OR s.reason IN ('draft_removed','draft_sent')) THEN 'filed'
                    WHEN s.reason='gmail_ready' OR json_extract(s.details,'$.deferred.reason')='gmail_ready' THEN 'gmail'
                    WHEN s.stage>=4 THEN 'review'
                    WHEN s.stage=3 THEN 'draft'
                    WHEN s.stage=2 OR s.state='done' OR json_extract(s.details,'$.deferred.state')='done' THEN 'decision'
                    ELSE 'research'
                END AS segment,
                CASE
                    WHEN s.reason IN ('research_budget','budget_pending','route_budget','budget_reached','contact_choice_cost') THEN 'budget'
                    WHEN s.reason='deferred' THEN 'deferred'
                    ELSE s.state
                END AS display_state
            FROM disclosure_stage_run s
            LEFT JOIN latest l ON l.finding_id=s.finding_id AND l.ref=s.rowid
            JOIN finding f ON f.id=s.finding_id JOIN domain d ON d.id=f.domain_id
            WHERE (__RUN_FILTER__)
        ), case_types AS (
            SELECT DISTINCT c.ref,c.finding_id,COALESCE(json_extract(component.value,'$.code'), f.type) AS type
            FROM runs r JOIN run_cases c ON c.ref=r.ref JOIN finding f ON f.id=c.finding_id
            LEFT JOIN finding_report_current p ON p.finding_id=f.id AND p.is_current=1
                AND (p.gate='eligible' OR json_extract(r.details,'$.pilotSql')=1)
            LEFT JOIN json_each(p.snapshot_json,'$.components') component
            WHERE COALESCE(json_extract(r.details,'$.pilotSql'),0)<>1
                OR json_extract(component.value,'$.code') NOT IN ('sqli_suspected','sql_error_observation')
            UNION
            SELECT r.ref,c.finding_id,'sql_injection' FROM runs r JOIN run_cases c ON c.ref=r.ref
            WHERE json_extract(r.details,'$.pilotSql')=1
        )
        SQL;
    private const CASE_TLD = <<<'SQL'
        CASE
            WHEN lower(rtrim(d.hostname,'.')) GLOB '*.de' OR lower(rtrim(d.hostname,'.')) GLOB '*.at'
                OR lower(rtrim(d.hostname,'.')) GLOB '*.ch' THEN 'dach'
            WHEN lower(rtrim(d.hostname,'.')) GLOB '*.nl' OR lower(rtrim(d.hostname,'.')) GLOB '*.be'
                OR lower(rtrim(d.hostname,'.')) GLOB '*.lu' THEN 'benelux'
            WHEN lower(rtrim(d.hostname,'.')) GLOB '*.dk' OR lower(rtrim(d.hostname,'.')) GLOB '*.se'
                OR lower(rtrim(d.hostname,'.')) GLOB '*.no' OR lower(rtrim(d.hostname,'.')) GLOB '*.fi'
                OR lower(rtrim(d.hostname,'.')) GLOB '*.is' THEN 'nordics'
            WHEN lower(rtrim(d.hostname,'.')) GLOB '*.io'
                OR (lower(rtrim(d.hostname,'.')) GLOB '*.[a-z][a-z][a-z]*'
                    AND lower(rtrim(d.hostname,'.')) NOT GLOB '*.[a-z][a-z]'
                    AND lower(rtrim(d.hostname,'.')) NOT GLOB '*.test'
                    AND lower(rtrim(d.hostname,'.')) NOT GLOB '*.local'
                    AND lower(rtrim(d.hostname,'.')) NOT GLOB '*.localhost') THEN 'generic'
            ELSE 'other'
        END
        SQL;
    public function __construct(
        private readonly Connection $db,
        private readonly DisclosureStageQueue $queue,
        private readonly FindingRepository $findings,
        private readonly ContactRouteService $contacts,
        private readonly SettingsService $settings,
        private readonly WorkflowCostLedger $costLedger,
        private readonly WorkflowCosts $costs,
    ) {}

    public static function typeLabel(string $type): string
    {
        return match ($type) {
            'xss_confirmed', 'reflected_xss' => 'Cross-Site Scripting',
            'sqli_suspected' => 'SQLi-Verdacht',
            'sql_injection' => 'workflow.type_sql_injection',
            'sql_error_observation' => 'SQL-Fehler beobachtet',
            'lfi_suspected' => 'Local File Inclusion',
            'rfi_suspected' => 'Remote File Inclusion',
            'unclassified' => 'workflow.type_unclassified',
            default => FindingAnalysis::TYPES[$type] ?? $type,
        };
    }

    public static function returnPath(mixed $path): ?string
    {
        return is_string($path) && preg_match('~\A'.preg_quote(self::PATH, '~').'(?:\?[a-zA-Z0-9%&=+_.\x7e-]*)?\z~', $path)
            ? $path : null;
    }

    public function readyCount(): int
    {
        if (!$this->queue->available()) {
            return 0;
        }

        // The filing queue is grouped by lead, like the workflow overview.
        return (int) $this->db->fetchOne(str_replace('__RUN_FILTER__', 'l.ref IS NOT NULL', self::RUNS)." SELECT COUNT(*) FROM runs WHERE segment='gmail' AND reason='gmail_ready'");
    }

    public function page(string $segment, string $tld, string $type, string $state, int $page, string $sort = '', string $dir = 'asc', ?string $runId = null): array
    {
        $counts = array_fill_keys(self::SEGMENTS, 0);
        if (!$this->queue->available()) {
            return ['available' => false, 'counts' => $counts, 'rows' => [], 'types' => [], 'page' => 1, 'pages' => 1, 'segment' => $segment];
        }

        $order = match ([$sort, $dir]) {
            ['cost', 'asc'] => 'total_cost ASC,r.ref DESC',
            ['cost', 'desc'] => 'total_cost DESC,r.ref DESC',
            default => 'r.updated_at DESC,r.ref DESC',
        };

        return SqliteConnection::readTransactional($this->db, function () use ($segment, $tld, $type, $state, $page, $counts, $order, $runId): array {
            $runsSql = str_replace('__RUN_FILTER__', $runId === null ? 'l.ref IS NOT NULL' : 's.id=:runId', self::RUNS);
            $runParams = $runId === null ? [] : ['runId'=>$runId];
            $types = $this->db->fetchFirstColumn($runsSql.' SELECT DISTINCT type FROM case_types ORDER BY type', $runParams);
            $condition = $state === 'replacement_pending'
                ? " WHERE :state='replacement_pending' AND r.state IN ('waiting','blocked')
                    AND json_type(r.details,'$.replaceOf')='object' AND json_type(r.details,'$.gmailDispatch') IS NULL"
                : ' WHERE (:state = \'\' OR r.display_state=:state)';
            $condition .= ' AND EXISTS (SELECT 1 FROM case_types c JOIN finding f ON f.id=c.finding_id JOIN domain d ON d.id=f.domain_id
                WHERE c.ref=r.ref AND (:type = \'\' OR c.type=:type) AND (:tld = \'\' OR ('.self::CASE_TLD.')=:tld))';
            $params = compact('state', 'type', 'tld') + $runParams;
            $counts = array_replace($counts, $this->db->fetchAllKeyValue($runsSql.
                ' SELECT r.segment, COUNT(*) FROM runs r'.$condition.' GROUP BY r.segment', $params));
            if ($runId !== null && array_sum($counts) === 1) {
                $segment = array_search(1, array_map('intval', $counts), true);
            }
            $pageSize = (int) $this->settings->getInventoryPageSize();
            $pages = max(1, (int) ceil($counts[$segment] / $pageSize));
            $page = min($pages, $page);
            $offset = ($page - 1) * $pageSize;
            $hasCosts = $this->costLedger->available();
            $rows = $this->db->fetchAllAssociative($runsSql.$this->costLedger->totalsSql($hasCosts)." SELECT r.*,
                CASE WHEN s.ref IS NOT NULL THEN COALESCE(s.charged,0) END AS charged_cost, s.reserved AS reserved_cost,
                COALESCE(s.charged,0) + COALESCE(s.reserved,0) AS total_cost,
                COALESCE(s.incomplete,0) AS incomplete_cost,
                (SELECT json_group_array(json_object('finding',c.finding_id,'type',c.type)) FROM case_types c WHERE c.ref=r.ref) AS case_types
                FROM runs r LEFT JOIN cost_totals s ON s.ref=r.ref
                ".$condition.
                ' AND r.segment=:segment ORDER BY '.$order.' LIMIT '.$pageSize.' OFFSET '.$offset,
                $params + ['segment' => $segment]);
            $breakdowns = $hasCosts ? $this->costs->forRuns(array_column($rows, 'id')) : [];
            foreach ($rows as &$run) {
                $run = $this->row($run) + ['cost_breakdown'=>$breakdowns[$run['id']] ?? null];
            }
            unset($run);

            return ['available' => true, 'counts' => $counts, 'rows' => $rows,
                'types' => $types, 'page' => $page, 'pages' => $pages, 'segment' => $segment];
        });
    }

    private function row(array $run): array
    {
        $run = DisclosureStageQueue::decode($run);
        $details = $run['details'];
        $ids = [$run['finding_id'], ...array_keys($details['members'] ?? [])];
        $cases = $this->db->fetchAllAssociativeIndexed('SELECT f.id AS case_key,f.id,f.title,d.hostname,f.url
            FROM finding f JOIN domain d ON d.id=f.domain_id WHERE f.id IN (?)',
            [$ids], [ArrayParameterType::STRING]);
        foreach (json_decode($run['case_types'], true, flags: JSON_THROW_ON_ERROR) as $type) {
            $cases[$type['finding']]['types'][] = $type['type'];
        }
        $run['cases'] = array_values(array_replace(array_fill_keys($ids, null), $cases));
        $run['operatorName'] = isset($details['operator']) ? $this->db->fetchOne('SELECT r.legal_name
            FROM disclosure_operator o JOIN disclosure_operator_revision r ON r.operator_id=o.id AND r.revision=o.revision
            WHERE o.id=?', [$details['operator']]) : null;

        $lead = $this->findings->find($run['finding_id']);
        $run['contactChoiceRevision'] = $lead instanceof Finding && isset($details['contactChoice'])
            ? $this->contacts->state($lead)['revision'] : 'none';
        $run['draft'] = null;
        if ($run['is_current'] && $lead instanceof Finding && $run['reason'] === 'gmail_ready') {
            try {
                $run['draft'] = $this->queue->reviewedEmail($run, $lead);
            } catch (EmailPreparationException|\DomainException) {
                // Keep the run visible and require a fresh, valid review before approval.
            }
        }
        $run['canChoose'] = $run['is_current'] && DisclosureStageQueue::awaitsContact($run);
        if ($run['canChoose']) {
            foreach ($run['cases'] as &$case) {
                if ($case === null) continue;
                $finding = $this->findings->find($case['id']);
                $case['contact'] = $this->contacts->state($finding);
                $case['evidence'] = $this->contactEvidence($run, $finding);
            }
            unset($case);
        }

        $run['charged_cost'] = $run['charged_cost'] === null ? null : (int) $run['charged_cost'];
        $run['reserved_cost'] = $run['reserved_cost'] === null ? null : (int) $run['reserved_cost'];
        $run['hunterCredits'] = $this->costLedger->hunterCredits($details['research']['hunter'] ?? null);
        $run['revision'] = DisclosureStageQueue::revision($run);
        return $run;
    }

    public function contactEvidence(array $run, Finding $finding): array
    {
        return $this->contacts->stageEvidence($run, $finding);
    }
}
