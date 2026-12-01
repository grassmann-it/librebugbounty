<?php

declare(strict_types=1);

namespace App\Mcp;

use App\Service\{ContactResearchInterrupted, EmailPreparationException, ReportRoundCatalog, ReportRoundJobHandoff,
    ReportRoundManualHandoff, ReportRoundService};
use Doctrine\DBAL\Connection;
use Symfony\Component\Uid\Uuid;

final class McpJobs
{
    public const DEFAULT_LEASE_SECONDS = 600;
    public const MIN_LEASE_SECONDS = 60;
    public const MAX_LEASE_SECONDS = 1800;

    public function __construct(
        private readonly Connection $db,
        private readonly ReportRoundService $rounds,
        private readonly ReportRoundJobHandoff $handoff,
        private readonly McpStageJobs $stageJobs,
    ) {}

    public function call(string $tool, array $args, array $grant, string $session, string $receipt): array
    {
        if (!$this->db->fetchOne("SELECT 1 FROM sqlite_master WHERE type='table' AND name='mcp_job_lease'")) {
            throw new McpFault('worker_schema_unavailable');
        }
        $verified = null;
        if ($tool === 'lbb_job_submit') {
            $lease = $this->lease($args, $grant['client'], time());
            if (($lease['kind'] ?? 'report') === 'research') {
                $handoff = $this->currentHandoff($lease, time());
                $answer = self::answer($args['answer']);
                try {
                    $verified = $this->stageJobs->verifyResearch($handoff, $answer);
                } catch (\DomainException|\JsonException) {
                    throw new McpFault('invalid_answer');
                }
            }
        }
        return $this->rounds->write(function () use ($tool, $args, $grant, $session, $receipt, $verified): array {
            $now = time();
            if ($tool === 'lbb_job_claim') {
                return $this->claim($args['role'], $grant['client'], $grant['lease_seconds'], $now);
            }

            $jobId = $args['job_id'];
            $lease = $this->lease($args, $grant['client'], $now);

            return match ($tool) {
                'lbb_job_heartbeat' => $this->heartbeat($lease, $now, $now + $grant['lease_seconds']),
                'lbb_job_submit' => $this->submit($lease, self::answer($args['answer']), $session, $receipt, $now, $verified),
                'lbb_job_release' => $this->release($jobId),
                default => throw new McpFault('unavailable'),
            };
        });
    }

    private function lease(array $args, string $client, int $now): array
    {
        $lease = $this->db->fetchAssociative('SELECT * FROM mcp_job_lease WHERE job_id=? AND client=? AND expires_at>?',
            [$args['job_id'], $client, $now]);
        if (!$lease || !hash_equals($lease['token_sha256'], hash('sha256', $args['lease']))) {
            throw new McpFault('lease_stale');
        }
        return $lease;
    }

    private function claim(string $role, string $client, int $duration, int $now): array
    {
        if (in_array($role, ['writer', 'reviewer'], true)) {
            $profiles = $this->handoff->profiles();
            foreach ($this->handoff->candidates($role, $now) as $job) {
                if ($handoff = $this->handoff->prepare($job, $profiles)) {
                    return $this->grant($handoff + ['id'=>$job['id'], 'kind'=>'report'], $client, $duration);
                }
            }
        }
        if ($handoff = $this->stageJobs->claim($role, $now)) {
            return $this->grant($handoff, $client, $duration);
        }
        return ['status'=>'no_job'];
    }

    private function grant(array $handoff, string $client, int $duration): array
    {
        $lease = bin2hex(random_bytes(32));
        $expires = time() + $duration;
        $job = $handoff['id'];
        $this->db->executeStatement('INSERT INTO mcp_job_lease (job_id,client,token_sha256,expires_at,handoff_sha256)
            VALUES (?,?,?,?,?) ON CONFLICT(job_id) DO UPDATE SET client=excluded.client, token_sha256=excluded.token_sha256,
            expires_at=excluded.expires_at, handoff_sha256=excluded.handoff_sha256',
            [$job, $client, hash('sha256', $lease), $expires, $handoff['fingerprint']]);
        $result = ['status'=>'claimed', 'job_id'=>$job, 'lease'=>$lease,
            'lease_expires_at'=>McpProjection::utc($expires), 'role'=>$handoff['role'],
            'suggested_model'=>$handoff['profile']['model'], 'program'=>$handoff['profile']['connectionId'],
            'prompt'=>$handoff['text'], 'answer_shape'=>$handoff['shape']];
        if ($handoff['kind'] !== 'report') {
            $this->db->update('mcp_job_lease', ['kind'=>$handoff['kind']], ['job_id'=>$job]);
            $result['kind'] = match ($handoff['kind']) {
                'research' => 'web_research',
                'contactDispatch' => 'contact_choice',
                'cribrumDispatch' => 'finding_analysis',
            };
            if ($handoff['kind'] === 'research') $result += $handoff['input'];
        }
        return $result;
    }

