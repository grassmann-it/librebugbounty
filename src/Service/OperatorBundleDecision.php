<?php

declare(strict_types=1);

namespace App\Service;

use App\Doctrine\SqliteConnection;
use App\Pipeline\Operator\BundleCandidateFinder;
use Doctrine\DBAL\{ArrayParameterType, Connection, ParameterType};

final class OperatorBundleDecision
{
    public const REVIEW = 'operator_bundle_review';
    public const DEFERRED = 'operator_bundle_deferred';
    public const HOLDS = [self::REVIEW, self::DEFERRED];
    public const WRITER_HOLD_MESSAGE = 'Für diesen Fall ist noch eine Betreiberentscheidung offen.';
    public const SELECTION_NEEDS_MEMBERS = 1;
    private const INSUFFICIENT_ELIGIBLE_MEMBERS = "(SELECT COUNT(*) FROM disclosure_bundle_proposal_member old
        WHERE old.proposal_id=disclosure_bundle_proposal.id
            AND old.finding_id IN (SELECT value FROM json_each(:eligible))) < 2";
    private const REPLACEMENT_COVERS_HOLD = "((status IN ('pending','assessed') AND ".self::INSUFFICIENT_ELIGIBLE_MEMBERS.") OR NOT EXISTS (
        SELECT 1 FROM disclosure_bundle_proposal_member old JOIN contact_work_item w ON w.finding_id=old.finding_id
        WHERE old.proposal_id=disclosure_bundle_proposal.id AND NOT EXISTS (%s)
    ))";
    private const MEMBER_WITHOUT_CURRENT_WORK_ITEM = "NOT EXISTS (
        SELECT 1 FROM disclosure_stage_run r JOIN contact_work_item w ON w.finding_id=r.finding_id
        WHERE r.id=m.run_id AND r.rowid=(SELECT MAX(n.rowid) FROM disclosure_stage_run n WHERE n.finding_id=r.finding_id)
    )";

    public function __construct(private readonly Connection $db, private readonly BundleCandidateFinder $finder) {}

    public static function assertWriterAllowed(Connection $db, array $findings, ?BundleCandidateFinder $finder): void
    {
        if (self::writerHeld($db, $findings, $finder)) {
            throw new \DomainException(self::WRITER_HOLD_MESSAGE);
        }
    }

    public static function writerHeld(Connection $db, array $findings, ?BundleCandidateFinder $finder): bool
    {
        // Stage holds can exist before the proposal schema is ready.
        $columns = $db->fetchFirstColumn("SELECT name FROM pragma_table_info('disclosure_stage_run')");
        $heldRun = false;
        if (!array_diff(['finding_id', 'reason', 'details', 'state'], $columns)) {
            $heldRun = $db->fetchOne("WITH requested_hosts AS (
                    SELECT lower(rtrim(d.hostname,'.')) FROM finding f JOIN domain d ON d.id=f.domain_id
                    WHERE f.id IN (:findings)
                )
                SELECT 1 FROM disclosure_stage_run r
                LEFT JOIN finding lead ON lead.id=r.finding_id LEFT JOIN domain host ON host.id=lead.domain_id
                WHERE r.reason IN (:holds) AND r.state='waiting'
                AND r.rowid=(SELECT MAX(n.rowid) FROM disclosure_stage_run n WHERE n.finding_id=r.finding_id)
                AND (r.finding_id IN (:findings) OR lower(rtrim(host.hostname,'.')) IN requested_hosts OR EXISTS (
                    SELECT 1 FROM json_each(CASE WHEN json_valid(r.details) THEN r.details END,'$.members') m
                    LEFT JOIN finding f ON f.id=m.key LEFT JOIN domain d ON d.id=f.domain_id
                    WHERE m.key IN (:findings) OR lower(rtrim(d.hostname,'.')) IN requested_hosts
                )) LIMIT 1", ['findings'=>$findings, 'holds'=>self::HOLDS],
                ['findings'=>ArrayParameterType::STRING, 'holds'=>ArrayParameterType::STRING]);
        } elseif (!array_diff(['finding_id', 'reason'], $columns)) {
            $heldRun = $db->fetchOne('SELECT 1 FROM disclosure_stage_run WHERE finding_id IN (?) AND reason IN (?) LIMIT 1',
                [$findings, self::HOLDS], [ArrayParameterType::STRING, ArrayParameterType::STRING]);
        }
        return $heldRun || $finder?->holdForFindings($findings) !== null;
    }

    public function get(string $id): ?array
    {
        if (!$this->finder->available()) return null;
        $row = $this->db->fetchAssociative('SELECT * FROM disclosure_bundle_proposal WHERE id=?', [$id]);
        if (!$row) return null;
        $row['input'] = json_decode($row['input'], true, flags: JSON_THROW_ON_ERROR);
        $row['revision'] = (int) $row['revision'];
        $row['members'] = $this->db->fetchAllAssociativeIndexed('SELECT run_id, finding_id, exact_host, verdict, assessment, selected
            FROM disclosure_bundle_proposal_member WHERE proposal_id=? ORDER BY exact_host', [$id]);
        foreach ($row['members'] as &$member) {
            $member['assessment'] = $member['assessment'] === null ? null
                : json_decode($member['assessment'], true, flags: JSON_THROW_ON_ERROR);
        }
        unset($member);
        return $row;
    }

    public function dataVersion(): array
    {
        // SQLite's data version tracks other connections. Include this connection's writes too.
        return $this->db->fetchNumeric('SELECT data_version, total_changes() FROM pragma_data_version');
    }

    /** Find a current review hold whose proposal can be superseded or has already been superseded. */
    public function nextReviewReleaseRun(): ?string
    {
        if (!$this->finder->available()) return null;
        return SqliteConnection::readTransactional($this->db, function (): ?string {
            if (!$this->db->fetchOne("SELECT 1 FROM disclosure_stage_run
                WHERE state='waiting' AND reason=? AND json_type(details,'$.operatorBundleProposal')='text' LIMIT 1", [self::REVIEW])) return null;

            $rows = $this->db->fetchAllAssociative("SELECT r.id,r.finding_id FROM disclosure_stage_run r
                JOIN finding f ON f.id=r.finding_id JOIN domain d ON d.id=f.domain_id
                JOIN disclosure_bundle_proposal ON disclosure_bundle_proposal.id=json_extract(r.details,'$.operatorBundleProposal')
                WHERE r.state='waiting' AND r.reason=:reason AND disclosure_bundle_proposal.decision IS NULL
                AND (disclosure_bundle_proposal.status='superseded' OR (disclosure_bundle_proposal.status IN ('pending','assessed')
                    AND ".self::INSUFFICIENT_ELIGIBLE_MEMBERS." AND EXISTS (
                        SELECT 1 FROM disclosure_bundle_proposal_member m WHERE m.proposal_id=disclosure_bundle_proposal.id
                        AND (m.run_id=r.id OR m.finding_id=r.finding_id OR (m.exact_host=lower(rtrim(d.hostname,'.'))
                            AND ".self::MEMBER_WITHOUT_CURRENT_WORK_ITEM."))
                    )))
                AND r.rowid=(SELECT MAX(n.rowid) FROM disclosure_stage_run n WHERE n.finding_id=r.finding_id)
                ORDER BY r.rowid", ['reason'=>self::REVIEW, 'eligible'=>ReportRoundCatalog::json($this->finder->eligibleOpenProposalFindings())]);
            foreach ($rows as $row) {
                if ((DisclosureStageQueue::currentRun($this->db, $row['finding_id'])['id'] ?? null) === $row['id']) return $row['id'];
            }
            return null;
        });
    }

    /** Resolve the proposal against a read snapshot before acquiring the SQLite writer. */
    public function prepareRefresh(string $runId, ?callable $measureFinder = null): array
    {
        $version = $this->dataVersion();
        return SqliteConnection::readTransactional($this->db, function () use ($runId, $version, $measureFinder): array {
            $run = $this->db->fetchAssociative('SELECT finding_id,reason FROM disclosure_stage_run WHERE id=?', [$runId]);
            $deferId = $run && $this->finder->available() ? $this->db->fetchOne("SELECT p.id FROM disclosure_bundle_proposal p
                JOIN disclosure_bundle_proposal_member m ON m.proposal_id=p.id
                WHERE m.finding_id=? AND p.status='decided' AND p.decision='defer' ORDER BY p.decided_at DESC, p.id LIMIT 1", [$run['finding_id']]) : false;
            $deferred = $deferId ? $this->get($deferId) : null;
            $deferredFindings = $deferred === null
                ? (($run['reason'] ?? null) === self::DEFERRED ? [$run['finding_id']] : null)
                : array_column($deferred['members'], 'finding_id');
            $started = $measureFinder === null ? null : hrtime(true);
            $snapshot = $this->finder->forRun($runId, $deferredFindings);
            if ($started !== null) $measureFinder(hrtime(true) - $started);
            $eligible = $this->finder->eligibleOpenProposalFindings();
            return ['version'=>$version, 'deferId'=>$deferId, 'snapshot'=>$snapshot, 'deferred'=>$deferredFindings !== null,
                'eligible'=>$eligible];
        });
    }

    /** Find a replacement even if the original lead no longer owns its run. */
    public function prepareRebuild(string $id): array
    {
        $version = $this->dataVersion();
        return SqliteConnection::readTransactional($this->db, function () use ($id, $version): array {
            $previous = $this->get($id);
            if ($previous === null || $previous['status'] === 'superseded'
                || ($previous['status'] === 'decided' && $previous['decision'] !== 'defer')) {
                throw new \DomainException('changed');
            }
            $members = $previous['members'];
            $lead = $previous['lead_run_id'];
            if (isset($members[$lead])) $members = [$lead=>$members[$lead]] + $members;
            $deferId = $previous['decision'] === 'defer' ? $id : null;
            $coversHold = sprintf(self::REPLACEMENT_COVERS_HOLD, "SELECT 1 FROM json_each(:members) m
                WHERE json_extract(m.value,'$.findingId')=old.finding_id OR json_extract(m.value,'$.host')=old.exact_host");
            foreach ($members as $member) {
                $run = DisclosureStageQueue::currentRun($this->db, $member['finding_id']);
                if ($run === null || $run['finding_id'] !== $member['finding_id'] || !BundleCandidateFinder::beforeWriter($run)) continue;
                $runId = $run['id'];
                $prepared = $this->prepareRefresh($runId);
                $snapshot = $prepared['snapshot'];
                if ($snapshot === null || ($prepared['deferId'] ?: null) !== $deferId) continue;
                if ($snapshot['hash'] !== $id && !$this->db->fetchOne("SELECT 1 FROM disclosure_bundle_proposal WHERE id=:id
                    AND ".$coversHold." AND NOT EXISTS (SELECT 1 FROM disclosure_bundle_proposal
                        WHERE id=:replacement AND decision IN ('bundle','separate'))",
                    ['id'=>$id, 'members'=>ReportRoundCatalog::json($snapshot['input']['members']),
                        'eligible'=>ReportRoundCatalog::json($prepared['eligible']), 'replacement'=>$snapshot['hash']])) continue;
                return [$previous, $runId, ['version'=>$version] + $prepared];
            }
            throw new \DomainException('changed');
        });
    }

    /** Apply a prepared refresh under the stage writer after checking its data version. */
    public function refresh(string $runId, array $prepared): ?array
    {
        ['snapshot'=>$snapshot, 'deferId'=>$deferId, 'deferred'=>$deferred, 'eligible'=>$eligible] = $prepared;
        $proposal = $snapshot === null ? null : $this->persistSnapshot($snapshot, $deferred);
        $members = $snapshot['input']['members'] ?? [];
        if (!$members) {
            $anchor = $this->db->fetchAssociative("SELECT r.finding_id AS findingId, lower(rtrim(d.hostname,'.')) AS host
                FROM disclosure_stage_run r JOIN finding f ON f.id=r.finding_id JOIN domain d ON d.id=f.domain_id
                WHERE r.id=? AND r.rowid=(SELECT MAX(n.rowid) FROM disclosure_stage_run n WHERE n.finding_id=r.finding_id)", [$runId]);
            $members = $anchor ? [$anchor] : [];
        }
        $id = $snapshot['hash'] ?? '';
        // Keep each hold until its replacement covers the remaining members, or fewer than two are eligible in an open proposal.
        $coversHold = sprintf(self::REPLACEMENT_COVERS_HOLD, "SELECT 1 FROM disclosure_bundle_proposal_member m
            JOIN disclosure_bundle_proposal p ON p.id=m.proposal_id
            WHERE m.proposal_id=:replacement AND (m.finding_id=old.finding_id OR m.exact_host=old.exact_host)
            AND (p.status IN ('pending','assessed') OR (p.status='decided' AND p.decision='defer'))");
        $this->db->executeStatement("UPDATE disclosure_bundle_proposal SET status='superseded',revision=revision+1,
            assessment_state=CASE WHEN assessment_state='running' THEN 'manual' ELSE assessment_state END,
            assessment_issue=CASE WHEN assessment_state='running' THEN 'changed' ELSE assessment_issue END
            WHERE id<>:replacement AND (
                (status='decided' AND decision='defer' AND id=:deferred)
                OR (status IN ('pending','assessed') AND id IN (
                    SELECT m.proposal_id FROM disclosure_bundle_proposal_member m
                    WHERE m.run_id IN (:runs) OR m.finding_id IN (:findings)
                        OR (m.exact_host IN (:hosts) AND ".self::MEMBER_WITHOUT_CURRENT_WORK_ITEM.")
                ))
            ) AND ".$coversHold, ['replacement'=>$id, 'deferred'=>$proposal === null ? '' : ($deferId ?: ''),
                'runs'=>[$runId, ...array_column($members, 'runId')], 'findings'=>array_column($members, 'findingId'),
                'hosts'=>array_column($members, 'host'), 'eligible'=>ReportRoundCatalog::json($eligible)],
            ['replacement'=>ParameterType::STRING, 'deferred'=>ParameterType::STRING, 'runs'=>ArrayParameterType::STRING,
                'findings'=>ArrayParameterType::STRING, 'hosts'=>ArrayParameterType::STRING, 'eligible'=>ParameterType::STRING]);
        return $proposal === null ? null : $proposal + ['ready'=>$snapshot['ready']];
    }

    private function persistSnapshot(array $snapshot, bool $deferred): array
    {
        $id = $snapshot['hash'];
        $proposal = $this->get($id);
        if ($proposal === null) {
            $input = $snapshot['input'];
            $this->db->insert('disclosure_bundle_proposal', ['id'=>$id, 'input_hash'=>$id, 'status'=>'pending',
                'lead_run_id'=>$input['lead'], 'input'=>ReportRoundCatalog::json($input), 'created_at'=>time()]);
            foreach ($input['members'] as $member) {
                $this->db->insert('disclosure_bundle_proposal_member', [
                    'proposal_id'=>$id, 'run_id'=>$member['runId'], 'finding_id'=>$member['findingId'], 'exact_host'=>$member['host'],
                    'basis'=>$member['basis'], 'signals'=>ReportRoundCatalog::json($member['evidence']),
                    'evidence_ids'=>ReportRoundCatalog::json(array_keys($member['evidence'])),
                    'counter_evidence_ids'=>ReportRoundCatalog::json($member['counterEvidence']),
                ]);
            }
            $proposal = $this->get($id);
        } elseif ($proposal['status'] === 'superseded') {
            // A previous input may recur. Keep its cost fence and any existing assessment.
            $status = $proposal['decision'] === 'defer' ? 'decided' : ($proposal['assessment_state'] === null ? 'pending' : 'assessed');
            $this->db->update('disclosure_bundle_proposal', ['status'=>$status, 'revision'=>$proposal['revision'] + 1], ['id'=>$id]);
            $proposal = $this->get($id);
        }
        if ($deferred && $proposal['decision'] !== 'defer') {
            $this->record($proposal, 'defer', [], false);
            $proposal = $this->get($id);
        }
        return $proposal;
    }

    public function current(array $proposal): ?array
    {
        $snapshot = $this->finder->forRun($proposal['lead_run_id'],
            $proposal['decision'] === 'defer' ? array_column($proposal['members'], 'finding_id') : null);
        return ($snapshot['hash'] ?? null) === $proposal['input_hash'] ? $snapshot : null;
    }

    public function validate(string $id, int $revision, string $decision, array $selection, bool $automatic = false): array
    {
        $proposal = $this->get($id);
        if ($proposal === null || $proposal['revision'] !== $revision || $proposal['status'] === 'superseded'
            || ($proposal['status'] === 'decided' && $proposal['decision'] !== 'defer')
            || ($snapshot = $this->current($proposal)) === null) {
            throw new \DomainException('changed');
        }
        if (!$snapshot['ready'] && $decision === 'bundle') throw new \DomainException('research_pending');
        if (!in_array($decision, ['bundle','separate','defer'], true) || !array_is_list($selection)) {
            throw new \DomainException('selection');
        }
        $selected = [];
        if ($decision === 'bundle') {
            foreach ($selection as $run) {
                if (!is_string($run) || !isset($proposal['members'][$run]) || isset($selected[$run])) {
                    throw new \DomainException('selection');
                }
                $selected[$run] = true;
            }
            if (count($selected) < 2) throw new \DomainException('selection', self::SELECTION_NEEDS_MEMBERS);
            if ($automatic && (!$this->canAutoApply($proposal) || count($selected) !== count($proposal['members']))) {
                throw new \DomainException('changed');
            }
        } elseif ($selection !== []) {
            throw new \DomainException('selection');
        }
        $members = array_values(array_filter($proposal['input']['members'], static fn (array $m): bool => isset($selected[$m['runId']])));
        usort($members, static fn (array $a, array $b): int => ($b['target'] <=> $a['target']) ?: ($a['host'] <=> $b['host']));
        return [$proposal, $members];
    }

    public function canAutoApply(array $proposal): bool
    {
        if ($proposal['status'] !== 'assessed' || $proposal['assessment_state'] !== 'done' || !$proposal['input']['autoEligible']
            || $proposal['assessment_issue'] !== null || $proposal['cost_microusd'] === null) return false;
        foreach ($proposal['input']['members'] as $snapshot) {
            $member = $proposal['members'][$snapshot['runId']] ?? null;
            if (($member['verdict'] ?? null) !== 'same' || $member['assessment']['counterEvidenceIds']
                || !array_intersect($snapshot['autoEvidenceIds'], $member['assessment']['evidenceIds'])) return false;
        }
        return true;
    }

    /** Record the decision in the same transaction as its effects on the stage runs. */
    public function record(array $proposal, string $decision, array $members, bool $automatic): void
    {
        $id = $proposal['id'];
        foreach ($members as $member) {
            $this->db->update('disclosure_bundle_proposal_member', ['selected'=>1], ['proposal_id'=>$id, 'run_id'=>$member['runId']]);
        }
        $this->db->update('disclosure_bundle_proposal', ['status'=>'decided', 'decision'=>$decision,
            'revision'=>$proposal['revision'] + 1, 'decided_at'=>time(), 'decided_by'=>$automatic ? 'automatic' : 'studio',
            'applied_run_id'=>$members[0]['runId'] ?? null]
            + ($proposal['assessment_state'] === 'running' ? ['assessment_state'=>'manual','assessment_issue'=>'changed'] : []), ['id'=>$id]);
    }
}
