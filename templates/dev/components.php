<?php

$partials = __DIR__.'/../studio/partials/';
$icon = require $partials.'icon.php';
$pageTitle = $t('Komponentenkatalog').' · '.\App\AppInfo::NAME;
$shellClass = 'lbb-catalog-shell';
$swatches = ['--c-bg', '--c-panel', '--c-raised', '--c-field', '--c-overlay', '--line', '--line-strong', '--line-field',
    '--c-text', '--c-muted', '--c-accent', '--c-ok', '--c-warn', '--c-err', '--c-info', '--c-sim'];

ob_start();
?>
<link rel="stylesheet" href="/css/studio-settings.css?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/css/studio-settings.css'), 0, 16) ?>">
<link rel="stylesheet" href="/css/component-catalog.css?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/css/component-catalog.css'), 0, 16) ?>">
<?php
$pageHead = ob_get_clean();
ob_start();
?>
<main id="main" tabindex="-1" class="lbb-catalog" data-component-catalog>
  <?php
  $pageHeader = ['title' => $t('Komponentenkatalog'), 'eyebrow' => 'Instrument'];
  require $partials.'page-header.php';
  ?>

  <section aria-labelledby="catalog-colors">
    <h2 id="catalog-colors"><?= $escape($t('Farbrollen')) ?></h2>
    <dl class="lbb-catalog-swatches">
      <?php foreach ($swatches as $token): ?>
        <div>
          <dt><code><?= $escape($token) ?></code></dt>
          <dd style="--catalog-swatch: var(<?= $escape($token) ?>)"></dd>
        </div>
      <?php endforeach; ?>
    </dl>
  </section>

  <div class="lbb-catalog-grid">
    <div class="lbb-catalog-card">
      <h2><?= $escape($t('Schaltflächen')) ?></h2>
      <div class="lbb-pagehead-actions">
        <?php
        foreach ([
            ['label' => $t('Erfassen'), 'variant' => 'primary'],
            ['label' => $t('Export'), 'small' => true],
            ['label' => $t('Abbrechen'), 'variant' => 'ghost'],
            ['label' => $t('Verwerfen'), 'variant' => 'danger'],
            ['label' => $t('Gesperrt'), 'variant' => 'large', 'attributes' => ['disabled' => true]],
        ] as $button) {
            require $partials.'button.php';
        }
        ?>
      </div>
      <section aria-labelledby="catalog-badges">
        <h2 id="catalog-badges"><?= $escape($t('Statusanzeigen')) ?></h2>
        <div class="lbb-catalog-inline">
          <?php
          foreach (['outline' => 'Offen', 'info' => 'Bestätigt', 'err' => 'Verwundbar', 'ok' => 'Behoben', 'warn' => 'Gesperrt'] as $tone => $label) {
              $badge = ['tone' => $tone, 'label' => $t($label)];
              require $partials.'badge.php';
          }
          ?>
        </div>
      </section>
    </div>

    <section class="lbb-catalog-card studio-settings-form" aria-labelledby="catalog-fields">
      <h2 id="catalog-fields"><?= $escape($t('Felder')) ?></h2>
      <?php
      $submitted = $errors = [];
      foreach ([
          'marker' => ['label' => 'Standardkennzeichen', 'help' => 'Wird beim Erfassen neuer URLs vorausgefüllt.', 'value' => 'DEMO'],
          'theme' => [
              'label' => 'Darstellung', 'help' => 'System übernimmt das Farbschema deines Geräts.', 'value' => 'system',
              'choices' => \App\Service\SettingsService::UI_THEMES, 'labels' => ['system' => 'System', 'dark' => 'Dunkel', 'light' => 'Hell'],
          ],
      ] as $fieldName => $field) {
          $field += ['name' => $fieldName, 'id' => 'catalog-'.$fieldName, 'default' => $field['value']];
          require __DIR__.'/../studio/settings-row.php';
      }
      ?>
    </section>
  </div>

  <section aria-labelledby="catalog-feedback">
    <h2 id="catalog-feedback"><?= $escape($t('Rückmeldungen')) ?></h2>
    <div class="lbb-catalog-grid">
      <div class="lbb-catalog-card">
        <?php
        $note = ['text' => $t('Keine ungespeicherten Änderungen')];
        require $partials.'note.php';

        $stepper = [
            ['title' => $t('Bildaufnahme'), 'state' => 'done'],
            ['title' => $t('Fall prüfen'), 'state' => 'now'],
            ['title' => $t('Wiedervorlage')],
        ];
        require $partials.'stepper.php';
        ?>
      </div>
      <div class="lbb-catalog-card">
        <?php
        $dialog = [
            'id' => 'catalog-dialog', 'open' => true, 'title' => $t('Fall verwerfen?'),
            'text' => $t('Der Fall kann aus dem Archiv wiederhergestellt werden.'),
            'acknowledgement' => $t('Verwerfen'), 'confirmLabel' => $t('Verwerfen'),
            'formId' => 'catalog-dialog-preview', 'danger' => true,
        ];
        require $partials.'dialog.php';
        ?>
      </div>
      <div class="lbb-catalog-card">
        <?php
        $emptyState = [
            'title' => $t('Bereit für die erste URL'),
            'description' => $t('Neue gespeicherte Fälle erscheinen hier.'),
        ];
        require $partials.'empty-state.php';
        ?>
      </div>
      <div class="lbb-catalog-card">
        <?php
        $status4 = [];
        foreach ([
            'Erfassung' => ['Bildaufnahme', 'info'],
            'Maschine' => ['Bestätigt', 'info'],
            'Urteil' => ['Verwundbar', 'err'],
            'Meldung' => ['Kontaktiert', 'ok'],
        ] as $stage => [$label, $tone]) {
            $status4[$stage] = ['label' => $label, 'tone' => $tone, 'at' => null, 'source' => null, 'cause' => null];
        }
        require $partials.'status4.php';
        ?>
      </div>
    </div>
  </section>

  <section aria-labelledby="catalog-icons">
    <h2 id="catalog-icons"><?= $escape($t('Icons')) ?></h2>
    <div class="lbb-catalog-card lbb-catalog-inline">
      <?php foreach (array_keys($icons) as $name): ?>
        <span title="<?= $escape($name) ?>"><?= $icon($name) ?></span>
      <?php endforeach; ?>
    </div>
  </section>
</main>
<?php
$pageContent = ob_get_clean();
require __DIR__.'/../studio/layout.php';
