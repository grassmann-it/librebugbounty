<?php
$states = [
    'ok' => ['ok', 'Bereit'],
    'warn' => ['warn', 'Prüfung nötig'],
    'err' => ['err', 'Blockiert'],
    'sim' => ['sim', 'Lokale Simulation'],
    'optional' => ['outline', 'Optional'],
    'manual' => ['outline', 'Manuell prüfen'],
];
?>
<section class="studio-settings-panel" id="settings-setup" tabindex="-1" aria-labelledby="settings-setup-title">
  <h2 id="settings-setup-title"><?= $escape($t('Einrichtung')) ?></h2>
  <ul class="studio-setup-list">
    <?php foreach ($setup as $id => $step):
        [$tone, $label] = $states[$step['status']];
    ?>
      <li class="lbb-setting" data-setup-step="<?= $escape($id) ?>" data-setup-status="<?= $escape($step['status']) ?>">
        <div>
          <strong><?= $escape($step['label']) ?></strong>
          <p><?= $escape($step['detail']) ?></p>
        </div>
        <span class="lbb-badge lbb-badge--<?= $tone ?>"><?= $escape($t($label)) ?></span>
        <a class="lbb-btn lbb-btn--small" href="<?= $escape($step['href']) ?>"><?= $escape($step['action']) ?></a>
      </li>
    <?php endforeach; ?>
  </ul>
</section>
