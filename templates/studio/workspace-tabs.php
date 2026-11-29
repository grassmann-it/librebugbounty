<?php if ($workspaceTabs !== []): ?>
  <div class="lbb-workspace-subnav">
    <nav class="lbb-workspace-tabs" aria-label="<?= $escape($workspaceGroups[$workspaceGroup][1]) ?>" data-workspace-tabs>
      <?php foreach ($workspaceTabs as $section => $tab):
        [$href, $label] = $tab;
        $shortcut = $tab[2] ?? null;
      ?>
        <a href="<?= $escape($href) ?>"<?= $workspaceSection === $section ? ' aria-current="page"' : '' ?><?php if ($shortcut !== null): ?> data-shortcut-action="<?= $escape($shortcut) ?>"<?php endif; ?>>
          <?= $escape($label) ?>
          <?php if ($shortcut !== null): ?><kbd data-shortcut-hint="<?= $escape($shortcut) ?>" hidden></kbd><?php endif; ?>
        </a>
      <?php endforeach; ?>
    </nav>
    <?php if ($workspace === 'inventory'): ?>
      <a class="lbb-btn lbb-btn--small" href="<?= $escape($exportPath) ?>" data-shortcut-action="nav.export" data-export-selection><?= $escape($t('Filter exportieren')) ?> <kbd data-shortcut-hint="nav.export" hidden></kbd></a>
    <?php endif; ?>
  </div>
<?php endif; ?>
