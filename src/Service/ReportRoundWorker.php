<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Finding;
use App\Pipeline\Operator\BundleCandidateFinder;
use App\Repository\FindingRepository;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\Uid\Uuid;

final class ReportRoundWorker
{
    /** Attempts a rate-limited subscription job gets; each waits for the provider's Retry-After (a 5-hour window included). */
    public const SUBSCRIPTION_RATE_RETRIES = 12;

    public function __construct(private readonly Connection $db, private readonly ReportRoundService $rounds,
        private readonly ReportRoundCatalog $catalog, private readonly FindingRepository $findings, private readonly ReportRoundAdapter $adapter,
        private readonly ?ReportWritingStyle $writingStyles = null, private readonly ?WorkerFailure $failures = null,
        #[AutowireServiceClosure(CaseEmailQueue::class)] private readonly ?\Closure $emailQueue = null, private readonly ?DisclosureBudget $budgets = null,
        private readonly ?BundleCandidateFinder $bundleCandidates = null,
        private readonly ?ReportRoundJobHandoff $handoff = null) {}

    public const PARALLEL_SETTING = 'ai.parallel.';

    /** Concurrent requests per connection (setting ai.parallel.<connection>, 1–5), else the catalog's live limit. */
    private function connectionParallel(string $connection, int $default): int
    {
        $value = $this->db->fetchOne('SELECT value FROM setting WHERE id=?', [self::PARALLEL_SETTING.$connection]);
        return is_string($value) && ctype_digit($value) ? max(1, min(5, (int) $value)) : $default;
    }

    /** The claim commits before HTTP. Only the holder of this attempt can record its outcome. */
    /** Avoid opening a SQLite write transaction on every idle daemon poll. */
    public function pending(): bool
    {
        if (!$this->rounds->available()) return false;
        $now = time();
        return (bool)$this->db->fetchOne("SELECT EXISTS(SELECT 1 FROM ai_text_job WHERE state='queued' AND after_time<=?
            AND json_extract(config,'$.profile.connection.protocol') IS NOT 'cli')
            OR EXISTS(SELECT 1 FROM ai_text_attempt WHERE state='running' AND expires<=?)", [$now,$now])
            || ($this->handoff?->changedRoutes($now)->valid() ?? false);
    }

    public function once(): ?array
    {
        $claim = $this->claim();
        if (!$claim) return null;
        $reference = WorkerFailure::attemptReference($claim['attempt']);
        try {
            $outcome = $this->adapter->execute($claim['config']['profile'], $claim['kind'], $claim['instruction'], $claim['input'], $reference,
                budgetReserved: $this->budgets !== null, withoutSalutation: !empty($claim['config'][EmailWritingBlocks::RECIPIENT_POLISH]) && !empty($claim['config']['blockValues']));
        } catch (\Throwable $error) {
            $this->failures?->record('Execute report job', $error, $reference);
            $outcome = ['state'=>'unknown', 'invalid_reason'=>'worker_exception'];
        }
        return $this->finish($claim, $outcome);
    }

