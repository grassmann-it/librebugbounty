<?php
use App\Service\EmailWritingBlocks;
use App\Service\EmailWritingProfileService;

/** @var array $profiles */
/** @var ?array $selectedProfile */
/** @var array $formValues */
/** @var array $errors */
/** @var array $connection */
$escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$de = $locale === 'de';
$copy = $de ? [
    'title'=>'Persönliche Schreibprofile', 'eyebrow'=>'Deine Schreibumgebung',
    'profiles'=>'Schreibprofile', 'profilesHelp'=>'Wähle ein Profil zum Ansehen oder Bearbeiten. Im E-Mail-Editor kannst du für jeden Entwurf ein anderes wählen.',
    'new'=>'Neues Profil', 'edit'=>'Profil bearbeiten', 'builtin'=>'Integriertes Profil', 'default'=>'Standard', 'archived'=>'Archiviert', 'archivedList'=>'Archivierte Profile',
    'version'=>'Version', 'examplesCount'=>'Beispielmails', 'exampleCount'=>'Beispielmail', 'name'=>'Profilname', 'nameHelp'=>'Ein kurzer Name, der im E-Mail-Editor wiedererkennbar ist.',
    'instructions'=>'Eigene Anweisungen',
    'instructionsPlaceholder'=>'Zum Beispiel: Kurz und sachlich schreiben, ohne dramatische Formulierungen. Mit einer freundlichen Bitte um Rückmeldung abschließen.',
    'examples'=>'Beispielmails',
    'example'=>'Beispiel', 'optional'=>'optional', 'exampleName'=>'Bezeichnung', 'exampleText'=>'Beispieltext',
    'create'=>'Profil anlegen', 'save'=>'Neue Version speichern', 'saveHelp'=>'Vorherige Versionen bleiben erhalten. Geänderte Profile erfordern eine neue Vorschau im E-Mail-Editor.',
    'setDefault'=>'Als Standard wählen', 'archive'=>'Profil archivieren', 'archiveHelp'=>'Archivieren entfernt das Profil aus der Auswahl für neue Entwürfe. Die bisherigen Versionen bleiben gespeichert.', 'archiveDefault'=>'Wähle vor dem Archivieren ein anderes Standardprofil.',
    'builtinHelp'=>'Dieses integrierte Profil ist unveränderlich. Es nutzt die festen Schreibregeln der Anwendung und enthält keine persönlichen Beispiele. Lege für deinen eigenen Stil ein neues Profil an.',
    'archivedHelp'=>'Dieses Profil ist archiviert und kann für neue Entwürfe nicht gewählt werden. Sein letzter Stand bleibt hier lesbar.',
    'retainedTitle'=>'Nicht gespeicherte Änderungen', 'archivedConflict'=>'Das Profil wurde inzwischen archiviert. Deine eingegebenen Texte bleiben hier zum Kopieren erhalten; diese Fassung kann nicht mehr in das archivierte Profil gespeichert werden.',
    'error'=>'Das Profil wurde nicht gespeichert.', 'errorHelp'=>'Prüfe die Hinweise. Deine eingegebenen Texte bleiben erhalten.',
    'connection'=>'Verbindung für E-Mail-Entwürfe', 'provider'=>'Anbieter', 'model'=>'Modell', 'reasoning'=>'Reasoning', 'configured'=>'API-Schlüssel eingerichtet', 'unconfigured'=>'API-Schlüssel fehlt',
    'connectionHelp'=>'Die Verbindung wird auf dem Server eingerichtet. Hier werden keine Zugangsdaten angezeigt oder im Browser gespeichert. Ohne API-Schlüssel kannst du im E-Mail-Editor weiterhin ohne KI beginnen.',
    'connectionDocs'=>'Einrichtung und Datenumfang nachlesen', 'noExamples'=>'Keine Beispielmails hinterlegt.', 'emptyInstructions'=>'Keine zusätzlichen Anweisungen.',
    'hunter'=>'Kontaktsuche · Hunter.io', 'hunterHelp'=>'Eine Suche startest du ausdrücklich im Fall. Dabei werden Domain und mögliche Kontingentkosten angezeigt. Vorschläge ersetzen keinen von dir gewählten Meldeweg.', 'hunterSetup'=>'Der Einrichtungsassistent verwaltet den Hunter-Schlüssel. Das Öffnen dieser Seite startet keine Suche.',
    'history'=>'Versionsverlauf', 'historyHelp'=>'Die letzten höchstens 20 Versionen, nur lesend. Ältere Versionen bleiben gespeichert. Die Inhalte hier ändern weder dein Profil noch den aktuellen Entwurf.', 'historyCurrent'=>'Aktuelle Version', 'savedAt'=>'Gespeichert',
] : [
    'title'=>'Personal writing profiles', 'eyebrow'=>'Your writing workspace',
    'profiles'=>'Writing profiles', 'profilesHelp'=>'Choose a profile to view or edit. You can select a different one for each draft in the email editor.',
    'new'=>'New profile', 'edit'=>'Edit profile', 'builtin'=>'Built-in profile', 'default'=>'Default', 'archived'=>'Archived', 'archivedList'=>'Archived profiles',
    'version'=>'Version', 'examplesCount'=>'example emails', 'exampleCount'=>'example email', 'name'=>'Profile name', 'nameHelp'=>'A short name you can recognize in the email editor.',
    'instructions'=>'Your instructions',
    'instructionsPlaceholder'=>'For example: Keep the message brief and factual, without dramatic language. End with a friendly request for a response.',
    'examples'=>'Example emails',
    'example'=>'Example', 'optional'=>'optional', 'exampleName'=>'Label', 'exampleText'=>'Example text',
    'create'=>'Create profile', 'save'=>'Save new version', 'saveHelp'=>'Previous versions are kept. Changed profiles require a new preview in the email editor.',
    'setDefault'=>'Set as default', 'archive'=>'Archive profile', 'archiveHelp'=>'Archiving removes the profile from selection for new drafts. Previous versions remain stored.', 'archiveDefault'=>'Choose a different default profile before archiving this one.',
    'builtinHelp'=>'This built-in profile cannot be changed. It uses the application’s fixed writing rules and contains no personal examples. Create a new profile for your own style.',
    'archivedHelp'=>'This profile is archived and cannot be selected for new drafts. Its last version remains readable here.',
    'retainedTitle'=>'Unsaved changes', 'archivedConflict'=>'This profile was archived in the meantime. The text you entered remains available here to copy; it can no longer be saved into the archived profile.',
    'error'=>'The profile was not saved.', 'errorHelp'=>'Review the messages. The text you entered has been kept.',
    'connection'=>'Connection for email drafts', 'provider'=>'Provider', 'model'=>'Model', 'reasoning'=>'Reasoning', 'configured'=>'API key configured', 'unconfigured'=>'API key missing',
    'connectionHelp'=>'The connection is configured on the server. Credentials are not shown or stored in the browser here. Without an API key, you can still start without AI in the email editor.',
    'connectionDocs'=>'Read setup and data-sharing details', 'noExamples'=>'No example emails saved.', 'emptyInstructions'=>'No additional instructions.',
    'hunter'=>'Contact lookup · Hunter.io', 'hunterHelp'=>'Start a search explicitly from a case, where the domain and possible credit usage are shown. Suggestions do not replace your selected contact route.', 'hunterSetup'=>'Manage the Hunter key in the connection wizard. Opening this page does not start a search.',
    'history'=>'Revision history', 'historyHelp'=>'Up to the 20 most recent versions, read-only. Older versions remain stored. Content shown here does not change your profile or current draft.', 'historyCurrent'=>'Current version', 'savedAt'=>'Saved',
];
$profiles = is_array($profiles ?? null) ? $profiles : [];
$selectedProfile = is_array($selectedProfile ?? null) ? $selectedProfile : null;
$formValues = is_array($formValues ?? null) ? $formValues : [];
$errors = is_array($errors ?? null) ? $errors : [];
$importPreview = $import['preview'] ?? null;
$profileId = (string) ($formValues['profileId'] ?? $selectedProfile['id'] ?? '');
$revision = (string) ($formValues['revision'] ?? $selectedProfile['revision'] ?? '0');
$name = (string) ($formValues['name'] ?? $selectedProfile['name'] ?? '');
$instructions = (string) ($formValues['instructions'] ?? $selectedProfile['instructions'] ?? '');
$examples = $selectedProfile['examples'] ?? [];
$exampleNames = $formValues['example_names'] ?? array_column($examples, 'name');
$exampleTexts = $formValues['example_texts'] ?? array_column($examples, 'text');
$modeLabels = [
    EmailWritingProfileService::WITH_EXAMPLES => $t('Mit Beispielen'),
    EmailWritingProfileService::STRUCTURE_ONLY => $t('Nur Aufbau-Prompt'),
];
$mode = $formValues['mode'] ?? EmailWritingProfileService::WITH_EXAMPLES;
$blocks = $formValues['blocks'] ?? [];
$blockPositionLabels = ['start' => $t('Am Anfang'), 'opening' => $t('Vor dem Fachteil'), 'closing' => $t('Nach dem Schluss')];
$instructionsHelp = $t('Beschreibe Ton, Anrede und Aufbau für Betreff, Einleitung und Schluss. Den Fachteil setzt die Anwendung ein.');
$previewDraft = ['opening' => $t('Guten Tag, ich möchte Ihnen einen Sicherheitsbefund melden.'),
    'closing' => $t('Vielen Dank für Ihre Rückmeldung.')];
