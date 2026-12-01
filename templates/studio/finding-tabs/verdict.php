<?php
use App\Value\FindingReadLabels;
?>
<aside class="studio-inspector" id="entscheidung" data-case-anchor="review" aria-labelledby="studio-decision-title" tabindex="-1">
  <section class="studio-inspector-section">
    <h2 id="studio-decision-title"><?= $escape($t('Urteil')) ?></h2>
    <p class="studio-assessment-value" data-assessment="<?= $escape($fixedReviewDueAt !== null ? 'fixed' : ($assessment ?? 'unknown')) ?>"><?= $escape($fixedReviewDueAt !== null ? $t('Behoben') : $t(FindingReadLabels::assessment($assessment, $finding->getDiscardReason()))) ?></p>
    <?php if ($assessment !== null): ?>
      <p class="studio-detail-hint"><?= $escape($t('Manuell')) ?> · <?= $escape($formatTime($finding->getAssessedAt())) ?></p>
    <?php elseif ($fixedReviewDueAt === null && ($finding->getStatus() !== 'new' || $finding->getReviewState() !== null)): ?>
      <p class="studio-detail-hint"><?= $escape($t('Historischer Bestand · Herkunft und Entscheidungsgrundlage unbekannt. Status: {status} · Review: {review}.', ['status' => $finding->getStatus(), 'review' => $finding->getReviewState() ?? $t('unbekannt')])) ?></p>
    <?php endif; ?>
    <?php if ($finding->isDiscarded()): ?><p class="studio-detail-hint"><?= $escape($t('Im normalen Arbeiten ignoriert. Neue Beobachtungen reaktivieren diesen Fall nicht.')) ?></p><?php endif; ?>
    <?php if ($fixWindow !== null && !$state->needsConfirmation): ?>
      <details class="studio-detail-fold">
        <summary><?= $escape($t('Korrektur beginnen')) ?></summary>
        <form method="post" action="<?= $escape($findingPath) ?>/correct-expired-fix" class="studio-assessment-form" id="expired-fix-correction">
          <?= $csrfField('finding_fix_correction_'.$finding->getId().'_'.$fixWindow) ?>
          <?= $returnField ?>
          <input type="hidden" name="tab" value="<?= $escape($activeTab) ?>">
          <input type="hidden" name="fix_window" value="<?= $escape($fixWindow) ?>">
          <label><input type="checkbox" name="confirm_correction" value="1" required> <?= $escape($t('Ich habe den Fall erneut fachlich geprüft und bestätige, dass er wieder geöffnet werden soll.')) ?></label>
          <button class="studio-detail-button" type="submit"><?= $escape($t('Fall wieder öffnen und als verwundbar bewerten')) ?></button>
        </form>
      </details>
    <?php else: ?>
      <form method="post" action="<?= $escape($findingPath) ?>/assessment" class="studio-assessment-form" id="assessment-form">
        <?= $csrfField('finding_assessment_'.$finding->getId()) ?>
        <?= $returnField ?>
        <input type="hidden" name="tab" value="<?= $escape($activeTab) ?>">
        <?php if ($fixWindow !== null): ?><input type="hidden" name="fix_window" value="<?= $escape($fixWindow) ?>"><?php endif; ?>
        <details class="studio-detail-fold studio-basis">
          <summary><?= $escape($t('Bewertungsgrundlage')) ?> <span><?= $escape($t('Optional')) ?></span></summary>
          <p class="studio-detail-hint"><?= $escape($t('Nur auswählen, wenn du diesen Beleg oder diese Beobachtung beurteilt hast. Ohne Auswahl bleibt die Grundlage unbekannt.')) ?></p>
          <label for="studio-observation-basis"><?= $escape($t('Beurteilte Beobachtung')) ?></label>
          <select name="observation_id" id="studio-observation-basis">
            <option value=""><?= $escape($t('Unbekannt / keine konkrete Beobachtung')) ?></option>
            <?php foreach ($view->currentRuns as $run): ?><option value="<?= $escape($run->getId()) ?>"><?= $escape($formatTime($run->getFinishedAt() ?? $run->getStartedAt()).' · '.$t(FindingReadLabels::observation($run->getResult())).' · '.substr($run->getId(), 0, 8)) ?></option><?php endforeach; ?>
          </select>
          <label for="studio-evidence-basis"><?= $escape($t('Beurteilter Beleg')) ?></label>
          <select name="evidence_id" id="studio-evidence-basis">
            <option value=""><?= $escape($t('Unbekannt / kein konkreter Beleg')) ?></option>
            <?php foreach ($view->evidence as $item): ?><option value="<?= $escape($item->getId()) ?>"><?= $escape($formatTime($item->getCreatedAt()).' · '.$item->getKind().' · '.substr($item->getId(), 0, 8)) ?></option><?php endforeach; ?>
          </select>
        </details>
        <?php if ($state->canConfirm && isset($reviewStageTarget)): ?>
          <label><?= $escape($t('stages.after_verdict')) ?>
            <select name="stage_target">
              <option value="0"><?= $escape($t('stages.no_enqueue')) ?></option>
              <?php for ($step = 1; $step <= 5; ++$step): ?>
                <option value="<?= $step ?>"<?= $step === $reviewStageTarget ? ' selected' : '' ?>><?= $escape($t('stages.'.$step)) ?></option>
              <?php endfor; ?>
            </select>
          </label>
        <?php elseif ($state->canConfirm && ($worklistAvailable ?? false)): ?>
          <input type="hidden" name="contact_board" value="0">
          <label><input type="checkbox" name="contact_board" value="1"<?= ($reviewContactBoard ?? false) ? ' checked' : '' ?>> <?= $escape($t('Den Fall bei Bestätigung für Kontakt vormerken')) ?></label>
        <?php endif; ?>
        <div class="studio-assessment-actions">
          <?php if ($state->canConfirm): ?><button class="studio-detail-button" type="submit" name="assessment" value="confirmed"><?= $escape($t('Verwundbar')) ?></button><?php endif; ?>
          <?php if ($state->canMarkFixed): ?><button class="studio-detail-button" type="submit" name="assessment" value="fixed"><?= $escape($t('Behoben')) ?></button><?php endif; ?>
        </div>
      </form>
    <?php endif; ?>
  </section>
</aside>
