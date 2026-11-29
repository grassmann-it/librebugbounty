<?php
/** @var string $utility */
/** @var string $utilityTitle */
/** @var string $utilityTemplate */

$pageTitle = $utilityTitle.' · '.$app['name'].' '.$app['releaseName'];
$activeWorkspace = $utility;
$shellClass = 'studio-settings-shell';
$bodyAttributes = ['data-studio-settings' => true];
ob_start();
?>
<link rel="stylesheet" href="/css/studio-settings.css">
<link rel="stylesheet" href="/css/studio-about.css">
<link rel="stylesheet" href="/css/studio-follow-up.css">
<script src="/js/i18n.js" defer></script>
<?php
$pageHead = ob_get_clean();
ob_start();
?>
    <main class="studio-settings-main">
      <div class="studio-settings-content">
        <header class="studio-settings-heading lbb-pagehead">
          <div>
            <?php if ($utility === 'about'): ?><p class="studio-eyebrow"><?= $escape($t('Arbeitsumgebung')) ?></p><?php endif; ?>
            <h1><?= $escape($utilityTitle) ?></h1>
          </div>
        </header>
        <?php require $utilityTemplate; ?>
      </div>
    </main>
<?php
$pageContent = ob_get_clean();
require __DIR__.'/layout.php';
