<?php

/** @var \App\Entity\Finding $finding */
/** @var string $interactiveCsrfToken */
/** @var string $returnPath */
/** @var callable $escape */
/** @var callable $t */

$pageTitle = $t('Interaktiv prüfen').' · '.$finding->getDomain()->getHostname();
$standalone = true;
ob_start();
?>
<link rel="stylesheet" href="/css/studio-review-interactive.css?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/css/studio-review-interactive.css'), 0, 16) ?>">
<?php
$pageHead = ob_get_clean();
ob_start();
?>
<main id="main" tabindex="-1" class="interactive-shell novnc-shell">
    <header class="interactive-header">
      <div>
        <p class="studio-eyebrow"><?= $escape($t('Interaktiv prüfen')) ?></p>
        <h1><?= $escape($finding->getDomain()->getHostname()) ?></h1>
        <p class="interactive-url"><?= $escape($finding->getPocUrl()) ?></p>
      </div>
      <a class="interactive-back" href="<?= $escape($returnPath) ?>"><?= $escape($t(str_starts_with($returnPath, '/findings/') ? 'Zurück zum Beleg' : 'Zurück zum Review')) ?> ↩</a>
    </header>
    <?php require __DIR__.'/review-novnc-panel.php'; ?>
  </main>
<?php
$pageContent = ob_get_clean();
require __DIR__.'/layout.php';
