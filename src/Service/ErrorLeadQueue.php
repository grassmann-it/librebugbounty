<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\{Finding, HttpObservation};
use Doctrine\DBAL\{ArrayParameterType, Connection};
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

final class ErrorLeadQueue
{
    // Only pre-dispatch failures may be retried by an explicitly confirmed backfill.
    private const RETRYABLE = "'route_cribrum','cribrum_cost','route_budget','provider_budget','missing_context','missing_evidence'";

    public function __construct(
        private readonly Connection $db,
        private readonly EntityManagerInterface $entities,
        private readonly CribrumObservationStore $observations,
        private readonly FindingAnalysisSuggestion $route,
        private readonly DisclosureBudget $budgets,
        private readonly ReportRoundAdapter $adapter,
    ) {}

    // Lost or abandoned dispatches. Retrying them may repeat a provider call, so only routes without marginal cost may.
    private const UNKNOWN = "'unknown','timeout_unknown','timeout'";
    private const DISPATCH_TIMEOUT = 300;
    public const WRITER_WAIT = 300;
    public const CLASSIFICATION_TAGS = ['error_disclosure', 'information_disclosure', 'stack_trace', 'sql_error_observed',
        'sql_error_observation', 'error_response', 'internal_information_exposed', 'input_in_sql_error', 'xss_payload_in_sql_error'];

    /** Provider requests per observation, the first included. */
    public const MAX_ATTEMPTS = 3;
    /** A repeated request after a failed answer sends tighter windows; GLM tends to overthink long pages. */
    public const RETRY_CONTEXT = 16384;

    private static function retryable(bool $retryUnknown, string $alias = '', bool $retryInvalid = false): string
    {
        $repeat = array_merge($retryUnknown ? [self::UNKNOWN] : [], $retryInvalid ? ["'invalid_output'"] : []);
        $states = "{$alias}state IN (".self::RETRYABLE.')';
        if (!$repeat) return $states;
        $bounded = "{$alias}attempts < ".self::MAX_ATTEMPTS;
        $abandoned = $retryUnknown ? " OR ({$alias}state='dispatching' AND {$alias}updated_at <= unixepoch()-".self::DISPATCH_TIMEOUT." AND $bounded)" : '';
        return "($states OR ({$alias}state IN (".implode(',', $repeat).") AND $bounded)$abandoned)";
    }

