<?php
$reviewReadyCount = $workspace === 'review' && ($view ?? null) instanceof \App\Dto\ReviewQueueView
    ? $view->counts['ready'] : ($request ?? null)?->attributes->get('studio_review_ready_count')?->__invoke();
$intakeCount = ($request ?? null)?->attributes->get('studio_intake_session_count')?->__invoke() ?? 0;
$intakeCountLabel = $intakeCount > 0 ? $t('nav.intake_session_count', ['count' => $intakeCount]) : '';
$activeProductGroup = $workspace === 'export' ? 'export' : $workspaceGroup;
$desktopGroups = array_diff(array_keys($workspaceGroups), ['intake', 'export']);
$pickerGroups = array_diff(array_keys($workspaceGroups), ['intake', 'review']);
// Pinned destinations already show their own active state, so the picker falls back to its neutral label.
$pickerLabel = in_array($activeProductGroup, $pickerGroups, true) ? ($workspaceGroups[$activeProductGroup][1] ?? $workspaceLabel) : '';
$productLink = static function (string $group, string $class = '') use ($workspaceGroups, $workspace, $activeProductGroup, $reviewReadyCount, $intakeCount, $intakeCountLabel, $navigationShortcut, $escape, $icon, $t): void {
    [$href, $label, $glyph] = $workspaceGroups[$group];
    $shortcut = $workspaceGroups[$group][3] ?? null;
    $filteredExport = $group === 'export' && $workspace === 'inventory';
    $shortcutLabel = $filteredExport ? $t('Filter exportieren') : $label;
    ?>
      <a href="<?= $escape($href) ?>"<?php if ($class !== ''): ?> class="<?= $escape($class) ?>"<?php endif; ?><?= $shortcut === null ? '' : $navigationShortcut($shortcut, $shortcutLabel) ?><?= $activeProductGroup === $group ? ' aria-current="true"' : '' ?><?= $group === 'review' ? ' data-footer-review-count' : '' ?><?php if ($filteredExport): ?> data-export-selection aria-label="<?= $escape($shortcutLabel) ?>"<?php endif; ?>>
        <?= $icon($glyph) ?>
        <span class="lbb-product-label"><?= $escape($label) ?>
        <?php if ($group === 'review'): ?>
          <span class="lbb-footer-count" data-footer-count="review" data-studio-review-ready-count="<?= $escape($reviewReadyCount) ?>" aria-hidden="true"<?= $reviewReadyCount === null ? ' hidden' : '' ?>><?= $escape($reviewReadyCount > 99 ? '99+' : $reviewReadyCount) ?></span>
          <span class="lbb-visually-hidden" data-footer-count-label="review"<?= $reviewReadyCount === null ? ' hidden' : '' ?>><?= $reviewReadyCount === null ? '' : $escape($t('nav.review_ready', ['count' => $reviewReadyCount])) ?></span>
        <?php elseif ($group === 'intake'): ?>
          <span class="lbb-footer-count" data-footer-count="intake" aria-hidden="true" title="<?= $escape($intakeCountLabel) ?>"<?= $intakeCount === 0 ? ' hidden' : '' ?>><?= $intakeCount > 99 ? '99+' : $intakeCount ?></span>
          <span class="lbb-visually-hidden" data-footer-count-label="intake" data-session-label="<?= $escape($t('nav.intake_session_count')) ?>" data-today-label="<?= $escape($t('nav.intake_today_count')) ?>"<?= $intakeCount === 0 ? ' hidden' : '' ?>><?= $escape($intakeCountLabel) ?></span>
        <?php endif; ?>
        </span>
      </a>
    <?php
};
?>
<footer class="lbb-product-footer">
  <div class="lbb-product-bar">
    <?php $productLink('intake'); ?>
    <nav class="studio-workspace-nav" aria-label="<?= $escape($t('Arbeitsbereiche')) ?>">
      <?php foreach ($desktopGroups as $group) $productLink($group); ?>
    </nav>
    <?php $productLink('export', 'lbb-product-desktop'); ?>
    <?php $productLink('review', 'lbb-product-mobile'); ?>
    <details class="lbb-workspace-picker" data-workspace-picker>
      <summary<?= in_array($activeProductGroup, $pickerGroups, true) ? ' data-current-workspace' : '' ?>>
        <?php if ($pickerLabel !== ''): ?>
          <span class="lbb-visually-hidden"><?= $escape($t('Bereiche')) ?></span>
          <strong><?= $escape($pickerLabel) ?></strong>
        <?php else: ?>
          <span><?= $escape($t('Bereiche')) ?></span>
        <?php endif; ?>
        <?= $icon('chev-down') ?>
      </summary>
      <nav aria-label="<?= $escape($t('Arbeitsbereiche')) ?>">
        <?php foreach ($pickerGroups as $group) $productLink($group); ?>
      </nav>
    </details>
  </div>
</footer>
<template data-shortcut-links>
  <a data-shortcut-action="nav.inventory" href="<?= $escape($inventoryPath) ?>"></a>
</template>
<template data-shortcut-dialog-template><dialog class="studio-shortcut-dialog" data-shortcut-dialog aria-labelledby="studio-shortcut-title">
  <header><h2 id="studio-shortcut-title"><?= $escape($t('Tastenkürzel')) ?></h2><button type="button" data-shortcut-close><?= $escape($t('Schließen')) ?></button></header>
  <p><?= $escape($t('Review- und Navigationskürzel gelten außerhalb von Texteingaben, Dialogen und dem Remote-Browser.')) ?></p>
  <dl><?php foreach (\App\Service\ShortcutSettings::LABELS as $shortcutAction => $shortcutLabel): ?>
    <div><dt><?= $escape($t($shortcutLabel)) ?></dt><dd><kbd data-shortcut-hint="<?= $escape($shortcutAction) ?>"></kbd></dd></div>
  <?php endforeach; ?>
    <div><dt><?= $escape($t('Befehlspalette')) ?></dt><dd><kbd data-shortcut-hint="palette.open"></kbd></dd></div>
  </dl>
  <a href="/settings#settings-shortcuts"><?= $escape($t('Tastenkürzel konfigurieren')) ?></a>
</dialog></template>
