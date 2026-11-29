<?php
use App\Service\StudioExportProfileService;
use App\Value\FindingReadLabels;
?>
<section class="studio-evidence-workspace" id="beleg" aria-labelledby="studio-evidence-title" tabindex="-1">
  <div class="studio-section-heading">
    <h2 id="studio-evidence-title"><?= $escape($t('Beleg')) ?></h2>
    <span class="studio-detail-muted"><?= $escape($t(count($view->screenshots) === 1 ? '{count} Bild' : '{count} Bilder', ['count' => $formatNumber(count($view->screenshots))])) ?></span>
  </div>

  <div class="studio-capture-state" data-tone="<?= $escape($latestJob !== null ? $jobTone($latestJob->getStatus()) : 'neutral') ?>">
    <span class="studio-status" data-tone="<?= $escape($latestJob !== null ? $jobTone($latestJob->getStatus()) : 'neutral') ?>"><?= $escape($latestJob !== null ? $t('Letzter Screenshot · {status}', ['status' => $jobLabel($latestJob->getStatus())]) : $t('Noch kein Screenshot-Auftrag')) ?></span>
    <?php if ($latestJob !== null): ?>
      <span class="studio-detail-muted"><?= $escape($formatTime($latestJob->getRequestedAt())) ?></span>
      <?php if ($latestJob->getStatus() === 'failed'): ?>
        <p><?= $escape(FindingReadLabels::screenshotFailure($t, $latestJob)) ?></p>
      <?php elseif (in_array($latestJob->getStatus(), ['queued', 'running'], true)): ?>
        <p><?= $escape($t('Der Auftrag läuft separat. Vorhandene Bilder bleiben frühere Belege.')) ?></p>
      <?php endif; ?>
      <?php $latestMetadata = $latestJob->getCaptureMetadata() ?? []; ?>
      <?php $latestProvenance = StudioExportProfileService::captureProvenance($latestMetadata); ?>
      <?php if ($latestProvenance === null && ($latestMetadata['challengeDetected'] ?? false) === true): ?>
        <p class="studio-challenge-notice"><?= $escape($t(($latestMetadata['challengeCleared'] ?? false) === true ? 'Browser-Schutz erkannt und beendet; anschließend wurde die Zielseite beobachtet.' : 'Browser-Schutz blieb aktiv. Ein Bild kann die Schutzseite zeigen.')) ?></p>
      <?php endif; ?>
      <?php if ($latestProvenance !== null): ?>
        <?php $renderProvenance($latestProvenance, $latestJob->getStatus() === 'available' && $latestJob->getScreenshotPath() !== null, false); ?>
      <?php endif; ?>
    <?php endif; ?>
  </div>

  <?php if ($view->screenshots === []): ?>
    <div class="studio-evidence-empty">
      <svg width="42" height="42" viewBox="0 0 48 48" fill="none" aria-hidden="true"><rect x="7" y="8" width="34" height="31" rx="3" stroke="currentColor" stroke-width="1.4"/><circle cx="17" cy="18" r="3" stroke="currentColor" stroke-width="1.4"/><path d="m8 34 10-10 8 7 6-6 9 9" stroke="currentColor" stroke-width="1.4" stroke-linejoin="round"/></svg>
      <h3><?= $escape($t('Noch kein Bildbeleg')) ?></h3>
      <p><?= $escape($t($latestJob !== null && in_array($latestJob->getStatus(), ['queued', 'running'], true) ? 'Die Aufnahme entsteht im Hintergrund. Nach Abschluss kannst du die Seite aktualisieren.' : 'Aufnahmezustand und vorhandene technische Belege findest du im Verlauf.')) ?></p>
    </div>
  <?php else: ?>
    <div class="studio-shot-stage" data-shot-stage>
      <?php foreach ($view->screenshots as $index => $shot): ?>
        <?php $shotProvenance = StudioExportProfileService::captureProvenance($shot['job']?->getCaptureMetadata()); ?>
        <?php $localImage = $shot['available'] && is_string($shot['url']) && str_starts_with($shot['url'], '/artifacts/'); ?>
        <figure class="studio-shot" id="bild-<?= $escape($shot['evidence']->getId()) ?>" data-shot-id="<?= $escape($shot['evidence']->getId()) ?>" tabindex="-1">
          <?php if ($localImage): ?>
            <a class="studio-shot-image-link" href="<?= $escape($shot['url']) ?>" target="_blank" rel="noopener noreferrer" aria-label="<?= $escape($t('Bild {number} in Originalgröße öffnen', ['number' => $formatNumber($index + 1)])) ?>">
              <img src="<?= $escape($shot['url']) ?>" alt="<?= $escape($t('Gespeicherter Screenshot {number} für {host}', ['number' => $formatNumber($index + 1), 'host' => $finding->getDomain()->getHostname()])) ?>" loading="lazy" decoding="async">
            </a>
          <?php else: ?>
            <div class="studio-shot-missing">
              <span aria-hidden="true">⊘</span>
              <h3><?= $escape($t('Bilddatei nicht verfügbar')) ?></h3>
              <p><?= $escape($t('Der Beleg ist aufgezeichnet. Die zugehörige Datei fehlt oder kann nicht gelesen werden.')) ?></p>
            </div>
          <?php endif; ?>
          <?php if ($shotProvenance !== null): ?><?php $renderProvenance($shotProvenance, true, false); ?><?php endif; ?>
          <figcaption>
            <div>
              <strong><?= $escape($t('Bild {number}', ['number' => $formatNumber($index + 1)])) ?></strong>
              <?php if ($shotProvenance !== null): ?><strong data-interactive-capture><?= $escape($t('Interaktiv')) ?></strong><?php endif; ?>
              <?php if ($shot['evidence']->getId() === $comparison->basisId()): ?><strong data-assessment-basis><?= $escape($t('Beleg der Bewertung')) ?></strong><?php endif; ?>
              <span><?= $escape($t('Aufnahme')) ?>: <?= $escape($shot['capturedAt'] !== null ? $formatTime($shot['capturedAt']) : $t('unbekannt')) ?></span>
              <span><?= $escape($t('Ablage')) ?>: <?= $escape($formatTime($shot['evidence']->getCreatedAt())) ?></span>
            </div>
            <?php if ($localImage): ?><a class="studio-detail-text-link" href="<?= $escape($shot['url']) ?>" target="_blank" rel="noopener noreferrer"><?= $escape($t('Original öffnen')) ?> <span aria-hidden="true">↗</span></a><?php endif; ?>
          </figcaption>
        </figure>
      <?php endforeach; ?>
    </div>
    <?php if (count($view->screenshots) > 1): ?>
      <nav class="studio-shot-picker" aria-label="<?= $escape($t('Bildbeleg auswählen')) ?>">
        <?php foreach ($view->screenshots as $index => $shot): ?>
          <?php $shotProvenance = StudioExportProfileService::captureProvenance($shot['job']?->getCaptureMetadata()); ?>
          <a href="#bild-<?= $escape($shot['evidence']->getId()) ?>" class="studio-shot-thumb" data-shot-select="<?= $escape($shot['evidence']->getId()) ?>">
            <?php if ($shot['available'] && is_string($shot['url']) && str_starts_with($shot['url'], '/artifacts/')): ?>
              <img src="<?= $escape($shot['url']) ?>" alt="" loading="lazy" decoding="async">
            <?php endif; ?>
            <span><?= $escape($t('Bild {number}', ['number' => $formatNumber($index + 1)])) ?></span>
            <?php if ($shotProvenance !== null): ?><small data-interactive-capture><?= $escape($t('Interaktiv')) ?></small><?php endif; ?>
            <small><?= $escape($shot['capturedAt'] !== null ? $formatTime($shot['capturedAt']) : $t('Aufnahmezeit unbekannt')) ?></small>
            <?php if (!$shot['available']): ?><small class="studio-detail-error"><?= $escape($t('Datei nicht verfügbar')) ?></small><?php endif; ?>
            <?php if ($shot['evidence']->getId() === $comparison->basisId()): ?><small data-assessment-basis><?= $escape($t('Beleg der Bewertung')) ?></small><?php endif; ?>
          </a>
        <?php endforeach; ?>
      </nav>
    <?php endif; ?>
  <?php endif; ?>

  <div class="studio-case-actions">
    <?php if ($canInteractiveReview): ?>
      <a class="lbb-btn lbb-btn--primary" href="<?= $escape('/review/'.$finding->getId().'/interactive?return_to='.rawurlencode($tabUrl('evidence'))) ?>" data-review-interactive-entry><?= $escape($t('Interaktiv prüfen')) ?></a>
    <?php else: ?>
      <button class="lbb-btn" type="button" disabled><?= $escape($t('Interaktiv prüfen')) ?></button>
      <span class="studio-detail-muted"><?= $escape($t($workState['checksBlocked'] ? 'Prüfungen gesperrt' : 'Für diese URL ist keine interaktive Aufnahme möglich.')) ?></span>
    <?php endif; ?>
  </div>
  <div class="studio-case-source">
    <div class="studio-source-heading"><h3><?= $escape($t('Aktive PoC-URL')) ?></h3><button type="button" class="studio-copy-button" data-copy-target="studio-finding-url" hidden><?= $escape($t('URL kopieren')) ?></button></div>
    <code id="studio-finding-url"><?= $escape($finding->getPocUrl()) ?></code>
    <?php if ($finding->getPocRevision() > 0): ?><p><?= $escape($t('Ursprünglich gemeldete URL')) ?>: <code data-original-poc-url><?= $escape($finding->getUrl()) ?></code></p><?php endif; ?>
    <p class="studio-copy-status" role="status" aria-live="polite" data-copy-status></p>
    <?php require dirname(__DIR__).'/source-review.php'; ?>
    <?php if ($view->pocHistory !== []): ?>
      <details class="studio-detail-fold" data-poc-history><summary><?= $escape($t('PoC-URL-Verlauf')) ?></summary>
        <p class="studio-detail-hint"><?= $escape($t('Die aktive URL wird für künftige Prüfungen verwendet. Frühere Belege behalten ihre tatsächliche Aufnahme-URL.')) ?></p>
        <?php foreach ($view->pocHistory as $pocChange): ?>
          <dl class="studio-record-data">
            <dt><?= $escape($t('Geändert')) ?></dt><dd><?= $escape($storedTime($pocChange['changedAt'])) ?></dd>
            <dt><?= $escape($t('Vorherige PoC-URL')) ?></dt><dd><code><?= $escape($pocChange['previousUrl']) ?></code></dd>
            <dt><?= $escape($t('Neue PoC-URL')) ?></dt><dd><code><?= $escape($pocChange['url']) ?></code></dd>
            <dt><?= $escape($t('Quelle')) ?></dt><dd><?= $escape($t($pocChange['source'] === 'manual' ? 'Manuelle URL-Angabe' : 'Im Browser beobachtet')) ?></dd>
            <?php if (($pocChange['sourceUrl'] ?? null) !== null): ?><dt><?= $escape($t('Tatsächliche Aufnahme-URL')) ?></dt><dd><code><?= $escape($pocChange['sourceUrl']) ?></code></dd><?php endif; ?>
            <?php if (($pocChange['capturedAt'] ?? null) !== null): ?><dt><?= $escape($t('Aufnahme')) ?></dt><dd><?= $escape($storedTime($pocChange['capturedAt'])) ?></dd><?php endif; ?>
          </dl>
        <?php endforeach; ?>
      </details>
    <?php endif; ?>
  </div>
</section>
<details class="studio-detail-fold studio-case-comparison">
  <summary><?= $escape($t('Bildvergleich')) ?></summary>
  <?php require dirname(__DIR__).'/comparison.php'; ?>
</details>
