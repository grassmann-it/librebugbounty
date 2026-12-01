<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Finding;
use App\Repository\FindingRepository;
use App\Value\RegistrableDomain;
use Doctrine\DBAL\Connection;
use Symfony\Component\Uid\Uuid;

final class ContactResearchQueue
{
    public const LEASE_SECONDS = 90;
    private const WEB_GRANT = 'EXISTS (SELECT 1 FROM contact_work_item w
        WHERE w.finding_id=j.finding_id AND w.web_job_id=j.id AND w.web_revision=j.web_revision)';

    public function __construct(
        private readonly Connection $connection,
        private readonly FindingRepository $findings,
        private readonly ContactDiscoveryService $discovery,
        private readonly ?WorkerFailure $failures = null,
        private readonly ?StageMcpRoutes $mcpRoutes = null,
    ) {}

    public function available(): bool
    {
        return self::isAvailable($this->connection);
    }

    public static function isAvailable(Connection $connection): bool
    {
        return (bool) $connection->fetchOne("SELECT 1 FROM pragma_table_info('contact_research_job') WHERE name = 'claim_token'");
    }

    public function worklistAvailable(): bool
    {
        return $this->available() && (bool) $this->connection->fetchOne("SELECT 1 FROM pragma_table_info('contact_work_item') WHERE name = 'allow_hunter'");
    }

    public function discoverPlatform(string $domain): array
    {
        return $this->discovery->discoverPlatform($domain);
    }

    public function enqueue(Finding $finding, string $provider, array $input): string
    {
        if ($provider === 'ai_web') throw new \DomainException('Webrecherchen benötigen einen bestätigten Auftrag in der Kontaktliste.');
        if (!$this->available()) throw new \LogicException('Bitte zuerst die Datenbankmigration für die Kontaktrecherche ausführen.');

        return $this->connection->transactional(function () use ($finding, $provider, $input): string {
            // Acquire SQLite's writer lock before verifying case policy and coalescing requests.
            $this->connection->executeStatement('UPDATE contact_research_job SET state = state WHERE id = ?', ['']);
            $binding = $this->discovery->validateRequest($finding, $provider, $input);
            return $this->queueJob($finding->getId(), $provider, $binding);
        });
    }

    public function enqueueWorklist(Finding $finding, string $expectedDomain, ?string $hunterBinding = null): string
    {
        $this->requireWorklist();
        return $this->connection->transactional(function () use ($finding, $expectedDomain, $hunterBinding): string {
            $id = $finding->getId();
            $this->lockWorklistItem($id);
            $binding = $this->discovery->validateRequest($finding, 'security_txt', ['expected_domain'=>$expectedDomain]);
            if ($hunterBinding !== null) {
                $this->validateHunterGrant($finding, $expectedDomain, $hunterBinding);
            }

            // A repeated submission must not replace the security.txt job while its child is active.
            $security = $this->connection->fetchOne("SELECT c.security_job_id FROM contact_work_item c
                JOIN contact_research_job h ON h.id=c.hunter_job_id
                WHERE c.finding_id=? AND h.case_binding=? AND c.security_job_id IS NOT NULL
                    AND (h.state='queued' OR (h.state='running' AND ".ContactResearchClaim::deadlineSql('h').">?))", [$id, $binding['fingerprint'], time()]);
            if ($security === false) $security = $this->queueJob($id, 'security_txt', $binding, true, reuseCompleted: $hunterBinding !== null);
            $this->connection->executeStatement('UPDATE contact_work_item SET allow_hunter=?,
                hunter_job_id=CASE WHEN security_job_id=? THEN hunter_job_id ELSE NULL END, security_job_id=?
                WHERE finding_id=?', [(int) ($hunterBinding !== null), $security, $security, $id]);
            $this->clearWebGrant($id);
            if ($hunterBinding !== null) $this->queuePaidAfterMiss($security);
            return $security;
        });
    }

    public function enqueueWorklistHunter(Finding $finding, string $expectedDomain, string $expectedBinding, bool $requireSecurityResult = true): string
    {
        $this->requireWorklist();
        return $this->connection->transactional(function () use ($finding, $expectedDomain, $expectedBinding, $requireSecurityResult): string {
            $id = $finding->getId();
            $this->lockWorklistItem($id);
            $binding = $this->validateHunterGrant($finding, $expectedDomain, $expectedBinding);
            $this->clearWebGrant($id);
            if (!$requireSecurityResult) {
                $hunter = $this->queueJob($id, 'hunter', $binding, true);
                $this->connection->update('contact_work_item', ['hunter_job_id'=>$hunter, 'allow_hunter'=>1], ['finding_id'=>$id]);
                return $hunter;
            }
            // Include security.txt results from before the queue existed. Those did not carry
            // a fingerprint, so require a source on the displayed host before adopting one.
            $latest = $this->connection->fetchAssociative("SELECT j.id, j.case_binding, j.hostname, j.state, d.result, j.created_at AS stamp
                FROM contact_research_job j LEFT JOIN contact_discovery d ON d.id=j.id
                WHERE j.finding_id=:finding AND j.provider='security_txt'
                UNION ALL SELECT d.id, NULL, NULL, 'completed', d.result, d.fetched_at FROM contact_discovery d
                WHERE d.finding_id=:finding AND d.provider='security_txt' AND NOT EXISTS (SELECT 1 FROM contact_research_job j WHERE j.id=d.id)
                ORDER BY stamp DESC, id DESC LIMIT 1", ['finding'=>$id]);
            $result = json_decode($latest['result'] ?? 'null', true, 32, JSON_THROW_ON_ERROR);
            $caseBinding = $latest['case_binding'] ?? $result['case_binding'] ?? null;
            $current = $caseBinding === null
                ? in_array($result['source'] ?? '', ['https://'.$expectedDomain.'/.well-known/security.txt', 'https://'.$expectedDomain.'/security.txt'], true)
                : $caseBinding === $expectedBinding && ($latest['hostname'] ?? $result['queried_domain'] ?? null) === $expectedDomain;
            if (!$current || !in_array($latest['state'] ?? '', ['failed','completed'], true)
                || ($result === null && $latest['state'] !== 'failed')
                || ($result !== null && !in_array($result['status'] ?? '', ['not_found','error','invalid','expired'], true))) {
                throw new \DomainException('Für diese Domain muss zuerst eine security.txt-Recherche ohne gültigen Kontakt vorliegen.');
            }
            $hunter = $this->queueJob($id, 'hunter', $binding, true);
            $this->connection->update('contact_work_item', ['security_job_id'=>$latest['id'], 'hunter_job_id'=>$hunter, 'allow_hunter'=>1], ['finding_id'=>$id]);
            return $hunter;
        });
    }

    public function enqueueWorklistWeb(Finding $finding, string $expectedDomain, string $expectedBinding, bool $afterSecurityTxt, string $shownRevision): string
    {
        $this->requireWorklist();
        return $this->connection->transactional(function () use ($finding, $expectedDomain, $expectedBinding, $afterSecurityTxt, $shownRevision): string {
            $id = $finding->getId();
            $this->lockWorklistItem($id);
            $worker = StageMcpRoutes::researchJob(['web_revision'=>$shownRevision]);
            if ($worker && ($afterSecurityTxt || $this->mcpRoutes?->researchRevision() !== $shownRevision)) {
                throw new \DomainException(ContactResearchError::WEB_ROUTE_CHANGED);
            }
            $binding = $worker ? $this->discovery->workerWebBinding($finding, $expectedDomain)
                : $this->discovery->validateRequest($finding, 'ai_web', [
                    'expected_domain'=>$expectedDomain, 'consent'=>'1', 'web_revision'=>$shownRevision,
                ]);
            if (!hash_equals($binding['fingerprint'], $expectedBinding)) {
                throw new \InvalidArgumentException('Fall oder Domain wurden geändert. Bitte lade die Seite neu.');
            }
            if (!$afterSecurityTxt) {
                $web = $this->queueJob($id, 'ai_web', $binding, true, $shownRevision);
                $this->connection->update('contact_work_item', ['allow_hunter'=>0, 'web_security_job_id'=>null,
                    'web_job_id'=>$web, 'web_revision'=>$shownRevision], ['finding_id'=>$id]);
                return $web;
            }
            // Preserve the parent while its paid child is queued/running on the same grant.
            $security = $this->connection->fetchOne("SELECT c.web_security_job_id FROM contact_work_item c
                JOIN contact_research_job j ON j.id=c.web_job_id WHERE c.finding_id=? AND c.web_revision=?
                AND j.case_binding=? AND c.web_security_job_id IS NOT NULL
                    AND (j.state='queued' OR (j.state='running' AND ".ContactResearchClaim::deadlineSql('j').">?))",
                [$id, $shownRevision, $expectedBinding, time()]);
            if ($security === false) $security = $this->queueJob($id, 'security_txt', array_replace($binding, ['explicit'=>false]), true, reuseCompleted: true);
            $this->connection->executeStatement('UPDATE contact_work_item SET allow_hunter=0, security_job_id=?,
                web_job_id=CASE WHEN web_security_job_id=? AND web_revision=? THEN web_job_id ELSE NULL END,
                web_security_job_id=?, web_revision=? WHERE finding_id=?', [$security, $security, $shownRevision, $security, $shownRevision, $id]);
            $this->queuePaidAfterMiss($security, 'ai_web');
            return $security;
        });
    }

    public function activeForRequest(string $id): bool
    {
        // A fallback request can adopt a completed security.txt miss. Only
        // report acceptance if the parent or a child linked to it is active.
        $web = ContactDiscoveryService::explicitLookupAvailable($this->connection, 'ai_web')
            ? ' OR (j.id=c.web_job_id AND c.web_security_job_id=:id)' : '';
        return (bool) $this->connection->fetchOne(
            "SELECT 1 FROM contact_research_job j
                LEFT JOIN contact_work_item c ON c.finding_id=j.finding_id AND c.security_job_id=:id
                WHERE (j.id=:id OR (j.id=c.hunter_job_id AND c.allow_hunter=1)$web)
                    AND (j.state='queued' OR (j.state='running' AND ".ContactResearchClaim::deadlineSql('j').">:now)) LIMIT 1",
            ['id' => $id, 'now' => time()],
        );
    }

    private function clearWebGrant(string $id): void
    {
        if (ContactDiscoveryService::explicitLookupAvailable($this->connection, 'ai_web')) {
            $this->connection->update('contact_work_item', ['web_job_id'=>null, 'web_security_job_id'=>null, 'web_revision'=>null], ['finding_id'=>$id]);
        }
    }

    private function requireWorklist(): void
    {
        if (!$this->worklistAvailable()) throw new \LogicException('Bitte zuerst die Datenbankmigration für die Kontaktbearbeitung ausführen.');
    }

    private function lockWorklistItem(string $id): void
    {
        $this->connection->executeStatement('UPDATE contact_work_item SET added_at=added_at WHERE finding_id=?', [$id]);
        if (!ContactWorklist::researchAllowed($this->connection, $id)) {
            throw new \DomainException('Dieser Fall ist für die Kontaktrecherche nicht verfügbar.');
        }
    }

    private function validateHunterGrant(Finding $finding, string $expectedDomain, string $expectedBinding): array
    {
        $binding = $this->discovery->validateRequest($finding, 'hunter', ['expected_domain'=>$expectedDomain, 'consent'=>'1']);
        if (!hash_equals($binding['fingerprint'], $expectedBinding)) {
            throw new \InvalidArgumentException('Fall oder Domain wurden geändert. Bitte lade die Seite neu.');
        }
        return $binding;
    }

    /** Called under the writer lock, including when adopting a recent result from the case page. */
    private function queueJob(string $finding, string $provider, array $binding, bool $worklistOnly = false, ?string $webRevision = null, bool $reuseCompleted = false): string
    {
        $revisionFilter = $webRevision !== null ? ' AND web_revision=:revision' : '';
        $params = ['finding' => $finding, 'provider' => $provider, 'binding' => $binding['fingerprint']]
            + ($webRevision !== null ? ['revision' => $webRevision] : []);
        $scope = 'finding_id=:finding AND provider=:provider AND case_binding=:binding'.$revisionFilter;
        $existing = $this->connection->fetchAssociative(
            "SELECT * FROM contact_research_job WHERE $scope AND (state='queued' OR (state='running' AND ".ContactResearchClaim::deadlineSql().">:now))
                ORDER BY rowid DESC LIMIT 1",
            $params + ['now' => time()],
        );
        if ($existing) {
            // An explicit manual request remains valid if the list membership is later withdrawn.
            if (!$worklistOnly && ($existing['worklist_only'] ?? false)) {
                $this->connection->update('contact_research_job', ['worklist_only' => 0], ['id' => $existing['id']]);
            }
            return $existing['id'];
        }
        $recent = $this->connection->fetchAssociative(
            "SELECT id, state, created_at FROM contact_research_job WHERE $scope AND created_at>:since ORDER BY rowid DESC LIMIT 1",
            $params + ['since' => self::time('-1 minute')],
        );
        if ($recent) {
            if ($reuseCompleted && $recent['state'] === 'completed') return $recent['id'];
            throw new ContactResearchCooldown(self::retryAt($recent['created_at']));
        }
        $id = Uuid::v7()->toRfc4122();
        $this->connection->insert('contact_research_job', [
            'id' => $id, 'finding_id' => $finding, 'provider' => $provider,
            'hostname' => $binding['domain'], 'case_binding' => $binding['fingerprint'],
            'consent' => (int) $binding['explicit'], 'state' => 'queued', 'created_at' => self::time(),
        ] + ($worklistOnly ? ['worklist_only' => 1] : []) + ($webRevision !== null ? ['web_revision'=>$webRevision] : []));
        return $id;
    }

    private function queuePaidAfterMiss(string $security, string $provider = 'hunter'): void
    {
        $web = $provider === 'ai_web';
        $permission = $web ? 'c.web_security_job_id=j.id AND c.web_revision IS NOT NULL AND c.web_job_id IS NULL' : 'c.allow_hunter=1 AND c.hunter_job_id IS NULL';
        $revision = $web ? 'c.web_revision' : 'NULL';
        $source = $this->connection->fetchAssociative("SELECT $revision AS revision, j.finding_id, j.hostname AS queried_domain, j.case_binding
            FROM contact_research_job j JOIN contact_work_item c ON c.finding_id=j.finding_id AND c.security_job_id=j.id
            JOIN contact_discovery d ON d.id=j.id AND d.provider=j.provider AND d.finding_id=j.finding_id
            WHERE j.id=? AND j.provider='security_txt' AND j.state='completed' AND $permission
            AND json_extract(d.result,'$.status')='not_found' AND json_extract(d.result,'$.case_binding')=j.case_binding
            AND json_extract(d.result,'$.queried_domain')=j.hostname", [$security]);
        if (!$source || !ContactWorklist::researchAllowed($this->connection, $source['finding_id'])) return;
        $finding = $this->findings->find($source['finding_id']);
        if (!$finding instanceof Finding || !ContactDiscoveryService::bindingCurrent($this->connection, $finding, $source)) return;
        try {
            $child = $this->queueJob($source['finding_id'], $provider, [
                'domain' => $source['queried_domain'], 'fingerprint' => $source['case_binding'], 'explicit' => true,
            ], true, $source['revision'], reuseCompleted: true);
        } catch (ContactResearchCooldown) {
            // A recent failure must not roll back the completed security.txt job.
            return;
        }
        $this->connection->update('contact_work_item', [($web ? 'web_job_id' : 'hunter_job_id') => $child], ['finding_id' => $source['finding_id']]);
    }

    public function history(Finding $finding): array
    {
        if (!$this->available()) return [];

        $rows = $this->connection->fetchAllAssociative(
            "SELECT j.id, j.provider, j.hostname, j.state, ".ContactResearchClaim::deadlineSql('j')." AS deadline, j.created_at, j.error, d.result
             FROM contact_research_job j LEFT JOIN contact_discovery d ON d.id=j.id
             WHERE j.finding_id = ? ORDER BY j.created_at DESC, j.rowid DESC LIMIT 10",
            [$finding->getId()],
        );
        foreach ($rows as &$row) {
            if ($row['state'] === 'running' && $row['deadline'] <= time()) {
                $row['state'] = 'failed';
                $row['error'] = ContactResearchError::LEASE;
            } elseif ($row['state'] === 'failed') {
                $row['error'] = self::failureReason($row['error'], json_decode($row['result'] ?? '[]', true, 32, JSON_THROW_ON_ERROR));
            }
            if ($row['state'] === 'failed' && $row['created_at'] > self::time('-1 minute')) {
                $row['retry_at'] = self::retryAt($row['created_at']);
            }
            unset($row['result'], $row['deadline']);
        }
        return $rows;
    }

    public static function failureReason(?string $stored, array $outcome): string
    {
        $safe = $stored === ContactResearchError::GENERIC ? null : ContactResearchError::safe($stored);
        return $safe ?? ContactResearchError::fromOutcome($outcome) ?? ContactResearchError::GENERIC;
    }

    public function pending(): bool
    {
        if (!$this->available()) return false;
        $revision = $this->mcpRoutes?->researchRevision();
        $queued = $revision === null ? "j.state='queued'" : "(j.state='queued' AND (j.web_revision IS NOT :revision OR NOT ".self::WEB_GRANT.'))';
        return (bool) $this->connection->fetchOne(
            "SELECT 1 FROM contact_research_job j WHERE $queued
                OR (j.state='running' AND ".ContactResearchClaim::deadlineSql('j')."<=:now) LIMIT 1",
            ['now'=>time()] + ($revision === null ? [] : ['revision'=>$revision]),
        );
    }

    public function workerCase(array $job): ?Finding
    {
        if ($job['provider'] !== 'ai_web' || !StageMcpRoutes::researchJob($job)
            || $this->mcpRoutes?->researchRevision() !== $job['web_revision']
            || ($stage = DisclosureStageQueue::stageForJob($this->connection, $job['id'], 'ai_web')) === null
            || (int)$stage['stage'] !== 1 || $stage['state'] !== 'running'
            || DisclosureStageQueue::dispatchPaused($this->connection, $job['id'], 'ai_web')) return null;
        $finding = $this->findings->find($job['finding_id']);
        if (!$finding instanceof Finding) return null;
        try {
            $this->discovery->assertWorkerWebCurrent($finding, $job);
        } catch (\DomainException|ContactResearchInterrupted) {
            return null;
        }
        return $finding;
    }

    /** Called under the MCP lease transaction after public source verification. */
    public function finishWorkerWeb(array $job, array $outcome): void
    {
        if ($this->workerCase($job) === null) throw new \DomainException('Research binding changed.');
        $outcome = ContactResearchError::sanitizeOutcome($outcome) + [
            'queried_domain'=>$job['hostname'], 'case_binding'=>$job['case_binding'],
        ];
        $this->publish($job, $outcome);
        $this->connection->update('contact_research_job', ['state'=>'completed', 'error'=>null], ['id'=>$job['id'], 'state'=>'queued']);
    }

    /** Serialize official web work with internal lookups for the same registrable domain. */
    public function runningDomains(int $now): array
    {
        $leased = $this->mcpRoutes?->available()
            ? " UNION SELECT j.hostname FROM contact_research_job j JOIN mcp_job_lease l ON l.job_id=j.id
                WHERE l.kind='research' AND l.expires_at>".(int)$now : '';
        $running = [];
        foreach ($this->connection->fetchFirstColumn("SELECT DISTINCT hostname FROM contact_research_job WHERE state='running'".$leased) as $host) {
            $running[RegistrableDomain::forHost($host) ?? $host] = true;
        }
        return $running;
    }

    public function once(?string $workerId = null): ?array
    {
        if (!$this->available()) return null;

        $expired = $this->connection->fetchAssociative(
            "SELECT * FROM contact_research_job WHERE state = 'running' AND ".ContactResearchClaim::deadlineSql()." <= ? ORDER BY lease_until LIMIT 1",
            [time()],
        );
        if ($expired) {
            $finished = $this->finish(new ContactResearchClaim($this->connection, $expired), expired: true);
            if ($finished !== null) return $finished;
        }

        // A timed-out claim is terminal. In particular, a paid lookup is never dispatched again under the same job.
        $job = $this->connection->transactional(function () use ($workerId): array|false {
            $this->connection->executeStatement('UPDATE contact_research_job SET state=state WHERE 0');
            // Keep results and grants bound to their finding while serializing dispatch by domain.
            $now = time();
            $running = $this->runningDomains($now);
            $revision = $this->mcpRoutes?->researchRevision();
            $grant = $revision === null ? '0' : self::WEB_GRANT;
            foreach ($this->connection->iterateAssociative("SELECT j.id,j.provider,j.hostname,j.web_revision,$grant AS web_granted
                FROM contact_research_job j WHERE j.state='queued' ORDER BY j.created_at,j.rowid") as $queued) {
                if (StageMcpRoutes::researchJob($queued)) {
                    if ($queued['web_revision'] !== $revision || !$queued['web_granted']) {
                        $this->connection->update('contact_research_job', [
                            'state'=>'failed',
                            'error'=>$queued['web_revision'] !== $revision ? ContactResearchError::WEB_ROUTE_CHANGED : ContactResearchError::GENERIC,
                        ], ['id'=>$queued['id']]);
                    }
                    continue;
                }
                $host = $queued['hostname'];
                if (isset($running[RegistrableDomain::forHost($host) ?? $host])) continue;
                if (DisclosureStageQueue::dispatchPaused($this->connection, $queued['id'], $queued['provider'])) continue;
                return $this->connection->fetchAssociative("UPDATE contact_research_job
                    SET state='running', lease_until=?, claimed_at=?, claim_token=?, claimed_by=? WHERE id=? RETURNING *",
                    [$now + self::LEASE_SECONDS, $now, Uuid::v7()->toRfc4122(), $workerId, $queued['id']]);
            }
            return false;
        });
        if (!$job) return null;

        $claim = new ContactResearchClaim($this->connection, $job, $this->failures);
        $finding = null;
        $outcome = null;
        $error = ContactResearchError::GENERIC;
        $reason = null;
        try {
            $finding = $this->findings->find($job['finding_id']);
            if (!$finding instanceof Finding) throw new ContactResearchInterrupted(ContactResearchInterrupted::JOB_STATE_CHANGED, 'Fall nicht gefunden.');
            $outcome = $this->discovery->discoverQueued($finding, $claim);
        } catch (ContactResearchInterrupted $interruption) {
            $error = $interruption->getMessage();
            $reason = $interruption->reason;
        } catch (\Throwable $exception) {
            $expected = $exception instanceof \LogicException ? ContactResearchError::safe($exception->getMessage()) : null;
            $error = $expected ?? $this->failures?->record('Contact research', $exception) ?? $error;
        }

        return $this->finish($claim, $finding, $outcome, $error, $reason);
    }

    private function finish(ContactResearchClaim $claim, ?Finding $finding = null, ?array $outcome = null,
        string $error = ContactResearchError::LEASE, ?string $reason = null, bool $expired = false): ?array
    {
        $id = $claim->job['id'];
        return $this->connection->transactional(function () use ($id, $claim, $finding, $outcome, $error, $reason, $expired): ?array {
            $this->connection->executeStatement('UPDATE contact_research_job SET state=state WHERE 0');
            $current = $claim->current();
            $ownershipFailure = $claim->ownershipFailure($current);
            if ($ownershipFailure !== null) {
                if ($current && !$expired && ($outcome !== null || $reason !== null || $claim->hasProviderResult)) {
                    $this->connection->executeStatement("UPDATE contact_research_job
                        SET interruption=json_set(COALESCE(interruption,'{}'), '$.discarded_claim', json(?)) WHERE id=?", [
                        $claim->detail($ownershipFailure), $id,
                    ]);
                }
                return null;
            }

            if ($expired) {
                if (ContactResearchClaim::resultDeadline($current) > time()) return null;
                $reason = $this->expiryReason($current);
            } elseif ($outcome === null && $reason === null && $current['lease_until'] <= time() && $error === ContactResearchError::GENERIC) {
                $reason = ContactResearchInterrupted::LEASE_EXPIRED;
                $error = ContactResearchError::LEASE;
            }
            $confirmedResult = $current['provider'] === 'security_txt' && $claim->hasProviderResult
                && $outcome !== null && ContactRouteService::suggestionCurrent($outcome);
            $recovered = null;
            if (ContactResearchClaim::resultDeadline($current) <= time() && $current['claim_token'] !== null) {
                $recovered = $this->discovery->recoverQueuedResult($current);
                if ($recovered !== null) {
                    $finding ??= $this->findings->find($current['finding_id']);
                    if ($finding instanceof Finding) {
                        $outcome = $recovered;
                        $claim->hasProviderResult = $confirmedResult = true;
                    }
                }
            }
            if ($outcome !== null && $finding !== null) {
                try {
                    $this->discovery->assertQueuedCurrent($finding, $claim, in_array($outcome['status'], ['found', 'not_found'], true), $confirmedResult);
                    $this->publish($current, $outcome);
                } catch (ContactResearchInterrupted $interruption) {
                    $error = $interruption->getMessage();
                    $reason = $interruption->reason;
                    $outcome = null;
                } catch (\Doctrine\DBAL\Exception $exception) {
                    // A settled result can be published by a later reaper if this transaction rolls back.
                    if ($recovered !== null) throw $exception;
                    $error = $this->failures?->record('Publish contact research result', $exception) ?? ContactResearchError::GENERIC;
                    $outcome = null;
                }
            }
            if ($outcome === null) {
                $stored = $this->connection->fetchOne('SELECT result FROM contact_discovery WHERE id=? AND finding_id=? AND provider=?',
                    [$id, $current['finding_id'], $current['provider']]);
                $stored = $stored === false ? [] : json_decode($stored, true, 32, JSON_THROW_ON_ERROR);
                if ($expired) $claim->hasProviderResult = $this->hasStoredProviderResult($current, $stored);
                // Legacy workers could publish the result and leave the job running before exiting.
                $outcome = $current['claim_token'] === null || ($stored['status'] ?? null) === 'pending' ? $stored : [];
            }
            $status = $outcome['status'] ?? '';
            $state = in_array($status, ['found', 'not_found'], true) ? 'completed' : 'failed';
            if ($status === 'pending') {
                $outcome['status'] = 'error';
                $outcome['warnings'][] = $error;
                $this->connection->update('contact_discovery', [
                    'result' => json_encode(ContactResearchError::sanitizeOutcome($outcome), JSON_THROW_ON_ERROR),
                ], ['id' => $id]);
            }
            $this->connection->update('contact_research_job', [
                'state' => $state, 'lease_until' => null,
                'error' => $state === 'failed' ? (WorkerFailure::reference($error) !== null ? $error
                    : (ContactResearchError::fromOutcome($outcome) ?? $error)) : null,
            ], ['id' => $id]);
            if ($state === 'failed' && $reason !== null) {
                $this->connection->executeStatement("UPDATE contact_research_job
                    SET interruption=json_set(COALESCE(interruption,'{}'), '$.failure', json(?)) WHERE id=?", [
                    $claim->detail($reason), $id,
                ]);
            }
            if ($status === 'not_found' && $this->worklistAvailable()) {
                $this->queuePaidAfterMiss($id);
                if (ContactDiscoveryService::explicitLookupAvailable($this->connection, 'ai_web')) $this->queuePaidAfterMiss($id, 'ai_web');
            }
            return ['job' => $id, 'state' => $state];
        });
    }

    private function publish(array $job, array $outcome): void
    {
        if (!$this->connection->executeStatement("INSERT INTO contact_discovery (id,finding_id,provider,result,fetched_at)
            VALUES (:id,:finding,:provider,:result,:now) ON CONFLICT(id) DO UPDATE SET result=excluded.result
            WHERE contact_discovery.finding_id=excluded.finding_id AND contact_discovery.provider=excluded.provider
                AND json_extract(contact_discovery.result,'$.status')='pending'", [
            'id'=>$job['id'], 'finding'=>$job['finding_id'], 'provider'=>$job['provider'],
            'result'=>json_encode($outcome, JSON_THROW_ON_ERROR), 'now'=>self::time(),
        ])) throw new ContactResearchInterrupted(ContactResearchInterrupted::JOB_STATE_CHANGED);
    }

    private function expiryReason(array $job): string
    {
        if ($job['claimed_by'] !== null && $job['claimed_at'] !== null) {
            $signal = (new WorkerHeartbeatService($this->connection))->read(WorkerHeartbeatService::REPORT, $job['claimed_by']);
            if ($signal['startedAt']?->getTimestamp() > $job['claimed_at']) return ContactResearchInterrupted::WORKER_RESTART;
        }
        return ContactResearchInterrupted::LEASE_EXPIRED;
    }

    private function hasStoredProviderResult(array $job, array $outcome): bool
    {
        if (in_array($outcome['status'] ?? null, ['found', 'not_found'], true)) return true;
        $lookup = $outcome['metadata']['lookup_id'] ?? null;
        $provider = $job['provider'];
        if (!is_string($lookup) || !in_array($provider, ['ai_web', 'hunter'], true)
            || !ContactDiscoveryService::explicitLookupAvailable($this->connection, $provider)) return false;

        return (bool) $this->connection->fetchOne('SELECT 1 FROM '.ContactDiscoveryService::ledger($provider)
            ." WHERE id=? AND domain=? AND state='completed' AND json_extract(result,'$.status') IN ('found', 'not_found')",
            [$lookup, $job['hostname']]);
    }

    private static function time(string $relative = 'now'): string
    {
        return (new \DateTimeImmutable($relative))->format('Y-m-d H:i:s');
    }

    private static function retryAt(string $createdAt): \DateTimeImmutable
    {
        return (new \DateTimeImmutable($createdAt))->modify('+1 minute');
    }
}
