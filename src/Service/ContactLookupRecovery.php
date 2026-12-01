<?php

declare(strict_types=1);

namespace App\Service;

use Doctrine\DBAL\Connection;

final class ContactLookupRecovery
{
    public const FAILED = 'Die Hunter-Abfrage wurde lokal als fehlgeschlagen abgeschlossen.';
    public const TIMED_OUT = 'Die Hunter-Abfrage hat das Zeitlimit überschritten.';
    public const WEB_FAILED = 'Die Webrecherche wurde lokal als fehlgeschlagen abgeschlossen.';
    public const WEB_TIMED_OUT = 'Die Webrecherche hat das Zeitlimit überschritten.';

    public function __construct(private readonly Connection $db) {}

    public static function cutoff(): string
    {
        return (new \DateTimeImmutable('-'.ContactResearchQueue::LEASE_SECONDS.' seconds'))->format('Y-m-d H:i:s');
    }

    public function status(array $lookup, string $provider = 'hunter'): string
    {
        $status = $lookup['state'] === 'pending' && $lookup['fetched_at'] <= self::cutoff() ? 'timed_out' : $lookup['state'];
        if (self::recoverable($status) && ContactResearchQueue::isAvailable($this->db) && $this->db->fetchOne(
            "SELECT 1 FROM contact_research_job j JOIN contact_discovery d ON d.id=j.id AND d.provider=j.provider
            WHERE j.state='running' AND j.provider=? AND json_extract(d.result,'$.metadata.lookup_id')=?
                AND ".ContactResearchClaim::deadlineSql('j').">unixepoch() LIMIT 1", [$provider, $lookup['id']],
        )) return 'pending';

        return $status;
    }

    public static function recoverable(string $status): bool
    {
        return in_array($status, ['unknown', 'timed_out'], true);
    }

    public static function failure(string $provider): string
    {
        return $provider === 'ai_web' ? self::WEB_FAILED : self::FAILED;
    }

    public function unsettled(string $domain): array
    {
        if (!ContactDiscoveryService::explicitLookupAvailable($this->db)) return [];
        return $this->db->fetchAllAssociative("SELECT id,state,fetched_at FROM hunter_domain_lookup
            WHERE domain=? AND state IN ('pending','unknown') ORDER BY fetched_at,id", [$domain]);
    }

    public function resolve(string $domain, string $lookupId, ?string $findingId = null, string $provider = 'hunter'): bool
    {
        if (!ContactDiscoveryService::explicitLookupAvailable($this->db, $provider)) return false;
        $ledger = ContactDiscoveryService::ledger($provider);

        return $this->db->transactional(function () use ($domain, $lookupId, $findingId, $provider, $ledger): bool {
            // Serialize with reservation and publication. The reservation and its
            // credit stay in the ledger, including when all related cases are gone.
            $this->db->executeStatement('UPDATE '.$ledger.' SET state=state WHERE id=?', [$lookupId]);
            if ($findingId !== null && !$this->db->fetchOne(
                "SELECT 1 FROM finding f JOIN domain d ON d.id=f.domain_id WHERE f.id=? AND lower(rtrim(d.hostname,'.'))=?",
                [$findingId, $domain],
            )) return false;
            $lookup = $this->db->fetchAssociative('SELECT * FROM '.$ledger.' WHERE id=? AND domain=?', [$lookupId, $domain]);
            if (!$lookup || !self::recoverable($this->status($lookup, $provider))) return false;

            $outcome = json_decode($lookup['result'], true, 32, JSON_THROW_ON_ERROR);
            $failed = self::failure($provider);
            $timedOut = $provider === 'ai_web' ? self::WEB_TIMED_OUT : self::TIMED_OUT;
            $reason = $lookup['state'] === 'pending' ? $timedOut : (ContactResearchError::fromOutcome($outcome) ?? $failed);
            $this->db->update($ledger, ['state' => 'failed', 'result' => self::resolvedResult($outcome, $reason, $failed)], ['id' => $lookupId]);
            $attempts = $this->db->fetchAllAssociative(
                "SELECT id,result FROM contact_discovery WHERE provider=? AND json_extract(result,'$.metadata.lookup_id')=?",
                [$provider, $lookupId],
            );
            $jobsAvailable = ContactResearchQueue::isAvailable($this->db);
            foreach ($attempts as $attempt) {
                $result = json_decode($attempt['result'], true, 32, JSON_THROW_ON_ERROR);
                $this->db->update('contact_discovery', ['result' => self::resolvedResult($result, $reason, $failed)], ['id' => $attempt['id']]);
                if ($jobsAvailable) {
                    $this->db->executeStatement("UPDATE contact_research_job SET state='failed', lease_until=NULL, error=?
                        WHERE id=? AND state IN ('running','failed')", [$reason, $attempt['id']]);
                }
            }
            return true;
        });
    }

    private static function resolvedResult(array $result, string $reason, string $failed): string
    {
        $result['status'] = 'error';
        $result['metadata']['request_state'] = 'failed';
        $result['warnings'] = array_values(array_unique([$reason, $failed]));
        return json_encode($result, JSON_THROW_ON_ERROR);
    }
}