    public function claim(): ?array
    {
        return $this->rounds->write(function () {
            $now = time();
            $this->db->executeStatement("UPDATE ai_text_job SET state='unknown' WHERE state='running' AND id IN
                (SELECT job_id FROM ai_text_attempt WHERE state='running' AND expires<=?)", [$now]);
            $this->db->executeStatement("UPDATE ai_text_attempt SET state='unknown', finished=?, usage_json=? WHERE state='running' AND expires<=?",
                [$now, ReportRoundCatalog::json(['invalid_reason'=>'lease_expired']), $now]);
            $changedCliJobs = $this->handoff === null ? [] : iterator_to_array($this->handoff->changedRoutes($now), false);
            foreach ($changedCliJobs as $job) {
                $this->block($job, 'config_changed');
                // A requeued job must be claimed again, even if its old assignment was restored.
                $this->db->delete('mcp_job_lease', ['job_id'=>$job]);
            }
            // A failed predecessor blocks only its descendants. Reach a fixed point even if the queue is otherwise idle.
            do {
                $changed = $this->db->executeStatement("UPDATE ai_text_job AS child SET state='dependency_failed' WHERE state='queued' AND EXISTS
                    (SELECT 1 FROM ai_text_job p WHERE p.id IN (child.parent_id,child.review_id) AND p.state NOT IN ('queued','running','done'))");
            } while ($changed > 0);
            $registry = $this->catalog->read();
            if ((int)$this->db->fetchOne("SELECT COUNT(*) FROM ai_text_attempt WHERE state='running'") >= $registry['parallel']) return null;
            $jobs = $this->db->iterateAssociative("SELECT j.*, r.finding_id, r.basis, r.basis_hash, p.result AS draft, f.result AS feedback
                FROM ai_text_job j JOIN ai_text_round r ON r.id=j.round_id
                LEFT JOIN ai_text_job p ON p.id=j.parent_id LEFT JOIN ai_text_job f ON f.id=j.review_id
                WHERE r.state='open' AND j.state='queued' AND j.after_time<=? AND (j.parent_id IS NULL OR p.state='done')
                AND (j.review_id IS NULL OR f.state='done')
                AND json_extract(j.config,'$.profile.connection.protocol') IS NOT 'cli' ORDER BY j.created_at,j.rowid", [$now]);
            foreach ($jobs as $job) {
                if (DisclosureStageQueue::dispatchPaused($this->db, $job['id'], $job['kind'])) continue;
                $basis = json_decode($job['basis'], true, flags: JSON_THROW_ON_ERROR);
                if (in_array($job['kind'], ['writer', 'revision'], true) && OperatorBundleDecision::writerHeld($this->db,
                    [$job['finding_id'], ...array_keys($basis['bundle'] ?? [])], $this->bundleCandidates)) continue;
                $config = json_decode($job['config'], true, flags: JSON_THROW_ON_ERROR);
                if ($config['onChanges'] && (json_decode($job['feedback'], true)['verdict'] ?? '') !== 'changes_requested') {
                    $this->block($job['id'], 'not_requested');
                    continue;
                }
                $profile = $config['profile'];
                $stage = DisclosureStageQueue::stageForJob($this->db, $job['id'], $job['kind'], includeFollowups: true);
                $superseded = json_decode($stage['superseded_drafts'] ?? '{}', true, flags: JSON_THROW_ON_ERROR);
                foreach (array_keys(json_decode($stage['members'] ?? '{}', true, flags: JSON_THROW_ON_ERROR)) as $member) {
                    if (!ContactWorklist::openForFirstContact($this->db, $member, null, $superseded[$member]['attemptId'] ?? null)) continue 2;
                }
                // This route check applies to the primary jobs. Follow-ups keep their selected profiles.
                if ($stage !== null && $job['kind'] !== 'revision' && $job['id'] !== $stage['second_review']) {
                    $task = $job['kind'] === 'review' ? 'reviewer' : ($stage['writer_task'] ?? 'writer');
                    $selected = $job['kind'] === 'writer' ? $stage['writer_route_override'] : null;
                    $selected ??= $this->db->fetchOne('SELECT value FROM setting WHERE id=?', [ModelRouteOverview::TASK_SETTINGS[$task]]);
                    if ($selected !== $profile['id']) {
                        $this->block($job['id'], 'config_changed');
                        continue;
                    }
                }
                $promptVersion = $basis['writerRules'] ?? ReportRoundAdapter::VERSION;
                $active = $this->catalog->queuedProfile($registry, $profile);
                if ($active !== $profile || !$this->adapter->ready($profile) || $config['promptVersion'] !== $promptVersion
                    || isset($config['disclosureDiff'])) {
                    $this->block($job['id'], 'config_changed');
                    continue;
                }
                // A review queued before the output limit changed still needs the full reservation.
                $estimate = ReportRoundCatalog::outputLimit($profile, $job['kind']) === $profile['output']
                    ? (int)$job['estimate'] : ReportRoundCatalog::estimate($profile, $job['kind']);
                $fake = $profile['connection']['protocol'] === 'fake';
                // Each provider connection has its own pool, so a busy or rate-limited provider does not hold up the others.
                $pool = $fake ? $profile['connectionId'] : 'http:'.$profile['connectionId'];
                $limit = $fake ? $profile['connection']['parallel'] : $this->connectionParallel($profile['connectionId'], $registry['liveParallel']);
                $inFlight = $this->db->fetchOne("SELECT COUNT(*) FROM ai_text_attempt WHERE pool=? AND state='running'", [$pool]);
                if ((int)$inFlight >= $limit || $this->db->fetchOne('SELECT 1 FROM ai_text_attempt WHERE pool=? AND retry_after>? LIMIT 1', [$pool, $now])) continue;
                if (!$fake && $profile['connection']['billing'] !== 'subscription') {
                    // Attempts without a frozen tariff still count toward the budget.
                    $spent = DisclosureBudget::textSpent($this->db);
                    if ($spent + $estimate > $registry['budget']) {
                        if ($this->db->fetchOne("SELECT 1 FROM ai_text_attempt WHERE state='running' AND simulated=0 AND reserved>0
                            AND json_extract(tariff, '$.billing') IS NOT 'subscription' LIMIT 1")) continue;
                        $this->block($job['id'], 'budget_blocked');
                        continue;
                    }
                }
                $finding = $this->findings->find($job['finding_id']);
                $stagedWriter = (int)($stage['stage'] ?? 0) === 3;
                $directEmailWriter = $stage === null && isset($basis['emailContact']);
                if ($finding instanceof Finding && $job['kind'] === 'writer' && ($stagedWriter || $directEmailWriter)) {
                    $members = $stagedWriter ? array_keys(json_decode($stage['members'] ?? '{}', true, flags: JSON_THROW_ON_ERROR))
                        : array_keys($basis['bundle'] ?? []);
                    $sqlReviewFinding = $this->rounds->unreviewedSqlFinding($finding, $members);
                    if ($sqlReviewFinding !== null) {
                        $this->block($job['id'], DisclosureStageQueue::SQL_SIGNAL_UNREVIEWED);
                        if ($stage !== null) DisclosureStageQueue::pauseForSqlReview($this->db, $stage, $sqlReviewFinding);
                        continue;
                    }
                }
                if (!$finding instanceof Finding || !$this->rounds->current($finding, $job)) {
                    $this->block($job['id'], 'stale');
                    continue;
                }
                $editorial = (isset($basis['finding_analysis']) || isset($basis['platformContact'])) ? ReportRoundService::editorialContext(
                    $this->db->fetchAssociative('SELECT * FROM ai_text_round WHERE id=?', [$job['round_id']])) : null;
                $input = ReportRoundService::modelInput($basis + array_intersect_key($editorial ?? [], ['platformBundle'=>true]), forReview: $job['kind'] === 'review',
                    functionEvidence: $editorial['function_evidence'] ?? []);
                if (isset($config['writingStyle'])) {
                    $style = $this->writingStyles?->forWorker($config['writingStyle']);
                    if ($style === null) {
                        $this->block($job['id'], 'config_changed');
                        continue;
                    }
                    if (!empty($style['compact_context']) && !isset($config['disclosureHash']) && !isset($basis['writerRules'])) unset($input['selected_findings']);
                    $input['writing_style'] = ReportWritingStyle::forCase($style, $basis);
                }
                if (isset($config['disclosureHash'])) {
                    try {
                        $emails = $this->emailQueue !== null ? ($this->emailQueue)() : null;
                        $reviewInput = $emails?->reviewInput($finding, $job['round_id'], $job['parent_id'], $config['disclosureHash']);
                    } catch (EmailPreparationException) {
                        $reviewInput = null;
                    }
                    if ($reviewInput === null) {
                        $this->block($job['id'], 'stale');
                        continue;
                    }
                    $input += $reviewInput;
                }
                if ($job['draft'] !== null) $input['draft'] = json_decode($job['draft'], true, flags: JSON_THROW_ON_ERROR);
                if ($job['feedback'] !== null) $input['review'] = json_decode($job['feedback'], true, flags: JSON_THROW_ON_ERROR);
                if (isset($config['previousReview'])) $input['review'] = $config['previousReview'];
                if (isset($config['externalReview'])) {
                    $config['externalReview']['feedback'] = ReviewRevisionPolicy::fixHint($config['externalReview']['feedback']);
                    $input[$job['kind'] === 'review' ? 'external_review' : 'review'] = $config['externalReview'];
                }
                $attempt = Uuid::v7()->toRfc4122();
                if ($this->budgets !== null && !$fake) {
                    $provider = DisclosureBudget::provider($profile['connection']);
                    $reason = $this->budgets->reserve($attempt, $stage['budget'] ?? null, $provider, $estimate);
                    if ($reason !== null) {
                        if ($stage !== null) DisclosureStageQueue::pauseForBudget($this->db, $stage, $reason);
                        else $this->block($job['id'], 'budget_blocked');
                        continue;
                    }
                }
                $number = 1 + (int)$this->db->fetchOne('SELECT COUNT(*) FROM ai_text_attempt WHERE job_id=?', [$job['id']]);
                $retryReason = $number === 1 ? null : ($this->db->fetchOne("SELECT json_extract(usage_json, '$.invalid_reason')
                    FROM ai_text_attempt WHERE job_id=? AND state='invalid_output' AND json_type(usage_json, '$.invalid_reason')='text'
                    ORDER BY attempt_no LIMIT 1", [$job['id']]) ?: null);
                $instruction = $config['instruction'];
                if ($retryReason !== null) {
                    $instruction = ReportRoundAdapter::retryInstruction($instruction, $job['kind'], $retryReason, count($input['disclosure']['members'] ?? []));
                }
                $this->db->insert('ai_text_attempt', ['id' => $attempt, 'job_id' => $job['id'], 'attempt_no' => $number, 'pool' => $pool,
                    'request_hash' => hash('sha256', ReportRoundCatalog::json(ReportRoundAdapter::requestBody($profile, $instruction, $input, $job['kind']))),
                    'tariff' => ReportRoundCatalog::json($profile['connection']['billing'] === 'subscription' ? ['billing'=>'subscription','comparisonTariff'=>$profile['price']] : $profile['price']),
                    'state' => 'running', 'started' => $now, 'expires' => $now + ReportRoundAdapter::maxDuration($profile) + 15,
                    'reserved' => $estimate, 'simulated' => (int)$fake]);
                $this->db->update('ai_text_job', ['state' => 'running'], ['id' => $job['id']]);
                return ['id' => $job['id'], 'kind' => $job['kind'], 'attempt' => $attempt, 'number' => $number, 'input' => $input,
                    'config' => $config, 'instruction' => $instruction, 'retryReason' => $retryReason];
            }
            return null;
        });
    }

    private function block(string $id, string $state): void
    {
        $this->db->update('ai_text_job', ['state' => $state], ['id' => $id, 'state' => 'queued']);
    }

    public function finish(array $claim, array $outcome): array
    {
        return $this->rounds->write(function () use ($claim, $outcome) {
            if (isset($claim['input']['writing_style'], $outcome['result'])
                && ReportWritingStyle::echoesMaterial($outcome['result'], $claim['input']['writing_style'])) {
                unset($outcome['result']);
                $outcome['state'] = 'invalid_output';
                $outcome['invalid_reason'] = 'writing_style_echo';
                $this->failures?->record('Validate report writing style', new \UnexpectedValueException($outcome['invalid_reason']),
                    WorkerFailure::attemptReference($claim['attempt']));
            }
            if (!empty($claim['config'][EmailWritingBlocks::RECIPIENT_POLISH]) && isset($outcome['result'])
                && ($problem = WriterProse::problem($outcome['result'], $claim['input']['language'], empty($claim['config']['blockValues']))) !== null) {
                unset($outcome['result']);
                $outcome['state'] = 'invalid_output';
                $outcome['invalid_reason'] = $problem;
                $this->failures?->record('Validate writer prose', new \UnexpectedValueException($problem), WorkerFailure::attemptReference($claim['attempt']));
            }
            $usage = $outcome['usage'] ?? null;
            $state = $outcome['state'];
            $diagnostics = array_intersect_key($outcome, array_flip(ReportRoundAdapter::DIAGNOSTICS));
            if ($state === 'invalid_output') $diagnostics += ['invalid_reason'=>'unspecified'];
            $receipt = ($usage ?? []) + $diagnostics;
            $calculated = !empty($outcome['undispatched']) || !empty($outcome['no_charge']) ? 0 : ReportRoundCatalog::calculated($claim['config']['profile'], $usage);
            if ($state === 'model_mismatch') $calculated = null;
            $included = $claim['config']['profile']['connection']['billing'] === 'subscription';
            $comparison = $included ? $calculated : null;
            if ($included) $calculated = 0;
            $delay = $outcome['retry_after'] ?? 0;
            $now = time();
            $expired = $this->db->executeStatement("UPDATE ai_text_attempt SET state='unknown', finished=?, usage_json=? WHERE id=? AND state='running' AND expires<=?",
                [$now, ReportRoundCatalog::json($diagnostics + ['invalid_reason'=>'lease_expired']), $claim['attempt'], $now]);
            if ($expired) {
                $this->db->update('ai_text_job', ['state'=>'unknown'], ['id'=>$claim['id'],'state'=>'running']);
                return ['job'=>$claim['id'],'state'=>'lease_lost'];
            }
            $updated = $this->db->update('ai_text_attempt', ['state' => $state, 'finished' => time(), 'calculated' => $calculated, 'comparison_cost'=>$comparison,
                'provider_model' => $outcome['provider_model'] ?? null, 'provider_cost' => $outcome['provider_cost'] ?? null, 'retry_after' => $delay,
                'usage_json' => $receipt ? ReportRoundCatalog::json($receipt) : null], ['id' => $claim['attempt'], 'job_id' => $claim['id'], 'state' => 'running']);
            if (!$updated) return ['job' => $claim['id'], 'state' => 'lease_lost'];
            $this->budgets?->settle($claim['attempt'], ReportRoundAdapter::charge($claim['config']['profile'], $outcome));
            $job = $this->db->fetchAssociative('SELECT r.*, j.state AS job_state FROM ai_text_round r JOIN ai_text_job j ON j.round_id=r.id WHERE j.id=?', [$claim['id']]);
            if (!$job || $job['job_state'] !== 'running') return ['job' => $claim['id'], 'state' => 'closed'];
            $finding = $this->findings->find($job['finding_id']);
            if (!$finding instanceof Finding || !$this->rounds->current($finding, $job)) $state = 'stale';
            elseif (!empty($outcome['provider_budget']) && ($stage = DisclosureStageQueue::stageForJob($this->db, $claim['id'], $claim['kind']))) {
                DisclosureStageQueue::pauseForBudget($this->db, $stage, 'provider_budget');
                $state = 'queued';
            }
            elseif ($state === 'invalid_output' && $job['state'] === 'open' && $claim['retryReason'] === null
                && $claim['config']['profile']['connection']['protocol'] !== 'fake') $state = 'queued';
            // Subscription routes can wait for their rolling window on the original request.
            elseif ($state === 'rate_limited' && $job['state'] === 'open' && $claim['retryReason'] === null
                && ($claim['number'] < 2 || (($claim['config']['profile']['connection']['billing'] ?? '') === 'subscription' && $claim['number'] < self::SUBSCRIPTION_RATE_RETRIES))) $state = 'queued';
            $this->db->update('ai_text_job', ['state' => $state, 'after_time' => $delay,
                'result' => isset($outcome['result']) ? ReportRoundCatalog::json($outcome['result']) : null], ['id' => $claim['id'], 'state' => 'running']);
            if ($state === 'done' && isset($outcome['result']['verdict'])) {
                $this->rounds->skipUnrequestedCliRevisions($claim['id'], $outcome['result']['verdict']);
            }
            return ['job' => $claim['id'], 'state' => $state] + $diagnostics;
        });
    }
}
