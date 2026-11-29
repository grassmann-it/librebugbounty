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
$latestJob = $detail?->screenshotJobs[0] ?? null;
$selectedEvidenceId = $view->selectedEvidenceId;
$lastReviewedId = $view->lastReviewedId;
$submitted ??= [];
$fixedLabel = $t('Behoben');
$confirmedLabel = $t('Bestätigt');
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
$jobLabel = static fn (string $status): string => $t(match ($status) {
    'queued' => 'Screenshot vorgemerkt',
    'running' => 'Screenshot wird aufgenommen',
    'available' => 'Letzte Aufnahme abgeschlossen',
    'failed' => 'Letzte Aufnahme fehlgeschlagen',
    default => 'Screenshot · '.$status,
});
$jobTone = static fn (string $status): string => match ($status) {
    'queued', 'running' => 'pending',
    'available' => 'success',
    'failed' => 'error',
    default => 'neutral',
};
$reviewUrl = static function (array $changes) use ($view, $reviewTrailId): string {
    $query = ['kind' => $view->kind, 'images' => $view->images, 'trail' => $reviewTrailId];
    parse_str((string) parse_url($view->currentPath, PHP_URL_QUERY), $currentQuery);
    if (isset($currentQuery['card'])) {
        $query['card'] = $currentQuery['card'];
    }
    if ($view->after !== null) {
        $query['after'] = $view->after;
    }
    return '/review?'.http_build_query(array_replace($query, $changes), '', '&', PHP_QUERY_RFC3986);
};
$findingPath = $finding === null ? null : '/findings/'.$finding->getId();
$notes = $finding?->getPrivateNotes();
$findingLink = $findingPath === null ? null : $findingPath.'?'.http_build_query(['return_to' => $view->currentPath], '', '&', PHP_QUERY_RFC3986);
$lastReviewedLink = $lastReviewedId === null ? null : '/findings/'.$lastReviewedId.'?'.http_build_query(['return_to' => $view->currentPath], '', '&', PHP_QUERY_RFC3986);
$canAcknowledge = $finding !== null && $view->eligible;
$canAssess = $canAcknowledge && ($fixedReviewDueAt === null || $state->needsConfirmation);
$pocUrl = $finding?->getPocUrl();
$pocUrl = is_string($pocUrl) ? str_replace(' ', '%20', $pocUrl) : $pocUrl;
$pocParts = is_string($pocUrl) ? parse_url($pocUrl) : false;
$canOpenPoc = $checksAllowed && is_array($pocParts) && in_array(strtolower($pocParts['scheme'] ?? ''), ['http', 'https'], true) && ($pocParts['host'] ?? '') !== '' && !preg_match('/[\x00-\x1f\x7f]/', $pocUrl);
$retryJob = null;
foreach ($detail?->screenshotJobs ?? [] as $candidate) {
    $candidateMetadata = $candidate->getCaptureMetadata() ?? [];
    if ($candidate->getStatus() === 'available'
        && ($candidateMetadata['pocUrl'] ?? $candidate->getUrl()) === $finding?->getPocUrl()
        && ($candidateMetadata['queuedPocRevision'] ?? 0) === $finding?->getPocRevision()) {
        $retryJob = $candidate;
        break;
    }
}
$latestCaptureMetadata = $retryJob?->getCaptureMetadata() ?? [];
// Unknown/missing clearance is not proof of an unresolved protection capture.
$hasUnresolvedChallenge = $retryJob !== null
    && ($latestCaptureMetadata['challengeDetected'] ?? null) === true
    && ($latestCaptureMetadata['challengeCleared'] ?? null) === false;
$canInteractiveReview = $finding !== null && !$finding->isDiscarded() && $canOpenPoc;
$hasReadableImage = count(array_filter($detail?->screenshots ?? [], static fn (array $shot): bool => $shot['available'])) > 0;
$hasError = $error !== null && $error !== '';
$waitingForImages = $view->total === 0 && $view->images === 'ready' && $view->counts[$view->kind] > 0;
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
?>
<!doctype html>
<html lang="<?= $escape($locale) ?>">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="color-scheme" content="dark">
  <meta name="theme-color" content="#121416">
  <title><?= $escape($t('Review')) ?> · <?= $escape(\App\AppInfo::NAME.' '.\App\AppInfo::RELEASE_NAME) ?></title>
  <?php require __DIR__.'/styles.php'; ?>
  <link rel="stylesheet" href="/css/studio-review.css?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/css/studio-review.css'), 0, 16) ?>">
  <link rel="stylesheet" href="/css/studio-review-focus.css?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/css/studio-review-focus.css'), 0, 16) ?>">
  <link rel="stylesheet" href="/css/studio-review-queue.css?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/css/studio-review-queue.css'), 0, 16) ?>">
  <link rel="stylesheet" href="/css/studio-recovery.css?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/css/studio-recovery.css'), 0, 16) ?>">
  <script src="/js/i18n.js" defer></script>
  <script src="/js/studio-review-viewer.js?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/js/studio-review-viewer.js'), 0, 16) ?>" defer></script>
  <script src="/js/studio-review-preload.js?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/js/studio-review-preload.js'), 0, 16) ?>" defer></script>
  <script src="/js/studio-review-queue.js?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/js/studio-review-queue.js'), 0, 16) ?>" defer></script>
  <script src="/js/studio-review.js?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/js/studio-review.js'), 0, 16) ?>" defer></script>
  <script type="module" src="/js/studio-review-novnc.js?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/js/studio-review-novnc.js'), 0, 16) ?>"></script>
