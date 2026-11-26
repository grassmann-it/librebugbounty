<?php
/** $note contains text and optional tone, title and action (button input). */
$noteClass = 'lbb-note'.(isset($note['tone']) ? ' lbb-note--'.$note['tone'] : '');
?>
<div class="<?= $escape($noteClass) ?>">
  <?php if (isset($note['title'])): ?><strong><?= $escape($note['title']) ?></strong><?php endif; ?>
  <p><?= $escape($note['text']) ?></p>
  <?php if (isset($note['action'])): ?>
    <?php $button = $note['action']; require __DIR__.'/button.php'; ?>
  <?php endif; ?>
</div>
