<?php

declare(strict_types=1);

namespace App\Service;

use App\Pipeline\Legacy\LegacySource;
use App\Pipeline\Operator\{ExactHost, OperatorDirectory, OperatorTime};
use App\Value\RegistrableDomain;
use Doctrine\DBAL\{ArrayParameterType, Connection, ParameterType};

final class DisclosureStageGuard
{
    private const LEASE_DURATION = 90;
    private const LEASE_CUTOFF = 30;
    private const CONTACT_MARKERS = "(contacted_at IS NOT NULL OR reported_at IS NOT NULL
        OR notified_owner_at IS NOT NULL OR status IN ('contacted','reported')
        OR instr(lower(COALESCE(private_notes,'')), %s)>0) = 1";
    public const CLOSED_REASONS = ['stale','duplicate','merged_into','duplicate_finding','operator_contacted','follow_up_contact','draft_sent','draft_removed','no_contact','not_reproducible'];

    public function __construct(
        private readonly Connection $db,
        private readonly OperatorDirectory $operators,
    ) {}

    public function operator(string $hostname): array
    {
        if (!$this->db->fetchOne("SELECT 1 FROM sqlite_master WHERE name='pipeline_claim'")) return [];
        try {
            return $this->operators->resolve($hostname, null, new \DateTimeImmutable());
        } catch (\InvalidArgumentException) {
            return ['scopeState'=>'unsupported_host'];
        }
    }

    /** @param list<string> $hosts Canonical exact hosts from the candidate snapshot. */
    public function operators(array $hosts): array
    {
        if (!$hosts || !$this->db->fetchOne("SELECT 1 FROM sqlite_master WHERE name='pipeline_claim'")) return [];
        return $this->operators->resolveHosts($hosts, null, new \DateTimeImmutable());
    }

    public function blocksPilot(array $identity, string $host, string $finding): bool
    {
        if (in_array($identity['scopeState'] ?? '', ['hold_host_conflict','unsupported_host'], true)) return true;
        if ($identity === []) return false;
        $keys = $this->resources($identity, $host, [$finding]);
        return $this->claimCandidates($keys)['active'] || $this->duplicateAttempt($keys, null, []);
    }

    /** Snapshot once for a pilot preview. Stage transitions restrict the check to their own scopes. */
    public static function contactedScopes(Connection $db, ?array $restriction = null, bool $strictTracking = false): array
    {
        $tracksDrafts = GmailDraftTracking::available($db);
        // Seek the sparse index by textual domain ID. Look up recorded
        // reports and sent drafts through their own tables instead of probing each finding.
        $marker = $db->quote(strtolower(LegacySource::MARKER));
        $contacted = "SELECT domain_id FROM finding WHERE domain_id >= '' AND ".sprintf(self::CONTACT_MARKERS, $marker);
        if (DisclosureRecordService::available($db)) {
            $contacted .= " UNION SELECT f.domain_id FROM disclosure_activity a JOIN finding f ON f.id=a.finding_id WHERE a.activity='reported'";
        }
        $trackingSent = $strictTracking ? "(t.status='sent' OR t.sent_at IS NOT NULL OR t.sent_message_id IS NOT NULL)" : "t.status='sent'";
        if ($tracksDrafts) {
            $contacted .= " UNION SELECT f.domain_id FROM gmail_draft_follow_up t JOIN finding f ON f.id=t.finding_id WHERE $trackingSent";
        }
        if ($strictTracking) {
            $contacted .= " UNION SELECT f.domain_id FROM gmail_draft_attempt a JOIN finding f ON f.id=a.finding_id WHERE a.error_code='draft_sent'";
            $contacted .= " UNION SELECT f.domain_id FROM disclosure_stage_run r JOIN finding f ON f.id=r.finding_id WHERE r.reason='draft_sent'";
        }
        if (!$strictTracking && $db->fetchOne("SELECT 1 FROM sqlite_master WHERE name='disclosure_stage_run'")) {
            $contacted .= " UNION SELECT f.domain_id FROM disclosure_stage_run r JOIN finding f ON f.id=r.finding_id
                WHERE r.reason='draft_sent' AND json_extract(r.details,'$.operatorConfirmedSent')=1";
        }
        $filter = static function (string $host) use ($restriction): string {
            if ($restriction === null) return '';
            // SQL narrows the lookup to potential suffix matches. The public
            // suffix list below still makes the registrable-domain decision.
            $normal = "lower(rtrim(trim($host,char(9,10,11,12,13,32)),'.'))";
            return " AND ($host GLOB '*[^ -~]*' OR EXISTS (SELECT 1 FROM json_each(:domains) scope
                WHERE $normal=scope.value OR substr($normal,-length(scope.value)-1)='.'||scope.value))";
        };
        $operatorFilter = $restriction === null ? [] : ['operators' => ReportRoundCatalog::json(array_keys($restriction['operators']))];
        $hostFilter = $restriction === null ? [] : ['domains' => ReportRoundCatalog::json(array_keys($restriction['domains']))];
        $sql = "SELECT DISTINCT d.hostname FROM ($contacted) c JOIN domain d ON d.id=c.domain_id WHERE 1=1".$filter('d.hostname');
        $operators = [];
        if ($tracksDrafts && $db->fetchOne("SELECT 1 FROM sqlite_master WHERE name='disclosure_stage_run'")) {
            $operators = $db->fetchFirstColumn("SELECT DISTINCT json_extract(r.details,'$.operator') FROM disclosure_stage_run r
                JOIN gmail_draft_follow_up t ON t.attempt_id=COALESCE(json_extract(r.details,'$.gmailAttemptId'),r.id) AND $trackingSent
                WHERE json_type(r.details,'$.operator')='text'".($restriction === null ? '' :
                    " AND json_extract(r.details,'$.operator') IN (SELECT value FROM json_each(:operators))"), $operatorFilter);
        }
        if (GmailReceiptSync::available($db)) {
            $sent = GmailReceiptSync::SENT_SQL;
            $sql .= " UNION SELECT hostname FROM gmail_sync_receipt WHERE $sent AND hostname IS NOT NULL".$filter('hostname');
            $operators = [...$operators, ...$db->fetchFirstColumn("SELECT DISTINCT operator_ref FROM gmail_sync_receipt
                WHERE $sent AND operator_ref IS NOT NULL".($restriction === null ? '' :
                    ' AND operator_ref IN (SELECT value FROM json_each(:operators))'), $operatorFilter)];
        }
        if ($db->fetchOne("SELECT 1 FROM sqlite_master WHERE type='table' AND name='disclosure_protection'")) {
            $sql .= " UNION SELECT COALESCE(d.hostname, p.exact_host) FROM disclosure_protection p
                LEFT JOIN finding f ON f.id=p.finding_id LEFT JOIN domain d ON d.id=f.domain_id
                WHERE p.kind IN ('legacy_sent','legacy_manual_sent') AND p.resolution_ref IS NULL
                    AND COALESCE(d.hostname, p.exact_host) IS NOT NULL".$filter('COALESCE(d.hostname, p.exact_host)');
        }
        $scopes = ['operators'=>array_fill_keys($operators, true), 'domains'=>[]];
        foreach ($db->iterateColumn($sql, $hostFilter) as $host) {
            $scopes['domains'][RegistrableDomain::forHost($host) ?? strtolower(rtrim($host, '.'))] = true;
        }
        return $scopes;
    }

    public static function alreadyContacted(array $identity, string $host, array $scopes): bool
    {
        if (isset($scopes['operators'][$identity['operatorRef'] ?? ''])) return true;
        foreach ([$host, ...array_keys($identity['hostEvidence'] ?? [])] as $hostname) {
            if (isset($scopes['domains'][RegistrableDomain::forHost($hostname) ?? strtolower(rtrim($hostname, '.'))])) return true;
        }
        return false;
    }

    public function needsContactOverride(array $run): array
    {
        $cases = [$run['finding_id'], ...array_keys($run['details']['members'] ?? [])];
        return $this->contactedCases(array_diff($cases, $run['details']['contactOverrides'] ?? []));
    }

    public function contactedCases(array $cases, bool $strictTracking = false): array
    {
        if (!$cases) return [];
        $hosts = $this->db->fetchAllKeyValue('SELECT f.id,d.hostname FROM finding f JOIN domain d ON d.id=f.domain_id WHERE f.id IN (?)',
            [$cases], [ArrayParameterType::STRING]);
        if (!$hosts) return [];
        $identities = [];
        $restriction = ['domains'=>[], 'operators'=>[]];
        foreach ($hosts as $id => $host) {
            $identity = $identities[$id] = $this->operator($host);
            if (isset($identity['operatorRef'])) $restriction['operators'][$identity['operatorRef']] = true;
            foreach ([$host, ...array_keys($identity['hostEvidence'] ?? [])] as $hostname) {
                $restriction['domains'][RegistrableDomain::forHost($hostname) ?? strtolower(rtrim($hostname, '.'))] = true;
            }
        }
        $contacted = self::contactedScopes($this->db, $restriction, $strictTracking);
        $blocked = [];
        foreach ($hosts as $id => $host) {
            if (self::alreadyContacted($identities[$id], $host, $contacted)) $blocked[] = $id;
        }
        return $blocked;
    }

    public function renewDue(?int $dispatchWindow = null): ?array
    {
        if (!$this->db->fetchOne("SELECT 1 FROM sqlite_master WHERE name='pipeline_claim'")) return null;
        $now = new \DateTimeImmutable();
        $seconds = $dispatchWindow ?? self::LEASE_CUTOFF;
        $cutoff = OperatorTime::stamp($now->modify("+$seconds seconds"));
        // Only running stages renew. Before blocking I/O, cover the entire due set.
        $due = "FROM disclosure_stage_run r CROSS JOIN pipeline_claim c
            WHERE r.state='running' AND c.item_id=r.id
                AND c.holder='disclosure-stages' AND c.released_at IS NULL AND c.lease_until<?";
        if (!$this->db->fetchOne("SELECT 1 $due LIMIT 1", [$cutoff])) return null;

        $duration = max(self::LEASE_DURATION, $seconds + 5);
        $until = OperatorTime::stamp(new \DateTimeImmutable("+$duration seconds"));
        $batch = $dispatchWindow === null ? ' ORDER BY c.lease_until LIMIT 24' : '';
        $renewed = $this->db->fetchFirstColumn("UPDATE pipeline_claim SET lease_until=?
            WHERE item_id IN (SELECT c.item_id $due$batch)
                AND holder='disclosure-stages' AND released_at IS NULL AND lease_until<?
            RETURNING item_id", [$until, $cutoff, $cutoff]);
        return $renewed ? ['job'=>$renewed[0], 'state'=>'lease_renewed'] : null;
    }

    /** Runs under the stage transaction. The claim stays active at checkpoints. */
    public function reserve(array $run, string $hostname, ?array $snapshot = null): array
    {
        $now = new \DateTimeImmutable();
        $snapshot ??= $this->reservationCandidates($run, $hostname);
        $identity = $snapshot['identity'];
        if ($identity === [] || $identity['scopeState'] === 'unsupported_host') {
            return ['reason'=>'claims_unavailable', 'coverage'=>'unchecked', 'operator'=>null];
        }
        if ($identity['scopeState'] === 'hold_host_conflict') {
            return ['reason'=>'claim_conflict', 'coverage'=>'unchecked', 'operator'=>null];
        }
        $state = ['coverage'=>'checked', 'operator'=>$identity['operatorRef'] ?? null, 'operatorBasis'=>$identity['evidenceHash'] ?? null];
        $this->releaseInactive($snapshot['inactive']);
        if ($this->activeHolders($snapshot, $run['id'])) return $state + ['reason'=>'claim_conflict'];
        // Releasing a claim can expose an existing Gmail attempt under its resource keys.
        if ($snapshot['duplicate'] || ($snapshot['inactive'] && $this->duplicateAttempt($snapshot['keys'],
            $run['details']['gmailAttemptId'] ?? $run['id'], array_column($run['details']['supersededDrafts'] ?? [], 'attemptId'),
            $snapshot['inactive']))) return $state + ['reason'=>'duplicate'];

        $owned = $this->db->fetchAllKeyValue('SELECT resource_key,lease_until FROM pipeline_claim WHERE item_id=? AND released_at IS NULL', [$run['id']]);
        $cutoff = OperatorTime::stamp($now->modify('+'.self::LEASE_CUTOFF.' seconds'));
        $until = OperatorTime::stamp($now->modify('+'.self::LEASE_DURATION.' seconds'));
        if ($owned && min($owned) < $cutoff) {
            $this->db->executeStatement('UPDATE pipeline_claim SET lease_until=?
                WHERE item_id=? AND released_at IS NULL AND lease_until<?', [$until, $run['id'], $cutoff]);
        }
        $missing = array_diff($snapshot['keys'], array_keys($owned));
        if (!$missing) return $state + ['reason'=>null];

        $fence = (int)$this->db->fetchOne('SELECT MAX(fence) FROM pipeline_claim WHERE item_id=?', [$run['id']]) + (int) !$owned;
        $stamp = OperatorTime::stamp($now);
        foreach ($missing as $key) {
            $this->db->insert('pipeline_claim', [
                'resource_key'=>$key, 'item_id'=>$run['id'], 'holder'=>'disclosure-stages', 'generation'=>1, 'fence'=>$fence,
                'acquired_at'=>$stamp, 'lease_until'=>$until,
            ]);
        }
        return $state + ['reason'=>null];
    }

    /** Collect candidate holders and ownership before opening the stage writer transaction. */
    public function reservationCandidates(array $run, string $host): array
    {
        try {
            $host = ExactHost::normalize($host);
        } catch (\InvalidArgumentException) {
            return $this->claimCandidates([]) + ['identity'=>['scopeState'=>'unsupported_host'], 'duplicate'=>false];
        }
        $identity = $this->operator($host);
        $snapshot = $this->claimCandidates($identity === [] ? [] : $this->runResources($run, $host, $identity));
        $duplicate = $snapshot['keys'] && !array_diff($snapshot['active'], [$run['id']])
            && $this->duplicateAttempt($snapshot['keys'], $run['details']['gmailAttemptId'] ?? $run['id'],
                array_column($run['details']['supersededDrafts'] ?? [], 'attemptId'));
        return $snapshot + ['identity'=>$identity, 'duplicate'=>$duplicate];
    }

    public function holders(array $run, string $host, bool $release = false, ?array $snapshot = null): array
    {
        $snapshot ??= $this->reservationCandidates($run, $host);
        if ($release) $this->releaseInactive($snapshot['inactive']);
        return $this->activeHolders($snapshot, $run['id']);
    }

    public function canReserve(array $run, string $host, ?array $snapshot = null): bool
    {
        $snapshot ??= $this->reservationCandidates($run, $host);
        $identity = $snapshot['identity'];
        return !in_array($identity['scopeState'] ?? '', ['hold_host_conflict','unsupported_host'], true)
            && $identity !== []
            && !$this->activeHolders($snapshot, $run['id']) && !$snapshot['duplicate'];
    }

    private function runResources(array $run, string $host, array $identity): array
    {
        $keys = $this->resources($identity, $host, [$run['finding_id']]);
        $members = array_keys($run['details']['members'] ?? []);
        if ($members) {
            $hosts = $this->db->fetchAllKeyValue('SELECT f.id,d.hostname FROM finding f JOIN domain d ON d.id=f.domain_id WHERE f.id IN (?)',
                [$members], [ArrayParameterType::STRING]);
            foreach ($hosts as $id => $memberHost) {
                array_push($keys, ...$this->resources($this->operator($memberHost), $memberHost, [$id]));
            }
        }
        return array_unique($keys);
    }

    public function claimVersionsForRuns(array $ids): array
    {
        return $this->db->fetchAllAssociative('SELECT id,resource_key,item_id,holder,generation,fence,handed_at
            FROM pipeline_claim WHERE item_id IN (?) AND released_at IS NULL ORDER BY id', [$ids], [ArrayParameterType::STRING]);
    }

    private function claimCandidates(array $keys): array
    {
        $active = $inactive = $claims = [];
        if (!$keys) return compact('keys', 'active', 'inactive', 'claims');
        // Lease renewals leave the holder and its fence unchanged.
        $claims = $this->db->fetchAllAssociative("SELECT c.id,c.resource_key,c.item_id,c.holder,c.generation,c.fence,c.handed_at,
            r.rowid AS stage_row,r.finding_id AS stage_finding,
            ((c.holder='disclosure-stages' AND r.id IS NULL) OR (r.id IS NOT NULL AND (
                (r.state='done' AND r.stage=5 AND r.target<=r.stage
                    AND EXISTS (SELECT 1 FROM gmail_draft_attempt a WHERE a.finding_id=r.finding_id
                        AND a.attempt_id=COALESCE(json_extract(r.details,'$.gmailAttemptId'),r.id)
                        AND a.state IN ('verified','deleted_internal')))
                OR (r.state='blocked' AND COALESCE(r.reason,'') IN ('".implode("','", self::CLOSED_REASONS)."'))
            ))) AS inactive
            FROM pipeline_claim c LEFT JOIN disclosure_stage_run r ON r.id=c.item_id
            WHERE c.resource_key IN (?) AND c.released_at IS NULL ORDER BY c.id", [$keys], [ArrayParameterType::STRING]);
        $caseRows = [];
        foreach ($claims as $claim) {
            if (!$claim['inactive'] && $claim['stage_finding'] !== null) {
                $finding = $claim['stage_finding'];
                $caseRows[$finding] = min($caseRows[$finding] ?? PHP_INT_MAX, $claim['stage_row']);
            }
        }
        $latest = $caseRows ? DisclosureStageOwnership::latest($this->db, array_keys($caseRows), min($caseRows) + 1, includeDuplicates: false) : [];
        foreach ($claims as &$claim) {
            if (($latest[$claim['stage_finding']] ?? 0) > $claim['stage_row']) $claim['inactive'] = 1;
            unset($claim['stage_finding'], $claim['stage_row']);
            if ($claim['inactive']) $inactive[] = $claim['item_id'];
            else $active[] = $claim['item_id'];
        }
        unset($claim);
        return ['keys'=>$keys, 'active'=>array_values(array_unique($active)), 'inactive'=>array_values(array_unique($inactive)), 'claims'=>$claims];
    }

    private function activeHolders(array $snapshot, ?string $except): array
    {
        if (!$snapshot['active']) return [];
        return $this->db->fetchFirstColumn('SELECT DISTINCT item_id FROM pipeline_claim
            WHERE resource_key IN (?) AND item_id IN (?) AND item_id IS NOT ? AND released_at IS NULL ORDER BY item_id',
            [$snapshot['keys'], $snapshot['active'], $except], [ArrayParameterType::STRING, ArrayParameterType::STRING, ParameterType::STRING]);
    }

    private function releaseInactive(array $ids): void
    {
        if (!$ids) return;
        $this->db->executeStatement('UPDATE pipeline_claim SET released_at=?,reason=\'inactive_stage_run\'
            WHERE released_at IS NULL AND item_id IN (?)',
            [OperatorTime::stamp(new \DateTimeImmutable()), $ids], [ParameterType::STRING, ArrayParameterType::STRING]);
    }

    private function resources(array $identity, string $host, array $findings): array
    {
        $keys = [];
        if (isset($identity['operatorRef'])) $keys[] = 'operator:'.$identity['operatorRef'];
        if (isset($identity['identityKey'])) $keys[] = 'operator-identity:'.$identity['identityKey'];
        foreach (array_keys($identity['hostEvidence'] ?? []) ?: [$host] as $hostname) $keys[] = 'host:'.$hostname;
        foreach ($findings as $finding) $keys[] = 'finding:'.$finding;
        return $keys;
    }

    private function duplicateAttempt(array $keys, ?string $attempt, array $superseded, array $itemIds = []): bool
    {
        $sql = "SELECT 1 FROM lbb_disclosure_guard_v1 g WHERE resource_key IN (?) AND g.state<>'missing_external'
            AND attempt_ref IS NOT NULL AND attempt_ref IS NOT ? AND attempt_ref NOT IN (?)";
        $params = [$keys, $attempt, $superseded ?: ['']];
        $types = [ArrayParameterType::STRING, ParameterType::STRING, ArrayParameterType::STRING];
        if ($itemIds) {
            $sql .= ' AND g.item_ref IN (?)';
            $params[] = $itemIds;
            $types[] = ArrayParameterType::STRING;
        }
        return (bool)$this->db->fetchOne($sql.self::unsentAttemptCondition($this->db).' LIMIT 1', $params, $types);
    }

    /** Sent attempts are governed by the contact gate and its case-specific override. */
    public static function unsentAttemptCondition(Connection $db): string
    {
        return GmailDraftTracking::available($db) ? " AND NOT EXISTS (
            SELECT 1 FROM gmail_draft_follow_up t WHERE t.attempt_id=g.attempt_ref AND t.status='sent')" : '';
    }

    public static function locallyProtected(Connection $db, array $hosts): bool
    {
        $marker = $db->quote(strtolower(LegacySource::MARKER));
        // The partial index supplies candidates. The stage-1 check still uses its narrower markers.
        return (bool)$db->fetchOne("SELECT 1 FROM finding JOIN domain d ON d.id=finding.domain_id
            WHERE domain_id >= '' AND ".sprintf(self::CONTACT_MARKERS, $marker)."
            AND lower(rtrim(d.hostname,'.')) IN (?) AND (
                contacted_at IS NOT NULL OR status IN ('contacted','reported')
                OR instr(lower(COALESCE(private_notes,'')), $marker)>0
            ) LIMIT 1", [$hosts], [ArrayParameterType::STRING]);
    }

    public function release(string $id, string $reason): void
    {
        $this->db->executeStatement('UPDATE pipeline_claim SET released_at=?,reason=? WHERE item_id=? AND released_at IS NULL',
            [OperatorTime::stamp(new \DateTimeImmutable()), $reason, $id]);
    }

    public function releaseRemovedMembers(array $run, array $details, string $host): void
    {
        $identity = $this->operator($host);
        $removed = array_values(array_diff($this->runResources($run, $host, $identity),
            $this->runResources(array_replace($run, ['details'=>$details]), $host, $identity)));
        if (!$removed) return;
        $this->db->executeStatement("UPDATE pipeline_claim SET released_at=?,reason='member_scope_changed'
            WHERE item_id=? AND released_at IS NULL AND resource_key IN (?)",
            [OperatorTime::stamp(new \DateTimeImmutable()), $run['id'], $removed],
            [ParameterType::STRING, ParameterType::STRING, ArrayParameterType::STRING]);
    }

    public function hunterReservedHundredths(string $run): int
    {
        if (!ContactDiscoveryService::explicitLookupAvailable($this->db)) return 0;
        $hosts = $this->db->fetchFirstColumn("SELECT substr(resource_key,6) FROM pipeline_claim
            WHERE item_id=? AND released_at IS NULL AND resource_key LIKE 'host:%'", [$run]);
        if (!$hosts) return 0;
        $local = $this->db->fetchOne('SELECT COALESCE(SUM(reserved_credits),0) FROM hunter_domain_lookup WHERE domain IN (?)',
            [$hosts], [ArrayParameterType::STRING]);
        $legacy = $this->db->fetchOne("WITH current AS (
            SELECT e.source_kind,e.details_json FROM legacy_import_entry e
            JOIN legacy_import_membership m ON m.entry_id=e.id JOIN legacy_import_head h ON h.batch_id=m.batch_id
        ), budget_keys AS (
            SELECT value FROM json_each(:hosts) UNION
            SELECT json_extract(details_json,'$.budget_operator') FROM current WHERE source_kind='hunter_host'
                AND json_extract(details_json,'$.exact_host') IN (SELECT value FROM json_each(:hosts))
        )
        SELECT COALESCE(SUM(COALESCE(json_extract(details_json,'$.charged_hundredths'),json_extract(details_json,'$.reserved_hundredths'))),0)
        FROM current WHERE source_kind='hunter_request' AND json_extract(details_json,'$.budget_operator') IN (SELECT value FROM budget_keys)",
            ['hosts'=>ReportRoundCatalog::json($hosts)]);
        return 100 * (int)$local + (int)$legacy;
    }
}
