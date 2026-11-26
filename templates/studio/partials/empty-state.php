<?php
/** $emptyState contains title, description and optional icon and action (button input). */
?>
<section class="lbb-empty">
  <?php if (isset($emptyState['icon'])): ?>
    <span class="lbb-empty-icon" aria-hidden="true"><?= $escape($emptyState['icon']) ?></span>
  <?php endif; ?>
  <h2><?= $escape($emptyState['title']) ?></h2>
  <p><?= $escape($emptyState['description']) ?></p>
  <?php if (isset($emptyState['action'])): ?>
    <?php $button = $emptyState['action']; require __DIR__.'/button.php'; ?>
  <?php endif; ?>
</section>
