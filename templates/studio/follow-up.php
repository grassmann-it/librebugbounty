<?php
$statusLabels = ['pending' => 'Abruf vorgemerkt', 'found' => 'Kontaktvorschläge gefunden', 'expired' => 'Abgelaufene Angaben', 'not_found' => 'Keine security.txt gefunden', 'invalid' => 'Ungültige Angaben', 'error' => 'Abruf fehlgeschlagen'];
$contactProviderOptions ??= [];
$contactResearchAvailable ??= false;
$contactResearchJobs ??= [];
$researchHostname = strtolower(rtrim($finding->getDomain()->getHostname(), '.'));
$canRetryContactResearch = $contactResearchAvailable && $workState['available']
    && !$workState['checksBlocked'] && !$workState['contactBlocked'] && !$finding->isDiscarded();
$jobStatusLabels = ['queued' => 'Recherche wartet', 'running' => 'Recherche läuft', 'completed' => 'Recherche abgeschlossen', 'failed' => 'Recherche fehlgeschlagen'];
$resultIds = array_column($contactHistory, 'id');
$activeJobStates = ['queued', 'running'];
$contactResearchJobs = array_filter($contactResearchJobs, static fn (array $job): bool =>
    in_array($job['state'], $activeJobStates, true) || $job['error'] !== null || !in_array($job['id'], $resultIds, true));
