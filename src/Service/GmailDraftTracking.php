<?php

declare(strict_types=1);

namespace App\Service;

use Doctrine\DBAL\Connection;

/** The Watch worker polls durable, locally verified receipts one at a time. */
final class GmailDraftTracking
{
    public const UNSETTLED = ['missing', 'unresolved'];

    private const ATTEMPTS = "SELECT g.*, t.status AS tracking_status, t.checked_at AS tracking_checked_at, d.hostname
        FROM gmail_draft_attempt g JOIN finding f ON f.id=g.finding_id JOIN domain d ON d.id=f.domain_id
        LEFT JOIN gmail_draft_follow_up t ON t.attempt_id=g.attempt_id
        WHERE g.account=? AND g.state NOT IN ('deleted_internal','missing_external') AND g.draft_id IS NOT NULL AND g.message_id IS NOT NULL";

    private readonly string $account;

    public function __construct(
        private readonly Connection $db,
        private readonly GmailDraftGatewayInterface $gateway,
        private readonly SettingsService $settings,
        private readonly DisclosureRecordService $disclosures,
        string $account = '',
    ) {
        $this->account = strtolower(trim($account));
    }

    public function pending(): bool
    {
        return $this->candidate(time()) !== false;
    }

    public function once(?int $now = null): ?array
    {
        if (!self::available($this->db)) return null;
        $now ??= time();
        $row = $this->db->transactional(function () use ($now) {
            $this->db->executeStatement('UPDATE gmail_draft_follow_up SET checked_at=checked_at WHERE 0');
            $row = $this->candidate($now);
            if ($row === false) return null;
            if ($row['tracking_status'] === null) self::register($this->db, $row);
            $this->db->update('gmail_draft_follow_up', ['checked_at' => $now], ['attempt_id' => $row['attempt_id']]);
            return $row;
        });
        return $row === null ? null : $this->poll($row, $now);
    }

    public function resyncCandidates(string $status): array
    {
        if (!in_array($status, self::UNSETTLED, true) || !filter_var($this->account, FILTER_VALIDATE_EMAIL)
            || !self::available($this->db) || !self::receiptsAvailable($this->db)) return [];
        return $this->db->fetchAllAssociative(self::ATTEMPTS." AND t.status=? ORDER BY d.hostname,g.attempt_id", [$this->account, $status]);
    }

    public function resync(string $attempt, string $status, ?int $now = null): string
    {
        if (!in_array($status, self::UNSETTLED, true) || !$this->gateway->configured()
            || !self::available($this->db) || !self::receiptsAvailable($this->db)) return 'unavailable';
        $now ??= time();
        if (GmailReceiptSync::retryAt($this->db, $this->account) > $now) return 'busy';
        $row = $this->db->transactional(function () use ($attempt, $status, $now): array|false {
            $this->db->executeStatement('UPDATE gmail_draft_follow_up SET checked_at=checked_at WHERE 0');
            $row = $this->db->fetchAssociative(self::ATTEMPTS.' AND t.status=? AND g.attempt_id=?', [$this->account, $status, $attempt]);
            if ($row) $this->db->update('gmail_draft_follow_up', ['checked_at'=>$now], ['attempt_id'=>$attempt]);
            return $row;
        });
        return $row ? $this->poll($row, $now)['state'] : 'changed';
    }

    /** Record Sent evidence recovered by a confirmed deletion readback. */
    public function recordRecoveredSend(array $evidence): string
    {
        $recipient = $evidence['recipient'] ?? null;
        if (($evidence['ok'] ?? null) !== true || ($evidence['state'] ?? null) !== 'sent'
            || ($evidence['account'] ?? null) !== $this->account || !is_string($recipient)
            || !filter_var($recipient, FILTER_VALIDATE_EMAIL) || !self::available($this->db) || !self::receiptsAvailable($this->db)) {
            return 'unavailable';
        }
        foreach (['attempt_id', 'draft_id', 'content_sha256'] as $key) {
            if (!is_string($evidence[$key] ?? null)) return 'unavailable';
        }
        return $this->db->transactional(function () use ($evidence, $recipient): string {
            $attempt = $evidence['attempt_id'];
            $this->db->executeStatement('UPDATE gmail_draft_follow_up SET checked_at=checked_at WHERE attempt_id=?', [$attempt]);
            $row = $this->db->fetchAssociative(self::ATTEMPTS.' AND g.attempt_id=? AND g.draft_id=? AND g.content_sha256=?',
                [$this->account, $attempt, $evidence['draft_id'], $evidence['content_sha256']]);
            if (!$row) return 'unavailable';
            self::register($this->db, $row);
            $current = $this->db->fetchAssociative('SELECT * FROM gmail_draft_follow_up WHERE attempt_id=?', [$attempt]);
            if (!$current || $current['status'] === 'deleted_internal') return 'unavailable';
            if ($current['status'] === 'sent') {
                return $current['sent_message_id'] === ($evidence['message_id'] ?? null)
                    && $current['thread_id'] === ($evidence['thread_id'] ?? null) ? 'sent' : 'unavailable';
            }
            return $this->recordSent(array_replace($row, ['recipient'=>$recipient]), $current, $evidence, time());
        });
    }

