<?php
use App\Service\{AiConnectionStore, ModelRouteOverview, ReferralOffer};

$escape = static fn (mixed $value): string => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$title = $t('Modelle & Routen');
$path = ModelRouteOverview::PATH;
$url = static fn (array $params = [], string $anchor = ''): string =>
    $path.($params ? '?'.http_build_query($params, '', '&', PHP_QUERY_RFC3986) : '').($anchor !== '' ? '#'.$anchor : '');
$fields = static function (string $action = '') use ($token, $config, $escape): void { ?>
    <input type="hidden" name="_token" value="<?= $escape($token) ?>">
    <input type="hidden" name="revision" value="<?= $escape($config['revision']) ?>">
    <?php if ($action !== ''): ?><input type="hidden" name="action" value="<?= $escape($action) ?>"><?php endif; ?>
<?php };
$usesSubscription = static function (array $choice) use ($config): bool {
    $provider = $choice['provider'] ?? null;
    if ($provider === null) return $choice['billing'] === 'subscription';
    return isset($config['connections'][$provider])
        && AiConnectionStore::modelBilling($provider, $config['connections'][$provider], $choice['model']) === 'subscription';
};
$subscriptionConfirmation = static function (bool $required = false) use ($t, $escape): void { ?>
    <label class="model-checkbox"><input type="checkbox" name="confirmSubscription" value="1"<?= $required ? ' required' : '' ?>>
        <?= $escape($t('ai.assignment.confirm_subscription')) ?>
    </label>
<?php };
$routeConfirmation = static function () use ($t, $escape): void { ?>
    <label class="model-checkbox"><input type="checkbox" name="confirmGlobalDefault" value="1">
        <?= $escape($t('ai.routes.confirm_default')) ?>
    </label>
<?php };
$routePlaceholder = static function (string $selected, array $choices) use ($t, $escape): void { ?>
    <option value=""<?= $selected === '' ? ' selected' : '' ?>><?= $escape($t('Nicht konfiguriert')) ?></option>
    <?php if ($selected !== '' && !isset($choices[$selected])): ?>
        <option value="<?= $escape($selected) ?>" selected><?= $escape($selected.' · '.$t('Nicht verfügbar')) ?></option>
    <?php endif; ?>
<?php };
$billing = static function (array $model) use ($t): string {
    return match ($model['billing']) {
        'subscription' => $model['provider'] === 'nanogpt' ? $t('Im NanoGPT-Abo enthalten') : $t('Abo'),
        'cli' => $t('CLI-Übergabe'),
        'simulation' => $t('Lokale Simulation'),
        'free' => $t('Kostenlos'),
        'contact' => $t('Guthaben / Hunter-Credits'),
        default => $model['price'] ? $t('Guthaben') : $t('Preis fehlt'),
    };
};
$rate = static fn (array $price): string => $t('{input} / {output} USD je 1 Mio. Tokens', [
    'input'=>rtrim(rtrim(number_format($price['input'] / 1000, 3, '.', ''), '0'), '.'),
    'output'=>rtrim(rtrim(number_format($price['output'] / 1000, 3, '.', ''), '0'), '.'),
]);
$choiceLabel = static function (array $choice) use ($t, $billing): string {
    $label = $choice['model'].' · '.$choice['providerName'].' · '.$billing($choice);
    if (!in_array($choice['availability'], ['ready', 'missing_price'], true)) {
        $label .= ' · '.$t(ModelRouteOverview::availabilityReason($choice['availability'], $choice['provider']));
    }
    return $label;
};
$labels = ['writer'=>$t('Writer'), 'reviewer'=>$t('Reviewer')];
$quotaWindows = ['week'=>'Woche', 'five_hours'=>'5 Stunden', 'subscription'=>'Abo', 'window'=>'Zeitfenster', 'day'=>'Tag', 'trial'=>'Testkontingent'];
$quotaWindows += ['organization'=>'Organisationslimit', 'organization_model'=>'Modelllimit der Organisation'];
$quotaUnits = ['credits'=>'Credits', 'tokens'=>'Tokens', 'requests'=>'Anfragen', 'units'=>'Anbietereinheiten', 'input_tokens'=>'Eingabe-Tokens',
    'usd_credits'=>'USD-Guthaben'];
