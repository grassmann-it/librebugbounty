<?php

use App\Service\SettingsService;

$paletteFinding = $workspace === 'finding' ? ($view->finding ?? $finding ?? null) : null;
$filteredInventory = match (true) {
    $inventoryPath !== '/findings' => $inventoryPath,
    $paletteFinding !== null => '/findings?exact_domain=1&domain='.rawurlencode($paletteFinding->getDomain()->getHostname()),
    in_array($workspaceGroup, ['cases', 'review'], true) => '/findings?review=open',
    default => '/findings?scope=active',
};
$modelsPath = $workspaceGroups['ai'][0];
$paletteActions = [
    'intake' => ['/#studio-url', $t('URL erfassen')],
    'review' => [$workspace === 'review' ? $view->restartPath : $reviewPath, $t('Review starten')],
    'inventory' => [$filteredInventory, $t('Bestand mit Filter öffnen')],
    'ai' => [$modelsPath, $t('Modelle & Routen'), $workspaceGroups['ai'][1]],
    'status' => ['/status', $t('Status'), $t('Dienste')],
];
$paletteOrder = match ($workspaceGroup) {
    'review' => ['review', 'inventory'],
    'cases' => ['inventory', 'review'],
    'ai' => ['ai'],
    'services' => ['status'],
    default => [],
};
$maxQuery = SettingsService::PALETTE_SEARCH_LIMITS['query_length']['max'];
?>
<button class="lbb-btn lbb-btn--small lbb-btn--ghost lbb-palette-trigger" type="button" hidden
        data-palette-open data-shortcut-action="palette.open" aria-haspopup="dialog" aria-controls="studio-palette"
        aria-label="<?= $escape($t('Suche').' · '.$t('Befehlspalette')) ?>" title="<?= $escape($t('Befehlspalette')) ?>">
  <?= $icon('search') ?> <span><?= $escape($t('Suche')) ?></span>
  <kbd data-shortcut-hint="palette.open" hidden></kbd>
</button>
<dialog id="studio-palette" class="lbb-dialog lbb-palette" aria-labelledby="studio-palette-title" data-palette
        data-return-to="<?= $escape(match ($workspace) { 'review' => $reviewPath, 'inventory' => $inventoryPath, default => $returnPath ?? '' }) ?>"
        data-search-error="<?= $escape($t('Fallsuche konnte nicht geladen werden.')) ?>"
        data-search-pending="<?= $escape($t('Suche läuft …')) ?>"
        data-search-count="<?= $escape($t('Falltreffer auf Seite {page} · {count}')) ?>"
        data-search-max="<?= $escape($maxQuery) ?>"
        data-search-too-long="<?= $escape($t('Der Suchbegriff darf höchstens {max} Zeichen lang sein.', ['max' => $maxQuery])) ?>"
        data-search-empty="<?= $escape($t('Keine Treffer.')) ?>">
  <header>
    <h2 id="studio-palette-title"><?= $escape($t('Befehlspalette')) ?></h2>
    <button class="lbb-btn lbb-btn--small lbb-btn--ghost" type="button" data-palette-close><?= $escape($t('Schließen')) ?></button>
  </header>
  <div class="lbb-dialog-body">
    <label class="lbb-visually-hidden" for="studio-palette-query"><?= $escape($t('Fall oder Befehl suchen')) ?></label>
    <input id="studio-palette-query" type="text" role="combobox" aria-autocomplete="list" aria-expanded="false"
           aria-controls="studio-palette-options" autocomplete="off" spellcheck="false" autofocus
           placeholder="<?= $escape($t('Fall, Host, ID oder Befehl …')) ?>">
    <ul id="studio-palette-options" role="listbox" aria-label="<?= $escape($t('Suchergebnisse')) ?>" hidden></ul>
    <p class="lbb-palette-status" role="status" aria-live="polite"></p>
    <div class="lbb-palette-pages" data-palette-pages hidden>
      <button class="lbb-btn lbb-btn--small" type="button" data-palette-prev><?= $escape($t('Vorherige Seite')) ?></button>
      <button class="lbb-btn lbb-btn--small" type="button" data-palette-next><?= $escape($t('Weitere Treffer')) ?></button>
    </div>
  </div>
  <template data-palette-commands>
    <?php foreach (array_unique([...$paletteOrder, ...array_keys($paletteActions)]) as $action):
        [$href, $label] = $paletteActions[$action];
    ?>
      <a href="<?= $escape($href) ?>" data-description="<?= $escape($paletteActions[$action][2] ?? $t('Aktion')) ?>"><?= $escape($label) ?></a>
    <?php endforeach; ?>
    <?php foreach ($workspaceGroups + $workspaceUtilityGroups as $group => [$href, $label]): ?>
      <a href="<?= $escape($href) ?>" data-description="<?= $escape($t('Arbeitsbereich')) ?>"><?= $escape($label) ?></a>
      <?php foreach ($workspaceTabsByGroup[$group] ?? [] as [$tabHref, $tabLabel]): ?>
        <a href="<?= $escape($tabHref) ?>" data-description="<?= $escape($label) ?>"><?= $escape($tabLabel) ?></a>
      <?php endforeach; ?>
    <?php endforeach; ?>
    <a href="<?= $escape($reviewPath) ?>"><?= $escape($t('Review')) ?></a>
    <a href="/settings"><?= $escape($t('Einstellungen')) ?></a>
  </template>
</dialog>
