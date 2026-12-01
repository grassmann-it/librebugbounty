<?php
use App\Service\{CommandCodeAdapter, NanoGptAdapter};

$escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$tr = static fn (string $de, string $en): string => $locale === 'de' ? $de : $en;
$title = $preset['name'];
$connection = $connections[$provider] ?? null;
$models = $connection['models'] ?? [];
$preferred = $connection['preferred'] ?? [];
$kind = $preset['kind'] ?? null;
$forRole ??= '';
$roleName = $forRole === 'contact' ? $tr('Kontaktrecherche', 'Contact research') : ucfirst($forRole);
$backToRole = $forRole === '' ? '/ai/models#providers' : '/ai/models#role-'.$forRole;
$path = '/ai/connections/'.rawurlencode($provider);
$stepUrl = static fn (string $target, array $extra = []): string =>
    $path.'?'.http_build_query(['step' => $target, 'forRole' => $forRole ?: null] + $extra, '', '&', PHP_QUERY_RFC3986);
$fields = static function (string $action) use ($token, $connection, $escape): void { ?>
    <input type="hidden" name="_token" value="<?= $escape($token) ?>">
    <input type="hidden" name="action" value="<?= $escape($action) ?>">
    <?php if (isset($connection['generation'])): ?>
        <input type="hidden" name="generation" value="<?= $escape($connection['generation']) ?>">
    <?php endif;
};
$roleModelsField = static function () use ($connection, $forRole, $roleName, $preset, $tr, $t, $escape): void {
    if ($connection || !in_array($forRole, ['writer', 'reviewer'], true)) return; ?>
    <div class="ai-field"><label for="new-role-models"><?= $escape(sprintf($tr('Modell-IDs für %s (optional)', 'Model IDs for %s (optional)'), $roleName)) ?></label>
        <textarea name="modelIds" id="new-role-models" rows="2" spellcheck="false" aria-describedby="new-role-models-help"></textarea>
        <p id="new-role-models-help" class="ai-hint"><?= $tr('Trage bekannte IDs zeilenweise ein, um sie direkt zuzuordnen. Bei leerem Feld kannst du anschließend den Modellkatalog importieren.', 'Enter known IDs, one per line, to assign them now. Leave this empty to import the model catalog next.') ?></p>
        <?php if (($preset['billing'] ?? null) === 'subscription'): ?>
            <label class="ai-check"><input type="checkbox" name="confirmSubscription" value="1" data-connect-subscription>
                <?= $escape($t('ai.assignment.confirm_subscription')) ?>
            </label>
        <?php endif; ?>
    </div>
<?php };
$importSubscription = static function () use ($t, $escape): void { ?>
    <label class="ai-check"><input type="checkbox" name="confirmSubscription" value="1">
        <?= $escape($t('ai.assignment.confirm_subscription')) ?>
    </label>
<?php };
$roleLabels = ['writer' => 'Writer', 'reviewer' => 'Reviewer', 'both' => $tr('Writer und Reviewer', 'Writer and reviewer')];
$query = $request->query->all();
$assignmentValues = $assignmentValues ?? [];
$model = $assignmentValues['model'] ?? $query['model'] ?? '';
$model = is_string($model) && in_array($model, $models, true) ? $model : '';
$submittedRoles = array_values(array_intersect(['writer', 'reviewer'], $assignmentValues['roles'] ?? []));
$role = $submittedRoles ? (count($submittedRoles) === 2 ? 'both' : reset($submittedRoles)) : ($query['role'] ?? '');
$role = is_string($role) && isset($roleLabels[$role]) ? $role : '';
if (in_array($forRole, ['writer', 'reviewer'], true)) $role = $forRole;

