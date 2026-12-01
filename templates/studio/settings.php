<?php
use App\Service\SettingsForm;

$pageTitle = $t('Einstellungen').' · '.\App\AppInfo::NAME.' '.\App\AppInfo::RELEASE_NAME;
$activeWorkspace = 'settings';
$shellClass = 'studio-settings-shell';
$bodyAttributes = ['data-studio-settings' => true];
$sections = SettingsForm::SECTIONS;
$links = [
    'general' => ['#settings-general', $sections['general']],
    'review' => ['#settings-review', $sections['review']],
    'disclosure' => ['#settings-disclosure', $sections['disclosure']],
    'inventory' => ['#settings-inventory', $sections['inventory']],
    'export' => ['#settings-export', $sections['export']],
    'restrictions' => ['#restrictions', 'Sperren'],
    'shortcuts' => ['#settings-shortcuts', 'Tastenkürzel'],
    'writing' => ['/settings/ai', 'Schreibprofile'],
    'models' => ['/ai/models', 'Modelle & Routen'],
    'setup' => ['#settings-setup', 'Einrichtung'],
];
ob_start();
?>
<link rel="stylesheet" href="/css/studio-settings.css?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/css/studio-settings.css'), 0, 16) ?>">
<script src="/js/i18n.js?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/js/i18n.js'), 0, 16) ?>" defer></script>
<script src="/js/studio-settings.js?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/js/studio-settings.js'), 0, 16) ?>" defer></script>
<?php
$pageHead = ob_get_clean();
ob_start();
?>
<main id="main" tabindex="-1" class="studio-settings-main">
  <div class="studio-settings-content">
    <header class="lbb-pagehead studio-settings-heading">
      <div>
        <h1><?= $escape($t('Einstellungen')) ?></h1>
        <p class="lbb-pagehead-description"><?= $escape($t('Diese Vorgaben gelten für die lokale Installation. Deine Auswahl auf den Seiten hat Vorrang.')) ?></p>
      </div>
    </header>

    <?php if ($message !== null && $message !== ''): ?>
      <p class="studio-settings-feedback" data-tone="success" role="status"><?= $escape($message) ?></p>
    <?php endif; ?>
    <?php if ($errors !== []): ?>
      <div class="lbb-note lbb-note--err studio-settings-feedback" data-tone="error" role="alert">
        <strong><?= $escape($t('Die Einstellungen wurden nicht gespeichert.')) ?></strong>
        <p><?= $escape($t('Bitte korrigiere die markierten Felder. Deine Eingaben bleiben erhalten.')) ?></p>
      </div>
    <?php endif; ?>

    <div class="studio-settings-index-layout">
      <nav class="studio-settings-index studio-settings-panel" aria-label="<?= $escape($t('Einstellungen')) ?>" data-settings-index>
        <ul>
          <?php foreach ($links as [$href, $label]): ?>
            <li><a href="<?= $escape($href) ?>"><?= $escape($t($label)) ?><?php if ($href[0] === '/'): ?> <span aria-hidden="true">↗</span><?php endif; ?></a></li>
          <?php endforeach; ?>
        </ul>
      </nav>
      <div class="studio-settings-sections">
        <form method="post" action="/settings" id="settings-preferences" class="studio-settings-form"<?= $errors !== [] ? ' data-settings-invalid' : '' ?>>
          <?= $csrfField('settings_preferences') ?>
          <?php foreach ($sections as $section => $title): ?>
            <section class="studio-settings-panel" id="settings-<?= $escape($section) ?>" tabindex="-1" aria-labelledby="settings-<?= $escape($section) ?>-title">
              <h2 id="settings-<?= $escape($section) ?>-title"><?= $escape($t($title)) ?></h2>
              <?php foreach ($fields as $fieldName => $field): ?>
                <?php if ($field['section'] === $section) require __DIR__.'/settings-row.php'; ?>
              <?php endforeach; ?>
              <?php if ($section === 'review') require __DIR__.'/settings-cribrum.php'; ?>
            </section>
          <?php endforeach; ?>

          <section class="studio-settings-panel" id="settings-shortcuts" tabindex="-1" aria-labelledby="settings-shortcuts-title">
            <h2 id="settings-shortcuts-title"><?= $escape($t('Tastenkürzel')) ?></h2>
            <?php require __DIR__.'/settings-shortcuts.php'; ?>
          </section>

          <div class="studio-settings-actions studio-settings-savebar">
            <span role="status" tabindex="-1" data-settings-state data-dirty="<?= $escape($t('Ungespeicherte Änderungen')) ?>" data-clean="<?= $escape($t('Keine ungespeicherten Änderungen')) ?>"></span>
            <div class="lbb-pagehead-actions">
              <button class="lbb-btn" type="button" data-settings-discard hidden><?= $escape($t('Änderungen verwerfen')) ?></button>
              <button class="lbb-btn lbb-btn--primary" type="submit"><?= $escape($t('Einstellungen speichern')) ?></button>
            </div>
          </div>
        </form>

        <?php require __DIR__.'/restrictions.php'; ?>
        <?php require __DIR__.'/settings-setup.php'; ?>
      </div>
    </div>
  </div>
</main>
<?php
$pageContent = ob_get_clean();
require __DIR__.'/layout.php';