    public function candidates(?string $since, int $limit, bool $retryUnknown = false, bool $retryInvalid = false): array
    {
        return $this->db->fetchAllAssociative('SELECT c.* FROM error_lead_candidate c LEFT JOIN error_lead_run r
            USING(observation_id,artifact_sha256) WHERE (r.state IS NULL OR r.state=\'queued\' OR '.self::retryable($retryUnknown, 'r.', $retryInvalid).')
            AND c.classified_at >= ? ORDER BY c.classified_at,c.observation_id LIMIT ?', [$since ?? '', $limit]);
    }

    public function enqueue(array $candidate, bool $retryUnknown = false, bool $retryInvalid = false): void
    {
        $this->db->executeStatement("INSERT INTO error_lead_run(observation_id,artifact_sha256)
            SELECT observation_id,artifact_sha256 FROM error_lead_candidate WHERE observation_id=? AND artifact_sha256=?
            ON CONFLICT(observation_id,artifact_sha256) DO UPDATE SET state='queued',updated_at=unixepoch()
            WHERE ".self::retryable($retryUnknown, '', $retryInvalid), [$candidate['observation_id'], $candidate['artifact_sha256']]);
    }

    /** After a lock failure in this process's own dispatch, an included route may send the observation again. */
    public function release(array $candidate): void
    {
        $this->db->executeStatement("UPDATE error_lead_run SET state='queued',updated_at=unixepoch()
            WHERE observation_id=? AND artifact_sha256=? AND state IN ('dispatching',".self::UNKNOWN.')', [$candidate['observation_id'], $candidate['artifact_sha256']]);
    }

    /** A backfill can race the daemon for the same observation. Count the winner's committed result. */
    public function awaitResult(array $candidate): array
    {
        $key = [$candidate['observation_id'], $candidate['artifact_sha256']];
        do {
            $row = $this->db->fetchAssociative('SELECT state,updated_at FROM error_lead_run WHERE observation_id=? AND artifact_sha256=?', $key);
            if (!$row) return ['state'=>'stale', 'categories'=>[]];
            if ($row['state'] !== 'dispatching') break;
            if ((int)$row['updated_at'] + self::DISPATCH_TIMEOUT <= time()) return ['state'=>'unknown', 'categories'=>[]];
            usleep(250000);
        } while (true);
        return ['state'=>$row['state'], 'categories'=>$this->db->fetchFirstColumn(
            'SELECT category FROM error_lead_proposal WHERE observation_id=? AND artifact_sha256=?', $key)];
    }

    public function pending(): bool
    {
        if (!$this->db->fetchOne("SELECT 1 FROM sqlite_master WHERE type='table' AND name='error_lead_run'")) return false;
        return (bool)$this->db->fetchOne("SELECT 1 FROM error_lead_run WHERE state='queued'
            OR (state='dispatching' AND updated_at<=?) LIMIT 1", [time() - self::DISPATCH_TIMEOUT]);
    }

    /** The stage owns the wait deadline. A separate worker still owns each provider dispatch. */
    public static function writerChecks(Connection $db, Finding $finding, bool $tagged, bool $timedOut): array
    {
        if (!$db->fetchOne("SELECT 1 FROM sqlite_master WHERE name='error_lead_candidate'")) {
            return $tagged ? [['state'=>'schema_unavailable']] : [];
        }
        $rows = $db->fetchAllAssociative("SELECT c.observation_id,c.artifact_sha256,r.state,r.updated_at,
                CASE WHEN json_valid(o.metadata) THEN
                    COALESCE(json_extract(o.metadata,'$.requestUrl'),json_extract(o.metadata,'$.classificationContext.url'))=?
                    AND json_extract(o.metadata,'$.requestContextSha256')=?
                END AS request_current
            FROM error_lead_candidate c JOIN http_observation o ON o.id=c.observation_id
            LEFT JOIN error_lead_run r USING(observation_id,artifact_sha256)
            WHERE c.finding_id=? AND o.poc_revision=? ORDER BY c.observation_id", [
            $finding->getPocUrl(), WorkerProofResolver::requestContextSha256($finding), $finding->getId(), $finding->getPocRevision(),
        ]);
        if (!$rows) return $tagged ? [['state'=>'missing_evidence']] : [];
        $rows = array_values(array_filter($rows, static fn (array $row): bool => (bool)$row['request_current']));
        if (!$rows) return [['state'=>'missing_context']];
        foreach ($rows as &$row) {
            $key = array_intersect_key($row, ['observation_id'=>true, 'artifact_sha256'=>true]);
            if ($row['state'] === null) {
                $db->executeStatement('INSERT INTO error_lead_run (observation_id,artifact_sha256) VALUES (?,?) ON CONFLICT DO NOTHING',
                    array_values($key));
                $row['state'] = 'queued';
            }
            if ($row['state'] === 'dispatching' && (int)$row['updated_at'] + self::DISPATCH_TIMEOUT <= time()) {
                $db->update('error_lead_run', ['state'=>'unknown'], $key + ['state'=>'dispatching']);
                $row['state'] = 'unknown';
            }
            if (in_array($row['state'], ['queued', 'dispatching'], true) && $timedOut) $row['state'] = 'stage_timeout';
            unset($row['updated_at'], $row['request_current']);
        }
        return $rows;
    }

    public static function writerWaiting(Connection $db, array $observations, int $deadline): bool
    {
        if ($deadline <= time() || !$observations) return false;
        return (bool)$db->fetchOne("SELECT 1 FROM error_lead_run r JOIN error_lead_candidate c USING(observation_id,artifact_sha256)
            WHERE r.observation_id IN (?) AND (r.state='queued' OR (r.state='dispatching' AND r.updated_at>?)) LIMIT 1",
            [$observations, time() - self::DISPATCH_TIMEOUT], [ArrayParameterType::STRING]);
    }

    /** Micro-USD booked for the observation's latest dispatch: the charge, else the open reservation. */
    public function spent(array $candidate): int
    {
        return (int)$this->db->fetchOne('SELECT COALESCE(s.charged,s.reserved,0) FROM error_lead_run r JOIN disclosure_spend s ON s.id=r.reservation_id
            WHERE r.observation_id=? AND r.artifact_sha256=?', [$candidate['observation_id'], $candidate['artifact_sha256']]);
    }

    public function once(?array $candidate = null, ?int $costCap = null): ?array
    {
        // A lost provider response is ambiguous. Retain its reservation and never dispatch it twice.
        $this->db->executeStatement("UPDATE error_lead_run SET state='unknown' WHERE state='dispatching' AND updated_at<=?",
            [time() - self::DISPATCH_TIMEOUT]);
        $row = $candidate ?? $this->queuedForWriter() ?? $this->db->fetchAssociative(
            "SELECT observation_id,artifact_sha256 FROM error_lead_run WHERE state='queued' ORDER BY updated_at,observation_id LIMIT 1");
        if (!$row) return null;
        $key = ['observation_id'=>$row['observation_id'], 'artifact_sha256'=>$row['artifact_sha256']];
        $observation = $this->entities->find(HttpObservation::class, $key['observation_id']);
        $reservation = (string)Uuid::v7();
        try {
            if (!$observation || $observation->getArtifactSha256() !== $key['artifact_sha256'] || $observation->getFinding()->isDiscarded()) {
                throw new \DomainException('stale');
            }
            $artifact = $this->observations->load($observation);
            $input = ErrorLeadEvidence::input($observation, $artifact, FindingAnalysisObservation::protectedValues($observation->getFinding()));
            $attempts = (int)$this->db->fetchOne('SELECT attempts FROM error_lead_run WHERE observation_id=? AND artifact_sha256=?', array_values($key));
            $route = $this->route->errorLeadRoute($input, $attempts > 0 && $this->route->includedRoute() ? self::RETRY_CONTEXT : null, $costCap);
            $input = $route['input'];
        } catch (\DomainException|\RuntimeException|\JsonException|\InvalidArgumentException $error) {
            $state = in_array($error->getMessage(), ['route_cribrum','cribrum_cost','missing_context','stale'], true)
                ? $error->getMessage() : 'missing_evidence';
            if (!$this->db->update('error_lead_run', ['state'=>$state], $key + ['state'=>'queued'])) $state = 'claimed';
            return ['job'=>$key['observation_id'], 'state'=>$state, 'categories'=>[]];
        }

        $profile = $route['profile'];
        $metered = $profile['connection']['billing'] === 'metered';
        $state = $this->db->transactional(function () use ($key, $metered, $reservation, $profile, $route): string {
            if (!$this->db->update('error_lead_run', ['state'=>'dispatching', 'updated_at'=>time()], $key + ['state'=>'queued'])) return 'claimed';
            if ($metered) {
                $reason = $this->budgets->reserve($reservation, null, DisclosureBudget::provider($profile['connection']), $route['estimate'], $route['budget']);
                if ($reason !== null) {
                    $this->db->update('error_lead_run', ['state'=>$reason], $key);
                    return $reason;
                }
            }
            $this->db->executeStatement('UPDATE error_lead_run SET model=?, reservation_id=?, attempts=attempts+1 WHERE observation_id=? AND artifact_sha256=?',
                [$profile['model'], $metered ? $reservation : null, $key['observation_id'], $key['artifact_sha256']]);
            return 'dispatching';
        });
        $receipt = ['job'=>$key['observation_id'], 'state'=>$state, 'categories'=>[]];
        if ($state !== 'dispatching') return $receipt;

        try {
            $outcome = $this->adapter->execute($profile, 'error_lead', ErrorLeadEvidence::instruction(), $input, budgetReserved: true);
        } catch (\Throwable) {
            // Dispatch might already have reached the provider.
            $outcome = ['state'=>'unknown'];
        }
        if ($outcome['state'] === 'done' && $outcome['result']) {
            // Even a single masked byte cannot become a literal source citation.
            $outcome['result'] = array_filter($outcome['result'], static function (array $proposal) use ($observation, $artifact): bool {
                $span = $proposal['evidence_span'];
                return ErrorLeadEvidence::matches(ErrorLeadEvidence::original($observation, $artifact, $span['field']), $span);
            });
            // Evidence that no longer matches the stored response is dropped, not a format error.
            if (!$outcome['result']) $outcome['diagnostic'] = 'evidence_filtered';
        }
        return $this->db->transactional(function () use ($receipt, $outcome, $metered, $profile, $reservation, $key): array {
            if ($metered) $this->budgets->settle($reservation, ReportRoundAdapter::charge($profile, $outcome));
            $state = $outcome['state'];
            if ($state === 'budget_blocked' && !empty($outcome['undispatched'])) $state = 'provider_budget';
            if (!$this->db->fetchOne('SELECT 1 FROM error_lead_candidate WHERE observation_id=? AND artifact_sha256=?', array_values($key))) {
                $state = 'stale';
            }
            $receipt['state'] = $state;
            if ($state === 'done' && isset($outcome['diagnostic'])) $receipt['diagnostic'] = $outcome['diagnostic'];
            if (!$this->db->update('error_lead_run', ['state'=>$state, 'updated_at'=>time()], $key + ['state'=>'dispatching'])) return $receipt;
            if ($state === 'done') {
                foreach ($outcome['result'] as $proposal) {
                    $receipt['categories'][] = $proposal['category'];
                    $proposal['evidence_span'] = ReportRoundCatalog::json($proposal['evidence_span']);
                    $this->db->insert('error_lead_proposal', $key + $proposal);
                }
            }
            return $receipt;
        });
    }

    private function queuedForWriter(): ?array
    {
        if (!$this->db->fetchOne("SELECT 1 FROM sqlite_master WHERE name='disclosure_stage_run'")) return null;
        return $this->db->fetchAssociative("SELECT r.observation_id,r.artifact_sha256 FROM disclosure_stage_run s
            JOIN json_each(s.details,'$.errorLeadPending') p
            JOIN error_lead_run r ON r.observation_id=p.value AND r.state='queued'
            JOIN error_lead_candidate c ON c.observation_id=r.observation_id AND c.artifact_sha256=r.artifact_sha256
            WHERE s.state='running' AND s.reason='error_lead_pending'
            AND json_extract(s.details,'$.errorLeadWaitUntil')>CAST(? AS INTEGER)
            ORDER BY s.updated_at,r.updated_at,r.observation_id LIMIT 1", [time()]) ?: null;
    }
}
