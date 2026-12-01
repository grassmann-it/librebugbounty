<?php
$title = $tr('Betreiber & Kontakte', 'Operator & contacts');
$sourceUrl = static fn (string $choice, string $fallback = 'none'): string => $path.'?'.http_build_query(['source'=>$choice,'next'=>$fallback]).'#source-options';
$labels = ['security_txt'=>$tr('Offizieller Meldeweg','Official reporting route'), 'ai_web'=>$tr('KI-Webrecherche','AI web research'),
    'hunter'=>$tr('Hunter.io durchsuchen','Browse Hunter.io')];
$descriptions = ['security_txt'=>$tr('security.txt der Domain lesen','Read the domain’s security.txt'),
    'ai_web'=>$tr('Betreiber auf offiziellen Seiten suchen','Find the operator on official pages'),
    'hunter'=>$tr('Geschäftliche E-Mail-Adressen finden','Find business email addresses')];

$pageTitle = $hostname.' · '.$title.' · '.\App\AppInfo::NAME;
$activeWorkspace = 'ai';
$workspaceSection = 'contacts';
$shellClass = 'ai-shell';
ob_start();
?>
<link rel="stylesheet" href="/css/ai-settings.css?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/css/ai-settings.css'),0,16) ?>">
<link rel="stylesheet" href="/css/contact-research.css?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/css/contact-research.css'),0,16) ?>">
<script defer src="/js/contact-research.js?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/js/contact-research.js'),0,16) ?>"></script>
<script defer src="/js/contact-draft-options.js?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/js/contact-draft-options.js'),0,16) ?>"></script>
<link rel="stylesheet" href="/css/round-writing-style.css?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/css/round-writing-style.css'), 0, 16) ?>">
<?php
$pageHead = ob_get_clean();
ob_start();
?>
<main id="main" tabindex="-1" class="ai-main"><div class="research-page">
<nav class="research-crumbs" aria-label="<?= $tr('Fallnavigation','Case navigation') ?>">
    <a href="/ai/contact-queue"><?= $tr('Kontaktboard','Contact board') ?></a><span aria-hidden="true">/</span>
    <a href="<?= $escape($findingPath) ?>#kontakte"><?= $tr('Fall öffnen','Open case') ?> ↗</a>
