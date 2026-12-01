<?php
$inventoryPrompt = [
    'retest' => ['Retest jetzt', 'Der Browser prüft die gespeicherte URL. Warte auf das Ergebnis, bevor du weiterarbeitest.'],
    'research' => ['Kontakt recherchieren', 'Die Recherche kann externe Anfragen auslösen und Anbieterkontingent verbrauchen.'],
    'discard' => ['Fall verwerfen', 'Der Fall wird ins Archiv verschoben.'],
];
if (!empty($inventoryCribrum)) $inventoryPrompt['cribrum'] = ['KI-Beleg-Check', 'cribrum_ai.dispatch_notice'];
if ($inventoryStages ?? false) $inventoryPrompt['stage'] = ['stages.enqueue', null];
?>
<div id="inventory-row-menu" data-inventory-menu class="lbb-ctxmenu" popover="manual" role="menu" aria-label="<?= $escape($t('Fallaktionen')) ?>">
  <a role="menuitem" data-inventory-action="open"><?= $escape($t('Fall öffnen')) ?></a>
  <a role="menuitem" data-inventory-action="review"><?= $escape($t('Im Review prüfen')) ?></a>
  <button role="menuitem" type="button" data-inventory-action="manual-sql"><?= $escape($t('Befund hinzufügen')) ?></button>
  <button role="menuitem" type="button" data-inventory-action="copy" data-shortcut-action="inventory.copy"><?= $escape($t('PoC-URL kopieren')) ?> <kbd data-shortcut-hint="inventory.copy" hidden></kbd></button>
  <a role="menuitem" data-inventory-action="poc" data-shortcut-action="inventory.poc" target="_blank" rel="noopener noreferrer"><?= $escape($t('PoC im Browser öffnen')) ?> <kbd data-shortcut-hint="inventory.poc" hidden></kbd></a>
  <hr role="separator">
  <button role="menuitem" type="button" data-inventory-action="screenshot"><?= $escape($t('Screenshot einreihen')) ?></button>
  <button role="menuitem" type="button" data-inventory-action="retest"><?= $escape($t('Retest jetzt')) ?> …</button>
  <button role="menuitem" type="button" data-inventory-action="cribrum"<?= empty($inventoryCribrum) ? ' aria-disabled="true"' : '' ?>><?= $escape($t('KI-Beleg-Check')) ?></button>
  <a role="menuitem" href="/ai/models"><?= $escape($t('Modelle & Routen')) ?></a>
  <hr role="separator">
  <button role="menuitem" type="button" data-inventory-action="board" data-shortcut-action="inventory.board"><?= $escape($t('Ins Kontaktboard')) ?> <kbd data-shortcut-hint="inventory.board" hidden></kbd></button>
  <?php if ($inventoryStages ?? false): ?><button role="menuitem" type="button" data-inventory-action="stage"><?= $escape($t('stages.enqueue')) ?> …</button><?php endif; ?>
  <button role="menuitem" type="button" data-inventory-action="research"><?= $escape($t('Kontakt recherchieren')) ?> …</button>
  <button role="menuitem" type="button" data-inventory-action="note"><?= $escape($t('Notiz bearbeiten')) ?> …</button>
  <a role="menuitem" data-inventory-action="defer"><?= $escape($t('Zurückstellen')) ?> …</a>
  <button role="menuitem" type="button" data-inventory-action="discard"><?= $escape($t('Fall verwerfen')) ?> …</button>
  <hr role="separator">
  <button role="menuitem" type="button" data-inventory-action="export"><?= $escape($t('Fall exportieren')) ?> …</button>
</div>