$previewTechnical = $t('Hier stehen der ausgewählte Befund und der Originalnachweis.');
$previewReplacements = EmailWritingBlocks::values($t('Beispielbetrieb'), 'example.org', $t('Beispielbefund'));
$previewBlocks = array_filter($blocks, static fn (array $block): bool =>
    trim($block['name'] ?? '') !== '' && trim($block['text'] ?? '') !== '' && isset($blockPositionLabels[$block['position'] ?? '']));
$isBuiltin = $profileId === 'builtin';
$isArchived = (bool) ($selectedProfile['archived'] ?? false);
$retainedEdit = $retainedEdit ?? ($errors !== [] && (array_key_exists('name', $formValues) || array_key_exists('instructions', $formValues) || array_key_exists('example_texts', $formValues)));
$editable = !$isBuiltin && (!$isArchived || $retainedEdit);
$isDefault = (bool) ($selectedProfile['isDefault'] ?? false);
$profileHistory = is_array($profileHistory ?? null) ? $profileHistory : [];
$activeProfiles = array_filter($profiles, static fn (array $profile): bool => !($profile['archived'] ?? false));
$archivedProfiles = array_filter($profiles, static fn (array $profile): bool => (bool) ($profile['archived'] ?? false));
$languageReturnPath = $profileId !== '' ? '/settings/ai?profile='.rawurlencode($profileId) : '/settings/ai?new=1';
$fieldError = static function (string $key) use ($errors): ?string { return isset($errors[$key]) && is_string($errors[$key]) ? $errors[$key] : null; };
$errorAttributes = static function (string $key, string $helpId) use ($fieldError, $escape): string { return ' aria-describedby="'.$escape($helpId.($fieldError($key) !== null ? ' ai-'.$key.'-error' : '')).'"'.($fieldError($key) !== null ? ' aria-invalid="true"' : ''); };
$renderProfile = static function (array $profile) use ($escape, $copy, $profileId): void {
    $id = (string) $profile['id'];
    ?>
    <li><a href="/settings/ai?profile=<?= $escape(rawurlencode($id)) ?>"<?= $id === $profileId ? ' aria-current="page"' : '' ?>>
      <strong><?= $escape($id === 'builtin' ? $copy['builtin'] : $profile['name']) ?></strong>
      <span class="ai-profile-meta"><span><?= $escape($copy['version']) ?> <?= $escape($profile['revision']) ?></span><span><?= $escape($profile['exampleCount'] ?? 0) ?> <?= $escape(($profile['exampleCount'] ?? 0) === 1 ? $copy['exampleCount'] : $copy['examplesCount']) ?></span>
      <?php if ($profile['isDefault'] ?? false): ?><span class="ai-pill"><?= $escape($copy['default']) ?></span><?php endif; ?>
      <?php if ($profile['archived'] ?? false): ?><span class="ai-pill"><?= $escape($copy['archived']) ?></span><?php endif; ?></span>
    </a></li>
    <?php
};

