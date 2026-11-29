<?php

/** Full Studio documents. Slots contain rendered template markup. */
$attributes = static function (array $attributes) use ($escape): void {
    foreach ($attributes as $name => $value) {
        if ($value !== false && $value !== null) {
            echo ' '.$escape($name).($value === true ? '' : '="'.$escape($value).'"');
        }
    }
};
if (!($standalone ?? false)) {
    $icon = require __DIR__.'/partials/icon.php';
    require __DIR__.'/workspace-navigation.php';
}
$theme = ($request ?? null)?->attributes->get('studio_theme', 'system') ?? 'system';
$themeColors = ['light' => '#f4f5f6', 'dark' => '#0d0f11'];
?>
<!doctype html>
<html lang="<?= $escape($locale) ?>" data-theme="<?= $escape($theme) ?>"<?php if (isset($utilityWarning)): ?> data-service-status="<?= $utilityWarning ? 'warning' : 'ok' ?>"<?php endif; ?>>
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="color-scheme" content="<?= $theme === 'system' ? 'light dark' : $escape($theme) ?>">
  <?php if ($theme === 'system'): ?>
    <meta name="theme-color" content="<?= $themeColors['light'] ?>" media="(prefers-color-scheme: light)">
    <meta name="theme-color" content="<?= $themeColors['dark'] ?>" media="(prefers-color-scheme: dark)">
  <?php else: ?>
    <meta name="theme-color" content="<?= $themeColors[$theme] ?? $themeColors['dark'] ?>">
  <?php endif; ?>
  <title><?= $escape($pageTitle) ?></title>
  <?php require __DIR__.'/styles.php'; ?>
  <?php if (!($standalone ?? false)): ?>
    <link rel="stylesheet" href="/css/studio-utilities.css?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/css/studio-utilities.css'), 0, 16) ?>">
    <script src="/js/studio-utilities.js?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/js/studio-utilities.js'), 0, 16) ?>" defer></script>
    <script src="/js/studio-palette.js?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/js/studio-palette.js'), 0, 16) ?>" defer></script>
  <?php endif; ?>
  <?= $pageHead ?? '' ?>
</head>
<body data-studio<?php $attributes($bodyAttributes ?? []); ?>>
  <a class="lbb-skip-link" href="#<?= $escape($mainId ?? 'main') ?>"><?= $escape($t('Zum Hauptinhalt')) ?></a>
  <?php if ($standalone ?? false): ?>
    <?= $pageContent ?>
  <?php else: ?>
    <div class="studio-shell<?= isset($shellClass) ? ' '.$escape($shellClass) : '' ?>" data-product-shell<?php $attributes($shellAttributes ?? []); ?>>
      <header class="lbb-workspace-header" data-studio-header>
        <div class="studio-header">
          <?php require __DIR__.'/brand.php'; ?>
          <div class="studio-header-tools" data-command-palette-slot>
            <?= $pageTools ?? '' ?>
            <?php require __DIR__.'/utility-navigation.php'; ?>
            <?php require __DIR__.'/language.php'; ?>
          </div>
          <div class="lbb-header-actions">
            <a class="lbb-btn lbb-btn--ghost lbb-header-intake" href="/#studio-url"<?= $navigationShortcut('nav.intake', $t('Erfassen')) ?><?= $workspaceGroup === 'intake' ? ' aria-current="true"' : '' ?>>
              <?= $icon('plus') ?> <?= $escape($t('Erfassen')) ?>
            </a>
            <?php require __DIR__.'/partials/command-palette.php'; ?>
            <a class="lbb-btn lbb-btn--ghost studio-utility-link" href="/status"<?= $navigationShortcut('nav.status', $t('Dienste')) ?>
               data-utility-open="status" aria-haspopup="dialog" data-utility-title="<?= $escape($t('Systemstatus')) ?>"<?= $workspaceGroup === 'services' ? ' aria-current="true"' : '' ?>>
              <?= $icon('activity') ?> <span><?= $escape($t('Dienste')) ?></span>
              <span class="lbb-service-warning" data-utility-warning-dot><?= $escape($t('Warnung')) ?></span>
            </a>
          </div>
        </div>
        <?php require __DIR__.'/workspace-tabs.php'; ?>
      </header>
      <?php if (isset($pageFlash)): ?>
        <div class="lbb-shell-content">
          <div class="lbb-flash"><?= $pageFlash ?></div>
          <?= $pageContent ?>
        </div>
      <?php else: ?>
        <?= $pageContent ?>
      <?php endif; ?>
      <?php if ($collapsibleNavigation ?? false): ?>
        <details class="review-navigation" data-review-navigation>
          <summary><?= $escape($t('Navigation')) ?></summary>
        </details>
      <?php endif; ?>
      <?= $pageStatus ?? '' ?>
      <?= $afterNavigation ?? '' ?>
      <?php require __DIR__.'/navigation.php'; ?>
    </div>
  <?php endif; ?>
  <?php if (isset($i18nJson)): ?>
    <script id="studio-i18n" type="application/json"><?= $i18nJson ?></script>
  <?php endif; ?>
  <?= $pageEnd ?? '' ?>
</body>
</html>
