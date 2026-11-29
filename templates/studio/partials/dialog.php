<?php
/**
 * $dialog contains id, title, text, confirmLabel and formId (the action's POST form).
 * Optional consequence is emphasized. Optional acknowledgement requires a checkbox.
 * An open preview can be rendered inline in the component catalog.
 */
?>
<dialog id="<?= $escape($dialog['id']) ?>" class="lbb-dialog" aria-labelledby="<?= $escape($dialog['id'].'-title') ?>" aria-describedby="<?= $escape($dialog['id'].'-body') ?>"<?= !empty($dialog['open']) ? ' open' : '' ?>>
  <header><h2 id="<?= $escape($dialog['id'].'-title') ?>"><?= $escape($dialog['title']) ?></h2></header>
  <div class="lbb-dialog-body" id="<?= $escape($dialog['id'].'-body') ?>">
    <p><?= $escape($dialog['text']) ?></p>
    <?php if (isset($dialog['consequence'])): ?>
      <p><strong><?= $escape($dialog['consequence']) ?></strong></p>
    <?php endif; ?>
    <?php if (isset($dialog['acknowledgement'])): ?>
      <label class="lbb-dialog-check">
        <input type="checkbox" form="<?= $escape($dialog['formId']) ?>" required>
        <?= $escape($dialog['acknowledgement']) ?>
      </label>
    <?php endif; ?>
  </div>
  <footer>
    <form method="dialog">
      <?php
      $button = ['label' => $t('Abbrechen'), 'type' => 'submit', 'attributes' => ['autofocus' => true]];
      require __DIR__.'/button.php';
      ?>
    </form>
    <?php
    $button = [
        'label' => $dialog['confirmLabel'],
        'type' => 'submit',
        'variant' => empty($dialog['danger']) ? 'primary' : 'danger',
        'attributes' => ['form' => $dialog['formId']],
    ];
    require __DIR__.'/button.php';
    ?>
  </footer>
</dialog>
