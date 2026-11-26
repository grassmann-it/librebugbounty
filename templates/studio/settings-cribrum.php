<details class="studio-settings-disclosure">
  <summary id="settings-cribrum-title"><?= $escape($t('Cribrum-Klassifikator')) ?></summary>
  <p class="studio-settings-field-hint"><?= $escape($t('Schwerpunkt von {version} „{release}“: nachvollziehbare Befundhinweise aus gespeicherten Browser-Beobachtungen.', ['version' => \App\AppInfo::VERSION, 'release' => \App\AppInfo::RELEASE_NAME])) ?> <a href="/about#release-notes-title"><?= $escape($t('Neu in {version}', ['version' => \App\AppInfo::VERSION])) ?> →</a></p>
  <p class="studio-settings-field-hint"><?= $escape($t('Lokale, versionierte Klassifikation der gespeicherten Browser-Observations. Vorschläge ersetzen keine manuelle Bewertung; private Pakete liegen unter {directory}.', ['directory' => $cribrum['privateDirectory']])) ?></p>
  <p class="studio-settings-field-hint"><a href="/settings/cribrum/rule-review"><?= $escape($t('Regelprüfliste öffnen')) ?> →</a> <?= $escape($t('Im Review abgewählte Vorschläge mit ihren auslösenden Regeln prüfen.')) ?></p>
  <dl class="studio-health-metrics">
    <div><dt><?= $escape($t('Speicherlimit je Observation')) ?></dt><dd><?= $escape($formatNumber($cribrum['limits']['compressedBytes'] / 1048576, 0)) ?> MiB</dd></div>
    <div><dt><?= $escape($t('Aufbewahrte Ausschnitte bei Überschreitung')) ?></dt><dd><?= $escape($formatNumber($cribrum['limits']['retainedRawBytes'] / 1024, 0)) ?> / <?= $escape($formatNumber($cribrum['limits']['retainedDomBytes'] / 1024, 0)) ?> KiB</dd></div>
  </dl>
  <ul class="studio-health-workers">
    <?php foreach ($cribrum['packs'] as $pack): ?>
    <li data-cribrum-pack="<?= $escape($pack['id']) ?>"><div class="studio-health-worker-identity"><strong><?= $escape($pack['id']) ?></strong><span class="studio-health-worker-seen"><?= $escape($t('Version {version} · {rules} Regeln', ['version' => $pack['version'], 'rules' => $pack['rules']])) ?></span></div></li>
    <?php endforeach; ?>
  </ul>
  <?php foreach ($cribrum['packDiagnostics'] as $diagnostic): ?><p class="studio-settings-field-hint" data-cribrum-diagnostic><?= $escape($diagnostic) ?></p><?php endforeach; ?>
  <p class="studio-settings-field-hint"><?= $escape($t('Neubewertung gespeicherter Observations nach Paketänderungen: php bin/console app:cribrum:reclassify (--dry-run zur Vorschau). Manuelle Claim-Entscheidungen bleiben erhalten.')) ?></p>
</details>
