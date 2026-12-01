<?php
$researchStates = ['queued'=>$tr('Recherche wartet','Research queued'), 'running'=>$tr('Recherche läuft','Research running'),
    'failed'=>$tr('Recherche fehlgeschlagen','Research failed'), 'completed'=>$tr('Recherche abgeschlossen','Research finished')];
$textStates = ['queued'=>$tr('wartet','queued'), 'running'=>$tr('läuft','running'), 'done'=>$tr('fertig','finished'),
    'budget_blocked'=>$t('Budget ausgeschöpft'),
    'rate_limited'=>$tr('Ratenlimit','rate limited'), 'cancelled'=>$tr('abgebrochen','cancelled')];
?>
<?php if (!$available): ?>
    <p class="ai-notice"><?= $tr('Für die Kontaktliste ist die Datenbankmigration Version20261124070000 erforderlich.', 'Apply migration Version20261124070000 to use the contact queue.') ?></p>
<?php elseif (!$view['rows']): ?>
    <p class="ai-notice"><?= $tr('Auf dieser Seite sind keine Fälle vorgemerkt.','There are no queued cases on this page.') ?></p>
<?php else: ?>
    <ul class="contact-work-list">
    <?php foreach ($view['rows'] as $row):
        $id = $row['finding_id']; $path = '/findings/'.rawurlencode($id);
        $research = $researchStates[$row['research_state']] ?? $tr('Recherche offen','Awaiting research');
        if ($row['suggestions']) $research = $tr('Kontaktvorschläge','Suggested contacts');
        elseif ($row['research_result'] === 'not_found') $research = $tr('Keine Kontakte gefunden','No contacts found');
        elseif ($row['research_result'] === 'invalid') $research = $tr('Kontaktdatei ungültig','Invalid contact file');
        elseif ($row['research_result'] === 'expired' || $row['research_result'] === 'found') $research = $tr('Kontaktdaten nicht mehr aktuell','Contact details are out of date');
        elseif ($row['research_result'] === 'error') $research = $tr('Abruf fehlgeschlagen','Lookup failed');
        if (!$row['binding'] && !$row['channel'] && !$row['text_state']) $research = $tr('Erstkontakt nicht verfügbar','First contact unavailable');
        elseif (!$row['can_research'] && !$row['channel'] && !$row['text_state']) $research = $tr('Recherche gesperrt','Research blocked');
        $pending = in_array($row['research_state'], ['queued','running'], true);
        $directHunter = $hunterConfigured && !$row['hunter_blocked'] && $row['can_hunter_direct'];
        $emailAvailable = $row['channel'] === 'email' || in_array('email', array_column($row['suggestions'],'channel'), true);
        $offerWriter = $row['can_draft'] && $emailAvailable;
        $reuseDraft = $row['can_reuse_draft'] && $emailAvailable;
        $formFields = ['_token'=>$token,'finding'=>$id];
    ?>
        <li id="case-<?= $escape($id) ?>" class="contact-work-row">
            <div class="contact-work-case">
                <a class="ai-text-link contact-host" href="<?= $escape($path) ?>#kontakte"><?= $escape($row['hostname']) ?></a>
                <small><?= $escape(substr($id,0,8)) ?></small>
            </div>
            <div class="contact-work-step">
            <?php if ($row['text_state']): ?>
                <strong><?= $escape(($row['text_kind'] === 'review' ? 'Review' : 'Writer').' · '.($textStates[$row['text_state']] ?? $row['text_state'])) ?></strong>
                <?php if ($row['text_state'] === 'budget_blocked'): ?><a href="<?= \App\Service\ReportRoundBillingIssue::BUDGET_URL ?>"><?= $t('Budget einstellen') ?></a><?php endif; ?>
                <?php if ($row['model']): ?><small><?= $escape($row['model']) ?></small><?php endif; ?>
                <?php if ($row['open_draft']): ?>
                    <a class="ai-button ai-primary" href="<?= $escape($path.'/prepare-email?'.http_build_query(['round'=>$row['round_id'],'job'=>$row['job_id']])) ?>"><?= $tr('Entwurf öffnen','Open draft') ?></a>
                <?php else: ?>
                    <a class="ai-text-link" href="<?= $escape($path.'/report-rounds?round='.rawurlencode($row['round_id'])) ?>"><?= $tr('Berichtsrunde öffnen','Open report round') ?></a>
                <?php endif; ?>
            <?php endif; ?>
            <?php if ($row['gmail_state']): ?><small>Gmail · <?= $escape($row['gmail_state']) ?></small><?php endif; ?>
            <?php if ($row['channel']): ?>
                <span><?= $row['channel']==='email' ? $tr('Empfänger','Recipient') : $tr('Meldeportal','Reporting portal') ?> · <strong><?= $escape($row['destination']) ?></strong><?php if (!empty($row['person'])): ?> · <?= $escape($row['person']) ?><?php endif; ?></span>
            <?php elseif (!$row['text_state']): ?>
                <strong><?= $escape($research) ?></strong>
                <?php if ($row['provider']): ?><small><?= $escape(['security_txt'=>'security.txt','hunter'=>'Hunter.io','ai_web'=>$t('Websuche')][$row['provider']] ?? $row['provider']) ?></small><?php endif; ?>
            <?php endif; ?>

            <?php
            $researchCase = $row;
            $researchCasePath = $path;
            require __DIR__.'/contact-research-status.php';
            ?>
            <?php if ($row['route_foreign_source']): ?><small><?= $escape($t('Fremdquelle')) ?></small><?php endif; ?>
            <?php if (!$row['channel'] && ($row['can_research'] || $row['suggestions'] || $pending)): ?>
                <a class="ai-text-link" href="<?= $escape($path) ?>/contact-research<?= $row['suggestions'] || $pending ? '#lookup-results' : '' ?>"><?= $tr('Kontaktrecherche öffnen','Open contact research') ?> →</a>
            <?php endif; ?>
            <?php if ($row['can_research'] && !$pending && !$row['suggestions']): ?>
                <form class="contact-work-form" method="post" action="/ai/contact-queue">
                    <?php foreach ($formFields + ['hostname'=>strtolower(rtrim($row['hostname'],'.')),'binding'=>$row['binding']] as $name=>$value): ?>
                        <input type="hidden" name="<?= $escape($name) ?>" value="<?= $escape($value) ?>">
                    <?php endforeach; ?>
                    <?php if ($directHunter): ?>
                        <p class="ai-hint"><?= $tr('Hunter.io sucht nach Ansprechpartnern für','Hunter.io will search for contacts at') ?> <strong><?= $escape($row['hostname']) ?></strong>. <?= $tr('Die Abfrage kann Credits kosten.','This lookup may use credits.') ?></p>
                        <button class="ai-button ai-primary" name="action" value="hunter"><?= $tr('Jetzt bei Hunter.io suchen','Search Hunter.io now') ?></button>
                    <?php elseif ($hunterConfigured && !$row['hunter_blocked']): ?>
                        <label class="contact-check"><input type="checkbox" name="allow_hunter" value="1">
                            <span><?= $tr('Ohne Treffer auch Hunter.io nach Kontakten für','If no contacts are published, also ask Hunter.io about') ?> <?= $escape($row['hostname']) ?> <?= $tr('fragen (kann Credits kosten).','(may use credits).') ?></span></label>
                    <?php endif; ?>
                    <button class="ai-button<?= $directHunter ? '' : ' ai-primary' ?>" name="action" value="research"><?= $row['research_state'] ? $tr('security.txt erneut abrufen','Check security.txt again') : $tr('Recherche starten','Start research') ?></button>
                </form>
            <?php endif; ?>
            <?php if ($row['writer_held'] && $emailAvailable && !$reuseDraft): ?>
                <small><?= $t(\App\Service\OperatorBundleDecision::WRITER_HOLD_MESSAGE) ?></small>
            <?php endif; ?>
            <?php if ($row['suggestions'] || $offerWriter || $reuseDraft): ?>
                <form class="contact-work-form" method="post" action="/ai/contact-queue" data-handoff>
                    <?php foreach ($formFields + ['revision'=>$row['revision'],'binding'=>$row['binding'],'attempt_id'=>$row['attempt_id'],
                            'catalog'=>$writers['catalog'],'snapshot'=>$row['snapshot']] as $name=>$value): ?>
                        <input type="hidden" name="<?= $escape($name) ?>" value="<?= $escape($value) ?>">
                    <?php endforeach; ?>
                    <?php if ($row['suggestions']): ?>
                        <label><?= $tr('Meldeweg','Contact route') ?>
                            <select name="contact_index" required>
                            <?php if (count($row['suggestions'])>1): ?><option value=""><?= $tr('Kontakt auswählen','Choose a contact') ?></option><?php endif; ?>
                            <?php foreach ($row['suggestions'] as $index=>$candidate):
                                $hint = array_filter([$candidate['hunter']['person'] ?? null,$candidate['hunter']['position'] ?? null,$candidate['hunter']['department'] ?? null]);
                                if (($candidate['hunter']['provenance'] ?? '')==='inferred') $hint[]=$tr('von Hunter abgeleitet','inferred by Hunter');
                                if ($candidate['foreign_source']) $hint[]=$t('Fremdquelle');
                            ?>
                                <option value="<?= (int)$index ?>" data-channel="<?= $escape($candidate['channel']) ?>"><?= $escape(implode(' · ',[$candidate['value'],...$hint])) ?></option>
                            <?php endforeach; ?></select>
                        </label>
                        <?php if (in_array(true, array_column($row['suggestions'], 'foreign_source'), true)): ?>
                            <label class="contact-check"><input type="checkbox" name="confirm_foreign_source" value="1">
                                <span><?= $escape($t(\App\Service\ContactSourceEvidence::CONFIRM)) ?></span>
                            </label>
                        <?php endif; ?>
                    <?php endif; ?>
                    <?php if ($reuseDraft): ?>
                        <input type="hidden" name="round" value="<?= $escape($row['round_id']) ?>">
                        <input type="hidden" name="job" value="<?= $escape($row['job_id']) ?>">
                        <input type="hidden" name="language" value="<?= $escape($row['draft_language']) ?>">
                        <button class="ai-button ai-primary" name="action" value="use_draft"><?= $row['suggestions'] ? $tr('Kontakt übernehmen & fertigen Entwurf öffnen','Use contact & open finished draft') : $tr('Entwurf mit diesem Empfänger öffnen','Open draft with this recipient') ?></button>
                    <?php elseif ($offerWriter && $writers['options']): ?>
                        <div class="contact-writer" data-writer-fields>
                            <label>Writer
                                <select name="profile" required>
                                    <?php if (!in_array($writers['default'],array_column($writers['options'],'id'),true)): ?>
                                        <option value=""><?= $tr('Writer-Modell wählen','Choose a writer model') ?></option>
                                    <?php endif; ?>
                                    <?php foreach ($writers['options'] as $model):
                                        $rate = $model['live'] ? number_format($model['estimate']/1000000,6,$locale==='de' ? ',' : '.','').' USD' : $tr('Lokaler Testlauf','Local simulation');
                                    ?><option data-live="<?= (int)$model['live'] ?>" value="<?= $escape($model['id']) ?>"<?= $model['id']===$writers['default'] ? ' selected' : '' ?>><?= $escape($model['label'].' · '.$rate) ?></option><?php endforeach; ?>
                                </select>
                            </label>
                            <label><?= $tr('Entwurfssprache','Draft language') ?>
                                <select name="language"><?php foreach (['de'=>'Deutsch','en'=>'English'] as $code=>$label): ?><option value="<?= $code ?>"<?= $locale===$code?' selected':'' ?>><?= $label ?></option><?php endforeach; ?></select>
                            </label>
                        </div>
                        <?php if (in_array(true,array_column($writers['options'],'live'),true)): ?>
                            <label class="contact-check" data-live-consent><input type="checkbox" name="live" value="1"><span><?= $tr('Sprache, Befundbezeichnungen und Prüfstatus mit der Schreibanweisung an den Anbieter senden und die angezeigten Kosten freigeben.', 'Send the language, finding labels, verification status and writing instructions to the provider and approve the cost shown.') ?></span></label>
                        <?php endif; ?>
                        <button class="ai-button ai-primary" type="submit" name="action" value="draft"><?= $row['suggestions'] ? $tr('Kontakt übernehmen & Entwurf einreihen','Use contact & queue draft') : $tr('Entwurf einreihen','Queue draft') ?></button>
                    <?php endif; ?>
                    <?php if ($row['suggestions']): ?>
                        <button class="ai-button" formnovalidate name="action" value="contact"><?= $tr('Kontakt übernehmen','Use contact') ?></button>
                    <?php endif; ?>
                </form>
            <?php endif; ?>
            <?php if ($row['channel'] && !$offerWriter && !$row['writer_held'] && !$row['text_state']): ?>
                <a class="ai-text-link" href="<?= $escape($path) ?>/prepare-email"><?= $tr('E-Mail-Vorbereitung öffnen','Open email preparation') ?></a>
            <?php endif; ?>
            <?php if ($offerWriter && !$reuseDraft): ?>
                <?php if (!$writers['options']): ?><p><?= $t('Kein einsatzbereites Writer-Modell verfügbar.') ?></p><?php endif; ?>
                <?php $billingIssues = $writers['billingIssues']['writer'] ?? []; require __DIR__.'/report-billing-issues.php'; ?>
                <a class="ai-text-link" href="/ai/models#role-writer"><?= $tr('Writer-Modelle verwalten','Manage writer models') ?></a>
            <?php endif; ?>
            </div>
            <details class="contact-work-more">
                <summary><?= $tr('Fallaktionen','Case actions') ?></summary>
                <a class="ai-text-link" href="<?= $escape($path) ?>#kontakte"><?= $tr('Kontaktakte öffnen','Open contact record') ?></a>
                <form action="/ai/contact-queue" method="post">
                    <?php foreach ($formFields as $name=>$value): ?><input type="hidden" name="<?= $escape($name) ?>" value="<?= $escape($value) ?>"><?php endforeach; ?>
                    <button class="ai-button" type="submit" name="action" value="remove"><?= $tr('Aus Liste nehmen','Remove from list') ?></button>
                </form>
            </details>
        </li>
    <?php endforeach; ?></ul>
<?php endif; ?>
<?php if ($page>1 || $view['next']): ?>
<nav class="ai-actions" aria-label="<?= $tr('Weitere Fälle','More cases') ?>">
    <?php if ($page>1): ?><a href="?view=list&amp;page=<?= $page-1 ?>">← <?= $tr('Zurück','Previous') ?></a><?php endif; ?>
    <?php if ($view['next']): ?><a href="?view=list&amp;page=<?= $page+1 ?>"><?= $tr('Weiter','Next') ?> →</a><?php endif; ?>
</nav>
<?php endif; ?>
<?php require __DIR__.'/contact-worker-activity.php'; ?>
