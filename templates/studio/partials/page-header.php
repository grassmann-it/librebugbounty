<?php
/** $pageHeader contains title and optional breadcrumbs, eyebrow, description and actions (button inputs). */
?>
<header class="lbb-pagehead">
  <div>
    <?php if (!empty($pageHeader['breadcrumbs'])): ?>
      <nav class="lbb-crumb" aria-label="<?= $escape($t('Pfad')) ?>">
        <ol role="list">
          <?php foreach ($pageHeader['breadcrumbs'] as $crumb): ?>
            <li><a href="<?= $escape($crumb['href']) ?>"><?= $escape($crumb['label']) ?></a></li>
          <?php endforeach; ?>
        </ol>
      </nav>
    <?php endif; ?>
    <?php if (isset($pageHeader['eyebrow'])): ?>
      <p class="lbb-pagehead-eyebrow"><?= $escape($pageHeader['eyebrow']) ?></p>
    <?php endif; ?>
    <h1><?= $escape($pageHeader['title']) ?></h1>
    <?php if (isset($pageHeader['description'])): ?>
      <p class="lbb-pagehead-description"><?= $escape($pageHeader['description']) ?></p>
    <?php endif; ?>
  </div>
  <?php if (!empty($pageHeader['actions'])): ?>
    <div class="lbb-pagehead-actions">
      <?php foreach ($pageHeader['actions'] as $button) require __DIR__.'/button.php'; ?>
    </div>
  <?php endif; ?>
</header>
