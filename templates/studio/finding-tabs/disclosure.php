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
<?php require dirname(__DIR__).'/disclosure-record.php'; ?>
<?php require __DIR__.'/follow-up.php'; ?>
