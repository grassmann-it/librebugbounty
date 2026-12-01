<?php
namespace App\Service;

use App\Dto\FindingReadFilter;
use App\Entity\Finding;
use Doctrine\DBAL\Connection;
use Symfony\Component\Uid\Uuid;

/** Local bookkeeping for manual activities and verified Gmail evidence. */
final class DisclosureRecordService
{
    public const ACTIVITIES = ['reported' => 'Meldung abgegeben', 'response' => 'Antwort erhalten', 'note' => 'Notiz'];
    public const CHANNELS = ['email' => 'E-Mail', 'web' => 'Formular oder Meldeportal', 'phone' => 'Telefon', 'internal' => 'Intern', 'other' => 'Anderer Kanal'];
    public function __construct(private readonly Connection $connection) {}
    public static function available(Connection $connection): bool
    {
        return (int) $connection->fetchOne("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name IN ('disclosure_activity', 'disclosure_reminder')") === 2;
    }
    public static function today(): string { return (new \DateTimeImmutable('now', new \DateTimeZone('Europe/Berlin')))->format('Y-m-d'); }

    /** The tracking transaction has already validated the send evidence under the writer lock. */
    public function recordGmailSent(string $finding, string $attempt, string $recipient, int $timestamp): void
    {
        $this->recordGmailActivity($finding, $attempt, $recipient, $timestamp);
        if (!$this->connection->fetchOne("SELECT 1 FROM sqlite_master WHERE name='disclosure_stage_run'")) return;
        $members = $this->connection->fetchFirstColumn("SELECT m.key FROM disclosure_stage_run r
            JOIN json_each(r.details,'$.members') m JOIN finding f ON f.id=m.key
            WHERE COALESCE(json_extract(r.details,'$.gmailAttemptId'),r.id)=? AND r.finding_id=?
                AND r.stage=5 AND json_type(r.details,'$.reviewHash')='text'", [$attempt, $finding]);
        foreach ($members as $member) {
            $entry = (string)Uuid::v5(Uuid::fromString($attempt), $member);
            $this->recordGmailActivity($member, $entry, $recipient, $timestamp);
        }
    }

    private function recordGmailActivity(string $finding, string $entry, string $recipient, int $timestamp): void
    {
        $sent = (new \DateTimeImmutable('@'.$timestamp))->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i:s');
        $day = (new \DateTimeImmutable('@'.$timestamp))->setTimezone(new \DateTimeZone('Europe/Berlin'))->format('Y-m-d');
        $this->connection->executeStatement("INSERT INTO disclosure_activity
            (id,finding_id,activity,occurred_on,channel,recipient,recorded_at)
            SELECT ?,?,'reported',?,'email',?,? WHERE NOT EXISTS (
                SELECT 1 FROM disclosure_activity WHERE finding_id=? AND activity='reported'
                    AND channel='email' AND occurred_on=? AND lower(recipient)=lower(?)
            ) ON CONFLICT(id) DO NOTHING", [$entry, $finding, $day, $recipient, date('Y-m-d H:i:s'), $finding, $day, $recipient]);
        $this->connection->executeStatement('UPDATE finding SET notified_owner_at=COALESCE(notified_owner_at, ?),
            contacted_at=COALESCE(contacted_at, ?), updated_at=?
            WHERE id=? AND (notified_owner_at IS NULL OR contacted_at IS NULL)', [$sent, $sent, date('Y-m-d H:i:s'), $finding]);
    }
    public function state(Finding $finding): array
    {
        if (!self::available($this->connection)) return ['available' => false, 'activities' => [], 'reminder' => null, 'revision' => 'none'];
        $reminder = $this->connection->fetchAssociative('SELECT * FROM disclosure_reminder WHERE finding_id = ?', [$finding->getId()]);
        return ['available' => true, 'activities' => $this->connection->fetchAllAssociative('SELECT * FROM disclosure_activity WHERE finding_id = ? ORDER BY occurred_on DESC, rowid DESC', [$finding->getId()]), 'reminder' => $reminder ?: null, 'revision' => $reminder['revision'] ?? 'none'];
    }
    public function addActivity(Finding $finding, array $input): void
    {
        $this->assertAvailable();
        $id = $this->text($input['entry_id'] ?? '', 36, 'entry_id');
        $activity = $this->text($input['activity'] ?? '', 16, 'activity');
        $channel = $this->text($input['channel'] ?? '', 16, 'channel');
        $day = $this->day($input['occurred_on'] ?? '', 'occurred_on');
        $recipient = $this->text($input['recipient'] ?? '', 2048, 'recipient');
        $ticket = $this->text($input['ticket'] ?? '', 255, 'ticket');
        $comment = $this->text($input['comment'] ?? '', 4000, 'comment', true);
        if (!Uuid::isValid($id)) throw new FindingFormException('Ungültige Angaben zur Meldeakte.', 'entry_id');
        if (!isset(self::ACTIVITIES[$activity])) throw new FindingFormException('Wähle eine Aktivität aus.', 'activity');
        if (!isset(self::CHANNELS[$channel])) throw new FindingFormException('Wähle einen Kanal aus.', 'channel');
        if ($recipient === '') throw new FindingFormException('Gib einen Empfänger oder Beteiligten an.', 'recipient');
        $data = ['finding_id' => $finding->getId(), 'activity' => $activity, 'occurred_on' => $day, 'channel' => $channel, 'recipient' => $recipient, 'ticket' => $ticket === '' ? null : $ticket, 'comment' => $comment === '' ? null : $comment];
        $this->connection->transactional(function () use ($finding, $id, $data): void {
            $this->lock($finding);
            $existing = $this->connection->fetchAssociative('SELECT finding_id, activity, occurred_on, channel, recipient, ticket, comment FROM disclosure_activity WHERE id = ?', [$id]);
            if ($existing) {
                if ($existing !== $data) throw new FindingFormException('Dieser Verlaufseintrag wurde bereits gespeichert. Prüfe den Verlauf, bevor du einen neuen Eintrag speicherst.', 'entry_id', conflict: true);
                return; // Repeated submission is not a second activity.
            }
            $this->connection->insert('disclosure_activity', ['id' => $id] + $data + ['recorded_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s')]);
        });
    }
    public function reminder(Finding $finding, array $input): void
    {
        $this->assertAvailable();
        $revision = $this->text($input['revision'] ?? '', 36, 'revision');
        $action = $this->text($input['action'] ?? '', 16, 'action');
        if (!in_array($action, ['save', 'complete'], true)) throw new FindingFormException('Ungültige Angaben zur Wiedervorlage.', 'action');
        if ($revision === '') throw new FindingFormException('Ungültige Formularrevision. Bitte lade die Seite neu.', 'revision');
        $day = $action === 'save' ? $this->day($input['due_on'] ?? '', 'due_on') : null;
        $step = $action === 'save' ? $this->text($input['next_step'] ?? '', 255, 'next_step') : null;
        if ($action === 'save' && $step === '') throw new FindingFormException('Gib einen nächsten Schritt für die Wiedervorlage an.', 'next_step');
        $this->connection->transactional(function () use ($finding, $revision, $action, $day, $step): void {
            $this->lock($finding);
            $old = $this->connection->fetchAssociative('SELECT * FROM disclosure_reminder WHERE finding_id = ?', [$finding->getId()]);
            if (!hash_equals($old['revision'] ?? 'none', $revision)) {
                throw new FindingFormException('Die Wiedervorlage wurde inzwischen geändert. Prüfe den angezeigten Termin, bevor du erneut speicherst.', conflict: true);
            }
            $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
            if ($action === 'complete') {
                if (!$old || $old['completed_at'] !== null) throw new FindingFormException('Keine offene Wiedervorlage vorhanden.');
                $this->connection->update('disclosure_reminder', ['completed_at' => $now, 'changed_at' => $now, 'revision' => Uuid::v7()->toRfc4122()], ['finding_id' => $finding->getId()]);
                return;
            }
            $data = ['due_on' => $day, 'next_step' => $step, 'completed_at' => null, 'changed_at' => $now, 'revision' => Uuid::v7()->toRfc4122()];
            if ($old) $this->connection->update('disclosure_reminder', $data, ['finding_id' => $finding->getId()]);
            else $this->connection->insert('disclosure_reminder', ['finding_id' => $finding->getId()] + $data);
        });
    }
    private function assertAvailable(): void
    {
        if (!self::available($this->connection)) throw new FindingFormException('Bitte zuerst die Datenbankmigration für die Meldeakte ausführen.');
    }
    private function lock(Finding $finding): void
    {
        $this->connection->executeStatement('UPDATE finding SET id = id WHERE id = ?', [$finding->getId()]);
        if (!$this->connection->fetchOne('SELECT id FROM finding WHERE id = ?', [$finding->getId()])) throw new FindingFormException('Fall nicht gefunden.');
    }
    private function day(mixed $value, string $field): string
    {
        if (!is_string($value)) throw new FindingFormException('Ungültige Angaben zur Meldeakte.', $field);
        try {
            FindingReadFilter::date($value);
        } catch (\InvalidArgumentException $exception) {
            throw new FindingFormException($exception->getMessage(), $field);
        }
        return $value;
    }
    private function text(mixed $value, int $max, string $field, bool $multiline = false): string
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || mb_strlen($value) > $max || preg_match($multiline ? '/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/u' : '/[\x00-\x1f\x7f]/u', $value)) throw new FindingFormException('Ungültige Angaben zur Meldeakte.', $field);
        return trim($value);
    }
}
