<?php

use App\Value\FindingReadLabels;
use App\Value\FindingSeverity;
use App\Value\FindingStatus;
use App\Value\RetestResult;

/** @var \App\Dto\FindingListView $view */
/** @var callable $escape */
/** @var ?string $message */
/** @var ?string $error */
$filter = $view->filter;
$pagination = $view->pagination;
$path = $view->path;
$isWorkbasket = $filter->view === 'workbasket';
$today = \App\Service\DisclosureRecordService::today();
$listQuery = $view->filterQuery + ['pageSize' => $pagination['pageSize'], 'page' => $pagination['page']];
$returnPath = $path.'?'.http_build_query($listQuery, '', '&', PHP_QUERY_RFC3986);
$pageUrl = static fn (int $page): string => $path.'?'.http_build_query(array_replace($listQuery, ['page' => $page]), '', '&', PHP_QUERY_RFC3986);
$scopeUrl = static fn (string $scope): string => $path.'?'.http_build_query(array_replace($view->filterQuery, ['scope' => $scope, 'pageSize' => $pagination['pageSize']]), '', '&', PHP_QUERY_RFC3986);
$resetUrl = $path.'?'.http_build_query(($isWorkbasket ? ['view' => 'workbasket', 'reminder' => 'open'] : []) + ['pageSize' => $pagination['pageSize']], '', '&', PHP_QUERY_RFC3986);
$modeUrl = static fn (string $mode): string => $path.'?'.http_build_query(array_filter(array_replace($view->filterQuery, ['view' => $mode, 'reminder' => $mode === 'workbasket' && $filter->reminder === '' ? 'open' : $filter->reminder, 'pageSize' => $pagination['pageSize']]), static fn (mixed $value): bool => $value !== ''), '', '&', PHP_QUERY_RFC3986);
$reminderUrl = static fn (string $reminder): string => $path.'?'.http_build_query(array_replace($view->filterQuery, ['view' => 'workbasket', 'reminder' => $reminder, 'pageSize' => $pagination['pageSize']]), '', '&', PHP_QUERY_RFC3986);
$exportUrl = '/export?'.http_build_query($view->filterQuery, '', '&', PHP_QUERY_RFC3986);
$scopeLabels = ['active' => 'Aktiv', 'discarded' => 'Verworfen', 'duplicates' => 'Duplikate', 'all' => 'Alle Fälle'];
$hasAdditionalFilters = $filter->domain !== '' || $filter->exactDomain || $filter->type !== '' || $filter->severity !== '' || $filter->legacyStatus !== '' || $filter->legacyBucket !== '' || $filter->legacyReview !== '' || $filter->event !== '' || $filter->tld !== '' || $filter->sent !== '' || $filter->pursuit !== '' || $filter->closureReason !== '' || $filter->contactWork !== '' || $filter->claim !== '' || $filter->claimState !== '' || in_array($filter->review, ['open', 'deferred'], true) || (!$isWorkbasket && $filter->reminder !== '');
$hasSelectionFilters = ($filter->cribrumCodes ?? []) !== [] || ($filter->extraFindings ?? '') !== '' || ($filter->newFindings ?? '') !== '' || ($filter->cribrumFreshness ?? '') !== '' || ($filter->cribrumHistory ?? false) || $filter->reportKind !== '' || $isWorkbasket || $hasAdditionalFilters || $filter->q !== '' || $filter->assessment !== '' || $filter->observation !== '' || $filter->contact !== '';
$isFirstStart = $view->stats['active']['count'] + $view->stats['discarded']['count'] === 0;
$isArchivedOnly = !$isFirstStart && $view->stats['active']['count'] === 0 && $filter->scope === 'active' && !$hasSelectionFilters;
$eventLabels = ['reported' => 'Gemeldet (Ingest)', 'sent' => 'Erstmals versendet', 'contacted' => 'Als kontaktiert markiert', 'confirmed' => 'Erstmals manuell bestätigt', 'fixed' => 'Erstmals manuell behoben'];
?>
<!doctype html>
<html lang="<?= $escape($locale) ?>">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="color-scheme" content="dark">
  <meta name="theme-color" content="#121416">
  <title><?= $escape($t('Bestand')) ?> · <?= $escape(\App\AppInfo::NAME.' '.\App\AppInfo::RELEASE_NAME) ?></title>
  <?php require __DIR__.'/styles.php'; ?>
  <link rel="stylesheet" href="/css/studio-inventory.css">
