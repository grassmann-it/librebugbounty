<?php
$reviewReadyCount = $workspace === 'review' && ($view ?? null) instanceof \App\Dto\ReviewQueueView
    ? $view->counts['ready'] : ($request ?? null)?->attributes->get('studio_review_ready_count')?->__invoke();
$productLinks = static function () use ($workspaceGroups, $workspaceGroup, $reviewReadyCount, $navigationShortcut, $escape, $icon, $t): void {
    foreach ($workspaceGroups as $group => [$href, $label, $glyph]):
        $shortcut = $workspaceGroups[$group][3] ?? null;
        $count = $group === 'review' ? $reviewReadyCount : null;
    ?>
      <a href="<?= $escape($href) ?>"<?= $shortcut === null ? '' : $navigationShortcut($shortcut, $label) ?><?= $workspaceGroup === $group ? ' aria-current="true"' : '' ?><?= $group === 'review' ? ' data-footer-review-count' : '' ?>>
        <?= $icon($glyph) ?>
        <span class="lbb-product-label"><?= $escape($label) ?>
        <?php if ($group === 'review'): ?>
          <span class="lbb-footer-count" data-footer-count="review" data-studio-review-ready-count="<?= $escape($count) ?>" aria-hidden="true"<?= $count === null ? ' hidden' : '' ?>><?= $escape($count > 99 ? '99+' : $count) ?></span>
          <span class="lbb-visually-hidden" data-footer-count-label="review"<?= $count === null ? ' hidden' : '' ?>><?= $count === null ? '' : $escape($t('nav.review_ready', ['count' => $count])) ?></span>
        <?php endif; ?>
        </span>
      </a>
    <?php endforeach;
};
?>
<footer class="lbb-product-footer">
  <div class="lbb-product-bar">
    <nav class="studio-workspace-nav" aria-label="<?= $escape($t('Arbeitsbereiche')) ?>">
      <?php $productLinks(); ?>
    </nav>
    <details class="lbb-workspace-picker" data-workspace-picker>
      <summary>
        <span><?= $escape($t('Bereiche')) ?><?php if ($workspaceLabel !== ''): ?> <strong><?= $escape($workspaceLabel) ?></strong><?php endif; ?></span>
        <?= $icon('chev-down') ?>
      </summary>
      <nav aria-label="<?= $escape($t('Arbeitsbereiche')) ?>">
        <?php $productLinks(); ?>
      </nav>
    </details>
    <a class="lbb-product-intake" href="/#studio-url"<?= $navigationShortcut('nav.intake', $t('Erfassen')) ?>>
      <?= $icon('plus') ?> <?= $escape($t('Erfassen')) ?>
    </a>
  </div>
</footer>
<template data-shortcut-links>
  <a data-shortcut-action="nav.review" href="<?= $escape($reviewPath) ?>"></a>
  <a data-shortcut-action="nav.inventory" href="<?= $escape($inventoryPath) ?>"></a>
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
