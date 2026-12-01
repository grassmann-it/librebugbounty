<?php
$phaseNames = [
    'ready' => $tr('Vorgemerkt', 'Ready'),
    'research' => $tr('Recherche', 'Research'),
    'contact' => $tr('Meldeweg', 'Contact route'),
    'writing' => $tr('Texterstellung', 'Writing'),
    'review' => $tr('Textprüfung', 'Draft review'),
    'closed' => $tr('Abgeschlossen', 'Closed'),
];
$lanes = array_fill_keys(array_keys($phaseNames), []);
foreach ($view['rows'] as $item) {
    $lanes[$item['phase']][] = $item;
}
$options = $writers['options'] ?? [];
$researchResults = [
    'not_found' => $tr('Kein Kontakt gefunden', 'No contact found'),
    'invalid' => $tr('Kontaktdatei ungültig', 'Invalid contact file'),
    'expired' => $tr('Kontaktdatei abgelaufen', 'Contact file expired'),
    'error' => $tr('Abruf fehlgeschlagen', 'Lookup failed'),
];
?>
<div class="contact-board" data-contact-board lang="<?= $escape($locale) ?>">
<?php if (!$available): ?>
    <p class="ai-notice"><?= $tr('Die Kontaktliste benötigt die Datenbankmigration Version20261124070000.', 'Apply migration Version20261124070000 to use the contact queue.') ?></p>
<?php elseif (!$view['rows']): ?>
    <p class="ai-notice"><?= $tr('Auf dieser Seite sind keine Fälle vorgemerkt.', 'There are no queued cases on this page.') ?></p>
    <?php if (!($rulesEnabled ?? false)): ?>
        <a class="ai-text-link" href="/settings/ai/workflow-rules"><?= $tr('Ablaufregel anlegen', 'Create workflow rule') ?> →</a>
    <?php endif; ?>