    private function heartbeat(array $lease, int $now, int $expires): array
    {
        $job = $lease['job_id'];
        if (($lease['kind'] ?? 'report') !== 'report') {
            $this->currentHandoff($lease, $now);
        } elseif (!$this->db->fetchOne("SELECT 1 FROM ai_text_job j JOIN ai_text_round r ON r.id=j.round_id
            WHERE j.id=? AND j.state='queued' AND r.state='open'", [$job])) {
            throw new McpFault('lease_stale');
        }
        $this->db->executeStatement('UPDATE mcp_job_lease SET expires_at=MAX(expires_at,CAST(? AS INTEGER)) WHERE job_id=?', [$expires, $job]);
        $expires = $this->db->fetchOne('SELECT expires_at FROM mcp_job_lease WHERE job_id=?', [$job]);
        return ['status'=>'renewed', 'job_id'=>$job, 'lease_expires_at'=>McpProjection::utc($expires)];
    }

    private static function answer(string|\stdClass $answer): string
    {
        if ($answer instanceof \stdClass) $answer = ReportRoundCatalog::json($answer);
        if (strlen($answer) > ReportRoundManualHandoff::MAX_ANSWER_BYTES) throw new McpFault('answer_too_large');
        return $answer;
    }

    private function currentHandoff(array $lease, int $now): array
    {
        $kind = $lease['kind'] ?? 'report';
        if ($kind === 'report') {
            $job = $this->handoff->queued($lease['job_id'], $now);
            $handoff = $job === null ? null : $this->handoff->prepare($job, $this->handoff->profiles());
            if ($handoff !== null) $handoff += ['job'=>$job];
        } else {
            $handoff = $this->stageJobs->prepare($lease['job_id'], $kind);
        }
        if ($handoff === null || !hash_equals($lease['handoff_sha256'], $handoff['fingerprint'])) {
            throw new McpFault('handoff_changed');
        }
        if ((int)$lease['expires_at'] <= time()) throw new McpFault('lease_stale');
        return $handoff;
    }

    private function submit(array $lease, string $answer, string $session, string $receipt, int $now, ?array $verified): array
    {
        $jobId = $lease['job_id'];
        $kind = $lease['kind'] ?? 'report';
        $handoff = $this->currentHandoff($lease, $now);
        try {
            if ($kind === 'report') {
                $this->handoff->submit($handoff['job'], $handoff, $answer);
            } else {
                $this->stageJobs->submit($handoff, $answer, $verified);
            }
        } catch (\JsonException|\DomainException|EmailPreparationException|ContactResearchInterrupted) {
            throw new McpFault('invalid_answer');
        }

        $attempt = Uuid::v7()->toRfc4122();
        $provider = $handoff['profile']['connectionId'];
        if ($kind === 'report') {
            $this->db->insert('ai_text_attempt', ['id'=>$attempt, 'job_id'=>$jobId,
                'attempt_no'=>1 + (int)$this->db->fetchOne('SELECT COALESCE(MAX(attempt_no),0) FROM ai_text_attempt WHERE job_id=?', [$jobId]),
                'pool'=>'cli:'.$provider, 'state'=>'done', 'started'=>$now, 'expires'=>$now, 'finished'=>$now, 'reserved'=>0,
                'calculated'=>0, 'simulated'=>0, 'tariff'=>ReportRoundCatalog::json(['billing'=>'subscription']),
                'request_hash'=>$handoff['hash'], 'provider_model'=>$handoff['profile']['model']]);
        }
        $this->db->insert('mcp_budget', ['budget_id'=>$attempt, 'receipt'=>$receipt, 'client'=>$lease['client'],
            'session'=>$session, 'ceiling'=>0]);
        $this->db->insert('disclosure_spend', ['id'=>$attempt, 'budget_id'=>$attempt, 'provider'=>$provider,
            'reserved'=>0, 'charged'=>0, 'mcp_booked_at'=>$now]);
        return ['status'=>'submitted', 'job_id'=>$jobId];
    }

    private function release(string $job): array
    {
        $this->db->delete('mcp_job_lease', ['job_id'=>$job]);
        return ['status'=>'released', 'job_id'=>$job];
    }
}
