<?php

$pageTitle = $t('URL erfassen – so funktioniert’s').' · '.\App\AppInfo::NAME.' '.\App\AppInfo::RELEASE_NAME;
$activeWorkspace = 'intake';
$workspaceSection = 'help';
$shellClass = 'studio-settings-shell';
$bodyAttributes = ['data-studio-settings' => true];
ob_start();
?>
<link rel="stylesheet" href="/css/studio-intake.css?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/css/studio-intake.css'), 0, 16) ?>">
<link rel="stylesheet" href="/css/studio-settings.css?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/css/studio-settings.css'), 0, 16) ?>">
<script src="/js/i18n.js?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/js/i18n.js'), 0, 16) ?>" defer></script>
<?php
$pageHead = ob_get_clean();
ob_start();
?>
    <main id="main" tabindex="-1" class="studio-settings-main">
      <div class="studio-settings-content">
        <header class="studio-settings-heading">
          <div>
            <p class="studio-eyebrow"><?= $escape($t('Eingang')) ?></p>
            <h1><?= $escape($t('URL erfassen – so funktioniert’s')) ?></h1>
          </div>
        </header>
        <div class="studio-settings-panel">
          <?php $helpHeadingTag = 'h2'; require __DIR__.'/intake-help-content.php'; ?>
          <p class="studio-intake-help-return"><a href="/"><?= $escape($t('Zurück zur URL-Erfassung')) ?></a></p>
        </div>
      </div>
    </main>
<?php
$pageContent = ob_get_clean();
require __DIR__.'/layout.php';
