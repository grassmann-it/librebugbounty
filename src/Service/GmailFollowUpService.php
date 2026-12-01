<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Finding;
use Doctrine\DBAL\Connection;

/** Local reminders and the explicit decisions made on them. */
final class GmailFollowUpService
{
    public const REASONS = [
        'fixed' => 'Behoben',
        'not_reproducible' => 'Nicht reproduzierbar',
        'text_bad' => 'Text schlecht',
        'wrong_contact' => 'Falscher Kontakt',
        'do_not_report' => 'Bewusst nicht melden',
        'other' => 'Sonstiges',
    ];
    public const STATUS_LABELS = [
        'draft' => 'Gmail-Entwurf angelegt',
        'replacing' => 'Gmail-Entwurf wird ersetzt',
        'replaced_internal' => 'Gmail-Entwurf intern ersetzt',
        'deleting' => 'Gmail-Löschung wird geprüft',
        'deleted_internal' => 'Gmail-Entwurf intern gelöscht',
        'missing' => 'Gmail-Status ungeklärt',
        'unresolved' => 'Gmail-Status ungeklärt',
        'deleted' => 'Gmail-Entwurf gelöscht',
        'sent' => 'Gmail-Meldung versendet',
    ];

    private const MANUAL_RESPONSE = "EXISTS (SELECT 1 FROM disclosure_activity a
        WHERE a.finding_id=t.finding_id AND a.activity='response'
            AND a.occurred_on>=t.sent_on)";

    public function __construct(
        private readonly Connection $db,
        private readonly RecheckPolicy $rechecks,
        private readonly ReviewDispositionService $review,
        private readonly CaseEmailQueue $emailQueue,
        private readonly ReportWritingStyle $styles,
        private readonly EmailWritingProfileService $profiles,
    ) {}

    public function forFinding(string $finding): array
    {
        if (!$this->available()) return [];
        return $this->db->fetchAllAssociative("SELECT t.*, g.account, g.recipient, g.created_at, g.draft_id, ".self::MANUAL_RESPONSE." AS manual_response
            FROM gmail_draft_follow_up t JOIN gmail_draft_attempt g ON g.attempt_id=t.attempt_id
            WHERE t.finding_id=? ORDER BY g.created_at DESC, t.attempt_id DESC LIMIT 30", [$finding]);
    }

    public function queue(int $page = 1, ?int $now = null): array
    {
        if (!$this->available()) return ['rows' => [], 'next' => false];
        $rows = $this->db->fetchAllAssociative("SELECT t.attempt_id,t.finding_id,t.status,t.due_at,d.hostname
            FROM gmail_draft_follow_up t JOIN finding f ON f.id=t.finding_id JOIN domain d ON d.id=f.domain_id
            WHERE t.resolved_at IS NULL AND (t.status='deleted' OR (
                t.status='sent' AND t.due_at<=? AND t.reply_checked_at>=t.due_at AND t.answered_at IS NULL AND NOT ".self::MANUAL_RESPONSE."
            ))
            ORDER BY t.due_at,t.attempt_id LIMIT 26 OFFSET ?", [$now ?? time(), ($page - 1) * 25]);
        return ['rows' => array_slice($rows, 0, 25), 'next' => count($rows) > 25];
    }

    public function resolve(Finding $finding, string $attempt, array $input, ?int $now = null): ?string
    {
        $now ??= time();
        $reason = $input['reason'] ?? '';
        $feedback = $input['feedback'] ?? '';
        $redraft = $input['redraft'] ?? '';
        if (!is_string($reason) || !is_string($feedback) || !mb_check_encoding($feedback, 'UTF-8')
            || !in_array($redraft, ['', '1'], true) || mb_strlen($feedback) > 4000
            || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/u', $feedback)) {
            throw new FindingFormException('Gmail-Wiedervorlage prüfen.');
        }
        $redraft = $redraft === '1';
        $feedback = trim($feedback);
        $writerPages = $redraft && $reason === 'text_bad' && $feedback !== '' && $this->available()
            && $this->db->fetchOne("SELECT 1 FROM gmail_draft_follow_up WHERE attempt_id=? AND finding_id=? AND status='deleted' AND resolved_at IS NULL",
                [$attempt, $finding->getId()]) ? $this->emailQueue->prepareWriterPages($finding, $this->styles->grantDefault()) : [];
        return $this->db->transactional(function () use ($finding, $attempt, $reason, $feedback, $redraft, $now, $writerPages): ?string {
            if (!$this->available()) throw new FindingFormException('Gmail-Wiedervorlage prüfen.');
            $id = $finding->getId();
            $this->db->executeStatement('UPDATE finding SET id=id WHERE id=?', [$id]);
            $row = $this->db->fetchAssociative("SELECT t.*,g.recipient,g.language,".self::MANUAL_RESPONSE." AS manual_response
                FROM gmail_draft_follow_up t JOIN gmail_draft_attempt g ON g.attempt_id=t.attempt_id
                WHERE t.attempt_id=? AND t.finding_id=?", [$attempt, $id]);
            if (!$row || $row['resolved_at'] !== null) throw new FindingFormException('Die Gmail-Wiedervorlage hat sich geändert.', conflict: true);
            if ($row['status'] === 'sent' && $reason === 'done' && $row['due_at'] !== null && $row['due_at'] <= $now
                && $row['reply_checked_at'] >= $row['due_at'] && $row['answered_at'] === null && !(bool) $row['manual_response']) {
                $this->db->update('gmail_draft_follow_up', ['resolved_at' => $now], ['attempt_id' => $attempt]);
                return null;
            }
            if ($row['status'] === 'deleted' && $reason === 'text_bad' && $feedback === '') {
                throw new FindingFormException('Bitte gib Feedback zum Entwurf ein.', field: 'feedback');
            }
            if ($row['status'] !== 'deleted' || !isset(self::REASONS[$reason])
                || ($redraft && $reason !== 'text_bad')) throw new FindingFormException('Gmail-Wiedervorlage prüfen.');

            $retest = in_array($reason, ['fixed', 'not_reproducible'], true);
            $round = null;
            if ($retest) {
                $this->scheduleRetest($finding, $now);
            } elseif ($reason === 'wrong_contact') {
                $this->returnToContactDecision($id, $row, $now);
            } elseif ($reason === 'do_not_report') {
                $this->review->deferFromDisclosure($id);
            } elseif ($redraft) {
                $round = $this->emailQueue->enqueueReplacement($finding, $row['language'], $attempt, $this->styles, $writerPages);
            }
            $this->db->update('gmail_draft_follow_up', [
                'reason' => $reason, 'feedback' => $feedback === '' ? null : $feedback, 'resolved_at' => $now,
                'retest_requested_at' => $retest ? $now : null,
            ], ['attempt_id' => $attempt]);
            return $round;
        });
    }

    public function stats(): array
    {
        if (!GmailDraftTracking::available($this->db)) return ['reasons' => [], 'text' => []];
        $text = $this->db->fetchAllAssociative("SELECT style_id,writer_model,COUNT(*) AS count FROM gmail_draft_follow_up
            WHERE reason='text_bad' AND status NOT IN ('replacing','deleting','deleted_internal')
            GROUP BY style_id,writer_model ORDER BY count DESC,style_id,writer_model");
        if ($text) {
            $names = array_column($this->profiles->summaries(true), 'name', 'id');
            foreach ($text as &$row) $row['profile_name'] = $names[$row['style_id']] ?? null;
            unset($row);
        }
        return [
            'reasons' => $this->db->fetchAllAssociative("SELECT reason,COUNT(*) AS count FROM gmail_draft_follow_up
                WHERE (status='deleted' OR reason IS NOT NULL) AND status NOT IN ('replacing','deleting','deleted_internal')
                    AND reason IS NOT 'replaced_internal'
                GROUP BY reason ORDER BY count DESC,reason"),
            'text' => $text,
        ];
    }

    public function profileFeedback(string $profile): array
    {
        if (!GmailDraftTracking::available($this->db)) return [];
        return $this->db->fetchAllAssociative("SELECT finding_id,style_revision,writer_model,feedback,resolved_at
            FROM gmail_draft_follow_up WHERE reason='text_bad' AND status NOT IN ('replacing','deleting','deleted_internal') AND style_id=?
            ORDER BY resolved_at DESC,attempt_id DESC LIMIT 30", [$profile]);
    }

    private function available(): bool
    {
        return GmailDraftTracking::available($this->db) && GmailDraftTracking::receiptsAvailable($this->db);
    }

    private function scheduleRetest(Finding $finding, int $now): void
    {
        if (!$this->rechecks->isInScope($finding)) {
            throw new FindingFormException('Für diesen Fall kann derzeit kein Retest vorgemerkt werden.');
        }
        $id = $finding->getId();
        $last = $this->db->fetchOne('SELECT MAX(other.last_retested_at) FROM finding f JOIN finding other ON other.domain_id=f.domain_id WHERE f.id=?', [$id]);
        $due = max($now, $last === false || $last === null ? 0 : strtotime($last) + RecheckPolicy::DOMAIN_MIN_INTERVAL_SECONDS);
        // Keep a nearer due time, including an existing claim's 24-hour lease.
        $dueAt = date('Y-m-d H:i:s', $due);
        $this->db->executeStatement('UPDATE finding SET next_due_at=CASE
            WHEN next_due_at<=? THEN MAX(next_due_at, ?) ELSE ? END WHERE id=?',
            [date('Y-m-d H:i:s', $now + RecheckPolicy::CLAIM_LEASE_HOURS * 3600), $dueAt, $dueAt, $id]);
    }

    private function returnToContactDecision(string $id, array $row, int $now): void
    {
        if ($row['contact_revision'] !== null) {
            $this->db->delete('finding_contact_route', ['finding_id' => $id, 'revision' => $row['contact_revision']]);
        }
        if ($this->db->fetchOne("SELECT 1 FROM sqlite_master WHERE type='table' AND name='contact_work_item'")) {
            $this->db->executeStatement('INSERT INTO contact_work_item (finding_id,added_at) VALUES (?,?)
                ON CONFLICT(finding_id) DO UPDATE SET added_at=excluded.added_at', [$id, $now]);
        }
    }
}
