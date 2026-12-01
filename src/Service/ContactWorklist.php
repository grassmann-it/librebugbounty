<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Finding;
use App\Pipeline\Operator\BundleCandidateFinder;
use App\Repository\FindingRepository;
use Doctrine\DBAL\Connection;

final class ContactWorklist
{
    private const BOUND_DRAFT = "EXISTS (SELECT 1 FROM gmail_draft_attempt g WHERE g.finding_id=f.id AND g.attempt_id IS NOT ?
                  AND g.state NOT IN ('deleted_internal','missing_external') AND (g.safe_to_retry=0 OR g.draft_id IS NOT NULL))";

    private const FIRST_CONTACT = "FROM finding f JOIN domain d ON f.domain_id=d.id
            LEFT JOIN finding_follow_up w ON w.finding_id=f.id
            LEFT JOIN domain_work_restriction h ON h.hostname=lower(d.hostname)
            WHERE f.reported_at IS NULL AND f.contacted_at IS NULL AND f.notified_owner_at IS NULL
              AND f.status IN ('new','verified') AND COALESCE(f.manual_assessment,'') NOT IN ('discarded','fixed')
              AND COALESCE(f.review_state,'')<>'confirmed_fixed' AND COALESCE(w.pursuit,'active')<>'closed'
              AND COALESCE(w.contact_blocked,0)=0 AND COALESCE(h.contact_blocked,0)=0
              AND NOT EXISTS (SELECT 1 FROM disclosure_activity a WHERE a.finding_id=f.id AND a.activity='reported')
              AND NOT EXISTS (SELECT 1 FROM ai_text_round r JOIN ai_text_job j ON j.round_id=r.id
                  WHERE r.finding_id=f.id AND r.id IS NOT ? AND r.state NOT IN ('contact_changed','superseded') AND json_type(r.basis,'$.emailContact')='object'
                  AND j.kind IN ('writer','revision','edit') AND j.state IN ('queued','running','done','unknown','timeout_unknown','timeout'))
              AND NOT ".self::BOUND_DRAFT;

    public function __construct(private readonly Connection $db, private readonly FindingRepository $findings,
        private readonly ContactResearchQueue $research, private readonly ContactRouteService $routes,
        private readonly CaseEmailQueue $emails, private readonly ?BundleCandidateFinder $bundleCandidates = null) {}

    public function available(): bool
    {
        return $this->research->worklistAvailable();
    }

    /** Membership is local. Only the separate research and writer actions can dispatch a job. */
    public function add(string $finding): bool
    {
        return $this->addResult($finding) !== 'unavailable';
    }

    /** @return 'added'|'present'|'unavailable' */
    public function addResult(string $finding): string
    {
        $changed = $this->db->executeStatement("INSERT INTO contact_work_item (finding_id, added_at)
            SELECT f.id, ? ".self::FIRST_CONTACT." AND f.id=?
            ON CONFLICT(finding_id) DO NOTHING", [time(), null, null, $finding]);
        return match (true) {
            $changed > 0 => 'added',
            $this->contains($finding) => 'present',
            default => 'unavailable',
        };
    }

    public function contains(string $finding): bool
    {
        return (bool)$this->db->fetchOne('SELECT 1 FROM contact_work_item WHERE finding_id=?', [$finding]);
    }

    public static function openForFirstContact(Connection $db, string $finding, ?string $ownRound = null, ?string $ownDraftAttempt = null): bool
    {
        return (bool)$db->fetchOne('SELECT 1 '.self::FIRST_CONTACT.' AND f.id=?', [$ownRound, $ownDraftAttempt, $finding]);
    }

    /** @return list<string> */
    public static function openFirstContactFindings(Connection $db, array $findings): array
    {
        if (!$findings) return [];
        return $db->fetchFirstColumn('SELECT f.id '.self::FIRST_CONTACT.' AND f.id IN (SELECT value FROM json_each(?))',
            [null, null, ReportRoundCatalog::json($findings)]);
    }

    public static function hasBoundDraft(Connection $db, string $finding): bool
    {
        return (bool)$db->fetchOne('SELECT 1 FROM finding f WHERE f.id=? AND '.self::BOUND_DRAFT, [$finding, null]);
    }

    public static function boardVerifiedSql(Connection $db, string $alias = 'f'): string
    {
        $manual = AssessmentHistoryProjection::confirmedManuallySql($db, $alias);
        return "(($alias.status='verified' AND ($alias.manual_assessment IS NULL OR $alias.manual_assessment='confirmed')) OR $manual)";
    }

    public static function researchAllowed(Connection $db, string $finding): bool
    {
        // A Gmail draft that is being replaced belongs to the run that researches the contact again; it is no first contact.
        $replacing = $db->fetchOne("SELECT attempt_id FROM gmail_draft_follow_up WHERE finding_id=? AND status='replacing' LIMIT 1", [$finding]) ?: null;
        return (bool)$db->fetchOne('SELECT 1 '.self::FIRST_CONTACT.'
            AND f.id=? AND EXISTS (SELECT 1 FROM contact_work_item WHERE finding_id=f.id)
            AND NOT EXISTS (SELECT 1 FROM finding_contact_route WHERE finding_id=f.id)
            AND COALESCE(w.checks_blocked,0)=0 AND COALESCE(h.checks_blocked,0)=0', [null, $replacing, $finding]);
    }

    public function queueResearch(string $id, string $hostname, ?string $hunterBinding = null, bool $add = false): void
    {
        $this->db->transactional(function () use ($id, $hostname, $hunterBinding, $add): void {
            $this->db->executeStatement('UPDATE contact_work_item SET added_at=added_at WHERE 0');
            if ($add && !$this->add($id)) throw new \DomainException('Dieser Fall ist für die Kontaktrecherche nicht verfügbar.');
            $finding = $this->findings->find($id);
            if (!$finding instanceof Finding) throw new \DomainException('Fall nicht gefunden.');
            if ($add && $hostname === '' && $hunterBinding === null) $hostname = strtolower(rtrim($finding->getDomain()->getHostname(), '.'));
            $this->research->enqueueWorklist($finding, $hostname, $hunterBinding);
        });
    }

    public function queueHunter(string $id, string $hostname, string $binding): void
    {
        $finding = $this->findings->find($id);
        if (!$finding instanceof Finding) throw new \DomainException('Fall nicht gefunden.');
        $this->research->enqueueWorklistHunter($finding, $hostname, $binding);
    }

    public function handoff(string $id, array $input, string $action): ?string
    {
        $startsWriter = !in_array($action, ['contact', 'use_draft'], true);
        if ($startsWriter) OperatorBundleDecision::assertWriterAllowed($this->db, [$id], $this->bundleCandidates);
        $style = $input['approvedWritingStyle'] ?? null;
        $suggestion = ['mode'=>'suggestion', 'revision'=>$input['revision'] ?? null, 'attempt_id'=>$input['attempt_id'] ?? '',
            'contact_index'=>$input['contact_index'] ?? '', 'confirm_foreign_source'=>$input['confirm_foreign_source'] ?? ''];
        $writerPages = [];
        if ($startsWriter
            && (EmailWritingBlocks::compositionStyle(['writingStyle'=>$style]) !== null || ReportRoundService::supportsWriterRules($this->db))
            && ($finding = $this->findings->find($id)) instanceof Finding) {
            $route = $this->routes->state($finding);
            if ($route['revision'] === ($input['revision'] ?? null)) {
                $selection = $route['selected'] ? null : $this->routes->selection($finding, $suggestion);
                $writerPages = $this->emails->prepareWriterPages($finding, $style, $selection);
            }
        }
        return $this->db->transactional(function () use ($id, $input, $action, $style, $suggestion, $writerPages, $startsWriter): ?string {
            $guided = $action === 'guided_draft';
            $member = $guided ? $this->add($id)
                : $this->db->executeStatement('UPDATE contact_work_item SET added_at=added_at WHERE finding_id=?', [$id]);
            if (!$member || !self::openForFirstContact($this->db, $id)) {
                throw new \DomainException('Dieser Fall ist für den Erstkontakt nicht mehr verfügbar.');
            }
            if ($startsWriter) OperatorBundleDecision::assertWriterAllowed($this->db, [$id], $this->bundleCandidates);
            $finding = $this->findings->find($id);
            $binding = ContactDiscoveryService::bindingFor($this->db, $finding);
            if (!hash_equals($binding['fingerprint'], $input['binding'])) throw new \DomainException('Fall oder Domain wurden geändert. Bitte lade die Seite neu.');
            $route = $this->routes->state($finding);
            if (!hash_equals($route['revision'], $input['revision'])) throw new \DomainException('Der Meldeweg wurde inzwischen geändert. Bitte lade die Seite neu.');
            if ($guided && $route['selected'] && (($input['attempt_id'] ?? '') !== '' || ($input['contact_index'] ?? '') !== '')) {
                throw new \DomainException('Der Meldeweg wurde inzwischen geändert. Bitte lade die Seite neu.');
            }
            if (!$route['selected']) {
                $this->routes->save($finding, $suggestion);
            }
            if ($action==='contact') return null;

            $snapshot = $this->draftSnapshot($id);
            if (!$snapshot || !hash_equals($snapshot, $input['snapshot'])) {
                throw new \DomainException('Die Berichtsgrundlage hat sich geändert. Bitte prüfe den Fall.');
            }
            if (!in_array($input['language'], ['de','en'], true)) throw new \DomainException('Bitte Deutsch oder Englisch wählen.');
            $state = $this->emails->state($finding, $input['language']);
            if (!$state['id'] || !$state['basis']) throw new \DomainException('Bitte prüfe die E-Mail-Adresse, die Kontaktquelle und die Freigabe des Falls.');
            if ($action === 'use_draft') {
                $saved = $this->emails->draft($finding, $input['round'], $input['job'], $state['basis']);
                return '/findings/'.rawurlencode($id).'/prepare-email?'.http_build_query([
                    'round'=>$saved['roundId'], 'job'=>$saved['jobId'], 'contactBasis'=>$saved['contactBasis'],
                ]);
            }
            $reviewer = $guided && ($input['reviewer'] ?? '') !== '' ? $input['reviewer'] : null;
            $this->emails->enqueue($finding, $state['id'], $input['language'], $state['basis'], $input['profile'],
                ($input['live'] ?? '')==='1', $input['catalog'], $reviewer, $style, writerPages: $writerPages);
            return $guided ? '/findings/'.rawurlencode($id).'/prepare-email?queueLang='.$input['language'].'#email-queue' : null;
        });
    }

    public function draftSnapshot(string $id): ?string
    {
        return $this->db->fetchOne("SELECT snapshot_sha256 FROM finding_report_current WHERE finding_id=? AND gate='eligible' AND is_current=1", [$id]) ?: null;
    }

    public function remove(string $finding): void
    {
        $this->db->delete('contact_work_item', ['finding_id'=>$finding]);
    }

    public function pageOf(string $finding): int
    {
        $ahead = $this->db->fetchOne('SELECT count(*) FROM contact_work_item
            WHERE (added_at,finding_id) > (SELECT added_at,finding_id FROM contact_work_item WHERE finding_id=?)', [$finding]);
        return 1 + intdiv((int)$ahead, 25);
    }

    public function page(int $page, int $size = 25): array
    {
        $size = max(1, min(25, $size));
        $reviewed = self::boardVerifiedSql($this->db);
        $hunterLookup = ContactDiscoveryService::explicitLookupAvailable($this->db)
            ? "(SELECT json_object('id',h.id,'state',h.state,'fetched_at',h.fetched_at) FROM hunter_domain_lookup h
                WHERE h.domain=lower(rtrim(d.hostname,'.')) AND h.state IN ('pending','unknown')
                ORDER BY (h.state='unknown') DESC,h.fetched_at LIMIT 1)" : 'NULL';
        $gmailFollowUp = GmailDraftTracking::available($this->db)
            ? 'LEFT JOIN gmail_draft_follow_up gf ON gf.attempt_id=g.attempt_id' : '';
        $gmailTracking = $gmailFollowUp === '' ? 'NULL' : 'gf.status';
        $gmailDecision = $gmailFollowUp === '' ? '0' : "(gf.status='deleted' AND gf.reason='wrong_contact'
            AND f.contacted_at IS NULL AND f.notified_owner_at IS NULL AND f.reported_at IS NULL)";
        $deadline = ContactResearchClaim::deadlineSql();
        $caseDeadline = ContactResearchClaim::deadlineSql('c');
        $rows = $this->db->fetchAllAssociative("WITH listed AS (
              SELECT finding_id,added_at FROM contact_work_item ORDER BY added_at DESC,finding_id DESC LIMIT ? OFFSET ?
            )
            SELECT l.finding_id, d.hostname, $reviewed AS verified, $hunterLookup AS hunter_lookup,
              f.reported_at,f.contacted_at,f.notified_owner_at, COALESCE(c.provider,cd.provider) AS provider, c.state AS research_state,
              c.error AS research_error, $caseDeadline AS research_lease,
              cd.id AS attempt_id, cd.result AS discovery, route.destination, route.person, route.source AS route_source,
              route.provenance AS route_provenance, COALESCE(route.revision,'none') AS revision,
              p.snapshot_sha256 AS snapshot, draft.id AS job_id,
              (draft.state='done' AND draft.kind IN ('writer','revision','edit')
                AND (r.state='open' OR (r.state='accepted' AND r.accepted_id=draft.id))
                AND json_extract(r.basis,'$.emailContact.revision')=route.revision
                AND json_extract(r.basis,'$.snapshotSha256')=p.snapshot_sha256) AS open_draft,
              json_extract(cd.result,'$.status') AS research_result, route.channel,
              j.state AS text_state, j.kind AS text_kind, j.round_id, r.state AS round_state,
              (draft.state='done' AND draft.kind IN ('writer','revision','edit') AND json_type(r.basis,'$.emailContact') IS NULL
                AND (r.state='open' OR (r.state='accepted' AND r.accepted_id=draft.id))
                AND json_extract(r.basis,'$.snapshotSha256')=p.snapshot_sha256) AS reusable_draft,
              json_extract(r.basis,'$.language') AS draft_language,
              COALESCE(json_extract(j.config,'$.profile.model'),json_extract(j.config,'$.manual.model')) AS model,
              g.state AS gmail_state, $gmailTracking AS gmail_tracking, $gmailDecision AS gmail_contact_decision
            FROM listed l JOIN finding f ON f.id=l.finding_id JOIN domain d ON d.id=f.domain_id
            LEFT JOIN contact_research_job c ON c.id=(
                SELECT id FROM contact_research_job WHERE finding_id=f.id
                ORDER BY (state='running' AND $deadline>unixepoch()) DESC,(state='queued') DESC,created_at DESC,rowid DESC LIMIT 1)
            LEFT JOIN contact_discovery cd ON cd.id=COALESCE(c.id,(
              SELECT id FROM contact_discovery WHERE finding_id=f.id ORDER BY fetched_at DESC,rowid DESC LIMIT 1))
            LEFT JOIN finding_contact_route route ON route.finding_id=f.id
            LEFT JOIN finding_report_current p ON p.finding_id=f.id AND p.gate='eligible' AND p.is_current=1
            LEFT JOIN ai_text_job j ON j.id=(
                SELECT job.id FROM ai_text_round r JOIN ai_text_job job ON job.round_id=r.id WHERE r.finding_id=f.id
                ORDER BY (job.state='running') DESC,(job.state='queued') DESC,job.created_at DESC,job.rowid DESC LIMIT 1)
            LEFT JOIN ai_text_round r ON r.id=j.round_id
            LEFT JOIN ai_text_job draft ON draft.round_id=r.id AND draft.id=CASE WHEN j.kind='review' THEN j.parent_id ELSE j.id END
            LEFT JOIN gmail_draft_attempt g ON g.attempt_id=(
                SELECT attempt_id FROM gmail_draft_attempt WHERE finding_id=f.id AND state NOT IN ('deleted_internal','missing_external')
                ORDER BY updated_at DESC,rowid DESC LIMIT 1)
            $gmailFollowUp
            ORDER BY l.added_at DESC,l.finding_id DESC", [$size + 1, ($page-1)*$size]);
        $next = count($rows)>$size;
        $rows = array_slice($rows, 0, $size);
        $recovery = new ContactLookupRecovery($this->db);
        foreach ($rows as &$row) {
            $row['binding'] = '';
            $row['suggestions'] = [];
            $row['can_research'] = false;
            $row['can_draft'] = false;
            $row['can_reuse_draft'] = false;
            $row['writer_held'] = false;
            $row['batch_eligible'] = false;
            $row['hunter_status'] = $row['hunter_lookup'] === null ? null : $recovery->status(json_decode($row['hunter_lookup'], true, 8, JSON_THROW_ON_ERROR));
            $row['hunter_blocked'] = $row['hunter_status'] !== null;
            $result = $row['discovery'] ? json_decode($row['discovery'], true, 32, JSON_THROW_ON_ERROR) : [];
            if ($row['research_state'] === 'running' && $row['research_lease'] <= time()) {
                $row['research_state'] = 'failed';
                $row['research_error'] = ContactResearchError::LEASE;
            } elseif ($row['research_state'] === 'failed' || in_array($row['research_result'], ['error','invalid','expired'], true)) {
                $row['research_error'] = ContactResearchQueue::failureReason($row['research_error'], $result);
            }
            $row['route_foreign_source'] = $row['channel'] && ContactSourceEvidence::hasForeign(
                ['source'=>$row['route_source']] + json_decode($row['route_provenance'], true, 32, JSON_THROW_ON_ERROR), $row['hostname'],
            );
            unset($row['hunter_lookup'], $row['research_lease'], $row['discovery'], $row['route_source'], $row['route_provenance']);
            $casePath = '/findings/'.rawurlencode($row['finding_id']);
            $row['draft_href'] = $row['open_draft'] ? $casePath.'/prepare-email?'.http_build_query(['round'=>$row['round_id'],'job'=>$row['job_id']])
                : ($row['round_id'] ? $casePath.'/report-rounds?round='.rawurlencode($row['round_id']) : null);
            $row['phase'] = match (true) {
                (bool) $row['gmail_contact_decision'] => 'contact',
                $row['gmail_state']==='verified' || $row['reported_at'] || $row['contacted_at'] || $row['notified_owner_at'] => 'closed',
                $row['text_state']==='done' || $row['gmail_state'] !== null
                    || ($row['text_kind']==='review' && ($row['open_draft'] || $row['reusable_draft'])
                        && !in_array($row['text_state'], ['queued','running'], true)) => 'review',
                $row['text_state'] !== null => 'writing',
                $row['channel'] !== null => 'contact',
                $row['research_state'] !== null => 'research',
                default => 'ready',
            };
            if ($row['gmail_state']) {
                $row['draft_href'] = in_array($row['gmail_tracking'], ['sent', 'deleted', 'missing', 'unresolved'], true)
                    ? $casePath.'?tab=disclosure#gmail-tracking' : $casePath.'/prepare-email';
            }
            $row['can_hunter_direct'] = false;
            $id = $row['finding_id'];
            if (!self::openForFirstContact($this->db, $id)) continue;
            $finding = $this->findings->find($id);
            try { $row['binding'] = ContactDiscoveryService::bindingFor($this->db, $finding)['fingerprint']; }
            catch (\InvalidArgumentException) { continue; }
            $row['can_research'] = !$row['channel'] && self::researchAllowed($this->db, $id);
            $row['writer_held'] = $row['snapshot'] && OperatorBundleDecision::writerHeld($this->db, [$id], $this->bundleCandidates);
            $row['can_draft'] = $row['snapshot'] && !$row['writer_held'];
            $row['can_reuse_draft'] = $row['snapshot'] && $row['reusable_draft'];
            $row['batch_eligible'] = $row['verified'] && ($row['can_draft'] || $row['can_reuse_draft']);
            $row['can_hunter_direct'] = $row['can_research'] && $row['provider'] === 'security_txt'
                && in_array($row['research_result'], ['not_found','error','invalid','expired'], true)
                && (!isset($result['case_binding']) || hash_equals($row['binding'], $result['case_binding']));
            if (!$row['channel'] && ContactRouteService::suggestionCurrent($result)
                && ((!isset($result['case_binding']) && $row['provider'] !== 'hunter')
                    || (($result['case_binding'] ?? '') === $row['binding']
                        && ($result['queried_domain'] ?? '') === strtolower(rtrim($row['hostname'], '.'))))) {
                $row['suggestions'] = $result['contacts'] ?? [];
                foreach ($row['suggestions'] as &$suggestion) {
                    $suggestion['foreign_source'] = ContactSourceEvidence::hasForeign(
                        ['provider'=>$row['provider'], 'source'=>$result['source'] ?? ''] + $suggestion, $row['hostname'],
                    );
                }
                unset($suggestion);
                if ($row['suggestions'] && !$row['text_state'] && !$row['gmail_state']) $row['phase'] = 'contact';
            }
        }
        unset($row);
        return ['rows'=>$rows, 'next'=>$next];
    }

    public function activeJobs(): array
    {
        $deadline = ContactResearchClaim::deadlineSql();
        $rules = $this->db->fetchOne("SELECT 1 FROM sqlite_master WHERE type='table' AND name='contact_workflow_receipt'")
            ? " UNION ALL SELECT finding_id,state,'workflow_rule',rule_name,NULL,created_at FROM contact_workflow_receipt WHERE state='queued'" : '';
        return $this->db->fetchAllAssociative("WITH active AS (
            SELECT finding_id, state, provider AS task, NULL AS model, NULL AS round_id, unixepoch(created_at) AS added
            FROM contact_research_job WHERE state='queued' OR (state='running' AND $deadline>?)
            UNION ALL
            SELECT r.finding_id, j.state, j.kind, json_extract(j.config,'$.profile.model'), r.id, j.created_at
            FROM ai_text_job j JOIN ai_text_round r ON r.id=j.round_id WHERE j.state IN ('queued','running')
            $rules
        )
        SELECT a.*, d.hostname FROM active a JOIN finding f ON f.id=a.finding_id JOIN domain d ON d.id=f.domain_id
        ORDER BY (a.state='running') DESC, a.added, a.finding_id LIMIT 26", [time()]);
    }
}
