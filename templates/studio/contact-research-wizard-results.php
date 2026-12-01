<?php
$jobLabels = ['queued'=>$tr('Wartet','Queued'),'running'=>$tr('Läuft','Running'),'completed'=>$tr('Abgeschlossen','Completed'),'failed'=>$tr('Fehlgeschlagen','Failed')];
$resultLabels = ['found'=>$tr('Treffer','Contacts found'),'not_found'=>$tr('Kein Kontakt gefunden','No contact found'),'invalid'=>$tr('Ungültige Daten','Invalid data'),
    'expired'=>$tr('Abgelaufen','Expired'),'error'=>$tr('Abruf fehlgeschlagen','Lookup failed'),'pending'=>$tr('Wartet','Pending')];
$types = ['personal'=>$tr('Persönlich','Personal'),'generic'=>$tr('Funktionspostfach','Role address'),'unknown'=>$tr('Unbekannt','Unknown')];
$origins = ['found'=>$tr('Veröffentlicht','Published'),'inferred'=>$tr('Abgeleitet','Inferred'),'previously_found'=>$tr('Früher veröffentlicht','Previously published'),'unknown'=>$tr('Unbekannt','Unknown')];
$verification = ['valid'=>$tr('Gültig','Valid'),'invalid'=>$tr('Ungültig','Invalid'),'accept_all'=>'Accept-all','webmail'=>'Webmail','disposable'=>$tr('Wegwerfadresse','Disposable'),'unknown'=>$tr('Unbekannt','Unknown')];
$link = static function (mixed $url, ?string $label = null) use ($researchHostname,$t,$escape): void {
    if (\App\Service\ContactSourceEvidence::host($url) !== null): ?>
    <a class="ai-text-link" href="<?= $escape($url) ?>" target="_blank" rel="noopener noreferrer"><?= $escape($label ?: $url) ?> ↗</a>
    <?php if (\App\Service\ContactSourceEvidence::isForeign($url, $researchHostname)): ?> · <strong><?= $escape($t('Fremdquelle')) ?></strong><?php endif; endif;
};
?>
<section class="ai-card research-section" id="lookup-results" data-research-results data-pending="<?= (int)(bool)$pending ?>"
    data-source-ready="<?= (int)$ready ?>" data-refresh-url="<?= $escape($refresh.'&view=results') ?>" aria-labelledby="results-heading">
