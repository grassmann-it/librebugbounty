<?php

$pageTitle = $t('operator_bundle.title').' · '.\App\AppInfo::NAME;
$activeWorkspace = 'ai';
$workspaceSection = 'workflow';
$shellClass = 'workflow-shell';
$sources = [];
foreach ($proposal['input']['members'] ?? [] as $member) $sources += $member['evidence'];
$renderEvidence = static function (array $refs) use ($sources, $escape, $t): void {
    if (!$refs) {
        echo $escape($t('operator_bundle.none'));
        return;
    }
    ?>
    <ul class="workflow-evidence-sources">
      <?php foreach ($refs as $ref):
        $entry = $sources[$ref];
        $value = $entry['value'];
        if ($entry['kind'] === 'path') {
            $value = $value['path'].($value['parameters'] ? ' · '.implode(', ', $value['parameters']) : '');
        } elseif (is_array($value)) {
            $value = implode(' · ', $value);
        }
        ?>
        <li><?= $escape($t('operator_bundle.signal_'.$entry['kind'])) ?> · <?= $escape($value) ?>
          <?php if ($entry['source']): ?>
            · <a href="<?= $escape($entry['source']) ?>" rel="noreferrer"><?= $escape($entry['source']) ?></a>
          <?php endif; ?>
        </li>
      <?php endforeach; ?>
    </ul>
    <?php
};
$fields = static function () use ($escape, $token, $proposal): void { ?>
  <input type="hidden" name="_token" value="<?= $escape($token) ?>">
  <input type="hidden" name="revision" value="<?= $escape($proposal['revision']) ?>">
<?php };
$leadLabel = static fn (array $lead): string => $t('operator_bundle.lead', [
    'host'=>$lead['host'], 'language'=>$t('operator_bundle.language_'.$lead['language']),
]);
$leadOrder = array_flip(array_keys($leadOptions));
$selectedLeads = array_intersect_key($leadOptions, array_fill_keys($submittedMembers, true));
$visibleLead = reset($selectedLeads) ?: reset($leadOptions);
ob_start();
?>
<link rel="stylesheet" href="/css/disclosure-workflow.css?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/css/disclosure-workflow.css'), 0, 16) ?>">
<?php if ($leadOptions && $current !== null): ?>
<script defer src="/js/disclosure-stages.js?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/js/disclosure-stages.js'), 0, 16) ?>"></script>
<?php endif; ?>
<?php
$pageHead = ob_get_clean();
ob_start();
?>
<main id="main" tabindex="-1" class="workflow-main">
  <div class="workflow-scroll"><div class="workflow-content">
    <header class="lbb-pagehead">
      <h1><?= $escape($t('operator_bundle.title')) ?></h1>
      <a class="lbb-btn" href="<?= $escape($back) ?>"><?= $escape($t('workflow.segment_decision')) ?></a>
    </header>
    <?php if ($error !== null): ?>
      <p class="lbb-note" role="alert"><?= $escape($t('operator_bundle.error_'.$error)) ?></p>
    <?php endif; ?>
    <?php if ($proposal === null): ?>
      <p class="lbb-note"><?= $escape($t('operator_bundle.not_found')) ?></p>
    <?php else: ?>
      <?php if ($proposal['status'] === 'superseded' || ($active && $current === null)): ?>
        <p class="lbb-note"><?= $escape($t('operator_bundle.error_changed')) ?></p>
      <?php else: ?>
        <?php if ($proposal['decision'] !== null): ?>
          <p class="lbb-note" role="status"><?= $escape($t('operator_bundle.saved_'.$proposal['decision'])) ?></p>
        <?php endif; ?>
        <?php if ($active && $proposal['assessment_issue'] !== null): ?>
          <p class="lbb-note" role="status"><?= $escape($t('operator_bundle.issue_'.$proposal['assessment_issue'])) ?></p>
        <?php endif; ?>
        <?php if ($current !== null && !$current['ready']): ?>
          <p class="lbb-note" role="status"><?= $escape($t('operator_bundle.error_research_pending')) ?></p>
        <?php elseif ($proposal['status'] === 'pending' && $proposal['assessment_issue'] === null): ?>
          <p class="lbb-note" role="status"><?= $escape($t('operator_bundle.assessment_pending')) ?></p>
        <?php endif; ?>
      <?php endif; ?>
      <?php if ($current !== null): ?>
        <form method="post" action="<?= $escape($path) ?>" id="operator-bundle-apply"><?php $fields(); ?></form>
        <form method="post" action="<?= $escape($path) ?>" id="operator-bundle-other"><?php $fields(); ?></form>
      <?php endif; ?>
      <?php if ($visibleLead): ?>
        <p class="lbb-note" data-operator-bundle-lead aria-live="polite"
           data-default="<?= $escape($t('operator_bundle.lead_all', ['lead'=>$leadLabel(reset($leadOptions))])) ?>"><?= $escape($proposal['decision'] === 'bundle' || $selectedLeads ? $leadLabel($visibleLead) : $t('operator_bundle.lead_all', ['lead'=>$leadLabel($visibleLead)])) ?></p>
      <?php endif; ?>
      <div class="workflow-list">
        <?php foreach ($proposal['input']['members'] as $member):
          $assessment = isset($member['runId']) ? ($proposal['members'][$member['runId']] ?? null) : null;
          if ($assessment === null) continue;
          $counter = array_values(array_unique([...$member['counterEvidence'], ...($assessment['assessment']['counterEvidenceIds'] ?? [])]));
          ?>
          <article class="workflow-row">
            <header class="workflow-row-head">
              <h2><a href="/findings/<?= rawurlencode($member['findingId']) ?>"><?= $escape($member['host']) ?></a></h2>
              <span class="lbb-badge lbb-badge--outline"><?= $escape($t('operator_bundle.verdict_'.($assessment['verdict'] ?? 'none'))) ?></span>
            </header>
            <?php if ((!empty($current['ready']) && count($proposal['members']) >= 2) || ($error !== null && in_array($member['runId'], $submittedMembers, true))): ?>
              <label><input type="checkbox" name="members[]" value="<?= $escape($member['runId']) ?>" form="operator-bundle-apply"
                <?= in_array($member['runId'], $submittedMembers, true) ? 'checked' : '' ?><?= empty($current['ready']) ? ' disabled' : '' ?>
                <?php if (isset($leadOrder[$member['runId']])): ?>data-lead-order="<?= $leadOrder[$member['runId']] ?>" data-lead-label="<?= $escape($leadLabel($leadOptions[$member['runId']])) ?>"<?php endif; ?>>
                <?= $escape($t('operator_bundle.include').' · '.$member['host']) ?></label>
            <?php elseif ($proposal['decision'] === 'bundle'): ?>
              <p class="workflow-reason"><?= $escape($t($assessment['selected'] ? 'operator_bundle.included' : 'operator_bundle.excluded')) ?></p>
            <?php endif; ?>
            <?php if ($assessment['assessment'] !== null): ?>
              <p class="workflow-reason"><?= $escape($assessment['assessment']['rationale']) ?></p>
            <?php endif; ?>
            <dl class="workflow-preview">
              <div><dt><?= $escape($t('operator_bundle.sources')) ?></dt><dd><?php $renderEvidence(array_keys($member['evidence'])); ?></dd></div>
              <?php if (!empty($assessment['assessment']['evidenceIds'])): ?>
                <div><dt><?= $escape($t('operator_bundle.model_evidence')) ?></dt><dd><?php $renderEvidence($assessment['assessment']['evidenceIds']); ?></dd></div>
              <?php endif; ?>
              <div><dt><?= $escape($t('operator_bundle.counter_evidence')) ?></dt><dd><?php $renderEvidence($counter); ?></dd></div>
            </dl>
          </article>
        <?php endforeach; ?>
      </div>
      <?php if ($current !== null): ?>
        <p class="workflow-row-tools">
          <?php if ($current['ready']): ?>
            <?php if (count($proposal['members']) >= 2): ?>
              <button type="submit" name="decision" value="bundle" class="lbb-btn lbb-btn--primary" form="operator-bundle-apply"><?= $escape($t('operator_bundle.bundle')) ?></button>
            <?php endif; ?>
          <?php endif; ?>
          <button type="submit" name="decision" value="separate" class="lbb-btn" form="operator-bundle-other"><?= $escape($t('operator_bundle.separate')) ?></button>
          <?php if ($proposal['decision'] !== 'defer'): ?>
            <button type="submit" name="decision" value="defer" class="lbb-btn" form="operator-bundle-other"><?= $escape($t('operator_bundle.defer')) ?></button>
          <?php endif; ?>
        </p>
      <?php endif; ?>
    <?php endif; ?>
  </div></div>
</main>
<?php
$pageContent = ob_get_clean();
require __DIR__.'/layout.php';
