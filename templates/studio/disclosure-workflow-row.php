<?php

use App\Controller\OperatorBundleController;
use App\Service\DisclosurePilotSql;
use App\Service\DisclosureStageQueue;
use App\Service\DisclosureStageOverview;
use App\Service\OperatorBundleDecision;

$casePath = '/findings/'.rawurlencode($run['finding_id']);
$caseContacts = $casePath.'?tab=contacts';
$details = $run['details'];
$reason = $run['reason'];
$bundleHold = in_array($reason, OperatorBundleDecision::HOLDS, true);
$bundlePath = isset($details['operatorBundleProposal'])
    ? OperatorBundleController::PATH.rawurlencode($details['operatorBundleProposal']) : null;
$openBundle = $bundleHold && $bundlePath !== null;
$stateKey = $run['display_state'];
$stage = $run['stage'];
$selection = $run['finding_id'].':'.$run['revision'];
$label = $run['operatorName'] ?: $run['hostname'];
$minimum = $run['state'] === 'done' ? $stage + 1 : $stage;
$actions = $run['is_current'] ? DisclosureStageQueue::actions($run) : [];
$preview = $run['draft'];
if ($reason === 'gmail_ready' && $preview === null) $actions = array_diff($actions, ['gmail']);
$bulk = array_intersect($actions, $segment === 'gmail' ? ['gmail'] : ['advance', 'hold', 'defer']);
$roundPath = isset($details['round']) ? $casePath.'/report-rounds?'.http_build_query(['round'=>$details['round'], 'return'=>$back], '', '&', PHP_QUERY_RFC3986) : null;
$draftPath = isset($details['writer']) && $roundPath && $stage >= 3 && ($details['output'] ?? null) === 'email'
    ? $casePath.'/prepare-email?'.http_build_query(['round'=>$details['round'], 'job'=>$details['writer'], 'return'=>$back], '', '&', PHP_QUERY_RFC3986) : null;