<div class="research-section-heading"><h2 id="results-heading"><?= $tr('Rechercheergebnisse','Research results') ?><?php if ($total): ?> <span class="research-count"><?= (int)$total ?></span><?php endif; ?></h2>
<a class="ai-text-link" href="<?= $escape($refresh) ?>#lookup-results"><?= $tr('Aktualisieren','Refresh') ?></a></div>
<?php if ($request->query->getString('queued') === '1'): ?><p class="research-info" role="status"><?= $escape($t('Der Rechercheauftrag wurde angenommen.')) ?><?php if ($next !== 'none'): ?> <?= $escape(sprintf($tr('Wenn security.txt fehlt, folgt %s.','If security.txt is missing, %s follows.'),$sourceLabels[$next])) ?><?php endif; ?></p>
<?php elseif ($request->query->getString('reused') === '1'): ?><p class="research-info" role="status"><?= $escape($t('Für diese Fallgrundlage liegt bereits eine Recherche vor.')) ?></p><?php endif; ?>
<?php if ($pending): ?><ul class="research-jobs" aria-live="polite"><?php foreach ($pending as $job): ?><li><strong><?= $escape($sourceLabels[$job['provider']] ?? $job['provider']) ?></strong><span><?= $escape($jobLabels[$job['state']]) ?></span></li><?php endforeach; ?></ul>
<?php elseif (!$history && !$jobs && !$total): ?><p class="research-info"><?= $tr('Für diesen Fall liegt noch keine Recherche vor.','This case has no contact research yet.') ?></p>
<?php endif; ?>
<?php if ($jobs && $jobs[0]['state'] === 'failed'): $failedProvider = $jobs[0]['provider']; ?>
<p class="ai-notice" data-tone="error"><?= $escape($sourceLabels[$failedProvider] ?? $failedProvider) ?> · <?= $escape(\App\Service\ContactResearchError::translate($t, $jobs[0]['error'])) ?></p>
<?php if (!$pending && !$blocked && !$state['selected'] && isset($sourceLabels[$failedProvider]) && empty($options[$failedProvider]['blocked'])): ?>
<?php if (isset($jobs[0]['retry_at'])): ?>
<p><?= $escape($t('Die Recherche kann ab {time} wiederholt werden.', ['time' => $formatRetry($jobs[0]['retry_at'])])) ?></p>
<?php else: ?>
<a class="ai-text-link" href="<?= $escape($path.'?source='.$failedProvider) ?>#source-options"><?= $escape($t('Recherche erneut versuchen')) ?></a>
<?php endif; endif; endif; ?>
<?php
foreach (['hunter' => 'hunter', 'ai_web' => 'web'] as $recoveryProvider => $recoveryPrefix) {
    $unsettledLookups = $options[$recoveryProvider]['unsettled'] ?? [];
    $lookupResolved = $request->query->getString($recoveryPrefix.'_resolved') === '1';
    if (!$unsettledLookups && !$lookupResolved) continue;
    $recoveryToken = $recoveryCsrf('finding_'.$recoveryPrefix.'_recovery_'.$id);
    $lookupRecoveryFields = '<input type="hidden" name="_token" value="'.$escape($recoveryToken).'"><input type="hidden" name="return_to_wizard" value="1">';
    require __DIR__.'/contact-lookup-recovery.php';
}
?>
<?php if ($total || $filtering): ?>
<details class="research-filters"<?= $filtering ? ' open' : '' ?>><summary><?= $tr('Kontakte filtern','Filter contacts') ?></summary>
<form method="get" action="<?= $escape($path) ?>#lookup-results">
<input type="hidden" name="source" value="<?= $escape($source) ?>"><input type="hidden" name="next" value="<?= $escape($next) ?>">
<div class="research-fields"><label><?= $tr('Name, Adresse oder Abteilung','Name, address or department') ?><input type="search" name="query" value="<?= $escape($filter['query']) ?>"></label>
<?php $menus = ['from'=>[$tr('Quelle','Source'),$sourceLabels]];
if ($hasHunter || $filter['kind'] || $filter['origin'] || $filter['verification']) {
    $menus += ['kind'=>[$tr('Adresstyp','Address type'),$types],'origin'=>[$tr('Hunter-Herkunft','Hunter provenance'),$origins],
        'verification'=>[$tr('Hunter-Zustellstatus','Hunter verification'),$verification]];
}
foreach ($menus as $key=>[$label,$choices]): ?>
<label><?= $label ?><select name="<?= $escape($key) ?>"><option value=""><?= $tr('Alle','All') ?></option>
<?php foreach ($choices as $value=>$choice): ?><option value="<?= $escape($value) ?>"<?= $filter[$key] === $value ? ' selected' : '' ?>><?= $escape($choice) ?></option><?php endforeach; ?>
</select></label><?php endforeach; ?></div>
<div class="research-actions"><button class="ai-button"><?= $tr('Filter anwenden','Apply filters') ?></button>
<?php if ($filtering): ?><a class="ai-text-link" href="<?= $escape($path.'?'.http_build_query(['source'=>$source,'next'=>$next])) ?>#lookup-results"><?= $tr('Zurücksetzen','Reset') ?></a><?php endif; ?></div>
</form></details><?php endif; ?>
<?php if (!$candidates && $filtering): ?><p class="research-info"><?= $tr('Kein Kontakt passt zu diesen Filtern.','No contacts match these filters.') ?></p><?php endif; ?>
<?php if ($candidates): ?>
<form method="post" action="<?= $escape($refresh) ?>#lookup-results" class="research-selection" data-selection-form>
<?php foreach (['_token'=>$token,'hostname'=>$hostname,'binding'=>$binding,'revision'=>$state['revision']] as $name=>$value): ?>
<input type="hidden" name="<?= $escape($name) ?>" value="<?= $escape($value) ?>"><?php endforeach; ?>
<fieldset><legend><?= $tr('Kontakt auswählen','Choose a contact') ?></legend>
<?php foreach ($candidates as $candidate): $contact = $candidate['contact']; $hunter = $contact['hunter'] ?? [];
    $routeEvidence = $candidate['evidence'];
    $inputId = 'contact-'.(int)$candidate['index'].'-'.$candidate['attempt_id'];
    ?>
<div class="research-candidate">
<label for="<?= $escape($inputId) ?>"><input type="radio" id="<?= $escape($inputId) ?>" name="candidate" value="<?= $escape($candidate['attempt_id'].'/'.$candidate['index']) ?>" data-channel="<?= $escape($contact['channel']) ?>" required<?= $blocked || !$state['available'] ? ' disabled' : '' ?>>
<span><small><?= $escape($sourceLabels[$candidate['provider']] ?? $candidate['provider']) ?> · <?= $contact['channel'] === 'email' ? $tr('E-Mail','Email') : $tr('Meldeportal','Reporting portal') ?></small>
<strong><?= $escape(preg_replace('/^mailto:/i','',$contact['value'])) ?></strong>
<?php if ($hunter): ?><small><?= $escape(implode(' · ',array_filter([$types[$hunter['type'] ?? 'unknown'] ?? '',
    $tr('Zustellstatus','Verification').' '.($verification[$hunter['verification'] ?? 'unknown'] ?? ''),isset($hunter['confidence']) ? $tr('Konfidenz','Confidence').' '.(int)$hunter['confidence'].'/100' : null]))) ?></small><?php endif; ?>
