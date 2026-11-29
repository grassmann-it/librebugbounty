<?php
use App\Service\DisclosureRecordService;
$recordToday = DisclosureRecordService::today();
$recordReminder = $disclosureRecord['reminder'];
$activityError = $errorForForm('activity');
$reminderError = $errorForForm('reminder');
$completeError = $errorForForm('reminder-complete');
$activityDraft = $activityError['draft'] ?? [
    'occurred_on' => $recordToday,
    'channel' => $contactRoute['selected']['channel'] ?? 'email',
    'recipient' => $contactRoute['selected']['destination'] ?? '',
];
$reminderDraft = $reminderError['draft'] ?? [
    'due_on' => $recordReminder['due_on'] ?? $recordToday,
    'next_step' => $recordReminder['next_step'] ?? '',
];
$reminderRevision = ($reminderError['conflict'] ?? false) || ($reminderError['field'] ?? null) === 'revision'
    ? $disclosureRecord['revision']
    : ($reminderDraft['revision'] ?? $disclosureRecord['revision']);
$activityDayType = ($activityError['field'] ?? null) === 'occurred_on' && ($activityDraft['occurred_on'] ?? '') !== '' ? 'text' : 'date';
$reminderDayType = ($reminderError['field'] ?? null) === 'due_on' && ($reminderDraft['due_on'] ?? '') !== '' ? 'text' : 'date';
$entryId = $activityDraft['entry_id'] ?? '';
if (($activityError['field'] ?? null) === 'entry_id' || !\Symfony\Component\Uid\Uuid::isValid($entryId)) {
    $entryId = \Symfony\Component\Uid\Uuid::v7()->toRfc4122();
}
?>
<section class="studio-work-card studio-disclosure-record" id="meldung" aria-labelledby="disclosure-record-title" tabindex="-1" data-disclosure-record>
  <p class="studio-follow-up-step"><?= $escape($t('Schritte 3 und 4 · Dokumentieren und planen')) ?></p>
  <h2 id="disclosure-record-title"><?= $escape($t('Meldung & Verlauf')) ?></h2>
  <p class="studio-detail-hint"><?= $escape($t('Nur dokumentieren, nicht versenden. Historische Kontakt- und Versandmarkierungen bleiben unverändert. Wiedervorlagen sind manuell und lösen keine Prüfungen oder Nachrichten aus.')) ?></p>
  <?php $showFormError($errorForForm('disclosure'), 'record-form'); ?>
  <?php if (!$disclosureRecord['available']): ?>
    <?php if ($activityError || $reminderError || $completeError): ?>
      <?php $showFormError($activityError ?? $reminderError ?? $completeError, 'record-unavailable'); ?>
    <?php else: ?><p><?= $escape($t('Bitte zuerst die Datenbankmigration für die Meldeakte ausführen.')) ?></p><?php endif; ?>
  <?php else: ?>
    <div class="studio-follow-up-grid">
      <div>
        <h3><?= $escape($t('Aktivität festhalten')) ?></h3>
        <p class="studio-detail-hint"><?= $escape($t('Hier wird eine bereits erfolgte Aktivität protokolliert. Das Speichern sendet keine Nachricht.')) ?></p>
        <form method="post" action="<?= $escape($findingPath) ?>/disclosure-record" data-disclosure-activity>
          <?= $csrfField('finding_disclosure_record_'.$finding->getId()) ?><?= $returnField ?>
          <input type="hidden" name="kind" value="activity"><input type="hidden" name="entry_id" value="<?= $escape($entryId) ?>">
          <?php if (!in_array($activityError['field'] ?? null, ['activity', 'occurred_on', 'channel', 'recipient', 'ticket', 'comment'], true)) $showFormError($activityError, 'record-activity-form'); ?>
          <label for="record-activity"><?= $escape($t('Aktivität')) ?></label><select id="record-activity" name="activity"<?= $fieldErrorAttributes($activityError, 'activity', 'record-activity') ?>><?php foreach (DisclosureRecordService::ACTIVITIES as $value => $label): ?><option value="<?= $value ?>"<?= ($activityDraft['activity'] ?? '') === $value ? ' selected' : '' ?>><?= $escape($t($label)) ?></option><?php endforeach; ?></select>
          <?php $showFormError($activityError, 'record-activity', 'activity'); ?>
          <label for="record-day"><?= $escape($t('Datum')) ?></label><input id="record-day" name="occurred_on" type="<?= $activityDayType ?>" value="<?= $escape($activityDraft['occurred_on'] ?? '') ?>" required<?= $fieldErrorAttributes($activityError, 'occurred_on', 'record-day') ?>>
          <?php $showFormError($activityError, 'record-day', 'occurred_on'); ?>
          <label for="record-channel"><?= $escape($t('Kanal')) ?></label><select id="record-channel" name="channel"<?= $fieldErrorAttributes($activityError, 'channel', 'record-channel') ?>><?php foreach (DisclosureRecordService::CHANNELS as $value => $label): ?><option value="<?= $value ?>"<?= ($activityDraft['channel'] ?? '') === $value ? ' selected' : '' ?>><?= $escape($t($label)) ?></option><?php endforeach; ?></select>
          <?php $showFormError($activityError, 'record-channel', 'channel'); ?>
          <label for="record-recipient"><?= $escape($t('Empfänger / Beteiligter')) ?></label><input id="record-recipient" name="recipient" type="text" maxlength="2048" value="<?= $escape($activityDraft['recipient'] ?? '') ?>" required<?= $fieldErrorAttributes($activityError, 'recipient', 'record-recipient') ?>>
          <?php $showFormError($activityError, 'record-recipient', 'recipient'); ?>
          <label for="record-ticket"><?= $escape($t('Ticketnummer (optional)')) ?></label><input id="record-ticket" name="ticket" type="text" maxlength="255" value="<?= $escape($activityDraft['ticket'] ?? '') ?>"<?= $fieldErrorAttributes($activityError, 'ticket', 'record-ticket') ?>>
          <?php $showFormError($activityError, 'record-ticket', 'ticket'); ?>
          <label for="record-comment"><?= $escape($t('Kommentar (optional)')) ?></label><textarea id="record-comment" name="comment" rows="3" maxlength="4000"<?= $fieldErrorAttributes($activityError, 'comment', 'record-comment') ?>>