$sqlChecks = $details['sqlChecks'] ?? [];
$failedSql = array_keys(array_filter($sqlChecks, static fn (array $check): bool => $check['evidence'] === []));
$resolvePath = ($openBundle ? $bundlePath : null) ?? DisclosureStageQueue::reasonLink($reason) ?? match ($reason) {
    DisclosurePilotSql::NO_EVIDENCE => '/findings/'.rawurlencode($failedSql[0] ?? $run['finding_id']),
    DisclosureStageQueue::SQL_SIGNAL_UNREVIEWED => '/findings/'.rawurlencode($details['sqlReviewFinding'] ?? $run['finding_id']),
    'contact_decision', 'bundle_contact', 'research_uncertain' => $caseContacts,
    'research_budget', 'budget_pending' => '/settings/ai/workflow-rules',
    'draft_sent', 'draft_removed' => '/ai/gmail-follow-up',
    'review_decision', 'review_unresolved', 'review_failed', 'writer_failed', 'form_only', 'form_length' => $roundPath,
    'gmail_connection', 'gmail_rejected', 'gmail_unverified' => ($draftPath ?? $casePath.'/prepare-email?return='.rawurlencode($back)).'#email-gmail-title',
    'duplicate', 'legacy_protected', 'operator_contacted' => $casePath.'?tab=disclosure',
    default => $run['state'] === 'blocked' ? $casePath : null,
};
$tone = match ($stateKey) {
    'running' => 'info',
    'blocked' => 'err',
    'waiting', 'budget' => 'warn',
    'done' => $stage === 5 ? 'ok' : 'neutral',
    default => 'neutral',
};
$actionText = match (true) {
    $reason === 'gmail_ready' => $preview ? 'workflow.next_gmail' : 'workflow.preview_stale',
    $reason === 'external_fix_open' && $stage === 5 => 'workflow.next_external_audit',
    $reason === 'deferred' => 'workflow.next_resume',
    $reason === 'form_only' => 'stages.form_text',
    in_array($reason, ['review_decision', 'review_unresolved'], true) => 'workflow.next_revise',
    in_array($reason, ['draft_removed', 'draft_sent'], true) => 'workflow.next_followup',
    $bundleHold => 'operator_bundle.title',
    $run['canChoose'] => 'workflow.next_contact',
    $stage === 5 && $run['state'] === 'running' => 'workflow.next_gmail_worker',
    $run['state'] === 'running' => 'workflow.next_worker',
    $run['state'] === 'done' && $stage < 5 => 'workflow.next_checkpoint',
    $run['state'] === 'done' => 'workflow.next_followup',
    $run['state'] === 'blocked' => 'workflow.next_resolve',
    default => 'workflow.next_continue',
};
$links = [
    'bundle' => [$openBundle || $segment === 'decision' ? $bundlePath : null, 'operator_bundle.title'],
    'resolve' => [$openBundle ? null : $resolvePath, $run['state'] === 'blocked' ? 'workflow.resolve' : 'workflow.details'],
    'draft' => [$segment !== 'filed' ? $draftPath : null, 'workflow.open_draft'],
    'filed' => [$stage === 5 && $segment === 'filed' ? $casePath.'?tab=disclosure#gmail-tracking' : null, 'Meldung öffnen'],
    'round' => [$roundPath, ($details['output'] ?? null) === 'form_text' ? 'stages.form_text' : 'workflow.compare_drafts'],
    'case' => [$casePath, 'Fall öffnen'],
];
$primary = match (true) {
    $openBundle => 'bundle',
    $run['state'] === 'blocked' && $resolvePath !== null => 'resolve',
    $run['canChoose'] => 'evidence',
    $links['draft'][0] !== null => 'draft',
    $links['filed'][0] !== null => 'filed',
    $roundPath !== null => 'round',
    default => 'case',
};
[$primaryPath, $primaryLabel] = $links[$primary] ?? [null, null];
unset($links[$primary]);
$hunter = $run['hunterCredits'];
?>
<article class="workflow-row" tabindex="0" data-workflow-row id="run-<?= $escape($run['id']) ?>" aria-labelledby="label-<?= $escape($run['id']) ?> status-<?= $escape($run['id']) ?>">
  <div class="workflow-row-head">
    <div class="workflow-case-cell">
      <?php if ($bulk): ?>
        <input type="checkbox" name="selection[]" form="workflow-batch" value="<?= $escape($selection) ?>"
          data-workflow-select data-actions="<?= $escape(implode(' ', $bulk)) ?>" data-min-target="<?= $minimum ?>"
          aria-label="<?= $escape($t('workflow.select', ['name'=>$label])) ?>">
      <?php endif; ?>
      <div>
        <h2 id="label-<?= $escape($run['id']) ?>" class="<?= $run['operatorName'] ? 'workflow-operator' : 'lbb-visually-hidden' ?>"><?= $escape($label) ?></h2>
        <ul class="workflow-cases" role="list" aria-label="<?= $escape($t('workflow.cases')) ?>">
          <?php foreach ($run['cases'] as $case): ?>
            <li><?php if ($case === null): ?><?= $escape($t('workflow.removed_case')) ?><?php else: ?>
              <?php
              $title = $case['title'] && $case['title'] !== 'unclassified' ? $case['title'] : $case['hostname'];
              $endpoint = parse_url($case['url'] ?? '', PHP_URL_PATH);
              ?>
              <a class="workflow-case-link" href="/findings/<?= rawurlencode($case['id']) ?>">
                <span class="workflow-case-domain"><?= $escape($case['hostname']) ?></span>
                <?php if ($endpoint !== false): ?><span class="workflow-case-path"><?= $escape($endpoint === null || $endpoint === '' ? '/' : $endpoint) ?></span><?php endif; ?>
                <?php if ($title !== $case['hostname']): ?><span class="workflow-case-title"><?= $escape($title) ?></span><?php endif; ?>
              </a>
              <?php foreach ($case['types'] ?? [] as $caseType): ?>
                <span class="workflow-case-type"><?= $escape($t(DisclosureStageOverview::typeLabel($caseType))) ?></span>
              <?php endforeach; ?>
            <?php endif; ?></li>
          <?php endforeach; ?>
        </ul>
      </div>
    </div>
    <div class="workflow-state-cell">
      <span id="status-<?= $escape($run['id']) ?>" class="workflow-signal" data-tone="<?= $tone ?>"><?= $escape($t('workflow.state_'.($segment === 'filed' && $stateKey === 'done' ? 'filed' : $stateKey))) ?></span>
      <p class="workflow-next"><span class="lbb-visually-hidden"><?= $escape($t('workflow.next')) ?> </span><?= $escape($t($actionText)) ?></p>
      <?php if ($reason && !in_array($reason, ['gmail_ready', 'deferred'], true)): ?>
        <p class="workflow-reason">
          <?= $escape($t('stages.'.$reason)) ?>
          <?php if ((isset(DisclosureStageQueue::PILOT_RETRY_STAGES[$reason]) || $reason === 'review_failed') && ($error = \App\Service\ContactResearchError::safe($details['error'] ?? null))): ?>
            · <?= $escape(\App\Service\ContactResearchError::translate($t, $error)) ?>
          <?php endif; ?>
        </p>
      <?php endif; ?>
      <?php if (isset($details['replaceOf']) && !isset($details['gmailDispatch']) && in_array($stateKey, ['waiting', 'blocked', 'deferred', 'budget'], true)): ?>
        <p class="workflow-reason"><?= $escape($t('workflow.replacement_pending')) ?></p>
      <?php endif; ?>
    </div>
  </div>
  <?php if ($preview): ?>
    <dl class="workflow-mail-preview" data-workflow-preview>
      <div><dt><?= $escape($t('workflow.subject')) ?></dt><dd><?= $escape($preview['subject']) ?></dd></div>
      <div><dt><?= $escape($t('workflow.recipient')) ?></dt><dd><?= $escape($preview['recipient']) ?></dd></div>
      <div><dt><?= $escape($t('workflow.language')) ?></dt><dd><?= $escape(strtoupper($preview['language'])) ?></dd></div>
      <div><dt><?= $escape($t('workflow.verdict')) ?></dt><dd><span class="workflow-signal" data-tone="ok"><?= $escape($t('workflow.approved')) ?></span></dd></div>
    </dl>
  <?php endif; ?>
  <div class="workflow-row-tools">
    <?php if ($primary === 'evidence'): ?>
      <?php $evidenceIsPrimary = true; require __DIR__.'/disclosure-workflow-evidence.php'; ?>
    <?php else: ?>
      <a class="lbb-btn lbb-btn--primary" href="<?= $escape($primaryPath) ?>" data-workflow-open><?= $escape($t($primaryLabel)) ?></a>
    <?php endif; ?>
    <details class="workflow-disclosure workflow-more">
      <summary class="workflow-disclosure-toggle"><?= $workflowIcon('chev-down') ?><?= $escape($t('Weitere')) ?></summary>
      <div class="workflow-more-content workflow-panel">
        <?php foreach ($links as [$href, $text]): ?>
          <?php if ($href !== null && $href !== $primaryPath): ?>
            <a class="lbb-btn" href="<?= $escape($href) ?>"><?= $escape($t($text)) ?></a>
          <?php endif; ?>
        <?php endforeach; ?>
        <?php if ($run['canChoose'] && $primary !== 'evidence'): ?>
          <?php $evidenceIsPrimary = false; require __DIR__.'/disclosure-workflow-evidence.php'; ?>
        <?php endif; ?>
        <details class="workflow-disclosure">
          <summary class="workflow-disclosure-toggle"><?= $workflowIcon('chev-down') ?><?= $escape($t('workflow.run_details')) ?></summary>
          <div class="workflow-panel">
            <dl class="workflow-facts">
              <div><dt><?= $escape($t('workflow.current_stage')) ?></dt><dd><?= $escape($t('stages.'.$stage)) ?></dd></div>
              <div><dt><?= $escape($t('stages.target')) ?></dt><dd><?= $escape($t('stages.'.$run['target'])) ?></dd></div>
              <?php if ($hunter && ($hunter['used'] > 0 || $hunter['unknown'])): ?>
                <div><dt>Hunter</dt><dd><?= $escape($t($hunter['unknown'] ? 'workflow.unknown_credits' : 'workflow.credits', ['credits'=>$formatNumber($hunter['used'], 3)])) ?></dd></div>
              <?php endif; ?>
              <?php if (!empty($details['pilotSql'])): ?>
                <div><dt><?= $escape($t('workflow.sql_check')) ?></dt><dd><?php
                  if ($failedSql) {
                      echo $escape($t('workflow.sql_check_failed'));
                  } elseif ($sqlChecks && count($sqlChecks) === count($run['cases'])) {
                      echo $escape($t('workflow.sql_check_passed'));
                  } else {
                      echo $escape($t('workflow.sql_check_pending'));
                  }
                ?></dd></div>
              <?php endif; ?>
            </dl>
            <?php if ($reason === 'review_decision'): ?>
              <?php foreach ($details['lint'] ?? [] as $hit): ?>
                <p class="workflow-reason"><strong><?= $escape($hit['rule']) ?></strong> <?= $escape($hit['summary']) ?>
                  <?php if ($hit['quote'] !== ''): ?><q><?= $escape($hit['quote']) ?></q><?php endif; ?>
                </p>
              <?php endforeach; ?>
            <?php endif; ?>
            <?php if (!empty($details['sameFamily'])): ?><p class="workflow-reason"><?= $escape($t('stages.same_family')) ?></p><?php endif; ?>
            <?php if (!empty($details['contactChoice'])): ?>
              <?php $contactChoice = $details['contactChoice']; $contactChoiceRevision = $run['contactChoiceRevision']; ?>
              <?php require __DIR__.'/contact-choice.php'; ?>
              <p><a href="<?= $escape($caseContacts.'#route-channel') ?>"><?= $escape($t('contact_choice.edit')) ?></a></p>
            <?php endif; ?>
          </div>
        </details>
        <details class="workflow-disclosure">
          <summary class="workflow-disclosure-toggle"><?= $workflowIcon('chev-down') ?><?= $escape($t('workflow.history')) ?></summary>
          <ol class="workflow-history workflow-panel" role="list">
            <?php foreach (array_reverse($run['history']) as $event): ?>
              <?php $eventTime = new DateTimeImmutable('@'.$event['at']); ?>
              <li>
                <time datetime="<?= $escape($eventTime->format(DATE_ATOM)) ?>"><?= $escape($formatTime($eventTime)) ?></time>
                <span><?= $escape($t('stages.'.$event['stage'])) ?></span>
                <span><?= $escape($t('stages.'.($event['reason'] ?? $event['state']))) ?></span>
              </li>
            <?php endforeach; ?>
          </ol>
        </details>
        <?php if ($run['cost_breakdown'] || $run['incomplete_cost']): ?>
          <details class="workflow-disclosure">
            <summary class="workflow-disclosure-toggle"><?= $workflowIcon('chev-down') ?><?= $escape($t('costs.breakdown')) ?></summary>
            <div class="workflow-panel">
              <?php if ($run['cost_breakdown']): ?>
                <?php $groups = $run['cost_breakdown']['groups']; $unassigned = $run['cost_breakdown']['unassigned']; require __DIR__.'/workflow-cost-groups.php'; ?>
              <?php endif; ?>
              <?php if ($run['incomplete_cost']): ?>
                <p class="workflow-hint"><a href="<?= \App\Service\WorkflowCosts::PATH ?>#costs-all"><?= $escape($t('costs.see_unassigned')) ?></a></p>
              <?php endif; ?>
            </div>
          </details>
        <?php endif; ?>
      </div>
      <?php if (array_diff($actions, ['gmail'])): ?>
        <form method="post" class="workflow-actions workflow-panel" action="/stages/advance" aria-label="<?= $escape($t('workflow.actions')) ?>">
          <?php $fields($selection); ?>
          <?php if (in_array('advance', $actions, true)): ?>
            <?php $targets($minimum, max($minimum, $run['target'])); ?>
          <?php endif; ?>
          <div class="lbb-form-actions">
            <?php if (in_array('advance', $actions, true)): ?>
              <button type="submit" class="lbb-btn lbb-btn--primary"><?= $escape($t('stages.advance')) ?></button>
            <?php endif; ?>
            <?php foreach (['hold'=>'stages.hold', 'defer'=>'workflow.defer', 'resume'=>'workflow.resume'] as $action => $text): ?>
              <?php if (in_array($action, $actions, true)): ?>
                <button type="submit" formaction="/stages/<?= $action ?>" class="lbb-btn" formnovalidate><?= $escape($t($text)) ?></button>
              <?php endif; ?>
            <?php endforeach; ?>
          </div>
        </form>
      <?php endif; ?>
    </details>
  </div>
</article>
