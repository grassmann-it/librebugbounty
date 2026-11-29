<details class="studio-shortcut-editor"<?= isset($errors['shortcut_bindings']) ? ' open' : '' ?>>
  <summary><?= $escape($t('Tastenkürzel konfigurieren')) ?></summary>
  <p class="studio-settings-field-hint"><?= $escape($t('Bildbewertung und Seitenwechsel. Leer lassen deaktiviert ein Kürzel. Seitenwechsel brauchen Ctrl, Alt oder Meta; bekannte Browserkombinationen und AltGr bleiben reserviert.')) ?></p>
  <p class="studio-settings-field-hint"><?= $escape($t('Beispiel: Alt+Shift+B. Die Standardbelegung kannst du jederzeit wiederherstellen.')) ?></p>
  <?php if (isset($errors['shortcut_bindings'])): ?><p class="studio-settings-field-error" id="settings-shortcut-error" role="alert" tabindex="-1"><?= $escape($errors['shortcut_bindings']) ?></p><?php endif; ?>
  <?php foreach (\App\Service\ShortcutSettings::LABELS as $action => $label): $shortcutId = 'shortcut-'.str_replace('.', '-', $action); ?>
    <div class="lbb-setting studio-shortcut-row">
      <label for="<?= $escape($shortcutId) ?>"><?= $escape($t($label)) ?></label>
      <div><input id="<?= $escape($shortcutId) ?>" name="shortcut_bindings[<?= $escape($action) ?>]" value="<?= $escape($shortcutBindings[$action]) ?>" data-saved-value="<?= $escape($savedShortcuts[$action]) ?>" data-shortcut-default="<?= $escape(\App\Service\ShortcutSettings::DEFAULTS[$action]) ?>" autocomplete="off" spellcheck="false"<?= in_array($action, $shortcutErrorActions, true) ? ' aria-invalid="true" aria-describedby="settings-shortcut-error"' : '' ?>><button class="lbb-btn lbb-btn--small" type="button" hidden data-shortcut-record="<?= $escape($shortcutId) ?>"><?= $escape($t('Taste aufnehmen')) ?></button></div>
      <?php if (isset($invalidShortcuts[$action])): ?><p class="studio-settings-field-error" data-shortcut-invalid="<?= $escape($action) ?>"><?= $escape($t('Gespeichertes Kürzel {binding} ist nicht mehr zulässig und wurde deaktiviert.', ['binding' => $invalidShortcuts[$action]['value']])) ?> <?= $escape($t($invalidShortcuts[$action]['reason'])) ?></p><?php endif; ?>
    </div>
  <?php endforeach; ?>
  <button class="lbb-btn lbb-btn--small" type="button" hidden data-shortcut-reset><?= $escape($t('Standardbelegung wiederherstellen')) ?></button>
</details>
