<?php

declare(strict_types=1);

namespace App\Service;

use Doctrine\DBAL\{ArrayParameterType, Connection};

/** Compare a stage's frozen report selection with the current projection. */
final class DisclosureClaimChanges
{
    /** Find earlier snapshots to which a pending Error Lead added a selected claim. */
    public static function beforeAcceptedErrorLead(Connection $db, string $finding, string $snapshot, array $observations): array
    {
        return $db->fetchFirstColumn(<<<SQL
            SELECT previous.snapshot_sha256 FROM finding_report_current current
            JOIN finding_report_revision previous ON previous.finding_id=current.finding_id AND previous.revision<current.revision
            WHERE current.finding_id=:finding AND current.snapshot_sha256=:snapshot AND current.is_current=1 AND current.gate='eligible'
                AND EXISTS (
                    SELECT 1 FROM json_each(current.snapshot_json,'$.claims') selected
                    JOIN finding_claim_revision h ON h.finding_id=current.finding_id
                        AND h.claim=json_extract(selected.value,'$.claim') AND h.revision=json_extract(selected.value,'$.revision')
                    JOIN error_lead_proposal p ON p.observation_id=h.observation_id AND h.reason=:acceptedReason||p.id
                        AND p.artifact_sha256=json_extract(selected.value,'$.artifactSha256')
                    WHERE p.decision='accepted' AND p.observation_id IN (:observations) AND h.source='manual'
                        AND json_extract(selected.value,'$.reportSelected')=1
                        AND NOT EXISTS (
                            SELECT 1 FROM json_each(previous.snapshot_json,'$.claims') old
                            WHERE json_extract(old.value,'$.claim')=h.claim AND json_extract(old.value,'$.reportSelected')=1
                        )
                )
            SQL, ['finding'=>$finding, 'snapshot'=>$snapshot, 'observations'=>$observations,
                'acceptedReason'=>ErrorLeadReview::ACCEPTED_PROPOSAL_REASON_PREFIX], ['observations'=>ArrayParameterType::STRING]);
    }

    public static function candidatesSql(): string
    {
        $before = self::selectionSql('previous');
        $after = self::selectionSql('current');

        // Legacy stages pin the lead's snapshot only. For their bundle members use the report revision at initial writer enqueue.
        return <<<SQL
            SELECT r.* FROM disclosure_stage_run r
            JOIN contact_work_item work ON work.finding_id=r.finding_id
            JOIN ai_text_job w ON w.id=json_extract(r.details,'$.writer')
            JOIN ai_text_round t ON t.id=w.round_id AND t.id=json_extract(r.details,'$.round')
            WHERE r.stage>=3 AND r.state IN ('running','waiting','blocked','done')
                AND COALESCE(r.reason,'') NOT IN ('held','deferred','duplicate','merged_into','duplicate_finding',
                    'operator_contacted','follow_up_contact','draft_sent','draft_removed','gmail_changed_by_user')
                AND (w.state='done' OR (w.kind IN ('revision','edit') AND EXISTS (
                    SELECT 1 FROM ai_text_job j WHERE j.round_id=w.round_id AND j.kind='writer' AND j.state='done')))
                AND t.state NOT IN ('superseded','contact_changed')
                AND json_type(r.details,'$.replaceRequest') IS NULL AND json_type(r.details,'$.deleteRequest') IS NULL
                AND (json_type(r.details,'$.gmailDispatch') IS NULL OR (r.stage=5 AND r.state='done'))
                AND NOT EXISTS (SELECT 1 FROM disclosure_stage_run newer WHERE newer.finding_id=r.finding_id AND newer.rowid>r.rowid)
                AND EXISTS (
                    SELECT 1 FROM finding_report_current current
                    JOIN finding_report_revision previous ON previous.finding_id=current.finding_id AND previous.revision=(
                        SELECT revision FROM finding_report_revision h WHERE h.finding_id=current.finding_id AND
                            CASE WHEN current.finding_id=r.finding_id THEN
                                h.snapshot_sha256=COALESCE(json_extract(r.details,'$.claimSnapshots.'||current.finding_id),
                                    json_extract(r.details,'$.snapshot'))
                            WHEN json_type(r.details,'$.claimSnapshots.'||current.finding_id)='text' THEN
                                h.snapshot_sha256=json_extract(r.details,'$.claimSnapshots.'||current.finding_id)
                            ELSE unixepoch(h.created_at)<=(SELECT MIN(j.created_at) FROM ai_text_job j
                                WHERE j.round_id=w.round_id AND j.kind='writer') END
                        ORDER BY revision DESC LIMIT 1
                    )
                    WHERE current.finding_id IN (
                        SELECT r.finding_id UNION ALL SELECT key FROM json_each(r.details,'$.members'))
                    AND current.is_current=1 AND (current.gate='eligible' OR json_extract(r.details,'$.pilotSql')=1)
                    AND current.revision<>previous.revision AND ($before)<>($after)
                )
            SQL;
    }

    private static function selectionSql(string $revision): string
    {
        return <<<SQL
            SELECT json_group_array(code) FROM (
                SELECT 'claim:'||json_extract(value,'$.claim') AS code FROM json_each($revision.snapshot_json,'$.claims')
                    WHERE json_extract(value,'$.reportSelected')=1
                UNION
                SELECT 'component:'||json_extract(value,'$.code') FROM json_each($revision.snapshot_json,'$.components')
                ORDER BY code
            )
            SQL;
    }
}