    private function poll(array $row, int $now): array
    {
        $requestStarted = time();
        try {
            $request = ['version' => 1, 'operation' => 'track']
                + array_intersect_key($row, array_flip(['attempt_id', 'account', 'case_key', 'content_sha256']));
            $result = $this->gateway->track($request);
        } catch (\Throwable) {
            // No provider error payload, credentials or mail data enter logs.
            GmailReceiptSync::noteDraftCheck($this->db, $this->account, $now, $row['tracking_status'], 'unavailable');
            return ['job' => $row['attempt_id'], 'state' => 'unavailable'];
        }
        if ($rateLimit = GmailRateLimited::fromResponse($result)) {
            GmailReceiptSync::defer($this->db, $this->account, $now + max(0, time() - $requestStarted), $rateLimit->retryAfter);
            $this->db->update('gmail_draft_follow_up', ['checked_at'=>$row['tracking_checked_at']],
                ['attempt_id'=>$row['attempt_id'], 'checked_at'=>$now]);
            return ['job'=>$row['attempt_id'], 'state'=>'busy'];
        }
        $state = $this->apply($row, $result, $now);
        GmailReceiptSync::noteDraftCheck($this->db, $this->account, $now, $row['tracking_status'], $state, $result);
        return ['job' => $row['attempt_id'], 'state' => $state];
    }

    public static function available(Connection $db): bool
    {
        return (bool) $db->fetchOne("SELECT 1 FROM sqlite_master WHERE type='table' AND name='gmail_draft_follow_up'");
    }

    public static function receiptsAvailable(Connection $db): bool
    {
        return (bool) $db->fetchOne("SELECT 1 FROM sqlite_master WHERE type='table' AND name='gmail_draft_attempt'");
    }

