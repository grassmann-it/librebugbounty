<?php

use App\Value\FindingReadLabels;
use App\Value\CribrumBadgeCatalog;

/** @var \App\Dto\ReviewQueueView $view */
/** @var callable $escape */
/** @var callable $csrfField */
/** @var ?string $message */
/** @var ?string $error */
/** @var array<string, string> $submitted */
/** @var string $contextToken */
$detail = $view->detail;
$finding = $detail?->finding;
$fixedReviewDueAt = $finding?->getFixedReviewDueAt();
$state = $detail?->assessmentState;
$latestRun = $state?->latestRun;
$isNotice = $view->notice ?? false;
$isRecoveryReview = ($detail?->reviewDisposition['state'] ?? null) === 'active' && $finding?->getManualAssessment() !== null;
$canKeep = ($isNotice || $isRecoveryReview) && ($fixedReviewDueAt === null || $state->needsConfirmation);
$selectedEvidenceId = $view->selectedEvidenceId;
$lastReviewedId = $view->lastReviewedId;
$submitted ??= [];
$fixedLabel = $t('Behoben');
$confirmedLabel = $t('Verwundbar');
$kindLabels = ['all' => 'Alle offenen', 'changed' => 'Neue Hinweise', 'inconclusive' => 'Uneindeutig', 'error' => 'Technischer Fehler', 'unchecked' => 'Ohne technische Prüfung'];
$noticeReasonLabels = ['classification_changed' => 'Klassifikation geändert · Sichtung erforderlich', 'waf_block' => 'Neue WAF-Blockade · Mail wartet auf Sichtung', 'contradiction' => 'Widerspruch zum Urteil', 'inconclusive' => 'Uneindeutiges Ergebnis', 'error' => 'Technischer Fehler'];
$storedTime = static function (?string $value) use ($formatTime): string {
    return $formatTime($value === null || $value === '' ? null : new \DateTimeImmutable($value, new \DateTimeZone('UTC')), true);
};
$imageLabels = ['ready' => 'Bildbereit', 'all' => 'Alle Bildzustände', 'missing' => 'Ohne lesbares Bild'];
$claimLabels = [
    'xss' => 'XSS', 'sql_injection' => 'SQL-Injection', 'local_file_inclusion' => 'Local File Inclusion',
    'remote_file_inclusion' => 'Remote File Inclusion', 'information_disclosure' => 'Information Disclosure',
    'error_disclosure' => 'Fehlermeldung offengelegt', 'stack_trace' => 'Stacktrace',
    'component:sql_error_observation' => 'SQL-Fehler beobachtet',
    'component:xss_confirmed' => 'XSS',
];
$claimStateLabels = [
    'observed' => 'Beobachtet', 'suspected' => 'Verdacht', 'confirmed' => 'Bestätigt',
    'rejected' => 'Abgelehnt', 'resolved' => 'Behoben', 'stale' => 'Aktuell nicht belegt',
];
$submittedClaimSelection = ($submitted['claim_selection_version'] ?? null) === '1' && is_array($submitted['claim_selection'] ?? null)
    ? $submitted['claim_selection'] : null;
$reviewClaimRows = $view->claims;
usort($reviewClaimRows, static function (array $a, array $b) use ($locale): int {
    $historical = static fn (array $row): int => in_array($row['selectionState'] ?? $row['state'] ?? null, ['rejected', 'resolved', 'stale'], true) ? 1 : 0;
    return [$historical($a), CribrumBadgeCatalog::entry((string) ($a['displayCode'] ?? $a['claim']), $locale)['rank'], $a['claim']]
        <=> [$historical($b), CribrumBadgeCatalog::entry((string) ($b['displayCode'] ?? $b['claim']), $locale)['rank'], $b['claim']];
});
$reviewSelectedCount = count(array_filter($reviewClaimRows, static function (array $row) use ($submittedClaimSelection): bool {
    if (($row['kind'] ?? null) === 'proof') return (bool) ($row['selectionSeeded'] ?? false);
    return $submittedClaimSelection !== null
        ? (($submittedClaimSelection[$row['claim']]['selected'] ?? null) === '1')
        : (bool) ($row['selectionSeeded'] ?? false);
}));
$reviewUrl = static function (array $changes) use ($view, $reviewTrailId): string {
    $query = ['kind' => $view->kind, 'images' => $view->images, 'trail' => $reviewTrailId];
    parse_str((string) parse_url($view->currentPath, PHP_URL_QUERY), $currentQuery);
    if (isset($currentQuery['card'])) {
        $query['card'] = $currentQuery['card'];
    }
    if ($view->after !== null) {
        $query['after'] = $view->after;
        if ($view->afterRank !== null && ($changes['after'] ?? $view->after) === $view->after) {
            $query['after_rank'] = $view->afterRank;
        }
    }
    return '/review?'.http_build_query(array_replace($query, $changes), '', '&', PHP_QUERY_RFC3986);
};
$allImagesPath = $reviewUrl(['images' => 'all', 'after' => '']);
$findingPath = $finding === null ? null : '/findings/'.$finding->getId();
$notes = $finding?->getPrivateNotes();
$findingLink = $findingPath === null ? null : $findingPath.'?'.http_build_query(['return_to' => $view->currentPath], '', '&', PHP_QUERY_RFC3986);
$lastReviewedLink = $lastReviewedId === null ? null : '/findings/'.$lastReviewedId.'?'.http_build_query(['return_to' => $view->currentPath], '', '&', PHP_QUERY_RFC3986);
$canAcknowledge = $finding !== null && $view->eligible;
$canAssess = $canAcknowledge && ($fixedReviewDueAt === null || $state->needsConfirmation);
$isDeferred = ($detail?->reviewDisposition['state'] ?? null) === 'deferred';
$canQuickDefer = $canAcknowledge && !$isDeferred;
$pocUrl = $finding?->getPocUrl();
$canOpenPoc = $finding !== null && $checksAllowed
    && \App\Service\ValidationService::findingBrowserUrlMatches($pocUrl, $finding->getDomain()->getHostname());
$latestCaptureMetadata = $retryJob?->getCaptureMetadata() ?? [];
// Unknown/missing clearance is not proof of an unresolved protection capture.
$hasUnresolvedChallenge = $retryJob !== null
    && ($latestCaptureMetadata['challengeDetected'] ?? null) === true
    && ($latestCaptureMetadata['challengeCleared'] ?? null) === false;
