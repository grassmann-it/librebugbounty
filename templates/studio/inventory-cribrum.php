<?php
$findingCount = count($badgeSummary['badges']);
$evidenceLabel = $t('Beleg ansehen');
?>
<?php if ($findingCount > 0 || $badgeSummary['new']): ?>
  <div class="inventory-cribrum-content">
    <?php if ($findingCount > 0):
        $primaryBadge = $badgeSummary['badges'][0];
        $primaryLabel = $primaryBadge['known'] ? $primaryBadge['label'] : $t('Nicht eingeordneter Hinweis');
        $primaryDescription = $primaryLabel.' · '.$primaryBadge['stateLabel'];
    ?>
      <div class="inventory-cribrum-chip" data-certainty="<?= $escape($primaryBadge['state']) ?>">
        <span class="inventory-cribrum-type" title="<?= $escape($primaryDescription) ?>"><?= $escape($primaryLabel) ?></span>
        <span class="inventory-cribrum-state"><?= $escape($primaryBadge['stateLabel']) ?></span>
        <a class="inventory-cribrum-proof" href="<?= $escape($detailUrl.'#'.$primaryBadge['detailAnchor']) ?>" title="<?= $escape($evidenceLabel) ?>"
           aria-label="<?= $escape($t('Beleg ansehen für {finding}', ['finding' => $primaryDescription])) ?>"><?= $inventoryIcon('external') ?></a>
      </div>
    <?php endif; ?>
    <details class="inventory-cribrum-findings">
      <summary>
        <span class="inventory-cribrum-total"><?= $escape($findingCount ? $t('Befunde ({count})', ['count' => $formatNumber($findingCount)]) : $t('Neue Erkenntnisse')) ?></span>
        <?php if ($findingCount > 1): ?><span class="inventory-cribrum-more" aria-hidden="true">+<?= $escape($formatNumber($findingCount - 1)) ?></span><?php endif; ?>
        <?= $inventoryIcon('chev-down') ?>
      </summary>
      <?php
      $reportProjection = $finding->reportProjection;
      $reportSummaryCompact = $reportSummaryInventory = true;
      require __DIR__.'/report-summary.php';
      ?>
    </details>
  </div>
<?php elseif ($badgeSummary['projectionStatus'] !== 'current'): ?>
  <span data-cribrum-freshness="<?= $escape($badgeSummary['projectionStatus']) ?>"><?= $escape($t($badgeSummary['projectionStatus'] === 'missing' ? 'Auswertung fehlt' : 'Auswertung nicht aktuell')) ?></span>
<?php endif; ?>
