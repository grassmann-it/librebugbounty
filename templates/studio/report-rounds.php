<?php
use App\Service\ReportRoundCatalog;
use App\Service\ReportRoundBillingIssue;
use App\Service\ReportRoundService;
use Symfony\Component\Uid\Uuid;

$escape = static fn ($value) => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$tr = static fn (string $de, string $en) => $locale === 'de' ? $de : $en;
$workflowReturn ??= null;
$editLabels = ['subject'=>$tr('Betreff','Subject'),'opening'=>$tr('Einleitung','Opening'),'closing'=>$tr('Schluss','Closing')];
$money = static fn ($n) => $n === null ? $tr('unbekannt', 'unknown') : number_format($n / 1000000, 6, '.', '').' USD';
$modelCost = static fn (array $profile) => match ($profile['availability'] ?? 'ready') {
    'missing_price' => $t('Tarif fehlt'), 'over_budget' => $t('Budget zu niedrig'),
    'disabled' => $tr('Zugang prüfen', 'Check connection'), default => $profile['connection']['billing'] === 'subscription' ? $tr('Im Abo enthalten', 'Included in plan') : $money($profile['estimate']),
};
$showBillingIssues = static function (string $role) use ($profiles, $t, $escape): void {
    $billingIssues = [];
    foreach ($profiles[$role] ?? [] as $profile) {
        $issue = ReportRoundBillingIssue::noticeFor($profile['availability'], $profile, $role);
        if ($issue) $billingIssues[] = $issue;
    }
    require __DIR__.'/report-billing-issues.php';
};
$readyRoles = array_keys(array_filter($profiles, static fn (array $choices): bool => in_array(true, array_column($choices, 'ready'), true)));
$title = $tr('KI-Berichtsrunden', 'AI report rounds');
$hidden = static function (array $fields) use ($escape, $token, $catalogHash): void {
    foreach (['_token' => $token, 'catalog' => $catalogHash] + $fields as $name => $value) {
        ?><input type="hidden" name="<?= $escape($name) ?>" value="<?= $escape($value) ?>"><?php
    }
};
$select = static function (string $name, string $role, string $selected = '', bool $optional = false) use ($profiles, $escape, $tr, $modelCost): void {
    $profiles = $profiles[$role] ?? [];
    $defaultAvailable = $profiles[$selected]['ready'] ?? false;
    ?>
    <select name="<?= $escape($name) ?>"<?= !$optional ? ' required' : '' ?>><?php if ($optional): ?><option value=""><?= $tr('Ohne Review', 'No review') ?></option>
    <?php elseif (!$defaultAvailable): ?><option value="" selected disabled><?= $escape(isset($profiles[$selected]) ? $tr('Standard', 'Default').' · '.$profiles[$selected]['model'].' · '.$modelCost($profiles[$selected]) : $tr('Modell auswählen','Select a model')) ?></option><?php endif;
    foreach ($profiles as $p): ?>
        <option value="<?= $escape($p['id']) ?>" data-cost="<?= $escape($p['estimate']) ?>" data-live="<?= $p['connection']['protocol'] === 'fake' ? '0' : '1' ?>" <?= $defaultAvailable && $selected === $p['id'] ? 'selected' : '' ?> <?= !$p['ready'] || $p['estimate'] === null ? 'disabled' : '' ?>><?= $escape($p['model'].' · '.$p['connection']['host'].' · '.$modelCost($p)) ?></option>
    <?php endforeach; ?></select><?php
};
$liveAvailable = (bool)array_filter([...array_values($profiles['writer'] ?? []), ...array_values($profiles['reviewer'] ?? [])],
    static fn ($p) => $p['ready'] && $p['connection']['protocol'] !== 'fake');
$styleChoices ??= [];
$consent = static function () use ($liveAvailable, $tr, $t, $escape, $styleChoices): void {
    require __DIR__.'/round-writing-style.php';
    if ($liveAvailable): ?>
    <label><input type="checkbox" name="live" value="1"> <?= $tr('Externe Verarbeitung für gewählte Aufträge und deren Kosten freigeben', 'Approve external processing for the selected jobs and their costs') ?></label>
<?php endif; };
$names = ['writer' => $tr('Unabhängiger Entwurf','Independent draft'), 'review' => $tr('Entwurfsreview','Draft review'),
    'edit' => $tr('Menschliche Bearbeitung','Human edit'), 'revision' => $tr('Überarbeitung','Revision')];
