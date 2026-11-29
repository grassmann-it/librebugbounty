<?php
$reviewReadyCount = ($view ?? null) instanceof \App\Dto\ReviewQueueView
    ? $view->counts['ready'] : ($request ?? null)?->attributes->get('studio_review_ready_count')?->__invoke();
?>
<footer class="lbb-product-footer">
  <div class="lbb-product-bar">
    <nav class="studio-workspace-nav" aria-label="<?= $escape($t('Arbeitsbereiche')) ?>">
      <?php foreach ($workspaceGroups as $group => [$href, $label]): ?>
        <a href="<?= $escape($href) ?>" data-shortcut-action="nav.<?= $escape($group) ?>"<?= $workspaceGroup === $group ? ' aria-current="true"' : '' ?>>
          <span><?= $escape($label) ?></span>
          <?php if ($group === 'review' && $reviewReadyCount !== null): ?>
            <span class="lbb-footer-count" data-studio-review-ready-count="<?= $reviewReadyCount ?>" aria-hidden="true"><?= $escape((string) $reviewReadyCount) ?></span>
            <span class="lbb-visually-hidden"><?= $escape($t('nav.review_ready', ['count' => $reviewReadyCount])) ?></span>
          <?php endif; ?>
          <kbd data-shortcut-hint="nav.<?= $escape($group) ?>" hidden></kbd>
        </a>
      <?php endforeach; ?>
    </nav>
    <a class="lbb-service-status studio-utility-link" href="/status" data-utility-open="status" aria-haspopup="dialog"
       data-utility-title="<?= $escape($t('Systemstatus')) ?>">
      <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><path d="M3 12h4l3-8 4 16 3-8h4"/></svg>
      <span class="lbb-service-warning" data-utility-warning-dot aria-hidden="true">!</span>
      <span class="lbb-service-caption"><?= $escape($t('Systemstatus')) ?></span>
      <span class="lbb-service-caption lbb-service-warning"><?= $escape($t('Dienststatus prüfen')) ?></span>
    </a>
  </div>
</footer>
<template data-shortcut-links>
  <a data-shortcut-action="nav.inventory" href="<?= $escape($inventoryPath) ?>"></a>
  <a data-shortcut-action="nav.statistics" href="/statistics"></a>
  <a data-shortcut-action="nav.export" href="<?= $escape($exportPath) ?>"></a>
</template>
<template data-shortcut-dialog-template><dialog class="studio-shortcut-dialog" data-shortcut-dialog aria-labelledby="studio-shortcut-title">
  <header><h2 id="studio-shortcut-title"><?= $escape($t('Tastenkürzel')) ?></h2><button type="button" data-shortcut-close><?= $escape($t('Schließen')) ?></button></header>
  <p><?= $escape($t('Review- und Navigationskürzel gelten außerhalb von Texteingaben, Dialogen und dem Remote-Browser.')) ?></p>
  <dl><?php foreach (\App\Service\ShortcutSettings::LABELS as $shortcutAction => $shortcutLabel): ?>
    <div><dt><?= $escape($t($shortcutLabel)) ?></dt><dd><kbd data-shortcut-hint="<?= $escape($shortcutAction) ?>"></kbd></dd></div>
  <?php endforeach; ?>
    <div><dt><?= $escape($t('Befehlspalette')) ?></dt><dd><kbd data-shortcut-hint="palette.open"></kbd></dd></div>
  </dl>
  <a href="/settings"><?= $escape($t('Tastenkürzel konfigurieren')) ?></a>
</dialog></template>