</head>
<body data-studio data-studio-review data-review-trail="<?= $escape($reviewTrailId) ?>" data-review-decision-delay="<?= $reviewDecisionDelaySeconds ?>" data-review-preload-count="<?= $reviewPreloadCount ?>" data-total="<?= $view->total ?>" data-remaining="<?= $view->remaining ?>" data-current-id="<?= $escape($finding?->getId() ?? '') ?>">
  <div data-review-preloads="<?= $escape(json_encode($view->preloadImages, JSON_THROW_ON_ERROR)) ?>" class="studio-shell studio-review-shell<?= $finding !== null || $reviewBackAvailable ? ' review-has-card' : '' ?><?= $canKeep ? ' review-has-notice' : '' ?><?= $finding !== null && $view->claims !== [] ? ' review-has-claims' : '' ?>">
    <header class="studio-header">
      <?php require __DIR__.'/brand.php'; ?>
      <div class="studio-header-tools">
        <button type="button" class="review-focus-toggle review-button" data-review-focus-toggle data-shortcut-action="review.focus" aria-pressed="false" aria-controls="review-main" hidden><span data-review-focus-label><?= $escape($t('Fokusmodus')) ?></span><kbd data-shortcut-hint="review.focus" hidden>F</kbd></button>
        <a class="studio-header-link" href="/findings"><?= $escape($t('Zum Bestand')) ?> <span aria-hidden="true">↗</span></a>
        <?php require __DIR__.'/language.php'; ?>
      </div>
    </header>

    <main class="review-workspace" id="review-main" tabindex="-1">
      <div class="review-content">
        <div class="review-overview">
          <details class="review-queue-panel"<?= $finding === null ? ' open' : '' ?> data-review-queue>
            <summary><strong>Review</strong> <span>· <?= $formatNumber($view->remaining) ?> <?= $escape($t('noch in dieser Runde')) ?></span><span class="review-queue-selection"><?= $escape($t($kindLabels[$view->kind]).' · '.$t($imageLabels[$view->images])) ?></span></summary>
            <div class="review-queue-content">
        <div class="review-heading">
          <div><p class="studio-eyebrow"><?= $escape($t('Manuelle Prüfung')) ?></p><h1>Review</h1><p><?= $escape($t('Bild ansehen. Angaben prüfen. Entscheiden.')) ?></p></div>
          <div class="review-supply" aria-label="<?= $escape($t('Gesamter Review-Vorrat')) ?>">
            <span class="review-supply-label"><?= $escape($t('Gesamter Vorrat')) ?></span>
            <span><i class="review-dot" aria-hidden="true"></i><strong data-review-count="ready"><?= $formatNumber($view->counts['ready']) ?></strong> <?= $escape($t('bildbereit')) ?></span>
            <span><strong data-review-count="missing"><?= $formatNumber($view->counts['missing']) ?></strong> <?= $escape($t('ohne lesbares Bild')) ?></span>
            <a href="/review?kind=changed&amp;images=all"><strong data-review-count="changed"><?= $formatNumber($view->counts['changed'] ?? 0) ?></strong> <?= $escape($t('neue Hinweise')) ?></a>
          </div>
        </div>

        <details class="review-filter-panel"><summary><span><?= $escape($t('Vorrat auswählen')) ?></span><span><?= $escape($t($kindLabels[$view->kind]).' · '.$t($imageLabels[$view->images])) ?></span></summary>
        <form method="get" action="/review" class="review-filters" aria-label="<?= $escape($t('Review-Vorrat auswählen')) ?>">
          <input type="hidden" name="trail" value="<?= $escape($reviewTrailId) ?>">
          <label for="review-kind"><span><?= $escape($t('Review-Anlass')) ?></span><select id="review-kind" name="kind"><?php foreach ($kindLabels as $value => $label): ?><option value="<?= $escape($value) ?>"<?= $view->kind === $value ? ' selected' : '' ?>><?= $escape($t($label).' · '.$formatNumber($view->counts[$value] ?? 0)) ?></option><?php endforeach; ?></select></label>
          <label for="review-images"><span><?= $escape($t('Bildbelege')) ?></span><select id="review-images" name="images"><?php foreach ($imageLabels as $value => $label): ?><option value="<?= $escape($value) ?>"<?= $view->images === $value ? ' selected' : '' ?>><?= $escape($t($label).' · '.$formatNumber($view->counts[$value])) ?></option><?php endforeach; ?></select></label>
          <button class="review-button review-filter-button" type="submit"><?= $escape($t('Auswahl anwenden')) ?></button>
          <p class="review-filter-note"><?= $escape($t('Unbewertete Fälle und neue Widersprüche, Unklarheiten oder Fehler nach einem Urteil. Passende Ergebnisse bleiben ohne neuen Hinweis. Zähler für den gesamten Review-Vorrat.')) ?></p>
        </form>
        </details>

        <div class="review-round">
          <p><strong><?= $formatNumber($view->remaining) ?></strong> <?= $escape($t('noch in dieser Runde')) ?> <span>· <?= $formatNumber($view->total) ?> <?= $escape($t('offene Fälle in der Auswahl')) ?></span><?php if ($reviewTrailTruncated ?? false): ?><small class="review-trail-limit"><?= $escape($t('Der Verlauf enthält die letzten {count} Schritte.', ['count' => $formatNumber($reviewTrailLimit ?? 200)])) ?></small><?php endif; ?></p>
          <div class="review-round-links"><a href="<?= $escape($view->currentPath) ?>"><?= $escape($t('Aktualisieren')) ?> <span aria-hidden="true">↻</span></a><?php if ($view->after !== null): ?><a href="<?= $escape($view->restartPath) ?>"><?= $escape($t('Runde von vorn')) ?></a><?php endif; ?></div>
        </div>

            </div>
          </details>
        </div>
        <?php if ($message !== null && $message !== ''): ?>
          <div class="review-feedback" data-tone="success" role="status"><span><?= $escape($message) ?></span><?php if ($lastReviewedLink !== null): ?><a href="<?= $escape($lastReviewedLink) ?>" data-review-return-link><?= $escape($t('Letzten Fall öffnen')) ?> <span aria-hidden="true">↗</span></a><?php endif; ?></div>
        <?php endif; ?>
        <?php if ($hasError): ?><p class="review-feedback" data-tone="error" role="alert" tabindex="-1" data-review-error><?= $escape($error) ?></p><?php endif; ?>
        <?php if ($recoveryPrompt !== null): ?>
          <details class="review-feedback review-recovery-prompt" open data-review-recovery-prompt>
            <summary><?= $escape($t('Was hält dich bei diesem Fall auf?')) ?> <span><?= $escape($t('Schließen')) ?></span></summary>
            <p><?= $escape($t('Du hast denselben Stand mehrfach übersprungen. Ist der Server nicht erreichbar oder kannst du den PoC gerade nicht prüfen? Du kannst den Fall mit Grund zurückstellen. Enter bleibt Überspringen.')) ?></p>
            <a class="review-button" href="/findings/<?= $escape($recoveryPrompt) ?>#review-recovery"><?= $escape($t('Übersprungenen Fall zurückstellen')) ?></a>
          </details>
        <?php endif; ?>

        <?php if ($finding !== null): ?>
          <div class="review-alerts" aria-label="<?= $escape($t('Review-Hinweise')) ?>">
            <?php if ($isNotice): ?><button type="button" class="review-alert-chip" data-review-open-details><?= $escape($t('Neue Hinweise nach deinem Urteil')) ?></button><?php endif; ?>
            <?php if (!$checksAllowed): ?><span class="review-alert-chip"><?= $escape($t('Prüfungen gesperrt')) ?></span><?php endif; ?>
            <?php if ($latestRun?->getResult() === 'error'): ?><button type="button" class="review-alert-chip" data-review-open-details data-review-technical-error><?= $escape($t('Technischer Fehler')) ?></button><?php endif; ?>
            <?php if ($latestJob?->getStatus() === 'failed'): ?><button type="button" class="review-alert-chip" data-review-open-details><?= $escape($t('Letzte Aufnahme fehlgeschlagen')) ?></button><?php endif; ?>
            <?php if ($hasUnresolvedChallenge): ?><button type="button" class="review-alert-chip" data-review-open-details><?= $escape($t('Browser-Schutz blieb aktiv; die Aufnahme kann eine Schutzseite zeigen.')) ?></button><?php endif; ?>
            <span class="review-alert-chip" data-review-image-warning hidden><?= $escape($t('Bilddatei nicht verfügbar')) ?></span>
          </div>
        <?php endif; ?>

        <?php if ($finding === null): ?>
          <section class="review-empty" aria-labelledby="review-empty-title"<?= $isFirstStart ? ' data-first-start' : '' ?>>
            <div class="review-empty-symbol" aria-hidden="true"><svg width="36" height="36" viewBox="0 0 40 40" fill="none"><rect x="6" y="7" width="28" height="27" rx="5" stroke="currentColor" stroke-width="1.4"/><path d="m13 20 5 5 9-10" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg></div>
            <p class="studio-eyebrow"><?= $escape($t($isFirstStart ? 'Manuelle Prüfung' : ($view->total > 0 ? 'Runde beendet' : ($waitingForImages ? 'Bildbelege fehlen' : 'Keine passenden Fälle')))) ?></p>
            <h2 id="review-empty-title" tabindex="-1" data-review-focus><?= $escape($t($isFirstStart ? 'Noch keine Fälle' : ($view->total > 0 ? 'Ende dieser Runde erreicht.' : ($waitingForImages ? 'Noch keine bildbereiten Fälle.' : 'Hier gibt es gerade nichts zu prüfen.')))) ?></h2>
            <p><?= $escape($t($isFirstStart ? 'Erfasse eine URL. Der Screenshot entsteht im Hintergrund; danach kannst du den Fall prüfen, bewerten und exportieren.' : ($view->total > 0 ? 'Übersprungene Fälle bleiben offen. Du kannst sie in einer neuen Runde wieder ansehen.' : ($waitingForImages ? 'In dieser Auswahl sind noch Fälle ohne lesbares Bild offen. Laufende Aufnahmen erscheinen nach dem Neuladen. Du kannst die Fälle auch ohne Bild ansehen.' : 'Ändere die Auswahl oder schau später noch einmal vorbei.')))) ?></p>
            <div><?php if ($isFirstStart): ?><a class="review-button review-button-primary" data-first-start-cta href="/"><?= $escape($t('URL erfassen')) ?></a><?php elseif ($view->total > 0): ?><a class="review-button review-button-primary" href="<?= $escape($view->restartPath) ?>"><?= $escape($t('Neue Runde starten')) ?></a><?php elseif ($waitingForImages): ?><a class="review-button review-button-primary" href="<?= $escape($view->restartPath) ?>"><?= $escape($t('Vorrat neu laden')) ?></a><a class="review-text-link" href="<?= $escape($reviewUrl(['images' => 'all', 'after' => ''])) ?>"><?= $escape($t('Auch ohne Bild ansehen')) ?></a><?php elseif ($view->images !== 'all' && $view->counts['all'] > 0): ?><a class="review-button" href="<?= $escape($reviewUrl(['images' => 'all', 'after' => ''])) ?>"><?= $escape($t('Alle Bildzustände ansehen')) ?></a><?php endif; ?><a class="review-text-link" href="/findings"><?= $escape($t('Zum Bestand')) ?> <span aria-hidden="true">↗</span></a></div>
          </section>
        <?php else: ?>
          <article class="review-card" data-review-card data-current-id="<?= $escape($finding->getId()) ?>">
            <header class="review-case-heading">
              <div class="review-case-title"><p class="studio-eyebrow"><?= $escape($t('Fall')) ?> <?= $escape(substr($finding->getId(), 0, 8)) ?> · <?= $escape($finding->getType()) ?></p><h2 tabindex="-1" data-review-focus><?= $escape($finding->getDomain()->getHostname()) ?></h2><p><?= $escape($finding->getTitle()) ?></p></div>
              <?php if ($canInteractiveReview): ?><a class="review-button review-interactive-entry<?= $hasUnresolvedChallenge ? ' review-interactive-recommended' : '' ?>" href="<?= $escape('/review/'.$finding->getId().'/interactive?return_to='.rawurlencode($view->currentPath)) ?>" data-review-interactive-entry><?= $escape($t('Interaktiv prüfen')) ?></a><?php else: ?><button class="review-button review-interactive-entry" type="button" disabled title="<?= $escape($t(!$checksAllowed ? 'Prüfungen gesperrt' : 'Für diese URL ist keine interaktive Aufnahme möglich.')) ?>"><?= $escape($t('Interaktiv prüfen')) ?></button><?php endif; ?>
              <a class="review-text-link" href="<?= $escape($findingLink) ?>" data-review-return-link><?= $escape($t('Fall öffnen')) ?> <span aria-hidden="true">↗</span></a>
              <a class="review-text-link" href="#review-recovery" data-review-open-recovery><?= $escape($t('Zurückstellen')) ?></a>
            </header>
            <div class="review-card-layout">
              <section class="review-evidence" aria-label="<?= $escape($t('Bildbeleg')) ?>">
                <div class="review-section-heading"><h3 id="review-evidence-title"><?= $escape($t('Bildbeleg')) ?></h3><span><?= $escape($t('{count} gespeichert', ['count' => $formatNumber(count($detail->screenshots))])) ?></span></div>
                <?php if ($latestJob !== null): ?>
                  <div class="review-capture-state" data-tone="<?= $escape($jobTone($latestJob->getStatus())) ?>">
                    <span class="studio-status" data-tone="<?= $escape($jobTone($latestJob->getStatus())) ?>"><?= $escape($jobLabel($latestJob->getStatus())) ?></span>
                    <span><?= $escape($t('Beauftragt: {value}', ['value' => $formatTime($latestJob->getRequestedAt(), true)])) ?></span>
                    <?php if ($latestJob->getStatus() === 'failed'): ?><p><?= $escape($t(FindingReadLabels::captureError($latestJob->getErrorMessage()))) ?></p><?php elseif (in_array($latestJob->getStatus(), ['queued', 'running'], true)): ?><p><?= $escape($t('Neue Aufnahme läuft im Hintergrund. Nach Abschluss die Seite neu laden.')) ?></p><?php endif; ?>
                    <?php $metadata = $latestCaptureMetadata; ?>
                    <?php if (($metadata['challengeDetected'] ?? false) === true): ?><p class="review-challenge"><?= $escape($t(($metadata['challengeCleared'] ?? false) === true ? 'Browser-Schutz wurde erkannt und beendet.' : 'Browser-Schutz blieb aktiv; die Aufnahme kann eine Schutzseite zeigen.')) ?></p><?php endif; ?>
                    <?php if (($metadata['interactive'] ?? false) === true): ?><p class="review-challenge"><?= $escape($t('Interaktive Aufnahme')) ?></p><?php endif; ?>

                  </div>
                <?php endif; ?>
                <?php if (count($detail->screenshots) > 1): ?>
                  <nav class="review-shot-picker" aria-label="<?= $escape($t('Bildbeleg auswählen')) ?>">
                    <?php foreach ($detail->screenshots as $index => $shot): ?>
                      <a href="<?= $escape($reviewUrl(['evidence' => $shot['evidence']->getId()])) ?>" data-review-shot-link="<?= $escape($shot['evidence']->getId()) ?>"<?= $selectedEvidenceId === $shot['evidence']->getId() ? ' aria-current="true"' : '' ?>><span><?= $escape($t('Bild {number}', ['number' => $formatNumber($index + 1)])) ?><?php if (($shot['job']?->getCaptureMetadata()['interactive'] ?? false) === true): ?> · <?= $escape($t('Interaktiv')) ?><?php endif; ?></span><small><?= $escape($shot['available'] ? ($shot['capturedAt'] !== null ? $formatTime($shot['capturedAt'], true) : $t('Aufnahmezeit unbekannt')) : $t('Datei nicht verfügbar')) ?></small></a>
                    <?php endforeach; ?>
                  </nav>
                <?php endif; ?>
                <?php if (!$hasReadableImage): ?>
                  <div class="review-vnc-primary">
                    <?php $returnPath = $view->currentPath; require __DIR__.'/review-novnc-panel.php'; ?>
                  </div>
                <?php else: ?>
                  <?php foreach ($detail->screenshots as $index => $shot): ?>
                    <?php $localImage = $shot['available'] && is_string($shot['url']) && str_starts_with($shot['url'], '/artifacts/'); ?>
                    <figure class="review-shot" data-review-shot="<?= $escape($shot['evidence']->getId()) ?>"<?= $selectedEvidenceId !== $shot['evidence']->getId() ? ' hidden' : '' ?>>
                      <?php if ($localImage): ?>
                        <a class="review-image-link" href="<?= $escape($shot['url']) ?>" target="_blank" rel="noopener noreferrer" aria-label="<?= $escape($t('Bild {number} in Originalgröße öffnen', ['number' => $formatNumber($index + 1)])) ?>"><img src="<?= $escape($shot['url']) ?>" alt="<?= $escape($t('Gespeicherter Screenshot {number} für {host}', ['number' => $formatNumber($index + 1), 'host' => $finding->getDomain()->getHostname()])) ?>" loading="<?= $selectedEvidenceId === $shot['evidence']->getId() ? 'eager' : 'lazy' ?>" decoding="async" data-review-image data-review-sha256="<?= $escape($shot['evidence']->getSha256() ?? '') ?>"></a>
                      <?php else: ?>
                        <div class="review-image-empty"><span class="review-missing-symbol" aria-hidden="true">⊘</span><h4><?= $escape($t('Bilddatei nicht verfügbar')) ?></h4><p><?= $escape($t('Ein Bildbeleg ist gespeichert, aber seine Datei fehlt oder kann nicht gelesen werden.')) ?></p></div>
                      <?php endif; ?>
                      <figcaption data-review-image-caption><div><strong><?= $escape($t('Bild {number}', ['number' => $formatNumber($index + 1)])) ?></strong><?php if (($shot['job']?->getCaptureMetadata()['interactive'] ?? false) === true): ?><strong class="review-interactive-label"><?= $escape($t('Interaktiv')) ?></strong><?php endif; ?><span><?= $escape($t('Aufnahme')) ?>: <?= $escape($formatTime($shot['capturedAt'], true)) ?></span><span><?= $escape($t('Ablage')) ?>: <?= $escape($formatTime($shot['evidence']->getCreatedAt(), true)) ?></span></div><?php if ($localImage): ?><a class="review-text-link" href="<?= $escape($shot['url']) ?>" target="_blank" rel="noopener noreferrer"><?= $escape($t('Original öffnen')) ?> <span aria-hidden="true">↗</span></a><?php endif; ?></figcaption>
                    </figure>
                  <?php endforeach; ?>
                <?php endif; ?>
              </section>

              <details class="review-inspector" open data-review-inspector><summary><?= $escape($t('Angaben & Optionen')) ?></summary>
              <aside class="review-source" aria-labelledby="review-source-title" data-review-poc>
                <button type="button" class="review-button review-pin" data-review-pin aria-pressed="false" hidden><?= $escape($t('Seitenleiste anheften')) ?></button>
                        <div class="review-state-rail" aria-label="<?= $escape($t('Bewertung und Beobachtung')) ?>">
              <div><span><?= $escape($t('Manuelle Bewertung')) ?></span><strong><?= $escape($t(FindingReadLabels::assessment($finding->getManualAssessment(), $finding->getDiscardReason()))) ?></strong></div>
              <div><span><?= $escape($t('Letzte technische Beobachtung')) ?></span><strong><?= $escape($t(FindingReadLabels::observation($latestRun?->getResult()))) ?></strong></div>
            </div>
                <?php if ($fixedReviewDueAt !== null): ?>
                  <p class="review-history"><strong><?= $escape($t('Nach uneindeutigem Retest automatisch als behoben eingestuft.')) ?></strong><br><?= $escape($t($state->needsConfirmation ? 'Manuelle Prüfung bis {date}' : 'Prüffrist am {date} abgelaufen. Der Fall bleibt behoben.', ['date' => $formatTime($fixedReviewDueAt, true)])) ?></p>
                <?php endif; ?>
                <?php $reportSummaryCompact = false; $reportSummaryDeferDetails = false; require __DIR__.'/report-summary.php'; ?>
                <div class="review-cribrum-host" data-cribrum-panel-host></div>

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
                <div class="review-section-heading"><h3 id="review-source-title"><?= $escape($t('PoC & Angaben')) ?></h3><span class="review-method"><?= $escape($finding->getMethod()) ?></span></div>
                <?php if (!$checksAllowed): ?><p class="review-muted" data-review-checks-blocked><?= $escape($t('Prüfungen gesperrt')) ?> · <a href="/findings/<?= $escape($finding->getId()) ?>#nachverfolgung"><?= $escape($t('Nachverfolgung')) ?></a></p><?php endif; ?>
                <section class="review-source-block"><div class="review-source-label"><h4><?= $escape($t('Aktive PoC-URL')) ?></h4><span class="review-url-actions"><?php if ($canOpenPoc): ?><a class="review-text-link" href="<?= $escape($pocUrl) ?>" target="_blank" rel="noopener noreferrer" data-review-poc-open><?= $escape($t('Öffnen')) ?> ↗</a><?php endif; ?><button class="review-copy" type="button" data-review-copy="review-url" hidden><?= $escape($t('Kopieren')) ?></button></span></div><code id="review-url" class="review-code"><?= $escape($finding->getPocUrl()) ?></code><?php if ($finding->getPocRevision() > 0): ?><p><?= $escape($t('Ursprünglich gemeldete URL')) ?>: <code><?= $escape($finding->getUrl()) ?></code></p><?php endif; ?></section>
                <?php if ($canOpenPoc && strtoupper($finding->getMethod()) !== 'GET'): ?><p class="review-muted"><?= $escape($t('Öffnen ruft nur die URL auf; Methode und Request-Parameter werden nicht nachgebildet.')) ?></p><?php endif; ?>
                <section class="review-source-block"><h4><?= $escape($t('Erwartetes Kennzeichen')) ?></h4><?php if ($finding->getExpectedEvidence() !== null && $finding->getExpectedEvidence() !== ''): ?><code class="review-code"><?= $escape($finding->getExpectedEvidence()) ?></code><?php else: ?><p class="review-absent"><?= $escape($t('Kein Kennzeichen gespeichert.')) ?></p><?php endif; ?></section>
                <details class="review-detail-group"><summary><?= $escape($t('Payload & Request-Parameter')) ?></summary>
                <section class="review-source-block"><h4>Payload</h4><?php if ($finding->getPayload() !== null && $finding->getPayload() !== ''): ?><pre class="review-code"><?= $escape($finding->getPayload()) ?></pre><?php else: ?><p class="review-absent"><?= $escape($t('Keine Payload gespeichert.')) ?></p><?php endif; ?></section>
                <section class="review-source-block"><h4><?= $escape($t('Request-Parameter')) ?></h4><?php if ($finding->getRequestParams() !== null && $finding->getRequestParams() !== []): ?><pre class="review-code"><?= $escape(json_encode($finding->getRequestParams(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) ?></pre><?php else: ?><p class="review-absent"><?= $escape($t('Keine zusätzlichen Request-Parameter gespeichert.')) ?></p><?php endif; ?></section>
                </details>
                <p class="review-copy-status" role="status" aria-live="polite" data-review-copy-status></p>

                <details class="review-detail-group"<?= $isNotice || $latestRun?->getResult() === 'error' || ($notes !== null && $notes !== '') ? ' open' : '' ?>><summary><?= $escape($t('Verlauf & Notiz')) ?></summary>
                <section class="review-observation" aria-labelledby="review-observation-title">
                  <h4 id="review-observation-title"><?= $escape($t('Letzte technische Beobachtung')) ?></h4><p class="review-observation-value" data-result="<?= $escape($latestRun?->getResult() ?? 'unchecked') ?>"><?= $escape($t(FindingReadLabels::observation($latestRun?->getResult()))) ?></p>
                  <?php if ($latestRun !== null): ?><p class="review-muted"><?= $escape($formatTime($state->latestAt)) ?> · <?= $escape($latestRun->getMode()) ?></p><?php endif; ?>
                  <?php if ($latestRun?->getErrorMessage() !== null && $latestRun->getErrorMessage() !== ''): ?><p class="review-observation-error"><?= $escape($t('Die technische Prüfung konnte nicht abgeschlossen werden.')) ?></p><?php endif; ?>
                  <p class="review-observation-note"><?= $escape($t($latestRun === null ? 'Beim Eingang wird keine automatische technische Prüfung gestartet.' : 'Ein uneindeutiges Ergebnis oder ein Fehler beweist weder einen Befund noch eine Behebung.')) ?></p>
                </section>
                <section class="review-manual-state"><h4><?= $escape($t('Manuelle Bewertung')) ?></h4><p><?= $escape($t(FindingReadLabels::assessment($finding->getManualAssessment(), $finding->getDiscardReason()))) ?></p><?php if ($finding->getManualAssessment() !== null): ?><p class="review-muted"><?= $escape($formatTime($finding->getAssessedAt(), true)) ?></p><?php elseif ($fixedReviewDueAt === null && ($finding->getStatus() !== 'new' || $finding->getReviewState() !== null)): ?><p class="review-history"><?= $escape($t('Historischer Bestand · Herkunft und Entscheidungsgrundlage unbekannt. Status: {status} · Review: {review}.', ['status' => $finding->getStatus(), 'review' => $finding->getReviewState() ?? $t('unbekannt')])) ?></p><?php endif; ?></section>
                <section class="review-note"><h4><?= $escape($t('Notiz')) ?></h4><p<?= $notes === null || $notes === '' ? ' class="review-absent"' : '' ?>><?= $escape($notes === null || $notes === '' ? $t('Keine Notiz gespeichert.') : $notes) ?></p></section>
                </details>
            <?php
            $recoveryFindingId = $finding->getId(); $recoveryContextToken = $contextToken;
            $recoveryDisposition = $detail->reviewDisposition; $recoveryTrailId = $reviewTrailId;
            $recoveryTrailVersion = $reviewTrailVersion; require __DIR__.'/review-recovery.php';
            ?>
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
              <div class="review-decision-heading"><div><h3><?= $escape($t('Deine Entscheidung')) ?></h3><p><?= $escape($t('{keep}Überspringen lässt den Fall unverändert.', ['keep' => $canKeep ? $t('„Bewertung behalten“ erledigt die Sichtung ohne neues Urteil. ') : ''])) ?></p></div><p class="review-keyboard" data-review-keyboard hidden><kbd data-shortcut-hint="review.fixed" hidden>←</kbd> <?= $escape($fixedLabel) ?> <kbd data-shortcut-hint="review.confirmed" hidden>→</kbd> <?= $escape($confirmedLabel) ?></p></div>
              <?php if (!$canAcknowledge): ?><p class="review-stale"><?= $escape($t('Dieser Fall gehört nicht mehr zum offenen Review-Vorrat. Öffne den Fall für eine Korrektur oder gehe zum nächsten.')) ?></p><?php endif; ?>
              <details class="review-basis"<?= (($submitted['observation_id'] ?? '') !== '' || ($submitted['evidence_id'] ?? '') !== '') ? ' open' : '' ?>><summary><?= $escape($t('Bewertungsgrundlage')) ?> <span><?= $escape($t('optional · ohne Auswahl unbekannt')) ?></span></summary><p><?= $escape($t('Wähle nur einen Beleg oder eine Beobachtung, die du tatsächlich beurteilt hast. Das angezeigte Bild wird nicht automatisch ausgewählt.')) ?></p><div class="review-basis-fields">
                <label for="review-evidence-basis"><?= $escape($t('Beurteilter Beleg')) ?><select name="evidence_id" id="review-evidence-basis"<?= !$canAssess ? ' disabled' : '' ?>><option value=""><?= $escape($t('Unbekannt / kein konkreter Beleg')) ?></option><?php foreach ($detail->evidence as $item): ?><option value="<?= $escape($item->getId()) ?>"<?= ($submitted['evidence_id'] ?? '') === $item->getId() ? ' selected' : '' ?><?= isset($unavailableEvidence[$item->getId()]) && ($submitted['evidence_id'] ?? '') !== $item->getId() ? ' disabled' : '' ?>><?= $escape($evidenceLabels[$item->getId()] ?? $item->getKind().' · '.$t('Ablage').': '.$formatTime($item->getCreatedAt(), true).' · '.substr($item->getId(), 0, 8)) ?></option><?php endforeach; ?></select></label>
                <label for="review-observation-basis"><?= $escape($t('Beurteilte Beobachtung')) ?><select name="observation_id" id="review-observation-basis"<?= !$canAssess ? ' disabled' : '' ?>><option value=""><?= $escape($t('Unbekannt / keine konkrete Beobachtung')) ?></option><?php foreach ($detail->runs as $run): ?><option value="<?= $escape($run->getId()) ?>"<?= ($submitted['observation_id'] ?? '') === $run->getId() ? ' selected' : '' ?>><?= $escape($t(FindingReadLabels::observation($run->getResult())).' · '.$formatTime($run->getFinishedAt() ?? $run->getStartedAt(), true).' · '.substr($run->getId(), 0, 8)) ?></option><?php endforeach; ?></select></label>
              </div></details>
              <p class="review-decision-hint"><?= $escape($t('Auch ohne Bild kannst du anhand einer eigenen Prüfung entscheiden. Nach dem Speichern folgt der nächste Fall.')) ?></p>
              <details class="review-discard" data-review-discard<?= ($submitted['assessment'] ?? '') === 'discarded' ? ' open' : '' ?>><summary><?= $escape($t('Fall verwerfen')) ?></summary><div><p><?= $escape($t('Der Fall bleibt gespeichert und wird im normalen Arbeiten ignoriert. Ein unzureichendes Bild kannst du stattdessen überspringen.')) ?></p><label for="review-discard-reason"><?= $escape($t('Grund')) ?><select id="review-discard-reason" name="discard_reason"<?= !$canAssess ? ' disabled' : '' ?>><option value=""><?= $escape($t('Ohne besonderen Grund')) ?></option><option value="duplicate"<?= ($submitted['discard_reason'] ?? '') === 'duplicate' ? ' selected' : '' ?>><?= $escape($t('Duplikat')) ?></option></select></label><button class="review-button review-button-discard" type="submit" name="assessment" value="discarded"<?= !$canAssess ? ' disabled' : '' ?>><?= $escape($t('Verwerfen speichern')) ?></button></div></details>
            </form>
                <p class="review-image-hint"><?= $escape($t('Bild und technische Beobachtung sind getrennte Belege. Eine zeitliche Nähe belegt keinen gemeinsamen Prüflauf.')) ?></p>
                <div class="review-gesture" data-review-gesture role="group" hidden aria-label="<?= $escape($t('Nach links wischen für „{fixed}“, nach rechts für „{confirmed}“.', ['fixed' => $fixedLabel, 'confirmed' => $confirmedLabel])) ?>"><span><span aria-hidden="true">←</span> <?= $escape($fixedLabel) ?></span><span class="review-gesture-grip"><?= $escape($t('Wischen')) ?></span><span><?= $escape($confirmedLabel) ?> <span aria-hidden="true">→</span></span></div>
                <?php if ($reviewResetTokenId !== null): ?>
                  <details class="review-reset">
                    <summary><?= $escape($t('Bewertung zurücksetzen')) ?></summary>
                    <form method="post" action="<?= $escape('/review/'.$finding->getId().'/reset-assessment') ?>" id="review-reset-form" data-review-reset-form autocomplete="off">
                      <?= $csrfField($reviewResetTokenId) ?>
                      <input type="hidden" name="trail_id" value="<?= $escape($reviewTrailId) ?>">
                      <input type="hidden" name="trail_version" value="<?= $reviewTrailVersion ?>">
                      <input type="hidden" name="displayed_evidence_id" value="<?= $escape($selectedEvidenceId ?? '') ?>" data-review-displayed-evidence>
                      <p><?= $escape($t('Der angezeigte Fall wird auf unbewertet gesetzt. Frühere Bewertungen bleiben im Verlauf erhalten.')) ?></p>
                      <label><input type="checkbox" name="confirm_reset" value="1" required> <?= $escape($t('Die Bewertung dieses Falls zurücksetzen.')) ?></label>
                      <button class="review-button review-button-discard" type="submit"><?= $escape($t('Bewertung zurücksetzen')) ?></button>
                    </form>
                  </details>
                <?php endif; ?>
              </aside>
              </details>
            </div>


          </article>
        <?php endif; ?>
      </div>
    </main>
    <?php if ($finding !== null || $reviewBackAvailable): ?>
      <section class="review-action-dock" aria-label="<?= $escape($t('Entscheidung für den angezeigten Fall')) ?>" data-review-dock>
        <div class="review-dock-inner">
          <div class="review-dock-case"><strong title="<?= $escape($finding?->getDomain()->getHostname() ?? $t('Runde beendet')) ?>"><?= $escape($finding?->getDomain()->getHostname() ?? $t('Runde beendet')) ?></strong></div>
          <?php if ($finding !== null && $view->claims !== []): ?>
            <fieldset class="review-claims" data-review-claims>
              <legend><?= $escape($t('Befunde übernehmen')) ?> <span class="review-claim-counter"><output data-review-claim-count><?= $reviewSelectedCount ?>/<?= count($reviewClaimRows) ?></output> <?= $escape($t('ausgewählt')) ?></span> <span class="review-claim-more" data-review-claim-more hidden>↓ <?= $escape($t('Weitere Befunde')) ?></span></legend>
              <div class="review-claim-list">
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
                    $claimTitle = $claimCatalog['known'] ? $claimCatalog['label'] : $t($claimLabels[$claimName] ?? $claimName);
                    $claimCertaintyLabel = $claimCertainty === '' ? $t('Keine Aussage') : $t($claimStateLabels[$claimCertainty] ?? $claimCertainty);
                    $claimReasons = is_array($claimRow['reasons'] ?? null) ? array_values(array_filter($claimRow['reasons'], 'is_string')) : [];
                  ?>
                  <input type="hidden" form="review-assessment-form" name="claim_selection[<?= $escape($claimName) ?>][revision]" value="<?= $escape((string) ($claimRow['revision'] ?? 0)) ?>">
                  <label class="review-claim-badge" data-review-claim="<?= $escape($claimName) ?>" data-review-claim-state="<?= $escape($claimCertainty) ?>" data-review-claim-source="<?= $escape((string) ($claimRow['selectionSource'] ?? 'none')) ?>"<?= $claimHistorical ? ' data-review-claim-historical' : '' ?><?= $claimProof ? ' data-review-claim-proof title="'.$escape($t('Gespeicherter Beleg bleibt bestehen.')).'"' : ($claimReasons !== [] ? ' title="'.$escape(implode(' · ', $claimReasons)).'"' : '') ?>>
                    <input type="checkbox" form="review-assessment-form" name="claim_selection[<?= $escape($claimName) ?>][selected]" value="1"<?= $claimChecked ? ' checked' : '' ?><?= !$claimSelectable ? ' disabled' : '' ?>>
                    <span class="review-claim-name"><?= $escape($claimTitle) ?></span>
                    <small><?= $escape($claimCertaintyLabel) ?><?= $claimProof ? ' · '.$escape($t('Mit Beleg')) : '' ?></small>
                  </label>
                <?php endforeach; ?>
              </div>
              <p class="review-claims-summary"><span><?= $escape($t('Verdacht bleibt Verdacht. Abwahl verwirft den Befund; Vorschlagsregeln werden vorgemerkt.')) ?></span> <span class="review-claims-links"><button type="button" data-review-open-details><?= $escape($t('Belege')) ?></button> · <a href="/settings/cribrum/rule-review"><?= $escape($t('Regeln')) ?></a></span></p>
            </fieldset>
          <?php endif; ?>
          <div class="review-dock-decisions">
            <div class="review-dock-notices">
              <?php if (in_array('classification_changed', array_column($view->triggeringObservations, 'reason'), true)): ?><button class="review-button" type="submit" form="review-assessment-form" name="assessment" value="acknowledge_change"<?= !$canAcknowledge ? ' disabled' : '' ?>><?= $escape($t('Geprüft · Klassifikationshinweis erledigen')) ?></button><?php endif; ?>
              <?php if (($reportProjection['wafBlockReview']['pending'] ?? false) || in_array('waf_block', array_column($view->triggeringObservations, 'reason'), true)): ?><button class="review-button" type="submit" form="review-assessment-form" name="assessment" value="acknowledge_waf_block"<?= !$canAcknowledge ? ' disabled' : '' ?>><?= $escape($locale === 'de' ? 'Geprüft · WAF-Hinweis erledigen' : 'Reviewed · acknowledge WAF notice') ?></button><?php endif; ?>
              <?php if ($canKeep): ?><button class="review-button review-button-keep" type="submit" form="review-assessment-form" name="assessment" value="keep" data-review-keep<?= !$canAssess ? ' disabled' : '' ?>><?= $escape($t('Geprüft · Bewertung behalten')) ?></button><?php endif; ?>
              <p class="review-delay-status" role="status" aria-live="polite" data-review-delay-status></p><progress class="review-delay-progress" data-review-delay-progress max="1" value="0" hidden></progress>
            </div>
            <div class="review-keypad" role="group" aria-label="<?= $escape($t('Prüftasten')) ?>">
              <?php if ($canOpenPoc): ?><a class="review-button review-key-poc" data-shortcut-action="review.poc" href="<?= $escape($pocUrl) ?>" target="_blank" rel="noopener noreferrer" data-review-poc-open><kbd data-shortcut-hint="review.poc" hidden>↑</kbd><span><?= $escape($t('PoC öffnen')) ?></span></a><?php else: ?><button class="review-button review-key-poc" data-shortcut-action="review.poc" type="button" disabled><kbd data-shortcut-hint="review.poc" hidden>↑</kbd><span><?= $escape($t('PoC öffnen')) ?></span></button><?php endif; ?>
              <button class="review-button review-key-skip" data-shortcut-action="review.skip" type="submit" form="review-skip-form" data-review-skip<?= $finding === null ? ' disabled' : '' ?>><kbd data-shortcut-hint="review.skip" hidden>Enter</kbd><span><?= $escape($t('Überspringen')) ?></span></button>
              <button class="review-button review-button-fixed review-key-fixed" data-shortcut-action="review.fixed" type="submit" form="review-assessment-form" name="assessment" value="fixed" data-review-fixed<?= !$canAssess ? ' disabled' : '' ?>><kbd data-shortcut-hint="review.fixed" aria-hidden="true" hidden>←</kbd><span><?= $escape($fixedLabel) ?></span></button>
              <button class="review-button review-key-back" data-shortcut-action="review.back" type="submit" form="review-back-form" title="<?= $escape($t('Vorherigen Fall ansehen')) ?>" data-review-back<?= !$reviewBackAvailable ? ' disabled' : '' ?>><kbd data-shortcut-hint="review.back" aria-hidden="true" hidden>↓</kbd><span><?= $escape($t('Zurück')) ?></span></button>
              <button class="review-button review-button-primary review-key-confirm" data-shortcut-action="review.confirmed" type="submit" form="review-assessment-form" name="assessment" value="confirmed" data-review-confirm<?= !$canAssess ? ' disabled' : '' ?>><span><?= $escape($confirmedLabel) ?></span><kbd data-shortcut-hint="review.confirmed" aria-hidden="true" hidden>→</kbd></button>
            </div>
          </div>
          <p class="review-submit-status" role="status" aria-live="polite" data-review-submit-status></p>
        </div>
      </section>
      <form method="post" action="<?= $escape($reviewBackPath) ?>" id="review-back-form" data-review-back-form hidden>
        <input type="hidden" name="_token" value="<?= $escape($reviewBackToken) ?>"><input type="hidden" name="trail_id" value="<?= $escape($reviewTrailId) ?>"><input type="hidden" name="trail_version" value="<?= $reviewTrailVersion ?>">
      </form>
      <?php if ($finding !== null): ?><form method="post" action="<?= $escape($reviewSkipPath) ?>" id="review-skip-form" data-review-skip-form hidden>
        <input type="hidden" name="_token" value="<?= $escape($reviewSkipToken) ?>"><input type="hidden" name="trail_id" value="<?= $escape($reviewTrailId) ?>"><input type="hidden" name="trail_version" value="<?= $reviewTrailVersion ?>"><input type="hidden" name="context_token" value="<?= $escape($contextToken) ?>"><input type="hidden" name="displayed_evidence_id" value="<?= $escape($selectedEvidenceId ?? '') ?>" data-review-displayed-evidence>
      </form><?php endif; ?>
    <?php endif; ?>
    <details class="review-focus-menu" data-review-menu hidden>
      <summary aria-label="<?= $escape($t('Fokus-Menü')) ?>" title="<?= $escape($t('Fokus-Menü')) ?>" data-shortcut-action="review.menu"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M5 6h14M5 12h14M5 18h14" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"/></svg><kbd data-shortcut-hint="review.menu" hidden>M</kbd></summary>
      <div class="review-focus-menu-panel">
        <div class="review-focus-menu-actions">
          <?php if ($finding !== null): ?><button type="button" class="review-button" data-review-open-details data-shortcut-action="review.details"><span><?= $escape($t('Angaben & Optionen')) ?></span><kbd data-shortcut-hint="review.details" hidden>I</kbd></button><?php endif; ?>
        </div>
      </div>
    </details>
    <details class="review-navigation" open data-review-navigation>
      <summary><?= $escape($t('Navigation')) ?></summary>
      <?php $activeWorkspace = 'review'; require __DIR__.'/navigation.php'; ?>
    </details>
    <button type="button" class="review-chrome-toggle review-button" data-review-chrome-toggle data-shortcut-action="review.controls" aria-pressed="false" hidden><span data-review-chrome-label><?= $escape($t('Bedienelemente ausblenden')) ?></span><kbd data-shortcut-hint="review.controls" hidden>H</kbd></button>
    <?php if ($finding !== null): ?>
    <div class="review-image-tools" data-review-image-tools hidden>
    <div class="review-image-meta" data-review-image-meta></div>
    <div class="review-viewer-tools" role="group" aria-label="<?= $escape($t('Bildansicht')) ?>" data-review-viewer-tools hidden>
      <button type="button" class="review-button" data-review-zoom="out" aria-label="<?= $escape($t('Verkleinern')) ?>">−</button>
      <output data-review-zoom-value aria-live="off">100%</output>
      <button type="button" class="review-button" data-review-zoom="in" aria-label="<?= $escape($t('Vergrößern')) ?>">+</button>
      <button type="button" class="review-button" data-review-zoom="actual" aria-label="<?= $escape($t('Originalgröße 1:1')) ?>">1:1</button>
      <button type="button" class="review-button" data-review-zoom="fit"><?= $escape($t('Einpassen')) ?></button>
    </div>
    </div>
    <?php endif; ?>
    <div class="review-network-status" role="status" tabindex="-1" data-review-network hidden><span data-review-network-message></span> <a href="<?= $escape('/review?'.http_build_query(['trail' => $reviewTrailId, 'kind' => $view->kind, 'images' => $view->images], '', '&', PHP_QUERY_RFC3986)) ?>" data-review-recover hidden><?= $escape($t('Aktualisieren')) ?> ↻</a></div>
  </div>
  <script id="studio-i18n" type="application/json"><?= $i18nJson ?></script>
</body>
</html>