$states = ['queued'=> $tr('Wartet','Queued'), 'running'=>$tr('Läuft','Running'), 'done'=>$tr('Fertig','Done'), 'accepted'=>$tr('Text angenommen','Text accepted'),
    'open'=>$tr('Offen','Open'), 'stopped'=>$tr('Beendet','Stopped'), 'unknown'=>$tr('Ausgang unklar','Outcome unknown'),
    'contact_changed'=>$t('contact_choice.round_invalidated'),
    'missing_context'=>$tr('Kontext fehlt','Missing context'), 'refused'=>$tr('Abgelehnt','Refused'), 'stale'=>$tr('Grundlage veraltet','Stale basis'),
    'budget_blocked'=>$t('Budget ausgeschöpft'), 'dependency_failed'=>$tr('Vorgänger fehlgeschlagen','Dependency failed'),
    'rate_limited'=>$tr('Anbieterlimit erreicht','Rate limited'), 'cancelled'=>$tr('Abgebrochen','Cancelled'),
    'invalid_output'=>$tr('Ungültige Antwort','Invalid output'), 'config_changed'=>$tr('Konfiguration geändert','Configuration changed'),
    'provider_error'=>$tr('Anbieterfehler','Provider error'), 'invalid_request'=>$tr('Ungültige Anbieteranfrage','Invalid provider request'),
    'timeout'=>$tr('Zeitüberschreitung, Kosten unklar','Timeout, charge unknown'), 'timeout_unknown'=>$tr('Zeitüberschreitung, Kosten unklar','Timeout, charge unknown'),
    'not_requested'=>$tr('Kein Änderungswunsch','No changes requested'), 'model_mismatch'=>$tr('Abweichendes Anbietermodell','Provider model mismatch')];
$statusText = static fn ($key) => $states[$key] ?? $key;
$verdictText = static fn (string $verdict) => match ($verdict) {
    'approved' => $tr('Text freigegeben', 'Text approved'),
    'changes_requested' => $tr('Änderungen vorgeschlagen', 'Changes suggested'),
    'missing_context' => $tr('Kontext fehlt', 'Missing context'),
    default => $tr('Status prüfen', 'Check status'),
};
$costSummary = static function (array $cost) use ($money, $tr, $t): string {
    $parts = $cost['manual'] && !$cost['attempts'] ? [] : [$money($cost['calculated']).' '.$tr('berechneter Anteil','calculated subtotal'), $cost['unknown'].' '.$tr('unbekannt','unknown'),
        $cost['simulated'].' '.$tr('simuliert','simulated').' / '.$cost['attempts'].' '.$tr('Versuche','attempts')];
    if ($cost['manual']) $parts[] = $cost['manual'].' '.$tr('manuelle CLI-Importe mit unbekannten Kosten','manual CLI imports with unknown cost');
    if ($cost['providerReceipts']) $parts[] = $tr('Anbieterbelege','Provider receipts').' ('.$cost['providerReceipts'].') '.$money($cost['providerSubtotal']);
    if ($cost['planProviderReceipts']) $parts[] = $t('Anbieterbelege für Abo-Versuche').' ('.$cost['planProviderReceipts'].') '.$money($cost['planProviderSubtotal']);
    if ($cost['reconciledReceipts']) $parts[] = $tr('Abgeglichen','Reconciled').' ('.$cost['reconciledReceipts'].') '.$money($cost['reconciledSubtotal']);
    return implode(' · ', $parts);
};

$pageTitle = $title.' · '.\App\AppInfo::NAME;
$activeWorkspace = 'ai';
$workspaceSection = $workflowReturn === null ? 'rounds' : 'workflow';
$activeRound = $details['round']['id'] ?? null;
$roundUrl = static fn (?string $round, string $lang): string => '?'.http_build_query(
    ['round'=>$round, 'lang'=>$lang, 'return'=>$workflowReturn], '', '&', PHP_QUERY_RFC3986);
