<?php

use App\Pipeline\FindingState\RetestReviewState;
use App\Service\StudioExportProfileService;

/** @var \App\Dto\FindingDetailView $view */
/** @var callable $escape */
/** @var callable $csrfField */
/** @var ?string $message */
/** @var ?string $error */
/** @var ?string $returnPath */
$finding = $view->finding;
$assessment = $finding->getManualAssessment();
$state = $view->assessmentState;
$fixedReviewDueAt = $finding->getFixedReviewDueAt();
$fixWindow = RetestReviewState::windowKey($finding);
$latestRun = $state->latestRun;
$latestJob = $view->screenshotJobs[0] ?? null;
$captureLabels = [
    'initialUrl' => 'Start-URL', 'finalUrl' => 'Endgültige URL',
    'triggerJobId' => 'Auslösender Screenshot-Auftrag', 'triggerEvidenceId' => 'Auslösender Beleg',
    'initialHttpStatus' => 'HTTP-Status beim Start', 'currentHttpStatus' => 'HTTP-Status bei Aufnahme',
    'captureMethod' => 'Aufnahmemethode',
];
$renderProvenance = static function (array $provenance, bool $captured = true, bool $details = true) use ($escape, $locale, $captureLabels, $t): void {
    ?>
    <div data-capture-provenance>
      <p class="studio-challenge-notice"><?= $escape(StudioExportProfileService::captureDescription($provenance, $locale, $captured)) ?></p>
      <?php if ($details): ?>
      <dl class="studio-record-data">
        <?php foreach ($captureLabels as $key => $label): ?>
          <dt><?= $escape($t($label)) ?></dt><dd><code><?= $escape($provenance[$key] ?? $t('unbekannt')) ?></code></dd>
        <?php endforeach; ?>
      </dl>
      <?php endif; ?>
    </div>
    <?php
};
$reviewResetById = [];
foreach ($view->reviewResets as $reset) {
    $reviewResetById[$reset->getId()] = $reset;
}
$returnPath ??= null;
parse_str(parse_url($returnPath ?? '', PHP_URL_QUERY) ?? '', $returnQuery);
$backLabel = match (parse_url($returnPath ?? '', PHP_URL_PATH)) {
    \App\Service\WorkInbox::PATH => 'inbox.back',
    '/errors' => 'Zur Fehlerübersicht',
    '/review' => 'Zur Review',
    default => ($returnQuery['view'] ?? null) === 'workbasket' ? 'Zum Arbeitskorb' : 'Zum Bestand',
};
$returnField = $returnPath !== null
    ? '<input type="hidden" name="return_to" value="'.$escape($returnPath).'">'
    : '';
$errorForForm = static fn (string $form): ?array => ($formError['form'] ?? null) === $form ? $formError : null;
$fieldErrorAttributes = static fn (?array $error, string $field, string $id): string => ($error['field'] ?? null) === $field
    ? ' aria-invalid="true" aria-describedby="'.$escape($id).'-error" autofocus'
    : '';
$showFormError = static function (?array $error, string $id, ?string $field = null) use ($escape): void {
    if ($error === null || ($field !== null && $error['field'] !== $field)) {
        return;
    }
    ?>
    <p id="<?= $escape($id) ?>-error" class="studio-detail-error" role="alert"<?= $field === null ? ' tabindex="-1" autofocus' : '' ?>><?= $escape($error['message']) ?></p>
    <?php
};
$jobLabel = static fn (string $status): string => $t(match ($status) {
    'queued' => 'Vorgemerkt',
    'running' => 'Aufnahme läuft',
    'available' => 'Aufnahme abgeschlossen',
    'failed' => 'Aufnahme fehlgeschlagen',
    default => $status,
});
$jobTone = static fn (string $status): string => match ($status) {
    'queued', 'running' => 'pending',
    'available' => 'success',
    'failed' => 'error',
    default => 'neutral',
};
$storedTime = static function (?string $value) use ($formatTime, $t): string {
    if ($value === null || $value === '') {
        return $t('Zeitpunkt unbekannt');
    }
    try {
        return $formatTime(new \DateTimeImmutable($value));
    } catch (\Throwable) {
        return $value;
    }
};

