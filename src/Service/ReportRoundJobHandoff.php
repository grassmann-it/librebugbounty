<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Finding;
use App\Pipeline\Operator\BundleCandidateFinder;
use App\Repository\FindingRepository;
use Doctrine\DBAL\Connection;

final class ReportRoundJobHandoff
{
    private const ELIGIBLE = " FROM ai_text_job j JOIN ai_text_round r ON r.id=j.round_id
        LEFT JOIN ai_text_job p ON p.id=j.parent_id AND p.round_id=r.id
        LEFT JOIN ai_text_job f ON f.id=j.review_id AND f.round_id=r.id
        LEFT JOIN mcp_job_lease l ON l.job_id=j.id
        WHERE j.state='queued' AND r.state='open' AND j.after_time<=:now
            AND json_extract(j.config,'$.profile.connection.protocol')='cli'
            AND json_type(j.config,'$.handoffApproved')='true'
            AND (j.parent_id IS NULL OR (p.state='done' AND p.kind<>'review'))
            AND (j.review_id IS NULL OR (f.state='done' AND f.kind='review' AND f.parent_id=j.parent_id))
            AND (json_extract(j.config,'$.onChanges') IS NOT TRUE OR json_extract(f.result,'$.verdict')='changes_requested')";

    private const COLUMNS = 'SELECT j.*, r.finding_id, r.basis, r.basis_hash, p.result AS draft, f.result AS feedback,
        l.expires_at AS lease_expires';

    public function __construct(
        private readonly Connection $db,
        private readonly ReportRoundService $rounds,
        private readonly ReportRoundCatalog $catalog,
        private readonly FindingRepository $findings,
        private readonly CaseEmailQueue $emails,
        private readonly ReportWritingStyle $styles,
        private readonly BundleCandidateFinder $bundleCandidates,
    ) {}

