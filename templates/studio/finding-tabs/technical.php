<section class="studio-inspector-section" aria-labelledby="studio-technical-actions-title">
  <h2 id="studio-technical-actions-title"><?= $escape($t('Technik')) ?></h2>
  <div class="studio-case-actions">
    <a class="lbb-btn" id="diagnose" href="<?= $escape($diagnosticsUrl) ?>"><?= $escape($t('Observation-Diagnostik')) ?></a>
    <?php if (!$finding->isDiscarded() && !$workState['checksBlocked']): ?>
      <form method="post" action="<?= $escape($findingPath) ?>/screenshots" data-studio-screenshot-action aria-describedby="studio-screenshot-action-hint">
        <?= $csrfField('finding_screenshot_'.$finding->getId()) ?>
        <?= $returnField ?>
        <button class="studio-detail-button" type="submit"><?= $escape($t('Screenshot einreihen')) ?></button>
        <p class="studio-detail-hint" id="studio-screenshot-action-hint"><?= $escape($t('Reiht eine neue Aufnahme im Hintergrund ein. Die Bewertung bleibt unverändert.')) ?></p>
      </form>
    <?php endif; ?>
  </div>
  <details class="studio-detail-fold">
    <summary><?= $escape($t('Kennzeichen & Eingabedaten')) ?></summary>
    <dl class="studio-record-data">
      <dt><?= $escape($t('Kennzeichen')) ?></dt><dd><code><?= $escape($finding->getExpectedEvidence() ?? $t('Nicht aufgezeichnet')) ?></code></dd>
      <?php if ($finding->getPayload() !== null && $finding->getPayload() !== ''): ?><dt><?= $escape($t('Payload')) ?></dt><dd><code><?= $escape($finding->getPayload()) ?></code></dd><?php endif; ?>
      <dt><?= $escape($t('Eingetragen')) ?></dt><dd><?= $escape($formatTime($finding->getSubmittedAt())) ?></dd>
      <dt><?= $escape($t('Typ')) ?></dt><dd><?= $escape($finding->getType()) ?></dd>
      <dt><?= $escape($t('HTTP-Methode')) ?></dt><dd><?= $escape($finding->getMethod()) ?></dd>
      <?php if ($finding->getLastRetestedAt() !== null): ?><dt><?= $escape($t('Letzte Prüfung')) ?></dt><dd><?= $escape($formatTime($finding->getLastRetestedAt())) ?></dd><?php endif; ?>
    </dl>
    <?php if ($finding->getRequestParams() !== null): ?><pre><?= $escape(json_encode($finding->getRequestParams(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) ?></pre><?php endif; ?>
  </details>
</section>
<?php require __DIR__.'/history-technical.php'; ?>
<section class="studio-danger-zone" aria-labelledby="studio-danger-title">
  <h2 id="studio-danger-title"><?= $escape($t('Gefahrenbereich')) ?></h2>
  <?php if ($state->canDiscard): ?>
    <details class="studio-detail-fold studio-discard">
      <summary><?= $escape($t('Verwerfen')) ?></summary>
      <label for="studio-discard-reason"><?= $escape($t('Grund')) ?></label>
      <select form="assessment-form" name="discard_reason" id="studio-discard-reason"><option value=""><?= $escape($t('Ohne besonderen Grund')) ?></option><option value="duplicate"><?= $escape($t('Duplikat')) ?></option></select>
      <p class="studio-detail-hint"><?= $escape($t('Der Fall bleibt erhalten und wird im normalen Arbeiten ignoriert.')) ?></p>
      <button form="assessment-form" class="studio-detail-button studio-detail-button-discard" type="submit" name="assessment" value="discarded"><?= $escape($t('Verwerfen speichern')) ?></button>
    </details>
  <?php endif; ?>
  <details class="studio-detail-fold studio-delete" data-studio-delete-section>
    <summary><?= $escape($t('Fall endgültig löschen')) ?></summary>
    <p class="studio-detail-hint"><?= $escape($t('Dieser Fall, seine Bewertungen, technischen Beobachtungen, Screenshot-Aufträge und Belege werden dauerhaft entfernt.')) ?></p>
    <p class="studio-detail-hint"><?= $escape($t('Domainsperren und das Sperrprotokoll bleiben auch nach dem Löschen erhalten.')) ?></p>
    <form method="post" action="<?= $escape($findingPath) ?>/delete" data-studio-delete autocomplete="off">
      <?= $csrfField('finding_delete_'.$finding->getId()) ?>
      <?= $returnField ?>
      <label class="studio-delete-confirmation" for="studio-delete-confirmation">
        <input id="studio-delete-confirmation" type="checkbox" name="confirm_delete" value="1" required>
        <span><?= $escape($t('Diesen Fall und sämtliche Belege endgültig löschen.')) ?></span>
      </label>
      <button class="studio-detail-button studio-detail-button-danger" type="submit"><?= $escape($t('Endgültig löschen')) ?></button>
    </form>
  </details>
</section>