<?php foreach ($inventoryPrompt as $action => [$label, $description]): ?>
  <dialog class="lbb-dialog" data-inventory-dialog="<?= $escape($action) ?>" aria-labelledby="inventory-dialog-<?= $escape($action) ?>" aria-describedby="inventory-dialog-description-<?= $escape($action) ?>">
    <header><h2 id="inventory-dialog-<?= $escape($action) ?>"><?= $escape($t($label)) ?></h2></header>
    <div class="lbb-dialog-body" id="inventory-dialog-description-<?= $escape($action) ?>">
      <p data-inventory-dialog-case></p>
      <?php if ($description !== null): ?><p><?= $escape($t($description)) ?></p><?php endif; ?>
      <?php if ($action === 'stage'): ?>
        <label><?= $escape($t('stages.target')) ?>
          <select name="target"><?php for ($step = 1; $step <= 5; ++$step): ?>
            <option value="<?= $step ?>"><?= $escape($t('stages.'.$step)) ?></option>
          <?php endfor; ?></select>
        </label>
        <label><?= $escape($t('stages.budget')) ?>
          <input type="number" name="budget" min="0" max="1000" step="0.000001">
        </label>
      <?php endif; ?>
      <?php if ($action === 'discard'): ?>
        <label><?= $escape($t('Grund')) ?>
          <select name="discard_reason">
            <option value=""><?= $escape($t('Ohne besonderen Grund')) ?></option>
            <option value="duplicate"><?= $escape($t('Duplikat')) ?></option>
          </select>
        </label>
      <?php endif; ?>
    </div>
    <footer>
      <button type="button" class="lbb-btn" data-inventory-cancel autofocus><?= $escape($t('Abbrechen')) ?></button>
      <button type="button" class="lbb-btn <?= $action === 'discard' ? 'lbb-btn--danger' : 'lbb-btn--primary' ?>" data-inventory-confirm><?= $escape($t($label)) ?></button>
    </footer>
  </dialog>
<?php endforeach; ?>

<dialog class="lbb-dialog" data-inventory-dialog="note" aria-labelledby="inventory-dialog-note">
  <header><h2 id="inventory-dialog-note"><?= $escape($t('Notiz bearbeiten')) ?></h2></header>
  <div class="lbb-dialog-body">
    <p data-inventory-dialog-case></p>
    <p data-inventory-note-status role="status"></p>
    <label><?= $escape($t('Notiz zu diesem Fall')) ?> <textarea rows="5" disabled></textarea></label>
  </div>
  <footer>
    <button type="button" class="lbb-btn" data-inventory-cancel autofocus><?= $escape($t('Abbrechen')) ?></button>
    <button type="button" class="lbb-btn lbb-btn--primary" data-inventory-confirm disabled><?= $escape($t('Notiz speichern')) ?></button>
  </footer>
</dialog>
<dialog class="lbb-dialog" data-inventory-dialog="manual-sql" aria-labelledby="inventory-dialog-manual-sql">
  <header><h2 id="inventory-dialog-manual-sql"><?= $escape($t('SQL-Injection-Verdacht')) ?></h2></header>
  <div class="lbb-dialog-body">
    <p data-inventory-dialog-case></p>
    <p data-inventory-manual-sql-status role="status"></p>
    <label><?= $escape($t('Textstelle aus dem gespeicherten Beleg (optional)')) ?> <textarea name="excerpt" maxlength="512" rows="2" disabled></textarea></label>
  </div>
  <footer>
    <button type="button" class="lbb-btn" data-inventory-cancel autofocus><?= $escape($t('Abbrechen')) ?></button>
    <button type="button" class="lbb-btn lbb-btn--primary" data-inventory-confirm disabled><?= $escape($t('SQL-Injection-Verdacht hinzufügen')) ?></button>
  </footer>
</dialog>
<dialog class="lbb-dialog" data-inventory-dialog="copy" aria-labelledby="inventory-dialog-copy">
  <header><h2 id="inventory-dialog-copy"><?= $escape($t('PoC-URL kopieren')) ?></h2></header>
  <div class="lbb-dialog-body">
    <label><?= $escape($t('PoC-URL')) ?> <input class="inventory-copy-url" type="text" readonly></label>
  </div>
  <footer><button type="button" class="lbb-btn" data-inventory-cancel><?= $escape($t('Schließen')) ?></button></footer>
</dialog>
<p class="studio-list-feedback inventory-action-feedback" data-inventory-feedback role="status" hidden></p>
<form method="post" data-inventory-action-form data-export-token="<?= $escape($inventoryExportToken) ?>" data-stage-token="<?= $escape($batchToken) ?>" hidden>
  <input type="hidden" name="_token">
  <input type="hidden" name="return_to" value="<?= $escape($returnPath) ?>">
</form>
