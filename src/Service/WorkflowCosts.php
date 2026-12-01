<?php

declare(strict_types=1);

namespace App\Service;

use App\Doctrine\SqliteConnection;
use Doctrine\DBAL\Connection;

final class WorkflowCosts
{
    public const PATH = '/ai/costs';
    private const WINDOWS = ['day'=>86_400, 'week'=>604_800, 'all'=>null];
    private const EMPTY = ['charged'=>0, 'reserved'=>null, 'comparison'=>null];
    private const MODEL_PROVIDERS = [
        'gpt-'=>'openai', 'o1'=>'openai', 'o3'=>'openai', 'o4'=>'openai', 'claude-'=>'anthropic',
    ];

    public function __construct(private readonly Connection $db, private readonly WorkflowCostLedger $ledger) {}

    public function forRuns(array $ids): array
    {
        $runs = [];
        foreach ($this->ledger->forRuns($ids) as $entry) {
            $id = $entry['run_id'];
            $runs[$id] ??= ['groups'=>[], 'unassigned'=>self::EMPTY];
            if ($entry['booked_at'] === null) {
                self::add($runs[$id]['unassigned'], $entry);
            } else {
                self::group($runs[$id]['groups'], $entry);
            }
        }

        return $runs;
    }

    public function report(?int $now = null): ?array
    {
        $now ??= time();
        return SqliteConnection::readTransactional($this->db, function () use ($now): ?array {
            if (!$this->ledger->available() || !$this->outcomesAvailable()) {
                return null;
            }

            $periods = array_fill_keys(array_keys(self::WINDOWS), [
                'totals'=>self::EMPTY, 'groups'=>[], 'unassigned'=>self::EMPTY, 'undated'=>self::EMPTY,
                'drafts'=>0, 'draft_charged'=>0, 'cost_per_draft'=>null,
            ]);
            $runCharges = [];
            foreach ($this->ledger->entries() as $entry) {
                if ($entry['booked_at'] !== null && $entry['booked_at'] > $now) {
                    continue;
                }
                $attributed = $entry['run_id'] !== null && $entry['booked_at'] !== null;
                if ($attributed) {
                    $id = $entry['run_id'];
                    $runCharges[$id] = ($runCharges[$id] ?? 0) + (int) $entry['charged'];
                }
                foreach (self::periods($entry['booked_at'], $now) as $key) {
                    $period = &$periods[$key];
                    self::add($period['totals'], $entry);
                    self::group($period['groups'], $entry);
                    if (!$attributed) {
                        self::add($period['unassigned'], $entry);
                    }
                    if ($entry['booked_at'] === null) {
                        self::add($period['undated'], $entry);
                    }
                    unset($period);
                }
            }

            $top = [];
            foreach ($this->runOutcomes() as $run) {
                $charged = $runCharges[$run['id']] ?? 0;
                if ($charged > 0) {
                    $top[] = ['id'=>$run['id'], 'hostname'=>$run['hostname'], 'charged'=>$charged];
                }
                if ($run['completed'] && ($run['completed_at'] === null || $run['completed_at'] <= $now)) {
                    foreach (self::periods($run['completed_at'], $now) as $key) {
                        ++$periods[$key]['drafts'];
                        $periods[$key]['draft_charged'] += $charged;
                    }
                }
            }
            foreach ($periods as &$period) {
                if ($period['drafts'] > 0) {
                    $period['cost_per_draft'] = (int) round($period['draft_charged'] / $period['drafts']);
                }
            }
            unset($period);
            usort($top, static fn (array $a, array $b): int => $b['charged'] <=> $a['charged'] ?: strcmp($a['id'], $b['id']));

            return ['periods'=>$periods, 'top'=>array_slice($top, 0, 20), 'commandcode'=>$this->ledger->commandCode()];
        });
    }

    private static function periods(?int $time, int $now): iterable
    {
        foreach (self::WINDOWS as $key => $seconds) {
            if ($seconds === null || ($time !== null && $time >= $now - $seconds)) {
                yield $key;
            }
        }
    }

    private function outcomesAvailable(): bool
    {
        return (bool) $this->db->fetchOne(<<<'SQL'
            SELECT (SELECT COUNT(*) FROM pragma_table_info('finding') WHERE name IN ('id','domain_id'))=2
                AND (SELECT COUNT(*) FROM pragma_table_info('domain') WHERE name IN ('id','hostname'))=2
                AND (SELECT COUNT(*) FROM pragma_table_info('disclosure_stage_run') WHERE name IN ('stage','state','reason'))=3
                AND EXISTS (SELECT 1 FROM pragma_table_info('ai_text_job') WHERE name='state')
                AND EXISTS (SELECT 1 FROM pragma_table_info('ai_text_attempt') WHERE name='state')
            SQL);
    }

