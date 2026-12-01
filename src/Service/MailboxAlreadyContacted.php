<?php

declare(strict_types=1);

namespace App\Service;

use App\Value\RegistrableDomain;
use Doctrine\DBAL\Connection;

/**
 * Hard gate before a new Gmail draft: never prepare a second first contact when a report was already sent to the
 * same mailbox, to another mailbox of the same recipient domain, or about the same registrable website domain.
 */
final class MailboxAlreadyContacted
{
    public const REASON = 'operator_contacted';

    /** @return array{recipient:string,host:string,findingId:string,sentAt:mixed,match:string}|null */
    public static function conflict(Connection $db, string $recipient, string $hostname): ?array
    {
        $recipient = MailboxOpenDrafts::normalize($recipient);
        $mailHost = substr((string) strrchr($recipient, '@'), 1);
        // A shared freemail domain says nothing about the organisation; only the exact mailbox counts there.
        $recipientDomain = self::recipientScope($mailHost);
        $siteDomain = self::registrable($hostname);
        $manual = self::manualConflict($db, $recipient, $recipientDomain, $siteDomain);
        if ($manual !== null) return $manual;
        if (!(bool) $db->fetchOne("SELECT 1 FROM sqlite_master WHERE type='table' AND name='gmail_draft_attempt'")) return null;
        $sent = [];
        $usableAttempt = "g.state<>'deleted_internal' AND COALESCE(g.error_code,'')<>'draft_removed'";
        if (GmailDraftTracking::available($db)) {
            $sent[] = "EXISTS (SELECT 1 FROM gmail_draft_follow_up t WHERE t.attempt_id=g.attempt_id
                AND (t.status='sent' OR t.sent_at IS NOT NULL OR t.sent_message_id IS NOT NULL))";
            $usableAttempt .= " AND NOT EXISTS (SELECT 1 FROM gmail_draft_follow_up t WHERE t.attempt_id=g.attempt_id
                AND t.status IN ('deleted','deleted_internal'))";
        }
        if (GmailReceiptSync::available($db)) {
            $sent[] = "EXISTS (SELECT 1 FROM gmail_sync_receipt s WHERE s.account=g.account AND s.draft_id=g.draft_id
                AND (s.status='sent' OR s.sent_at IS NOT NULL))";
        }
        $sent = $sent ? '('.implode(' OR ', $sent).')' : '0';
        // Finding-level dates still identify the website. A removed attempt needs its own Sent evidence to identify a recipient.
        $rows = $db->fetchAllAssociative('SELECT CASE WHEN ('.$usableAttempt.') OR '.$sent.' THEN g.recipient END AS recipient,
            g.finding_id, d.hostname, g.updated_at
            FROM gmail_draft_attempt g JOIN finding f ON f.id=g.finding_id JOIN domain d ON d.id=f.domain_id
            WHERE '.$sent.' OR f.reported_at IS NOT NULL OR f.contacted_at IS NOT NULL ORDER BY g.updated_at');
        foreach ($rows as $row) {
            $other = MailboxOpenDrafts::normalize((string) $row['recipient']);
            $match = match (true) {
                $other !== '' && $other === $recipient => 'mailbox',
                $recipientDomain !== null && self::recipientScope(substr((string) strrchr($other, '@'), 1)) === $recipientDomain => 'recipient_domain',
                $siteDomain !== null && self::registrable((string) $row['hostname']) === $siteDomain => 'site_domain',
                default => null,
            };
            if ($match !== null) {
                return ['recipient'=>$other, 'host'=>strtolower(rtrim((string) $row['hostname'], '.')),
                    'findingId'=>(string) $row['finding_id'], 'sentAt'=>$row['updated_at'], 'match'=>$match];
            }
        }
        return null;
    }

    public static function manualHistoryAvailable(Connection $db): bool
    {
        return (bool)$db->fetchOne("SELECT 1 FROM sqlite_master WHERE type='table' AND name='manual_sent_contact'");
    }

    /** Match a subsequent Sent import to a single case. */
    public static function manualSentMatch(Connection $db, array $attempt, string $runId): ?array
    {
        $createdAt = strtotime($attempt['created_at']);
        $recipient = MailboxOpenDrafts::normalize($attempt['recipient']);
        if ($createdAt === false || $recipient === '' || $attempt['subject'] === '' || !self::manualHistoryAvailable($db)) return null;
        $rows = $db->fetchAllAssociative('SELECT message_id,sent_at,recipient,additional_recipients FROM manual_sent_contact m
            WHERE subject=:subject AND sent_at>=:created AND sent_at<=:latest
                AND (recipient=:recipient OR EXISTS (
                    SELECT 1 FROM json_each(m.additional_recipients) WHERE value=:recipient))
            LIMIT 2', ['subject'=>$attempt['subject'], 'created'=>$createdAt, 'latest'=>time()+60, 'recipient'=>$recipient]);
        if (count($rows) > 1) throw new \DomainException('sent_evidence_ambiguous');
        if (!$rows || !preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $rows[0]['message_id'])) return null;
        $match = $rows[0];
        $recipients = [$match['recipient'], ...json_decode($match['additional_recipients'], true, flags: JSON_THROW_ON_ERROR)];
        self::assertUnambiguousSentMatch($db, $attempt, $runId, $match['message_id'], $recipients);
        return ['source'=>'manual_sent_contact', 'messageId'=>$match['message_id'], 'sentAt'=>(int)$match['sent_at']];
    }

    public static function assertUnambiguousSentMatch(Connection $db, array $attempt, string $runId, string $messageId, array $recipients): void
    {
        // Members of this run's own bundle share recipient and subject; attempts of deleted cases still count.
        $details = json_decode((string) ($db->fetchOne('SELECT details FROM disclosure_stage_run WHERE id=?', [$runId]) ?: '{}'), true) ?: [];
        $own = array_values(array_unique([(string) $attempt['finding_id'], ...array_map('strval', array_keys($details['members'] ?? []))]));
        if ($db->fetchOne('SELECT 1
            FROM gmail_draft_attempt g
            WHERE g.finding_id NOT IN (SELECT value FROM json_each(?)) AND g.subject=? AND lower(trim(g.recipient)) IN (SELECT value FROM json_each(?))
            LIMIT 1', [ReportRoundCatalog::json($own), $attempt['subject'], ReportRoundCatalog::json($recipients)])
            || self::sentMessageClaimed($db, $messageId, $attempt, $runId)) {
            throw new \DomainException('sent_evidence_ambiguous');
        }
    }

    private static function sentMessageClaimed(Connection $db, string $messageId, array $attempt, string $runId): bool
    {
        if (GmailDraftTracking::available($db) && $db->fetchOne('SELECT 1 FROM gmail_draft_follow_up
            WHERE sent_message_id=? AND (attempt_id<>? OR finding_id<>?) LIMIT 1',
            [$messageId, $attempt['attempt_id'], $attempt['finding_id']])) return true;
        if (GmailReceiptSync::available($db) && $db->fetchOne("SELECT 1 FROM gmail_sync_receipt
            WHERE account=? AND message_id=? AND status='sent'
                AND (NULLIF(finding_id,'')<>? OR NULLIF(draft_id,'')<>?) LIMIT 1",
            [$attempt['account'], $messageId, $attempt['finding_id'], $attempt['draft_id']])) return true;
        // Earlier closures may have recorded the evidence only in the run audit.
        return (bool)$db->fetchOne("SELECT 1 FROM disclosure_stage_run r, json_each(r.history) h
            WHERE r.id<>? AND json_extract(h.value,'$.operation')='close_sent_replacement'
                AND json_extract(h.value,'$.sendEvidence.messageId')=? LIMIT 1", [$runId, $messageId]);
    }

    private static function manualConflict(Connection $db, string $recipient, ?string $recipientDomain, ?string $siteDomain): ?array
    {
        if (!self::manualHistoryAvailable($db)) return null;
        $sitePattern = $siteDomain === null ? null : '~(?<![\pL\pN_-])'.preg_quote($siteDomain, '~').'(?![\pL\pN_-]|\.[\pL\pN_-])~iu';
        foreach ($db->iterateAssociative('SELECT recipient,recipient_domain,subject,sent_at,message_id,additional_recipients
            FROM manual_sent_contact ORDER BY sent_at,message_id') as $row) {
            $addresses = [$row['recipient'], ...json_decode($row['additional_recipients'], true, flags: JSON_THROW_ON_ERROR)];
            $evidence = ['recipient'=>$row['recipient'], 'host'=>'', 'findingId'=>'', 'sentAt'=>$row['sent_at'],
                'messageId'=>$row['message_id']];
            if ($recipient !== '' && in_array($recipient, $addresses, true)) {
                return ['recipient'=>$recipient, 'match'=>'mailbox'] + $evidence;
            }
            if ($recipientDomain !== null) {
                foreach ($addresses as $index => $address) {
                    $domain = $index === 0 ? $row['recipient_domain'] : substr((string)strrchr($address, '@'), 1);
                    if (self::recipientScope($domain) === $recipientDomain) {
                        return ['recipient'=>$address, 'match'=>'recipient_domain'] + $evidence;
                    }
                }
            }
            if ($sitePattern !== null && preg_match($sitePattern, $row['subject'])) {
                return ['host'=>$siteDomain, 'match'=>'site_domain'] + $evidence;
            }
        }
        return null;
    }

    private static function recipientScope(string $host): ?string
    {
        $domain = self::registrable($host);
        return $domain !== null && !ContactSelection::freemail($host) && !ContactSelection::freemail($domain) ? $domain : null;
    }

    private static function registrable(string $host): ?string
    {
        $host = strtolower(rtrim(trim($host), '.'));
        if ($host === '') return null;
        return RegistrableDomain::forHost(preg_replace('/^www\./', '', $host)) ?? $host;
    }
}
