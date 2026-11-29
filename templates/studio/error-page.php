<?php

$pageTitle = $title.' · '.\App\AppInfo::NAME;
$activeWorkspace = '';
$shellClass = 'studio-list-shell';
ob_start();
?>
<link rel="stylesheet" href="/css/studio-inventory.css">
<?php
$pageHead = ob_get_clean();
ob_start();
?>
    <main class="studio-list-main">
      <div class="studio-list-heading">
        <div><p class="studio-eyebrow">HTTP <?= $status ?></p><h1><?= $escape($title) ?></h1></div>
      </div>
      <p><?= $escape($t($reason)) ?></p>
      <a class="studio-list-button studio-list-button-primary" href="<?= $escape($backPath) ?>"><?= $escape($t($backLabel)) ?></a>
    </main>
<?php
$pageContent = ob_get_clean();
require __DIR__.'/layout.php';