$pageTitle = $title.' · '.\App\AppInfo::NAME;
$activeWorkspace = 'ai';
$workspaceSection = 'models';
$shellClass = 'ai-shell';
ob_start();
?>
<link rel="stylesheet" href="/css/ai-settings.css?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/css/ai-settings.css'), 0, 16) ?>">
<script src="/js/ai-setup.js?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/js/ai-setup.js'), 0, 16) ?>" defer></script>
<?php
$pageHead = ob_get_clean();
ob_start();
?>
    <main id="main" tabindex="-1" class="ai-main"><div class="ai-content ai-setup">
        <header class="ai-heading"><h1><?= $escape($title) ?></h1></header>
        <a class="ai-back" href="<?= $escape($backToRole) ?>">← <?= $escape($forRole === '' ? $t('Modelle & Routen') : $roleName) ?></a>
        <?php if ($error): ?><p class="ai-notice" data-tone="error" role="alert"><?= $escape($error) ?></p><?php endif; ?>
        <?php if ($message): ?>
            <div class="ai-notice" data-tone="success" role="status">
                <p><?= $escape($message) ?></p>
                <?php if ($step === 'assign' && ($query['saved'] ?? null) === 'assigned'): ?>
                    <a class="ai-text-link" href="/findings"><?= $kind === 'cli' ? $tr('Fall für die Programmübergabe wählen', 'Choose a case for handoff') : $tr('Fall für eine Berichtsrunde wählen', 'Choose a case for a report round') ?></a>
                <?php endif; ?>
            </div>
        <?php endif; ?>

            <div class="ai-setup-detail">
                <?php if ($kind !== 'contact' && $forRole === ''):
                    $steps = [
                        'connect' => $kind === 'cli' ? $tr('Programm', 'Program') : $tr('Verbindung', 'Connection'),
                        'models' => $tr('Modelle', 'Models'), 'assign' => $tr('Rollen', 'Roles'),
                    ]; ?>
                    <nav class="ai-setup-steps" aria-label="<?= $tr('Einrichtungsschritte', 'Setup steps') ?>"><ol>
                        <?php foreach ($steps as $target => $label):
                            $enabled = $target === 'connect' || ($connection && ($target === 'models' || $models)); ?>
                            <li><?php if ($enabled): ?>
                                <a href="<?= $escape($stepUrl($target)) ?>"<?= $target === $step ? ' aria-current="step"' : '' ?>><?= $escape($label) ?></a>
                            <?php else: ?><span><?= $escape($label) ?></span><?php endif; ?></li>
                        <?php endforeach; ?>
                    </ol></nav>
                <?php endif; ?>

                <section class="ai-card ai-setup-stage">
                <?php if ($step === 'connect' || !$connection): ?>
                    <?php if ($kind === 'cli'): ?>
                        <h2><?= $tr('Manuelle Programmübergabe', 'Manual program handoff') ?></h2>
                        <p><?= $tr('Du öffnest das Programm selbst. Im Fall erhältst du den Auftrag für Writer oder Reviewer und kannst die Antwort wieder einfügen.', 'Open the program yourself. The case supplies the writer or reviewer request and lets you paste the response back in.') ?></p>
                        <?php if ($connection): ?>
                            <a class="ai-button ai-primary" href="<?= $escape($stepUrl('models')) ?>"><?= $tr('Modelle importieren', 'Import models') ?></a>
                        <?php else: ?>
                            <form method="post" action="<?= $escape($stepUrl('connect')) ?>">
                                <?php $fields('connect'); $roleModelsField(); ?>
                                <button class="ai-button ai-primary" type="submit"><?= $tr('Programm hinzufügen', 'Add program') ?></button>
                            </form>
                        <?php endif; ?>
                    <?php else: ?>
                        <h2><?= $tr('API-Schlüssel einrichten', 'Set up API key') ?></h2>
                        <?php if ($kind === 'contact'): ?>
                            <p><?= $tr('Mit dem Schlüssel kannst du im Fall nach Kontaktpersonen für eine Domain suchen.', 'Use this key to look up contacts for a domain from a case.') ?></p>
                        <?php elseif ($provider === 'openai'): ?>
                            <p><?= $tr('Dieser Schlüssel gilt für HTTP-Berichtsrunden und für direkte OpenAI-Entwürfe in der E-Mail-Vorbereitung.', 'This key is used for HTTP report rounds and for direct OpenAI drafts in email preparation.') ?></p>
                        <?php elseif ($provider === 'zai'): ?>
                            <p><?= $tr('Der Worker nutzt hier die separat abgerechnete Z.ai-API.', 'The worker uses the separately billed Z.ai API here.') ?>
                                <a class="ai-text-link" href="/ai/connections/zaicoding"><?= $tr('Zum Z.ai-Coding-Endpunkt', 'Open the Z.ai coding endpoint') ?></a></p>
                        <?php elseif ($provider === 'zaicoding'): ?>
                            <p><?= $tr('Direkte HTTP-Verbindung zum Coding-Endpunkt von Z.ai. Das Plan-Kontingent gilt für die von Z.ai aufgeführten Tools.', 'Direct HTTP connection to the Z.ai coding endpoint. Plan quota applies to the tools listed by Z.ai.') ?>
                                <a class="ai-text-link" href="https://docs.z.ai/devpack/tool/others" rel="noreferrer"><?= $tr('Unterstützte Tools', 'Supported tools') ?></a></p>
                        <?php elseif ($provider === 'nanogpt'): ?>
                            <p><a class="ai-text-link" href="<?= $escape(NanoGptAdapter::KEY_PAGE) ?>" rel="noreferrer"><?= $t('API-Key unter nano-gpt.com/api erstellen') ?></a></p>
                            <p><?= $t('Für das Abo stelle den API-Key bei NanoGPT auf „Subscription only“. Für nutzungsbasierte Aufträge aktiviere die Abrechnung über Guthaben.') ?></p>
                        <?php elseif ($provider === 'commandcode'): ?>
                            <p><?= $t('Erstelle im Command Code Studio einen API-Schlüssel. LibreBugBounty nutzt ihn für Modelle, Chat und Kontingent.') ?>
                                <a class="ai-text-link" href="<?= $escape(CommandCodeAdapter::STUDIO) ?>" rel="noreferrer"><?= $t('API-Schlüssel im Studio erstellen') ?></a>
                                · <a class="ai-text-link" href="<?= $escape(CommandCodeAdapter::DOCS) ?>" rel="noreferrer"><?= $t('Command-Code-API-Dokumentation') ?></a></p>
                        <?php else: ?>
                            <p><?= $tr('Die Warteschlange sendet freigegebene Berichtsaufträge mit dem Systemprompt der gewählten Rolle an diese API.', 'The queue sends approved report requests to this API with the system prompt for the selected role.') ?></p>
                        <?php endif; ?>
                        <form method="post" action="<?= $escape($stepUrl('connect')) ?>">
                            <?php $fields('connect'); ?>
                            <?php if ($provider === 'custom'): ?>
                                <div class="ai-field">
                                    <label for="ai-endpoint"><?= $tr('HTTPS-Basis-URL', 'HTTPS base URL') ?></label>
                                    <input id="ai-endpoint" name="endpoint" type="url" required pattern="https://.+" maxlength="400" spellcheck="false" autocomplete="off"
                                           value="<?= $escape($connection['endpoint'] ?? '') ?>" placeholder="https://api.example.com/v1" aria-describedby="ai-endpoint-help"<?= $connection ? ' readonly' : '' ?>>
                                    <p class="ai-hint" id="ai-endpoint-help"><?= $connection
                                        ? $tr('Diese Verbindung ist an die gespeicherte Basis-URL gebunden.', 'This connection is bound to the saved base URL.')
                                        : $tr('Öffentliche Basis-URL einer OpenAI-kompatiblen API. Der Server ergänzt /models oder /chat/completions.', 'Use the public base URL of an OpenAI-compatible API. The server adds /models or /chat/completions.') ?></p>
                                </div>
                            <?php elseif (isset($preset['base'])): ?>
                                <p class="ai-hint"><?= $tr('API-Ziel', 'API destination') ?> · <code><?= $escape($preset['base']) ?></code></p>
                            <?php endif; ?>
                            <div class="ai-field">
                                <label for="ai-key"><?= !empty($connection['hasKey']) ? $tr('Neuer API-Schlüssel', 'New API key') : $tr('API-Schlüssel', 'API key') ?></label>
                                <input id="ai-key" type="password" name="key" autocomplete="new-password" spellcheck="false" maxlength="512" aria-describedby="ai-key-help"<?= empty($connection['hasKey']) ? ' required' : '' ?>>
                                <p class="ai-hint" id="ai-key-help"><?= !empty($connection['hasKey'])
                                    ? $tr('Bereits hinterlegt. Lass das Feld leer, um den gespeicherten Schlüssel zu behalten.', 'A key is already saved. Leave this field empty to keep it.')
                                    : $tr('Der Schlüssel wird auf dem Server dieser Installation gespeichert.', 'The key is stored on the server for this installation.') ?></p>
                            </div>
                            <?php if ($provider === 'nanogpt'): ?>
                                <details class="ai-setup-fold"<?= !empty($connection['hasManagementToken']) ? ' open' : '' ?>>
                                    <summary><?= $t('Abo-Kontingent anzeigen (optional)') ?></summary>
                                    <div class="ai-field">
                                        <label for="ai-management-token"><?= $t('Management-Token (usage:read)') ?></label>
                                        <input id="ai-management-token" type="password" name="managementToken" autocomplete="new-password" spellcheck="false" maxlength="512" aria-describedby="ai-management-help">
                                        <p id="ai-management-help" class="ai-hint"><?= $t('Erstelle einen separaten Management-Token mit „Usage only“ im selben NanoGPT-Konto. Er dient der Anzeige des Abo-Kontingents.') ?>
                                            <a class="ai-text-link" href="<?= $escape(NanoGptAdapter::TOKEN_PAGE) ?>" rel="noreferrer"><?= $t('NanoGPT-Token-Einstellungen') ?></a></p>
                                    </div>
                                    <?php if (!empty($connection['hasManagementToken'])): ?>
                                        <label class="ai-check"><input type="checkbox" name="removeManagementToken" value="1"> <?= $t('Gespeicherten Management-Token entfernen') ?></label>
                                        <p class="ai-hint"><?= $t('Der Management-Token bleibt bei leerem Feld gespeichert. Gib ihn bei einem Wechsel des API-Keys erneut ein.') ?></p>
                                    <?php endif; ?>
                                </details>
                            <?php endif; ?>
                            <?php $roleModelsField(); ?>
                            <button class="ai-button ai-primary" type="submit"><?= $tr('Schlüssel speichern', 'Save key') ?></button>
                        </form>
                        <?php if ($provider === 'synthetic'): ?>
                            <p><a class="ai-text-link" href="https://synthetic.new/?referral=TteV9RBa" target="_blank" rel="sponsored noopener noreferrer" referrerpolicy="no-referrer"><?= $tr('Zu Synthetic (Affiliate-Link)', 'Visit Synthetic (affiliate link)') ?></a></p>
                        <?php elseif ($kind === 'contact' && $connection): ?>
                            <p><a class="ai-text-link" href="/findings"><?= $tr('Fall für die Kontaktsuche wählen', 'Choose a case for contact lookup') ?></a></p>
                        <?php endif; ?>
                    <?php endif; ?>
                    <?php if ($connection): ?>
                        <details class="ai-setup-fold">
                            <summary><?= $tr('Verbindung entfernen', 'Remove connection') ?></summary>
                            <form method="post" action="<?= $escape($stepUrl('connect')) ?>">
                                <?php $fields('disconnect'); ?>
                                <label class="ai-check"><input type="checkbox" name="confirm" value="1" required>
                                    <span><?= $kind === 'contact'
                                        ? $tr('Den hier gespeicherten Hunter.io-Schlüssel entfernen.', 'Remove the Hunter.io key saved here.')
                                        : $tr('Den hier gespeicherten Zugang samt Modellen und Zuordnungen entfernen.', 'Remove this saved connection, its models and assignments.') ?></span></label>
                                <button class="ai-button" type="submit"><?= $tr('Entfernen bestätigen', 'Confirm removal') ?></button>
                            </form>
                        </details>
                    <?php endif; ?>

                <?php elseif ($step === 'models' || !$models): ?>
                    <h2><?= $forRole === '' ? $tr('Modelle importieren', 'Import models') : $escape($tr('Modelle für ', 'Import models for ').$roleName.($locale === 'de' ? ' importieren' : '')) ?></h2>
                    <?php if ($kind === 'api'): ?>
                        <p><?= $tr('Rufe die Modellliste mit dem gespeicherten Schlüssel ab. Du kannst die IDs auch selbst importieren.', 'Fetch the model list with the saved key or import the IDs yourself.') ?></p>
                        <?php if ($provider === 'nanogpt'): ?><p class="ai-hint"><?= $t('Mit „Also show paid models“ in den NanoGPT-Einstellungen enthält die Modellliste auch kostenpflichtige Zusatzmodelle.') ?></p><?php endif; ?>
                        <form method="post" action="<?= $escape($stepUrl('models')) ?>">
                            <?php $fields('fetch'); ?>
                            <?php if (($preset['billing'] ?? null) === 'subscription' || $provider === 'nanogpt') $importSubscription(); ?>
                            <button class="ai-button ai-primary" type="submit"><?= $provider === 'nanogpt' ? $t('Verbindung testen und Modelle laden') : $tr('Modelle vom Anbieter abrufen', 'Fetch models from provider') ?></button>
                        </form>
                    <?php endif; ?>
                    <details class="ai-setup-fold"<?= $kind === 'cli' && $provider !== 'codex' ? ' open' : '' ?>>
                        <summary><?= $tr('Modell-IDs einfügen', 'Paste model IDs') ?></summary>
                        <form method="post" action="<?= $escape($stepUrl('models')) ?>">
                            <?php $fields('import'); ?>
                            <div class="ai-field">
                                <label for="ai-model-ids"><?= $tr('Eine exakte ID pro Zeile oder JSON-Modellkatalog', 'One exact ID per line or a JSON model catalog') ?></label>
                                <textarea id="ai-model-ids" name="models" spellcheck="false" required rows="4"></textarea>
                            </div>
                            <?php if (($preset['billing'] ?? null) === 'subscription') $importSubscription(); ?>
                            <button class="ai-button" type="submit"><?= $tr('Liste importieren', 'Import list') ?></button>
                        </form>
                    </details>
                    <details class="ai-setup-fold"<?= $provider === 'codex' ? ' open' : '' ?>>
                        <summary><?= $tr('Katalogdatei hochladen', 'Upload catalog file') ?></summary>
                        <form method="post" action="<?= $escape($stepUrl('models')) ?>" enctype="multipart/form-data">
                            <?php $fields('import'); ?>
                            <div class="ai-field">
                                <label for="ai-model-file"><?= $tr('JSON- oder Textdatei', 'JSON or text file') ?></label>
                                <?php if ($provider === 'codex'): ?>
                                    <p id="ai-file-help" class="ai-hint"><?= $tr('Du kannst die lokale Codex-Katalogdatei models_cache.json auswählen.', 'You can select the local Codex catalog file models_cache.json.') ?></p>
                                <?php endif; ?>
                                <input id="ai-model-file" type="file" name="catalog" required accept=".json,.txt,application/json,text/plain"<?= $provider === 'codex' ? ' aria-describedby="ai-file-help"' : '' ?>>
                            </div>
                            <?php if (($preset['billing'] ?? null) === 'subscription') $importSubscription(); ?>
                            <button class="ai-button" type="submit"><?= $tr('Datei importieren', 'Import file') ?></button>
                        </form>
                    </details>
                    <?php if ($models): ?>
                        <p class="ai-setup-next"><?= $escape(count($models)) ?> <?= count($models) === 1 ? $tr('Modell gespeichert.', 'model saved.') : $tr('Modelle gespeichert.', 'models saved.') ?>
                            <a class="ai-text-link" href="<?= $escape($forRole !== '' ? $backToRole : $stepUrl('assign')) ?>"><?= $forRole === '' ? $tr('Rolle zuweisen', 'Assign a role') : $tr('Gespeicherte Modelle auswählen', 'Choose saved models') ?></a></p>
                    <?php endif; ?>

                <?php elseif ($model === '' || $role === ''): ?>
                    <h2><?= $tr('Modell und Rolle wählen', 'Choose model and role') ?></h2>
                    <?php if ($preferred): ?>
                        <dl class="ai-saved-roles">
                        <?php foreach (['writer', 'reviewer'] as $key): if (!isset($preferred[$key])) continue; ?>
                            <div><dt><?= $escape($roleLabels[$key]) ?></dt><dd>
                                <a class="ai-text-link" href="<?= $escape($stepUrl('assign', ['model' => $preferred[$key], 'role' => $key])) ?>"><?= $escape($preferred[$key]) ?></a>
                            </dd></div>
                        <?php endforeach; ?>
                        </dl>
                    <?php endif; ?>
                    <form method="get" action="<?= $escape($path) ?>">
                        <input type="hidden" name="step" value="assign">
                        <?php if (count($models) >= 8): ?>
                            <div class="ai-field" data-ai-model-filter hidden>
                                <label for="ai-model-search"><?= $tr('Modellliste filtern', 'Filter model list') ?></label>
                                <input id="ai-model-search" type="search" autocomplete="off" spellcheck="false" aria-controls="ai-model">
                                <p class="ai-hint" role="status" data-ai-model-count="<?= $tr('Treffer', 'Matches') ?>"></p>
                            </div>
                        <?php endif; ?>
                        <div class="ai-field">
                            <label for="ai-model"><?= $tr('Exakte Modell-ID', 'Exact model ID') ?></label>
                            <select id="ai-model" name="model" required>
                                <option value="" disabled<?= count($models) > 1 && $model === '' ? ' selected' : '' ?>><?= $tr('Modell wählen', 'Choose a model') ?></option>
                                <?php foreach ($models as $id): ?>
                                    <option value="<?= $escape($id) ?>"<?= $model === $id || count($models) === 1 ? ' selected' : '' ?>><?= $escape($id) ?><?= !empty($connection['includedModels'][$id]) ? ' · '.$t('Im NanoGPT-Abo enthalten') : '' ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <?php if ($forRole === ''): ?><div class="ai-field">
                            <label for="ai-role"><?= $tr('Berichtsrolle', 'Report role') ?></label>
                            <select id="ai-role" name="role">
                                <?php foreach ($roleLabels as $key => $name): ?><option value="<?= $escape($key) ?>"<?= $key === $role ? ' selected' : '' ?>><?= $escape($name) ?></option><?php endforeach; ?>
                            </select>
                        </div><?php else: ?><input type="hidden" name="forRole" value="<?= $escape($forRole) ?>"><?php endif; ?>
                        <button class="ai-button ai-primary" type="submit"><?= $tr('Weiter zur Zuordnung', 'Continue to assignment') ?></button>
                    </form>
                <?php else:
                    $prompts = \App\Service\AiConnectionStore::modelPrompts($connection)[$model] ?? [];
                    $selectedRoles = $role === 'both' ? ['writer', 'reviewer'] : [$role];
                    $distinctPrompts = $role === 'both' && ($prompts['writer'] ?? '') !== ($prompts['reviewer'] ?? '');
                    $replacePrompt = $distinctPrompts && (($query['replacePrompt'] ?? null) === '1' || isset($assignmentValues['prompt']));
                    $selection = ['model' => $model, 'role' => $role];
                    $rates = $connection['rates'][$model] ?? $connection['catalogRates'][$model] ?? [];
                    $planSelectable = in_array($provider, \App\Service\AiConnectionStore::PLAN_PROVIDERS, true);
                    $billing = $assignmentValues['billing'] ?? \App\Service\AiConnectionStore::modelBilling($provider, $connection, $model);
                    $subscription = $billing === 'subscription';
                    ?>
                    <h2><?= $escape($roleLabels[$role]) ?> · <code><?= $escape($model) ?></code></h2>
                    <?php foreach (array_intersect($selectedRoles, \App\Service\AiConnectionStore::modelRoles($connection, $kind)[$model] ?? []) as $promptRole):
                        $promptPath = '/settings/ai/model-prompt?'.http_build_query(['role'=>$promptRole,'provider'=>$provider,'model'=>$model], '', '&', PHP_QUERY_RFC3986); ?>
                        <a class="ai-text-link" href="<?= $escape($promptPath) ?>"><?= $escape(ucfirst($promptRole)) ?> · <?= $tr('Vollständigen Systemprompt bearbeiten', 'Edit full system prompt') ?></a>
                    <?php endforeach; ?>
                    <?php if ($forRole === ''): ?><a class="ai-text-link" href="<?= $escape($stepUrl('assign')) ?>"><?= $tr('Anderes Modell oder andere Rolle wählen', 'Choose another model or role') ?></a><?php endif; ?>
                    <form method="post" action="<?= $escape($stepUrl('assign', $selection + ($replacePrompt ? ['replacePrompt' => '1'] : []))) ?>">
                        <?php $fields('assign'); ?>
                        <input type="hidden" name="assignmentRevision" value="<?= $escape(\App\Service\AiModelPromptStore::wizardRevision($connection)) ?>">
                        <input type="hidden" name="model" value="<?= $escape($model) ?>">
                        <?php foreach ($selectedRoles as $key): ?><input type="hidden" name="roles[]" value="<?= $escape($key) ?>"><?php endforeach; ?>
                        <?php if ($kind === 'api' || $planSelectable): ?>
                            <div class="ai-field" id="model-billing">
                                <?php if ($planSelectable): ?>
                                    <label for="ai-billing"><?= $t('Abrechnungsart') ?></label>
                                    <select id="ai-billing" name="billing" data-model-billing>
                                        <option value="metered"<?= !$subscription ? ' selected' : '' ?>><?= $provider === 'nanogpt' ? $t('Nutzungsbasiert (Guthaben)') : $t('Nutzungsbasiert') ?></option>
                                        <option value="subscription"<?= $subscription ? ' selected' : '' ?>><?= $provider === 'nanogpt' ? $t('NanoGPT-Abo') : $t('Abo / Flatrate') ?></option>
                                    </select>
                                    <?php if ($kind === 'api'): ?><noscript><p><a href="/ai/usage?<?= $escape(http_build_query(['provider'=>$provider,'model'=>$model])) ?>#model-plan"><?= $t('Abrechnungsart ändern') ?></a></p></noscript><?php endif; ?>
                                <?php else: ?>
                                    <p><?= $t('Abrechnungsart') ?> · <?= $t('Nutzungsbasiert') ?></p>
                                <?php endif; ?>
                                <?php if ($kind === 'api' && $planSelectable): ?>
                                    <p class="ai-hint" data-billing-subscription<?= $subscription ? '' : ' hidden' ?>><?= $t('Aufträge kosten in LibreBugBounty 0 USD und nutzen das Kontingent deines Abos. Tarif und Budget sind dafür nicht erforderlich.') ?> <a href="/ai/usage"><?= $t('Nutzung und Kontingente ansehen') ?></a></p>
                                    <?php if ($provider === 'nanogpt'): ?><p class="ai-hint"><?= $t('Stelle den API-Key bei NanoGPT für Abo-Aufträge auf „Subscription only“. LBB prüft vor dem Aufruf, ob Guthabenausgaben gesperrt sind.') ?></p><?php endif; ?>
                                <?php endif; ?>
                                <?php if ($planSelectable): ?>
                                    <label class="ai-check"><input type="checkbox" name="confirmSubscription" value="1">
                                        <?= $escape($t('ai.assignment.confirm_subscription')) ?>
                                    </label>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>
                        <?php if ($distinctPrompts && !$replacePrompt): ?>
                            <div class="ai-field">
                                <strong><?= $tr('Systemprompts', 'System prompts') ?></strong>
                                <p class="ai-hint"><?= $tr('Für Writer und Reviewer sind unterschiedliche Anweisungen gespeichert. Jede Rolle behält ihren Text.', 'Writer and reviewer have different instructions saved. Each role will keep its own text.') ?></p>
                                <a class="ai-text-link" href="<?= $escape($stepUrl('assign', $selection + ['replacePrompt' => '1'])) ?>"><?= $tr('Gemeinsamen Systemprompt festlegen', 'Set a shared system prompt') ?></a>
                            </div>
                        <?php else: ?>
                            <div class="ai-field">
                                <label for="ai-prompt"><?= $tr('Zusätzlicher Systemprompt (optional)', 'Additional system prompt (optional)') ?></label>
                                <textarea id="ai-prompt" name="prompt" rows="3" maxlength="2000" aria-describedby="ai-prompt-help"><?= $escape($assignmentValues['prompt'] ?? ($replacePrompt ? '' : ($connection['modelPrompts'][$model][$selectedRoles[0]] ?? $prompts[$selectedRoles[0]] ?? ''))) ?></textarea>
                                <p id="ai-prompt-help" class="ai-hint"><?= $replacePrompt
                                    ? $tr('Speichern ersetzt die Anweisungen beider Rollen. Ein leeres Feld löscht beide Texte.', 'Saving replaces both sets of instructions. An empty field clears both texts.')
                                    : $tr('Ergänzt die festen Anweisungen für die gewählte Rolle, etwa zu Ton oder Länge des Texts.', 'Adds to the built-in instructions for the selected role, for example about tone or length.') ?></p>
                            </div>
                        <?php endif; ?>
                        <?php if ($kind === 'api'): ?>
                            <fieldset class="ai-rate-fields">
                                <legend>
                                    <span data-billing-metered<?= $subscription ? ' hidden' : '' ?>><?= $tr('Modellpreise · USD je Million Tokens', 'Model rates · USD per million tokens') ?></span>
                                    <span data-billing-subscription<?= $subscription ? '' : ' hidden' ?>><?= $t('Vergleichspreise (optional) · USD je Million Tokens') ?></span>
                                </legend>
                                <?php if ($provider === 'commandcode'): ?><p class="ai-hint"><?= $t('Hinterlege belegte Tokenpreise. Bei fehlendem Preis ist das Modell für Aufrufe gesperrt.') ?></p><?php endif; ?>
                                <p class="ai-hint" data-billing-subscription<?= $subscription ? '' : ' hidden' ?>><?= $t('Gib für einen Preisvergleich Eingabepreis, Ausgabepreis und Preisquelle an.') ?></p>
                                <div class="ai-rates">
                                    <?php foreach (['input' => $tr('Eingabe', 'Input'), 'output' => $tr('Ausgabe', 'Output'), 'cached' => $tr('Cache-Treffer (optional)', 'Cached input (optional)')] as $key => $label): ?>
                                        <div class="ai-field">
                                            <label for="ai-rate-<?= $key ?>"><?= $escape($t('ai.assignment.rate_unit', ['label'=>$label])) ?></label>
                                            <input id="ai-rate-<?= $key ?>" type="number" name="<?= $key ?>Rate" step="0.001" max="10000" inputmode="decimal"
                                                   min="<?= $key === 'cached' ? '0' : '0.001' ?>"<?= $key === 'cached' || $provider === 'commandcode' ? '' : ' data-metered-required'.($subscription ? '' : ' required') ?> value="<?= $escape($assignmentValues[$key.'Rate'] ?? (isset($rates[$key]) ? number_format($rates[$key] / 1000, 3, '.', '') : '')) ?>">
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                                <p class="ai-hint"><?= $tr('Ohne eigenen Cache-Tarif gilt der Eingabepreis auch für Cache-Treffer.', 'Leaving the cached rate empty uses the input price for cache hits.') ?></p>
                                <div class="ai-field">
                                    <label for="ai-price-source"><?= $tr('Preisquelle (URL oder Bezeichnung)', 'Price source (URL or label)') ?></label>
                                    <input id="ai-price-source" type="text" name="priceSource"<?= $provider === 'commandcode' ? '' : ' data-metered-required'.($subscription ? '' : ' required') ?> maxlength="400" value="<?= $escape($assignmentValues['priceSource'] ?? $rates['source'] ?? '') ?>">
                                    <?php if (isset($rates['checked'])): ?>
                                        <p class="ai-hint"><?= $tr('Gespeicherter Preisstand', 'Saved rate date') ?> · <time datetime="<?= $escape($rates['checked']) ?>"><?= $escape($rates['checked']) ?></time></p>
                                    <?php endif; ?>
                                </div>
                            </fieldset>
                            <fieldset class="ai-metered-fields" data-metered-fields<?= $subscription ? ' hidden disabled' : '' ?>>
                                <div class="ai-field">
                                    <label for="ai-budget"><?= $tr('Gesamtbudget für HTTP-Berichtsrunden (USD)', 'Overall budget for HTTP report rounds (USD)') ?></label>
                                    <input id="ai-budget" type="number" step="0.000001" min="0" max="100000" inputmode="decimal" value="<?= $escape($budgetEditable ? ($assignmentValues['budget'] ?? $budgetUsd) : $budgetUsd) ?>" aria-describedby="ai-budget-help"<?= $budgetEditable ? ' name="budget" data-metered-required'.($subscription ? '' : ' required') : ' readonly' ?>>
                                    <p class="ai-hint" id="ai-budget-help"><?= $tr('Die Grenze gilt für alle HTTP-Berichtsrunden über die gesamte Laufzeit dieser Installation.', 'This limit applies across all HTTP report rounds over the lifetime of this installation.') ?>
                                        <?= $budgetEditable ? $tr('Bei 0 USD sind kostenpflichtige Aufträge gesperrt.', 'A limit of 0 USD blocks paid jobs.') : $tr('Der Betreiber legt sie in der Serverkonfiguration fest.', 'The operator sets it in the server configuration.') ?></p>
                                </div>
                            </fieldset>
                        <?php else: ?>
                            <p class="ai-hint"><?= $tr('Diese Modellwahl gilt für die manuelle Übergabe an das Programm im Fall.', 'This model choice is used for manual handoffs to the program from a case.') ?></p>
                        <?php endif; ?>
                        <?php if ($kind === 'api' && $forRole === ''): ?>
                            <label class="ai-check"><input type="checkbox" name="confirmGlobalDefault" value="1" required>
                                <?= $escape($t('ai.assignment.confirm_global', ['roles'=>$roleLabels[$role]])) ?>
                            </label>
                        <?php endif; ?>
                        <div class="ai-actions"><button class="ai-button ai-primary" type="submit"><?= $forRole === '' ? $tr('Zuordnung speichern', 'Save assignment') : $tr('Modelleinstellungen speichern', 'Save model settings') ?></button></div>
                    </form>
                <?php endif; ?>
                </section>
                <?php if ($provider === 'commandcode'): ?>
                    <section class="ai-card ai-setup-stage" id="provider-budget">
                        <h2><?= $t('Anbieterbudget (USD)') ?></h2>
                        <p class="ai-hint" id="provider-budget-help"><?= $t('Das Anbieterbudget begrenzt Command-Code-Aufrufe über die Laufzeit dieser Installation. Für Berichtsrunden gilt zusätzlich das Gesamtbudget.') ?></p>
                        <form method="post" action="<?= $escape($stepUrl('connect')) ?>#provider-budget">
                            <?php $fields('provider-budget'); ?>
                            <label class="ai-field" for="ai-provider-budget"><?= $t('Budget (USD)') ?>
                                <input id="ai-provider-budget" type="number" name="providerBudget" value="<?= number_format($providerBudgetUsd, 6, '.', '') ?>"
                                       min="0" max="1000" step="0.000001" required inputmode="decimal" aria-describedby="provider-budget-help">
                            </label>
                            <button class="ai-button" type="submit"><?= $t('Budget speichern') ?></button>
                        </form>
                        <?php if ($connection): ?><p><a href="/ai/usage#quota-commandcode"><?= $t('Nutzung und Kontingente ansehen') ?></a></p><?php endif; ?>
                    </section>
                <?php endif; ?>
                <?php if ($provider === 'openai' && $connection && in_array($step, ['connect', 'models'], true)): ?>
                    <p class="ai-setup-next"><?= $tr('Für direkte OpenAI-E-Mail-Entwürfe reicht der gespeicherte Schlüssel.', 'The saved key is sufficient for direct OpenAI email drafts.') ?>
                        <a class="ai-text-link" href="/settings/ai"><?= $tr('Schreibprofil wählen', 'Choose writing profile') ?></a></p>
                <?php endif; ?>
            </div>
    </div></main>
<?php
$pageContent = ob_get_clean();
require __DIR__.'/layout.php';
