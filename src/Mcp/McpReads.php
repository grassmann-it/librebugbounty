<?php

declare(strict_types=1);

namespace App\Mcp;

use App\Entity\Finding;
use App\Repository\FindingRepository;
use App\Service\{ContactRouteService, DisclosureBudget, DisclosureStageQueue,
    FindingAnalysisStore, FindingAnalysisSuggestion, RecipientDomainCheck, ReportRoundCatalog, WorkerHealthRegistry, WorkerHeartbeatService,
    WorkflowCostLedger, WorkflowCosts};
use Doctrine\DBAL\Connection;

final class McpReads
{
    public function __construct(
        private readonly Connection $db,
        private readonly FindingRepository $findings,
        private readonly DisclosureStageQueue $stages,
        private readonly ContactRouteService $contacts,
        private readonly RecipientDomainCheck $mx,
        private readonly FindingAnalysisStore $analyses,
        private readonly FindingAnalysisSuggestion $suggestions,
        private readonly WorkflowCostLedger $ledger,
        private readonly DisclosureBudget $budget,
        private readonly ReportRoundCatalog $catalog,
        private readonly WorkerHealthRegistry $workers,
        private readonly WorkerHeartbeatService $heartbeats,
    ) {}

    public function queue(array $args): array
    {
        $items = $caseIds = $runCounts = $caseCounts = [];
        $now = time();
        $filters = array_intersect_key($args, ['stage'=>true, 'reason'=>true]);
        if (isset($filters['reason']) && $filters['reason'] !== 'none' && McpProjection::reason($filters['reason']) === 'other') {
            throw new McpFault('invalid_arguments');
        }
        foreach ($this->stages->select($filters) as $run) {
            if (max(0, $now - (int)$run['updated_at']) < ($args['min_age_minutes'] ?? 0) * 60) continue;
            $item = $this->run($run, $now);
            $key = $item['wait_class'];
            $runCounts[$key] = ($runCounts[$key] ?? 0) + 1;
            foreach ([$item['case_id'], ...$item['member_case_ids']] as $id) {
                if ($id !== null) $caseIds[$key][$id] = true;
            }
            $items[] = $item;
        }
        foreach ($caseIds as $key => $ids) $caseCounts[$key] = count($ids);
        $this->order($items);
        return [
            'as_of'=>McpProjection::utc($now), 'run_counts'=>(object)$runCounts, 'case_counts'=>(object)$caseCounts,
            'worker'=>$this->reportWorker($now), 'items'=>$items,
        ];
    }

    public function work(array $args): array
    {
        $kind = $args['kind'];
        $items = match ($kind) {
            'cribrum' => $this->cribrumWork(),
            'error_lead' => $this->errorLeads(),
            default => $this->stageWork($kind),
        };
        $items = array_values(array_filter($items, static fn (array $row): bool => match ($args['eligibility']) {
            'ready' => $row['blockers'] === [],
            'blocked' => $row['blockers'] !== [],
            default => true,
        }));
        $this->order($items);
        return ['as_of'=>McpProjection::utc(time()), 'items'=>$items];
    }

