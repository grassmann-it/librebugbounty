<?php
/** $dangerZone is a list of actions with label, dialogId and optional description. */
?>
<section class="lbb-danger" aria-label="<?= $escape($t('Gefahrenbereich')) ?>">
  <h2><?= $escape($t('Gefahrenbereich')) ?></h2>
  <?php foreach ($dangerZone as $dangerAction): ?>
    <div class="lbb-danger-item">
      <?php if (isset($dangerAction['description'])): ?>
        <p><?= $escape($dangerAction['description']) ?></p>
      <?php endif; ?>
      <?php
      $button = [
          'label' => $dangerAction['label'],
          'variant' => 'danger',
          'attributes' => ['commandfor' => $dangerAction['dialogId'], 'command' => 'show-modal'],
      ];
      require __DIR__.'/button.php';
      ?>
    </div>
  <?php endforeach; ?>
</section>
