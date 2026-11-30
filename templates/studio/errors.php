<?php
/** @var array<string, mixed> $problems */
$labels = ['all' => 'Alle Fehler', 'screenshot' => 'Aufnahmefehler', 'missing' => 'Bilddateien', 'technical' => 'Technische Fehler'];
$causeLabels = [
    'timeout' => $t('Zeitüberschreitung'),
    'connection' => $t('DNS oder Verbindung'),
    'tls' => $t('TLS oder Zertifikat'),
    'http-status' => $t('HTTP-Fehlerstatus'),
    'browser-crash' => $t('Browser-Absturz oder -Abbruch'),
    'empty-screenshot' => $t('Leerer oder schwarzer Screenshot'),
    'missing-image' => $t('Fehlende oder unlesbare Bilddatei'),
    'other' => $t('Sonstige Ursachen'),
];
$activeCause = $problems['cause'] ?? null;
$listQuery = array_intersect_key($problems, array_flip(['kind', 'q', 'page', 'pageSize', 'cause']));
$errorUrl = static fn (array $query): string => '/errors?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986);
$returnPath = $errorUrl($listQuery);
$recoveryFields = static function () use ($listQuery, $csrfToken, $escape): void {
    foreach ($listQuery + ['_token' => $csrfToken] as $name => $value) {
        echo '<input type="hidden" name="'.$escape($name).'" value="'.$escape($value).'">';
    }
};
$kindUrl = static fn (string $kind): string => $errorUrl(array_replace($listQuery, [
    'kind' => $kind,
    'page' => 1,
    'cause' => $kind === $listQuery['kind'] ? ($listQuery['cause'] ?? null) : null,
]));
$pageUrl = static fn (int $page): string => $errorUrl(array_replace($listQuery, ['page' => $page]));
$causeUrl = static fn (?string $cause): string => $errorUrl(array_replace($listQuery, ['cause' => $cause, 'page' => 1]));