    public function case(array $args): array
    {
        $finding = $this->finding($args['case_id']);
        $run = $this->stages->current($finding->getId());
        $result = ['case_id'=>$finding->getId(), 'view'=>$args['view'], 'run'=>null, 'allowed_actions'=>[], 'blockers'=>[]];
        if ($run !== null) {
            $result['run'] = $this->run($run, time());
            $result['blockers'] = $result['run']['blockers'];
        }

        if ($args['view'] === 'summary') {
            $result['analysis'] = $this->analysis($finding);
            return $result;
        }
        if ($run === null) return $result + ['availability'=>'no_run'];
        if ($args['view'] === 'contact') {
            $candidates = DisclosureStageQueue::awaitsContact($run) ? $this->contactCandidates($run, $finding) : [];
            return $result + ['candidates'=>$candidates];
        }

        $details = $run['details'];
        if (!isset($details['round'], $details['writer'])) return $result + ['availability'=>'draft_missing'];
        $hasDraft = $this->db->fetchOne("SELECT 1 FROM ai_text_job j JOIN ai_text_round r ON r.id=j.round_id
            WHERE j.id=? AND j.round_id=? AND j.kind<>'review' AND j.state='done' AND r.finding_id=?",
            [$details['writer'], $details['round'], $run['finding_id']]);
        if (!$hasDraft) return $result + ['availability'=>'draft_missing'];

        $verdict = $details['reviewDecision']['verdict'] ?? null;
        if (!in_array($verdict, ['ok','fix'], true)) {
            $value = isset($details['review']) ? $this->db->fetchOne("SELECT json_extract(result,'$.verdict')
                FROM ai_text_job WHERE id=? AND round_id=? AND parent_id=? AND kind='review' AND state='done' AND json_valid(result)",
                [$details['review'], $details['round'], $details['writer']]) : null;
            $verdict = in_array($value, ['approved','changes_requested','missing_context'], true) ? $value : null;
        }
        return $result + ['draft'=>['verdict'=>$verdict]];
    }

    public function costs(array $args, array $grants): array
    {
        $from = $this->timestamp($args['from']);
        $until = $this->timestamp($args['until']);
        if ($from >= $until) throw new McpFault('invalid_arguments');
        if (!$grants['workspace_costs'] && $args['group_by'] === 'provider') throw new McpFault('cost_scope_required');
        if (!$this->ledger->available()) throw new McpFault('cost_ledger_unavailable');
        $attribution = [];
        if ($this->has('mcp_budget')) {
            foreach ($this->db->iterateAssociative('SELECT s.id,m.client,m.session FROM disclosure_spend s JOIN mcp_budget m ON m.budget_id=s.budget_id') as $row) {
                $attribution[$row['id']] = [
                    'client'=>is_string($row['client']) && preg_match('/\A[a-z0-9][a-z0-9_-]{0,47}\z/', $row['client']) ? $row['client'] : null,
                    'session'=>McpProjection::id($row['session']),
                ];
            }
        }
        $groups = [];
        $charged = $reserved = $unknown = 0;
        foreach ($this->ledger->entries() as $entry) {
            $owner = $attribution[$entry['booking_id']] ?? [];
            if (!$grants['workspace_costs'] && ($owner['client'] ?? null) !== $grants['client']) continue;
            if ($entry['booked_at'] === null) {
                ++$unknown;
                continue;
            }
            if ($entry['booked_at'] < $from || $entry['booked_at'] >= $until) continue;
            $key = $args['group_by'] === 'provider' ? WorkflowCosts::provider($entry) : ($owner[$args['group_by']] ?? 'unattributed');
            $group = $groups[$key] ?? ['charged_microusd'=>0, 'reserved_open_microusd'=>0, 'unknown_count'=>0];
            $group['charged_microusd'] += (int)$entry['charged'];
            $group['reserved_open_microusd'] += (int)$entry['reserved'];
            $group['unknown_count'] += (int)($entry['charged'] === null && $entry['reserved'] === null);
            $groups[$key] = $group;
            $charged += (int)$entry['charged'];
            $reserved += (int)$entry['reserved'];
            $unknown += (int)($entry['charged'] === null && $entry['reserved'] === null);
        }
        $limit = $grants['workspace_costs'] ? $this->budget->limit('stages.budget') : null;
        try {
            $remaining = $grants['workspace_costs'] ? max(0, $this->catalog->read()['budget'] - DisclosureBudget::textSpent($this->db)) : null;
        } catch (\DomainException|\RuntimeException) {
            $remaining = null;
        }
        return ['as_of'=>McpProjection::utc(time()), 'from'=>$args['from'], 'until'=>$args['until'], 'currency'=>'USD',
            'group_by'=>$args['group_by'], 'groups'=>(object)$groups, 'charged_microusd'=>$charged,
            'reserved_open_microusd'=>$reserved, 'remaining_microusd'=>$remaining, 'default_run_limit_microusd'=>$limit, 'unknown_count'=>$unknown];
    }

