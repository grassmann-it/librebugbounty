<?php

declare(strict_types=1);

namespace App\Service;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/** Read-only projection of receipts. All amounts are in millionths of USD. */
final class WorkflowCostLedger
{
    private const REQUIRED_COLUMNS = [
        'disclosure_stage_run'=>['id', 'finding_id', 'details', 'history'],
        'disclosure_spend'=>['id', 'budget_id', 'provider', 'charged', 'reserved', 'finding_analysis', 'contact_choice'],
        'ai_text_job'=>['id', 'round_id', 'parent_id', 'review_id', 'kind', 'config'],
        'ai_text_attempt'=>['id', 'job_id', 'simulated', 'reconciled', 'provider_cost', 'calculated', 'reserved', 'started',
            'finished', 'tariff', 'quota_used', 'comparison_cost', 'pool', 'provider_model'],
    ];

    private ?bool $hunterSchemaAvailable = null;

    // Prefer retained job and lookup IDs. The round + budget pair covers older
    // text jobs. CLI receipts keep a separate budget key for MCP client attribution.
    // A budget or matching amount alone never identifies a run.
    private const OWNERS = <<<'SQL'
        spend_runs AS MATERIALIZED (
            SELECT rowid AS ref,id,finding_id,details,history,json_extract(details,'$.budgetId') AS budget_id
            FROM disclosure_stage_run
        ), job_refs(ref,job_id,second_review) AS (
            SELECT r.ref,k.value,CASE WHEN k.key IN ('second_review','second_review_objection') THEN 1
                WHEN k.key IN ('review','review_retry') THEN 0 END
            FROM spend_runs r, json_each(json_object(
                'writer',json_extract(r.details,'$.writer'),
                'review',json_extract(r.details,'$.review'),
                'second_review',json_extract(r.details,'$.secondReview.job'),
                'second_review_objection',json_extract(r.details,'$.secondReviewObjection.job'),
                'redraft',json_extract(r.details,'$.redraftOf'),
                'writer_retry',json_extract(r.details,'$.pilotRetries.writer_failed.job'),
                'review_retry',json_extract(r.details,'$.reviewRetry'),
                'revision',json_extract(r.details,'$.feedback.revisionJob'))) k
            WHERE k.type='text'
            UNION
            SELECT r.ref,k.value,NULL FROM spend_runs r, json_each(json_array('writerJobs','reviewJobs','revisionJobs')) p,
                json_each(r.details,'$.'||p.value) k WHERE k.type='text'
            UNION
            SELECT r.ref,json_extract(e.value,'$.review'),json_type(e.value,'$.second') IS 'true'
            FROM spend_runs r,json_each(r.details,'$.autoRevisions') e WHERE json_type(e.value,'$.review')='text'
            UNION
            SELECT q.ref,prior.id,q.second_review FROM job_refs q JOIN ai_text_job j ON j.id=q.job_id
            JOIN ai_text_job prior ON prior.id=json_extract(j.config,'$.retryOf')
            UNION
            SELECT q.ref,prior.id,NULL FROM job_refs q JOIN ai_text_job j ON j.id=q.job_id
            JOIN ai_text_job prior ON prior.id IN (j.parent_id,j.review_id)
        ), round_refs(ref,round_id) AS (
            SELECT ref,json_extract(details,'$.round') FROM spend_runs WHERE json_type(details,'$.round')='text'
            UNION
            SELECT q.ref,j.round_id FROM job_refs q JOIN ai_text_job j ON j.id=q.job_id
            UNION
            SELECT q.ref,prior.round_id FROM round_refs q JOIN ai_text_job j ON j.round_id=q.round_id AND j.kind='writer'
            JOIN ai_text_job prior ON prior.id=json_extract(j.config,'$.retryOf')
        ), web_refs(ref,job_id) AS (
            SELECT r.ref,k.value FROM spend_runs r, json_each(json_array(
                json_extract(r.details,'$.research.ai_web'),json_extract(r.details,'$.researchRetried.ai_web'),
                json_extract(r.details,'$.pilotRetries.research_uncertain.job'),
                json_extract(r.details,'$.pilotRetries.research_again.lookup'),
                json_extract(r.details,'$.pilotRetries.research_again.webLookup'))) k WHERE k.type='text'
            UNION
            SELECT r.ref,json_extract(e.value,'$.lookup') FROM spend_runs r,json_each(r.history) e
            WHERE json_extract(e.value,'$.reason')='refresh_web' AND json_type(e.value,'$.lookup')='text'
            UNION
            SELECT r.ref,k.value FROM spend_runs r,json_each(r.history) e,json_each(e.value,'$.webJobs') k
            WHERE json_extract(e.value,'$.retryReason')='research_uncertain' AND k.type='text'
        ), explicit_links AS MATERIALIZED (
            SELECT q.ref,a.id,q.second_review FROM job_refs q JOIN spend_runs r ON r.ref=q.ref
            JOIN ai_text_attempt a ON a.job_id=q.job_id AND a.simulated=0
            LEFT JOIN disclosure_spend s ON s.id=a.id
            WHERE s.budget_id IS NULL OR s.budget_id=r.budget_id
                OR (a.pool LIKE 'cli:%' AND s.budget_id=a.id)
            UNION ALL
            SELECT r.ref,COALESCE(s.id,w.id),NULL FROM web_refs q JOIN spend_runs r ON r.ref=q.ref
            JOIN cost_contact_discovery d ON d.id=q.job_id AND d.finding_id=r.finding_id AND d.provider='ai_web'
            LEFT JOIN disclosure_spend s ON s.id=json_extract(d.result,'$.metadata.lookup_id')
            LEFT JOIN cost_web_lookups w ON w.id=json_extract(d.result,'$.metadata.lookup_id')
            WHERE json_extract(d.result,'$.metadata.cached_from') IS NULL
                AND ((s.id IS NOT NULL AND s.budget_id IS r.budget_id)
                    OR (s.id IS NULL AND json_type(w.result,'$.metadata.cost_microusd')='integer'))
            UNION ALL
            SELECT r.ref,s.id,NULL FROM spend_runs r JOIN disclosure_spend s
                ON s.id=json_extract(r.details,'$.contactDispatch.id') AND s.budget_id IS r.budget_id
            UNION ALL
            SELECT r.ref,s.id,NULL FROM cost_bundle_assessments p JOIN spend_runs r ON r.id=p.lead_run_id
            JOIN disclosure_spend s ON s.id='operator-bundle:'||p.input_hash AND s.budget_id IS r.budget_id
        ), cost_links AS MATERIALIZED (
            SELECT ref,id,second_review FROM explicit_links
            UNION ALL
            SELECT q.ref,s.id,NULL FROM round_refs q JOIN spend_runs r ON r.ref=q.ref
            JOIN ai_text_job j ON j.round_id=q.round_id
            JOIN ai_text_attempt a ON a.job_id=j.id AND a.simulated=0
            JOIN disclosure_spend s ON s.id=a.id AND s.budget_id=r.budget_id
            WHERE NOT EXISTS (SELECT 1 FROM explicit_links e WHERE e.id=s.id)
        ), cost_owners AS MATERIALIZED (
            SELECT id,MIN(ref) AS ref,MAX(second_review) AS second_review
            FROM cost_links GROUP BY id HAVING MIN(ref)=MAX(ref)
        )
        SQL;

