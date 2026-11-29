<?php if ($workspaceTabs !== []): ?>
  <div class="lbb-workspace-subnav">
    <nav class="lbb-workspace-tabs" aria-label="<?= $escape($workspaceLabel) ?>" data-workspace-tabs="<?= $escape($workspaceGroup) ?>">
      <?php foreach ($workspaceTabs as $section => $tab):
        [$href, $label] = $tab;
        $shortcut = $tab[2] ?? null;
        $inventoryMode = isset($inventoryModeLinks[$section]);
      ?>
        <a href="<?= $escape($inventoryModeLinks[$section] ?? $href) ?>"<?= $workspaceSection === $section ? ' aria-current="page"' : '' ?><?php if ($inventoryMode): ?> data-inventory-view="<?= $escape($section) ?>"<?php endif; ?><?php if ($shortcut !== null): ?> data-shortcut-action="<?= $escape($shortcut) ?>"<?php endif; ?>>
          <?= $escape($label) ?>
          <?php if ($shortcut !== null): ?><kbd data-shortcut-hint="<?= $escape($shortcut) ?>" hidden></kbd><?php endif; ?>
        </a>
      <?php endforeach; ?>
    </nav>
    <?php if ($workspace === 'inventory'): ?>
      <a class="lbb-btn lbb-btn--small" href="<?= $escape($exportPath) ?>" data-shortcut-action="nav.export" data-export-selection aria-label="<?= $escape($t('Filter exportieren')) ?>" title="<?= $escape($t('Filter exportieren')) ?>"><?= $escape($t('Export')) ?> <kbd data-shortcut-hint="nav.export" hidden></kbd></a>
    <?php endif; ?>
  </div>
<?php endif; ?>
