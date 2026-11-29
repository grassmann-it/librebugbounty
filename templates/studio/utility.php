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
<link rel="stylesheet" href="/css/studio-settings.css?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/css/studio-settings.css'), 0, 16) ?>">
<link rel="stylesheet" href="/css/studio-about.css?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/css/studio-about.css'), 0, 16) ?>">
<link rel="stylesheet" href="/css/studio-follow-up.css?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/css/studio-follow-up.css'), 0, 16) ?>">
<script src="/js/i18n.js?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/js/i18n.js'), 0, 16) ?>" defer></script>
<?php
$pageHead = ob_get_clean();
ob_start();
?>
    <main tabindex="-1" id="main" class="studio-settings-main">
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
