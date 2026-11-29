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
<main class="interactive-shell novnc-shell">
    <header class="interactive-header">
      <div>
        <p class="studio-eyebrow"><?= $escape($t('Interaktiv prüfen')) ?></p>
        <h1><?= $escape($finding->getDomain()->getHostname()) ?></h1>
        <p class="interactive-url"><?= $escape($finding->getPocUrl()) ?></p>
      </div>
      <?php
      // The controller validates return_to; also keep standalone template use local.
      $returnPath = isset($returnPath) && preg_match('~^/review(?:[/?]|$)~D', $returnPath) && !preg_match('/[\r\n]/', $returnPath) ? $returnPath : '/review';
      ?>
      <a class="interactive-back" href="<?= $escape($returnPath) ?>"><?= $escape($t('Zurück zum Review')) ?> ↩</a>
    </header>
    <?php require __DIR__.'/review-novnc-panel.php'; ?>
  </main>
<?php
$pageContent = ob_get_clean();
require __DIR__.'/layout.php';
