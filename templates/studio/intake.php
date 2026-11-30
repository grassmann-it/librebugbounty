<?php
/** @var string $defaultPayload */
/** @var string $csrfToken */
/** @var string $pasteSubmitCsrfToken */
/** @var bool $pasteSubmitEnabled */
/** @var callable $escape */

$pageTitle = $t('URL erfassen').' · '.\App\AppInfo::NAME.' '.\App\AppInfo::RELEASE_NAME;
$activeWorkspace = 'intake';
$shellClass = 'studio-intake-shell';
ob_start();
?>
<link rel="stylesheet" href="/css/studio-intake.css?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/css/studio-intake.css'), 0, 16) ?>">
<script src="/js/i18n.js?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/js/i18n.js'), 0, 16) ?>" defer></script>
<script src="/js/intake.js?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/js/intake.js'), 0, 16) ?>" defer></script>
<script src="/js/intake-help.js?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/js/intake-help.js'), 0, 16) ?>" defer></script>
<?php
$pageHead = ob_get_clean();
ob_start();
?>
    <main id="main" tabindex="-1" class="intake-workspace" data-intake data-intake-paste-submit="<?= $pasteSubmitEnabled ? '1' : '0' ?>"
      data-intake-url-max-length="<?= \App\Service\ValidationService::MAX_URL_LENGTH ?>"
      data-intake-hostname-pattern="<?= $escape(\App\Service\ValidationService::HOSTNAME_PATTERN) ?>"
      data-intake-idn="<?= function_exists('idn_to_ascii') ? '1' : '0' ?>"
      data-intake-create-url="/api/findings" data-intake-status-url="/api/findings/status" data-intake-activity-url="/api/intake/activity" data-intake-storage-key="librebugbounty.intake.v1">
      <header class="lbb-pagehead intake-head">
        <div class="studio-intake-title-row">
          <h1 id="studio-intake-title"><?= $escape($t('URL erfassen')) ?></h1>
          <a class="lbb-btn lbb-btn--small lbb-btn--ghost" href="/intake/help" data-intake-help-open aria-haspopup="dialog" aria-label="<?= $escape($t('Hilfe zu URL und Kennzeichen')) ?>" title="<?= $escape($t('Hilfe zu URL und Kennzeichen')) ?>">?</a>
        </div>
        <div class="intake-shortcuts" data-intake-shortcuts hidden>
          <span class="intake-key-hint" aria-hidden="true"><kbd>↵</kbd> <?= $escape($t('zum Erfassen')) ?></span>
          <span aria-hidden="true">·</span>
          <label class="intake-check">
            <input type="checkbox" data-intake-paste-preference data-csrf="<?= $escape($pasteSubmitCsrfToken) ?>" autocomplete="off" aria-describedby="studio-intake-preference-status"<?= $pasteSubmitEnabled ? ' checked' : '' ?>>
            <?= $escape($t('Bei Strg+V absenden')) ?>
          </label>
        </div>
      </header>

      <section class="intake-composer" aria-labelledby="studio-intake-title">
        <?php if ($message !== null && $message !== ''): ?><p class="intake-notice" role="status"><?= $escape($message) ?></p><?php endif; ?>
        <?php if ($error !== null && $error !== ''): ?><p class="intake-notice" role="alert"><?= $escape($error) ?></p><?php endif; ?>

        <form method="post" action="/findings" id="intake-form" class="studio-form" data-intake-configuration-token="<?= $escape($configurationCsrfToken) ?>">
          <input type="hidden" name="_token" value="<?= $escape($csrfToken) ?>">
          <div class="intake-notice" data-intake-configuration hidden>
            <span><?= $escape($t('Angaben am gespeicherten Fall bearbeiten')) ?></span>
            <a data-intake-configuration-link><?= $escape($t('Fall öffnen')) ?></a>
            <button class="lbb-btn lbb-btn--small" type="button" data-intake-configuration-cancel><?= $escape($t('Abbrechen')) ?></button>
          </div>
          <div class="studio-url-row intake-form-row">
            <div class="intake-url-field">
              <label class="lbb-visually-hidden" for="studio-url">URL</label>
              <button class="intake-url-clip" type="button" data-intake-clipboard hidden aria-label="<?= $escape($t('Aus Zwischenablage einfügen')) ?>" title="<?= $escape($t('Aus Zwischenablage einfügen')) ?>">
                <svg width="20" height="20" viewBox="0 0 16 16" fill="none" aria-hidden="true"><path d="M6 3H4a1 1 0 0 0-1 1v9a1 1 0 0 0 1 1h8a1 1 0 0 0 1-1V4a1 1 0 0 0-1-1h-2m-4-1h4v3H6zm0 7h4m-4 2h4" stroke="currentColor" stroke-width="1.4" stroke-linecap="round" stroke-linejoin="round"/></svg>
              </button>
              <svg class="intake-url-icon" width="20" height="20" viewBox="0 0 20 20" fill="none" aria-hidden="true"><path d="m8 12 4-4m-5 6-1 1a3.5 3.5 0 0 1-5-5l4-4a3.5 3.5 0 0 1 5 0m0 8a3.5 3.5 0 0 0 5 0l4-4a3.5 3.5 0 0 0-5-5l-1 1" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"/></svg>
              <input id="studio-url" name="url" type="url" inputmode="url" autocomplete="url" autocapitalize="off" spellcheck="false" placeholder="https://example.com/" aria-describedby="studio-intake-url-status" required autofocus>
            </div>
            <button class="lbb-btn lbb-btn--primary" type="submit">
              <span data-intake-submit-label><?= $escape($t('Hinzufügen')) ?></span>
              <svg width="16" height="16" viewBox="0 0 16 16" fill="none" aria-hidden="true"><path d="M3 8h10m-4-4 4 4-4 4" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/></svg>
            </button>
          </div>
          <div id="studio-intake-url-status" class="intake-field-status" role="status" aria-live="polite" aria-atomic="true"></div>
          <div id="studio-intake-preference-status" class="intake-field-status" data-tone="error" role="status" aria-live="polite"></div>

          <details class="intake-options">
            <summary>
              <span class="studio-details-label" data-intake-single-options><?= $escape($t('Details hinzufügen')) ?></span>
              <span class="studio-details-label" data-intake-batch-options hidden><?= $escape($t('Optionen für alle URLs')) ?></span>
              <span class="studio-payload-preview"><?= $escape($t('Kennzeichen')) ?> <span data-intake-payload-label><?= $escape($defaultPayload) ?></span></span>
            </summary>
            <div class="intake-options-fields">
              <label for="studio-declared-type"><?= $escape($t('Vermutete Fundart')) ?> <span class="studio-optional"><?= $escape($t('Optional')) ?></span>
                <select id="studio-declared-type" name="declaredType">
                  <?php foreach (['unclassified' => 'Automatisch aus Belegen', 'reflected_xss' => 'XSS', 'information_disclosure' => 'Information Disclosure', 'error_disclosure' => 'Fehlermeldung offengelegt', 'stack_trace' => 'Stacktrace', 'sql_injection' => 'SQLi-Verdacht', 'local_file_inclusion' => 'LFI-Verdacht', 'remote_file_inclusion' => 'RFI-Verdacht', 'other' => 'Andere'] as $kind => $label): ?>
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
        <noscript><p class="intake-notice"><?= $escape($t('JavaScript ist deaktiviert. Hinzufügen speichert den Fall und öffnet seine Detailseite.')) ?></p></noscript>
      </section>

      <section class="intake-results" data-intake-activity aria-label="<?= $escape($t('Erfassungsfortschritt')) ?>">
        <div class="intake-metrics">
          <div class="intake-metric intake-session">
            <div class="intake-metric-heading">
              <h2 id="intake-session-title" tabindex="-1"><?= $escape($t('Heute selbst erfasst')) ?></h2>
              <button type="button" class="lbb-btn lbb-btn--small lbb-btn--ghost" data-intake-session-end aria-label="<?= $escape($t('Session beenden')) ?>" aria-describedby="intake-session-meta" hidden><?= $escape($t('Beenden')) ?></button>
              <div class="intake-session-end-confirmation" data-intake-session-end-confirmation hidden>
                <button type="button" class="lbb-btn lbb-btn--small lbb-btn--danger" data-intake-session-confirm-end aria-describedby="intake-session-meta"><?= $escape($t('Wirklich beenden?')) ?></button>
                <button type="button" class="lbb-btn lbb-btn--small lbb-btn--ghost" data-intake-session-cancel-end><?= $escape($t('Abbrechen')) ?></button>
              </div>
            </div>
            <div class="intake-session-current">
              <p class="intake-metric-main" data-intake-session-count><strong>—</strong> <span data-intake-case-label><?= $escape($t('intake.cases')) ?></span></p>
              <p class="intake-metric-detail" id="intake-session-meta" data-intake-session-meta hidden></p>
            </div>
            <p class="intake-metric-detail" data-intake-session-loading><?= $escape($t('Sessiondaten werden geladen …')) ?></p>
            <div class="intake-session-summary intake-metric-detail" data-intake-session-summary hidden>
              <p id="intake-previous-session" data-intake-session-summary-text></p>
              <button type="button" class="lbb-btn lbb-btn--small lbb-btn--ghost" data-intake-session-resume aria-describedby="intake-previous-session"></button>
            </div>
          </div>
          <div class="intake-metric intake-milestones">
            <h2><?= $escape($t('Etappe & Stretch-Ziel')) ?></h2>
            <div class="intake-milestone-track">
              <progress data-intake-milestone max="10" aria-label="<?= $escape($t('Erfassungsfortschritt')) ?>" aria-describedby="intake-milestone-label"></progress>
            </div>
            <p class="intake-metric-detail" id="intake-milestone-label" data-intake-milestone-label><?= $escape($t('Etappe {next} · Stretch {stretch}', ['next' => 10, 'stretch' => 25])) ?></p>
          </div>
          <div class="intake-metric intake-pace">
            <div class="intake-metric-heading">
              <h2><?= $escape($t('Tempo')) ?></h2>
              <div class="intake-pace-settings">
                <button type="button" class="lbb-btn lbb-btn--small lbb-btn--ghost intake-pace-toggle" id="intake-pace-toggle" data-intake-pace-toggle aria-haspopup="menu" aria-expanded="false" aria-controls="intake-pace-menu" aria-label="<?= $escape($t('Tempo-Einstellungen')) ?>" title="<?= $escape($t('Tempo-Einstellungen')) ?>" disabled>
                  <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m9.1 4.4.6-2.4h4.6l.6 2.4 1.5.9 2.4-.7 2.3 4-1.8 1.7v1.8l1.8 1.7-2.3 4-2.4-.7-1.5.9-.6 2.4H9.7L9.1 18l-1.5-.9-2.4.7-2.3-4 1.8-1.7v-1.8L2.9 8.6l2.3-4 2.4.7z" transform="translate(0 .8)"/><circle cx="12" cy="12" r="3"/></svg>
                </button>
                <div class="intake-pace-menu" id="intake-pace-menu" data-intake-pace-menu role="menu" aria-labelledby="intake-pace-toggle" hidden>
                  <div role="group" aria-labelledby="intake-pace-period-label">
                    <div id="intake-pace-period-label" class="intake-pace-menu-label"><?= $escape($t('Bezug')) ?></div>
                    <button type="button" role="menuitemradio" aria-checked="true" tabindex="-1" data-intake-period="session"><?= $escape($t('Session')) ?></button>
                    <button type="button" role="menuitemradio" aria-checked="false" tabindex="-1" data-intake-period="today" title="<?= $escape($t('Tag ab 00:00 Europe/Berlin')) ?>"><?= $escape($t('Heute (inkl. Importe)')) ?></button>
                  </div>
                  <div role="group" aria-labelledby="intake-pace-window-label">
                    <div id="intake-pace-window-label" class="intake-pace-menu-label"><?= $escape($t('intake.pace_window')) ?></div>
                    <?php foreach ([15, 30, 60] as $minutes): ?>
                      <button type="button" role="menuitemradio" aria-checked="<?= $minutes === 15 ? 'true' : 'false' ?>" tabindex="-1" data-intake-minutes="<?= $minutes ?>"><?= $escape($t('{minutes} Min', ['minutes' => $minutes])) ?></button>
                    <?php endforeach; ?>
                  </div>
                </div>
              </div>
            </div>
            <p class="intake-metric-main"><strong data-intake-pace-count>—</strong> <span data-intake-pace-window></span></p>
            <p class="intake-metric-detail intake-pace-values"><span data-intake-stat-pace></span><span data-intake-stat-average hidden></span></p>
          </div>
        </div>
        <p class="intake-notice" data-intake-activity-notice role="status"></p>
        <p class="intake-notice" data-intake-session-action-notice role="status"></p>
        <span class="lbb-visually-hidden" data-intake-milestone-notice role="status"></span>
      </section>

      <section id="intake-history" class="intake-history" aria-labelledby="studio-history-title" tabindex="-1">
        <div class="intake-history-heading">
          <div class="intake-history-caption">
            <h2 id="studio-history-title" data-intake-history-title><?= $escape($t('Verlauf')) ?></h2>
            <span class="intake-history-number" data-intake-count hidden></span>
          </div>
          <div class="intake-history-controls" data-intake-history-actions hidden>
            <label class="intake-check"><input type="checkbox" data-intake-errors-only> <span data-intake-errors-label><?= $escape($t('Nur Fehler')) ?></span></label>
            <label class="intake-check" data-intake-history-filter hidden><input type="checkbox" data-intake-session-only checked> <?= $escape($t('Nur aktuelle Session')) ?></label>
            <button type="button" class="lbb-btn lbb-btn--small" data-intake-refresh><?= $escape($t('Aktualisieren')) ?></button>
          </div>
        </div>
        <p class="intake-notice" data-intake-outbox role="status" aria-live="polite" aria-atomic="true"></p>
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
          <span><?= $escape($t('Neue gespeicherte Fälle erscheinen hier.')) ?></span>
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
