<?php
/** $stepper is an ordered list of steps with title and optional state (done, now or blocked), description and action. */
?>
<ol class="lbb-stepper" role="list">
  <?php foreach ($stepper as $stepIndex => $step): ?>
    <?php
    $stepState = $step['state'] ?? '';
    $stepMarker = match ($stepState) {
        'done' => '✓',
        'blocked' => '!',
        default => $stepIndex + 1,
    };
    ?>
    <li<?php if ($stepState !== ''): ?> class="lbb-stepper--<?= $escape($stepState) ?>"<?php endif; ?><?php if ($stepState === 'now' || !empty($step['current'])): ?> aria-current="step"<?php endif; ?>>
      <span class="lbb-stepper-marker" aria-hidden="true"><?= $escape($stepMarker) ?></span>
      <strong><?= $escape($step['title']) ?></strong>
      <?php if (in_array($stepState, ['done', 'blocked'], true)): ?><span class="lbb-visually-hidden"> <?= $escape($t($stepState === 'done' ? 'Erledigt' : 'Blockiert')) ?></span><?php endif; ?>
      <?php if (isset($step['description'])): ?><p><?= $escape($step['description']) ?></p><?php endif; ?>
      <?php if (isset($step['action'])): ?>
        <?php $button = $step['action']; require __DIR__.'/button.php'; ?>
      <?php endif; ?>
    </li>
  <?php endforeach; ?>
</ol>
