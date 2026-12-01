<?php

declare(strict_types=1);

namespace App\Service;

use Doctrine\DBAL\Connection;

/**
 * Unsent LBB Gmail drafts per recipient mailbox. A second case must not get its own draft to a mailbox that already
 * holds an open draft of another case; the operator bundles or replaces instead. Read-only: nothing is changed here.
 */
final class MailboxOpenDrafts
{
    public const REASON = 'mailbox_has_open_draft';

    /**
     * Verified drafts and creates that may already exist (pending, uncertain, or a stored draft whose readback failed),
     * without any sent, deleted or contacted evidence.
     */
    private const OPEN = "(g.state='verified' OR (g.state IN ('pending','uncertain') AND g.safe_to_retry=0)
            OR (g.state='verification_failed' AND g.safe_to_retry=0 AND g.draft_id IS NOT NULL))
        AND COALESCE(g.error_code,'') NOT IN ('draft_sent','draft_removed')
        AND f.reported_at IS NULL AND f.contacted_at IS NULL AND f.notified_owner_at IS NULL";

    /**
     * The oldest open draft of another case to this mailbox, or null.
     *
     * @param list<string> $ownFindings the lead case and its bundle members
     */
    public static function conflict(Connection $db, string $recipient, array $ownFindings): ?array
    {
        $recipient = self::normalize($recipient);
        if ($recipient === '' || !self::available($db)) return null;
        $own = array_values(array_unique(array_filter($ownFindings, 'is_string')));
        $sql = self::select($db).' AND lower(trim(g.recipient))=?'
            .($own === [] ? '' : ' AND g.finding_id NOT IN ('.implode(',', array_fill(0, count($own), '?')).')')
            .' ORDER BY g.created_at, g.rowid LIMIT 1';
        $row = $db->fetchAssociative($sql, [$recipient, ...$own]);
        return $row === false ? null : self::describe($row);
    }

    /** Mailboxes with open drafts of more than one case, each with its drafts oldest first. */
    public static function pairs(Connection $db): array
    {
        if (!self::available($db)) return [];
        $rows = $db->fetchAllAssociative(self::select($db).' ORDER BY lower(trim(g.recipient)), g.created_at, g.rowid');
        $byMailbox = [];
        foreach ($rows as $row) $byMailbox[self::normalize($row['recipient'])][] = self::describe($row);
        $pairs = [];
        foreach ($byMailbox as $mailbox => $drafts) {
            if (count(array_unique(array_column($drafts, 'findingId'))) < 2) continue;
            $pairs[] = ['recipient'=>$mailbox, 'drafts'=>$drafts];
        }
        return $pairs;
    }

    public static function normalize(string $recipient): string
    {
        return strtolower(trim($recipient));
    }

    /** @return list<string> */
    public static function recipients(Connection $db): array
    {
        if (!self::available($db)) return [];
        return array_values(array_unique(array_map(self::normalize(...), array_column($db->fetchAllAssociative(self::select($db)), 'recipient'))));
    }

    private static function available(Connection $db): bool
    {
        return (bool)$db->fetchOne("SELECT 1 FROM sqlite_master WHERE type='table' AND name='gmail_draft_attempt'");
    }

    private static function select(Connection $db): string
    {
        $sql = 'SELECT g.attempt_id, g.finding_id, g.recipient, g.state, g.draft_id, g.created_at, d.hostname
            FROM gmail_draft_attempt g JOIN finding f ON f.id=g.finding_id JOIN domain d ON d.id=f.domain_id
            WHERE '.self::OPEN;
        if (GmailDraftTracking::available($db)) {
            $sql .= " AND NOT EXISTS (SELECT 1 FROM gmail_draft_follow_up t WHERE t.attempt_id=g.attempt_id
                AND (t.status IN ('sent','deleted','deleted_internal') OR t.sent_at IS NOT NULL OR t.sent_message_id IS NOT NULL))";
        }
        if (GmailReceiptSync::available($db)) {
            // A receipt belongs to the draft by Gmail account and draft ID; its finding ID may be empty.
            $sql .= " AND NOT EXISTS (SELECT 1 FROM gmail_sync_receipt s WHERE s.account=g.account
                AND s.draft_id=g.draft_id AND (s.finding_id IS NULL OR s.finding_id='' OR s.finding_id=g.finding_id)
                AND (s.status IN ('sent','deleted','deleted_internal') OR s.sent_at IS NOT NULL))";
        }
        return $sql;
    }

    private static function describe(array $row): array
    {
        return [
            'attemptId'=>$row['attempt_id'], 'findingId'=>$row['finding_id'], 'host'=>strtolower(rtrim((string)$row['hostname'], '.')),
            'recipient'=>self::normalize($row['recipient']), 'state'=>$row['state'], 'draftId'=>$row['draft_id'],
            'createdAt'=>$row['created_at'],
        ];
    }
}
