<?php
use App\Service\{AiConnectionStore, CcusageDaily};
$escape = static fn ($v) => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$title = $tr('Nutzung & Abos','Usage & plans');
$labels = ['week'=>$tr('Woche','Weekly'),'five_hours'=>$tr('5 Stunden','5 hours'),'subscription'=>$tr('Abo','Subscription'),'window'=>$tr('Zeitfenster','Quota window'),
    'credits'=>'Credits','tokens'=>'Tokens','requests'=>$tr('Anfragen','requests'),'units'=>$tr('Anbietereinheiten','provider units'),
    'day'=>$t('Tag'), 'trial'=>$t('Testkontingent'), 'input_tokens'=>$t('Eingabe-Tokens'), 'images'=>$t('Bilder'),
    'usd_credits'=>$t('USD-Guthaben'), 'organization'=>$t('Organisationslimit'), 'organization_model'=>$t('Modelllimit der Organisation'),
    'monthly_credits'=>$t('Monatliches Guthaben'), 'purchased_credits'=>$t('Gekauftes Guthaben'), 'free_credits'=>$t('Kostenloses Guthaben')];
$planProviders = array_filter(AiConnectionStore::PLAN_PROVIDERS, static fn ($id) => !empty($connections[$id]['models']));
$selectedProvider = $request->query->getString('provider');
$selectedModel = $request->query->getString('model');
$formToken = static function () use ($token,$escape): void { ?><input type="hidden" name="_token" value="<?= $escape($token) ?>"><?php };