    public function candidates(string $role, int $now): iterable
    {
        $kinds = $role === 'reviewer' ? "j.kind='review'" : "j.kind IN ('writer','revision')";
        return $this->db->iterateAssociative(self::COLUMNS.self::ELIGIBLE."
            AND $kinds AND (l.expires_at IS NULL OR l.expires_at<=:now) ORDER BY j.created_at,j.rowid", ['now'=>$now]);
    }

    public function queued(string $job, int $now): ?array
    {
        return $this->db->fetchAssociative(self::COLUMNS.self::ELIGIBLE.' AND j.id=:job', ['now'=>$now,'job'=>$job]) ?: null;
    }

    public function profiles(): array
    {
        return $this->catalog->cliProfiles();
    }

    /** Recheck queued assignments even when no external worker is polling for them. */
    public function changedRoutes(int $now): \Generator
    {
        if (!$this->db->fetchOne("SELECT 1 FROM sqlite_master WHERE type='table' AND name='mcp_job_lease'")) return;

        $profiles = null;
        foreach ($this->db->iterateAssociative('SELECT j.id, j.kind, j.config'.self::ELIGIBLE, ['now'=>$now]) as $job) {
            $profiles ??= $this->profiles();
            $profile = json_decode($job['config'], true, flags: JSON_THROW_ON_ERROR)['profile'];
            $stage = DisclosureStageQueue::stageForJob($this->db, $job['id'], $job['kind'], includeFollowups: true);
            if (!$this->routeCurrent($job, $profile, $profiles, $stage)) yield $job['id'];
        }
    }

    public function prepare(array $job, array $profiles): ?array
    {
        $role = $job['kind'] === 'review' ? 'reviewer' : 'writer';
        $config = json_decode($job['config'], true, flags: JSON_THROW_ON_ERROR);
        $profile = $config['profile'];
        $stage = DisclosureStageQueue::stageForJob($this->db, $job['id'], $job['kind'], includeFollowups: true);
        if (!$this->routeCurrent($job, $profile, $profiles, $stage)
            || DisclosureStageQueue::dispatchPaused($this->db, $job['id'], $job['kind'])) {
            return null;
        }

        $basis = json_decode($job['basis'], true, flags: JSON_THROW_ON_ERROR);
        $members = array_keys($basis['bundle'] ?? []);
        $finding = $this->findings->find($job['finding_id']);
        if (!$finding instanceof Finding || ($config['promptVersion'] ?? null) !== ($basis['writerRules'] ?? ReportRoundAdapter::VERSION)
            || !$this->rounds->current($finding, $job)) return null;

        if ($role === 'writer' && (OperatorBundleDecision::writerHeld($this->db, [$job['finding_id'], ...$members], $this->bundleCandidates)
            || ($job['kind'] === 'writer' && ($stage !== null || isset($basis['emailContact']))
                && $this->rounds->unreviewedSqlFinding($finding, $members) !== null))) return null;

        $superseded = json_decode($stage['superseded_drafts'] ?? '{}', true, flags: JSON_THROW_ON_ERROR);
        foreach (array_keys(json_decode($stage['members'] ?? '{}', true, flags: JSON_THROW_ON_ERROR)) as $member) {
            if (!ContactWorklist::openForFirstContact($this->db, $member, null, $superseded[$member]['attemptId'] ?? null)) return null;
        }

        $round = $this->db->fetchAssociative('SELECT * FROM ai_text_round WHERE id=?', [$job['round_id']]);
        $editorial = ReportRoundService::editorialContext($round);
        $input = ReportRoundService::modelInput($basis + array_intersect_key($editorial ?? [], ['platformBundle'=>true]),
            forReview: $role === 'reviewer', functionEvidence: $editorial['function_evidence'] ?? []);
        if (isset($config['writingStyle'])) {
            $style = $this->styles->forWorker($config['writingStyle']);
            if ($style === null) return null;
            if (!empty($style['compact_context']) && !isset($config['disclosureHash']) && !isset($basis['writerRules'])) unset($input['selected_findings']);
            $input['writing_style'] = ReportWritingStyle::forCase($style, $basis);
        }
        if (isset($config['disclosureHash'])) {
            try {
                $reviewInput = $this->emails->reviewInput($finding, $job['round_id'], $job['parent_id'], $config['disclosureHash']);
            } catch (EmailPreparationException) {
                return null;
            }
            if ($reviewInput === null) return null;
            $input += $reviewInput;
        }
        foreach (['draft'=>'draft', 'feedback'=>'review'] as $field => $key) {
            if ($job[$field] !== null) $input[$key] = json_decode($job[$field], true, flags: JSON_THROW_ON_ERROR);
        }
        if (isset($config['previousReview'])) $input['review'] = $config['previousReview'];
        if (isset($config['externalReview'])) {
            $external = $config['externalReview'];
            $external['feedback'] = ReviewRevisionPolicy::fixHint($external['feedback']);
            $input[$role === 'reviewer' ? 'external_review' : 'review'] = $external;
        }

        $instruction = str_replace(["\r\n", "\r"], "\n", $config['instruction']);
        $text = ReportRoundManualHandoff::text($instruction, $input);
        $hash = hash('sha256', $text);
        $fingerprint = hash('sha256', ReportRoundCatalog::json([$job['id'], $job['basis_hash'], $job['identity'], $hash]));
        $shape = self::answerShape($role, count($input['disclosure']['members'] ?? []));
        return compact('role', 'profile', 'config', 'basis', 'text', 'hash', 'fingerprint', 'input', 'shape');
    }

    private function routeCurrent(array $job, array $profile, array $profiles, ?array $stage): bool
    {
        $role = $job['kind'] === 'review' ? 'reviewer' : 'writer';
        $active = $profiles[$profile['id']] ?? null;
        if ($active === null || !in_array($role, $active['roles'], true)
            || self::assignment($active, $role) !== self::assignment($profile, $role)) {
            return false;
        }

        if ($stage === null || $job['kind'] === 'revision') return true;
        if ($job['id'] === $stage['second_review']) {
            return (string)$this->db->fetchOne('SELECT value FROM setting WHERE id=?',
                [DisclosureStageQueue::SECOND_REVIEW_SETTING]) === $profile['id'];
        }

        $task = $role === 'writer' ? ($stage['writer_task'] ?? 'writer') : $role;
        $override = $role === 'writer' ? $stage['writer_route_override'] : null;
        $http = $this->db->fetchOne('SELECT value FROM setting WHERE id=?', [ModelRouteOverview::TASK_SETTINGS[$task]]);
        $cli = $this->db->fetchOne('SELECT value FROM setting WHERE id=?', ['ai.manual.'.$role]);
        return ($override ?? '') === '' && ($http === false || $http === '') && $cli === $profile['id'];
    }

    private static function assignment(array $profile, string $role): array
    {
        return [$profile['connectionId'], $profile['model'], $profile['cliGeneration'], $profile['cliPreferred'][$role] ?? null,
            $profile['prompts'][$role] ?? '', $profile['promptSources'][$role] ?? null];
    }

    public function submit(array $job, array $handoff, string $answer, string $locale = 'en'): void
    {
        $kind = $job['kind'];
        $config = $handoff['config'];
        $input = $handoff['input'];
        $value = ReportRoundManualHandoff::decode($answer, $kind, $locale);
        $allowGreeting = ($handoff['basis']['outputKind'] ?? null) !== 'form_text'
            && (empty($config[EmailWritingBlocks::RECIPIENT_POLISH]) || empty($config['blockValues']));
        $result = ReportRoundManualHandoff::validate($kind, $value, $input['draft'] ?? null, $handoff['basis'],
            count($input['disclosure']['members'] ?? []), $allowGreeting);
        if (isset($input['writing_style']) && ReportWritingStyle::echoesMaterial($result, $input['writing_style'])) {
            throw new \DomainException('The response repeats private writing examples.');
        }
        $this->rounds->storeManualResult($job['id'], $result);
    }

    private static function answerShape(string $role, int $members): array
    {
        $string = ['type'=>'string'];
        $integer = ['type'=>'integer'];
        $boolean = ['type'=>'boolean'];
        if ($role === 'writer') {
            return ['oneOf'=>[
                self::answerObject(['subject'=>$string, 'opening'=>$string, 'closing'=>$string]),
                self::answerObject(['status'=>['const'=>'missing_context']]),
            ]];
        }
        $fields = ['verdict'=>['enum'=>['approved','changes_requested','missing_context']], 'feedback'=>$string];
        if ($members > 0) {
            $fields += ['checks'=>self::answerObject(array_fill_keys(ReportRoundAdapter::DISCLOSURE_CHECKS, $boolean)),
                'coverage'=>['type'=>'array', 'items'=>$boolean, 'minItems'=>$members, 'maxItems'=>$members],
                'openPoints'=>['type'=>'array', 'items'=>$string]];
        }
        $citation = self::answerObject(['field'=>['enum'=>['subject','opening','closing']],
            'startByte'=>$integer, 'endByte'=>$integer, 'quote'=>$string]);
        return self::answerObject($fields, ['citation'=>$citation]);
    }

    private static function answerObject(array $fields, array $optional = []): array
    {
        return ['type'=>'object', 'properties'=>$fields + $optional, 'required'=>array_keys($fields), 'additionalProperties'=>false];
    }
}
