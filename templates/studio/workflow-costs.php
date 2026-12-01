<?php

use App\Service\{DisclosureStageOverview, WorkflowCosts};

$activeWorkspace = 'ai';
$workspaceSection = 'costs';
$shellClass = 'ai-shell';
$pageTitle = $t('costs.title').' · '.\App\AppInfo::NAME;
$windows = ['day'=>'costs.day', 'week'=>'costs.week', 'all'=>'costs.all'];
$selectedWindow = $request->query->all()['period'] ?? null;
if (!in_array($selectedWindow, array_keys($windows), true)) $selectedWindow = 'day';
$money = static fn (?int $amount): string => $amount === null ? '—' : $formatUsd($amount);
ob_start();
?>
<link rel="stylesheet" href="/css/ai-settings.css?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/css/ai-settings.css'), 0, 16) ?>">
<link rel="stylesheet" href="/css/workflow-costs.css?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/css/workflow-costs.css'), 0, 16) ?>">
<?php
$pageHead = ob_get_clean();
ob_start();
?>
<main id="main" tabindex="-1" class="ai-main">
  <div class="ai-content ai-workspace">
    <header class="lbb-pagehead">
      <h1><?= $escape($t('costs.title')) ?></h1>
      <div class="lbb-pagehead-actions"><a class="lbb-btn" href="<?= DisclosureStageOverview::PATH ?>"><?= $escape($t('workflow.title')) ?></a></div>
    </header>
    <?php if ($report === null): ?>
      <p class="lbb-note"><?= $escape($t('costs.unavailable')) ?></p>
    <?php else: ?>
      <section class="ai-card" aria-labelledby="costs-summary">
        <h2 id="costs-summary"><?= $escape($t('costs.summary')) ?></h2>
        <div class="cost-table">
          <table>
            <thead><tr>
              <th scope="col"><?= $escape($t('costs.period')) ?></th>
              <?php foreach (['charged','reserved','comparison','drafts','per_draft'] as $column): ?>
                <th scope="col" class="cost-amount"><?= $escape($t('costs.'.$column)) ?></th>
              <?php endforeach; ?>
            </tr></thead>
            <tbody>
              <?php foreach ($windows as $key => $label): $period = $report['periods'][$key]; ?>
                <tr>
                  <th scope="row"><a href="?period=<?= $key ?>#costs-<?= $key ?>"><?= $escape($t($label)) ?></a></th>
                  <?php foreach (['charged','reserved','comparison'] as $column): ?>
                    <td class="cost-amount"><?= $escape($money($period['totals'][$column])) ?></td>
                  <?php endforeach; ?>
                  <td class="cost-amount"><?= $escape($formatNumber($period['drafts'])) ?></td>
                  <td class="cost-amount"><?= $escape($money($period['cost_per_draft'])) ?></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
        <p class="ai-hint"><?= $escape($t('costs.per_draft_definition')) ?></p>
      </section>
      <section class="ai-card" aria-labelledby="costs-breakdown">
        <h2 id="costs-breakdown"><?= $escape($t('costs.breakdown')) ?></h2>
        <p class="ai-hint"><?= $escape($t('costs.unassigned_explained')) ?></p>
        <?php foreach ($windows as $key => $label): $period = $report['periods'][$key]; ?>
          <details class="ai-example"<?= $key === $selectedWindow ? ' open' : '' ?>>
            <summary id="costs-<?= $key ?>"><?= $escape($t($label)) ?></summary>
            <div>
              <?php if ($period['groups']): ?>
                <?php $groups = $period['groups']; $unassigned = $period['unassigned']; require __DIR__.'/workflow-cost-groups.php'; ?>
                <?php if ($period['undated']['charged'] || $period['undated']['reserved'] !== null || $period['undated']['comparison'] !== null): ?>
                  <div class="cost-line cost-purpose"><span><?= $escape($t('costs.undated')) ?></span><?php $costAmounts($period['undated']); ?></div>
                <?php endif; ?>
              <?php else: ?>
                <p class="ai-hint"><?= $escape($t('costs.empty')) ?></p>
              <?php endif; ?>
            </div>
          </details>
        <?php endforeach; ?>
        <?php if ($report['commandcode'] !== null && ($report['commandcode']['charged'] || $report['commandcode']['reserved'] !== null)): ?>
          <div class="cost-line cost-unassigned">
            <strong><?= $escape($t('costs.commandcode_unassigned')) ?></strong>
            <span class="cost-amount">
              <?= $escape($formatUsd((int) $report['commandcode']['charged'])) ?>
              <?php if ($report['commandcode']['reserved'] !== null): ?>
                <small><?= $escape($t('workflow.reserved_cost', ['amount'=>$formatUsd((int) $report['commandcode']['reserved'])])) ?></small>
              <?php endif; ?>
            </span>
          </div>
          <p class="ai-hint"><?= $escape($t('costs.commandcode_explained')) ?></p>
        <?php endif; ?>
      </section>
      <section class="ai-card" aria-labelledby="costs-top">
        <h2 id="costs-top"><?= $escape($t('costs.top')) ?></h2>
        <?php if ($report['top']): ?>
          <div class="cost-table"><table>
            <thead><tr><th scope="col"><?= $escape($t('workflow.run')) ?></th><th scope="col" class="cost-amount"><?= $escape($t('costs.charged')) ?></th></tr></thead>
            <tbody>
              <?php foreach ($report['top'] as $ranked): $id = rawurlencode($ranked['id']); ?>
                <tr>
                  <th scope="row"><a href="<?= DisclosureStageOverview::PATH ?>?run=<?= $id ?>#run-<?= $id ?>"><?= $escape($ranked['hostname']) ?></a></th>
                  <td class="cost-amount"><?= $escape($formatUsd($ranked['charged'])) ?></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table></div>
        <?php else: ?>
          <p class="ai-hint"><?= $escape($t('costs.empty')) ?></p>
        <?php endif; ?>
      </section>
    <?php endif; ?>
  </div>
</main>
<?php
$pageContent = ob_get_clean();
require __DIR__.'/layout.php';
