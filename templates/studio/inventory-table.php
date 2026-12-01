<?php
$inventoryStatusColumns = array_fill_keys(['Erfassung', 'Maschine', 'Urteil', 'Meldung'], true);
$inventoryIcon = require __DIR__.'/partials/icon.php';
$inventoryTimeZone = new \DateTimeZone('Europe/Berlin');
$inventoryToday = new \DateTimeImmutable('today', $inventoryTimeZone);
?>
<table class="lbb-table studio-inventory-table" role="table" aria-labelledby="studio-list-results-title">
  <colgroup>
    <col class="inventory-col-selection"><col>
    <?php if ($compactInventory): ?><col class="inventory-col-capture"><col class="inventory-col-status" span="<?= count($inventoryStatusColumns) - 1 ?>"><?php endif; ?>
    <col class="inventory-col-cribrum">
    <col class="inventory-col-next"><col class="inventory-col-date"><col class="inventory-col-menu">
  </colgroup>
  <thead role="rowgroup">
    <tr role="row">
      <th role="columnheader" scope="col">
        <input type="checkbox" data-inventory-select-page hidden aria-label="<?= $escape($t('Alle Fälle auf dieser Seite auswählen')) ?>">
      </th>
      <?php foreach (['Fall', ...($compactInventory ? array_keys($inventoryStatusColumns) : []), 'Cribrum-Erkenntnisse', 'Nächster Schritt', 'Eingang'] as $label): ?>
        <th role="columnheader" scope="col"><?= $escape($t($label)) ?></th>
      <?php endforeach; ?>
      <th role="columnheader" scope="col"><span class="lbb-visually-hidden"><?= $escape($t('Aktionen')) ?></span></th>
    </tr>
  </thead>
  <tbody role="rowgroup">
  <?php foreach ($view->findings as $finding):
      $detailUrl = '/findings/'.rawurlencode($finding->id).'?'.http_build_query(['return_to' => $returnPath], '', '&', PHP_QUERY_RFC3986);
      $reviewUrl = '/review?'.http_build_query(['card' => $finding->id], '', '&', PHP_QUERY_RFC3986);
      $caseStatuses = $listStatuses[$finding->id];
      $canUsePoc = \App\Service\ValidationService::findingBrowserUrlMatches($finding->url, $finding->domain);
      $canCheck = !$finding->discarded && !$finding->checksBlocked && $finding->pursuit !== 'closed';
      $canContact = $inventoryBoardAvailable && !$finding->discarded && !$finding->contactBlocked && $finding->pursuit !== 'closed';
      $receivedAt = ($finding->submittedAt ?? $finding->createdAt)->setTimezone($inventoryTimeZone);
      $receivedLabel = match (true) {
          $receivedAt->format('Y-m-d') === $inventoryToday->format('Y-m-d') => $receivedAt->format('H:i'),
          $receivedAt->format('Y') === $inventoryToday->format('Y') => $receivedAt->format($locale === 'de' ? 'd.m.' : 'd/m'),
          default => $formatDate($receivedAt),
      };
      $receivedTitle = $formatTime($receivedAt);
      if ($finding->submittedAt === null) {
          $receivedTitle = $t('Ablagezeit; Eingangszeit unbekannt').' · '.$receivedTitle;
      }
      $badgeSummary = \App\Service\CribrumFindingSummary::fromReadView($finding, $locale);
      [$nextLabel, $nextHref] = match (true) {
          $finding->discarded, $finding->pursuit === 'closed' => ['Fall öffnen', $detailUrl],
          $finding->reviewDeferred => ['Wiedervorlage ansehen', $detailUrl.'#review-recovery'],
          $finding->reviewNotice => ['Neue Erkenntnisse sichten', $detailUrl.'#review-notice'],
          $finding->checksBlocked => ['Prüfungen gesperrt', $detailUrl.'#nachverfolgung'],
          $caseStatuses['Erfassung']['tone'] === 'err' => ['Diagnose ansehen', $detailUrl.'#beleg'],
          $caseStatuses['Urteil']['label'] === 'Offen' => ['Im Review prüfen', $reviewUrl],
          $caseStatuses['Meldung']['label'] === 'Kontakt fehlt' && !$finding->contactBlocked => ['Kontakt aufnehmen', $detailUrl.'#kontakte'],
          $finding->reminderDueOn !== null => ['Wiedervorlage ansehen', $detailUrl.'#meldung'],
          default => ['Fall öffnen', $detailUrl],
      };
  ?>
    <tr role="row" class="studio-finding-row" data-finding-id="<?= $escape($finding->id) ?>" data-inventory-row tabindex="-1"
        data-domain="<?= $escape($finding->domain) ?>" data-review="<?= $escape($reviewUrl) ?>"
        <?= $canUsePoc ? ' data-poc="'.$escape($finding->url).'"' : '' ?>
        <?= $canCheck ? ' data-retest-token="'.$escape($csrfToken('finding_retest_'.$finding->id)).'" data-screenshot-token="'.$escape($csrfToken('finding_screenshot_'.$finding->id)).'"' : '' ?>
        <?= !empty($inventoryCribrum) ? ' data-cribrum-token="'.$escape($csrfToken('finding_analysis_'.$finding->id)).'"' : '' ?>
        <?= $canContact ? ' data-board-token="'.$escape($inventoryContactToken).'"' : '' ?>
        <?= $canCheck && $canContact && $inventoryResearchAvailable ? ' data-research="true"' : '' ?>
        <?= !$finding->discarded ? ' data-discard-token="'.$escape($csrfToken('finding_assessment_'.$finding->id)).'"' : '' ?>>
      <td role="cell" class="inventory-selection">
        <input type="checkbox" data-inventory-select hidden aria-label="<?= $escape($t('Fall {domain} auswählen', ['domain' => $finding->domain])) ?>">
      </td>
      <td role="cell" class="inventory-case">
        <div class="inventory-case-identity">
          <a class="studio-finding-domain" href="<?= $escape($detailUrl) ?>" title="<?= $escape($finding->title) ?>" data-inventory-open><span title="<?= $escape($finding->domain) ?>"><?= $escape($finding->domain) ?></span></a>
          <div class="inventory-case-caption">
            <span title="<?= $escape($finding->url) ?>"><?= $escape(parse_url($finding->url, PHP_URL_PATH) ?: '/') ?></span>
            <code title="<?= $escape($finding->id) ?>"><?= $escape(substr($finding->id, 0, 8)) ?></code>
          </div>
          <?php
          $status4 = $compactInventory ? array_diff_key($caseStatuses, $inventoryStatusColumns) : $caseStatuses;
          $status4Variant = 'signals';
          if ($status4 !== []) require __DIR__.'/partials/status4.php';
          ?>
        </div>
        <?php if ($finding->reviewDeferred): ?><span class="lbb-visually-hidden" data-review-deferred><?= $escape($t('Zurückgestellt')) ?></span><?php endif; ?>
        <?php if ($finding->pursuit === 'closed' || $finding->checksBlocked || $finding->contactBlocked): ?>
          <span class="lbb-visually-hidden" data-work-status><?= $escape(implode(' · ', array_filter([
              $finding->pursuit === 'closed' ? $t('Nicht weiterverfolgen') : '',
              $finding->checksBlocked ? $t('Prüfungen gesperrt') : '',
              $finding->contactBlocked ? $t('Kontakt gesperrt') : '',
          ]))) ?></span>
        <?php endif; ?>
        <span class="lbb-visually-hidden" data-dimension="observation"><?= $escape($t(\App\Value\FindingReadLabels::observation($finding->observationResult))) ?></span>
      </td>
      <?php
      if ($compactInventory) {
          $status4 = array_intersect_key($caseStatuses, $inventoryStatusColumns);
          $status4Variant = 'columns';
          require __DIR__.'/partials/status4.php';
      }
      ?>
      <td role="cell" class="inventory-cribrum">
        <?php require __DIR__.'/inventory-cribrum.php'; ?>
      </td>
      <td role="cell" class="inventory-next" data-dimension="next-step">
        <a class="lbb-btn lbb-btn--small lbb-btn--ghost<?= $nextLabel === 'Im Review prüfen' ? ' inventory-review-action' : '' ?>"
           href="<?= $escape($nextHref) ?>" title="<?= $escape($t($nextLabel)) ?>">
          <?php if ($nextLabel === 'Im Review prüfen'): ?>
            <?= $inventoryIcon('check-circle') ?><span class="lbb-visually-hidden"><?= $escape($t($nextLabel)) ?></span><span aria-hidden="true"><?= $escape($t('Prüfen')) ?></span>
          <?php else: ?>
            <span class="inventory-next-label"><?= $escape($t($nextLabel)) ?></span>
          <?php endif; ?>
        </a>
      </td>
      <td role="cell" class="inventory-date" data-dimension="date">
        <time datetime="<?= $escape($receivedAt->format(DATE_ATOM)) ?>" title="<?= $escape($receivedTitle) ?>"><?= $escape($receivedLabel) ?></time>
      </td>
      <td role="cell" class="inventory-menu">
        <button class="lbb-btn lbb-btn--small lbb-btn--ghost" type="button" data-inventory-menu-trigger hidden aria-controls="inventory-row-menu"
                aria-haspopup="menu" aria-expanded="false" aria-label="<?= $escape($t('Aktionen für {domain}', ['domain' => $finding->domain])) ?>">⋯</button>
      </td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
