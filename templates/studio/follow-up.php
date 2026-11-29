<?php
$statusLabels = ['pending' => 'Abruf vorgemerkt', 'found' => 'Kontaktvorschläge gefunden', 'expired' => 'Abgelaufene Angaben', 'not_found' => 'Keine security.txt gefunden', 'invalid' => 'Ungültige Angaben', 'error' => 'Abruf fehlgeschlagen'];
?>
  <section class="studio-work-card" id="kontakte" aria-labelledby="contact-discovery-title" tabindex="-1">
    <h2 id="contact-discovery-title"><?= $escape($t('Kontaktvorschläge')) ?></h2>
    <p class="studio-detail-hint"><?= $escape($t('Nur auf Knopfdruck: öffentliche security.txt über HTTPS abrufen. Keine Websuche, kein Nachrichtenversand. Vorschläge und Richtlinien vor einer Kontaktaufnahme selbst prüfen.')) ?></p>
    <?php if ($workState['available'] && !$workState['checksBlocked'] && !$workState['contactBlocked'] && !$finding->isDiscarded()): ?>
      <form method="post" action="<?= $escape($findingPath) ?>/contact-discovery" data-contact-discovery>
        <?= $csrfField('finding_contact_discovery_'.$finding->getId()) ?><?= $returnField ?>
        <?php foreach ($contactProviders as $providerId => $providerLabel): ?><button class="studio-detail-button" type="submit" name="provider" value="<?= $escape($providerId) ?>"><?= $escape($t('Kontakte suchen: {provider}', ['provider' => $providerLabel])) ?></button><?php endforeach; ?>
      </form>
    <?php else: ?><p data-contact-discovery-blocked><?= $escape($t('Kontaktermittlung ist für diesen Fall nicht verfügbar oder gesperrt.')) ?></p><?php endif; ?>
    <?php if ($contactHistory === []): ?><p class="studio-follow-up-empty" data-no-contact-lookup><?= $escape($t('Noch keine Kontaktabfrage gespeichert. Es gibt daher keine Vorschläge aus security.txt.')) ?></p><?php endif; ?>
    <?php require __DIR__.'/contact-route.php'; ?>
    <ol class="studio-record-list" data-contact-history>
      <?php foreach ($contactHistory as $attempt): $result = $attempt['result']; ?>
        <li class="studio-record" data-contact-status="<?= $escape($result['status']) ?>">
          <h3><?= $escape($t($statusLabels[$result['status']] ?? 'Ungültige Angaben')) ?></h3>
          <p><?= $escape($t('Abruf über')) ?> <?= $escape($contactProviders[$attempt['provider']] ?? $attempt['provider']) ?> · <?= $escape($storedTime($attempt['fetched_at'])) ?></p>
          <?php if ($result['source'] !== ''): ?><p><?= $escape($t('Quelle')) ?>: <code><?= $escape($result['source']) ?></code></p><?php endif; ?>
          <?php if ($result['expires'] !== null): ?><p><?= $escape($t('Veröffentlichtes Ablaufdatum')) ?>: <?= $escape($storedTime($result['expires'])) ?></p><?php endif; ?>
          <?php if ($result['status'] !== 'found' && $result['contacts'] !== []): ?><p class="studio-detail-hint"><?= $escape($t('Nicht als aktuelle Kontaktfreigabe verwenden.')) ?></p><?php endif; ?>
          <?php if ($result['contacts'] === []): ?><p class="studio-detail-hint"><?= $escape($t('Dieser Abruf enthält keinen verwendbaren Kontaktvorschlag.')) ?></p><?php endif; ?>
          <ul><?php foreach ($result['contacts'] as $contactIndex => $contact): ?><li><?= $escape($t($contact['channel'] === 'email' ? 'E-Mail' : 'Formular oder Meldeportal')) ?>: <code><?= $escape($contact['value']) ?></code>
            <?php if ($contactRoute['available'] && \App\Service\ContactRouteService::suggestionCurrent($result)): ?>
              <form method="post" action="<?= $escape($findingPath) ?>/contact-route" data-contact-route-suggestion>
                <?= $csrfField('finding_contact_route_'.$finding->getId()) ?><?= $returnField ?>
                <input type="hidden" name="mode" value="suggestion"><input type="hidden" name="revision" value="<?= $escape($contactRoute['revision']) ?>">
                <input type="hidden" name="attempt_id" value="<?= $escape($attempt['id']) ?>"><input type="hidden" name="contact_index" value="<?= (int) $contactIndex ?>">
                <button class="studio-detail-button" type="submit"><?= $escape($t('Als Meldeweg wählen')) ?></button>
              </form>
            <?php endif; ?>
          </li><?php endforeach; ?></ul>
          <?php foreach ($result['policies'] as $policyUrl): ?><p><?= $escape($t('Melderichtlinie')) ?>: <code><?= $escape($policyUrl) ?></code></p><?php endforeach; ?>
          <?php if ($result['languages'] !== []): ?><p><?= $escape($t('Bevorzugte Sprachen')) ?>: <?= $escape(implode(', ', $result['languages'])) ?></p><?php endif; ?>
          <?php foreach ($result['warnings'] as $warning): ?><p class="studio-detail-hint"><?= $escape($t($warning)) ?></p><?php endforeach; ?>
        </li>
      <?php endforeach; ?>
    </ol>
    <p class="studio-detail-hint"><?= $escape($t('Letzte zehn Abfragen. Fehler ersetzen keine früheren Vorschläge. Ein erneuter Abruf innerhalb einer Minute wird zusammengefasst.')) ?></p>
  </section>