$pageTitle = $finding->getDomain()->getHostname().' · '.$t('Fall').' · '.\App\AppInfo::NAME.' '.\App\AppInfo::RELEASE_NAME;
$activeWorkspace = 'finding';
$shellClass = 'studio-detail-shell';
$bodyAttributes = ['data-studio-detail' => true];
ob_start();
?>
<link rel="stylesheet" href="/css/studio-detail.css?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/css/studio-detail.css'), 0, 16) ?>">
<link rel="stylesheet" href="/css/studio-follow-up.css?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/css/studio-follow-up.css'), 0, 16) ?>">
<?php if (!empty($gmailTracking)): ?>
<script defer src="/js/gmail-follow-up.js?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/js/gmail-follow-up.js'), 0, 16) ?>"></script>
<?php endif; ?>
<link rel="stylesheet" href="/css/studio-recovery.css?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/css/studio-recovery.css'), 0, 16) ?>">
<script src="/js/i18n.js?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/js/i18n.js'), 0, 16) ?>" defer></script>
<script src="/js/studio-detail.js?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/js/studio-detail.js'), 0, 16) ?>" defer></script>
<?php
$pageHead = ob_get_clean();
ob_start();
?>
    <main id="main" tabindex="-1" class="lbb-main-scroll"><div class="studio-detail-workspace" id="studio-detail-main">
      <div class="studio-case-heading">
        <div class="studio-case-title">
          <p class="studio-eyebrow"><?= $escape($t('Fall')) ?> · <?= $escape(substr($finding->getId(), 0, 8)) ?></p>
          <h1><?= $escape($finding->getDomain()->getHostname()) ?></h1>
          <?php if (strcasecmp($finding->getTitle(), $finding->getDomain()->getHostname()) !== 0): ?>
            <p class="studio-case-subtitle"><?= $escape($finding->getTitle()) ?></p>
          <?php endif; ?>
        </div>
        <a class="studio-detail-back" href="<?= $escape($returnPath ?? '/findings') ?>"><span aria-hidden="true">←</span> <?= $escape($t($backLabel)) ?></a>
      </div>

      <?php if ($message !== null && $message !== ''): ?>
        <p class="studio-detail-feedback" data-tone="success" role="status"><?= $escape($message) ?></p>
      <?php endif; ?>
      <?php if ($error !== null && $error !== ''): ?>
        <p class="studio-detail-feedback" data-tone="error" role="alert"><?= $escape($error) ?></p>
      <?php endif; ?>
      <nav class="studio-case-tabs" aria-label="<?= $escape($t('Bereiche dieses Falls')) ?>">
        <?php foreach ($caseTabs as $tab => $label): ?>
          <a href="<?= $escape($tabUrl($tab)) ?>" data-case-tab="<?= $escape($tab) ?>"<?= $activeTab === $tab ? ' aria-current="page"' : '' ?>><?= $escape($t($label)) ?></a>
        <?php endforeach; ?>
      </nav>

      <div class="studio-case-layout">
        <div class="studio-case-panels">
          <?php foreach ($caseTabs as $tab => $label): ?>
            <div class="studio-case-panel" data-case-panel="<?= $escape($tab) ?>"<?= $activeTab === $tab ? ' data-case-selected' : '' ?>>
              <?php if ($tab === 'analysis'): ?>
                <?php if (($findingAnalysis ?? null) !== null): ?>
                  <?php require __DIR__.'/finding-analysis.php'; ?>
                <?php else: ?>
                  <section class="studio-work-card" id="befundanalyse">
                    <h2><?= $escape($t('Befundanalyse')) ?></h2>
                    <p><?= $escape($t('Keine Befundanalyse verfügbar.')) ?></p>
                  </section>
                <?php endif; ?>
              <?php else: ?>
                <?php require __DIR__.'/finding-tabs/'.$tab.'.php'; ?>
              <?php endif; ?>
            </div>
          <?php endforeach; ?>
        </div>
        <?php require __DIR__.'/finding-tabs/verdict.php'; ?>
      </div>
    </div></main>
<?php
$pageContent = ob_get_clean();
require __DIR__.'/layout.php';