$pageTitle = $t('Fehlerübersicht').' · '.\App\AppInfo::NAME;
$activeWorkspace = 'errors';
$shellClass = 'studio-list-shell';
$bodyAttributes = ['data-studio-errors' => true];
ob_start();
?>
<link rel="stylesheet" href="/css/studio-inventory.css?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/css/studio-inventory.css'), 0, 16) ?>">
<link rel="stylesheet" href="/css/studio-errors.css?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/css/studio-errors.css'), 0, 16) ?>">
<?php
$pageHead = ob_get_clean();
ob_start();
?>
    <main tabindex="-1" id="main" class="studio-list-main">
      <div class="studio-list-heading"><div><p class="studio-eyebrow"><?= $escape($t('Betriebsübersicht')) ?></p><h1><?= $escape($t('Fehlerübersicht')) ?></h1></div><a class="lbb-btn lbb-btn--small" href="/status"><?= $escape($t('Status & Gesundheit')) ?></a></div>
      <p class="studio-list-hint"><?= $escape($t('Aufnahme-, Bilddatei- und technische Fehler je Fall, einschließlich Archiv. Fehler sind keine Schwachstellenbewertung; ältere Fehler bleiben im Verlauf.')) ?></p>
      <p class="studio-list-hint"><?= $escape($t('Bilddateien werden beim Öffnen dieser Übersicht auf Lesbarkeit und unterstützte Bildheader geprüft, nicht vollständig dekodiert. Es werden keine Aufträge eingereiht oder Zielseiten aufgerufen.')) ?></p>
      <p class="studio-list-hint"><?= $escape($t('Stand: {date}', ['date' => $formatTime($problems['checkedAt'], true)])) ?></p>
      <p class="studio-list-hint"><?= $escape($t('Ein lesbares Bild zur aktiven PoC erledigt das Bildproblem. Historische Dateien und Bewertungen bleiben erhalten. Zurückgestellte, verworfene oder gesperrte Fälle werden übersprungen.')) ?></p>
      <?php foreach ($request->getSession()->getFlashBag()->get('missing_image_recovery') as $result): ?>
      <p role="status" data-recovery-result><?= $escape($t('Neu eingereiht: {queued}. Bereits aktiv: {active}. Übersprungen: {skipped}. Ein Auftrag ist noch kein wiederhergestelltes Bild.', ['queued' => $formatNumber($result['queued']), 'active' => $formatNumber($result['alreadyActive']), 'skipped' => $formatNumber($result['skipped'])])) ?></p>
      <?php endforeach; ?>
      <section class="studio-list-tools" aria-label="<?= $escape($t('Suche und Filter')) ?>">
        <nav class="lbb-segment" aria-label="<?= $escape($t('Fehlerarten')) ?>">
          <?php foreach ($labels as $kind => $label): ?>
          <a href="<?= $escape($kindUrl($kind)) ?>" data-error-filter="<?= $escape($kind) ?>"<?= $problems['kind'] === $kind ? ' aria-current="page"' : '' ?>><?= $escape($t($label)) ?> <span data-error-count="<?= $escape($kind) ?>"><?= $escape($formatNumber($problems['counts'][$kind])) ?></span></a>
          <?php endforeach; ?>
        </nav>
        <p class="studio-list-hint"><?= $escape($t('Zähler: betroffene Fälle insgesamt, unabhängig von der Suche. Ein Fall kann mehrere Fehlerarten haben.')) ?></p>
        <form method="get" action="/errors" class="studio-error-filters">
          <input type="hidden" name="kind" value="<?= $escape($problems['kind']) ?>">
          <?php if ($activeCause !== null): ?><input type="hidden" name="cause" value="<?= $escape($activeCause) ?>"><?php endif; ?>
          <label><?= $escape($t('Suche')) ?><input name="q" value="<?= $escape($problems['q']) ?>" placeholder="<?= $escape($t('Domain, URL oder Titel')) ?>"></label>
          <label><?= $escape($t('Zeilen pro Seite')) ?><select name="pageSize"><?php foreach ([10, 25, 50, 100] as $size): ?><option value="<?= $size ?>"<?= $problems['pageSize'] === $size ? ' selected' : '' ?>><?= $size ?></option><?php endforeach; ?></select></label>
          <button class="lbb-btn lbb-btn--small" type="submit"><?= $escape($t('Anwenden')) ?></button>
        </form>
      </section>
      <section class="studio-error-results" aria-label="<?= $escape($t('Betroffene Fälle')) ?>">
        <p class="studio-error-summary" data-error-total><?= $escape($t('{count} betroffene Fälle', ['count' => $formatNumber($problems['total'])])) ?></p>
        <?php if ($activeCause !== null): ?>
        <a class="lbb-btn lbb-btn--small" href="<?= $escape($causeUrl(null)) ?>"><?= $escape($t('Alle Ursachen anzeigen')) ?></a>
        <?php elseif ($problems['groups'] !== []): ?>
        <p class="studio-list-hint"><?= $escape($t('Gruppenzähler gelten für die aktuelle Auswahl über alle Seiten. Ein Fall kann in mehreren Gruppen erscheinen.')) ?></p>
        <?php endif; ?>
        <?php if ($problems['groups'] === []): ?><div class="studio-error-empty" data-error-empty><strong><?= $escape($t('Keine betroffenen Fälle')) ?></strong><p><?= $escape($t('Keine betroffenen Fälle für diese Auswahl. Das Öffnen dieser Übersicht startet keine Aufnahme.')) ?></p></div><?php endif; ?>
        <?php foreach ($problems['groups'] as $cause => $group): ?>
        <details class="studio-error-group" data-error-cause="<?= $escape($cause) ?>"<?= $activeCause === $cause ? ' open' : '' ?>>
          <summary><?= $escape($causeLabels[$cause]) ?> <span data-error-group-count><?= $escape($formatNumber($group['count'])) ?></span></summary>
          <?php if ($activeCause === null && count($group['rows']) < $group['count']): ?>
          <a class="lbb-btn lbb-btn--small" href="<?= $escape($causeUrl($cause)) ?>" data-error-cause-filter><?= $escape($t('Alle Fälle dieser Ursache anzeigen')) ?></a>
          <?php endif; ?>
          <?php if ($cause === \App\Value\FindingProblemCause::MISSING_IMAGE->value): ?>
          <form method="post" action="/errors/missing-images/recover" data-recovery-filtered>
            <?php $recoveryFields(); ?>
            <?php if ($activeCause === null): ?><input type="hidden" name="cause" value="<?= $escape($cause) ?>"><?php endif; ?>
            <button class="lbb-btn lbb-btn--small" type="submit"><?= $escape($t('Fehlende Bilder der gefilterten Fälle neu aufnehmen')) ?></button>
            <p class="studio-list-hint"><?= $escape($t('Gilt für alle Ergebnisse des aktuellen Filters, über alle Seiten. Die Aufnahme erfolgt über die vorhandene Queue.')) ?></p>
          </form>
          <?php endif; ?>
          <?php foreach ($group['rows'] as $row): $detailPath = '/findings/'.$row['id'].'?'.http_build_query(['return_to' => $returnPath], '', '&', PHP_QUERY_RFC3986); ?>
          <details class="studio-error-case" data-error-case="<?= $escape($row['id']) ?>">
            <summary><?= $escape($row['hostname']) ?> · <?= $escape($row['title']) ?></summary>
            <header><a href="<?= $escape($detailPath) ?>" data-error-detail><?= $escape($t('Fall öffnen')) ?></a><span><?= $escape($t(\App\Value\FindingReadLabels::assessment($row['manual_assessment'], null))) ?> · <?= $escape($t(\App\Value\FindingReadLabels::status($row['status']))) ?></span></header>
            <code><?= $escape(\App\Service\BrowserDiagnostics::displayUrl($row['url'])) ?></code>
            <ul>
              <?php foreach ($row['problems'] as $kind => $problem): ?>
              <li data-problem-kind="<?= $escape($kind) ?>"><strong><?= $escape($t($labels[$kind])) ?></strong> · <?= $escape($kind === 'missing' ? $t('Ablage') : $t('Zeitpunkt')) ?>: <?= $escape($formatTime($problem['at'] !== null ? new \DateTimeImmutable($problem['at']) : null)) ?>
                <?php if ($kind === 'missing'): ?>
                <p><?= $escape($t('Für die aktive PoC liegt kein lesbares Bild vor.')) ?> <?php if ($problem['count'] > 0): ?><?= $escape($t(['missing' => 'Bilddatei fehlt oder ist nicht lesbar.', 'unreadable' => 'Bilddatei ist nicht lesbar.', 'invalid' => 'Bilddatei hat keinen unterstützten Bildheader.', 'too_large' => 'Bilddatei zu groß für diese Prüfung (maximal 25 MiB).'][$problem['reason']])) ?> <?= $escape($t('{count} betroffene Bildbelege', ['count' => $formatNumber($problem['count'])])) ?><?php endif; ?></p>
                <?php if ($problem['evidenceId'] !== null): ?><a href="<?= $escape($detailPath.'#bild-'.$problem['evidenceId']) ?>"><?= $escape($t('Betroffenen Beleg öffnen')) ?></a><?php endif; ?>
                <form method="post" action="/errors/missing-images/recover" data-recovery-one>
                  <?php $recoveryFields(); ?>
                  <input type="hidden" name="finding" value="<?= $escape($row['id']) ?>">
                  <input type="hidden" name="pocUrlHash" value="<?= $escape(hash('sha256', $row['url'])) ?>">
                  <input type="hidden" name="pocRevision" value="<?= $escape($row['poc_revision']) ?>">
                  <button class="lbb-btn lbb-btn--small" type="submit"<?= !$row['recovery_allowed'] || in_array($row['job_status'], ['queued', 'running'], true) ? ' disabled' : '' ?>><?= $escape($t(!$row['recovery_allowed'] ? 'Aufnahme gesperrt oder zurückgestellt.' : (in_array($row['job_status'], ['queued', 'running'], true) ? 'Aufnahme bereits eingereiht.' : 'Fehlendes Bild neu aufnehmen'))) ?></button>
                </form>
                <?php else: ?>
                <?php if ($kind === 'technical' && $cause === 'http-status' && $row['run_http_status'] !== null): ?>
                <p><?= $escape($t('HTTP {status}', ['status' => $row['run_http_status']])) ?></p>
                <?php endif; ?>
                <?php if ($problem['message'] !== null && trim($problem['message']) !== ''): ?>
                <details class="studio-error-log" data-error-log>
                  <summary><?= $escape($t('Fehlerdetails anzeigen')) ?></summary>
                  <pre><?= $escape($causeLabels[$problem['message']] ?? $t($problem['message'])) ?></pre>
                </details>
                <?php else: ?><p><?= $escape($t('Keine Fehlermeldung aufgezeichnet.')) ?></p><?php endif; ?>
                <?php $historyAnchor = $kind === 'technical' ? '#studio-observation-history-title' : '#studio-job-history-title'; ?>
                <a href="<?= $escape($detailPath.$historyAnchor) ?>"><?= $escape($t('Verlauf öffnen')) ?></a>
                <?php endif; ?>
              </li>
              <?php endforeach; ?>
            </ul>
            <?php if ($cause !== \App\Value\FindingProblemCause::MISSING_IMAGE->value && $row['recovery_allowed']): ?>
            <a href="<?= $escape($detailPath.'#studio-technical-actions-title') ?>"><?= $escape($t('Technische Aktionen')) ?></a>
            <?php endif; ?>
          </details>
          <?php endforeach; ?>
        </details>
        <?php endforeach; ?>
        <nav class="studio-list-pages" aria-label="<?= $escape($t('Ergebnisseiten')) ?>"><span><?= $escape($t('Seite {page} von {pages}', ['page' => $formatNumber($problems['page']), 'pages' => $formatNumber($problems['pages'])])) ?></span>
          <?php if ($problems['page'] > 1): ?><a class="lbb-btn lbb-btn--small" href="<?= $escape($pageUrl($problems['page'] - 1)) ?>" data-page="previous"><?= $escape($t('Zurück')) ?></a><?php endif; ?>
          <?php if ($problems['page'] < $problems['pages']): ?><a class="lbb-btn lbb-btn--small" href="<?= $escape($pageUrl($problems['page'] + 1)) ?>" data-page="next"><?= $escape($t('Weiter')) ?></a><?php endif; ?>
        </nav>
      </section>
    </main>
<?php
$pageContent = ob_get_clean();
require __DIR__.'/layout.php';