</head>
<body data-studio data-studio-list>
  <div class="studio-shell studio-list-shell">
    <header class="studio-header">
      <?php require __DIR__.'/brand.php'; ?>
      <div class="studio-header-tools"><?php require __DIR__.'/language.php'; ?></div>
    </header>

    <main class="studio-list-main" id="findings">
      <div class="studio-list-heading">
        <div><p class="studio-eyebrow"><?= $escape($t('Bestand')) ?></p><h1><?= $escape($t('Fälle')) ?></h1></div>
        <div class="studio-list-heading-actions"><a class="studio-list-button" href="/errors"><?= $escape($t('Fehlerübersicht')) ?></a><a class="studio-list-button studio-list-button-primary" href="/"><span aria-hidden="true">+</span> <?= $escape($t('URL erfassen')) ?></a></div>
      </div>

      <?php if ($message !== null && $message !== ''): ?><p class="studio-list-feedback" data-tone="success" role="status"><?= $escape($message) ?></p><?php endif; ?>
      <?php if ($error !== null && $error !== ''): ?><p class="studio-list-feedback" data-tone="error" role="alert"><?= $escape($error) ?></p><?php endif; ?>

      <nav class="studio-list-modes" aria-label="<?= $escape($t('Ansicht')) ?>">
        <?php foreach (['' => 'Bestandsliste', 'workbasket' => 'Arbeitskorb'] as $mode => $label): ?>
          <a class="studio-list-button" data-inventory-view="<?= $escape($mode === '' ? 'inventory' : $mode) ?>" href="<?= $escape($modeUrl($mode)) ?>"<?= $filter->view === $mode ? ' aria-current="page"' : '' ?>><?= $escape($t($label)) ?></a>
        <?php endforeach; ?>
      </nav>
      <?php if ($isWorkbasket): ?><p class="studio-list-workbasket-hint"><?= $escape($t('Offene Wiedervorlagen, früheste Termine zuerst. Sperren und beendete Nachverfolgung bleiben sichtbar; sie ändern den Termin nicht.')) ?></p><?php endif; ?>

      <?php require __DIR__.'/inventory-views.php'; ?>

      <?php if ($isWorkbasket): ?>
        <nav class="studio-list-reminders" aria-label="<?= $escape($t('Offene Wiedervorlagen')) ?>">
          <?php foreach (['overdue' => 'Überfällig', 'today' => 'Heute', 'open' => 'Alle offenen Wiedervorlagen'] as $reminder => $label): ?>
            <a class="studio-list-button" href="<?= $escape($reminderUrl($reminder)) ?>" data-reminder-filter="<?= $escape($reminder) ?>"<?= $filter->reminder === $reminder ? ' aria-current="page"' : '' ?>><?= $escape($t($label)) ?></a>
          <?php endforeach; ?>
        </nav>
      <?php endif; ?>

      <section class="studio-list-tools" aria-label="<?= $escape($t('Suche und Filter')) ?>">
        <nav class="studio-list-scopes" aria-label="<?= $escape($t('Bestand und Archiv')) ?>">
          <?php foreach ($scopeLabels as $scope => $label): ?>
            <a href="<?= $escape($scopeUrl($scope)) ?>" data-scope="<?= $escape($scope) ?>"<?= $filter->scope === $scope ? ' aria-current="page"' : '' ?>>
              <?= $escape($t($label)) ?>
              <?php if (isset($view->stats[$scope])): ?><span title="<?= $escape($t('Fälle insgesamt in diesem Bereich')) ?>"><?= $escape($formatNumber($view->stats[$scope]['count'])) ?></span><?php endif; ?>
            </a>
          <?php endforeach; ?>
        </nav>
        <form method="get" action="<?= $escape($path) ?>" id="finding-filters" class="studio-list-filters">
          <input type="hidden" name="scope" value="<?= $escape($filter->scope) ?>">
          <?php if ($isWorkbasket): ?><input type="hidden" name="view" value="workbasket"><?php endif; ?>
          <input type="hidden" name="pageSize" value="<?= $escape($pagination['pageSize']) ?>">
          <div class="studio-list-search-row">
            <label class="studio-list-search" for="studio-list-search">
              <span class="studio-sr-only"><?= $escape($t('Domain, Titel oder vollständige URL suchen')) ?></span>
              <svg width="18" height="18" viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="10.5" cy="10.5" r="6.5" stroke="currentColor" stroke-width="1.5"/><path d="m16 16 5 5" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/></svg>
              <input id="studio-list-search" type="search" name="q" value="<?= $escape($filter->q) ?>" placeholder="<?= $escape($t('Domain, Titel oder URL suchen')) ?>" autocomplete="off">
            </label>
            <button class="studio-list-button studio-list-button-primary" type="submit"><?= $escape($t('Suchen & filtern')) ?></button>
          </div>
          <div class="studio-list-primary-filters">
            <label><?= $escape($locale === 'de' ? 'Meldeart' : 'Report kind') ?>
              <select name="report_kind"><option value=""><?= $escape($t('Alle')) ?></option><?php foreach (\App\Value\ReportKindLabels::CHOICES as $value => $label): ?><option value="<?= $escape($value) ?>"<?= ($filter->reportKind === $value || ($filter->reportKind === 'pure_information_disclosure' && $value === 'only_information_disclosure')) ? ' selected' : '' ?>><?= $escape($t($label)) ?></option><?php endforeach; ?></select>
            </label>
            <label><?= $escape($t('Manuelle Bewertung')) ?>
              <select name="assessment">
                <?php foreach (['' => 'Alle Bewertungen', 'confirmed' => 'Befund bestätigt', 'fixed' => 'Behoben', 'discarded' => 'Verworfen', 'unknown' => 'Keine aufgezeichnete Bewertung'] as $value => $label): ?>
                  <option value="<?= $escape($value) ?>"<?= $filter->assessment === $value ? ' selected' : '' ?>><?= $escape($t($label)) ?></option>
                <?php endforeach; ?>
              </select>
            </label>
            <label><?= $escape($t('Letzte technische Beobachtung')) ?>
              <select name="observation">
                <option value=""<?= $filter->observation === '' ? ' selected' : '' ?>><?= $escape($t('Alle technischen Ergebnisse')) ?></option>
                <?php foreach ([...RetestResult::values(), 'none'] as $value): ?>
                  <option value="<?= $escape($value) ?>"<?= $filter->observation === $value ? ' selected' : '' ?>><?= $escape($t(FindingReadLabels::observation($value === 'none' ? null : $value))) ?></option>
                <?php endforeach; ?>
              </select>
            </label>
            <label><?= $escape($t('Kontakt')) ?>
              <select name="contact">
                <?php foreach (['' => 'Alle Kontaktstände', 'yes' => 'Kontaktiert', 'no' => 'Nicht kontaktiert'] as $value => $label): ?>
                  <option value="<?= $escape($value) ?>"<?= $filter->contact === $value ? ' selected' : '' ?>><?= $escape($t($label)) ?></option>
                <?php endforeach; ?>
              </select>
            </label>
          </div>
          <?php require __DIR__.'/cribrum-filters.php'; ?>
          <div class="studio-list-filter-options">
            <details class="studio-list-additional"<?= $hasAdditionalFilters ? ' open' : '' ?>>
              <summary><?= $escape($t('Weitere Filter')) ?><?= $hasAdditionalFilters ? $escape($t(' · aktiv')) : '' ?></summary>
              <div class="studio-list-additional-fields">
                <label><?= $escape($t('Claim')) ?><select name="claim"><option value=""><?= $escape($t('Alle')) ?></option><?php foreach (\App\Value\ClaimLabels::CLAIMS as $value => $label): ?><option value="<?= $escape($value) ?>"<?= $filter->claim === $value ? ' selected' : '' ?>><?= $escape($t($label)) ?></option><?php endforeach; ?></select></label>
                <label><?= $escape($t('Claim-Zustand')) ?><select name="claim_state"><option value=""><?= $escape($t('Alle')) ?></option><?php foreach (\App\Value\ClaimLabels::STATES as $value => $label): ?><option value="<?= $escape($value) ?>"<?= $filter->claimState === $value ? ' selected' : '' ?>><?= $escape($t($label)) ?></option><?php endforeach; ?></select></label>
                <?php if (isset($view->filterQuery['claim_projection'])): ?><input type="hidden" name="claim_projection" value="1"><?php endif; ?>
                <label><?= $escape($t('Review-Verfügbarkeit')) ?><select name="review"><?php foreach (['' => 'Alle', 'open' => 'Nicht zurückgestellt', 'deferred' => 'Zurückgestellt'] as $value => $label): ?><option value="<?= $escape($value) ?>"<?= ($filter->review === $value || ($value === '' && $filter->review === 'all')) ? ' selected' : '' ?>><?= $escape($t($label)) ?></option><?php endforeach; ?></select></label>
                <?php foreach (['reminder' => ['Wiedervorlage', $filter->reminder, ['today' => 'Heute', 'overdue' => 'Überfällig', 'open' => 'Alle offenen Wiedervorlagen']], 'pursuit' => ['Nachverfolgung', $filter->pursuit, ['active' => 'Wird weiterverfolgt', 'closed' => 'Nicht weiterverfolgen']], 'closure_reason' => ['Beendigungsgrund', $filter->closureReason, \App\Value\PursuitStatus::REASONS], 'contact_work' => ['Kontaktarbeit', $filter->contactWork, ['allowed' => 'Nicht gesperrt', 'blocked' => 'Gesperrt']]] as $name => [$label, $selected, $choices]): ?>
                  <label><?= $escape($t($label)) ?><select name="<?= $escape($name) ?>"><option value=""><?= $escape($t('Alle')) ?></option><?php foreach ($choices as $value => $choice): ?><option value="<?= $escape($value) ?>"<?= $selected === $value ? ' selected' : '' ?>><?= $escape($t($choice)) ?></option><?php endforeach; ?></select></label>
                <?php endforeach; ?>
                <label>Domain <input name="domain" value="<?= $escape($filter->domain) ?>" placeholder="example.com" autocomplete="off"></label>
                <label><?= $escape($t('Domainvergleich')) ?> <select name="exact_domain"><option value="0"<?= !$filter->exactDomain ? ' selected' : '' ?>><?= $escape($t('Enthält den Domainfilter')) ?></option><option value="1"<?= $filter->exactDomain ? ' selected' : '' ?>><?= $escape($t('Entspricht dem Domainfilter exakt')) ?></option></select></label>
                <label><?= $escape($t('Ereignis')) ?> <select name="event"><option value=""><?= $escape($t('Kein Ereignisfilter')) ?></option><?php foreach ($eventLabels as $value => $label): ?><option value="<?= $escape($value) ?>"<?= $filter->event === $value ? ' selected' : '' ?>><?= $escape($t($label)) ?></option><?php endforeach; ?></select></label>
                <label><?= $escape($t('Vom Tag')) ?> <input type="date" name="from" value="<?= $escape($filter->from) ?>"></label>
                <label><?= $escape($t('Bis einschließlich')) ?> <input type="date" name="to" value="<?= $escape($filter->to) ?>"></label>
                <label>TLD <input name="tld" value="<?= $escape($filter->tld) ?>" placeholder=".de, ip oder local" autocomplete="off"></label>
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
            <a class="studio-list-reset" href="<?= $escape($resetUrl) ?>"><?= $escape($t('Zurücksetzen')) ?></a>
          </div>
        </form>
      </section>

      <?php if ($filter->legacyStatus !== '' || $filter->legacyBucket !== '' || $filter->legacyReview !== ''): ?>
        <?php $legacyDetails = ($filter->legacyStatus !== '' ? $t('Historischer Status {value}. ', ['value' => $filter->legacyStatus]) : '').($filter->legacyBucket !== '' ? $t('Historische Gruppe {value}. ', ['value' => $filter->legacyBucket]) : '').($filter->legacyReview !== '' ? $t('Frühere Review-Markierung {value}. ', ['value' => $filter->legacyReview]) : ''); ?>
        <p class="studio-list-feedback" data-tone="warning" data-history-filter><?= $escape($t('Diagnosefilter aktiv: {details}Die historische Herkunft dieser Werte bleibt unklar.', ['details' => $legacyDetails])) ?></p>
      <?php endif; ?>
      <?php if ($filter->scope !== 'active'): ?><p class="studio-list-archive-hint"><?= $escape($t($filter->scope === 'all' ? 'Diese Ansicht enthält auch das Archiv.' : 'Archiv: Diese Fälle werden im normalen Arbeiten ignoriert.')) ?> <?= $escape($t('Neue technische Beobachtungen reaktivieren verworfene Fälle nicht.')) ?></p><?php endif; ?>
      <?php if ($filter->event !== '' || $filter->tld !== ''): ?>
        <p class="studio-list-archive-hint" data-statistics-filter><?= $escape($t('Statistikauswahl: {event}{from}{to}{tld}. Die Bewertung daneben zeigt den heutigen Stand.', ['event' => $t($eventLabels[$filter->event] ?? 'Alle Ereignisse'), 'from' => $filter->from !== '' ? $t(' · ab {date}', ['date' => $formatDate($filter->from)]) : '', 'to' => $filter->to !== '' ? $t(' · bis {date}', ['date' => $formatDate($filter->to)]) : '', 'tld' => $filter->tld !== '' ? ' · TLD '.$filter->tld : ''])) ?></p>
      <?php endif; ?>

      <?php
      $activeFilterLabels = [];
      $assessmentFilterLabels = ['confirmed' => 'Befund bestätigt', 'fixed' => 'Behoben', 'discarded' => 'Verworfen', 'unknown' => 'Keine aufgezeichnete Bewertung'];
      $contactFilterLabels = ['yes' => 'Kontaktiert', 'no' => 'Nicht kontaktiert'];
      if ($filter->q !== '') $activeFilterLabels[] = ($locale === 'de' ? 'Suche: ' : 'Search: ').$filter->q;
      if (($filter->cribrumCodes ?? []) !== []) $activeFilterLabels[] = ($locale === 'de' ? 'Cribrum-Codes: ' : 'Cribrum codes: ').count($filter->cribrumCodes);
      if (($filter->cribrumFreshness ?? '') !== '') $activeFilterLabels[] = ($locale === 'de' ? 'Auswertung: ' : 'Evaluation: ').($cribrumFreshLabels[$filter->cribrumFreshness] ?? $filter->cribrumFreshness);
      if ($filter->assessment !== '') $activeFilterLabels[] = ($locale === 'de' ? 'Bewertung: ' : 'Assessment: ').$t($assessmentFilterLabels[$filter->assessment] ?? $filter->assessment);
      if ($filter->observation !== '') $activeFilterLabels[] = ($locale === 'de' ? 'Beobachtung: ' : 'Observation: ').$t(FindingReadLabels::observation($filter->observation === 'none' ? null : $filter->observation));
      if ($filter->contact !== '') $activeFilterLabels[] = ($locale === 'de' ? 'Kontakt: ' : 'Contact: ').$t($contactFilterLabels[$filter->contact] ?? $filter->contact);
      if (($filter->sort ?? 'default') !== 'default') $activeFilterLabels[] = ($locale === 'de' ? 'Sortierung: ' : 'Order: ').($cribrumSortLabels[$filter->sort] ?? $filter->sort);
      if ($hasAdditionalFilters || ($filter->extraFindings ?? '') !== '' || ($filter->newFindings ?? '') !== '' || ($filter->cribrumHistory ?? false) || $filter->reportKind !== '') $activeFilterLabels[] = $locale === 'de' ? 'Weitere Filter aktiv' : 'More filters active';
      ?>
      <?php if ($activeFilterLabels !== []): ?><div class="studio-list-active-filters" data-active-filter-summary aria-label="<?= $escape($locale === 'de' ? 'Aktive Filter' : 'Active filters') ?>"><strong><?= $escape($locale === 'de' ? 'Aktive Auswahl' : 'Current selection') ?></strong><?php foreach ($activeFilterLabels as $activeLabel): ?><span><?= $escape($activeLabel) ?></span><?php endforeach; ?><a href="<?= $escape($resetUrl) ?>"><?= $escape($t('Zurücksetzen')) ?></a></div><?php endif; ?>

      <section class="studio-list-results<?= $isWorkbasket ? ' studio-list-workbasket' : '' ?>" aria-labelledby="studio-list-results-title">
        <div class="studio-list-results-heading"><h2 id="studio-list-results-title"><?= $escape($isWorkbasket ? $t('Arbeitskorb').' · '.$t($scopeLabels[$filter->scope]) : $t($scopeLabels[$filter->scope])) ?></h2><span data-total-filtered="<?= $escape($pagination['totalFiltered']) ?>"><?= $escape($t('{count} Fälle', ['count' => $formatNumber($pagination['totalFiltered'])])) ?> <span class="studio-list-order"><?= $escape((($filter->sort ?? 'default') !== 'default' ? ' · '.($cribrumSortLabels[$filter->sort] ?? '') : $t($isWorkbasket ? ' · Früheste Termine zuerst' : ' · Neueste zuerst'))) ?></span></span><a class="studio-list-button" data-export-selection href="<?= $escape($exportUrl) ?>"><?= $escape($t('Auswahl exportieren')) ?> <span aria-hidden="true">↗</span></a></div>
        <div class="studio-list-column-headings" aria-hidden="true"><?php foreach ($isWorkbasket ? ['Fall', 'Fälligkeit', 'Nächster Schritt', 'Gewählter Meldeweg', 'Letzte Meldeaktivität', ''] : ['Fall', 'Manuelle Bewertung', 'Technische Beobachtung', 'Kontakt', 'Eingang', ''] as $label): ?><span><?= $escape($t($label)) ?></span><?php endforeach; ?></div>
        <ol class="studio-findings">
          <?php foreach ($view->findings as $finding): ?>
            <?php
            $detailUrl = '/findings/'.rawurlencode($finding->id).'?'.http_build_query(['return_to' => $returnPath], '', '&', PHP_QUERY_RFC3986);
            $assessmentTone = match ($finding->assessment) { 'confirmed' => 'confirmed', 'fixed' => 'fixed', 'discarded' => 'archived', default => 'unknown' };
            $observationTone = match ($finding->observationResult) { 'inconclusive', 'pending' => 'pending', 'error' => 'error', default => 'neutral' };
            ?>
            <li>
              <article class="studio-finding-row" data-finding-id="<?= $escape($finding->id) ?>">
                <div class="studio-finding-identity">
                  <a class="studio-finding-domain" href="<?= $escape($detailUrl) ?>"><?= $escape($finding->domain) ?></a>
                  <?php if ($finding->reviewDeferred): ?><p class="studio-finding-record-meta" data-review-deferred><span><?= $escape($t('Zurückgestellt')) ?></span><?php if ($finding->reviewDeferredUntil !== null): ?><time datetime="<?= $escape($finding->reviewDeferredUntil->format(DATE_ATOM)) ?>"><?= $escape($formatTime($finding->reviewDeferredUntil)) ?></time><?php endif; ?></p><?php endif; ?>
                  <?php if ($finding->pursuit === 'closed' || $finding->checksBlocked || $finding->contactBlocked): ?><p class="studio-finding-record-meta" data-work-status><?php if ($finding->pursuit === 'closed'): ?><span><?= $escape($t('Nicht weiterverfolgen')) ?></span><?php endif; ?><?php if ($finding->checksBlocked): ?><span><?= $escape($t('Prüfungen gesperrt')) ?></span><?php endif; ?><?php if ($finding->contactBlocked): ?><span><?= $escape($t('Kontakt gesperrt')) ?></span><?php endif; ?></p><?php endif; ?>
                  <p class="studio-finding-title"><?= $escape($finding->title) ?></p>
                  <p class="studio-finding-url" title="<?= $escape($finding->url) ?>"><?= $escape($finding->url) ?></p>
                  <p class="studio-finding-record-meta"><code><?= $escape(substr($finding->id, 0, 8)) ?></code><span><?= $escape($finding->type) ?></span><span><?= $escape($finding->severity) ?></span></p>
                  <?php if ($isWorkbasket): ?><span class="studio-finding-state" data-tone="<?= $escape($assessmentTone) ?>"><?= $escape($t(FindingReadLabels::assessment($finding->assessment, $finding->discardReason))) ?></span><?php endif; ?>
                  <?php if ($isWorkbasket):
                    $workbasketBadgeSummary = \App\Service\CribrumFindingSummary::fromReadView($finding, $locale);
                    $workbasketAdditional = array_values(array_filter($workbasketBadgeSummary['badges'], static fn (array $badge): bool => $badge['additional'] && $badge['known']));
                    usort($workbasketAdditional, static fn (array $a, array $b): int => ($b['state'] === 'suspected' ? 1 : 0) <=> ($a['state'] === 'suspected' ? 1 : 0));
                    $workbasketSignalLabels = array_map(static fn (array $badge): string => $badge['label'].' · '.\App\Value\CribrumBadgeCatalog::stateLabel($badge['state'], $locale), array_slice($workbasketAdditional, 0, 2));
                    $workbasketHiddenSignals = count($workbasketAdditional) - count($workbasketSignalLabels);
                  ?><details class="studio-finding-cribrum-toggle" data-dimension="cribrum-secondary"><summary><?= $escape(($locale === 'de' ? 'Cribrum-Erkenntnisse: ' : 'Cribrum findings: ').count($workbasketBadgeSummary['badges'])) ?><?php if ($workbasketSignalLabels !== []): ?> · <span class="studio-finding-cribrum-signals"><?= $escape(implode(' / ', $workbasketSignalLabels)) ?><?= $workbasketHiddenSignals > 0 ? $escape(' +'.$workbasketHiddenSignals) : '' ?></span><?php endif; ?><?php if ($workbasketBadgeSummary['projectionStatus'] !== 'current'): ?> · <?= $escape($locale === 'de' ? 'Auswertung nicht aktuell oder fehlt' : 'Evaluation out of date or missing') ?><?php endif; ?><?php if ($finding->reviewNotice): ?> · <?= $escape($locale === 'de' ? 'Sichtung erforderlich' : 'Review required') ?><?php endif; ?></summary><?php endif; ?>
                  <?php $reportProjection = $finding->reportProjection; $reportSummaryCompact = true; require __DIR__.'/report-summary.php'; ?>
                  <?php if ($isWorkbasket): ?></details><?php endif; ?>
                  <details class="studio-finding-history" data-dimension="history"><summary><?= $escape($t('Historische Werte · Diagnose')) ?></summary><p><?= $escape($t('Historischer Status')) ?>: <code><?= $escape($finding->legacyStatus) ?></code> · <?= $escape($t('Frühere Review-Markierung')) ?>: <code><?= $escape($finding->legacyReviewState ?? $t('Kein Review-Wert')) ?></code><br><?= $escape($t($finding->assessment === null ? 'Historische Herkunft unklar; keine manuelle Entscheidung nachträglich abgeleitet.' : 'Kompatibilitätswerte; die manuelle Bewertung wird gesondert aufgezeichnet.')) ?></p></details>
                </div>
                <?php if ($isWorkbasket): ?>
                  <div class="studio-finding-dimension" data-dimension="reminder"><span class="studio-finding-mobile-label"><?= $escape($t('Fälligkeit')) ?></span>
                    <?php if ($finding->reminderDueOn !== null): ?>
                      <time datetime="<?= $escape($finding->reminderDueOn) ?>"><?= $escape($formatDate($finding->reminderDueOn)) ?></time>
                      <span class="studio-finding-state" data-tone="<?= $finding->reminderDueOn < $today ? 'overdue' : ($finding->reminderDueOn === $today ? 'today' : 'neutral') ?>"><?= $escape($t($finding->reminderDueOn < $today ? 'Überfällig' : ($finding->reminderDueOn === $today ? 'Heute' : 'Geplant'))) ?></span>
                    <?php endif; ?>
                  </div>
                  <div class="studio-finding-dimension" data-dimension="next-step"><span class="studio-finding-mobile-label"><?= $escape($t('Nächster Schritt')) ?></span><span><?= $escape($finding->reminderNextStep ?? '') ?></span></div>
                  <div class="studio-finding-dimension" data-dimension="contact-route"><span class="studio-finding-mobile-label"><?= $escape($t('Gewählter Meldeweg')) ?></span>
                    <?php if ($finding->contactRouteChannel !== null): ?><span><?= $escape($t(\App\Service\DisclosureRecordService::CHANNELS[$finding->contactRouteChannel] ?? $finding->contactRouteChannel)) ?></span><small><?= $escape($finding->contactRouteDestination) ?></small>
                    <?php else: ?><span><?= $escape($t('Kein Meldeweg gewählt')) ?></span><?php endif; ?>
                  </div>
                  <div class="studio-finding-dimension" data-dimension="disclosure-activity"><span class="studio-finding-mobile-label"><?= $escape($t('Letzte Meldeaktivität')) ?></span>
                    <?php if ($finding->lastDisclosureActivityOn !== null): ?><span><?= $escape($t(\App\Service\DisclosureRecordService::ACTIVITIES[$finding->lastDisclosureActivity] ?? $finding->lastDisclosureActivity)) ?></span><time datetime="<?= $escape($finding->lastDisclosureActivityOn) ?>"><?= $escape($formatDate($finding->lastDisclosureActivityOn)) ?></time>
                    <?php else: ?><span><?= $escape($t('Keine Meldeaktivität erfasst')) ?></span><?php endif; ?>
                  </div>
                <?php else: ?>
                <div class="studio-finding-dimension" data-dimension="assessment"><span class="studio-finding-mobile-label"><?= $escape($t('Manuelle Bewertung')) ?></span><span class="studio-finding-state" data-tone="<?= $escape($assessmentTone) ?>"><?= $escape($t(FindingReadLabels::assessment($finding->assessment, $finding->discardReason))) ?></span>
                  <?php if ($finding->assessment !== null): ?><small><?= $escape($t('Manuell')) ?> · <?= $escape($formatTime($finding->assessedAt)) ?></small><?php elseif ($finding->legacyStatus !== 'new' || $finding->legacyReviewState !== null): ?><small><?= $escape($t('Historischer Bestand · Herkunft unklar')) ?></small><?php endif; ?>
                  <?php if ($finding->discarded && $finding->assessment === null): ?><small><?= $escape($t('Im Archiv · historische Kennzeichnung')) ?></small><?php endif; ?>
                </div>
                <div class="studio-finding-dimension" data-dimension="observation"><span class="studio-finding-mobile-label"><?= $escape($t('Technische Beobachtung')) ?></span><span class="studio-finding-state" data-tone="<?= $escape($observationTone) ?>"><?= $escape($t(FindingReadLabels::observation($finding->observationResult))) ?></span>
                  <?php if ($finding->observationId !== null): ?><small><?= $escape($formatTime($finding->observationAt)) ?> · <?= $escape($finding->observationMode ?? $t('Herkunft unbekannt')) ?></small><?php endif; ?>
                </div>
                <div class="studio-finding-dimension" data-dimension="contact"><span class="studio-finding-mobile-label"><?= $escape($t('Kontakt & Versand')) ?></span><span><?= $escape($t(FindingReadLabels::contact($finding->contactedAt))) ?></span><?php if ($finding->contactedAt !== null): ?><small><?= $escape($formatTime($finding->contactedAt)) ?></small><?php endif; ?><?php if ($finding->sentAt !== null): ?><small><?= $escape($t('Versendet')) ?> · <?= $escape($formatTime($finding->sentAt)) ?></small><?php endif; ?></div>
                <div class="studio-finding-dimension" data-dimension="date"><span class="studio-finding-mobile-label"><?= $escape($t('Eingang')) ?></span><time datetime="<?= $escape(($finding->submittedAt ?? $finding->createdAt)->format(DATE_ATOM)) ?>"><?= $escape($formatTime($finding->submittedAt ?? $finding->createdAt)) ?></time><?php if ($finding->submittedAt === null): ?><small><?= $escape($t('Ablagezeit; Eingangszeit unbekannt')) ?></small><?php endif; ?></div>
                <?php endif; ?>
                <a class="studio-finding-open" href="<?= $escape($detailUrl) ?>" aria-label="<?= $escape($t('Fall {domain} öffnen', ['domain' => $finding->domain])) ?>"><?= $escape($t('Fall öffnen')) ?> <span aria-hidden="true">↗</span></a>
              </article>
            </li>
          <?php endforeach; ?>
        </ol>
        <?php if ($view->findings === []): ?>
          <div class="studio-list-empty" data-list-empty-state="<?= $isFirstStart ? 'first-start' : ($isArchivedOnly ? 'archived' : 'filtered') ?>"<?= $isFirstStart ? ' data-first-start' : '' ?>>
            <?php if ($isFirstStart): ?>
              <h3><?= $escape($t('Noch keine Fälle')) ?></h3>
              <p><?= $escape($t('Erfasse eine URL. Der Screenshot entsteht im Hintergrund; danach kannst du den Fall prüfen, bewerten und exportieren.')) ?></p>
              <a class="studio-list-button studio-list-button-primary" data-first-start-cta href="/"><?= $escape($t('URL erfassen')) ?></a>
            <?php elseif ($isArchivedOnly): ?>
              <h3><?= $escape($t('Keine aktiven Fälle')) ?></h3>
              <p><?= $escape($t('Deine gespeicherten Fälle liegen im Archiv. Du kannst sie dort ansehen oder eine neue URL erfassen.')) ?></p>
              <a class="studio-list-button" href="<?= $escape($scopeUrl('discarded')) ?>"><?= $escape($t('Archiv ansehen')) ?></a>
              <a class="studio-list-button studio-list-button-primary" href="/"><?= $escape($t('URL erfassen')) ?></a>
            <?php elseif ($isWorkbasket): ?>
              <h3><?= $escape($t('Keine offenen Wiedervorlagen für diese Filter')) ?></h3>
              <p><?= $escape($t('Wiedervorlagen legst du im Fall an. Prüfe den Zeitraum und die übrigen Filter.')) ?></p>
              <a class="studio-list-button" href="<?= $escape($resetUrl) ?>"><?= $escape($t('Filter zurücksetzen')) ?></a>
            <?php else: ?>
              <h3><?= $escape($t('Keine Fälle für diese Filter')) ?></h3>
              <p><?= $escape($t('Ändere den Suchtext oder die Filter. Verworfene Fälle findest du im Archiv.')) ?></p>
              <a class="studio-list-button" href="<?= $escape($resetUrl) ?>"><?= $escape($t('Filter zurücksetzen')) ?></a>
            <?php endif; ?>
          </div>
        <?php endif; ?>

        <div class="studio-list-pagination">
          <form method="get" action="<?= $escape($path) ?>" id="page-size-form" class="studio-list-page-size">
            <?php foreach ($view->filterQuery as $name => $value): ?><?php foreach (is_array($value) ? $value : [$value] as $item): ?><input type="hidden" name="<?= $escape($name.(is_array($value) ? '[]' : '')) ?>" value="<?= $escape($item) ?>"><?php endforeach; ?><?php endforeach; ?>
            <input type="hidden" name="page" value="1">
            <label for="studio-list-page-size"><?= $escape($t('Zeilen pro Seite')) ?></label>
            <select id="studio-list-page-size" name="pageSize"><?php foreach (['10', '25', '50', '100', 'all'] as $value): ?><option value="<?= $escape($value) ?>"<?= $pagination['pageSize'] === $value ? ' selected' : '' ?>><?= $escape($value === 'all' ? $t('Alle') : $value) ?></option><?php endforeach; ?></select>
            <button class="studio-list-button" type="submit"><?= $escape($t('Anwenden')) ?></button>
          </form>
          <?php if ($pagination['pageSize'] !== 'all' && $pagination['totalPages'] > 1): ?>
            <nav class="studio-list-pages" aria-label="<?= $escape($t('Ergebnisseiten')) ?>"><span><?= $escape($t('Seite {page} von {pages}', ['page' => $formatNumber($pagination['page']), 'pages' => $formatNumber($pagination['totalPages'])])) ?></span>
              <?php if ($pagination['page'] > 1): ?><a class="studio-list-button" data-page="previous" href="<?= $escape($pageUrl($pagination['page'] - 1)) ?>">← <?= $escape($t('Zurück')) ?></a><?php endif; ?>
              <?php if ($pagination['page'] < $pagination['totalPages']): ?><a class="studio-list-button" data-page="next" href="<?= $escape($pageUrl($pagination['page'] + 1)) ?>"><?= $escape($t('Weiter')) ?> →</a><?php endif; ?>
            </nav>
          <?php endif; ?>
        </div>
      </section>

      <details class="studio-list-metrics"><summary><?= $escape($t('Globale Kennzahlen')) ?> <span><?= $escape($t('unabhängig von den Listenfiltern')) ?></span></summary>
        <p class="studio-list-hint"><?= $escape($t('Ein Klick setzt die Filter zurück und öffnet die gezählte Menge. Bewertung, technische Beobachtung und Kontakt sind unabhängige Merkmale.')) ?></p>
        <div class="studio-list-stats"><?php foreach ($view->stats as $key => $stat): ?><a data-stat="<?= $escape($key) ?>" data-count="<?= $escape($stat['count']) ?>" href="<?= $escape($stat['url']) ?>"><strong><?= $escape($formatNumber($stat['count'])) ?></strong><span><?= $escape($t($stat['label'])) ?></span></a><?php endforeach; ?></div>
        <p class="studio-list-hint"><?= $escape($t('Screenshot-Aufträge im aktiven Bestand: {queued} vorgemerkt · {running} laufen · {failed} fehlgeschlagen.', ['queued' => $formatNumber($view->screenshotStats['queued']), 'running' => $formatNumber($view->screenshotStats['running']), 'failed' => $formatNumber($view->screenshotStats['failed'])])) ?></p>
      </details>
    </main>

    <?php $activeWorkspace = 'inventory'; require __DIR__.'/navigation.php'; ?>
  </div>
  <script id="studio-i18n" type="application/json"><?= $i18nJson ?></script>
  <script src="/js/i18n.js" defer></script>
  <script src="/js/studio-inventory-views.js" defer></script>
</body>
</html>