$pageTitle = $copy['title'].' · '.\App\AppInfo::NAME;
$activeWorkspace = 'ai';
$workspaceSection = 'profiles';
$shellClass = 'ai-shell';
$bodyAttributes = ['data-ai-settings' => true];
ob_start();
?>
<link rel="stylesheet" href="/css/ai-settings.css?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/css/ai-settings.css'), 0, 16) ?>">
<script src="/js/ai-settings.js?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/js/ai-settings.js'), 0, 16) ?>" defer></script>
<script>
document.addEventListener('click', (event) => {
    const button = event.target.closest('[data-confirm-remove-block]');
    if (!button) return;
    const block = button.closest('[data-writing-block]');
    const hasContent = block.querySelector('[data-block-name]').value || block.querySelector('[data-block-text]').value;
    if (hasContent && !window.confirm(button.dataset.confirmRemoveBlock)) event.stopPropagation();
}, true);
</script>
<?php
$pageHead = ob_get_clean();
ob_start();
?>
    <main id="main" tabindex="-1" class="ai-main"><div class="ai-content">
      <header class="ai-heading"><div><p class="studio-eyebrow"><?= $escape($copy['eyebrow']) ?></p><h1><?= $escape($copy['title']) ?></h1><p><?= $escape($t('Schreibprofile, Beispielmails und die Standardauswahl gelten für diese Installation.')) ?></p></div></header>
      <?php if (is_string($message ?? null) && $message !== ''): ?><p class="ai-notice" data-tone="success" role="status"><?= $escape($message) ?></p><?php endif; ?>
      <?php if (isset($errors['import'])): ?><p class="ai-notice" data-tone="error" role="alert" tabindex="-1" data-ai-errors><?= $escape($errors['import']) ?></p>
      <?php elseif ($errors !== []): ?><div class="ai-notice" data-tone="error" role="alert" tabindex="-1" data-ai-errors><strong><?= $escape($copy['error']) ?></strong><p><?= $escape($copy['errorHelp']) ?></p><ul><?php foreach ($errors as $error): if (is_string($error)): ?><li><?= $escape($error) ?></li><?php endif; endforeach; ?></ul></div><?php endif; ?>
      <?php if ($canAdoptLegacyDefault): ?>
        <form action="/settings/ai" method="post">
          <input type="hidden" name="_token" value="<?= $escape($csrfToken) ?>">
          <input type="hidden" name="action" value="adopt_legacy_default">
          <button class="ai-button" type="submit"><?= $escape($t('Bisheriges Standardprofil übernehmen')) ?></button>
        </form>
      <?php endif; ?>
      <?php if ($importPreview !== null): ?>
      <section class="ai-card" aria-labelledby="ai-import-title">
        <h2 id="ai-import-title"><?= $escape($t('Importvorschau')) ?></h2>
        <?php foreach ($importPreview as $pendingProfile): ?>
        <div class="ai-example">
        <?php if ($pendingProfile['reused']): ?>
          <p class="ai-notice"><?= $escape($t('Vorhandenes Schreibprofil erkannt. Die gespeicherte Version bleibt erhalten.')) ?></p>
          <p><?= $escape($t('Version {revision} · {status}', [
              'revision' => $pendingProfile['revision'],
              'status' => $pendingProfile['archived'] ? $t('Archiviert') : $t('Aktiv'),
          ])) ?></p>
        <?php endif; ?>
        <h3><?= $escape($pendingProfile['name']) ?></h3>
        <?php if (!$pendingProfile['reused']): ?>
        <p><?= $escape($modeLabels[$pendingProfile['mode'] ?? EmailWritingProfileService::WITH_EXAMPLES]) ?><?= !empty($pendingProfile['compactContext']) ? ' · '.$escape($t('Kontext kürzen')) : '' ?></p>
        <div class="ai-field"><h4><?= $escape($t('Eigene Anweisungen')) ?></h4><div class="ai-readonly-text"><?= $escape($pendingProfile['instructions'] !== '' ? $pendingProfile['instructions'] : $t('Keine zusätzlichen Anweisungen.')) ?></div></div>
        <?php foreach ($pendingProfile['blocks'] ?? [] as $block): ?>
            <div class="ai-history-example"><strong><?= $escape($block['name'].' · '.$blockPositionLabels[$block['position']]) ?></strong><p class="ai-readonly-text"><?= $escape($block['text']) ?></p></div>
        <?php endforeach; ?>
        <h4><?= $escape($t('Beispielmails')) ?></h4>
        <?php if ($pendingProfile['examples'] === []): ?><p class="ai-hint"><?= $escape($t('Keine Beispielmails hinterlegt.')) ?></p><?php endif; ?>
        <?php foreach ($pendingProfile['examples'] as $example): ?>
            <div class="ai-history-example"><strong><?= $escape($example['name']) ?></strong><p class="ai-readonly-text"><?= $escape($example['text']) ?></p></div>
        <?php endforeach; ?>
        <?php endif; ?>
        </div>
        <?php endforeach; ?>
        <?php if (count($importPreview) === 1 && $importPreview[0]['reused']): ?>
          <div class="ai-actions">
            <a class="ai-button ai-primary" href="/settings/ai?profile=<?= $escape(rawurlencode($importPreview[0]['id'])) ?>"><?= $escape($t('Schreibprofil öffnen')) ?></a>
            <a class="ai-button" href="/settings/ai"><?= $escape($t('Import abbrechen')) ?></a>
          </div>
        <?php else: ?>
          <form method="post" action="/settings/ai">
            <input type="hidden" name="_token" value="<?= $escape($csrfToken) ?>"><input type="hidden" name="action" value="import_confirm">
            <input type="hidden" name="preview_hash" value="<?= $escape($import['hash']) ?>">
            <div class="ai-actions"><button type="submit" class="ai-button ai-primary"><?= $escape($t(count($importPreview) > 1 ? 'Import bestätigen' : 'Schreibprofil importieren')) ?></button><a class="ai-button" href="/settings/ai"><?= $escape($t('Import abbrechen')) ?></a></div>
          </form>
        <?php endif; ?>
      </section>
      <?php else: ?>
      <div class="ai-layout">
        <aside class="ai-card ai-profiles" aria-labelledby="ai-profiles-title"><h2 id="ai-profiles-title"><?= $escape($copy['profiles']) ?></h2><p class="ai-hint"><?= $escape($copy['profilesHelp']) ?></p>
          <ul class="ai-profile-list"><?php foreach ($activeProfiles as $profile) $renderProfile($profile); ?></ul>
          <a class="ai-button<?= $profileId === '' ? ' ai-primary' : '' ?>" href="/settings/ai?new=1"<?= $profileId === '' ? ' aria-current="page"' : '' ?>>+ <?= $escape($copy['new']) ?></a>
          <?php if ($available ?? false): ?>
          <details class="ai-secondary-actions"<?= isset($errors['import']) ? ' open' : '' ?>><summary><?= $escape($t('Schreibprofil importieren')) ?></summary>
            <form method="post" action="/settings/ai" enctype="multipart/form-data">
              <input type="hidden" name="_token" value="<?= $escape($csrfToken) ?>"><input type="hidden" name="action" value="import_preview">
              <div class="ai-field"><label for="writing-import-file"><?= $escape($t('JSON-Datei hochladen')) ?></label><input id="writing-import-file" name="import_file" type="file" accept=".json,application/json"></div>
              <div class="ai-field"><label for="writing-import-json"><?= $escape($t('Oder JSON einfügen')) ?></label><textarea id="writing-import-json" name="import_json" rows="5" aria-describedby="writing-import-format"><?= $escape($import['json'] ?? '') ?></textarea>
                <p class="ai-hint" id="writing-import-format"><?= $escape($t('JSON akzeptiert ein Profil oder eine Liste von Profilen mit name, instructions und examples. Optional sind modus, bausteine und compactContext.')) ?></p>
              </div>
              <button type="submit" class="ai-button"><?= $escape($t('Importvorschau anzeigen')) ?></button>
            </form>
            <form method="post" action="/settings/ai" class="ai-secondary-actions">
              <input type="hidden" name="_token" value="<?= $escape($csrfToken) ?>"><input type="hidden" name="action" value="import_seed">
              <button type="submit" class="ai-button"><?= $escape($t('Generisches Profil ansehen')) ?></button>
            </form>
          </details>
          <details class="ai-secondary-actions"<?= $limitValues !== [] ? ' open' : '' ?>>
            <summary><?= $escape($t('Grenzen für Schreibprofile')) ?></summary>
            <form method="post" action="/settings/ai">
              <input type="hidden" name="_token" value="<?= $escape($csrfToken) ?>"><input type="hidden" name="action" value="writing_limits"><input type="hidden" name="profileId" value="<?= $escape($profileId) ?>">
              <?php foreach ([
                  'writing.instruction_length' => $t('Zeichen je Anweisung'),
                  'writing.example_count' => $t('Beispiele je Profil'),
                  'writing.example_length' => $t('Zeichen je Beispiel'),
              ] as $key => $label): $range = $limits[$key]; ?>
                <div class="ai-field">
                  <label for="<?= $escape($key) ?>"><?= $escape($label) ?></label>
                  <input type="number" id="<?= $escape($key) ?>" name="limits[<?= $escape($key) ?>]" required min="<?= $range['min'] ?>" max="<?= $range['max'] ?>"
                    value="<?= $escape($limitValues[$key] ?? $range['value']) ?>"<?= $errorAttributes($key, $key.'-help') ?>>
                  <p class="ai-hint" id="<?= $escape($key.'-help') ?>"><?= $escape($t('Standard {default} · Bereich {min}–{max}', $range)) ?></p>
                  <?php if (isset($errors[$key])): ?><p class="ai-field-error" id="<?= $escape('ai-'.$key.'-error') ?>"><?= $escape($errors[$key]) ?></p><?php endif; ?>
                </div>
              <?php endforeach; ?>
              <button class="ai-button" type="submit"><?= $escape($t('Grenzen speichern')) ?></button>
            </form>
          </details>
          <?php endif; ?>
          <?php if ($archivedProfiles !== []): ?><details class="ai-secondary-actions"<?= $isArchived ? ' open' : '' ?>><summary><?= $escape($copy['archivedList']) ?> (<?= count($archivedProfiles) ?>)</summary><ul class="ai-profile-list"><?php foreach ($archivedProfiles as $profile) $renderProfile($profile); ?></ul></details><?php endif; ?>
        </aside>
        <div>
          <section class="ai-card" aria-labelledby="ai-profile-title">
            <header class="ai-editor-heading"><h2 id="ai-profile-title"><?= $escape($isBuiltin ? $copy['builtin'] : ($profileId === '' ? $copy['new'] : ($isArchived ? ($retainedEdit ? $copy['retainedTitle'] : $name) : $copy['edit']))) ?></h2><?php if ($profileId !== ''): ?><span class="ai-pill"><?= $escape($copy['version']) ?> <?= $escape($revision) ?></span><?php endif; ?></header>
            <?php if ($editable): ?>
              <?php if ($isArchived): ?><p class="ai-notice"><?= $escape($copy['archivedConflict']) ?></p><?php endif; ?>
              <form action="/settings/ai" method="post" data-ai-profile-form data-unsaved="<?= $retainedEdit ? 'true' : 'false' ?>">
                <input type="hidden" name="_token" value="<?= $escape($csrfToken) ?>"><input type="hidden" name="action" value="<?= $profileId === '' ? 'create' : 'update' ?>"><input type="hidden" name="profileId" value="<?= $escape($profileId) ?>"><input type="hidden" name="revision" value="<?= $escape($revision) ?>">
                <div class="ai-field"><label for="ai-name"><?= $escape($copy['name']) ?></label><input id="ai-name" name="name" value="<?= $escape($name) ?>" maxlength="80" required autocomplete="off"<?= $errorAttributes('name', 'ai-name-help') ?>><p class="ai-hint" id="ai-name-help"><?= $escape($copy['nameHelp']) ?></p><?php if ($fieldError('name') !== null): ?><p class="ai-field-error" id="ai-name-error"><?= $escape($fieldError('name')) ?></p><?php endif; ?></div>
                <div class="ai-field"><label for="ai-writing-mode"><?= $escape($t('Schreibmodus')) ?></label>
                  <select name="mode" id="ai-writing-mode" aria-describedby="ai-writing-mode-help"><?php foreach ($modeLabels as $value => $label): ?>
                    <option value="<?= $escape($value) ?>"<?= $mode === $value ? ' selected' : '' ?>><?= $escape($label) ?></option>
                  <?php endforeach; ?></select>
                  <p class="ai-hint" id="ai-writing-mode-help"><?= $escape($t('Beide Modi nutzen die Anweisungen und Bausteine. Mit Beispielen erhält das Modell zusätzlich gefilterte Auszüge.')) ?></p>
                </div>
                <input type="hidden" name="compactContext" value="0"><label><input type="checkbox" name="compactContext" value="1"<?= !empty($formValues['compactContext']) ? ' checked' : '' ?> aria-describedby="ai-compact-context-help"> <?= $escape($t('Kontext kürzen')) ?></label>
                <p class="ai-hint" id="ai-compact-context-help"><?= $escape($t('Beim Modellaufruf bleiben Fallmerkmale ausgeblendet. Die vollständigen Belege bleiben in der montierten Mail erhalten.')) ?></p>
                <div class="ai-field"><label for="ai-instructions"><?= $escape($copy['instructions']) ?></label><textarea id="ai-instructions" name="instructions" rows="6" maxlength="<?= $limits['writing.instruction_length']['value'] ?>" placeholder="<?= $escape($copy['instructionsPlaceholder']) ?>"<?= $errorAttributes('instructions', 'ai-instructions-help') ?>><?= $escape($instructions) ?></textarea><p class="ai-hint" id="ai-instructions-help"><?= $escape($instructionsHelp) ?></p><?php if ($fieldError('instructions') !== null): ?><p class="ai-field-error" id="ai-instructions-error"><?= $escape($fieldError('instructions')) ?></p><?php endif; ?></div>
                <section class="ai-examples" aria-labelledby="ai-examples-title"><h3 id="ai-examples-title"><?= $escape($copy['examples']) ?></h3><p class="ai-hint" id="ai-examples-help"><?= $escape($t('Verwende synthetische Beispiele mit Platzhaltern. Die Texte bleiben bei einem Moduswechsel gespeichert.')) ?></p>
                  <?php for ($index = 0, $count = max($limits['writing.example_count']['value'], count($exampleNames), count($exampleTexts)); $index < $count; ++$index): $exampleName = (string) ($exampleNames[$index] ?? ''); $exampleText = (string) ($exampleTexts[$index] ?? ''); ?>
                    <details class="ai-example"<?= $exampleName !== '' || $exampleText !== '' || isset($errors['examples']) ? ' open' : '' ?>>
                      <summary><?= $escape($copy['example']) ?> <?= $index + 1 ?><?= $exampleName !== '' ? ' · '.$escape($exampleName) : ' · '.$escape($copy['optional']) ?></summary>
                      <div class="ai-field"><label for="ai-example-name-<?= $index ?>"><?= $escape($copy['exampleName']) ?></label><input id="ai-example-name-<?= $index ?>" name="example_names[]" value="<?= $escape($exampleName) ?>" maxlength="80" autocomplete="off"></div>
                      <div class="ai-field"><label for="ai-example-text-<?= $index ?>"><?= $escape($copy['exampleText']) ?></label><textarea id="ai-example-text-<?= $index ?>" name="example_texts[]" rows="7" maxlength="<?= $limits['writing.example_length']['value'] ?>" aria-describedby="ai-examples-help"><?= $escape($exampleText) ?></textarea></div>
                    </details>
                  <?php endfor; ?>
                  <?php if ($fieldError('examples') !== null): ?><p class="ai-field-error" id="ai-examples-error"><?= $escape($fieldError('examples')) ?></p><?php endif; ?>
                </section>
                <section class="ai-examples" aria-labelledby="ai-blocks-title">
                  <h3 id="ai-blocks-title"><?= $escape($t('Feste Bausteine')) ?></h3>
                  <p class="ai-hint" id="ai-blocks-help"><?= $escape($t('Bausteine erscheinen wortgetreu an der gewählten Position. URLs und E-Mail-Adressen sind erlaubt. Die Anwendung ersetzt {betreiber}, {domain} und {fund} mit Angaben aus dem aktuellen Fall.')) ?></p>
                  <?php for ($index = 0; $index < EmailWritingProfileService::MAX_BLOCKS; ++$index): $block = $blocks[$index] ?? []; $filled = ($block['name'] ?? '') !== '' || ($block['text'] ?? '') !== ''; ?>
                    <details class="ai-example" data-writing-block<?= $filled ? ' open' : '' ?>>
                      <summary><?= $escape(($block['name'] ?? '') !== '' ? $block['name'] : $t('Baustein')) ?></summary>
                      <div class="ai-field"><label for="ai-block-name-<?= $index ?>"><?= $escape($t('Slot-Name')) ?></label>
                        <input id="ai-block-name-<?= $index ?>" name="blocks[<?= $index ?>][name]" value="<?= $escape($block['name'] ?? '') ?>" maxlength="40" pattern="[a-zA-Z][a-zA-Z0-9_\-]{0,39}" placeholder="intro" data-block-name<?= $errorAttributes('blocks', 'ai-blocks-help') ?>>
                      </div>
                      <div class="ai-field"><label for="ai-block-position-<?= $index ?>"><?= $escape($t('Position im Entwurf')) ?></label>
                        <select id="ai-block-position-<?= $index ?>" name="blocks[<?= $index ?>][position]" data-block-position<?= $errorAttributes('blocks', 'ai-blocks-help') ?>><?php foreach ($blockPositionLabels as $position => $label): ?>
                          <option value="<?= $escape($position) ?>"<?= ($block['position'] ?? ($index === 0 ? 'opening' : 'closing')) === $position ? ' selected' : '' ?>><?= $escape($label) ?></option>
                        <?php endforeach; ?></select>
                      </div>
                      <div class="ai-field"><label for="ai-block-text-<?= $index ?>"><?= $escape($t('Wortlaut')) ?></label>
                        <textarea id="ai-block-text-<?= $index ?>" name="blocks[<?= $index ?>][text]" maxlength="<?= EmailWritingProfileService::BLOCK_LENGTH ?>" rows="4" data-block-text<?= $errorAttributes('blocks', 'ai-blocks-help') ?>>
