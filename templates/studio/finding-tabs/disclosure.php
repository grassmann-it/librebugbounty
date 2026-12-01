<section class="studio-inspector-section" aria-labelledby="studio-prepare-email-title">
  <h2 id="studio-prepare-email-title"><?= $escape($t('Meldung vorbereiten')) ?></h2>
  <div class="studio-case-actions">
    <a class="lbb-btn lbb-btn--primary" href="<?= $escape($findingPath) ?>/report-rounds"><?= $escape($t('KI-Berichtsrunden')) ?></a>
    <a class="lbb-btn" href="<?= $escape($findingPath) ?>/prepare-email"><?= $escape($t('E-Mail vorbereiten')) ?></a>
    <?php if ($worklistAvailable): ?>
      <a class="lbb-btn" href="<?= $onContactList ? '/ai/contact-queue?page='.$contactListPage.'#case-'.$escape($finding->getId()) : '/ai/contact-queue' ?>"><?= $escape($t('Kontaktboard')) ?></a>
    <?php endif; ?>
  </div>
</section>
<?php if (isset($contactOverrideRevision)): ?>
<section class="studio-inspector-section" aria-labelledby="studio-contact-override-title">
  <h2 id="studio-contact-override-title"><?= $escape($t('stages.operator_contacted')) ?></h2>
  <form method="post" action="<?= $escape($findingPath) ?>/contact-override">
    <?= $csrfField('finding_contact_override_'.$finding->getId()) ?>
    <input type="hidden" name="revision" value="<?= $escape($contactOverrideRevision) ?>">
    <label><input type="checkbox" name="confirm" value="1" required> <?= $escape($t('stages.confirm_contact_override')) ?></label>
    <button class="studio-detail-button" type="submit"><?= $escape($t('stages.contact_override')) ?></button>
  </form>
</section>
<?php endif; ?>
<section class="studio-inspector-section" aria-labelledby="studio-sent-title">
  <div class="studio-source-heading"><h2 id="studio-sent-title"><?= $escape($t('Meldung versendet')) ?></h2><span class="studio-status" data-tone="<?= $finding->getNotifiedOwnerAt() !== null ? 'success' : 'neutral' ?>"><?= $escape($t($finding->getNotifiedOwnerAt() !== null ? 'Versendet' : 'Noch kein Versand erfasst')) ?></span></div>
  <?php if ($finding->getNotifiedOwnerAt() !== null): ?>
    <p class="studio-detail-hint"><time datetime="<?= $escape($finding->getNotifiedOwnerAt()->format(DATE_ATOM)) ?>"><?= $escape($formatTime($finding->getNotifiedOwnerAt())) ?></time></p>
  <?php else: ?>
    <p class="studio-detail-hint"><?= $escape($t('Eine bereits an den Betreiber verschickte Meldung festhalten.')) ?></p>
    <form method="post" action="<?= $escape($findingPath) ?>/mark-sent" data-studio-sent>
      <?= $csrfField('finding_mark_sent_'.$finding->getId()) ?>
      <?= $returnField ?>
      <button class="studio-detail-button" type="submit"><?= $escape($t('Als versendet markieren')) ?></button>
    </form>
  <?php endif; ?>
</section>
<?php require __DIR__.'/gmail-tracking.php'; ?>
<?php require dirname(__DIR__).'/disclosure-record.php'; ?>
<?php require __DIR__.'/follow-up.php'; ?>