$shellClass = 'ai-shell';
ob_start();
?>
<link rel="stylesheet" href="/css/ai-settings.css?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/css/ai-settings.css'), 0, 16) ?>"><link rel="stylesheet" href="/css/report-rounds.css?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/css/report-rounds.css'), 0, 16) ?>"><script defer src="/js/report-rounds.js?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/js/report-rounds.js'), 0, 16) ?>"></script><link rel="stylesheet" href="/css/round-writing-style.css?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/css/round-writing-style.css'), 0, 16) ?>">
<?php
$pageHead = ob_get_clean();
ob_start();
?>
<main id="main" tabindex="-1" class="ai-main"><div class="ai-content report-rounds">
<a class="ai-back" href="<?= $finding ? '/findings/'.$escape($finding->getId()) : '/settings/ai' ?>">← <?= $finding ? $tr('Zum Fall','Case') : $tr('KI-Verwaltung','AI settings') ?></a>
<?php if ($workflowReturn !== null): ?><a class="ai-back" href="<?= $escape($workflowReturn) ?>">← <?= $escape($t('Zum Ablauf')) ?></a><?php endif; ?>
<header class="ai-heading"><div><h1><?= $escape($title) ?></h1><?php if ($finding): ?><p><?= $escape($finding->getDomain()->getHostname()) ?></p><?php endif; ?></div>
</header>
<?php if ($error): ?><p role="alert" class="ai-notice" data-tone="error"><?= $escape($error) ?></p><?php endif; ?>
<?php if ($billingError): ?><div role="alert" class="ai-notice" data-tone="error"><?php $billingIssues = [$billingError]; require __DIR__.'/report-billing-issues.php'; ?></div><?php endif; ?>
<?php if ($editTooLarge || ($submittedEdit && (!isset($details['jobs'][$editTarget]) || !$details['current'] || $details['round']['state'] !== 'open'))): ?>
  <fieldset><legend><?= $escape($t('report_round.submitted_edit')) ?></legend>
    <?php foreach ($editLabels as $key=>$label): ?>
      <label><?= $label ?><textarea readonly>
<?= $escape($submittedEdit[$key] ?? '') ?></textarea></label>
    <?php endforeach; ?>
  </fieldset>
<?php endif; ?>
<?php if ($finding): ?>
<?php if (!$available): ?><p class="ai-notice"><?= $tr('Für Berichtsrunden ist die Migration Version20261124040000 erforderlich.','Report rounds require migration Version20261124040000.') ?></p><?php endif; ?>
<?php $cliPath = '/findings/'.$finding->getId().'/report-rounds/manual'; ?>
<?php if ($source): ?>
<p><a href="<?= $escape($cliPath.'?lang='.$language) ?>"><?= $tr('Writer per CLI für die aktuelle Grundlage','Use a CLI writer for the current report basis') ?></a></p>
<?php endif; ?>
<?php if ($source && $registry): ?><details class="ai-card" <?= !$details ? 'open' : '' ?>><summary><?= $tr('Runde zusammenstellen','Set up a round') ?></summary>
<p><?= $tr('Berichtssprache','Report language') ?><?php foreach (['de'=>'Deutsch', 'en'=>'English'] as $code => $label): ?> · <a href="<?= $escape($roundUrl($activeRound, $code)) ?>" lang="<?= $code ?>"<?= $language === $code ? ' aria-current="page"' : '' ?>><?= $label ?></a><?php endforeach; ?></p>
<form method="post" data-round-estimate><?php $hidden(['action'=>'start', 'round'=>Uuid::v7(), 'basis'=>$source['hash'], 'language'=>$language]); ?>
<fieldset><legend><?= $tr('Unabhängige Writer auswählen','Select independent writers') ?></legend>
<?php $defaultWriter = $profiles['writer'][$defaults['writer']] ?? null; if (!$defaultWriter || $defaultWriter['availability'] === 'disabled'): ?>
<p class="ai-hint"><?= $escape($tr('Standard-Writer', 'Default writer').' · '.($defaultWriter ? $defaultWriter['model'].' · '.$modelCost($defaultWriter) : $tr('Modell fehlt', 'Missing model'))) ?>
    <a href="/ai/models#role-writer"><?= $tr('Writer verwalten', 'Manage writer') ?></a></p><?php endif; ?>
