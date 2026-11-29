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
    require __DIR__.'/workspace-navigation.php';
}
?>
<!doctype html>
<html lang="<?= $escape($locale) ?>"<?php if (isset($utilityWarning)): ?> data-service-status="<?= $utilityWarning ? 'warning' : 'ok' ?>"<?php endif; ?>>
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="color-scheme" content="dark">
  <meta name="theme-color" content="#121416">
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
  <?php if ($standalone ?? false): ?>
    <?= $pageContent ?>
  <?php else: ?>
    <div class="studio-shell<?= isset($shellClass) ? ' '.$escape($shellClass) : '' ?>" data-product-shell<?php $attributes($shellAttributes ?? []); ?>>
      <header class="lbb-workspace-header" data-studio-header>
        <div class="studio-header">
          <?php require __DIR__.'/brand.php'; ?>
          <div class="studio-header-tools" data-command-palette-slot>
            <?= $pageTools ?? '' ?>
            <?php require __DIR__.'/partials/command-palette.php'; ?>
            <?php require __DIR__.'/utility-navigation.php'; ?>
            <?php require __DIR__.'/language.php'; ?>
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
