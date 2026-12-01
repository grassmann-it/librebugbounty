<?php
namespace App\Service;

use App\Entity\Finding;
use App\Value\RegistrableDomain;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\Uid\Uuid;

final class ContactDiscoveryService
{
    private array $providers = [];
    public function __construct(private readonly Connection $connection, private readonly FindingWorkPolicy $policy,
        #[AutowireIterator('app.contact_discovery_provider')] iterable $providers, private readonly ?WorkerFailure $failures = null,
        private readonly ?DisclosureBudget $budgets = null)
    {
        foreach ($providers as $provider) {
            if (!$provider instanceof ContactDiscoveryProviderInterface || !preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $provider->id()) || isset($this->providers[$provider->id()])) throw new \LogicException('Invalid or duplicate contact provider.');
            $this->providers[$provider->id()] = $provider;
        }
    }
    public function discoverPlatform(string $domain): array
    {
        return ContactResearchError::sanitizeOutcome($this->providers['security_txt']->discover($domain)->toArray());
    }

    public function providers(): array { return array_map(static fn ($provider) => $provider->label(), $this->providers); }
    public function providerOptions(Finding $finding): array
    {
        $options = [];
        $recovery = new ContactLookupRecovery($this->connection);
        foreach ($this->providers as $id => $provider) {
            $options[$id] = ['configured' => !$provider instanceof ExplicitContactDiscoveryProviderInterface || $provider->configured(),
                'requiresConsent' => $provider instanceof ExplicitContactDiscoveryProviderInterface];
            if ($provider instanceof ExplicitContactDiscoveryProviderInterface) {
                $ledger = self::ledger($id);
                $available = self::explicitLookupAvailable($this->connection, $id);
                if ($provider instanceof OpenAiWebContactProvider) $options[$id] += $provider->publicSettings();
                $rows = $available ? $this->connection->fetchAllAssociative('SELECT id, state, result, reserved_credits, fetched_at FROM '.$ledger.' WHERE domain=?', [strtolower(rtrim($finding->getDomain()->getHostname(), '.'))]) : [];
                $reserved = 0; $blocked = false; $cached = false; $unsettled = [];
                foreach ($rows as $row) {
                    $reserved += (int) $row['reserved_credits'];
                    if (in_array($row['state'], ['pending', 'unknown'], true)) {
                        $blocked = true;
                        $unsettled[] = ['id' => $row['id'], 'status' => $recovery->status($row, $id)];
                    }
                    $result = json_decode($row['result'], true, 32, JSON_THROW_ON_ERROR);
                    $cached = $cached || self::cacheCurrent($row, $result, $options[$id]['revision'] ?? null);
                }
                $options[$id] += ['available' => $available, 'reserved' => $reserved, 'limit' => 4, 'blocked' => $blocked, 'cached' => $cached];
                $options[$id]['unsettled'] = $unsettled;
            }
        }
        return $options;
    }
    public function history(Finding $finding): array
    {
        if (!FindingWorkPolicy::available($this->connection)) return [];
        $queued = ContactResearchQueue::isAvailable($this->connection);
        $jobFields = $queued ? ', j.state AS job_state, j.error AS job_error' : '';
        $join = $queued ? ' LEFT JOIN contact_research_job j ON j.id=d.id' : '';
        $rows = $this->connection->fetchAllAssociative('SELECT d.id, d.provider, d.result, d.fetched_at'.$jobFields
            .' FROM contact_discovery d'.$join.' WHERE d.finding_id = ? ORDER BY d.fetched_at DESC, d.rowid DESC LIMIT 10', [$finding->getId()]);
        foreach ($rows as &$row) {
            $row['result'] = ContactResearchError::sanitizeOutcome(json_decode($row['result'], true, 32, JSON_THROW_ON_ERROR));
            if (($row['job_state'] ?? null) === 'failed' && ($row['result']['status'] ?? null) === 'pending') {
                // Jobs from older workers can have a pending case record after failure.
                $row['result']['status'] = 'error';
                $row['result']['warnings'] = [ContactResearchQueue::failureReason($row['job_error'], $row['result'])];
            }
            unset($row['job_state'], $row['job_error']);
            if (isset($row['result']['case_binding']) && !self::bindingCurrent($this->connection, $finding, $row['result'])) {
                $row['result']['status'] = 'expired';
                $row['result']['warnings'][] = 'Fall oder Domain haben sich seit der Kontaktrecherche geändert. Die Vorschläge sind nicht mehr aktuell.';
            }
        }
        return $rows;
    }
    public function discover(Finding $finding, string $providerId, array $input = []): void
    {
        $this->policy->assertDiscoveryAllowed($finding);
        $provider = $this->providers[$providerId] ?? throw new \InvalidArgumentException('Unbekannter Kontaktanbieter.');
        if ($provider instanceof ExplicitContactDiscoveryProviderInterface) {
            $this->discoverExplicit($finding, $provider, $input);
            return;
        }
        $id = Uuid::v7()->toRfc4122();
        $pending = ['status' => 'pending', 'source' => '', 'contacts' => [], 'policies' => [], 'languages' => [], 'expires' => null, 'warnings' => []];
        // A single write statement coalesces concurrent requests without a
        // read-then-write transaction upgrade in SQLite.
        $inserted = $this->connection->executeStatement(
            'INSERT INTO contact_discovery (id, finding_id, provider, result, fetched_at) '
            .'SELECT :id, :finding, :provider, :result, :now WHERE NOT EXISTS ('
            .'SELECT 1 FROM contact_discovery WHERE finding_id = :finding AND provider = :provider AND fetched_at >= :since)',
            ['id' => $id, 'finding' => $finding->getId(), 'provider' => $providerId,
                'result' => json_encode($pending, JSON_THROW_ON_ERROR),
                'now' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
                'since' => (new \DateTimeImmutable('-1 minute'))->format('Y-m-d H:i:s')],
        );
        if ($inserted === 0) return;
        try {
            $this->policy->assertDiscoveryAllowed($finding);
            $result = $provider->discover($finding->getDomain()->getHostname())->toArray();
        } catch (\Throwable) {
            $result = ['status' => 'error', 'source' => '', 'contacts' => [], 'policies' => [], 'languages' => [], 'expires' => null, 'warnings' => ['Kontaktdaten konnten nicht abgerufen werden.']];
        }
        $this->connection->update('contact_discovery', ['result' => json_encode(ContactResearchError::sanitizeOutcome($result), JSON_THROW_ON_ERROR)], ['id' => $id]);
    }

    public static function explicitLookupAvailable(Connection $connection, string $provider = 'hunter'): bool
    {
        return (bool) $connection->fetchOne("SELECT 1 FROM sqlite_master WHERE type='table' AND name=?", [self::ledger($provider)]);
    }

    private static function cacheCurrent(array $row, array $result, ?string $revision): bool
    {
        if ($row['state'] !== 'completed' || !in_array($result['status'] ?? '', ['found','not_found'], true)
            || !is_string($result['expires'] ?? null) || ($revision !== null && ($result['metadata']['web_revision'] ?? null) !== $revision)) return false;
        try { return new \DateTimeImmutable($result['expires']) > new \DateTimeImmutable(); }
        catch (\Exception) { return false; }
    }

    public static function ledger(string $provider): string
    {
        return match ($provider) {
            'hunter' => 'hunter_domain_lookup',
            'ai_web' => 'ai_web_domain_lookup',
            default => throw new \InvalidArgumentException('Unbekannter Kontaktanbieter.'),
        };
    }

    public function validateRequest(Finding $finding, string $providerId, array $input): array
    {
        $this->policy->assertDiscoveryAllowed($finding);
        $provider = $this->providers[$providerId] ?? throw new \InvalidArgumentException('Unbekannter Kontaktanbieter.');
        $binding = $provider instanceof ExplicitContactDiscoveryProviderInterface
            ? $this->explicitBinding($finding, $provider, $input)
            : self::bindingFor($this->connection, $finding);
        if (array_key_exists('expected_domain', $input) && $input['expected_domain'] !== $binding['domain']) {
            throw new \InvalidArgumentException('Fall oder Domain wurden geändert. Bitte lade die Seite neu.');
        }
        return $binding + ['explicit' => $provider instanceof ExplicitContactDiscoveryProviderInterface];
    }

    public function workerWebBinding(Finding $finding, string $domain): array
    {
        $this->policy->assertDiscoveryAllowed($finding);
        $binding = self::bindingFor($this->connection, $finding);
        if ($binding['domain'] !== $domain || !HunterContactProvider::publicHostname($domain)) {
            throw new \DomainException('Invalid research domain.');
        }
        return $binding + ['explicit'=>true];
    }

    public function assertWorkerWebCurrent(Finding $finding, array $job): void
    {
        if ($job['state'] !== 'queued' || !$job['consent'] || !$job['worklist_only']
            || !self::bindingCurrent($this->connection, $finding, [
                'queried_domain'=>$job['hostname'], 'case_binding'=>$job['case_binding'],
            ], allowPriorConfirmation: false)) throw new \DomainException('Research binding changed.');
        $this->assertResearchAllowed($finding);
        $this->assertWorklistGrant($finding, $job);
    }

    public function discoverQueued(Finding $finding, ContactResearchClaim $claim): ?array
    {
        $job = $claim->job;
        $providerId = $job['provider'];
        $this->assertQueuedCurrent($finding, $claim);
        $provider = $this->providers[$providerId] ?? throw new \InvalidArgumentException('Unbekannter Kontaktanbieter.');
        if ($provider instanceof ExplicitContactDiscoveryProviderInterface) {
            return $this->discoverExplicit($finding, $provider, [
                'expected_domain'=>$job['hostname'], 'consent'=>$job['consent'] ? '1' : '', 'web_revision'=>$job['web_revision'],
            ], $claim);
        }

        $domain = $job['hostname'];
        try {
            $result = ($provider instanceof SecurityTxtProvider
                ? $provider->discover($domain, $claim)
                : $provider->discover($domain))->toArray();
            $claim->hasProviderResult = true;
        } catch (ContactResearchInterrupted $interruption) {
            throw $interruption;
        } catch (\Throwable $error) {
            $result = ['status' => 'error', 'source' => '', 'contacts' => [], 'policies' => [], 'languages' => [],
                'expires' => null, 'warnings' => ['Kontaktdaten konnten nicht abgerufen werden.']];
            if ($this->failures !== null) $result['warnings'][] = $this->failures->record('Look up published contacts', $error);
        }
        return ContactResearchError::sanitizeOutcome($result) + ['queried_domain'=>$domain, 'case_binding'=>$job['case_binding']];
    }

    private function explicitBinding(Finding $finding, ExplicitContactDiscoveryProviderInterface $provider, array $input): array
    {
        if ($provider instanceof OpenAiWebContactProvider) {
            if (!$provider->configured()) throw new \InvalidArgumentException(ContactResearchError::WEB_ROUTE_MISSING);
            if (!is_string($input['web_revision'] ?? null) || !hash_equals($provider->publicSettings()['revision'], $input['web_revision'])) {
                throw new \InvalidArgumentException(ContactResearchError::WEB_ROUTE_CHANGED);
            }
        }
        if (!$provider->configured()) throw new \InvalidArgumentException('Hunter.io ist noch nicht auf dem Server konfiguriert.');
        if (!self::explicitLookupAvailable($this->connection, $provider->id())) throw new \InvalidArgumentException('Bitte zuerst die Datenbankmigration für die Kontaktrecherche ausführen.');
        $binding = self::bindingFor($this->connection, $finding);
        $domain = $binding['domain'];
        if (($input['consent'] ?? null) !== '1' || ($input['expected_domain'] ?? null) !== $domain) {
            throw new \InvalidArgumentException($provider instanceof OpenAiWebContactProvider ? 'Bestätige die angezeigte Domain und die möglichen Websuchkosten.' : 'Bestätige die angezeigte Domain und den möglichen Hunter-Creditverbrauch.');
        }
        if (!HunterContactProvider::publicHostname($domain)) throw new \InvalidArgumentException('Nur öffentliche DNS-Hostnamen werden abgefragt.');
        return $binding;
    }

    private function discoverExplicit(Finding $finding, ExplicitContactDiscoveryProviderInterface $provider, array $input, ?ContactResearchClaim $claim = null): ?array
    {
        $jobId = $claim?->job['id'];
        if ($provider->id() === 'ai_web' && $jobId === null) throw new \DomainException('Webrecherchen benötigen einen bestätigten Auftrag in der Kontaktliste.');
        $ledger = self::ledger($provider->id());
        $binding = $this->explicitBinding($finding, $provider, $input);
        $domain = $binding['domain'];
        $id = $jobId ?? Uuid::v7()->toRfc4122();
        $pending = ['status' => 'pending', 'source' => '', 'contacts' => [], 'policies' => [], 'languages' => [], 'expires' => null, 'warnings' => [],
            'metadata' => ['request_state' => 'pending']];
        $reservation = $this->connection->transactional(function () use ($finding, $provider, $binding, $domain, $id, $pending, $jobId, $claim, $input, $ledger): array {
            // The ledger is independent of cases: deleting a case cannot erase an
            // uncertain paid request, its cache or this application's budget usage.
            $this->connection->executeStatement('UPDATE '.$ledger.' SET fetched_at=fetched_at WHERE domain=?', [$domain]);
            if ($jobId !== null) {
                $this->assertQueuedCurrent($finding, $claim);
                if (DisclosureStageQueue::dispatchPaused($this->connection, $jobId, $provider->id())) {
                    $this->connection->update('contact_research_job', ['state'=>'queued','lease_until'=>null], ['id'=>$jobId,'state'=>'running']);
                    return ['blocked'=>true];
                }
            }
            $fresh = self::bindingFor($this->connection, $finding);
            if (!hash_equals($binding['fingerprint'], $fresh['fingerprint'])) throw new \InvalidArgumentException('Fall oder Domain wurden geändert. Bitte lade die Seite neu.');
            $this->policy->assertDiscoveryAllowed($finding);
            $stage = $provider->id() === 'ai_web' ? DisclosureStageQueue::stageForJob($this->connection, $jobId, 'ai_web') : null;
            $cacheThrough = $stage['web_cache_through'] ?? null;
            if ($cacheThrough === null && isset($stage['refreshed_web_lookup'])) {
                // Refreshes approved by an earlier version only recorded the previous job.
                $cacheThrough = $this->connection->fetchOne("SELECT json_extract(result,'$.metadata.lookup_id')
                    FROM contact_discovery WHERE id=? AND provider='ai_web'", [$stage['refreshed_web_lookup']]);
            }
            $rows = $this->connection->fetchAllAssociative('SELECT * FROM '.$ledger.' WHERE domain=? ORDER BY rowid DESC', [$domain]);
            $cached = null; $reserved = 0;
            $cacheAllowed = true;
            foreach ($rows as $row) {
                if ($row['id'] === $cacheThrough) $cacheAllowed = false;
                $reserved += (int) $row['reserved_credits'];
                if (in_array($row['state'], ['pending', 'unknown'], true)) throw new \InvalidArgumentException(ContactResearchError::BLOCKED);
                $result = json_decode($row['result'], true, 32, JSON_THROW_ON_ERROR);
                if ($cacheAllowed && $cached === null && self::cacheCurrent($row, $result, $provider->id() === 'ai_web' ? $input['web_revision'] : null)) {
                    unset($result['claim_fingerprint']);
                    $result['metadata']['cached_from'] = $row['id'];
                    $result['metadata']['origin_fetched_at'] = $row['fetched_at'];
                    $cached = ['lookup_id' => $row['id'], 'result' => $result, 'cached' => true];
                }
            }
            $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
            if ($cached === null) {
                if ($reserved >= 4) throw new \InvalidArgumentException('Das lokale Anfragelimit von vier reservierten Abfragen für diese Domain ist erreicht.');
                $lookupId = Uuid::v7()->toRfc4122();
                if ($provider instanceof OpenAiWebContactProvider && $this->budgets !== null) {
                    $route = $provider->publicSettings();
                    if (!hash_equals($route['revision'] ?? '', $input['web_revision'])) {
                        throw new \DomainException(ContactResearchError::WEB_ROUTE_CHANGED);
                    }
                    $reason = isset($stage['web_budget'])
                        && $route['reservation'] > $stage['web_budget'] - $this->budgets->caseWebSpent($finding->getId())
                        ? ($stage['web_retry'] ? 'budget_pending' : 'research_budget')
                        : $this->budgets->reserve($lookupId, $stage['budget'] ?? null, $route['provider'], $route['reservation']);
                    if ($reason !== null) {
                        if ($stage === null) throw new \DomainException(ContactResearchError::PROVIDER_BUDGET);
                        DisclosureStageQueue::pauseForBudget($this->connection, $stage, $reason);
                        $this->connection->update('contact_research_job', ['state'=>'queued','lease_until'=>null], ['id'=>$jobId,'state'=>'running']);
                        return ['blocked'=>true];
                    }
                    $pending['metadata']['reserved_microusd'] = $route['reservation'];
                }
                $this->connection->insert($ledger, ['id' => $lookupId, 'domain' => $domain, 'state' => 'pending',
                    'result' => json_encode($pending, JSON_THROW_ON_ERROR), 'reserved_credits' => 1, 'fetched_at' => $now]);
                $cached = ['lookup_id' => $lookupId, 'result' => $pending, 'cached' => false];
            }
            $result = $cached['result'];
            $result['queried_domain'] = $domain; $result['case_binding'] = $binding['fingerprint'];
            $result['metadata']['lookup_id'] = $cached['lookup_id'];
            if (!$cached['cached'] || $claim === null) {
                $this->connection->insert('contact_discovery', ['id' => $id, 'finding_id' => $finding->getId(), 'provider' => $provider->id(),
                    'result' => json_encode($result, JSON_THROW_ON_ERROR), 'fetched_at' => $now]);
            }
            return array_replace($cached, ['result'=>$result]);
        });
        if (!empty($reservation['blocked'])) return null;
        if ($reservation['cached']) {
            if ($claim !== null) $claim->hasProviderResult = true;
            return $reservation['result'];
        }
        $pending['queried_domain'] = $domain; $pending['case_binding'] = $binding['fingerprint'];
        try {
            if ($claim !== null) $this->assertQueuedCurrent($finding, $claim);
            else $this->policy->assertDiscoveryAllowed($finding);
            if (!self::bindingCurrent($this->connection, $finding, $pending)) {
                throw new \LogicException('Fall oder Domain wurden geändert. Es wurde keine Anbieterabfrage gestartet.');
            }
        } catch (\Throwable $exception) {
            if ($provider->id() === 'ai_web') $this->budgets?->settle($reservation['lookup_id'], 0);
            $pending['status'] = 'invalid'; $pending['metadata']['request_state'] = 'rejected';
            $pending['warnings'][] = ContactResearchError::safe($exception->getMessage())
                ?? $this->failures?->record('Validate contact research', $exception) ?? ContactResearchError::GENERIC;
            $rejected = $this->connection->update($ledger,
                ['state'=>'rejected', 'reserved_credits'=>0, 'result'=>json_encode($pending, JSON_THROW_ON_ERROR)],
                ['id'=>$reservation['lookup_id'], 'state'=>'pending']);
            if ($exception instanceof ContactResearchInterrupted) throw $exception;
            if ($rejected) {
                $pending['metadata']['lookup_id'] = $reservation['lookup_id'];
                if ($claim !== null) return $pending;
                $this->connection->update('contact_discovery', ['result'=>json_encode($pending, JSON_THROW_ON_ERROR)], ['id'=>$id]);
            }
            return null;
        }
        $interruption = null;
        try {
            if (!$this->connection->fetchOne(
                "SELECT 1 FROM ".$ledger." WHERE id=? AND state='pending' AND fetched_at>?",
                [$reservation['lookup_id'], ContactLookupRecovery::cutoff()],
            )) return null;
            if ($provider instanceof OpenAiWebContactProvider) {
                $result = $provider->discoverWithRevision($domain, $input['web_revision'], $claim)->toArray();
            } elseif ($provider instanceof HunterContactProvider) {
                $result = ContactResearchClaim::request($claim, HunterContactProvider::REQUEST_SECONDS, fn () => $provider->discover($domain))->toArray();
            } else {
                if ($claim !== null) $claim->requestDispatched = true;
                $result = $provider->discover($domain)->toArray();
            }
            if ($claim !== null) $claim->hasProviderResult = true;
        } catch (\Throwable $exception) {
            if ($exception instanceof ContactResearchInterrupted) $interruption = $exception;
            $result = $pending; $result['status'] = 'error'; $result['metadata']['request_state'] = 'unknown';
            $result['warnings'] = [$claim !== null && !$claim->requestDispatched ? ContactResearchError::GENERIC
                : 'Der Ausgang der Anbieterabfrage ist unklar. Es erfolgt keine automatische Wiederholung.'];
            if ($interruption === null && $this->failures !== null) $result['warnings'][] = $this->failures->record('Contact research provider', $exception);
        }
        if ($provider->id() === 'ai_web') {
            $result['metadata']['web_revision'] = $input['web_revision'];
            $result['metadata']['reserved_microusd'] = $reservation['result']['metadata']['reserved_microusd'] ?? null;
        }
        $undispatched = $claim !== null && !$claim->requestDispatched;
        if ($undispatched) $result['metadata']['request_state'] = 'rejected';
        $state = $result['metadata']['request_state'] ?? 'unknown';
        if (!in_array($state, ['completed', 'rejected', 'unknown'], true)) $state = 'unknown';
        if ($state === 'completed' && ($result['expires'] ?? null) === null) $result['expires'] = (new \DateTimeImmutable('+7 days'))->format(DATE_ATOM);
        $result = ContactResearchError::sanitizeOutcome($result);
        $lookupId = $reservation['lookup_id'];
        // Keep the claim proof in the ledger only. Case and cache results carry the lookup ID.
        $settled = $result;
        if ($state === 'completed' && $claim !== null) {
            $settled['claim_fingerprint'] = ContactResearchClaim::resultFingerprint($claim->job, $lookupId);
        }
        $encoded = json_encode($settled, JSON_THROW_ON_ERROR);
        $result['queried_domain'] = $domain; $result['case_binding'] = $binding['fingerprint'];
        $result['metadata']['lookup_id'] = $lookupId;
        // Commit the provider outcome before touching the case again. A retry can
        // publish a fresh cached result even if this case write fails.
        $recorded = $this->connection->transactional(function () use ($ledger, $lookupId, $state, $encoded, $provider, $result, $undispatched): bool {
            $changes = ['state'=>$state, 'result'=>$encoded] + ($undispatched ? ['reserved_credits'=>0] : []);
            if (!$this->connection->update($ledger, $changes, ['id'=>$lookupId, 'state'=>'pending'])) return false;
            if ($provider->id() === 'ai_web') $this->budgets?->settle($lookupId, $undispatched ? 0 : ($result['metadata']['cost_microusd'] ?? null));
            return true;
        });
        if ($interruption !== null) throw $interruption;
        if (!$recorded) return null;
        if ($claim !== null) return $result;

        $this->connection->transactional(function () use ($finding, $id, $result, $ledger, $lookupId, $state): void {
            // Manual recovery can settle an unknown outcome before case publication.
            if (!$this->connection->executeStatement("UPDATE ".$ledger." SET state=state WHERE id=? AND state=?", [$lookupId, $state])) return;
            try {
                $this->policy->assertDiscoveryAllowed($finding);
                if (!self::bindingCurrent($this->connection, $finding, $result)) throw new \LogicException('stale');
            } catch (\Throwable) {
                $result['status'] = 'expired';
                $result['warnings'][] = 'Fall oder Domain haben sich seit der Anbieterabfrage geändert. Die Vorschläge sind nicht mehr aktuell.';
            }
            $this->connection->update('contact_discovery', ['result'=>json_encode($result, JSON_THROW_ON_ERROR)], ['id'=>$id]);
        });
        return null;
    }

    /** Read under the queue's publication lock so the placeholder and ledger cannot change before commit. */
    public function recoverQueuedResult(array $job): ?array
    {
        $provider = $job['provider'];
        if (!in_array($provider, ['ai_web', 'hunter'], true) || !$job['consent']
            || !self::explicitLookupAvailable($this->connection, $provider)) return null;

        $stored = $this->connection->fetchOne('SELECT result FROM contact_discovery WHERE id=? AND finding_id=? AND provider=?',
            [$job['id'], $job['finding_id'], $provider]);
        if ($stored === false) return null;
        $pending = json_decode($stored, true, 32, JSON_THROW_ON_ERROR);
        $lookupId = $pending['metadata']['lookup_id'] ?? null;
        if (($pending['status'] ?? null) !== 'pending' || ($pending['metadata']['request_state'] ?? null) !== 'pending'
            || ($pending['queried_domain'] ?? null) !== $job['hostname'] || ($pending['case_binding'] ?? null) !== $job['case_binding']
            || !is_string($lookupId)) return null;

        $lookup = $this->connection->fetchAssociative('SELECT state,result FROM '.self::ledger($provider).' WHERE id=? AND domain=?',
            [$lookupId, $job['hostname']]);
        if (!$lookup) return null;
        $result = json_decode($lookup['result'], true, 32, JSON_THROW_ON_ERROR);
        if (!self::cacheCurrent($lookup, $result, $job['web_revision']) || ($result['metadata']['request_state'] ?? null) !== 'completed'
            || ($result['claim_fingerprint'] ?? null) !== ContactResearchClaim::resultFingerprint($job, $lookupId)) return null;

        unset($result['claim_fingerprint']);
        $result['queried_domain'] = $job['hostname'];
        $result['case_binding'] = $job['case_binding'];
        $result['metadata']['lookup_id'] = $lookupId;
        return $result;
    }

    public function assertQueuedCurrent(Finding $finding, ContactResearchClaim $claim, bool $allowLateResult = false, bool $confirmedResult = false): void
    {
        $job = $claim->assertOwned();
        $expected = $claim->job;
        foreach (['finding_id', 'provider', 'hostname', 'case_binding', 'web_revision', 'consent'] as $field) {
            if ($job[$field] !== $expected[$field]) throw new ContactResearchInterrupted(ContactResearchInterrupted::BINDING_MISMATCH);
        }
        $binding = ['queried_domain'=>$job['hostname'], 'case_binding'=>$job['case_binding']];
        if (!self::bindingCurrent($this->connection, $finding, $binding, allowPriorConfirmation: false)) {
            // A match through manual confirmation can only publish before lease expiry.
            if ((($allowLateResult || $confirmedResult) && $job['lease_until'] <= time()) || !self::bindingCurrent($this->connection, $finding, $binding)) {
                throw new ContactResearchInterrupted(ContactResearchInterrupted::BINDING_MISMATCH,
                    'Fall oder Domain wurden geändert. Bitte lade die Seite neu.');
            }
            $allowLateResult = false;
        }
        $this->assertResearchAllowed($finding);
        $provider = $job['provider'];
        if ($provider === 'ai_web') {
            if (!$job['worklist_only'] || !$job['web_revision']) throw new ContactResearchInterrupted(ContactResearchInterrupted::BINDING_MISMATCH);
            $web = $this->providers[$provider] ?? null;
            if ($web instanceof OpenAiWebContactProvider) {
                $revision = $web->publicSettings()['revision'] ?? null;
                if ($revision !== $job['web_revision']) {
                    throw new ContactResearchInterrupted(ContactResearchInterrupted::BINDING_MISMATCH,
                        $revision === null ? ContactResearchError::WEB_ROUTE_MISSING : ContactResearchError::WEB_ROUTE_CHANGED);
                }
            }
        }
        $this->assertWorklistGrant($finding, $job);
        if ($confirmedResult && ContactResearchClaim::resultDeadline($job) <= time()) {
            // This path only publishes completed work. A replacement can already have been queued.
            if ($job['claim_token'] === null || $job['lease_until'] === null
                || ContactResearchClaim::resultFingerprint($job) !== ContactResearchClaim::resultFingerprint($expected)
                || $this->connection->fetchOne('SELECT 1 FROM contact_research_job newer JOIN contact_research_job j
                    ON newer.finding_id=j.finding_id AND newer.provider=j.provider AND newer.rowid>j.rowid WHERE j.id=? LIMIT 1', [$job['id']])) {
                throw new ContactResearchInterrupted(ContactResearchInterrupted::JOB_STATE_CHANGED);
            }
            return;
        }
        $claim->assertLease($job, $allowLateResult);
    }

    private function assertResearchAllowed(Finding $finding): void
    {
        try {
            $this->policy->assertDiscoveryAllowed($finding);
        } catch (\LogicException $error) {
            throw new ContactResearchInterrupted(ContactResearchInterrupted::JOB_STATE_CHANGED,
                ContactResearchError::safe($error->getMessage()) ?? ContactResearchError::LEASE);
        }
    }

    private function assertWorklistGrant(Finding $finding, array $job): void
    {
        if ($job['worklist_only'] ?? false) {
            $provider = $job['provider'];
            $linked = match ($provider) {
                'ai_web' => 'web_job_id=? AND web_revision=?',
                'hunter' => 'hunter_job_id=? AND allow_hunter=1',
                default => 'security_job_id=?',
            };
            $args = [$finding->getId(), $job['id']];
            if ($provider === 'ai_web') $args[] = $job['web_revision'];
            if (!$this->connection->fetchOne('SELECT 1 FROM contact_work_item WHERE finding_id=? AND '.$linked, $args)) {
                throw new ContactResearchInterrupted(ContactResearchInterrupted::BINDING_MISMATCH, 'Dieser Fall ist für die Kontaktrecherche nicht verfügbar.');
            }
            if (!ContactWorklist::researchAllowed($this->connection, $finding->getId())) {
                throw new ContactResearchInterrupted(ContactResearchInterrupted::JOB_STATE_CHANGED, 'Dieser Fall ist für die Kontaktrecherche nicht verfügbar.');
            }
        }
    }

    private static function currentTime(): string
    {
        return (new \DateTimeImmutable())->format('Y-m-d H:i:s');
    }

    /** Local provenance only; none of these case fields are sent to Hunter. */
    public static function bindingFor(Connection $connection, Finding $finding): array
    {
        [$domain, $row, $revisions] = self::bindingSource($connection, $finding);
        return ['domain' => $domain, 'fingerprint' => self::fingerprint($row, $revisions)];
    }

    /**
     * Fingerprints this case had before a later manual confirmation of the same case
     * (status new→verified, manual assessment unset→confirmed). Nothing else may differ.
     *
     * @return list<string>
     */
    public static function bindingsBeforeConfirmation(Connection $connection, Finding $finding): array
    {
        [, $row, $revisions] = self::bindingSource($connection, $finding);
        $earlier = [];
        foreach ($row['status'] === 'verified' ? ['new', 'verified'] : [$row['status']] as $status) {
            foreach ($row['manual_assessment'] === 'confirmed' ? [null, 'confirmed'] : [$row['manual_assessment']] as $manual) {
                if ($status === $row['status'] && $manual === $row['manual_assessment']) continue;
                $before = $row; // keeps the column order of the stored fingerprint
                $before['status'] = $status;
                $before['manual_assessment'] = $manual;
                $earlier[] = self::fingerprint($before, $revisions);
            }
        }
        return $earlier;
    }

    private static function fingerprint(array $row, array $revisions): string
    {
        return hash('sha256', json_encode([$row, $revisions], JSON_THROW_ON_ERROR));
    }

    private static function bindingSource(Connection $connection, Finding $finding): array
    {
        $row = $connection->fetchAssociative('SELECT f.id, f.domain_id, f.url, f.poc_url, f.poc_revision, f.status, f.manual_assessment, f.discard_reason, d.hostname FROM finding f INNER JOIN domain d ON d.id=f.domain_id WHERE f.id=?', [$finding->getId()]);
        if (!$row || $row['domain_id'] !== $finding->getDomain()->getId() || strtolower(rtrim($row['hostname'], '.')) !== strtolower(rtrim($finding->getDomain()->getHostname(), '.'))) {
            throw new \InvalidArgumentException('Fall oder Domain wurden geändert. Bitte lade die Seite neu.');
        }
        if ($row['manual_assessment'] === 'discarded' || in_array($row['status'], ['duplicate', 'discarded'], true)) throw new \InvalidArgumentException('Kontaktermittlung ist für diesen Fall gesperrt.');
        $domain = strtolower(rtrim($row['hostname'], '.'));
        return [$domain, $row, (new FollowUpService($connection))->state($finding)['revisions']];
    }

    public static function bindingCurrent(Connection $connection, Finding $finding, array $result, bool $allowPriorConfirmation = true): bool
    {
        try {
            $binding = self::bindingFor($connection, $finding);
            if (!is_string($result['case_binding'] ?? null) || !is_string($result['queried_domain'] ?? null)
                || ($result['binding_domain'] ?? $result['queried_domain']) !== $binding['domain']) return false;
            if (isset($result['metadata']['reused_from']) && (!isset($result['binding_domain'])
                || !DisclosureGrouping::domainResearchSource($result, RegistrableDomain::forHost($binding['domain']) ?? $binding['domain']))) return false;
            if (hash_equals($binding['fingerprint'], $result['case_binding'])) return true;
            // Research bound before a later manual confirmation of the same case stays usable.
            return $allowPriorConfirmation && in_array($result['case_binding'], self::bindingsBeforeConfirmation($connection, $finding), true);
        } catch (\Throwable) { return false; }
    }
}
