<?php
$escape = static fn ($value) => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$title = $target === null ? $tr('Writer per CLI', 'Writer via CLI') : $tr('Reviewer per CLI', 'Reviewer via CLI');

$pageTitle = $title.' · '.\App\AppInfo::NAME;
$activeWorkspace = 'ai';
$workspaceSection = 'rounds';
$shellClass = 'ai-shell';
ob_start();
?>
<link rel="stylesheet" href="/css/ai-settings.css?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/css/ai-settings.css'), 0, 16) ?>"><link rel="stylesheet" href="/css/report-rounds.css?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/css/report-rounds.css'), 0, 16) ?>">
<?php
$pageHead = ob_get_clean();
ob_start();
?>
<main id="main" tabindex="-1" class="ai-main"><div class="ai-content report-rounds">
<a class="ai-back" href="<?= $escape($back) ?>">← <?= $tr('Zur Berichtsrunde', 'Back to report rounds') ?></a>
<header class="ai-heading"><h1><?= $escape($title) ?></h1></header>
<?php if ($error): ?><p class="ai-notice" data-tone="error" role="alert"><?= $escape($error) ?></p><?php endif; ?>
<?php if (empty($queuedJob)): ?><section class="ai-card">
<?php if (!$choices): ?>
<p><?= $tr('Hinterlege zuerst eine CLI-Verbindung mit importierten Modell-IDs.', 'First set up a CLI connection with imported model IDs.') ?></p>
<p><a href="/ai/models?role=<?= $target === null ? 'writer' : 'reviewer' ?>#role-<?= $target === null ? 'writer' : 'reviewer' ?>"><?= $tr('Modell hinzufügen', 'Add model') ?></a></p>
<?php else: ?>
<form action="<?= $escape($path) ?>" method="get">
<input type="hidden" name="lang" value="<?= $escape($language) ?>">
<?php if ($round !== null): ?><input type="hidden" name="round" value="<?= $escape($round) ?>"><?php endif; ?>
<?php if ($target !== null): ?><input type="hidden" name="target" value="<?= $escape($target) ?>"><?php endif; ?>
<label><?= $tr('Angemeldetes CLI-Programm und exakte Modell-ID', 'Signed-in CLI program and exact model ID') ?>
<select name="selection" required>
<?php $selection = $selected !== '' ? $selected : $suggested; ?>
<option value="" disabled <?= !isset($choices[$selection]) ? 'selected' : '' ?>><?= $tr('Programm und Modell auswählen', 'Select program and model') ?></option>
<?php foreach ([true => $tr('Dieser Rolle zugeordnet', 'Assigned to this role'), false => $tr('Weitere importierte Modelle', 'Other imported models')] as $assigned => $label):
    $group = array_filter($choices, static fn ($choice) => $choice['assigned'] === (bool)$assigned);
    if (!$group) continue; ?>
<optgroup label="<?= $escape($label) ?>"><?php foreach ($group as $key => $choice): ?>
<option value="<?= $escape($key) ?>" <?= $key === $selection ? 'selected' : '' ?>><?= $escape($choice['name'].' · '.$choice['model']) ?><?= $key === $suggested ? ' · '.$tr('Standard', 'Default') : ($choice['preferred'] ? ' · '.$tr('bevorzugt', 'preferred') : '') ?></option>
<?php endforeach; ?></optgroup>
<?php endforeach; ?>
</select></label>
<button><?= $tr('Prompt vorbereiten', 'Prepare prompt') ?></button>
</form>
<?php endif; ?>
</section><?php endif; ?>
<?php if ($prompt !== ''): ?><section class="ai-card">
<h2><?= $tr('Prompt für die CLI', 'CLI prompt') ?></h2>
<p><?= $tr('Öffne eine neue Sitzung im ausgewählten, angemeldeten CLI-Programm. Wähle dort die angegebene Modell-ID und füge den Prompt ein.', 'Open a new session in the selected, signed-in CLI program. Select the specified model ID there and paste the prompt.') ?></p>
<p><?= $escape($choices[$selected]['name'].' · '.$choices[$selected]['model']) ?> · <?= !empty($choices[$selected]['included']) ? $tr('Im Abo enthalten','Included in plan') : $tr('Kosten unbekannt', 'Cost unknown') ?></p>
<?php if ($target !== null): ?><p><?= $tr('Zielrevision', 'Target revision') ?> <code><?= $escape($target) ?></code></p><?php endif; ?>
<label><?= $tr('Prompt zum Kopieren', 'Prompt to copy') ?><textarea rows="10" readonly spellcheck="false"><?= $escape($prompt) ?></textarea></label>
<form action="<?= $escape($path) ?>" method="post">
<?php foreach (['_token' => $token] + $fields as $name => $value): ?>
<input type="hidden" name="<?= $escape($name) ?>" value="<?= $escape($value) ?>">
<?php endforeach; ?>
<label><?= $tr('JSON-Antwort aus der CLI', 'JSON response from the CLI') ?><textarea name="answer" rows="8" required spellcheck="false"><?= $escape($answer) ?></textarea></label>
<button><?= $tr('Antwort prüfen und speichern', 'Validate and save response') ?></button>
</form>
</section><?php endif; ?>
</div></main>
<?php
$pageContent = ob_get_clean();
require __DIR__.'/layout.php';
