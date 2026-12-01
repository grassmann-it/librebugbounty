<?php
$renderRouteStatus = static function (array $row) use ($t, $escape): void {
    $labels = ['ready'=>'Bereit', 'warning'=>'Warnung', 'blocked'=>'Blockiert'];
    $tones = ['ready' => 'ok', 'warning' => 'warn', 'blocked' => 'err']; ?>
    <span class="lbb-badge lbb-badge--<?= $tones[$row['status']] ?> model-route-status" data-status="<?= $escape($row['status']) ?>"><?= $escape($t($labels[$row['status']])) ?></span>
    <?php if ($row['reasons']): ?>
        <ul class="model-route-reasons"><?php foreach ($row['reasons'] as $reason): ?><li><?= $escape($t($reason)) ?></li><?php endforeach; ?></ul>
    <?php endif;
};
