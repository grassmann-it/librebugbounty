<?php
$path = '/settings/ai/workflow-rules';
$money = static fn (int $amount) => number_format($amount / 1000000, 6, $locale === 'de' ? ',' : '.', '').' USD';
$availableProfiles = array_column($writers['options'], null, 'id');

$pageTitle = $tr('Ablaufregeln','Workflow rules').' · '.\App\AppInfo::NAME;
$activeWorkspace = 'ai';
$workspaceSection = 'workflow-rules';
$shellClass = 'ai-shell';
ob_start();
?>
<link rel="stylesheet" href="/css/ai-settings.css?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/css/ai-settings.css'), 0, 16) ?>">
<link rel="stylesheet" href="/css/contact-workflow-rules.css?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/css/contact-workflow-rules.css'), 0, 16) ?>">
<script defer src="/js/contact-workflow-rules.js?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/js/contact-workflow-rules.js'), 0, 16) ?>"></script>
<?php
$pageHead = ob_get_clean();
ob_start();
?>
<main id="main" tabindex="-1" class="ai-main"><div class="ai-content ai-workspace workflow-rules">
    <header class="ai-heading"><div><h1><?= $tr('Ablaufregeln','Workflow rules') ?></h1>
        <p><?= $tr('Entscheide anhand von Domainendung und freigegebenem Befund, welcher Arbeitsschritt folgt.', 'Choose the next step by domain ending and approved finding type.') ?></p></div>
        <?php if ($available && !$editor): ?><a class="ai-button ai-primary" href="<?= $path ?>?new=1#rule-editor"><?= $tr('Regel anlegen','Add rule') ?></a><?php endif; ?>
    </header>
    <?php if ($error): ?><p class="ai-notice" role="alert" data-tone="error"><?= $escape($error) ?></p><?php endif; ?>
    <?php if ($notice): ?><p class="ai-notice" role="status" data-tone="success"><?= $escape($notice) ?></p><?php endif; ?>
    <?php if (!$available): ?><p class="ai-notice"><?= $tr('Für Ablaufregeln ist die Datenbankmigration Version20261124080000 erforderlich.', 'Apply database migration Version20261124080000 to use workflow rules.') ?></p>
    <?php elseif ($rules || !$editor): ?>
    <section class="ai-card rule-list" aria-labelledby="rules-heading">
        <div class="ai-editor-heading"><h2 id="rules-heading"><?= $tr('Gespeicherte Regeln','Saved rules') ?></h2></div>
        <p class="ai-hint"><?= $tr('Je Auslöser gilt die erste passende aktive Regel in dieser Reihenfolge. Kleinere Prioritätszahlen kommen zuerst.', 'For each trigger, the first matching active rule in this order wins. Lower priority numbers come first.') ?></p>
        <ol>
        <?php foreach ($rules as $rule):
            $filters = [];
            if ($rule['tld'] !== '') $filters[] = '.'.$rule['tld'];
            if ($rule['component'] !== '') $filters[] = $components[$rule['component']];
            $destination = $stagedRules ? $t('stages.'.$rule['target_stage']) : $actions[$rule['action']];
            if (in_array($rule['action'], ['draft','prepare'], true)) $destination .= ' · '.$rule['label'].' · '.strtoupper($rule['language']);
        ?>
            <li id="rule-<?= $escape($rule['id']) ?>">
                <div class="rule-identity">
                    <span class="rule-priority" title="<?= $tr('Priorität','Priority') ?>"><?= $tr('Priorität','Priority') ?> <?= (int)$rule['priority'] ?></span>
                    <strong><?= $escape(str_starts_with($rule['name'], 'stages.seed.') ? $t($rule['name']) : $rule['name']) ?></strong>
                    <span><?= $escape($filters ? implode(' + ', $filters) : $tr('Alle passenden Fälle','All eligible cases')) ?> → <?= $escape($destination) ?></span>
                </div>
                <div class="rule-controls">
                    <span class="ai-pill"><?= $rule['enabled'] ? $escape($triggers[$rule['trigger']]) : $tr('Pausiert','Paused') ?></span>
                    <a class="ai-text-link" href="<?= $path ?>?edit=<?= rawurlencode($rule['id']) ?>#rule-editor" aria-label="<?= $escape($tr('Regel bearbeiten','Edit rule').' · '.$rule['name']) ?>"><?= $tr('Bearbeiten','Edit') ?></a>
                    <?php if ($rule['enabled']): ?><form method="post" action="<?= $path ?>">
                        <input type="hidden" name="_token" value="<?= $escape($token) ?>">
                        <input type="hidden" name="id" value="<?= $escape($rule['id']) ?>">
                        <input type="hidden" name="revision" value="<?= $escape($rule['revision']) ?>">
                        <button class="rule-link" name="intent" value="disable" aria-label="<?= $escape($tr('Regel pausieren','Pause rule').' · '.$rule['name']) ?>"><?= $tr('Pausieren','Pause') ?></button>
                    </form><?php endif; ?>
                </div>
            </li>
        <?php endforeach; ?></ol>
    </section>
    <?php endif; ?>

    <?php if ($available && $editor): ?>
    <section class="ai-card rule-editor" id="rule-editor" aria-labelledby="editor-heading">
        <div class="ai-editor-heading">
            <h2 id="editor-heading"><?= $form['id'] !== '' ? $tr('Regel bearbeiten','Edit rule') : $tr('Regel anlegen','Add rule') ?></h2>
            <?php if ($rules): ?><a class="ai-text-link" href="<?= $path ?>"><?= $tr('Zur Übersicht','Back to rules') ?></a><?php endif; ?>
        </div>
        <form method="post" action="<?= $path ?>#rule-editor" data-workflow-rule>
            <input type="hidden" name="_token" value="<?= $escape($token) ?>">
            <input type="hidden" name="catalog" value="<?= $escape($writers['catalog']) ?>">
            <input type="hidden" name="id" value="<?= $escape($form['id']) ?>">
            <input type="hidden" name="revision" value="<?= $escape($form['revision']) ?>">
            <?php if ($form['id'] === ''): ?><input type="hidden" name="create_id" value="<?= $escape($form['create_id']) ?>"><?php endif; ?>
            <?php // Implicit submission (Enter in a field) uses the first submit button: keep it identical to "Save rule", never the preview. ?>
            <button class="lbb-visually-hidden" name="intent" value="save" tabindex="-1" aria-hidden="true"><?= $tr('Regel speichern','Save rule') ?></button>

            <fieldset><legend><?= $tr('Welche Fälle?','Which cases?') ?></legend>
                <div class="rule-fields">
                    <label><?= $tr('Domainendung','Domain ending') ?>
                        <input name="tld" maxlength="64" spellcheck="false" autocomplete="off" placeholder="<?= $tr('Alle, z. B. .de','Any, e.g. .de') ?>" value="<?= $escape($form['tld']) ?>"></label>
                    <label><?= $tr('Cribrum-Befund im freigegebenen Bericht','Cribrum finding in the approved report') ?>
                        <select name="component"><?php foreach ($components as $value=>$label): ?><option value="<?= $escape($value) ?>"<?= $form['component']===$value ? ' selected' : '' ?>><?= $escape($label) ?></option><?php endforeach; ?></select></label>
                </div>
                <button type="submit" class="rule-link" name="intent" value="preview" formnovalidate><?= $tr('Treffer auf dem Board anzeigen','Preview matches on the board') ?></button>
                <?php if ($preview !== null): ?><div class="rule-preview" role="status" data-rule-preview>
                    <strong><?= $escape(sprintf($tr('Passende vorgemerkte Fälle: %d','Matching cases on the board: %d'), $preview['total'])) ?></strong>
                    <?php if ($preview['hosts']): ?><ul><?php foreach ($preview['hosts'] as $host): ?><li><?= $escape($host) ?></li><?php endforeach; ?></ul><?php endif; ?>
                </div><?php endif; ?>
            </fieldset>

            <fieldset><legend><?= $tr('Was soll passieren?','What should happen?') ?></legend>
                <div class="rule-fields">
                    <label><?= $tr('Auslöser','Trigger') ?>
                        <select name="trigger"><?php foreach ($triggers as $value=>$label): ?><option value="<?= $value ?>"<?= $form['trigger']===$value ? ' selected' : '' ?>><?= $escape($label) ?></option><?php endforeach; ?></select></label>
                    <?php if ($stagedRules): ?>
                        <label><?= $escape($t('stages.enqueue')) ?>
                            <select name="target_stage"><?php for ($step = 1; $step <= 5; ++$step): ?>
                                <option value="<?= $step ?>"<?= (int)$form['target_stage'] === $step ? ' selected' : '' ?>><?= $escape($t('stages.'.$step)) ?></option>
                            <?php endfor; ?></select>
                        </label>
                        <?php if ($cribrumOption): ?>
                            <label><input type="checkbox" name="cribrum_ai" value="1"<?= (string)$form['cribrum_ai'] === '1' ? ' checked' : '' ?>> <?= $escape($t('KI-Auswertung vor Entwurf')) ?></label>
                        <?php endif; ?>
                        <label><?= $escape($t('stages.gmail_mode')) ?>
                            <select name="gmail_mode"><?php foreach (['batch','auto'] as $mode): ?>
                                <option value="<?= $mode ?>"<?= $form['gmail_mode'] === $mode ? ' selected' : '' ?>><?= $escape($t('stages.gmail_'.$mode)) ?></option>
                            <?php endforeach; ?></select>
                        </label>
                        <?php foreach (\App\Service\SettingsService::STAGE_COSTS as $cost => [$default,$min,$max]): ?>
                            <label><?= $escape($t('stages.'.$cost)) ?>
                                <input type="number" name="<?= $escape($cost) ?>" min="<?= $min ?>" max="<?= $max ?>"
                                    placeholder="<?= $default ?>" value="<?= $escape($form[$cost]) ?>">
                            </label>
                        <?php endforeach; ?>
                    <?php else: ?>
                    <label><?= $tr('Aktion','Action') ?>
                        <select name="action"><?php foreach ($actions as $value=>$label): ?><option value="<?= $value ?>"<?= $form['action']===$value ? ' selected' : '' ?>><?= $escape($label) ?></option><?php endforeach; ?></select></label>
                    <?php endif; ?>
                </div>
                <?php if (!$stagedRules): ?>
                <p class="ai-hint"><?= $tr('Manuelle Regeln gelten für die Auswahl auf dem Kontaktboard. Automatische Regeln greifen ab dem nächsten im Review bestätigten Fall.', 'Manual rules apply to the selected cases on the contact board. Automatic rules apply to cases confirmed in review from now on.') ?></p>
                <div class="rule-writer" data-rule-writer>
                    <div class="rule-fields">
                        <label><?= $tr('Writer für Entwürfe','Draft writer') ?>
                            <select name="profile">
                                <?php if (!isset($availableProfiles[$form['profile']])): ?><option value="" selected><?= $tr('Einsatzbereiten Writer wählen','Choose a ready writer') ?></option><?php endif; ?>
                                <?php foreach ($writers['options'] as $option): ?><option value="<?= $escape($option['id']) ?>" data-live="<?= (int)$option['live'] ?>"<?= $form['profile']===$option['id'] ? ' selected' : '' ?>><?= $escape($option['label'].' · '.($option['live'] ? $money($option['estimate']).' / '.$tr('Versuch','attempt') : $tr('Lokaler Testlauf','Local simulation'))) ?></option><?php endforeach; ?>
                            </select></label>
                        <label><?= $tr('Entwurfssprache','Draft language') ?>
                            <select name="language"><option value="de"<?= $form['language']==='de' ? ' selected' : '' ?>>Deutsch</option><option value="en"<?= $form['language']==='en' ? ' selected' : '' ?>>English</option></select></label>
                    </div>
                    <?php $billingIssues = $writers['billingIssues']['writer'] ?? []; require __DIR__.'/report-billing-issues.php'; ?>
                    <a class="ai-text-link" href="/ai/models#role-writer"><?= $tr('Writer-Modelle verwalten','Manage writer models') ?></a>
                    <?php if (array_filter($writers['options'], static fn ($option) => $option['live'])): ?>
                    <div class="rule-consent" data-rule-consent>
                        <label class="ai-check"><input type="checkbox" name="live" value="1">
                            <span><?= $tr('Für jeden Treffer dieser Regel dürfen Sprache, Befundbezeichnungen, Prüfstatus und Schreibanweisung an den gewählten Anbieter gehen. Ich gebe die angezeigten Kosten pro Versuch frei.', 'For each match, the selected provider may receive the language, finding labels, review status and writing instructions. I approve the displayed cost per attempt.') ?></span></label>
                        <?php if ($budget !== null): ?><p class="ai-hint"><?= $tr('Gesamtbudget für HTTP-Berichtsrunden','Total budget for HTTP report rounds') ?> · <?= $escape($money($budget)) ?></p><?php endif; ?>
                    </div><?php endif; ?>
                </div>
                <?php endif; ?>
            </fieldset>

            <div class="rule-fields rule-meta">
                <label><?= $tr('Regelname (optional)','Rule name (optional)') ?>
                    <input name="name" maxlength="100" value="<?= $escape($form['name']) ?>" placeholder="<?= $tr('Aus Bedingung und Aktion übernehmen','Use the condition and action') ?>"></label>
                <label><?= $tr('Priorität','Priority') ?>
                    <input name="priority" type="number" min="1" max="999" value="<?= $escape($form['priority']) ?>" required></label>
            </div>
            <label class="ai-check"><input type="checkbox" name="enabled" value="1"<?= $form['enabled']==='1' ? ' checked' : '' ?>> <?= $tr('Regel aktiv','Enable this rule') ?></label>
            <button type="submit" class="ai-button ai-primary" name="intent" value="save"><?= $tr('Regel speichern','Save rule') ?></button>
        </form>
    </section>
    <?php endif; ?>
    <?php if ($recent): ?>
    <details class="ai-card rule-history"><summary><?= $tr('Letzte Regelausführungen','Recent rule activity') ?> · <?= count($recent) ?></summary>
        <ol><?php foreach ($recent as $entry):
            $href = '/findings/'.rawurlencode($entry['finding_id']);
            if ($entry['round_id']) $href .= '/report-rounds?round='.rawurlencode($entry['round_id']);
            $stateLabel = match ($entry['state']) {
                'done' => $tr('Ausgeführt','Applied'), 'queued' => $tr('Vorgemerkt','Queued'),
                default => $tr('Übersprungen','Skipped'),
            };
        ?>
            <li><div><a class="ai-text-link" href="<?= $escape($href) ?>"><?= $escape($entry['hostname']) ?></a> · <?= $escape($entry['rule_name']) ?></div>
                <p><?= $escape($stateLabel) ?> · <?= $escape($actions[$entry['action']]) ?>
                    <?php if ($entry['message']): ?> · <?= $escape($t($entry['message'])) ?><?php endif; ?>
                    · <time datetime="<?= gmdate(DATE_ATOM, (int)$entry['created_at']) ?>"><?= $escape($i18n->formatDateTime(new DateTimeImmutable('@'.$entry['created_at']))) ?></time></p></li>
        <?php endforeach; ?></ol>
    </details><?php endif; ?>
</div></main>
<?php
$pageContent = ob_get_clean();
require __DIR__.'/layout.php';
