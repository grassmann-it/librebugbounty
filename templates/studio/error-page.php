<!doctype html>
<html lang="<?= $escape($locale) ?>">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="color-scheme" content="dark">
  <title><?= $escape($title) ?> · <?= $escape(\App\AppInfo::NAME) ?></title>
  <?php require __DIR__.'/styles.php'; ?>
  <link rel="stylesheet" href="/css/studio-inventory.css">
</head>
<body data-studio>
  <div class="studio-shell studio-list-shell">
    <header class="studio-header">
      <?php require __DIR__.'/brand.php'; ?>
      <div class="studio-header-tools"><?php require __DIR__.'/language.php'; ?></div>
    </header>
    <main class="studio-list-main">
      <div class="studio-list-heading">
        <div><p class="studio-eyebrow">HTTP <?= $status ?></p><h1><?= $escape($title) ?></h1></div>
      </div>
      <p><?= $escape($t($reason)) ?></p>
      <a class="studio-list-button studio-list-button-primary" href="<?= $escape($backPath) ?>"><?= $escape($t($backLabel)) ?></a>
    </main>
    <?php $activeWorkspace = ''; require __DIR__.'/navigation.php'; ?>
  </div>
</body>
</html>