?>
  <section class="studio-work-card" id="kontakte" aria-labelledby="contact-discovery-title" tabindex="-1">
    <h2 id="contact-discovery-title"><?= $escape($t('Kontaktvorschläge')) ?></h2>
    <a class="studio-detail-button" href="<?= $escape($findingPath) ?>/contact-research"><?= $locale === 'de' ? 'Betreiber und Kontakte recherchieren' : 'Research operator and contacts' ?> →</a>
    <?php if ($worklistAvailable ?? false): ?>
      <?php if ($onContactList): ?>
        <a class="studio-detail-button" href="/ai/contact-queue?page=<?= $contactListPage ?>#case-<?= $escape($finding->getId()) ?>"><?= $locale === 'de' ? 'In Kontakt-Warteschlange öffnen' : 'Open in contact queue' ?></a>
      <?php elseif (!$workState['contactBlocked'] && !$finding->isDiscarded()): ?>
        <form action="/ai/contact-queue" method="post">
          <?= $csrfField('contact_worklist') ?><input type="hidden" name="finding" value="<?= $escape($finding->getId()) ?>">
          <?php if (!$workState['checksBlocked'] && empty($contactRoute['selected'])): ?>
          <input type="hidden" name="hostname" value="<?= $escape(strtolower(rtrim($finding->getDomain()->getHostname(), '.'))) ?>">
          <button class="studio-detail-button" type="submit" name="action" value="add_research"><?= $locale === 'de' ? 'Kontaktrecherche starten' : 'Start contact research' ?></button>
          <?php endif; ?>
          <button class="studio-detail-button" type="submit" name="action" value="add"><?= $locale === 'de' ? 'Für Kontakt vormerken' : 'Queue for contact' ?></button>
        </form>
      <?php endif; ?>
    <?php endif; ?>
    <?php if (!$contactResearchAvailable): ?>
      <p role="status"><?= $escape($t('Bitte zuerst die Datenbankmigration für die Kontaktrecherche ausführen.')) ?></p>
    <?php elseif ($canRetryContactResearch): ?>
      <form method="post" action="<?= $escape($findingPath) ?>/contact-discovery" data-contact-discovery>
        <?= $csrfField('finding_contact_discovery_'.$finding->getId()) ?><?= $returnField ?>
        <input type="hidden" name="expected_domain" value="<?= $escape(strtolower(rtrim($finding->getDomain()->getHostname(), '.'))) ?>">
        <?php foreach ($contactProviders as $providerId => $providerLabel): if ($contactProviderOptions[$providerId]['requiresConsent'] ?? false) continue; ?><button class="studio-detail-button" type="submit" name="provider" value="<?= $escape($providerId) ?>"><?= $escape($t('Kontakte suchen: {provider}', ['provider' => $providerLabel])) ?></button><?php endforeach; ?>
      </form>
      <?php if (isset($contactProviderOptions['hunter'])): require __DIR__.'/hunter-contact-discovery.php'; endif; ?>
    <?php else: ?><p data-contact-discovery-blocked><?= $escape($t('Kontaktermittlung ist für diesen Fall nicht verfügbar oder gesperrt.')) ?></p><?php endif; ?>
    <?php
    $recoveryProvider = 'hunter';
    $unsettledLookups = $contactProviderOptions['hunter']['unsettled'] ?? [];
    $lookupResolved = false;
    $lookupRecoveryFields = $csrfField('finding_hunter_recovery_'.$finding->getId()).$returnField;
    require __DIR__.'/contact-lookup-recovery.php';
    ?>
    <?php if ($contactHistory === [] && $contactResearchJobs === []): ?><p class="studio-follow-up-empty" data-no-contact-lookup><?= $escape($t('Noch keine Kontaktabfrage gespeichert.')) ?></p><?php endif; ?>
    <?php require __DIR__.'/contact-route.php'; ?>
    <?php if (array_intersect($activeJobStates, array_column($contactResearchJobs, 'state'))): ?>
      <a href="<?= $escape($contactResearchRefresh) ?>" data-contact-research-refresh><?= $escape($t('Status aktualisieren')) ?></a>
    <?php endif; ?>
    <?php if ($contactResearchJobs !== []): ?>
      <ul class="studio-record-list" data-contact-research-jobs>
        <?php foreach ($contactResearchJobs as $contactJob): ?>
          <li class="studio-record" data-contact-job-state="<?= $escape($contactJob['state']) ?>">
            <strong><?= $escape($t($jobStatusLabels[$contactJob['state']])) ?></strong> ·
            <?= $escape($contactProviders[$contactJob['provider']] ?? $contactJob['provider']) ?> ·
            <?= $escape($contactJob['hostname']) ?> · <?= $escape($storedTime($contactJob['created_at'])) ?>
            <?php if ($contactJob['error'] !== null): $failedProvider = $contactJob['provider']; ?>
              <p><?= $escape(\App\Service\ContactResearchError::translate($t, $contactJob['error'])) ?></p>
              <?php if ($canRetryContactResearch && !$contactRoute['selected'] && ($worklistAvailable ?? false)
                  && in_array($failedProvider, ['security_txt','hunter','ai_web'], true) && empty($contactProviderOptions[$failedProvider]['blocked'])): ?>
                <a href="<?= $escape($findingPath.'/contact-research?source='.$failedProvider) ?>#source-options"><?= $escape($t('Recherche erneut versuchen')) ?></a>
              <?php endif; ?>
              <?php if (!$contactRoute['selected']): ?><a href="#route-destination"><?= $escape($t('Meldeweg manuell eintragen')) ?></a><?php endif; ?>
            <?php endif; ?>
          </li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
    <ol class="studio-record-list" data-contact-history>
      <?php foreach ($contactHistory as $attempt): $result = $attempt['result']; ?>
        <li class="studio-record" data-contact-status="<?= $escape($result['status']) ?>">
          <h3><?= $escape($t($attempt['provider'] === 'hunter' && $result['status'] === 'not_found' ? 'Keine Hunter-Kontaktvorschläge gefunden' : ($statusLabels[$result['status']] ?? 'Ungültige Angaben'))) ?></h3>
          <p><?= $escape($t('Abruf über')) ?> <?= $escape($contactProviders[$attempt['provider']] ?? $attempt['provider']) ?> · <?= $escape($storedTime($attempt['fetched_at'])) ?></p>
          <?php if ($result['source'] !== ''): ?><p><?= $escape($t('Quelle')) ?>: <code><?= $escape($result['source']) ?></code>
            <?php if ($attempt['provider'] !== 'hunter' && \App\Service\ContactSourceEvidence::isForeign($result['source'], $researchHostname)): ?> · <strong><?= $escape($t('Fremdquelle')) ?></strong><?php endif; ?></p><?php endif; ?>
          <?php if (isset($result['queried_domain'])): ?><p><?= $escape($t('Abgefragte Domain')) ?>: <code><?= $escape($result['queried_domain']) ?></code></p><?php endif; ?>
          <?php if (isset($result['metadata']['cached_from'])): ?><p class="studio-detail-hint"><?= $escape($t('Aus dem lokalen Hunter-Cache; ursprünglicher Abruf')) ?>: <?= $escape($storedTime($result['metadata']['origin_fetched_at'])) ?></p><?php endif; ?>
          <?php if (isset($result['metadata']['credits_used'], $result['metadata']['credits_unit'])): ?><p class="studio-detail-hint"><?= $escape($t('Vom Anbieter gemeldeter Verbrauch beim ursprünglichen Abruf')) ?>: <?= $escape($result['metadata']['credits_used'].' '.$result['metadata']['credits_unit']) ?></p><?php endif; ?>
          <?php if ($result['expires'] !== null): ?><p><?= $escape($t($attempt['provider'] !== 'security_txt' ? 'Lokal gültig bis' : 'Veröffentlichtes Ablaufdatum')) ?>: <?= $escape($storedTime($result['expires'])) ?></p><?php endif; ?>
          <?php if ($result['status'] !== 'found' && $result['contacts'] !== []): ?><p class="studio-detail-hint"><?= $escape($t('Nicht als aktuelle Kontaktfreigabe verwenden.')) ?></p><?php endif; ?>
          <?php if ($result['contacts'] === []): ?><p class="studio-detail-hint"><?= $escape($t('Dieser Abruf enthält keinen verwendbaren Kontaktvorschlag.')) ?></p><?php endif; ?>
          <ul><?php foreach ($result['contacts'] as $contactIndex => $contact): ?><li><?= $escape($t($contact['channel'] === 'email' ? 'E-Mail' : 'Formular oder Meldeportal')) ?>: <code><?= $escape($contact['value']) ?></code>
            <?php if (isset($contact['hunter'])): require __DIR__.'/hunter-contact-metadata.php';
            else:
              $routeEvidence = ['provider'=>$attempt['provider'],'source'=>$result['source'],'ai_web'=>$contact['ai_web'] ?? []];
              require __DIR__.'/contact-research-origin.php';
            endif; ?>
            <?php if ($contactRoute['available'] && \App\Service\ContactRouteService::suggestionCurrent($result)): ?>
              <form method="post" action="<?= $escape($findingPath) ?>/contact-route" data-contact-route-suggestion>
                <?= $csrfField('finding_contact_route_'.$finding->getId()) ?><?= $returnField ?>
                <input type="hidden" name="mode" value="suggestion"><input type="hidden" name="revision" value="<?= $escape($contactRoute['revision']) ?>">
                <input type="hidden" name="attempt_id" value="<?= $escape($attempt['id']) ?>"><input type="hidden" name="contact_index" value="<?= (int) $contactIndex ?>">
                <?php if (\App\Service\ContactSourceEvidence::hasForeign($routeEvidence, $researchHostname)): ?>
                  <label class="studio-work-check"><input type="checkbox" name="confirm_foreign_source" value="1" required><span><?= $escape($t(\App\Service\ContactSourceEvidence::CONFIRM)) ?></span></label>
                <?php endif; ?>
                <button class="studio-detail-button" type="submit"><?= $escape($t('Als Meldeweg wählen')) ?></button>
              </form>
            <?php endif; ?>
          </li><?php endforeach; ?></ul>
          <?php foreach ($result['policies'] as $policyUrl): ?><p><?= $escape($t('Melderichtlinie')) ?>: <code><?= $escape($policyUrl) ?></code>
            <?php if (\App\Service\ContactSourceEvidence::isForeign($policyUrl, $researchHostname)): ?> · <strong><?= $escape($t('Fremdquelle')) ?></strong><?php endif; ?></p><?php endforeach; ?>
          <?php if ($result['languages'] !== []): ?><p><?= $escape($t('Bevorzugte Sprachen')) ?>: <?= $escape(implode(', ', $result['languages'])) ?></p><?php endif; ?>
          <?php foreach ($result['warnings'] as $warning): ?><p class="studio-detail-hint"><?= $escape(\App\Service\ContactResearchError::translate($t, $warning)) ?></p><?php endforeach; ?>
        </li>
      <?php endforeach; ?>
    </ol>
    <p class="studio-detail-hint"><?= $escape($t('Letzte zehn Abfragen. Fehler ersetzen keine früheren Vorschläge. security.txt-Abfragen innerhalb einer Minute werden zusammengefasst; für Hunter gelten Cache und lokales Limit.')) ?></p>
  </section>
