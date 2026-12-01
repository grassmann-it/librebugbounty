<?php
use App\Service\FindingAnalysis;

$analysisForm = static function (string $action) use ($finding, $returnField, $csrfField, $escape, $findingAnalysis): void { ?>
  <?= $csrfField('finding_analysis_'.$finding->getId()) ?>
  <?= $returnField ?>
  <input type="hidden" name="revision" value="<?= $escape($findingAnalysis['revision']) ?>">
  <input type="hidden" name="action" value="<?= $escape($action) ?>">
<?php };
$analysisOptions = [
    'finding_type' => FindingAnalysis::TYPES,
    'status' => FindingAnalysis::STATUSES,
    'evidence' => array_combine($findingAnalysis['evidenceChoices'], $findingAnalysis['evidenceChoices']),
];
$analysisLimits = ['feature' => 80, 'endpoint' => 773, 'parameter' => 4000, 'impact' => 320, 'fix' => 320];
?>
<section class="studio-work-card" id="befundanalyse" aria-labelledby="finding-analysis-title">
  <h2 id="finding-analysis-title"><?= $escape($t('Befundanalyse')) ?></h2>
  <dl class="studio-record-data">
    <?php foreach (FindingAnalysis::LABELS as $key => $label):
        $field = $findingAnalysis['fields'][$key];
        $value = $field['value'];
        $override = $findingAnalysis['corrections'][$key] ?? '';
        $display = match (true) {
            $value === null => $t($key === 'status' ? 'Offen' : 'Unbekannt'),
            $key === 'parameter' => implode(', ', $value),
            $key === 'evidence', $key === 'endpoint' => $value,
            isset($analysisOptions[$key]) => $t($analysisOptions[$key][$value]),
            $field['source'] === 'Manuelle Korrektur' => $value,
            default => $t($value),
        };
    ?>
      <dt><?= $escape($t($label)) ?></dt>
      <dd>
        <?php if (in_array($key, ['endpoint', 'parameter', 'evidence'], true) && $value !== null): ?>
          <code><?= $escape($display) ?></code>
        <?php elseif ($key === 'status' && $value !== null): ?>
          <span class="studio-status" data-tone="<?= $value === 'confirmed' ? 'info' : ($value === 'suspected' ? 'warning' : 'neutral') ?>"><?= $escape($display) ?></span>
        <?php else: ?>
          <?= $escape($display) ?>
        <?php endif; ?>
        <?php if ($key === 'fix' && $findingAnalysis['fixLink'] !== null): ?>
          <a href="<?= $escape($findingAnalysis['fixLink']) ?>" rel="noreferrer"><?= $escape($t('OWASP-Referenz')) ?></a>
        <?php endif; ?>
        <p class="studio-detail-hint"><?= $escape($t('Herkunft {source} · Konfidenz {confidence}', [
            'source' => $t($field['source'] ?? 'Unbekannt'),
            'confidence' => $t($field['confidence'] ?? 'Unbekannt'),
        ])) ?></p>
        <?php if ($key !== 'evidence' || $analysisOptions['evidence'] !== []): ?>
          <details class="studio-detail-fold">
            <summary><?= $escape($t('{field} korrigieren', ['field' => $t($label)])) ?></summary>
            <form method="post" action="<?= $escape($findingPath) ?>/analysis">
              <?php $analysisForm('correct'); ?>
              <input type="hidden" name="field" value="<?= $escape($key) ?>">
              <label for="analysis-<?= $escape($key) ?>"><?= $escape($t($label)) ?></label>
              <?php if (isset($analysisOptions[$key])): ?>
                <select id="analysis-<?= $escape($key) ?>" name="value">
                  <option value=""><?= $escape($t('Automatische Analyse verwenden')) ?></option>
                  <?php foreach ($analysisOptions[$key] as $option => $optionLabel): ?>
                    <option value="<?= $escape($option) ?>"<?= $override === $option ? ' selected' : '' ?>><?= $escape($key === 'evidence' ? $optionLabel : $t($optionLabel)) ?></option>
                  <?php endforeach; ?>
                </select>
              <?php else: ?>
                <input id="analysis-<?= $escape($key) ?>" name="value" maxlength="<?= $analysisLimits[$key] ?>"
                  value="<?= $escape(is_array($override) ? implode(', ', $override) : $override) ?>"
                  placeholder="<?= $escape($t('Automatische Analyse verwenden')) ?>">
                <?php if ($key === 'parameter'): ?><small><?= $escape($t('Mehrere Namen mit Kommas trennen.')) ?></small><?php endif; ?>
              <?php endif; ?>
              <button class="studio-detail-button" type="submit"><?= $escape($t('Korrektur speichern')) ?></button>
            </form>
          </details>
        <?php endif; ?>
      </dd>
    <?php endforeach; ?>
  </dl>

  <?php $analysisReturn = $returnField; require __DIR__.'/finding-analysis-proposals.php'; ?>
  <?php if ($findingAnalysis['proposals'] !== null && !$hasAiProposals): ?>
    <p class="studio-detail-hint"><?= $escape($t('cribrum_ai.no_open_proposals')) ?></p>
  <?php endif; ?>
  <?php if ($findingAnalysisAiReady): ?>
    <p class="studio-detail-hint"><?= $escape($t('cribrum_ai.dispatch_notice')) ?></p>
    <form method="post" action="<?= $escape($findingPath) ?>/analysis">
      <?php $analysisForm('suggest'); ?>
      <button class="studio-detail-button" type="submit"><?= $escape($t('Cribrum-Auswertung starten')) ?></button>
    </form>
  <?php else: ?>
    <a href="/ai/models#role-cribrum"><?= $escape($t('Cribrum-Auswertung in Modelle & Routen')) ?></a>
  <?php endif; ?>
</section>