$pageTitle = $title.' · '.\App\AppInfo::NAME;
$activeWorkspace = 'ai';
$workspaceSection = 'usage';
$shellClass = 'ai-shell';
ob_start();
?>
<link rel="stylesheet" href="/css/ai-settings.css?v=<?= substr(hash_file('sha256',__DIR__.'/../../public/css/ai-settings.css'),0,16) ?>">
<link rel="stylesheet" href="/css/ai-usage.css?v=<?= substr(hash_file('sha256',__DIR__.'/../../public/css/ai-usage.css'),0,16) ?>">
<script defer src="/js/ai-usage.js?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/js/ai-usage.js'), 0, 16) ?>"></script>
<?php
$pageHead = ob_get_clean();
ob_start();
?>
<main id="main" tabindex="-1" class="ai-main"><div class="ai-content ai-workspace"><header class="ai-heading"><h1><?= $escape($title) ?></h1></header>
<?php if ($error): ?><p role="alert" class="ai-notice" data-tone="error"><?= $escape($error) ?></p>
<?php elseif (in_array($request->query->getString('saved'),['quota','plan','import'],true)): ?><p role="status" class="ai-notice"><?= $tr('Gespeichert.','Saved.') ?></p><?php endif; ?>
<section class="ai-card"><h2><?= $tr('Anbieter-Kontingente','Provider quotas') ?></h2>
<?php if (!$snapshots): ?><p><?= $t('Verbinde einen Anbieter, um dein Kontingent abzurufen.') ?> <a href="/ai/models#providers"><?= $tr('Verbindungen öffnen','Open connections') ?> →</a></p><?php endif; ?>
<?php foreach ($snapshots as $id=>$snapshot): ?>
<article class="usage-provider" id="quota-<?= $escape($id) ?>"><div class="ai-editor-heading"><h3><?= $escape(AiConnectionStore::PRESETS[$id]['name']) ?></h3>
<?php $needsToken = $id === 'nanogpt' && empty($connections[$id]['hasManagementToken']); if (!$needsToken): ?>
<form method="post"><?php $formToken(); ?><input type="hidden" name="provider" value="<?= $id ?>"><input type="hidden" name="generation" value="<?= $escape($connections[$id]['generation']) ?>">
<button class="ai-button" name="action" value="quota"><?= $snapshot ? $tr('Aktualisieren','Refresh') : $tr('Kontingent abrufen','Fetch quota') ?></button></form><?php endif; ?></div>
<?php if ($needsToken): ?>
<p class="ai-hint"><?= $t('Hinterlege optional einen separaten Management-Token mit usage:read, um das NanoGPT-Abo-Kontingent anzuzeigen.') ?> <a class="ai-text-link" href="/ai/connections/nanogpt"><?= $t('Management-Token einrichten') ?></a></p>
<?php endif; ?>
<?php if ($snapshot): ?><p class="ai-hint"><?= $tr('Stand','Checked') ?> <?= $escape($formatDate($snapshot['time'])) ?></p>
<?php if (!empty($snapshot['partial'])): ?><p class="ai-hint"><?= $t('Das Guthaben konnte nur teilweise abgerufen werden.') ?></p><?php endif; ?>
<?php if ($id === 'nanogpt'): ?>
<p class="ai-hint"><?= match ($snapshot['state']) {
    'active' => $t('NanoGPT-Abo aktiv'), 'grace' => $t('NanoGPT-Abo in der Kulanzfrist'), default => $t('NanoGPT-Abo inaktiv'),
} ?></p>
<?php endif; ?>
<?php if ($snapshot['windows']): ?>
<ul class="usage-windows"><?php foreach ($snapshot['windows'] as $w): $unit=$labels[$w['unit'] ?? ''] ?? ''; ?>
<li><strong><?= $escape($labels[$w['window']]) ?><?php if (isset($w['model'])): ?> · <code><?= $escape($w['model']) ?></code><?php endif; ?></strong><div>
<?php if (!empty($w['unknown'])): ?><span><?= $t('Kontingentstand unbekannt') ?></span><?php endif; ?>
<?php if (isset($w['percent'])): $percent = round($w['percent'], 2); ?><b><?= $escape($formatNumber($percent, fmod($percent, 1) ? 2 : 0)) ?> % <?= $tr('verfügbar','remaining') ?></b><?php endif; ?>
<?php if (isset($w['left'])): ?><span><?= $escape($formatNumber($w['left'], fmod($w['left'], 1) ? 2 : 0).' '.$unit) ?> <?= $tr('übrig','remaining') ?></span><?php endif; ?>
<?php if (isset($w['used'])): ?><span><?= $escape($formatNumber($w['used'], fmod($w['used'], 1) ? 2 : 0).' '.$unit) ?> <?= $tr('verbraucht','used') ?></span><?php endif; ?>
<?php if (isset($w['max'])): ?><span><?= $tr('Limit','Limit') ?> <?= $escape($formatNumber($w['max'], fmod($w['max'], 1) ? 2 : 0).' '.$unit) ?></span><?php endif; ?>
<?php if (isset($w['reset'])): ?><small><?= $tr('Nächste Erneuerung','Next renewal') ?> <?= $escape($formatDate($w['reset'])) ?></small><?php endif; ?>
</div></li><?php endforeach; ?></ul><?php elseif ($id === 'commandcode' || ($id === 'nanogpt' && $snapshot['state'] !== 'inactive')): ?><p class="ai-hint"><?= $t('Kontingentstand unbekannt') ?></p><?php endif; endif; ?>
<?php if ($id==='zaicoding'): ?><p class="ai-hint"><?= $tr('Dieses Kontingent gilt für die vom GLM Coding Plan unterstützten Tools.','This quota applies to tools supported by the GLM Coding Plan.') ?></p><?php endif; ?>
</article><?php endforeach; ?></section>

