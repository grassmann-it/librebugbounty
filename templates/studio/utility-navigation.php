  <div class="lbb-utility-tools" role="group" aria-label="<?= $escape($t('Anwendung')) ?>"
       data-utility-styles="/css/studio-settings.css?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/css/studio-settings.css'), 0, 16) ?>"
       data-utility-label-close="<?= $escape($t('Schließen')) ?>"
       data-utility-label-loading="<?= $escape($t('Wird geladen …')) ?>"
       data-utility-label-error="<?= $escape($t('Inhalt konnte nicht geladen werden.')) ?>"
       data-utility-label-fallback="<?= $escape($t('Als Seite öffnen')) ?>">
    <button type="button" class="lbb-btn lbb-btn--small lbb-btn--ghost studio-utility-link" data-shortcut-help hidden title="<?= $escape($t('Tastenkürzel')) ?>" aria-label="<?= $escape($t('Tastenkürzel')) ?>" aria-haspopup="dialog"><?= $icon('keyboard') ?></button>
    <a class="lbb-btn lbb-btn--small lbb-btn--ghost studio-utility-link" href="/settings" data-shortcut-action="nav.settings" title="<?= $escape($t('Einstellungen')) ?>" aria-label="<?= $escape($t('Einstellungen')) ?>"<?= $workspace === 'settings' ? ' aria-current="page"' : '' ?>><?= $icon('settings') ?></a>
    <a class="lbb-btn lbb-btn--small lbb-btn--ghost studio-utility-link" href="/about" data-utility-open="about" title="<?= $escape($t('Über LibreBugBounty')) ?>" aria-label="<?= $escape($t('Über LibreBugBounty')) ?>" aria-haspopup="dialog"><?= $icon('info') ?></a>
  </div>