    // Text and web receipts supply their event time. The ledger supplies the
    // reservation time when there is no dated receipt.
    private const RECEIPT = <<<'SQL'
        SELECT b.id AS booking_id,b.ref,o.second_review,b.provider,
            a.pool,COALESCE(NULLIF(a.provider_model,''),json_extract(j.config,'$.profile.model'),
                json_extract(w.result,'$.metadata.model'),p.model) AS model,
            json_extract(j.config,'$.profile.connection.endpoint') AS endpoint,
            json_extract(w.result,'$.metadata.provider') AS web_provider,
            j.kind,b.purpose,b.finding_analysis,b.contact_choice,b.operator_bundle,w.id IS NOT NULL AS web_lookup,
            b.charged,b.reserved,CASE WHEN b.subscription THEN a.comparison_cost END AS comparison,
            b.subscription,b.booked_at
        FROM cost_bookings b LEFT JOIN cost_owners o ON o.id=b.id
        LEFT JOIN ai_text_attempt a ON a.id=b.id LEFT JOIN ai_text_job j ON j.id=a.job_id
        LEFT JOIN cost_web_lookups w ON w.id=b.id
        LEFT JOIN cost_bundle_assessments p ON b.id LIKE 'operator-bundle:%'
            AND p.input_hash=substr(b.id,length('operator-bundle:')+1)
        SQL;

    public function __construct(private readonly Connection $db) {}

    public function available(): bool
    {
        foreach (self::REQUIRED_COLUMNS as $table => $columns) {
            if (!$this->hasColumns($table, $columns)) {
                return false;
            }
        }

        return true;
    }

    private function hasColumns(string $table, array $columns): bool
    {
        return !array_diff($columns, $this->db->fetchFirstColumn('SELECT name FROM pragma_table_info(?)', [$table]));
    }

