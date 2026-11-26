<?php

/** Full Studio documents. Slots contain rendered template markup. */
$attributes = static function (array $attributes) use ($escape): void {
    foreach ($attributes as $name => $value) {
        if ($value !== false && $value !== null) {
            echo ' '.$escape($name).($value === true ? '' : '="'.$escape($value).'"');
        }
    }
};
?>
<!doctype html>
<html lang="<?= $escape($locale) ?>">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="color-scheme" content="dark">
  <meta name="theme-color" content="#121416">
  <title><?= $escape($pageTitle) ?></title>
  <?php require __DIR__.'/styles.php'; ?>
  <?= $pageHead ?? '' ?>
</head>
<body data-studio<?php $attributes($bodyAttributes ?? []); ?>>
  <?php if ($standalone ?? false): ?>
    <?= $pageContent ?>
  <?php else: ?>
    <div class="studio-shell<?= isset($shellClass) ? ' '.$escape($shellClass) : '' ?>"<?php $attributes($shellAttributes ?? []); ?>>
      <header class="studio-header" data-studio-header>
        <?php require __DIR__.'/brand.php'; ?>
        <div class="studio-header-tools">
          <?= $pageTools ?? '' ?>
          <?php require __DIR__.'/language.php'; ?>
        </div>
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
        <details class="review-navigation" open data-review-navigation>
          <summary><?= $escape($t('Navigation')) ?></summary>
      <?php endif; ?>
      <?php require __DIR__.'/navigation.php'; ?>
      <?php if ($collapsibleNavigation ?? false): ?>
        </details>
      <?php endif; ?>
      <?= $afterNavigation ?? '' ?>
      <?= $pageStatus ?? '' ?>
    </div>
  <?php endif; ?>
  <?php if (isset($i18nJson)): ?>
    <script id="studio-i18n" type="application/json"><?= $i18nJson ?></script>
  <?php endif; ?>
  <?= $pageEnd ?? '' ?>
</body>
</html>
