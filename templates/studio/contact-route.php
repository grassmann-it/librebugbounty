<?php
$manualError = $errorForForm('contact-manual');
$suggestionError = $errorForForm('contact-suggestion');
?>
<div class="studio-contact-route" data-contact-route>
  <p class="studio-follow-up-step"><?= $escape($t('Schritt 2 · Meldeweg wählen')) ?></p>
  <h3><?= $escape($t('Gewählter Meldeweg')) ?></h3>
  <p class="studio-detail-hint"><?= $escape($t('Ein Meldeweg pro Fall. Neue Kontaktabfragen ändern deine Auswahl nicht. Die Auswahl versendet nichts und hebt keine Sperren auf.')) ?></p>
  <?php $showFormError($suggestionError, 'route-suggestion'); ?>
  <?php if (!$contactRoute['available'] && $manualError !== null): ?>
    <?php $showFormError($manualError, 'route-unavailable'); ?>
  <?php elseif (!$contactRoute['available']): ?>
    <p><?= $escape($t('Bitte zuerst die Datenbankmigration für die Kontaktwahl ausführen.')) ?></p>
  <?php else: $selectedRoute = $contactRoute['selected']; ?>
    <?php if ($selectedRoute): ?>
      <div class="studio-record" data-selected-contact-route>
        <p><strong><?= $escape($t($selectedRoute['channel'] === 'email' ? 'E-Mail' : 'Formular oder Meldeportal')) ?></strong>: <code><?= $escape($selectedRoute['destination']) ?></code></p>
        <?php if ($selectedRoute['person'] !== null && empty($selectedRoute['provenance']['hunter']['person']) && empty($selectedRoute['provenance']['ai_web']['person'])): ?><p><?= $escape($t('Ansprechpartner')) ?>: <?= $escape($selectedRoute['person']) ?></p><?php endif; ?>
        <?php $routeEvidence = ['source'=>$selectedRoute['source'] ?? ''] + ($selectedRoute['provenance'] ?? []);
        require __DIR__.'/contact-research-origin.php'; ?>
        <?php if ($selectedRoute['source'] !== null && \App\Service\ContactSourceEvidence::host($selectedRoute['source']) === null): ?><p><?= $escape($t('Quelle')) ?> · <?= $escape($selectedRoute['source']) ?></p><?php endif; ?>
        <?php if ($selectedRoute['notes'] !== null): ?><p class="studio-contact-route-notes"><?= $escape($selectedRoute['notes']) ?></p><?php endif; ?>
        <p class="studio-detail-hint"><?= $escape($t($selectedRoute['provenance']['origin'] === 'manual' ? 'Manuell erfasst' : 'Aus Kontaktvorschlag gewählt')) ?> · <?= $escape($storedTime($selectedRoute['changed_at'])) ?></p>
        <?php if ($selectedRoute['provenance']['origin'] === 'suggestion'): ?>
          <p class="studio-detail-hint"><?= $escape($t('Abrufdatum')) ?>: <?= $escape($storedTime($selectedRoute['provenance']['fetched_at'])) ?></p>
          <?php if ($selectedRoute['provenance']['expires'] !== null): ?><p class="studio-detail-hint"><?= $escape($t(($selectedRoute['provenance']['provider'] ?? '') !== 'security_txt' || !\App\Service\EmailWritingBlocks::isSecurityTxt($selectedRoute['source'] ?? null) ? 'Lokal gültig bis' : 'Veröffentlichtes Ablaufdatum')) ?>: <?= $escape($storedTime($selectedRoute['provenance']['expires'])) ?></p><?php endif; ?>
          <?php if (($selectedRoute['provenance']['source_current'] ?? true) === false || !\App\Service\ContactRouteService::suggestionCurrent(['status' => 'found', 'expires' => $selectedRoute['provenance']['expires']])): ?><p><?= $escape($t('Die gewählte Quelle ist inzwischen abgelaufen. Bitte vor einer Kontaktaufnahme erneut prüfen.')) ?></p><?php endif; ?>
        <?php endif; ?>
      </div>
    <?php else: ?><p class="studio-follow-up-empty" data-no-contact-route><?= $escape($t('contact_choice.unselected')) ?></p><?php endif; ?>
    <?php if (!empty($contactChoice)): ?>
      <?php $contactChoiceRevision = $contactRoute['revision']; require __DIR__.'/contact-choice.php'; ?>
    <?php endif; ?>
    <?php
    $manualChannels = ['email' => 'E-Mail', 'web' => 'Formular oder Meldeportal'];
    $manualDraft = $manualError === null ? ($selectedRoute ?? []) : $manualError['draft'];
    $manualRevision = ($manualError['conflict'] ?? false) ? $contactRoute['revision'] : ($manualError['draft']['revision'] ?? $contactRoute['revision']);
    ?>
    <details class="studio-detail-fold" data-contact-route-manual-fold<?= $manualError !== null ? ' open' : '' ?>>
      <summary><?= $escape($t('Kontakt manuell hinzufügen')) ?></summary>
      <p class="studio-detail-hint"><?= $escape($t('Speichern ersetzt den bisherigen Meldeweg. E-Mail oder HTTP(S)-Formular-/Portal-URL; HTTPS ist empfohlen.')) ?></p>
      <form method="post" action="<?= $escape($findingPath) ?>/contact-route" data-contact-route-manual>
        <?= $csrfField('finding_contact_route_'.$finding->getId()) ?><?= $returnField ?>
        <input type="hidden" name="mode" value="manual"><input type="hidden" name="revision" value="<?= $escape($manualRevision) ?>">
        <?php if (!in_array($manualError['field'] ?? null, ['channel', 'destination', 'person', 'source', 'notes'], true)) $showFormError($manualError, 'route-manual'); ?>
        <label for="route-channel"><?= $escape($t('Kanal')) ?></label>
        <select name="channel" id="route-channel"<?= $fieldErrorAttributes($manualError, 'channel', 'route-channel') ?>><?php foreach ($manualChannels as $value => $label): ?><option value="<?= $value ?>"<?= ($manualDraft['channel'] ?? 'email') === $value ? ' selected' : '' ?>><?= $escape($t($label)) ?></option><?php endforeach; ?></select>
        <?php $showFormError($manualError, 'route-channel', 'channel'); ?>
        <label for="route-destination"><?= $escape($t('E-Mail oder Formular-/Portal-URL')) ?></label>
        <input name="destination" id="route-destination" type="text" maxlength="2048" required value="<?= $escape($manualDraft['destination'] ?? '') ?>"<?= $fieldErrorAttributes($manualError, 'destination', 'route-destination') ?>>
        <?php $showFormError($manualError, 'route-destination', 'destination'); ?>
        <label for="route-person"><?= $escape($t('Ansprechpartner (optional)')) ?></label><input name="person" id="route-person" type="text" maxlength="255" value="<?= $escape($manualDraft['person'] ?? '') ?>"<?= $fieldErrorAttributes($manualError, 'person', 'route-person') ?>>
        <?php $showFormError($manualError, 'route-person', 'person'); ?>
        <label for="route-source"><?= $escape($t('Quelle (optional)')) ?></label><input name="source" id="route-source" type="text" maxlength="2048" value="<?= $escape($manualDraft['source'] ?? '') ?>"<?= $fieldErrorAttributes($manualError, 'source', 'route-source') ?>>
        <?php $showFormError($manualError, 'route-source', 'source'); ?>
        <label for="route-notes"><?= $escape($t('Notiz (optional)')) ?></label><textarea name="notes" id="route-notes" rows="3" maxlength="4000"<?= $fieldErrorAttributes($manualError, 'notes', 'route-notes') ?>>
<?= $escape($manualDraft['notes'] ?? '') ?></textarea>
        <?php $showFormError($manualError, 'route-notes', 'notes'); ?>
        <button class="studio-detail-button" type="submit"><?= $escape($t('Meldeweg speichern')) ?></button>
      </form>
    </details>
  <?php endif; ?>
</div>