    private function receiptSources(): string
    {
        $discoveries = $this->hasColumns('contact_discovery', ['id', 'finding_id', 'provider', 'result'])
            ? 'SELECT id,finding_id,provider,result FROM contact_discovery'
            : 'SELECT NULL,NULL,NULL,NULL WHERE 0';
        $lookups = $this->hasColumns('ai_web_domain_lookup', ['id', 'result', 'fetched_at'])
            ? 'SELECT id,result,fetched_at FROM ai_web_domain_lookup'
            : 'SELECT NULL,NULL,NULL WHERE 0';
        $bundles = $this->hasColumns('disclosure_bundle_proposal', ['input_hash', 'lead_run_id', 'model'])
            ? 'SELECT input_hash,lead_run_id,model FROM disclosure_bundle_proposal'
            : 'SELECT NULL,NULL,NULL WHERE 0';

        return 'cost_contact_discovery(id,finding_id,provider,result) AS NOT MATERIALIZED ('.$discoveries.'), '
            .'cost_web_lookups(id,result,fetched_at) AS NOT MATERIALIZED ('.$lookups.'), '
            .'cost_bundle_assessments(input_hash,lead_run_id,model) AS NOT MATERIALIZED ('.$bundles.'), ';
    }

    /** Both the sort column and the detail table use the same charge, billing and ownership rules. */
    private function bookings(string $candidates): string
    {
        $columns = array_flip($this->db->fetchFirstColumn("SELECT name FROM pragma_table_info('disclosure_spend')"));
        $createdAt = isset($columns['created_at']) ? 's.created_at' : 'NULL';
        if (isset($columns['mcp_booked_at'])) $createdAt = 'COALESCE('.$createdAt.',s.mcp_booked_at)';
        $purpose = isset($columns['purpose']) ? 's.purpose' : 'NULL';
        $operatorBundle = isset($columns['operator_bundle']) ? 's.operator_bundle' : '0';
        return $this->receiptSources().self::OWNERS.', cost_candidates AS ('.$candidates.'), '.<<<SQL
            cost_amounts AS (
                SELECT c.ref,c.id,s.provider,s.finding_analysis,s.contact_choice,
                    $createdAt AS created_at,$purpose AS purpose,$operatorBundle AS operator_bundle,
                    CASE WHEN s.id IS NOT NULL THEN s.charged
                        ELSE COALESCE(a.reconciled,a.provider_cost,a.calculated,json_extract(w.result,'$.metadata.cost_microusd'))
                    END AS charged,
                    COALESCE(s.reserved,a.reserved) AS reserved,a.started,a.finished,unixepoch(w.fetched_at) AS fetched_at,
                    (CASE
                        WHEN json_type(a.tariff,'$.billing')='text' THEN json_extract(a.tariff,'$.billing')='subscription'
                        WHEN json_type(j.config,'$.profile.connection.billing')='text'
                            THEN json_extract(j.config,'$.profile.connection.billing')='subscription'
                        ELSE a.quota_used IS NOT NULL OR a.comparison_cost IS NOT NULL
                    END) AS subscription
                FROM cost_candidates c LEFT JOIN disclosure_spend s ON s.id=c.id
                LEFT JOIN ai_text_attempt a ON a.id=c.id LEFT JOIN ai_text_job j ON j.id=a.job_id
                LEFT JOIN cost_web_lookups w ON w.id=c.id
                WHERE COALESCE(a.simulated,0)=0
            ), cost_bookings AS (
                SELECT ref,id,provider,finding_analysis,contact_choice,operator_bundle,purpose,subscription,
                    CASE WHEN subscription THEN 0 ELSE charged END AS charged,
                    CASE WHEN NOT subscription AND charged IS NULL THEN reserved END AS reserved,
                    COALESCE(CASE WHEN charged IS NULL AND NOT subscription THEN NULLIF(started,0) ELSE NULLIF(finished,0) END,
                        fetched_at,created_at) AS booked_at
                FROM cost_amounts
            )
            SQL;
    }