<?php foreach ($profiles['writer'] ?? [] as $p): ?><label><input type="checkbox" name="writers[]" value="<?= $escape($p['id']) ?>" data-cost="<?= $escape($p['estimate']) ?>" data-live="<?= $p['connection']['protocol'] === 'fake' ? '0' : '1' ?>" <?= $p['id'] === $defaults['writer'] ? 'checked' : '' ?> <?= !$p['ready'] || $p['estimate'] === null ? 'disabled' : '' ?>>
<?= $escape($p['model'].' · '.$p['connection']['host'].' · '.$modelCost($p)) ?></label><?php endforeach; ?>
<?php $showBillingIssues('writer'); ?></fieldset>
<label><?= $tr('Optionales Review je Entwurf','Optional review per draft') ?> <?php $select('reviewer', 'reviewer', '', true); ?></label>
<?php $showBillingIssues('reviewer'); ?>
<label><input type="checkbox" name="revise" value="1"> <?= $tr('Eine Überarbeitung bei Änderungswunsch einplanen','Schedule one revision if changes are requested') ?></label>
<details><summary><?= $tr('Daten für die Modelle ansehen','View model inputs') ?></summary><pre><?= $escape(ReportRoundCatalog::json(ReportRoundService::modelInput($source['basis']))) ?></pre>
<p><?= $tr('Reviewer sehen zusätzlich den Rahmentext, die Überarbeitung auch das Feedback. Der technische Abschnitt bleibt lokal.','Reviewers also receive the editorial text. Revisions include its feedback. The technical section stays local.') ?></p></details>
<?php $consent(); ?><output aria-live="polite"></output>
<?php if ($liveAvailable): ?><p class="ai-hint"><?= $tr('Die Schätzung reserviert das konfigurierte Eingabe- und Ausgabelimit. Nach einem HTTP 429 ist ein weiterer Versuch mit derselben Reservierung möglich.','The estimate reserves the configured input and output caps. HTTP 429 permits one additional attempt with the same reservation.') ?></p><?php endif; ?>
<button type="submit" class="lbb-btn lbb-btn--primary"<?= in_array('writer', $readyRoles, true) ? '' : ' disabled' ?>><?= $tr('Auswahl einreihen','Queue selection') ?></button></form></details><?php endif; ?>
<?php if ($history): ?><nav class="round-history" aria-label="<?= $tr('Fallrunden','Case rounds') ?>"><?php foreach ($history as $i => $h): ?><a href="<?= $escape($roundUrl($h['id'], $language)) ?>"<?= $activeRound === $h['id'] ? ' aria-current="page"' : '' ?>><?= $tr('Runde','Round') ?> <?= count($history)-$i ?> · <?= $escape($statusText($h['state'])) ?></a><?php endforeach; ?></nav><?php endif; ?>
<?php if ($details): $round = $details['round']; $rid = $round['id']; $basis = json_decode($round['basis'],true);
$active = $details['current'] && $round['state'] === 'open'; $jobs = $details['jobs']; $numbers = array_flip(array_keys($jobs));
$queued = count(array_filter($jobs, static fn (array $job): bool => $job['state'] === 'queued'));
$actionForm = static function ($action, $target = null, $feedback = null) use ($hidden,$rid): void { $fields = ['action'=>$action,'round'=>$rid,'target'=>$target]; if ($feedback !== null) $fields['feedback']=$feedback; $hidden($fields); };
$confirmClose = static function (string $singular, string $plural) use ($queued, $t, $escape): void {
    if ($queued === 0): ?>
        <span class="ai-hint"><?= $escape($t('0 wartende Aufträge')) ?></span>
    <?php else: ?>
        <label><input type="checkbox" name="confirm_cancel_queued" value="<?= $queued ?>" required>
            <?= $escape($t($queued === 1 ? $singular : $plural, ['count' => $queued])) ?></label>
    <?php endif;
}; ?>
<section class="ai-card"><h2><?= $escape($statusText($round['state'])) ?> · <?= $escape(strtoupper($basis['language'])) ?></h2>
<a href="<?= $escape($roundUrl($rid, $language)) ?>"><?= $tr('Stand neu laden','Refresh status') ?></a>
<?php if ($queued > 0): ?>
    <p class="ai-notice"><?= $tr('Der KI-Worker verarbeitet die Warteschlange im Hintergrund.','The AI worker processes queued jobs in the background.') ?></p>