$canInteractiveReview = $finding !== null && !$finding->isDiscarded() && $canOpenPoc;
$hasReadableImage = count(array_filter($detail?->screenshots ?? [], static fn (array $shot): bool => $shot['available'])) > 0;
$hasError = $error !== null && $error !== '';
$waitingForImages = $view->total === 0 && $view->images === 'ready' && $view->counts[$view->kind] > 0;
$roundComplete = $finding === null && !$hasError && !$isFirstStart && $view->after !== null;
$evidenceLabels = [];
$unavailableEvidence = [];
foreach ($detail?->screenshots ?? [] as $index => $shot) {
    $id = $shot['evidence']->getId();
    $evidenceLabels[$id] = $t('Bild {number}', ['number' => $formatNumber($index + 1)]).' · '.$t('Aufnahme').': '.$formatTime($shot['capturedAt'], true);
    if (($shot['job']?->getCaptureMetadata()['interactive'] ?? false) === true) {
        $evidenceLabels[$id] .= ' · '.$t('Interaktiv');
    }
    if (!$shot['available']) {
        $evidenceLabels[$id] .= ' · '.$t('Datei nicht lesbar');
        $unavailableEvidence[$id] = true;
    }
}

$pageTitle = $t('Review').' · '.\App\AppInfo::NAME.' '.\App\AppInfo::RELEASE_NAME;
$activeWorkspace = 'review';
$shellClass = 'studio-review-shell';
$shellAttributes = ['data-review-shell' => true, 'data-review-preloads' => json_encode($view->preloadImages, JSON_THROW_ON_ERROR)];
$bodyAttributes = [
    'data-studio-review' => true,
    'data-review-trail' => $reviewTrailId,
    'data-review-decision-delay' => $reviewDecisionDelaySeconds,
    'data-review-preload-count' => $reviewPreloadCount,
    'data-total' => $view->total,
    'data-remaining' => $view->remaining,
    'data-current-id' => $finding?->getId() ?? '',
    'data-review-host' => $finding?->getDomain()->getHostname() ?? '',
    'data-review-skip-rank' => $view->skipRank,
    'data-review-cursor-rank' => $view->cursorRank,
];
ob_start();
?>
<link rel="stylesheet" href="/css/studio-review.css?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/css/studio-review.css'), 0, 16) ?>">
<link rel="stylesheet" href="/css/studio-review-focus.css?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/css/studio-review-focus.css'), 0, 16) ?>">
<link rel="stylesheet" href="/css/studio-review-queue.css?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/css/studio-review-queue.css'), 0, 16) ?>">
<link rel="stylesheet" href="/css/studio-recovery.css?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/css/studio-recovery.css'), 0, 16) ?>">
<link rel="stylesheet" href="/css/studio-review-interactive.css?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/css/studio-review-interactive.css'), 0, 16) ?>">
<script src="/js/i18n.js?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/js/i18n.js'), 0, 16) ?>" defer></script>
<script src="/js/studio-review-viewer.js?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/js/studio-review-viewer.js'), 0, 16) ?>" defer></script>
<script src="/js/studio-review-preload.js?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/js/studio-review-preload.js'), 0, 16) ?>" defer></script>
<script src="/js/studio-review-queue.js?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/js/studio-review-queue.js'), 0, 16) ?>" defer></script>
<script src="/js/studio-review.js?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/js/studio-review.js'), 0, 16) ?>" defer></script>
<script type="module" src="/js/studio-review-novnc.js?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/js/studio-review-novnc.js'), 0, 16) ?>"></script>
<?php
$pageHead = ob_get_clean();
ob_start();
?>
    <main id="main" tabindex="-1" class="lbb-main-scroll"><div class="review-workspace" id="review-main" tabindex="-1">
      <div class="review-network-status" role="status" tabindex="-1" data-review-network hidden>
        <span data-review-network-message></span>
        <a href="<?= $escape('/review?'.http_build_query(['trail' => $reviewTrailId, 'kind' => $view->kind, 'images' => $view->images], '', '&', PHP_QUERY_RFC3986)) ?>" data-review-recover hidden><?= $escape($t('Aktualisieren')) ?> ↻</a>
      </div>
      <div class="review-content">
        <div class="review-overview<?= $finding === null && !$roundComplete ? ' review-overview--empty' : '' ?>" data-review-overview>
          <details class="review-queue-panel"<?= $finding === null && !$roundComplete ? ' open' : '' ?> data-review-queue>
            <summary><strong>Review</strong><?php if (!$roundComplete): ?> <span>· <?= $formatNumber($view->remaining) ?> <?= $escape($t('noch in dieser Runde')) ?></span><?php endif; ?><span class="review-queue-selection"><?= $escape($t($kindLabels[$view->kind]).' · '.$t($imageLabels[$view->images])) ?></span></summary>
            <div class="review-queue-content" data-review-queue-content>
        <div class="review-heading">
          <div><p class="studio-eyebrow"><?= $escape($t('Manuelle Prüfung')) ?></p><h1>Review</h1><p><?= $escape($t('Bild ansehen. Angaben prüfen. Entscheiden.')) ?></p></div>
          <div class="review-supply" aria-label="<?= $escape($t('Gesamter Review-Vorrat')) ?>">
            <span class="review-supply-label"><?= $escape($t('Gesamter Vorrat')) ?></span>
            <span><i class="review-dot" aria-hidden="true"></i><strong data-review-count="ready"><?= $formatNumber($view->counts['ready']) ?></strong> <?= $escape($t('bildbereit')) ?></span>
            <a class="review-text-link" href="<?= $escape($allImagesPath) ?>"><strong data-review-count="missing"><?= $formatNumber($view->counts['missing']) ?></strong> <?= $escape($t('ohne lesbares Bild')) ?></a>
            <a href="/review?kind=changed&amp;images=all"><strong data-review-count="changed"><?= $formatNumber($view->counts['changed'] ?? 0) ?></strong> <?= $escape($t('neue Hinweise')) ?></a>
          </div>
        </div>

        <details class="review-filter-panel"><summary><span><?= $escape($t('Vorrat auswählen')) ?></span><span><?= $escape($t($kindLabels[$view->kind]).' · '.$t($imageLabels[$view->images])) ?></span></summary>
        <form method="get" action="/review" class="review-filters" aria-label="<?= $escape($t('Review-Vorrat auswählen')) ?>">
          <input type="hidden" name="trail" value="<?= $escape($reviewTrailId) ?>">
          <label for="review-kind"><span><?= $escape($t('Review-Anlass')) ?></span><select id="review-kind" name="kind"><?php foreach ($kindLabels as $value => $label): ?><option value="<?= $escape($value) ?>"<?= $view->kind === $value ? ' selected' : '' ?>><?= $escape($t($label).' · '.$formatNumber($view->counts[$value] ?? 0)) ?></option><?php endforeach; ?></select></label>
          <label for="review-images"><span><?= $escape($t('Bildbelege')) ?></span><select id="review-images" name="images"><?php foreach ($imageLabels as $value => $label): ?><option value="<?= $escape($value) ?>"<?= $view->images === $value ? ' selected' : '' ?>><?= $escape($t($label).' · '.$formatNumber($view->counts[$value])) ?></option><?php endforeach; ?></select></label>
          <button class="review-button lbb-btn lbb-btn--small review-filter-button" type="submit"><?= $escape($t('Auswahl anwenden')) ?></button>
          <p class="review-filter-note"><?= $escape($t('Unbewertete Fälle und neue Widersprüche, Unklarheiten oder Fehler nach einem Urteil. Passende Ergebnisse bleiben ohne neuen Hinweis. Zähler für den gesamten Review-Vorrat.')) ?></p>
        </form>
        </details>

        <div class="review-round">
          <p>
            <?php if ($finding !== null || $roundComplete): ?><strong><?= $formatNumber($view->remaining) ?></strong> <?= $escape($t('noch in dieser Runde')) ?> · <?php endif; ?>
            <span><?= $formatNumber($view->total) ?> <?= $escape($t('offene Fälle in der Auswahl')) ?></span>
            <?php if ($reviewTrailTruncated ?? false): ?><small class="review-trail-limit"><?= $escape($t('Der Verlauf enthält die letzten {count} Schritte.', ['count' => $formatNumber($reviewTrailLimit ?? 200)])) ?></small><?php endif; ?>
          </p>
          <div class="review-round-links"><?php if ($reviewContactBoardAvailable ?? false): ?><a href="/ai/contact-queue" target="_blank" rel="noopener noreferrer"><?= $escape($t('Kontaktboard')) ?> ↗</a><?php endif; ?><a href="<?= $escape($view->currentPath) ?>"><?= $escape($t('Aktualisieren')) ?> <span aria-hidden="true">↻</span></a><?php if ($view->after !== null): ?><a href="<?= $escape($view->restartPath) ?>"><?= $escape($t('Runde von vorn')) ?></a><?php endif; ?></div>
        </div>

            </div>
          </details>
          <div class="review-density-controls">
            <button type="button" class="lbb-btn lbb-btn--small" data-review-density-toggle data-shortcut-action="review.focus" aria-pressed="false" hidden>
              <span class="review-density-compact"><?= $escape($t('Kompakt')) ?></span>
              <span class="review-navigation-show"><?= $escape($t('Navigation einblenden')) ?></span>
              <kbd data-shortcut-hint="review.focus" hidden>F</kbd>
            </button>
            <button type="button" class="lbb-btn lbb-btn--small review-chrome-toggle" data-review-chrome-toggle data-shortcut-action="review.controls" aria-pressed="false" hidden><span data-review-chrome-label><?= $escape($t('Bedienelemente ausblenden')) ?></span><kbd data-shortcut-hint="review.controls" hidden>H</kbd></button>
          </div>
        </div>
        <?php if ($message !== null && $message !== ''): ?>
          <div class="review-feedback" data-tone="success" role="status"><span><?= $escape($message) ?></span><?php if ($lastReviewedBoardPath ?? null): ?><a href="<?= $escape($lastReviewedBoardPath) ?>"><?= $escape($t('Im Kontaktboard öffnen')) ?></a><?php endif; ?><?php if ($lastReviewedLink !== null): ?><a href="<?= $escape($lastReviewedLink) ?>" data-review-return-link><?= $escape($t('Letzten Fall öffnen')) ?> <span aria-hidden="true">↗</span></a><?php endif; ?></div>
        <?php endif; ?>
        <?php if ($hasError): ?><p class="review-feedback" data-tone="error" role="alert" tabindex="-1" data-review-error><?= $escape($error) ?></p><?php endif; ?>
        <?php if ($recoveryPrompt !== null): ?>
          <?php require __DIR__.'/partials/review-recovery-prompt.php'; ?>
        <?php elseif ($queuedCard !== '' || ($request ?? null)?->attributes->get('_review_preview')): ?>
          <template data-review-queued-prompt-template><?php require __DIR__.'/partials/review-recovery-prompt.php'; ?></template>
        <?php endif; ?>

        <?php if ($roundComplete): ?>
          <?php
          $icon = require __DIR__.'/partials/icon.php';
          $visited = array_filter($trail['entries'], static fn (array $entry): bool => $entry['kind'] === $view->kind && $entry['images'] === $view->images);
          $visitedCount = count(array_unique(array_column($visited, 'id')));
          ?>
          <section class="review-empty review-completion" aria-labelledby="review-empty-title">
            <div class="review-completion-copy">
              <div class="review-completion-symbol"><?= $icon('check-circle') ?></div>
              <h1 id="review-empty-title" tabindex="-1" data-review-focus><?= $escape($t('Runde beendet')) ?></h1>
              <p><?= $escape($t($view->total > 0
                  ? 'Übersprungene Fälle bleiben offen. Du kannst sie in einer neuen Runde wieder ansehen.'
                  : 'In dieser Auswahl sind keine Fälle mehr offen.')) ?></p>
              <div class="review-completion-actions">
                <?php if ($view->total > 0): ?><a class="lbb-btn lbb-btn--primary" href="<?= $escape($view->restartPath) ?>"><?= $escape($t('Neue Runde starten')) ?></a><?php endif; ?>
                <a class="lbb-btn<?= $view->total === 0 ? ' lbb-btn--primary' : '' ?>" href="/findings"><?= $escape($t('Zum Bestand')) ?></a>
                <?php if ($reviewBackAvailable): ?><button class="lbb-btn lbb-btn--ghost" data-shortcut-action="review.back" type="submit" form="review-back-form" data-review-back><?= $escape($t('Vorherigen Fall ansehen')) ?><kbd data-shortcut-hint="review.back" aria-hidden="true" hidden>↓</kbd></button><?php endif; ?>
              </div>
              <p class="review-submit-status" role="status" aria-live="polite" data-review-submit-status></p>
            </div>
            <dl class="review-completion-summary">
              <?php if ($visitedCount > 0): ?>
                <div><dt><?= $escape($t('In dieser Runde angesehen')) ?></dt><dd><?= $reviewTrailTruncated ? '≥ ' : '' ?><?= $escape($formatNumber($visitedCount)) ?></dd></div>
              <?php endif; ?>
              <div><dt><?= $escape($t('Offen in dieser Auswahl')) ?></dt><dd><?= $escape($formatNumber($view->total)) ?></dd></div>
            </dl>
          </section>
        <?php elseif ($finding === null): ?>
          <?php
          $icon = require __DIR__.'/partials/icon.php';
          $offerAllImages = $view->images !== 'all' && $view->counts['all'] > 0;
          $inventoryButtonStyle = $isFirstStart || $waitingForImages || $offerAllImages ? 'ghost' : 'primary';
          ?>
          <section class="review-empty review-empty-state" aria-labelledby="review-empty-title"<?= $isFirstStart ? ' data-first-start' : '' ?>>
            <div class="review-empty-symbol" aria-hidden="true">
              <?php if ($waitingForImages): ?>
                <svg class="lbb-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" focusable="false"><rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><path d="m21 15-5-5L5 21"/></svg>
              <?php else: ?>
                <?= $icon($isFirstStart ? 'plus' : 'review') ?>
              <?php endif; ?>
            </div>
            <p class="studio-eyebrow"><?= $escape($t($isFirstStart ? 'Manuelle Prüfung' : ($waitingForImages ? 'Bildbelege fehlen' : 'Keine passenden Fälle'))) ?></p>
            <h2 id="review-empty-title" tabindex="-1" data-review-focus><?= $escape($t($isFirstStart ? 'Noch keine Fälle' : ($waitingForImages ? 'Noch keine bildbereiten Fälle.' : 'Hier gibt es gerade nichts zu prüfen.'))) ?></h2>
            <p class="review-empty-description"><?= $escape($t($isFirstStart ? 'Erfasse eine URL. Der Screenshot entsteht im Hintergrund; danach kannst du den Fall prüfen, bewerten und exportieren.' : ($waitingForImages ? 'Laufende Aufnahmen erscheinen nach dem Neuladen.' : 'Ändere die Auswahl oder schau später noch einmal vorbei.'))) ?></p>
            <div class="review-empty-actions">
              <?php if ($isFirstStart): ?>
                <a class="review-button lbb-btn lbb-btn--small lbb-btn--primary" data-first-start-cta href="/"><?= $escape($t('URL erfassen')) ?></a>
              <?php elseif ($waitingForImages): ?>
                <a class="review-button lbb-btn lbb-btn--small lbb-btn--primary" href="<?= $escape($view->restartPath) ?>"><?= $escape($t('Vorrat neu laden')) ?></a>
                <a class="lbb-btn lbb-btn--small" href="<?= $escape($allImagesPath) ?>"><?= $escape($t('Auch ohne Bild ansehen')) ?></a>
              <?php elseif ($offerAllImages): ?>
                <a class="review-button lbb-btn lbb-btn--small lbb-btn--primary" href="<?= $escape($allImagesPath) ?>"><?= $escape($t('Alle Bildzustände ansehen')) ?></a>
              <?php endif; ?>
              <a class="lbb-btn lbb-btn--small lbb-btn--<?= $inventoryButtonStyle ?>" href="/findings"><?= $escape($t('Zum Bestand')) ?> <span aria-hidden="true">↗</span></a>
            </div>
          </section>
          <?php require __DIR__.'/partials/review-decision.php'; ?>
        <?php else: ?>
          <article class="review-card" data-review-card data-current-id="<?= $escape($finding->getId()) ?>">
            <div class="review-card-layout">
              <section class="review-evidence" aria-label="<?= $escape($t('Bildbeleg')) ?>">
                <div class="review-stage">
                <?php if (!$hasReadableImage): ?>
                  <div class="review-vnc-primary">
                    <p class="review-image-placeholder"><?= $escape($t($detail->screenshots === [] ? 'Kein Bildbeleg gespeichert' : 'Bilddatei nicht verfügbar')) ?></p>
                    <?php $returnPath = $view->currentPath; require __DIR__.'/review-novnc-panel.php'; ?>
                  </div>
                <?php else: ?>
                  <?php foreach ($detail->screenshots as $index => $shot): ?>
                    <?php $localImage = $shot['available'] && is_string($shot['url']) && str_starts_with($shot['url'], '/artifacts/'); ?>
                    <figure class="review-shot" data-review-shot="<?= $escape($shot['evidence']->getId()) ?>"<?= $selectedEvidenceId !== $shot['evidence']->getId() ? ' hidden' : '' ?>>
                      <?php if ($localImage): ?>
                        <a class="review-image-link" data-review-image-link href="<?= $escape($shot['url']) ?>" target="_blank" rel="noopener noreferrer" aria-label="<?= $escape($t('Bild {number} in Originalgröße öffnen', ['number' => $formatNumber($index + 1)])) ?>"><img src="<?= $escape($shot['url']) ?>" alt="<?= $escape($t('Gespeicherter Screenshot {number} für {host}', ['number' => $formatNumber($index + 1), 'host' => $finding->getDomain()->getHostname()])) ?>" loading="<?= $selectedEvidenceId === $shot['evidence']->getId() ? 'eager' : 'lazy' ?>" decoding="async" data-review-image data-review-sha256="<?= $escape($shot['evidence']->getSha256() ?? '') ?>"></a>
                      <?php else: ?>
                        <div class="review-image-empty"><span class="review-missing-symbol" aria-hidden="true">⊘</span><h4><?= $escape($t('Bilddatei nicht verfügbar')) ?></h4><p><?= $escape($t('Ein Bildbeleg ist gespeichert, aber seine Datei fehlt oder kann nicht gelesen werden.')) ?></p></div>
                      <?php endif; ?>
                      <figcaption data-review-image-caption>
                        <details class="review-image-details">
                          <summary>
                            <strong><?= $escape($t('Bild {number}', ['number' => $formatNumber($index + 1)])) ?></strong>
                            <?php if (($shot['job']?->getCaptureMetadata()['interactive'] ?? false) === true): ?><span class="review-interactive-label"><?= $escape($t('Interaktiv')) ?></span><?php endif; ?>
                            <span><?= $escape($t('Bilddetails')) ?></span>
                          </summary>
                          <div class="review-image-metadata">
                            <span><?= $escape($t('Aufnahme')) ?>: <?= $escape($formatTime($shot['capturedAt'], true)) ?></span>
                            <span><?= $escape($t('Ablage')) ?>: <?= $escape($formatTime($shot['evidence']->getCreatedAt(), true)) ?></span>
                            <?php if ($localImage): ?><a class="review-text-link" href="<?= $escape($shot['url']) ?>" target="_blank" rel="noopener noreferrer"><?= $escape($t('Original öffnen')) ?> <span aria-hidden="true">↗</span></a><?php endif; ?>
                          </div>
                        </details>
                      </figcaption>
                    </figure>
                  <?php endforeach; ?>
                <?php endif; ?>
                  <p class="review-image-warning" data-review-image-warning role="status" hidden><?= $escape($t('Bilddatei nicht verfügbar')) ?></p>
                  <div class="review-image-tools" data-review-image-tools>
                    <div class="review-viewer-tools" role="group" aria-label="<?= $escape($t('Bildansicht')) ?>" data-review-viewer-tools hidden>
                      <button type="button" class="review-button lbb-btn lbb-btn--small" data-review-zoom="out" aria-label="<?= $escape($t('Verkleinern')) ?>">−</button>
                      <output data-review-zoom-value aria-live="off">100%</output>
                      <button type="button" class="review-button lbb-btn lbb-btn--small" data-review-zoom="in" aria-label="<?= $escape($t('Vergrößern')) ?>">+</button>
                      <button type="button" class="review-button lbb-btn lbb-btn--small" data-review-zoom="actual" aria-label="<?= $escape($t('Originalgröße 1:1')) ?>">1:1</button>
                      <button type="button" class="review-button lbb-btn lbb-btn--small" data-review-zoom="fit"><?= $escape($t('Einpassen')) ?></button>
                    </div>
                  </div>
                </div>
                <div class="review-filmstrip">
                <?php if (count($detail->screenshots) > 1): ?>
                  <nav class="review-shot-picker" data-review-evidence-meta aria-label="<?= $escape($t('Bildbeleg auswählen')) ?>">
                    <?php foreach ($detail->screenshots as $index => $shot): ?>
                      <a href="<?= $escape($reviewUrl(['evidence' => $shot['evidence']->getId()])) ?>" data-review-shot-link="<?= $escape($shot['evidence']->getId()) ?>"<?= $selectedEvidenceId === $shot['evidence']->getId() ? ' aria-current="true"' : '' ?>><span><?= $escape($t('Bild {number}', ['number' => $formatNumber($index + 1)])) ?><?php if (($shot['job']?->getCaptureMetadata()['interactive'] ?? false) === true): ?> · <?= $escape($t('Interaktiv')) ?><?php endif; ?></span><small><?= $escape($shot['available'] ? ($shot['capturedAt'] !== null ? $formatTime($shot['capturedAt'], true) : $t('Aufnahmezeit unbekannt')) : $t('Datei nicht verfügbar')) ?></small></a>
                    <?php endforeach; ?>
                  </nav>
                <?php endif; ?>
              <?php if ($canInteractiveReview): ?><a class="review-button lbb-btn lbb-btn--small review-interactive-entry<?= $hasUnresolvedChallenge ? ' review-interactive-recommended' : '' ?>" href="<?= $escape('/review/'.$finding->getId().'/interactive?return_to='.rawurlencode($view->currentPath)) ?>" data-review-interactive-entry><?= $escape($t('Interaktiv prüfen')) ?></a><?php else: ?><button class="review-button lbb-btn lbb-btn--small review-interactive-entry" type="button" disabled title="<?= $escape($t(!$checksAllowed ? 'Prüfungen gesperrt' : 'Für diese URL ist keine interaktive Aufnahme möglich.')) ?>"><?= $escape($t('Interaktiv prüfen')) ?></button><?php endif; ?>
                </div>
              </section>

              <aside class="review-case-column" aria-labelledby="review-case-host">
            <header class="review-case-heading" data-review-case-heading>
              <div class="review-case-title">
                <p class="studio-eyebrow"><?= $escape($t('Fall')) ?> <?= $escape(substr($finding->getId(), 0, 8)) ?> · <?= $escape($finding->getType()) ?></p>
                <div class="review-case-host"><h2 id="review-case-host" tabindex="-1" data-review-focus><?= $escape($finding->getDomain()->getHostname()) ?></h2>
                  <?php if ($view->skipRank > 0): ?><span class="lbb-badge" data-review-skip-badge><?= $escape($t('Übersprungen ({count}×)', ['count' => $formatNumber($view->skipRank)])) ?></span><?php endif; ?>
                </div>
                <?php if (strcasecmp($finding->getTitle(), $finding->getDomain()->getHostname()) !== 0 && strcasecmp($finding->getTitle(), $finding->getType()) !== 0): ?><p><?= $escape($finding->getTitle()) ?></p><?php endif; ?>
              </div>
              <a class="review-text-link" href="<?= $escape($findingLink) ?>" data-review-return-link><?= $escape($t('Fall öffnen')) ?> <span aria-hidden="true">↗</span></a>
            </header>
                <?php if ($isDeferred): ?>
                  <section class="lbb-note lbb-note--warn review-deferred-banner" data-review-deferred-banner>
                    <strong><?= $escape($detail->reviewDisposition['due_at'] === null
                        ? $t('Zurückgestellt')
                        : $t('Zurückgestellt bis {date}', ['date' => $storedTime($detail->reviewDisposition['due_at'])])) ?></strong>
                    <form method="post" action="/review/<?= $escape($finding->getId()) ?>/resume" id="review-resume-form" data-review-resume-form>
                      <?= $csrfField('review_resume_'.$finding->getId()) ?>
                      <input type="hidden" name="context_token" value="<?= $escape($contextToken) ?>">
                      <input type="hidden" name="trail_id" value="<?= $escape($reviewTrailId) ?>">
                      <input type="hidden" name="trail_version" value="<?= $reviewTrailVersion ?>">
                      <button class="lbb-btn lbb-btn--small" type="submit"><?= $escape($t('Wieder in die Sichtung aufnehmen')) ?></button>
                    </form>
                  </section>
                <?php endif; ?>
          <?php if ($finding !== null && ($view->claims !== [] || ($manualSql ?? null) !== null)): ?>
            <fieldset class="review-claims" data-review-claims>
              <legend tabindex="-1"><?= $escape($t($reviewClaimRows === [] ? 'Befunde' : 'Befunde übernehmen')) ?> <?php if ($reviewClaimRows !== []): ?><span class="review-claim-counter"><output data-review-claim-count><?= $reviewSelectedCount ?>/<?= count($reviewClaimRows) ?></output> <?= $escape($t('ausgewählt')) ?></span><?php endif; ?></legend>
              <div class="review-claim-list" data-review-claim-list>
                <?php foreach ($reviewClaimRows as $claimRow): ?>
                  <?php
                    $claimName = (string) $claimRow['claim'];
                    $claimProof = ($claimRow['kind'] ?? null) === 'proof';
                    $claimCertainty = (string) ($claimRow['selectionState'] ?? $claimRow['state'] ?? $claimRow['suggestedState'] ?? '');
                    $claimChecked = $claimProof ? (bool) ($claimRow['selectionSeeded'] ?? false) : ($submittedClaimSelection !== null
                        ? (($submittedClaimSelection[$claimName]['selected'] ?? null) === '1')
                        : (bool) ($claimRow['selectionSeeded'] ?? false));
                    $claimSelectable = $canAssess && (bool) ($claimRow['selectionSelectable'] ?? !in_array($claimCertainty, ['rejected', 'resolved', 'stale'], true));
                    $claimHistorical = !$claimSelectable && in_array($claimCertainty, ['rejected', 'resolved', 'stale'], true);
                    $claimCatalog = CribrumBadgeCatalog::entry((string) ($claimRow['displayCode'] ?? $claimName), $locale);
                    $isManualSql = $claimName === 'sqli_suspected';
                    $claimTitle = $isManualSql ? $t('SQL-Injection-Verdacht') : ($claimCatalog['known'] ? $claimCatalog['label'] : $t($claimLabels[$claimName] ?? $claimName));
                    $claimCertaintyLabel = $claimCertainty === '' ? $t('Keine Aussage') : $t($claimStateLabels[$claimCertainty] ?? $claimCertainty);
                    $claimReasons = is_array($claimRow['reasons'] ?? null) ? array_values(array_filter($claimRow['reasons'], 'is_string')) : [];
                    $claimReasons = array_map($t, $claimReasons);
                  ?>
                  <input type="hidden" form="review-assessment-form" name="claim_selection[<?= $escape($claimName) ?>][revision]" value="<?= $escape((string) ($claimRow['revision'] ?? 0)) ?>">
                  <label class="review-claim-badge" data-review-claim="<?= $escape($claimName) ?>" data-review-claim-state="<?= $escape($claimCertainty) ?>" data-review-claim-source="<?= $escape((string) ($claimRow['selectionSource'] ?? 'none')) ?>"<?= $claimHistorical ? ' data-review-claim-historical' : '' ?><?= $claimProof ? ' data-review-claim-proof title="'.$escape($t('Gespeicherter Beleg bleibt bestehen.')).'"' : ($claimReasons !== [] ? ' title="'.$escape(implode(' · ', $claimReasons)).'"' : '') ?>>
                    <input type="checkbox" form="review-assessment-form" name="claim_selection[<?= $escape($claimName) ?>][selected]" value="1"<?= $claimChecked ? ' checked' : '' ?><?= !$claimSelectable ? ' disabled' : '' ?>>
                    <span class="review-claim-name"><?= $escape($claimTitle) ?></span>
                    <kbd class="review-claim-key" data-review-claim-key hidden></kbd>
                    <small><?= $isManualSql ? $escape($t('Manuell')) : $escape($claimCertaintyLabel) ?><?= $claimProof ? ' · '.$escape($t('Mit Beleg')) : '' ?></small>
                  </label>
                  <?php if ($claimName === 'error_disclosure' && ($manualSql['upgradeId'] ?? null) !== null): ?>
                    <button class="lbb-btn lbb-btn--small" form="manual-sql-form" type="submit" name="action" value="promote"><?= $escape($t('Als SQL-Verdacht übernehmen')) ?></button>
                  <?php endif; ?>
                <?php endforeach; ?>
              </div>
              <?php if ($reviewClaimRows !== []): ?><p class="review-claims-summary"><span><?= $escape($t('Verdacht bleibt Verdacht. Abwahl verwirft den Befund; Vorschlagsregeln werden vorgemerkt.')) ?></span> <span class="review-claims-links"><button type="button" data-review-open-details data-review-open-evidence><?= $escape($t('Belege')) ?></button> · <a href="/settings/cribrum/rule-review"><?= $escape($t('Regeln')) ?></a></span></p><?php endif; ?>
              <?php
              $manualSqlInReview = true;
              $manualSqlReturnField = '<input type="hidden" name="surface" value="review"><input type="hidden" name="return_to" value="'.$escape($view->currentPath).'">';
              require __DIR__.'/manual-sql-claim.php';
              ?>
            </fieldset>
          <?php endif; ?>
                <?php
                $status4Variant = 'compact';
                $status4DiagnosisHref = match ($status4['Erfassung']['source'] ?? null) {
                    'Bildaufnahme' => $findingLink.'#studio-job-history-title',
                    'Retest' => $findingLink.'#studio-observation-history-title',
                    'Cribrum' => $findingPath.'/diagnostics',
                    default => null,
                };
                require __DIR__.'/partials/status4.php';
                ?>
                <?php if ($isNotice || $view->kind === 'error'): ?>
                  <p class="lbb-note lbb-note--warn review-queue-notice">
                    <?= $escape($t($isNotice ? 'Neue Hinweise nach deinem Urteil' : 'Wegen eines technischen Fehlers in der Prüfwarteschlange')) ?>
                    <a href="#review-details" data-review-open-details><?= $escape($t('Hinweise ansehen')) ?></a>
                  </p>
                <?php endif; ?>
                <?php if ($fixedReviewDueAt !== null): ?>
                  <p class="review-history"><strong><?= $escape($t('Nach uneindeutigem Retest automatisch als behoben eingestuft.')) ?></strong><br><?= $escape($t($state->needsConfirmation ? 'Manuelle Prüfung bis {date}' : 'Prüffrist am {date} abgelaufen. Der Fall bleibt behoben.', ['date' => $formatTime($fixedReviewDueAt, true)])) ?></p>
                <?php endif; ?>
                <section class="review-source" aria-labelledby="review-source-title" data-review-poc>
                <div class="review-section-heading"><h3 id="review-source-title"><?= $escape($t('PoC & Angaben')) ?></h3><span class="review-method"><?= $escape($finding->getMethod()) ?></span></div>
                <?php if (!$checksAllowed): ?><p class="review-muted" data-review-checks-blocked><?= $escape($t('Prüfungen gesperrt')) ?> · <a href="/findings/<?= $escape($finding->getId()) ?>#nachverfolgung"><?= $escape($t('Nachverfolgung')) ?></a></p><?php endif; ?>
                <section class="review-source-block"><div class="review-source-label"><h4><?= $escape($t('Aktive PoC-URL')) ?></h4><button class="review-copy lbb-btn lbb-btn--small" type="button" data-review-copy="review-url" data-shortcut-action="review.copy" hidden><?= $escape($t('Kopieren')) ?> <kbd data-shortcut-hint="review.copy" hidden>C</kbd></button></div>
                  <code id="review-url" class="review-code"><?= $escape($finding->getPocUrl()) ?></code>
                  <?php if (trim($notes ?? '') !== ''): ?><p class="review-intake-note" data-review-intake-note><strong><?= $escape($t('Erfassungsnotiz')) ?></strong> · <?= $escape($notes) ?></p><?php endif; ?>
                  <?php if ($finding->getPocRevision() > 0): ?><p><?= $escape($t('Ursprünglich gemeldete URL')) ?>: <code><?= $escape($finding->getUrl()) ?></code></p><?php endif; ?>
                </section>
                <?php if ($canOpenPoc && strtoupper($finding->getMethod()) !== 'GET'): ?><p class="review-muted"><?= $escape($t('Öffnen ruft nur die URL auf; Methode und Request-Parameter werden nicht nachgebildet.')) ?></p><?php endif; ?>
                  <p class="review-copy-status" role="status" aria-live="polite" data-review-copy-status></p>
                </section>
              <section class="review-source review-source-block"><h4><?= $escape($t('Erwartetes Kennzeichen')) ?></h4><?php if ($finding->getExpectedEvidence() !== null && $finding->getExpectedEvidence() !== ''): ?><code class="review-code"><?= $escape($finding->getExpectedEvidence()) ?></code><?php else: ?><p class="review-absent"><?= $escape($t('Kein Kennzeichen gespeichert.')) ?></p><?php endif; ?></section>
              <details class="review-inspector" id="review-details" data-review-inspector<?= $hasError ? ' open' : '' ?>>
                <summary data-shortcut-action="review.details"><?= $escape($t('Angaben & Optionen')) ?> <kbd data-shortcut-hint="review.details" hidden>I</kbd></summary>
                <div class="review-source">
            <?php if ($isRecoveryReview): ?>
              <section class="review-notice" data-review-resumed><h3><?= $escape($t('Zurückgestellter Fall wieder zur Sichtung')) ?></h3><p><?= $escape($t('Die Wiederaufnahme ändert dein Urteil nicht. Prüfe den aktuellen Stand; du kannst die Bewertung beibehalten oder neu entscheiden.')) ?></p></section>
            <?php endif; ?>
            <?php if ($isNotice): ?>
              <section class="review-notice" aria-labelledby="review-notice-title" data-review-notice>
                <div class="review-notice-heading"><div><p class="studio-eyebrow"><?= $escape($t('Erneut prüfen')) ?></p><h3 id="review-notice-title"><?= $escape($t('Neue Hinweise nach deinem Urteil')) ?></h3></div><span class="studio-status" data-tone="warning"><?= $escape($t(FindingReadLabels::assessment($finding->getManualAssessment(), $finding->getDiscardReason()))) ?></span></div>
                <p><?= $escape($t('Bewertet: {value}. Deine Bewertung bleibt erhalten, bis du ausdrücklich neu entscheidest.', ['value' => $formatTime($finding->getAssessedAt(), true)])) ?></p>
                <?php if ($view->lastAcknowledgedAt !== null): ?><p class="review-muted"><?= $escape($t('Zuletzt gesichtet: {value}', ['value' => $formatTime($view->lastAcknowledgedAt, true)])) ?></p><?php endif; ?>
                <?php if (!$view->baselineKnown): ?><p class="review-history"><?= $escape($t('Frühere Bewertung ohne vollständig bekannten Beobachtungsstand. Zeitlich nicht eindeutig zugeordnete Hinweise werden zur Prüfung gezeigt.')) ?></p><?php endif; ?>
                <ul class="review-notice-observations" aria-label="<?= $escape($t('Offene technische Hinweise')) ?>">
                  <?php foreach ($view->triggeringObservations as $observation): ?>
                    <li data-review-trigger="<?= $escape($observation['id']) ?>"><div><strong><?= $escape($t(FindingReadLabels::observation($observation['result']))) ?></strong><span><?= $escape($t($noticeReasonLabels[$observation['reason']])) ?></span></div><p class="review-muted"><?= $escape($storedTime($observation['finished_at'] ?? $observation['started_at'] ?? null)) ?> · <?= $escape($observation['mode']) ?> · <?= $escape(substr($observation['id'], 0, 8)) ?></p><?php if (($observation['error_message'] ?? '') !== ''): ?><p class="review-observation-error"><?= $escape($t('Die technische Prüfung konnte nicht abgeschlossen werden.')) ?></p><?php endif; ?></li>
                  <?php endforeach; ?>
                </ul>
                <p class="review-notice-hint"><?= $escape($t('Alle offenen Hinweise stehen hier; die letzte technische Beobachtung wird separat gezeigt. Mit „Geprüft · Bewertung behalten“ erledigst du diese Sichtung und behältst Urteil und Bewertungsdatum.')) ?></p>
              </section>
            <?php endif; ?>
                <details class="review-detail-group"><summary><?= $escape($t('Payload & Request-Parameter')) ?></summary>
                <section class="review-source-block"><h4><?= $escape($t('Payload')) ?></h4><?php if ($finding->getPayload() !== null && $finding->getPayload() !== ''): ?><pre class="review-code"><?= $escape($finding->getPayload()) ?></pre><?php else: ?><p class="review-absent"><?= $escape($t('Keine Payload gespeichert.')) ?></p><?php endif; ?></section>
                <section class="review-source-block"><h4><?= $escape($t('Request-Parameter')) ?></h4><?php if ($finding->getRequestParams() !== null && $finding->getRequestParams() !== []): ?><pre class="review-code"><?= $escape(json_encode($finding->getRequestParams(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) ?></pre><?php else: ?><p class="review-absent"><?= $escape($t('Keine zusätzlichen Request-Parameter gespeichert.')) ?></p><?php endif; ?></section>
                </details>
                <details class="review-detail-group" data-review-diagnostics>
                  <summary><?= $escape($t('Technik & Cribrum-Diagnose')) ?></summary>
                <?php $reportSummaryCompact = false; $reportSummaryDeferDetails = false; require __DIR__.'/report-summary.php'; ?>
                <div class="review-cribrum-host" data-cribrum-panel-host></div>

                </details>
                <?php if (($findingAnalysis ?? null) !== null):
                    $analysisCompact = true;
                    $analysisReturn = '<input type="hidden" name="return_review" value="1"><input type="hidden" name="return_to" value="'.$escape($view->currentPath).'">';
                    require __DIR__.'/finding-analysis-proposals.php';
                endif; ?>
                <details class="review-detail-group"><summary><?= $escape($t('Verlauf & Notiz')) ?></summary>
                <section class="review-observation" aria-labelledby="review-observation-title">
                  <h4 id="review-observation-title"><?= $escape($t('Letzte technische Beobachtung')) ?></h4><p class="review-observation-value" data-result="<?= $escape($latestRun?->getResult() ?? 'unchecked') ?>"><?= $escape($t(FindingReadLabels::observation($latestRun?->getResult()))) ?></p>
                  <?php if ($latestRun !== null): ?><p class="review-muted"><?= $escape($formatTime($state->latestAt)) ?> · <?= $escape($latestRun->getMode()) ?></p><?php endif; ?>
                  <?php if ($latestRun?->getErrorMessage() !== null && $latestRun?->getErrorMessage() !== ''): ?><p class="review-observation-error"><?= $escape(FindingReadLabels::retestFailure($t, $latestRun->getErrorMessage())) ?></p><?php endif; ?>
                  <p class="review-observation-note"><?= $escape($t($latestRun === null ? 'Beim Eingang wird keine automatische technische Prüfung gestartet.' : 'Ein uneindeutiges Ergebnis oder ein Fehler beweist weder einen Befund noch eine Behebung.')) ?></p>
                </section>
                <section class="review-manual-state"><h4><?= $escape($t('Manuelle Bewertung')) ?></h4><p><?= $escape($t(FindingReadLabels::assessment($finding->getManualAssessment(), $finding->getDiscardReason()))) ?></p><?php if ($finding->getManualAssessment() !== null): ?><p class="review-muted"><?= $escape($formatTime($finding->getAssessedAt(), true)) ?></p><?php elseif ($fixedReviewDueAt === null && ($finding->getStatus() !== 'new' || $finding->getReviewState() !== null)): ?><p class="review-history"><?= $escape($t('Historischer Bestand · Herkunft und Entscheidungsgrundlage unbekannt. Status: {status} · Review: {review}.', ['status' => $finding->getStatus(), 'review' => $finding->getReviewState() ?? $t('unbekannt')])) ?></p><?php endif; ?></section>
                <section class="review-note"><h4><?= $escape($t('Notiz')) ?></h4><p<?= $notes === null || $notes === '' ? ' class="review-absent"' : '' ?>><?= $escape($notes === null || $notes === '' ? $t('Keine Notiz gespeichert.') : $notes) ?></p></section>
                </details>
            <form method="post" action="<?= $escape('/review/'.$finding->getId().'/assessment') ?>" id="review-assessment-form" class="review-decision" data-review-form>
              <?= $csrfField('review_assessment_'.$finding->getId()) ?>
              <input type="hidden" name="trail_id" value="<?= $escape($reviewTrailId) ?>">
              <input type="hidden" name="trail_version" value="<?= $reviewTrailVersion ?>">
              <input type="hidden" name="context_token" value="<?= $escape($contextToken) ?>">
              <?php if ($queuedCard !== ''): ?><input type="hidden" name="queued_card" value="<?= $escape($queuedCard) ?>"><input type="hidden" name="queued_token" value="<?= $escape($queuedToken) ?>"><?php endif; ?>
              <input type="hidden" name="kind" value="<?= $escape($view->kind) ?>">
              <input type="hidden" name="images" value="<?= $escape($view->images) ?>">
              <input type="hidden" name="after" value="<?= $escape($view->after ?? '') ?>">
              <input type="hidden" name="displayed_evidence_id" value="<?= $escape($selectedEvidenceId ?? '') ?>" data-review-displayed-evidence>
              <input type="hidden" name="claim_selection_version" value="1">
              <input type="hidden" name="claim_selection_observation" value="<?= $escape($view->claimObservationId ?? '') ?>">
              <details class="review-basis"<?= (($submitted['observation_id'] ?? '') !== '' || ($submitted['evidence_id'] ?? '') !== '') ? ' open' : '' ?>><summary><?= $escape($t('Bewertungsgrundlage')) ?> <span><?= $escape($t('optional')) ?></span></summary><p><?= $escape($t('Wähle den Beleg oder die Beobachtung, auf die du dein Urteil stützt. Ohne Auswahl bleibt die Grundlage unbekannt.')) ?></p><div class="review-basis-fields">
                <label for="review-evidence-basis"><?= $escape($t('Beurteilter Beleg')) ?><select name="evidence_id" id="review-evidence-basis"<?= !$canAssess ? ' disabled' : '' ?>><option value=""><?= $escape($t('Unbekannt / kein konkreter Beleg')) ?></option><?php foreach ($detail->evidence as $item): ?><option value="<?= $escape($item->getId()) ?>"<?= ($submitted['evidence_id'] ?? '') === $item->getId() ? ' selected' : '' ?><?= isset($unavailableEvidence[$item->getId()]) && ($submitted['evidence_id'] ?? '') !== $item->getId() ? ' disabled' : '' ?>><?= $escape($evidenceLabels[$item->getId()] ?? $item->getKind().' · '.$t('Ablage').': '.$formatTime($item->getCreatedAt(), true).' · '.substr($item->getId(), 0, 8)) ?></option><?php endforeach; ?></select></label>
                <label for="review-observation-basis"><?= $escape($t('Beurteilte Beobachtung')) ?><select name="observation_id" id="review-observation-basis"<?= !$canAssess ? ' disabled' : '' ?>><option value=""><?= $escape($t('Unbekannt / keine konkrete Beobachtung')) ?></option>
                  <?php foreach ($detail->currentRuns as $run): ?>
                    <option value="<?= $escape($run->getId()) ?>"<?= ($submitted['observation_id'] ?? '') === $run->getId() ? ' selected' : '' ?>><?= $escape($t(FindingReadLabels::observation($run->getResult())).' · '.$formatTime($run->getFinishedAt() ?? $run->getStartedAt(), true).' · '.substr($run->getId(), 0, 8)) ?></option>
                  <?php endforeach; ?>
                </select></label>
              </div></details>
              <p class="review-decision-hint"><?= $escape($t('Auch ohne Bild kannst du anhand einer eigenen Prüfung entscheiden. Nach dem Speichern folgt der nächste Fall.')) ?></p>
            </form>
                <p class="review-image-hint"><?= $escape($t('Bild und technische Beobachtung sind getrennte Belege. Eine zeitliche Nähe belegt keinen gemeinsamen Prüflauf.')) ?></p>
                </div>
              </details>
              <?php if (!$canAcknowledge): ?><p class="lbb-note lbb-note--warn"><?= $escape($t('Dieser Fall gehört nicht mehr zum offenen Review-Vorrat. Öffne den Fall für eine Korrektur oder gehe zum nächsten.')) ?></p><?php endif; ?>
              <div class="review-gesture" data-review-gesture role="group" hidden aria-label="<?= $escape($t('Nach links wischen für „{fixed}“, nach rechts für „{confirmed}“.', ['fixed' => $fixedLabel, 'confirmed' => $confirmedLabel])) ?>"><span><span aria-hidden="true">←</span> <?= $escape($fixedLabel) ?></span><span class="review-gesture-grip"><?= $escape($t('Wischen')) ?></span><span><?= $escape($confirmedLabel) ?> <span aria-hidden="true">→</span></span></div>
              </aside>
              <?php require __DIR__.'/partials/review-decision.php'; ?>
            </div>
          </article>
        <?php endif; ?>
      </div>
    </div></main>
    <?php if ($finding !== null || $reviewBackAvailable): ?>
      <form method="post" action="<?= $escape($reviewBackPath) ?>" id="review-back-form" data-review-back-form hidden>
        <input type="hidden" name="_token" value="<?= $escape($reviewBackToken) ?>"><input type="hidden" name="trail_id" value="<?= $escape($reviewTrailId) ?>"><input type="hidden" name="trail_version" value="<?= $reviewTrailVersion ?>">
      </form>
      <?php if ($finding !== null): ?><form method="post" action="<?= $escape($reviewSkipPath) ?>" id="review-skip-form" data-review-skip-form hidden>
        <input type="hidden" name="_token" value="<?= $escape($reviewSkipToken) ?>"><input type="hidden" name="trail_id" value="<?= $escape($reviewTrailId) ?>"><input type="hidden" name="trail_version" value="<?= $reviewTrailVersion ?>"><input type="hidden" name="context_token" value="<?= $escape($contextToken) ?>"><input type="hidden" name="displayed_evidence_id" value="<?= $escape($selectedEvidenceId ?? '') ?>" data-review-displayed-evidence>
        <?php if ($queuedSkipToken !== ''): ?><input type="hidden" name="queued_skip_token" value="<?= $escape($queuedSkipToken) ?>"><?php endif; ?>
      </form><?php endif; ?>
      <?php if ($canQuickDefer): ?>
        <form method="post" action="/review/<?= $escape($finding->getId()) ?>/defer" id="review-quick-defer-form" data-review-quick-defer-form hidden>
          <?= $csrfField('review_defer_'.$finding->getId()) ?>
          <input type="hidden" name="trail_id" value="<?= $escape($reviewTrailId) ?>">
          <input type="hidden" name="trail_version" value="<?= $reviewTrailVersion ?>">
          <input type="hidden" name="context_token" value="<?= $escape($contextToken) ?>">
          <input type="hidden" name="displayed_evidence_id" value="<?= $escape($selectedEvidenceId ?? '') ?>" data-review-displayed-evidence>
          <input type="hidden" name="reason" value="unreachable">
          <input type="hidden" name="schedule" value="offline" data-days="<?= $reviewOfflineDeferDays ?>">
        </form>
      <?php endif; ?>
    <?php endif; ?>
<?php
$pageContent = ob_get_clean();
require __DIR__.'/layout.php';
