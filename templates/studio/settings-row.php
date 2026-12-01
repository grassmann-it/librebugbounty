<?php
$id = $field['id'];
$value = $submitted[$fieldName] ?? $field['value'];
$error = $errors[$fieldName] ?? null;
$choices = $field['choices'] ?? null;
$range = $field['range'] ?? null;
$checkbox = $field['checkbox'] ?? false;
$numeric = $range !== null && $choices === null;
$default = (string) $field['default'];
$defaultLabel = $field['labels'][$default] ?? $default;
if ($numeric) {
    $unit = isset($field['unit']) ? ' '.$t($field['unit']) : '';
    $formatSettingNumber = static fn (int|float $number): string => $formatNumber($number).$unit;
    $defaultLabel = $formatSettingNumber((float) $default);
}
if ($checkbox) {
    $defaultLabel = $default === '1' ? 'An' : 'Aus';
}
$defaultLabel = $t($defaultLabel).(isset($field['formats'][$default]) ? ' ('.$field['formats'][$default].')' : '');
$attributes = 'id="'.$escape($id).'" name="'.$escape($field['name']).'" data-saved-value="'.$escape($field['value']).'" aria-describedby="'
    .$escape($id.'-hint'.($error !== null ? ' '.$id.'-error' : '')).'"'.($error !== null ? ' aria-invalid="true"' : '');
?>
<div class="lbb-setting setting-row">
  <div class="settings-row-description">
    <label for="<?= $escape($id) ?>"><?= $escape($t($field['label'])) ?></label>
    <p id="<?= $escape($id.'-hint') ?>">
      <?= $escape($t($field['help'])) ?>
      <span class="settings-row-default">
        <?= $escape($numeric
            ? $t('Standard {default} · Minimum {min} · Maximum {max}', ['default' => $defaultLabel, 'min' => $formatSettingNumber($range[0]), 'max' => $formatSettingNumber($range[1])])
            : $t('Standard {default}', ['default' => $defaultLabel])) ?>
      </span>
    </p>
  </div>
  <div class="lbb-setting-control">
    <?php if ($checkbox): ?>
      <input type="hidden" name="<?= $escape($field['presence'] ?? $field['name']) ?>" value="<?= isset($field['presence']) ? '1' : '0' ?>">
      <input type="checkbox" <?= $attributes ?> value="1"<?= $value === '1' ? ' checked' : '' ?>>
    <?php elseif ($choices !== null): ?>
      <select <?= $attributes ?>>
        <?php if (!in_array($value, $choices, true)): ?>
          <option value="<?= $escape($value) ?>" selected><?= $escape($t('Ungültige Auswahl')) ?> (<?= $escape($value) ?>)</option>
        <?php endif; ?>
        <?php foreach ($choices as $choice): ?>
          <option value="<?= $escape($choice) ?>"<?= $value === $choice ? ' selected' : '' ?>><?= $escape($t($field['labels'][$choice] ?? $choice).(isset($field['formats'][$choice]) ? ' ('.$field['formats'][$choice].')' : '')) ?></option>
        <?php endforeach; ?>
      </select>
    <?php elseif ($numeric): ?>
      <?php $textFallback = $error !== null && !preg_match('/^-?\d+(?:\.\d+)?$/D', $value); ?>
      <input type="<?= $textFallback ? 'text' : 'number' ?>"<?= $textFallback ? ' pattern="[0-9]+"' : '' ?> <?= $attributes ?> value="<?= $escape($value) ?>"
             inputmode="numeric" min="<?= $escape($range[0]) ?>" max="<?= $escape($range[1]) ?>" step="1" required
             data-integer-validation="<?= $escape($t($field['error'], ['min' => $range[0], 'max' => $range[1]])) ?>">
      <?php if (isset($field['unit'])): ?><span><?= $escape($t($field['unit'])) ?></span><?php endif; ?>
    <?php else: ?>
      <input type="text" <?= $attributes ?> value="<?= $escape($value) ?>"<?= !empty($field['required']) ? ' required' : '' ?> autocomplete="off" spellcheck="false">
    <?php endif; ?>
  </div>
  <?php if ($error !== null): ?><p class="lbb-setting-error" id="<?= $escape($id.'-error') ?>"><?= $escape($error) ?></p><?php endif; ?>
</div>