<?php endif; ?>
<?php if (!$details['current']): ?><p role="status" class="ai-notice"><?= $tr('Veraltete Grundlage. Für die aktuelle Evidenz ist eine neue Runde erforderlich.','Stale basis. Start a new round for the current evidence.') ?></p><?php endif; ?>
<p><?= $tr('Gesamter Fall','Entire case') ?> · <?= $escape($costSummary($details['caseCosts'])) ?></p>
<?php if ($details['pathCosts']): ?><p><?= $tr('Angenommener Ergebnispfad','Accepted revision path') ?> · <?= $escape($costSummary($details['pathCosts'])) ?></p><?php endif; ?>
<details><summary><?= $tr('Geschützter Berichtsteil und Grundlage','Protected report section and basis') ?></summary>
<pre><?= $escape($basis['technical']) ?></pre><small><?= $escape($basis['policy'].' #'.$basis['revision'].' · SHA-256 '.$basis['snapshotSha256']) ?></small></details>
<p><a href="<?= $escape('/findings/'.$finding->getId()) ?>"><?= $tr('Fallgrundlage prüfen oder ergänzen','Review or extend case context') ?></a></p>
<p class="ai-hint"><?= $tr('Für HTTP-Versuche gilt der gespeicherte Tarif. Die Belege weisen simulierte Nutzung und unbekannte Kosten aus.','HTTP attempts use the frozen tariff. Receipts show simulated usage and unknown costs.') ?></p>
<?php if ($round['state'] === 'open'): ?>
<form method="post" autocomplete="off">
    <?php $actionForm('stop');
    $confirmClose('Runde beenden und 1 wartenden Auftrag abbrechen', 'Runde beenden und {count} wartende Aufträge abbrechen'); ?>
    <button type="submit" class="lbb-btn"><?= $tr('Runde beenden','End round') ?></button>
</form>
<?php endif; ?></section>
<?php foreach ($jobs as $jid => $j): $result = json_decode($j['result'] ?? 'null',true); $cfg = json_decode($j['config'],true); $isReview = $j['kind'] === 'review'; $manual = $cfg['manual'] ?? null;
$retryEdit = !$editTooLarge && $jid === $editTarget && $submittedEdit !== []; ?>
<article class="ai-card"><h2>#<?= $numbers[$jid]+1 ?> <?= $escape($names[$j['kind']]) ?> · <?= $escape($statusText($j['state'])) ?><?= $round['accepted_id'] === $jid ? ' ✓' : '' ?></h2>
<?php if ($j['state'] === 'budget_blocked'): ?><p><a href="<?= ReportRoundBillingIssue::BUDGET_URL ?>"><?= $t('Budget einstellen') ?></a></p><?php endif; ?>
<p><?php if ($manual): ?>
<?= $escape((\App\Service\AiConnectionStore::PRESETS[$manual['program']]['name'] ?? $manual['program']).' · '.$manual['model']) ?> · <?= $tr('manuell angegeben','manually reported') ?>
<?php else: ?><?= $escape($cfg['profile']['model'] ?? $tr('Mensch','Human')) ?><?= isset($cfg['profile']) ? ' · '.$escape($cfg['profile']['connectionId']).' · '.($cfg['profile']['connection']['protocol'] === 'fake' ? 'Dry-Run' : 'HTTP') : '' ?><?php endif; ?>
<?php if ($j['parent_id']): ?> · <?= $tr('Zielrevision','Target revision') ?> #<?= $numbers[$j['parent_id']]+1 ?><?php endif; ?>
<?php if ($j['review_id']): ?> · Feedback #<?= $numbers[$j['review_id']]+1 ?><?php endif; ?> · <?= $manual ? (($manual['billing'] ?? '') === 'subscription' ? $tr('Im Abo enthalten','Included in plan') : $tr('Kosten unbekannt','Cost unknown')) : $tr('Schätzung','Estimate').' '.$money($j['estimate']) ?></p>
<?php if ($j['state'] === 'queued' && ($cfg['handoffApproved'] ?? false)): ?>
<a href="<?= $escape($cliPath.'?job='.$jid) ?>"><?= $tr('CLI-Übergabe öffnen', 'Open CLI handoff') ?></a>
<?php endif; ?>
<?php if ($result && $isReview): ?><strong><?= $escape($verdictText($result['verdict'])) ?></strong><p><?= $escape($result['feedback']) ?></p>
<?php if (isset($result['citation'])): $cite = $result['citation']; ?><blockquote><?= $escape($cite['quote']) ?></blockquote><small><?= $escape($cite['field'].' · UTF-8 ['.$cite['startByte'].', '.$cite['endByte'].')') ?></small><?php endif; ?>
<?php elseif ($result): ?>
    <?php if (($details['outputKind'] ?? null) === 'form_text'): ?>
        <label><?= $escape($t('stages.form_text')) ?><textarea rows="8" readonly><?= $escape($details['bodies'][$jid]) ?></textarea></label>
    <?php else: ?><h3><?= $escape($result['subject']) ?></h3><pre><?= $escape($details['bodies'][$jid]) ?></pre><?php endif; ?>