    /**
     * Count one output per run: a finished email writer/revision or a filed email
     * (including later replacement, removal or sending). Web-form text does
     * not count. Use the earliest recorded writer success or filing event.
     * Undated outputs only enter the all-time cohort.
     * The numerator is the cohort's lifetime attributed charges through now,
     * including work before the window. Failed runs, reservations and comparisons
     * are excluded. Historical runs still count if their outputs are recorded.
     */
    private function runOutcomes(): iterable
    {
        return $this->db->iterateAssociative(<<<'SQL'
            WITH filing_history AS (
                SELECT r.id,MIN(CASE WHEN json_type(e.value,'$.at')='integer' AND json_extract(e.value,'$.at')>0
                    THEN json_extract(e.value,'$.at') END) AS filed_at
                FROM disclosure_stage_run r,json_each(r.history) e
                WHERE json_extract(e.value,'$.stage')=5 AND
                    (json_extract(e.value,'$.state')='done' OR json_extract(e.value,'$.reason') IN ('draft_removed','draft_sent'))
                GROUP BY r.id
            ), outcomes AS (
                SELECT r.id,d.hostname,j.id AS writer,
                    (SELECT MIN(NULLIF(a.finished,0)) FROM ai_text_attempt a WHERE a.job_id=j.id AND a.state='done') AS written_at,
                    json_extract(r.details,'$.output') IS NOT 'form_text' AND r.stage=5
                        AND (r.state='done' OR r.reason IN ('draft_removed','draft_sent')) AS filed
                FROM disclosure_stage_run r
                JOIN finding f ON f.id=r.finding_id JOIN domain d ON d.id=f.domain_id
                LEFT JOIN ai_text_job j ON j.id=json_extract(r.details,'$.writer')
                    AND j.kind IN ('writer','revision','edit') AND j.state='done'
                    AND json_extract(r.details,'$.output')='email'
            )
            SELECT o.id,o.hostname,o.writer IS NOT NULL OR o.filed OR h.id IS NOT NULL AS completed,
                COALESCE(MIN(o.written_at,h.filed_at),o.written_at,h.filed_at) AS completed_at
            FROM outcomes o LEFT JOIN filing_history h ON h.id=o.id
            SQL);
    }

    private static function group(array &$groups, array $entry): void
    {
        $billing = $entry['subscription'] ? 'subscription' : 'metered';
        $provider = self::provider($entry);
        $model = $entry['model'] ?? '';
        $purpose = match (true) {
            (bool) $entry['web_lookup'] => 'web',
            (bool) $entry['operator_bundle'] => 'operator_bundle',
            (bool) $entry['contact_choice'] => 'contact',
            (bool) $entry['finding_analysis'] => 'cribrum',
            $entry['kind'] === 'review' => match ($entry['second_review']) {
                1 => 'second_review',
                0 => 'review',
                default => 'review_unknown',
            },
            in_array($entry['kind'], ['writer', 'revision'], true) => 'writer',
            $entry['kind'] === 'edit' => 'edit',
            default => $entry['purpose'] ?? 'unknown',
        };

        $group = &$groups[$billing];
        $group ??= self::EMPTY + ['providers'=>[]];
        self::add($group, $entry);
        $byProvider = &$group['providers'][$provider];
        $byProvider ??= self::EMPTY + ['models'=>[]];
        self::add($byProvider, $entry);
        $byModel = &$byProvider['models'][$model];
        $byModel ??= self::EMPTY + ['purposes'=>[]];
        self::add($byModel, $entry);
        $byModel['purposes'][$purpose] ??= self::EMPTY;
        self::add($byModel['purposes'][$purpose], $entry);
    }

    /** Use the frozen route, then pool/ledger, then recognisable model IDs. */
    public static function provider(array $entry): string
    {
        $host = parse_url($entry['endpoint'] ?? '', PHP_URL_HOST);
        $pool = preg_replace('/^(?:http:)?(?:ui-)?|(?:-plan)$/', '', $entry['pool'] ?? '');
        foreach (AiConnectionStore::PRESETS as $id => $preset) {
            if ($host !== null && isset($preset['base']) && $host === parse_url($preset['base'], PHP_URL_HOST)) {
                // Z.ai shares a host between the metered API and its coding plan.
                return in_array($pool, ['zai','zaicoding'], true) && $id === 'zai' ? $pool : $id;
            }
        }
        foreach ([$pool, $entry['web_provider'], $entry['provider']] as $candidate) {
            if (isset(AiConnectionStore::PRESETS[$candidate])) {
                return $candidate;
            }
        }
        $model = strtolower($entry['model'] ?? '');
        $namespace = strstr($model, '/', true);
        if ($namespace !== false && isset(AiConnectionStore::PRESETS[$namespace])) {
            return $namespace;
        }
        foreach (self::MODEL_PROVIDERS as $prefix => $id) {
            if (str_starts_with($model, $prefix)) {
                return $id;
            }
        }

        return 'unknown';
    }

    private static function add(array &$total, array $entry): void
    {
        $total['charged'] += (int) $entry['charged'];
        foreach (['reserved', 'comparison'] as $key) {
            if ($entry[$key] !== null) {
                $total[$key] = ($total[$key] ?? 0) + (int) $entry[$key];
            }
        }
    }
}
