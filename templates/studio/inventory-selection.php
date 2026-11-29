<div class="lbb-bulkbar" data-inventory-bulk
     data-screenshot-token="<?= $escape($inventoryScreenshotToken) ?>" hidden role="group" aria-label="<?= $escape($t('Sammelaktionen')) ?>">
  <p data-inventory-selection-count role="status"></p>
  <button class="lbb-btn lbb-btn--small" type="button" data-inventory-bulk-action="view"><?= $escape($t('Auswahl ansehen')) ?></button>
  <button class="lbb-btn lbb-btn--small" type="button" data-inventory-bulk-action="screenshot"><?= $escape($t('Screenshots einreihen')) ?></button>
  <button class="lbb-btn lbb-btn--small" type="button" aria-disabled="true" aria-describedby="inventory-bulk-retest-hint"
          title="<?= $escape($t('Sammel-Retests benötigen die Vormerkfunktion des Recheck-Workers.')) ?>"><?= $escape($t('Retest vormerken')) ?></button>
  <span class="lbb-visually-hidden" id="inventory-bulk-retest-hint"><?= $escape($t('Sammel-Retests benötigen die Vormerkfunktion des Recheck-Workers.')) ?></span>
  <form method="post" action="/export" data-inventory-selection-export>
    <?= $csrfField('inventory_export') ?>
    <input type="hidden" name="return_to" value="<?= $escape($returnPath) ?>">
    <input type="hidden" name="ids">
    <button class="lbb-btn lbb-btn--small" type="submit"><?= $escape($t('Auswahl exportieren')) ?></button>
  </form>
  <button class="lbb-btn lbb-btn--small lbb-btn--ghost" type="button" data-inventory-bulk-action="clear"><?= $escape($t('Auswahl aufheben')) ?></button>
</div>

<dialog class="lbb-dialog inventory-bulk-dialog" data-inventory-bulk-dialog aria-labelledby="inventory-bulk-dialog-title">
  <header><h2 id="inventory-bulk-dialog-title" tabindex="-1" data-inventory-bulk-title></h2></header>
  <div class="lbb-dialog-body">
    <div data-inventory-bulk-progress-panel hidden>
      <label>
        <span data-inventory-bulk-progress-text role="status"></span>
        <progress data-inventory-bulk-progress value="0"></progress>
      </label>
      <p data-inventory-bulk-summary role="status"></p>
    </div>
    <ol data-inventory-bulk-results></ol>
  </div>
  <footer><button class="lbb-btn" type="button" data-inventory-bulk-close><?= $escape($t('Schließen')) ?></button></footer>
</dialog>
