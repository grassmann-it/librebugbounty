<div class="lbb-bulkbar" data-inventory-bulk data-batch-token="<?= $escape($batchToken) ?>" data-batch-limit="<?= $escape($batchLimit) ?>"
     data-export-token="<?= $escape($inventoryExportToken) ?>"
     data-return-to="<?= $escape($returnPath) ?>" hidden role="group" aria-label="<?= $escape($t('Sammelaktionen')) ?>">
  <p data-inventory-selection-count role="status"></p>
  <button class="lbb-btn lbb-btn--small" type="button" data-inventory-bulk-action="view"><?= $escape($t('Auswahl ansehen')) ?></button>
  <?php if ($inventoryBoardAvailable): ?>
    <button class="lbb-btn lbb-btn--small lbb-btn--primary" type="button" data-inventory-bulk-action="board_add"><?= $escape($t('Ins Kontaktboard')) ?></button>
  <?php endif; ?>
  <?php if ($inventoryStages ?? false): ?>
    <label><?= $escape($t('stages.target')) ?>
      <select data-inventory-stage-target><?php for ($step = 1; $step <= 5; ++$step): ?>
        <option value="<?= $step ?>"><?= $escape($t('stages.'.$step)) ?></option>
      <?php endfor; ?></select>
    </label>
    <label><?= $escape($t('stages.budget')) ?>
      <input type="number" data-inventory-stage-budget min="0" max="1000" step="0.000001">
    </label>
    <button class="lbb-btn lbb-btn--small" type="button" data-inventory-bulk-action="stage"><?= $escape($t('stages.enqueue')) ?></button>
  <?php endif; ?>
  <button class="lbb-btn lbb-btn--small" type="button" aria-disabled="true" aria-describedby="inventory-bulk-screenshot-hint"
          title="<?= $escape($t('inventory.batch.action_unavailable')) ?>"><?= $escape($t('Screenshots einreihen')) ?></button>
  <span class="lbb-visually-hidden" id="inventory-bulk-screenshot-hint"><?= $escape($t('inventory.batch.action_unavailable')) ?></span>
  <button class="lbb-btn lbb-btn--small" type="button" aria-disabled="true" aria-describedby="inventory-bulk-retest-hint"
          title="<?= $escape($t('Sammel-Retests benötigen die Vormerkfunktion des Recheck-Workers.')) ?>"><?= $escape($t('Retest vormerken')) ?></button>
  <span class="lbb-visually-hidden" id="inventory-bulk-retest-hint"><?= $escape($t('Sammel-Retests benötigen die Vormerkfunktion des Recheck-Workers.')) ?></span>
  <button class="lbb-btn lbb-btn--small" type="button" data-inventory-bulk-action="cribrum_reclassify"><?= $escape($t('Cribrum neu auswerten')) ?></button>
  <button class="lbb-btn lbb-btn--small" type="button" data-inventory-bulk-action="defer"><?= $escape($t('Zurückstellen')) ?> …</button>
  <button class="lbb-btn lbb-btn--small" type="button" data-inventory-bulk-action="export"><?= $escape($t('Auswahl exportieren')) ?></button>
  <button class="lbb-btn lbb-btn--small lbb-btn--ghost" type="button" data-inventory-bulk-action="clear"><?= $escape($t('Auswahl aufheben')) ?></button>
</div>

<dialog class="lbb-dialog inventory-bulk-dialog" data-inventory-bulk-dialog aria-labelledby="inventory-bulk-dialog-title">
  <header><h2 id="inventory-bulk-dialog-title" tabindex="-1" data-inventory-bulk-title></h2></header>
  <div class="lbb-dialog-body">
    <div data-inventory-bulk-scope hidden>
      <p data-inventory-bulk-scope-text></p>
      <fieldset data-inventory-bulk-scope-choice hidden>
        <legend><?= $escape($t('inventory.batch.scope_legend')) ?></legend>
        <p><label><input type="radio" name="inventory_bulk_scope" value="visible" data-inventory-bulk-scope-option> <span data-inventory-bulk-scope-visible></span></label></p>
        <p><label><input type="radio" name="inventory_bulk_scope" value="all" data-inventory-bulk-scope-option> <span data-inventory-bulk-scope-all></span></label></p>
      </fieldset>
    </div>
    <div data-inventory-bulk-defer hidden>
      <p><?= $escape($t('Wiederaufnahme nur von Hand.')) ?></p>
      <label><?= $escape($t('Grund')) ?>
        <select name="reason">
          <?php foreach (\App\Service\ReviewDispositionService::REASONS as $reason): ?>
            <option value="<?= $escape($reason) ?>"<?= $reason === 'other' ? ' selected' : '' ?>><?= $escape($t(\App\Value\FindingReadLabels::deferralReason($reason))) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
    </div>
    <div data-inventory-bulk-progress-panel hidden>
      <label>
        <span data-inventory-bulk-progress-text role="status"></span>
        <progress data-inventory-bulk-progress value="0"></progress>
      </label>
      <p data-inventory-bulk-summary role="status"></p>
    </div>
    <ol data-inventory-bulk-results></ol>
  </div>
  <footer>
    <button class="lbb-btn" type="button" data-inventory-bulk-close><?= $escape($t('Schließen')) ?></button>
    <button class="lbb-btn lbb-btn--primary" type="button" data-inventory-bulk-confirm hidden><?= $escape($t('Zurückstellen speichern')) ?></button>
  </footer>
</dialog>
