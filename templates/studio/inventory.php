<?php

use App\Value\FindingSeverity;
use App\Value\FindingStatus;

/** @var \App\Dto\FindingListView $view */
/** @var callable $escape */
/** @var ?string $message */
/** @var ?string $error */
$filter = $view->filter;
$pagination = $view->pagination;
$path = $view->path;
$isWorkbasket = $filter->view === 'workbasket';
$listQuery = $view->filterQuery + ['pageSize' => $pagination['pageSize'], 'page' => $pagination['page']];
$returnPath = $path.'?'.http_build_query($listQuery, '', '&', PHP_QUERY_RFC3986);
$pageUrl = static fn (int $page): string => $path.'?'.http_build_query(array_replace($listQuery, ['page' => $page]), '', '&', PHP_QUERY_RFC3986);
$scopeUrl = static fn (string $scope): string => $path.'?'.http_build_query(array_replace($view->filterQuery, ['scope' => $scope, 'pageSize' => $pagination['pageSize']]), '', '&', PHP_QUERY_RFC3986);
$resetUrl = $path.'?'.http_build_query(($isWorkbasket ? ['view' => 'workbasket', 'reminder' => 'open'] : []) + ['pageSize' => $pagination['pageSize']], '', '&', PHP_QUERY_RFC3986);
$reminderUrl = static fn (string $reminder): string => $path.'?'.http_build_query(array_replace($view->filterQuery, ['view' => 'workbasket', 'reminder' => $reminder, 'pageSize' => $pagination['pageSize']]), '', '&', PHP_QUERY_RFC3986);
$inventoryModeLinks = ['inventory' => $returnPath, 'workbasket' => $returnPath];
if ($isWorkbasket) {
    $inventoryModeLinks['inventory'] = $path.'?'.http_build_query(
        array_diff_key($view->filterQuery, ['view' => true]) + ['pageSize' => $pagination['pageSize']],
        '', '&', PHP_QUERY_RFC3986,
    );
} else {
    $inventoryModeLinks['workbasket'] = $reminderUrl($filter->reminder ?: 'open');
}
$scopeLabels = ['active' => 'Aktiv', 'discarded' => 'Verworfen', 'duplicates' => 'Dubletten', 'all' => 'Alle'];
$primaryFilters = ['machine' => 'Maschine', 'assessment' => 'Urteil', 'observation' => 'Technische Beobachtung', 'contact' => 'Meldung'];
$cribrumFields = ['cribrum', 'extra_findings', 'new_findings', 'cribrum_freshness', 'cribrum_history', 'sort'];
$activeFilters = array_diff_key($view->filterQuery, array_flip(['scope', 'view', 'claim_projection']));
$cribrumDisclosureCount = count($filter->cribrumCodes) + count(array_intersect_key($activeFilters, array_flip(array_diff($cribrumFields, ['cribrum']))));
$additionalCount = count(array_diff_key($activeFilters, array_flip(['q', ...array_keys($primaryFilters), ...$cribrumFields])));
if ($isWorkbasket && ($activeFilters['reminder'] ?? '') === 'open') {
    unset($activeFilters['reminder']);
}
$hasSelectionFilters = $isWorkbasket || $activeFilters !== [];
$isFirstStart = $view->stats['active']['count'] + $view->stats['discarded']['count'] === 0;
$isArchivedOnly = !$isFirstStart && $view->stats['active']['count'] === 0 && $filter->scope === 'active' && !$hasSelectionFilters;
$eventLabels = ['reported' => 'Erfasst', 'sent' => 'Erstmals versendet', 'contacted' => 'Als kontaktiert markiert', 'confirmed' => 'Erstmals bestätigt', 'fixed' => 'Erstmals behoben'];

