<?php

use App\Service\{DisclosureStageOverview as Workflow, WorkflowCosts};

$path = Workflow::PATH;
$activeWorkspace = 'ai';
$workspaceSection = 'workflow';
$shellClass = 'workflow-shell';
$pageTitle = $t('workflow.board').' · '.\App\AppInfo::NAME;
$workflowIcon = require __DIR__.'/partials/icon.php';
$costSort = match ($dir) {
    'asc' => ['ascending', '↑'],
    'desc' => ['descending', '↓'],
    default => ['none', '↕'],
};
$filtered = $tld !== '' || $type !== '' || $state !== '';
$historical = $runId !== null && isset($view['rows'][0]) && !$view['rows'][0]['is_current'];
$segments = array_combine(Workflow::SEGMENTS, array_map(static fn (string $key) => $t('workflow.segment_'.$key), Workflow::SEGMENTS));
$fields = static function (?string $selection = null) use ($escape, $stageToken, $back): void { ?>
  <input type="hidden" name="_token" value="<?= $escape($stageToken) ?>">
  <input type="hidden" name="_board" value="1">
  <input type="hidden" name="_return" value="<?= $escape($back) ?>">
  <?php if ($selection !== null): ?><input type="hidden" name="selection[]" value="<?= $escape($selection) ?>"><?php endif; ?>
<?php };
$targets = static function (int $minimum, ?int $selected = null) use ($t, $escape): void { ?>
  <label class="workflow-field"><?= $escape($t('stages.target')) ?>
    <select name="target" required>
      <?php if ($selected === null): ?><option value="" selected><?= $escape($t('workflow.choose_target')) ?></option><?php endif; ?>
      <?php for ($step = $minimum; $step <= 5; ++$step): ?>
        <option value="<?= $step ?>"<?= $step === $selected ? ' selected' : '' ?>><?= $escape($t('stages.'.$step)) ?></option>
      <?php endfor; ?>
    </select>
  </label>
<?php };
$filters = [
    'tld' => [$t('workflow.tld'), $tld, array_combine(Workflow::TLDS, array_map(static fn ($key) => $t('workflow.tld_'.$key), Workflow::TLDS))],
    'type' => [$t('workflow.type'), $type, array_combine($view['types'], array_map(static fn (string $key) => $t(Workflow::typeLabel($key)), $view['types']))],
    'state' => [$t('workflow.state'), $state, array_combine(Workflow::STATES, array_map(static fn ($key) => $t('workflow.state_'.$key), Workflow::STATES))],
];
ob_start();
?>
<link rel="stylesheet" href="/css/disclosure-workflow.css?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/css/disclosure-workflow.css'), 0, 16) ?>">
<link rel="stylesheet" href="/css/workflow-costs.css?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/css/workflow-costs.css'), 0, 16) ?>">
<script defer src="/js/disclosure-workflow.js?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/js/disclosure-workflow.js'), 0, 16) ?>"></script>
<?php
$pageHead = ob_get_clean();
ob_start();
?>
<main id="main" tabindex="-1" class="workflow-main" data-workflow data-limit="<?= $limit ?>">
  <div class="workflow-scroll" id="workflow-content">
    <div class="workflow-content">
      <header class="lbb-pagehead">
        <h1><?= $escape($t('workflow.board')) ?></h1>
        <div class="lbb-pagehead-actions">
          <?php if ($runId !== null): ?><a class="lbb-btn lbb-btn--ghost" href="<?= $escape($url($segment)) ?>"><?= $escape($t('workflow.title')) ?></a><?php endif; ?>
          <a class="lbb-btn lbb-btn--ghost" href="<?= WorkflowCosts::PATH ?>"><?= $workflowIcon('activity') ?><?= $escape($t('costs.title')) ?></a>
          <a class="lbb-btn lbb-btn--ghost" href="/settings/ai/workflow-rules"><?= $workflowIcon('settings') ?><?= $escape($t('Ablaufregeln')) ?></a>
        </div>
      </header>
      <?php if ($results): ?>
        <section class="lbb-note<?= in_array('failed', array_column($results, 'status'), true) ? ' lbb-note--warn' : '' ?>" id="workflow-results" tabindex="-1" aria-labelledby="workflow-results-heading">
          <h2 id="workflow-results-heading"><?= $escape($t('workflow.results')) ?></h2>
          <ul><?php foreach ($results as $result): ?>
            <li>
              <?php if ($result['status'] === 'failed'): ?><strong><?= $escape($t('workflow.action_failed')) ?></strong> <?php endif; ?>
              <?php if ($result['host']): ?><a href="/findings/<?= rawurlencode($result['id']) ?>"><?= $escape($result['host']) ?></a> · <?php endif; ?>
              <?= $escape($result['message']) ?>
            </li>
          <?php endforeach; ?></ul>
        </section>
      <?php endif; ?>
      <nav class="workflow-segments" aria-label="<?= $escape($t('workflow.segments')) ?>">
        <?php foreach ($segments as $key => $label): ?>
          <a class="workflow-metric" href="<?= $escape($url($key)) ?>" data-stage-segment="<?= $escape($key) ?>"<?= $segment === $key ? ' aria-current="page"' : '' ?>>
            <span class="workflow-metric-label"><?= $escape($label) ?></span>
            <strong data-stage-count><?= $escape($formatNumber($view['counts'][$key])) ?></strong>
          </a>
        <?php endforeach; ?>
      </nav>
      <?php if ($view['available']): ?>
        <form class="workflow-filters" method="get" action="<?= $path ?>">
          <input type="hidden" name="stage" value="<?= $escape($segment) ?>">
          <?php if ($dir !== null): ?>
            <input type="hidden" name="sort" value="cost">
            <input type="hidden" name="dir" value="<?= $escape($dir) ?>">
          <?php endif; ?>
          <?php foreach ($filters as $name => [$label, $value, $choices]): ?>
            <label class="workflow-field"><?= $escape($label) ?>
              <select name="<?= $escape($name) ?>">
                <option value=""><?= $escape($t('workflow.all')) ?></option>
                <?php foreach ($choices as $key => $text): ?>
                  <option value="<?= $escape($key) ?>"<?= $key === $value ? ' selected' : '' ?>><?= $escape($text) ?></option>
                <?php endforeach; ?>
              </select>
            </label>
          <?php endforeach; ?>
          <button type="submit" class="lbb-btn"><?= $escape($t('Anwenden')) ?></button>
          <?php if ($filtered): ?><a class="lbb-btn lbb-btn--ghost" href="<?= $path ?>?stage=<?= $escape($segment) ?>"><?= $escape($t('workflow.reset_filters')) ?></a><?php endif; ?>
        </form>
      <?php endif; ?>

      <?php if (!$view['rows']): ?>
        <section class="lbb-empty">
          <h2><?= $escape($t(!$view['available'] ? 'stages.unavailable' : ($filtered ? 'workflow.empty_filtered' : 'workflow.empty'))) ?></h2>
          <?php if ($view['available'] && !$filtered): ?>
            <p><?= $escape($t('workflow.empty_help')) ?></p>
            <a class="lbb-btn" href="/findings"><?= $escape($t('Zum Bestand')) ?></a>
          <?php endif; ?>
        </section>
      <?php else: ?>
        <section aria-label="<?= $escape($segments[$segment]) ?>" class="workflow-list">
          <?php if ($segment === 'gmail'): ?><p class="workflow-hint"><?= $escape($t('workflow.gmail_help')) ?></p><?php endif; ?>
          <?php if ($segment === 'draft'): ?>
            <div class="lbb-pagehead-actions">
              <button type="button" class="lbb-btn lbb-btn--small" disabled aria-describedby="workflow-proof-check-help"><?= $escape($t('KI-Beleg-Check')) ?></button>
              <a class="lbb-btn lbb-btn--small lbb-btn--ghost" href="/ai/models#role-cribrum"><?= $escape($t('Modelle & Routen')) ?></a>
            </div>
            <p id="workflow-proof-check-help" class="workflow-hint"><?= $escape($t('Der KI-Beleg-Check ist im Ablauf noch nicht verfügbar.')) ?></p>
          <?php endif; ?>
          <p class="workflow-shortcuts" data-workflow-shortcuts hidden><?= $workflowIcon('keyboard') ?><?= $escape($t('workflow.shortcuts')) ?></p>
          <table class="workflow-table">
            <thead>
              <tr>
                <th scope="col">
                  <div class="workflow-column-labels">
                    <span><?= $escape($t('workflow.case')) ?></span>
                    <span><?= $escape($t('workflow.state')) ?></span>
                  </div>
                </th>
                <th scope="col" class="workflow-cost" aria-sort="<?= $costSort[0] ?>">
                  <a href="<?= $escape($costSortUrl) ?>"><?= $escape($t('workflow.cost')) ?> <span aria-hidden="true"><?= $costSort[1] ?></span></a>
                </th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($view['rows'] as $run): ?>
                <tr>
                  <td>
                    <?php require __DIR__.'/disclosure-workflow-row.php'; ?>
                    <?php if (in_array($run['reason'], ['gmail_ready', 'external_fix_open'], true) && ($run['history'][array_key_last($run['history'])]['operation'] ?? null) === 'gmail_account_changed'): ?>
                      <p class="workflow-reason"><?= $escape($t('stages.gmail_account_changed')) ?></p>
                    <?php endif; ?>
                  </td>
                  <td class="workflow-cost" aria-labelledby="label-<?= $escape($run['id']) ?> cost-<?= $escape($run['id']) ?>">
                    <div id="cost-<?= $escape($run['id']) ?>">
                      <?= $escape($run['charged_cost'] === null ? $t('workflow.cost_unavailable') : $formatUsd($run['charged_cost'])) ?>
                      <?php if ($run['incomplete_cost']): ?>
                        <span aria-hidden="true">*</span><span class="lbb-visually-hidden"><?= $escape($t('workflow.incomplete_cost')) ?></span>
                      <?php endif; ?>
                      <?php if ($run['reserved_cost'] !== null): ?>
                        <small><?= $escape($t('workflow.reserved_cost', ['amount'=>$formatUsd($run['reserved_cost'])])) ?></small>
                      <?php endif; ?>
                    </div>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </section>
        <?php if ($view['pages'] > 1): ?>
          <nav class="lbb-pagehead-actions workflow-pagination" aria-label="<?= $escape($t('Ablauf-Seitennavigation')) ?>">
            <?php if ($view['page'] > 1): ?><a rel="prev" class="lbb-btn" href="<?= $escape($url($segment, $view['page'] - 1)) ?>"><?= $escape($t('Vorherige Seite')) ?></a><?php endif; ?>
            <span><?= $escape($t('Seite {page} von {pages}', ['page'=>$formatNumber($view['page']), 'pages'=>$formatNumber($view['pages'])])) ?></span>
            <?php if ($view['page'] < $view['pages']): ?><a rel="next" class="lbb-btn" href="<?= $escape($url($segment, $view['page'] + 1)) ?>"><?= $escape($t('Nächste Seite')) ?></a><?php endif; ?>
          </nav>
        <?php endif; ?>
      <?php endif; ?>
    </div>
  </div>
  <?php if ($view['rows'] && $segment !== 'filed' && !$historical): ?>
    <form class="workflow-bulkbar" id="workflow-batch" data-workflow-batch method="post" action="<?= $segment === 'gmail' ? '/gmail/batch' : '/stages/advance' ?>">
      <?php $fields(); ?>
      <div class="workflow-selection">
        <span data-workflow-count role="status" data-label="<?= $escape($t('workflow.selected')) ?>"
          data-unavailable-label="<?= $escape($t('Einige Aktionen sind für einen oder mehrere ausgewählte Fälle nicht verfügbar.')) ?>" hidden></span>
        <span data-workflow-limit role="status" hidden><?= $escape($t('workflow.limit', ['limit'=>$limit])) ?></span>
        <button type="button" class="lbb-btn lbb-btn--small lbb-btn--ghost" data-workflow-clear hidden><?= $escape($t('workflow.clear_selection')) ?></button>
      </div>
      <?php if ($segment === 'gmail'): ?>
        <?php if ($gmailAccount !== null): ?>
          <input type="hidden" name="expectedAccount" value="<?= $escape($gmailAccount) ?>">
          <span><?= $escape($t('workflow.gmail_account', ['account'=>$gmailAccount])) ?></span>
          <button type="submit" class="lbb-btn lbb-btn--primary" data-workflow-bulk="gmail"><?= $escape($t('workflow.gmail_submit')) ?></button>
        <?php else: ?>
          <span><?= $escape($t('stages.gmail_connection')) ?></span>
        <?php endif; ?>
      <?php else: ?>
        <button type="submit" class="lbb-btn lbb-btn--ghost" formaction="/stages/hold" data-workflow-bulk="hold" formnovalidate><?= $escape($t('stages.hold')) ?></button>
        <button type="submit" class="lbb-btn lbb-btn--ghost" formaction="/stages/defer" data-workflow-bulk="defer" formnovalidate><?= $escape($t('workflow.defer')) ?></button>
        <?php $targets(1); ?>
        <button type="submit" class="lbb-btn lbb-btn--primary" data-workflow-bulk="advance"><?= $escape($t('stages.advance')) ?></button>
      <?php endif; ?>
    </form>
  <?php endif; ?>
</main>
<?php
$pageContent = ob_get_clean();
require __DIR__.'/layout.php';
