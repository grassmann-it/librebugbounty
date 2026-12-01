<?php
use App\Service\ReportRoundAdapter;

$escape = static fn (mixed $value) => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$title = $tr('Systemprompt', 'System prompt');
$kinds = $role === 'writer' ? ['writer'=>$tr('Entwurf', 'Draft'), 'revision'=>$tr('Überarbeitung', 'Revision')] : ['review'=>$tr('Textprüfung', 'Draft review')];
$roleName = $role === 'writer' ? $tr('Entwurf schreiben', 'Draft writing') : $tr('Textprüfung', 'Draft review');
$countLabel = $tr('{count} von {max} Zeichen', '{count} of {max} characters');
$characterCount = intdiv(strlen(mb_convert_encoding($custom, 'UTF-16LE', 'UTF-8')), 2);

$pageTitle = $title.' · '.\App\AppInfo::NAME;
$activeWorkspace = 'ai';
$workspaceSection = 'models';
$shellClass = 'ai-shell';
ob_start();
?>
<link rel="stylesheet" href="/css/ai-settings.css?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/css/ai-settings.css'), 0, 16) ?>"><link rel="stylesheet" href="/css/ai-roles.css?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/css/ai-roles.css'),0,16) ?>">
<script defer src="/js/ai-roles.js?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/js/ai-roles.js'),0,16) ?>"></script>
<?php
$pageHead = ob_get_clean();
ob_start();
?>
<main id="main" tabindex="-1" class="ai-main"><div class="ai-content ai-prompt-editor">
<a class="ai-back" href="/ai/models#role-<?= $role ?>">← <?= $escape($t('Modelle & Routen')) ?></a>
<header class="ai-heading"><div><h1><?= $escape($title) ?></h1><p><?= $escape($roleName.' · '.$model.' · '.$providerName) ?></p></div></header>
<?php if ($error): ?><p class="ai-notice" data-tone="error" role="alert"><?= $escape($error) ?></p>
<?php elseif ($saved): ?><p class="ai-notice" data-tone="success" role="status"><?= $tr('Systemprompt gespeichert.', 'System prompt saved.') ?></p><?php endif; ?>
<div class="prompt-columns">
<form method="post" action="<?= $escape($path) ?>" class="ai-card" data-prompt-editor
    data-confirm-replace="<?= $escape($tr('Vorhandene Anweisungen durch die Stilvorlage ersetzen?', 'Replace the current instructions with the style suggestion?')) ?>">
    <input type="hidden" name="_token" value="<?= $escape($token) ?>"><input type="hidden" name="revision" value="<?= $escape($revision) ?>">
    <h2><label for="role-prompt"><?= $tr('Eigene Anweisungen', 'Custom instructions') ?></label></h2>
    <p class="ai-hint" id="prompt-help"><?= $tr('Gilt für Aufträge dieser Rolle und dieses Modells in der gesamten Installation. Persönliche Beispiele wählst du beim Einreihen eines Auftrags.', 'Applies across this installation to jobs for this role and model. Choose personal examples when queueing a job.') ?></p>
    <textarea id="role-prompt" name="prompt" rows="8" maxlength="2000" aria-describedby="prompt-help prompt-count"><?= $escape($custom) ?></textarea>
    <p class="ai-hint" id="prompt-count" data-prompt-count data-label="<?= $escape($countLabel) ?>"><?= $escape(strtr($countLabel, ['{count}'=>$characterCount, '{max}'=>2000])) ?></p>
    <?php if ($examples): ?><details><summary><?= $tr('Stilvorlage übernehmen', 'Use a style suggestion') ?></summary>
    <?php foreach ($examples as $lang=>$example): ?><div class="prompt-suggestion"><p><?= $escape($example) ?></p>
        <button type="button" class="lbb-btn lbb-btn--small" data-style-example="<?= $escape($example) ?>"><?= $lang === 'de' ? 'Deutsch' : 'English' ?> · <?= $tr('Einsetzen', 'Use') ?></button></div><?php endforeach; ?></details><?php endif; ?>
    <p class="ai-hint"><?= $tr('Wartende Aufträge mit einer geänderten Modellkonfiguration brauchen eine neue Freigabe.', 'Queued jobs whose model configuration changes require fresh approval.') ?></p>
    <button type="submit" class="ai-button"><?= $tr('Prompt speichern', 'Save prompt') ?></button>
</form>
<section class="ai-card prompt-preview"><h2><?= $tr('Vollständiger Systemprompt', 'Full system prompt') ?></h2>
    <p class="ai-hint"><?= $tr('Vorschau des festen Ausgabeformats und deiner Anweisungen. Speichern übernimmt die Änderung für neue Aufträge.', 'Preview of the required output format and your instructions. Save to apply changes to new jobs.') ?></p>
    <?php foreach ($kinds as $kind=>$label): ?><details <?= $kind !== 'revision' ? 'open' : '' ?>><summary><?= $label ?></summary>
    <pre data-effective-prompt data-base="<?= $escape(ReportRoundAdapter::instruction($kind)) ?>" data-separator="<?= $escape(ReportRoundAdapter::STYLE_SEPARATOR) ?>"><?= $escape(ReportRoundAdapter::profileInstruction($profile,$kind)) ?></pre></details><?php endforeach; ?>
</section></div></div></main>
<?php
$pageContent = ob_get_clean();
require __DIR__.'/layout.php';