<?php endif; ?>
<?php if (!empty($emailHandoff) && !$isReview && $result && $j['state'] === 'done' && ($active || $round['accepted_id'] === $jid)):
    $emailLink = '/findings/'.rawurlencode($finding->getId()).'/prepare-email?'.http_build_query(['round' => $rid, 'job' => $jid, 'contactBasis' => $emailHandoff['contactBasis'], 'return' => $workflowReturn], '', '&', PHP_QUERY_RFC3986); ?>
    <p><a class="lbb-btn" href="<?= $escape($emailLink) ?>"><?= $tr('E-Mail-Entwurf im Fall öffnen', 'Open email draft in case') ?> →</a> <span class="ai-hint"><?= $escape($emailHandoff['recipient']) ?></span></p>
<?php endif; ?>
<?php if ($active && $result && $j['state']==='done'): ?>
<?php if ($isReview): ?><form method="post"><?php $actionForm('revision',$j['parent_id'],$jid); ?><label><?= $tr('Mit Feedback überarbeiten','Revise using feedback') ?> <?php $select('profile','writer',json_decode($jobs[$j['parent_id']]['config'],true)['profile']['id'] ?? $defaults['writer']); ?></label><?php $showBillingIssues('writer'); $consent(); ?><button type="submit" class="lbb-btn lbb-btn--primary"<?= in_array('writer', $readyRoles, true) ? '' : ' disabled' ?>><?= $tr('Überarbeitung einreihen','Queue revision') ?></button></form>
<?php else: ?>
<form method="post" autocomplete="off">
    <?php $actionForm('accept',$jid); ?>
    <label><?= $tr('Review zur Annahme','Review used for acceptance') ?><select name="feedback"><option value="">—</option><?php foreach ($jobs as $reviewId=>$review): if ($review['kind']==='review' && $review['parent_id']===$jid && $review['state']==='done'): ?><option value="<?= $escape($reviewId) ?>">#<?= $numbers[$reviewId]+1 ?></option><?php endif; endforeach; ?></select></label>
    <?php $confirmClose('Diesen Text annehmen und 1 wartenden Auftrag abbrechen', 'Diesen Text annehmen und {count} wartende Aufträge abbrechen'); ?>
    <button type="submit" class="lbb-btn lbb-btn--primary"><?= $tr('Diesen Text annehmen','Accept this text') ?></button>
</form>
<details<?= $retryEdit ? ' open' : '' ?>><summary><?= $tr('Review oder eigene Bearbeitung','Request review or edit text') ?></summary><p><a href="<?= $escape($cliPath.'?'.http_build_query(['round'=>$rid,'target'=>$jid])) ?>"><?= $tr('Diesen Entwurf per CLI prüfen','Review this draft via CLI') ?></a></p><form method="post"><?php $actionForm('review',$jid); ?><label>Reviewer <?php $select('profile','reviewer',$defaults['reviewer']); ?></label><?php $showBillingIssues('reviewer'); $consent(); ?><button type="submit" class="lbb-btn lbb-btn--primary"<?= in_array('reviewer', $readyRoles, true) ? '' : ' disabled' ?>><?= $tr('Review einreihen','Queue review') ?></button></form>
<form method="post">
  <?php $actionForm('edit',$jid);
  foreach ($editLabels as $key=>$label):
      $value = ($retryEdit ? ($submittedEdit[$key] ?? null) : null) ?? $result[$key]; ?>
    <label><?= $label ?>
      <?php if ($key === 'subject' && !preg_match('/[\r\n]/', $value)): ?>
        <input required name="edit[subject]" value="<?= $escape($value) ?>">
      <?php else: ?>
        <textarea required name="edit[<?= $key ?>]">
