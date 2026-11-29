<section class="studio-inspector-section" aria-labelledby="studio-note-title">
  <h2 id="studio-note-title"><?= $escape($t('Notiz')) ?></h2>
  <form method="post" action="<?= $escape($findingPath) ?>/notes" data-studio-notes>
    <?= $csrfField('finding_notes_'.$finding->getId()) ?>
    <?= $returnField ?>
    <label class="studio-sr-only" for="studio-case-notes"><?= $escape($t('Notiz zu diesem Fall')) ?></label>
    <textarea id="studio-case-notes" name="notes" rows="4" placeholder="<?= $escape($t('Deine Notiz zu diesem Fall')) ?>"><?= $escape($finding->getPrivateNotes() ?? '') ?></textarea>
    <div class="studio-note-actions"><span class="studio-detail-muted" data-note-state role="status"><?= $escape($t('Explizit speichern')) ?></span><button class="studio-detail-button" type="submit"><?= $escape($t('Notiz speichern')) ?></button></div>
  </form>
</section>
