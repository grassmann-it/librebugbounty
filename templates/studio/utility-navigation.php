  <div class="lbb-utility-tools" role="group" aria-label="<?= $escape($t('Anwendung')) ?>"
       data-utility-label-close="<?= $escape($t('Schließen')) ?>"
       data-utility-label-loading="<?= $escape($t('Wird geladen …')) ?>"
       data-utility-label-error="<?= $escape($t('Inhalt konnte nicht geladen werden.')) ?>"
       data-utility-label-fallback="<?= $escape($t('Als Seite öffnen')) ?>">
    <button type="button" class="lbb-btn lbb-btn--small lbb-btn--ghost studio-utility-link" data-shortcut-help hidden title="<?= $escape($t('Tastenkürzel')) ?>" aria-label="<?= $escape($t('Tastenkürzel')) ?>" aria-haspopup="dialog">⌨</button>
    <a class="lbb-btn lbb-btn--small lbb-btn--ghost studio-utility-link" href="/settings" data-shortcut-action="nav.settings" title="<?= $escape($t('Einstellungen')) ?>" aria-label="<?= $escape($t('Einstellungen')) ?>"<?= $workspace === 'settings' ? ' aria-current="page"' : '' ?>><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><path d="m9 3-1 3-3 1-2 3 2 2v3l3 1 1 3h4l1-3 3-1v-3l2-2-2-3-3-1-1-3H9Z" transform="translate(1 1)" stroke-linejoin="round"/><circle cx="12" cy="12" r="3"/></svg></a>
    <a class="lbb-btn lbb-btn--small lbb-btn--ghost studio-utility-link" href="/about" data-utility-open="about" title="<?= $escape($t('Über LibreBugBounty')) ?>" aria-label="<?= $escape($t('Über LibreBugBounty')) ?>" aria-haspopup="dialog"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 11v6m0-10v1"/></svg></a>
  </div>