<?= $escape($value) ?></textarea>
      <?php endif; ?>
    </label>
  <?php endforeach; ?>
  <button type="submit" class="lbb-btn lbb-btn--primary"><?= $tr('Als neue Revision speichern','Save as new revision') ?></button>
</form></details><?php endif; endif; ?>
<details><summary><?= $tr('Lauf- und Kostenbelege','Execution and cost receipts') ?></summary><p><?= $escape($jid) ?></p>
<?php if ($manual): ?><p><?= $escape($cfg['promptVersion']) ?> · <?= ($manual['billing'] ?? '') === 'subscription' ? $tr('CLI-Übergabe · Im Abo enthalten','CLI handoff · Included in plan') : $tr('Übergabe per CLI · Kosten unbekannt','CLI handoff · Cost unknown') ?></p>
<?php if (isset($manual['promptHash'], $cfg['instruction'])): ?><p><?= $tr('SHA-256 des angezeigten Prompts', 'SHA-256 of the displayed prompt') ?> · <code><?= $escape($manual['promptHash']) ?></code></p>
<pre><?= $escape($cfg['instruction']) ?></pre><?php endif; ?>
<?php elseif ($cfg): ?><p><?= $escape($cfg['promptVersion'].' · '.$cfg['profile']['id'].' · '.$cfg['profile']['model']) ?></p>
<?php if ($cfg['profile']['connection']['billing'] === 'subscription'): ?><p><?= $tr('Über das Abo freigegeben','Approved under subscription') ?></p><?php else: ?><pre><?= $escape(ReportRoundCatalog::json($cfg['profile']['price'])) ?></pre><?php endif; ?><?php endif; ?>
<?php foreach ($details['attempts'] as $a): if ($a['job_id'] !== $jid) continue; ?><p><strong>#<?= $escape($a['attempt_no']) ?> <?= $escape($statusText($a['state'])) ?></strong> · <?= $a['simulated'] ? $tr('Simulation','Simulation') : 'HTTP' ?> · <?= $escape(($a['finished'] ?? time())-$a['started']) ?> s</p>
<?php if (in_array($a['state'], ['invalid_output','invalid_request','unknown','timeout_unknown','timeout'], true)): ?><p><?= $escape($t('Laufreferenz {ref}', ['ref' => \App\Service\WorkerFailure::attemptReference($a['id'])])) ?></p><?php endif; ?>
<p><?= $tr('Reserviert / berechnet / Anbieter / abgeglichen','Reserved / calculated / provider / reconciled') ?> · <?= $escape(implode(' / ', array_map($money, [$a['reserved'],$a['calculated'],$a['provider_cost'],$a['reconciled']]))) ?></p>
<p>SHA-256 · <?= $escape($a['request_hash']) ?></p>
<?php if ($a['provider_model'] !== null): ?><p><?= $tr('Gemeldetes Modell','Reported model') ?> · <?= $escape($a['provider_model']) ?></p><?php endif; ?>
<?php if ($a['retry_after']): ?><p><?= $tr('Frühester Folgeversuch','Earliest retry') ?> · <?= $escape(gmdate('Y-m-d H:i:s', (int)$a['retry_after'])) ?> UTC</p><?php endif; ?>
<p><?= $tr('Nutzung / Kontingent / API-Vergleich','Usage / quota / API comparison') ?> · <?= $escape(($a['usage_json'] ?? '—').' / '.($a['quota_used'] ?? '—').' / '.$money($a['comparison_cost'])) ?></p><?php endforeach; ?></details></article>
<?php endforeach; if ($active): ?><section class="ai-card"><h2><?= $tr('Unabhängige Alternative','Independent alternative') ?></h2><p><a href="<?= $escape($cliPath.'?round='.$rid) ?>"><?= $tr('Alternative per CLI schreiben','Write an alternative via CLI') ?></a></p><form method="post"><?php $actionForm('writer'); ?><label>Writer <?php $select('profile','writer',$defaults['writer']); ?></label><?php $showBillingIssues('writer'); $consent(); ?><button type="submit" class="lbb-btn lbb-btn--primary"<?= in_array('writer', $readyRoles, true) ? '' : ' disabled' ?>><?= $tr('Alternative einreihen','Queue alternative') ?></button></form></section><?php endif; endif; endif; ?>
</div></main>
<?php
$pageContent = ob_get_clean();
require __DIR__.'/layout.php';