    public static function unsettled(Connection $db, string $finding): bool
    {
        return self::available($db) && (bool)$db->fetchOne("SELECT 1 FROM gmail_draft_follow_up
            WHERE finding_id=? AND status IN ('missing','unresolved') LIMIT 1", [$finding]);
    }

    /** Freeze writing and contact provenance at creation, with a fallback for older receipts. */
    public static function register(Connection $db, array $row, ?string $contactRevision = null, bool $replacement = false,
        bool $preserveEvaluation = false): void
    {
        if (!$db->fetchOne('SELECT 1 FROM finding WHERE id=?', [$row['finding_id']])) return;
        $model = null;
        $style = [];
        $source = explode(':', $row['fingerprint']);
        if (count($source) === 5 && $source[0] === 'round-v1'
            && $db->fetchOne("SELECT 1 FROM sqlite_master WHERE type='table' AND name='ai_text_job'")) {
            $configs = $db->fetchFirstColumn('WITH RECURSIVE lineage(id,round_id,parent_id,config,depth) AS (
                SELECT j.id,j.round_id,j.parent_id,j.config,0 FROM ai_text_job j JOIN ai_text_round r ON r.id=j.round_id
                    WHERE j.id=? AND r.id=? AND r.finding_id=?
                UNION ALL
                SELECT p.id,p.round_id,p.parent_id,p.config,l.depth+1 FROM lineage l JOIN ai_text_job p
                    ON p.round_id=l.round_id AND p.id=l.parent_id WHERE l.depth<100
            ) SELECT config FROM lineage ORDER BY depth', [$source[2], $source[1], $row['finding_id']]);
            foreach ($configs as $config) {
                $config = json_decode($config, true);
                if (!is_array($config)) continue;
                $style = $style ?: ($config['writingStyle'] ?? $config['compositionStyle'] ?? []);
                $model ??= $config['profile']['model'] ?? $config['manual']['model'] ?? null;
            }
        }
        $createdAt = strtotime($row['created_at']);
        if ($contactRevision === null && $createdAt !== false && ContactRouteService::available($db)) {
            $contactRevision = $db->fetchOne("SELECT revision FROM finding_contact_route
                WHERE finding_id=? AND channel='email' AND lower(destination)=lower(?) AND changed_at<=?",
                [$row['finding_id'], $row['recipient'], date('Y-m-d H:i:s', $createdAt)]) ?: null;
        }
        $conflict = $replacement ? "DO UPDATE SET status=excluded.status,reason=excluded.status,checked_at=NULL,due_at=NULL,
            feedback=NULL,resolved_at=NULL,retest_requested_at=NULL,writer_model=excluded.writer_model,style_id=excluded.style_id,
            style_revision=excluded.style_revision,style_hash=excluded.style_hash,contact_revision=excluded.contact_revision" : 'DO NOTHING';
        if ($replacement && $preserveEvaluation) {
            $conflict .= " WHERE gmail_draft_follow_up.feedback IS NULL AND gmail_draft_follow_up.resolved_at IS NULL
                AND gmail_draft_follow_up.retest_requested_at IS NULL
                AND (gmail_draft_follow_up.reason IS NULL OR gmail_draft_follow_up.reason='replaced_internal')";
        }
        $db->executeStatement("INSERT INTO gmail_draft_follow_up (attempt_id,finding_id,status,writer_model,style_id,style_revision,style_hash,contact_revision)
            VALUES (?,?,?,?,?,?,?,?) ON CONFLICT(attempt_id) ".$conflict, [
            $row['attempt_id'], $row['finding_id'], $replacement ? 'replaced_internal' : 'draft',
            $model, $style['id'] ?? $row['profile_id'] ?? EmailWritingProfileService::BUILTIN,
            $style['revision'] ?? $row['profile_revision'] ?? 1, $style['hash'] ?? $row['profile_sha256'] ?? '', $contactRevision,
        ]);
    }