<?php else: ?>
    <form action="/ai/contact-queue?page=<?= (int)$page ?>" method="post" data-board-form>
        <input type="hidden" name="_token" value="<?= $escape($token) ?>">
        <div class="contact-board-tools" hidden data-board-tools>
            <div class="contact-board-config">
                <label><?= $tr('Stapelaktion', 'Batch action') ?>
                    <select name="action" required>
                        <option value=""><?= $tr('Aktion wählen …', 'Choose an action…') ?></option>
                        <option value="batch_prepare" data-submit="<?= $tr('Vorbereitung starten', 'Start preparation') ?>"><?= $tr('Kontakte und Entwürfe vorbereiten', 'Prepare contacts and drafts') ?></option>
                        <option value="batch_research" data-submit="<?= $tr('Recherche starten', 'Start research') ?>"><?= $tr('Betreiberkontakte recherchieren', 'Research operator contacts') ?></option>
                        <option value="batch_drafts" data-submit="<?= $tr('Entwürfe einreihen', 'Queue drafts') ?>"><?= $tr('Entwürfe erstellen', 'Prepare drafts') ?></option>
                        <?php if ($rulesEnabled ?? false): ?>
                            <option value="batch_rules" data-submit="<?= $tr('Regeln anwenden', 'Apply rules') ?>"><?= $tr('Passende Ablaufregel anwenden', 'Apply matching workflow rule') ?></option>
                        <?php endif; ?>
                    </select>
                </label>
                <fieldset disabled hidden data-mode-fields="batch_research batch_prepare">
                    <label><?= $tr('Kontaktquelle', 'Contact source') ?>
                        <select name="mode">
                            <option value="security"><?= $tr('Nur security.txt', 'security.txt only') ?></option>
                            <?php if ($hunterConfigured): ?>
                                <option value="fallback"><?= $tr('security.txt, bei Bedarf Hunter.io', 'security.txt, then Hunter.io if needed') ?></option>
                                <option value="hunter"><?= $tr('Hunter.io nach erfolgloser Recherche', 'Hunter.io after an unsuccessful lookup') ?></option>
                            <?php endif; ?>
                            <?php if (!empty($webSettings)): ?>
                                <option value="web_fallback"><?= $tr('security.txt, ohne Treffer KI-Webrecherche', 'security.txt, then AI web research if no contact is found') ?></option>
                            <?php endif; ?>
                        </select>
                    </label>
                </fieldset>
                <fieldset disabled hidden data-mode-fields="batch_drafts batch_prepare">
                    <input type="hidden" name="catalog" value="<?= $escape($writers['catalog'] ?? '') ?>">
                    <?php if ($options): ?>
                        <label><?= $tr('Writer und Kosten pro Fall', 'Writer and cost per case') ?>
                            <select name="profile" required>
                                <?php if (!in_array($writers['default'], array_column($options, 'id'), true)): ?>
                                    <option value=""><?= $tr('Modell wählen …', 'Choose a model…') ?></option>
                                <?php endif; ?>
                                <?php foreach ($options as $model):
                                    $rate = $model['estimate'] === null ? $tr('Preis fehlt', 'Price unavailable')
                                        : ($model['live'] ? number_format($model['estimate']/1000000, 6, $locale === 'de' ? ',' : '.', '').' USD' : $tr('Lokaler Testlauf', 'Local simulation'));
                                    ?>
                                    <option value="<?= $escape($model['id']) ?>" data-live="<?= (int)$model['live'] ?>" data-estimate="<?= $escape($model['estimate']) ?>"<?= $model['id'] === $writers['default'] ? ' selected' : '' ?><?= $model['estimate'] === null ? ' disabled' : '' ?>><?= $escape($model['label'].' · '.$rate) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <label><?= $tr('Entwurfssprache', 'Draft language') ?>
                            <select name="language">
                                <?php foreach (['de'=>'Deutsch','en'=>'English'] as $code => $label): ?>
                                    <option value="<?= $code ?>"<?= $locale === $code ? ' selected' : '' ?>><?= $label ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                    <?php require __DIR__.'/round-writing-style.php'; ?>
                    <?php else: ?>
                        <p><?= $t('Kein einsatzbereites Writer-Modell verfügbar.') ?> <a class="ai-text-link" href="/ai/models#role-writer"><?= $t('Writer-Modelle einrichten') ?></a></p>
                    <?php endif; ?>
                    <?php $billingIssues = $writers['billingIssues']['writer'] ?? []; require __DIR__.'/report-billing-issues.php'; ?>
                </fieldset>
                <?php if ($rulesEnabled ?? false): ?>
                    <fieldset hidden disabled data-mode-fields="batch_rules">
                        <input type="hidden" name="rules_revision" value="<?= $escape($rulesRevision) ?>">
                    </fieldset>
                <?php endif; ?>
                <a class="ai-text-link contact-rules-link" href="/settings/ai/workflow-rules"><?= ($rulesEnabled ?? false) ? $tr('Ablaufregeln', 'Workflow rules') : $tr('Ablaufregel anlegen', 'Create workflow rule') ?> →</a>
            </div>
            <div class="contact-board-select" data-select-tools hidden>
                <label><input type="checkbox" data-select-page> <span><?= $tr('Alle geeigneten Fälle auf dieser Seite', 'All eligible cases on this page') ?> (<span data-eligible-count>0</span>)</span></label>
                <a class="ai-text-link" href="#contact-batch-review" data-selection-link hidden><?= $tr('Auswahl prüfen', 'Review selection') ?> (<span data-selection-count>0</span>) ↓</a>
            </div>
        </div>
        <div class="contact-board-lanes">
        <?php foreach ($phaseNames as $phase => $name): ?>
            <section class="contact-board-lane" data-phase="<?= $phase ?>" aria-labelledby="contact-phase-<?= $phase ?>">
                <div class="contact-lane-heading"><h3 id="contact-phase-<?= $phase ?>"><?= $escape($name) ?></h3><span><?= count($lanes[$phase]) ?></span></div>
                <?php if ($lanes[$phase]): ?><ul class="contact-lane-cards">
                <?php foreach ($lanes[$phase] as $item):
                    $id = $item['finding_id'];
                    $hostname = strtolower(rtrim($item['hostname'], '.'));
                    $details = '/ai/contact-queue?view=list&page='.(int)$page.'#case-'.rawurlencode($id);
                    $draftHref = $item['draft_href'] ?? null;
                    $recipient = ($item['channel'] === 'email') ? $item['destination'] : '';
                    $researching = in_array($item['research_state'], ['queued','running'], true);
                    $research = $item['batch_eligible'] && $item['can_research'] && !$researching && !$item['suggestions'];
                    $draft = $item['batch_eligible'] && $item['can_draft'];
                    $provider = ['hunter'=>'Hunter.io','ai_web'=>$t('Websuche'),'security_txt'=>'security.txt'][$item['provider']] ?? $item['provider'];
                    $jobStatus = match ($item['text_state']) {
                        'queued' => $tr('Wartet', 'Queued'),
                        'running' => $tr('Läuft', 'Running'),
                        'cancelled' => $tr('Abgebrochen', 'Cancelled'),
                        'rate_limited' => $tr('Anbieterlimit erreicht', 'Rate limited'),
                        'budget_blocked' => $t('Budget ausgeschöpft'),
                        'stale' => $tr('Grundlage veraltet', 'Case data changed'),
                        default => $tr('Auftrag prüfen', 'Check text job'),
                    };
                    $gmailTrackingLabel = \App\Service\GmailFollowUpService::STATUS_LABELS[$item['gmail_tracking'] ?? ''] ?? null;
                    $gmailStatus = $gmailTrackingLabel !== null ? $t($gmailTrackingLabel) : match ($item['gmail_state']) {
                        'verified' => $tr('Gmail-Entwurf angelegt', 'Gmail draft created'),
                        'pending' => $tr('Gmail-Bestätigung ausstehend', 'Gmail confirmation pending'),
                        default => $tr('Gmail-Status prüfen', 'Check Gmail status'),
                    };
                    $status = match ($phase) {
                        'ready' => $item['batch_eligible'] ? $tr('Bereit zur Bearbeitung', 'Ready to process') : $tr('Fall einzeln prüfen', 'Check case details'),
                        'research' => $researching ? $provider.' · '.($item['research_state'] === 'running' ? $tr('läuft', 'running') : $tr('wartet', 'queued'))
                            : ($researchResults[$item['research_result']] ?? $tr('Recherche prüfen', 'Check research')),
                        'contact' => $item['channel'] ? $item['destination'] : (!empty($item['gmail_contact_decision'])
                            ? $t('Falscher Kontakt') : $tr('Kontaktvorschläge', 'Suggested contacts').' · '.count($item['suggestions'])),
                        'writing' => $jobStatus.($item['model'] ? ' · '.$item['model'] : ''),
                        'review' => $item['gmail_state'] ? $gmailStatus : ($item['text_state'] === 'done' ? ($item['open_draft'] ? $tr('E-Mail-Entwurf bereit', 'Email draft ready') : $tr('Textfassung bereit', 'Text ready')) : $jobStatus),
                        'closed' => $item['gmail_state'] ? $gmailStatus : $tr('Kontakt bearbeitet', 'Contact handled'),
                    };
                    $draftLabel = $item['gmail_state'] ? $tr('Gmail-Status öffnen', 'Open Gmail status')
                        : ($item['open_draft'] ? $tr('E-Mail prüfen', 'Review email') : $tr('Textrunde öffnen', 'Open text round'));
                    ?>
                    <li class="contact-board-card" id="case-<?= $escape($id) ?>">
                        <div class="contact-card-title">
                            <?php if ($item['batch_eligible']): ?>
                                <label class="contact-card-check" hidden>
                                    <input type="checkbox" disabled name="ids[]" value="<?= $escape($id) ?>" aria-label="<?= $escape($tr('Fall auswählen', 'Select case').' · '.$hostname.' · '.$id) ?>"
                                        data-host="<?= $escape($hostname) ?>" data-recipient="<?= $escape($recipient) ?>"
                                        data-research="<?= (int)$research ?>" data-hunter="<?= (int)($research && $item['can_hunter_direct']) ?>" data-draft="<?= (int)$draft ?>">
                                </label>
                                <fieldset disabled hidden data-case-fields>
                                    <?php foreach (['hostname'=>$hostname, 'binding'=>$item['binding'], 'snapshot'=>$item['snapshot'], 'revision'=>$item['revision']] as $field => $value): ?>
                                        <input type="hidden" name="cases[<?= $escape($id) ?>][<?= $field ?>]" value="<?= $escape($value) ?>">
                                    <?php endforeach; ?>
                                </fieldset>
                            <?php endif; ?>
                            <a href="<?= $escape($details) ?>" class="contact-card-host"><?= implode('.<wbr>', array_map($escape, explode('.', $hostname))) ?></a>
                        </div>
                        <p><?= $escape($status) ?></p>
                        <?php if ($item['text_state'] === 'budget_blocked'): ?><a class="ai-text-link" href="<?= \App\Service\ReportRoundBillingIssue::BUDGET_URL ?>"><?= $t('Budget einstellen') ?></a><?php endif; ?>
                        <?php if ($draft && !$options && $item['channel'] === 'email'): ?>
                            <p><?= $t('Kein einsatzbereites Writer-Modell verfügbar.') ?> <a class="ai-text-link" href="/ai/models#role-writer"><?= $t('Writer-Modelle einrichten') ?></a></p>
                            <?php $billingIssues = $writers['billingIssues']['writer'] ?? []; require __DIR__.'/report-billing-issues.php'; ?>
                        <?php endif; ?>
                        <?php
                        $researchCase = $item;
                        $researchCasePath = '/findings/'.rawurlencode($id);
                        require __DIR__.'/contact-research-status.php';
                        ?>
                        <?php if ($item['route_foreign_source'] || in_array(true, array_column($item['suggestions'], 'foreign_source'), true)): ?>
                            <small><?= $escape($t('Fremdquelle')) ?></small>
                        <?php endif; ?>
                        <?php if (!empty($item['gmail_contact_decision'])): ?>
                            <a class="ai-text-link" href="/findings/<?= $escape($id) ?>?tab=contacts"><?= $escape($t('Kontakt neu wählen')) ?> →</a>
                        <?php endif; ?>
                        <?php if (!$item['channel'] && ($item['can_research'] || $item['suggestions'] || $researching)): ?>
                            <a class="ai-text-link" href="/findings/<?= $escape(rawurlencode($id)) ?>/contact-research<?= $item['suggestions'] || $researching ? '#lookup-results' : '' ?>"><?= $item['suggestions'] ? $tr('Meldeweg wählen','Choose contact route') : $tr('Kontaktrecherche öffnen','Open contact research') ?> →</a>
                        <?php endif; ?>
                        <?php if ($draftHref): ?>
                            <a class="ai-text-link" href="<?= $escape($draftHref) ?>"><?= $escape($draftLabel) ?> →</a>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
                </ul><?php endif; ?>
            </section>
        <?php endforeach; ?>
        </div>
        <section class="contact-batch-review" id="contact-batch-review" aria-labelledby="contact-selection-title" tabindex="-1" hidden>
            <h3 id="contact-selection-title"><?= $tr('Ausgewählte Fälle', 'Selected cases') ?> <span data-selection-count>0</span></h3>
            <ul class="contact-selected-cases" data-selected-cases data-no-recipient="<?= $tr('Text ohne E-Mail-Empfänger', 'Text without an email recipient') ?>"
                data-with-lookup="<?= $tr('Kontaktsuche', 'Contact lookup') ?>" data-skip-lookup="<?= $tr('Ohne neue Kontaktsuche', 'No new contact lookup') ?>"></ul>
            <div data-security-note hidden><?= $tr('Der Worker liest die security.txt jeder ausgewählten Domain.', 'The worker reads the security.txt file for each selected domain.') ?></div>
            <p data-prepare-note hidden><?= $tr('Die Texterstellung kann während der Kontaktsuche beginnen. Bereits vorhandene Vorschläge oder Texte für dieselbe Grundlage werden wiederverwendet.', 'Writing can begin while contact research is running. Existing suggestions or drafts for the same case data are reused.') ?></p>
            <fieldset data-approval="hunter" disabled hidden>
                <p data-fallback-note><?= $tr('Nach einer erfolglosen security.txt-Recherche kann der Worker die jeweilige Domain an Hunter.io übermitteln.', 'After an unsuccessful security.txt lookup, the worker may send that domain to Hunter.io.') ?></p>
                <p data-hunter-note><?= $tr('Der Worker übermittelt jede aufgeführte Domain an Hunter.io zur Kontaktsuche.', 'The worker sends each listed domain to Hunter.io for contact discovery.') ?></p>
                <label><input type="checkbox" name="hunter_consent" value="1" required> <?= $tr('Ich gebe diese Domains und den möglichen Verbrauch von Hunter-Credits frei.', 'I approve sharing these domains and the possible use of Hunter credits.') ?></label>
            </fieldset>
            <?php if (!empty($webSettings)): ?>
                <fieldset data-approval="web" disabled hidden>
                    <?php require __DIR__.'/contact-board-web-grant.php'; ?>
                </fieldset>
            <?php endif; ?>
            <fieldset data-approval="writer" disabled hidden>
                <p><?= $tr('Der Anbieter erhält je Fall die Sprache, Bezeichnungen und Prüfstatus der freigegebenen Befunde sowie die Schreibanweisung. Empfänger und technische Details werden lokal ergänzt.', 'For each case, the provider receives the language, labels and verification status of approved findings, and the writing instructions. The recipient and technical details are added locally.') ?></p>
                <label><input type="checkbox" name="live" value="1" required> <span><?= $tr('Ich gebe die Übermittlung und die geschätzten Gesamtkosten frei', 'I approve sharing this material and the total estimated cost') ?> · <strong data-total-cost></strong></span></label>
            </fieldset>
            <p data-rules-note hidden><?= $tr('Pro Fall gilt die erste passende aktive Regel. Ihre gespeicherten Anbieter- und Kostenfreigaben gelten für diesen Lauf.', 'Each case uses the first matching active rule and its saved provider and cost approvals.') ?></p>
            <button class="ai-button ai-primary" type="submit" disabled data-start-batch><?= $tr('Stapel starten', 'Start batch') ?></button>
        </section>
    </form>
    <?php if (!empty($webSettings)):
        $webCases = array_filter($view['rows'], static fn ($item) => $item['batch_eligible'] && $item['can_research'] && !$item['suggestions']
            && !in_array($item['research_state'], ['queued','running'], true));
        if ($webCases): ?>
        <noscript>
            <form method="post" action="/ai/contact-queue?page=<?= (int)$page ?>" class="contact-batch-review">
                <h3><?= $tr('security.txt, ohne Treffer KI-Webrecherche', 'security.txt, then AI web research if no contact is found') ?></h3>
                <input type="hidden" name="_token" value="<?= $escape($token) ?>">
                <input type="hidden" name="action" value="batch_research"><input type="hidden" name="mode" value="web_fallback">
                <fieldset><legend><?= $tr('Fälle auswählen', 'Select cases') ?></legend>
                    <?php foreach ($webCases as $item): $id = $item['finding_id']; $hostname = strtolower(rtrim($item['hostname'], '.')); ?>
                        <label><input type="checkbox" name="ids[]" value="<?= $escape($id) ?>"> <?= $escape($hostname) ?> · <?= $escape(substr($id,-8)) ?></label>
                        <?php foreach (['hostname'=>$hostname,'binding'=>$item['binding'],'snapshot'=>$item['snapshot'],'revision'=>$item['revision']] as $key=>$value): ?>
                            <input type="hidden" name="cases[<?= $escape($id) ?>][<?= $escape($key) ?>]" value="<?= $escape($value) ?>">
                        <?php endforeach; ?>
                    <?php endforeach; ?>
                </fieldset>
                <?php require __DIR__.'/contact-board-web-grant.php'; ?>
                <button type="submit" class="ai-button ai-primary"><?= $tr('Recherche einreihen', 'Queue research') ?></button>
            </form>
        </noscript>
    <?php endif; endif; ?>
<?php endif; ?>
<?php if ($page > 1 || $view['next']): ?>
    <nav class="ai-actions" aria-label="<?= $tr('Weitere Fälle', 'More cases') ?>">
        <?php if ($page > 1): ?><a class="ai-text-link" href="?page=<?= $page-1 ?>">← <?= $tr('Zurück', 'Previous') ?></a><?php endif; ?>
        <span><?= $tr('Seite', 'Page') ?> <?= (int)$page ?></span>
        <?php if ($view['next']): ?><a class="ai-text-link" href="?page=<?= $page+1 ?>"><?= $tr('Weiter', 'Next') ?> →</a><?php endif; ?>
    </nav>
<?php endif; ?>
</div>