<?= $escape($activityDraft['comment'] ?? '') ?></textarea>
          <?php $showFormError($activityError, 'record-comment', 'comment'); ?>
          <button type="submit" class="studio-detail-button"><?= $escape($t('Aktivität speichern')) ?></button>
        </form>
      </div>
      <div>
        <h3><?= $escape($t('Wiedervorlage')) ?></h3>
        <p class="studio-detail-hint"><?= $escape($t('Termin und nächster Schritt sind nur eine manuelle Erinnerung.')) ?></p>
        <?php $showFormError($completeError, 'record-reminder-complete'); ?>
        <?php if ($recordReminder): ?>
          <div class="studio-record" data-current-reminder data-reminder-open="<?= $recordReminder['completed_at'] === null ? 'yes' : 'no' ?>">
            <strong><?= $escape($t($recordReminder['completed_at'] !== null ? 'Erledigt' : ($recordReminder['due_on'] < $recordToday ? 'Überfällig' : ($recordReminder['due_on'] === $recordToday ? 'Heute' : 'Geplant')))) ?></strong>
            <p><?= $escape($formatDate($recordReminder['due_on'])) ?> · <?= $escape($recordReminder['next_step']) ?></p>
            <?php if ($recordReminder['completed_at'] !== null): ?><p><?= $escape($storedTime($recordReminder['completed_at'])) ?></p><?php endif; ?>
          </div>
          <?php if ($recordReminder['completed_at'] === null): ?>
            <form method="post" action="<?= $escape($findingPath) ?>/disclosure-record" data-disclosure-reminder-complete>
              <?= $csrfField('finding_disclosure_record_'.$finding->getId()) ?><?= $returnField ?>
              <input type="hidden" name="kind" value="reminder"><input type="hidden" name="action" value="complete"><input type="hidden" name="revision" value="<?= $escape($disclosureRecord['revision']) ?>">
              <button type="submit" class="studio-detail-button"><?= $escape($t('Wiedervorlage erledigen')) ?></button>
            </form>
          <?php endif; ?>
        <?php else: ?><p class="studio-follow-up-empty"><?= $escape($t('Noch keine Wiedervorlage gespeichert.')) ?></p><?php endif; ?>
        <p class="studio-detail-hint"><?= $escape($t('Eine offene Wiedervorlage pro Fall. Speichern ersetzt den Termin und nächsten Schritt. Kalenderdaten gelten in Europe/Berlin.')) ?></p>
        <form method="post" action="<?= $escape($findingPath) ?>/disclosure-record" data-disclosure-reminder>
          <?= $csrfField('finding_disclosure_record_'.$finding->getId()) ?><?= $returnField ?>
          <input type="hidden" name="kind" value="reminder"><input type="hidden" name="action" value="save"><input type="hidden" name="revision" value="<?= $escape($reminderRevision) ?>">
          <?php if (!in_array($reminderError['field'] ?? null, ['due_on', 'next_step'], true)) $showFormError($reminderError, 'record-reminder-form'); ?>
          <label for="reminder-day"><?= $escape($t('Datum')) ?></label><input id="reminder-day" name="due_on" type="<?= $reminderDayType ?>" value="<?= $escape($reminderDraft['due_on'] ?? '') ?>" required<?= $fieldErrorAttributes($reminderError, 'due_on', 'reminder-day') ?>>
          <?php $showFormError($reminderError, 'reminder-day', 'due_on'); ?>
          <label for="reminder-step"><?= $escape($t('Nächster Schritt')) ?></label><input id="reminder-step" name="next_step" type="text" maxlength="255" value="<?= $escape($reminderDraft['next_step'] ?? '') ?>" required<?= $fieldErrorAttributes($reminderError, 'next_step', 'reminder-step') ?>>
          <?php $showFormError($reminderError, 'reminder-step', 'next_step'); ?>
          <button type="submit" class="studio-detail-button"><?= $escape($t('Wiedervorlage speichern')) ?></button>
        </form>
        <p><a href="/findings?reminder=today"><?= $escape($t('Heute')) ?></a> · <a href="/findings?reminder=overdue"><?= $escape($t('Überfällig')) ?></a></p>
      </div>
    </div>
    <h3><?= $escape($t('Meldeverlauf')) ?></h3>
    <?php if ($disclosureRecord['activities'] === []): ?><p><?= $escape($t('Noch keine Aktivität dokumentiert.')) ?></p><?php endif; ?>
    <ol class="studio-record-list" data-disclosure-history>
      <?php foreach ($disclosureRecord['activities'] as $entry): ?>
        <li class="studio-record" data-disclosure-activity-type="<?= $escape($entry['activity']) ?>">
          <strong><?= $escape($t(DisclosureRecordService::ACTIVITIES[$entry['activity']])) ?></strong> · <?= $escape($formatDate($entry['occurred_on'])) ?>
          <p><?= $escape($t(DisclosureRecordService::CHANNELS[$entry['channel']])) ?> · <?= $escape($entry['recipient']) ?></p>
          <?php if ($entry['ticket'] !== null): ?><p><?= $escape($t('Ticketnummer')) ?>: <?= $escape($entry['ticket']) ?></p><?php endif; ?>
          <?php if ($entry['comment'] !== null): ?><p class="studio-contact-route-notes"><?= $escape($entry['comment']) ?></p><?php endif; ?>
          <p class="studio-detail-hint"><?= $escape($t('Erfasst am')) ?>: <?= $escape($storedTime($entry['recorded_at'])) ?></p>
        </li>
      <?php endforeach; ?>
    </ol>
  <?php endif; ?>
</section>