<section class="ai-card" id="model-plan"><h2><?= $tr('Modell über ein Abo verwenden','Use a model under a plan') ?></h2>
<p class="ai-hint"><?= $tr('Für ein abgedecktes Modell reserviert der Worker 0 USD zusätzlich. Gespeicherte Tokenpreise dienen als Vergleich.','For a covered model, the worker reserves 0 USD in additional charges. Saved token rates provide a price comparison.') ?></p>
<?php foreach ($planProviders as $id): $conn=$connections[$id];
$model = $id === $selectedProvider && in_array($selectedModel,$conn['models'],true) ? $selectedModel : '';
?>
<details class="ai-example"<?= $id===$selectedProvider ? ' open' : '' ?>><summary><?= $escape(AiConnectionStore::PRESETS[$id]['name']) ?></summary>
<form method="post" data-model-plan><?php $formToken(); ?><input type="hidden" name="action" value="plan"><input type="hidden" name="provider" value="<?= $id ?>">
<input type="hidden" name="revision" value="<?= $escape($conn['assignmentRevision']) ?>"><label class="ai-field"><?= $tr('Importiertes Modell','Imported model') ?>
<select name="model" required><option value=""><?= $tr('Modell wählen','Choose a model') ?></option><?php foreach ($conn['models'] as $m): ?><option value="<?= $escape($m) ?>"<?= $m===$model?' selected':'' ?>><?= $escape($m.' · '.(AiConnectionStore::modelBilling($id, $conn, $m) === 'subscription' ? $t('Abo / Flatrate') : $t('Nutzungsbasiert'))) ?></option><?php endforeach; ?></select></label>
<label class="usage-confirm"><input type="checkbox" name="confirmSubscription" value="1"> <?= $escape($t('ai.assignment.confirm_subscription')) ?></label>
<div class="ai-actions"><button class="ai-button ai-primary" name="mode" value="included"><?= $tr('Über Abo abrechnen','Use subscription') ?></button>
<button class="ai-button" name="mode" value="metered"><?= $tr('Tokenabrechnung verwenden','Use token billing') ?></button></div></form>
<?php if ($model): ?><p><a class="ai-text-link" href="/ai/connections/<?= $id ?>?<?= $escape(http_build_query(['step'=>'assign','model'=>$model,'role'=>'writer'])) ?>"><?= $tr('Modell einer Rolle zuordnen','Assign model to a role') ?> →</a></p><?php endif; ?>
</details><?php endforeach; ?>
<?php if (!$planProviders): ?><a class="ai-text-link" href="/ai/models#providers"><?= $tr('Zugang einrichten','Set up an account') ?> →</a><?php endif; ?>
</section>

<section class="ai-card"><h2><?= $tr('Lokale CLI-Nutzung','Local CLI usage') ?></h2><p class="ai-hint"><?= $tr('ccusage zählt die Tokens eines CLI-Profils über alle Projekte. Der API-Vergleich ist eine Schätzung. Jeder neue Import ersetzt den Tageswert derselben Quelle.','ccusage counts CLI profile tokens across projects. The API equivalent is an estimate. Each import replaces the same source’s daily total.') ?></p>
<?php if ($days): ?><div class="usage-table"><table><thead><tr><th scope="col"><?= $tr('Datum','Date') ?></th><th scope="col">CLI</th><th scope="col">Tokens</th><th scope="col"><?= $tr('API-Vergleich','API equivalent') ?></th></tr></thead><tbody>
<?php foreach ($days as $day): ?><tr><td><?= $escape($day['date']) ?></td><td><?= $escape(CcusageDaily::SOURCES[$day['source']]) ?></td><td><?= $escape(number_format($day['tokens'],0,'.',$locale==='de'?'.':',')) ?></td><td><?= $day['comparisonUsd']===null ? '—' : $escape(number_format($day['comparisonUsd'],2,$locale==='de'?',':'.','').' USD') ?></td></tr><?php endforeach; ?>
</tbody></table></div><?php endif; ?>
<details class="ai-example"<?= !$days?' open':'' ?>><summary><?= $tr('Tagesbericht importieren','Import daily report') ?></summary>
<p class="ai-hint"><?= $tr('Für das ausgewählte Profil einen Tagesexport als JSON erzeugen, zum Beispiel','Export daily JSON for the selected profile, for example') ?> <code>ccusage codex daily --json --offline</code>.</p>
<form method="post" enctype="multipart/form-data"><?php $formToken(); ?><input type="hidden" name="action" value="import"><label class="ai-field"><?= $tr('CLI-Profil','CLI profile') ?><select name="source"><?php foreach (CcusageDaily::SOURCES as $id=>$name): ?><option value="<?= $id ?>"><?= $name ?></option><?php endforeach; ?></select></label>
<label class="ai-field">JSON<input type="file" accept=".json,application/json" required name="report"></label><button class="ai-button"><?= $tr('Tageswerte importieren','Import daily totals') ?></button></form>
</details></section></div></main>
<?php
$pageContent = ob_get_clean();
require __DIR__.'/layout.php';
