<?php

use App\Service\AiConnectionStore;

$byCost = static function (array $items): array {
    uasort($items, static fn (array $a, array $b): int =>
        [$b['charged'], $b['comparison'], $b['reserved']] <=> [$a['charged'], $a['comparison'], $a['reserved']]);
    return $items;
};
$costAmounts = static function (array $amounts) use ($escape, $formatUsd, $t): void { ?>
  <span class="cost-amount">
    <?= $escape($formatUsd($amounts['charged'])) ?>
    <?php if ($amounts['comparison'] !== null): ?>
      <small><?= $escape($t('costs.comparison_amount', ['amount'=>$formatUsd($amounts['comparison'])])) ?></small>
    <?php endif; ?>
    <?php if ($amounts['reserved'] !== null): ?>
      <small><?= $escape($t('workflow.reserved_cost', ['amount'=>$formatUsd($amounts['reserved'])])) ?></small>
    <?php endif; ?>
  </span>
<?php };
?>
<div class="cost-groups">
  <?php foreach (['metered', 'subscription'] as $billing): ?>
    <?php if (!isset($groups[$billing])) continue; $group = $groups[$billing]; ?>
    <div class="cost-line"><strong><?= $escape($t('costs.'.$billing)) ?></strong><?php $costAmounts($group); ?></div>
    <?php foreach ($byCost($group['providers']) as $provider => $byProvider): ?>
      <div class="cost-provider">
        <div class="cost-line">
          <strong><?= $escape(AiConnectionStore::PRESETS[$provider]['name'] ?? $t('costs.unknown_provider')) ?></strong>
          <?php $costAmounts($byProvider); ?>
        </div>
        <div class="cost-models">
          <?php foreach ($byCost($byProvider['models']) as $model => $byModel): ?>
            <div class="cost-line"><strong><?= $escape($model === '' ? $t('costs.unknown_model') : $model) ?></strong><?php $costAmounts($byModel); ?></div>
            <?php foreach ($byCost($byModel['purposes']) as $purpose => $amounts): ?>
              <div class="cost-line cost-purpose"><span><?= $escape($t('costs.purpose_'.$purpose)) ?></span><?php $costAmounts($amounts); ?></div>
            <?php endforeach; ?>
          <?php endforeach; ?>
        </div>
      </div>
    <?php endforeach; ?>
  <?php endforeach; ?>
  <?php if ($unassigned['charged'] || $unassigned['reserved'] !== null || $unassigned['comparison'] !== null): ?>
    <div class="cost-line cost-unassigned"><strong><?= $escape($t('costs.unassigned')) ?></strong><?php $costAmounts($unassigned); ?></div>
  <?php endif; ?>
</div>