    public function worker(): array
    {
        $items = $counts = [];
        foreach ([
            'report'=>['ai_text_job','state','created_at','id'],
            'contact'=>['contact_research_job','state','created_at','id'],
            'screenshot'=>['screenshot_job','status','requested_at','id'],
            'stage'=>['disclosure_stage_run','state','updated_at','id'],
            'error_lead'=>['error_lead_run','state','updated_at','observation_id'],
        ] as $queue => [$table, $state, $created, $id]) {
            if (!$this->has($table)) continue;
            $where = $queue === 'stage' ? " IN ('running','waiting')" : " IN ('queued','running','pending','dispatching')";
            $counts[$queue] = (object)array_map('intval', $this->db->fetchAllKeyValue("SELECT $state, COUNT(*) FROM $table WHERE $state$where GROUP BY $state"));
            foreach ($this->db->iterateAssociative("SELECT $id AS id, $state AS state, $created AS at FROM $table WHERE $state$where
                ORDER BY $created, $id LIMIT 5001") as $row) {
                $items[] = ['job_id'=>McpProjection::id($row['id']), 'queue'=>$queue, 'state'=>$row['state'], 'last_progress_at'=>McpProjection::utc($row['at'])];
            }
        }
        $this->order($items);
        $now = time();
        return ['as_of'=>McpProjection::utc($now), 'counts'=>(object)$counts, 'workers'=>$this->workerSignals($now), 'items'=>$items];
    }

    private function finding(string $id): Finding
    {
        return $this->findings->find($id) ?? throw new McpFault('case_missing');
    }

    private function run(array $run, int $now): array
    {
        $state = in_array($run['state'], ['running','waiting','blocked','done'], true) ? $run['state'] : 'other';
        $reason = McpProjection::reason($run['reason']);
        $details = $run['details'];
        $lease = max(0, (int)($details['platformDispatch']['until'] ?? 0), (int)($details['contactDispatch']['expires'] ?? 0),
            (int)($details['cribrumDispatch']['expires'] ?? 0));
        $retry = max(0, (int)($details['contactChoice']['dnsRetryAt'] ?? 0));
        foreach ($details['researchRetryAt'] ?? [] as $scheduled) $retry = max($retry, (int)$scheduled);
        $operator = DisclosureStageQueue::awaitsContact($run)
            || in_array($reason, ['review_decision','review_unresolved','revision_unchanged','external_fix_open','gmail_ready'], true);
        $budgetStop = in_array($reason, ['research_budget','route_budget','budget_reached','contact_choice_cost','mcp_budget_exceeded'], true);
        $wait = match (true) {
            $budgetStop => 'budget',
            $operator => 'operator',
            $lease > $now || $retry > $now => 'waiting',
            $state === 'running' && $lease > 0 && $now - (int)$run['updated_at'] > 900 => 'possible_stall',
            default => $state,
        };
        $next = match ($wait) {
            'budget' => 'operator_budget_review',
            'operator' => 'operator_decision',
            'possible_stall' => 'check_worker',
            default => null,
        };
        $blockers = $reason === null || $state === 'done' ? [] : [$reason];
        $notes = array_filter([McpProjection::reason($details['contactChoice']['issue'] ?? null),
            McpProjection::reason($details['reviewNote'] ?? null)], static fn (?string $code): bool => $code !== null && $code !== 'other');
        $evidenceAt = McpProjection::utc($details['platformResearchFetchedAt'] ?? null);
        return [
            'case_id'=>McpProjection::id($run['finding_id']), 'run_id'=>McpProjection::id($run['id']),
            'member_case_ids'=>array_values(array_filter(array_map(McpProjection::id(...), array_keys($details['members'] ?? [])))),
            'stage'=>$run['stage'], 'target'=>$run['target'], 'state'=>$state, 'reason'=>$reason,
            'revision'=>DisclosureStageQueue::revision($run), 'last_progress_at'=>McpProjection::utc($run['updated_at']),
            'age_seconds'=>max(0, $now - (int)$run['updated_at']), 'wait_class'=>$wait,
            'lease_until'=>McpProjection::utc($lease), 'retry_after'=>McpProjection::utc($retry),
            'evidence_age_seconds'=>$evidenceAt === null ? null : max(0, $now - (int)strtotime($evidenceAt)),
            'allowed_actions'=>[], 'next_action'=>$next,
            'blockers'=>array_values(array_unique([...$blockers, ...$notes])),
        ];
    }

    private function stageWork(string $kind): array
    {
        $now = time();
        $items = [];
        foreach ($this->stages->select([]) as $run) {
            $eligible = match ($kind) {
                'review' => $run['stage'] === 4,
                'write' => $run['stage'] === 3 || ($run['stage'] === 4
                    && (in_array($run['reason'], ['revision_unchanged','external_fix_open'], true)
                        || ($run['details']['reviewNote'] ?? null) === 'revision_unchanged')),
                'contact' => DisclosureStageQueue::awaitsContact($run),
            };
            if (!$eligible || $run['state'] === 'done' && $kind !== 'contact') continue;
            $item = $this->run($run, $now);
            $decisionReady = ($kind === 'review' && $this->stages->awaitsReviewDecision($run))
                || ($kind === 'contact' && $item['reason'] !== 'contact_choice_cost');
            if ($decisionReady) {
                $item['blockers'] = [];
            } elseif ($item['blockers'] === [] && $item['state'] === 'running') {
                $item['blockers'] = ['worker_pending'];
            }
            $items[] = $item + ['why'=>in_array('revision_unchanged', $item['blockers'], true) ? 'revision_unchanged'
                : ($item['reason'] ?? ($decisionReady ? 'decision_ready' : 'worker_pending'))];
        }
        return $items;
    }

    private function contactCandidates(array $run, Finding $finding): array
    {
        $items = [];
        foreach (array_slice($this->contacts->stageEvidence($run, $finding), 0, 100) as $entry) {
            if (McpProjection::id($entry['attempt']) === null || !is_int($entry['index'])) continue;
            $email = $entry['channel'] === 'email';
            $status = $email ? $this->mx->check(preg_replace('/^mailto:/i', '', trim($entry['value'])), cachedOnly: true)['status'] : null;
            $items[] = ['attempt'=>$entry['attempt'], 'index'=>$entry['index'],
                'channel'=>$entry['channel'], 'target'=>$email ? '[address masked]' : '[link masked]',
                'evidence_count'=>count($entry['proofs']), 'observed_at'=>McpProjection::utc($entry['date']),
                'foreign'=>$entry['foreign'], 'foreign_own_contact'=>$entry['foreignOwnContact'], 'mx_status'=>$status];
        }
        return $items;
    }

    private function analysis(Finding $finding, ?bool $included = null): ?array
    {
        $analysis = $this->analyses->view($finding);
        if ($analysis === null) return null;
        $included ??= $this->suggestions->includedRoute();
        $blockers = match (true) {
            !$analysis['aiAvailable'] || $analysis['observationId'] === null => ['cribrum_observation'],
            $analysis['proposals'] !== null => ['analysis_available'],
            !$included => ['route_cribrum'],
            default => [],
        };
        return ['case_id'=>$finding->getId(), 'revision'=>$analysis['revision'],
            'observation_id'=>McpProjection::id($analysis['observationId']),
            'allowed_actions'=>[],
            'blockers'=>$blockers];
    }

    private function cribrumWork(): array
    {
        if (!$this->has('http_observation')) return [];
        $included = $this->suggestions->includedRoute();
        $items = [];
        foreach ($this->db->fetchAllAssociative("SELECT h.finding_id, MAX(h.created_at) AS seen
            FROM http_observation h JOIN finding f ON f.id=h.finding_id
            WHERE h.artifact_sha256 IS NOT NULL AND h.poc_revision=f.poc_revision
                AND f.status NOT IN ('duplicate','discarded') GROUP BY h.finding_id ORDER BY seen,h.finding_id LIMIT 5001") as $row) {
            $analysis = $this->analysis($this->finding($row['finding_id']), $included);
            if ($analysis !== null) $items[] = $analysis + ['why'=>$analysis['blockers'][0] ?? 'stored_observation',
                'last_progress_at'=>McpProjection::utc($row['seen'])];
        }
        return $items;
    }

    private function errorLeads(): array
    {
        if (!$this->has('error_lead_proposal')) return [];
        $items = [];
        foreach ($this->db->iterateAssociative("SELECT p.id, o.finding_id, o.id AS observation_id, r.updated_at
            FROM error_lead_proposal p JOIN http_observation o ON o.id=p.observation_id AND o.artifact_sha256=p.artifact_sha256
            JOIN error_lead_run r ON r.observation_id=p.observation_id AND r.artifact_sha256=p.artifact_sha256
            JOIN finding f ON f.id=o.finding_id AND f.poc_revision=o.poc_revision
            WHERE p.decision IS NULL AND f.status NOT IN ('duplicate','discarded') ORDER BY r.updated_at,p.id LIMIT 5001") as $row) {
            $items[] = ['case_id'=>McpProjection::id($row['finding_id']), 'item_id'=>(int)$row['id'],
                'observation_id'=>McpProjection::id($row['observation_id']), 'why'=>'operator_review',
                'last_progress_at'=>McpProjection::utc($row['updated_at']), 'allowed_actions'=>[], 'blockers'=>[]];
        }
        return $items;
    }

    private function reportWorker(int $now): array
    {
        $reports = array_values(array_filter($this->workerSignals($now), static fn (array $row): bool => $row['kind'] === 'report'));
        usort($reports, static fn (array $a, array $b): int => $b['last_seen_at'] <=> $a['last_seen_at']);
        return $reports[0] ?? ['kind'=>'report', 'status'=>'unknown', 'last_seen_at'=>null];
    }

    private function workerSignals(int $now): array
    {
        if (!$this->has('setting')) return [];
        $items = [];
        foreach (['report','screenshot','recheck','update'] as $kind) {
            $prefix = 'worker.heartbeat.'.$kind.'.';
            $ids = array_unique([...array_keys($this->workers->forKind($kind)), ...
                $this->db->fetchFirstColumn('SELECT substr(id,?) FROM setting WHERE id LIKE ? LIMIT 100', [strlen($prefix) + 1, $prefix.'%'])]);
            foreach ($ids as $id) {
                if (!preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', $id)) continue;
                $seen = $this->heartbeats->lastSeen($kind, $id)?->getTimestamp();
                $items[] = ['kind'=>$kind, 'last_seen_at'=>McpProjection::utc($seen),
                    'status'=>$seen === null ? 'unknown' : ($now - $seen <= 90 ? 'recent' : 'stale')];
            }
        }
        return $items;
    }

    private function has(string $table): bool
    {
        return (bool)$this->db->fetchOne('SELECT 1 FROM sqlite_master WHERE name=? AND type=\'table\'', [$table]);
    }

    private function timestamp(string $value): int
    {
        $time = strtotime($value);
        if ($time === false || gmdate('Y-m-d\TH:i:s\Z', $time) !== $value) throw new McpFault('invalid_arguments');
        return $time;
    }

    private function order(array &$items): void
    {
        usort($items, static fn (array $a, array $b): int =>
            [($a['wait_class'] ?? '') !== 'operator', $a['blockers'] ?? [], $a['last_progress_at'] ?? null,
                $a['run_id'] ?? $a['job_id'] ?? $a['case_id'] ?? null]
            <=> [($b['wait_class'] ?? '') !== 'operator', $b['blockers'] ?? [], $b['last_progress_at'] ?? null,
                $b['run_id'] ?? $b['job_id'] ?? $b['case_id'] ?? null]);
    }
}