<?= $escape($block['text'] ?? '') ?></textarea></div>
                      <button type="button" class="ai-button" data-remove-block data-confirm-remove-block="<?= $escape($t('ai.profile.confirm_remove_block')) ?>" hidden><?= $escape($t('Baustein entfernen')) ?></button>
                    </details>
                  <?php endfor; ?>
                  <button type="button" class="ai-button" data-add-block data-empty-label="<?= $escape($t('Baustein')) ?>" hidden><?= $escape($t('Baustein hinzufügen')) ?></button>
                  <?php if ($fieldError('blocks') !== null): ?><p class="ai-field-error" id="ai-blocks-error" data-tone="error"><?= $escape($fieldError('blocks')) ?></p><?php endif; ?>
                </section>
                <details class="ai-secondary-actions">
                  <summary><?= $escape($t('Montierte Beispielmail')) ?></summary>
                  <pre class="ai-readonly-text" data-writing-preview data-opening="<?= $escape($previewDraft['opening']) ?>"
                    data-closing="<?= $escape($previewDraft['closing']) ?>" data-technical="<?= $escape($previewTechnical) ?>"
                    data-replacements="<?= $escape(json_encode($previewReplacements, JSON_THROW_ON_ERROR)) ?>"><?= $escape(EmailWritingBlocks::body($previewDraft, $previewTechnical, $previewBlocks, $previewReplacements)) ?></pre>
                </details>
                <div class="ai-actions"><button class="ai-button ai-primary" type="submit"<?= $isArchived ? ' disabled' : '' ?>><?= $escape($profileId === '' ? $copy['create'] : $copy['save']) ?></button></div><p class="ai-hint ai-connection-note"><?= $escape($copy['saveHelp']) ?></p>
              </form>
            <?php else: ?>
              <p class="ai-hint"><?= $escape($isBuiltin ? $copy['builtinHelp'] : $copy['archivedHelp']) ?></p>
              <?php if ($isBuiltin): ?><p class="ai-notice"><?= $escape($instructionsHelp) ?></p><?php else: ?>
                <p><?= $escape($modeLabels[$mode]) ?><?= !empty($formValues['compactContext']) ? ' · '.$escape($t('Kontext kürzen')) : '' ?></p>
                <?php foreach ($blocks as $block): ?>
                  <div class="ai-history-example"><strong><?= $escape($block['name'].' · '.$blockPositionLabels[$block['position']]) ?></strong><p class="ai-readonly-text"><?= $escape($block['text']) ?></p></div>
                <?php endforeach; ?>
                <div class="ai-field"><h3><?= $escape($copy['instructions']) ?></h3><div class="ai-readonly-text"><?= $escape($instructions !== '' ? $instructions : $copy['emptyInstructions']) ?></div></div>
                <section class="ai-examples"><h3><?= $escape($copy['examples']) ?></h3><?php if ($examples === []): ?><p class="ai-hint"><?= $escape($copy['noExamples']) ?></p><?php endif; ?>
                  <?php foreach ($examples as $index => $example): ?><details class="ai-example"><summary><?= $escape($example['name'] ?? $copy['example'].' '.($index + 1)) ?></summary><p class="ai-readonly-text"><?= $escape($example['text'] ?? '') ?></p></details><?php endforeach; ?>
                </section>
              <?php endif; ?>
            <?php endif; ?>
            <?php if ($tokenEstimates !== []): ?>
              <p class="ai-hint"><?= $escape($t('Geschätzte Eingabetokens für den Stil der gespeicherten Version')) ?></p>
              <ul><?php foreach ($tokenEstimates as $estimatedMode => $tokens): ?><li><?= $escape($modeLabels[$estimatedMode].' · ≈ '.$tokens) ?></li><?php endforeach; ?></ul>
            <?php endif; ?>
            <?php if ($selectedProfile && !$isBuiltin): ?>
              <a class="ai-button" href="/settings/ai/export?profile=<?= $escape(rawurlencode($selectedProfile['id'])) ?>"><?= $escape($t('Schreibprofil als JSON exportieren')) ?></a>
            <?php endif; ?>
            <?php if ($profileId !== '' && $isArchived && !$isBuiltin): ?>
              <form action="/settings/ai" method="post" class="ai-actions">
                <input type="hidden" name="_token" value="<?= $escape($csrfToken) ?>">
                <input type="hidden" name="action" value="unarchive">
                <input type="hidden" name="profileId" value="<?= $escape($profileId) ?>">
                <input type="hidden" name="revision" value="<?= $escape($selectedProfile['revision']) ?>">
                <button class="ai-button" type="submit"><?= $escape($t('ai.profile.restore')) ?></button>
              </form>
            <?php elseif ($profileId !== ''): ?>
              <div class="ai-secondary-actions"><p class="ai-hint"><?= $escape($isBuiltin ? $copy['profilesHelp'] : ($isDefault ? $copy['archiveDefault'] : $copy['archiveHelp'])) ?></p><div class="ai-actions">
                <?php if (!$isDefault): ?><form action="/settings/ai" method="post"><input type="hidden" name="_token" value="<?= $escape($csrfToken) ?>"><input type="hidden" name="action" value="default"><input type="hidden" name="profileId" value="<?= $escape($profileId) ?>"><input type="hidden" name="revision" value="<?= $escape($selectedProfile['revision'] ?? $revision) ?>"><input type="hidden" name="defaultRevision" value="<?= $escape($defaultRevision ?? 0) ?>"><button class="ai-button" type="submit"><?= $escape($copy['setDefault']) ?></button></form><?php else: ?><span class="ai-pill"><?= $escape($copy['default']) ?></span><?php endif; ?>
                <?php if (!$isBuiltin): ?>
                  <form action="/settings/ai" method="post">
                    <input type="hidden" name="_token" value="<?= $escape($csrfToken) ?>">
                    <input type="hidden" name="action" value="archive">
                    <input type="hidden" name="profileId" value="<?= $escape($profileId) ?>">
                    <input type="hidden" name="revision" value="<?= $escape($selectedProfile['revision'] ?? $revision) ?>">
                    <?php if (!$isDefault): ?>
                      <label class="ai-check"><input type="checkbox" name="confirmArchive" value="1" required> <?= $escape($t('ai.profile.confirm_archive')) ?></label>
                    <?php endif; ?>
                    <button class="ai-button" type="submit"<?= $isDefault ? ' disabled' : '' ?>><?= $escape($copy['archive']) ?></button>
                  </form>
                <?php endif; ?>
              </div></div>
            <?php endif; ?>
            <?php if (!$isBuiltin && $profileId !== '' && $profileHistory !== []): ?>
              <details class="ai-history ai-secondary-actions" data-ai-profile-history><summary><?= $escape($copy['history']) ?> (<?= count($profileHistory) ?>)</summary><p class="ai-hint ai-connection-note"><?= $escape($copy['historyHelp']) ?></p>
                <?php foreach ($profileHistory as $historicalProfile):
                    $historicalDate = (string) ($historicalProfile['createdAt'] ?? '');
                    try { $historicalDateLabel = $historicalDate === '' ? '—' : (new \DateTimeImmutable($historicalDate))->format($de ? 'd.m.Y H:i P' : 'Y-m-d H:i P'); }
                    catch (\Exception) { $historicalDateLabel = $historicalDate; }
                ?>
                  <details class="ai-example ai-history-entry" data-ai-history-revision="<?= $escape($historicalProfile['revision']) ?>"><summary><?= $escape($copy['version']) ?> <?= $escape($historicalProfile['revision']) ?> · <?= $escape($historicalProfile['name']) ?></summary>
                    <p class="ai-profile-meta ai-connection-note"><span><?= $escape($copy['savedAt']) ?>: <?php if ($historicalDate !== ''): ?><time datetime="<?= $escape($historicalDate) ?>"><?= $escape($historicalDateLabel) ?></time><?php else: ?>—<?php endif; ?></span><?php if ($historicalProfile['revision'] === ($selectedProfile['revision'] ?? null)): ?><span class="ai-pill"><?= $escape($copy['historyCurrent']) ?></span><?php endif; ?><?php if ($historicalProfile['archived'] ?? false): ?><span class="ai-pill"><?= $escape($copy['archived']) ?></span><?php endif; ?></p>
                    <h3><?= $escape($copy['instructions']) ?></h3><p class="ai-readonly-text"><?= $escape(($historicalProfile['instructions'] ?? '') !== '' ? $historicalProfile['instructions'] : $copy['emptyInstructions']) ?></p>
                    <p><?= $escape($modeLabels[$historicalProfile['mode'] ?? EmailWritingProfileService::WITH_EXAMPLES]) ?><?= !empty($historicalProfile['compactContext']) ? ' · '.$escape($t('Kontext kürzen')) : '' ?></p>
                    <?php foreach ($historicalProfile['blocks'] ?? [] as $block): ?><div class="ai-history-example"><strong><?= $escape($block['name'].' · '.$blockPositionLabels[$block['position']]) ?></strong><p class="ai-readonly-text"><?= $escape($block['text']) ?></p></div><?php endforeach; ?>
                    <h3><?= $escape($copy['examples']) ?></h3><?php if (($historicalProfile['examples'] ?? []) === []): ?><p class="ai-hint"><?= $escape($copy['noExamples']) ?></p><?php endif; ?>
                    <?php foreach ($historicalProfile['examples'] ?? [] as $historicalExample): ?><div class="ai-history-example"><strong><?= $escape($historicalExample['name']) ?></strong><p class="ai-readonly-text"><?= $escape($historicalExample['text']) ?></p></div><?php endforeach; ?>
                  </details>
                <?php endforeach; ?>
              </details>
            <?php endif; ?>
          </section>
          <?php if ($gmailFeedback): ?>
            <section class="ai-card" aria-labelledby="gmail-profile-feedback">
              <h2 id="gmail-profile-feedback"><?= $escape($t('Feedback zu gelöschten Entwürfen')) ?></h2>
              <?php foreach ($gmailFeedback as $entry): ?>
                <article class="studio-record">
                  <p><strong><?= $escape($t('Profilversion {revision}', ['revision' => $entry['style_revision']])) ?></strong>
                    · <?= $escape($entry['writer_model'] ?: $t('Modell nicht erfasst')) ?>
                    · <a href="/findings/<?= $escape($entry['finding_id']) ?>?tab=disclosure#gmail-tracking"><?= $escape($t('Meldung öffnen')) ?></a>
                  </p>
                  <p><?= nl2br($escape($entry['feedback'])) ?></p>
                </article>
              <?php endforeach; ?>
            </section>
          <?php endif; ?>
          <section class="ai-card" aria-labelledby="ai-connection-title"><header class="ai-editor-heading"><h2 id="ai-connection-title"><?= $escape($copy['connection']) ?></h2><span class="ai-pill"><?= $escape(($connection['configured'] ?? false) ? $copy['configured'] : $copy['unconfigured']) ?></span></header>
            <dl class="ai-connection"><div><dt><?= $escape($copy['provider']) ?></dt><dd>OpenAI</dd></div><div><dt><?= $escape($copy['model']) ?></dt><dd><?= $escape($connection['model'] ?? '—') ?></dd></div><div><dt><?= $escape($copy['reasoning']) ?></dt><dd><?= $escape($connection['reasoning'] ?? '—') ?></dd></div></dl>
            <p class="ai-hint"><?= $escape($copy['connectionHelp']) ?></p>
            <a class="ai-back" href="/ai/connections/openai"><?= $de ? 'OpenAI-Verbindung einrichten' : 'Set up OpenAI' ?> →</a>
          </section>
          <?php if (isset($hunterConnection) && is_array($hunterConnection)): ?><section class="ai-card" aria-labelledby="ai-hunter-title"><header class="ai-editor-heading"><h2 id="ai-hunter-title"><?= $escape($copy['hunter']) ?></h2><span class="ai-pill"><?= $escape(($hunterConnection['configured'] ?? false) ? $copy['configured'] : $copy['unconfigured']) ?></span></header><p class="ai-hint"><?= $escape($copy['hunterHelp']) ?></p><p class="ai-hint ai-connection-note"><?= $escape($copy['hunterSetup']) ?></p><a class="ai-back" href="/ai/connections/hunter"><?= $de ? 'Hunter-Verbindung einrichten' : 'Set up Hunter' ?> →</a></section><?php endif; ?>
        </div>
      </div>
      <?php endif; ?>
    </div></main>
<?php
$pageContent = ob_get_clean();
require __DIR__.'/layout.php';