</span></label>
<?php require __DIR__.'/contact-research-origin.php'; ?>
</div><?php endforeach; ?></fieldset>
<?php if (!$blocked && $state['available']): ?>
<?php if (in_array(true, array_column($candidates, 'foreign_source'), true)): ?>
<label class="research-check"><input type="checkbox" name="confirm_foreign_source" value="1"><span><?= $escape($t(\App\Service\ContactSourceEvidence::CONFIRM)) ?></span></label>
<?php endif; ?>
<button class="ai-button" name="action" value="select" formnovalidate><?= $tr('Als Meldeweg übernehmen','Use as reporting route') ?></button>
<?php if (!$state['selected'] && $draftSnapshot && in_array('email',array_column(array_column($candidates,'contact'),'channel'),true)): ?>
<details class="research-draft" data-guided-draft><summary><?= $tr('Kontakt übernehmen und Entwurf vorbereiten','Use contact and prepare draft') ?></summary>
<?php require __DIR__.'/contact-draft-options.php'; ?>
</details><?php endif; endif; ?></form><?php endif; ?>
<?php if (!$blocked && !$state['selected'] && !$total && !$pending && ($history[0]['provider'] ?? '') === 'security_txt' && ($history[0]['result']['status'] ?? '') === 'not_found'): ?>
<div class="research-miss"><h3><?= $tr('Kein offizieller Meldeweg gefunden','No official reporting route found') ?></h3>
<div class="research-actions"><a class="ai-button" href="<?= $escape($path) ?>?source=ai_web#source-options"><?= $tr('Betreiber recherchieren','Research operator') ?></a>
<a class="ai-button" href="<?= $escape($path) ?>?source=hunter#source-options"><?= $tr('Hunter.io durchsuchen','Browse Hunter.io') ?></a></div></div>
<?php endif; ?>
<?php if ($history || $jobs): ?>
<details class="research-history"<?= !$total && !$pending ? ' open' : '' ?>><summary><?= $tr('Abfragen und Quellen','Lookups and sources') ?></summary>
<ul><?php foreach ($history as $attempt): $result = $attempt['result']; ?>
<li><strong><?= $escape($sourceLabels[$attempt['provider']] ?? $attempt['provider']) ?></strong> · <?= $escape($resultLabels[$result['status']] ?? $result['status']) ?> <small><?= $escape($attempt['fetched_at']) ?></small>
<?php foreach ($result['metadata']['operators'] ?? [] as $operator): ?><p><?= $tr('Betreiber','Operator') ?> · <?= $escape($operator['name'] ?? '') ?> <?php $link($operator['source'] ?? '',$tr('Quelle','Source')); ?></p><?php endforeach; ?>
<?php foreach ($result['metadata']['sources'] ?? [] as $reference): ?><p><?php $link($reference['url'] ?? '',$reference['title'] ?? null); ?></p><?php endforeach; ?>
<?php if (isset($result['metadata']['cached_from']) && $attempt['provider'] === 'ai_web'): ?>
<p><?= $escape($t('stages.web_cached')) ?></p>
<?php elseif (isset($result['metadata']['cost_microusd'])): ?>
<p><?= $tr('Kosten','Cost') ?> · <?= $escape(number_format($result['metadata']['cost_microusd'] / 1000000, 6, '.', '')) ?> USD</p>
<?php elseif (isset($result['metadata']['reserved_microusd'])): ?>
<p><?= $escape($t('stages.web_reserved', ['amount'=>number_format($result['metadata']['reserved_microusd'] / 1000000, 6, '.', '')])) ?></p>
<?php endif; ?>
<?php if (isset($result['metadata']['credits_used'])): ?><p><?= $tr('Gemeldeter Verbrauch','Reported usage') ?> · <?= $escape($result['metadata']['credits_used'].' '.($result['metadata']['credits_unit'] ?? '')) ?></p><?php endif; ?>
<?php if ($result['status'] !== 'found'): foreach ($result['warnings'] ?? [] as $warning): ?><p><?= $escape(\App\Service\ContactResearchError::translate($t, $warning)) ?></p><?php endforeach; endif; ?>
</li><?php endforeach; foreach ($jobs as $job): if ($job['state'] !== 'failed') continue; ?>
<li><?= $escape($sourceLabels[$job['provider']] ?? $job['provider']) ?> · <?= $escape($jobLabels['failed']) ?> <small><?= $escape($job['created_at']) ?></small><p><?= $escape(\App\Service\ContactResearchError::translate($t, $job['error'])) ?></p></li>
<?php endforeach; ?></ul></details><?php endif; ?>
<?php if (!$state['selected']): ?><div class="research-manual"><a class="ai-text-link" href="<?= $escape($findingPath) ?>#route-destination"><?= $escape($t('Meldeweg manuell eintragen')) ?> →</a></div><?php endif; ?>
</section>
