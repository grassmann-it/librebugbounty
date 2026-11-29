<?php
/** @var string $defaultPayload */
/** @var string $csrfToken */
/** @var callable $escape */

$pageTitle = $t('Eingang').' · '.\App\AppInfo::NAME.' '.\App\AppInfo::RELEASE_NAME;
$activeWorkspace = 'intake';
$shellClass = 'studio-intake-shell';
ob_start();
?>
<link rel="stylesheet" href="/css/studio-intake.css?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/css/studio-intake.css'), 0, 16) ?>">
<script src="/js/i18n.js" defer></script>
<script src="/js/intake.js?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/js/intake.js'), 0, 16) ?>" defer></script>
<script src="/js/intake-help.js?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/js/intake-help.js'), 0, 16) ?>" defer></script>
<?php
$pageHead = ob_get_clean();
ob_start();
?>
    <main class="intake-workspace" data-intake data-intake-paste-submit="<?= isset($pasteSubmitEnabled) && $pasteSubmitEnabled ? '1' : '0' ?>" data-intake-create-url="/api/findings" data-intake-status-url="/api/findings/status" data-intake-activity-url="/api/intake/activity" data-intake-storage-key="librebugbounty.intake.v1">
      <header class="lbb-pagehead">
        <div class="studio-intake-title-row">
          <h1 id="studio-intake-title"><?= $escape($t('URL erfassen')) ?></h1>
          <a class="lbb-btn lbb-btn--small lbb-btn--ghost" href="/intake/help" data-intake-help-open aria-haspopup="dialog" aria-label="<?= $escape($t('Hilfe zu URL und Kennzeichen')) ?>" title="<?= $escape($t('Hilfe zu URL und Kennzeichen')) ?>">?</a>
        </div>
      </header>

      <section class="intake-results" data-intake-activity hidden aria-label="<?= $escape($t('Erfassungsergebnisse')) ?>">
        <div class="intake-results-bar">
          <ul class="intake-outcomes">
            <li><a href="#intake-history" data-intake-results-all><?= $escape($t('{count} erfasst', ['count' => 0])) ?></a></li>
            <li><a href="/review?images=ready" data-intake-results-review title="<?= $escape($t('Review-Warteschlange mit Bild')) ?>"><?= $escape($t('Prüfen')) ?></a></li>
            <li><a href="#intake-history" data-intake-results-errors><?= $escape($t('{count} fehlgeschlagen', ['count' => 0])) ?></a></li>
          </ul>
          <button type="button" class="lbb-btn lbb-btn--small lbb-btn--ghost" data-intake-activity-toggle aria-expanded="false" aria-controls="intake-activity-details intake-activity-controls"><?= $escape($t('Session und Tempo')) ?></button>
        </div>
        <div id="intake-activity-details" hidden>
          <div class="intake-session-controls" id="intake-activity-controls">
            <label><span class="lbb-visually-hidden"><?= $escape($t('Zeitraum für Fortschritt')) ?></span><select data-intake-period>
              <option value="session"><?= $escape($t('Aktuelle Session')) ?></option>
              <option value="today"><?= $escape($t('Heute')) ?></option>
              <option value="window"><?= $escape($t('Letztes Zeitfenster')) ?></option>
            </select></label>
            <label><span class="lbb-visually-hidden"><?= $escape($t('Zeitfenster für Tempovergleich')) ?></span><select data-intake-minutes>
              <?php foreach ([5, 10, 15, 30, 60, 120] as $minutes): ?><option value="<?= $minutes ?>"<?= $minutes === 15 ? ' selected' : '' ?>><?= $escape($t('{minutes} Min', ['minutes' => $minutes])) ?></option><?php endforeach; ?>
            </select></label>
            <button type="button" class="lbb-btn lbb-btn--small" data-intake-session-end hidden><?= $escape($t('Session beenden')) ?></button>
          </div>
          <p class="intake-session-meta">
            <strong data-intake-stat-count>0</strong> <?= $escape($t('neu erfasst')) ?> · <span data-intake-stat-time></span> · <span data-intake-milestone-label></span>
          </p>
          <p class="intake-session-meta"><span data-intake-stat-pace></span> · <span data-intake-stat-average></span></p>
          <p class="intake-session-meta" data-intake-activity-context></p>
          <div class="intake-session-controls" data-intake-session-summary hidden><p data-intake-session-summary-text></p><button type="button" class="lbb-btn lbb-btn--small" data-intake-session-resume><?= $escape($t('Vorige Session fortsetzen')) ?></button></div>
        </div>
        <p class="intake-notice" data-intake-activity-notice role="status"></p>
        <span class="lbb-visually-hidden" data-intake-milestone-notice role="status"></span>
      </section>

      <section class="intake-composer" aria-labelledby="studio-intake-title">
        <?php if ($message !== null && $message !== ''): ?><p class="intake-notice" role="status"><?= $escape($message) ?></p><?php endif; ?>
        <?php if ($error !== null && $error !== ''): ?><p class="intake-notice" role="alert"><?= $escape($error) ?></p><?php endif; ?>

        <form method="post" action="/findings" id="intake-form" class="studio-form">
          <input type="hidden" name="_token" value="<?= $escape($csrfToken) ?>">
          <div class="studio-url-row intake-form-row">
            <label class="intake-url-field" for="studio-url">
              <span class="lbb-visually-hidden">URL</span>
              <input id="studio-url" name="url" type="url" inputmode="url" autocomplete="url" autocapitalize="off" spellcheck="false" placeholder="https://example.com/" aria-describedby="studio-intake-save-hint" required autofocus>
            </label>
            <button class="lbb-btn lbb-btn--primary" type="submit">
              <?= $escape($t('Erfassen')) ?>
            </button>
          </div>
          <p class="studio-intake-save-hint" id="studio-intake-save-hint"><?= $escape($t('Der Fall wird sofort gespeichert. Das Bild folgt im Hintergrund.')) ?> <span data-intake-batch-hint hidden><?= $escape($t('Mehrere URLs auf einmal einfügen, eine pro Zeile.')) ?></span></p>

          <details class="intake-options">
            <summary>
              <span class="studio-details-label" data-intake-single-options><?= $escape($t('Details hinzufügen')) ?></span>
              <span class="studio-details-label" data-intake-batch-options hidden><?= $escape($t('Optionen für alle URLs')) ?></span>
              <span class="studio-payload-preview"><?= $escape($t('Kennzeichen')) ?> <span data-intake-payload-label><?= $escape($defaultPayload) ?></span></span>
            </summary>
            <div class="intake-options-fields">
              <label for="studio-declared-type"><?= $escape($t('Vermutete Fundart')) ?> <span class="studio-optional"><?= $escape($t('Optional')) ?></span>
                <select id="studio-declared-type" name="declaredType">
                  <?php foreach (['unclassified' => 'Automatisch aus Belegen', 'reflected_xss' => 'XSS', 'information_disclosure' => 'Information Disclosure', 'sql_injection' => 'SQLi-Verdacht', 'local_file_inclusion' => 'LFI-Verdacht', 'remote_file_inclusion' => 'RFI-Verdacht', 'other' => 'Andere'] as $kind => $label): ?>
                    <option value="<?= $escape($kind) ?>"><?= $escape($t($label)) ?></option>
                  <?php endforeach; ?>
                </select>
                <span class="studio-marker-hint"><?= $escape($t('Die Auswahl bestätigt keinen Fund. XSS benötigt einen zugeordneten Worker-Beleg.')) ?></span>
              </label>
              <div class="studio-marker-field">
                <label for="studio-payload"><?= $escape($t('Kennzeichen')) ?> <span class="studio-optional"><?= $escape($t('Optional')) ?></span></label>
                <input id="studio-payload" name="payload" value="<?= $escape($defaultPayload) ?>" placeholder="<?= $escape($defaultPayload) ?>" spellcheck="false" aria-describedby="studio-marker-hint">
                <p id="studio-marker-hint" class="studio-marker-hint"><?= $escape($t('Erwarteter Dialogtext beim Nachtesten; ergänzt keinen Payload in der URL und bestätigt keinen Fund.')) ?></p>
              </div>
              <label for="studio-notes"><?= $escape($t('Notiz')) ?> <span class="studio-optional"><?= $escape($t('Optional')) ?></span>
                <textarea id="studio-notes" name="annotate" placeholder="<?= $escape($t('Eine Notiz für diesen Fall')) ?>" rows="2"></textarea>
              </label>
            </div>
          </details>

          <section class="studio-intake-batch" data-intake-batch hidden aria-labelledby="studio-intake-batch-title">
            <h2 id="studio-intake-batch-title" tabindex="-1"><?= $escape($t('URL-Prüfliste')) ?></h2>
            <div class="studio-intake-batch-actions">
              <button class="lbb-btn lbb-btn--primary" type="button" data-intake-batch-submit><?= $escape($t('Alle hinzufügen')) ?></button>
              <button class="lbb-btn lbb-btn--small" type="button" data-intake-batch-clear><?= $escape($t('Liste leeren')) ?></button>
              <button class="lbb-btn lbb-btn--small" type="button" data-intake-batch-cancel hidden><?= $escape($t('Sammelerfassung abbrechen')) ?></button>
            </div>
            <ol data-intake-batch-list></ol>
          </section>
        </form>

        <p class="intake-notice" data-intake-batch-status role="status" aria-live="polite" aria-atomic="true"></p>
        <p id="intake-notice" class="intake-notice" role="status" aria-live="polite"></p>
        <noscript><p class="intake-notice"><?= $escape($t('JavaScript ist deaktiviert. Erfassen speichert den Fall und öffnet seine Detailseite.')) ?></p></noscript>
      </section>

      <section id="intake-history" class="intake-history" aria-labelledby="studio-history-title" tabindex="-1">
        <div class="intake-history-heading">
          <h2 id="studio-history-title" data-intake-count><?= $escape($t('Letzte {count}', ['count' => 0])) ?></h2>
          <div class="intake-history-controls" data-intake-history-actions hidden>
            <label class="intake-check"><input type="checkbox" data-intake-errors-only> <?= $escape($t('Nur Fehler')) ?></label>
            <label class="intake-check" data-intake-history-filter hidden><input type="checkbox" data-intake-session-only checked> <?= $escape($t('Nur aktuelle Session')) ?></label>
            <button type="button" class="lbb-btn lbb-btn--small" data-intake-refresh><?= $escape($t('Aktualisieren')) ?></button>
          </div>
        </div>
        <p id="intake-storage-notice" class="intake-notice" role="status"></p>
        <p id="intake-status-notice" class="intake-notice" role="status"></p>
        <div class="intake-table-wrap" data-intake-table hidden>
          <table class="intake-table" aria-labelledby="studio-history-title" tabindex="-1">
            <thead>
              <tr>
                <th scope="col"><?= $escape($t('Fall')) ?></th>
                <th scope="col" class="intake-save-column"><?= $escape($t('Gespeichert')) ?></th>
                <th scope="col"><span class="intake-desktop-status"><?= $escape($t('Bild')) ?></span><span class="intake-phone-status"><?= $escape($t('Status')) ?></span></th>
                <th scope="col" class="intake-machine"><?= $escape($t('Maschine')) ?></th>
                <th scope="col" class="intake-time"><?= $escape($t('Zeit')) ?></th>
                <th scope="col" class="intake-row-action"><span class="lbb-visually-hidden"><?= $escape($t('Details')) ?></span></th>
              </tr>
            </thead>
            <tbody id="intake-history-list"></tbody>
          </table>
        </div>
        <div class="lbb-empty" data-intake-empty>
          <p><?= $escape($t('Bereit für die erste URL')) ?></p>
          <span><?= $escape($t('Einfügen, Enter. Dein Verlauf erscheint hier.')) ?></span>
        </div>
        <p class="intake-history-hint" data-intake-history-hint><?= $escape($t('Die letzten 50 Eingaben bleiben in diesem Tab erhalten.')) ?></p>
        <div id="intake-toasts" class="studio-toasts" role="status" aria-live="polite"></div>
      </section>
    </main>

    <dialog id="studio-intake-help" class="studio-utility-dialog studio-intake-help" aria-labelledby="studio-intake-help-title">
      <header class="studio-utility-dialog-header">
        <h2 id="studio-intake-help-title"><?= $escape($t('URL erfassen – so funktioniert’s')) ?></h2>
        <button type="button" data-intake-help-close autofocus><?= $escape($t('Schließen')) ?></button>
      </header>
      <div class="studio-utility-dialog-body"><?php require __DIR__.'/intake-help-content.php'; ?></div>
    </dialog>
<?php
$pageContent = ob_get_clean();
require __DIR__.'/layout.php';
