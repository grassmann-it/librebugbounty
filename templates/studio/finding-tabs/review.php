<?php

use App\Value\FindingReadLabels;

$recoveryFindingId = $finding->getId();
$recoveryContextToken = $reviewContextToken;
$recoveryDisposition = $view->reviewDisposition;
$recoveryTrailId = null;
$recoveryReturnField = $returnField;
require dirname(__DIR__).'/review-recovery.php';
?>

<section class="studio-observation" id="review-notice">
  <h2><?= $escape($t('Technische Beobachtung')) ?></h2>
  <p><?= $escape($t(FindingReadLabels::observation($latestRun?->getResult()))) ?></p>
  <?php if ($latestRun !== null): ?>
    <span class="studio-detail-muted"><?= $escape($formatTime($state->latestAt)) ?> · <?= $escape($latestRun->getMode()) ?></span>
  <?php endif; ?>
  <?php if ($state->newerObservation): ?>
    <p class="studio-observation-callout" data-review-detail-notice><?= $escape($t('Neue Widersprüche, Unklarheiten oder Fehler sind noch nicht gesichtet. Die Bewertung bleibt erhalten.')) ?> <a href="/review?kind=changed&amp;images=all"><?= $escape($t('Neue Hinweise im Review prüfen ↗')) ?></a></p>
  <?php endif; ?>
  <?php if ($fixedReviewDueAt !== null): ?>
    <p><?= $escape($t('Nach uneindeutigem Retest automatisch als behoben eingestuft.')) ?></p>
    <p><?= $escape($t($state->needsConfirmation ? 'Manuelle Prüfung bis {date}' : 'Prüffrist am {date} abgelaufen. Der Fall bleibt behoben.', ['date' => $formatTime($fixedReviewDueAt, true)])) ?></p>
  <?php elseif ($state->needsConfirmation && !$state->newerObservation): ?>
    <p class="studio-observation-callout"><?= $escape($t('Manuelle Beurteilung erforderlich. Ein uneindeutiges Ergebnis bedeutet keine Behebung.')) ?></p>
  <?php endif; ?>
</section>

<?php
$manualSqlInReview = false;
$manualSqlReturnField = $returnField;
require dirname(__DIR__).'/manual-sql-claim.php';

$reportSummaryCompact = false;
$reportSummaryDeferDetails = true;
require dirname(__DIR__).'/report-summary.php';
?>
<div class="studio-case-proof" data-cribrum-panel-host><?php require dirname(__DIR__).'/report-summary-details.php'; ?></div>
<?php if (count($reportHistory ?? []) > 1): ?>
  <details data-report-history>
    <summary><?= $escape($t('Klassifikationsverlauf · vorher / nachher')) ?></summary>
    <?php foreach ($reportHistory as $revision): ?>
      <p><strong><?= $escape('#'.$revision['decisionRevision'].' · '.$revision['caseSummary']['kind']) ?></strong> · <?= $escape($revision['decidedAt']) ?> · <?= $escape($revision['gate']) ?></p>
      <p><code><?= $escape(implode(' · ', $revision['tags'])) ?></code></p>
      <p><?= $escape(implode(' · ', $revision['reasonCodes'])) ?></p>
    <?php endforeach; ?>
    <p><?= $escape($t('Ein neuer Auswertungsstand ist kein neuer Zielbesuch. Aufnahmezeit und Auswertung bleiben über die Belegreferenzen getrennt.')) ?></p>
  </details>
<?php endif; ?>
<?php if (($reportProofCandidates ?? []) !== []): ?>
  <details id="worker-proof-review">
    <summary><?= $escape($t('Worker-Beleg ausdrücklich zuordnen')) ?></summary>
    <p><?= $escape($t('Ein vorhandener Dialog benötigt eine begründete Zuordnung. Die allgemeine manuelle Bewertung allein gibt keine neue XSS-Mail frei.')) ?></p>
    <?php foreach ($reportProofCandidates as $proof): ?>
      <form method="post" action="<?= $escape($findingPath) ?>/report-proof-review">
        <?= $returnField ?>
        <?= $csrfField('report_proof_review_'.$finding->getId()) ?>
        <input type="hidden" name="proof_id" value="<?= $escape($proof['proofId']) ?>">
        <input type="hidden" name="basis_revision" value="<?= $escape($reportProjection['basisRevision']) ?>">
        <p><code><?= $escape($proof['sourceKind'].' · '.$proof['sourceId'].' · '.$proof['dialogOrigin']) ?></code></p>
        <pre><?= $escape($proof['dialogText']) ?></pre>
        <label><?= $escape($t('Grund der Zuordnung zum aktuellen PoC')) ?><textarea name="reason" required maxlength="4000" rows="2"></textarea></label>
        <button type="submit" class="studio-detail-button"><?= $escape($t('Diesen Worker-Beleg als Ausführung bestätigen')) ?></button>
      </form>
    <?php endforeach; ?>
  </details>
<?php endif; ?>

<div class="studio-case-actions">
  <button type="button" class="lbb-btn" disabled><?= $escape($t('KI-Beleg-Check')) ?></button>
  <a href="/ai/models#role-cribrum"><?= $escape($t('Modelle & Routen')) ?></a>
</div>
<?php if (!$finding->isDiscarded() && !$workState['checksBlocked']): ?>
  <form method="post" action="<?= $escape($findingPath) ?>/retest" data-studio-retest-action aria-describedby="studio-retest-action-hint">
    <?= $csrfField('finding_retest_'.$finding->getId()) ?>
    <?= $returnField ?>
    <button class="studio-detail-button" type="submit"><?= $escape($t('Ziel technisch erneut prüfen')) ?></button>
    <p class="studio-detail-hint" id="studio-retest-action-hint"><?= $escape($t('Ruft die gemeldete URL jetzt aktiv im Browser auf und speichert das technische Ergebnis. Dabei entsteht kein Screenshot.')) ?></p>
  </form>
<?php endif; ?>
<?php require __DIR__.'/history-review.php'; ?>
