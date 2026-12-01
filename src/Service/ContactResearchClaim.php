<?php

declare(strict_types=1);

namespace App\Service;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;

final class ContactResearchClaim
{
    public const RESULT_GRACE_SECONDS = 15;
    public bool $hasProviderResult = false;
    public bool $requestDispatched = false;
    private ?int $lastLeaseUntil;

    public function __construct(
        private readonly Connection $db,
        public readonly array $job,
        private readonly ?WorkerFailure $failures = null,
    ) {
        $this->lastLeaseUntil = $job['lease_until'];
    }

    public static function deadlineSql(string $alias = ''): string
    {
        $prefix = $alias === '' ? '' : $alias.'.';
        // SQLite expressions have no column affinity. Cast the deadline so DBAL's default text parameters compare numerically.
        return 'CAST(COALESCE('.$prefix.'lease_until, 0) + CASE WHEN '.$prefix.'claim_token IS NULL THEN 0 ELSE '.self::RESULT_GRACE_SECONDS.' END AS INTEGER)';
    }

    public static function resultDeadline(array $job): int
    {
        return ($job['lease_until'] ?? 0) + ($job['claim_token'] === null ? 0 : self::RESULT_GRACE_SECONDS);
    }

    public static function resultFingerprint(array $job, ?string $lookupId = null): string
    {
        return hash('sha256', json_encode([
            $job['id'], $job['finding_id'], $job['provider'], $job['hostname'], $job['case_binding'],
            $job['web_revision'], $job['consent'], $job['worklist_only'], $job['created_at'],
            $job['claim_token'], $job['claimed_by'], $job['claimed_at'], $lookupId,
        ], JSON_THROW_ON_ERROR));
    }

    public function current(): array|false
    {
        $current = $this->db->fetchAssociative('SELECT * FROM contact_research_job WHERE id=?', [$this->job['id']]);
        if ($current && $current['claim_token'] === $this->job['claim_token'] && $current['lease_until'] !== null) {
            $this->lastLeaseUntil = $current['lease_until'];
        }
        return $current;
    }

    public function ownershipFailure(array|false $current): ?string
    {
        if (!$current) return ContactResearchInterrupted::JOB_STATE_CHANGED;
        if ($current['claim_token'] !== $this->job['claim_token'] || $current['claimed_by'] !== $this->job['claimed_by']
            || $current['claimed_at'] !== $this->job['claimed_at']) {
            return $current['claim_token'] === null ? ContactResearchInterrupted::JOB_STATE_CHANGED : ContactResearchInterrupted::WORKER_REPLACED;
        }
        return $current['state'] === 'running' ? null : ContactResearchInterrupted::JOB_STATE_CHANGED;
    }

    public function assertOwned(): array
    {
        $current = $this->current();
        $reason = $this->ownershipFailure($current);
        if ($reason !== null) throw new ContactResearchInterrupted($reason);
        return $current;
    }

    public function assertLease(array $current, bool $allowLateResult = false): void
    {
        $deadline = $allowLateResult ? self::resultDeadline($current) : ($current['lease_until'] ?? 0);
        if ($deadline <= time()) {
            throw new ContactResearchInterrupted(ContactResearchInterrupted::LEASE_EXPIRED);
        }
    }

    public static function request(?self $claim, int $maxSeconds, callable $send): mixed
    {
        if ($claim === null) return $send();

        $minimum = $maxSeconds + self::RESULT_GRACE_SECONDS;
        $current = $claim->assertOwned();
        $claim->assertLease($current);
        if (!$claim->renew($current, $minimum)) $claim->assertLease($claim->assertOwned());
        $claim->requestDispatched = true;
        try {
            return $send();
        } finally {
            try {
                $current = $claim->current();
                if ($claim->ownershipFailure($current) === null) $claim->renew($current, $minimum);
            } catch (Exception $error) {
                // The response can still be settled and the job rechecked at publication.
                $claim->failures?->record('Renew contact research claim after request', $error);
            }
        }
    }

    private function renew(array $current, int $minimum): bool
    {
        $now = time();
        if ($current['lease_until'] <= $now) return false;
        if ($current['lease_until'] - $now > $minimum) return true;
        $next = $this->db->fetchOne("UPDATE contact_research_job SET lease_until=unixepoch()+:duration
            WHERE id=:id AND claim_token=:token AND state='running'
                AND lease_until>unixepoch() AND lease_until<=unixepoch()+:minimum RETURNING lease_until", [
            'duration'=>ContactResearchQueue::LEASE_SECONDS, 'id'=>$this->job['id'], 'token'=>$this->job['claim_token'],
            'minimum'=>$minimum,
        ]);
        if ($next === false) return false;
        $this->lastLeaseUntil = $next;
        return true;
    }

    public function detail(string $reason): string
    {
        return json_encode([
            'code'=>$reason,
            'claimed_at'=>$this->job['claimed_at'],
            'lease_remaining_seconds'=>$this->lastLeaseUntil === null ? null : $this->lastLeaseUntil - time(),
            'had_provider_result'=>$this->hasProviderResult,
        ], JSON_THROW_ON_ERROR);
    }
}
