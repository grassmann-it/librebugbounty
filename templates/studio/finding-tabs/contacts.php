<?php
use App\Value\FindingReadLabels;
?>
<section class="studio-inspector-section" aria-labelledby="studio-contact-title">
  <div class="studio-source-heading"><h2 id="studio-contact-title"><?= $escape($t('Kontakt')) ?></h2><span class="studio-status" data-tone="<?= $finding->getContactedAt() !== null ? 'success' : 'neutral' ?>"><?= $escape($t(FindingReadLabels::contact($finding->getContactedAt()))) ?></span></div>
  <?php if ($finding->getContactedAt() !== null): ?>
    <p class="studio-detail-hint"><?= $escape($formatTime($finding->getContactedAt())) ?></p>
  <?php else: ?>
    <p class="studio-detail-hint"><?= $escape($t('Den Zeitpunkt eines bereits erfolgten Kontakts festhalten.')) ?></p>
    <form method="post" action="<?= $escape($findingPath) ?>/mark-contacted">
      <?= $csrfField('finding_mark_contacted_'.$finding->getId()) ?>
      <?= $returnField ?>
      <button class="studio-detail-button" type="submit"><?= $escape($t('Als kontaktiert markieren')) ?></button>
    </form>
  <?php endif; ?>
</section>
<?php require dirname(__DIR__).'/follow-up.php'; ?>
