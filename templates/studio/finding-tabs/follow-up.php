<?php use App\Value\PursuitStatus; ?>
<section class="studio-work-card" id="nachverfolgung" aria-labelledby="follow-up-title" tabindex="-1">
  <h2 id="follow-up-title"><?= $escape($t('Nachverfolgung')) ?></h2>
  <p class="studio-detail-hint"><?= $escape($t('Die Bearbeitung ist unabhängig von der fachlichen Bewertung. Ein bestätigter Befund bleibt bestätigt.')) ?></p>
  <?php if (!$workState['available']): ?>
    <p role="status"><?= $escape($t('Bitte zuerst die Datenbankmigration für Nachverfolgung und Kontakte ausführen.')) ?></p>
  <?php else: ?>
    <p class="studio-work-effective" data-effective-policy><strong><?= $escape($t('Wirksamer Stand')) ?>:</strong> <?= $escape($t($workState['checksBlocked'] ? 'Prüfungen gesperrt' : 'Prüfungen nicht gesperrt')) ?> · <?= $escape($t($workState['contactBlocked'] ? 'Kontakt gesperrt' : 'Kontakt nicht gesperrt')) ?></p>
    <form method="post" action="<?= $escape($findingPath) ?>/follow-up" data-follow-up="case">
      <?= $csrfField('finding_follow_up_'.$finding->getId()) ?><?= $returnField ?>
      <input type="hidden" name="scope" value="case"><input type="hidden" name="revision" value="<?= $escape($workState['revisions']['case']) ?>">
      <label for="follow-up-pursuit"><?= $escape($t('Dieser Fall')) ?></label>
      <select id="follow-up-pursuit" name="pursuit"><?php foreach (['active' => 'Wird weiterverfolgt', 'closed' => 'Nicht weiterverfolgen'] as $value => $label): ?><option value="<?= $escape($value) ?>"<?= $workState['case']['pursuit'] === $value ? ' selected' : '' ?>><?= $escape($t($label)) ?></option><?php endforeach; ?></select>
      <label for="follow-up-reason"><?= $escape($t('Beendigungsgrund')) ?></label>
      <select id="follow-up-reason" name="reason"><option value=""><?= $escape($t('Beim Beenden erforderlich')) ?></option><?php foreach (PursuitStatus::REASONS as $value => $label): ?><option value="<?= $escape($value) ?>"<?= $workState['case']['reason'] === $value ? ' selected' : '' ?>><?= $escape($t($label)) ?></option><?php endforeach; ?></select>
      <?php foreach (['contact_blocked' => 'Keine weiteren Kontakte', 'checks_blocked' => 'Keine weiteren Prüfungen'] as $flag => $label): ?>
        <label class="studio-work-check"><input type="checkbox" name="<?= $escape($flag) ?>" value="1"<?= $workState['case'][$flag] ? ' checked' : '' ?>> <span><?= $escape($t($label)) ?></span></label>
      <?php endforeach; ?>
      <p class="studio-detail-hint"><?= $escape($t('Diese Entscheidung gilt für diesen Fall. Ablehnung von Kontakt oder Prüfungen setzt die jeweilige Sperre. Beim Wiederöffnen bleiben angehakte Sperren bestehen.')) ?></p>
      <button class="studio-detail-button" type="submit"><?= $escape($t('Nachverfolgung speichern')) ?></button>
    </form>
    <details class="studio-detail-fold" data-domain-restrictions>
      <summary><?= $escape($t('Sperren für diese Domain')) ?> · <?= $escape($finding->getDomain()->getHostname()) ?></summary>
      <p><?= $escape($t('Gilt für alle Fälle dieses exakten Hostnamens, auch bei erneutem Import. Subdomains sind nicht eingeschlossen.')) ?></p>
      <p><?= $escape($t($workState['domain']['checks_blocked'] ? 'Prüfungen gesperrt' : 'Prüfungen nicht gesperrt')) ?> · <?= $escape($t($workState['domain']['contact_blocked'] ? 'Kontakt gesperrt' : 'Kontakt nicht gesperrt')) ?></p>
      <form method="post" action="<?= $escape($findingPath) ?>/follow-up" data-follow-up="domain">
        <?= $csrfField('finding_follow_up_'.$finding->getId()) ?><?= $returnField ?><input type="hidden" name="scope" value="domain"><input type="hidden" name="revision" value="<?= $escape($workState['revisions']['domain']) ?>">
        <?php foreach (['contact_blocked' => 'Keine weiteren Kontakte', 'checks_blocked' => 'Keine weiteren Prüfungen'] as $flag => $label): ?><label class="studio-work-check"><input type="checkbox" name="<?= $escape($flag) ?>" value="1"<?= $workState['domain'][$flag] ? ' checked' : '' ?>> <span><?= $escape($t($label)) ?></span></label><?php endforeach; ?>
        <button class="studio-detail-button" type="submit"><?= $escape($t('Domainsperren speichern')) ?></button>
      </form>
    </details>
    <p class="studio-detail-hint"><?= $escape($t('Gesperrte Screenshot-Aufträge bleiben vorgemerkt und können nach Aufheben der Sperre weiterlaufen. Recheck-Termine werden entfernt; Wiederöffnen plant sie nicht neu. Bereits gestartete Aufrufe lassen sich nicht rückgängig machen.')) ?></p>
    <details class="studio-detail-fold"><summary><?= $escape($t('Sperrprotokoll · letzte 20 Änderungen')) ?></summary>
      <ol class="studio-record-list"><?php foreach ($workHistory as $entry): $change = json_decode($entry['new_state'], true); ?>
        <li class="studio-record"><strong><?= $escape($t($entry['scope'] === 'domain' ? 'Domain' : 'Dieser Fall')) ?></strong> · <?= $escape($storedTime($entry['changed_at'])) ?>
          <?php if (isset($change['pursuit'])): ?><p><?= $escape($t($change['pursuit'] === 'closed' ? 'Nicht weiterverfolgen' : 'Wird weiterverfolgt')) ?><?= isset(PursuitStatus::REASONS[$change['reason'] ?? '']) ? ' · '.$escape($t(PursuitStatus::REASONS[$change['reason']])) : '' ?></p><?php endif; ?>
          <p><?= $escape($t($change['contact_blocked'] ? 'Kontakt gesperrt' : 'Kontakt nicht gesperrt')) ?> · <?= $escape($t($change['checks_blocked'] ? 'Prüfungen gesperrt' : 'Prüfungen nicht gesperrt')) ?></p>
        </li><?php endforeach; ?></ol>
    </details>
  <?php endif; ?>
</section>
