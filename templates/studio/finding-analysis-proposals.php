<?php

use App\Service\FindingAnalysisOutput;

$proposals = $findingAnalysis['proposals'];
$hasAiProposals = $findingAnalysis['suggestion'] !== null || !empty($proposals['parameters']) || !empty($proposals['suspicions']);
if (!empty($errorLeadProposals)) require __DIR__.'/error-lead-proposals.php';
if (!$hasAiProposals) return;

$analysisDecision = static function (string $proposal) use ($finding, $findingAnalysis, $analysisReturn, $t, $escape, $csrfField): void { ?>
  <form method="post" action="/findings/<?= $escape($finding->getId()) ?>/analysis">
    <?= $csrfField('finding_analysis_'.$finding->getId()) ?>
    <?= $analysisReturn ?>
    <input type="hidden" name="revision" value="<?= $escape($findingAnalysis['revision']) ?>">
    <input type="hidden" name="proposal" value="<?= $escape($proposal) ?>">
    <button class="studio-detail-button" type="submit" name="action" value="accept-suggestion"><?= $escape($t('Annehmen')) ?></button>
    <button class="studio-detail-button" type="submit" name="action" value="reject-suggestion"><?= $escape($t('Verwerfen')) ?></button>
  </form>
<?php };
$analysisCompact ??= false;
if ($analysisCompact):
    $count = (int)($findingAnalysis['suggestion'] !== null) + (int)!empty($proposals['parameters']) + count($proposals['suspicions'] ?? []);
?>
<details class="review-detail-group" data-cribrum-ai-proposals>
  <summary><?= $escape($t('cribrum_ai.proposal_count', ['count'=>$count])) ?></summary>
<?php else: ?>
<section class="review-source-block" data-cribrum-ai-proposals aria-label="<?= $escape($t('KI-Vorschlag')) ?>">
<?php endif; ?>
  <?php if ($findingAnalysis['suggestion'] !== null): ?>
    <p><strong><?= $escape($t('KI-Vorschlag für die Funktion')) ?></strong> · <span lang="<?= $escape($findingAnalysis['suggestionLanguage']) ?>"><?= $escape($findingAnalysis['suggestion']) ?></span></p>
    <?php $analysisDecision('feature'); ?>
  <?php endif; ?>
  <?php if (!empty($proposals['parameters'])): ?>
    <p><strong><?= $escape($t('KI-Vorschlag')) ?> · <?= $escape($t('Parameternamen')) ?></strong> · <code><?= $escape(implode(', ', $proposals['parameters'])) ?></code></p>
    <?php $analysisDecision('parameters'); ?>
  <?php endif; ?>
  <?php foreach ($proposals['suspicions'] ?? [] as $index => $suspicion):
      $ref = $suspicion['evidenceRef'];
  ?>
    <div data-cribrum-ai-suspicion>
      <p><strong><?= $escape($t('KI-Vorschlag')) ?> · <?= $escape($t(FindingAnalysisOutput::TYPES[$suspicion['type']])) ?></strong></p>
      <p><?= $escape($t(FindingAnalysisOutput::RATIONALES[$suspicion['type']][$suspicion['rationale']])) ?></p>
      <p class="studio-detail-hint"><?= $escape($t('cribrum_ai.evidence_ref', [
          'representation' => FindingAnalysisOutput::evidenceLabel($ref, $t), 'start' => $ref['startByte'], 'end' => $ref['endByte'],
          'confidence' => $formatNumber(100 * $suspicion['confidence'], 0),
      ])) ?></p>
      <?php $analysisDecision((string)$index); ?>
    </div>
  <?php endforeach; ?>
<?php if ($analysisCompact): ?></details><?php else: ?></section><?php endif; ?>