</nav>
<header class="research-heading"><h1><?= $title ?></h1><p><?= $escape($hostname) ?></p></header>
<?php if ($error): ?><p class="ai-notice" data-tone="error" role="alert"><?= $escape($error) ?></p><?php endif; ?>
<?php if ($blocked): ?><p class="ai-notice" role="status"><?= $escape($blocked) ?></p><?php endif; ?>
<?php if ($request->query->getString('saved') === '1'): ?><p class="ai-notice" data-tone="success" role="status"><?= $tr('Meldeweg gespeichert.','Reporting route saved.') ?></p><?php endif; ?>
<div class="research-layout<?= $state['selected'] ? ' research-with-route' : ' research-dual' ?>"><div class="research-main">
<?php if (!$state['selected'] && !$blocked): ?>
<section id="source-options" class="ai-card research-section" aria-labelledby="source-heading">
<h2 id="source-heading"><?= $tr('Wie möchtest du recherchieren?','How would you like to research?') ?></h2>
<nav class="research-sources" aria-label="<?= $tr('Recherchequelle','Research source') ?>">
<?php foreach ($labels as $key=>$label): ?>
<a href="<?= $escape($sourceUrl($key)) ?>"<?= $source === $key ? ' aria-current="page"' : '' ?>><strong><?= $label ?></strong><small><?= $descriptions[$key] ?></small></a>
<?php endforeach; ?></nav>
<?php if ($source === 'security_txt'): ?>
<div class="research-follow"><span><?= $tr('Wenn die Datei fehlt','If the file is missing') ?></span>
<nav class="research-segment" aria-label="<?= $tr('Folgequelle','Follow-up source') ?>"><?php foreach (['none'=>$tr('Beenden','Stop'),'ai_web'=>$labels['ai_web'],'hunter'=>'Hunter.io'] as $key=>$label): ?>
<a href="<?= $escape($sourceUrl('security_txt',$key)) ?>"<?= $next === $key ? ' aria-current="page"' : '' ?>><?= $label ?></a>
<?php endforeach; ?></nav></div>
<?php endif; ?>
<form action="<?= $escape($sourceUrl($source,$next)) ?>" method="post" class="research-order" data-lookup-form>
<input type="hidden" name="_token" value="<?= $escape($token) ?>"><input type="hidden" name="action" value="lookup">
<input type="hidden" name="hostname" value="<?= $escape($hostname) ?>"><input type="hidden" name="binding" value="<?= $escape($binding) ?>">
<input type="hidden" name="fallback" value="<?= $escape($next) ?>">
<h3><?= $tr('Auftragsvorschau','Request preview') ?></h3>
<dl class="research-facts"><dt><?= $tr('Domain','Domain') ?></dt><dd><?= $escape($hostname) ?></dd>
<dt><?= $tr('Abfrage','Request') ?></dt><dd>
<?php if ($source === 'security_txt' || $paid === 'ai_web'): ?>
<?= $escape($t('stages.source_security_txt')) ?><?= $paid !== 'none' ? '<br>' : '' ?>
<?php endif; ?>
<?php if ($paid === 'hunter'): ?><code>GET api.hunter.io/v2/domain-search</code><br><code><?= $escape(http_build_query(['domain'=>$hostname,'limit'=>10,'offset'=>0])) ?></code>
<?php elseif ($paid === 'ai_web'): ?><code>POST <?= $escape($option['endpoint'] ?? '') ?></code><br><?= $escape($option['model'] ?? '') ?> · <?= (int)($option['max_tool_calls'] ?? 1) ?> <?= $tr('Websuche','web search') ?> · ≤ <?= (int)($option['max_output_tokens'] ?? 900) ?> <?= $tr('Ausgabetokens','output tokens') ?>
<input type="hidden" name="web_revision" value="<?= $escape($option['revision'] ?? '') ?>">
<?php endif; ?></dd>
<dt><?= $tr('Kosten','Cost') ?></dt><dd><?php if ($paid === 'hunter'): ?><?= $tr('Eine Domain Search kann Hunter-Credits verbrauchen.','One domain search may use Hunter credits.') ?>
<?php elseif ($paid === 'ai_web'): ?><?= $tr('Der Anbieter berechnet Websuche und Modelltokens. Übermittelt wird die Domain.','The provider charges for web search and model tokens. The request shares the domain.') ?>
<?php else: ?><?= $tr('Kostenlos','Free') ?><?php endif; ?>
<?php if (!empty($option['cached'])): ?><small><?= $tr('Ein aktuelles Ergebnis liegt im lokalen Cache und kann wiederverwendet werden.','A current result is available in the local cache for reuse.') ?></small><?php endif; ?></dd></dl>
<?php if (!$ready): ?>
<p class="research-info"><?php if (empty($option['configured'])): ?><?= $tr('Für diese Quelle fehlt eine aktive Verbindung.','This source needs an active connection.') ?>
<a class="ai-text-link" href="<?= $paid === 'hunter' ? '/ai/connections/hunter?step=connect&amp;forRole=contact' : '/ai/connections/openai?step=connect' ?>"><?= $tr('Verbindung einrichten','Set up connection') ?> →</a>
<?php elseif ($paid === 'hunter' && !empty($option['blocked'])): ?><a class="ai-text-link" href="#hunter-recovery"><?= $escape($t('Hunter-Abfragestatus prüfen')) ?></a>
<?php else: ?><?= $tr('Quelle vorübergehend gesperrt. Prüfe die Abrufe und das lokale Anfragelimit.','Source temporarily unavailable. Check the lookup history and the local request limit.') ?><?php endif; ?></p>
<?php elseif ($paid !== 'none'): ?>
<label class="research-check"><input type="checkbox" name="consent_<?= $escape($paid) ?>" value="1" required><span><?= $escape(sprintf($tr('Ich gebe %s und mögliche Kosten für %s frei.','I approve %s and possible charges for %s.'),$sourceLabels[$paid],$hostname)) ?></span></label>
<?php endif; ?>
<button class="ai-button ai-primary"<?= !$ready || $pending ? ' disabled' : '' ?>><?= $tr('Recherche einreihen','Queue research') ?></button>
</form></section><?php endif; ?>
<?php require __DIR__.'/contact-research-wizard-results.php'; ?>
</div><?php if ($selected = $state['selected']): ?><aside class="ai-card research-case" id="chosen-route" aria-labelledby="chosen-heading"><h2 id="chosen-heading"><?= $tr('Gewählter Meldeweg','Selected reporting route') ?></h2>
<strong><?= $escape($selected['destination']) ?></strong>
<?php $routeEvidence = ['source'=>$selected['source'] ?? ''] + ($selected['provenance'] ?? []);
require __DIR__.'/contact-research-origin.php'; ?>
<?php if (!empty($selected['person']) && !isset($routeEvidence['hunter']['person']) && !isset($routeEvidence['ai_web']['person'])): ?><p><?= $escape($selected['person']) ?></p><?php endif; ?>
<?php if ($selected['channel'] === 'email' && $draftSnapshot && !$blocked): ?>
<form action="<?= $escape($path) ?>#chosen-route" method="post" class="research-draft" data-guided-draft data-fixed-channel="email">
<?php foreach (['_token'=>$token,'binding'=>$binding,'hostname'=>$hostname,'revision'=>$state['revision']] as $name=>$value): ?><input type="hidden" name="<?= $name ?>" value="<?= $escape($value) ?>"><?php endforeach; ?>
<?php require __DIR__.'/contact-draft-options.php'; ?>
</form><?php endif; ?>
<?php if ($selected['channel'] === 'email' && (!$draftSnapshot || $blocked || empty($draftChoices['options']))): ?>
<a class="ai-text-link" href="<?= $escape($findingPath) ?>/prepare-email"><?= $tr('E-Mail vorbereiten','Prepare email') ?> →</a>
<?php elseif ($selected['channel'] !== 'email'): ?><a class="ai-text-link" href="<?= $escape($selected['destination']) ?>" target="_blank" rel="noopener noreferrer"><?= $tr('Meldeportal öffnen','Open reporting portal') ?> ↗</a><?php endif; ?>
<a class="ai-text-link" href="<?= $escape($findingPath) ?>#kontakte"><?= $tr('Meldeweg im Fall bearbeiten','Edit reporting route in case') ?> →</a>
</aside><?php endif; ?></div></div></main>
<?php
$pageContent = ob_get_clean();
require __DIR__.'/layout.php';
