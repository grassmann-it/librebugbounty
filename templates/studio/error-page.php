<?php

$pageTitle = $title.' · '.\App\AppInfo::NAME;
$activeWorkspace = '';
$shellClass = 'studio-list-shell';
ob_start();
?>
<link rel="stylesheet" href="/css/studio-inventory.css?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/css/studio-inventory.css'), 0, 16) ?>">
<?php
$pageHead = ob_get_clean();
ob_start();
?>
    <main id="main" tabindex="-1" class="studio-list-main">
      <?php
      $pageHeader = ['title' => $title, 'eyebrow' => $t('HTTP {status}', ['status' => $status])];
      require __DIR__.'/partials/page-header.php';
      ?>
      <p><?= $escape($t($reason)) ?></p>
      <?php
      $button = ['label' => $t($backLabel), 'href' => $backPath, 'variant' => 'primary'];
      require __DIR__.'/partials/button.php';
      ?>
    </main>
<?php
$pageContent = ob_get_clean();
require __DIR__.'/layout.php';
