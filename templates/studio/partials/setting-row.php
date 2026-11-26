<?php
/**
 * $settingRow contains id, label and control (trusted form markup).
 * Optional description, hint and error are exposed as <id>-description, <id>-hint
 * and <id>-error for the control's aria-describedby. The caller owns the draft value.
 */
?>
<div class="lbb-setting">
  <div>
    <label for="<?= $escape($settingRow['id']) ?>"><?= $escape($settingRow['label']) ?></label>
    <?php if (!empty($settingRow['changed'])): ?> <span class="lbb-setting-changed"><?= $escape($t('Geändert')) ?></span><?php endif; ?>
    <?php foreach (['description', 'hint'] as $settingDetail): ?>
      <?php if (isset($settingRow[$settingDetail])): ?>
        <p id="<?= $escape($settingRow['id'].'-'.$settingDetail) ?>"><?= $escape($settingRow[$settingDetail]) ?></p>
      <?php endif; ?>
    <?php endforeach; ?>
  </div>
  <div class="lbb-setting-control">
    <?= $settingRow['control'] ?>
    <?php if (isset($settingRow['unit'])): ?><span><?= $escape($settingRow['unit']) ?></span><?php endif; ?>
    <?php if (isset($settingRow['reset'])): ?>
      <?php $button = $settingRow['reset']; require __DIR__.'/button.php'; ?>
    <?php endif; ?>
  </div>
  <?php if (isset($settingRow['error'])): ?>
    <p class="lbb-setting-error" id="<?= $escape($settingRow['id'].'-error') ?>"><?= $escape($settingRow['error']) ?></p>
  <?php endif; ?>
</div>