$saved = $request->query->all()['saved'] ?? null;
require __DIR__.'/ai-model-status.php';

$pageTitle = $title.' · '.\App\AppInfo::NAME;
$activeWorkspace = 'ai';
$workspaceSection = 'models';
$shellClass = 'ai-shell';
ob_start();
?>
<link rel="stylesheet" href="/css/ai-settings.css?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/css/ai-settings.css'), 0, 16) ?>">
<link rel="stylesheet" href="/css/ai-model-routes.css?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/css/ai-model-routes.css'), 0, 16) ?>">
<script defer src="/js/ai-model-routes.js?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/js/ai-model-routes.js'), 0, 16) ?>"></script>
<?php
$pageHead = ob_get_clean();
ob_start();
?>
<main id="main" tabindex="-1" class="ai-main"><div class="ai-content model-routes">
    <header class="lbb-pagehead">
        <h1><?= $escape($title) ?></h1>
        <nav class="lbb-pagehead-actions" aria-label="<?= $escape($title) ?>">
            <a class="lbb-btn lbb-btn--small" href="#routes"><?= $escape($t('Aufgaben')) ?></a>
            <a class="lbb-btn lbb-btn--small" href="#catalog"><?= $escape($t('Modellkatalog')) ?></a>
            <a class="lbb-btn lbb-btn--small" href="#providers"><?= $escape($t('Anbieter einrichten')) ?></a>
        </nav>
    </header>
    <?php if ($error): ?><p class="ai-notice" data-tone="error" role="alert"><?= $escape($error) ?></p>
    <?php elseif (in_array($saved, ['1', 'add', 'select', 'import', 'default', 'remove', 'clear-manual-default', 'configured', 'imported', 'source', 'budget', 'recommendation', 'removed', 'cribrum-route', 'contact-choice-route', 'operator-bundle-route', 'web-route', 'writer-sql-route', 'disclosure-budgets'], true)): ?>
        <p class="ai-notice" data-tone="success" role="status"><?= $escape($t($saved === 'recommendation' ? 'Empfehlung übernommen.' : 'Änderung gespeichert.')) ?></p>
    <?php endif; ?>

    <?php if ($config && $legacyDefaults): ?>
        <section class="ai-card" id="round-defaults">
            <h2><?= $escape($t('Standardmodelle prüfen')) ?></h2>
            <form method="post" action="<?= $path ?>#round-defaults">
                <?php $fields(); ?>
                <?php $hasSubscriptionChoice = false;
                foreach ($legacyDefaults as $name=>$selected):
                    $available = array_filter($config['profiles'], static fn (array $model): bool => $model['availability'] === 'ready' && in_array($name, $model['roles'], true));
                    $hasSubscriptionChoice = $hasSubscriptionChoice || (bool)array_filter($available, $usesSubscription);
                ?>
                    <label class="ai-field"><?= $escape($labels[$name]) ?>
                        <select name="<?= $name ?>" required>
                            <?php if (!isset($available[$selected])): ?><option value="" disabled selected><?= $escape($t('Modell wählen')) ?></option><?php endif; ?>
                            <?php foreach ($available as $id=>$model): ?><option value="<?= $escape($id) ?>"<?= $id === $selected ? ' selected' : '' ?>><?= $escape($model['model']) ?></option><?php endforeach; ?>
                        </select>
                    </label>
                <?php endforeach; ?>
                <?php $routeConfirmation(); ?>
                <?php if ($hasSubscriptionChoice) $subscriptionConfirmation(); ?>
                <button class="lbb-btn"><?= $escape($t('Standardmodelle speichern')) ?></button>
            </form>
        </section>
    <?php endif; ?>

    <section class="ai-card" id="routes" aria-labelledby="routes-heading">
        <h2 id="routes-heading"><?= $escape($t('Aufgaben')) ?></h2>
        <div class="model-table-scroll" role="region" tabindex="0" aria-labelledby="routes-heading">
        <table class="lbb-table model-table model-matrix">
            <thead><tr>
                <?php foreach (['Aufgabe', 'Modell', 'Anbieter', 'Abrechnung', 'Kontingent', 'Status', 'Aktion'] as $column): ?>
                    <th scope="col"<?= $column === 'Kontingent' ? ' class="model-quota"' : '' ?>><?= $escape($t($column)) ?></th>
                <?php endforeach; ?>
            </tr></thead>
            <tbody>
            <?php foreach ($matrix as $name=>$row): $model = $row['model']; $quota = $row['quota']; ?>
                <tr id="role-<?= $name ?>" <?= $name === 'operator_bundle' ? 'data-ai-task' : 'data-ai-role' ?>="<?= $name ?>">
                    <th scope="row"><?= $escape($t($row['label'])) ?></th>
                    <td data-label="<?= $escape($t('Modell')) ?>">
                        <?php if ($model): ?>
                            <code><?= $escape($model['model']) ?></code>
                            <?php if (isset($labels[$name])): ?><small><?= $escape($t('Standard')) ?></small><?php endif; ?>
                            <?php foreach ($model['sources'] ?? [] as $source=>$ready): ?>
                                <small><?= $escape($t($source)) ?> · <?= $escape($t($ready ? 'Bereit' : 'API-Schlüssel fehlt.')) ?></small>
                            <?php endforeach; ?>
                        <?php else: ?>—<?php endif; ?>
                        <?php if ($row['manual']): ?>
                            <small><?= $escape($t('CLI-Standard')) ?> · <code><?= $escape($row['manual']['model']) ?></code></small>
                        <?php endif; ?>
                        <?php
                        $additional = array_diff_key($config['assignedModels'][$name] ?? [], array_flip(array_filter([$model['id'] ?? null, $row['manual']['id'] ?? null])));
                        $additional += array_filter($config['profiles'] ?? [], static fn (array $candidate): bool =>
                            $candidate['provider'] === null && $candidate['id'] !== ($model['id'] ?? null) && in_array($name, $candidate['roles'], true));
                        if ($additional):
                        ?>
                            <details class="model-alternatives">
                                <summary><?= $escape($t('Weitere Modelle')) ?> (<?= count($additional) ?>)</summary>
                                <ul><?php foreach (array_slice($additional, 0, 4, true) as $id=>$source):
                                    $other = $config['models'][$id] ?? $config['profiles'][$id]; ?>
                                    <li><code><?= $escape($other['model']) ?></code><small><?= $escape($other['providerName'].' · '.$billing($other)) ?></small></li>
                                <?php endforeach; ?></ul>
                                <?php if (count($additional) > 4): ?><a href="#catalog"><?= $escape($t('Zum Modellkatalog')) ?></a><?php endif; ?>
                            </details>
                        <?php endif; ?>
                    </td>
                    <td data-label="<?= $escape($t('Anbieter')) ?>"><?= $escape($model['providerName'] ?? '—') ?>
                        <?php if ($row['manual']): ?><small><?= $escape($row['manual']['providerName']) ?></small><?php endif; ?>
                    </td>
                    <td data-label="<?= $escape($t('Abrechnung')) ?>"><?= $model ? $escape($billing($model)) : '—' ?>
                        <?php if (($model['billing'] ?? '') === 'metered' && $model['price']): ?><small><?= $escape($t('Eingabe / Ausgabe')) ?> · <?= $escape($rate($model['price'])) ?></small><?php endif; ?>
                        <?php if ($row['manual']): ?><small><?= $escape($t('CLI-Übergabe')) ?></small><?php endif; ?>
                    </td>
                    <td class="model-quota" data-label="<?= $escape($t('Kontingent')) ?>">
                        <?php if (isset($quota['percent'])): $percent = round($quota['percent'], 2); ?>
                            <?= $escape($t('{percent} % übrig', ['percent'=>$formatNumber($percent, fmod($percent, 1) ? 2 : 0)])) ?>
                            <small><?= $escape($t($quotaWindows[$quota['window']] ?? 'Zeitfenster')) ?></small>
                        <?php elseif (isset($quota['left'])): ?>
                            <?= $escape($formatNumber($quota['left'], fmod($quota['left'], 1) ? 2 : 0).' '.$t($quotaUnits[$quota['unit']] ?? 'Anbietereinheiten')) ?>
                        <?php elseif (!empty($quota['missingToken'])): ?>
                            <a href="/ai/connections/nanogpt"><?= $escape($t('Management-Token fehlt')) ?></a>
                        <?php elseif (!empty($quota['available']) && !isset($quota['time'])): ?>
                            <a href="/ai/usage#quota-commandcode"><?= $escape($t('Kontingent abrufen')) ?></a>
                        <?php elseif ($model): ?><?= $escape($t('Unbekannt')) ?>
                        <?php else: ?>—<?php endif; ?>
                        <?php if (isset($quota['time'])): ?><small><a href="/ai/usage"><?= $escape($t('Stand {date}', ['date'=>$formatDate($quota['time'])])) ?></a></small><?php endif; ?>
                    </td>
                    <td data-label="<?= $escape($t('Status')) ?>">
                        <?php $renderRouteStatus($row); ?>
                        <?php if (($model['availability'] ?? '') === 'missing_price' && $model['provider'] !== null):
                            $assignmentRole = $name === 'writer_sql' ? 'writer' : $name;
                            $tariff = '/ai/connections/'.$model['provider'].'?'.http_build_query(
                                ['step'=>'assign', 'forRole'=>$assignmentRole, 'role'=>$assignmentRole, 'model'=>$model['model']], '', '&', PHP_QUERY_RFC3986).'#model-billing';
                        ?><small><a href="<?= $escape($tariff) ?>"><?= $escape($t('Tarif ergänzen')) ?></a></small>
                        <?php elseif (($model['availability'] ?? '') === 'over_budget'): ?>
                            <small><a href="#round-budget"><?= $escape($t('Budget einstellen')) ?></a></small>
                        <?php elseif (($model['availability'] ?? '') === 'provider_budget'): ?>
                            <small><a href="<?= $model['provider'] === 'commandcode' ? '/ai/connections/commandcode#provider-budget' : '#disclosure-budgets' ?>"><?= $escape($t('Budget einstellen')) ?></a></small>
                        <?php endif; ?>
                    </td>
                    <td data-label="<?= $escape($t('Aktion')) ?>">
                        <?php if (isset($labels[$name]) && $config): ?>
                            <a class="lbb-btn" href="<?= $escape($url(['role'=>$name], 'role-'.$name)) ?>" aria-label="<?= $escape($t('{task} ändern', ['task'=>$t($row['label'])])) ?>"><?= $escape($t('Ändern')) ?></a>
                        <?php elseif ($name === 'cribrum' && $config): ?>
                            <?php $selected = $config['cribrumProfile'] ?? ''; ?>
                            <details class="model-contact-edit"><summary><?= $escape($t('Ändern')) ?></summary>
                                <form method="post" action="<?= $escape($url([], 'role-cribrum')) ?>">
                                    <?php $fields('cribrum-route'); ?>
                                    <label class="ai-field"><?= $escape($t('Modell für KI-Vorschläge')) ?>
                                        <select name="profile">
                                            <?php $routePlaceholder($selected, $config['cribrumChoices']); ?>
                                            <?php foreach ($config['cribrumChoices'] as $id => $choice): ?>
                                                <option value="<?= $escape($id) ?>"<?= $id === $selected ? ' selected' : '' ?>><?= $escape($choice['model'].' · '.$choice['providerName'].' · '.$billing($choice).($choice['billing'] === 'metered' ? ' · '.$rate($choice['price']) : '')) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </label>
                                    <label class="ai-field"><?= $escape($t('cribrum_ai.cost_limit')) ?>
                                        <input type="number" name="cost" min="0" max="2" step="0.000001" required value="<?= number_format($config['cribrumSettings']['cost'] / 1000000, 6, '.', '') ?>">
                                    </label>
                                    <label class="ai-field"><?= $escape($t('Kostenobergrenze pro Error-Lead-Prüfung (USD)')) ?>
                                        <input type="number" name="error_lead_cost" min="0" max="2" step="0.000001" required value="<?= number_format($config['cribrumSettings']['errorLeadCost'] / 1000000, 6, '.', '') ?>">
                                    </label>
                                    <label class="ai-field"><?= $escape($t('Maximale Anfragegröße pro Error-Lead-Prüfung (Bytes)')) ?>
                                        <input type="number" name="error_lead_context" min="<?= \App\Service\FindingAnalysisSuggestion::MIN_ERROR_LEAD_CONTEXT ?>" max="<?= \App\Service\FindingAnalysisSuggestion::MAX_ERROR_LEAD_CONTEXT ?>" step="1" required value="<?= $escape($config['cribrumSettings']['errorLeadContext']) ?>">
                                    </label>
                                    <label class="ai-field"><?= $escape($t('cribrum_ai.excerpt_limit')) ?>
                                        <input type="number" name="excerpt" min="0" max="65536" step="1" required value="<?= $escape($config['cribrumSettings']['excerpt']) ?>">
                                    </label>
                                    <?php $routeConfirmation(); ?>
                                    <?php if (array_filter($config['cribrumChoices'], $usesSubscription)) $subscriptionConfirmation(); ?>
                                    <button class="lbb-btn"><?= $escape($t('Speichern')) ?></button>
                                </form>
                            </details>
                        <?php elseif ($name === 'operator_bundle' && $config): ?>
                            <?php $selected = $config['storedDefaults'][ModelRouteOverview::TASK_SETTINGS[$name]] ?? ''; ?>
                            <details class="model-contact-edit"><summary><?= $escape($t('Ändern')) ?></summary>
                                <form method="post" action="<?= $escape($url([], 'role-operator_bundle')) ?>">
                                    <?php $fields('operator-bundle-route'); ?>
                                    <label class="ai-field"><?= $escape($t($row['label'])) ?>
                                        <select name="profile">
                                            <?php $routePlaceholder($selected, $config['operatorBundleChoices']); ?>
                                            <?php foreach ($config['operatorBundleChoices'] as $id => $choice): ?>
                                                <option value="<?= $escape($id) ?>"<?= $id === $selected ? ' selected' : '' ?>><?= $escape($choiceLabel($choice)) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </label>
                                    <label class="ai-field"><?= $escape($t('operator_bundle.cost')) ?>
                                        <input type="number" name="cost" min="0" max="2" step="0.000001" required value="<?= number_format($config['operatorBundleSettings']['cost'] / 1000000, 6, '.', '') ?>">
                                    </label>
                                    <?php $routeConfirmation(); ?>
                                    <?php if (array_filter($config['operatorBundleChoices'], $usesSubscription)) $subscriptionConfirmation(); ?>
                                    <button class="lbb-btn"><?= $escape($t('Speichern')) ?></button>
                                </form>
                            </details>
                        <?php elseif ($name === 'contact_choice' && $config): ?>
                            <?php $choiceSettings = $config['contactChoiceSettings'];
                            $selected = $config['storedDefaults'][ModelRouteOverview::TASK_SETTINGS[$name]] ?? ''; ?>
                            <details class="model-contact-edit"><summary><?= $escape($t('Ändern')) ?></summary>
                                <form method="post" action="<?= $escape($url([], 'role-contact_choice')) ?>">
                                    <?php $fields('contact-choice-route'); ?>
                                    <label class="ai-field"><?= $escape($t('contact_choice.title')) ?>
                                        <select name="profile">
                                            <?php $routePlaceholder($selected, $config['contactChoices']); ?>
                                            <?php foreach ($config['contactChoices'] as $id => $choice): ?>
                                                <option value="<?= $escape($id) ?>"<?= $id === $selected ? ' selected' : '' ?>><?= $escape($choiceLabel($choice)) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                        <small><?= $escape($t('contact_choice.recommendation')) ?></small>
                                    </label>
                                    <label class="ai-field"><?= $escape($t('contact_choice.cost')) ?>
                                        <input type="number" name="cost" min="0" max="2" step="0.000001" required value="<?= number_format($choiceSettings['cost'] / 1000000, 6, '.', '') ?>">
                                    </label>
                                    <label class="ai-field"><?= $escape($t('contact_choice.threshold')) ?>
                                        <input type="number" name="confidence" min="0" max="100" step="1" required value="<?= $choiceSettings['confidence'] ?>">
                                    </label>
                                    <label><input type="checkbox" name="allow_cc" value="1"<?= $choiceSettings['allowCc'] ? ' checked' : '' ?>> <?= $escape($t('contact_choice.allow_cc')) ?></label>
                                    <?php $routeConfirmation(); ?>
                                    <?php if (array_filter($config['contactChoices'], $usesSubscription)) $subscriptionConfirmation(); ?>
                                    <button class="lbb-btn"><?= $escape($t('Speichern')) ?></button>
                                </form>
                            </details>
                        <?php elseif (in_array($name, ['writer_sql','contact'], true) && $config): ?>
                            <?php $selected = $config['taskDefaults'][$name] ?? '';
                            $routeChoices = $name === 'contact' ? $config['webChoices'] : $sqlChoices; ?>
                            <details class="model-contact-edit"><summary><?= $escape($t('Ändern')) ?></summary>
                                <form method="post" action="<?= $escape($url([], 'role-'.$name)) ?>">
                                    <?php $fields($name === 'contact' ? 'web-route' : 'writer-sql-route'); ?>
                                    <label class="ai-field"><?= $escape($t($row['label'])) ?>
                                        <select name="profile">
                                            <?php $routePlaceholder($selected, $routeChoices); ?>
                                            <?php foreach ($routeChoices as $id=>$choice): ?>
                                                <option value="<?= $escape($id) ?>"<?= $id === $selected ? ' selected' : '' ?><?= $id !== $selected && $name === 'writer_sql' && !ModelRouteOverview::canSelectDefault($choice, $name) ? ' disabled' : '' ?>><?= $escape($name === 'contact' ? $choice['model'].' · '.$choice['providerName'] : $choiceLabel($choice)) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </label>
                                    <?php $routeConfirmation(); ?>
                                    <?php if ($name === 'writer_sql' && array_filter($sqlChoices, $usesSubscription)) $subscriptionConfirmation(); ?>
                                    <button class="lbb-btn"><?= $escape($t('Speichern')) ?></button>
                                </form>
                            </details>
                        <?php else: ?><button type="button" class="lbb-btn" disabled><?= $escape($t('Ändern')) ?></button><?php endif; ?>
                    </td>
                </tr>
                <?php if ($config && $role === $name): ?>
                <tr><td colspan="7" class="model-route-editor">
                    <div class="ai-editor-heading">
                        <strong><?= $escape($t('{task} ändern', ['task'=>$t($row['label'])])) ?></strong>
                        <a href="<?= $escape($url([], 'role-'.$name)) ?>"><?= $escape($t('Schließen')) ?></a>
                    </div>
                    <form method="get" action="<?= $path ?>#role-<?= $name ?>" class="model-inline-form">
                        <input type="hidden" name="role" value="<?= $name ?>">
                        <label class="ai-field"><?= $escape($t('Modell suchen')) ?>
                            <input type="search" name="q" maxlength="160" value="<?= $escape($query) ?>">
                        </label>
                        <button class="lbb-btn"><?= $escape($t('Filtern')) ?></button>
                    </form>
                    <?php if ($choices): ?>
                    <form method="post" action="<?= $escape($url(['role'=>$name], 'role-'.$name)) ?>" class="model-inline-form">
                        <?php $fields('select'); ?>
                        <label class="ai-field"><?= $escape($t('Standardmodell')) ?>
                            <select name="profile" required><option value=""><?= $escape($t('Modell wählen')) ?></option>
                                <?php foreach ($choices as $id=>$choice): ?>
                                    <option value="<?= $escape($id) ?>"<?= ModelRouteOverview::canSelectDefault($choice, $name) ? '' : ' disabled' ?>><?= $escape($choiceLabel($choice)) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <?php $routeConfirmation(); ?>
                        <?php if (array_filter($choices, $usesSubscription)) $subscriptionConfirmation(); ?>
                        <button class="lbb-btn lbb-btn--primary"><?= $escape($t('Standard speichern')) ?></button>
                    </form>
                    <?php else: ?><p class="ai-hint"><?= $escape($t('Keine einsatzbereiten Modelle für diese Auswahl.')) ?></p><?php endif; ?>
                    <?php if ($row['manual']): ?>
                        <form method="post" action="<?= $escape($url(['role'=>$name], 'role-'.$name)) ?>">
                            <?php $fields('clear-manual-default'); $routeConfirmation(); ?>
                            <button class="lbb-btn"><?= $escape($t('CLI-Standard aufheben')) ?></button>
                        </form>
                    <?php endif; ?>
                    <a href="#catalog"><?= $escape($t('Zum Modellkatalog')) ?></a>
                </td></tr>
                <?php endif; ?>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    </section>

    <?php if ($config): ?>
        <section class="ai-card" aria-labelledby="pilot-model-recommendation">
            <h2 id="pilot-model-recommendation"><?= $escape($t('stages.pilot_routes')) ?></h2>
            <dl class="model-recommendation">
                <?php foreach (ModelRouteOverview::PILOT_MODELS as $task=>[$provider,$recommended]): ?>
                    <div>
                        <dt><?= $escape($t($matrix[$task]['label'])) ?></dt>
                        <dd><code><?= $escape($recommended) ?></code> · <?= $escape(AiConnectionStore::PRESETS[$provider]['name']) ?></dd>
                    </div>
                <?php endforeach; ?>
            </dl>
            <p><?= $escape($t('stages.pilot_alternatives')) ?></p>
            <?php if (in_array(null, $pilotRecommendation, true)): ?>
                <p><?= $escape($t('Die vorgeschlagenen Modelle sind derzeit nicht verfügbar.')) ?></p>
            <?php else: ?>
                <form method="post" action="<?= $path ?>#routes" class="model-confirm">
                    <?php $fields('pilot-recommendation'); ?>
                    <?php foreach ($pilotRecommendation as $task=>$choice): ?>
                        <input type="hidden" name="<?= $escape($task) ?>" value="<?= $escape($choice['id']) ?>">
                    <?php endforeach; ?>
                    <label><input type="checkbox" name="confirm" value="1" required> <?= $escape($t('ai.routes.confirm_pilot')) ?></label>
                    <?php if (array_filter(array_diff_key($pilotRecommendation, ['contact'=>true]), $usesSubscription)) $subscriptionConfirmation(true); ?>
                    <button class="lbb-btn lbb-btn--primary"><?= $escape($t('Empfehlung übernehmen')) ?></button>
                </form>
            <?php endif; ?>
        </section>

        <details class="ai-card" aria-labelledby="model-recommendation">
            <summary id="model-recommendation"><?= $escape($t('stages.alternative_routes')) ?></summary>
            <dl class="model-recommendation">
                <div><dt><?= $escape($labels['writer']) ?></dt><dd><code>gpt-6.2-sol</code><?php if ($recommendation['writer']): ?> · <?= $escape($recommendation['writer']['providerName']) ?><?php endif; ?></dd></div>
                <div><dt><?= $escape($labels['reviewer']) ?></dt><dd><?php if ($recommendation['reviewer']): ?><code><?= $escape($recommendation['reviewer']['model']) ?></code> · <?php else: ?>GLM · <?php endif; ?><?= $escape($t('NanoGPT-Abo')) ?></dd></div>
            </dl>
            <?php if ($recommendation['reasons']): ?>
                <ul class="model-route-reasons"><?php foreach ($recommendation['reasons'] as $reason):
                    $params = $reason['params'];
                    if (isset($params['reason'])) $params['reason'] = $t($params['reason']);
                ?><li><?= $escape($t($reason['message'], $params)) ?></li><?php endforeach; ?></ul>
            <?php else: ?>
                <form method="post" action="<?= $path ?>#routes" class="model-confirm">
                    <?php $fields('recommendation'); ?>
                    <input type="hidden" name="writer" value="<?= $escape($recommendation['writer']['id']) ?>">
                    <input type="hidden" name="reviewer" value="<?= $escape($recommendation['reviewer']['id']) ?>">
                    <label><input type="checkbox" name="confirm" value="1" required> <?= $escape($t('Beide Modelle als Standard für Berichtsrunden setzen.')) ?></label>
                    <?php if ($usesSubscription($recommendation['writer']) || $usesSubscription($recommendation['reviewer'])) $subscriptionConfirmation(true); ?>
                    <button class="lbb-btn lbb-btn--primary"><?= $escape($t('Empfehlung übernehmen')) ?></button>
                </form>
            <?php endif; ?>
        </details>

        <?php require __DIR__.'/ai-model-catalog.php'; ?>

        <details class="ai-card model-budget" id="disclosure-budgets"<?= $saved === 'disclosure-budgets' ? ' open' : '' ?>>
            <summary><?= $escape($t('stages.budget_settings')) ?></summary>
            <form method="post" action="<?= $path ?>#disclosure-budgets" class="model-inline-form">
                <?php $fields('disclosure-budgets'); ?>
                <?php foreach ($config['budgetLimits'] as $key=>$amount): ?>
                    <label class="ai-field"><?= $escape($key === 'stages.budget' ? $t($key) : $t('ai.budget.usd_label', ['label'=>$t($key)])) ?>
                        <input type="number" name="<?= $escape(str_replace('.', '_', $key)) ?>" min="0" max="1000" step="0.000001"
                            required value="<?= number_format($amount / 1000000, 6, '.', '') ?>">
                    </label>
                <?php endforeach; ?>
                <button class="lbb-btn"><?= $escape($t('Budget speichern')) ?></button>
            </form>
            <p class="ai-hint"><a href="/settings#settings-stage-web_microusd"><?= $escape($t('stages.web_microusd')) ?></a> · <?= $escape($t('ai.budget.web_unit_example')) ?></p>
        </details>
        <details class="ai-card model-budget" id="round-budget"<?= $saved === 'budget' ? ' open' : '' ?>>
            <summary><?= $escape($t('Gesamtbudget für kostenpflichtige Berichtsrunden (USD)')) ?></summary>
            <p class="ai-hint"><?= $escape($t('Das Budget gilt für kostenpflichtige Textaufträge über die gesamte Laufzeit dieser Installation.')) ?></p>
            <?php if ($budgetEditable): ?>
                <form method="post" action="<?= $path ?>#round-budget" class="model-inline-form">
                    <?php $fields('budget'); ?>
                    <label class="ai-field"><?= $escape($t('Budget (USD)')) ?>
                        <input type="number" name="budget" min="0" max="100000" step="0.000001" required value="<?= number_format($config['registry']['budget'] / 1000000, 6, '.', '') ?>">
                    </label>
                    <button class="lbb-btn"><?= $escape($t('Budget speichern')) ?></button>
                </form>
            <?php else: ?>
                <p><?= number_format($config['registry']['budget'] / 1000000, 6, '.', '') ?> USD · <?= $escape($t('Ändere budgetMicroUsd in der Serverkonfiguration AI_ROUND_CONFIG.')) ?></p>
            <?php endif; ?>
            <?php if (isset($config['connections']['commandcode'])): ?>
                <p><a href="/ai/connections/commandcode#provider-budget"><?= $escape($t('Command-Code-Budget einstellen')) ?></a></p>
            <?php endif; ?>
        </details>
    <?php endif; ?>

    <section class="ai-card" id="providers" aria-labelledby="model-providers">
        <h2 id="model-providers"><?= $escape($t('Anbieter einrichten')) ?></h2>
        <div class="model-providers">
            <?php foreach (['api'=>'API-Schlüssel', 'cli'=>'CLI-Programme', 'contact'=>'Kontaktsuche'] as $kind=>$heading): ?>
            <section>
                <h3><?= $escape($t($heading)) ?></h3>
                <ul>
                    <?php foreach ($providers[$kind] ?? [] as $id=>$providerRow): ?>
                        <li><a href="/ai/connections/<?= $escape($id) ?>?step=<?= $escape($providerRow['step']) ?>"><?= $escape($providerRow['name']) ?></a>
                            <span class="lbb-badge lbb-badge--<?= $providerRow['ready'] ? 'ok' : 'outline' ?>"><?= $escape($t($providerRow['ready'] ? 'Bereit' : 'Nicht konfiguriert')) ?></span></li>
                    <?php endforeach; ?>
                </ul>
            </section>
            <?php endforeach; ?>
        </div>
        <?php $offer = ReferralOffer::NANOGPT; ?>
        <details class="ai-example">
            <summary><?= $escape($t('NanoGPT-Konto eröffnen')) ?></summary>
            <p><?= $escape($t($offer['scope'])) ?></p>
            <a class="ai-text-link" href="<?= $escape($offer['url']) ?>" target="_blank" rel="sponsored noopener noreferrer" referrerpolicy="no-referrer"><?= $escape($t('Mit Referral-Link anmelden')) ?></a>
            <p class="ai-hint"><?= $escape($t($offer['disclosure'])) ?></p>
        </details>
    </section>
</div></main>
<?php
$pageContent = ob_get_clean();
require __DIR__.'/layout.php';
