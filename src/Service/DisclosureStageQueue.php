<?php

declare(strict_types=1);

namespace App\Service;

use App\Doctrine\SqliteConnection;
use App\Entity\Finding;
use App\Pipeline\FindingState\ClaimStateProjection;
use App\Pipeline\Operator\{BundleCandidateFinder, ExactHost, OperatorTime};
use App\Repository\FindingRepository;
use App\Service\EmailLint\EmailBlockLint;
use App\Value\RegistrableDomain;
use Doctrine\DBAL\{ArrayParameterType, Connection, ParameterType};
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\Uid\Uuid;

final class DisclosureStageQueue
{
    public const DRAFT_FEEDBACK = ['fixed','not_reproducible','writing','other'];
    public const SQL_SIGNAL_UNREVIEWED = 'sql_signal_unreviewed';
    public const PILOT_RETRY_STAGES = ['research_uncertain'=>1, 'contact_decision'=>2, 'writer_failed'=>3];
    /** `stale` and `review_failed` are not metered once per run. */
    public const INTERRUPTED_RETRY_REASONS = ['cribrum_failed', 'step_unavailable'];
    public const PILOT_RETRY_REASONS = ['research_uncertain', 'contact_decision', 'writer_failed', 'stale', 'review_failed', 'redraft', 'replace_draft', 'gmail_checkpoint', 'research_again', 'claim_conflict', ...self::INTERRUPTED_RETRY_REASONS];
    /** A review job in one of these states produced a verdict; every other finished state is a technical failure. */
    private const REVIEW_VERDICT_STATES = ['done', 'missing_context'];
    private const DRAFT_CHECK_INTERVAL = 86400;
    private const GMAIL_DISPATCH_WINDOW = 115; // The bridge has a 100-second deadline after connecting.
    private const RECIPIENT_DNS_RETRY_DUE = "stage=2 AND state='waiting' AND reason='contact_decision'
        AND json_extract(details,'$.contactChoice.dnsRetryAt')<=CAST(:now AS INTEGER)";
    private const PARKED_WRITER_FIX_INTERVAL = 60;
    private const PARKED_WRITER_FIX = "stage=3 AND state='waiting' AND reason='external_fix_open'
        AND json_extract(details,'$.reviewDecision.verdict')='fix'
        AND json_type(details,'$.externalFix.auditVersion')='integer'
        AND json_type(details,'$.externalFix.hint')='text'
        AND json_extract(details,'$.externalFix.auditVersion')=json_extract(details,'$.reviewDecision.auditVersion')
        AND json_type(details,'$.externalFix.redraftRetried') IS NULL";
    private const AUTO_MUTATIONS_DISABLED = 'auto_mutations_disabled';
    private const SCAN_LIMIT = 24;

    private int $nextParkedWriterFixCheck = 0;
    private int $scanCursor = 0;
    private int $scanEnd = 0;
    private int $bundleScan = 0;
    private array $phaseMetrics = [];

    public function __construct(
        private readonly Connection $db,
        private readonly FindingRepository $findings,
        private readonly ContactWorklist $worklist,
        private readonly ContactResearchQueue $research,
        private readonly ContactRouteService $contacts,
        private readonly ContactBoardBatch $board,
        private readonly HunterContactProvider $hunter,
        private readonly ReportRoundService $rounds,
        private readonly CaseEmailQueue $emails,
        private readonly ModelRouteOverview $routes,
        private readonly EmailWritingProfileService $styles,
        #[AutowireServiceClosure(GmailDraftService::class)]
        private readonly \Closure $gmail,
        private readonly DisclosureStageGuard $guard,
        private readonly SettingsService $settings,
        private readonly ContactLookupRecovery $lookupRecovery,
        private readonly ContactSelection $contactSelection,
        private readonly DisclosureGrouping $grouping,
        private readonly ?DisclosureRecordService $disclosure = null,
        private readonly ?DisclosureBudget $budgets = null,
        private readonly ?FindingAnalysisSuggestion $cribrum = null,
        private readonly ?ReportWritingStyle $writingStyles = null,
        private readonly ?BundleCandidateFinder $bundleCandidates = null,
        private readonly ?OperatorBundleDecision $bundleDecisions = null,
        private readonly ?OperatorBundleAssessment $bundleAssessment = null,
        private readonly ?WorkerFailure $failures = null,
        private readonly SqliteBusyRetry $replacementBusyRetry = new SqliteBusyRetry(),
        private readonly ?ReportRoundCatalog $catalog = null,
        private readonly ?StageMcpRoutes $mcpRoutes = null,
    ) {}

    public function available(): bool
    {
        return $this->worklist->available() && (bool)$this->db->fetchOne(
            "SELECT 1 FROM sqlite_master WHERE name='disclosure_stage_run'
                AND EXISTS (SELECT 1 FROM pragma_table_info('contact_workflow_rule') WHERE name='target_stage')",
        );
    }

    public function current(string $finding): ?array
    {
        return $this->available() ? self::currentRun($this->db, $finding) : null;
    }

    /** Resolve the lead from the caller's active database snapshot. */
    public static function currentRun(Connection $db, string $finding): ?array
    {
        $row = $db->fetchAssociative("SELECT * FROM disclosure_stage_run r
            WHERE (finding_id=:finding OR EXISTS(SELECT 1 FROM json_each(details,'$.members') WHERE key=:finding)
                OR EXISTS(SELECT 1 FROM json_each(details,'$.duplicates') WHERE key=:finding))
            ORDER BY rowid DESC LIMIT 1", ['finding'=>$finding]);
        if (!$row) return null;
        $run = self::resolveRunOwner(self::decode($row), $finding, static fn (string $id): ?array => self::readRunById($db, $id));
        if (isset($run['details']['duplicates'][$finding])) {
            $duplicate = $run['details']['duplicates'][$finding];
            $run['state'] = 'blocked';
            $run['reason'] = 'duplicate_finding';
            $run['basis'] = $duplicate['basis'];
            $run['details']['duplicateOf'] = array_diff_key($duplicate, ['basis'=>true]);
        }
        return $run;
    }

    private static function resolveRunOwner(array $run, string $finding, callable $lookup): array
    {
        $seen = [$run['id']=>true];
        while ($reference = match ($run['reason']) {
            'merged_into' => $run['details']['mergedInto']['runId'] ?? null,
            'duplicate_finding' => $run['details']['duplicateOf']['runId'] ?? null,
            default => null,
        }) {
            if (isset($seen[$reference])) break;
            $seen[$reference] = true;
            $lead = $lookup($reference);
            if (!isset($lead['details']['members'][$finding]) && !isset($lead['details']['duplicates'][$finding])) break;
            $run = $lead;
        }
        return $run;
    }

    private function caseRunOwners(array $runIds, array $cases): array
    {
        $first = (int)$this->db->fetchOne('SELECT MIN(rowid) FROM disclosure_stage_run WHERE id IN (?)', [$runIds], [ArrayParameterType::STRING]);
        $latest = DisclosureStageOwnership::latest($this->db, $cases, $first);
        if (!$latest) return [];
        $rows = array_column($this->db->fetchAllAssociative('SELECT rowid AS scan_id,* FROM disclosure_stage_run WHERE rowid IN (?)',
            [array_unique(array_values($latest))], [ArrayParameterType::INTEGER]), null, 'scan_id');
        $cache = [];
        $lookup = function (string $id) use (&$cache): ?array {
            if (!array_key_exists($id, $cache)) $cache[$id] = $this->runById($id);
            return $cache[$id];
        };
        $owners = [];
        foreach ($latest as $finding => $rowId) {
            $row = $rows[$rowId];
            $run = $cache[$row['id']] ??= self::decode($row);
            $owners[$finding] = self::resolveRunOwner($run, $finding, $lookup)['id'];
        }
        return $owners;
    }

    private function runById(string $id): ?array
    {
        return self::readRunById($this->db, $id);
    }

    private static function readRunById(Connection $db, string $id): ?array
    {
        $row = $db->fetchAssociative('SELECT * FROM disclosure_stage_run WHERE id=?', [$id]);
        return $row ? self::decode($row) : null;
    }

    private function runVersions(array $ids): array
    {
        return $this->db->fetchAllAssociative('SELECT rowid AS scan_id,* FROM disclosure_stage_run WHERE id IN (?) ORDER BY id',
            [$ids], [ArrayParameterType::STRING]);
    }

    private function caseVersions(array $ids): array
    {
        return $this->db->fetchAllAssociative('SELECT f.id,f.domain_id,d.hostname,f.poc_revision,f.status,f.manual_assessment,f.discard_reason,
            f.assessed_at,f.submitted_at,f.created_at,
            p.revision,p.current_basis_revision,p.is_current,p.snapshot_sha256,p.gate,
            a.correction_revision,w.finding_id AS work_item,t.revision AS contact_revision,t.channel,t.destination,t.source,t.provenance,
            s.changed_at AS case_policy_changed,h.changed_at AS domain_policy_changed
            FROM finding f JOIN domain d ON d.id=f.domain_id LEFT JOIN finding_report_current p ON p.finding_id=f.id
            LEFT JOIN finding_analysis a ON a.finding_id=f.id LEFT JOIN contact_work_item w ON w.finding_id=f.id
            LEFT JOIN finding_follow_up s ON s.finding_id=f.id LEFT JOIN domain_work_restriction h ON h.hostname=lower(d.hostname)
            LEFT JOIN finding_contact_route t ON t.finding_id=f.id WHERE f.id IN (?) ORDER BY f.id',
            [$ids], [ArrayParameterType::STRING]);
    }

    private function latestRunRows(array $findings): array
    {
        if (!$findings) return [];
        return $this->db->fetchAllAssociative('SELECT r.finding_id,r.id,r.rowid FROM disclosure_stage_run r
            WHERE r.finding_id IN (?) AND r.rowid=(SELECT MAX(later.rowid) FROM disclosure_stage_run later WHERE later.finding_id=r.finding_id)
            ORDER BY r.finding_id', [$findings], [ArrayParameterType::STRING]);
    }

    public function summaries(array $ids): array
    {
        if (!$ids || !$this->available()) return [];
        $rows = $this->db->fetchAllAssociative("WITH cases AS (
            SELECT finding_id,rowid AS run FROM disclosure_stage_run UNION ALL
            SELECT j.key,r.rowid FROM disclosure_stage_run r,json_each(r.details,'$.members') j UNION ALL
            SELECT j.key,r.rowid FROM disclosure_stage_run r,json_each(r.details,'$.duplicates') j
        ), latest AS (SELECT finding_id,MAX(run) AS run FROM cases WHERE finding_id IN (?) GROUP BY finding_id)
            SELECT latest.finding_id,stage,state,reason,r.id,r.target,r.history,r.details,json_extract(details,'$.coverage') AS coverage,
                json_extract(details,'$.sameFamily') AS same_family,json_extract(details,'$.output') AS output,
                r.finding_id AS lead,json_extract(details,'$.round') AS round,json_extract(details,'$.summary') AS research
            FROM latest JOIN disclosure_stage_run r ON r.rowid=latest.run",
            [$ids], [ArrayParameterType::STRING]);
        foreach ($rows as &$row) {
            $run = self::decode($row);
            unset($row['id'], $row['target'], $row['history'], $row['details']);
            $row['revision'] = null;
            $row['research'] = json_decode($row['research'] ?? '[]', true, flags: JSON_THROW_ON_ERROR);
            if ($row['finding_id'] === $row['lead'] && $row['reason'] !== 'merged_into' && $row['reason'] !== 'duplicate_finding') {
                $row['revision'] = self::revision($run);
                continue;
            }
            $run = $this->current($row['finding_id']);
            if ($run) {
                $row = array_replace($row, array_intersect_key($run, array_flip(['stage','state','reason'])), [
                    'lead'=>$run['finding_id'], 'round'=>$run['details']['round'] ?? null,
                    'coverage'=>$run['details']['coverage'] ?? null, 'output'=>$run['details']['output'] ?? null,
                    'same_family'=>$run['details']['sameFamily'] ?? null, 'research'=>$run['details']['summary'] ?? [],
                    'revision'=>$run['finding_id'] === $row['finding_id'] ? self::revision($run) : null,
                ]);
            }
        }
        unset($row);
        return array_column($rows, null, 'finding_id');
    }

    public static function reasonLink(?string $reason): ?string
    {
        return match ($reason) {
            'route_writer', 'route_writer_sql', 'route_reviewer', 'route_contact', 'route_cribrum' => ModelRouteOverview::PATH.'#role-'.substr($reason,6),
            'provider_budget' => ModelRouteOverview::PATH.'#disclosure-budgets',
            'route_budget' => ModelRouteOverview::PATH.'#round-budget',
            'route_contact_choice', 'contact_choice_cost' => ModelRouteOverview::PATH.'#role-contact_choice',
            default => null,
        };
    }

    public function basis(Finding $finding, bool $machineSql = false): ?array
    {
        $machine = ClaimStateProjection::machineEvidenceSql($this->db);
        $human = AssessmentHistoryProjection::confirmedManuallySql($this->db);
        $sqlClaim = $machineSql ? DisclosurePilotSql::claimSql() : 'SELECT NULL';
        $eligible = $machineSql ? '' : " AND p.gate='eligible'";
        $row = $this->db->fetchAssociative("SELECT p.snapshot_sha256, p.snapshot_json, ($human) AS human,
                json_extract($machine,'$.claim.state') AS machine, ($sqlClaim) AS sql_claim,
                f.url,f.poc_url,f.poc_revision,f.method,f.payload,f.expected_evidence,f.request_params
            FROM finding f JOIN finding_report_current p ON p.finding_id=f.id AND p.is_current=1$eligible
            WHERE f.id=?", [$finding->getId()]);
        if (!$row || !hash_equals($row['snapshot_sha256'], hash('sha256', $row['snapshot_json']))
            || (!$row['human'] && $row['machine'] !== 'confirmed')) return null;
        $snapshot = json_decode($row['snapshot_json'], true, flags: JSON_THROW_ON_ERROR);
        $sql = json_decode($row['sql_claim'] ?? 'null', true, flags: JSON_THROW_ON_ERROR);
        if ($machineSql) {
            if (!$sql || !DisclosurePilotSql::allowsSnapshot($snapshot)) return null;
            $sql['observationId'] = FindingAnalysisObservation::currentId($this->db, $finding->getId(), $row);
        }
        $binding = ContactDiscoveryService::bindingFor($this->db, $finding);
        $manualSql = array_filter($snapshot['claims'] ?? [], static fn (array $claim): bool =>
            in_array($claim['claim'], ['sqli_suspected', 'sql_injection'], true)
            && $claim['source'] === 'manual' && $claim['reportSelected'] && isset($claim['artifactSha256']));
        $components = array_column($sql === null ? $snapshot['components'] : DisclosurePilotSql::components($snapshot['components'], $sql['claim']), 'code');
        return $binding + [
            'hash'=>hash('sha256', $row['snapshot_sha256'].$binding['fingerprint'].($sql === null ? '' : ReportRoundCatalog::json($sql))),
            'snapshot'=>$row['snapshot_sha256'], 'human'=>(bool)$row['human'], 'machine'=>$row['machine'] === 'confirmed',
            'components'=>$components,
            'errorLeadTagged'=>(bool)array_intersect(ErrorLeadQueue::CLASSIFICATION_TAGS,
                [...($snapshot['tags'] ?? []), ...($snapshot['caseSummary']['hints'] ?? []), ...$components,
                    ...array_column($snapshot['claims'] ?? [], 'claim')]),
            'sql'=>$sql,
            'manualSql'=>$manualSql !== [] && in_array('sqli_suspected', $components, true),
        ];
    }

    /**
     * Whether a stored stage basis still describes this case. A later manual confirmation of the same,
     * already eligible case only records the human decision (workflow status/assessment and decision
     * counters); PoC, evidence, claims, components and the contact scope stay the same, so it does not
     * invalidate research, contact choice or budget of a running stage.
     */
    public function basisCurrent(Finding $finding, ?array $basis, ?string $stored): bool
    {
        if (!$basis || $stored === null) return false;
        if (hash_equals($basis['hash'], $stored)) return true;
        if (!$basis['human']) return false;
        $fingerprints = ContactDiscoveryService::bindingsBeforeConfirmation($this->db, $finding);
        $current = $this->db->fetchOne('SELECT snapshot_json FROM finding_report_revision WHERE finding_id=? AND snapshot_sha256=?
            ORDER BY revision DESC LIMIT 1', [$finding->getId(), $basis['snapshot']]);
        if (!$fingerprints || !is_string($current)) return false;
        $fingerprints[] = $basis['fingerprint'];
        $sql = ($basis['sql'] ?? null) === null ? '' : ReportRoundCatalog::json($basis['sql']);
        $revisions = $this->db->fetchAllAssociative("SELECT snapshot_sha256,snapshot_json FROM finding_report_revision
            WHERE finding_id=? AND gate='eligible' ORDER BY revision DESC", [$finding->getId()]);
        foreach ($revisions as $revision) {
            if (!hash_equals($revision['snapshot_sha256'], hash('sha256', $revision['snapshot_json']))) continue;
            foreach ($fingerprints as $fingerprint) {
                if (hash_equals($stored, hash('sha256', $revision['snapshot_sha256'].$fingerprint.$sql))) {
                    return self::sameUntilConfirmation($revision['snapshot_json'], $current);
                }
            }
        }
        return false;
    }

    private function stepBasisCurrent(Finding $finding, array $basis, string $stored, array $errorLeadObservations): bool
    {
        if ($this->basisCurrent($finding, $basis, $stored)) return true;
        if (!$errorLeadObservations) return false;

        // Only take the new report selection when the case binding still matches the frozen basis.
        $suffix = $basis['fingerprint'].($basis['sql'] === null ? '' : ReportRoundCatalog::json($basis['sql']));
        foreach (DisclosureClaimChanges::beforeAcceptedErrorLead($this->db, $finding->getId(), $basis['snapshot'], $errorLeadObservations) as $snapshot) {
            if (hash_equals($stored, hash('sha256', $snapshot.$suffix))) return true;
        }
        return false;
    }

    private static function sameUntilConfirmation(string $before, string $after): bool
    {
        $old = json_decode($before, true, flags: JSON_THROW_ON_ERROR);
        $new = json_decode($after, true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($old['workflow'] ?? null) || !is_array($new['workflow'] ?? null)) return false;
        $status = $new['workflow']['status'] ?? null;
        $manual = $new['workflow']['manualAssessment'] ?? null;
        if (!in_array($old['workflow']['status'] ?? null, $status === 'verified' ? ['new', 'verified'] : [$status], true)
            || !in_array($old['workflow']['manualAssessment'] ?? null, $manual === 'confirmed' ? [null, 'confirmed'] : [$manual], true)) {
            return false;
        }
        foreach ([&$old, &$new] as &$snapshot) {
            unset($snapshot['basisRevision'], $snapshot['decisionRevision'], $snapshot['decidedAt'],
                $snapshot['workflow']['status'], $snapshot['workflow']['manualAssessment']);
        }
        unset($snapshot);
        return $old === $new;
    }

    /** Adopt an equivalent current basis so later steps compare against it directly. */
    private function rebase(array $run, array $changes, array $details): array
    {
        $this->db->update('disclosure_stage_run', $changes + ['details'=>ReportRoundCatalog::json($details)], ['id'=>$run['id']]);
        return array_merge($run, $changes, ['details'=>$details]);
    }

    public function enqueue(Finding $finding, int $target, ?array $rule = null, ?string $budget = null, ?string $pilotGroup = null): array
    {
        if (!$this->available()) throw new \DomainException('unavailable');
        if ($target < 1 || $target > 5) throw new \DomainException('target_invalid');
        return $this->write(function () use ($finding, $target, $rule, $budget, $pilotGroup): array {
            $machineSql = $pilotGroup !== null && !empty($rule['pilot_sql']);
            $basis = $this->basis($finding, $machineSql);
            if (!$basis) throw new \DomainException('case_ineligible');
            $id = $finding->getId();
            $current = $this->current($id);
            if ($current && self::replacing($current)) return $current;
            if ($current && $this->basisCurrent($finding, $basis, $current['details']['members'][$id] ?? $current['basis'])) {
                if (in_array($current['reason'], ['duplicate_finding','follow_up_contact'], true)) return $current;
                if ($target > $current['target']) {
                    $details = $current['details'];
                    if ($target === 5 && empty($details['manualBundleGmail'])) $details['gmail'] = $rule['gmail_mode'] ?? 'batch';
                    if (!isset($details['round']) && array_key_exists('cribrum_ai', $rule ?? [])) {
                        $details['cribrumAi'] = (bool)$rule['cribrum_ai'];
                    }
                    $this->update($current, ['target'=>$target] + ($current['state'] === 'done' ? [
                        'stage'=>self::stageAfterDone($current), 'state'=>'running', 'reason'=>null,
                    ] : []), $details);
                }
                return $this->current($id);
            }
            if (isset($current['details']['gmailDispatch'])
                || !ContactWorklist::openForFirstContact($this->db, $id, $current['details']['round'] ?? null)
                || !$this->worklist->add($id)) {
                throw new \DomainException('duplicate');
            }
            if ($current && $current['finding_id'] === $id && $current['state'] !== 'done') {
                $this->update($current, ['state'=>'blocked', 'reason'=>'stale']);
                $this->guard->release($current['id'], 'stale');
            }
            $followUp = null;
            $scope = $this->grouping->scope($basis['domain'], $id);
            $matching = [];
            foreach ($this->groupRuns($id, $scope['domain']) as $candidate) {
                if (!$this->matchesDomain($candidate, $scope)) continue;
                if ($this->grouping->sent($candidate)) {
                    $followUp = $candidate;
                    continue;
                }
                $matching[] = $candidate;
            }
            foreach ($followUp === null ? $matching : [] as $candidate) {
                if ($this->canGroup($candidate, $machineSql) && $candidate['reason'] !== 'claim_conflict'
                    && ($candidate['details']['platform'] ?? null) === $this->grouping->platform($basis['domain'])
                    && $this->attachCase($candidate, $finding, $basis, $target)) {
                    return $this->current($id);
                }
                if (isset($candidate['details']['gmailDispatch']) && $candidate['state'] === 'done'
                    && $this->canGroup($candidate, $machineSql, true)
                    && $this->runPlatformStatus($candidate, $candidate['hostname'])['hold'] === null
                    && ($duplicate = $this->duplicateMember($candidate, $finding, $basis)) !== null) {
                    if ($this->grouping->evidenceOrder($id) >= $this->grouping->evidenceOrder($duplicate)) {
                        $this->recordDuplicate($candidate, $id, $duplicate, $basis['hash']);
                        return $this->current($id);
                    }
                    $gmail = ($this->gmail)();
                    $attempt = $gmail->replacementSource($candidate['finding_id'], self::gmailAttemptId($candidate));
                    if ($attempt !== null && $this->groupLeadCurrent($candidate, $attempt['attempt_id'])) {
                        $group = $this->canonicalCases($candidate, ($candidate['details']['members'] ?? []) + [$id=>$basis['hash']]);
                        $details = $this->withCanonicalCases($candidate['details'], $group);
                        $this->inheritBundleContact($candidate, $finding, true);
                        $this->replaceBundleDraft($candidate, $details, $gmail, $attempt);
                        return $this->current($id);
                    }
                }
            }
            $policy = [
                'hunter'=>(int)($rule['hunter_credits'] ?? $this->limit('hunter_credits')),
                'web'=>(int)($rule['web_microusd'] ?? $this->limit('web_microusd')),
                'gmail'=>$rule['gmail_mode'] ?? 'batch', 'language'=>($rule['language'] ?? '') ?: (preg_match('/\.(de|at|ch)$/D', $basis['domain']) ? 'de' : 'en'),
                'profile'=>($rule['profile'] ?? '') ?: null, 'ruleCatalog'=>($rule['catalog'] ?? '') ?: null,
                'rule'=>$rule['id'] ?? null, 'ruleRevision'=>$rule['revision'] ?? null,
            ];
            if (!empty($rule['cribrum_ai'])) $policy['cribrumAi'] = true;
            if ($machineSql) $policy['pilotSql'] = true;
            if ($style = $this->writingStyles?->grantDefault()) {
                $policy['writingProfileRevision'] = ReportWritingStyle::revisionIdentity($style);
            }
            $policy['budgetId'] = $budget;
            if ($pilotGroup !== null) $policy['pilotGroup'] = $pilotGroup;
            $state = $followUp ? 'blocked' : ($pilotGroup === null ? 'running' : 'waiting');
            $reason = $followUp ? 'follow_up_contact' : ($pilotGroup === null ? null : 'pilot_ready');
            $identity = $this->guard->operator($basis['domain']);
            $operatorBasis = $identity['evidenceHash'] ?? null;
            $policyHash = hash('sha256', ReportRoundCatalog::json($policy));
            if ($followUp === null && $operatorBasis !== null && $this->grouping->platformDomain($basis['domain']) === null) {
                $candidate = $this->db->fetchAssociative("SELECT * FROM disclosure_stage_run WHERE stage=1 AND state=? AND reason IS ? AND target=?
                    AND json_extract(details,'$.operatorBasis') IS ? AND json_extract(details,'$.policyHash')=?
                    AND json_type(details,'$.research') IS NULL ORDER BY rowid LIMIT 1", [$state,$reason,$target,$operatorBasis,$policyHash]);
                if ($candidate) {
                    $group = self::decode($candidate);
                    if ($this->canGroup($group, $machineSql) && $this->attachCase($group, $finding, $basis, $target)) {
                        return $this->current($id);
                    }
                }
            }
            $policy['budgetId'] ??= $this->budgets?->create();
            $run = [
                'id'=>(string)Uuid::v7(), 'finding_id'=>$id, 'basis'=>$basis['hash'], 'stage'=>1, 'target'=>$target,
                'state'=>$state, 'reason'=>$reason, 'details'=>ReportRoundCatalog::json($policy + [
                    'coverage'=>'unchecked','operatorBasis'=>$operatorBasis,'policyHash'=>$policyHash,'snapshot'=>$basis['snapshot'],
                    'reviews'=>0,'revisions'=>0,
                ] + ($this->grouping->platform($basis['domain']) ? ['platform'=>$this->grouping->platform($basis['domain'])] : []) + ($followUp ? ['followUpOf'=>$followUp['id']] : [])),
                'history'=>ReportRoundCatalog::json([['stage'=>1,'state'=>$state,'target'=>$target,'reason'=>$reason,'at'=>time()]]),
                'updated_at'=>time(),
            ];
            $this->db->insert('disclosure_stage_run', $run);
            return self::decode($run);
        });
    }

    private function groupRuns(string $except = '', ?string $domain = null, ?array $ids = null): array
    {
        $range = $domain === null ? '' : " AND (lower(rtrim(d.hostname,'.'))=:domain OR lower(rtrim(d.hostname,'.')) LIKE :suffix
            OR EXISTS (SELECT 1 FROM json_each(r.details,'$.members') j JOIN finding mf ON mf.id=j.key JOIN domain md ON md.id=mf.domain_id
                WHERE lower(rtrim(md.hostname,'.'))=:domain OR lower(rtrim(md.hostname,'.')) LIKE :suffix))";
        $params = ['except'=>$except] + ($domain === null ? [] : ['domain'=>$domain,'suffix'=>'%.'.$domain]);
        if ($ids === []) return [];
        $types = [];
        if ($ids !== null) {
            $range .= ' AND r.id IN (:ids)';
            $params['ids'] = $ids;
            $types['ids'] = ArrayParameterType::STRING;
        }
        $rows = $this->db->fetchAllAssociative("SELECT r.*,lower(rtrim(d.hostname,'.')) AS hostname FROM disclosure_stage_run r
            JOIN finding f ON f.id=r.finding_id JOIN domain d ON d.id=f.domain_id
            WHERE r.finding_id<>:except AND COALESCE(r.reason,'') NOT IN ('merged_into','duplicate_finding')
            AND r.rowid=(SELECT MAX(newer.rowid) FROM disclosure_stage_run newer WHERE newer.finding_id=r.finding_id)"
            .$range.' ORDER BY r.rowid', $params, $types);
        return array_map(self::decode(...), $rows);
    }

    private function matchesDomain(array $run, array $scope): bool
    {
        $incoming = DisclosureGrouping::platformStatus($this->db, [$scope['host']]);
        $existing = $this->runPlatformStatus($run, $run['hostname']);
        if ($incoming['hold'] !== null || $existing['hold'] !== null || $incoming['platform'] !== $existing['platform']) return false;
        if ($incoming['platform'] !== null) return true;
        $mailbox = isset($scope['finding']) ? $this->grouping->mailbox($scope['finding']) : null;
        $selected = $run['mailbox'] ?? $this->grouping->mailbox($run['finding_id']);
        if ($mailbox !== null && $selected !== null && $mailbox !== $selected
            && !DisclosureGrouping::sameOperator($scope, $this->grouping->scope($run['hostname'], $run['finding_id']))) return false;
        return self::matchesDomainScope($run['scopes'] ?? $this->runScopes($run), $scope);
    }

    private static function matchesDomainScope(array $scopes, array $scope): bool
    {
        $matches = false;
        foreach ($scopes as $candidate) {
            if ($scope['domain'] === $candidate['domain'] && DisclosureGrouping::differentOperators($scope, $candidate)) return false;
            $matches = $matches || DisclosureGrouping::sameDomain($scope, $candidate);
        }
        return $matches;
    }

    private function runScopes(array $run, ?array &$cache = null): array
    {
        $scopes = [$run['scope'] ?? $this->grouping->scope($run['hostname'], $run['finding_id'])];
        foreach ($this->memberHosts($run) as $finding => $host) {
            $scopes[] = $cache === null ? $this->grouping->scope($host, $finding) : ($cache[$finding] ??= $this->grouping->scope($host, $finding));
        }
        return $scopes;
    }

    private function memberHosts(array $run): array
    {
        $members = array_keys($run['details']['members'] ?? []);
        return $members ? $this->db->fetchAllKeyValue('SELECT f.id,d.hostname FROM finding f JOIN domain d ON d.id=f.domain_id WHERE f.id IN (?)',
            [$members], [ArrayParameterType::STRING]) : [];
    }

    private function runPlatformStatus(array $run, string $host): array
    {
        return DisclosureGrouping::boundPlatformStatus($this->db, [$host, ...array_values($this->memberHosts($run))], $run['details']);
    }

    private static function platformTenants(string $platform, array $hosts): array
    {
        $tenants = [];
        foreach ($hosts as $host) {
            $host = strtolower(rtrim($host, '.'));
            if (!str_ends_with($host, '.'.$platform)) continue;
            $prefix = substr($host, 0, -strlen($platform) - 1);
            $tenants[substr(strrchr('.'.$prefix, '.'), 1)] = true;
        }
        return $tenants;
    }

    private function fitsPlatformBundle(array $lead, array $source, string $platform, array $extra = []): bool
    {
        $hosts = static fn (array $run): ?array => isset($run['scopes']) ? array_column($run['scopes'], 'host') : null;
        $leadHosts = $hosts($lead) ?? [$lead['hostname'], ...array_values($this->memberHosts($lead))];
        $sourceHosts = $hosts($source) ?? [$source['hostname'], ...array_values($this->memberHosts($source))];
        $before = self::platformTenants($platform, $leadHosts);
        $added = self::platformTenants($platform, [...$sourceHosts, ...($extra ? DisclosureGrouping::caseHosts($this->db, $extra) : [])]);
        return count($before + $added) <= max(count($before), $this->settings->platformBundleTenants());
    }

    private function holdForPlatform(array $run, string $reason): array
    {
        if ($run['state'] === 'waiting' && $run['reason'] === $reason) return ['job'=>$run['id'], 'state'=>$run['state']];
        $details = $run['details'];
        unset($details['gmailApproved']);
        return $this->update($run, ['state'=>'waiting','reason'=>$reason], $details);
    }

    private function canGroup(array $run, bool $machineSql, bool $allowDraft = false): bool
    {
        return (bool)($run['details']['pilotSql'] ?? false) === $machineSql
            && !isset($run['details']['manualBundle'])
            && !in_array($run['reason'], ['legacy_protected','case_ineligible','form_only','follow_up_contact','gmail_changed_by_user','merged_into'], true)
            && !($run['state'] === 'blocked' && in_array($run['reason'], DisclosureStageGuard::CLOSED_REASONS, true))
            && ($allowDraft || (!isset($run['details']['gmailDispatch']) && !self::replacing($run)))
            && !isset($run['details']['replaceRequest']) && !isset($run['details']['deleteRequest'])
            && !isset($run['details']['platformDispatch']) && !isset($run['details']['contactDispatch']) && !isset($run['details']['cribrumDispatch'])
            && ($run['details']['output'] ?? null) !== 'form_text'
            && !GmailDraftTracking::unsettled($this->db, $run['finding_id']);
    }

    private static function groupReference(array $run, ?string $finding = null): array
    {
        return ['runId'=>$run['id'], 'findingId'=>$finding ?? $run['finding_id']];
    }

    public function canJoinRunningDomain(Finding $finding, array $basis, bool $machineSql): bool
    {
        $id = $finding->getId();
        $scope = $this->grouping->scope($basis['domain'], $id);
        $holders = $this->guard->holders(['id'=>'', 'finding_id'=>$id,'details'=>[]], $basis['domain']);
        if (count($holders) !== 1) return false;
        foreach ($this->groupRuns($id, $scope['domain']) as $run) {
            if ($run['id'] !== $holders[0] || !$this->canGroup($run, $machineSql)) continue;
            if ($this->matchesDomain($run, $scope)
                && !$this->grouping->sent($run)
                && (count($run['details']['members'] ?? []) < ContactBoardBatch::LIMIT - 1 || $this->duplicateMember($run, $finding, $basis) !== null)) return true;
        }
        return false;
    }

    private function duplicateMember(array $lead, Finding $finding, array $basis): ?string
    {
        $signature = $this->grouping->signature($finding, $basis['components']);
        if ($signature === null) return null;
        $cases = [$lead['details']['evidenceLead'] ?? $lead['finding_id'], $lead['finding_id'], ...array_keys($lead['details']['members'] ?? [])];
        foreach (array_unique($cases) as $id) {
            $member = $this->findings->find($id);
            if (!$member instanceof Finding) continue;
            if ($id === $finding->getId()) return $id;
            if (strcasecmp($member->getDomain()->getHostname(), $basis['domain']) !== 0) continue;
            $existing = $this->basis($member, !empty($lead['details']['pilotSql']));
            if ($existing && $signature === $this->grouping->signature($member, $existing['components'])) return $id;
        }
        return null;
    }

    private function attachCase(array $lead, Finding $finding, array $basis, int $target): bool
    {
        if (self::awaitsRestoredContact($lead) || !$this->groupLeadCurrent($lead)) return false;
        $leadHost = $lead['hostname'] ?? $this->findings->find($lead['finding_id'])->getDomain()->getHostname();
        $status = DisclosureGrouping::platformStatus($this->db,
            [$leadHost, $basis['domain'], ...array_values($this->memberHosts($lead))]);
        if ($status['hold'] !== null || $status['platform'] !== ($lead['details']['platform'] ?? null)) return false;
        if ($status['platform'] !== null && !$this->fitsPlatformBundle($lead + ['hostname'=>$leadHost],
            ['scopes'=>[['host'=>$basis['domain']]]], $status['platform'])) return false;
        if (!$this->automaticOperatorMergeAllowed($lead + ['hostname'=>$leadHost],
            ['hostname'=>$basis['domain'], 'details'=>[], 'stage'=>1, 'state'=>'running', 'reason'=>null, 'finding_id'=>$finding->getId()],
            $status['platform'])) return false;
        $details = $lead['details'];
        $id = $finding->getId();
        if (!isset($details['platform']) && !isset($details['members'][$id]) && $this->duplicateMember($lead, $finding, $basis) === null
            && count($details['members'] ?? []) >= ContactBoardBatch::LIMIT - 1) return false;
        $group = $this->canonicalCases($lead, ($details['members'] ?? []) + [$id=>$basis['hash']]);
        if (array_intersect_key($details['members'] ?? [], $group['duplicates'])) {
            $this->guard->releaseRemovedMembers($lead, ['members'=>$group['members']] + $details, $leadHost);
        }
        $details = $this->withCanonicalCases($details, $group);
        if (isset($group['duplicates'][$id]) || $id === $lead['finding_id']) {
            $this->update($lead, [], $details);
            return true;
        }
        $details['sharedContact'][$id] = true;
        if ($this->grouping->mailbox($lead['finding_id']) === null && $this->grouping->mailbox($id) === null) {
            $details['preChoiceMembers'][$id] = true;
        }
        if ($lead['stage'] >= 3) {
            $this->inheritBundleContact($lead, $finding, true);
            $this->redraftBundle($lead, $details, max($lead['target'], $target));
        } else {
            $target = max($lead['target'], $target);
            $changes = ['target'=>$target];
            if ($lead['state'] === 'done' && $target > $lead['stage']) {
                $changes += ['stage'=>self::stageAfterDone($lead),'state'=>'running','reason'=>null];
            }
            $this->update($lead, $changes, $details);
        }
        return true;
    }

    private function groupLeadCurrent(array $lead, ?string $draftAttempt = null, bool $checkOwnership = true, ?array &$cache = null): bool
    {
        $id = $lead['finding_id'];
        $case = $this->findings->find($id);
        return $case instanceof Finding && (!$checkOwnership || ($this->current($id)['id'] ?? null) === $lead['id'])
            && $this->basisCurrent($case, $this->groupingBasis($case, !empty($lead['details']['pilotSql']), $cache), $lead['basis'])
            && $this->worklist->contains($id)
            && ContactWorklist::openForFirstContact($this->db, $id, $lead['details']['round'] ?? null, $draftAttempt);
    }

    private function recordDuplicate(array $lead, string $id, string $duplicate, string $basis): void
    {
        $details = $lead['details'];
        $details['duplicates'][$id] = self::groupReference($lead, $duplicate) + ['basis'=>$basis];
        $this->update($lead, [], $details);
    }

    private function inheritBundleContact(array $lead, Finding $member, bool $late = false): void
    {
        $finding = $this->findings->find($lead['finding_id']);
        if (!$finding instanceof Finding || $this->grouping->platform($finding->getDomain()->getHostname()) !== null
            || $this->contacts->state($member)['selected']) return;
        $contact = $this->contacts->state($finding)['selected'];
        if (($contact['channel'] ?? null) !== 'email') return;
        $a = $this->grouping->scope($finding->getDomain()->getHostname(), $finding->getId());
        $b = $this->grouping->scope($member->getDomain()->getHostname(), $member->getId());
        if (!DisclosureGrouping::sameDomain($a, $b) && !DisclosureGrouping::sameOperator($a, $b)) {
            foreach (array_keys($lead['details']['members'] ?? []) as $id) {
                $donor = $this->findings->find($id);
                if (!$donor instanceof Finding || $this->grouping->mailbox($id) !== strtolower($contact['destination'])) continue;
                $a = $this->grouping->scope($donor->getDomain()->getHostname(), $id);
                if (!DisclosureGrouping::sameDomain($a, $b) && !DisclosureGrouping::sameOperator($a, $b)) continue;
                $finding = $donor;
                $contact = $this->contacts->state($donor)['selected'];
                break;
            }
            if (!DisclosureGrouping::sameDomain($a, $b) && !DisclosureGrouping::sameOperator($a, $b)) return;
        }
        if ($late || $a['host'] === $b['host'] || ($contact['provenance']['origin'] ?? null) === 'suggestion') {
            $this->contacts->inheritBundleContact($finding, $member, $contact);
        }
    }

    private function redraftBundle(array $lead, array $details, int $target, int $stage = 3, ?string $reason = null, array $audit = []): array
    {
        $details = $this->discardBundleText($lead, $details);
        unset($details['deferred'], $details['deferredFor']);
        return $this->update($lead, ['stage'=>$stage,'target'=>$target,'state'=>'running','reason'=>$reason], $details, audit: $audit);
    }

    public function discardBundleText(array $lead, array $details, bool $contactChanged = false): array
    {
        $case = $this->findings->find($lead['finding_id']);
        if (isset($details['round']) && $case instanceof Finding) {
            if ($contactChanged) $this->rounds->invalidateContact($case, $details['round']);
            else $this->rounds->supersede($case, $details['round']);
        }
        if (isset($details['writer'])) $details['redraftOf'] = $details['writer'];
        unset($details['round'], $details['writer'], $details['review'], $details['reviewHash'], $details['reviewRetry'],
            $details['style'], $details['gmailApproved'], $details['autoRevision'], $details['autoRevisions'],
            $details['secondReview'], $details['emailLint'], $details['writerRouteOverride']);
        $details['bundleRevision'] = (string)Uuid::v7();
        return $details;
    }

    private function groupMatch(array $a, array $b, bool $followUp = false): bool
    {
        $aScope = $a['scope'] ?? $this->grouping->scope($a['hostname'], $a['finding_id']);
        $bScope = $b['scope'] ?? $this->grouping->scope($b['hostname'], $b['finding_id']);
        $platformA = $a['platformStatus'] ?? $this->runPlatformStatus($a, $aScope['host']);
        $platformB = $b['platformStatus'] ?? $this->runPlatformStatus($b, $bScope['host']);
        if ($platformA['hold'] !== null || $platformB['hold'] !== null || $platformA['platform'] !== $platformB['platform']) return false;
        if (!$followUp && !$this->automaticOperatorMergeAllowed($a, $b, $platformA['platform'])) return false;
        if ($platformA['platform'] !== null) return true;
        if (DisclosureGrouping::sameOperator($aScope, $bScope)) return true;
        $a['mailbox'] = $mailbox = $a['mailbox'] ?? $this->grouping->mailbox($a['finding_id']);
        $b['mailbox'] = $other = $b['mailbox'] ?? $this->grouping->mailbox($b['finding_id']);
        if ($mailbox !== null && $other !== null) return $mailbox === $other;
        $a['scopes'] ??= $this->runScopes($a + ['scope'=>$aScope]);
        $b['scopes'] ??= $this->runScopes($b + ['scope'=>$bScope]);
        foreach ($a['scopes'] as $scope) {
            if (!self::matchesDomainScope($b['scopes'], $scope)) continue;
            foreach ($b['scopes'] as $other) {
                if (DisclosureGrouping::sameDomain($scope, $other) && self::matchesDomainScope($a['scopes'], $other)) return true;
            }
        }
        return false;
    }

    private function automaticOperatorMergeAllowed(array $a, array $b, ?string $platform, bool $explicit = false): bool
    {
        $left = [$a['hostname'], ...array_values($this->memberHosts($a))];
        $right = [$b['hostname'], ...array_values($this->memberHosts($b))];
        if ($this->bundleCandidates?->separated($left, $right)) return false;
        if ($explicit) return true;
        if ($this->bundleCandidates?->hasHold([...$left, ...$right])) return false;
        if ($this->bundleCandidates?->available()
            && ($platform !== null || (!BundleCandidateFinder::beforeWriter($a) && !BundleCandidateFinder::beforeWriter($b)))) return true;
        foreach ($left as $host) {
            foreach ($right as $other) {
                if (BundleCandidateFinder::crossTld($host, $other)) return false;
            }
        }
        return true;
    }

    private function mergePlan(array $lead, array $source, bool $allowDraft = false, array $drafts = [], ?array &$cache = null,
        bool $explicit = false): ?array
    {
        $machine = !empty($source['details']['pilotSql']);
        if (self::awaitsRestoredContact($lead) || self::awaitsRestoredContact($source)
            || !$this->canGroup($lead, $machine, $allowDraft) || !$this->canGroup($source, $machine, $allowDraft)
            || $this->grouping->sent($lead) || $this->grouping->sent($source)
            || !isset($drafts[$lead['id']]) && (isset($lead['details']['gmailDispatch']) || self::replacing($lead))
            || !isset($drafts[$source['id']]) && (isset($source['details']['gmailDispatch']) || self::replacing($source))) return null;
        $members = $lead['details']['members'] ?? [];
        $leadPlatform = $lead['platformStatus'] ?? $this->runPlatformStatus($lead, $lead['hostname']);
        $sourcePlatform = $source['platformStatus'] ?? $this->runPlatformStatus($source, $source['hostname']);
        $platform = $leadPlatform['platform'];
        if ($leadPlatform['hold'] !== null || $sourcePlatform['hold'] !== null || $sourcePlatform['platform'] !== $platform) return null;
        if (!$this->automaticOperatorMergeAllowed($lead, $source, $platform, $explicit)) return null;
        if ($platform !== null && !$this->fitsPlatformBundle($lead, $source, $platform)) return null;
        if (!$this->groupLeadCurrent($lead, $drafts[$lead['id']]['attemptId'] ?? null, checkOwnership: false, cache: $cache)) return null;
        $leadMailbox = $platform === null ? ($lead['mailbox'] ?? $this->grouping->mailbox($lead['finding_id'])) : null;
        foreach ([$source['finding_id'], ...array_keys($source['details']['members'] ?? [])] as $id) {
            if (isset($members[$id]) || $lead['finding_id'] === $id) continue;
            $case = $this->findings->find($id);
            $basis = $case instanceof Finding ? $this->groupingBasis($case, $machine, $cache) : null;
            if (!$basis || !$this->worklist->contains($id)
                || !ContactWorklist::openForFirstContact($this->db, $id,
                    $id === $source['finding_id'] ? ($source['details']['round'] ?? null) : null,
                    $id === $source['finding_id'] ? ($drafts[$source['id']]['attemptId'] ?? null) : ($source['details']['supersededDrafts'][$id]['attemptId'] ?? null))) return null;
            if ($platform === null) {
                $contact = $this->contacts->state($case)['selected'];
                if ($contact && ($contact['channel'] !== 'email'
                    || ($leadMailbox !== null && strcasecmp($leadMailbox, $contact['destination']) !== 0
                        && !$this->authorizedBundleContact($lead, $case)))) return null;
            }
            $members[$id] = $basis['hash'];
        }
        [$eligible, $differentMailbox] = $allowDraft ? $this->mailboxDuplicateMembers($source, $lead, $cache) : [[], []];
        if ($platform !== null && $eligible && !$this->fitsPlatformBundle($lead, $source, $platform, array_keys($eligible))) return null;
        $members += $eligible;
        $canonical = $this->canonicalCases($lead, $members, $cache);
        if ($platform === null && count($canonical['members']) >= ContactBoardBatch::LIMIT) return null;
        $added = array_diff_key($canonical['members'], $lead['details']['members'] ?? []);
        $removed = array_intersect_key($canonical['duplicates'], $lead['details']['members'] ?? []);
        return ['members'=>$added, 'removed'=>$removed, 'duplicates'=>$canonical['duplicates'], 'evidenceLead'=>$canonical['evidenceLead'],
            'differentMailbox'=>$differentMailbox,
            'action'=>$added || $removed ? ($lead['stage'] < 3 ? 'member' : 'redraft') : 'duplicate_finding'];
    }

    private function mailboxDuplicateMembers(array $run, array $lead, ?array &$cache): array
    {
        $eligible = $differentMailbox = [];
        $platform = ($lead['platformStatus'] ?? $this->runPlatformStatus($lead, $lead['hostname']))['platform'];
        $mailbox = $platform === null ? $this->grouping->mailbox($lead['finding_id']) : null;
        foreach ($run['restorableDuplicates'] as $id) {
            $finding = $this->findings->find($id);
            $machine = !empty($run['details']['pilotSql']);
            $basis = $finding instanceof Finding ? $this->groupingBasis($finding, $machine, $cache) : null;
            if (!$basis || !$this->worklist->contains($id) || !ContactWorklist::openForFirstContact($this->db, $id, null,
                $run['details']['supersededDrafts'][$id]['attemptId'] ?? null)) continue;
            if ($platform !== null) {
                if (isset($lead['manualPlatform']) ? $basis['domain'] !== $run['hostname']
                    : $this->grouping->platform($basis['domain']) !== $platform) continue;
            } else {
                $contact = $this->contacts->state($finding)['selected'];
                if ($contact && $contact['channel'] !== 'email') continue;
                if ($contact && $mailbox !== null && strcasecmp($mailbox, $contact['destination']) !== 0
                    && !$this->authorizedBundleContact($lead, $finding)) {
                    $differentMailbox[$id] = ['basis'=>$basis['hash'], 'snapshot'=>$basis['snapshot'], 'host'=>$basis['domain'],
                        'source'=>$run['id'], 'signature'=>$this->groupingSignature($finding, $basis, $machine, $cache),
                        'components'=>$basis['components'], 'order'=>$this->grouping->evidenceOrder($id)];
                    continue;
                }
            }
            $eligible[$id] = $basis['hash'];
        }
        return [$eligible, $differentMailbox];
    }

    private function standaloneRestorations(array $run, array $differentMailbox, array &$cache): array
    {
        if (!$differentMailbox) return [];
        uasort($differentMailbox, static fn (array $a, array $b): int => $a['order'] <=> $b['order']);
        $group = array_unique([$run['finding_id'], $run['details']['evidenceLead'] ?? $run['finding_id'], ...array_keys($run['details']['members'])]);
        $signatures = [];
        $machine = !empty($run['details']['pilotSql']);
        foreach ($group as $id) {
            $finding = $this->findings->find($id);
            $basis = $finding instanceof Finding ? $this->groupingBasis($finding, $machine, $cache) : null;
            $signature = $basis ? $this->groupingSignature($finding, $basis, $machine, $cache) : null;
            if ($signature !== null) $signatures[$signature] = true;
        }
        $winners = $restored = [];
        foreach ($differentMailbox as $id => $case) {
            $signature = $case['signature'];
            if ($signature !== null && (isset($signatures[$signature]) || in_array($id, $group, true))) continue;
            if ($signature !== null && isset($winners[$signature])) {
                $restored[$winners[$signature]]['duplicates'][$id] = $case['basis'];
                continue;
            }
            if ($signature !== null) $winners[$signature] = $id;
            $restored[$id] = array_diff_key($case, ['signature'=>true, 'components'=>true, 'order'=>true]) + ['duplicates'=>[]];
        }
        return $restored;
    }

    private static function awaitsRestoredContact(array $run): bool
    {
        return isset($run['details']['restoredFrom']) && ($run['reason'] === 'contact_decision'
            || ($run['reason'] === 'deferred' && ($run['details']['deferred']['reason'] ?? null) === 'contact_decision'));
    }

    private function groupingBasis(Finding $finding, bool $machine, ?array &$cache): ?array
    {
        if ($cache === null) return $this->basis($finding, $machine);
        $key = (int)$machine.':'.$finding->getId();
        if (!array_key_exists($key, $cache['basis'])) $cache['basis'][$key] = $this->basis($finding, $machine);
        return $cache['basis'][$key];
    }

    private function groupingSignature(Finding $finding, array $basis, bool $machine, ?array &$cache): ?string
    {
        if ($cache === null) return $this->grouping->signature($finding, $basis['components']);
        $key = (int)$machine.':'.$finding->getId();
        if (!array_key_exists($key, $cache['signatures'])) $cache['signatures'][$key] = $this->grouping->signature($finding, $basis['components']);
        return $cache['signatures'][$key];
    }

    private function canonicalCases(array $run, array $members, ?array &$cache = null): array
    {
        $signatures = [];
        $machine = !empty($run['details']['pilotSql']);
        foreach ([$run['finding_id']=>$run['basis']] + $members as $id => $hash) {
            $case = $this->findings->find($id);
            $basis = $case instanceof Finding ? $this->groupingBasis($case, $machine, $cache) : null;
            $signature = $basis ? $this->groupingSignature($case, $basis, $machine, $cache) : null;
            if ($signature !== null) $signatures[$signature][$id] = $hash;
        }
        $duplicates = [];
        $evidenceLead = null;
        foreach ($signatures as $cases) {
            if (count($cases) < 2) continue;
            $order = array_map(function (string $id) use (&$cache): array {
                return $cache === null ? $this->grouping->evidenceOrder($id) : ($cache['order'][$id] ??= $this->grouping->evidenceOrder($id));
            }, array_keys($cases));
            sort($order);
            $winner = $order[0][3];
            foreach (array_diff_key($cases, [$winner=>true]) as $id => $hash) {
                if ($id === $run['finding_id']) {
                    $evidenceLead = $winner;
                } else {
                    $duplicates[$id] = self::groupReference($run, $winner) + ['basis'=>$hash];
                    unset($members[$id]);
                }
            }
        }
        return compact('members', 'duplicates', 'evidenceLead');
    }

    private function withCanonicalCases(array $details, array $group): array
    {
        $details['members'] = $group['members'];
        $details['duplicates'] = array_diff_key($group['duplicates'] + ($details['duplicates'] ?? []), $group['members']);
        foreach ($details['duplicates'] as &$duplicate) {
            $duplicate['findingId'] = $group['duplicates'][$duplicate['findingId']]['findingId'] ?? $duplicate['findingId'];
        }
        unset($duplicate);
        $details['sharedContact'] = array_intersect_key($details['sharedContact'] ?? [], $group['members']);
        if (isset($details['preChoiceMembers'])) $details['preChoiceMembers'] = array_intersect_key($details['preChoiceMembers'], $group['members']);
        if ($group['evidenceLead'] === null) unset($details['evidenceLead']);
        else $details['evidenceLead'] = $group['evidenceLead'];
        return $details;
    }

    private function applyMerge(array $lead, array $source, array $plan, array $drafts = [], ?array $leadDetails = null): array
    {
        $details = $leadDetails ?? $lead['details'];
        $sourceDetails = $source['details'];
        $details = $this->mergeMembership($lead, $source, $plan, $details);
        $details = self::inheritExternalRejections($details, $source);
        $details = $this->inheritMemberRejections($details, array_diff_key($plan['members'], [$source['finding_id']=>true]));
        $details = $this->shareBundleContact($lead, $details, array_keys($plan['members']));
        $details['supersededDrafts'] = ($details['supersededDrafts'] ?? []) + ($sourceDetails['supersededDrafts'] ?? []);
        if (!empty($sourceDetails['manualBundleGmail'])) {
            $details['manualBundleGmail'] = true;
            $details['gmail'] = 'batch';
            unset($details['gmailApproved']);
        }
        if (isset($drafts[$source['id']])) {
            $details['supersededDrafts'][$source['finding_id']] = $sourceDetails['supersededDraft'] = $drafts[$source['id']];
        }
        $case = $this->findings->find($source['finding_id']);
        if (isset($sourceDetails['round']) && $case instanceof Finding) $this->rounds->supersede($case, $sourceDetails['round']);
        $reason = $plan['action'] === 'duplicate_finding' ? 'duplicate_finding' : 'merged_into';
        if ($reason === 'duplicate_finding') {
            $sourceDetails['duplicateOf'] = array_diff_key($plan['duplicates'][$source['finding_id']] ?? self::groupReference($lead), ['basis'=>true]);
        } else {
            $sourceDetails['mergedInto'] = self::groupReference($lead);
        }
        $this->update($source, ['state'=>'blocked','reason'=>$reason], $sourceDetails);
        $this->guard->release($source['id'], $reason);
        if ($plan['removed']) $this->guard->releaseRemovedMembers($lead, $details, $lead['hostname']);
        return $details;
    }

    private function mergeMembership(array $lead, array $source, array $plan, array $details): array
    {
        $details = self::withSourceDuplicates($details, $source['details'], $lead['id']);
        return $this->withCanonicalCases($details, [
            'members'=>array_diff_key(($details['members'] ?? []) + $plan['members'], $plan['removed']),
            'duplicates'=>$plan['duplicates'], 'evidenceLead'=>$plan['evidenceLead'],
        ]);
    }

    private static function withSourceDuplicates(array $details, array $sourceDetails, string $leadId): array
    {
        $details['duplicates'] = ($details['duplicates'] ?? []) + array_map(
            static fn (array $duplicate): array => ['runId'=>$leadId] + $duplicate, $sourceDetails['duplicates'] ?? []);
        return $details;
    }

    private function shareBundleContact(array $lead, array $details, array $members): array
    {
        $platform = $details['platform'] ?? ($members ? $this->grouping->platform($lead['hostname']) : null);
        foreach ($members as $id) {
            $details['sharedContact'][$id] = true;
            if ($platform !== null) continue;
            $member = $this->findings->find($id);
            if (!$member instanceof Finding) continue;
            if (!$this->contacts->state($member)['selected']) $details['preChoiceMembers'][$id] = true;
            $this->inheritBundleContact(array_replace($lead, ['details'=>$details]), $member, $lead['stage'] >= 2);
        }
        return $details;
    }

    private function claimSnapshot(array $run, bool $retry = false): array
    {
        $reservation = $this->guard->reservationCandidates($run, $run['hostname']);
        $holders = array_diff($reservation['active'], [$run['id']]);
        $owners = [];
        if ($holders || $retry) {
            $leads = array_column($this->runVersions([$run['id'], ...$holders]), 'finding_id', 'id');
            $current = $this->caseRunOwners(array_keys($leads), array_values($leads));
            foreach ([$run['id'], ...$holders] as $id) {
                $owners[$id] = ($current[$leads[$id] ?? ''] ?? null) === $id;
            }
        }
        return compact('reservation', 'owners');
    }

    private function transitionVersions(array $run, array $claims, array $contacts = []): array
    {
        $reservation = $claims['reservation'] ?? [];
        $runs = $this->runVersions(array_unique([$run['id'], ...($reservation['active'] ?? []),
            ...($reservation['inactive'] ?? []), ...array_keys($contacts['hints'] ?? [])]));
        $ids = [];
        foreach ($runs as $row) {
            $details = json_decode($row['details'], true, flags: JSON_THROW_ON_ERROR);
            $ids[$row['finding_id']] = true;
            $ids += $details['members'] ?? [];
            if ($contacts) $ids += $details['duplicates'] ?? [];
        }
        return ['runs'=>$runs, 'cases'=>$this->caseVersions(array_keys($ids)), 'latest'=>$this->latestRunRows(array_keys($ids)),
            'claims'=>$this->guard->claimVersionsForRuns(array_column($runs, 'id'))];
    }

    private function conflictPlan(array $run, array $snapshot, array $plannedLeads = [], bool $resume = false): array
    {
        $holders = $this->guard->holders($run, $run['hostname'], snapshot: $snapshot['reservation']);
        $current = $snapshot['owners'];
        foreach ($holders as $id) {
            $lead = $this->runById($id);
            if (!$lead) continue;
            $finding = $this->findings->find($lead['finding_id']);
            if (!$finding instanceof Finding) continue;
            $lead['hostname'] = $finding->getDomain()->getHostname();
            $sent = $this->grouping->sent($lead);
            $matches = $this->groupMatch($lead, $run, followUp: $sent);
            if ($sent && $matches) return ['action'=>'follow_up_contact','lead'=>$lead];
            if (empty($current[$id]) || empty($current[$run['id']])) continue;
            $plan = $this->mergePlan($plannedLeads[$id] ?? $lead, $run);
            if ($plan !== null && ($plan['action'] === 'duplicate_finding' || ($matches && count($holders) === 1))) {
                return $plan + ['lead'=>$lead];
            }
        }
        return ['action'=>$resume && !$holders && !empty($current[$run['id']]) && $this->groupLeadCurrent($run, checkOwnership: false)
            && $this->guard->canReserve($run, $run['hostname'], $snapshot['reservation']) ? 'resumed' : 'unchanged'];
    }

    private function applyConflict(array $run, array $plan): ?array
    {
        $action = $plan['action'];
        if ($action === 'unchanged') return null;
        $details = $run['details'];
        $this->reopenBoundObjection($run, $details);
        if ($action === 'resumed') return $this->update($run, ['state'=>'running','reason'=>null], $details);
        $lead = $plan['lead'];
        if ($action === 'follow_up_contact') {
            $this->guard->release($run['id'], $action);
            return $this->update($run, ['state'=>'blocked','reason'=>$action], ['followUpOf'=>$lead['id']] + $details);
        }
        $details = $this->applyMerge($lead, ['details'=>$details] + $run, $plan);
        $target = max($lead['target'], $run['target']);
        if ($action === 'redraft') {
            $this->redraftBundle($lead, $details, $target);
        } else {
            $changes = $action === 'member' ? ['target'=>$target] : [];
            if ($action === 'member' && $lead['state'] === 'done' && $target > $lead['stage']) {
                $changes += ['stage'=>self::stageAfterDone($lead),'state'=>'running','reason'=>null];
            }
            $this->update($lead, $changes, $details);
        }
        return ['job'=>$run['id'],'state'=>'blocked'];
    }

    private function conflictPreview(array $hosts): array
    {
        return SqliteConnection::readTransactional($this->db, function () use ($hosts): array {
            $preview = $plannedLeads = [];
            foreach ($this->select(['state'=>'blocked','reason'=>'claim_conflict','hosts'=>$hosts]) as $run) {
                $plan = $this->conflictPlan($run, $this->claimSnapshot($run, retry: true), $plannedLeads, resume: true);
                $preview[$run['id']] = [
                    'host'=>$run['hostname'], 'budget'=>$run['details']['budgetId'] ?? null, 'revision'=>self::revision($run),
                    'action'=>$plan['action'], 'lead'=>$plan['lead']['id'] ?? null, 'leadRevision'=>isset($plan['lead']) ? self::revision($plan['lead']) : null,
                    'members'=>$plan['members'] ?? [], 'duplicates'=>$plan['duplicates'] ?? [],
                ];
                if (!empty($plan['members'])) {
                    $leadId = $plan['lead']['id'];
                    $lead = $plannedLeads[$leadId] ?? $plan['lead'];
                    $lead['details'] = $this->withCanonicalCases($lead['details'], [
                        'members'=>array_diff_key(($lead['details']['members'] ?? []) + $plan['members'], $plan['removed']),
                        'duplicates'=>$plan['duplicates'], 'evidenceLead'=>$plan['evidenceLead'],
                    ]);
                    $plannedLeads[$leadId] = $lead;
                }
            }
            return $preview;
        });
    }

    private function retryConflicts(array $preview): int
    {
        $retried = 0;
        $leadRevisions = [];
        foreach ($preview as $id => $candidate) {
            $snapshot = SqliteConnection::readTransactional($this->db, function () use ($id, $candidate): ?array {
                $run = $this->runById($id);
                if (!$run || self::revision($run) !== $candidate['revision']) return null;
                $run['hostname'] = $candidate['host'];
                $claims = $this->claimSnapshot($run, retry: true);
                if (empty($claims['owners'][$id])) return null;
                $plan = $this->conflictPlan($run, $claims, resume: true);
                if ($plan['action'] === 'unchanged') return null;
                $versions = $this->conflictVersions($run, $claims, $plan);
                return compact('run', 'claims', 'plan', 'versions');
            });
            if ($snapshot === null) continue;
            ['run'=>$run, 'claims'=>$claims, 'plan'=>$plan, 'versions'=>$versions] = $snapshot;
            $retried += $this->write(function () use ($run, $claims, $plan, $versions, $candidate, &$leadRevisions): int {
                if ($this->conflictVersions($run, $claims, $plan) !== $versions || $this->claimSnapshot($run, retry: true) !== $claims) return 0;
                if ($plan['action'] !== $candidate['action'] || ($plan['lead']['id'] ?? null) !== $candidate['lead']
                    || ($plan['members'] ?? []) !== $candidate['members'] || ($plan['duplicates'] ?? []) !== $candidate['duplicates']) return 0;
                $lead = $plan['lead'] ?? null;
                if ($lead && self::revision($lead) !== ($leadRevisions[$lead['id']] ?? $candidate['leadRevision'])) return 0;
                $this->guard->holders($run, $run['hostname'], true, $claims['reservation']);
                if ($this->applyConflict($run, $plan) === null) return 0;
                if ($lead) $leadRevisions[$lead['id']] = self::revision($this->runById($lead['id']));
                return 1;
            });
        }
        return $retried;
    }

    private function conflictVersions(array $run, array $claims, array $plan): array
    {
        $versions = $this->transitionVersions($run, $claims);
        // Receipts, contact eligibility and operator evidence can change without a stage-run update.
        $participants = [$run];
        if (isset($plan['lead'])) $participants[] = $plan['lead'];
        foreach ($participants as $participant) {
            $id = $participant['id'];
            $details = $participant['details'];
            $scopes = $this->runScopes($participant);
            $platform = DisclosureGrouping::boundPlatformStatus($this->db, array_column($scopes, 'host'), $details);
            $versions['groups'][$id] = [$scopes, $platform, $this->grouping->sent($participant),
                GmailDraftTracking::unsettled($this->db, $participant['finding_id'])];
            if ($platform['platform'] !== null) $versions['tenantLimit'] = $this->settings->platformBundleTenants();
            foreach ([$participant['finding_id'], ...array_keys($details['members'] ?? [])] as $finding) {
                $versions['open'][$id][$finding] = ContactWorklist::openForFirstContact($this->db, $finding,
                    $finding === $participant['finding_id'] ? ($details['round'] ?? null) : null,
                    $details['supersededDrafts'][$finding]['attemptId'] ?? null);
            }
        }
        return $versions;
    }

    private function bundleDraft(array $run): ?array
    {
        if (!isset($run['details']['gmailDispatch']) && !self::replacing($run)) return null;
        $binding = $this->db->fetchAssociative("SELECT a.attempt_id,a.draft_id,a.message_id,a.content_sha256,a.receipt_revision
            FROM gmail_draft_attempt a LEFT JOIN gmail_draft_follow_up t ON t.attempt_id=a.attempt_id
            WHERE a.attempt_id=? AND a.finding_id=? AND a.state='verified' AND a.stale=0
            AND a.draft_id IS NOT NULL AND a.message_id IS NOT NULL
            AND COALESCE(t.status,'draft') IN ('draft','replacing','replaced_internal')", [self::gmailAttemptId($run), $run['finding_id']]);
        return $binding ? self::replacementBinding($binding) + ['receiptRevision'=>(int)$binding['receipt_revision']] : null;
    }

    public function bundleMailboxesPreview(array $hosts = [], ?array $manual = null, bool $hold = false, array $groups = []): array
    {
        if ($groups && (!$hold || $manual !== null)) throw new \InvalidArgumentException('bundle_group_invalid');
        if ($manual !== null) {
            return $this->prepareManualMailboxPreview($manual, $hold)[0];
        }
        if ($hold) {
            return SqliteConnection::readTransactional($this->db,
                fn (): array => $this->heldMailboxGroups($this->mailboxPreview($hosts)[0], $groups)[0]);
        }
        return $this->mailboxPreview($hosts)[0];
    }

    private function heldMailboxGroups(array $preview, array $selected = []): array
    {
        $groups = $preview['groups'];
        if ($selected) {
            if (array_diff($selected, array_keys($groups))) throw new \DomainException('bundle_group_missing');
            $groups = array_intersect_key($groups, array_fill_keys($selected, true));
        }
        $protected = $versions = [];
        foreach ($groups as $id => $group) {
            $version = $this->mailboxVersions($id, $group);
            $reason = $this->heldMailboxProtection($group, $version);
            if ($reason === null) {
                $versions[$id] = $version;
            } else {
                $protected[$id] = ['host'=>$group['host'], 'reason'=>$reason];
                unset($groups[$id]);
            }
        }
        return [[
            'groups'=>$groups, 'protected'=>$protected, 'version'=>hash('sha256', ReportRoundCatalog::json($versions)),
        ] + array_intersect_key($preview, ['manual'=>true, 'existingDrafts'=>true]), $versions];
    }

    private function heldMailboxProtection(array $group, array $version): ?string
    {
        if ($group['drafts']) return 'gmail';
        $runs = array_map(self::decode(...), $version['runs']);
        $cases = array_keys($group['standalone']);
        foreach ($runs as $run) {
            if (isset($run['details']['gmailDispatch']) || self::replacing($run)) return 'gmail';
            if (!self::ownsContactCases($run, $version['protection'], includeTransferredReferences: true)) return 'ownership';
            array_push($cases, ...self::contactBundleCases($run, includeTransferredReferences: true));
        }
        $cases = array_values(array_unique($cases));
        if ($this->grouping->sent($runs[0], $cases)) return 'contacted';
        if ($this->db->fetchOne("SELECT 1 FROM gmail_draft_attempt
            WHERE finding_id IN (?) AND state<>'deleted_internal'
                AND (draft_id IS NOT NULL OR message_id IS NOT NULL OR state<>'rejected' OR safe_to_retry=0) LIMIT 1",
            [$cases], [ArrayParameterType::STRING])) return 'gmail';
        return null;
    }

    private function prepareManualMailboxPreview(array $manual, bool $hold = false): array
    {
        $platform = $this->prepareManualPlatform($manual);
        [$preview, $facts, $runs] = SqliteConnection::readTransactional($this->db, function () use ($manual, $platform, $hold): array {
            [$preview, $facts, $runs] = $this->manualMailboxPreview($manual, $platform);
            return [$hold ? $this->heldMailboxGroups($preview)[0] : $preview, $facts, $runs];
        });
        $recipient = $preview['manual']['recipient'];
        $mx = $recipient === null ? null : $this->emails->recipientMx($recipient, cache: false);
        if (($mx['code'] ?? null) !== null) throw new \DomainException($mx['code']);
        $preview['version'] = self::manualMailboxVersion($facts, $runs, $mx);
        return [$preview, $platform, $mx];
    }

    private function manualMailboxPreview(array $manual, ?array $platform): array
    {
        [$runs, $drafts, $audit, $versions] = $this->manualMailboxFacts($manual, $platform);
        $lead = reset($runs);
        $cache = ['basis'=>[], 'signatures'=>[], 'order'=>[], 'scopes'=>[]];
        $group = $this->planMailboxGroup($lead, $runs, $drafts, $cache, explicit: true,
            sequenced: isset($audit['bundleSequence']));
        if (array_keys($group['sources'] ?? []) !== array_slice(array_keys($runs), 1) || $group['standalone']) {
            throw new \DomainException('Die ausgewählten Läufe können nicht gemeinsam übernommen werden.');
        }
        $group['manual'] = $audit;
        if ($platform !== null) $group['platformResearch'] = $platform['research'];
        $existingDrafts = array_values(array_filter($versions['gmail'], static fn (array $row): bool =>
            $row['draft_id'] !== null && $row['state'] !== 'deleted_internal' && ($row['status'] ?? 'draft') !== 'deleted_internal'));
        $id = $lead['id'];
        $platforms = $platform === null ? [] : [$platform['domain']=>[$id=>array_keys($audit['participants'])]];
        $preview = ['groups'=>[$id=>$group], 'sent'=>[], 'platforms'=>$platforms, 'suspected'=>[], 'mixed'=>[],
            'before'=>count($runs), 'after'=>1, 'duplicates'=>array_sum(array_column(array_column($group['sources'], 'plan'), 'newDuplicates'))
                + count(array_diff_key($group['initial']['duplicates'], $lead['details']['duplicates'] ?? [])),
            'restored'=>count($group['restored']), 'standalone'=>0, 'merged'=>count($group['sources']),
            'drafts'=>count($existingDrafts), 'existingDrafts'=>$existingDrafts, 'manual'=>$audit];
        return [$preview, $versions, $this->mailboxVersions($id, $group)];
    }

    private static function manualMailboxHosts(array $manual): array
    {
        $hosts = array_map(ExactHost::normalize(...), [$manual['lead'], ...$manual['members']]);
        $reason = trim($manual['reason']);
        $minimum = ($manual['bundleSequence']['parts'] ?? 1) > 1 ? 1 : 2;
        if (count($hosts) < $minimum || count($hosts) > ContactBoardBatch::LIMIT || count(array_unique($hosts)) !== count($hosts)
            || $reason === '' || mb_strlen($reason) > 1000 || preg_match('/[\x00-\x1f\x7f]/', $reason)) {
            throw new \InvalidArgumentException(sprintf('Nenne %d bis %d unterschiedliche Hosts und eine einzeilige Begründung mit höchstens 1000 Zeichen.', $minimum, ContactBoardBatch::LIMIT));
        }
        $domains = array_map(RegistrableDomain::forHost(...), $hosts);
        if (in_array(null, $domains, true) || count(array_unique($domains)) !== count($hosts)) {
            throw new \InvalidArgumentException('Die exakten Hosts müssen auf unterschiedlichen registrierbaren Domains liegen.');
        }
        return $hosts;
    }

    private function prepareManualPlatform(array $manual): ?array
    {
        $hosts = self::manualMailboxHosts($manual);
        if (!array_intersect_key($manual, array_fill_keys(['platformRecipient', 'platformSource', 'memberEvidence'], true))) return null;
        $recipient = $manual['platformRecipient'] ?? null;
        $source = $manual['platformSource'] ?? null;
        if (!is_string($recipient) || !is_string($source)) {
            throw new \InvalidArgumentException('--platform-recipient und --platform-source sind gemeinsam erforderlich.');
        }
        $citations = array_fill_keys($hosts, null);
        foreach ($manual['memberEvidence'] ?? [] as $evidence) {
            [$host, $url] = array_pad(explode('=', $evidence, 2), 2, null);
            $host = ExactHost::normalize($host);
            if ($url === null || !array_key_exists($host, $citations) || $citations[$host] !== null) {
                throw new \InvalidArgumentException('Gib --member-evidence=HOST=HTTPS-URL einmal je ausgewähltem Host an.');
            }
            $citations[$host] = $url;
        }
        foreach ($citations as $host => $url) {
            if ($url === null) throw new \DomainException(sprintf('Für %s fehlt --member-evidence.', $host));
        }
        return $this->grouping->verifyManualPlatform($recipient, $source, $citations);
    }

    private function manualMailboxFacts(array $manual, ?array $platform = null): array
    {
        $hosts = self::manualMailboxHosts($manual);
        if ($this->bundleCandidates?->hasHold($hosts, $manual['operatorProposal'] ?? '')) {
            throw new \DomainException('bundle_preview_changed');
        }
        $platformDomain = $platform['domain'] ?? null;
        if ($platformDomain !== null && count($hosts) > $this->settings->platformBundleTenants()) {
            throw new \DomainException('Das Plattform-Bündel überschreitet das eingestellte Mandantenlimit.');
        }
        $ids = $this->db->fetchFirstColumn("SELECT r.id FROM disclosure_stage_run r JOIN finding f ON f.id=r.finding_id
            JOIN domain d ON d.id=f.domain_id WHERE lower(rtrim(d.hostname,'.')) IN (?)",
            [$hosts], [ArrayParameterType::STRING]);
        $open = [];
        foreach ($this->groupRuns(ids: $ids) as $run) {
            $draft = $this->bundleDraft($run);
            if (!$this->canGroup($run, !empty($run['details']['pilotSql']), true)
                || $this->grouping->sent($run) || !$this->groupLeadCurrent($run, $draft['attemptId'] ?? null)) continue;
            $open[$run['hostname']][] = [$run, $draft];
        }

        $runs = $drafts = $cases = $routes = $reservations = $proofs = $participants = [];
        $affected = [];
        foreach ($hosts as $host) {
            if (count($open[$host] ?? []) !== 1) {
                throw new \DomainException(sprintf('%s braucht genau einen aktuellen offenen Lauf für den Erstkontakt.', $host));
            }
            [$run, $draft] = $open[$host][0];
            $id = $run['id'];
            $finding = $run['finding_id'];
            $run['scope'] = $this->grouping->scope($host, $finding);
            $run['scopes'] = $this->runScopes($run);
            $run['platformStatus'] = $this->runPlatformStatus($run, $host);
            $run['restorableDuplicates'] = array_keys($run['details']['duplicates'] ?? []);
            $affected[$id] = self::contactBundleCases($run, includeTransferredReferences: true);
            $caseHosts = array_map(static fn (string $name): string => strtolower(rtrim($name, '.')),
                DisclosureGrouping::caseHosts($this->db, $affected[$id]));
            $protectedRun = $run;
            $protectedRun['details']['members'] = array_fill_keys(array_diff($affected[$id], [$finding]), true);
            if (($run['platformStatus']['platform'] !== null && $run['platformStatus']['platform'] !== $platformDomain)
                || ($run['platformStatus']['hold'] !== null
                    && ($platformDomain === null || $run['platformStatus']['hold'] !== 'platform_suspected'))
                || count($caseHosts) !== count($affected[$id]) || array_diff($caseHosts, [$host])
                || $this->grouping->sent($protectedRun) || $this->guard->needsContactOverride($protectedRun)) {
                throw new \DomainException(sprintf('%s ist für diese manuelle Zuordnung gesperrt oder enthält weitere Hosts.', $host));
            }
            $reservations[$host] = $this->guard->reservationCandidates($run, $host);
            $identity = $reservations[$host]['identity'];
            if (in_array($identity['scopeState'] ?? '', ['hold_host_conflict','unsupported_host'], true)) {
                throw new \DomainException(sprintf('%s hat einen widersprüchlichen oder ungültigen Betreibereintrag.', $host));
            }
            foreach ($affected[$id] as $case) {
                $ownRound = $case === $finding ? ($run['details']['round'] ?? null) : null;
                $ownAttempt = $case === $finding ? ($draft['attemptId'] ?? null) : ($run['details']['supersededDrafts'][$case]['attemptId'] ?? null);
                if (!ContactWorklist::openForFirstContact($this->db, $case, $ownRound, $ownAttempt)
                    || GmailDraftTracking::unsettled($this->db, $case)) {
                    throw new \DomainException(sprintf('Ein Fall oder Entwurf von %s ist für die Zuordnung gesperrt.', $host));
                }
                $entity = $cases[$case] = $this->findings->find($case);
                if (!$entity instanceof Finding) throw new \DomainException(sprintf('Ein Fall von %s ist nicht mehr verfügbar.', $host));
                $route = $routes[$case] = $this->contacts->state($entity)['selected'];
                $provenance = $route['provenance'] ?? [];
                if ($platformDomain === null && $route && ($route['channel'] !== 'email' || ($provenance['source_current'] ?? true) !== true
                    || ($provenance['mailbox_verified'] ?? true) === false
                    || !ContactRouteService::suggestionCurrent(['status'=>'found', 'expires'=>$provenance['expires'] ?? null]))) {
                    throw new \DomainException(sprintf('%s hat einen ungeeigneten oder veralteten Meldeweg.', $host));
                }
            }
            if ($draft !== null) $drafts[$id] = $draft;
            if ($platformDomain !== null) {
                $run['manualPlatform'] = true;
                $run['platformStatus'] = ['platform'=>$platformDomain, 'hold'=>null, 'suspected'=>[]];
            }
            $runs[$id] = $run;
            $participants[$host] = ['run'=>$id, 'finding'=>$finding, 'target'=>$run['target']];
        }
        $protection = $this->contactBundleProtection($runs, includeTransferredReferences: true);
        foreach ($runs as $run) {
            if (!self::ownsContactCases($run, $protection, includeTransferredReferences: true)) {
                throw new \DomainException(sprintf('Ein Fall oder Entwurf von %s ist geschützt oder einem anderen Lauf zugeordnet.', $run['hostname']));
            }
        }
        $lead = reset($runs);
        $target = max(array_column($runs, 'target'));
        if ($lead['target'] !== $target) {
            throw new \DomainException(sprintf('Wähle mit --lead einen Lauf mit der höchsten Target-Stufe (%d).', $target));
        }
        $leadIdentity = $reservations[$hosts[0]]['identity'];
        $leadFinding = $lead['finding_id'];
        $destination = $platform['research']['contacts'][0]['value'] ?? $routes[$leadFinding]['destination'] ?? $manual['operatorRecipient'] ?? null;
        $leadProof = $destination === null || $platformDomain !== null ? null
            : $this->grouping->publishedMailbox($cases[$leadFinding], $destination, $routes[$leadFinding]);
        if (isset($manual['operatorRecipient']) && $routes[$leadFinding] === null && $leadProof === null) {
            throw new \DomainException('bundle_preview_changed');
        }
        foreach ($runs as $id => $run) {
            $host = $run['hostname'];
            $reservation = $reservations[$host];
            if (array_diff($this->guard->holders($run, $host, snapshot: $reservation), array_keys($runs))) {
                throw new \DomainException(sprintf('%s ist durch einen anderen Lauf reserviert.', $host));
            }
            if ($id === $lead['id'] || $platformDomain !== null) continue;
            $identity = $reservation['identity'];
            $sameOperator = ($leadIdentity['scopeState'] ?? null) === 'eligible' && ($identity['scopeState'] ?? null) === 'eligible'
                && $leadIdentity['operatorRef'] === $identity['operatorRef'] && $leadIdentity['evidenceHash'] === $identity['evidenceHash']
                && in_array('operator', array_column($leadIdentity['hostEvidence'][$hosts[0]], 'role'), true)
                && in_array('operator', array_column($identity['hostEvidence'][$host], 'role'), true);
            if ($sameOperator) {
                $proofs[$host] = ['type'=>'operator', 'operator'=>$identity['operatorRef'], 'name'=>$identity['legalName'],
                    'revision'=>$identity['revision'], 'hash'=>$identity['evidenceHash'], 'seat'=>$identity['seatEvidence'],
                    'leadHost'=>$this->grouping->operatorHostProofs($leadIdentity['hostEvidence'][$hosts[0]]),
                    'memberHost'=>$this->grouping->operatorHostProofs($identity['hostEvidence'][$host])];
                continue;
            }
            $member = $run['finding_id'];
            $memberProof = $leadProof === null ? null : $this->grouping->publishedMailbox($cases[$member], $leadProof['destination'], $routes[$member]);
            if ($memberProof === null) {
                throw new \DomainException(sprintf('Für %s fehlt ein gemeinsamer verifizierter Betreiber oder ein auf beiden Hosts belegtes Betreiberpostfach.', $host));
            }
            $proofs[$host] = ['type'=>'mailbox', 'lead'=>$leadProof, 'member'=>$memberProof];
        }
        $audit = ['lead'=>$hosts[0], 'members'=>array_slice($hosts, 1), 'target'=>$target, 'reason'=>trim($manual['reason']),
            'recipient'=>$destination, 'evidence'=>$platform['evidence'] ?? $proofs, 'participants'=>$participants];
        if (isset($manual['bundleSequence'])) {
            $part = $manual['bundleSequence']['part'] ?? null;
            $parts = $manual['bundleSequence']['parts'] ?? null;
            $totalSites = $manual['bundleSequence']['totalSites'] ?? null;
            if (!is_int($part) || !is_int($parts) || !is_int($totalSites) || $part < 1 || $part > $parts
                || $totalSites < count($hosts) || ($parts === 1 && $totalSites !== count($hosts))) {
                throw new \InvalidArgumentException('Teilnummer und Gesamtzahl der Websites müssen zur Aufteilung passen.');
            }
            if ($parts > 1) $audit['bundleSequence'] = compact('part', 'parts', 'totalSites');
        }
        if (isset($manual['operatorRecipient']) && $routes[$leadFinding] === null) $audit['leadRecipientProof'] = $leadProof;
        if (!empty($manual['operatorAutomatic'])) $audit['operatorAutomatic'] = true;
        if ($platform !== null) $audit += ['platform'=>$platformDomain, 'recipientSource'=>$platform['research']['source'],
            'recipientQuote'=>$platform['research']['contacts'][0]['literal_quote']];
        if (isset($manual['bundleNote'])) {
            $note = trim($manual['bundleNote']);
            if ($platform === null || $note === '' || !mb_check_encoding($note, 'UTF-8') || mb_strlen($note) > 500
                || preg_match('/[\p{Cc}\p{Zl}\p{Zp}]/u', $manual['bundleNote'])) {
                throw new \InvalidArgumentException('Der Sammelhinweis muss eine Zeile mit höchstens 500 Zeichen sein.');
            }
            $audit['bundleNote'] = $note;
        }
        $caseIds = array_keys($routes);
        $gmail = $this->db->fetchAllAssociative('SELECT a.attempt_id,a.state,a.recipient,a.draft_id,a.message_id,a.stale,d.hostname AS host,
                a.receipt_revision,t.status,t.sent_at,t.sent_message_id
            FROM gmail_draft_attempt a JOIN finding f ON f.id=a.finding_id JOIN domain d ON d.id=f.domain_id
            LEFT JOIN gmail_draft_follow_up t ON t.attempt_id=a.attempt_id
            WHERE a.finding_id IN (?) ORDER BY a.attempt_id', [$caseIds], [ArrayParameterType::STRING]);
        $receipts = GmailReceiptSync::available($this->db) ? $this->db->fetchAllAssociative('SELECT id,status,sent_at
            FROM gmail_sync_receipt g WHERE g.finding_id IN (:cases) OR EXISTS (
                SELECT 1 FROM gmail_draft_attempt a WHERE a.finding_id IN (:cases) AND a.account=g.account
                    AND (a.draft_id=g.draft_id OR a.message_id=g.message_id)) ORDER BY id',
            ['cases'=>$caseIds], ['cases'=>ArrayParameterType::STRING]) : [];
        return [$runs, $drafts, $audit, compact('routes', 'reservations', 'protection', 'gmail', 'receipts', 'platform')];
    }

    private static function manualMailboxVersion(array $facts, array $runs, ?array $mx): string
    {
        return hash('sha256', ReportRoundCatalog::json([$facts, $runs, $mx]));
    }

    private function mailboxPreview(array $hosts, bool $forApply = false): array
    {
        return SqliteConnection::readTransactional($this->db, function () use ($hosts, $forApply): array {
            $open = $sent = $drafts = $suspected = $platforms = $mixed = [];
            $cache = ['basis'=>[], 'signatures'=>[], 'order'=>[], 'scopes'=>[]];
            foreach ($this->groupRuns() as $run) {
                $run['scope'] = $cache['scopes'][$run['finding_id']] ??= $this->grouping->scope($run['hostname'], $run['finding_id']);
                $run['mailbox'] = $this->grouping->mailbox($run['finding_id']);
                $run['scopes'] = $this->runScopes($run, $cache['scopes']);
                $run['platformStatus'] = DisclosureGrouping::boundPlatformStatus($this->db, array_column($run['scopes'], 'host'), $run['details']);
                if ($this->grouping->sent($run)) {
                    $sent[] = $run;
                    continue;
                }
                if (!$this->canGroup($run, !empty($run['details']['pilotSql']), true)) continue;
                $run['restorableDuplicates'] = array_keys($run['details']['duplicates'] ?? []);
                $draft = $this->bundleDraft($run);
                if ($draft !== null) $drafts[$run['id']] = $draft;
                if ($draft === null && (isset($run['details']['gmailDispatch']) || self::replacing($run))) continue;
                $run['evidenceOrder'] = $cache['order'][$run['finding_id']] = $this->grouping->evidenceOrder($run['finding_id']);
                $open[$run['id']] = $run;
            }
            if ($open) {
                // The merge carries aliases and draft bindings even when a duplicate cannot be restored as a member.
                $protection = $this->contactBundleProtection($open, includeTransferredReferences: true);
                $open = array_filter($open, static fn (array $run): bool => self::ownsContactCases($run, $protection, includeTransferredReferences: true));
            }
            uasort($open, static fn (array $a, array $b): int => [
                !isset($drafts[$a['id']]), $a['mailbox'] === null && $a['platformStatus']['platform'] === null, $a['evidenceOrder'],
            ] <=> [
                !isset($drafts[$b['id']]), $b['mailbox'] === null && $b['platformStatus']['platform'] === null, $b['evidenceOrder'],
            ]);
            $groups = $skipped = $considered = [];
            $versions = ['groups'=>[], 'sent'=>[]];
            $duplicates = $restored = $standalone = $merged = $affected = 0;
            foreach ($open as $id => $lead) {
                if (!isset($open[$id])) continue;
                $group = $this->planMailboxGroup($lead, $open, $drafts, $cache);
                $related = [$id=>$lead] + array_intersect_key($open, $group['sources'] ?? []);
                $sentMatches = $followUps = [];
                $sentHosts = [];
                foreach ($related as $run) {
                    foreach ($sent as $previous) {
                        if (!$this->groupMatch($run, $previous, followUp: true)) continue;
                        $sentMatches[$previous['id']] = $previous['hostname'];
                        $sentHosts += array_fill_keys(array_column($previous['scopes'], 'host'), true);
                        $followUps[$run['id']] ??= ['previous'=>$previous['id'], 'revision'=>self::revision($run),
                            'previousRevision'=>self::revision($previous)];
                        if ($forApply && !isset($versions['sent'][$run['id']])) {
                            $versions['sent'][$run['id']] = $this->mailboxFollowUpVersions($run['id'], $previous['id']);
                        }
                    }
                }
                if ($hosts && !self::matchesGroupHosts($hosts, $related, $group) && !array_intersect($hosts, array_keys($sentHosts))) continue;
                $considered += $related;
                if ($sentMatches) {
                    $skipped[$id] = ['runs'=>array_column($related, 'hostname', 'id'), 'sent'=>$sentMatches, 'followUps'=>$followUps];
                    $open = array_diff_key($open, $followUps);
                    if (isset($open[$id])) {
                        // Retain the other runs for separate consideration without the sent match.
                        $group = $this->planMailboxGroup($lead, $open, $drafts, $cache);
                        if ($hosts && !self::matchesGroupHosts($hosts, [$id=>$lead] + array_intersect_key($open, $group['sources'] ?? []), $group)) continue;
                    } else {
                        continue;
                    }
                }
                foreach ($lead['platformStatus']['suspected'] as $domain) $suspected[$domain][$id] = $lead['hostname'];
                if ($lead['platformStatus']['hold'] === 'platform_mixed_group') {
                    $mixed[$id] = array_values(array_unique(array_column($lead['scopes'], 'host')));
                }
                if ($group === null) continue;
                $groups[$id] = $group;
                if ($forApply) $versions['groups'][$id] = $this->mailboxVersions($id, $group);
                if ($group['platform'] !== null) $platforms[$group['platform']][$id] = array_column(
                    array_merge(...array_column([$lead, ...array_intersect_key($open, $group['sources'])], 'scopes')), 'host');
                unset($open[$id]);
                $duplicates += count(array_diff_key($group['initial']['duplicates'], $lead['details']['duplicates'] ?? []))
                    + (int)($group['initial']['evidenceLead'] !== null && !isset($lead['details']['evidenceLead']));
                $restored += count($group['restored']);
                $standalone += count($group['standalone']);
                foreach ($group['sources'] as $otherId => $source) {
                    unset($open[$otherId]);
                    if ($source['plan']['action'] !== 'duplicate_finding') ++$merged;
                    $duplicates += $source['plan']['newDuplicates'] + (int)$source['plan']['newEvidenceLead'];
                }
                $affected += count($group['drafts']);
            }
            $before = count($considered);
            $retired = array_sum(array_map(static fn (array $group): int => count($group['sources']), $groups));
            $preview = ['groups'=>$groups, 'sent'=>$skipped, 'platforms'=>$platforms, 'suspected'=>$suspected, 'mixed'=>$mixed,
                'before'=>$before, 'after'=>$before - $retired + $standalone, 'duplicates'=>$duplicates,
                'restored'=>$restored + $standalone, 'standalone'=>$standalone, 'merged'=>$merged, 'drafts'=>$affected];
            return [$preview, $versions];
        });
    }

    private static function matchesGroupHosts(array $hosts, array $runs, ?array $group): bool
    {
        foreach ($runs as $run) {
            if (array_intersect($hosts, array_column($run['scopes'], 'host'))) return true;
        }
        return (bool)array_intersect($hosts, array_column($group['standalone'] ?? [], 'host'));
    }

    private function planMailboxGroup(array $lead, array $group, array $drafts, array &$cache, bool $explicit = false, bool $sequenced = false): ?array
    {
        if (self::awaitsRestoredContact($lead)) return null;
        $sources = [];
        unset($group[$lead['id']]);
        $combined = $lead;
        $platformStatus = $lead['platformStatus'] ?? $this->runPlatformStatus($lead, $lead['hostname']);
        if ($platformStatus['hold'] !== null) return null;
        $platform = $platformStatus['platform'];
        $oldMembers = $lead['details']['members'] ?? [];
        $oldDuplicates = $lead['details']['duplicates'] ?? [];
        $previouslySuppressed = $oldDuplicates;
        [$eligible, $differentMailbox] = $this->mailboxDuplicateMembers($lead, $lead, $cache);
        if ($platform !== null && $eligible && !$this->fitsPlatformBundle($lead, $lead, $platform, array_keys($eligible))) $eligible = [];
        $initial = $this->canonicalCases($lead, $oldMembers + $eligible, $cache);
        $initial['restored'] = array_keys(array_intersect_key($initial['members'], $oldDuplicates));
        $combined['details'] = $this->withCanonicalCases($combined['details'], $initial);
        $dedupe = $combined['details']['members'] !== $oldMembers || $combined['details']['duplicates'] !== $oldDuplicates
            || $initial['evidenceLead'] !== ($lead['details']['evidenceLead'] ?? null);
        $combined['scopes'] = $this->runScopes($combined, $cache['scopes']);
        do {
            $changed = false;
            foreach ($group as $id => $source) {
                if (!$explicit && !$this->groupMatch($combined, $source)) continue;
                $plan = $this->mergePlan($combined, $source, true, $drafts, $cache, $explicit);
                if ($plan === null) continue;
                $differentMailbox += $plan['differentMailbox'];
                $plan['newEvidenceLead'] = $plan['evidenceLead'] !== null && !isset($combined['details']['evidenceLead']);
                $combined['details'] = self::withSourceDuplicates($combined['details'], $source['details'], $lead['id']);
                $plan['newDuplicates'] = count(array_diff_key($plan['duplicates'], $combined['details']['duplicates']));
                $sources[$id] = ['host'=>$source['hostname'],'finding'=>$source['finding_id'],'revision'=>self::revision($source),'plan'=>$plan,
                    'restorableDuplicates'=>$source['restorableDuplicates']];
                $previouslySuppressed += $source['details']['duplicates'] ?? [];
                $combined['details'] = $this->withCanonicalCases($combined['details'], [
                    'members'=>array_diff_key($combined['details']['members'] + $plan['members'], $plan['removed']),
                    'duplicates'=>$plan['duplicates'], 'evidenceLead'=>$plan['evidenceLead'],
                ]);
                $combined['scopes'] = $this->runScopes($combined, $cache['scopes']);
                unset($group[$id]);
                $changed = true;
            }
        } while ($changed && $group);
        $standalone = $this->standaloneRestorations($combined, $differentMailbox, $cache);
        $convert = $platform !== null && (isset($lead['manualPlatform']) || ($lead['details']['platform'] ?? null) !== $platform);
        return $sources || $dedupe || $convert || $standalone || $sequenced ? [
            'host'=>$lead['hostname'], 'finding'=>$lead['finding_id'], 'revision'=>self::revision($lead),
            'sources'=>$sources, 'initial'=>$initial, 'evidenceLead'=>$combined['details']['evidenceLead'] ?? null,
            'restored'=>array_keys(array_intersect_key($combined['details']['members'], $previouslySuppressed)),
            'standalone'=>$standalone,
            'restorableDuplicates'=>$lead['restorableDuplicates'],
            'platform'=>$platform, 'convert'=>$convert,
            'drafts'=>$sources || $dedupe || $convert || $sequenced ? array_intersect_key($drafts, [$lead['id']=>true] + $sources) : [],
        ] : null;
    }

    public function bundleMailboxes(array $preview, array $hosts = [], ?array $manual = null, bool $hold = false, array $groups = []): int
    {
        if ($groups && (!$hold || $manual !== null)) throw new \InvalidArgumentException('bundle_group_invalid');
        if ($manual !== null || isset($preview['manual'])) {
            if ($manual === null || !isset($preview['manual'])) throw new \DomainException('bundle_preview_changed');
            return $this->applyManualMailboxGroup($preview, $manual, $hold);
        }
        if ($hold) return $this->applyHeldMailboxGroups($preview, $hosts, $groups);
        [$checked, $versions] = $this->mailboxPreview($hosts, forApply: true);
        if ($preview !== $checked) throw new \DomainException('bundle_preview_changed');
        $applied = 0;
        foreach ($preview['sent'] as $group) {
            foreach ($group['followUps'] as $id => $target) {
                $applied += $this->write(fn (): int => $versions['sent'][$id] === $this->mailboxFollowUpVersions($id, $target['previous'])
                    ? $this->applyMailboxFollowUp($id, $target, $group) : 0);
            }
        }
        foreach ($preview['groups'] as $id => $group) {
            $applied += $this->write(fn (): int => $this->applyMailboxGroup($id, $group, $versions['groups'][$id]));
        }
        $expected = count($preview['groups']) + array_sum(array_map(static fn (array $group): int => count($group['followUps']), $preview['sent']));
        if ($applied !== $expected) throw new \DomainException('bundle_preview_changed');
        return $applied;
    }

    private function applyHeldMailboxGroups(array $preview, array $hosts, array $groups): int
    {
        if (!$groups) throw new \DomainException('bundle_group_required');
        if (!empty($preview['protected'])) throw new \DomainException('bundle_group_protected');
        return $this->write(function () use ($preview, $hosts, $groups): int {
            // A new run or sent receipt can change the plan without changing any selected run.
            try {
                [$checked, $versions] = $this->heldMailboxGroups($this->mailboxPreview($hosts)[0], $groups);
            } catch (\DomainException $error) {
                throw new \DomainException('bundle_preview_changed', previous: $error);
            }
            if ($preview !== $checked) throw new \DomainException('bundle_preview_changed');
            foreach ($checked['groups'] as $id => $group) {
                if ($this->applyMailboxGroup($id, $group, $versions[$id], hold: true) !== 1) {
                    throw new \DomainException('bundle_preview_changed');
                }
            }
            return count($checked['groups']);
        });
    }

    private function applyManualMailboxGroup(array $preview, array $manual, bool $hold = false): int
    {
        if ($hold && !empty($preview['protected'])) throw new \DomainException('bundle_group_protected');
        // Rebuild the merge plan in a read snapshot, then compare its dependencies under the writer lock.
        try {
            [$checked, $platform, $mx] = $this->prepareManualMailboxPreview($manual, $hold);
        } catch (\DomainException $error) {
            throw new \DomainException('bundle_preview_changed', previous: $error);
        }
        if ($preview !== $checked) throw new \DomainException('bundle_preview_changed');
        return $this->write(fn (): int => $this->commitManualMailboxGroup($preview, $manual, $platform, $mx, $hold));
    }

    private function commitManualMailboxGroup(array $preview, array $manual, ?array $platform, ?array $mx, bool $hold = false): int
    {
        try {
            [, , $audit, $facts] = $this->manualMailboxFacts($manual, $platform);
        } catch (\DomainException $error) {
            throw new \DomainException('bundle_preview_changed', previous: $error);
        }
        $id = array_key_first($preview['groups']);
        $group = $preview['groups'][$id];
        $versions = $this->mailboxVersions($id, $group);
        if ($audit !== $group['manual'] || self::manualMailboxVersion($facts, $versions, $mx) !== $preview['version']
            || $this->applyMailboxGroup($id, $group, $versions, $hold) !== 1) {
            throw new \DomainException('bundle_preview_changed');
        }
        return 1;
    }

    public function decideOperatorBundle(string $id, int $revision, string $decision, array $selection, bool $automatic = false): ?string
    {
        $plan = $this->prepareOperatorBundleDecision($id, $revision, $decision, $selection, $automatic);
        return $this->commitOperatorBundleDecision($plan, $decision, $automatic);
    }

    public function operatorBundleLeadOptions(array $proposal, bool $ready): array
    {
        $members = $proposal['input']['members'];
        if ($proposal['decision'] === 'bundle') {
            $members = array_filter($members, static fn (array $member): bool => $member['runId'] === $proposal['applied_run_id']);
        } elseif ($ready && count($proposal['members']) >= 2) {
            [, $members] = $this->bundleDecisions->validate($proposal['id'], $proposal['revision'], 'bundle', array_keys($proposal['members']));
        } else {
            return [];
        }

        $options = [];
        foreach ($members as $member) {
            $run = $this->runById($member['runId']);
            if ($run === null) continue;
            $options[$member['runId']] = [
                'host'=>$member['host'],
                'language'=>$proposal['decision'] === 'bundle'
                    ? ($run['details']['languageOverride']['language'] ?? $run['details']['language'])
                    : $this->operatorBundleLanguage($member['host'], $run['details']),
            ];
        }
        return $options;
    }

    private function operatorBundleLanguage(string $host, array $details): string
    {
        if (isset($details['languageOverride'])) return $details['languageOverride']['language'];
        $identity = $this->guard->operator($host);
        return ($identity['scopeState'] ?? null) === 'eligible'
            ? (in_array($identity['territory'], ['DE','AT','CH','LI'], true) ? 'de' : 'en')
            : $details['language'];
    }

    public function operatorBundleDecision(string $id, string $decision, ?string $lead, ?string $expected): array
    {
        $proposal = $this->bundleDecisions?->get($id) ?? throw new \DomainException('changed');
        $action = $decision === 'accept' ? 'bundle' : 'separate';
        $selection = $action === 'bundle' ? array_keys($proposal['members']) : [];
        $plan = $this->prepareOperatorBundleDecision($id, $proposal['revision'], $action, $selection, lead: $lead);
        $lead = $plan['members'][0]['host'] ?? null;
        $result = self::operatorBundlePreview($plan['proposal'], $decision, $lead, $plan['preview']['version'] ?? null);
        if ($expected !== null) {
            if (!hash_equals($result['revision'], $expected)) throw new \DomainException('changed');
            $audit = ['operation'=>'operator_bundle_decide', 'proposal'=>$id, 'decision'=>$decision,
                'previousRevision'=>$proposal['revision'], 'lead'=>$lead];
            $result['run_id'] = $this->commitOperatorBundleDecision($plan, $action, false, $audit);
        }
        return $result;
    }

    public function rebuildOperatorBundle(string $id, ?string $expected): array
    {
        if (!$this->bundleDecisions) throw new \DomainException('changed');
        [$previous, $runId, $prepared] = $this->bundleDecisions->prepareRebuild($id);
        $snapshot = $prepared['snapshot'];
        $replacement = $snapshot['hash'];
        $revision = hash('sha256', ReportRoundCatalog::json(['operator_bundle_rebuild', $id, $previous['revision'], $replacement]));
        if ($expected === null) {
            return ['previous_proposal'=>$id, 'proposal'=>$replacement, 'hosts'=>array_column($snapshot['input']['members'], 'host'),
                'revision'=>$revision];
        }
        if (!hash_equals($revision, $expected)) throw new \DomainException('changed');

        return $this->write(function () use ($id, $runId, $prepared, $replacement): array {
            if ($this->bundleDecisions->dataVersion() !== $prepared['version']) throw new \DomainException('changed');
            $proposal = $this->bundleDecisions->refresh($runId, $prepared);
            if (($proposal['status'] === 'decided' && $proposal['decision'] !== 'defer')
                || ($replacement !== $id && ($this->bundleDecisions->get($id)['status'] ?? null) !== 'superseded')) {
                throw new \DomainException('changed');
            }
            foreach (array_keys($proposal['members']) as $memberId) {
                $run = $this->runById($memberId);
                if (($run['details']['operatorBundleProposal'] ?? null) !== $id || $replacement === $id) continue;
                $details = $run['details'];
                $details['operatorBundleProposal'] = $replacement;
                $this->update($run, [], $details, audit: ['operation'=>'operator_bundle_rebuild',
                    'previousProposal'=>$id, 'proposal'=>$replacement]);
            }
            return ['previous_proposal'=>$id] + self::operatorBundlePreview($proposal, 'reject');
        });
    }

    private static function operatorBundlePreview(array $proposal, string $decision, ?string $lead = null, ?string $mailboxVersion = null): array
    {
        $id = $proposal['id'];
        return ['proposal'=>$id, 'decision'=>$decision, 'lead'=>$lead, 'hosts'=>array_column($proposal['members'], 'exact_host'),
            'revision'=>hash('sha256', ReportRoundCatalog::json([$id, $proposal['revision'], $decision, $lead, $mailboxVersion]))];
    }

    private function prepareOperatorBundleDecision(
        string $id, int $revision, string $decision, array $selection, bool $automatic = false, ?string $lead = null,
    ): array {
        if (!$this->bundleDecisions || !$this->bundleCandidates?->available()) throw new \DomainException('changed');
        $version = $this->bundleDecisions->dataVersion();
        [$proposal, $members] = SqliteConnection::readTransactional($this->db,
            fn () => $this->bundleDecisions->validate($id, $revision, $decision, $selection, $automatic));
        if ($lead !== null) {
            $position = array_search($lead, array_column($members, 'host'), true);
            if ($position === false || $members[$position]['target'] !== $members[0]['target']) {
                throw new \DomainException('selection');
            }
            $chosen = array_splice($members, $position, 1);
            $members = [...$chosen, ...$members];
        }
        $manual = $preview = $platform = $mx = null;
        if ($members) {
            $hosts = array_column($members, 'host');
            $manual = ['lead'=>$hosts[0], 'members'=>array_slice($hosts, 1), 'reason'=>'Operator bundle '.$id, 'operatorProposal'=>$id];
            $recipient = BundleCandidateFinder::sharedMailbox($members);
            if ($recipient !== null) $manual['operatorRecipient'] = $recipient;
            if ($automatic) $manual['operatorAutomatic'] = true;
            try {
                [$preview, $platform, $mx] = $this->prepareManualMailboxPreview($manual);
            } catch (\DomainException|\InvalidArgumentException $error) {
                throw new \DomainException('bundle_proof', previous: $error);
            }
            if ($preview['drafts'] !== 0 || array_column($preview['manual']['participants'], 'run') !== array_column($members, 'runId')) {
                throw new \DomainException('changed');
            }
        }
        return compact('id', 'version', 'proposal', 'members', 'manual', 'preview', 'platform', 'mx');
    }

    private function commitOperatorBundleDecision(array $plan, string $decision, bool $automatic, array $audit = []): ?string
    {
        ['id'=>$id, 'version'=>$version, 'proposal'=>$proposal, 'members'=>$members, 'manual'=>$manual,
            'preview'=>$preview, 'platform'=>$platform, 'mx'=>$mx] = $plan;
        return $this->write(function () use ($id, $version, $proposal, $members, $decision, $automatic, $manual, $preview, $platform, $mx, $audit): ?string {
            if ($this->bundleDecisions->dataVersion() !== $version) throw new \DomainException('changed');
            $leadId = $members[0]['runId'] ?? null;
            if ($leadId !== null) {
                try {
                    $this->commitManualMailboxGroup($preview, $manual, $platform, $mx);
                } catch (\DomainException|\InvalidArgumentException $error) {
                    throw new \DomainException('bundle_proof', previous: $error);
                }
                $lead = $this->runById($leadId);
                $details = $lead['details'];
                $details['operatorBundleProposal'] = $id;
                unset($details['operatorBundlePrevious']);
                // Use the verified seat for the first contact where its language is covered by the workflow policy.
                $details['language'] = $this->operatorBundleLanguage($members[0]['host'], $details);
                $claim = $this->guard->reserve($lead, $members[0]['host']);
                if ($claim['reason'] !== null) throw new \DomainException('changed');
                $this->update($lead, ['stage'=>2,'state'=>'running','reason'=>null], $details, audit: $audit);
            }
            $this->bundleDecisions->record($proposal, $decision, $members, $automatic);
            foreach (array_keys($proposal['members']) as $runId) {
                $run = $this->runById($runId);
                if (!$run || !BundleCandidateFinder::beforeWriter($run) || ($run['stage'] < 2 && $decision !== 'separate')) continue;
                $details = $run['details'];
                if ($decision === 'defer') {
                    if (!isset($details['contactDispatch']) && !isset($details['cribrumDispatch'])) {
                        $this->holdBundleRun($run, $details, $id, OperatorBundleDecision::DEFERRED);
                    }
                } elseif (in_array($run['reason'], OperatorBundleDecision::HOLDS, true)) {
                    $this->resumeBundleRun($run, $details, $audit);
                } elseif ($audit !== [] && $leadId === null) {
                    $this->update($run, [], $details, audit: $audit);
                }
            }
            return $leadId;
        });
    }

    private function canResearchBundlePeer(array $run, array $reservation, array $participantRuns): bool
    {
        if (!$this->bundleCandidates?->available()) return false;
        $holders = array_diff($reservation['active'], [$run['id']]);
        if (!$holders || array_filter($reservation['claims'], static fn (array $claim): bool =>
            !$claim['inactive'] && ($claim['holder'] !== 'disclosure-stages' || $claim['handed_at'] !== null))) return false;
        return in_array($run['id'], $participantRuns, true) && !array_diff($holders, $participantRuns);
    }

    private function holdForOperatorBundle(array $run, array $details, array $prepared): ?array
    {
        $available = $this->bundleCandidates->available();
        $proposal = $available ? $this->bundleDecisions->refresh($run['id'], $prepared) : null;
        if ($proposal === null) {
            $hold = $this->bundleCandidates->holdForFindings([$run['finding_id']]);
            if ($hold === null && ($available || $prepared['snapshot'] === null)) return null;
            $reason = ($hold['decision'] ?? null) === 'defer' ? OperatorBundleDecision::DEFERRED : OperatorBundleDecision::REVIEW;
            return $this->holdBundleRun($run, $details, $hold['id'] ?? null, $reason);
        }
        $reason = $proposal['decision'] === 'defer' ? OperatorBundleDecision::DEFERRED : OperatorBundleDecision::REVIEW;
        $this->projectOperatorBundlePeers($proposal, $run['id'], $reason);
        $result = $this->holdBundleRun($run, $details, $proposal['id'], $reason);
        if ($proposal['ready'] && $reason === OperatorBundleDecision::REVIEW) $result['operatorBundle'] = $proposal['id'];
        return $result;
    }

    private function projectOperatorBundlePeers(array $proposal, string $except, string $reason): void
    {
        foreach (array_diff(array_keys($proposal['members']), [$except]) as $id) {
            $peer = $this->runById($id);
            if (!$peer || !BundleCandidateFinder::beforeWriter($peer)) continue;
            $details = $peer['details'];
            if ($peer['stage'] === 1 && $peer['reason'] === 'claim_conflict') {
                $member = $proposal['members'][$id];
                $reservation = $this->guard->reservationCandidates($peer, $member['exact_host']);
                if (!$this->guard->holders($peer, $member['exact_host'], snapshot: $reservation)
                    || $this->canResearchBundlePeer($peer, $reservation, array_keys($proposal['members']))) {
                    $details['operatorBundleProposal'] = $proposal['id'];
                    $this->update($peer, ['state'=>'running','reason'=>null], $details);
                    continue;
                }
            }
            if ($peer['stage'] >= 2 && !isset($details['contactDispatch']) && !isset($details['cribrumDispatch'])) {
                if (($details['operatorBundleProposal'] ?? null) !== $proposal['id'] || $peer['reason'] !== $reason) {
                    $this->holdBundleRun($peer, $details, $proposal['id'], $reason);
                }
            } elseif (($details['operatorBundleProposal'] ?? null) !== $proposal['id']) {
                $details['operatorBundleProposal'] = $proposal['id'];
                $this->update($peer, [], $details);
            }
        }
    }

    private function holdBundleRun(array $run, array $details, ?string $proposal, string $reason): array
    {
        $details['operatorBundleProposal'] = $proposal;
        if (!in_array($run['reason'], OperatorBundleDecision::HOLDS, true)) {
            $details['operatorBundlePrevious'] = array_intersect_key($run, ['state'=>true,'reason'=>true]);
        }
        // No writer has been dispatched. Allow other participants to finish their research.
        $this->db->executeStatement("UPDATE pipeline_claim SET released_at=?,reason=?
            WHERE item_id=? AND holder='disclosure-stages' AND released_at IS NULL AND handed_at IS NULL",
            [OperatorTime::stamp(new \DateTimeImmutable()), $reason, $run['id']]);
        return $this->update($run, ['stage'=>2,'state'=>'waiting','reason'=>$reason], $details);
    }

    private function resumeBundleRun(array $run, array $details, array $audit = []): array
    {
        $previous = $details['operatorBundlePrevious'] ?? ['state'=>'running','reason'=>null];
        unset($details['operatorBundlePrevious']);
        if ($previous['reason'] === 'claim_conflict' || ($previous['state'] === 'done' && $run['target'] > $run['stage'])) {
            $previous = ['state'=>'running','reason'=>null];
        }
        return $this->update($run, $previous, $details, audit: $audit);
    }

    private function advanceHeldOperatorBundle(): ?array
    {
        if (!$this->bundleCandidates?->available() || !$this->bundleDecisions) return null;
        $runId = $this->bundleDecisions->nextReviewReleaseRun();
        if ($runId === null) {
            $row = $this->db->fetchAssociative("SELECT rowid AS bundle_row,id FROM disclosure_stage_run
                WHERE state='waiting' AND reason IN (?,?) AND rowid>? ORDER BY rowid LIMIT 1",
                [...OperatorBundleDecision::HOLDS, $this->bundleScan]);
            if (!$row) {
                $this->bundleScan = 0;
                return null;
            }
            $this->bundleScan = (int) $row['bundle_row'];
            $runId = $row['id'];
        }
        $prepared = $this->prepareOperatorBundle($runId);
        $result = $this->write(function () use ($runId, $prepared): ?array {
            if (!$this->bundleVersionCurrent($prepared)) return null;
            $run = $this->runById($runId);
            if (!$run || $run['state'] !== 'waiting' || !in_array($run['reason'], OperatorBundleDecision::HOLDS, true)) return null;
            $details = $run['details'];
            $proposal = $this->bundleDecisions->refresh($run['id'], $prepared);
            if ($proposal === null) {
                $hold = $this->bundleCandidates->holdForFindings([$run['finding_id']]);
                if ($hold === null) {
                    if ($run['reason'] !== OperatorBundleDecision::REVIEW || !isset($details['operatorBundleProposal'])) return null;
                    // Only an explicitly superseded open proposal can release its current run.
                    $previous = $this->bundleDecisions->get($details['operatorBundleProposal']);
                    if (($previous['status'] ?? null) !== 'superseded' || $previous['decision'] !== null
                        || ($this->current($run['finding_id'])['id'] ?? null) !== $run['id']) return null;
                    unset($details['operatorBundleProposal']);
                    return $this->resumeBundleRun($run, $details);
                }
                if ($run['reason'] === OperatorBundleDecision::DEFERRED && $hold['decision'] !== 'defer') return null;
                $reason = $hold['decision'] === 'defer' ? OperatorBundleDecision::DEFERRED : OperatorBundleDecision::REVIEW;
                if (($details['operatorBundleProposal'] ?? null) === $hold['id'] && $run['reason'] === $reason) return null;
                return $this->holdBundleRun($run, $details, $hold['id'], $reason);
            }
            $reason = $proposal['decision'] === 'defer' ? OperatorBundleDecision::DEFERRED : OperatorBundleDecision::REVIEW;
            $this->projectOperatorBundlePeers($proposal, $run['id'], $reason);
            if (($details['operatorBundleProposal'] ?? null) !== $proposal['id'] || $run['reason'] !== $reason) {
                $this->holdBundleRun($run, $details, $proposal['id'], $reason);
            }
            if (!$proposal['ready'] || $reason === OperatorBundleDecision::DEFERRED) return null;
            return ['job'=>$run['id'], 'state'=>'waiting','reason'=>$reason,'operatorBundle'=>$proposal['id']];
        });
        return isset($result['operatorBundle']) ? $this->assessOperatorBundle($result, idle: true) : $result;
    }

    private function assessOperatorBundle(array $result, bool $idle = false): ?array
    {
        $id = $result['operatorBundle'];
        unset($result['operatorBundle']);
        $before = $this->bundleDecisions->get($id);
        $this->bundleAssessment?->assess($id);
        $proposal = $this->bundleDecisions->get($id);
        if ($proposal !== null && $this->bundleDecisions->canAutoApply($proposal)) {
            try {
                $lead = $this->decideOperatorBundle($id, $proposal['revision'], 'bundle', array_keys($proposal['members']), automatic: true);
                return ['job'=>$lead,'state'=>'running'];
            } catch (\Throwable $error) {
                // A failed preview or concurrent change leaves the proposal available for Studio.
                $issue = 'bundle_proof';
                if (!$error instanceof \DomainException) {
                    $issue = 'failed';
                    $this->failures?->record('Automatic operator bundle failed', $error);
                }
                $this->db->executeStatement("UPDATE disclosure_bundle_proposal SET assessment_issue=?,revision=revision+1
                    WHERE id=? AND revision=? AND status='assessed'", [$issue, $id, $proposal['revision']]);
                return $result;
            }
        }
        return $idle && $before === $proposal ? null : $result;
    }

    private function mailboxFollowUpVersions(string $id, string $previous): array
    {
        $runs = $this->runVersions([$id, $previous]);
        $row = array_column($runs, null, 'id')[$id] ?? null;
        return [$runs, $row === null ? [] : $this->contactBundleProtection([self::decode($row)], includeTransferredReferences: true)];
    }

    private function applyMailboxFollowUp(string $id, array $target, array $group): int
    {
        $run = $this->runById($id);
        $previous = $this->runById($target['previous']);
        if (!$run || !$previous || self::revision($run) !== $target['revision']
            || self::revision($previous) !== $target['previousRevision'] || $this->grouping->sent($run)
            || !$this->grouping->sent($previous)
            || !$this->groupMatch($run + ['hostname'=>$group['runs'][$id]], $previous + ['hostname'=>$group['sent'][$target['previous']]], followUp: true)) return 0;
        $this->guard->release($id, 'follow_up_contact');
        $this->update($run, ['state'=>'blocked','reason'=>'follow_up_contact'], ['followUpOf'=>$previous['id']] + $run['details']);
        return 1;
    }

    private function mailboxVersions(string $id, array $group): array
    {
        $entries = [$id=>$group] + $group['sources'];
        $runs = $this->runVersions(array_keys($entries));
        $decoded = array_map(self::decode(...), $runs);
        $eligible = $ids = [];
        foreach ($decoded as $run) {
            $finding = $run['finding_id'];
            $details = $run['details'];
            foreach (self::contactBundleCases($run, includeTransferredReferences: true) as $case) {
                $ids[$case] = true;
                $ownRound = $case === $finding ? ($details['round'] ?? null) : null;
                $ownDraft = $case === $finding ? ($group['drafts'][$run['id']]['attemptId'] ?? null) : ($details['supersededDrafts'][$case]['attemptId'] ?? null);
                $eligible[$run['id']][$case] = ContactWorklist::openForFirstContact($this->db, $case, $ownRound, $ownDraft);
            }
        }
        $restorations = [];
        foreach ($group['standalone'] as $finding => $case) {
            $restorations[$finding] = $this->db->fetchAssociative('SELECT rowid AS scan_id,* FROM disclosure_stage_run WHERE finding_id=? AND basis=?',
                [$finding, $case['basis']]);
        }
        $protection = $this->contactBundleProtection($decoded, includeTransferredReferences: true);
        $cases = $this->caseVersions(array_keys($ids));
        $latest = $this->latestRunRows(array_keys($ids));
        $platform = DisclosureGrouping::platformStatus($this->db, array_column($cases, 'hostname'));
        $scopes = [];
        if ($group['platform'] === null) {
            foreach ($cases as $case) $scopes[] = $this->grouping->scope($case['hostname'], $case['id']);
        }
        $tenantLimit = $group['platform'] === null ? null : $this->settings->platformBundleTenants();
        $claims = $this->guard->claimVersionsForRuns(array_keys($entries));
        return compact('runs', 'cases', 'latest', 'eligible', 'platform', 'scopes', 'tenantLimit', 'claims', 'protection', 'restorations');
    }

    private function applyMailboxGroup(string $id, array $group, array $expected, bool $hold = false): int
    {
        $versions = $this->mailboxVersions($id, $group);
        if ($versions !== $expected) return 0;
        if ($hold && $this->heldMailboxProtection($group, $versions) !== null) return 0;
        $runs = array_column($versions['runs'], null, 'id');
        $sources = $drafts = [];
        $manual = $group['manual'] ?? null;
        foreach ([$id=>$group] + $group['sources'] as $runId => $entry) {
            $run = self::decode($runs[$runId]) + ['hostname'=>$entry['host']];
            if (!self::ownsContactCases($run, $versions['protection'], includeTransferredReferences: true)
                || $this->grouping->sent($run) || !$this->canGroup($run, !empty($run['details']['pilotSql']), true)) return 0;
            if (isset($group['drafts'][$runId])) {
                $draft = $this->bundleDraft($run);
                if ($draft !== $group['drafts'][$runId]) return 0;
                $drafts[$runId] = $draft;
            }
            if ($runId === $id) $lead = $run;
            else {
                if ($manual !== null) $run['details']['manualBundleGmail'] = true;
                $sources[$runId] = $run;
            }
        }
        // A decision may have been recorded after an automatic mailbox preview.
        $combined = $lead;
        foreach ($sources as $sourceId => $source) {
            if (!$this->automaticOperatorMergeAllowed($combined, $source, $group['platform'], $manual !== null)) return 0;
            $combined['details'] = $this->mergeMembership($combined, $source, $group['sources'][$sourceId]['plan'], $combined['details']);
        }
        $details = $lead['details'];
        $target = max([$lead['target'], ...array_column($sources, 'target')]);
        if ($manual !== null) {
            $lead['history'][] = array_intersect_key($lead, array_flip(['stage', 'state', 'target', 'reason']))
                + ['at'=>time(), 'event'=>'manual_mailbox_bundle', 'manualBundle'=>$manual];
            $details['manualBundleGmail'] = true;
            $details['gmail'] = 'batch';
            $details['manualBundle'] = $manual;
            unset($details['gmailApproved'], $details['reviewDecision']);
            if (isset($group['platformResearch'])) {
                $checkedAt = new \DateTimeImmutable();
                $details['platform'] = $group['platform'];
                $details['platformResearch'] = $group['platformResearch'] + ['expires'=>$checkedAt->modify('+7 days')->format(DATE_ATOM)];
                $details['platformResearchFetchedAt'] = $checkedAt->format(DATE_ATOM);
                unset($details['recipientMx']);
            }
            if (isset($manual['leadRecipientProof'])) {
                $proof = $manual['leadRecipientProof'];
                $finding = $this->findings->find($lead['finding_id']);
                $this->contacts->save($finding, ['mode'=>'suggestion','revision'=>'none','attempt_id'=>$proof['attempt'],
                    'contact_index'=>(string) $proof['index'], 'confirm_foreign_source'=>'1'], automatic: !empty($manual['operatorAutomatic']));
            }
            foreach ($manual['evidence'] as $host => $proof) {
                if ($proof['type'] !== 'mailbox' || $proof['member']['revision'] !== null) continue;
                $member = $this->findings->find($manual['participants'][$host]['finding']);
                $this->contacts->save($member, ['mode'=>'suggestion', 'revision'=>'none', 'attempt_id'=>$proof['member']['attempt'],
                    'contact_index'=>(string)$proof['member']['index']], automatic: !empty($manual['operatorAutomatic']));
            }
        }
        $changedMembership = isset($manual['bundleNote']) || isset($manual['bundleSequence'])
            || $group['convert'] || $group['initial']['members'] !== ($details['members'] ?? [])
            || $group['initial']['evidenceLead'] !== ($details['evidenceLead'] ?? null)
            || (bool)array_filter($group['sources'], static fn (array $source): bool => $source['plan']['action'] !== 'duplicate_finding');
        $attempt = null;
        if ($changedMembership && isset($drafts[$id])) {
            $gmail = ($this->gmail)();
            $attempt = $gmail->replacementSource($lead['finding_id'], self::gmailAttemptId($lead));
            if (!$attempt) return 0;
        }
        $removed = array_diff_key($details['members'] ?? [], $group['initial']['members']);
        $details = $this->withCanonicalCases($details, $group['initial']);
        $details = $this->inheritMemberRejections($details, array_intersect_key($details['members'], array_flip($group['initial']['restored'])));
        $details = $this->shareBundleContact($lead, $details, $group['initial']['restored']);
        if ($removed) $this->guard->releaseRemovedMembers($lead, $details, $lead['hostname']);
        foreach ($group['sources'] as $sourceId => $source) {
            $details = $this->applyMerge($lead, $sources[$sourceId], $source['plan'], $drafts, $details);
        }
        $restored = [];
        foreach ($group['standalone'] as $finding => $case) {
            $source = $sources[$case['source']] ?? $lead;
            $restored += [$finding=>true] + $case['duplicates'];
            $this->restoreAtContactChoice($finding, $case, $source);
        }
        if ($restored) {
            $details['duplicates'] = array_diff_key($details['duplicates'], $restored);
            foreach ($sources as $sourceRun) {
                $sourceRun = $this->runById($sourceRun['id']);
                $sourceDetails = $sourceRun['details'];
                if (!array_intersect_key($sourceDetails['duplicates'] ?? [], $restored)) continue;
                $sourceDetails['duplicates'] = array_diff_key($sourceDetails['duplicates'], $restored);
                $this->update($sourceRun, [], $sourceDetails);
            }
        }
        if ($group['convert']) {
            $details['platform'] = $group['platform'];
            $details['gmail'] = 'batch';
            unset($details['contactRevision'], $details['output'], $details['contactChoice']);
        }
        if ($hold) {
            $this->holdMailboxGroup($lead, $group, $details, $target);
        } elseif (!$changedMembership) {
            $this->update($lead, [], $details);
        } elseif ($attempt !== null) {
            $this->replaceBundleDraft($lead, $details, $gmail, $attempt, $group['convert'] ? 1 : 3, $manual === null ? 4 : $target,
                markReplacing: $manual === null);
        } elseif ($group['convert']) {
            $this->redraftBundle($lead, $details, $target, 1);
        } elseif ($manual !== null && $lead['stage'] >= 3) {
            $this->redraftBundle($lead, $details, $target, $this->grouping->mailbox($lead['finding_id']) === null ? 2 : 3);
        } elseif ($lead['stage'] >= 3 && ($group['platform'] !== null || $this->grouping->mailbox($lead['finding_id']) !== null)) {
            $details['gmail'] = 'batch';
            $this->redraftBundle($lead, $details, in_array($lead['reason'], ['gmail_ready','deferred'], true) ? 5 : $target);
        } else {
            $this->update($lead, ['target'=>$target] + ($lead['state'] === 'done' && $target > $lead['stage']
                ? ['stage'=>self::stageAfterDone($lead),'state'=>'running','reason'=>null] : []), $details);
        }
        return 1;
    }

    private function holdMailboxGroup(array $lead, array $group, array $details, int $target): void
    {
        $stage = $lead['stage'];
        if ($group['convert'] || $stage >= 3) {
            $details = $this->discardBundleText($lead, $details);
            $stage = $group['convert'] ? 1 : 2;
            if ($stage === 2 && ($group['platform'] !== null || $this->grouping->mailbox($lead['finding_id']) !== null)) {
                $stage = 3;
                $details['gmail'] = 'batch';
            }
        } elseif ($lead['state'] === 'done' && $target > $stage) {
            $stage = self::stageAfterDone($lead);
        }
        unset($details['gmailApproved'], $details['deferred'], $details['deferredFor']);
        $this->update($lead, ['stage'=>$stage,'target'=>$target,'state'=>'waiting','reason'=>'held'], $details);
    }

    public function restoreAtContactChoice(string $finding, array $case, array $source, ?string $deferredReason = null): string
    {
        $previous = $this->db->fetchOne('SELECT id FROM disclosure_stage_run WHERE finding_id=? AND basis=?', [$finding, $case['basis']]);
        $id = $previous ?: (string)Uuid::v7();
        $run = $previous ? $this->runById($id) : null;
        $policy = $deferredReason !== null ? ($run ?? $source) : $source;
        $details = array_intersect_key($policy['details'], array_flip(['hunter','web','gmail','language','profile','ruleCatalog',
            'rule','ruleRevision','budgetId','cribrumAi','pilotSql','pilotGroup']));
        if ($run !== null) {
            $details += array_intersect_key($run['details'], ['externalFix'=>true, 'externalFixHistory'=>true]);
        } else {
            $details = self::inheritExternalRejections($details, $source);
        }
        $details += ['snapshot'=>$case['snapshot'], 'coverage'=>'unchecked', 'restoredFrom'=>$source['id']];
        foreach ($case['duplicates'] as $duplicate => $basis) {
            $details['duplicates'][$duplicate] = ['runId'=>$id, 'findingId'=>$finding, 'basis'=>$basis];
        }
        $changes = ['stage'=>2,'target'=>max(2, $policy['target']),'state'=>'waiting','reason'=>'contact_decision'];
        $audit = [];
        if ($deferredReason !== null) {
            $details['deferred'] = ['state'=>'waiting','reason'=>'contact_decision'];
            $changes['reason'] = 'deferred';
            $audit = ['operation'=>'unbundle', 'adminReason'=>$deferredReason];
        }
        if ($previous) {
            // Current ownership follows rowid. Reactivating an older case revision must take precedence over its old aliases.
            $this->db->executeStatement('UPDATE disclosure_stage_run SET rowid=(SELECT MAX(rowid)+1 FROM disclosure_stage_run) WHERE id=?', [$id]);
            $this->update($run, $changes, $details, audit: $audit);
        } else {
            $this->db->insert('disclosure_stage_run', $changes + [
                'id'=>$id, 'finding_id'=>$finding, 'basis'=>$case['basis'], 'details'=>ReportRoundCatalog::json($details),
                'history'=>ReportRoundCatalog::json([$changes + ['at'=>time()] + $audit]), 'updated_at'=>time(),
            ]);
        }
        return $id;
    }

    private function replaceBundleDraft(array $run, array $details, GmailDraftService $gmail, array $attempt, int $stage = 3, int $target = 4,
        ?string $reason = null, bool $markReplacing = true, array $audit = []): array
    {
        if ($markReplacing) $gmail->markReplacing($attempt);
        $replacementReason = $reason ?? (self::replacing($run) ? ($details['replaceOf']['reason'] ?? null) : null);
        if (isset($details['replaceOf'])) $details['replaceHistory'][] = $details['replaceOf'];
        $details['replaceOf'] = self::replacementBinding($attempt) + [
            'at'=>time(),'gmailDispatch'=>$details['gmailDispatch'] ?? $details['replaceOf']['gmailDispatch'] ?? null,
        ];
        if ($replacementReason !== null) $details['replaceOf']['reason'] = $replacementReason;
        unset($details['gmailDispatch'], $details['gmailReceipt'], $details['draftCheckAt'], $details['feedback']);
        return $this->redraftBundle($run, $details, $target, $stage, $reason, $audit);
    }

    private function limit(string $key): int
    {
        [$default, $min, $max] = SettingsService::STAGE_COSTS[$key];
        return max($min, min($max, $this->settings->getInt('stages.'.$key, $default)));
    }

    public static function revision(array $run): string
    {
        return hash('sha256', ReportRoundCatalog::json([
            $run['id'], $run['stage'], $run['target'], $run['state'], $run['reason'], $run['history'], $run['details'],
        ]));
    }

    public static function awaitsContact(array $run): bool
    {
        return ($run['stage'] === 1 && $run['state'] === 'done')
            || ($run['stage'] === 2 && in_array($run['reason'], ['contact_decision', 'bundle_contact',
                'route_contact_choice', 'contact_choice_cost'], true));
    }

    private static function stageAfterDone(array $run): int
    {
        // A completed email decision goes through the live recipient check before it can enter stage 3.
        return $run['stage'] === 2 && ($run['details']['output'] ?? null) === 'email' ? 2 : $run['stage'] + 1;
    }

    public static function actions(array $run): array
    {
        if (isset($run['details']['gmailDispatch']) || ($run['stage'] === 5 && $run['state'] === 'done')
            || in_array($run['reason'], ['draft_removed', 'draft_sent', 'gmail_changed_by_user', self::AUTO_MUTATIONS_DISABLED], true)) {
            return [];
        }
        return match ($run['reason']) {
            'deferred' => ['resume'],
            'replace_ready' => isset($run['details']['deleteRequest']) || (isset($run['details']['replaceRequest'])
                && (int)($run['updated_at'] ?? 0) + self::GMAIL_DISPATCH_WINDOW > time()) ? [] : ['defer'],
            OperatorBundleDecision::REVIEW, OperatorBundleDecision::DEFERRED => [],
            'gmail_ready' => self::externalFixOpen($run) ? ['defer'] : ['gmail', 'defer'],
            'external_fix_open' => $run['stage'] === 5 ? ['defer'] : ['advance', 'defer'],
            'duplicate_finding', 'merged_into', 'no_contact', 'not_reproducible' => [],
            'duplicate', 'legacy_protected', 'operator_contacted', 'follow_up_contact', 'stale', 'form_only', DisclosurePilotSql::NO_EVIDENCE => ['defer'],
            default => $run['state'] === 'running' ? ['advance', 'hold', 'defer'] : ['advance', 'defer'],
        };
    }

    private static function replacing(array $run): bool
    {
        return isset($run['details']['replaceOf']) && !isset($run['details']['gmailDispatch']);
    }

    private static function gmailAttemptId(array $run): string
    {
        return $run['details']['gmailAttemptId'] ?? $run['id'];
    }

    private function actionRun(string $id, ?string $revision): array
    {
        $run = $this->current($id) ?? throw new \DomainException('case_missing');
        if ($revision !== null && ($run['finding_id'] !== $id || !hash_equals(self::revision($run), $revision))) {
            throw new \DomainException('run_changed');
        }
        return $run;
    }

    public function resolveOperatorRun(string $host, ?string $case): array
    {
        if ($case === null) {
            $runs = $this->select(['hosts'=>[$host]]);
            if (count($runs) > 1) throw new \DomainException('case_required');
            $run = $runs[0] ?? throw new \DomainException('case_missing');
            $owner = $this->current($run['finding_id']);
            if (($owner['id'] ?? null) !== $run['id'] || $owner['reason'] !== $run['reason']) throw new \DomainException('run_changed');
            return $owner;
        }
        $run = $this->current($case) ?? throw new \DomainException('case_missing');
        $lead = $run['finding_id'];
        if ($case !== $lead && !isset($run['details']['members'][$case])) throw new \DomainException('run_changed');
        $owner = $this->current($lead);
        if (($owner['id'] ?? null) !== $run['id'] || $owner['reason'] !== $run['reason']) throw new \DomainException('run_changed');
        $hosts = $this->db->fetchFirstColumn("SELECT lower(rtrim(d.hostname,'.')) FROM finding f
            JOIN domain d ON d.id=f.domain_id WHERE f.id IN (?,?)", [$lead, $case]);
        if (!in_array($host, $hosts, true)) throw new \DomainException('case_missing');
        return $run;
    }

    public function restoreContactDecision(string $runId, bool $dryRun): void
    {
        if (!$this->available()) throw new \DomainException('Disclosure stages are unavailable.');

        $restore = function () use ($runId, $dryRun): void {
            $run = $this->runById($runId) ?? throw new \DomainException('No disclosure stage run has that ID.');
            if ($run['state'] !== 'blocked' || $run['reason'] !== 'step_unavailable') {
                throw new \DomainException(sprintf(
                    'Expected blocked/step_unavailable. The run is %s/%s.',
                    $run['state'], $run['reason'] ?? 'none',
                ));
            }
            if ($run['target'] < 2) throw new \DomainException('The target stage must be at least 2.');
            $details = $run['details'];
            foreach ([$run['finding_id'], ...array_keys($details['members'] ?? [])] as $findingId) {
                if (!$this->worklist->contains($findingId)) {
                    throw new \DomainException(sprintf('Finding %s is no longer in the contact worklist.', $findingId));
                }
            }
            $finding = $this->findings->find($run['finding_id']) ?? throw new \DomainException('The finding no longer exists.');
            $route = ContactRouteService::requireCurrentSelection($this->contacts->state($finding))['selected'];
            // Inherited manual copies keep origin=manual; their freshness still depends on the source route.
            if (($route['provenance']['source_current'] ?? true) !== true) {
                throw new \DomainException('The selected route is no longer current.');
            }
            if ($dryRun) return;

            // Bind the checkpoint to the selected route without carrying over a scheduled DNS retry.
            $details['contactChoice'] = ['revision'=>$route['revision'], 'lockedRouteRevision'=>$route['revision']];
            $this->update($run, ['stage'=>2, 'state'=>'waiting', 'reason'=>'contact_decision'], $details,
                audit: ['operation'=>'restore_contact_decision', 'previousReason'=>$run['reason']]);
        };

        if ($dryRun) {
            SqliteConnection::readTransactional($this->db, $restore);
        } else {
            $this->write($restore);
        }
    }

    public function editOperatorRun(string $host, ?string $case, string $operation, array $parameters, ?string $expected = null): array
    {
        if (!$this->available()) throw new \DomainException('unavailable');
        if ($operation === 'add_finding') return $this->addOperatorFinding($host, $case, $parameters['finding'], $expected);
        if ($operation === 'set_language' && (!in_array($parameters['language'] ?? null, EmailPreparationService::LANGUAGES, true)
            || !in_array($parameters['reason'] ?? null, ['seat', 'imprint', 'correspondence'], true)
            || ContactSourceEvidence::host($parameters['evidenceUrl'] ?? null) === null || strlen($parameters['evidenceUrl']) > 2048)) {
            throw new \InvalidArgumentException('Invalid language or evidence.');
        }

        $prepare = function () use ($host, $case, $operation, $parameters, $expected): array {
            $run = $this->resolveOperatorRun($host, $case);
            $lead = $run['finding_id'];
            $case ??= $lead;
            $revision = self::revision($run);
            if ($expected !== null && !str_starts_with($expected, $revision.':')) {
                throw new \DomainException('run_changed');
            }
            $this->assertOperatorRunEditable($run, $operation, $case);
            $details = $run['details'];
            $changes = match ($operation) {
                'confirm_foreign_source' => [],
                'reopen_contact' => ['stage'=>2, 'state'=>'waiting', 'reason'=>'contact_decision'],
                'set_language' => ['stage'=>3, 'state'=>'running', 'reason'=>null],
                default => throw new \InvalidArgumentException('Unknown run edit.'),
            };
            $plan = ['host'=>$host, 'run_id'=>$run['id'], 'case'=>$case]
                + array_intersect_key($changes + $run, ['stage'=>true, 'target'=>true, 'state'=>true, 'reason'=>true]);
            $audit = ['operation'=>$operation, 'case'=>$case, 'previousRevision'=>$revision, 'previousStage'=>$run['stage']];
            $evidence = null;
            if ($operation === 'confirm_foreign_source') {
                [$foreignPlan, $evidence] = $this->foreignSourcePlan($run, $case, $expected !== null);
                $plan += $foreignPlan;
                $audit += ['routeRevision'=>$plan['route_revision'], 'channel'=>$plan['channel'], 'address'=>$plan['address'], 'sources'=>$plan['sources']];
            } elseif ($operation === 'reopen_contact') {
                $plan['route_revision'] = $this->contacts->state($this->findings->find($lead))['revision'];
                $audit['routeRevision'] = $plan['route_revision'];
            } elseif ($operation === 'set_language') {
                $plan += ['language'=>$parameters['language'], 'evidence_url'=>$parameters['evidenceUrl'], 'evidence_reason'=>$parameters['reason']];
                $audit += ['languageOverride'=>$parameters];
            }
            $proofBinding = $evidence['binding'] ?? null;
            $previewRevision = $revision.':'.hash('sha256', ReportRoundCatalog::json([$operation, $plan, $proofBinding]));
            if ($expected !== null && !hash_equals($previewRevision, $expected)) throw new \DomainException('run_changed');
            return ['plan'=>$plan + ['revision'=>$previewRevision], 'run'=>$run, 'changes'=>$changes, 'audit'=>$audit,
                'contact'=>$evidence['contact'] ?? null, 'proofBinding'=>$proofBinding];
        };

        $apply = function (array $edit) use ($operation, $parameters): array {
            ['plan'=>$plan, 'run'=>$run, 'changes'=>$changes, 'audit'=>$audit, 'proofBinding'=>$proofBinding] = $edit;
            $details = $run['details'];
            if ($operation === 'confirm_foreign_source') {
                $this->contacts->confirmForeignSource($plan['case'], $plan['route_revision'], $proofBinding);
            } else {
                if (isset($details['round'])) $this->reopenBoundObjection($run, $details);
                $details = $this->discardBundleText($run, $details, contactChanged: $operation === 'reopen_contact');
                unset($details['deferred'], $details['deferredFor'], $details['sameFamily'], $details['reviewDecision'],
                    $details['reviewNote'], $details['lintReviewHash'], $details['lint'], $details['lintDryRun'],
                    $details['pilotRetries']['writer_failed'], $details['error']);
                if ($operation === 'reopen_contact') {
                    $details['contactChoice'] = ['lockedRouteRevision'=>$plan['route_revision']];
                    $details['contactChanged'] = true;
                    unset($details['output'], $details['contactRevision'], $details['recipientMx']);
                } else {
                    $details['language'] = $parameters['language'];
                    $details['languageOverride'] = $parameters;
                    unset($details['contactChoice']);
                }
            }
            $details['operatorEdits'][] = $audit + ['at'=>time()];
            $this->update($run, $changes, $details, audit: $audit);
            $plan['revision'] = self::revision($this->runById($run['id']));
            return $plan;
        };

        if ($expected === null) {
            return SqliteConnection::readTransactional($this->db, fn (): array => $prepare()['plan']);
        }
        return $operation === 'confirm_foreign_source' ? $this->applyContactChoice($prepare, $apply)
            : $this->write(fn (): array => $apply($prepare()));
    }

    private function addOperatorFinding(string $host, ?string $case, string $id, ?string $expected): array
    {
        $prepare = function () use ($host, $case, $id): array {
            $lead = $this->resolveOperatorRun($host, $case);
            $finding = $this->findings->find($id);
            $basis = $finding instanceof Finding ? $this->basis($finding, !empty($lead['details']['pilotSql'])) : null;
            if ($basis === null || $basis['domain'] !== $host || !$this->db->fetchOne(
                'SELECT 1 FROM finding f WHERE f.id=? AND '.ContactWorklist::boardVerifiedSql($this->db), [$id])) {
                throw new \DomainException('finding_not_verified');
            }
            $source = $this->current($id);
            if ($source !== null && ($source['id'] === $lead['id'] || $source['finding_id'] !== $id
                || $source['stage'] >= 3 || !empty($source['details']['members']) || !empty($source['details']['duplicates']))) {
                throw new \DomainException('run_changed');
            }
            if ($source !== null) $this->assertUndispatched($source);
            $this->assertFirstContactEditable($id, null);
            $attempt = null;
            $ownAttempt = null;
            if ($lead['stage'] === 5 && $lead['state'] === 'done' && $lead['reason'] === null) {
                $attempt = $this->filedReplacementSource($lead);
                $ownAttempt = $attempt['attempt_id'] ?? throw new \DomainException('draft_not_verified');
            }
            if (!$this->canGroup($lead, !empty($lead['details']['pilotSql']), $attempt !== null)
                || !$this->groupLeadCurrent($lead, $ownAttempt) || self::awaitsRestoredContact($lead)
                || in_array($lead['reason'], [...OperatorBundleDecision::HOLDS, 'deferred'], true)
                || $this->budgets?->queueBlocked($lead['details']['budgetId'] ?? null)) {
                throw new \DomainException('run_changed');
            }
            if ($lead['stage'] === 5 && $attempt === null && $lead['reason'] !== 'gmail_ready') {
                throw new \DomainException('stage_not_editable');
            }
            $this->assertUndispatched($lead, $ownAttempt);
            if (isset($lead['details']['round']) && $this->db->fetchOne("SELECT 1 FROM ai_text_job
                WHERE round_id=? AND state IN ('running','unknown','timeout_unknown','timeout')", [$lead['details']['round']])) {
                throw new \DomainException('dispatch_open');
            }
            foreach ($this->operatorEditBundleCases($lead['id']) as $member) {
                $isLead = $member === $lead['finding_id'];
                $this->assertFirstContactEditable($member, $isLead ? ($lead['details']['round'] ?? null) : null, $isLead ? $ownAttempt : null);
            }
            $status = $this->runPlatformStatus($lead, $host);
            $contact = $this->contacts->state($finding);
            $leadContact = $this->contacts->state($this->findings->find($lead['finding_id']));
            if ($status['hold'] !== null || $status['platform'] !== ($lead['details']['platform'] ?? null)
                || ($status['platform'] !== null && !$this->fitsPlatformBundle($lead + ['hostname'=>$host],
                    ['scopes'=>[['host'=>$host]]], $status['platform']))
                || ($contact['selected'] && ($contact['selected']['channel'] !== 'email'
                    || strcasecmp($contact['selected']['destination'], $leadContact['selected']['destination'] ?? '') !== 0))) {
                throw new \DomainException('contact_changed');
            }
            $members = $lead['details']['members'] ?? [];
            if ($status['platform'] === null && count($members) >= ContactBoardBatch::LIMIT - 1) {
                throw new \DomainException('bundle_full');
            }
            $group = $this->canonicalCases($lead, $members + [$id=>$basis['hash']]);
            if (!isset($group['members'][$id]) || array_diff_key($members, $group['members'])) {
                throw new \DomainException('duplicate_finding');
            }
            return [$lead, $source, $finding, $group, $attempt, $contact['revision'], $leadContact['revision']];
        };
        $edit = function () use ($prepare, $host, $id, $expected): array {
            [$lead, $source, $finding, $group, $attempt, $contact, $leadContact] = $prepare();
            $revision = self::revision($lead).':'.hash('sha256', ReportRoundCatalog::json([
                $source === null ? null : self::revision($source), $group, $attempt['receipt_revision'] ?? null, $contact, $leadContact,
            ]));
            if ($expected !== null) {
                if (!hash_equals($revision, $expected)) throw new \DomainException('run_changed');
                if (!$this->worklist->add($id)) throw new \DomainException('first_contact_unavailable');
                $details = $this->withCanonicalCases($lead['details'], $group);
                $details['sharedContact'][$id] = true;
                if ($lead['stage'] < 3 && $this->grouping->mailbox($lead['finding_id']) === null && $this->grouping->mailbox($id) === null) {
                    $details['preChoiceMembers'][$id] = true;
                }
                if ($source !== null) {
                    $this->update($source, ['state'=>'blocked', 'reason'=>'merged_into'],
                        ['mergedInto'=>self::groupReference($lead)] + $source['details']);
                    $this->guard->release($source['id'], 'merged_into');
                }
                if ($lead['stage'] >= 3) $this->inheritBundleContact($lead, $finding, true);
                $audit = ['operation'=>'add_finding', 'member'=>$id, 'previousRevision'=>self::revision($lead)];
                if ($attempt !== null) {
                    $details['manualBundleGmail'] = true;
                    $this->replaceBundleDraft($lead, $details, ($this->gmail)(), $attempt, audit: $audit);
                } elseif ($lead['stage'] >= 3) {
                    $this->redraftBundle($lead, $details, $lead['target'], audit: $audit);
                } else {
                    $this->update($lead, [], $details, audit: $audit);
                }
            }
            return ['host'=>$host, 'run_id'=>$lead['id'], 'finding_id'=>$id, 'revision'=>$revision,
                'action'=>$attempt !== null ? 'replace_draft' : ($lead['stage'] >= 3 ? 'redraft' : 'member')];
        };
        return $expected === null ? SqliteConnection::readTransactional($this->db, $edit) : $this->write($edit);
    }

    private function foreignSourcePlan(array $run, string $case, bool $applying): array
    {
        if (isset($run['details']['platform'])) throw new \DomainException('platform_contact');
        $finding = $this->findings->find($case);
        $route = $this->contacts->state($finding)['selected'] ?? throw new \DomainException($applying ? 'run_changed' : 'no_route');
        if ($case === $run['finding_id'] && ($run['details']['contactRevision'] ?? $route['revision']) !== $route['revision']) {
            throw new \DomainException('run_changed');
        }
        $evidence = $this->foreignSourceEvidence($run, $finding, $route);
        $binding = $route['provenance']['foreign_source_confirmation'] ?? null;
        if (($route['provenance']['foreign_own_contact_confirmed'] ?? false) === true
            && ($binding === null ? ($route['provenance']['manual_confirmation'] ?? false) === true
                : $binding === ($evidence['binding'] ?? null))) {
            throw new \DomainException($applying ? 'run_changed' : 'already_confirmed');
        }
        if ($evidence === null) throw new \DomainException($applying ? 'run_changed' : 'foreign_source_missing');
        return [['channel'=>$route['channel'], 'address'=>$route['destination'], 'route_revision'=>$route['revision'],
            'sources'=>$evidence['sources']], $evidence];
    }

    private function foreignSourceEvidence(array $run, Finding $finding, array $route): ?array
    {
        $owner = $route['provenance']['bundle_source'][0] ?? $finding->getId();
        if ($owner !== $run['finding_id'] && !isset($run['details']['members'][$owner])) return null;
        if (($this->current($owner)['id'] ?? null) !== $run['id']) return null;
        $proofOwner = $owner === $finding->getId() ? $finding : $this->findings->find($owner);
        return $proofOwner instanceof Finding ? $this->contacts->foreignSourceEvidence($run, $proofOwner, $route) : null;
    }

    private function operatorEditBundleCases(string $runId): array
    {
        return $this->db->fetchFirstColumn("WITH RECURSIVE related(id,finding_id,details) AS (
            SELECT id,finding_id,details FROM disclosure_stage_run WHERE id=?
            UNION
            SELECT r.id,r.finding_id,r.details FROM disclosure_stage_run r JOIN related b ON
                (r.reason='merged_into' AND json_extract(r.details,'$.mergedInto.runId')=b.id)
                OR (r.reason='duplicate_finding' AND json_extract(r.details,'$.duplicateOf.runId')=b.id)
        )
        SELECT finding_id FROM related
        UNION SELECT j.key FROM related,json_each(related.details,'$.members') j
        UNION SELECT j.key FROM related,json_each(related.details,'$.duplicates') j", [$runId]);
    }

    public function assertUndispatched(array $run, ?string $ownAttempt = null): void
    {
        $details = $run['details'];
        $cases = $this->operatorEditBundleCases($run['id']);
        if ($this->grouping->sent($run, $cases) || $this->guard->contactedCases($cases, strictTracking: true)) {
            throw new \DomainException('draft_sent');
        }
        if (isset($details['replaceRequest']) || isset($details['deleteRequest']) || !empty($details['supersededDrafts'])
            || ($ownAttempt === null && (isset($details['gmailDispatch']) || isset($details['gmailReceipt']) || isset($details['replaceOf'])))) {
            throw new \DomainException('draft_bound');
        }
        foreach ($details as $key => $value) {
            if ($key === 'gmailDispatch' && $ownAttempt !== null) continue;
            if (is_string($key) && str_ends_with($key, 'Dispatch') && $value !== null) throw new \DomainException('dispatch_open');
        }
    }

    public function assertFirstContactEditable(string $id, ?string $round, ?string $attempt = null): void
    {
        if (GmailDraftTracking::available($this->db) && $this->db->fetchOne("SELECT 1 FROM gmail_draft_follow_up
            WHERE finding_id=? AND attempt_id IS NOT ? AND status NOT IN ('deleted','deleted_internal') LIMIT 1", [$id, $attempt])) {
            throw new \DomainException('draft_bound');
        }
        if (GmailReceiptSync::available($this->db) && $this->db->fetchOne("SELECT 1 FROM gmail_sync_receipt s
            WHERE s.finding_id=? AND s.status='draft' AND NOT EXISTS (SELECT 1 FROM gmail_draft_attempt a
                WHERE a.attempt_id=? AND a.account=s.account AND a.draft_id=s.draft_id) LIMIT 1", [$id, $attempt])) {
            throw new \DomainException('draft_bound');
        }
        if (!ContactWorklist::openForFirstContact($this->db, $id, $round, $attempt)) {
            throw new \DomainException(ContactWorklist::hasBoundDraft($this->db, $id) ? 'draft_bound' : 'first_contact_unavailable');
        }
    }

    private function assertOperatorRunEditable(array $run, string $operation, string $case): void
    {
        $details = $run['details'];
        $this->assertUndispatched($run);
        $languageConflict = $run['stage'] === 2 && ($details['contactChoice']['issue'] ?? null) === 'contact_language_conflict';
        $closedContact = $operation === 'reopen_contact' && $run['stage'] === 2 && $run['reason'] === 'no_contact';
        $reopenAtGmail = $operation === 'reopen_contact' && $run['stage'] === 5
            && ($run['reason'] === 'gmail_ready' || $run['state'] === 'waiting');
        if (!$closedContact && !$reopenAtGmail && !in_array($run['stage'], [3, 4], true)
            && !($operation === 'set_language' && ($languageConflict || $run['stage'] === 5))) {
            throw new \DomainException('stage_not_editable');
        }
        $operatorCases = $this->operatorEditBundleCases($run['id']);
        if ($reopenAtGmail) {
            $cases = self::contactBundleCases($run, true);
            $gmailCases = array_values(array_unique([...$cases, ...$operatorCases]));
            if ($this->db->fetchOne("SELECT 1 FROM gmail_draft_attempt WHERE finding_id IN (?)
                    AND state<>'deleted_internal' LIMIT 1", [$gmailCases], [ArrayParameterType::STRING])
                || $this->hasGmailDraftReceipt($gmailCases)
                || $this->db->fetchOne("SELECT 1 FROM disclosure_stage_run WHERE finding_id IN (?)
                    AND (json_extract(details,'$.gmailDispatch') IS NOT NULL OR json_extract(details,'$.gmailReceipt') IS NOT NULL
                        OR json_extract(details,'$.replaceRequest') IS NOT NULL OR json_extract(details,'$.deleteRequest') IS NOT NULL)
                    LIMIT 1", [$cases], [ArrayParameterType::STRING])) {
                throw new \DomainException('draft_bound');
            }
        }
        if (in_array($run['reason'], [...OperatorBundleDecision::HOLDS, 'merged_into', 'duplicate_finding',
            'draft_removed', 'gmail_changed_by_user', 'replace_ready', 'not_reproducible', self::AUTO_MUTATIONS_DISABLED], true)) {
            throw new \DomainException('run_changed');
        }
        foreach ($operatorCases as $id) {
            $this->assertFirstContactEditable($id, $id === $run['finding_id'] ? ($details['round'] ?? null) : null);
        }
        $discardsText = $operation !== 'confirm_foreign_source' && (isset($details['round']) || isset($details['writer']));
        if (($operation === 'set_language' || $discardsText) && !$this->worklist->contains($run['finding_id'])) {
            throw new \DomainException('first_contact_unavailable');
        }
        foreach (array_unique([$run['finding_id'], $case]) as $id) {
            $finding = $this->findings->find($id);
            if (!$finding instanceof Finding || !$this->basisCurrent($finding, $this->basis($finding, !empty($details['pilotSql'])),
                $details['members'][$id] ?? $run['basis'])) throw new \DomainException('stale');
        }
        if ($operation === 'set_language') {
            $contact = isset($details['platform']) ? $this->grouping->platformContact($run)
                : $this->contacts->state($this->findings->find($run['finding_id']))['selected'];
            if (!in_array($details['output'] ?? null, ['email', 'form_text'], true) || !isset($details['contactRevision'])
                || ($contact['revision'] ?? null) !== $details['contactRevision']
                || ($contact['provenance']['mailbox_verified'] ?? true) === false) {
                throw new \DomainException('run_changed');
            }
        }
        if ($discardsText) {
            $redraft = $this->pilotRetryPreview('redraft', runId: $run['id'])[$run['id']] ?? null;
            if ($redraft === null) {
                throw new \DomainException($this->budgets?->queueBlocked($details['budgetId'] ?? null) ? 'budget_reached' : 'redraft_unavailable');
            }
            if (!isset($details['round']) || $this->writerRound($run['finding_id'], $redraft['source']['writer']) !== $details['round']) {
                throw new \DomainException('redraft_unavailable');
            }
        }
    }

    /**
     * Whether the CLI may continue this contact decision like Advance on the board: [route revision, null] or [null, reason].
     * Recipient DNS and language blocks always stop it. Without $confirmed (bulk) only a route chosen after the block
     * releases it: contactChoice.lockedRouteRevision, written when the block is raised, must exist and differ from the
     * current route. With $confirmed (operator named the host, like a deliberate Advance) a chosen route suffices.
     */
    public function contactAdvance(array $run, bool $confirmed = false): array
    {
        if ($run['stage'] !== 2 || $run['state'] !== 'waiting' || $run['reason'] !== 'contact_decision') {
            return [null, (string)($run['reason'] ?? $run['state'])];
        }
        $details = $run['details'];
        $issue = $details['contactChoice']['issue'] ?? null;
        if (in_array($issue, [...RecipientDomainCheck::BLOCK_CODES, 'contact_language_conflict'], true)) return [null, $issue];
        foreach ($details as $key => $value) {
            // Any open dispatch (contact, Cribrum, Gmail, platform …) belongs to a worker step; the board does not advance it either.
            if (is_string($key) && str_ends_with($key, 'Dispatch') && $value !== null) return [null, 'dispatch_open'];
        }
        if (isset($details['replaceRequest']) || isset($details['deleteRequest'])) return [null, 'run_changed'];
        $finding = $this->findings->find($run['finding_id']);
        if (!$finding instanceof Finding) return [null, 'case_missing'];
        $route = $this->contacts->state($finding);
        if ($route['selected'] === null) return [null, 'no_route'];
        if ($confirmed) return [$route['revision'], null];
        $locked = $details['contactChoice']['lockedRouteRevision'] ?? null;
        if (!is_string($locked) || $locked === '') return [null, 'locked_route_unknown'];
        return $locked !== $route['revision'] ? [$route['revision'], null] : [null, 'route_unchanged'];
    }

    public function chosenContactRevision(array $run, bool $confirmed = false): ?string
    {
        return $this->contactAdvance($run, $confirmed)[0];
    }

    /** Advance on the board for a contact decision, bound to the previewed run and route revisions. */
    public function advanceChosenContact(string $id, string $revision, string $contactRevision, bool $confirmed = false, ?string $host = null): array
    {
        return $this->changeCurrent($id, 'advance', null, null, $revision,
            contactRevision: $contactRevision, contactConfirmed: $confirmed, contactHost: $host);
    }

    public function chooseContact(string $id, string $revision, array $input): array
    {
        $member = $input['case'] ?? null;
        $selection = ['mode'=>'suggestion'] + array_intersect_key($input,
            array_flip(['revision', 'attempt_id', 'contact_index', 'confirm_foreign_source']));
        $prepare = function () use ($id, $revision, $member, $selection): array {
            [$run, $finding] = $this->contactChoiceContext($id, $revision, $member);
            return ['run'=>$run, 'finding'=>$finding, 'contact'=>$this->contacts->stageSelection($run, $finding, $selection)];
        };
        return $this->applyContactChoice($prepare, function (array $choice, ?array $mx) use ($id, $member, $selection): array {
            ['run'=>$run, 'finding'=>$finding, 'contact'=>$contact] = $choice;
            $this->contacts->save($finding, $selection);
            if (($mx['status'] ?? null) === 'unknown' && $member === $id && $run['stage'] === 2 && !isset($run['details']['platform'])) {
                $this->holdForRecipientMx($run, $finding, $run['details'], $mx, beforeWriter: true);
                $run = $this->current($id);
            }
            return $run + ['chosenContact'=>array_intersect_key($contact, ['channel'=>true, 'destination'=>true])];
        });
    }

    private function applyContactChoice(\Closure $prepare, \Closure $apply): array
    {
        // Resolve DNS before taking the writer lock and revalidate the same contact and evidence under the lock.
        $contact = SqliteConnection::readTransactional($this->db, $prepare)['contact'];
        $mx = $contact['channel'] === 'email' ? ($this->gmail)()->recipientMx($contact['destination'], cache: false) : null;
        return $this->write(function () use ($prepare, $apply, $contact, $mx): array {
            $choice = $prepare();
            if ($choice['contact'] !== $contact) throw new \DomainException('run_changed');
            if (in_array($mx['status'] ?? null, ['mx_missing', 'a_fallback', 'mx_null'], true)) {
                throw new \DomainException('recipient_mx_missing');
            }
            return $apply($choice, $mx);
        });
    }

    private function contactChoiceContext(string $id, string $revision, mixed $member): array
    {
        $run = $this->actionRun($id, $revision);
        if (!self::awaitsContact($run) || isset($run['details']['replaceRequest']) || !is_string($member)
            || !in_array($member, [$id, ...array_keys($run['details']['members'] ?? [])], true)
            || ($this->current($member)['id'] ?? null) !== $run['id']) {
            throw new \DomainException('run_changed');
        }
        $finding = $this->findings->find($member);
        if (!$finding instanceof Finding || !$this->basisCurrent($finding,
            $this->basis($finding, !empty($run['details']['pilotSql'])), $run['details']['members'][$member] ?? $run['basis'])) {
            throw new \DomainException('stale');
        }
        return [$run, $finding];
    }

    public function saveContactRoute(Finding $finding, array $input): void
    {
        if (!$this->available()) {
            $this->contacts->save($finding, $input);
            return;
        }
        $this->write(function () use ($finding, $input): void {
            $run = $this->current($finding->getId());
            if (isset($run['details']['replaceRequest']) || isset($run['details']['deleteRequest'])) throw new \DomainException('run_changed');
            $this->contacts->save($finding, $input);
            if (!$run || $run['finding_id'] !== $finding->getId() || isset($run['details']['gmailDispatch'])) return;
            if (self::awaitsGmailApproval($run)) {
                $this->restartContact($run, $finding, $run['details']);
            } elseif ($run['stage'] === 2 && self::awaitsContact($run)) {
                $this->update($run, ['state'=>'running','reason'=>null]);
            }
        });
    }

    public function overrideContact(string $id, string $revision): void
    {
        $this->write(function () use ($id, $revision): void {
            $run = $this->current($id) ?? throw new \DomainException('case_missing');
            if (!hash_equals(self::revision($run), $revision) || $run['reason'] !== 'operator_contacted'
                || !in_array($id, $this->guard->needsContactOverride($run), true)) {
                throw new \DomainException('run_changed');
            }
            $details = $run['details'];
            $details['contactOverrides'][] = $id;
            $run['history'][] = ['stage'=>$run['stage'], 'state'=>'blocked', 'target'=>$run['target'],
                'reason'=>'contact_overridden', 'case'=>$id, 'at'=>time()];
            $changes = $this->guard->needsContactOverride(array_replace($run, ['details'=>$details]))
                ? [] : ['state'=>'running', 'reason'=>null];
            $this->update($run, $changes, $details);
        });
    }

    public function contactOverrideRevision(string $id): ?string
    {
        if (!$this->available()) return null;
        $run = $this->current($id);
        return ($run['reason'] ?? null) === 'operator_contacted' && in_array($id, $this->guard->needsContactOverride($run), true)
            ? self::revision($run) : null;
    }

    /**
     * Gives a run still before its contact decision a web research budget (micro-USD), never lowering one.
     * Returns the run's new revision, or null when the run cannot take one.
     */
    public static function checkWebBudget(int $microUsd): void
    {
        if ($microUsd < 0 || $microUsd > 1000000) throw new \DomainException('web_budget_invalid');
    }

    public function raiseWebBudget(string $runId, int $microUsd): ?string
    {
        self::checkWebBudget($microUsd);
        return $this->write(function () use ($runId, $microUsd): ?string {
            $row = $this->db->fetchAssociative('SELECT * FROM disclosure_stage_run WHERE id=?', [$runId]);
            $run = $row ? self::decode($row) : null;
            if ($run === null || $run['stage'] > 2 || $run['state'] === 'done' || isset($run['details']['gmailDispatch'])) return null;
            if ((int) ($run['details']['web'] ?? 0) >= $microUsd) return self::revision($run);
            $details = $run['details'];
            $details['web'] = $microUsd;
            $this->update($run, [], $details);
            $row = $this->db->fetchAssociative('SELECT * FROM disclosure_stage_run WHERE id=?', [$runId]);
            return self::revision(self::decode($row));
        });
    }

    public function gmailBatchAccount(): ?string
    {
        $account = ($this->gmail)()->account();
        return filter_var($account, FILTER_VALIDATE_EMAIL) ? $account : null;
    }

    public function change(string $id, string $action, ?int $target = null, ?int $budget = null, ?string $revision = null,
        ?string $expectedAccount = null): array
    {
        if (in_array($action, ['advance', 'resume'], true) && $this->available()) {
            $run = $this->current($id);
            if (($run['finding_id'] ?? null) === $id && in_array($action, self::actions($run), true)
                && ($refreshed = $this->reverifyManualPlatformBundle($run, $revision)) !== null) return $refreshed;
        }
        return $this->changeCurrent($id, $action, $target, $budget, $revision, expectedAccount: $expectedAccount);
    }

    private function reverifyManualPlatformBundle(array $run, ?string $revision): ?array
    {
        $details = $run['details'];
        $manual = $details['manualBundle'] ?? [];
        $platform = $manual['platform'] ?? null;
        $evidence = $manual['evidence'] ?? [];
        if ($platform === null || !$evidence) return null;
        $research = $details['platformResearch'] ?? [];
        $contactCurrent = isset($research['expires']) && ContactRouteService::suggestionCurrent($research);
        if ($contactCurrent && !array_filter($evidence, static fn ($proof): bool =>
            isset($proof['linkedHost']) && ($proof['operatorLinkVerified'] ?? null) !== true)) return null;
        $expected = self::revision($run);
        if (($revision !== null && !hash_equals($expected, $revision))
            || isset($details['replaceRequest']) || isset($details['deleteRequest'])) throw new \DomainException('run_changed');

        $source = $research['source'] ?? null;
        $recipient = $research['contacts'][0]['value'] ?? null;
        if (!is_string($source) || !is_string($recipient)) throw new \DomainException('platform_contact_missing');
        $citations = [];
        foreach ($evidence as $host => $proof) {
            $citations[$host] = $proof['source'] ?? null;
        }
        // Re-fetch the stored citations and the same mailbox before taking the SQLite writer lock.
        try {
            $verified = $this->grouping->verifyManualPlatform($recipient, $source, $citations);
        } catch (\DomainException | \InvalidArgumentException $error) {
            throw new \DomainException('platform_contact_missing', previous: $error);
        }
        if ($verified['domain'] !== $platform) throw new \DomainException('platform_contact_missing');

        return $this->write(function () use ($run, $expected, $details, $verified): array {
            $current = $this->actionRun($run['finding_id'], $expected);
            if ($this->grouping->sent($current)) throw new \DomainException('sent_evidence');
            $checkedAt = new \DateTimeImmutable();
            $details['manualBundle']['evidence'] = $verified['evidence'];
            $details['platformResearch'] = $verified['research'] + ['expires'=>$checkedAt->modify('+7 days')->format(DATE_ATOM)];
            $details['platformResearchFetchedAt'] = $checkedAt->format(DATE_ATOM);
            $finding = $this->findings->find($current['finding_id']) ?? throw new \DomainException('case_missing');
            $status = $this->runPlatformStatus(array_replace($current, ['details'=>$details]), $finding->getDomain()->getHostname());
            if ($status['hold'] !== null) throw new \DomainException($status['hold']);
            unset($details['contactRevision'], $details['output'], $details['contactChoice']);
            $this->redraftBundle($current, $details, $current['target'], 1, audit: ['operation'=>'platform_evidence_reverified']);
            return $this->current($current['finding_id']);
        });
    }

    /** Approve only the current, externally audited version of this Gmail checkpoint. */
    public function approveGmailExact(
        string $host, string $runId, string $contentSha256, int $auditVersion, string $revision, string $routeEvidenceSha256,
    ): array {
        $run = $this->changeCurrent(null, 'gmail', null, null, $revision,
            ['host'=>$host, 'runId'=>$runId, 'contentSha256'=>$contentSha256, 'auditVersion'=>$auditVersion,
                'routeEvidenceSha256'=>$routeEvidenceSha256]);
        $approval = $run['details']['gmailApproved'];
        return [
            'host'=>$approval['host'], 'run_id'=>$run['id'], 'finding_id'=>$run['finding_id'],
            'content_sha256'=>$approval['contentSha256'], 'review_hash'=>$approval['reviewHash'],
            'revision'=>$approval['revision'], 'audit_version'=>$approval['auditVersion'],
            'route_evidence_sha256'=>$approval['routeEvidenceSha256'],
        ];
    }

    public function decideExternalAudit(
        string $host, string $runId, string $contentSha256, int $auditVersion, string $revision, string $routeEvidenceSha256,
        ?string $fixHint, bool $confirmed, array $blockers = [],
    ): array {
        $decide = function () use ($host, $runId, $contentSha256, $auditVersion, $revision, $routeEvidenceSha256, $fixHint, $confirmed, $blockers): array {
            if (!$this->available()) throw new \DomainException('unavailable');
            $run = $this->gmailApprovalRun($host, $runId, $revision);
            $redraftAudit = $run['reason'] === 'external_fix_open' && self::awaitsGmailApproval($run)
                && !isset($run['details']['replaceRequest']);
            if ($fixHint !== null || $redraftAudit) {
                if ($hold = $this->gmailAttemptHold($run)) throw new \DomainException($hold);
                if (($redraftAudit && isset($run['details']['gmailReceipt']))
                    || $this->hasGmailDraftReceipt(self::contactBundleCases($run, true))) {
                    throw new \DomainException('gmail_draft_created');
                }
            }
            $replacementAudit = $fixHint === null && $this->awaitsReplacementAudit($run);
            if (!$redraftAudit && !$replacementAudit && !$this->awaitsReviewDecision($run)) {
                throw new \DomainException('review_not_waiting');
            }
            $details = $run['details'];
            if (self::auditPredatesExternalFix($this->db, self::rejectionRecords($this->db, $run), $details['writer'] ?? null, $auditVersion)) {
                throw new \DomainException('external_fix_open');
            }

            $finding = $this->findings->find($run['finding_id']);
            if (!$finding instanceof Finding) throw new \DomainException('case_missing');
            $platform = $this->runPlatformStatus($run, $finding->getDomain()->getHostname());
            if ($platform['hold'] !== null) throw new \DomainException($platform['hold']);
            if ($platform['platform'] !== ($details['platform'] ?? null)) throw new \DomainException('platform_contact_changed');
            if ($platform['platform'] === null
                && ($this->contacts->state($finding)['selected']['provenance']['mailbox_verified'] ?? true) === false) {
                throw new \DomainException('contact_choice_mailbox_evidence');
            }

            $mode = $this->settings->emailLintMode();
            $draft = $this->auditDraft($run, $finding, $fixHint === null && $mode !== 'off');
            $reviewHash = self::reviewHash($draft);
            $objection = self::reopenRejectedObjection($this->db, $run, $details, self::gmailContentHash($draft), $reviewHash);
            $fix = $details['externalFix'] ?? null;
            self::verifyAuditHashes($draft, $contentSha256, $routeEvidenceSha256);
            // A stage-5 redraft must follow the objection's writer in the same job order used by per-revision audits.
            if ($redraftAudit && !$this->db->fetchOne('SELECT 1 FROM ai_text_job candidate
                JOIN ai_text_job rejected ON rejected.rowid < candidate.rowid WHERE candidate.id=? AND rejected.id=?',
                [$draft['jobId'], $fix['writer'] ?? null])) {
                throw new \DomainException('external_fix_open');
            }
            if ($fixHint === null && $objection === 'rejected_content') throw new \DomainException($objection);
            if ($replacementAudit && isset($details['replaceRequest'])) {
                $intent = ['reviewHash'=>$reviewHash, 'contentSha256'=>($this->gmail)()->replacementContentHash($draft)];
                if ($details['replaceRequest'] !== $intent) throw new \DomainException('replacement_pending');
            }
            $replacing = self::replacing($run);
            if ($fixHint === null) {
                $this->assertNoSecondReviewObjection($details, $finding, $reviewHash, $contentSha256);
                if ($this->lintDraft($details, $mode, $draft, $reviewHash)) throw new \DomainException('review_decision');
                if (!$replacing && ($details['gmail'] ?? null) === 'batch' && !$this->foreignMailboxBacked($finding, $draft, $run)) {
                    throw new \DomainException('foreign_mailbox');
                }
            }
            $mx = $this->emails->recipientMx($draft['recipient'], cache: false);
            if ($mx['code'] !== null) throw new \DomainException($mx['code']);

            $parkFix = $fixHint !== null && self::operatorFixRequired($fixHint, $blockers);
            $changes = match (true) {
                $parkFix => ['stage'=>3, 'target'=>$run['target'], 'state'=>'waiting', 'reason'=>'external_fix_open'],
                $fixHint !== null => ['stage'=>3, 'target'=>$run['target'], 'state'=>'running', 'reason'=>null],
                $replacing => ['stage'=>4, 'target'=>4, 'state'=>'waiting', 'reason'=>'replace_ready'],
                default => ['stage'=>5, 'target'=>5, 'state'=>'waiting', 'reason'=>'gmail_ready'],
            };
            $decision = ['source'=>'external_audit', 'verdict'=>$fixHint === null ? 'ok' : 'fix', 'auditVersion'=>$auditVersion];
            if ($blockers) $decision['blockers'] = $blockers;
            if ($confirmed) {
                if ($fixHint !== null) {
                    self::recordExternalFix($details, $fixHint, $auditVersion, $contentSha256, $draft['jobId']);
                    $details['externalFix']['blockers'] = $blockers;
                    if ($parkFix) {
                        $details['externalFix']['operatorRequired'] = true;
                    } else {
                        $this->rounds->supersede($finding, $details['round']);
                        self::resetForRedraft($details, $draft['jobId']);
                    }
                } else {
                    self::resolveExternalFix($details, $fix, $draft['jobId'], $auditVersion, $contentSha256);
                    $details['reviewHash'] = $reviewHash;
                }
                $details['reviewDecision'] = $decision + compact('host', 'runId', 'revision', 'contentSha256', 'routeEvidenceSha256', 'reviewHash')
                    + ['writer'=>$draft['jobId'], 'at'=>time()];
                $details['recipientMx'] = $mx;
                unset($details['autoRevision'], $details['gmailApproved'], $details['writerRouteOverride'], $details['error'], $details['reviewNote']);
                $audit = $fixHint === null ? $decision : $decision + ['contentSha256'=>$contentSha256, 'writer'=>$draft['jobId'], 'at'=>time()];
                $this->update($run, $changes, $details, audit: ['reviewDecision'=>$audit]);
            }

            return [
                'host'=>$host, 'run_id'=>$runId, 'finding_id'=>$run['finding_id'], 'revision'=>$revision, 'review_hash'=>$reviewHash,
                'content_sha256'=>$contentSha256, 'route_evidence_sha256'=>$routeEvidenceSha256,
                'audit_version'=>$auditVersion, 'verdict'=>$decision['verdict'],
            ] + $changes;
        };

        return $confirmed ? $this->write($decide) : SqliteConnection::readTransactional($this->db, $decide);
    }

    public function awaitsReviewDecision(array $run): bool
    {
        $details = $run['details'];
        return $run['stage'] === 4 && $run['state'] === 'waiting'
            && ($run['reason'] === 'review_decision' || ($run['reason'] === 'review_unresolved'
                && count($details['autoRevisions'] ?? []) >= $this->settings->reviewRevisions()))
            && !isset($details['deleteRequest']) && !isset($details['replaceRequest']) && !isset($details['gmailDispatch']);
    }

    private function awaitsReplacementAudit(array $run): bool
    {
        return $run['stage'] === 4 && $run['target'] === 4 && $run['state'] === 'waiting'
            && self::replacementReady($run) && self::replacing($run) && !isset($run['details']['deleteRequest'])
            && (self::rejectedContentHashes($this->db, $run) !== []
                || (isset($run['details']['replaceRequest']) && self::externalFixOpen($run)));
    }

    /** Resolve the current lead run and the email available for audit in one SQLite read snapshot. */
    public function gmailAuditSnapshot(string $host, string $runId, bool $withContactEvidence = false): array
    {
        return SqliteConnection::readTransactional($this->db, function () use ($host, $runId, $withContactEvidence): array {
            if (!$this->available()) throw new \DomainException('unavailable');
            $run = $this->gmailApprovalRun($host, $runId);
            $ready = self::awaitsGmailApproval($run);
            $reviewDecision = $this->awaitsReviewDecision($run) || $this->awaitsReplacementAudit($run);
            $pending = $run['stage'] === 5 && $run['state'] === 'running' && $run['reason'] === null;
            $done = $run['stage'] === 5 && $run['state'] === 'done' && $run['reason'] === null
                && isset($run['details']['gmailDispatch']);
            if (!$reviewDecision && !$ready && !$pending && !$done) {
                throw new \DomainException(self::externalFixOpen($run) ? 'external_fix_open' : 'gmail_not_ready');
            }

            $finding = $this->findings->find($run['finding_id']);
            if (!$finding instanceof Finding) throw new \DomainException('case_missing');
            $draft = $reviewDecision ? $this->auditDraft($run, $finding) : $this->validateReviewedEmail($run, $finding);
            $details = $run['details'];
            $reviewHash = $reviewDecision ? self::reviewHash($draft) : $details['reviewHash'];
            $objection = self::reopenRejectedObjection($this->db, $run, $details, self::gmailContentHash($draft), $reviewHash);
            if (!$reviewDecision && $objection !== null && (!$ready || !isset($details['externalFix']))) {
                throw new \DomainException($objection);
            }
            $status = match (true) {
                $reviewDecision => 'review_decision',
                $ready => $objection !== null ? 'external_fix_open' : 'gmail_ready',
                $pending => 'pending',
                default => 'gmail_draft',
            };
            $snapshot = [
                'status'=>$status, 'host'=>$host, 'run_id'=>$runId,
                'finding_id'=>$run['finding_id'], 'revision'=>self::revision($run), 'review_hash'=>$reviewHash,
                'content_sha256'=>self::gmailContentHash($draft), 'route_evidence_sha256'=>self::gmailRouteEvidenceHash($draft),
                'route_evidence_present'=>$draft['members'] !== []
                    && count(array_filter(array_column($draft['members'], 'contactSource'))) === count($draft['members']),
                'slot_check'=>$draft['slot_check'] ?? [],
            ];
            if ($withContactEvidence) $snapshot['contact_evidence'] = $draft['contactEvidence'];
            if ($reviewDecision || $ready) return $snapshot;

            $approval = $run['details']['gmailApproved'] ?? null;
            if (!is_array($approval) || !self::gmailApprovalMatches($approval, $runId, $host, $reviewHash, $draft)
                || !isset($approval['revision'], $approval['auditVersion'])) throw new \DomainException('gmail_receipt_unverified');
            $snapshot += ['approved_revision'=>$approval['revision'], 'audit_version'=>$approval['auditVersion']];
            if ($pending) return $snapshot;

            if (!GmailDraftTracking::available($this->db) || !GmailDraftTracking::receiptsAvailable($this->db)) {
                throw new \DomainException('gmail_receipt_unverified');
            }
            $attempt = $this->db->fetchAssociative("SELECT g.attempt_id,g.draft_id,g.message_id,g.case_key,g.content_sha256,g.account,
                    g.recipient,g.subject
                FROM gmail_draft_attempt g JOIN gmail_draft_follow_up t ON t.attempt_id=g.attempt_id AND t.finding_id=g.finding_id
                WHERE g.attempt_id=? AND g.finding_id=? AND g.state='verified' AND g.stale=0 AND g.error_code IS NULL
                    AND g.draft_id<>'' AND g.message_id<>'' AND t.status='draft'",
                [self::gmailAttemptId($run), $run['finding_id']]);
            if (!$attempt || $attempt['recipient'] !== $draft['recipient'] || $attempt['subject'] !== $draft['subject']
                || !hash_equals($attempt['content_sha256'], GmailDraftService::contentHash(
                $attempt['account'], $draft['recipient'], $draft['subject'], $draft['body'],
            ))) throw new \DomainException('gmail_receipt_unverified');

            return $snapshot + [
                'attempt_id'=>$attempt['attempt_id'], 'draft_id'=>$attempt['draft_id'], 'message_id'=>$attempt['message_id'],
                'case_key'=>$attempt['case_key'], 'gmail_content_sha256'=>$attempt['content_sha256'],
            ];
        });
    }

    private function gmailApprovalRun(string $host, string $runId, ?string $revision = null): array
    {
        $expected = $this->runById($runId) ?? throw new \DomainException('run_changed');
        $run = $this->actionRun($expected['finding_id'], $revision ?? self::revision($expected));
        $currentHost = $this->db->fetchOne("SELECT lower(rtrim(d.hostname,'.')) FROM finding f
            JOIN domain d ON d.id=f.domain_id WHERE f.id=?", [$run['finding_id']]);
        if ($currentHost !== $host || $run['id'] !== $runId) throw new \DomainException('run_changed');
        return $run;
    }

    private static function awaitsGmailApproval(array $run): bool
    {
        $details = $run['details'];
        return $run['stage'] === 5 && $run['target'] === 5 && $run['state'] === 'waiting'
            && in_array($run['reason'], ['gmail_ready', 'external_fix_open'], true)
            && empty($details['gmailApproved']) && !isset($details['deleteRequest']) && !isset($details['gmailDispatch'])
            && !self::replacing($run);
    }

    private function changeCurrent(?string $id, string $action, ?int $target, ?int $budget, ?string $revision, ?array $gmailApproval = null,
        ?string $contactRevision = null, bool $contactConfirmed = false, ?string $contactHost = null, ?string $expectedAccount = null): array
    {
        if (!$this->available()) throw new \DomainException('unavailable');
        $result = $this->write(function () use ($id, $action, $target, $budget, $revision, $gmailApproval, $contactRevision, $contactConfirmed,
            $contactHost, $expectedAccount): array|string {
            if ($gmailApproval === null) {
                $run = $this->actionRun($id, $revision);
            } else {
                $run = $this->gmailApprovalRun($gmailApproval['host'], $gmailApproval['runId'], $revision);
                $id = $run['finding_id'];
            }
            if ($contactRevision !== null) {
                $current = $action === 'advance' && $revision !== null ? $this->chosenContactRevision($run, $contactConfirmed) : null;
                if ($current === null || !hash_equals($contactRevision, $current)) throw new \DomainException('run_changed');
                // A target named by host must still resolve to exactly this one current run.
                if ($contactHost !== null && array_column($this->select(['hosts'=>[$contactHost]]), 'id') !== [$run['id']]) {
                    throw new \DomainException('case_required');
                }
            }
            $details = $run['details'];
            if ($action === 'gmail' && self::externalFixOpen($run)
                && ($gmailApproval === null || self::rejectedContentHashes($this->db, $run) === [])) {
                throw new \DomainException('external_fix_open');
            }
            if ($action === 'gmail' && isset($details['manualBundle']) && self::externalReviewApproval($details) === null) {
                throw new \DomainException('review_decision');
            }
            if ($gmailApproval !== null) {
                $records = self::rejectionRecords($this->db, $run);
                $decision = self::externalReviewApproval($details);
                // An exact review decision already ordered its objections by writer revision.
                $sameAudit = ($decision['runId'] ?? null) === $run['id']
                    && ($decision['contentSha256'] ?? null) === $gmailApproval['contentSha256']
                    && ($decision['routeEvidenceSha256'] ?? null) === $gmailApproval['routeEvidenceSha256']
                    && $gmailApproval['auditVersion'] >= ($decision['auditVersion'] ?? PHP_INT_MAX);
                if ($sameAudit
                    ? self::auditPredatesExternalFix($this->db, $records, $details['writer'] ?? null, $decision['auditVersion'])
                    : $gmailApproval['auditVersion'] <= self::highestExternalFixVersion($records)) {
                    throw new \DomainException('external_fix_open');
                }
            }
            if ($gmailApproval !== null && !self::awaitsGmailApproval($run)) throw new \DomainException('gmail_not_ready');
            if (in_array($run['reason'], [...OperatorBundleDecision::HOLDS, 'duplicate_finding','merged_into','gmail_changed_by_user','no_contact','not_reproducible'], true)
                || ($run['reason'] === 'follow_up_contact' && $action !== 'defer')) throw new \DomainException('run_changed');
            if (isset($details['deleteRequest'])) throw new \DomainException('run_changed');
            if ($run['reason'] === 'replace_ready' && ($action !== 'defer' || !in_array('defer', self::actions($run), true))) {
                throw new \DomainException('run_changed');
            }
            if ($revision !== null && $gmailApproval === null && !in_array($action, self::actions($run), true)) {
                throw new \DomainException('run_changed');
            }
            if (!isset($details['gmailDispatch']) && in_array($action, ['advance','gmail','resume'], true)) {
                $finding = $this->findings->find($run['finding_id']);
                if ($finding instanceof Finding) {
                    $platform = $this->runPlatformStatus($run, $finding->getDomain()->getHostname());
                    if ($platform['hold'] !== null) {
                        if ($gmailApproval !== null) throw new \DomainException($platform['hold']);
                        $this->holdForPlatform($run, $platform['hold']);
                        return $this->current($id);
                    }
                    if ($run['stage'] >= 3 && $platform['platform'] === null
                        && ($this->contacts->state($finding)['selected']['provenance']['mailbox_verified'] ?? true) === false) {
                        if ($gmailApproval !== null) throw new \DomainException('contact_choice_mailbox_evidence');
                        $this->restartContact($run, $finding, $details, missingMailboxEvidence: true);
                        return $this->current($id);
                    }
                }
            }
            if ($action === 'advance' && $run['reason'] === 'platform_contact_missing') {
                unset($details['platformResearch'], $details['contactChoice']);
                $this->update($run, ['stage'=>1,'state'=>'running','reason'=>null], $details);
                return $this->current($id);
            }
            if ($action === 'resume') {
                $previous = $details['deferred'] ?? throw new \DomainException('run_changed');
                unset($details['deferred']);
                if ($previous['reason'] === 'gmail_ready' && ($objection = $this->reopenBoundObjection($run, $details)) !== null) {
                    $previous = ['state'=>$objection === 'rejected_content' ? 'blocked' : 'waiting', 'reason'=>$objection];
                }
                $this->update($run, $previous, $details);
                return $this->current($id);
            }
            if ($run['reason'] === 'deferred') throw new \DomainException('run_changed');
            if ($run['reason'] === DisclosurePilotSql::NO_EVIDENCE && $action === 'advance') throw new \DomainException('run_changed');
            if ($action === 'defer') {
                if (isset($details['gmailDispatch']) || ($run['stage'] === 5 && $run['state'] === 'done')) {
                    throw new \DomainException('run_changed');
                }
                $details['deferred'] = ['state' => $run['state'], 'reason' => $run['reason']];
                $this->update($run, ['state'=>'waiting', 'reason'=>'deferred'], $details);
                return $this->current($id);
            }
            if (isset($run['details']['gmailDispatch'])) {
                if (in_array($run['state'], ['running','done'], true) && $action === 'gmail') return $run;
                if ($run['state'] !== 'done' || $action === 'hold') return $run;
            }
            if ($action === 'hold') {
                if ($run['state'] === 'running') $this->update($run, ['state'=>'waiting','reason'=>'held']);
                return $this->current($id);
            }
            $nextStage = $run['state'] === 'done' ? $run['stage'] + 1 : $run['stage'];
            if ($action === 'gmail') {
                $account = $this->gmailBatchAccount();
                if ($expectedAccount !== null && $expectedAccount !== $account) throw new \DomainException('gmail_account_changed');
                if ($gmailApproval === null && ($run['stage'] !== 5 || $run['reason'] !== 'gmail_ready')) {
                    if ($run['stage'] === 5 && in_array($run['state'], ['running','done'], true)) return $run;
                    throw new \DomainException('gmail_not_ready');
                }
                $mode = $this->settings->emailLintMode();
                $draft = null;
                $rejectedHashes = self::rejectedContentHashes($this->db, $run);
                if ($revision !== null || $mode !== 'off' || $rejectedHashes !== []) {
                    $finding = $this->findings->find($id);
                    if (!$finding instanceof Finding) throw new \DomainException('case_missing');
                    if ($this->missingGmailRevision($details, $mode)) {
                        if ($gmailApproval !== null) throw new \DomainException('stale');
                        $this->holdForLint($run, $details);
                        return $this->current($id);
                    }
                    try {
                        $draft = $this->validateReviewedEmail($run, $finding, withLintContext: $mode !== 'off');
                    } catch (\DomainException $error) {
                        if ($revision !== null || $mode === 'enforce' || $rejectedHashes !== []) throw $error;
                        $draft = null; // The worker will apply the existing stale check.
                    }
                }
                $contentHash = $draft === null ? null : self::gmailContentHash($draft);
                if ($gmailApproval !== null) {
                    $objection = self::reopenRejectedObjection($this->db, $run, $details, $contentHash);
                    $fix = $details['externalFix'] ?? null;
                    self::verifyAuditHashes($draft, $gmailApproval['contentSha256'], $gmailApproval['routeEvidenceSha256']);
                    if ($objection === 'rejected_content') throw new \DomainException($objection);
                } else {
                    self::assertGmailApprovalAllowed($this->db, $run, $details, $contentHash);
                }
                if ($draft !== null && $this->lintDraft($details, $mode, $draft, $details['reviewHash'])) {
                    if ($gmailApproval !== null) throw new \DomainException('review_decision');
                    $this->holdForLint($run, $details);
                    return $this->current($id);
                }
                $finding ??= $this->findings->find($id);
                if (!$finding instanceof Finding) throw new \DomainException('case_missing');
                $recipient = $draft['recipient'] ?? $this->selectedRecipient($run, $finding);
                $mx = ($this->gmail)()->recipientMx($recipient);
                if ($mx['code'] !== null) {
                    $this->holdForRecipientMx($run, $finding, $details, $mx);
                    return $mx['code'];
                }
                $details['recipientMx'] = $mx;
                if ($gmailApproval !== null) {
                    self::resolveExternalFix($details, $fix, $draft['jobId'], $gmailApproval['auditVersion'], $contentHash);
                }
                self::assertGmailApprovalAllowed($this->db, ['reason'=>null] + $run, $details, $contentHash);
                if ($account === null) throw new \DomainException('gmail_not_configured');
                $details['gmailApproved'] = $gmailApproval === null ? $account : $gmailApproval + [
                    'reviewHash'=>$details['reviewHash'], 'revision'=>$revision, 'account'=>$account,
                ];
            } else {
                if ($run['state'] === 'done' && $run['stage'] === 5) return $run;
                $objection = $this->reopenBoundObjection($run, $details);
                if (self::awaitsGmailApproval($run) && $objection !== 'rejected_content') {
                    if ($details === $run['details'] && ($objection === null || $run['reason'] === $objection)) return $run;
                    $this->update($run, ['reason'=>$objection ?? 'gmail_ready'], $details);
                    return $this->current($id);
                }
                if ($budget !== null) {
                    $details['budgetId'] ??= $this->budgets?->create($budget);
                    if ($details['budgetId'] !== null) $this->budgets?->reset($details['budgetId'], $budget);
                }
                if ($run['reason'] === self::SQL_SIGNAL_UNREVIEWED) {
                    $finding = $this->findings->find($id);
                    $source = $finding instanceof Finding ? $this->staleRetrySource($run, $finding, self::replacing($run)) : null;
                    if ($source === null) throw new \DomainException('run_changed');
                    $details['snapshot'] = $source['snapshot'];
                    $details['members'] = $source['members'];
                    unset($details['sqlReviewFinding']);
                    if (isset($details['round'])) $details = $this->discardBundleText($run, $details);
                    $run = $this->rebase($run, ['basis'=>$source['basis']], $details);
                }
                if (in_array($run['reason'], ['route_writer','route_writer_sql'], true)) {
                    // A changed tariff needs a fresh job in the round that owns the override.
                    if (($details['writerRouteOverride']['round'] ?? null) !== ($details['round'] ?? null)) unset($details['round']);
                    unset($details['writer']);
                }
                if ($run['reason'] === 'route_reviewer') unset($details['review'], $details['reviewHash']);
                if ($run['reason'] === 'route_contact') unset($details['research']['ai_web']);
                $rejected = $objection === 'rejected_content' || $run['reason'] === 'rejected_content';
                if ($rejected || in_array($run['reason'], ['review_decision', 'review_unresolved', 'review_failed', 'external_fix_open'], true)) {
                    $latest = isset($details['round'], $details['writer']) ? $this->db->fetchOne("SELECT id FROM ai_text_job WHERE round_id=?
                        AND rowid>(SELECT rowid FROM ai_text_job WHERE id=?)
                        AND kind IN ('writer','edit','revision') AND state='done' ORDER BY rowid DESC LIMIT 1",
                        [$details['round'],$details['writer']]) : false;
                    if ($latest) {
                        if ($rejected) $nextStage = 4;
                        $details['writer'] = $latest;
                        unset($details['review'], $details['reviewHash'], $details['error']);
                    } elseif ($rejected) {
                        $this->update($run, ['state'=>'blocked','reason'=>'rejected_content'], $details);
                        return $this->current($id);
                    } elseif ($this->reviewFailure($details) !== null) {
                        // No verdict was produced, so there is nothing to revise: request the review again.
                        $details['reviewRetry'] = $details['review'];
                        unset($details['review'], $details['reviewHash'], $details['error']);
                    }
                }
            }
            $target ??= max($run['target'], $nextStage);
            if (self::replacing($run)) $target = 4;
            if ($target < $nextStage || $target > 5) throw new \DomainException('target_invalid');
            $stage = $run['state'] === 'done' && $nextStage === $run['stage'] + 1 ? self::stageAfterDone($run) : $nextStage;
            if ($run['state'] !== 'running' || $target !== $run['target'] || $budget !== null || $details !== $run['details']) {
                $this->update($run, ['stage'=>$stage,'target'=>$target,'state'=>'running','reason'=>null], $details);
            }
            return $this->current($id);
        });
        if (is_string($result)) throw new \DomainException($result);
        return $result;
    }

    /**
     * Current runs (by lead case) for operator selections such as `app:stages:list`. Callers validate
     * the filter values; all keys are optional: stage, state, reason ('none' for no reason), rule, tld,
     * pilot (bool) and since (queued at or after this Unix time).
     */
    public function select(array $filters): array
    {
        if (!$this->available()) return [];
        $pilot = "IFNULL(json_type(r.details,'$.pilotGroup')='text' AND json_extract(r.details,'$.pilotGroup')<>'',0)";
        $where = ['1=1'];
        $params = [];
        foreach (['stage', 'state'] as $key) {
            if (isset($filters[$key])) {
                $where[] = "r.$key=:$key";
                $params[$key] = $filters[$key];
            }
        }
        if (isset($filters['reason'])) {
            $where[] = $filters['reason'] === 'none' ? 'r.reason IS NULL' : 'r.reason=:reason';
            if ($filters['reason'] !== 'none') $params['reason'] = $filters['reason'];
        }
        if (isset($filters['rule'])) {
            $where[] = "json_extract(r.details,'$.rule')=:rule";
            $params['rule'] = $filters['rule'];
        }
        if (isset($filters['tld'])) {
            $where[] = "lower(rtrim(d.hostname,'.')) LIKE :tld";
            $params['tld'] = '%.'.$filters['tld'];
        }
        if (isset($filters['pilot'])) $where[] = $pilot.'='.($filters['pilot'] ? 1 : 0);
        if (!empty($filters['hosts'])) {
            $where[] = "lower(rtrim(d.hostname,'.')) IN (".implode(',', array_map(fn (string $host): string => $this->db->quote($host), $filters['hosts'])).')';
        }
        if (isset($filters['since'])) {
            $where[] = "CAST(json_extract(r.history,'$[0].at') AS INTEGER)>=:since";
            $params['since'] = $filters['since'];
        }
        $rows = $this->db->fetchAllAssociative("WITH cases AS (
                SELECT rowid AS ref,finding_id FROM disclosure_stage_run UNION ALL
                SELECT r.rowid,j.key FROM disclosure_stage_run r,json_each(r.details,'$.members') j
            ), latest AS (SELECT finding_id,MAX(ref) AS ref FROM cases GROUP BY finding_id)
            SELECT r.*,d.hostname,$pilot AS pilot FROM disclosure_stage_run r
            JOIN latest l ON l.finding_id=r.finding_id AND l.ref=r.rowid
            JOIN finding f ON f.id=r.finding_id JOIN domain d ON d.id=f.domain_id
            WHERE ".implode(' AND ', $where).' ORDER BY r.stage,d.hostname,r.id', $params);
        return array_map(static function (array $row): array {
            $run = self::decode($row);
            $run['pilot'] = (bool)$row['pilot'];
            return $run;
        }, $rows);
    }

    /**
     * Maps an operator bulk operation (hold, resume, defer) to the same board action the web
     * offers for this run. Resume continues a manual hold or restores a deferral. Returns
     * [action, null] or [null, reason].
     */
    public static function bulkAction(array $run, string $operation): array
    {
        $actions = self::actions($run);
        return match ($operation) {
            'hold' => in_array('hold', $actions, true) ? ['hold', null]
                : [null, $run['reason'] === 'held' ? 'unchanged' : 'not_applicable'],
            'resume' => $run['stage'] === 1 && $run['state'] === 'done' && $run['target'] > 1
                && in_array('advance', $actions, true) ? ['advance', null]
                : (in_array('resume', $actions, true) ? ['resume', null]
                : ($run['reason'] === 'held' && in_array('advance', $actions, true) ? ['advance', null]
                    : [null, $run['state'] === 'running' ? 'unchanged' : 'not_applicable'])),
            'defer' => in_array('defer', $actions, true) ? ['defer', null]
                : [null, $run['reason'] === 'deferred' ? 'unchanged' : 'not_applicable'],
            // Same as "File selected in Gmail" on the board: the worker then creates and reads back a draft. Nothing is sent.
            'gmail' => self::externalFixOpen($run) ? [null, 'external_fix_open'] : (in_array('gmail', $actions, true) ? ['gmail', null]
                : [null, $run['stage'] === 5 && in_array($run['state'], ['running', 'done'], true) ? 'unchanged' : 'not_applicable']),
            default => throw new \InvalidArgumentException('Unknown bulk operation.'),
        };
    }

    public function pending(): bool
    {
        return $this->available() && ((bool)$this->db->fetchOne("SELECT 1 FROM disclosure_stage_run
            WHERE state='running' OR (stage=5 AND state='done' AND json_type(details,'$.deleteRequest') IS NULL
                AND json_extract(details,'$.draftCheckAt')<=CAST(:now AS INTEGER)) OR (".self::RECIPIENT_DNS_RETRY_DUE.")
                LIMIT 1", ['now'=>time()])
            || (bool)$this->db->fetchOne('SELECT 1 FROM ('.DisclosureClaimChanges::candidatesSql().') LIMIT 1')
            || $this->bundleDecisions?->nextReviewReleaseRun() !== null
            || $this->readyParkedWriterFix() !== null);
    }

    private function filedReplacementSource(array $run): ?array
    {
        if ($run['stage'] !== 5 || $run['state'] !== 'done' || $run['reason'] !== null) return null;
        $attempt = ($this->gmail)()->replacementSource($run['finding_id'], self::gmailAttemptId($run));
        if ($attempt === null || !in_array($attempt['tracking_status'], [null, 'draft', 'replaced_internal'], true)) return null;
        if (isset($run['details']['gmailReceipt']) && $run['details']['gmailReceipt'] !== self::replacementBinding($attempt)) return null;
        $round = $run['details']['round'] ?? (GmailDraftService::receiptRoundSource($attempt['fingerprint'])[0] ?? null);
        try {
            $this->assertUndispatched($run, $attempt['attempt_id']);
            foreach ($this->operatorEditBundleCases($run['id']) as $id) {
                $lead = $id === $run['finding_id'];
                $this->assertFirstContactEditable($id, $lead ? $round : null, $lead ? $attempt['attempt_id'] : null);
            }
        } catch (\DomainException) {
            return null;
        }
        return $attempt;
    }

    public function retryWaitingReview(string $host, ?string $runId, ?string $expected): array
    {
        $retry = function () use ($host, $runId, $expected): array {
            if (!$this->available()) throw new \DomainException('unavailable');
            $runs = $this->select(['hosts'=>[$host], 'stage'=>4, 'state'=>'waiting', 'reason'=>'review_decision']);
            if ($runId !== null) $runs = array_values(array_filter($runs, static fn (array $run): bool => $run['id'] === $runId));
            if (count($runs) > 1) throw new \DomainException('run_id_required');
            $run = $runs[0] ?? throw new \DomainException('review_not_waiting');
            if ($hold = $this->waitingStaleGmailHold($run)) throw new \DomainException($hold);
            $this->assertUndispatched($run);
            $details = $run['details'];
            $finding = $this->findings->find($run['finding_id']) ?? throw new \DomainException('case_missing');
            $this->assertFirstContactEditable($run['finding_id'], $details['round'] ?? null);
            if (!$this->worklist->contains($run['finding_id']) || $this->budgets?->queueBlocked($details['budgetId'] ?? null)) {
                throw new \DomainException('review_retry_unavailable');
            }
            $basis = $this->basis($finding, !empty($details['pilotSql']));
            $rebase = null;
            if (!$this->basisCurrent($finding, $basis, $run['basis'])) {
                $rebase = $this->staleRetrySource($run, $finding) ?? throw new \DomainException('stale');
            }
            [$action, $cause, $proof] = $this->waitingReviewRetryPlan($run, $finding, $rebase !== null);
            $routeRevision = $this->contacts->state($finding)['revision'];
            $revision = hash('sha256', ReportRoundCatalog::json([self::revision($run), $basis['hash'], $routeRevision, $rebase, $action, $cause, $proof]));
            $stage = $action === 'redraft' ? 3 : 4;
            if ($expected !== null) {
                if (!hash_equals($revision, $expected)) throw new \DomainException('run_changed');
                $changes = ['stage'=>$stage, 'state'=>'running', 'reason'=>null];
                $this->reopenBoundObjection($run, $details);
                if ($rebase !== null) {
                    $changes['basis'] = $rebase['basis'];
                    $details['snapshot'] = $rebase['snapshot'];
                    if ($rebase['members']) $details['members'] = $rebase['members'];
                }
                if ($action === 'redraft') {
                    if (isset($details['round'])) $this->rounds->supersede($finding, $details['round']);
                    self::resetForRedraft($details, $details['writer'] ?? $details['redraftOf'] ?? null);
                    unset($details['writerRouteOverride']);
                } elseif (($details['reviewHash'] ?? null) !== $proof['reviewHash']) {
                    unset($details['review'], $details['reviewHash'], $details['sameFamily'], $details['secondReview']);
                }
                if ($this->db->fetchOne('SELECT 1 FROM gmail_draft_attempt WHERE attempt_id=?', [self::gmailAttemptId($run)])) {
                    $details['gmailAttemptId'] = (string)Uuid::v7();
                }
                unset($details['error'], $details['gmailApproved'], $details['lint'], $details['lintDryRun'], $details['lintWarnings'],
                    $details['lintReviewHash'], $details['rulesetVersion']);
                $this->update($run, $changes, $details, audit: ['retryReason'=>'review_decision', 'cause'=>$cause, 'action'=>$action]);
            }
            return ['run_id'=>$run['id'], 'stage'=>$stage, 'action'=>$action, 'cause'=>$cause]
                + (isset($proof['lintStatus']) ? ['lint_status'=>$proof['lintStatus']] : [])
                + ($expected === null ? ['revision'=>$revision] : []);
        };
        return $expected === null ? SqliteConnection::readTransactional($this->db, $retry) : $this->write($retry);
    }

    private function waitingReviewRetryPlan(array $run, Finding $finding, bool $rebase): array
    {
        $details = $run['details'];
        $styles = [$details['style'] ?? null];
        $profiles = [$details['writingProfileRevision'] ?? null];
        foreach (array_filter([$details['review'] ?? null, $details['writer'] ?? null]) as $job) {
            $config = json_decode($this->db->fetchOne('SELECT config FROM ai_text_job WHERE id=?', [$job]) ?: 'null', true, flags: JSON_THROW_ON_ERROR);
            $styles[] = $config['writingStyle'] ?? null;
            $profiles[] = $config['defaultWritingProfileRevision'] ?? null;
        }
        $inactive = array_filter($styles, fn ($style): bool => is_array($style) && $this->writingStyles?->forWorker($style) === null)
            || array_filter($profiles, fn ($profile): bool => is_array($profile) && !$this->styles->isActiveRevision($profile, true));
        if ($inactive) {
            $default = $this->styles->defaultSelection();
            $current = $this->writingStyles?->grantDefault();
            if ($current === null && $default['id'] !== EmailWritingProfileService::BUILTIN) throw new \DomainException('writing_style_unavailable');
            return ['redraft', 'config_changed', [$default, $current]];
        }

        $lint = [...($details['lint'] ?? []), ...($details['lintDryRun'] ?? [])];
        if (!in_array('BELEG', array_column($lint, 'rule'), true)) throw new \DomainException('review_retry_not_eligible');
        $mode = $this->settings->emailLintMode();
        if (!$rebase && isset($details['round'], $details['writer']) && $this->roundSelectionCurrent($finding, $details)) {
            try {
                $draft = $this->emails->draft($finding, $details['round'], $details['writer'], withReviewMembers: true, withLintContext: true);
                $hash = self::reviewHash($draft);
                $blocked = $this->lintDraft($details, $mode, $draft, $hash);
                return [$blocked ? 'redraft' : 'review', 'BELEG', ['lintStatus'=>$blocked ? 'blocked' : 'clear',
                    'reviewHash'=>$hash, 'rules'=>EmailBlockLint::VERSION, 'mode'=>$mode, 'hits'=>$details['lint'] ?? []]];
            } catch (EmailPreparationException|\DomainException) {
                // The prior writer may no longer have a renderable draft. Check the current writer inputs below.
            }
        }
        if (!isset($details['language'], $details['output'])) throw new \DomainException('review_retry_unavailable');
        $basis = $this->writerDraftBasis($run, $finding, $details);
        $missing = array_keys(self::missingWriterLocations($basis));
        return ['redraft', 'BELEG', ['lintStatus'=>$missing ? 'missing_writer_input' : 'needs_draft',
            'rules'=>EmailBlockLint::VERSION, 'mode'=>$mode, 'basis'=>$basis['hash'], 'missing'=>$missing]];
    }

    public function pilotRetryPreview(string $reason, string|array|null $host = null, bool $allowRepeat = false,
        bool $withExternalFix = false, ?int $auditVersion = null, bool $refreshWeb = false, ?string $runId = null,
        bool $includeSkipped = false, bool $waitingStaleOnly = false): array
    {
        if (!$this->available() || !in_array($reason, self::PILOT_RETRY_REASONS, true)) return [];
        $hosts = array_map(static fn (string $name): string => strtolower(rtrim($name, '.')), (array)$host);
        if ($withExternalFix && ($reason !== 'redraft' || count($hosts) !== 1)) return [];
        if ($refreshWeb && ($reason !== 'research_again' || !$hosts)) return [];
        $interrupted = in_array($reason, self::INTERRUPTED_RETRY_REASONS, true);
        if (($reason === 'replace_draft' || $interrupted || $allowRepeat) && !$hosts) return [];
        if ($reason === 'claim_conflict') return $this->conflictPreview($hosts);
        $retryStage = self::PILOT_RETRY_STAGES[$reason] ?? null;
        $once = ($retryStage !== null || $refreshWeb) && !$allowRepeat;
        $contact = $reason === 'contact_decision';
        $pilot = "b.id IS NOT NULL AND json_type(r.details,'$.pilotGroup')='text' AND json_extract(r.details,'$.pilotGroup')<>''";
        $waitingReview = "r.state='waiting' AND ((r.stage=4 AND r.reason='review_decision') OR (r.stage=5 AND r.reason='gmail_ready'))";
        $scope = match (true) {
            $interrupted => "r.state IN ('blocked','waiting') AND r.reason=".$this->db->quote($reason),
            $contact => "r.state IN ('waiting','blocked') AND r.reason='contact_decision' AND json_type(r.details,'$.contactDispatch') IS NULL",
            $reason === 'research_uncertain' => "r.state='blocked' AND r.reason='research_uncertain'",
            $reason === 'stale' => $waitingStaleOnly ? $waitingReview : "(($pilot AND r.state='blocked' AND r.reason='stale') OR ($waitingReview))",
            // Runs parked before review failures had their own reason still wait for a "decision" nobody can take.
            $reason === 'review_failed' => "$pilot AND r.stage=4 AND ((r.state='blocked' AND r.reason='review_failed')
                OR (r.state='waiting' AND r.reason IN ('review_decision','review_unresolved')))",
            // A reviewed draft moves on to the Gmail checkpoint. Batch mode stops there until someone approves the draft.
            // Rule runs released in tranches reach the same checkpoint as pilot runs.
            $reason === 'gmail_checkpoint' => "b.id IS NOT NULL AND r.stage=4 AND r.state='done' AND r.target=4
                AND json_extract(r.details,'$.output')='email' AND json_type(r.details,'$.gmailDispatch') IS NULL
                AND json_type(r.details,'$.replaceOf') IS NULL",
            // Refresh a previous web lookup when the run is still waiting for contact evidence.
            $refreshWeb => "b.id IS NOT NULL AND r.stage=2 AND r.state='waiting' AND r.reason='contact_decision'
                AND json_extract(r.details,'$.contactChoice.issue')='contact_choice_no_evidence'
                AND json_type(r.details,'$.research.security_txt')='text' AND json_type(r.details,'$.research.ai_web')='text'",
            // The ordinary retry rereads the site's own pages and keeps a completed paid web lookup.
            // Rule runs released in tranches are budgeted like pilot runs; an interrupted lookup is read again for them too.
            $reason === 'research_again' => "((b.id IS NOT NULL AND r.stage=2 AND r.state='waiting' AND r.reason='contact_decision')
                OR ($pilot AND r.stage=1 AND r.state='blocked' AND r.reason='research_uncertain')"
                // Named hosts only: a finished run whose contact research missed a published security.txt is researched again.
                .($hosts ? " OR (b.id IS NOT NULL AND ((r.stage IN (3,4,5) AND r.state IN ('waiting','blocked')) OR (r.stage=4 AND r.state='done'))
                    AND json_type(r.details,'$.gmailDispatch') IS NULL)" : '').") AND json_type(r.details,'$.research.security_txt')='text'",
            $reason === 'replace_draft' => "r.stage=5 AND r.state='done' AND r.reason IS NULL
                AND EXISTS (SELECT 1 FROM gmail_draft_attempt a WHERE a.finding_id=r.finding_id AND a.state='verified'
                    AND a.attempt_id=COALESCE(json_extract(r.details,'$.gmailAttemptId'),r.id))",
            // The old writing round stays as history.
            $reason === 'redraft' => "b.id IS NOT NULL AND r.stage IN (3,4,5) AND
                (r.state IN ('waiting','blocked')".($withExternalFix ? " OR (r.stage IN (3,4) AND r.state='done')" : '').")
                AND (json_type(r.details,'$.writer')='text' OR (r.reason='duplicate' AND json_type(r.details,'$.redraftOf')='text'))
                AND json_type(r.details,'$.gmailDispatch') IS NULL",
            default => "$pilot AND r.state='blocked' AND r.reason=".$this->db->quote($reason),
        };
        if ($withExternalFix) $scope = "(($scope) OR json_type(r.details,'$.replaceOf') IS NOT NULL)";
        $runScope = $runId === null ? '' : ' AND r.id=?';
        $parameters = [$retryStage ?? 0, (int)($retryStage === null), '$.pilotRetries.'.$reason, (int)!$once];
        if ($runId !== null) $parameters[] = $runId;
        $rows = $this->db->fetchAllAssociative("SELECT r.*,d.hostname FROM disclosure_stage_run r
            LEFT JOIN disclosure_budget b ON b.id=json_extract(r.details,'$.budgetId')
            JOIN finding f ON f.id=r.finding_id JOIN domain d ON d.id=f.domain_id
            WHERE $scope AND (r.stage=? OR ?) AND (json_type(r.details,?) IS NULL OR ?)$runScope
            ORDER BY b.id,d.hostname,r.id", $parameters);
        $preview = [];
        foreach ($rows as $row) {
            if ($hosts && !in_array(strtolower(rtrim($row['hostname'], '.')), $hosts, true)) continue;
            $run = self::decode($row);
            if ($run['reason'] === 'not_reproducible') continue;
            if ($withExternalFix && isset($run['details']['replaceOf'])) {
                if (($this->current($run['finding_id'])['id'] ?? null) === $run['id']) throw new \DomainException('fix_hint_replacement_unsupported');
                continue;
            }
            $waitingStale = $reason === 'stale' && $run['state'] === 'waiting';
            if (!$waitingStale && ($run['reason'] === 'gmail_changed_by_user'
                || isset($run['details']['replaceRequest']) || isset($run['details']['deleteRequest']))) continue;
            if ($reason === 'research_again' && $run['stage'] === 2 && !$this->canResearchContactChoice($run)) continue;
            if (in_array($reason, ['redraft','replace_draft'], true) && GmailDraftTracking::unsettled($this->db, $run['finding_id'])) continue;
            $budget = $run['details']['budgetId'] ?? null;
            if (($this->current($run['finding_id'])['id'] ?? null) !== $run['id']) continue;
            $skip = $waitingStale ? $this->waitingStaleGmailHold($run) : null;
            if ($skip !== null) {
                if ($includeSkipped) $preview[$run['id']] = ['host'=>$row['hostname'], 'skip'=>$skip];
                continue;
            }
            if ($reason !== 'research_uncertain' && $this->budgets?->queueBlocked($budget)) continue;
            $finding = $this->findings->find($run['finding_id']);
            $filedAttempt = $reason === 'replace_draft' ? $this->filedReplacementSource($run) : null;
            if ($reason === 'replace_draft' && $filedAttempt === null) continue;
            $receiptSource = $filedAttempt === null ? null : GmailDraftService::receiptRoundSource($filedAttempt['fingerprint']);
            $ownRound = $run['details']['round'] ?? $receiptSource[0] ?? null;
            if ($ownRound === null && $reason === 'redraft') {
                // A run interrupted between retiring its draft and writing the new one still owns the old round.
                $ownRound = $this->writerRound($run['finding_id'], $run['details']['redraftOf'] ?? null);
            }
            if (!$finding instanceof Finding || !$this->worklist->contains($run['finding_id'])
                || !ContactWorklist::openForFirstContact($this->db, $run['finding_id'], $ownRound,
                    $reason === 'replace_draft' || self::replacing($run) ? self::gmailAttemptId($run) : null)) continue;
            $current = fn (): bool => $this->basisCurrent($finding, $this->basis($finding, !empty($run['details']['pilotSql'])), $run['basis']);
            if ($reason === 'stale') {
                $source = $this->staleRetrySource($run, $finding);
                if ($waitingStale && $source !== null) {
                    $cause = $current() ? $this->waitingStaleCause($run, $finding) : 'basis_changed';
                    if ($cause === null) {
                        if ($includeSkipped && $hosts) $preview[$run['id']] = ['host'=>$row['hostname'], 'skip'=>'basis_current'];
                        continue;
                    }
                    $source += ['checkpoint'=>$run['reason'], 'cause'=>$cause];
                }
            } elseif ($reason === 'review_failed') {
                $failed = $current() ? $this->reviewFailure($run['details']) : null;
                // Only settled answers are retried here; an unknown outcome may still be in flight at the provider.
                $source = in_array($failed, ['invalid_output', 'refused'], true) ? ['job'=>$run['details']['review'], 'state'=>$failed] : null;
            } elseif ($reason === 'gmail_checkpoint') {
                $source = $current() ? ['review'=>$run['details']['review'] ?? null] : null;
            } elseif ($reason === 'research_again') {
                $lookup = $run['details']['research']['security_txt'] ?? null;
                $source = $lookup !== null && $current() ? ['lookup'=>$lookup] : null;
                if ($source !== null && $refreshWeb) $source['webLookup'] = $run['details']['research']['ai_web'];
            } elseif ($reason === 'redraft') {
                // A changed basis (e.g. a refreshed report projection) is re-based with the new draft.
                $rebase = $current() ? null : $this->staleRetrySource($run, $finding);
                $source = $current() || $rebase !== null ? ['writer'=>$run['details']['writer'] ?? $run['details']['redraftOf']] + ($rebase ? ['rebase'=>$rebase] : []) : null;
                if ($source !== null && $withExternalFix) {
                    if (($auditVersion ?? 0) < (self::activeExternalFix($run['details'])['auditVersion'] ?? 0)) {
                        throw new \DomainException('fix_hint_audit_version_too_old');
                    }
                    try {
                        $contentHash = $this->emails->frozenContentHash($finding, $source['writer']);
                    } catch (EmailPreparationException|\DomainException) {
                        $contentHash = null;
                    }
                    $source = $contentHash === null ? null : $source + ['contentSha256'=>$contentHash];
                }
            } elseif ($reason === 'replace_draft') {
                // A changed basis (e.g. a refreshed report projection) is the reason for a replacement: the run is re-based.
                $rebase = $current() ? null : $this->staleRetrySource($run, $finding, true);
                $writer = $run['details']['writer'] ?? $receiptSource[1] ?? null;
                if ($writer !== null && $this->writerRound($run['finding_id'], $writer) !== $ownRound) $writer = null;
                $source = $current() || $rebase !== null ? self::replacementBinding($filedAttempt)
                    + ['writer'=>$writer, 'round'=>$ownRound, 'receiptRevision'=>$filedAttempt['receipt_revision']]
                    + ($rebase ? ['rebase'=>$rebase] : []) : null;
            } elseif ($interrupted) {
                $source = $current() && !isset($run['details']['gmailDispatch']) && !$this->guard->needsContactOverride($run)
                    && !array_filter($run['details'], static fn ($value, $key): bool =>
                        $value !== null && str_ends_with((string)$key, 'Dispatch'), ARRAY_FILTER_USE_BOTH)
                    && (!self::replacing($run) || ($this->gmail)()->replacementSource($run['finding_id'], self::gmailAttemptId($run)) !== null)
                    ? ['stage'=>$run['stage'], 'reason'=>$reason, 'attemptId'=>$run['details']['replaceOf']['attemptId'] ?? null] : null;
            } elseif ($contact) {
                $source = $current() ? ['routeRevision'=>$this->contacts->state($finding)['revision']] : null;
            } elseif ($reason === 'research_uncertain') {
                if (!$current()) continue;
                $source = $this->interruptedResearchSource($run, strtolower(rtrim($row['hostname'], '.')));
                if ($source === null && $includeSkipped) {
                    $preview[$run['id']] = ['host'=>$row['hostname'], 'skip'=>'research_in_flight'];
                }
                $released = 0;
                foreach ($source['webSettlements'] ?? [] as $settlement) {
                    if ($settlement['budget_id'] === $budget) $released += $settlement['reserved'] - $settlement['charge'];
                }
                if ($source !== null && $this->budgets?->queueBlocked($budget, released: $released)) continue;
            } else {
                $source = $current() ? $this->writerRetrySource($run) : null;
            }
            if ($source !== null) $preview[$run['id']] = [
                'host'=>$row['hostname'], 'budget'=>$budget, 'revision'=>self::revision($run), 'source'=>$source,
            ] + ($reason === 'replace_draft' && !isset($run['details']['gmailDispatch'], $run['details']['round'], $run['details']['writer'])
                ? ['requiresYes'=>true] : []);
        }
        return $preview;
    }

    private function gmailAttemptHold(array $run): ?string
    {
        // Include merged duplicates and the superseded-draft ledger, so a transferred live draft also holds the run.
        $cases = self::contactBundleCases($run, true);
        $attemptIds = array_values(array_filter(array_column($run['details']['supersededDrafts'] ?? [], 'attemptId'), 'is_string')) ?: [''];
        $attempt = $this->db->fetchOne("SELECT CASE WHEN state='verified' OR draft_id IS NOT NULL OR message_id IS NOT NULL
                THEN 'gmail_draft_created' ELSE 'gmail_attempt_in_flight' END AS hold
            FROM gmail_draft_attempt a WHERE (finding_id IN (?) OR attempt_id IN (?)) AND state NOT IN ('deleted_internal','missing_external')
                AND (safe_to_retry=0 OR state IN ('pending','uncertain','verification_failed','verified') OR draft_id IS NOT NULL OR message_id IS NOT NULL)
            ORDER BY hold DESC LIMIT 1", [$cases, $attemptIds], [ArrayParameterType::STRING, ArrayParameterType::STRING]);
        return $attempt !== false ? $attempt : null;
    }

    private function hasGmailDraftReceipt(array $cases): bool
    {
        return GmailReceiptSync::available($this->db) && (bool)$this->db->fetchOne("SELECT 1 FROM gmail_sync_receipt
            WHERE finding_id IN (?) AND status='draft' LIMIT 1", [$cases], [ArrayParameterType::STRING]);
    }

    private function waitingStaleGmailHold(array $run): ?string
    {
        if ($hold = $this->gmailAttemptHold($run)) return $hold;
        $details = $run['details'];
        $cases = self::contactBundleCases($run, true);
        if (isset($details['gmailReceipt']) || isset($details['replaceOf']) || $this->hasGmailDraftReceipt($cases)) {
            return 'gmail_draft_created';
        }
        if (isset($details['gmailDispatch']) || isset($details['replaceRequest']) || isset($details['deleteRequest'])) {
            return 'gmail_attempt_in_flight';
        }
        foreach ($cases as $id) {
            if (GmailDraftTracking::unsettled($this->db, $id)) return 'gmail_attempt_in_flight';
        }
        return null;
    }

    private function waitingStaleCause(array $run, Finding $finding): ?string
    {
        $details = $run['details'];
        if ($run['stage'] === 4 && !isset($details['round']) && !isset($details['writer'])
            && (!empty($details['lint']) || !empty($details['lintDryRun']))) {
            // A pre-writing lint hold can also use review_decision.
            return null;
        }
        try {
            $draft = $run['stage'] === 4
                ? $this->emails->draft($finding, $details['round'] ?? '', $details['writer'] ?? '', withReviewMembers: true)
                : $this->validateReviewedEmail($run, $finding);
        } catch (EmailPreparationException|\DomainException $error) {
            if ($error instanceof EmailPreparationException || $run['stage'] === 4 || $error->getMessage() === 'stale') {
                return 'revision_unavailable';
            }
            if ($error->getMessage() === 'second_review_open') return null;
            throw $error;
        }

        $records = self::rejectionRecords($this->db, $run);
        if ($records === []) return null;
        $approval = self::externalReviewApproval($details);
        $approvalVersion = ($approval['runId'] ?? null) === $run['id'] ? ($approval['auditVersion'] ?? 0) : 0;
        if ($approvalVersion > 0 && self::auditPredatesExternalFix($this->db, $records, $draft['jobId'], $approvalVersion)) return 'external_fix_open';

        $contentHash = self::gmailContentHash($draft);
        if (in_array($contentHash, array_column($records, 'contentSha256'), true)) return 'external_fix_open';
        if ($approvalVersion > 0) return null;

        // An older fix may already be part of the writer's inputs. A fix for this writer, or one
        // recorded after its job was queued, could not have been addressed by that revision.
        $writer = $draft['jobId'];
        $queuedAt = $this->db->fetchOne('SELECT created_at FROM ai_text_job WHERE id=?', [$writer]);
        foreach ($records as $fix) {
            if (($fix['writer'] ?? null) === $writer || ($queuedAt !== false && ($fix['at'] ?? 0) > $queuedAt)) {
                return 'external_fix_open';
            }
        }
        return null;
    }

    private function writerRound(string $finding, ?string $job): ?string
    {
        return $this->db->fetchOne('SELECT r.id FROM ai_text_job j JOIN ai_text_round r ON r.id=j.round_id
            WHERE j.id=? AND r.finding_id=?', [$job, $finding]) ?: null;
    }

    /** Recompute the basis for all cases before retrying a stale run with its existing target and budget. */
    private function staleRetrySource(array $run, Finding $finding, bool $replacing = false): ?array
    {
        $details = $run['details'];
        // A draft written for the old basis is retired on retry; a Gmail or Cribrum dispatch keeps its hold,
        // unless the Gmail draft is being replaced by a new version for the new basis.
        if ((isset($details['gmailDispatch']) && !$replacing) || isset($details['cribrumDispatch'])) return null;
        try {
            $machineSql = !empty($details['pilotSql']);
            $basis = $this->basis($finding, $machineSql);
            if (!$basis) return null;
            $members = [];
            foreach (array_keys($details['members'] ?? []) as $id) {
                $member = $this->findings->find($id);
                $memberBasis = $member instanceof Finding ? $this->basis($member, $machineSql) : null;
                if (!$memberBasis || !$this->worklist->contains($id)
                    || !ContactWorklist::openForFirstContact($this->db, $id, null, $details['supersededDrafts'][$id]['attemptId'] ?? null)
                    || ($this->current($id)['id'] ?? null) !== $run['id']) return null;
                $members[$id] = $memberBasis['hash'];
            }
        } catch (\InvalidArgumentException) {
            return null;
        }
        // Grouped cases were bundled under one operator; a changed operator needs a new grouping, not a re-base.
        if ($members && ($this->guard->operator($basis['domain'])['evidenceHash'] ?? null) !== ($details['operatorBasis'] ?? null)) {
            return null;
        }
        return ['from'=>$run['basis'], 'basis'=>$basis['hash'], 'snapshot'=>$basis['snapshot'], 'members'=>$members];
    }

    private function canResearchContactChoice(array $run): bool
    {
        return match ($run['details']['contactChoice']['issue'] ?? null) {
            'contact_choice_no_evidence', 'security_txt_invalid', 'contact_choice_foreign', 'contact_choice_mailbox_evidence',
            'contact_choice_foreign_own_page', 'recipient_mx_missing', 'recipient_mx_null', 'recipient_dns_unknown' => true,
            'contact_choice_changed', 'contact_choice_uncertain', 'contact_choice_confidence', 'contact_choice_failed' =>
                !isset($run['details']['research']['ai_web']) && !$this->db->fetchOne(
                    "SELECT 1 FROM contact_discovery WHERE finding_id=? AND provider='ai_web' LIMIT 1", [$run['finding_id']]),
            default => false,
        };
    }

    /** The failed state of the run's review job, or null while it is pending or carries a verdict. */
    private function reviewFailure(array $details): ?string
    {
        if (!isset($details['review'], $details['round'])) return null;
        $state = $this->db->fetchOne("SELECT state FROM ai_text_job WHERE id=? AND round_id=? AND kind='review'",
            [$details['review'], $details['round']]);
        return !is_string($state) || in_array($state, ['queued', 'running', 'config_changed', ...self::REVIEW_VERDICT_STATES], true) ? null : $state;
    }

    private function writerRetrySource(array $run): ?array
    {
        $details = $run['details'];
        // Retry a received, metered response that failed validation. Unknown and in-flight requests keep their hold.
        $job = $this->db->fetchOne("SELECT j.id FROM ai_text_job j JOIN ai_text_round r ON r.id=j.round_id
                JOIN ai_text_attempt a ON a.job_id=j.id
                WHERE j.id=? AND r.id=? AND r.finding_id=? AND r.state='open'
                AND j.kind='writer' AND j.state='invalid_output' AND j.result IS NULL
                AND a.id=(SELECT id FROM ai_text_attempt WHERE job_id=j.id ORDER BY attempt_no DESC LIMIT 1)
                AND a.state='invalid_output' AND a.finished IS NOT NULL AND a.calculated IS NOT NULL AND a.usage_json IS NOT NULL",
            [$details['writer'] ?? null, $details['round'] ?? null, $run['finding_id']]);
        return $job === false ? null : ['job'=>$job];
    }

    /** Null means a research job can dispatch or a pending request can still deliver a result. */
    private function interruptedResearchSource(array $run, string $domain): ?array
    {
        $details = $run['details'];
        $jobs = $details['research'] ?? [];
        $source = ['basis'=>$run['basis'], 'domain'=>$domain, 'jobs'=>$jobs, 'abandonedJobs'=>[], 'lookups'=>[]];
        // Retain the previous web attempt for compatibility with existing cost attribution.
        if (isset($jobs['ai_web'])) $source['job'] = $jobs['ai_web'];
        foreach ($this->pendingResearchJobs($domain) as $job) {
            if ($this->researchJobInFlight($job)) return null;
            if ($job['finding_id'] === $run['finding_id'] && ($job['worklist_only'] || in_array($job['id'], $jobs, true))) {
                $source['abandonedJobs'][] = $job['id'];
            }
        }
        $scope = RegistrableDomain::forHost($domain) ?? $domain;
        $retryProviders = ['ai_web'=>isset($jobs['ai_web']) || !empty($details['web']),
            'hunter'=>isset($jobs['hunter']) || !empty($details['hunter'])];
        foreach ($retryProviders as $provider => $retryProvider) {
            if (!ContactDiscoveryService::explicitLookupAvailable($this->db, $provider)) continue;
            $lookups = $this->db->iterateAssociative('SELECT id,domain,state,fetched_at FROM '.ContactDiscoveryService::ledger($provider)
                ." WHERE state IN ('pending','unknown') ORDER BY id");
            foreach ($lookups as $lookup) {
                if ((RegistrableDomain::forHost($lookup['domain']) ?? $lookup['domain']) !== $scope) continue;
                if (!ContactLookupRecovery::recoverable($this->lookupRecovery->status($lookup, $provider))) return null;
                if ($retryProvider && $lookup['domain'] === $domain) $source['lookups'][$provider][$lookup['id']] = $lookup['state'];
            }
        }
        if (ContactDiscoveryService::explicitLookupAvailable($this->db, 'ai_web') && $this->budgets !== null) {
            $source['webSettlements'] = $this->budgets->webRetrySettlements($run['finding_id'], $domain,
                array_values(array_filter([$jobs['ai_web'] ?? null, $details['researchRetried']['ai_web'] ?? null])),
                array_keys($source['lookups']['ai_web'] ?? []));
        }
        return $source;
    }

    private function pendingResearchJobs(string $host): iterable
    {
        $scope = RegistrableDomain::forHost($host) ?? $host;
        $jobs = $this->db->iterateAssociative("SELECT id,finding_id,hostname,provider,state,worklist_only,
                ".ContactResearchClaim::deadlineSql()." AS deadline FROM contact_research_job
            WHERE state IN ('queued','running') ORDER BY id");
        foreach ($jobs as $job) {
            if ((RegistrableDomain::forHost($job['hostname']) ?? $job['hostname']) === $scope) yield $job;
        }
    }

    private function researchJobInFlight(array $job): bool
    {
        return $job['state'] === 'running' ? $job['deadline'] > time()
            : !self::dispatchPaused($this->db, $job['id'], $job['provider']);
    }

    public function retryPilot(string $reason, array $preview, string|array|null $host = null, bool $allowRepeat = false,
        ?string $fixHint = null, ?int $auditVersion = null, bool $refreshWeb = false, ?int $webBudget = null,
        ?string $writerRoute = null): int
    {
        if ($webBudget !== null) self::checkWebBudget($webBudget);
        if ($writerRoute !== null) {
            if (!in_array($reason, ['redraft', 'replace_draft'], true) || count((array) $host) !== 1 || count($preview) !== 1) {
                throw new \DomainException('writer_route_override_target');
            }
            $this->validateWriterRouteOverride($writerRoute, array_key_first($preview));
        }
        if ($fixHint !== null) {
            if ($reason !== 'redraft' || count((array) $host) !== 1 || count($preview) !== 1 || ($auditVersion !== null && $auditVersion < 1)) {
                throw new \DomainException('external_fix_target');
            }
            try {
                $fixHint = ReviewRevisionPolicy::fixHint($fixHint);
            } catch (\InvalidArgumentException $error) {
                throw new \DomainException('external_fix_target', previous: $error);
            }
        } elseif ($auditVersion !== null) {
            throw new \DomainException('external_fix_target');
        }
        // The preview reads every candidate run; it runs on a read snapshot, and each run is retried in its own short write.
        $current = SqliteConnection::readTransactional($this->db,
            fn (): array => $this->pilotRetryPreview($reason, $host, $allowRepeat, $fixHint !== null, $auditVersion, $refreshWeb));
        if ($current !== $preview) throw new \DomainException('pilot_retry_changed');
        if ($reason === 'claim_conflict') return $this->retryConflicts($preview);
        $retried = 0;
        foreach ($preview as $id => $candidate) {
            $retried += $this->write(function () use ($reason, $id, $candidate, $allowRepeat, $fixHint, $auditVersion, $refreshWeb, $webBudget, $writerRoute): int {
                $row = $this->db->fetchAssociative('SELECT * FROM disclosure_stage_run WHERE id=?', [$id]);
                $run = $row ? self::decode($row) : null;
                // A run that moved since the preview is left alone.
                if ($run === null || self::revision($run) !== $candidate['revision']) return 0;
                if (in_array($reason, ['stale', 'replace_draft', ...self::INTERRUPTED_RETRY_REASONS], true)
                    && ($this->pilotRetryPreview($reason, $candidate['host'], runId: $id)[$id] ?? null) !== $candidate) return 0;
                if ($reason === 'research_uncertain') {
                    $checked = $this->pilotRetryPreview($reason, $candidate['host'], $allowRepeat, runId: $id)[$id] ?? null;
                    if ($checked === null || $checked['source']['basis'] !== $candidate['source']['basis']) return 0;
                    // Another approved run for this host may already have closed its shared lookup.
                    $candidate = $checked;
                }
                if (in_array($reason, ['redraft','replace_draft'], true) && GmailDraftTracking::unsettled($this->db, $run['finding_id'])) return 0;
                $details = $run['details'];
                $this->reopenBoundObjection($run, $details);
                $source = $candidate['source'];
                $changes = ['state'=>'running','reason'=>null];
                $audit = in_array($reason, ['replace_draft', ...self::INTERRUPTED_RETRY_REASONS], true) ? ['retryReason'=>$reason] : [];
                if ($reason === 'stale') {
                    $changes['basis'] = $source['basis'];
                    $details['snapshot'] = $source['snapshot'];
                    if (isset($details['round']) || $run['state'] === 'waiting') {
                        $case = $this->findings->find($run['finding_id']);
                        if (isset($details['round']) && $case instanceof Finding) $this->rounds->supersede($case, $details['round']);
                        self::resetForRedraft($details, $details['writer'] ?? $details['redraftOf'] ?? null);
                        $changes['stage'] = min($run['stage'], 3);
                        if ($run['state'] === 'waiting' && $this->db->fetchOne('SELECT 1 FROM gmail_draft_attempt WHERE attempt_id=?',
                            [self::gmailAttemptId($run)])) {
                            // Keep a settled attempt as history and give any future draft its own identity.
                            $details['gmailAttemptId'] = (string)Uuid::v7();
                        }
                    }
                    if ($source['members']) $details['members'] = $source['members'];
                    $source = ['from'=>$source['from'], 'basis'=>$source['basis'], 'at'=>time()]
                        + array_intersect_key($source, ['checkpoint'=>true, 'cause'=>true]);
                } elseif ($reason === 'gmail_checkpoint') {
                    $details['gmail'] = 'batch';
                    unset($details['gmailApproved']);
                    $changes += ['stage'=>5, 'target'=>5];
                } elseif (in_array($reason, ['redraft', 'replace_draft'], true)) {
                    if ($reason === 'replace_draft') {
                        $gmail = ($this->gmail)();
                        $attempt = $this->filedReplacementSource($run);
                        if (!$attempt || self::replacementBinding($attempt) !== array_diff_key($source, ['writer'=>true, 'rebase'=>true, 'receiptRevision'=>true, 'round'=>true])
                            || $attempt['receipt_revision'] !== $source['receiptRevision']) return 0;
                        $gmail->markReplacing($attempt);
                        if (isset($details['replaceOf'])) $details['replaceHistory'][] = $details['replaceOf'];
                        $details['replaceOf'] = self::replacementBinding($attempt) + [
                            'at'=>time(),'gmailDispatch'=>$details['gmailDispatch'] ?? null,
                        ];
                        unset($details['gmailDispatch'], $details['gmailReceipt'], $details['draftCheckAt'], $details['feedback']);
                        $changes['target'] = 4;
                    }
                    if (isset($source['rebase'])) {
                        $changes['basis'] = $source['rebase']['basis'];
                        $details['snapshot'] = $source['rebase']['snapshot'];
                        if ($source['rebase']['members']) $details['members'] = $source['rebase']['members'];
                    }
                    if ($fixHint !== null) {
                        self::recordExternalFix($details, $fixHint, $auditVersion, $source['contentSha256'], $source['writer']);
                    }
                    $old = $source['round'] ?? $this->writerRound($run['finding_id'], $source['writer']);
                    $case = $this->findings->find($run['finding_id']);
                    if ($old !== null && $case instanceof Finding) $this->rounds->supersede($case, $old);
                    if ($source['writer'] !== null) {
                        self::resetForRedraft($details, $source['writer']);
                    } else {
                        $details = $this->discardBundleText($run, $details);
                        unset($details['redraftOf']);
                    }
                    $changes['stage'] = 3;
                } elseif ($reason === 'research_again') {
                    // Discovery for the finding can finish without changing the run revision.
                    if ($run['stage'] === 2 && !$this->canResearchContactChoice($run)) return 0;
                    $case = $this->findings->find($run['finding_id']);
                    if ($run['stage'] >= 3 && $case instanceof Finding) {
                        // The old draft and the route the research chose go; the new research decides again.
                        if (isset($details['round'])) $this->rounds->supersede($case, $details['round']);
                        // The new draft needs its own round identity, like a redraft.
                        if (isset($details['writer'])) $details['redraftOf'] = $details['writer'];
                        $this->contacts->clearSuggestion($case);
                        unset($details['round'], $details['writer'], $details['review'], $details['reviewHash'], $details['reviewRetry'], $details['style'],
                            $details['gmailApproved'], $details['autoRevision'], $details['autoRevisions'], $details['output'], $details['contactRevision']);
                    }
                    unset($details['research']['security_txt'], $details['summary']['security_txt'], $details['contactChoice'],
                        $details['platformResearch'], $details['platformDispatch']);
                    if ($refreshWeb) {
                        if ($webBudget !== null) $details['web'] = max($details['web'], $webBudget);
                        // A lookup completed for this host after approval can satisfy the refresh.
                        $source['webCacheThrough'] = $this->db->fetchOne("SELECT id FROM ai_web_domain_lookup
                            WHERE domain=? AND state='completed' ORDER BY rowid DESC LIMIT 1", [strtolower(rtrim($candidate['host'], '.'))]) ?: null;
                        $domainLookup = $this->db->fetchOne("SELECT json_extract(result,'$.metadata.lookup_id') FROM contact_discovery
                            WHERE id=? AND provider='ai_web'", [$source['webLookup']]);
                        $event = ['stage'=>$run['stage'], 'state'=>$run['state'], 'target'=>$run['target'],
                            'reason'=>'refresh_web', 'lookup'=>$source['webLookup'], 'at'=>time()];
                        if (is_string($domainLookup)) $event['domainLookup'] = $domainLookup;
                        $run['history'][] = $event;
                    }
                    if ($refreshWeb || $run['reason'] === 'research_uncertain') {
                        unset($details['research']['ai_web'], $details['summary']['ai_web']);
                    }
                    $changes['stage'] = 1;
                } elseif ($reason === 'review_failed') {
                    $details['reviewRetry'] = $source['job'];
                    unset($details['review'], $details['reviewHash']);
                } elseif ($reason === 'research_uncertain') {
                    foreach ($source['lookups'] as $provider => $lookups) {
                        foreach (array_keys($lookups) as $lookup) {
                            if (!$this->lookupRecovery->resolve($source['domain'], $lookup, $run['finding_id'], $provider)) {
                                throw new \DomainException('pilot_retry_changed');
                            }
                        }
                    }
                    foreach ($source['abandonedJobs'] as $job) {
                        $this->db->executeStatement("UPDATE contact_research_job SET state='failed', lease_until=NULL,error=?
                            WHERE id=? AND state IN ('queued','running')", [ContactResearchError::LEASE, $job]);
                    }
                    foreach ($source['webSettlements'] ?? [] as $settlement) {
                        $this->budgets?->settle($settlement['id'], (int)$settlement['charge']);
                    }
                    unset($source['webSettlements']);
                    if ($webBudget !== null) $details['web'] = max($details['web'] ?? 0, $webBudget);
                    $audit = ['retryReason'=>$reason, 'research'=>$source['jobs'], 'abandonedJobs'=>$source['abandonedJobs'],
                        'lookups'=>$source['lookups'], 'webJobs'=>array_values(array_unique(array_filter([
                            $details['research']['ai_web'] ?? null, $details['researchRetried']['ai_web'] ?? null,
                            $details['pilotRetries']['research_uncertain']['job'] ?? null,
                        ])))];
                    unset($details['research'], $details['summary'], $details['researchRetried'], $details['researchRetryAt']);
                } elseif ($reason === 'writer_failed') {
                    unset($details['round'], $details['writer'], $details['autoRevision']);
                }
                unset($details['error']);
                if ($allowRepeat && ($refreshWeb || isset(self::PILOT_RETRY_STAGES[$reason])) && array_key_exists($reason, $details['pilotRetries'] ?? [])) {
                    $run['history'][] = ['stage'=>$run['stage'], 'state'=>$run['state'], 'target'=>$run['target'],
                        'reason'=>'allow_repeat', 'retryReason'=>$reason, 'at'=>time()];
                }
                $details['pilotRetries'][$reason] = $source;
                if (in_array($reason, ['redraft', 'replace_draft', 'stale', 'research_again', 'writer_failed'], true)) {
                    unset($details['writerRouteOverride']);
                }
                if ($writerRoute !== null) {
                    $audit['writerRouteOverride'] = $details['writerRouteOverride'] = ['profile'=>$writerRoute, 'at'=>time()];
                }
                $this->update($run, $changes, $details, audit: $audit);
                return 1;
            });
        }
        return $retried;
    }

    public function once(): ?array
    {
        $this->phaseMetrics = [];
        if (!$this->available()) return null;
        $renewed = $this->guard->renewDue();
        $result = $this->redraftChangedClaims() ?? $this->advanceOnce() ?? $this->advanceHeldOperatorBundle() ?? $this->retryParkedWriterFix();
        // Check one waiting DNS hold after advancing regular work.
        $retry = $this->retryRecipientDns();
        return $result ?? $retry ?? $renewed;
    }

    /** Counts and elapsed microseconds for the most recent worker pass. */
    public function phaseMetrics(): array
    {
        return $this->phaseMetrics;
    }

    private function recordPhase(string $phase, int $elapsed): void
    {
        $this->phaseMetrics[$phase.'_count'] = ($this->phaseMetrics[$phase.'_count'] ?? 0) + 1;
        $this->phaseMetrics[$phase.'_us'] = ($this->phaseMetrics[$phase.'_us'] ?? 0) + intdiv($elapsed, 1000);
    }

    private function prepareOperatorBundle(string $runId): array
    {
        $started = hrtime(true);
        try {
            return $this->bundleDecisions->prepareRefresh($runId, fn (int $elapsed) => $this->recordPhase('bundle_finder', $elapsed));
        } finally {
            $this->recordPhase('bundle_prepare', hrtime(true) - $started);
        }
    }

    private function bundleVersionCurrent(array $prepared): bool
    {
        if ($this->bundleDecisions->dataVersion() === $prepared['version']) return true;
        $this->phaseMetrics['data_version_discards'] = ($this->phaseMetrics['data_version_discards'] ?? 0) + 1;
        return false;
    }

    private function checkRecipientMx(string $recipient, bool $cache = true): array
    {
        $started = hrtime(true);
        try {
            return ($this->gmail)()->recipientMx($recipient, cache: $cache);
        } finally {
            $this->recordPhase('mx', hrtime(true) - $started);
        }
    }

    private function redraftChangedClaims(): ?array
    {
        $sql = DisclosureClaimChanges::candidatesSql();
        foreach ($this->db->fetchFirstColumn('SELECT id FROM ('.$sql.')') as $id) {
            $result = $this->write(function () use ($sql, $id): ?array {
                $row = $this->db->fetchAssociative($sql.' AND r.id=?', [$id]);
                if (!$row) return null;
                $run = self::decode($row);
                $case = $run['finding_id'];
                $details = $run['details'];
                if (($this->current($case)['id'] ?? null) !== $id || !$this->worklist->contains($case)
                    || $this->grouping->sent($run) || GmailDraftTracking::unsettled($this->db, $case)) return null;
                $finding = $this->findings->find($case);
                if (!$finding instanceof Finding) return null;
                $hasDraft = isset($details['gmailDispatch']) || self::replacing($run);
                $attemptId = $hasDraft ? self::gmailAttemptId($run) : null;
                if (!ContactWorklist::openForFirstContact($this->db, $case, $details['round'], $attemptId)) return null;
                $source = $this->staleRetrySource($run, $finding, $hasDraft);
                if (!$source) return null;
                $gmail = $hasDraft ? ($this->gmail)() : null;
                $attempt = $gmail?->replacementSource($case, $attemptId);
                if ($hasDraft && !$attempt) return null;
                if (($attempt['tracking_status'] ?? null) === 'deleted') {
                    if (isset($details['replaceOf'])) $details['replaceHistory'][] = $details['replaceOf'];
                    unset($details['draftCheckAt'], $details['replaceOf']);
                    return $this->update($run, ['state'=>'waiting','reason'=>'draft_removed'], $details);
                }

                $details['snapshot'] = $source['snapshot'];
                if ($source['members']) $details['members'] = $source['members'];
                unset($details['error'], $details['errorLeadPending'], $details['errorLeadWaitUntil'],
                    $details['cribrumDone'], $details['sqlEvidenceChecked'], $details['sqlChecks']);
                $run = $this->rebase($run, ['basis'=>$source['basis']], $details);
                if ($attempt) {
                    return $this->replaceBundleDraft($run, $details, $gmail, $attempt, reason: 'claims_changed');
                }
                return $this->redraftBundle($run, $details, $run['target'], reason: 'claims_changed');
            });
            if ($result !== null) return $result;
        }
        return null;
    }

    private function advanceOnce(?array $followUp = null): ?array
    {
        $candidate = SqliteConnection::readTransactional($this->db, fn () => $followUp === null
            ? $this->nextCandidate() : $this->contactChoiceCandidate($followUp['job'], $followUp['contactChoiceRevision']));
        $result = null;
        if ($candidate !== null) {
            [$row, $artifacts, $snapshot] = $candidate;
            $snapshot['contactChoiceRevision'] = $followUp['contactChoiceRevision'] ?? null;
            $run = self::decode($row);
            $recipient = $snapshot['recipient'];
            $snapshot['mx'] = $recipient === '' ? null : $this->checkRecipientMx($recipient, cache: false);
            $writerPages = ($snapshot['platform']['hold'] ?? null) === null && ($snapshot['mx']['code'] ?? null) === null
                ? $this->prepareWriterPages($run) : [];
            if ($this->bundleDecisions && $this->bundleCandidates && BundleCandidateFinder::beforeWriter($run)
                && ($run['stage'] >= 2 || array_diff($snapshot['claims']['reservation']['active'] ?? [], [$run['id']]))) {
                $snapshot['operatorBundle'] = $this->prepareOperatorBundle($run['id']);
            }
            try {
                $result = $this->write(fn () => $artifacts->commit(fn () => $this->commitCandidate($row, $writerPages, $snapshot)));
            } catch (UnpreparedStageArtifact) {
                // The source changed during preparation. A later pass reads it afresh.
            }
        }
        if ($result === null) return $followUp === null ? $this->checkDraft() : null;
        if (isset($result['operatorBundle'])) return $this->assessOperatorBundle($result);
        if (isset($result['platformDispatch'])) return $this->runPlatformResearch($result);
        if (isset($result['contactDispatch'])) {
            $choice = $this->runContactSelection($result);
            $revision = $choice['contactChoiceRevision'] ?? null;
            unset($choice['contactChoiceRevision']);
            if ($followUp !== null || $revision === null) return $choice;

            // A targeted pass leaves the regular scan cursor where it was.
            $this->phaseMetrics['contact_followups'] = 1;
            return $this->advanceOnce($choice + ['contactChoiceRevision'=>$revision]) ?? $choice;
        }
        if (isset($result['cribrumDispatch'])) return $this->runCribrum($result);
        if (!isset($result['gmail'])) return $result;

        // The local dispatch intent commits before the bridge reserves the individual create.
        try {
            $receipt = ($this->gmail)()->create($result['finding'], $result['gmail']);
        } catch (EmailPreparationException $error) {
            if (in_array($error->errorCode, ['rejected_content', 'external_fix_open', 'gmail_account_changed'], true)) {
                return $this->write(function () use ($result, $error): array {
                    $run = $this->current($result['finding']->getId());
                    if (($run['id'] ?? null) !== $result['job'] || $run['state'] !== 'running'
                        || !isset($run['details']['gmailDispatch']) || self::gmailAttemptId($run) !== $result['gmail']['attemptId']
                        || ($run['details']['writer'] ?? null) !== $result['gmail']['jobId']) {
                        return ['job'=>$result['job'], 'state'=>'blocked', 'reason'=>$error->errorCode];
                    }
                    $details = $run['details'];
                    if ($error->errorCode === 'gmail_account_changed') {
                        return $this->holdForGmailAccountChange($run, $details, self::gmailContentHash($result['gmail']));
                    }
                    self::reopenRejectedObjection($this->db, $run, $details, self::gmailContentHash($result['gmail']));
                    unset($details['gmailDispatch'], $details['gmailApproved']);
                    $state = $error->errorCode === 'rejected_content' ? 'blocked' : 'waiting';
                    return $this->update($run, ['state'=>$state,'reason'=>$error->errorCode], $details);
                });
            }
            if (in_array($error->errorCode, RecipientDomainCheck::BLOCK_CODES, true)) {
                return $this->write(function () use ($result, $error): array {
                    $finding = $result['finding'];
                    $run = $this->current($finding->getId());
                    if (($run['id'] ?? null) !== $result['job'] || $run['state'] !== 'running') {
                        return ['job'=>$result['job'], 'state'=>'blocked', 'reason'=>$error->errorCode];
                    }
                    $mx = ['domain'=>RecipientDomainCheck::domain($result['gmail']['recipient']),
                        'status'=>$error->outputReason, 'code'=>$error->errorCode];
                    return $this->holdForRecipientMx($run, $finding, $run['details'], $mx);
                });
            }
            $receipt = ['state'=>in_array($error->errorCode, ['operator_contacted','platform_mixed_group','platform_suspected',
                'platform_contact_changed'], true) ? $error->errorCode : 'rejected',
                'safeToRetry'=>$error->errorCode === 'gmail_not_configured'];
        }

        return $this->write(function () use ($result, $receipt): array {
            $finding = $result['finding'];
            $run = $this->current($finding->getId());
            if (!$run || $run['id'] !== $result['job']) return ['job'=>$result['job'],'state'=>'blocked'];
            if (!empty($receipt['safeToRetry']) && in_array($receipt['code'] ?? null, RecipientDomainCheck::BLOCK_CODES, true)
                && $run['state'] === 'running' && self::gmailAttemptId($run) === $receipt['attemptId'] && isset($run['details']['gmailDispatch'])) {
                return $this->holdForRejectedGmailCreate($run, $finding, $result['gmail']['recipient'], $receipt['code']);
            }
            return $this->finishGmail($run, $receipt['state'], $receipt['safeToRetry'] ?? false);
        });
    }

    private function nextCandidate(): ?array
    {
        $rows = $this->scanRows();
        if (!$rows && $this->scanCursor !== 0) {
            $this->scanCursor = $this->scanEnd = 0;
            $rows = $this->scanRows();
        }
        if (!$rows) $this->scanEnd = 0;
        foreach ($rows as $row) {
            $this->scanCursor = (int) $row['scan_id'];
            $run = self::decode($row);
            $candidate = $this->prepareCandidate($row, $run);
            if ($candidate !== null) return $candidate;
        }
        return null;
    }

    private function contactChoiceCandidate(string $id, string $revision): ?array
    {
        $row = $this->db->fetchAssociative("SELECT r.rowid AS scan_id,r.* FROM disclosure_stage_run r
            JOIN finding_contact_route route ON route.finding_id=r.finding_id
            WHERE r.id=:id AND r.stage=2 AND r.state='running' AND route.revision=:revision
                AND json_extract(r.details,'$.contactChoice.revision')=:revision
                AND json_type(r.details,'$.contactDispatch') IS NULL", ['id'=>$id, 'revision'=>$revision]);
        if (!$row || (self::currentRun($this->db, $row['finding_id'])['id'] ?? null) !== $id) return null;
        return $this->prepareCandidate($row, self::decode($row));
    }

    private function prepareCandidate(array $row, array $run): ?array
    {
        $finding = isset($run['details']['gmailDispatch']) ? null : $this->findings->find($run['finding_id']);
        $host = $finding?->getDomain()->getHostname();
        $platform = $host === null ? null : $this->runPlatformStatus($run, $host);
        try {
            if ($this->waiting($run, $platform)) return null;
        } catch (\InvalidArgumentException) {
            // Recheck an invalid binding under the writer before blocking it.
        }
        $artifacts = new StageArtifactReads();
        $claims = $contacts = [];
        $recipient = '';
        if ($host !== null && $platform['hold'] === null) {
            $artifacts->prepare(fn () => $this->prepareArtifacts($run));
            $claims = $this->claimSnapshot($run + ['hostname'=>$host]);
            if ($run['stage'] === 2 && ($claims['reservation']['identity']['scopeState'] ?? null) !== 'unsupported_host') {
                $contacts = $this->contactBundleCandidates($run, $finding, $host, $platform);
                $recipient = isset($run['details']['platform'])
                    ? $this->selectedRecipient($run, $finding) : ($contacts['mailbox'] ?? '');
                if ($contacts) {
                    try {
                        $contacts['plan'] = $this->planContactBundle($run + ['hostname'=>$host], $contacts);
                    } catch (EmailPreparationException|\DomainException|\InvalidArgumentException $error) {
                        // Let the normal stage transition classify the failure after its own checks.
                        $contacts['planError'] = $error;
                    }
                }
            } elseif (self::needsWriterRecipientCheck($run)) {
                $recipient = $this->selectedRecipient($run, $finding);
            }
        }
        $versions = $this->transitionVersions($run, $claims, $contacts);
        return [$row, $artifacts, compact('host', 'claims', 'contacts', 'platform', 'versions', 'recipient')];
    }

    private static function needsWriterRecipientCheck(array $run): bool
    {
        return $run['stage'] === 3 && !isset($run['details']['round'], $run['details']['writer']) && ($run['details']['output'] ?? null) === 'email';
    }

    private function scanRows(): array
    {
        // Bound a rotation even if new runs are appended faster than we can advance them.
        if ($this->scanEnd === 0) {
            $this->scanEnd = (int) $this->db->fetchOne('SELECT MAX(rowid) FROM disclosure_stage_run');
        }
        return $this->db->fetchAllAssociative("SELECT rowid AS scan_id,* FROM disclosure_stage_run NOT INDEXED
            WHERE rowid>? AND rowid<=? AND state='running' ORDER BY rowid LIMIT ".self::SCAN_LIMIT, [$this->scanCursor, $this->scanEnd]);
    }

    private function commitCandidate(array $expected, array $writerPages, array $snapshot): ?array
    {
        $bundle = $snapshot['operatorBundle'] ?? null;
        if ($bundle !== null && !$this->bundleVersionCurrent($bundle)) return null;
        $row = $this->db->fetchAssociative('SELECT rowid AS scan_id,* FROM disclosure_stage_run WHERE id=?', [$expected['id']]);
        if ($row !== $expected) return null;
        $run = self::decode($row);
        try {
            ['host'=>$host, 'claims'=>$claims, 'contacts'=>$contacts, 'platform'=>$platform, 'versions'=>$versions] = $snapshot;
            if ($this->transitionVersions($run, $claims, $contacts) !== $versions
                || ($host !== null && $this->runPlatformStatus($run, $host) !== $platform)
                || ($claims && $this->claimSnapshot($run + ['hostname'=>$host]) !== $claims)
                || (isset($contacts['plan']) && !$this->contactBundleCurrent($contacts['plan'], $contacts['platform']))) return null;
            return $this->waiting($run, $snapshot['platform']) ? null : $this->db->transactional(fn () => $this->step(
                $run, $writerPages, $snapshot['contacts'], $snapshot['claims'], $snapshot['platform'],
                $snapshot['recipient'], $snapshot['mx'], $bundle, $snapshot['contactChoiceRevision'],
            ));
        } catch (EmailPreparationException $error) {
            $reason = match ($error->errorCode) {
                'form_length', 'platform_poc_host_mismatch' => $error->errorCode,
                default => 'case_ineligible',
            };
            return $this->update($run, ['state'=>'blocked','reason'=>$reason]);
        } catch (ReportRoundBillingIssue) {
            return $this->update($run, ['state'=>'blocked','reason'=>'route_budget']);
        } catch (\DomainException|\InvalidArgumentException $error) {
            // Keep the cause so a blocked run can be diagnosed without re-running the step.
            $details = $run['details'];
            $details['stepUnavailable'] = [
                'class'=>(new \ReflectionClass($error))->getShortName(),
                'message'=>mb_substr($error->getMessage(), 0, 300),
                'at'=>time(),
            ];
            return $this->update($run, ['state'=>'blocked','reason'=>'step_unavailable'], $details);
        }
    }

    private function waiting(array $run, ?array $platform): bool
    {
        $details = $run['details'];
        $now = time();
        if (isset($details['gmailDispatch'])) {
            return $details['gmailDispatch'] + 120 > $now && $this->db->fetchOne(
                'SELECT state FROM gmail_draft_attempt WHERE attempt_id=?', [self::gmailAttemptId($run)],
            ) !== 'verified';
        }
        if (($platform['hold'] ?? null) !== null) return false;
        foreach (['contactDispatch', 'cribrumDispatch'] as $dispatch) {
            if (isset($details[$dispatch]['mcp'])) return $this->workerDispatch($run, $dispatch) !== null;
        }
        if ($run['reason'] === 'error_lead_pending' && ErrorLeadQueue::writerWaiting($this->db,
            $details['errorLeadPending'] ?? [], $details['errorLeadWaitUntil'] ?? 0)) return true;
        if (($details['platformDispatch']['until'] ?? 0) > $now) return true;
        if (isset($details['contactDispatch'], $details['contactDispatch']['expires'])) {
            return $details['contactDispatch']['expires'] > $now;
        }
        if (isset($details['cribrumDispatch'], $details['cribrumDispatch']['expires'])) {
            return $details['cribrumDispatch']['expires'] > $now;
        }
        if ($platform !== null && ($details['platform'] ?? null) !== $platform['platform']) return false;
        if ($run['stage'] === 1) {
            foreach (['security_txt', 'ai_web', 'hunter'] as $provider) {
                if (!isset($details['research'][$provider])) {
                    if (($provider === 'ai_web' && ($details['web'] ?? 0) === 0 && $this->mcpRoutes?->researchRevision() === null)
                        || ($provider === 'hunter' && ($details['hunter'] ?? 0) === 0)) continue;
                    break;
                }
                $job = $this->db->fetchAssociative('SELECT state,error,interruption FROM contact_research_job WHERE id=?', [$details['research'][$provider]]);
                $state = $job['state'] ?? false;
                $retryPending = $state === 'failed' && ContactResearchError::retryableInterruption($job)
                    && ($details['researchRetryAt'][$provider] ?? 0) > $now;
                if (in_array($state, ['queued', 'running'], true) || $retryPending) {
                    $finding = $this->findings->find($run['finding_id']);
                    $selected = $finding instanceof Finding ? $this->contacts->state($finding)['selected'] : null;
                    if (!$selected || ($selected['provenance']['mailbox_verified'] ?? true) === false) {
                        return $this->childStillPending($run, $state, $finding, $provider !== 'hunter' && $this->workerWeb($run));
                    }
                    break;
                }
            }
        }
        if (in_array($run['stage'], [3, 4], true)) {
            $jobs = $run['stage'] === 3 ? [$details['writer'] ?? null]
                : [$details['writer'] ?? null, $details['review'] ?? null,
                    ($details['secondReview']['hash'] ?? null) === ($details['reviewHash'] ?? null) ? $details['secondReview']['job'] ?? null : null];
            foreach (array_filter($jobs) as $job) {
                $state = $this->db->fetchOne('SELECT state FROM ai_text_job WHERE id=?', [$job]);
                if (in_array($state, ['queued', 'running'], true)) {
                    return $this->childStillPending($run, $state, $this->findings->find($run['finding_id']));
                }
            }
        }
        return false;
    }

    private function childStillPending(array $run, string|false $state, ?Finding $finding, bool $budgetExempt = false): bool
    {
        $details = $run['details'];
        $machineSql = !empty($details['pilotSql']);
        if (!$finding instanceof Finding || !$this->worklist->contains($run['finding_id'])
            || ($this->basis($finding, $machineSql)['hash'] ?? null) !== $run['basis']) return false;
        foreach ($details['members'] ?? [] as $id => $stored) {
            $member = $this->findings->find($id);
            if (!$member instanceof Finding || !$this->worklist->contains($id)
                || !ContactWorklist::openForFirstContact($this->db, $id, null, $details['supersededDrafts'][$id]['attemptId'] ?? null)
                || ($this->basis($member, $machineSql)['hash'] ?? null) !== $stored) return false;
        }
        $ownDraft = self::replacing($run) ? $details['replaceOf']['attemptId'] : null;
        if (!ContactWorklist::openForFirstContact($this->db, $run['finding_id'], $details['round'] ?? null, $ownDraft)) return false;
        if ($run['stage'] >= 3) {
            $contact = isset($details['platform']) ? $this->grouping->platformContact($run) : $this->contacts->state($finding);
            if (($contact['revision'] ?? null) !== ($details['contactRevision'] ?? null)
                || ($contact['selected']['provenance']['mailbox_verified'] ?? true) === false) return false;
        }

        // A queued child may be stopped by the budget gate, an in-flight one finishes first.
        return $state === 'running' || $budgetExempt || !$this->budgets?->queueBlocked($details['budgetId'] ?? null);
    }

    private function workerWeb(array $run): bool
    {
        return $run['stage'] === 1 && $this->mcpRoutes?->researchRevision() !== null;
    }

    private function prepareArtifacts(array $run): void
    {
        if ($run['stage'] < 3) return;
        $details = $run['details'];
        if (isset($details['gmailDispatch'])) return;
        if (isset($details['cribrumDispatch'])) {
            if (isset($details['cribrumDispatch']['mcp'])) $this->workerDispatch($run, 'cribrumDispatch');
            return;
        }
        $finding = $this->findings->find($run['finding_id']);
        if (!$finding instanceof Finding) return;
        try {
            if ($run['stage'] === 3 && !isset($details['round'], $details['writer'])) {
                if ($this->rounds->unreviewedSqlFinding($finding, array_keys($details['members'] ?? [])) !== null) return;
                if ($this->mcpRoutes?->profile(FindingAnalysisSuggestion::SETTING, 'reviewer')) {
                    $machineSql = !empty($details['pilotSql']);
                    foreach ([$finding->getId(), ...array_keys($details['members'] ?? [])] as $id) {
                        $member = $id === $finding->getId() ? $finding : $this->findings->find($id);
                        if (!$member instanceof Finding) continue;
                        $basis = $this->basis($member, $machineSql);
                        if (($machineSql && !isset($details['sqlChecks'][$id]))
                            || ($basis !== null && self::needsCribrum($details, $id, $basis) !== null)) {
                            $this->cribrum->prefetchObservation($member);
                        }
                    }
                }
                $forForm = ($details['output'] ?? null) === 'form_text';
                $this->rounds->basis($finding, $details['language'], !$forForm, array_keys($details['members'] ?? []),
                    $forForm, !empty($details['pilotSql']) ? $run['id'] : null,
                    bundleRun: isset($details['platform']) || isset($details['evidenceLead']) || isset($details['manualBundle']) ? $run['id'] : null,
                    languageOverride: $details['languageOverride'] ?? null);
            } elseif (isset($details['round'], $details['writer'])) {
                $draft = $this->emails->draft($finding, $details['round'], $details['writer'], withReviewMembers: $run['stage'] >= 4,
                    withLintContext: $run['stage'] >= 4 && $this->settings->emailLintMode() !== 'off');
                if ($run['stage'] === 5 && $draft['channel'] === 'email') {
                    // Resolve DNS before taking the SQLite write lock. The checkpoint checks the validated recipient again.
                    $this->checkRecipientMx($draft['recipient']);
                }
            }
        } catch (EmailPreparationException|\DomainException|\InvalidArgumentException) {
            // The writer rechecks this source. Only that transaction can block a run.
        }
        if ($run['stage'] === 5 && ($details['output'] ?? null) !== 'form_text' && !self::replacing($run)
            && ($details['gmail'] !== 'batch' || !empty($details['gmailApproved']))) {
            ($this->gmail)()->state($finding, !empty($details['pilotSql']) ? $run['id'] : null);
        }
    }

    private function prepareWriterPages(array $run): array
    {
        $details = $run['details'];
        if ($run['stage'] === 3 && !isset($details['round'], $details['writer']) && !isset($details['cribrumDispatch'])) {
            $style = $this->writingStyles?->grantDefault();
        } elseif ($run['stage'] === 4
            && count($details['autoRevisions'] ?? []) < $this->settings->reviewRevisions()
            && $this->hasReviewObjection($details)) {
            $style = $details['style'] ?? null;
        } else {
            return [];
        }
        $finding = $this->findings->find($run['finding_id']);
        if (!$finding instanceof Finding) return [];
        $writerRulesEmail = ($details['output'] ?? null) !== 'form_text' && !isset($details['platform'])
            && ReportRoundService::supportsWriterRules($this->db);
        if (!$writerRulesEmail && EmailWritingBlocks::compositionStyle(['writingStyle'=>$style]) === null) return [];
        if (!isset($details['platform'])
            && ($this->contacts->state($finding)['selected']['provenance']['mailbox_verified'] ?? true) === false) return [];
        $this->guard->renewDue(40); // Two pages with up to three five-second requests each.
        return $this->rounds->prepareWriterPages($finding, $style);
    }

    private function hasReviewObjection(array $details): bool
    {
        return $this->db->fetchOne("SELECT 1 FROM ai_text_job WHERE id IN (?,?) AND state='done'
            AND json_extract(result,'$.verdict')='changes_requested' LIMIT 1",
            [$details['review'] ?? null, $details['secondReview']['job'] ?? null]) !== false;
    }

    private function runCribrum(array $dispatch): array
    {
        $reason = null;
        $receipt = null;
        try {
            $receipt = $this->cribrum->run($dispatch['finding'], $dispatch['language'], budget: $dispatch['budget'],
                sqlCheck: isset($dispatch['sql']), requireSqlEvidence: $dispatch['requireSqlEvidence'] ?? false);
        } catch (FindingFormException) {
            $reason = 'stale';
        } catch (\DomainException $error) {
            $reason = $error->getMessage();
        }

        return $this->write(fn () => $this->finishCribrum($dispatch, $reason, $receipt));
    }

    private function finishCribrum(array $dispatch, ?string $reason, ?array $receipt): array
    {
        $finding = $dispatch['finding'];
        $id = $finding->getId();
        $run = $this->current($id);
        $details = $run['details'] ?? [];
        if (($run['id'] ?? null) !== $dispatch['job'] || ($details['cribrumDispatch']['id'] ?? null) !== $dispatch['cribrumDispatch']) {
            return ['job'=>$dispatch['job'], 'state'=>'blocked'];
        }
        unset($details['cribrumDispatch']);
        if ($reason === null) {
            if (isset($dispatch['sql'])) {
                $basis = $this->basis($finding, true);
                if (($basis['hash'] ?? null) !== $dispatch['basis'] || $basis['sql']['observationId'] !== $receipt['observationId']) {
                    $reason = 'stale';
                } else {
                    $details['sqlChecks'][$id] = $receipt + $dispatch['sql'] + ['snapshot'=>$basis['snapshot']];
                    if ($receipt['evidence'] === []) $reason = DisclosurePilotSql::NO_EVIDENCE;
                }
            } else {
                $details['cribrumDone'][] = $id;
                if (!empty($dispatch['requireSqlEvidence'])) $details['sqlEvidenceChecked'][] = $id;
            }
        }
        $changes = $reason === null || $run['state'] !== 'running' ? [] : ['state'=>'blocked','reason'=>$reason];
        return $this->update($run, $changes, $details);
    }

    private function runContactSelection(array $dispatch): array
    {
        $started = hrtime(true);
        try {
            $outcome = $this->contactSelection->choose($dispatch['contactDispatch'], $dispatch['host'],
                $dispatch['language'], $dispatch['candidates'], $dispatch['budget']);
        } finally {
            $this->recordPhase('contact_model', hrtime(true) - $started);
        }

        return $this->write(fn () => $this->finishContactSelection($dispatch, $outcome));
    }

    private function finishContactSelection(array $dispatch, array $outcome): array
    {
        $finding = $dispatch['finding'];
        $run = $this->current($finding->getId());
        $details = $run['details'] ?? [];
        if (($run['id'] ?? null) !== $dispatch['job'] || ($details['contactDispatch']['id'] ?? null) !== $dispatch['contactDispatch']) {
            return ['job'=>$dispatch['job'], 'state'=>'blocked'];
        }
        unset($details['contactDispatch']);
        if (isset($outcome['model'])) {
            $details['contactChoiceSpend'][] = ['cost'=>$outcome['costMicrousd']];
        }
        if ($run['state'] !== 'running') return $this->update($run, [], $details);
        $selected = $this->contacts->state($finding);
        if ($selected['revision'] !== $dispatch['routeRevision']) return $this->update($run, [], $details);
        if (!$this->basisCurrent($finding, $this->basis($finding, !empty($details['pilotSql'])), $run['basis'])) {
            return $this->update($run, ['state'=>'blocked','reason'=>'stale'], $details);
        }
        $current = $this->contactSelection->candidates($finding, $details['research'] ?? []);
        $usable = $this->modelContactCandidates($current);
        if ($usable !== $dispatch['candidates']) {
            return $this->waitForContact($run, $details, 'contact_choice_changed');
        }
        if (isset($outcome['issue'])) {
            return $this->waitForContact($run, $details, $outcome['issue'],
                $outcome + ['reviewCandidates'=>empty($outcome['primary']) ? array_values($usable) : []]);
        }
        $this->saveContactChoice($finding, $selected['revision'], $outcome, $details);
        return $this->update($run, [], $details) + ['contactChoiceRevision'=>$details['contactChoice']['revision']];
    }

    private function step(array $run, array $writerPages, array $contactCandidates, array $claimSnapshot, ?array $platform,
        string $recipient = '', ?array $mx = null, ?array $bundle = null, ?string $contactChoiceRevision = null): ?array
    {
        // After a crash, only adopt an existing receipt. A lost dispatch intent needs reconciliation.
        if (isset($run['details']['gmailDispatch'])) {
            $receipt = $this->db->fetchAssociative('SELECT state,safe_to_retry,recipient,error_code FROM gmail_draft_attempt WHERE attempt_id=?', [self::gmailAttemptId($run)]);
            if (($receipt['state'] ?? null) === 'verified') return $this->finishGmail($run, 'verified', false);
            if ($run['details']['gmailDispatch'] + 120 > time()) return null;
            if (!empty($receipt['safe_to_retry']) && in_array($receipt['error_code'], RecipientDomainCheck::BLOCK_CODES, true)) {
                $finding = $this->findings->find($run['finding_id']);
                if ($finding instanceof Finding) {
                    return $this->holdForRejectedGmailCreate($run, $finding, $receipt['recipient'], $receipt['error_code']);
                }
            }
            return $this->finishGmail($run, $receipt['state'] ?? 'uncertain', (bool)($receipt['safe_to_retry'] ?? false));
        }
        $details = $run['details'];
        $finding = $this->findings->find($run['finding_id']);
        if (($platform['hold'] ?? null) !== null) return $this->holdForPlatform($run, $platform['hold']);
        if (isset($details['contactDispatch'])) {
            if (isset($details['contactDispatch']['mcp'])) {
                if ($this->workerDispatch($run, 'contactDispatch') !== null) return null;
                $route = $this->mcpRoutes?->profile(ContactSelection::ROUTE);
                $current = $route !== null && StageMcpRoutes::revision($route) === $details['contactDispatch']['mcp'];
                unset($details['contactDispatch']);
                return $this->waitForContact($run, $details, $current ? 'contact_choice_changed' : 'route_contact_choice');
            }
            if ($details['contactDispatch']['expires'] > time()) return null;
            unset($details['contactDispatch']);
            return $this->waitForContact($run, $details, 'contact_choice_uncertain');
        }
        if (isset($details['cribrumDispatch'])) {
            if (isset($details['cribrumDispatch']['mcp'])) {
                if ($this->workerDispatch($run, 'cribrumDispatch') !== null) return null;
                $route = $this->mcpRoutes?->profile(FindingAnalysisSuggestion::SETTING, 'reviewer');
                $current = $route !== null && StageMcpRoutes::revision($route) === $details['cribrumDispatch']['mcp'];
                unset($details['cribrumDispatch']);
                return $this->update($run, ['state'=>'blocked','reason'=>$current ? 'stale' : 'route_cribrum'], $details);
            }
            if ($details['cribrumDispatch']['expires'] > time()) return null;
            unset($details['cribrumDispatch']);
            return $this->update($run, ['state'=>'blocked','reason'=>'cribrum_uncertain'], $details);
        }
        if ($platform !== null && ($restart = $this->refreshPlatformBinding($run, $platform['platform'])) !== null) return $restart;
        if (in_array($run['stage'], [2, 5], true) && $this->guard->needsContactOverride($run)) {
            $this->guard->release($run['id'], 'operator_contacted');
            return $this->update($run, ['state'=>'blocked','reason'=>'operator_contacted'], $details);
        }
        if ($finding instanceof Finding && $run['stage'] === 1 && $run['target'] === 1) {
            $host = strtolower(rtrim($finding->getDomain()->getHostname(), '.'));
            $identity = $this->guard->operator($host);
            if (DisclosureStageGuard::locallyProtected($this->db, array_keys($identity['hostEvidence'] ?? []) ?: [$host])) {
                return $this->update($run, ['state'=>'blocked','reason'=>'legacy_protected'], $details);
            }
        }
        $machineSql = !empty($details['pilotSql']);
        $basis = $finding instanceof Finding ? $this->basis($finding, $machineSql) : null;
        $errorLeadObservations = [];
        if ($run['stage'] === 3 && $run['reason'] === 'error_lead_pending' && !isset($details['round']) && !isset($details['writer'])) {
            // A completed check can still have an open proposal while the bundle waits for another check.
            foreach ($details['errorLeadChecks'] ?? [] as $checks) {
                array_push($errorLeadObservations, ...array_column($checks, 'observation_id'));
            }
            $errorLeadObservations = $errorLeadObservations ?: ($details['errorLeadPending'] ?? []);
        }
        if (!$basis || !$this->stepBasisCurrent($finding, $basis, $run['basis'], $errorLeadObservations) || !$this->worklist->contains($run['finding_id'])) {
            $this->guard->release($run['id'], 'stale');
            return $this->update($run, ['state'=>'blocked','reason'=>'stale']);
        }
        $rebase = $basis['hash'] !== $run['basis'];
        foreach ($details['members'] ?? [] as $memberId => $memberBasis) {
            $member = $this->findings->find($memberId);
            $current = $member instanceof Finding ? $this->basis($member, $machineSql) : null;
            if (!$current || !$this->stepBasisCurrent($member, $current, $memberBasis, $errorLeadObservations) || !$this->worklist->contains($memberId)
                || !ContactWorklist::openForFirstContact($this->db, $memberId, null, $details['supersededDrafts'][$memberId]['attemptId'] ?? null)) {
                $this->guard->release($run['id'], 'stale');
                return $this->update($run, ['state'=>'blocked','reason'=>'stale']);
            }
            if ($current['hash'] !== $memberBasis) {
                $details['members'][$memberId] = $current['hash'];
                $rebase = true;
            }
        }
        if (!$this->workerWeb($run) && $this->budgets?->queueBlocked($details['budgetId'] ?? null)) {
            $pending = match ($run['stage']) {
                1 => $this->db->fetchOne('SELECT state FROM contact_research_job WHERE id=?', [$details['research']['ai_web'] ?? null]),
                3, 4 => $this->db->fetchOne('SELECT state FROM ai_text_job WHERE id=?',
                    [$details[$run['stage'] === 3 ? 'writer' : 'review'] ?? null]),
                default => null,
            };
            if ($pending === 'running') return null;
            return $this->update($run, ['state'=>'blocked','reason'=>'budget_reached']);
        }
        if ($rebase) {
            $details['snapshot'] = $basis['snapshot'];
            $run = $this->rebase($run, ['basis'=>$basis['hash']], $details);
            // Rebuild the proposal from the newly saved basis on the next pass.
            if ($bundle !== null && $run['stage'] >= 2) return ['job'=>$run['id'], 'state'=>$run['state']];
        }
        $ownDraft = self::replacing($run) ? $details['replaceOf']['attemptId'] : null;
        if (($ownDraft !== null && !($this->gmail)()->replacementSource($run['finding_id'], $ownDraft))
            || !ContactWorklist::openForFirstContact($this->db, $run['finding_id'], $details['round'] ?? null, $ownDraft)) {
            return $this->update($run, ['state'=>'blocked','reason'=>'duplicate']);
        }
        if ($run['stage'] >= 2 && $bundle !== null && ($held = $this->holdForOperatorBundle($run, $details, $bundle)) !== null) return $held;
        $claim = $this->guard->reserve($run, $basis['domain'], $claimSnapshot['reservation']);
        $details['coverage'] = $claim['coverage'];
        if ($claim['reason'] === 'claim_conflict') {
            if ($run['stage'] === 1 && $this->canResearchBundlePeer($run, $claimSnapshot['reservation'],
                array_column($bundle['snapshot']['input']['members'] ?? [], 'runId'))) {
                return $this->research($run, $finding, $basis, $details);
            }
            $run['hostname'] = $basis['domain'];
            $run['platformStatus'] = $platform;
            $resolved = $this->applyConflict($run, $this->conflictPlan($run, $claimSnapshot));
            if ($resolved !== null) return $resolved;
        }
        if ($claim['reason']) return $this->update($run, ['state'=>'blocked','reason'=>$claim['reason']], $details);
        if ((isset($details['round']) || ($run['stage'] >= 3 && !empty($details['members'])))
            && ($details['operatorBasis'] ?? null) !== ($claim['operatorBasis'] ?? null)) {
            return $this->update($run, ['state'=>'blocked','reason'=>'stale'], $details);
        }
        $details['operator'] = $claim['operator'];
        $details['operatorBasis'] = $claim['operatorBasis'] ?? null;
        if ($run['stage'] >= 3) {
            $contact = isset($details['platform']) ? $this->grouping->platformContact($run) : $this->contacts->state($finding);
            if (($contact['selected']['provenance']['mailbox_verified'] ?? true) === false) {
                return $this->restartContact($run, $finding, $details, missingMailboxEvidence: true);
            }
            if (($contact['revision'] ?? null) !== ($details['contactRevision'] ?? null)) {
                return $this->restartContact($run, $finding, $details);
            }
            if (self::needsWriterRecipientCheck($run)) {
                if ($this->selectedRecipient($run, $finding) !== $recipient) return null;
                if ($recipient === '') return $this->restartContact($run, $finding, $details);
                if ($mx === null) return null;
                if ($mx['code'] !== null) return $this->holdForRecipientMx($run, $finding, $details, $mx, beforeWriter: true);
                $details['recipientMx'] = $mx;
            }
        }
        if ($rebase && $run['stage'] >= 3 && isset($details['round'])) {
            // The text jobs still refer to the frozen round from before the confirmation.
            $this->rounds->supersede($finding, $details['round']);
            if (isset($details['writer'])) $details['redraftOf'] = $details['writer'];
            unset($details['round'], $details['writer'], $details['review'], $details['reviewHash'], $details['reviewRetry'],
                $details['style'], $details['sameFamily'], $details['secondReview'], $details['gmailApproved'],
                $details['autoRevision'], $details['autoRevisions']);
            return $this->update($run, ['stage'=>3], $details);
        }

        return match ($run['stage']) {
            1 => $this->research($run, $finding, $basis, $details),
            2 => $this->decision($run, $finding, $details, $contactCandidates, $recipient, $mx, $contactChoiceRevision),
            3 => $this->draft($run, $finding, $details, $basis, $writerPages),
            4 => $this->review($run, $finding, $details, $writerPages),
            5 => $this->prepareGmail($run, $finding, $details),
        };
    }

    private function refreshPlatformBinding(array $run, ?string $platform): ?array
    {
        $details = $run['details'];
        $changed = ($details['platform'] ?? null) !== $platform;
        $legacy = isset($details['platformResearch']) && ($details['platformResearch']['sourceChecked'] ?? false) !== true;
        if (!$changed && !$legacy) return null;
        if ($changed) {
            if ($platform === null) {
                unset($details['platform']);
            } else {
                $details['platform'] = $platform;
                $details['gmail'] = 'batch';
            }
        }
        unset($details['platformResearch'], $details['contactRevision'], $details['output'], $details['contactChoice']);
        $this->redraftBundle($run, $details, $run['target'], 1);
        return ['job'=>$run['id'],'state'=>'running'];
    }

    private function mailboxEvidenceChoice(Finding $finding, array $details): array
    {
        return ['issue'=>'contact_choice_mailbox_evidence',
            'reviewCandidates'=>array_values($this->contactSelection->candidates($finding, $details['research'] ?? []))];
    }

    private function restartContact(array $run, Finding $finding, array $details, bool $missingMailboxEvidence = false): array
    {
        if (isset($details['round'])) {
            $this->rounds->invalidateContact($finding, $details['round']);
        }
        unset($details['round'], $details['writer'], $details['review'], $details['reviewHash'], $details['sameFamily'],
            $details['pilotRetries']['writer_failed'], $details['gmailApproved']);
        $details['contactChanged'] = true;
        if ($missingMailboxEvidence) {
            unset($details['deferred'], $details['deferredFor']);
            $details['contactChoice'] = $this->mailboxEvidenceChoice($finding, $details);
            $details['contactChoice']['lockedRouteRevision'] = $this->contacts->state($finding)['revision'];
            return $this->update($run, ['stage'=>2,'state'=>'waiting','reason'=>'contact_decision'], $details);
        }
        return $this->update($run, ['stage'=>2,'state'=>'running','reason'=>null], $details);
    }

    private function holdForRecipientMx(array $run, Finding $finding, array $details, array $mx, bool $beforeWriter = false): array
    {
        if (!isset($details['replaceRequest'])) {
            // Restarting contact invalidates the audit. A pending replacement keeps its exact route and writer.
            self::reopenRejectedObjection($this->db, $run, $details);
            if (isset($details['round'])) $this->rounds->invalidateContact($finding, $details['round']);
            if (isset($details['writer'])) $details['redraftOf'] = $details['writer'];
            unset($details['round'], $details['writer'], $details['review'], $details['reviewHash'], $details['sameFamily'],
                $details['reviewRetry'], $details['secondReview'], $details['style'], $details['autoRevision'], $details['autoRevisions'],
                $details['contactRevision'], $details['output']);
            $details['contactChanged'] = true;
        }
        unset($details['gmailApproved'], $details['gmailDispatch'], $details['deferred'], $details['deferredFor']);
        $details['recipientMx'] = $mx;
        $issue = $beforeWriter ? 'recipient_mx_missing' : $mx['code'];
        $details['contactChoice'] = [
            'issue'=>$issue,
            'revision'=>$this->contacts->state($finding)['revision'],
            'reviewCandidates'=>array_values($this->contactSelection->candidates($finding, $details['research'] ?? [])),
        ];
        if ($mx['status'] === 'unknown' && $mx['domain'] !== null) {
            $details['contactChoice']['dnsRetryAt'] = time() + RecipientDomainCheck::RETRY_SECONDS;
        }
        $this->update($run, ['stage'=>2,'state'=>'waiting','reason'=>'contact_decision'], $details);
        return ['job'=>$run['id'], 'state'=>'waiting', 'reason'=>$issue];
    }

    private function holdForRejectedGmailCreate(array $run, Finding $finding, string $recipient, string $code): array
    {
        $details = $run['details'];
        $details['gmailAttemptId'] = Uuid::v7()->toRfc4122();
        return $this->holdForRecipientMx($run, $finding, $details, ['domain'=>RecipientDomainCheck::domain($recipient),
            'status'=>match ($code) {
                'recipient_dns_unknown' => 'unknown',
                'recipient_mx_null' => 'mx_null',
                default => 'mx_missing',
            }, 'code'=>$code]);
    }

    private function selectedRecipient(array $run, Finding $finding): string
    {
        if (isset($run['details']['platform'])) return $this->grouping->platformContact($run)['destination'] ?? '';
        $route = $this->contacts->state($finding)['selected'];
        return ($route['channel'] ?? null) === 'email' ? $route['destination'] : '';
    }

    /** @return list<string> Recipients of active runs before or during Gmail preparation. */
    public function openRecipients(): array
    {
        if (!$this->available()) return [];
        $rows = $this->db->fetchAllAssociative("SELECT r.* FROM disclosure_stage_run r JOIN finding f ON f.id=r.finding_id
            WHERE r.rowid=(SELECT MAX(latest.rowid) FROM disclosure_stage_run latest WHERE latest.finding_id=r.finding_id)
                AND (r.reason IS NULL OR r.reason NOT IN (?))
                AND f.reported_at IS NULL AND f.contacted_at IS NULL AND f.notified_owner_at IS NULL",
            [DisclosureStageGuard::CLOSED_REASONS], [ArrayParameterType::STRING]);
        $recipients = [];
        foreach ($rows as $row) {
            $finding = $this->findings->find($row['finding_id']);
            if ($finding instanceof Finding) {
                $recipient = MailboxOpenDrafts::normalize($this->selectedRecipient(self::decode($row), $finding));
                if (filter_var($recipient, FILTER_VALIDATE_EMAIL)) $recipients[$recipient] = true;
            }
        }
        return array_keys($recipients);
    }

    private function retryRecipientDns(): ?array
    {
        $row = $this->db->fetchAssociative("SELECT * FROM disclosure_stage_run WHERE ".self::RECIPIENT_DNS_RETRY_DUE."
            ORDER BY json_extract(details,'$.contactChoice.dnsRetryAt'), rowid LIMIT 1", ['now'=>time()]);
        if (!$row) return null;
        $run = self::decode($row);
        $finding = $this->findings->find($run['finding_id']);
        $recipient = $finding instanceof Finding ? $this->selectedRecipient($run, $finding) : '';
        $beforeWriter = ($run['details']['contactChoice']['issue'] ?? null) === 'recipient_mx_missing';
        $mx = RecipientDomainCheck::domain($recipient) !== ($run['details']['recipientMx']['domain'] ?? null)
            ? null : $this->checkRecipientMx($recipient, cache: !$beforeWriter);
        return $this->write(function () use ($run, $finding, $recipient, $mx, $beforeWriter): ?array {
            $stored = $this->runById($run['id']);
            if ($stored === null || self::revision($run) !== self::revision($stored)) return null;
            $details = $run['details'];
            unset($details['contactChoice']['dnsRetryAt']);
            if ($mx === null || ($this->current($run['finding_id'])['id'] ?? null) !== $run['id']
                || ($finding instanceof Finding && $this->selectedRecipient($run, $finding) !== $recipient)) {
                return $this->update($run, [], $details);
            }
            $details['recipientMx'] = $mx;
            if ($mx['code'] === null) {
                unset($details['contactChoice']['issue']);
                if (isset($details['replaceRequest'])) {
                    return $this->update($run, ['stage'=>4,'state'=>'waiting','reason'=>'replace_ready'], $details);
                }
                return $this->update($run, ['state'=>'running','reason'=>null], $details);
            }
            $details['contactChoice']['issue'] = $beforeWriter ? 'recipient_mx_missing' : $mx['code'];
            if ($mx['status'] === 'unknown') $details['contactChoice']['dnsRetryAt'] = time() + RecipientDomainCheck::RETRY_SECONDS;
            return $this->update($run, [], $details);
        });
    }

    private function platformResearch(array $run, array $details): ?array
    {
        if ($this->grouping->platformContact($run) !== null) return $this->complete($run, $details);
        if (isset($details['platformResearch'])) return $this->waitForContact($run, $details, 'platform_contact_missing');
        if (($details['platformDispatch']['until'] ?? 0) > time()) return null;
        $dispatch = ['id'=>(string)Uuid::v7(), 'until'=>time()+120];
        $details['platformDispatch'] = $dispatch;
        $this->update($run, [], $details);
        return ['job'=>$run['id'], 'platformDispatch'=>$dispatch['id'], 'domain'=>$details['platform']];
    }

    private function runPlatformResearch(array $dispatch): array
    {
        $result = $this->research->discoverPlatform($dispatch['domain']);
        return $this->write(function () use ($dispatch, $result): array {
            $run = $this->runById($dispatch['job']);
            $details = $run['details'] ?? [];
            if (($details['platformDispatch']['id'] ?? null) !== $dispatch['platformDispatch']) {
                return ['job'=>$dispatch['job'], 'state'=>'blocked'];
            }
            unset($details['platformDispatch']);
            $details['platformResearch'] = ['domain'=>$dispatch['domain'],'sourceChecked'=>true] + $result;
            $details['platformResearch']['expires'] ??= (new \DateTimeImmutable('+7 days'))->format(DATE_ATOM);
            $details['platformResearchFetchedAt'] = (new \DateTimeImmutable())->format(DATE_ATOM);
            return $this->update($run, [], $details);
        });
    }

    private function research(array $run, Finding $finding, array $basis, array $details): ?array
    {
        if (isset($details['platform'])) {
            return $this->platformResearch($run, $details);
        }
        $selected = $this->contacts->state($finding)['selected'];
        if ($selected && ($selected['provenance']['mailbox_verified'] ?? true) === true) return $this->complete($run, $details);
        $summary = [];
        $hasUsable = false;
        $worker = $this->mcpRoutes?->researchRevision();
        foreach (['security_txt','ai_web','hunter'] as $provider) {
            if (!isset($details['research'][$provider])) {
                if ($provider === 'ai_web' && $details['web'] === 0 && $worker === null) continue;
                if ($provider === 'hunter' && $details['hunter'] === 0) continue;
                $web = $provider === 'ai_web' ? ($worker === null ? $this->board->webSettings(true) : ['revision'=>$worker]) : null;
                if (!isset($details['pilotRetries']['research_again']) && !isset($details['pilotRetries']['research_uncertain'])
                    && !isset($details['researchRetried'][$provider])
                    && ($provider !== 'ai_web' || $web !== null)) {
                    $cached = $this->grouping->reuseResearch($finding, $basis, $provider, $web['revision'] ?? null);
                    if ($cached !== null) {
                        $details['research'][$provider] = $cached;
                        return $this->update($run, [], $details);
                    }
                }
                if ($provider === 'ai_web' && $worker === null) {
                    $remaining = $details['web'] - ($this->budgets?->caseWebSpent($run['finding_id']) ?? 0);
                    if ($remaining < ($web['reservation'] ?? OpenAiWebContactProvider::STAGE_RESERVATION_MICROUSD)) {
                        if (isset($details['pilotRetries']['research_uncertain'])) {
                            return $this->update($run, ['state'=>'blocked','reason'=>'budget_pending'], $details);
                        }
                        if ($hasUsable) return $this->complete($run, $details);
                        return $this->update($run, ['state'=>'blocked','reason'=>'research_budget'], $details);
                    }
                    if (!$web && $hasUsable) return $this->complete($run, $details);
                    if (!$web) return $this->update($run, ['state'=>'blocked','reason'=>'route_contact'], $details);
                }
                if ($provider === 'hunter' && $this->guard->hunterReservedHundredths($run['id']) + 100 > 100 * $details['hunter']) {
                    return $this->update($run, ['state'=>'blocked','reason'=>'research_budget'], $details);
                }
                if ($provider === 'hunter' && $worker !== null && $this->budgets?->queueBlocked($details['budgetId'] ?? null)) {
                    return $this->update($run, ['state'=>'blocked','reason'=>'budget_reached'], $details);
                }
                if ($provider === 'hunter' && !$this->hunter->configured()) {
                    return $this->update($run, ['state'=>'blocked','reason'=>'route_contact'], $details);
                }
                if (isset($details['pilotRetries']['research_uncertain'])) {
                    foreach ($this->pendingResearchJobs($basis['domain']) as $pending) {
                        if ($pending['finding_id'] !== $run['finding_id'] && $this->researchJobInFlight($pending)) return null;
                    }
                }
                try {
                    $details['research'][$provider] = match ($provider) {
                        'security_txt' => $this->research->enqueueWorklist($finding, $basis['domain']),
                        'ai_web' => $this->research->enqueueWorklistWeb($finding, $basis['domain'], $basis['fingerprint'], false, $web['revision']),
                        'hunter' => $this->research->enqueueWorklistHunter($finding, $basis['domain'], $basis['fingerprint'], false),
                    };
                } catch (ContactResearchCooldown) {
                    // The previous lookup for this case is less than a minute old: ask again on a later step.
                    return null;
                }
                return $this->update($run, [], $details);
            }
            $job = $this->db->fetchAssociative('SELECT j.state,j.error,j.interruption,d.result FROM contact_research_job j
                LEFT JOIN contact_discovery d ON d.id=j.id WHERE j.id=?', [$details['research'][$provider]]);
            if ($provider === 'hunter' && ($job['state'] ?? null) === 'queued' && $this->budgets?->queueBlocked($details['budgetId'] ?? null)) {
                return $this->update($run, ['state'=>'blocked','reason'=>'budget_reached'], $details);
            }
            if (in_array($job['state'] ?? null, ['queued','running'], true)) return null;
            // A timed-out lookup is asked once more after a short pause.
            if (($job['state'] ?? null) === 'failed' && ContactResearchError::retryableInterruption($job)
                && !isset($details['researchRetried'][$provider]) && in_array($provider, ['security_txt', 'ai_web'], true)) {
                $retryAt = $details['researchRetryAt'][$provider] ?? null;
                if ($retryAt === null) {
                    $details['researchRetryAt'][$provider] = time() + self::RESEARCH_RETRY_DELAY;
                    return $this->update($run, [], $details);
                }
                if ($retryAt > time()) return null;
                $details['researchRetried'][$provider] = $details['research'][$provider];
                unset($details['research'][$provider], $details['researchRetryAt'][$provider], $details['summary'][$provider]);
                return $this->update($run, [], $details);
            }
            $outcome = json_decode($job['result'] ?? 'null', true, flags: JSON_THROW_ON_ERROR) ?? [];
            $summary[$provider] = ['state'=>$outcome['status'] ?? $job['state'] ?? 'unknown', 'contacts'=>count($outcome['contacts'] ?? [])];
            $details['summary'] = $summary;
            if (ContactRouteService::suggestionCurrent($outcome)) {
                $candidates = $this->contactSelection->candidates($finding, $details['research']);
                $usable = array_filter($candidates, static fn (array $entry): bool => $entry['usable']);
                $manual = in_array('foreign_domain_own_contact_page', array_column($candidates, 'reason'), true);
                $hasUsable = $usable !== [] || $manual;
                if (ContactSelection::officialChoice($candidates) !== null || ($provider !== 'security_txt' && $usable)
                    || $manual || ($usable && $details['web'] === 0 && $worker === null)) return $this->complete($run, $details);
            }
            if ($provider === 'ai_web' && in_array($job['error'] ?? null, [ContactResearchError::WEB_ROUTE_CHANGED, ContactResearchError::WEB_ROUTE_MISSING], true)) {
                if ($hasUsable) return $this->complete($run, $details);
                return $this->update($run, ['state'=>'blocked','reason'=>'route_contact'], $details);
            }
            if ($provider !== 'security_txt' && (($job['state'] ?? '') !== 'completed' || !in_array($outcome['status'] ?? '', ['found','not_found'], true))) {
                $details['error'] = ContactResearchQueue::failureReason($job['error'] ?? null, $outcome);
                if ($hasUsable) return $this->complete($run, $details);
                return $this->update($run, ['state'=>'blocked','reason'=>'research_uncertain'], $details);
            }
            if ($provider === 'ai_web' && $hasUsable) return $this->complete($run, $details);
        }
        return $this->complete($run, $details);
    }

    private function decision(array $run, Finding $finding, array $details, array $contactCandidates, string $recipient, ?array $mx,
        ?string $contactChoiceRevision): ?array
    {
        if (isset($details['platform'])) {
            $contact = $this->grouping->platformContact($run);
            if ($contact === null) return $this->waitForContact($run, $details, 'platform_contact_missing');
            return $this->completeDecision($run, ['revision'=>$contact['revision'],
                'selected'=>['channel'=>'email','destination'=>$contact['destination']]], $details, $contactCandidates, $recipient, $mx);
        }
        $selected = $this->contacts->state($finding);
        $provenance = $selected['selected']['provenance'] ?? null;
        $verified = $provenance !== null && ($provenance['mailbox_verified'] ?? true) === true;
        if ($contactChoiceRevision !== null && ($selected['revision'] !== $contactChoiceRevision || !$verified)) return null;
        if ($verified) {
            if (($provenance['source_current'] ?? true) !== true
                || !ContactRouteService::suggestionCurrent(['status'=>'found', 'expires'=>$provenance['expires'] ?? null])) {
                return $this->waitForContact($run, $details, 'contact_choice_changed');
            }
            return $this->completeDecision($run, $selected, $details, $contactCandidates, $recipient, $mx);
        }
        $candidates = $this->contactSelection->candidates($finding, $details['research'] ?? []);
        $choice = ContactSelection::officialChoice($candidates);
        if ($choice !== null) {
            $this->saveContactChoice($finding, $selected['revision'], $choice, $details);
            return $this->completeDecision($run, $this->contacts->state($finding), $details, $contactCandidates, $recipient, $mx);
        }
        $securityTxt = $details['summary']['security_txt']['state'] ?? null;
        // A published but invalid or expired security.txt is the operator's stated channel: a person decides, no other candidate stands in.
        if (in_array($securityTxt, ['invalid', 'expired'], true)) {
            return $this->waitForContact($run, $details, 'security_txt_invalid', ['reviewCandidates'=>array_values($candidates)]);
        }
        $carriers = array_filter($candidates, static fn (array $entry): bool =>
            isset($entry['origin']) && $entry['usable'] && !$entry['scoped'] && !ContactSelection::roleMailbox($entry['address']));
        if (!$carriers && in_array('foreign_domain_own_contact_page', array_column($candidates, 'reason'), true)) {
            return $this->waitForContact($run, $details, 'contact_choice_foreign_own_page', ['reviewCandidates'=>array_values($candidates)]);
        }
        $usable = $this->modelContactCandidates($candidates);
        if ($usable === null) {
            return $this->waitForContact($run, $details, 'contact_choice_scoped', ['reviewCandidates'=>array_values($candidates)]);
        }
        if (!$usable) {
            $issue = array_column($candidates, 'missingMailboxEvidence') ? 'contact_choice_mailbox_evidence'
                : ($candidates ? 'contact_choice_foreign' : 'contact_choice_no_evidence');
            return $this->waitForContact($run, $details, $issue, ['reviewCandidates'=>array_values($candidates)]);
        }
        if ($profile = $this->mcpRoutes?->profile(ContactSelection::ROUTE)) {
            $details['contactDispatch'] = [
                'id'=>(string)Uuid::v7(), 'mcp'=>StageMcpRoutes::revision($profile),
                'routeRevision'=>$selected['revision'], 'binding'=>self::contactWorkerBinding($usable, $this->contactSelection->settings()),
            ];
            return $this->update($run, [], $details);
        }
        $this->guard->renewDue(85); // The contact model can take up to 75 seconds in total.
        $dispatch = ['id'=>(string)Uuid::v7(), 'expires'=>time() + 120];
        $details['contactDispatch'] = $dispatch;
        $this->update($run, [], $details);
        return ['job'=>$run['id'], 'finding'=>$finding, 'contactDispatch'=>$dispatch['id'],
            'host'=>$finding->getDomain()->getHostname(), 'language'=>$details['language'], 'budget'=>$details['budgetId'] ?? null,
            'candidates'=>$usable, 'routeRevision'=>$selected['revision']];
    }

    private function modelContactCandidates(array $candidates): ?array
    {
        $usable = array_filter($candidates, static fn (array $entry): bool => $entry['usable']);
        $general = ContactSelection::withoutScoped($usable);
        if ($general === null) return null;
        $ranked = ContactSelection::emailFirst($general);
        $preferred = array_filter($ranked, static fn (array $entry): bool => $entry['channel'] === 'email'
            && in_array($entry['sourceType'], ['contact_page', 'contact', 'imprint'], true) && !ContactSelection::roleMailbox($entry['address']));
        if (!$preferred) return $ranked;
        return array_filter($ranked, static fn (array $entry): bool =>
            ContactSelection::sourceRank($entry['sourceType']) <= ContactSelection::sourceRank('contact_page'));
    }

    private static function contactWorkerBinding(array $candidates, array $settings): string
    {
        return hash('sha256', ReportRoundCatalog::json([$candidates, $settings['allowCc'], $settings['confidence']]));
    }

    /** Rebuild an existing stage handoff against the current case, route and evidence. */
    public function workerDispatch(array $run, string $kind): ?array
    {
        $details = $run['details'];
        $stored = $details[$kind] ?? [];
        $contact = $kind === 'contactDispatch';
        if (!isset($stored['mcp']) || $run['state'] !== 'running' || $run['stage'] !== ($contact ? 2 : 3)
            || ($current = $this->current($run['finding_id'])) === null || $current['id'] !== $run['id']
            || DisclosureStageQueue::dispatchPaused($this->db, $stored['id'], $kind)) return null;
        $profile = $contact ? $this->mcpRoutes?->profile(ContactSelection::ROUTE)
            : $this->mcpRoutes?->profile(FindingAnalysisSuggestion::SETTING, 'reviewer');
        if ($profile === null || StageMcpRoutes::revision($profile) !== $stored['mcp']) return null;
        $lead = $this->findings->find($run['finding_id']);
        if (!$lead instanceof Finding || !$this->childStillPending($run, 'running', $lead)) return null;
        $language = $details['language'];
        $dispatch = ['job'=>$run['id'], $kind=>$stored['id'], 'language'=>$language];
        if ($contact) {
            $selected = $this->contacts->state($lead);
            if ($selected['revision'] !== $stored['routeRevision'] || $this->guard->needsContactOverride($run)) return null;
            $candidates = $this->modelContactCandidates($this->contactSelection->candidates($lead, $details['research'] ?? []));
            $settings = $this->contactSelection->settings();
            if (!$candidates || self::contactWorkerBinding($candidates, $settings) !== $stored['binding']) return null;
            $host = $lead->getDomain()->getHostname();
            $dispatch += ['finding'=>$lead, 'host'=>$host, 'routeRevision'=>$selected['revision'],
                'candidates'=>$candidates, 'confidence'=>$settings['confidence']];
            return ContactSelection::request($host, $language, $candidates, $settings['allowCc']) + compact('profile', 'dispatch');
        }

        $finding = $stored['finding'] === $lead->getId() ? $lead : $this->findings->find($stored['finding']);
        if (!$finding instanceof Finding || ($finding !== $lead && !isset($details['members'][$stored['finding']]))) return null;
        $dispatch += ['finding'=>$finding] + $stored['options'];
        try {
            $packet = $this->cribrum->prepare($finding, $language, $profile, $this->cribrum->settings()['excerpt'],
                $stored['analysisRevision'], isset($dispatch['sql']), $dispatch['requireSqlEvidence'] ?? false);
        } catch (\DomainException|FindingFormException) {
            return null;
        }
        return $packet['skip'] ? null : $packet + compact('profile', 'dispatch');
    }

    public function finishWorkerDispatch(string $kind, array $packet, string $answer): void
    {
        $dispatch = $packet['dispatch'];
        if ($kind === 'contactDispatch') {
            $selection = ContactSelection::validate(json_decode($answer, true, 6, JSON_THROW_ON_ERROR), $packet['input']);
            $outcome = ContactSelection::resolve($selection, $dispatch['candidates'], $dispatch['host'], $dispatch['confidence'],
                ['model'=>$packet['profile']['model'], 'method'=>'model', 'costMicrousd'=>0]);
            $this->finishContactSelection($dispatch, $outcome);
            return;
        }
        $result = FindingAnalysisOutput::validate(json_decode($answer, false, 8, JSON_THROW_ON_ERROR), $packet['input']);
        $receipt = $this->cribrum->store($dispatch['finding'], $dispatch['language'], $packet['analysis'], $result,
            $packet['receipt'], isset($dispatch['sql']));
        $issue = !empty($dispatch['requireSqlEvidence']) && !$receipt['evidence'] ? 'cribrum_sql_unsupported' : null;
        $this->finishCribrum($dispatch, $issue, $receipt);
    }

    private function saveContactChoice(Finding $finding, string $revision, array $choice, array &$details): void
    {
        $primary = $choice['primary'];
        $this->contacts->save($finding, ['mode'=>'suggestion','revision'=>$revision,
            'attempt_id'=>$primary['attempt'],'contact_index'=>(string)$primary['index'],'confirm_foreign_source'=>'1'], automatic: true);
        $details['contactChoice'] = $choice + ['revision'=>$this->contacts->state($finding)['revision']];
    }

    private function waitForContact(array $run, array $details, string $issue, array $choice = []): array
    {
        $details['contactChoice'] = ['issue'=>$issue] + ($choice ?: ($details['contactChoice'] ?? []));
        // The route active when the block was raised ('none' without one): only a later choice releases it from the CLI.
        $finding = $this->findings->find($run['finding_id']);
        $details['contactChoice']['lockedRouteRevision'] = $finding instanceof Finding ? $this->contacts->state($finding)['revision'] : 'none';
        $operational = in_array($issue, ['route_contact_choice','contact_choice_cost','provider_budget','route_budget','budget_reached'], true);
        $reason = $operational || $issue === 'platform_contact_missing' ? $issue : 'contact_decision';
        return $this->update($run, ['state'=>$operational ? 'blocked' : 'waiting','reason'=>$reason], $details);
    }

    private function completeDecision(array $run, array $lead, array $details, array $contactCandidates, string $recipient, ?array $mx): array
    {
        $finding = $this->findings->find($run['finding_id']);
        if ($lead['selected']['channel'] === 'email' && $finding instanceof Finding) {
            if ($mx === null || $lead['selected']['destination'] !== $recipient) return $this->update($run, [], $details);
            if ($mx['code'] !== null) {
                return $this->holdForRecipientMx($run, $finding, $details, $mx, beforeWriter: !isset($details['replaceRequest']));
            }
            $details['recipientMx'] = $mx;
            if (in_array($details['contactChoice']['issue'] ?? null, RecipientDomainCheck::BLOCK_CODES, true)) {
                unset($details['contactChoice']['issue'], $details['contactChoice']['dnsRetryAt']);
            }
            if (isset($details['replaceRequest'])) {
                return $this->update($run, ['stage'=>4,'state'=>'waiting','reason'=>'replace_ready'], $details);
            }
            $run['hostname'] = $finding->getDomain()->getHostname();
            if (!isset($details['platform']) && strcasecmp($contactCandidates['mailbox'] ?? '', $lead['selected']['destination']) !== 0) {
                return $this->update($run, [], $details);
            }
            if (isset($contactCandidates['planError'])) throw $contactCandidates['planError'];
            $plan = $contactCandidates['plan'] ?? null;
            if ($plan === null || $run['basis'] !== $plan['basis'] || ($details['members'] ?? []) !== $plan['members']) {
                return $this->update($run, [], $details);
            }
            if (!empty($plan['stale'])) {
                $this->guard->release($run['id'], 'stale');
                return $this->update($run, ['state'=>'blocked','reason'=>'stale'], $details);
            }
            $grouped = $this->applyContactBundle($run, $details, $plan);
            if (($grouped['followUpOf'] ?? null) !== null) {
                $this->guard->release($run['id'], 'follow_up_contact');
                return $this->update($run, ['state'=>'blocked','reason'=>'follow_up_contact'], $grouped);
            }
            if (isset($grouped['platformBundlePending'])) {
                return $this->update($run, ['state'=>'blocked','reason'=>'platform_bundle_pending'], $grouped);
            }
            $details = $grouped;
        }
        foreach (isset($details['platform']) ? [] : array_keys($details['members'] ?? []) as $id) {
            $member = $this->findings->find($id);
            if (isset($details['sharedContact'][$id])) {
                $this->inheritBundleContact(array_replace($run, ['details'=>$details]), $member, isset($details['preChoiceMembers'][$id]));
            }
            $contact = $this->contacts->state($member)['selected'] ?? [];
            if (($contact['channel'] ?? '') !== 'email' || $lead['selected']['channel'] !== 'email'
                || ($contact['provenance']['source_current'] ?? true) !== true
                || (strcasecmp($lead['selected']['destination'], $contact['destination']) !== 0
                    && !$this->authorizedBundleContact($run, $member))) {
                return $this->update($run, ['state'=>'waiting','reason'=>'bundle_contact'], $details);
            }
        }
        if (isset($details['contactChoice']['issue']) && ($details['contactChoice']['revision'] ?? null) !== $lead['revision']) {
            $details['contactChoice']['overridden'] = true;
        }
        $details['contactRevision'] = $lead['revision'];
        $details['output'] = $lead['selected']['channel'] === 'web' ? 'form_text' : 'email';
        if (!empty($details['pilotSql']) && $run['target'] >= 3) {
            $check = $this->checkPilotSql($run, $details);
            if ($check !== null) return $check;
        }
        return $this->complete($run, $details);
    }

    private function planContactSplits(array $run, string $mailbox, array $owners): array
    {
        $splits = [];
        $details = $run['details'];
        $scope = $this->grouping->scope($run['hostname'], $run['finding_id']);
        foreach ($details['members'] ?? [] as $id => $hash) {
            $member = $this->findings->find($id);
            if (!$member instanceof Finding || isset($details['supersededDrafts'][$id])) continue;
            $memberScope = $this->grouping->scope($member->getDomain()->getHostname(), $id);
            $contact = $this->contacts->state($member)['selected'];
            $differentMailbox = $contact !== null && (($contact['channel'] ?? null) !== 'email'
                || strcasecmp($mailbox, $contact['destination']) !== 0) && !DisclosureGrouping::sameOperator($scope, $memberScope);
            if (!$differentMailbox && !DisclosureGrouping::differentOperators($scope, $memberScope)) continue;
            if (($contact['channel'] ?? null) === 'email' && strcasecmp($mailbox, $contact['destination']) === 0
                && !isset($contact['provenance']['bundle_source'])) continue;
            $basis = $this->basis($member, !empty($details['pilotSql']));
            if (!$basis || $basis['hash'] !== $hash) continue;
            $previous = $this->db->fetchAssociative('SELECT * FROM disclosure_stage_run WHERE finding_id=? AND basis=?', [$id, $hash]);
            $latest = $this->latestRunRows([$id])[0]['id'] ?? null;
            $splits[$id] = ['basis'=>$hash,'snapshot'=>$basis['snapshot'],'operatorBasis'=>$memberScope['operatorBasis'],
                'previous'=>$previous ?: null,
                'reopen'=>($owners[$id] ?? null) === $run['id'] && (!$previous || $latest === $previous['id'])];
        }
        return $splits;
    }

    private static function withoutSplitMembers(array $details, array $splits): array
    {
        foreach (array_keys($splits) as $id) {
            unset($details['members'][$id], $details['sharedContact'][$id], $details['preChoiceMembers'][$id]);
        }
        return $details;
    }

    private function applyContactSplits(array $run, array $details, array $splits): array
    {
        if (!$splits) return $details;
        $details = self::withoutSplitMembers($details, $splits);
        $policy = array_intersect_key($details, array_flip(['hunter','web','gmail','language','profile','ruleCatalog',
            'rule','ruleRevision','budgetId','cribrumAi','pilotSql','pilotGroup']));
        $changes = ['stage'=>1,'target'=>$run['target'],'state'=>'running','reason'=>null];
        foreach ($splits as $id => $split) {
            if (!$split['reopen']) continue;
            $this->contacts->clearInheritedBundleContact($id);
            $memberDetails = $policy + ['snapshot'=>$split['snapshot'], 'operatorBasis'=>$split['operatorBasis'], 'coverage'=>'unchecked'];
            if ($split['previous'] !== null) {
                $member = self::decode($split['previous']);
                $memberDetails += array_intersect_key($member['details'], ['externalFix'=>true, 'externalFixHistory'=>true]);
                $this->update($member, $changes, $memberDetails);
            } else {
                $memberDetails = self::inheritExternalRejections($memberDetails, $run);
                $this->db->insert('disclosure_stage_run', $changes + [
                    'id'=>(string)Uuid::v7(), 'finding_id'=>$id, 'basis'=>$split['basis'],'details'=>ReportRoundCatalog::json($memberDetails),
                    'history'=>ReportRoundCatalog::json([$changes + ['at'=>time()]]), 'updated_at'=>time(),
                ]);
            }
        }
        $this->guard->releaseRemovedMembers($run, $details, $run['hostname']);
        $this->update($run, [], $details);
        return $details;
    }

    private function authorizedBundleContact(array $run, Finding $member): bool
    {
        $lead = $this->findings->find($run['finding_id']);
        if (!$lead instanceof Finding) return false;
        $a = $this->grouping->scope($lead->getDomain()->getHostname(), $lead->getId());
        $b = $this->grouping->scope($member->getDomain()->getHostname(), $member->getId());
        return DisclosureGrouping::sameOperator($a, $b);
    }

    private function contactBundleCandidates(array $run, Finding $finding, string $host, array $platformStatus): array
    {
        $platform = $platformStatus['platform'];
        $state = $platform === null ? $this->contacts->state($finding) : [];
        $route = $state['selected'] ?? null;
        if ($platform === null && $route === null) {
            $choice = ContactSelection::officialChoice($this->contactSelection->candidates($finding, $run['details']['research'] ?? []));
            $route = $choice['primary'] ?? null;
        }
        $mailbox = ($route['channel'] ?? null) === 'email' ? ($route['destination'] ?? $route['address']) : null;
        if ($platform === null && $mailbox === null) return [];
        if (isset($run['details']['manualBundle'])) return ['hints'=>[], 'mailboxCases'=>null] + compact('mailbox', 'platform');
        $scope = $this->grouping->scope($host, $run['finding_id']);
        $hosts = $this->grouping->domainHosts($scope['domain']);
        if ($scope['operator'] !== null) {
            $hosts = [...$hosts, ...$this->db->fetchFirstColumn('SELECT exact_host FROM operator_host WHERE operator_id=?', [$scope['operator']])];
        }
        $cases = $this->db->fetchFirstColumn('SELECT f.id FROM domain d JOIN finding f ON f.domain_id=d.id WHERE d.hostname IN (?)',
            [array_unique($hosts)], [ArrayParameterType::STRING]);
        $mailboxCases = $mailbox === null ? [] : $this->sameMailboxCases($mailbox);
        if ($platform === null) {
            $cases = [...$cases, ...$mailboxCases];
            if ($scope['nameTokens'] !== []) {
                $cases = [...$cases, ...$this->findOperatorCases($scope)];
            }
        }
        $rows = $cases ? $this->db->fetchAllAssociative('SELECT r.id,r.finding_id,r.details,d.hostname FROM disclosure_stage_run r
            JOIN finding f ON f.id=r.finding_id JOIN domain d ON d.id=f.domain_id WHERE r.finding_id IN (?)',
            [array_unique($cases)], [ArrayParameterType::STRING]) : [];
        $hints = $ownership = [];
        foreach ($rows as ['id'=>$id,'finding_id'=>$candidate,'details'=>$details,'hostname'=>$candidateHost]) {
            $owner = $ownership[$candidate] ??= $this->current($candidate)['id'] ?? false;
            if ($owner !== $id) continue;
            $hints[$id] = $id === $run['id'] ? $platformStatus : $this->runPlatformStatus(
                ['details'=>json_decode($details, true, flags: JSON_THROW_ON_ERROR)], $candidateHost);
        }
        return compact('hints', 'mailbox', 'platform', 'mailboxCases');
    }

    private function sameMailboxCases(string $mailbox): array
    {
        return $this->db->fetchFirstColumn("SELECT finding_id FROM finding_contact_route
            WHERE channel='email' AND lower(destination)=lower(?) ORDER BY finding_id", [$mailbox]);
    }

    private function findOperatorCases(array $scope): array
    {
        // There is no index for researched operator names. Resolve this fallback in the read snapshot.
        $rows = $this->db->iterateKeyValue("SELECT DISTINCT f.id,d.hostname FROM finding f JOIN domain d ON d.id=f.domain_id
            WHERE f.id IN (
                SELECT c.finding_id FROM contact_discovery c WHERE c.provider IN ('security_txt','ai_web')
                    AND (json_type(c.result,'$.metadata.operator')='text' OR json_type(c.result,'$.metadata.operators')='array')
                UNION SELECT g.finding_id FROM disclosure_stage_run g JOIN finding gf ON gf.id=g.finding_id
                    JOIN domain gd ON gd.id=gf.domain_id JOIN operator_host h ON h.exact_host=gd.hostname
            ) AND EXISTS (SELECT 1 FROM disclosure_stage_run s WHERE s.finding_id=f.id)");
        $cases = [];
        foreach ($rows as $id => $host) {
            if (DisclosureGrouping::sameOperator($scope, $this->grouping->scope($host, $id))) $cases[] = $id;
        }
        return $cases;
    }

    private function planContactBundle(array $run, array $contacts): array
    {
        ['platform'=>$platform, 'mailbox'=>$mailbox, 'hints'=>$hints] = $contacts;
        $candidates = isset($hints[$run['id']]) ? $this->groupRuns($run['finding_id'], ids: array_keys($hints)) : [];
        $participants = [$run, ...$candidates];
        $facts = $this->contactBundleFacts($participants, $platform);
        $plan = ['basis'=>$run['basis'],'members'=>$run['details']['members'] ?? [],
            'participants'=>$participants,'facts'=>$facts,'splits'=>[],'merges'=>[],
            'mailbox'=>$mailbox,'mailboxCases'=>$contacts['mailboxCases']];
        if (!self::ownsContactCases($run, $facts)) return $plan + ['stale'=>true];
        $splits = $plan['splits'] = $platform === null && !isset($run['details']['manualBundle']) && !empty($run['details']['members'])
            ? $this->planContactSplits($run, $mailbox, $facts['owners']) : [];
        $lead = $run + ['mailbox'=>strtolower($mailbox ?? ''),'platformStatus'=>$facts['platforms'][$run['id']]];
        if ($platform === null) {
            $lead['scope'] = $facts['scopes'][$lead['finding_id']];
            $lead['scopes'] = [$lead['scope'], ...array_values(array_intersect_key($facts['scopes'], $lead['details']['members'] ?? []))];
        }
        $matched = [];
        foreach ($candidates as $candidate) {
            $id = $candidate['id'];
            $case = $candidate['finding_id'];
            $candidate['platformStatus'] = $facts['platforms'][$id];
            if ($platform === null) {
                $candidate['scope'] = $facts['scopes'][$case];
                $candidate['scopes'] = [$candidate['scope'], ...array_values(array_intersect_key($facts['scopes'], $candidate['details']['members'] ?? []))];
            }
            if (!$this->groupMatch($lead, $candidate, followUp: $facts['sent'][$id])) continue;
            if ($facts['sent'][$id]) return $plan + ['followUpOf'=>$id];
            $matched[] = $candidate;
        }
        foreach ($platform === null ? [] : $matched as $candidate) {
            if ($facts['drafts'][$candidate['id']] !== null && $this->fitsPlatformBundle($candidate, $lead, $platform)) {
                return $plan + ['platformBundlePending'=>true];
            }
        }
        $lead['details'] = self::withoutSplitMembers($lead['details'], $splits);
        $cache = ['basis'=>[], 'signatures'=>[], 'order'=>[]];
        foreach ($matched as $candidate) {
            if (!self::ownsContactCases($candidate, $facts)) continue;
            if ($platform === null && $this->grouping->mailbox($candidate['finding_id']) === null
                && !DisclosureGrouping::sameOperator($lead['scope'], $candidate['scope'])) continue;
            $merge = $this->mergePlan($lead, $candidate, cache: $cache);
            if ($merge === null) continue;
            $plan['merges'][] = [$candidate, $merge];
            $lead['details'] = $this->mergeMembership($lead, $candidate, $merge, $lead['details']);
        }
        return $plan;
    }

    private function contactBundleFacts(array $runs, ?string $platform): array
    {
        $platforms = $scopes = $sent = $drafts = $eligible = $unsettled = $observations = [];
        foreach ($runs as $run) {
            $id = $run['id'];
            $finding = $run['finding_id'];
            $details = $run['details'];
            $memberHosts = $this->memberHosts($run);
            $hosts = [$finding=>$run['hostname']] + $memberHosts;
            $platforms[$id] = DisclosureGrouping::boundPlatformStatus($this->db, array_values($hosts), $details);
            $sent[$id] = $this->grouping->sent($run);
            $unsettled[$id] = GmailDraftTracking::unsettled($this->db, $finding);
            if ($platform !== null) $drafts[$id] = $this->bundleDraft($run);
            foreach ($hosts as $case => $host) {
                if ($platform === null) $scopes[$case] ??= $this->grouping->scope($host, $case);
                $eligible[$id][$case] = ContactWorklist::openForFirstContact($this->db, $case,
                    $case === $finding ? ($details['round'] ?? null) : null,
                    $case === $finding ? null : ($details['supersededDrafts'][$case]['attemptId'] ?? null));
                if (!empty($details['pilotSql']) && !array_key_exists($case, $observations)) {
                    $request = $this->db->fetchAssociative('SELECT url,poc_url,poc_revision,method,request_params,payload,expected_evidence
                        FROM finding WHERE id=?', [$case]);
                    $observations[$case] = $request ? FindingAnalysisObservation::currentId($this->db, $case, $request) : null;
                }
            }
        }
        $tenantLimit = $platform === null ? null : $this->settings->platformBundleTenants();
        return compact('platforms', 'scopes', 'sent', 'drafts', 'eligible', 'unsettled', 'observations', 'tenantLimit')
            + $this->contactBundleProtection($runs);
    }

    private function contactBundleProtection(array $runs, bool $includeTransferredReferences = false): array
    {
        $cases = array_values(array_unique(array_merge(...array_map(
            static fn (array $run): array => self::contactBundleCases($run, $includeTransferredReferences), array_values($runs)))));
        $owners = $this->caseRunOwners(array_column($runs, 'id'), $cases);
        $claims = $this->db->fetchAllAssociativeIndexed('SELECT resource_key,id,item_id,holder,generation,fence,handed_at
            FROM pipeline_claim WHERE resource_key IN (?) AND released_at IS NULL ORDER BY resource_key',
            [array_map(static fn (string $id): string => 'finding:'.$id, $cases)], [ArrayParameterType::STRING]);
        $attempts = $this->db->fetchAllAssociativeIndexed('SELECT attempt_id,finding_id,draft_id,message_id,content_sha256,recipient,state,stale,receipt_revision
            FROM gmail_draft_attempt WHERE finding_id IN (?) ORDER BY attempt_id', [$cases], [ArrayParameterType::STRING]);
        $protectedDrafts = $this->db->fetchFirstColumn("SELECT DISTINCT r.finding_id FROM disclosure_stage_run r
            WHERE r.finding_id IN (?)
            AND (r.reason='gmail_changed_by_user' OR json_extract(r.details,'$.deleteIssue')='gmail_changed_by_user'
                OR json_type(r.details,'$.replaceRequest')='object' OR json_type(r.details,'$.deleteRequest')='object')
            AND (r.rowid=(SELECT MAX(last.rowid) FROM disclosure_stage_run last WHERE last.finding_id=r.finding_id)
                OR EXISTS (SELECT 1 FROM gmail_draft_attempt a WHERE a.finding_id=r.finding_id AND a.state NOT IN ('deleted_internal','missing_external')
                    AND a.attempt_id=COALESCE(json_extract(r.details,'$.supersededDraft.attemptId'),
                        json_extract(r.details,'$.gmailAttemptId'),r.id)))
            ORDER BY r.finding_id", [$cases], [ArrayParameterType::STRING]);
        $unsettledDrafts = $includeTransferredReferences && GmailDraftTracking::available($this->db)
            ? $this->db->fetchFirstColumn("SELECT DISTINCT finding_id FROM gmail_draft_follow_up
                WHERE finding_id IN (?) AND status IN ('missing','unresolved') ORDER BY finding_id", [$cases], [ArrayParameterType::STRING]) : [];
        return compact('owners', 'claims', 'attempts', 'protectedDrafts', 'unsettledDrafts');
    }

    private static function contactBundleCases(array $run, bool $includeTransferredReferences = false): array
    {
        $details = $run['details'];
        $duplicates = $details['duplicates'] ?? [];
        $cases = [$run['finding_id'], ...array_keys($details['members'] ?? []), ...array_keys($duplicates)];
        if ($includeTransferredReferences) {
            // The mailbox merge also copies suppressed aliases and the superseded-draft ledger.
            array_push($cases, ...array_keys($details['supersededDrafts'] ?? []), ...array_column($duplicates, 'findingId'));
            if (isset($details['evidenceLead'])) $cases[] = $details['evidenceLead'];
        }
        return array_values(array_unique($cases));
    }

    private static function ownsContactCases(array $run, array $facts, bool $includeTransferredReferences = false): bool
    {
        foreach (self::contactBundleCases($run, $includeTransferredReferences) as $id) {
            if (($facts['owners'][$id] ?? null) !== $run['id'] || ($facts['claims']['finding:'.$id]['item_id'] ?? $run['id']) !== $run['id']
                || in_array($id, $facts['protectedDrafts'], true) || in_array($id, $facts['unsettledDrafts'], true)) return false;
            $draft = $run['details']['supersededDrafts'][$id] ?? null;
            $attempt = $facts['attempts'][$draft['attemptId'] ?? ''] ?? null;
            if ($includeTransferredReferences && $draft !== null && ($attempt['finding_id'] ?? null) !== $id) return false;
            if ($attempt === null || in_array($attempt['state'], ['deleted_internal', 'missing_external'], true)) continue;
            $binding = self::replacementBinding(['attempt_id'=>$draft['attemptId']] + $attempt);
            if ($attempt['finding_id'] !== $id || (int)$attempt['stale'] !== 0
                || $binding !== array_intersect_key($draft, $binding)
                || (isset($draft['receiptRevision']) && $draft['receiptRevision'] !== (int)$attempt['receipt_revision'])) return false;
        }
        return true;
    }

    private function contactBundleCurrent(array $plan, ?string $platform): bool
    {
        if ($plan['mailbox'] !== null && $plan['mailboxCases'] !== null
            && $this->sameMailboxCases($plan['mailbox']) !== $plan['mailboxCases']) return false;
        if ($plan['facts'] !== $this->contactBundleFacts($plan['participants'], $platform)) return false;
        foreach ($plan['splits'] as $id => $split) {
            $previous = $this->db->fetchAssociative('SELECT * FROM disclosure_stage_run WHERE finding_id=? AND basis=?', [$id, $split['basis']]);
            if (($previous ?: null) !== $split['previous']) return false;
        }
        return true;
    }

    private function applyContactBundle(array &$run, array $details, array $plan): array
    {
        $details = $this->applyContactSplits($run, $details, $plan['splits']);
        if (isset($plan['followUpOf'])) return ['followUpOf'=>$plan['followUpOf']] + $details;
        if (isset($plan['platformBundlePending'])) return ['platformBundlePending'=>true] + $details;
        foreach ($plan['merges'] as [$candidate, $merge]) {
            $combined = array_replace($run, ['details'=>$details]);
            if (!$this->automaticOperatorMergeAllowed($combined, $candidate, $details['platform'] ?? null)) continue;
            $details = $this->applyMerge($combined, $candidate, $merge);
            if ($merge['action'] !== 'duplicate_finding' && $candidate['target'] > $run['target']) {
                $this->update($run, ['target'=>$candidate['target']], $details);
                $run = $this->runById($run['id']) + ['hostname'=>$run['hostname']];
            }
        }
        return $details;
    }

    private function checkPilotSql(array $run, array $details): ?array
    {
        foreach ([$run['finding_id'], ...array_keys($details['members'] ?? [])] as $id) {
            $check = $details['sqlChecks'][$id] ?? null;
            if ($check !== null) {
                if ($check['evidence'] === []) {
                    return $this->update($run, ['state'=>'blocked','reason'=>DisclosurePilotSql::NO_EVIDENCE], $details);
                }
                continue;
            }
            $finding = $this->findings->find($id);
            $basis = $this->basis($finding, true);
            return $this->dispatchCribrum($run, $details, $finding, ['sql'=>$basis['sql'], 'basis'=>$basis['hash']]);
        }
        return null;
    }

    private function dispatchCribrum(array $run, array $details, Finding $finding, array $extra = []): array
    {
        if ($profile = $this->mcpRoutes?->profile(FindingAnalysisSuggestion::SETTING, 'reviewer')) {
            try {
                $packet = $this->cribrum->prepare($finding, $details['language'], $profile, $this->cribrum->settings()['excerpt'],
                    null, isset($extra['sql']), $extra['requireSqlEvidence'] ?? false);
            } catch (\DomainException $error) {
                return $this->update($run, ['state'=>'blocked','reason'=>$error->getMessage()], $details);
            }
            if ($packet['skip']) return $this->update($run, ['state'=>'blocked','reason'=>DisclosurePilotSql::NO_EVIDENCE], $details);
            $details['cribrumDispatch'] = [
                'id'=>(string)Uuid::v7(), 'mcp'=>StageMcpRoutes::revision($profile), 'finding'=>$finding->getId(),
                'analysisRevision'=>$packet['analysis']['revision'], 'options'=>$extra,
            ];
            return $this->update($run, [], $details);
        }
        if (!$this->cribrum?->configured()) return $this->update($run, ['state'=>'blocked','reason'=>'route_cribrum'], $details);
        $this->guard->renewDue(160); // Cribrum can make two requests of up to 75 seconds each.
        $dispatch = ['id'=>(string)Uuid::v7(), 'expires'=>time() + 120];
        $details['cribrumDispatch'] = $dispatch;
        $this->update($run, [], $details);
        return ['job'=>$run['id'], 'finding'=>$finding, 'cribrumDispatch'=>$dispatch['id'],
            'language'=>$details['language'], 'budget'=>$details['budgetId'] ?? null] + $extra;
    }

    private static function needsCribrum(array $details, string $finding, array $basis): ?array
    {
        // Machine-confirmed SQL pilots use the dedicated body-evidence check.
        $sqlRequired = empty($details['pilotSql']) && ($basis['manualSql']
            || (isset($details['pilotGroup']) && ModelRouteOverview::writerTask($basis['components']) === 'writer_sql'));
        $done = $details[$sqlRequired ? 'sqlEvidenceChecked' : 'cribrumDone'] ?? [];
        return (!$sqlRequired && empty($details['cribrumAi'])) || in_array($finding, $done, true)
            ? null : ['requireSqlEvidence'=>$sqlRequired];
    }

    private function writerDraftBasis(array $run, Finding $finding, array $details): array
    {
        $forForm = ($details['output'] ?? null) === 'form_text';
        $sqlRun = !empty($details['pilotSql']) ? $run['id'] : null;
        $bundleRun = isset($details['platform']) || isset($details['evidenceLead']) || isset($details['manualBundle']) ? $run['id'] : null;
        return $this->rounds->basis($finding, $details['language'], !$forForm, array_keys($details['members'] ?? []),
            $forForm, $sqlRun, bundleRun: $bundleRun, languageOverride: $details['languageOverride'] ?? null);
    }

    private static function missingWriterLocations(array $basis): array
    {
        return array_filter($basis['basis']['caseMembers'] ?? [], WriterCaseLocation::missingRequiredInput(...));
    }

    private function draft(array $run, Finding $finding, array $details, array $basis, array $writerPages): ?array
    {
        if (!isset($details['round'], $details['writer'])) {
            $members = array_keys($details['members'] ?? []);
            $sqlReviewFinding = $this->rounds->unreviewedSqlFinding($finding, $members);
            if ($sqlReviewFinding !== null) {
                $details['sqlReviewFinding'] = $sqlReviewFinding;
                return $this->update($run, ['state'=>'blocked', 'reason'=>self::SQL_SIGNAL_UNREVIEWED], $details);
            }
            $machineSql = !empty($details['pilotSql']);
            $cases = [$finding->getId() => $basis];
            foreach ($members as $id) {
                $cases[$id] = $this->basis($this->findings->find($id), $machineSql);
            }
            if (($wait = $this->checkErrorLeads($run, $details, $cases)) !== null) return $wait;
            if ($machineSql) {
                $check = $this->checkPilotSql($run, $details);
                if ($check !== null) return $check;
            }
            $task = ModelRouteOverview::writerTask(array_merge(...array_column($cases, 'components')));
            if ($task === null) return $this->update($run, ['state'=>'blocked','reason'=>'route_writer_type'], $details);
            $details['writerTask'] = $task;
            $route = $this->writerRoute($details);
            if (!$route) return $this->update($run, ['state'=>'blocked','reason'=>'route_'.$task], $details);
            foreach ($cases as $id => $caseBasis) {
                $options = self::needsCribrum($details, $id, $caseBasis);
                if ($options !== null) return $this->dispatchCribrum($run, $details, $this->findings->find($id), $options);
            }
            $forForm = $details['output'] === 'form_text';
            $sqlRun = $machineSql ? $run['id'] : null;
            $bundleRun = isset($details['platform']) || isset($details['evidenceLead']) || isset($details['manualBundle']) ? $run['id'] : null;
            $basis = $this->writerDraftBasis($run, $finding, $details);
            if (!empty($basis['basis']['contactDecision']['conflict'])) {
                $details['contactChoice'] = ['issue'=>'contact_language_conflict'] + ($details['contactChoice'] ?? []);
                return $this->update($run, ['stage'=>2,'state'=>'waiting','reason'=>'contact_decision'], $details);
            }
            $unresolved = self::missingWriterLocations($basis);
            if ($unresolved) {
                $mode = $this->settings->emailLintMode();
                $hits = array_map(static fn (string $reference): array => [
                    'rule'=>'BELEG', 'check_id'=>'BELEG', 'member'=>$reference, 'block'=>'affected_location',
                    'quote'=>'', 'summary'=>'Confirm which parameter is affected before writing this case.',
                ], array_keys($unresolved));
                $details[$mode === 'dry_run' ? 'lintDryRun' : 'lint'] = $hits;
                return $this->holdForLint($run, $details);
            }
            // The installation default carries its own mode and frozen projection, like a style chosen in the round view.
            $details['style'] = $this->writingStyles?->grantDefault();
            $revision = ReportWritingStyle::renderedRevision($forForm ? null : EmailWritingBlocks::compositionStyle(['writingStyle'=>$details['style']]));
            if (!array_key_exists('enqueuedPolicyHash', $details)) {
                $details['enqueuedPolicyHash'] = $details['policyHash'] ?? null;
                $details['enqueuedWritingProfileRevision'] = $details['writingProfileRevision'] ?? null;
            }
            $details['writingProfileRevision'] = $revision;
            $details['policyHash'] = hash('sha256', ReportRoundCatalog::json([
                'enqueuedPolicyHash'=>$details['enqueuedPolicyHash'], 'writingProfileRevision'=>$revision,
            ]));
            $retryOf = $details['redraftOf'] ?? $details['pilotRetries']['writer_failed']['job'] ?? null;
            $identity = $route['id'].'/'.$route['catalog'].($retryOf === null ? '' : '/'.$retryOf);
            $identity .= '/basis:'.$basis['hash'].'/writing-profile:'.ReportRoundCatalog::json($revision);
            if ($details['style'] !== null) {
                $identity .= '/style:'.$details['style']['revision'].':'.$details['style']['projection'];
            }
            self::reopenRejectedObjection($this->db, $run, $details);
            $fix = $details['externalFix'] ?? null;
            if ($fix !== null) {
                $identity .= '/fix:'.$fix['id'];
                if (!empty($fix['redraftRetried'])) $identity .= '/retry';
            }
            if (!empty($details['contactChanged'])) $identity .= '/'.$details['contactRevision'];
            if (isset($details['bundleRevision'])) $identity .= '/bundle:'.$details['bundleRevision'];
            // A run researched again writes a new round even when no earlier writer is known.
            if (isset($details['pilotRetries']['research_again']['lookup'])) $identity .= '/again:'.$details['pilotRetries']['research_again']['lookup'];
            $request = $details['round'] ?? (string)Uuid::v5(Uuid::fromString($run['id']), $identity);
            $details['claimSnapshots'] = array_map(static fn (array $case): string => $case['snapshot'], $cases);
            $details['round'] = $this->emails->enqueue($finding, $request, $details['language'], $basis['hash'],
                $route['id'], true, $route['catalog'], writingStyle: $details['style'], members: $members, forForm: $forForm,
                retryOf: $retryOf, sqlRun: $sqlRun, writerPages: $writerPages, bundleRun: $bundleRun,
                fixHint: $fix['hint'] ?? null, writerJobs: $writerJobs, usesDefaultWritingProfile: true,
                languageOverride: $details['languageOverride'] ?? null);
            if (isset($details['writerRouteOverride']) && !isset($details['writerRouteOverride']['round'])) {
                $details['writerRouteOverride']['round'] = $details['round'];
            }
            // A closed round returned by an idempotent request has no newly enqueued jobs.
            $writer = $writerJobs[$route['id']] ?? $this->db->fetchOne("SELECT id FROM ai_text_job WHERE round_id=? AND kind='writer'
                AND json_extract(config,'$.retryOf') IS ? AND json_extract(config,'$.profile.id')=?
                AND json_extract(config,'$.defaultWritingProfileRevision')=?
                ORDER BY rowid DESC LIMIT 1", [$details['round'], $retryOf, $route['id'], ReportRoundCatalog::json($revision)]);
            if ($writer === false) return $this->update($run, ['state'=>'blocked','reason'=>'stale'], $run['details']);
            $details['writer'] = $writer;
            return $this->update($run, [], $details);
        }
        $state = $this->db->fetchOne('SELECT state FROM ai_text_job WHERE id=?', [$details['writer']]);
        if (in_array($state, ['queued','running'], true)) return null;
        if ($state !== 'done') {
            if (in_array($state, ['invalid_output','invalid_request','unknown','timeout_unknown','timeout'], true)) {
                $attempt = $this->db->fetchOne('SELECT id FROM ai_text_attempt WHERE job_id=? ORDER BY attempt_no DESC LIMIT 1', [$details['writer']]);
                if ($attempt !== false) $details['error'] = WorkerFailure::message(WorkerFailure::attemptReference($attempt));
            }
            return $this->update($run, ['state'=>'blocked','reason'=>$state === 'config_changed' ? 'route_'.($details['writerTask'] ?? 'writer') : 'writer_failed'], $details);
        }
        $draft = $this->emails->draft($finding, $details['round'], $details['writer']);
        if (self::reopenRejectedObjection($this->db, $run, $details, self::gmailContentHash($draft)) === 'rejected_content') {
            $fix = $details['externalFix'] ?? null;
            if (isset($fix['id'], $fix['hint']) && !self::operatorFixRequired($fix['hint'], $fix['blockers'] ?? [])) {
                if (empty($fix['redraftRetried'])) return $this->queueWriterFixRetry($run, $finding, $details);
                return $this->update($run, ['state'=>'blocked','reason'=>'rejected_content'], $details);
            }
            return $this->update($run, ['state'=>'waiting','reason'=>'external_fix_open'], $details);
        }
        return $this->complete($run, $details);
    }

    private function retryParkedWriterFix(): ?array
    {
        $run = $this->readyParkedWriterFix();
        if ($run === null) return null;
        return $this->write(function () use ($run): ?array {
            $finding = $this->parkedWriterFixSource($run);
            return $finding === null ? null : $this->queueWriterFixRetry($run, $finding, $run['details']);
        });
    }

    private function readyParkedWriterFix(): ?array
    {
        $now = time();
        if ($this->nextParkedWriterFixCheck > $now) return null;
        $parked = false;
        // Reclassify persisted fixes so runs parked under older rules can recover.
        foreach ($this->db->iterateAssociative('SELECT * FROM disclosure_stage_run WHERE '.self::PARKED_WRITER_FIX.' ORDER BY updated_at,id') as $row) {
            $run = self::decode($row);
            $fix = $run['details']['externalFix'];
            if (!self::operatorFixRequired($fix['hint'], $fix['blockers'] ?? []) && $this->parkedWriterFixSource($run) !== null) return $run;
            $parked = true;
        }
        // The Watch worker can poll while SQLite is busy. Keep this deadline in memory.
        if ($parked) $this->nextParkedWriterFixCheck = $now + self::PARKED_WRITER_FIX_INTERVAL;
        return null;
    }

    private function parkedWriterFixSource(array $run): ?Finding
    {
        $details = $run['details'];
        if ($this->budgets?->queueBlocked($details['budgetId'] ?? null)) return null;
        $finding = $this->findings->find($run['finding_id']);
        $current = $this->current($run['finding_id']);
        if (!$finding instanceof Finding || $current === null || self::revision($current) !== self::revision($run)
            || !isset($details['round'], $details['writer'])
            || $this->writerRound($run['finding_id'], $details['writer']) !== $details['round']
            || $this->db->fetchOne('SELECT state FROM ai_text_job WHERE id=?', [$details['writer']]) !== 'done') return null;
        $attempt = self::replacing($run) ? ($this->gmail)()->replacementSource($run['finding_id'], self::gmailAttemptId($run)) : null;
        if (self::replacing($run) && !$attempt) return null;
        try {
            $this->assertUndispatched($run, $attempt['attempt_id'] ?? null);
            foreach ($this->operatorEditBundleCases($run['id']) as $id) {
                $lead = $id === $run['finding_id'];
                $this->assertFirstContactEditable($id, $lead ? $details['round'] : null, $lead ? ($attempt['attempt_id'] ?? null) : null);
            }
        } catch (\DomainException) {
            return null;
        }
        return $this->groupLeadCurrent($run, $attempt['attempt_id'] ?? null) ? $finding : null;
    }

    private function queueWriterFixRetry(array $run, Finding $finding, array $details): array
    {
        unset($details['externalFix']['operatorRequired']);
        $details['externalFix']['redraftRetried'] = true;
        $this->rounds->supersede($finding, $details['round']);
        self::resetForRedraft($details, $details['writer']);
        return $this->update($run, ['state'=>'running', 'reason'=>null], $details,
            audit: ['operation'=>'retry_external_fix', 'auditVersion'=>$details['externalFix']['auditVersion'] ?? null]);
    }

    private function checkErrorLeads(array &$run, array &$details, array $cases): ?array
    {
        $checks = $pending = [];
        $unavailable = false;
        $deadline = $details['errorLeadWaitUntil'] ?? time() + ErrorLeadQueue::WRITER_WAIT;
        foreach ($cases as $id => $basis) {
            $rows = ErrorLeadQueue::writerChecks($this->db, $this->findings->find($id), $basis['errorLeadTagged'], $deadline <= time());
            if (!$rows) continue;
            $checks[$id] = $rows;
            foreach ($rows as $row) {
                if (in_array($row['state'], ['queued', 'dispatching'], true)) $pending[] = $row['observation_id'];
                elseif ($row['state'] !== 'done') $unavailable = true;
            }
        }
        $previous = $details['errorLeadChecks'] ?? [];
        if ($checks || $previous) $details['errorLeadChecks'] = $checks;
        if ($pending) {
            $details['errorLeadPending'] = $pending;
            $details['errorLeadWaitUntil'] = $deadline;
            return $this->update($run, ['reason'=>'error_lead_pending'], $details);
        }
        unset($details['errorLeadPending']);
        if ($unavailable && $previous !== $checks) {
            $run['history'][] = ['stage'=>$run['stage'], 'target'=>$run['target'], 'state'=>$run['state'],
                'reason'=>'error_lead_unavailable', 'at'=>time()];
        }
        if ($run['reason'] === 'error_lead_pending') {
            $this->update($run, ['reason'=>null], $details);
            $run = $this->runById($run['id']);
        }
        return null;
    }

    private static function externalFixOpen(array $run): bool
    {
        return self::activeExternalFix($run['details']) !== null || $run['reason'] === 'external_fix_open'
            || ($run['details']['deferred']['reason'] ?? null) === 'external_fix_open';
    }

    private static function activeExternalFix(array $details): ?array
    {
        if (isset($details['externalFix'])) return $details['externalFix'];
        // Older runs moved the objection to history as soon as the content changed.
        $last = ($details['externalFixHistory'] ?? []) === [] ? null : end($details['externalFixHistory']);
        return isset($last['resolvedAt']) && !isset($last['approvalAuditVersion'])
            ? array_diff_key($last, ['resolvedAt'=>true, 'resolvedBy'=>true]) : null;
    }

    private static function highestExternalFixVersion(array $records): int
    {
        return max([0, ...array_column($records, 'auditVersion')]);
    }

    private static function auditPredatesExternalFix(Connection $db, array $records, ?string $writer, int $auditVersion): bool
    {
        if ($records === []) return false;
        $current = $db->fetchAssociative('SELECT rowid AS sequence,created_at FROM ai_text_job WHERE id=?', [$writer]);
        $sequences = [];
        $bound = [];
        foreach ($records as $record) {
            if (isset($record['contentSha256'], $record['writer'])) {
                $bound[$record['contentSha256']][$record['auditVersion'] ?? 0] = $record;
            }
        }
        foreach ($records as $record) {
            $version = $record['auditVersion'] ?? 0;
            // Older history events kept just the version and hash of the corresponding fix.
            $record += $bound[$record['contentSha256'] ?? ''][$version] ?? [];
            $fixedWriter = $record['writer'] ?? null;
            if ($fixedWriter !== null && $fixedWriter === $writer) continue;
            $fixed = $fixedWriter === null ? false
                : ($sequences[$fixedWriter] ??= $db->fetchOne('SELECT rowid FROM ai_text_job WHERE id=?', [$fixedWriter]));
            if ($current && $fixed !== false) {
                if ($fixed > $current['sequence']) return true;
                continue;
            }
            // When a legacy writer cannot be resolved, use recorded chronology when it proves the fix is older.
            if ($current && isset($record['at']) && $record['at'] < $current['created_at']) continue;
            if ($auditVersion <= $version) return true;
        }
        return false;
    }

    /** @internal */
    public static function operatorFixRequired(string $hint, array $blockers): bool
    {
        if (array_intersect($blockers, ['B1', 'B2', 'B7']) !== []) return true;

        // Hints (legacy or merged from a bundle member without structured blockers) may lead a line
        // with a blocker label or a bracketed list of blocker codes; prose mentions do not count.
        return preg_match(<<<'REGEX'
            /^\h*(?:
                B[127](?=[\h\v:]|[-–—](?=\h|$)|$)
                | \[\h*(?:(['"])B[1-8]\1\h*,\h*)*(['"])B[127]\2(?=\h*(?:,|\]|$))
            )/imux
            REGEX, $hint) === 1;
    }

    private static function recordExternalFix(array &$details, string $hint, ?int $auditVersion, string $contentSha256, ?string $writer): void
    {
        if ($fix = self::activeExternalFix($details)) {
            $details['externalFixHistory'][] = $fix + ['supersededAt'=>time()];
        }
        $details['externalFix'] = ['hint'=>$hint, 'auditVersion'=>$auditVersion, 'at'=>time(),
            'contentSha256'=>$contentSha256, 'writer'=>$writer, 'id'=>(string) Uuid::v7()];
    }

    private static function resolveExternalFix(array &$details, ?array $fix, string $writer, int $auditVersion, string $contentSha256): void
    {
        if ($fix === null) return;
        $details['externalFixHistory'][] = $fix + ['resolvedAt'=>time(), 'resolvedBy'=>$writer,
            'approvalAuditVersion'=>$auditVersion, 'approvalContentSha256'=>$contentSha256];
        unset($details['externalFix']);
    }

    private static function resetForRedraft(array &$details, ?string $writer): void
    {
        if ($writer === null) unset($details['redraftOf']);
        else $details['redraftOf'] = $writer;
        unset($details['round'], $details['writer'], $details['review'], $details['reviewHash'], $details['reviewRetry'],
            $details['style'], $details['gmailApproved'], $details['autoRevision'], $details['autoRevisions'],
            $details['secondReview'], $details['reviewNote']);
    }

    /** @return list<string> */
    private static function rejectedContentHashes(Connection $db, array $run): array
    {
        return array_column(self::rejectionRecords($db, $run), 'contentSha256');
    }

    private static function rejectionRecords(Connection $db, array $run): array
    {
        $records = [];
        // Bundles created before member rejections were copied to the lead still depend on those runs.
        $members = self::memberRunRows($db, $run['details']['members'] ?? []);
        foreach ([$run, ...array_map(self::decode(...), $members)] as $source) {
            $details = $source['details'];
            if (isset($details['externalFix'])) $records[] = $details['externalFix'];
            array_push($records, ...array_reverse($details['externalFixHistory'] ?? []),
                ...array_reverse(self::rejectedAuditDecisions($source)));
        }
        return $records;
    }

    private static function rejectedAuditDecisions(array $run): array
    {
        $decisions = [];
        foreach ($run['history'] ?? [] as $event) {
            if (isset($event['reviewDecision'])) $decisions[] = $event['reviewDecision'] + array_intersect_key($event, ['at'=>true]);
        }
        $decisions[] = $run['details']['reviewDecision'] ?? [];
        return array_filter($decisions, static fn (array $decision): bool =>
            ($decision['verdict'] ?? null) === 'fix' && isset($decision['contentSha256']));
    }

    private static function inheritExternalRejections(array $details, array $source): array
    {
        $sourceDetails = $source['details'];
        $history = $sourceDetails['externalFixHistory'] ?? [];
        $decisions = self::rejectedAuditDecisions($source);
        $fix = self::activeExternalFix($sourceDetails);
        if (isset($fix['id']) && in_array($fix['id'], array_column([
            ...($details['externalFixHistory'] ?? []), $details['externalFix'] ?? [],
        ], 'id'), true)) $fix = null;
        if ($history === [] && $decisions === [] && $fix === null) return $details;

        $otherFix = self::activeExternalFix($details);
        if ($fix === null || ($otherFix['auditVersion'] ?? 0) > ($fix['auditVersion'] ?? 0)) {
            [$fix, $otherFix] = [$otherFix, $fix];
        }
        if ($fix !== null && $otherFix !== null && $otherFix['id'] !== $fix['id']) {
            $history[] = $otherFix + ['supersededAt'=>time()];
            $fix['hint'] = ReviewRevisionPolicy::fixHint($fix['hint']."\n".$otherFix['hint']);
            if (isset($fix['blockers']) || isset($otherFix['blockers'])) {
                $fix['blockers'] = array_values(array_unique(array_merge($fix['blockers'] ?? [], $otherFix['blockers'] ?? [])));
            }
        }
        if ($fix !== null) $details['externalFix'] = $fix;
        foreach ([...$history, ...$decisions] as $rejection) {
            if (!in_array($rejection, $details['externalFixHistory'] ?? [], true)) {
                $details['externalFixHistory'][] = $rejection;
            }
        }
        unset($details['gmailApproved']);
        return $details;
    }

    private function inheritMemberRejections(array $details, array $members): array
    {
        foreach (self::memberRunRows($this->db, $members) as $row) {
            $details = self::inheritExternalRejections($details, self::decode($row));
        }
        return $details;
    }

    private static function memberRunRows(Connection $db, array $members): array
    {
        if ($members === []) return [];
        return $db->fetchAllAssociative('SELECT r.* FROM json_each(?) m
            JOIN disclosure_stage_run r ON r.finding_id=m.key AND r.basis=m.value ORDER BY r.rowid', [ReportRoundCatalog::json($members)]);
    }

    /** A missing content hash means the current draft has no verified audit binding. */
    private static function reopenRejectedObjection(
        Connection $db, array $run, array &$details, ?string $contentHash = null, ?string $reviewHash = null,
    ): ?string
    {
        $run = ['details'=>$details] + $run;
        $records = self::rejectionRecords($db, $run);
        $hashes = array_column($records, 'contentSha256');
        $rejected = $contentHash !== null && in_array($contentHash, $hashes, true);
        $fix = self::activeExternalFix($details);
        $history = array_reverse($details['externalFixHistory'] ?? []);
        // A stored resolution applies only to its audited writer and exact content.
        if ($fix === null && !$rejected && $contentHash !== null && $hashes !== []) {
            $latestRejection = self::highestExternalFixVersion($records);
            // Some releases recorded a valid exact audit without writing a resolution to history.
            $decision = self::externalReviewApproval($details);
            if (($decision['runId'] ?? null) === $run['id'] && ($decision['contentSha256'] ?? null) === $contentHash
                && ($decision['auditVersion'] ?? 0) > 0
                && !self::auditPredatesExternalFix($db, $records, $decision['writer'], $decision['auditVersion'])) return null;
            $approval = $details['gmailApproved'] ?? null;
            if (is_array($approval) && $reviewHash !== null && ($approval['reviewHash'] ?? null) === $reviewHash
                && ($approval['runId'] ?? null) === $run['id'] && ($approval['contentSha256'] ?? null) === $contentHash
                && ($approval['auditVersion'] ?? 0) > $latestRejection && isset($approval['routeEvidenceSha256'], $approval['revision'])) return null;
            foreach ($history as $entry) {
                if (($entry['approvalContentSha256'] ?? null) === $contentHash
                    && isset($entry['resolvedBy']) && $entry['resolvedBy'] === ($details['writer'] ?? null)
                    && ($entry['approvalAuditVersion'] ?? 0) > $latestRejection) return null;
            }
        }
        if ($fix === null && $hashes !== []) {
            $records = array_filter($records, static fn (array $entry): bool => isset($entry['contentSha256']));
            $matching = $rejected ? array_filter($records, static fn (array $entry): bool =>
                ($entry['contentSha256'] ?? null) === $contentHash) : [];
            $record = reset($matching) ?: reset($records);
            if (isset($record['hint'])) {
                $fix = array_diff_key($record, ['resolvedAt'=>true, 'resolvedBy'=>true, 'supersededAt'=>true,
                    'approvalAuditVersion'=>true, 'approvalContentSha256'=>true]);
            } else {
                // Older runs may only have the rejection in their audit log.
                self::recordExternalFix($details, 'Revise the previously rejected draft.', $record['auditVersion'] ?? null,
                    $record['contentSha256'], $record['writer'] ?? $details['writer'] ?? $details['redraftOf'] ?? null);
                $fix = $details['externalFix'];
            }
        }
        if ($fix !== null) $details['externalFix'] = $fix;
        if (!$rejected && $fix === null && !self::externalFixOpen($run)) return null;
        unset($details['gmailApproved']);
        return $rejected ? 'rejected_content' : 'external_fix_open';
    }

    private function reopenBoundObjection(array $run, array &$details): ?string
    {
        $hash = null;
        if (isset($details['writer']) && self::rejectedContentHashes($this->db, ['details'=>$details] + $run) !== []) {
            $finding = $this->findings->find($run['finding_id']);
            if ($finding instanceof Finding) {
                try {
                    $hash = $this->emails->frozenContentHash($finding, $details['writer']);
                } catch (EmailPreparationException|\DomainException) {
                    // The writer no longer proves that the audit applies to the current draft.
                }
            }
        }
        return self::reopenRejectedObjection($this->db, $run, $details, $hash);
    }

    private static function assertGmailApprovalAllowed(Connection $db, array $run, array &$details, ?string $contentHash, ?string $reviewHash = null): void
    {
        if (($objection = self::reopenRejectedObjection($db, $run, $details, $contentHash, $reviewHash)) !== null) {
            throw new \DomainException($objection);
        }
    }

    public static function matchesWriterSelection(array $details, string $lead, array $selection): bool
    {
        $expected = [$lead, ...array_keys($details['members'] ?? [])];
        sort($expected, SORT_STRING);
        sort($selection, SORT_STRING);
        return $expected === $selection;
    }

    private function roundSelectionCurrent(Finding $finding, array $details): bool
    {
        $id = $finding->getId();
        $round = $this->db->fetchAssociative('SELECT basis,basis_hash FROM ai_text_round WHERE id=? AND finding_id=?', [$details['round'], $id]);
        if (!$round) return false;
        $basis = json_decode($round['basis'], true, flags: JSON_THROW_ON_ERROR);
        return self::matchesWriterSelection($details, $id, [$id, ...array_keys($basis['bundle'] ?? [])])
            && (!isset($basis['writerRules']) || $this->rounds->current($finding, $round));
    }

    private function review(array $run, Finding $finding, array $details, array $writerPages): ?array
    {
        $mode = $this->settings->emailLintMode();
        if (!isset($details['round'], $details['writer'])) {
            return $this->lintDraft($details, $mode, [], null)
                ? $this->holdForLint($run, $details)
                : $this->update($run, ['state'=>'blocked','reason'=>'stale'], $details);
        }
        if (!$this->roundSelectionCurrent($finding, $details)) {
            $details = $this->discardBundleText($run, $details);
            return $this->update($run, ['stage'=>3,'state'=>'running','reason'=>null], $details);
        }
        $lastRevision = ($details['autoRevisions'] ?? []) === [] ? null : end($details['autoRevisions']);
        if (($lastRevision['revision'] ?? null) !== $details['writer']) $lastRevision = null;
        if (isset($details['autoRevision'])) {
            // A revision requested by the full review must finish before it is reviewed again.
            $state = $this->db->fetchOne('SELECT state FROM ai_text_job WHERE id=?', [$details['writer']]);
            if (in_array($state, ['queued','running'], true)) return null;
            if ($state !== 'done') return $this->update($run, ['state'=>'blocked','reason'=>'writer_failed'], $details);
        }
        $draft = $this->emails->draft($finding, $details['round'], $details['writer'], withReviewMembers: true,
            withLintContext: $mode !== 'off');
        $hash = self::reviewHash($draft);
        if (self::reopenRejectedObjection($this->db, $run, $details, self::gmailContentHash($draft), $hash) === 'rejected_content') {
            return $this->update($run, ['state'=>'blocked','reason'=>'rejected_content'], $details);
        }
        // Keep the loop brake even when the same writer version is advanced again manually.
        if (!isset($details['review']) && $lastRevision !== null
            && self::sameWriterText($this->db, $lastRevision['writer'], $details['writer'])) {
            return $this->holdUnchangedRevision($run, $details);
        }
        if ($this->lintDraft($details, $mode, $draft, $hash)) {
            if (($details['reviewHash'] ?? null) !== $hash) unset($details['review'], $details['sameFamily'], $details['secondReview']);
            $details['reviewHash'] = $hash;
            return $this->holdForLint($run, $details);
        }
        if (!isset($details['review'])) {
            $previous = $lastRevision !== null
                ? $this->db->fetchAssociative('SELECT round_id,parent_id,result FROM ai_text_job WHERE id=?', [$lastRevision['review']])
                : $this->db->fetchAssociative("SELECT round_id,parent_id,result FROM ai_text_job
                    WHERE id IN (SELECT value FROM json_each(?)) AND state IN ('done','missing_context')
                        AND json_extract(result,'$.verdict') IN ('approved','changes_requested','missing_context')
                    ORDER BY rowid DESC LIMIT 1", [ReportRoundCatalog::json($details['reviewJobs'] ?? [])]);
            $objection = null;
            if ($previous && $previous['parent_id'] !== $details['writer']) {
                if ($previous['round_id'] === $details['round']
                    && $this->emails->frozenContentHash($finding, $previous['parent_id']) === self::gmailContentHash($draft)) {
                    return $this->holdUnchangedRevision($run, $details);
                }
                $verdict = json_decode($previous['result'] ?? 'null', true, flags: JSON_THROW_ON_ERROR);
                if (in_array($verdict['verdict'] ?? null, ['changes_requested', 'missing_context'], true)) {
                    $objection = array_intersect_key($verdict, array_flip(['verdict', 'feedback', 'openPoints']));
                }
            }
            $route = $this->route('reviewer');
            if (!$route) return $this->update($run, ['state'=>'blocked','reason'=>'route_reviewer'], $details);
            unset($details['reviewNote']);
            $details['review'] = $this->rounds->reviewDisclosure($finding, $draft, $route['id'], $route['catalog'], $details['style'] ?? null,
                $details['reviewRetry'] ?? null, $objection, $details['externalFix']['hint'] ?? null);
            $details['reviewHash'] = $hash;
            $writerFamily = ModelRouteOverview::family($draft['model']);
            $details['sameFamily'] = $draft['model'] === $route['model']
                || ($writerFamily !== null && $writerFamily === ModelRouteOverview::family($route['model']));
            return $this->update($run, [], $details);
        }
        $review = $this->db->fetchAssociative('SELECT state,result,config FROM ai_text_job WHERE id=?', [$details['review']]);
        $config = json_decode($review['config'] ?? 'null', true, flags: JSON_THROW_ON_ERROR);
        if (isset($config['disclosureDiff'])) return $this->update($run, ['state'=>'blocked','reason'=>'route_reviewer'], $details);
        if (in_array($review['state'] ?? '', ['queued','running'], true)) {
            return $details === $run['details'] ? null : $this->update($run, [], $details);
        }
        if (($review['state'] ?? null) === 'config_changed') return $this->update($run, ['state'=>'blocked','reason'=>'route_reviewer'], $details);
        if (!in_array($review['state'] ?? null, self::REVIEW_VERDICT_STATES, true)) {
            // Truncated, refused or lost answers carry no verdict. Keep them apart from a reviewer's objection.
            $attempt = $this->db->fetchOne('SELECT id FROM ai_text_attempt WHERE job_id=? ORDER BY attempt_no DESC LIMIT 1', [$details['review']]);
            if ($attempt !== false) $details['error'] = WorkerFailure::message(WorkerFailure::attemptReference($attempt));
            return $this->update($run, ['state'=>'blocked','reason'=>'review_failed'], $details);
        }
        $value = json_decode($review['result'] ?? 'null', true, flags: JSON_THROW_ON_ERROR);
        try {
            $value = ReportRoundAdapter::validate('review', $value,
                json_decode($this->db->fetchOne('SELECT result FROM ai_text_job WHERE id=?', [$details['writer']]) ?: 'null', true, flags: JSON_THROW_ON_ERROR),
                count($draft['members']), ReportRoundAdapter::usesOriginalDisclosureChecks($review['config'] ?? null));
        } catch (\DomainException) {
            $value = [];
        }
        if ($review['state'] !== 'done' || !hash_equals($details['reviewHash'], $hash)) {
            return $this->update($run, ['state'=>'waiting','reason'=>'review_decision'], $details);
        }
        $reviewJob = $details['review'];
        if (($value['verdict'] ?? '') !== 'approved') {
            $objection = ($value['verdict'] ?? '') === 'changes_requested';
            if ($objection && ($revision = $this->requestRevision($run, $finding, $details, $reviewJob, $writerPages)) !== null) {
                return $revision;
            }
            $reason = $objection && !empty($details['autoRevisions']) ? 'review_unresolved' : 'review_decision';
            return $this->update($run, ['state'=>'waiting','reason'=>$reason], $details);
        }
        $second = $this->secondReview($run, $finding, $details, $draft, $hash, $writerPages, $config['previousReview'] ?? null);
        if ($second !== false) return $second;
        unset($details['autoRevision']);
        return $this->complete($run, $details);
    }

    private function holdUnchangedRevision(array $run, array $details): array
    {
        $details['reviewNote'] = 'revision_unchanged';
        unset($details['autoRevision']);
        return $this->update($run, ['state'=>'waiting','reason'=>'review_decision'], $details);
    }

    private function requestRevision(array $run, Finding $finding, array $details, string $review, array $writerPages,
        ?string $secondReviewContentHash = null): ?array
    {
        if (count($details['autoRevisions'] ?? []) >= $this->settings->reviewRevisions()
            || !($route = $this->writerRoute($details))) return null;
        try {
            $revision = $this->rounds->reviseAfterReview($finding, $details['round'], $details['writer'], $review,
                $route['id'], $route['catalog'], $details['style'] ?? null, $writerPages);
        } catch (\DomainException) {
            return null; // Leave the objection for an operator.
        }
        $attempt = ['writer'=>$details['writer'], 'review'=>$review, 'revision'=>$revision];
        if ($secondReviewContentHash !== null) {
            $attempt['second'] = true;
            $details['secondReviewObjection'] = ['job'=>$review, 'contentSha256'=>$secondReviewContentHash];
        }
        $details['autoRevisions'][] = $attempt;
        $details['autoRevision'] = $details['writer'] = $revision;
        unset($details['review'], $details['reviewHash'], $details['reviewRetry'], $details['error'], $details['secondReview'], $details['reviewNote']);
        return $this->update($run, [], $details);
    }

    public const SECOND_REVIEW_SETTING = 'stages.second_reviewer';
    private const RESEARCH_RETRY_DELAY = 60;

    /**
     * Doubtful drafts get a second, independent review (e.g. Opus) after the first approval: a named function instead of
     * the path form, a mailbox on another domain, a personal greeting, a combined report or lint warnings.
     * Returns false when the draft may be completed, else the updated run.
     */
    private function secondReview(array $run, Finding $finding, array &$details, array $draft, string $hash, array $writerPages,
        ?array $previousReview): array|false|null
    {
        $reviewJob = ($details['secondReview']['hash'] ?? null) === $hash ? $details['secondReview']['job'] : null;
        $job = $reviewJob === null ? null : $this->db->fetchAssociative('SELECT state,result,config FROM ai_text_job WHERE id=?', [$reviewJob]);
        $jobConfig = json_decode($job['config'] ?? 'null', true, flags: JSON_THROW_ON_ERROR);
        $obsolete = isset($jobConfig['disclosureDiff']) || (($job['state'] ?? null) === 'config_changed'
            && ($jobConfig['profile']['connection']['protocol'] ?? null) === 'cli');
        if ($reviewJob === null || $obsolete) {
            $id = trim((string) $this->db->fetchOne('SELECT value FROM setting WHERE id=?', [self::SECOND_REVIEW_SETTING]));
            $triggers = $id === '' || ($details['output'] ?? 'email') !== 'email' ? []
                : self::secondReviewTriggers($draft, $finding->getDomain()->getHostname(), $details);
            if (!$triggers) {
                if ($obsolete) return $this->update($run, ['state'=>'waiting','reason'=>'review_decision'], $details);
                unset($details['secondReview']);
                return false;
            }
            $config = $this->routes->configuration();
            $registry = $config['registry'];
            $cli = $this->mcpRoutes?->profile(self::SECOND_REVIEW_SETTING, 'reviewer');
            if ($cli !== null) $registry = $this->catalog->withCli($registry);
            $profile = $registry['profiles'][$id] ?? null;
            if (!$profile || !in_array('reviewer', $profile['roles'], true)
                || ($cli === null && !in_array($config['profiles'][$id]['availability'] ?? null, ['ready','provider_budget'], true))) {
                return $this->update($run, ['state'=>'blocked','reason'=>'route_reviewer'], $details);
            }
            $job = $this->rounds->reviewDisclosure($finding, $draft, $id, hash('sha256', ReportRoundCatalog::json($registry)),
                $details['style'] ?? null, previousReview: $previousReview, fixHint: $details['externalFix']['hint'] ?? null);
            $details['secondReview'] = ['job'=>$job, 'hash'=>$hash, 'triggers'=>$triggers];
            return $this->update($run, [], $details);
        }
        if (in_array($job['state'] ?? '', ['queued','running'], true)) return null;
        $value = [];
        if (($job['state'] ?? null) === 'done') {
            try {
                $value = ReportRoundAdapter::validate('review', json_decode($job['result'] ?? 'null', true, flags: JSON_THROW_ON_ERROR),
                    json_decode($this->db->fetchOne('SELECT result FROM ai_text_job WHERE id=?', [$details['writer']]) ?: 'null', true, flags: JSON_THROW_ON_ERROR),
                    count($draft['members']), ReportRoundAdapter::usesOriginalDisclosureChecks($job['config'] ?? null));
            } catch (\DomainException) {
                $value = [];
            }
        }
        if (($value['verdict'] ?? '') === 'approved') return false;
        $objection = ($value['verdict'] ?? '') === 'changes_requested';
        if ($objection && ($revision = $this->requestRevision($run, $finding, $details, $reviewJob, $writerPages,
            secondReviewContentHash: self::gmailContentHash($draft))) !== null) {
            return $revision;
        }
        return $this->update($run, ['state'=>'waiting','reason'=>$objection ? 'review_unresolved' : 'review_decision'], $details);
    }

    /** Whether two writer jobs returned the same subject, opening and closing, ignoring spacing and quote style. */
    public static function sameWriterText(Connection $db, string $first, string $second): bool
    {
        $text = static function (string $job) use ($db): ?string {
            $value = json_decode((string) $db->fetchOne('SELECT result FROM ai_text_job WHERE id=?', [$job]), true);
            return is_array($value) ? self::writerText($value) : null;
        };
        $a = $text($first);
        return $a !== null && $a === $text($second);
    }

    public static function writerText(array $result): string
    {
        $joined = implode("\n", array_map('strval', array_intersect_key($result, array_flip(['subject','opening','closing']))));
        return trim(mb_strtolower(preg_replace(['/[„“”"‚‘’\']/u', '/\s+/u'], ['', ' '], $joined) ?? $joined));
    }

    /** @return list<string> */
    public static function secondReviewTriggers(array $draft, string $host, array $details = []): array
    {
        $body = (string) ($draft['body'] ?? '');
        $triggers = [];
        if (preg_match('/^(?:Betroffen ist|Betroffen sind|The issue affects)\b(.*)$/mu', $body, $line)
            && !preg_match('/URL-Parameter[n]? „[^“]+“(?: und „[^“]+“)? (?:unter|auf)|URL parameters? “[^”]+”(?: and “[^”]+”)? (?:under|on)'
                .'|Suche der Website|site search|Sortierung|sorting|^ das Pfadsegment (?:nach „[^“]+“|an Position \d+) in der URL\.$|^ das erste Pfadsegment direkt nach dem Domainnamen in der URL\.$'
                .'|^ the path segment (?:after “[^”]+”|at position \d+) in the URL\.$|^ the first path segment directly after the domain name in the URL\.$/u', $line[1])) {
            $triggers[] = 'function';
        }
        $recipient = strtolower((string) ($draft['recipient'] ?? ''));
        if (str_contains($recipient, '@') && EmailWritingBlocks::foreignMailbox($recipient, $host)) $triggers[] = 'foreign_mailbox';
        $first = strtok($body, "\n");
        if (is_string($first) && preg_match('/^(?:Guten Tag|Dear) (?!an das|team|security|data)/u', $first) && !preg_match('/\bteam,$|Team\b/u', $first)) $triggers[] = 'person';
        if (preg_match('/^(?:Sicherheitsmeldung|Security report): [^\n]+ (?:und|and) /u', (string) ($draft['subject'] ?? ''))) $triggers[] = 'combined';
        if (!empty($details['lintWarnings'])) $triggers[] = 'lint_warning';
        return $triggers;
    }

    public static function reviewHash(array $draft): string
    {
        return hash('sha256', ReportRoundCatalog::json(array_intersect_key($draft, array_flip([
            'channel','recipient','subject','body','language','contactBasis','roundId','jobId','members','profile_revision',
        ]))));
    }

    /** Hash the three original UTF-8 byte strings, each preceded by a four-byte big-endian length. */
    public static function gmailContentHash(array $draft): string
    {
        $hash = hash_init('sha256');
        foreach (['recipient', 'subject', 'body'] as $field) {
            hash_update($hash, pack('N', strlen($draft[$field])));
            hash_update($hash, $draft[$field]);
        }
        return hash_final($hash);
    }

    public static function gmailApprovalMatches(array $approval, string $runId, string $host, string $reviewHash, array $draft): bool
    {
        return ($approval['runId'] ?? null) === $runId && ($approval['host'] ?? null) === $host
            && ($approval['reviewHash'] ?? null) === $reviewHash
            && ($approval['contentSha256'] ?? null) === self::gmailContentHash($draft)
            && ($approval['routeEvidenceSha256'] ?? null) === self::gmailRouteEvidenceHash($draft);
    }

    public static function gmailApprovalAccount(mixed $approval): ?string
    {
        $account = is_array($approval) ? ($approval['account'] ?? null) : $approval;
        return is_string($account) ? $account : null;
    }

    private static function gmailRouteEvidenceHash(array $draft): string
    {
        // The current round basis includes the selected route revisions. Review members carry the source URL and origin.
        return hash('sha256', ReportRoundCatalog::json([$draft['recipient'], $draft['contactBasis'], $draft['members']]));
    }

    private static function verifyAuditHashes(array $draft, string $contentSha256, string $routeEvidenceSha256): void
    {
        $contentHash = self::gmailContentHash($draft);
        if (!hash_equals($contentSha256, $contentHash)) throw new \DomainException('gmail_content_changed');
        if (!hash_equals($routeEvidenceSha256, self::gmailRouteEvidenceHash($draft))) throw new \DomainException('contact_evidence_changed');
    }

    private function auditDraft(array $run, Finding $finding, bool $withLintContext = false): array
    {
        $details = $run['details'];
        if (!isset($details['round'], $details['writer'])) throw new \DomainException('stale');
        try {
            $draft = $this->emails->draft($finding, $details['round'], $details['writer'], withReviewMembers: true, withLintContext: $withLintContext);
        } catch (EmailPreparationException|\DomainException) {
            throw new \DomainException('stale');
        }
        if ($draft['channel'] !== 'email') throw new \DomainException('stale');
        return $draft;
    }

    private static function externalReviewApproval(array $details): ?array
    {
        $decision = $details['reviewDecision'] ?? [];
        return ($decision['source'] ?? null) === 'external_audit' && ($decision['verdict'] ?? null) === 'ok'
            && ($decision['writer'] ?? null) === ($details['writer'] ?? null) ? $decision : null;
    }

    private function assertNoSecondReviewObjection(array $details, Finding $finding, string $reviewHash, string $contentSha256): void
    {
        $objectionHash = $details['secondReviewObjection']['contentSha256'] ?? null;
        if ($objectionHash === null && !empty($details['autoRevisions'])) {
            // Runs queued before the objection hash was stored still have the original writer job.
            $revision = end($details['autoRevisions']);
            if (($revision['second'] ?? false) && $revision['revision'] === $details['writer']) {
                $objectionHash = $this->emails->frozenContentHash($finding, $revision['writer']);
            }
        }
        if ($objectionHash !== null && hash_equals($objectionHash, $contentSha256)) {
            throw new \DomainException('second_review_open');
        }
        $second = $details['secondReview'] ?? [];
        if (($second['hash'] ?? null) === $reviewHash && $this->db->fetchOne("SELECT 1 FROM ai_text_job
            WHERE id=? AND round_id=? AND parent_id=? AND kind='review' AND state='done'
                AND json_extract(result,'$.verdict')='changes_requested' AND json_type(config,'$.disclosureDiff') IS NULL",
            [$second['job'] ?? null, $details['round'], $details['writer']])) {
            throw new \DomainException('second_review_open');
        }
    }

    /** The persisted review must cover the same writer revision and current contact. */
    public function reviewedEmail(array $run, Finding $finding, bool $withLintContext = false): array
    {
        $draft = $this->validateReviewedEmail($run, $finding, $withLintContext);
        self::assertAuditedDraft($this->db, $run, $draft);
        return $draft;
    }

    public static function assertAuditedDraft(Connection $db, array $run, array $draft): void
    {
        $details = $run['details'];
        self::assertGmailApprovalAllowed($db, $run, $details, self::gmailContentHash($draft), self::reviewHash($draft));
    }

    private function validateReviewedEmail(array $run, Finding $finding, bool $withLintContext = false): array
    {
        $details = $run['details'];
        if ($approval = self::externalReviewApproval($details)) {
            $draft = $this->auditDraft($run, $finding, $withLintContext);
            $host = strtolower(rtrim($finding->getDomain()->getHostname(), '.'));
            $reviewHash = self::reviewHash($draft);
            if (!self::gmailApprovalMatches($approval, $run['id'], $host, $reviewHash, $draft)
                || $approval['reviewHash'] !== ($details['reviewHash'] ?? null)) throw new \DomainException('stale');
            $this->assertNoSecondReviewObjection($details, $finding, $reviewHash, $approval['contentSha256']);
            return $draft + ['verdict'=>'approved'];
        }
        if (!isset($details['round'], $details['writer'], $details['review'], $details['reviewHash'])) {
            throw new \DomainException('stale');
        }
        try {
            $draft = $this->emails->draft($finding, $details['round'], $details['writer'], withReviewMembers: true, withLintContext: $withLintContext);
            $review = $this->db->fetchAssociative("SELECT result,config FROM ai_text_job WHERE id=? AND round_id=?
                AND parent_id=? AND kind='review' AND state='done' AND json_type(config,'$.disclosureDiff') IS NULL",
                [$details['review'], $details['round'], $details['writer']]);
            $writer = $this->db->fetchOne('SELECT result FROM ai_text_job WHERE id=?', [$details['writer']]);
            $result = ReportRoundAdapter::validate('review', json_decode($review['result'] ?? 'null', true, flags: JSON_THROW_ON_ERROR),
                json_decode($writer ?: 'null', true, flags: JSON_THROW_ON_ERROR), count($draft['members']),
                ReportRoundAdapter::usesOriginalDisclosureChecks($review['config'] ?? null));
        } catch (EmailPreparationException|\DomainException) {
            throw new \DomainException('stale');
        }
        if ($draft['channel'] !== 'email' || $result['verdict'] !== 'approved'
            || !self::matchesWriterSelection($details, $finding->getId(), $draft['selection'])
            || !hash_equals($details['reviewHash'], self::reviewHash($draft))) {
            throw new \DomainException('stale');
        }
        $second = $details['secondReview'] ?? [];
        if (($second['hash'] ?? null) === $details['reviewHash'] && !$this->db->fetchOne("SELECT 1 FROM ai_text_job
            WHERE id=? AND round_id=? AND parent_id=? AND kind='review' AND state='done'
                AND json_extract(result,'$.verdict')='approved' AND json_type(config,'$.disclosureDiff') IS NULL",
            [$second['job'] ?? null, $details['round'], $details['writer']])) {
            throw new \DomainException('stale');
        }
        return $draft + ['verdict' => 'approved'];
    }

    private function lintDraft(array &$details, string $mode, array $draft, ?string $hash): bool
    {
        unset($details['lint'], $details['lintDryRun'], $details['lintWarnings'], $details['rulesetVersion'], $details['lintReviewHash']);
        if ($mode === 'off' || ($draft['channel'] ?? 'email') !== 'email') return false;

        $context = $draft['lintContext'] ?? [];
        $hits = (new EmailBlockLint())->inspect($draft, $context);
        $warnings = array_values(array_filter($hits, static fn (array $hit): bool => $hit['severity'] === 'warning'));
        $blockers = array_values(array_filter($hits, static fn (array $hit): bool => $hit['severity'] !== 'warning'));
        if ($warnings) $details['lintWarnings'] = $warnings;
        if ($mode === 'dry_run') {
            $details['lintDryRun'] = $blockers;
            $blockers = array_values(array_filter($blockers, static fn (array $hit): bool => EmailBlockLint::isMandatoryPlatformHit($hit, $context)));
            if (!$blockers) return false;
        }
        $details['rulesetVersion'] = EmailBlockLint::VERSION;
        $details['lintReviewHash'] = $hash;
        if ($blockers) $details['lint'] = array_map(static fn (array $hit): array => array_diff_key($hit, ['severity' => true]), $blockers);
        return $blockers !== [];
    }

    private function missingGmailRevision(array &$details, string $mode): bool
    {
        if ($mode === 'off' || self::externalReviewApproval($details) !== null) return false;
        $complete = isset($details['round'], $details['writer'], $details['review'], $details['reviewHash']);
        if ($complete && (int) $this->db->fetchOne('SELECT COUNT(*) FROM ai_text_job WHERE id IN (?, ?) AND result IS NOT NULL', [$details['writer'], $details['review']]) === 2) {
            return false;
        }
        if (!$this->lintDraft($details, $mode, [], null)) return false;
        unset($details['review'], $details['reviewHash']);
        return true;
    }

    private function holdForLint(array $run, array $details): array
    {
        unset($details['gmailApproved']);
        return $this->update($run, ['stage'=>4,'state'=>'waiting','reason'=>'review_decision'], $details);
    }

    private static function replacementBinding(array $attempt): array
    {
        return ['attemptId'=>$attempt['attempt_id'],'draftId'=>$attempt['draft_id'],'messageId'=>$attempt['message_id'],
            'contentSha256'=>$attempt['content_sha256']];
    }

    public function gmailTextEditAvailable(): bool
    {
        return GmailDraftTracking::receiptsAvailable($this->db) && GmailDraftTracking::available($this->db)
            && (bool)$this->db->fetchOne("SELECT 1 FROM sqlite_master WHERE name='disclosure_stage_run'");
    }

    public function gmailTextEditCandidates(array $hosts, ?string $case, int $limit, string $after): array
    {
        return $this->db->fetchAllAssociative("SELECT a.*, d.hostname FROM gmail_draft_attempt a
            JOIN finding f ON f.id=a.finding_id JOIN domain d ON d.id=f.domain_id
            WHERE a.state='verified' AND a.attempt_id>?
                AND (? IS NULL OR a.finding_id=?)
                AND (? OR lower(rtrim(d.hostname,'.')) IN (?))
            ORDER BY a.attempt_id LIMIT ?", [$after, $case, $case, !$hosts, $hosts, $limit],
            [ParameterType::STRING, ParameterType::STRING, ParameterType::STRING, ParameterType::BOOLEAN, ArrayParameterType::STRING, ParameterType::INTEGER]);
    }

    public function previewGmailTextEdit(array $candidate, array $edit): array
    {
        [$attempt] = $this->gmailTextEditSource($candidate);
        $draft = ($this->gmail)()->readForTextEdit($attempt, $edit);
        $preview = isset($edit['replace_exact']) ? GmailDraftTextEdit::previewReplacement($draft['body'], $edit['replace_exact'])
            : GmailDraftTextEdit::preview($draft['body'], $edit['remove_exact']);
        $recovering = isset($edit['replace_exact']) && ($draft['reused'] ?? null) === true;
        if (array_key_exists('target_body_sha256', $draft) && (!$recovering || $preview['body'] === null
            || hash('sha256', $preview['body']) !== $draft['target_body_sha256'])) {
            throw new \DomainException('replacement_pending');
        }
        return $preview + ['draft'=>$draft, 'recovering'=>$recovering];
    }

    public function applyGmailTextEdit(array $candidate, array $edit, array $preview): array
    {
        return $this->withGmailReplacementLock(fn (): array => $this->applyLockedGmailTextEdit($candidate, $edit, $preview), 'busy');
    }

    private function applyLockedGmailTextEdit(array $candidate, array $edit, array $preview): array
    {
        $gmail = ($this->gmail)();
        [$attempt, $runRevision, $prepared] = $this->db->transactional(function () use ($candidate, $edit, $preview, $gmail): array {
            [$attempt, $run] = $this->gmailTextEditSource($candidate);
            return [$attempt, $run === null ? null : self::revision($run),
                $gmail->prepareTextEdit($attempt, $preview['draft'], $preview['body'], $edit)];
        });

        // The bridge journals the per-attempt mutation. A later invocation can replay its receipt.
        $verified = $gmail->replace($attempt, $prepared, 'manual');

        return $this->write(function () use ($attempt, $runRevision, $prepared, $gmail, $verified): array {
            [$current, $run] = $this->gmailTextEditSource($attempt);
            if (($run === null ? null : self::revision($run)) !== $runRevision) throw new \DomainException('run_changed');
            $after = self::replacementBinding($verified['changes'] + $attempt);
            $gmail->bindReplacement($current, $verified, preserveEvaluation: true);
            if ($run !== null) {
                $details = $run['details'];
                $details['gmailReceipt'] = $after;
                $details['gmailTextEdit'] = ['contentSha256'=>$after['contentSha256'], 'body'=>$prepared['request']['body']];
                $details['draftCheckAt'] = time() + self::DRAFT_CHECK_INTERVAL;
                $this->update($run, [], $details, audit: ['operation'=>'gmail_text_edit',
                    'before'=>self::replacementBinding($attempt) + ['bodySha256'=>$prepared['oldBodySha256']],
                    'after'=>$after + ['bodySha256'=>$prepared['bodySha256']]]);
            }
            return $after;
        });
    }

    private function gmailTextEditSource(array $candidate): array
    {
        $id = $candidate['finding_id'];
        $holder = $this->db->fetchAssociative("SELECT * FROM disclosure_stage_run WHERE finding_id=?
            AND COALESCE(json_extract(details,'$.gmailAttemptId'),id)=? ORDER BY rowid DESC LIMIT 1", [$id, $candidate['attempt_id']]);
        $holder = $holder === false ? null : self::decode($holder);
        $current = self::currentRun($this->db, $id);
        $cases = array_values(array_unique([$id, ...($holder === null ? [] : self::contactBundleCases($holder, true)),
            ...($current === null ? [] : self::contactBundleCases($current, true))]));
        if ($this->grouping->sent($holder ?? $current ?? ['reason'=>null], $cases)
            || ($current !== null && in_array($current['reason'], ['draft_sent', 'operator_contacted'], true))
            || $this->guard->contactedCases($cases, strictTracking: true)) {
            throw new \DomainException('sent_evidence');
        }
        if ($this->db->fetchOne("SELECT 1 FROM disclosure_stage_run r
            WHERE (state='running' OR json_type(details,'$.replaceRequest') IS NOT NULL OR json_type(details,'$.deleteRequest') IS NOT NULL
                OR (json_type(details,'$.replaceOf') IS NOT NULL AND json_type(details,'$.gmailDispatch') IS NULL))
            AND (finding_id IN (:cases) OR EXISTS (SELECT 1 FROM json_each(details,'$.members') WHERE key IN (:cases))
                OR EXISTS (SELECT 1 FROM json_each(details,'$.duplicates') WHERE key IN (:cases))) LIMIT 1",
            ['cases'=>$cases], ['cases'=>ArrayParameterType::STRING])
            || $this->db->fetchOne("SELECT 1 FROM gmail_draft_follow_up WHERE finding_id IN (?)
                AND status IN ('replacing','deleting') LIMIT 1", [$cases], [ArrayParameterType::STRING])) {
            throw new \DomainException('run_or_replacement_active');
        }
        $attempt = ($this->gmail)()->replacementSource($id, $candidate['attempt_id']);
        if ($attempt === null || !in_array($attempt['tracking_status'], [null, 'draft', 'replaced_internal'], true)) {
            throw new \DomainException('draft_not_verified');
        }
        foreach (['receipt_revision', 'draft_id', 'message_id', 'content_sha256'] as $key) {
            if ($attempt[$key] !== $candidate[$key]) throw new \DomainException('gmail_attempt_changed');
        }
        return [$attempt, $holder];
    }

    private function replacementAttempt(array $run, GmailDraftService $gmail): ?array
    {
        if ($run['stage'] !== 4 || $run['target'] !== 4 || $run['state'] !== 'waiting' || !self::replacementReady($run)
            || !self::replacing($run) || ($run['details']['replaceOf']['attemptId'] ?? null) !== self::gmailAttemptId($run)) return null;
        $attempt = $gmail->replacementSource($run['finding_id'], self::gmailAttemptId($run));
        if (!$attempt || array_intersect_key($run['details']['replaceOf'], self::replacementBinding($attempt)) !== self::replacementBinding($attempt)) {
            return null;
        }
        return $attempt;
    }

    public static function replacementReady(array $run): bool
    {
        return in_array($run['reason'], ['replace_ready', self::AUTO_MUTATIONS_DISABLED], true);
    }

    public function gmailReplacementPreview(array $hosts): array
    {
        if (!$hosts) return [];
        $gmail = ($this->gmail)();
        $preview = [];
        foreach ($this->select(['stage'=>4,'state'=>'waiting','hosts'=>$hosts]) as $run) {
            if (!self::replacing($run) || !self::replacementReady($run)) continue;
            $attempt = $this->replacementAttempt($run, $gmail);
            $finding = $this->findings->find($run['finding_id']);
            $draft = null;
            $pause = $run['reason'] === self::AUTO_MUTATIONS_DISABLED ? $run['reason'] : null;
            if ($finding instanceof Finding) {
                try {
                    $draft = $this->reviewedEmail($run, $finding);
                } catch (\DomainException $error) {
                    $pause = match ($error->getMessage()) {
                        'external_fix_open' => 'audit_required',
                        'rejected_content' => 'rejected_content',
                        default => $pause,
                    };
                }
            }
            $preview[] = [
                'id'=>$run['finding_id'],'host'=>$run['hostname'],'draftId'=>$run['details']['replaceOf']['draftId'] ?? null,
                'approved'=>$draft !== null,'different'=>$draft !== null && $attempt
                    ? !hash_equals($attempt['content_sha256'], $gmail->replacementContentHash($draft)) : null,
                'eligible'=>$attempt !== null,'revision'=>self::revision($run),
                'pauseReason'=>$pause,
            ];
        }
        return $preview;
    }

    public function replaceGmailDraft(string $id, string $revision, string $origin = 'auto'): array
    {
        return $this->withGmailReplacementLock(fn (): array => $this->replaceLockedGmailDraft($id, $revision, $origin), 'busy');
    }

    public function withGmailReplacementLock(callable $operation, string $busyReason): mixed
    {
        // Serialize replacement dispatch and closure from intent validation through the final write.
        $path = $this->db->getParams()['path'] ?? null;
        $lock = is_string($path) && $path !== '' ? @fopen((realpath($path) ?: $path).'.gmail-replace.lock', 'c') : false;
        if ($lock === false) throw new \DomainException('gmail_unavailable');
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) throw new \DomainException($busyReason);
            return $operation();
        } finally {
            fclose($lock);
        }
    }

    private function replaceLockedGmailDraft(string $id, string $revision, string $origin): array
    {
        $gmail = ($this->gmail)();
        $dispatch = $this->write(function () use ($id, $revision, $gmail, $origin): array|string {
            $run = $this->actionRun($id, $revision);
            $attempt = $this->replacementAttempt($run, $gmail);
            $finding = $this->findings->find($id);
            if (!$attempt || !$finding instanceof Finding || !$this->worklist->contains($id)
                || !ContactWorklist::openForFirstContact($this->db, $id, $run['details']['round'] ?? null, $attempt['attempt_id'])) {
                throw new \DomainException('draft_not_verified');
            }
            $platform = $this->runPlatformStatus($run, $finding->getDomain()->getHostname());
            if ($platform['hold'] !== null) {
                $this->holdForPlatform($run, $platform['hold']);
                return $platform['hold'];
            }
            if (!isset($run['details']['replaceRequest']) && $this->refreshPlatformBinding($run, $platform['platform']) !== null) return 'run_changed';
            if (($run['details']['platform'] ?? null) !== $platform['platform']) return 'platform_contact_changed';
            if (isset($run['details']['platform']) && $this->grouping->platformContact($run) === null) {
                $this->waitForContact($run, $run['details'], 'platform_contact_missing');
                return 'platform_contact_missing';
            }
            if ($this->guard->needsContactOverride($run)) throw new \DomainException('operator_contacted');
            if ($origin !== 'manual' && ($run['details']['replaceOf']['reason'] ?? null) === 'claims_changed') {
                return ['job'=>$run['id'], 'state'=>'waiting', 'reason'=>$run['reason']];
            }
            $mode = $this->settings->emailLintMode();
            $draft = $this->validateReviewedEmail($run, $finding, withLintContext: $mode !== 'off');
            $details = $run['details'];
            if (($objection = self::reopenRejectedObjection($this->db, $run, $details, self::gmailContentHash($draft), $details['reviewHash'])) !== null) {
                if (!isset($details['replaceRequest'])) {
                    $changes = $objection === 'rejected_content' ? ['state'=>'blocked', 'reason'=>$objection]
                        : ['state'=>'waiting', 'reason'=>'review_decision'];
                    $this->update($run, $changes, $details);
                }
                return $objection;
            }
            if ($this->lintDraft($details, $mode, $draft, $details['reviewHash'])) {
                $this->holdForLint($run, $details);
                return 'review_decision';
            }
            $resuming = isset($details['replaceRequest']);
            if ($origin !== 'manual' && (!empty($details['manualBundleGmail']) || !$this->settings->gmailAutoMutationsEnabled())) {
                return $this->waitForAutomaticReplacement($run, $details);
            }
            if (isset($details['manualBundle']) && self::externalReviewApproval($details) === null) {
                throw new \DomainException('review_decision');
            }
            try {
                $prepared = $gmail->prepareReplacement($finding, $attempt, $draft, !empty($details['pilotSql']) ? $run['id'] : null);
            } catch (RecipientMxBlocked $error) {
                return $this->holdForRecipientMx($run, $finding, $details, $error->mx)['reason'];
            }
            $intent = ['reviewHash'=>$details['reviewHash'],'contentSha256'=>$prepared['changes']['content_sha256']];
            if ($resuming && $details['replaceRequest'] !== $intent) {
                throw new \DomainException('replacement_pending');
            }
            $details['replaceRequest'] = $intent;
            if ($details !== $run['details']) {
                $this->update($run, [], $details);
                $run = $this->actionRun($id, null);
            }
            return [$attempt, $prepared, self::revision($run), $resuming, $finding, $run['id'], $intent];
        });
        if (is_string($dispatch)) throw new \DomainException($dispatch);
        if (isset($dispatch['state'])) return $dispatch;
        [$attempt, $prepared, $dispatchRevision, $resuming, $finding, $runId, $intent] = $dispatch;

        try {
            $verified = $gmail->replace($attempt, $prepared, $origin);
        } catch (RecipientMxBlocked $error) {
            $this->write(function () use ($id, $dispatchRevision, $finding, $resuming, $error): void {
                $run = $this->actionRun($id, $dispatchRevision);
                $details = $run['details'];
                // Preserve an earlier mutation intent while the bridge may still be reconciling it.
                if (!($error->replacementPending ?? $resuming)) unset($details['replaceRequest']);
                $this->holdForRecipientMx($run, $finding, $details, $error->mx);
            });
            throw $error;
        } catch (\DomainException $error) {
            if ($error->getMessage() === self::AUTO_MUTATIONS_DISABLED && $origin !== 'manual') {
                return $this->write(function () use ($id, $dispatchRevision, $resuming): array {
                    $run = $this->actionRun($id, $dispatchRevision);
                    $details = $run['details'];
                    if (!$resuming) unset($details['replaceRequest']);
                    return $this->waitForAutomaticReplacement($run, $details);
                });
            }
            if (($error instanceof GmailReplacementRejected
                && ($error->journalClear || !$resuming || $error->getMessage() === 'update_unsupported'))
                || ($error instanceof GmailRateLimited && ($error->replacementJournalClear || ($error->beforeDispatch && !$resuming)))) {
                [$settled] = $this->replacementBusyRetry->run(fn () => $this->write(function () use ($runId, $intent, $attempt, $error): void {
                    $run = $this->runById($runId);
                    $details = $run['details'] ?? [];
                    if (($details['replaceRequest'] ?? null) !== $intent
                        || self::gmailAttemptId($run) !== $attempt['attempt_id']
                        || array_intersect_key($details['replaceOf'] ?? [], self::replacementBinding($attempt))
                            !== self::replacementBinding($attempt)) return;
                    unset($details['replaceRequest']);
                    $changes = $error->getMessage() === 'gmail_changed_by_user'
                        ? ['state'=>'waiting','reason'=>'gmail_changed_by_user'] : [];
                    $this->update($run, $changes, $details);
                }));
                if (!$settled) throw new \DomainException('replacement_commit_busy');
            }
            throw $error;
        }
        try {
            return $this->finishReplacement($id, $dispatchRevision, $gmail, $attempt, $prepared, $verified);
        } catch (\DomainException $error) {
            $code = $error->getMessage();
            if (in_array($code, ['run_changed', 'gmail_changed_by_user'], true)) {
                // The bridge has closed its journal. Release this intent without applying a stale run update.
                [$settled] = $this->replacementBusyRetry->run(fn () => $this->write(function () use ($runId, $intent, $attempt, $dispatchRevision, $code): void {
                    $run = $this->runById($runId);
                    $details = $run['details'] ?? [];
                    if (($details['replaceRequest'] ?? null) !== $intent
                        || array_intersect_key($details['replaceOf'] ?? [], self::replacementBinding($attempt))
                            !== self::replacementBinding($attempt)) return;
                    $changes = [];
                    if ($code === 'run_changed') $details['replaceCompleted'] = $intent;
                    if ($code === 'gmail_changed_by_user' && self::revision($run) === $dispatchRevision) {
                        $changes = ['reason'=>$code];
                    }
                    unset($details['replaceRequest']);
                    $this->update($run, $changes, $details);
                }));
                if (!$settled) throw new \DomainException('replacement_commit_busy');
            }
            throw $error;
        }
    }

    private function finishReplacement(string $id, string $revision, GmailDraftService $gmail, array $attempt, array $prepared, array $verified,
        ?\Closure $confirmReadbackBinding = null): array
    {
        [$completed, $receipt] = $this->replacementBusyRetry->run(fn (): array => $this->write(
            function () use ($id, $revision, $gmail, $attempt, $verified, $confirmReadbackBinding): array {
                $run = $this->actionRun($id, $revision);
                $current = $this->replacementAttempt($run, $gmail);
                if (!$current || $current['receipt_revision'] !== $attempt['receipt_revision']) throw new \DomainException('run_changed');
                if ($this->grouping->sent($run, $this->operatorEditBundleCases($run['id'])) || $this->guard->needsContactOverride($run)) {
                    throw new \DomainException('draft_sent');
                }
                $this->checkReconciledDraftTracking([
                    'attemptId'=>$current['attempt_id'], 'account'=>$current['account'],
                    'draftId'=>$verified['changes']['draft_id'], 'messageId'=>$verified['changes']['message_id'],
                ], replacing: true);
                if ($confirmReadbackBinding !== null) $confirmReadbackBinding($run);
                $gmail->bindReplacement($current, $verified);
                $details = $run['details'];
                $details['gmailDispatch'] = time();
                $details['gmailReceipt'] = self::replacementBinding($verified['changes'] + $current);
                $details['draftCheckAt'] = time()+self::DRAFT_CHECK_INTERVAL;
                unset($details['replaceRequest'], $details['replaceCompleted'], $details['deletePaused'], $details['gmailTextEdit']);
                $this->guard->release($run['id'], 'draft_verified');
                $this->update($run, ['stage'=>5,'target'=>5,'state'=>'done','reason'=>null], $details,
                    audit: ['operation'=>$confirmReadbackBinding !== null ? 'gmail_reconcile_replacement' : 'gmail_replace']);
                return $details['gmailReceipt'];
            },
        ), beforeRetry: function () use ($gmail, $attempt, $prepared, $verified): void {
            // The last readback predates the wait. Recheck without the app writer lock or a second Gmail mutation.
            try {
                $current = $gmail->readReplacement($attempt, $prepared);
            } catch (\DomainException $error) {
                if (!in_array($error->getMessage(), ['already_sent', 'draft_sent', 'draft_missing', 'draft_removed'], true)) throw $error;
                throw new \DomainException('gmail_changed_by_user');
            }
            if (($current['changes'] ?? null) !== $verified['changes']) throw new \DomainException('gmail_changed_by_user');
        });
        if (!$completed) throw new \DomainException('replacement_commit_busy');
        return $receipt;
    }

    private function waitForAutomaticReplacement(array $run, array $details): array
    {
        if ($run['reason'] !== self::AUTO_MUTATIONS_DISABLED || $details !== $run['details']) {
            $this->update($run, ['state'=>'waiting','reason'=>self::AUTO_MUTATIONS_DISABLED], $details);
        }
        return ['job'=>$run['id'],'state'=>'waiting','reason'=>self::AUTO_MUTATIONS_DISABLED];
    }

    private static function deletionAttemptId(array $run, bool $recovering = false): ?string
    {
        $details = $run['details'];
        if (isset($details['replaceRequest']) || isset($details['replaceCompleted'])) return null;
        if (isset($details['supersededDraft']['attemptId'])) return $details['supersededDraft']['attemptId'];
        if (isset($details['reportedClosure']) || $run['reason'] === 'draft_sent') return null;

        $attemptId = self::gmailAttemptId($run);
        $replacing = self::replacing($run) && ($details['replaceOf']['attemptId'] ?? null) === $attemptId
            && (($run['stage'] === 4 && $run['state'] === 'waiting')
                || ($recovering && ($run['stage'] === 4 && $run['state'] !== 'running'
                    || $run['stage'] === 3 && $run['state'] === 'done')));
        $removed = $recovering && $run['stage'] === 5 && $run['state'] === 'waiting' && $run['reason'] === 'draft_removed';
        $filed = $run['stage'] === 5 && ($run['state'] === 'done' || $run['reason'] === self::AUTO_MUTATIONS_DISABLED
                || ($recovering && in_array($run['state'], ['waiting','blocked'], true)))
            && isset($details['gmailDispatch']);
        return $replacing || $removed || $filed || ($recovering && isset($details['deleteRequest'])) ? $attemptId : null;
    }

    private function deletionAttempt(array $run, GmailDraftService $gmail, bool $recovering = false): ?array
    {
        $id = self::deletionAttemptId($run, $recovering);
        if ($id === null) return null;
        $attempt = $recovering ? $gmail->deletionRecoverySource($run['finding_id'], $id)
            : $gmail->deletionSource($run['finding_id'], $id, isset($run['details']['deleteRequest']), self::replacing($run));
        if ($attempt === null) return null;
        $binding = $run['details']['supersededDraft']
            ?? (self::replacing($run) ? $run['details']['replaceOf'] : ($run['details']['gmailReceipt'] ?? []));
        $expected = self::replacementBinding($attempt);
        return array_diff_assoc(array_intersect_key($binding, $expected), $expected) === [] ? $attempt : null;
    }

    public function gmailDeletionPreview(array $hosts): array
    {
        if (!$hosts) return [];
        $gmail = ($this->gmail)();
        $superseded = array_map(self::decode(...), $this->db->fetchAllAssociative("SELECT r.*,d.hostname FROM disclosure_stage_run r
            JOIN finding f ON f.id=r.finding_id JOIN domain d ON d.id=f.domain_id
            WHERE lower(rtrim(d.hostname,'.')) IN (?) AND json_type(r.details,'$.supersededDraft')='object'",
            [$hosts], [ArrayParameterType::STRING]));
        $preview = [];
        foreach ([...$this->select(['hosts'=>$hosts]), ...$superseded] as $run) {
            if (isset($preview[$run['id']])) continue;
            $attempt = $this->deletionAttempt($run, $gmail);
            $details = $run['details'];
            $issue = $details['deleteIssue'] ?? match (true) {
                isset($details['replaceRequest']), isset($details['replaceCompleted']) => 'replacement_pending',
                $run['reason'] === 'draft_removed' => 'draft_removed (use gmail-reconcile --deletion --run-id='.$run['id'].')',
                self::deletionAttemptId($run) === null => $run['reason'] ?? 'gmail_not_ready',
                default => null,
            };
            $preview[$run['id']] = [
                'id'=>$run['finding_id'],'runId'=>$run['id'],'host'=>strtolower(rtrim($run['hostname'],'.')),'draftId'=>$attempt['draft_id'] ?? null,
                'revision'=>self::revision($run),'pendingTarget'=>$details['deleteRequest']['to'] ?? null,
                'unsettled'=>GmailDraftTracking::unsettled($this->db, $run['finding_id']),
                'issue'=>$issue,
                'pauseReason'=>$details['deletePaused'] ?? null,
            ];
        }
        return array_values($preview);
    }

    private function deletionRun(string $id, ?string $revision, ?string $runId): array
    {
        if ($runId !== null) {
            $run = $this->runById($runId);
            if ($run && (isset($run['details']['supersededDraft'])
                    || (isset($run['details']['deletedDraft']) && in_array($run['reason'], ['merged_into','duplicate_finding'], true)))
                && $run['finding_id'] === $id
                && ($revision === null || hash_equals(self::revision($run), $revision))) return $run;
        }
        $run = $this->actionRun($id, $revision);
        if ($run['finding_id'] !== $id || ($runId !== null && $run['id'] !== $runId)) throw new \DomainException('run_changed');
        return $run;
    }

    public function deleteGmailDraft(string $id, string $revision, string $to, ?string $runId = null, string $origin = 'auto'): array
    {
        if (!in_array($to, ['contact_decision','review_decision'], true)) throw new \DomainException('target_invalid');
        $gmail = ($this->gmail)();
        $dispatch = $this->write(function () use ($id, $revision, $to, $gmail, $runId, $origin): array {
            $run = $this->deletionRun($id, $revision, $runId);
            $attempt = $this->deletionAttempt($run, $gmail);
            if (!$attempt) throw new \DomainException('not_verified');
            $details = $run['details'];
            if (isset($details['deleteIssue'])) throw new \DomainException($details['deleteIssue']);
            $intent = $details['deleteRequest'] ?? null;
            $resuming = $intent !== null;
            if ($intent !== null && ($intent['to'] !== $to || $intent['leaseUntil'] > time())) {
                throw new \DomainException('delete_pending');
            }
            $lead = isset($details['supersededDraft']) ? $this->current($id) : null;
            $manualBundle = isset($lead['details']['manualBundle']);
            if ($origin !== 'manual' && ($manualBundle || !empty($details['manualBundleGmail']) || !$this->settings->gmailAutoMutationsEnabled())) {
                return $this->waitForAutomaticDeletion($run, $details);
            }
            if ($manualBundle && ($lead['stage'] !== 5 || $lead['state'] !== 'done'
                || self::externalReviewApproval($lead['details']) === null || $this->bundleDraft($lead) === null)) {
                throw new \DomainException('bundle_draft_pending');
            }
            if (isset($details['manualBundle']) && self::replacing($run)) throw new \DomainException('bundle_draft_pending');
            if ($intent === null) {
                $gmail->markDeleting($attempt);
                $intent = ['to'=>$to,'status'=>$attempt['tracking_status'] ?? 'draft'];
            }
            $intent['leaseUntil'] = time() + 105;
            $run['details']['deleteRequest'] = $intent;
            $this->update($run, [], $run['details']);
            return [$attempt, self::revision($run), $resuming, $run['id']];
        });
        if (isset($dispatch['state'])) return $dispatch;
        [$attempt, $dispatchRevision, $resuming, $runId] = $dispatch;

        try {
            $receipt = $gmail->delete($attempt, $origin);
        } catch (\DomainException $error) {
            if ($error->getMessage() === self::AUTO_MUTATIONS_DISABLED && $origin !== 'manual') {
                return $this->write(function () use ($id, $dispatchRevision, $attempt, $gmail, $resuming, $runId): array {
                    $run = $this->deletionRun($id, $dispatchRevision, $runId);
                    $details = $run['details'];
                    if ($resuming) {
                        $details['deleteRequest']['leaseUntil'] = 0;
                    } else {
                        $gmail->restoreAfterDeleteRejection($attempt, $details['deleteRequest']['status'], deferred: true);
                        unset($details['deleteRequest']);
                    }
                    return $this->waitForAutomaticDeletion($run, $details);
                });
            }
            $this->write(function () use ($id, $dispatchRevision, $attempt, $gmail, $error, $resuming, $runId): void {
                $run = $this->deletionRun($id, $dispatchRevision, $runId);
                $details = $run['details'];
                $code = $error->getMessage();
                if (in_array($code, ['not_verified','already_sent','draft_missing','replacement_pending','gmail_changed_by_user'], true)
                    || (!$resuming && $error instanceof GmailRateLimited && $error->safeToRetry)
                    || (!$resuming && in_array($code, ['busy','authentication_failed','account_mismatch','gmail_unavailable'], true))) {
                    $status = $details['deleteRequest']['status'];
                    if ($code === 'draft_missing' && in_array($status, ['draft','replaced_internal'], true)) $status = 'unresolved';
                    if ($code === 'gmail_changed_by_user') $details['deleteIssue'] = $code;
                    $gmail->restoreAfterDeleteRejection($attempt, $status, $error instanceof GmailRateLimited);
                    unset($details['deleteRequest']);
                } else {
                    $details['deleteRequest']['leaseUntil'] = $error instanceof GmailRateLimited ? time() + $error->retryAfter : 0;
                }
                $this->update($run, [], $details);
            });
            throw $error;
        }

        return $this->write(function () use ($id, $receipt, $to, $gmail, $runId, $attempt): array {
            // The confirmed deletion survives unrelated edits to the run. Keep the attempt and pending target fenced.
            $run = $this->runById($runId);
            if (isset($run['details']['deletedDraft']) && array_diff_assoc($receipt, $run['details']['deletedDraft']) === []) {
                return $run['details']['deletedDraft'];
            }
            $run = $this->deletionRun($id, null, $runId);
            $current = $this->deletionAttempt($run, $gmail, recovering: true);
            if (!$current || $current['case_key'] !== $attempt['case_key']
                || self::replacementBinding($current) !== self::replacementBinding($attempt)
                || ($run['details']['deleteRequest']['to'] ?? null) !== $to) throw new \DomainException('run_changed');
            return $this->completeGmailDeletion($run, $current, $receipt, $to, $gmail);
        });
    }

    private function completeGmailDeletion(array $run, array $attempt, array $receipt, string $to, GmailDraftService $gmail,
        array $audit = []): array
    {
        $details = $run['details'];
        unset($details['deletePaused'], $details['deleteIssue']);
        if (isset($details['deletedDraft'])) $details['deletedDraftHistory'][] = $details['deletedDraft'];
        $details['deletedDraft'] = $receipt + ['gmailDispatch'=>$details['gmailDispatch'] ?? $details['replaceOf']['gmailDispatch'] ?? null];
        if (isset($details['supersededDraft'])) {
            $member = $run['finding_id'];
            $lead = $this->current($member);
            $memberBinding = $lead['details']['supersededDrafts'][$member] ?? [];
            if ($lead !== null && $lead['id'] !== $run['id'] && ($memberBinding['attemptId'] ?? null) === $attempt['attempt_id']
                && ($memberBinding['draftId'] ?? null) === $attempt['draft_id']) {
                $leadDetails = $lead['details'];
                $leadDetails['deletedMemberDrafts'][$member] = $details['deletedDraft'];
                unset($leadDetails['supersededDrafts'][$member]);
                if ($leadDetails['supersededDrafts'] === []) unset($leadDetails['supersededDrafts']);
                $this->update($lead, [], $leadDetails, audit: ['operation'=>'gmail_member_draft_removed', 'memberRun'=>$run['id']]);
            }
            if (isset($details['replaceOf'])) $details['replaceHistory'][] = $details['replaceOf'];
            unset($details['supersededDraft'], $details['deleteRequest'], $details['gmailDispatch'], $details['gmailReceipt'],
                $details['draftCheckAt'], $details['gmailApproved'], $details['replaceOf'], $details['gmailTextEdit']);
            $gmail->bindDeletion($attempt, $receipt);
            $changes = isset($run['details']['deletePaused']) ? ['state'=>'blocked'] : [];
            $this->update($run, $changes, $details, audit: $audit);
            return $details['deletedDraft'];
        }
        $details['gmailAttemptId'] = Uuid::v7()->toRfc4122();
        if (isset($details['replaceOf'])) $details['replaceHistory'][] = $details['replaceOf'];
        unset($details['gmailDispatch'], $details['gmailReceipt'], $details['draftCheckAt'], $details['feedback'],
            $details['gmailApproved'], $details['replaceOf'], $details['deleteRequest'], $details['gmailTextEdit']);
        if ($to === 'contact_decision') {
            $finding = $this->findings->find($run['finding_id']);
            if (isset($details['round']) && $finding instanceof Finding) $this->rounds->supersede($finding, $details['round']);
            if (isset($details['writer'])) $details['redraftOf'] = $details['writer'];
            unset($details['round'], $details['writer'], $details['review'], $details['reviewHash'], $details['reviewRetry'],
                $details['style'], $details['autoRevision'], $details['autoRevisions'], $details['contactChoice']);
        }
        $gmail->bindDeletion($attempt, $receipt);
        $changes = ['stage'=>$to === 'contact_decision' ? 2 : 4,'state'=>'waiting','reason'=>$to];
        if ($to === 'review_decision' && self::replacing($run)) $changes['target'] = 5;
        $this->update($run, $changes, $details, audit: $audit);
        return $details['deletedDraft'];
    }

    private function waitForAutomaticDeletion(array $run, array $details): array
    {
        $details['deletePaused'] = self::AUTO_MUTATIONS_DISABLED;
        // Superseded runs retain their link to the lead.
        $reason = isset($details['supersededDraft']) ? $run['reason'] : self::AUTO_MUTATIONS_DISABLED;
        if ($run['state'] !== 'waiting' || $details !== $run['details']) {
            $this->update($run, ['state'=>'waiting','reason'=>$reason], $details);
        }
        return ['job'=>$run['id'],'state'=>'waiting','reason'=>self::AUTO_MUTATIONS_DISABLED];
    }

    private function foreignMailboxBacked(Finding $finding, array $draft, array $run): bool
    {
        $details = $run['details'];
        $host = strtolower(rtrim($finding->getDomain()->getHostname(), '.'));
        if (isset($details['platform'])) {
            return ($this->grouping->platformContact(['details'=>$details])['destination'] ?? null) === ($draft['recipient'] ?? '');
        }
        if (!EmailWritingBlocks::foreignMailbox($draft['recipient'] ?? null, $host)) return true;
        $route = $this->contacts->state($finding)['selected'];
        if (!empty($route['provenance']['foreign_own_contact_confirmed'])
            && ($route['provenance']['source_current'] ?? true) && $route['destination'] === $draft['recipient']) {
            $binding = $route['provenance']['foreign_source_confirmation'] ?? null;
            if ($binding === null ? ($route['provenance']['manual_confirmation'] ?? false) === true
                : $binding === ($this->foreignSourceEvidence($run, $finding, $route)['binding'] ?? null)) return true;
        }
        $origin = ContactOrigin::forFinding($this->db, $finding->getId());
        if (in_array($origin['type'] ?? null, ['security_txt'], true)) return true;
        if (($origin['type'] ?? null) === 'imprint' && !EmailWritingBlocks::thirdParty($draft['recipient'] ?? null, $host, $origin)) return true;
        $writer = json_decode((string) $this->db->fetchOne('SELECT config FROM ai_text_job WHERE id=?', [$details['writer'] ?? '']), true) ?: [];
        return in_array($writer['contactRole'] ?? null, ['provider', 'parent'], true);
    }

    private function prepareGmail(array $run, Finding $finding, array $details): array
    {
        if (self::replacing($run)) return $this->update($run, ['stage'=>4,'target'=>4,'state'=>'blocked','reason'=>'stale'], $details);
        if ($details['output'] === 'form_text') return $this->update($run, ['state'=>'waiting','reason'=>'form_only'], $details);
        if (isset($details['manualBundle']) && self::externalReviewApproval($details) === null) {
            return $this->update($run, ['stage'=>4,'state'=>'waiting','reason'=>'review_decision'], $details);
        }
        $mode = $this->settings->emailLintMode();
        if ($this->missingGmailRevision($details, $mode)) return $this->holdForLint($run, $details);
        if (isset($details['round']) && !$this->roundSelectionCurrent($finding, $details)) {
            $details = $this->discardBundleText($run, $details);
            return $this->update($run, ['stage'=>3,'state'=>'running','reason'=>null], $details);
        }
        try {
            $draft = $this->validateReviewedEmail($run, $finding, withLintContext: $mode !== 'off');
        } catch (\DomainException) {
            return $this->update($run, ['state'=>'blocked','reason'=>'stale'], $details);
        }
        $objection = self::reopenRejectedObjection($this->db, $run, $details, self::gmailContentHash($draft), $details['reviewHash']);
        if ($objection === 'rejected_content') {
            return $this->update($run, ['state'=>'blocked','reason'=>'rejected_content'], $details);
        }
        if ($this->lintDraft($details, $mode, $draft, $details['reviewHash'])) return $this->holdForLint($run, $details);
        $fixOpen = $objection === 'external_fix_open';
        $approval = $details['gmailApproved'] ?? null;
        $approvedAccount = self::gmailApprovalAccount($approval);
        // The account is configured outside the database. Legacy approvals without an account cannot establish that it stayed the same.
        if ($approval !== null && ($approvedAccount === null || $approvedAccount !== $this->gmailBatchAccount())) {
            return $this->holdForGmailAccountChange($run, $details, self::gmailContentHash($draft));
        }
        if (is_array($approval) && !self::gmailApprovalMatches($approval, $run['id'],
            strtolower(rtrim($finding->getDomain()->getHostname(), '.')), $details['reviewHash'], $draft)) {
            return $this->update($run, ['state'=>'blocked','reason'=>'stale']);
        }
        $mx = $this->checkRecipientMx($draft['recipient']);
        if ($mx['code'] !== null) return $this->holdForRecipientMx($run, $finding, $details, $mx);
        $details['recipientMx'] = $mx;
        if (!isset($details['replaceRequest'])) {
            // Never a second first contact: a report already sent to this mailbox, recipient domain or website domain blocks the draft.
            $contacted = MailboxAlreadyContacted::conflict($this->db, $draft['recipient'], $finding->getDomain()->getHostname());
            if ($contacted !== null) {
                $details['alreadyContacted'] = $contacted + ['at'=>time()];
                $this->guard->release($run['id'], 'operator_contacted');
                return $this->update($run, ['state'=>'blocked','reason'=>MailboxAlreadyContacted::REASON], $details);
            }
            // One open draft per mailbox: a second case to the same agency or platform inbox waits for bundling or replacement.
            $own = [$run['finding_id'], ...array_map('strval', array_keys($details['members'] ?? [])),
                ...array_map('strval', array_keys($details['supersededDrafts'] ?? []))];
            $open = MailboxOpenDrafts::conflict($this->db, $draft['recipient'], $own);
            if ($open !== null) {
                $details['mailboxOpenDraft'] = $open + ['at'=>time()];
                return $this->update($run, ['state'=>'waiting','reason'=>MailboxOpenDrafts::REASON], $details);
            }
            unset($details['mailboxOpenDraft']);
        }
        $batch = $details['gmail'] === 'batch';
        if ($batch && (empty($details['gmailApproved'])
            || isset($this->contacts->state($finding)['selected']['provenance']['foreign_source_confirmation']))
            && !$this->foreignMailboxBacked($finding, $draft, $run)) {
            // A mailbox on another domain goes to a person first unless security.txt, the site's own imprint or
            // a provider/parent statement on its pages makes it the operator's channel.
            $details['deferredFor'] = 'foreign_mailbox';
            return $this->update($run, ['state'=>'waiting','reason'=>'deferred'], $details);
        }
        if (($batch || $fixOpen) && empty($details['gmailApproved'])) {
            return $this->update($run, ['state'=>'waiting','reason'=>$fixOpen ? 'external_fix_open' : 'gmail_ready'], $details);
        }
        $gmail = ($this->gmail)()->state($finding, !empty($details['pilotSql']) ? $run['id'] : null,
            isset($details['platform']) ? $draft : null);
        if (!$gmail['configured']) return $this->update($run, ['state'=>'blocked','reason'=>'gmail_connection'], $details);
        if (!$gmail['canCreate']) return $this->update($run, ['state'=>'blocked','reason'=>'duplicate'], $details);
        $this->guard->renewDue(self::GMAIL_DISPATCH_WINDOW);
        unset($draft['lintContext']);
        $details['gmailDispatch'] = time();
        if (is_array($approval)) $draft['stageGmailApproval'] = $approval;
        return $this->update($run, [], $details) + ['finding'=>$finding,'gmail'=>$draft + [
            'attemptId'=>self::gmailAttemptId($run), 'expectedAccount'=>$approvedAccount ?? $gmail['account'],
            'reviewed'=>true, 'stageReviewHash'=>$details['reviewHash'],
        ]];
    }

    private function holdForGmailAccountChange(array $run, array $details, string $contentHash): array
    {
        unset($details['gmailApproved'], $details['gmailDispatch']);
        $reason = self::reopenRejectedObjection($this->db, $run, $details, $contentHash) ?? 'gmail_ready';
        $state = $reason === 'rejected_content' ? 'blocked' : 'waiting';
        return $this->update($run, ['state'=>$state,'reason'=>$reason], $details,
            audit: ['operation'=>'gmail_account_changed']) + ['reason'=>'gmail_account_changed'];
    }

    private function reconcileReplacement(string $host, array $run, bool $confirmed): array
    {
        $gmail = ($this->gmail)();
        $prepare = function (array $candidate) use ($gmail): array {
            if (isset($candidate['details']['replaceRequest'])) throw new \DomainException('replacement_in_flight');
            if (isset($candidate['details']['deleteRequest'])) throw new \DomainException('replacement_pending');
            $attempt = $this->replacementAttempt($candidate, $gmail) ?? throw new \DomainException('draft_not_verified');
            if ($this->grouping->sent($candidate, $this->operatorEditBundleCases($candidate['id']))
                || $this->guard->needsContactOverride($candidate)) throw new \DomainException('draft_sent');
            $finding = $this->findings->find($candidate['finding_id']) ?? throw new \DomainException('case_missing');
            $draft = $this->reviewedEmail($candidate, $finding);
            $intent = ['reviewHash'=>$candidate['details']['reviewHash'], 'contentSha256'=>$gmail->replacementContentHash($draft)];
            if (($candidate['details']['replaceCompleted'] ?? null) !== $intent && self::externalReviewApproval($candidate['details']) === null) {
                throw new \DomainException('audit_required');
            }
            return [$attempt, $finding, $draft];
        };
        $revision = self::revision($run);
        [$attempt, $finding, $draft] = SqliteConnection::readTransactional($this->db,
            fn (): array => $prepare($this->gmailApprovalRun($host, $run['id'], $revision)));
        if (!$confirmed) return ['status'=>'preview', 'attempt_state'=>$attempt['state'], 'stage_state'=>$run['state']];
        $prepared = $gmail->prepareReplacement($finding, $attempt, $draft,
            !empty($run['details']['pilotSql']) ? $run['id'] : null, checkMx: false);
        try {
            $verified = $gmail->readReplacement($attempt, $prepared);
            if ($verified['unchanged'] ?? false) {
                SqliteConnection::readTransactional($this->db, function () use ($prepare, $host, $run, $revision, $attempt): void {
                    if ($prepare($this->gmailApprovalRun($host, $run['id'], $revision))[0] !== $attempt) {
                        throw new \DomainException('gmail_attempt_changed');
                    }
                });
                return ['status'=>'unchanged', 'attempt_state'=>$attempt['state'], 'stage_state'=>$run['state']];
            }
            $this->finishReplacement($run['finding_id'], $revision, $gmail, $attempt, $prepared, $verified,
                function (array $current) use ($prepare, $gmail, $attempt, $verified): void {
                    [$currentAttempt, , $currentDraft] = $prepare($current);
                    if ($currentAttempt !== $attempt || $gmail->replacementContentHash($currentDraft) !== $verified['changes']['content_sha256']) {
                        throw new \DomainException('run_changed');
                    }
                });
        } catch (\DomainException $error) {
            if ($error->getMessage() !== 'gmail_changed_by_user') throw $error;
            $this->write(function () use ($prepare, $host, $run, $revision, $attempt): void {
                $current = $this->gmailApprovalRun($host, $run['id'], $revision);
                if ($prepare($current)[0] !== $attempt) throw new \DomainException('gmail_attempt_changed');
                $details = $current['details'];
                $this->update($current, ['reason'=>'gmail_changed_by_user'], $details,
                    audit: ['operation'=>'gmail_reconcile_replacement']);
            });
            return ['status'=>'gmail_changed_by_user', 'attempt_state'=>$attempt['state'], 'stage_state'=>$run['state']];
        }
        return ['status'=>'verified', 'attempt_state'=>'verified', 'stage_state'=>'done'];
    }

    public function reconcileGmailDeletion(string $host, string $runId, bool $confirmed, ?string $confirmDeleted = null): array
    {
        $gmail = ($this->gmail)();
        $read = function (?string $revision = null) use ($host, $runId, $gmail): array {
            if (!$this->available()) throw new \DomainException('unavailable');
            $source = $this->runById($runId) ?? throw new \DomainException('run_changed');
            $currentHost = $this->db->fetchOne("SELECT lower(rtrim(d.hostname,'.')) FROM finding f
                JOIN domain d ON d.id=f.domain_id WHERE f.id=?", [$source['finding_id']]);
            if ($currentHost !== $host) throw new \DomainException('run_changed');
            $run = $this->deletionRun($source['finding_id'], $revision, $runId);
            if (isset($run['details']['replaceRequest']) || isset($run['details']['replaceCompleted'])) {
                throw new \DomainException('replacement_pending');
            }
            $archivedMember = isset($run['details']['deletedDraft']) && in_array($run['reason'], ['merged_into','duplicate_finding'], true);
            if (!$archivedMember && !isset($run['details']['supersededDraft']) && (isset($run['details']['reportedClosure'])
                || $this->guard->contactedCases(self::contactBundleCases($run), strictTracking: true))) {
                throw new \DomainException('draft_sent');
            }
            $attempt = $this->deletionAttempt($run, $gmail, recovering: true);
            return [$run, $attempt, $attempt === null ? $this->deletedDraftBeforeFreshAttempt($run) : null];
        };
        [$run, $attempt, $deletedDraftId] = SqliteConnection::readTransactional($this->db, fn (): array => $read());
        $output = ['stage_state'=>$run['state'], 'stage_reason'=>$run['reason'], 'attempt_state'=>$attempt['state'] ?? null];
        if ($attempt === null) {
            if ($deletedDraftId !== null) {
                if ($confirmDeleted !== null && $confirmDeleted !== $deletedDraftId) {
                    return ['status'=>'gmail_attempt_changed'] + $output;
                }
                return ['status'=>'unchanged', 'message'=>'Deletion already recorded. The run has a fresh Gmail attempt for the normal workflow.'] + $output;
            }
            return ['status'=>isset($run['details']['deletedDraft']) && self::deletionAttemptId($run, true) === null
                ? 'unchanged' : 'gmail_attempt_missing'] + $output;
        }

        $output['attempt_id'] = $attempt['attempt_id'];
        if ($confirmDeleted !== null && $confirmDeleted !== $attempt['draft_id']) {
            return ['status'=>'gmail_attempt_changed'] + $output;
        }
        try {
            $ledger = $gmail->deletionStatus($attempt);
        } catch (\DomainException $error) {
            return ['status'=>$error->getMessage()] + $output;
        }
        $output['ledger_state'] = $ledger['state'];
        $to = $run['details']['deleteRequest']['to'] ?? 'review_decision';
        if (!in_array($to, ['contact_decision','review_decision'], true)) throw new \DomainException('target_invalid');
        $restore = $ledger['state'] === 'verified' && $run['stage'] === 5 && $run['state'] === 'waiting'
            && $run['reason'] === 'draft_removed' && $attempt['state'] !== 'deleted_internal'
            && !isset($run['details']['deleteRequest']);
        $pending = $ledger['state'] === 'delete_readback_pending';
        if ($confirmDeleted !== null && !$pending && $ledger['state'] !== 'deleted_internal') {
            return ['status'=>'delete_tracking_unresolved'] + $output;
        }
        if (!$restore && !$pending && $ledger['state'] !== 'deleted_internal') {
            $status = match (true) {
                isset($run['details']['deleteRequest']) => 'delete_pending',
                $attempt['state'] === 'deleted_internal' => 'gmail_attempt_conflict',
                default => 'unchanged',
            };
            return ['status'=>$status] + $output;
        }
        if ($confirmed && ($restore || $pending)) {
            try {
                $ledger = $gmail->deletionStatus($attempt, verifyDraft: true, confirmDeleted: $confirmDeleted);
            } catch (\DomainException $error) {
                return ['status'=>$error->getMessage()] + $output;
            }
            if ($pending && $ledger['state'] !== 'deleted_internal') return ['status'=>'delete_pending'] + $output;
            $restore = $ledger['state'] === 'verified';
            $output['ledger_state'] = $ledger['state'];
        }
        $output['action'] = $restore ? 'restore_verified_draft' : 'complete_internal_deletion';
        $output['target'] = $restore ? 'gmail_draft' : $to;
        if (!$confirmed) return ['status'=>'preview'] + $output;

        return $this->write(function () use ($read, $run, $attempt, $gmail, $ledger, $to, $restore, $output): array {
            [$current, $currentAttempt] = $read(self::revision($run));
            if ($currentAttempt !== $attempt) throw new \DomainException('gmail_attempt_changed');
            if ($restore) {
                if (in_array($attempt['tracking_status'], ['deleting','deleted_internal','replacing'], true)) {
                    throw new \DomainException('gmail_tracking_conflict');
                }
                $gmail->bindRestoredDraft($attempt);
                $details = $current['details'];
                $details['gmailReceipt'] = self::replacementBinding($attempt);
                $details['gmailDispatch'] ??= strtotime($attempt['created_at']);
                $details['draftCheckAt'] = time() + self::DRAFT_CHECK_INTERVAL;
                $this->guard->release($current['id'], 'draft_verified');
                $this->update($current, ['state'=>'done','reason'=>null], $details,
                    audit: ['operation'=>'gmail_reconcile_deletion']);
                return ['status'=>'verified', 'stage_state'=>'done', 'stage_reason'=>null, 'attempt_state'=>'verified'] + $output;
            }
            $this->completeGmailDeletion($current, $attempt, $ledger['receipt'], $to, $gmail,
                audit: ['operation'=>'gmail_reconcile_deletion']);
            $after = $this->runById($current['id']);
            return ['status'=>'deleted_internal', 'stage_state'=>$after['state'], 'stage_reason'=>$after['reason'],
                'attempt_state'=>'deleted_internal'] + $output;
        });
    }

    public function reconcileMissingGmailDraft(string $host, string $runId, string $draftId, bool $confirmed, string $operator): array
    {
        if ($confirmed && $this->db->isTransactionActive()) throw new \DomainException('reconcile_unavailable');
        $gmail = ($this->gmail)();
        $read = function (?string $revision = null) use ($host, $runId, $draftId, $gmail): array {
            if (!$this->available()) throw new \DomainException('unavailable');
            $run = $this->gmailApprovalRun($host, $runId, $revision);
            $details = $run['details'];
            if ($this->grouping->sent($run, self::contactBundleCases($run)) || isset($details['reportedClosure'])) {
                throw new \DomainException('draft_sent');
            }
            if (isset($details['replaceRequest']) || isset($details['replaceCompleted']) || isset($details['deleteRequest'])) {
                throw new \DomainException('gmail_mutation_pending');
            }
            // A lost bridge acknowledgement can be retried against the same committed app binding.
            $audit = end($run['history']);
            if ($run['reason'] === 'gmail_ready' && ($audit['operation'] ?? null) === 'gmail_reconcile_missing'
                && ($audit['binding']['draftId'] ?? null) === $draftId) {
                $attempt = $gmail->deletionRecoverySource($run['finding_id'], $audit['binding']['attemptId'], allowMissing: true);
                if (($attempt['state'] ?? null) === 'missing_external' && (bool)$attempt['safe_to_retry']
                    && self::replacementBinding($attempt) === $audit['binding']) {
                    return [$run, $attempt, true];
                }
                throw new \DomainException('gmail_attempt_changed');
            }
            $filed = $run['stage'] === 5 && ($run['state'] === 'done'
                || in_array($run['reason'], ['draft_removed', 'gmail_unverified', self::AUTO_MUTATIONS_DISABLED], true));
            $replacement = $run['stage'] === 4 && $run['state'] === 'waiting' && self::replacementReady($run) && self::replacing($run);
            if ((!$filed && !$replacement) || isset($details['supersededDraft']) || !is_string($details['reviewHash'] ?? null)) {
                throw new \DomainException('gmail_not_ready');
            }
            $attempt = $this->deletionAttempt($run, $gmail, recovering: true);
            if ($attempt === null || $attempt['draft_id'] !== $draftId || (bool)$attempt['safe_to_retry']
                || !in_array($attempt['state'], ['verified', 'verification_failed'], true)) {
                throw new \DomainException('gmail_attempt_missing');
            }
            $tracking = [null, 'draft', 'replaced_internal', 'deleted', 'missing', 'unresolved'];
            if ($replacement) $tracking[] = 'replacing';
            if (!in_array($attempt['tracking_status'], $tracking, true)) {
                throw new \DomainException('gmail_tracking_conflict');
            }
            return [$run, $attempt, false];
        };

        [$run, $attempt] = SqliteConnection::readTransactional($this->db, fn (): array => $read());
        $result = ['action'=>'record_external_removal', 'target'=>'gmail_ready', 'attempt_id'=>$attempt['attempt_id'],
            'draft_id'=>$draftId, 'stage_state'=>$run['state'], 'stage_reason'=>$run['reason'], 'attempt_state'=>$attempt['state']];
        $apply = function (array $evidence) use ($read, $run, $attempt, $gmail, $operator): void {
            [$current, $currentAttempt, $alreadyApplied] = $read(self::revision($run));
            if ($currentAttempt !== $attempt) throw new \DomainException('gmail_attempt_changed');
            if ($alreadyApplied) return;
            $details = $current['details'];
            $audit = ['operation'=>'gmail_reconcile_missing', 'operator'=>$operator, 'readback'=>$evidence,
                'binding'=>self::replacementBinding($attempt), 'gmailDispatch'=>$details['gmailDispatch'] ?? null,
                'gmailApproved'=>$details['gmailApproved'] ?? null];
            if (isset($details['replaceOf'])) $details['replaceHistory'][] = $details['replaceOf'];
            $details['gmailAttemptId'] = Uuid::v7()->toRfc4122();
            unset($details['gmailDispatch'], $details['gmailReceipt'], $details['replaceOf'], $details['draftCheckAt'],
                $details['gmailApproved'], $details['gmailTextEdit'], $details['deletePaused'], $details['deleteIssue']);
            $gmail->bindMissingDraft($attempt, $evidence['checked_at']);
            $this->update($current, ['stage'=>5, 'target'=>5, 'state'=>'waiting', 'reason'=>'gmail_ready'], $details, audit: $audit);
        };
        // The bridge releases its binding only after the app has checked sent receipts and committed.
        $evidence = $gmail->reconcileMissingDraft($attempt, $operator,
            $confirmed ? fn (array $evidence) => $this->write(fn () => $apply($evidence)) : null);
        if (!$confirmed) return ['status'=>'preview', 'readback'=>$evidence] + $result;
        return ['status'=>'missing_external', 'attempt_state'=>'missing_external', 'stage_state'=>'waiting',
            'stage_reason'=>'gmail_ready', 'readback'=>$evidence] + $result;
    }

    private function deletedDraftBeforeFreshAttempt(array $run): ?string
    {
        $details = $run['details'];
        $next = $details['gmailAttemptId'] ?? null;
        if (!is_string($next) || !Uuid::isValid($next) || self::deletionAttemptId($run, true) !== null
            || isset($details['gmailDispatch']) || isset($details['replaceOf']) || isset($details['reportedClosure'])
            || $run['state'] === 'blocked' || !GmailDraftTracking::receiptsAvailable($this->db)) {
            return null;
        }
        if (GmailDraftTracking::available($this->db) && $this->db->fetchOne("SELECT 1 FROM gmail_draft_follow_up
            WHERE finding_id=? AND status IN ('missing','unresolved','replacing','deleting') LIMIT 1", [$run['finding_id']])) {
            return null;
        }
        $old = $details['deletedDraft'] ?? null;
        $binding = $old === null ? '' : ' AND old.attempt_id=? AND old.draft_id=? AND old.message_id=?';
        $draftId = $this->db->fetchOne("SELECT old.draft_id FROM gmail_draft_attempt old
            WHERE old.finding_id=? AND old.state='deleted_internal' AND old.safe_to_retry=1 AND old.draft_id<>''
                AND NOT EXISTS (SELECT 1 FROM gmail_draft_attempt a WHERE a.attempt_id=?
                    OR (a.finding_id=old.finding_id AND a.account=old.account AND a.safe_to_retry=0))".$binding.'
            ORDER BY old.updated_at DESC, old.rowid DESC LIMIT 1', $old === null ? [$run['finding_id'], $next]
            : [$run['finding_id'], $next, $old['attemptId'] ?? null, $old['draftId'] ?? null, $old['messageId'] ?? null]);
        return is_string($draftId) ? $draftId : null;
    }

    public function reconcileGmailDraft(string $host, string $runId, bool $confirmed): array
    {
        $readAttempt = fn (array $run): array|false => $this->db->fetchAssociative(
            "SELECT state, receipt_revision, draft_id FROM gmail_draft_attempt
            WHERE attempt_id=? AND finding_id=? AND draft_id<>''", [self::gmailAttemptId($run), $run['finding_id']],
        );
        [$run, $attempt] = SqliteConnection::readTransactional($this->db, function () use ($host, $runId, $readAttempt): array {
            if (!$this->available()) throw new \DomainException('unavailable');
            $run = $this->gmailApprovalRun($host, $runId);
            if (isset($run['details']['replaceRequest'])) throw new \DomainException('replacement_in_flight');
            if ($run['stage'] !== 5 || $run['state'] !== 'blocked' || $run['reason'] !== 'gmail_unverified') return [$run, null];
            return [$run, GmailDraftTracking::receiptsAvailable($this->db) ? $readAttempt($run) : false];
        });
        if ($run['stage'] === 4 && $run['state'] === 'waiting' && self::replacementReady($run) && self::replacing($run)) {
            return $this->reconcileReplacement($host, $run, $confirmed);
        }
        if ($run['stage'] === 5 && $run['state'] === 'done' && $run['reason'] === null
            && in_array(end($run['history'])['operation'] ?? null, ['gmail_replace', 'gmail_reconcile_replacement'], true)
            && $this->filedReplacementSource($run) !== null) {
            return ['status'=>'verified', 'attempt_state'=>'verified', 'stage_state'=>'done'];
        }
        $outcome = ['attempt_state'=>$attempt['state'] ?? null, 'stage_state'=>$run['state']];
        if ($attempt === null) return ['status'=>'gmail_not_ready'] + $outcome;
        if ($attempt === false) return ['status'=>'gmail_attempt_missing'] + $outcome;
        if (!$confirmed) return ['status'=>'preview'] + $outcome;

        $finding = $this->findings->find($run['finding_id']) ?? throw new \DomainException('case_missing');
        try {
            $accept = ($this->gmail)()->prepareReconcile($finding, self::gmailAttemptId($run), requireReadback: true);
        } catch (EmailPreparationException $error) {
            return ['status'=>$error->errorCode] + $outcome;
        }

        return $this->write(function () use ($host, $runId, $run, $attempt, $readAttempt, $accept): array {
            $current = $this->gmailApprovalRun($host, $runId, self::revision($run));
            if ($readAttempt($current) !== $attempt) throw new \DomainException('gmail_attempt_changed');
            $receipt = $accept();
            $stageState = $current['state'];
            $status = match ($receipt['code']) {
                'draft_removed', 'draft_sent', 'gmail_changed_by_user', 'gmail_invalid_receipt', 'gmail_readback_unavailable',
                'verification_failed', 'uncertain', 'gmail_uncertain', 'not_found', 'case_locked', 'busy', 'unavailable',
                'storage_failed', 'authentication_failed', 'account_mismatch', 'gmail_auth_failed', 'gmail_permission_denied',
                'delete_readback_pending', 'replacement_pending', 'gmail_text_edit_replay', 'draft_missing',
                'replacement_read_unavailable', GmailRateLimited::CODE => $receipt['code'],
                default => 'gmail_unverified',
            };
            if ($receipt['state'] === 'verified' && $receipt['code'] === null) {
                $this->checkReconciledDraftTracking($receipt);
                $this->guard->release($current['id'], 'draft_verified');
                $stageState = $this->complete($current, $current['details'] + ['draftCheckAt'=>time()+self::DRAFT_CHECK_INTERVAL])['state'];
                $status = 'verified';
            }
            return ['status'=>$status, 'attempt_state'=>$receipt['state'], 'stage_state'=>$stageState];
        });
    }

    private function checkReconciledDraftTracking(array $receipt, bool $replacing = false): void
    {
        // Tracking and sync can record later evidence without changing the attempt revision.
        if (GmailDraftTracking::available($this->db) && $this->db->fetchOne(
            "SELECT 1 FROM gmail_draft_follow_up WHERE attempt_id=? AND
                (status NOT IN ('draft','replaced_internal',?) OR sent_at IS NOT NULL OR sent_message_id IS NOT NULL)",
            [$receipt['attemptId'], $replacing ? 'replacing' : 'draft'],
        )) throw new \DomainException('gmail_tracking_conflict');
        if (GmailReceiptSync::available($this->db) && $this->db->fetchOne(
            "SELECT 1 FROM gmail_sync_receipt WHERE account=? AND (draft_id=? OR message_id=?)
                AND (status IN ('sent','deleted') OR sent_at IS NOT NULL)",
            [$receipt['account'], $receipt['draftId'], $receipt['messageId']],
        )) throw new \DomainException('gmail_tracking_conflict');
    }

    private function finishGmail(array $run, string $state, bool $safe): array
    {
        if ($run['state'] !== 'running') return ['job'=>$run['id'],'state'=>$run['state']];
        if (in_array($state, ['platform_mixed_group','platform_suspected','platform_contact_changed'], true)) {
            unset($run['details']['gmailDispatch']);
            return $this->holdForPlatform($run, $state);
        }
        if ($state === 'operator_contacted') {
            $details = $run['details'];
            unset($details['gmailDispatch']);
            $this->guard->release($run['id'], 'operator_contacted');
            return $this->update($run, ['state'=>'blocked','reason'=>'operator_contacted'], $details);
        }
        if ($state === 'verified') {
            $this->guard->release($run['id'], 'draft_verified');
            return $this->complete($run, $run['details'] + ['draftCheckAt'=>time()+self::DRAFT_CHECK_INTERVAL]);
        }
        // Even a known rejected receipt is retained. Only explicit reconciliation
        // can decide whether another draft attempt is appropriate.
        return $this->update($run, ['state'=>'blocked','reason'=>$safe ? 'gmail_rejected' : 'gmail_unverified']);
    }

    private function checkDraft(): ?array
    {
        $candidate = $this->db->fetchAssociative("SELECT * FROM disclosure_stage_run WHERE stage=5 AND state='done'
            AND json_type(details,'$.deleteRequest') IS NULL
            AND json_extract(details,'$.draftCheckAt')<=CAST(? AS INTEGER) ORDER BY json_extract(details,'$.draftCheckAt') LIMIT 1", [time()]);
        if (!$candidate) return null;

        $run = $this->write(function () use ($candidate): ?array {
            $row = $this->db->fetchAssociative('SELECT * FROM disclosure_stage_run WHERE id=?', [$candidate['id']]);
            if ($row !== $candidate) return null;
            $run = self::decode($row);
            $this->guard->renewDue(self::GMAIL_DISPATCH_WINDOW);
            $details = $run['details'];
            $details['draftCheckAt'] = time()+self::DRAFT_CHECK_INTERVAL;
            $this->update($run, [], $details);
            return $run;
        });
        if (!$run) return null;
        $finding = $this->findings->find($run['finding_id']);
        if (!$finding instanceof Finding) return null;
        try {
            $receipt = ($this->gmail)()->reconcile($finding, self::gmailAttemptId($run));
        } catch (EmailPreparationException) {
            return null;
        }
        if (!in_array($receipt['code'], ['draft_removed','draft_sent'], true)) return null;
        return $this->write(function () use ($finding, $run, $receipt): ?array {
            $current = $this->current($finding->getId());
            if (!$current || $current['id'] !== $run['id'] || $current['state'] !== 'done'
                || isset($current['details']['deleteRequest']) || isset($current['details']['reportedClosure'])
                || self::gmailAttemptId($current) !== self::gmailAttemptId($run)
                || ($current['details']['replaceOf'] ?? null) !== ($run['details']['replaceOf'] ?? null)) return null;
            if ($receipt['code'] === 'draft_removed' && (!GmailDraftTracking::available($this->db)
                || $this->db->fetchOne('SELECT status FROM gmail_draft_follow_up WHERE attempt_id=?', [self::gmailAttemptId($run)]) !== 'deleted')) return null;
            $details = $current['details'];
            unset($details['draftCheckAt']);
            return $this->update($current, ['state'=>'waiting','reason'=>$receipt['code']], $details);
        });
    }

    /** A tracking read can recover a legacy run paused on draft absence. */
    public static function restoreFoundDraft(Connection $db, string $attempt, int $now): void
    {
        if (!$db->fetchOne("SELECT 1 FROM sqlite_master WHERE name='disclosure_stage_run'")) return;
        $db->executeStatement("UPDATE disclosure_stage_run SET state='done',reason=NULL,updated_at=?,
            details=json_set(details,'$.draftCheckAt',CAST(? AS INTEGER)),
            history=json_insert(history,'$[#]',json_object('stage',stage,'target',target,'state','done','reason',NULL,'at',CAST(? AS INTEGER)))
            WHERE COALESCE(json_extract(details,'$.gmailAttemptId'),id)=?
                AND stage=5 AND state='waiting' AND reason='draft_removed' AND json_type(details,'$.gmailDispatch')='integer'",
            [$now, $now + self::DRAFT_CHECK_INTERVAL, $now, $attempt]);
    }

    public function feedback(string $id, string $reason): array
    {
        if (!in_array($reason, self::DRAFT_FEEDBACK, true)) throw new \DomainException('target_invalid');
        $writerPages = [];
        if ($reason === 'writing') {
            $run = $this->current($id);
            if (($run['reason'] ?? null) === 'draft_removed' && ($finding = $this->findings->find($run['finding_id'])) instanceof Finding) {
                $writerPages = $this->rounds->prepareWriterPages($finding, $run['details']['style'] ?? null);
            }
        }
        return $this->write(function () use ($id, $reason, $writerPages): array {
            $run = $this->current($id) ?? throw new \DomainException('case_missing');
            if (GmailDraftTracking::unsettled($this->db, $id)) throw new \DomainException('gmail_not_ready');
            if ($run['reason'] === 'draft_feedback_recorded' && $run['details']['feedback']['reason'] === $reason) return $run;
            if (!in_array($run['reason'], ['draft_removed','draft_sent'], true)) throw new \DomainException('gmail_not_ready');
            $details = $run['details'];
            $details['feedback'] = ['reason'=>$reason,'draftState'=>$run['reason'],'style'=>$details['style'] ?? null,'at'=>time()];
            $finding = $this->findings->find($run['finding_id']);
            if ($reason === 'writing' && $run['reason'] === 'draft_removed'
                && ($route = $this->route($details['writerTask'] ?? 'writer', !empty($details['pilotSql'])))) {
                try {
                    $details['feedback']['revisionJob'] = $this->rounds->reviseAfterDraftFeedback($finding, $details['round'], $details['writer'],
                        $route['id'], $route['catalog'], $details['style'], $writerPages);
                } catch (\DomainException|UnpreparedStageArtifact) {
                    // Keep the feedback and reminder when the original draft cannot be revised.
                }
            }
            $this->update($run, ['state'=>'done','reason'=>'draft_feedback_recorded'], $details);
            if ($reason !== 'other' && $this->disclosure && DisclosureRecordService::available($this->db)) {
                $record = $this->disclosure->state($finding);
                if ($record['reminder'] === null || $record['reminder']['completed_at'] !== null) {
                    $i18n = new UiTranslator($details['language']);
                    $this->disclosure->reminder($finding, [
                        'revision'=>$record['revision'],'action'=>'save','due_on'=>DisclosureRecordService::today()->format('Y-m-d'),
                        'next_step'=>$i18n->trans($reason === 'writing' ? 'stages.follow_up_writing' : 'stages.follow_up_retest'),
                    ]);
                }
            }
            return $this->current($id);
        });
    }

    public function validateWriterRouteOverride(string $profile, ?string $runId = null): void
    {
        $details = $runId === null ? [] : $this->runById($runId)['details'] ?? [];
        if ($this->route($details['writerTask'] ?? 'writer', !empty($details['pilotSql']), $profile, selecting: true) === null) {
            throw new \DomainException('writer_route_override_profile');
        }
    }

    private function writerRoute(array $details): ?array
    {
        $override = $details['writerRouteOverride'] ?? null;
        $profile = ($override['round'] ?? null) === ($details['round'] ?? null) ? ($override['profile'] ?? null) : null;
        return $this->route($details['writerTask'] ?? 'writer', !empty($details['pilotSql']), $profile);
    }

    private function route(string $task, bool $pilotSql = false, ?string $profileId = null, bool $selecting = false): ?array
    {
        $config = $this->routes->configuration();
        $role = $task === 'writer_sql' ? 'writer' : $task;
        $id = $profileId ?? (string)$this->db->fetchOne('SELECT value FROM setting WHERE id=?', [ModelRouteOverview::TASK_SETTINGS[$task]]);
        // The assigned CLI default serves stages with no configured HTTP route.
        if ($this->catalog !== null && !$selecting && !$pilotSql && $id === '' && ($manual = $config['manualDefaults'][$role] ?? '') !== ''
            && isset($config['manual'][$role][$manual])
            && $this->db->fetchOne("SELECT 1 FROM sqlite_master WHERE type='table' AND name='mcp_job_lease'")) {
            $registry = $this->catalog->withCli($config['registry']);
            if (($profile = $registry['profiles'][$manual] ?? null) && $profile['connection']['protocol'] === 'cli') {
                return ['id'=>$manual,'model'=>$profile['model'],'catalog'=>hash('sha256', ReportRoundCatalog::json($registry))];
            }
        }
        $profile = $config['registry']['profiles'][$id] ?? null;
        if (!$profile || !in_array($role, $profile['roles'], true)
            || !in_array($config['profiles'][$id]['availability'], ['ready','provider_budget'], true)) return null;
        if ($selecting && !ModelRouteOverview::canSelectDefault($config['profiles'][$id], $task)) return null;
        if ($pilotSql && [$config['profiles'][$id]['provider'], $profile['model']] !== ModelRouteOverview::PILOT_MODELS['writer_sql']) return null;
        return ['id'=>$id,'model'=>$profile['model'],'catalog'=>hash('sha256', ReportRoundCatalog::json($config['registry']))];
    }

    private function complete(array $run, array $details): array
    {
        if ($run['stage'] === 4) unset($details['writerRouteOverride']);
        if ($run['stage'] === 4 && isset($details['manualBundle']) && self::externalReviewApproval($details) === null) {
            return $this->update($run, ['state'=>'waiting','reason'=>'review_decision'], $details);
        }
        if ($run['stage'] === 4 && self::replacing($run)) {
            $reason = match (true) {
                $details['output'] !== 'email' => 'form_only',
                self::activeExternalFix($details) !== null => 'review_decision',
                default => 'replace_ready',
            };
            return $this->update($run, ['state'=>'waiting','reason'=>$reason], $details);
        }
        if ($run['stage'] === $run['target'] && $run['stage'] < 3) {
            $this->guard->release($run['id'], 'target_reached');
        }
        return $this->update($run, ['state'=>'done','reason'=>null], $details,
            $run['stage'] < $run['target'] ? $run['stage'] + 1 : null);
    }

    private function update(array $run, array $changes, ?array $details = null, ?int $next = null, array $audit = []): array
    {
        $previous = $run['details'];
        $details ??= $previous;
        $decision = $previous['reviewDecision'] ?? [];
        if ($decision !== ($details['reviewDecision'] ?? []) && ($decision['verdict'] ?? null) === 'fix'
            && isset($decision['contentSha256'])) {
            // Some legacy rows only kept the rejection in the last decision.
            $rejection = array_intersect_key($decision, ['source'=>true, 'verdict'=>true, 'auditVersion'=>true, 'contentSha256'=>true, 'writer'=>true, 'at'=>true]);
            if (!in_array($rejection, array_column($run['history'], 'reviewDecision'), true)) {
                $run['history'][] = array_intersect_key($run, ['stage'=>true, 'target'=>true, 'state'=>true, 'reason'=>true])
                    + ['at'=>$decision['at'] ?? time(), 'reviewDecision'=>$rejection];
            }
        }
        foreach (['round', 'writer', 'contactRevision'] as $binding) {
            if (($details[$binding] ?? null) !== ($previous[$binding] ?? null)) {
                // Any new binding needs its own audit, including writers scheduled by a retry or revision.
                unset($details['gmailApproved']);
                self::reopenRejectedObjection($this->db, $run, $details);
                break;
            }
        }
        $history = $run['history'];
        $version = $changes + $run;
        $previousFields = array_intersect_key($run, ['stage'=>true, 'target'=>true, 'state'=>true, 'reason'=>true]);
        $versionFields = array_replace($previousFields, array_intersect_key($changes, $previousFields));
        if ($audit !== [] || $versionFields !== $previousFields) {
            $history[] = $versionFields + ['at'=>time()] + $audit;
        }
        if ($next !== null) {
            $changes['stage'] = $next;
            $changes['state'] = 'running';
            $history[] = ['stage'=>$next,'state'=>'running','target'=>$version['target'],'reason'=>null,'at'=>time()];
        }
        $this->db->update('disclosure_stage_run', $changes + [
            'details'=>ReportRoundCatalog::json(self::trackTextJobs($details, $previous)),
            'history'=>ReportRoundCatalog::json($history), 'updated_at'=>time(),
        ], ['id'=>$run['id']]);
        return ['job'=>$run['id'],'state'=>$changes['state'] ?? $run['state']];
    }

    /** Keep distinct stage job IDs across retries so provider attempts can be attributed even with a shared budget. */
    private static function trackTextJobs(array $details, array $previous): array
    {
        $writers = $previous['writerJobs'] ?? [];
        $reviews = $previous['reviewJobs'] ?? [];
        $revisions = $previous['revisionJobs'] ?? [];
        foreach ([$previous, $details] as $version) {
            array_push($writers, $version['writer'] ?? null, $version['redraftOf'] ?? null);
            array_push($reviews, $version['review'] ?? null, $version['reviewRetry'] ?? null, $version['secondReview']['job'] ?? null);
            $revisions[] = $version['feedback']['revisionJob'] ?? null;
            foreach ($version['autoRevisions'] ?? [] as $revision) {
                $writers[] = $revision['writer'];
                $reviews[] = $revision['review'];
                $revisions[] = $revision['revision'];
            }
        }
        $details['writerJobs'] = array_values(array_unique(array_filter($writers)));
        $details['reviewJobs'] = array_values(array_unique(array_filter($reviews)));
        $details['revisionJobs'] = array_values(array_unique(array_filter($revisions)));
        $details['reviews'] = count($details['reviewJobs']);
        $details['revisions'] = count($details['revisionJobs']);
        return $details;
    }

    public static function dispatchPaused(Connection $db, string $job, string $kind): bool
    {
        $row = self::stageForJob($db, $job, $kind, includeFollowups: true);
        if (!$row) return false;
        if (in_array($row['state'], ['waiting','blocked'], true)) return true;
        if ($kind === 'hunter' && (new DisclosureBudget($db))->queueBlocked($row['budget'])) return true;
        $members = json_decode($row['members'] ?? '[]', true, flags: JSON_THROW_ON_ERROR);
        $hosts = DisclosureGrouping::caseHosts($db, [$row['finding_id'], ...array_keys($members)]);
        $details = json_decode($row['details'], true, flags: JSON_THROW_ON_ERROR);
        $platform = DisclosureGrouping::boundPlatformStatus($db, $hosts, $details);
        if ($platform['hold'] !== null || $platform['platform'] !== $row['platform']) return true;
        return ($row['snapshot'] !== null && !$db->fetchOne(
            'SELECT 1 FROM finding_report_current p JOIN contact_work_item w ON w.finding_id=p.finding_id
                WHERE p.finding_id=? AND p.is_current=1 AND p.snapshot_sha256=?', [$row['finding_id'], $row['snapshot']],
        )) || ($row['members'] !== null && (bool)$db->fetchOne('SELECT 1 FROM json_each(?) m
            WHERE NOT EXISTS (SELECT 1 FROM contact_work_item w WHERE w.finding_id=m.key) LIMIT 1', [$row['members']]));
    }

    public static function stageForJob(Connection $db, string $job, string $kind, bool $includeFollowups = false): ?array
    {
        if (!$db->fetchOne("SELECT 1 FROM sqlite_master WHERE name='disclosure_stage_run'")) return null;
        $path = match ($kind) {
            'security_txt', 'ai_web', 'hunter' => '$.research.'.$kind,
            'writer', 'review' => '$.'.$kind,
            'contactDispatch', 'cribrumDispatch' => '$.'.$kind.'.id',
            'revision' => $includeFollowups ? '$.writer' : null,
            default => null,
        };
        if ($path === null) return null;
        $secondReview = $includeFollowups && $kind === 'review' ? " OR json_extract(details,'$.secondReview.job')=:job" : '';
        return $db->fetchAssociative("SELECT id,finding_id,stage,target,state,history,details,
                json_extract(details,'$.members') AS members,
                json_extract(details,'$.supersededDrafts') AS superseded_drafts,
                json_extract(details,'$.platform') AS platform,
                json_extract(details,'$.snapshot') AS snapshot, json_extract(details,'$.budgetId') AS budget,
                json_extract(details,'$.web') AS web_budget,
                json_type(details,'$.pilotRetries.research_uncertain') IS NOT NULL AS web_retry,
                json_extract(details,'$.pilotRetries.research_again.webLookup') AS refreshed_web_lookup,
                json_extract(details,'$.pilotRetries.research_again.webCacheThrough') AS web_cache_through,
                json_extract(details,'$.writerTask') AS writer_task,
                CASE WHEN json_extract(details,'$.writerRouteOverride.round')=json_extract(details,'$.round')
                    THEN json_extract(details,'$.writerRouteOverride.profile') END AS writer_route_override,
                json_extract(details,'$.secondReview.job') AS second_review
            FROM disclosure_stage_run WHERE json_extract(details,:path)=:job$secondReview ORDER BY rowid DESC LIMIT 1",
            ['path'=>$path, 'job'=>$job]) ?: null;
    }

    public static function pauseForBudget(Connection $db, array $stage, string $reason): void
    {
        self::pauseDispatch($db, $stage, $reason);
    }

    public static function pauseForSqlReview(Connection $db, array $stage, string $finding): void
    {
        $details = json_decode($stage['details'], true, flags: JSON_THROW_ON_ERROR);
        $details['sqlReviewFinding'] = $finding;
        self::pauseDispatch($db, $stage, self::SQL_SIGNAL_UNREVIEWED, ['details'=>ReportRoundCatalog::json($details)]);
    }

    private static function pauseDispatch(Connection $db, array $stage, string $reason, array $fields = []): void
    {
        $history = json_decode($stage['history'], true, flags: JSON_THROW_ON_ERROR);
        $history[] = ['stage'=>(int)$stage['stage'],'state'=>'blocked','target'=>(int)$stage['target'],'reason'=>$reason,'at'=>time()];
        $db->update('disclosure_stage_run', ['state'=>'blocked','reason'=>$reason,
            'history'=>ReportRoundCatalog::json($history),'updated_at'=>time()] + $fields, ['id'=>$stage['id'],'state'=>'running']);
    }

    private function write(callable $operation): mixed
    {
        return $this->db->transactional(function () use ($operation) {
            $this->db->executeStatement('UPDATE disclosure_stage_run SET stage=stage WHERE 0');
            return $operation();
        });
    }

    public static function decode(array $run): array
    {
        foreach (['stage','target'] as $key) $run[$key] = (int)$run[$key];
        foreach (['details','history'] as $key) $run[$key] = json_decode($run[$key], true, flags: JSON_THROW_ON_ERROR);
        return $run;
    }
}