$pageTitle = $t($isWorkbasket ? 'Arbeitskorb' : 'Bestand').' · '.\App\AppInfo::NAME.' '.\App\AppInfo::RELEASE_NAME;
$activeWorkspace = 'inventory';
$shellClass = 'studio-list-shell';
$bodyAttributes = ['data-studio-list' => true];
ob_start();
?>
<link rel="stylesheet" href="/css/studio-inventory.css?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/css/studio-inventory.css'), 0, 16) ?>">
<?php
$pageHead = ob_get_clean();
ob_start();
?>
    <main id="main" tabindex="-1" class="studio-list-main"<?= !$isWorkbasket ? ' data-density="'.($compactInventory ? 'compact' : 'standard').'"' : '' ?>>
      <div class="studio-list-heading">
        <h1><?= $escape($t($isWorkbasket ? 'Arbeitskorb' : 'Bestand')) ?></h1>
        <?php if ($message !== null && $message !== ''): ?><p class="studio-list-feedback" data-tone="success" role="status"><?= $escape($message) ?></p><?php endif; ?>
        <?php if ($error !== null && $error !== ''): ?><p class="studio-list-feedback" data-tone="error" role="alert"><?= $escape($error) ?></p><?php endif; ?>
      </div>

      <?php if ($isWorkbasket): ?>
        <nav class="studio-list-reminders" aria-label="<?= $escape($t('Offene Wiedervorlagen')) ?>">
          <?php foreach (['overdue' => 'Überfällig', 'today' => 'Heute', 'open' => 'Alle offenen Wiedervorlagen'] as $reminder => $label): ?>
            <a class="lbb-btn lbb-btn--small" href="<?= $escape($reminderUrl($reminder)) ?>" data-reminder-filter="<?= $escape($reminder) ?>"<?= $filter->reminder === $reminder ? ' aria-current="page"' : '' ?>><?= $escape($t($label)) ?></a>
          <?php endforeach; ?>
        </nav>
      <?php endif; ?>

      <div class="studio-list-segment">
        <nav class="lbb-segment studio-list-scopes" aria-label="<?= $escape($t('Bestand und Archiv')) ?>">
          <?php foreach ($scopeLabels as $scope => $label): ?>
            <a href="<?= $escape($scopeUrl($scope)) ?>" data-scope="<?= $escape($scope) ?>"<?= $filter->scope === $scope ? ' aria-current="page"' : '' ?>>
              <?= $escape($t($label)) ?>
              <?php if (isset($view->stats[$scope])): ?><span title="<?= $escape($t('Fälle insgesamt in diesem Bereich')) ?>"><?= $escape($formatNumber($view->stats[$scope]['count'])) ?></span><?php endif; ?>
            </a>
          <?php endforeach; ?>
        </nav>
        <div class="studio-list-view-controls">
          <?php if (array_filter(array_column($savedViews, 'url')) !== []): ?>
            <div data-saved-view-picker hidden>
              <label class="lbb-visually-hidden" for="inventory-saved-view"><?= $escape($t('Gespeicherte Ansichten')) ?></label>
              <select id="inventory-saved-view">
                <option value=""><?= $escape($t('Gespeicherte Ansichten')) ?></option>
                <?php foreach ($savedViews as $saved): if ($saved['url'] === null) continue; ?>
                  <option value="<?= $escape($saved['url']) ?>"<?= $saved['query'] === $viewQuery ? ' selected' : '' ?>><?= $escape($saved['name']) ?></option>
                <?php endforeach; ?>
              </select>
              <button class="lbb-btn lbb-btn--small" type="button" disabled><?= $escape($t('Öffnen')) ?></button>
            </div>
          <?php endif; ?>
          <?php require __DIR__.'/inventory-views.php'; ?>
        </div>
      </div>

      <div class="studio-list-layout<?= $isWorkbasket ? '' : ' studio-list-layout--inventory' ?>">
      <section class="studio-list-tools" aria-label="<?= $escape($t('Suche und Filter')) ?>">
        <h2 class="studio-list-filter-title" aria-hidden="true"><?= $escape($t('Suche und Filter')) ?></h2>
        <form method="get" action="<?= $escape($path) ?>" id="finding-filters" class="studio-list-filters">
          <input type="hidden" name="scope" value="<?= $escape($filter->scope) ?>">
          <?php if ($isWorkbasket): ?><input type="hidden" name="view" value="workbasket"><?php endif; ?>
          <input type="hidden" name="pageSize" value="<?= $escape($pagination['pageSize']) ?>">
          <div class="lbb-filterbar studio-list-primary-filters">
            <label class="studio-list-search" for="studio-list-search">
              <span class="lbb-visually-hidden"><?= $escape($t('Domain, Titel oder vollständige URL suchen')) ?></span>
              <input id="studio-list-search" type="search" name="q" value="<?= $escape($filter->q) ?>" placeholder="<?= $escape($t('Domain, Titel oder URL')) ?>" autocomplete="off">
            </label>
            <?php foreach ($primaryFilters as $name => $label): ?>
              <label>
                <span class="studio-list-filter-label"><?= $escape($t($label)) ?></span>
                <select name="<?= $escape($name) ?>">
                  <option value=""><?= $escape($t('Alle')) ?></option>
                  <?php foreach ($viewVocabulary[$name]['values'] as $value => $choice): ?>
                    <option value="<?= $escape($value) ?>"<?= ($view->filterQuery[$name] ?? '') === $value ? ' selected' : '' ?>><?= $escape($choice) ?></option>
                  <?php endforeach; ?>
                </select>
              </label>
            <?php endforeach; ?>
            <button class="lbb-btn lbb-btn--primary" type="submit"><?= $escape($t('Suchen & filtern')) ?></button>
          </div>
          <div class="studio-list-filter-options">
            <?php require __DIR__.'/cribrum-filters.php'; ?>
            <details class="studio-list-additional">
              <summary><?= $escape($t('Weitere Filter')) ?><?= $additionalCount ? ' ('.$escape($formatNumber($additionalCount)).')' : '' ?></summary>
              <div class="studio-list-additional-fields">
                <label><?= $escape($t('Meldeart')) ?>
                  <select name="report_kind"><option value=""><?= $escape($t('Alle')) ?></option><?php foreach (\App\Value\ReportKindLabels::CHOICES as $value => $label): ?><option value="<?= $escape($value) ?>"<?= ($filter->reportKind === $value || ($filter->reportKind === 'pure_information_disclosure' && $value === 'only_information_disclosure')) ? ' selected' : '' ?>><?= $escape($t($label)) ?></option><?php endforeach; ?></select>
                </label>
                <label><?= $escape($t('Claim')) ?><select name="claim"><option value=""><?= $escape($t('Alle')) ?></option><?php foreach (\App\Value\ClaimLabels::CLAIMS as $value => $label): ?><option value="<?= $escape($value) ?>"<?= $filter->claim === $value ? ' selected' : '' ?>><?= $escape($t($label)) ?></option><?php endforeach; ?></select></label>
                <label><?= $escape($t('Claim-Zustand')) ?><select name="claim_state"><option value=""><?= $escape($t('Alle')) ?></option><?php foreach (\App\Value\ClaimLabels::STATES as $value => $label): ?><option value="<?= $escape($value) ?>"<?= $filter->claimState === $value ? ' selected' : '' ?>><?= $escape($t($label)) ?></option><?php endforeach; ?></select></label>
                <?php if (isset($view->filterQuery['claim_projection'])): ?><input type="hidden" name="claim_projection" value="1"><?php endif; ?>
                <label><?= $escape($t('Review-Verfügbarkeit')) ?><select name="review"><?php foreach (['' => 'Alle', 'open' => 'Nicht zurückgestellt', 'deferred' => 'Zurückgestellt'] as $value => $label): ?><option value="<?= $escape($value) ?>"<?= ($filter->review === $value || ($value === '' && $filter->review === 'all')) ? ' selected' : '' ?>><?= $escape($t($label)) ?></option><?php endforeach; ?></select></label>
                <?php foreach (['reminder' => ['Wiedervorlage', $filter->reminder, ['today' => 'Heute', 'overdue' => 'Überfällig', 'open' => 'Alle offenen Wiedervorlagen']], 'pursuit' => ['Nachverfolgung', $filter->pursuit, ['active' => 'Wird weiterverfolgt', 'closed' => 'Nicht weiterverfolgen']], 'closure_reason' => ['Beendigungsgrund', $filter->closureReason, \App\Value\PursuitStatus::REASONS], 'contact_work' => ['Kontaktarbeit', $filter->contactWork, ['allowed' => 'Nicht gesperrt', 'blocked' => 'Gesperrt']]] as $name => [$label, $selected, $choices]): ?>
                  <label><?= $escape($t($label)) ?><select name="<?= $escape($name) ?>"><option value=""><?= $escape($t('Alle')) ?></option><?php foreach ($choices as $value => $choice): ?><option value="<?= $escape($value) ?>"<?= $selected === $value ? ' selected' : '' ?>><?= $escape($t($choice)) ?></option><?php endforeach; ?></select></label>
                <?php endforeach; ?>
                <label><?= $escape($t('Domain')) ?> <input name="domain" value="<?= $escape($filter->domain) ?>" placeholder="example.com" autocomplete="off"></label>
                <label><?= $escape($t('Domainvergleich')) ?> <select name="exact_domain"><option value="0"<?= !$filter->exactDomain ? ' selected' : '' ?>><?= $escape($t('Enthält den Domainfilter')) ?></option><option value="1"<?= $filter->exactDomain ? ' selected' : '' ?>><?= $escape($t('Entspricht dem Domainfilter exakt')) ?></option></select></label>
                <label><?= $escape($t('Ereignis')) ?> <select name="event"><option value=""><?= $escape($t('Kein Ereignisfilter')) ?></option><?php foreach ($eventLabels as $value => $label): ?><option value="<?= $escape($value) ?>"<?= $filter->event === $value ? ' selected' : '' ?>><?= $escape($t($label)) ?></option><?php endforeach; ?></select></label>
                <label><?= $escape($t('Vom Tag')) ?> <input type="date" name="from" value="<?= $escape($filter->from) ?>"></label>
                <label><?= $escape($t('Bis einschließlich')) ?> <input type="date" name="to" value="<?= $escape($filter->to) ?>"></label>
                <label><?= $escape($t('TLD')) ?> <input name="tld" value="<?= $escape($filter->tld) ?>" placeholder=".de, ip oder local" autocomplete="off"></label>
                <label><?= $escape($t('Versand')) ?> <select name="sent"><?php foreach (['' => 'Alle Versandstände', 'yes' => 'Versand erfasst', 'no' => 'Kein Versand erfasst'] as $value => $label): ?><option value="<?= $escape($value) ?>"<?= $filter->sent === $value ? ' selected' : '' ?>><?= $escape($t($label)) ?></option><?php endforeach; ?></select></label>
                <label><?= $escape($t('Typ')) ?> <input name="type" value="<?= $escape($filter->type) ?>" placeholder="<?= $escape($t('Alle Typen')) ?>"></label>
                <label><?= $escape($t('Schweregrad')) ?> <select name="severity">
                  <?php foreach (['', ...FindingSeverity::values()] as $value): ?><option value="<?= $escape($value) ?>"<?= $filter->severity === $value ? ' selected' : '' ?>><?= $escape($value === '' ? $t('Alle Schweregrade') : $value) ?></option><?php endforeach; ?>
                </select></label>
                <label><?= $escape($t('Historischer Status')) ?> <select name="legacy_status">
                  <?php foreach (['', ...FindingStatus::values()] as $value): ?><option value="<?= $escape($value) ?>"<?= $filter->legacyStatus === $value ? ' selected' : '' ?>><?= $escape($value === '' ? $t('Alle historischen Statuswerte') : $value) ?></option><?php endforeach; ?>
                </select></label>
                <label><?= $escape($t('Historische Gruppe')) ?> <select name="legacy_bucket">
                  <?php foreach (['', 'open', 'fixed', 'manual_review', 'unchecked'] as $value): ?><option value="<?= $escape($value) ?>"<?= $filter->legacyBucket === $value ? ' selected' : '' ?>><?= $escape($value === '' ? $t('Alle historischen Gruppen') : $value) ?></option><?php endforeach; ?>
                </select></label>
                <label><?= $escape($t('Frühere Review-Markierung')) ?> <select name="legacy_review">
                  <?php foreach (['' => 'Alle Review-Markierungen', 'confirmed_fixed' => 'Als behoben markiert', 'manually_checked' => 'Als geprüft markiert'] as $value => $label): ?><option value="<?= $escape($value) ?>"<?= $filter->legacyReview === $value ? ' selected' : '' ?>><?= $escape($t($label)) ?></option><?php endforeach; ?>
                </select></label>
              </div>
              <p class="studio-list-hint"><?= $escape($t('Alle Filter gelten gemeinsam. Historischer Status, historische Gruppe und frühere Review-Markierung sind gespeicherte Diagnosewerte mit unklarer Herkunft.')) ?></p>
            </details>
            <?php if ($hasSelectionFilters): ?><a class="studio-list-reset" href="<?= $escape($resetUrl) ?>"><?= $escape($t('Zurücksetzen')) ?></a><?php endif; ?>
          </div>
        </form>
      </section>

      <div class="studio-list-content">
      <?php if ($filter->legacyStatus !== '' || $filter->legacyBucket !== '' || $filter->legacyReview !== ''): ?>
        <?php $legacyDetails = ($filter->legacyStatus !== '' ? $t('Historischer Status {value}. ', ['value' => $filter->legacyStatus]) : '').($filter->legacyBucket !== '' ? $t('Historische Gruppe {value}. ', ['value' => $filter->legacyBucket]) : '').($filter->legacyReview !== '' ? $t('Frühere Review-Markierung {value}. ', ['value' => $filter->legacyReview]) : ''); ?>
        <p class="studio-list-feedback" data-tone="warning" data-history-filter><?= $escape($t('Diagnosefilter aktiv: {details}Die historische Herkunft dieser Werte bleibt unklar.', ['details' => $legacyDetails])) ?></p>
      <?php endif; ?>
      <?php if ($filter->scope !== 'active'): ?><p class="studio-list-archive-hint"><?= $escape($t($filter->scope === 'all' ? 'Diese Ansicht enthält auch das Archiv.' : 'Archiv: Diese Fälle werden im normalen Arbeiten ignoriert.')) ?> <?= $escape($t('Neue technische Beobachtungen reaktivieren verworfene Fälle nicht.')) ?></p><?php endif; ?>
      <?php if ($filter->event !== '' || $filter->tld !== ''): ?>
        <p class="studio-list-archive-hint" data-statistics-filter><?= $escape($t('Statistikauswahl: {event}{from}{to}{tld}. Die Bewertung daneben zeigt den heutigen Stand.', ['event' => $t($eventLabels[$filter->event] ?? 'Alle Ereignisse'), 'from' => $filter->from !== '' ? $t(' · ab {date}', ['date' => $formatDate($filter->from)]) : '', 'to' => $filter->to !== '' ? $t(' · bis {date}', ['date' => $formatDate($filter->to)]) : '', 'tld' => $filter->tld !== '' ? ' · TLD '.$filter->tld : ''])) ?></p>
      <?php endif; ?>

      <?php if ($activeFilters !== []): ?>
        <div class="lbb-activefilters studio-list-active-filters" data-active-filter-summary aria-label="<?= $escape($t('Aktive Filter')) ?>">
          <?php foreach ($activeFilters as $name => $value):
              $field = $viewVocabulary[$name];
              $chosen = is_array($value) ? implode(', ', $value) : ($field['values']?->{$value} ?? $value);
              $remaining = array_diff_key($view->filterQuery, [$name => true]);
              if ($name === 'event') unset($remaining['from'], $remaining['to']);
              if ($name === 'domain') unset($remaining['exact_domain']);
              if (!isset($remaining['claim']) && !isset($remaining['claim_state'])) unset($remaining['claim_projection']);
              $chipUrl = $path.'?'.http_build_query($remaining + ['pageSize' => $pagination['pageSize']], '', '&', PHP_QUERY_RFC3986);
          ?>
            <a class="lbb-chip" href="<?= $escape($chipUrl) ?>" aria-label="<?= $escape($t('Filter {filter} entfernen', ['filter' => $field['label']])) ?>">
              <?= $escape($field['label']) ?> · <?= $escape($chosen) ?> <span aria-hidden="true">×</span>
            </a>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>

      <section class="studio-list-results<?= $isWorkbasket ? ' studio-list-workbasket' : '' ?>" aria-labelledby="studio-list-results-title">
        <div class="studio-list-results-heading">
          <h2 id="studio-list-results-title" class="lbb-visually-hidden"><?= $escape($isWorkbasket ? $t('Arbeitskorb').' · '.$t($scopeLabels[$filter->scope]) : $t($scopeLabels[$filter->scope])) ?></h2>
          <span data-total-filtered="<?= $escape($pagination['totalFiltered']) ?>"><?= $escape($t('{count} Fälle', ['count' => $formatNumber($pagination['totalFiltered'])])) ?> <span class="studio-list-order"><?= $escape((($filter->sort ?? 'default') !== 'default' ? ' · '.($cribrumSortLabels[$filter->sort] ?? '') : $t($isWorkbasket ? ' · Früheste Termine zuerst' : ' · Neueste zuerst'))) ?></span></span>
          <?php if (!$isWorkbasket && $view->findings !== []): ?>
            <label class="inventory-page-selection" data-inventory-page-selection hidden>
              <input type="checkbox" data-inventory-select-page>
              <?= $escape($t('Alle Fälle auf dieser Seite auswählen')) ?>
            </label>
            <nav class="lbb-segment studio-list-density" aria-label="<?= $escape($t('Dichte')) ?>">
              <?php foreach (['standard' => 'Standard', 'compact' => 'Kompakt'] as $density => $label): ?>
                <a href="<?= $escape($path.'?'.http_build_query(array_replace($listQuery, ['density' => $density]), '', '&', PHP_QUERY_RFC3986)) ?>"<?= $compactInventory === ($density === 'compact') ? ' aria-current="page"' : '' ?>><?= $escape($t($label)) ?></a>
              <?php endforeach; ?>
            </nav>
          <?php endif; ?>
        </div>
        <?php if ($isWorkbasket) { require __DIR__.'/inventory-workbasket.php'; }
        elseif ($view->findings !== []) { require __DIR__.'/inventory-table.php'; } ?>
        <?php if (!$isWorkbasket && $view->findings !== []) require __DIR__.'/inventory-actions.php'; ?>
        <?php if ($view->findings === []): ?>
          <div class="studio-list-empty" data-list-empty-state="<?= $isFirstStart ? 'first-start' : ($isArchivedOnly ? 'archived' : 'filtered') ?>"<?= $isFirstStart ? ' data-first-start' : '' ?>>
            <?php if ($isFirstStart): ?>
              <h3><?= $escape($t('Noch keine Fälle')) ?></h3>
              <p><?= $escape($t('Erfasse eine URL. Der Screenshot entsteht im Hintergrund; danach kannst du den Fall prüfen, bewerten und exportieren.')) ?></p>
              <a class="lbb-btn lbb-btn--primary" data-first-start-cta href="/"><?= $escape($t('URL erfassen')) ?></a>
            <?php elseif ($isArchivedOnly): ?>
              <h3><?= $escape($t('Keine aktiven Fälle')) ?></h3>
              <p><?= $escape($t('Deine gespeicherten Fälle liegen im Archiv. Du kannst sie dort ansehen oder eine neue URL erfassen.')) ?></p>
              <a class="lbb-btn lbb-btn--small" href="<?= $escape($scopeUrl('discarded')) ?>"><?= $escape($t('Archiv ansehen')) ?></a>
              <a class="lbb-btn lbb-btn--primary" href="/"><?= $escape($t('URL erfassen')) ?></a>
            <?php elseif ($isWorkbasket): ?>
              <h3><?= $escape($t('Keine offenen Wiedervorlagen für diese Filter')) ?></h3>
              <p><?= $escape($t('Wiedervorlagen legst du im Fall an. Prüfe den Zeitraum und die übrigen Filter.')) ?></p>
              <a class="lbb-btn lbb-btn--small" href="<?= $escape($resetUrl) ?>"><?= $escape($t('Filter zurücksetzen')) ?></a>
            <?php else: ?>
              <h3><?= $escape($t('Keine Fälle für diese Filter')) ?></h3>
              <p><?= $escape($t('Ändere den Suchtext oder die Filter. Verworfene Fälle findest du im Archiv.')) ?></p>
              <a class="lbb-btn lbb-btn--small" href="<?= $escape($resetUrl) ?>"><?= $escape($t('Filter zurücksetzen')) ?></a>
            <?php endif; ?>
          </div>
        <?php endif; ?>

        <?php // The workbasket has no row checkboxes, so a stored Bestand selection must not become actionable there.
        if (!$isWorkbasket) require __DIR__.'/inventory-selection.php'; ?>
        <div class="studio-list-pagination">
          <form method="get" action="<?= $escape($path) ?>" id="page-size-form" class="studio-list-page-size">
            <?php foreach ($view->filterQuery as $name => $value): ?><?php foreach (is_array($value) ? $value : [$value] as $item): ?><input type="hidden" name="<?= $escape($name.(is_array($value) ? '[]' : '')) ?>" value="<?= $escape($item) ?>"><?php endforeach; ?><?php endforeach; ?>
            <input type="hidden" name="page" value="1">
            <label for="studio-list-page-size"><?= $escape($t('Zeilen pro Seite')) ?></label>
            <select id="studio-list-page-size" name="pageSize"><?php foreach ([...\App\Service\SettingsService::INVENTORY_PAGE_SIZES, 'all'] as $value): ?><option value="<?= $escape($value) ?>"<?= $pagination['pageSize'] === $value ? ' selected' : '' ?>><?= $escape($value === 'all' ? $t('Alle') : $value) ?></option><?php endforeach; ?></select>
            <button class="lbb-btn lbb-btn--small" type="submit"><?= $escape($t('Anwenden')) ?></button>
          </form>
          <?php if ($pagination['pageSize'] !== 'all' && $pagination['totalPages'] > 1): ?>
            <nav class="studio-list-pages" aria-label="<?= $escape($t('Ergebnisseiten')) ?>">
              <?php if ($pagination['page'] > 1): ?><a class="lbb-btn lbb-btn--small" data-page="previous" href="<?= $escape($pageUrl($pagination['page'] - 1)) ?>">← <?= $escape($t('Zurück')) ?></a><?php endif; ?>
              <form method="get" action="<?= $escape($path) ?>" class="studio-list-page-size" data-page-jump>
                <?php foreach ($listQuery as $name => $value): if ($name === 'page') continue; ?>
                  <?php foreach (is_array($value) ? $value : [$value] as $item): ?>
                    <input type="hidden" name="<?= $escape($name.(is_array($value) ? '[]' : '')) ?>" value="<?= $escape($item) ?>">
                  <?php endforeach; ?>
                <?php endforeach; ?>
                <label for="inventory-page"><?= $escape($t('Seite')) ?></label>
                <input id="inventory-page" type="number" name="page" min="1" max="<?= $escape($pagination['totalPages']) ?>" value="<?= $escape($pagination['page']) ?>" required>
                <span><?= $escape($t('von {pages}', ['pages' => $formatNumber($pagination['totalPages'])])) ?></span>
                <button class="lbb-btn lbb-btn--small" type="submit"><?= $escape($t('Springen')) ?></button>
              </form>
              <?php if ($pagination['page'] < $pagination['totalPages']): ?><a class="lbb-btn lbb-btn--small" data-page="next" href="<?= $escape($pageUrl($pagination['page'] + 1)) ?>"><?= $escape($t('Weiter')) ?> →</a><?php endif; ?>
            </nav>
          <?php endif; ?>
        </div>
      </section>

      <details class="studio-list-metrics"><summary><?= $escape($t('Globale Kennzahlen')) ?> <span><?= $escape($t('unabhängig von den Listenfiltern')) ?></span></summary>
        <p class="studio-list-hint"><?= $escape($t('Ein Klick setzt die Filter zurück und öffnet die gezählte Menge. Bewertung, technische Beobachtung und Kontakt sind unabhängige Merkmale.')) ?></p>
        <div class="studio-list-stats"><?php foreach ($view->stats as $key => $stat): ?><a data-stat="<?= $escape($key) ?>" data-count="<?= $escape($stat['count']) ?>" href="<?= $escape($stat['url']) ?>"><strong><?= $escape($formatNumber($stat['count'])) ?></strong><span><?= $escape($t($stat['label'])) ?></span></a><?php endforeach; ?></div>
        <p class="studio-list-hint"><?= $escape($t('Screenshot-Aufträge im aktiven Bestand: {queued} vorgemerkt · {running} laufen · {failed} fehlgeschlagen.', ['queued' => $formatNumber($view->screenshotStats['queued']), 'running' => $formatNumber($view->screenshotStats['running']), 'failed' => $formatNumber($view->screenshotStats['failed'])])) ?></p>
      </details>
      </div>
      </div>
    </main>
<?php
$pageContent = ob_get_clean();
ob_start();
?>
<script src="/js/i18n.js?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/js/i18n.js'), 0, 16) ?>" defer></script>
  <script src="/js/studio-inventory-views.js?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/js/studio-inventory-views.js'), 0, 16) ?>" defer></script>
  <script src="/js/studio-inventory.js?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/js/studio-inventory.js'), 0, 16) ?>" defer></script>
  <script src="/js/studio-inventory-selection.js?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/js/studio-inventory-selection.js'), 0, 16) ?>" defer></script>
<?php
$pageEnd = ob_get_clean();
require __DIR__.'/layout.php';