    private function candidate(int $now): array|false
    {
        if (!filter_var($this->account, FILTER_VALIDATE_EMAIL) || !$this->gateway->configured()
            || !self::available($this->db) || !self::receiptsAvailable($this->db)
            || GmailReceiptSync::retryAt($this->db, $this->account) > $now) return false;
        $cutoff = $now - 60 * $this->settings->gmailTrackingIntervalMinutes();
        return $this->db->fetchAssociative(self::ATTEMPTS." AND (g.state='verified' OR t.attempt_id IS NOT NULL)
                AND (t.checked_at IS NULL OR t.checked_at<=?) AND t.answered_at IS NULL
                AND (t.status IS NULL OR t.status NOT IN ('deleting','deleted_internal'))
                AND (t.status IS NULL OR t.status<>'sent' OR (t.resolved_at IS NULL AND NOT EXISTS (
                    SELECT 1 FROM disclosure_activity a WHERE a.finding_id=t.finding_id AND a.activity='response' AND a.occurred_on>=t.sent_on
                )))
            ORDER BY t.checked_at, g.created_at, g.attempt_id LIMIT 1", [$this->account, $cutoff]);
    }

    private function apply(array $row, array $result, int $now): string
    {
        $state = $result['state'] ?? null;
        if (($result['ok'] ?? false) !== true || !in_array($state, ['exists', 'missing', 'deleted', 'sent', 'unresolved'], true)) return 'unavailable';
        foreach (['attempt_id', 'account', 'content_sha256', 'draft_id'] as $key) {
            if (($result[$key] ?? null) !== $row[$key]) return 'unavailable';
        }

        return $this->db->transactional(function () use ($row, $result, $state, $now): string {
            $id = $row['attempt_id'];
            $this->db->executeStatement('UPDATE gmail_draft_follow_up SET checked_at=checked_at WHERE attempt_id=?', [$id]);
            $current = $this->db->fetchAssociative('SELECT * FROM gmail_draft_follow_up WHERE attempt_id=?', [$id]);
            if (!$current || $current['checked_at'] === null || (int) $current['checked_at'] !== $now
                || !$this->db->fetchOne('SELECT 1 FROM gmail_draft_attempt WHERE attempt_id=? AND draft_id=? AND content_sha256=?',
                    [$id, $row['draft_id'], $row['content_sha256']])) return 'unavailable';
            if (in_array($current['status'], ['deleting', 'deleted_internal'], true)) return $current['status'];
            if ($state === 'sent') return $this->recordSent($row, $current, $result, $now);
            if (in_array($current['status'], ['sent', 'replacing', 'missing_external'], true)
                || ($current['resolved_at'] !== null && $state !== 'exists')) return $current['status'];

            if ($state === 'deleted' && in_array($current['status'], self::UNSETTLED, true)) return $current['status'];
            $status = match ($state) {
                'exists' => 'draft',
                'missing', 'unresolved' => $current['status'] === 'deleted' ? 'deleted' : $state,
                default => $state,
            };
            $deadline = $status === 'deleted' ? ($current['due_at'] ?? $now + 86400 * $this->settings->gmailDeletedReminderDays()) : null;
            $this->db->update('gmail_draft_follow_up', ['status' => $status, 'due_at' => $deadline], ['attempt_id' => $id]);
            if ($state === 'exists' && $row['error_code'] === 'draft_removed') {
                $this->db->executeStatement("UPDATE gmail_draft_attempt SET state='verified',error_code=NULL,receipt_revision=receipt_revision+1,updated_at=?
                    WHERE attempt_id=? AND error_code='draft_removed'", [date(DATE_ATOM, $now), $id]);
                DisclosureStageQueue::restoreFoundDraft($this->db, $id, $now);
            }
            return $status;
        });
    }

    private function recordSent(array $row, array $current, array $result, int $now): string
    {
        $sentAt = $result['sent_at'] ?? null;
        $thread = $result['thread_id'] ?? null;
        $message = $result['message_id'] ?? null;
        $match = $result['sent_match'] ?? null;
        $createdAt = strtotime($row['created_at']);
        if (!is_int($sentAt) || $createdAt === false || $sentAt < $createdAt || $sentAt > $now + 60
            || !is_string($thread) || !preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $thread)
            || !is_string($message) || !preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $message)
            || !in_array($match, ['draft_message_id', 'lbb_marker', 'recipient_subject'], true)) return 'unavailable';
        // Imported Sent matches have a message ID but no thread ID until the next successful poll.
        if ($current['sent_at'] !== null && ($current['sent_message_id'] !== $message
            || ($current['thread_id'] !== null && $current['thread_id'] !== $thread))) return 'unavailable';

        $reply = $result['answered_at'] ?? null;
        $replyChecked = ($result['reply_checked'] ?? false) === true;
        if ($reply !== null && (!$replyChecked || !is_int($reply) || $reply < $sentAt || $reply > $now + 60)) return 'unavailable';
        // Preserve a due date once the thread has been read successfully. A positive reply removes the reminder.
        $dueAt = $reply === null ? ($current['status'] === 'sent' ? $current['due_at'] : null) : null;
        if ($reply === null && ($replyChecked || $match === 'recipient_subject') && $dueAt === null) {
            $dueAt = $sentAt + 86400 * $this->settings->gmailFollowUpDays();
        }
        if ($current['status'] !== 'sent') {
            $this->disclosures->recordGmailSent($row['finding_id'], $row['attempt_id'], $row['recipient'], $sentAt);
            GmailReceiptSync::rememberSentDraft($this->db, $row, $message, $match, $sentAt);
        }
        $this->db->update('gmail_draft_follow_up', [
            'status' => 'sent', 'sent_at' => $sentAt, 'sent_on' => (new \DateTimeImmutable('@'.$sentAt))->setTimezone(new \DateTimeZone('Europe/Berlin'))->format('Y-m-d'),
            'sent_message_id' => $message, 'thread_id' => $thread,
            'sent_match' => $current['sent_match'] ?? $match, 'contact_evidence' => 'recipient_after_draft', 'content_verified' => 0,
            'answered_at' => $reply, 'due_at' => $dueAt,
            'reply_checked_at' => $replyChecked ? $now : $current['reply_checked_at'],
            // A late SENT match supersedes any deletion reminder. Its editorial history remains useful.
            'resolved_at' => $current['status'] === 'sent' ? $current['resolved_at'] : null,
        ], ['attempt_id' => $row['attempt_id']]);
        return 'sent';
    }
}
