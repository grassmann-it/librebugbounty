<?php
use App\Service\BrowserDiagnostics;
use App\Service\StudioExportProfileService;
use App\Value\FindingReadLabels;
?>
<section class="studio-technical-section" aria-label="<?= $escape($t('Aufnahmen und Belege')) ?>">
  <details class="studio-technical-history" data-studio-history>
    <summary><?= $escape($t('Aufnahmen und Belege')) ?></summary>
    <div class="studio-history-sections" id="verlauf" tabindex="-1">
      <section aria-labelledby="studio-job-history-title">
        <h2 id="studio-job-history-title"><?= $escape($t('Screenshot-Aufträge')) ?></h2>
        <?php if ($view->screenshotJobs === []): ?><p class="studio-detail-hint"><?= $escape($t('Noch kein Auftrag aufgezeichnet.')) ?></p><?php endif; ?>
        <ol class="studio-record-list">
          <?php foreach ($view->screenshotJobs as $job): ?>
            <?php $metadata = $job->getCaptureMetadata() ?? []; $provenance = StudioExportProfileService::captureProvenance($metadata); $diagnostic = BrowserDiagnostics::details($metadata); ?>
            <li class="studio-record">
              <div class="studio-record-heading"><strong class="studio-status" data-tone="<?= $escape($jobTone($job->getStatus())) ?>"><?= $escape($jobLabel($job->getStatus())) ?></strong><code><?= $escape($job->getId()) ?></code></div>
              <?php if ($provenance !== null): ?><strong data-interactive-capture><?= $escape($t('Interaktive Aufnahme')) ?></strong><?php endif; ?>
              <dl class="studio-record-data">
                <dt><?= $escape($t('Angefordert')) ?></dt><dd><?= $escape($formatTime($job->getRequestedAt())) ?></dd>
                <dt><?= $escape($t('Begonnen')) ?></dt><dd><?= $escape($formatTime($job->getStartedAt())) ?></dd>
                <dt><?= $escape($t('Aufgenommen')) ?></dt><dd><?= $escape($formatTime($job->getCapturedAt())) ?></dd>
                <dt><?= $escape($t('Abgeschlossen')) ?></dt><dd><?= $escape($formatTime($job->getFinishedAt())) ?></dd>
                <dt><?= $escape($t('Versuche')) ?></dt><dd><?= $escape($formatNumber($job->getAttempts())) ?></dd>
                <?php if ($job->getScreenshotPath() !== null): ?><dt><?= $escape($t('Datei')) ?></dt><dd><code><?= $escape($job->getScreenshotPath()) ?></code></dd><?php endif; ?>
              </dl>
              <?php if ($job->getErrorMessage() !== null): ?><p class="studio-record-error"><?= $escape(FindingReadLabels::screenshotFailure($t, $job)) ?></p><?php endif; ?>
              <?php if ($provenance === null && ($metadata['challengeDetected'] ?? false) === true): ?><p class="studio-challenge-notice"><?= $escape($t('Browser-Schutz erkannt · {state} · {seconds} Sekunden gewartet.', ['state' => $t(($metadata['challengeCleared'] ?? false) === true ? 'beendet' : 'weiterhin aktiv'), 'seconds' => $formatNumber(max(0, (int) ($metadata['challengeWaitedMs'] ?? 0)) / 1000, 1)])) ?></p><?php endif; ?>
              <?php if ($provenance !== null): ?><?php $renderProvenance($provenance, $job->getStatus() === 'available' && $job->getScreenshotPath() !== null); ?><?php endif; ?>
              <?php if ($diagnostic !== []): ?><details class="studio-detail-fold"><summary><?= $escape($t('Aufnahmedetails')) ?></summary><pre><?= $escape(json_encode($diagnostic, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) ?></pre></details><?php endif; ?>
            </li>
          <?php endforeach; ?>
        </ol>
      </section>
      <section aria-labelledby="studio-evidence-history-title">
        <h2 id="studio-evidence-history-title"><?= $escape($t('Alle Belege')) ?></h2>
        <?php if ($view->evidence === []): ?><p class="studio-detail-hint"><?= $escape($t('Noch kein Beleg aufgezeichnet.')) ?></p><?php endif; ?>
        <ol class="studio-record-list">
          <?php foreach ($view->evidence as $item): ?>
            <li class="studio-record">
              <div class="studio-record-heading"><strong><?= $escape($item->getKind()) ?></strong><span><?= $escape($t('Ablage')) ?>: <?= $escape($formatTime($item->getCreatedAt())) ?></span></div>
              <p><code><?= $escape($item->getId()) ?></code></p>
              <?php if ($item->getValue() !== null): ?><pre><?= $escape($item->getValue()) ?></pre><?php endif; ?>
              <?php if ($item->getFilePath() !== null): ?><p class="studio-detail-hint"><?= $escape($t('Datei')) ?>: <code><?= $escape($item->getFilePath()) ?></code></p><?php endif; ?>
              <?php foreach ($view->screenshots as $shot): ?><?php if ($shot['evidence']->getId() === $item->getId() && !$shot['available']): ?><p class="studio-record-error"><?= $escape($t('Datei fehlt oder ist nicht verfügbar; Beleg erhalten.')) ?></p><?php endif; ?><?php endforeach; ?>
            </li>
          <?php endforeach; ?>
        </ol>
      </section>
    </div>
  </details>
</section>
