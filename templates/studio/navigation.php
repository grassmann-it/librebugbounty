<?php
$requestAttributes = ($request ?? null)?->attributes;
// Read the date first so a count read spanning midnight is eligible for a refresh.
$intakeDay = (new \DateTimeImmutable('now', new \DateTimeZone('Europe/Berlin')))->format('Y-m-d');
$intake = $requestAttributes?->get('studio_intake_footer_activity')?->__invoke() ?? ['count' => 0, 'duration' => null];
$intakeCountKey = $intake['duration'] === null ? 'nav.intake_today_count' : 'nav.intake_session_count';
$inbox = $requestAttributes?->get('studio_inbox_counts')?->__invoke() ?? ['today' => 0, 'overdue' => 0];
$footerCounts = [
    'intake' => [$intake['count'], $intakeCountKey, 0],
    'review' => [
        $workspace === 'review' && ($view ?? null) instanceof \App\Dto\ReviewQueueView
            ? $view->counts['ready'] : $requestAttributes?->get('studio_review_ready_count')?->__invoke(),
        'nav.footer_ready',
        $requestAttributes?->get('studio_review_overdue_count')?->__invoke() ?? 0,
    ],
    'inbox' => [$inbox['today'], 'nav.footer_due_today', $inbox['overdue']],
    'report' => [$requestAttributes?->get('studio_report_ready_count')?->__invoke(), 'nav.report_ready', 0],
];
$activeProductGroup = $workspace === 'export' ? 'export' : $workspaceGroup;
$workflowGroups = ['review', 'inbox', 'cases', 'report'];
$toolGroups = ['ai', 'drafts', 'statistics', 'export'];
$pickerGroups = ['cases', 'report', ...$toolGroups];
$pickerLabel = in_array($activeProductGroup, $pickerGroups, true) ? $workspaceGroups[$activeProductGroup][1] : '';
$formatCount = static fn (int $count): string => $count > 999 ? '999+' : (string) $count;
$productLink = static function (string $group, string $class = '') use ($workspaceGroups, $workspace, $activeProductGroup, $footerCounts, $formatCount, $intake, $navigationShortcut, $escape, $icon, $t): void {
    [$href, $label, $glyph] = $workspaceGroups[$group];
    $shortcut = $workspaceGroups[$group][3] ?? null;
    $filteredExport = $group === 'export' && $workspace === 'inventory';
    [$count, $countKey, $overdue] = $footerCounts[$group] ?? [null, null, 0];
    $description = implode(', ', array_filter([
        $count > 0 ? $t($countKey, ['count' => $count]) : '',
        $overdue > 0 ? $t('nav.footer_overdue', ['count' => $overdue]) : '',
    ]));
    $tooltip = $filteredExport ? $t('Filter exportieren') : $label.($description === '' ? '' : ', '.$description);
    ?>
      <a href="<?= $escape($href) ?>"<?php if ($class !== ''): ?> class="<?= $escape($class) ?>"<?php endif; ?><?= $shortcut === null ? ' title="'.$escape($tooltip).'"' : $navigationShortcut($shortcut, $tooltip) ?><?= $activeProductGroup === $group ? ' aria-current="true"' : '' ?><?= $group === 'review' ? ' data-footer-review-count' : '' ?><?php if ($filteredExport): ?> data-export-selection aria-label="<?= $escape($tooltip) ?>"<?php endif; ?>>
        <?= $icon($glyph) ?>
        <span class="lbb-product-label"><?= $escape($label) ?></span>
        <?php if ($countKey !== null): ?>
          <span class="lbb-footer-count" data-footer-count="<?= $group ?>" aria-hidden="true"<?= $count > 0 ? '' : ' hidden' ?><?= $group === 'review' ? ' data-studio-review-ready-count="'.$escape($count ?? '').'"' : '' ?>><?= $formatCount($count ?? 0) ?></span>
          <?php if ($group === 'review' || $group === 'inbox'): ?>
            <span class="lbb-footer-warning" data-footer-warning aria-hidden="true"<?= $overdue > 0 ? '' : ' hidden' ?>>!<span><?= $formatCount($overdue) ?></span></span>
          <?php endif; ?>
          <?php if ($group === 'intake'): ?>
            <span class="lbb-footer-pace" data-footer-pace aria-hidden="true" hidden></span>
          <?php endif; ?>
          <span class="lbb-visually-hidden" data-footer-count-label="<?= $group ?>"<?= $group === 'review' ? ' data-ready-label="'.$escape($t('nav.footer_ready')).'" data-overdue-label="'.$escape($t('nav.footer_overdue')).'"' : '' ?><?= $description === '' ? ' hidden' : '' ?>><?= $description === '' ? '' : ', '.$escape($description) ?></span>
        <?php endif; ?>
      </a>
    <?php
};
?>
<footer class="lbb-product-footer">
  <div class="lbb-product-bar">
    <div class="lbb-product-intake" data-footer-intake-count="<?= $intake['count'] ?>" data-footer-intake-duration="<?= $escape($intake['duration'] ?? '') ?>"
         data-footer-intake-day="<?= $escape($intakeDay) ?>"
         data-session-label="<?= $escape($t('nav.intake_session_count')) ?>" data-today-label="<?= $escape($t('nav.intake_today_count')) ?>"
         data-pace-label="<?= $escape($t('nav.footer_pace')) ?>">
      <?php $productLink('intake'); ?>
      <progress class="lbb-footer-progress" data-footer-progress hidden
                data-milestone-label="<?= $escape($t('Fortschritt zur Etappe {next}')) ?>"
                data-progress-label="<?= $escape($t('{count} von {next}')) ?>"></progress>
    </div>
    <nav class="studio-workspace-nav" aria-label="<?= $escape($t('Arbeitsbereiche')) ?>">
      <div class="lbb-product-workflow" role="group" aria-label="<?= $escape($t('Arbeitsfluss')) ?>">
        <?php foreach ($workflowGroups as $group) $productLink($group); ?>
      </div>
      <div class="lbb-product-tools" role="group" aria-label="<?= $escape($t('Werkzeuge')) ?>">
        <?php foreach ($toolGroups as $group) $productLink($group, 'lbb-product-tool'); ?>
      </div>
    </nav>
    <?php $productLink('review', 'lbb-product-mobile'); ?>
    <?php $productLink('inbox', 'lbb-product-mobile'); ?>
    <details class="lbb-workspace-picker" data-workspace-picker>
      <summary<?= $pickerLabel !== '' ? ' data-current-workspace' : '' ?> title="<?= $escape($pickerLabel === '' ? $t('Mehr') : $t('Mehr').', '.$pickerLabel) ?>">
        <?= $icon('chev-down') ?>
        <span><?= $escape($t('Mehr')) ?></span>
        <?php if ($pickerLabel !== ''): ?><span class="lbb-visually-hidden">, <?= $escape($pickerLabel) ?></span><?php endif; ?>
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