    public function totalsSql(bool $available): string
    {
        if (!$available) {
            return ', cost_totals AS (SELECT NULL AS ref,NULL AS charged,NULL AS reserved,0 AS incomplete WHERE 0)';
        }

        // Keep the sortable projection narrow. Only the second query loads provider,
        // model and purpose for the actual page of runs.
        return ', '.$this->bookings('SELECT ref,id FROM cost_owners').', '.<<<'SQL'
            incomplete_cost_budgets AS (
                SELECT DISTINCT s.budget_id FROM disclosure_spend s LEFT JOIN cost_owners o ON o.id=s.id
                WHERE o.id IS NULL AND s.budget_id IS NOT NULL
                    AND (s.charged<>0 OR (s.charged IS NULL AND (s.reserved<>0 OR s.finding_analysis=1)))
            ), contested_cost_runs AS (
                SELECT DISTINCT l.ref FROM cost_links l LEFT JOIN cost_owners o ON o.id=l.id
                LEFT JOIN disclosure_spend s ON s.id=l.id LEFT JOIN ai_text_attempt a ON a.id=l.id
                LEFT JOIN cost_web_lookups w ON w.id=l.id
                WHERE o.id IS NULL AND CASE WHEN s.id IS NOT NULL
                    THEN s.charged<>0 OR (s.charged IS NULL AND (s.reserved<>0 OR s.finding_analysis=1))
                    ELSE COALESCE(a.reconciled,a.provider_cost,a.calculated,
                        json_extract(w.result,'$.metadata.cost_microusd'),a.reserved,0)<>0
                END
            ), per_run_costs AS (
                SELECT ref,SUM(CASE WHEN booked_at IS NOT NULL THEN charged END) AS charged,
                    SUM(CASE WHEN booked_at IS NOT NULL THEN reserved END) AS reserved,
                    MAX(booked_at IS NULL AND COALESCE(charged,reserved,0)<>0) AS incomplete
                FROM cost_bookings GROUP BY ref
            ), cost_totals AS (
                SELECT r.ref,c.charged,c.reserved,
                    COALESCE(c.incomplete,0) OR b.budget_id IS NOT NULL OR q.ref IS NOT NULL AS incomplete
                FROM spend_runs r LEFT JOIN per_run_costs c ON c.ref=r.ref
                LEFT JOIN incomplete_cost_budgets b ON b.budget_id=r.budget_id
                LEFT JOIN contested_cost_runs q ON q.ref=r.ref
            )
            SQL;
    }

    public function forRuns(array $ids): array
    {
        if (!$ids || !$this->available()) {
            return [];
        }
        $sql = $this->bookings('SELECT o.ref,o.id FROM cost_owners o JOIN spend_runs r ON r.ref=o.ref WHERE r.id IN (?)');
        return $this->db->fetchAllAssociative('WITH RECURSIVE '.$sql.', receipts AS ('.self::RECEIPT.')
            SELECT r.id AS run_id,c.* FROM receipts c JOIN spend_runs r ON r.ref=c.ref',
            [$ids], [ArrayParameterType::STRING]);
    }

    public function entries(): iterable
    {
        $sql = $this->bookings(<<<'SQL'
            SELECT o.ref,s.id FROM disclosure_spend s LEFT JOIN cost_owners o ON o.id=s.id
            UNION ALL
            SELECT o.ref,a.id FROM ai_text_attempt a LEFT JOIN cost_owners o ON o.id=a.id
                WHERE a.simulated=0 AND NOT EXISTS (SELECT 1 FROM disclosure_spend s WHERE s.id=a.id)
            UNION ALL
            SELECT o.ref,w.id FROM cost_web_lookups w LEFT JOIN cost_owners o ON o.id=w.id
                WHERE json_type(w.result,'$.metadata.cost_microusd')='integer'
                    AND NOT EXISTS (SELECT 1 FROM disclosure_spend s WHERE s.id=w.id)
            SQL);
        return $this->db->iterateAssociative('WITH RECURSIVE '.$sql.', receipts AS ('.self::RECEIPT.')
            SELECT r.id AS run_id,c.* FROM receipts c LEFT JOIN spend_runs r ON r.ref=c.ref');
    }

    public function commandCode(): ?array
    {
        if (!$this->hasColumns('commandcode_spend', ['charged', 'reserved'])) {
            return null;
        }

        // This cap ledger has its own receipt IDs, including for calls also in
        // disclosure_spend. Its aggregates cannot be added to the other totals.
        return $this->db->fetchAssociative('SELECT COALESCE(SUM(charged),0) AS charged,
            SUM(CASE WHEN charged IS NULL THEN reserved END) AS reserved FROM commandcode_spend');
    }

    public function hunterCredits(?string $id): ?array
    {
        if ($id === null) return null;
        $this->hunterSchemaAvailable ??= $this->hasColumns('contact_research_job', ['id', 'state'])
            && $this->hasColumns('contact_discovery', ['id', 'result']);
        if (!$this->hunterSchemaAvailable) return null;

        $receipt = $this->db->fetchAssociative('SELECT j.state, d.result FROM contact_research_job j
            LEFT JOIN contact_discovery d ON d.id=j.id WHERE j.id=?', [$id]);
        if (!$receipt || $receipt['state'] === 'queued') return null;
        $result = json_decode($receipt['result'] ?? 'null', true, flags: JSON_THROW_ON_ERROR);
        if (($result['metadata']['request_state'] ?? null) === 'rejected') return null;
        $used = $result['metadata']['credits_used'] ?? null;
        return ['used'=>(float) $used, 'unknown'=>$used === null];
    }
}
