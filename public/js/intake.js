(() => {
  'use strict';

  function createIntakeClassifier({ maxUrlLength, hostnamePattern, allowIdn }) {
    const absoluteScheme = /^[a-z][a-z0-9+.-]*:\/\//i;
    const httpScheme = /^https?:\/\//i;
    const whitespace = /[\p{White_Space}\uFEFF]/u;
    const ipv4 = /^(?:(?:0|[1-9][0-9]{0,2})\.){3}(?:0|[1-9][0-9]{0,2})$/;
    const trimAscii = (value) => value.replace(/^[ \t\r\n]+|[ \t\r\n]+$/g, '');

    function inspectUrl(value, source) {
      const trimmed = value.trim();
      const explicit = absoluteScheme.test(trimmed);
      let url = explicit ? trimmed : 'https://' + trimmed.replace(/^\/\//, '');
      // A decoded payload copied from a report (e.g. "<img src=0 onerror=…>") keeps literal spaces after the host.
      // Encode them like the browser does; this is the only rewrite that still counts as the typed URL.
      const afterAuthority = explicit ? /^https?:\/\/[^/?#]*/i.exec(url)?.[0].length : undefined;
      // Several URLs on one line stay as typed so the user can split them.
      if (afterAuthority && afterAuthority < url.length
        && !url.slice(afterAuthority).split(/\s+/).slice(1).join(' ').split(/[\s,;]+/).map((token) => token.replace(/^[^\p{L}\p{N}/]+|[^\p{L}\p{N}/]+$/gu, ''))
        .some((token) => token && (token.includes('//') || inspectUrl(token, 'separator')))) {
        url = url.slice(0, afterAuthority) + url.slice(afterAuthority).replace(/ /g, '%20');
      }
      // Checklist rows show the encoded URL for approval instead of rewriting an edited row silently.
      const spacesEncoded = source !== 'batch-release' && explicit && trimmed === value && url === value.replace(/ /g, '%20') && url !== value;
      // Backslashes in the query or fragment are payload characters (e.g. \x27); before them the browser would read "\" as "/".
      const beforeQuery = url.split(/[?#]/, 1)[0];
      if (!httpScheme.test(url) || /[\x00-\x1f\x7f]/.test(url) || /\\/.test(beforeQuery) || Array.from(url).length > maxUrlLength) return null;
      // Keep pasted lines editable, then apply the strict URL rules before submission.
      if (url.includes(' ') && ['form', 'field-paste', 'background-paste', 'batch-release', 'retry'].includes(source)) return null;
      const authority = url.replace(absoluteScheme, '').split(/[/?#]/, 1)[0];
      const address = /^([^:@%]+)(?::([0-9]{1,5}))?$/.exec(authority);
      if (!address || Number(address[2]) === 0 || Number(address[2]) > 65535) return null;

      const host = address[1];
      const plainHost = host.replace(/\.$/, '');
      if (plainHost.startsWith('.') || plainHost.endsWith('.')) return null;
      const idn = /[^\x00-\x7f]/.test(host);
      // Reject IDNA labels that may resolve differently under the domain policy.
      if (idn && ((!allowIdn && source === 'batch-release') || /[\u00df\u03c2\u200c\u200d]/u.test(host.normalize('NFKC')))) return null;
      try {
        const parsed = new URL(url);
        const asciiHost = idn ? new URL('https://' + plainHost).hostname : plainHost;
        if (!hostnamePattern.test(asciiHost)) return null;
        if (/^[0-9.]+$/.test(plainHost) || ipv4.test(parsed.hostname)) {
          if (!ipv4.test(plainHost) || plainHost.split('.').some((part) => Number(part) > 255)) return null;
        }
        return { url, unchanged: url === value || spacesEncoded, immediate: explicit
          && host === plainHost && !idn && !whitespace.test(spacesEncoded ? url : value) };
      } catch (_) {
        return null;
      }
    }

    return function classifyIntakeText(text, source) {
      // Live field paste preserves whole lines, including spaces and tabs inside a line.
      const multiline = ['field-paste', 'field-paste-review', 'clipboard-fallback', 'clipboard-button', 'drop'].includes(source);
      const values = (multiline ? text.split(/\r\n?|\n/) : [text]).map(trimAscii).filter((value) => value.trim());
      const inspected = values.map((value) => inspectUrl(value, source));
      const autoPaste = ['field-paste', 'background-paste', 'clipboard-button'].includes(source);
      // A row that needs review holds the entire paste for approval.
      const immediate = (autoPaste || (source === 'retry' && values[0] === text))
        && inspected.every((item) => item?.unchanged && item.immediate);
      // Add and checklist approval act on a value already visible to the user.
      const approved = source === 'form' || source === 'batch-release';
      const result = { submit: [], review: [], reject: [] };
      values.forEach((value, index) => {
        const item = inspected[index];
        const target = !item ? result.reject : (immediate || (approved && item.unchanged)) ? result.submit : result.review;
        target.push({ value, url: item?.url, index });
      });
      return result;
    };
  }

  if (typeof module === 'object' && module.exports) {
    module.exports = { createIntakeClassifier };
    return;
  }

  const i18n = window.LibreBugBountyI18n || { t: (key, parameters = {}) => String(key).replace(/\{([^}]+)\}/g, (match, name) => parameters[name] ?? match), dateTime: (value) => value };
  const t = i18n.t;

  if (typeof fetch !== 'function') return;
  document.querySelectorAll('[data-intake]').forEach(mountIntake);

  function mountIntake(root) {
    const form = root.querySelector('#intake-form');
    if (!form) return;
    const urlInput = form.elements.namedItem('url');
    const payloadInput = form.elements.namedItem('payload');
    const notesInput = form.elements.namedItem('annotate');
    const declaredTypeInput = form.elements.namedItem('declaredType');
    const submitButton = form.querySelector('button[type="submit"]');
    const submitLabel = submitButton.querySelector('[data-intake-submit-label]');
    const configurationBanner = form.querySelector('[data-intake-configuration]');
    const configurationLink = form.querySelector('[data-intake-configuration-link]');
    const clipboardButton = form.querySelector('[data-intake-clipboard]');
    const pastePreference = root.querySelector('[data-intake-paste-preference]');
    const urlField = urlInput?.closest('.intake-url-field');
    const urlStatus = form.querySelector('#studio-intake-url-status');
    const preferenceStatus = form.querySelector('#studio-intake-preference-status');
    const list = root.querySelector('#intake-history-list');
    const notice = root.querySelector('#intake-notice');
    const statusNotice = root.querySelector('#intake-status-notice');
    const storageNotice = root.querySelector('#intake-storage-notice');
    const history = root.querySelector('#intake-history');
    const toasts = root.querySelector('#intake-toasts');
    if (![urlInput, payloadInput, notesInput, submitButton, clipboardButton, pastePreference, urlField, urlStatus, preferenceStatus,
      list, notice, statusNotice, storageNotice, history, toasts].every(Boolean)) return;
    const batchPanel = form.querySelector('[data-intake-batch]');
    const batchTitle = batchPanel.querySelector('h2');
    const batchList = batchPanel.querySelector('[data-intake-batch-list]');
    const batchSubmit = batchPanel.querySelector('[data-intake-batch-submit]');
    const batchClear = batchPanel.querySelector('[data-intake-batch-clear]');
    const batchCancel = batchPanel.querySelector('[data-intake-batch-cancel]');
    const batchStatus = root.querySelector('[data-intake-batch-status]');
    const batchOptions = form.querySelector('[data-intake-batch-options]');
    const singleOptions = form.querySelector('[data-intake-single-options]');
    const options = form.querySelector('details.intake-options');
    const batchViews = new WeakMap();
    const classifyIntakeText = createIntakeClassifier({
      maxUrlLength: Number(root.dataset.intakeUrlMaxLength),
      hostnamePattern: new RegExp(root.dataset.intakeHostnamePattern, 'i'),
      allowIdn: root.dataset.intakeIdn === '1',
    });
    const countLabel = root.querySelector('[data-intake-count]');
    const historyTitle = root.querySelector('[data-intake-history-title]');
    const payloadLabel = root.querySelector('[data-intake-payload-label]');
    const storageKey = root.dataset.intakeStorageKey || 'librebugbounty.intake.v1';
    const createEndpoint = root.dataset.intakeCreateUrl || '/api/findings';
    const batchEndpoint = root.dataset.intakeBatchUrl || createEndpoint.replace(/\/$/, '') + '/batch';
    let batchSupported = true;
    const statusEndpoint = root.dataset.intakeStatusUrl || '/api/findings/status';
    const activityEndpoint = root.dataset.intakeActivityUrl || '/api/intake/activity';
    const activity = root.querySelector('[data-intake-activity]');
    const paceToggle = root.querySelector('[data-intake-pace-toggle]');
    const paceMenu = root.querySelector('[data-intake-pace-menu]');
    const paceOptions = [...paceMenu.querySelectorAll('[role="menuitemradio"]')];
    const errorsOnly = root.querySelector('[data-intake-errors-only]');
    const errorsLabel = root.querySelector('[data-intake-errors-label]');
    const refreshButton = root.querySelector('[data-intake-refresh]');
    const table = root.querySelector('[data-intake-table]');
    const emptyState = root.querySelector('[data-intake-empty]');
    const renderedRows = new Map();
    const sessionOnly = root.querySelector('[data-intake-session-only]');
    const activityNotice = root.querySelector('[data-intake-activity-notice]');
    const sessionActionNotice = root.querySelector('[data-intake-session-action-notice]');
    const previousSession = root.querySelector('[data-intake-session-summary]');
    const endSessionButton = root.querySelector('[data-intake-session-end]');
    const endSessionConfirmation = root.querySelector('[data-intake-session-end-confirmation]');
    const confirmEndSessionButton = root.querySelector('[data-intake-session-confirm-end]');
    const cancelEndSessionButton = root.querySelector('[data-intake-session-cancel-end]');
    const resumeSessionButton = root.querySelector('[data-intake-session-resume]');
    const preferencesKey = 'librebugbounty.intake.preferences.v1';
    const maxEntries = 50;
    const idlePollDelay = 30000;
    const uuidPattern = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;
    let entries = [];
    let saving = false;
    let clipboardRead;
    let pasteShortcut;
    let savedPastePreference = root.dataset.intakePasteSubmit === '1';
    let savingPastePreference = false;
    let batchRows = [];
    let batchRowId = 0;
    let polling = false;
    let pollTimer;
    let refreshAll = true;
    let lifecycle = 0;
    let submissionController;
    let statusController;
    let activityController;
    let pendingActivityQuery;
    let activityTimer;
    let activitySequence = 0;
    let activityActionPending = false;
    let endSessionTarget = null;
    let activitySnapshot = null;
    let activityEntries = [];
    let knownGeneration = 0;
    let knownScope = '';
    let previousMilestoneCount = null;
    let pacePeriod = 'session';
    let paceMinutes = '15';
    let statusReadSequence = 0;
    const latestStatuses = new Map();
    let channel;
    const restored = new Set();
    const text = (value) => typeof value === 'string' ? value : '';
    const findingLink = (id) => uuidPattern.test(text(id)) ? '/findings/' + encodeURIComponent(id) : null;
    const declaredType = (value) => declaredTypeInput && Array.from(declaredTypeInput.options).some((option) => option.value === value) ? value : 'unclassified';
    const draft = () => ({ url: urlInput.value, payload: payloadInput.value, defaultPayload: payloadInput.defaultValue, notes: notesInput.value, declaredType: declaredType(declaredTypeInput?.value) });
    const outboxKey = storageKey + '.outbox';
    const journalKey = outboxKey + '.pending';
    const outboxNotice = root.querySelector('[data-intake-outbox]');
    const outboxStorageError = 'Die Ausgangswarteschlange konnte im Browser nicht gespeichert werden.';
    const receiptGone = 'Der bereits gespeicherte Fall wurde inzwischen entfernt.';
    const manualReviewError = 'Bitte prüfe den Bestand. Bei erneutem Senden wird die URL auf Duplikate geprüft.';
    const legacyRetryErrors = [
      'Die Speicherung konnte nach mehreren Versuchen nicht bestätigt werden.',
      'The save could not be confirmed after several attempts.',
      'Die Speicherung wurde nicht bestätigt. Die Anfrage kann angekommen sein. Deine Eingabe bleibt erhalten; eine erneute Übernahme erfolgt nur auf deinen Klick.',
      'Die frühere Speicheranfrage wurde nicht bestätigt. Du kannst die Eingabe bewusst erneut übernehmen.',
      'Die Speicherung konnte nicht bestätigt werden. Bitte prüfe den Bestand, bevor du die Eingabe erneut sendest.',
      'Die Datenbank ist gerade belegt. Bitte versuche es in wenigen Sekunden erneut.',
    ];
    const validationStatuses = [400, 409, 422];
    const authStatuses = [401, 403];
    const authError = 'Das Formular ist abgelaufen oder ungültig. Bitte lade die Seite neu.';
    const staged = new Map();
    const batchPending = new Map();
    let cancelingBatch = false;
    const seenReceipts = new Set();
    let outbox = [];
    let outboxTimer;
    let outboxOperations = Promise.resolve();
    let draining = false;
    let recoverOutboxOnDrain = true;
    let pageActive = true;
    let formRejected = false;
    let editingId;
    let configurationEdit;
    let configurationRead;
    let savingConfiguration = false;
    let submittingEdit = false;
    const batchLimit = 25;
    const requestTimeout = 30000;
    const activityTimeout = 30000;
    const minBackoff = 2000;
    const maxBackoff = 60000;
    const maxJitter = 500;
    const leaseDuration = 2 * requestTimeout;
    // Intake receipts are retained for seven days. Leave a day of margin for automatic retries.
    const automaticRetryWindow = 6 * 24 * 60 * 60 * 1000;
    const database = openOutboxDatabase();
    const sameDraft = (snapshot) => Object.entries(draft()).every(([key, value]) => value === snapshot[key]);
    const updatePayloadLabel = () => { if (payloadLabel) payloadLabel.textContent = payloadInput.value.trim() || payloadInput.placeholder; };
    const failedSave = (entry) => ['failed', 'unconfirmed', 'manual-review'].includes(entry.saveState);
    const needsAttention = (entry) => failedSave(entry) || entry.saveState === 'deleted';
    const failedEntry = (entry) => needsAttention(entry) || entry.status?.screenshot.state === 'failed';
    const observationLabelKeys = {
      still_vulnerable: 'Nachweis (still_vulnerable)',
      fixed: 'Kein Nachweis (fixed)',
      inconclusive: 'Uneindeutig (inconclusive)',
      error: 'Fehler (error)',
      pending: 'Ausstehend (pending)',
    };
    const screenshotLabelKeys = {
      queued: 'Screenshot in Warteschlange',
      running: 'Screenshot wird erstellt',
      available: 'Screenshot verfügbar',
      failed: 'Screenshot fehlgeschlagen',
      none: 'Kein Screenshot-Auftrag gespeichert',
      discarded: 'Verworfen',
    };

    function persist() {
      updatePayloadLabel();
      try {
        sessionStorage.setItem(storageKey, JSON.stringify({ version: 1, entries, draft: draft(), batchRows, editingId, configurationEdit, errorsOnly: errorsOnly.checked }));
      } catch (_) {
        storageNotice.textContent = t('Der Sitzungsverlauf kann in diesem Browser gerade nicht gespeichert werden. Er bleibt bis zum Neuladen sichtbar.');
      }
    }

    function normalizeStatus(value, fromStorage = false) {
      if (!value || !findingLink(value.id)) return null;
      const assessment = value.assessment || {};
      const screenshot = value.screenshot || {};
      const observation = value.observation;
      const machine = value.machine;
      const screenshotState = ['queued', 'running', 'available', 'failed', 'none', 'discarded'].includes(screenshot.state) ? screenshot.state : 'none';
      const screenshotErrorKey = text(screenshot.errorKey) || (fromStorage && text(screenshot.error)
        ? 'Für diesen Screenshot-Auftrag wurde kein Bild gespeichert.' : '');
      return {
        id: value.id,
        url: text(value.url),
        discarded: value.discarded === true,
        assessment: {
          value: ['confirmed', 'fixed', 'discarded'].includes(assessment.value) ? assessment.value : null,
          reason: assessment.reason === 'duplicate' ? 'duplicate' : null,
          assessedAt: text(assessment.assessedAt),
        },
        observation: observation && findingLink(observation.id) ? {
          id: observation.id, result: text(observation.result), mode: text(observation.mode),
          observedAt: text(observation.observedAt),
          labelKey: text(observation.labelKey) || observationLabelKeys[text(observation.result)] || 'Technische Beobachtung',
          label: text(observation.label),
        } : null,
        screenshot: {
          state: screenshotState,
          labelKey: text(screenshot.labelKey) || screenshotLabelKeys[screenshotState],
          label: text(screenshot.label), requestedAt: text(screenshot.requestedAt),
          capturedAt: text(screenshot.capturedAt), errorKey: screenshotErrorKey,
          error: screenshotErrorKey ? t(screenshotErrorKey) : text(screenshot.error),
        },
        machine: machine && typeof machine.label === 'string' ? {
          label: machine.label,
          tone: ['info', 'warn', 'outline'].includes(machine.tone) ? machine.tone : 'outline',
          at: text(machine.at), source: text(machine.source),
        } : null,
        contactedAt: text(value.contactedAt),
      };
    }

    function restoreState() {
      batchRows = [];
      editingId = undefined;
      configurationEdit = undefined;
      try {
        const stored = JSON.parse(sessionStorage.getItem(storageKey) || 'null');
        if (stored && stored.version === 1 && Array.isArray(stored.entries)) {
          errorsOnly.checked = stored.errorsOnly === true;
          editingId = text(stored.draft?.url).trim() ? text(stored.editingId) || undefined : undefined;
          const savedConfiguration = stored.configurationEdit;
          if (findingLink(savedConfiguration?.id) && typeof savedConfiguration.url === 'string'
            && stored.draft?.url === savedConfiguration.url && savedConfiguration.initial) {
            configurationEdit = savedConfiguration;
          }
          if (Array.isArray(stored.batchRows)) {
            batchRows = stored.batchRows.filter((row) => typeof row?.value === 'string').map((row) => ({
              value: row.value, error: text(row.error), knownDuplicate: row.knownDuplicate === true, normalized: row.normalized === true,
            }));
          }
          restored.clear();
          entries = stored.entries.slice(0, maxEntries).filter((entry) => entry && typeof entry.localId === 'string' && typeof entry.url === 'string').map((entry) => {
            const findingId = findingLink(entry.findingId) ? entry.findingId : null;
            const saveState = ['confirmed', 'failed', 'unconfirmed'].includes(entry.saveState) ? entry.saveState : 'unconfirmed';
            const errorKey = text(entry.errorKey) || (saveState === 'failed'
              ? legacyRetryErrors.find((key) => entry.error === key || entry.error === t(key))
                || 'Die Eingabe wurde nicht gespeichert. Bitte prüfen oder die Seite neu laden.' : '');
            restored.add(entry.localId);
            return {
              localId: entry.localId, url: entry.url, notes: text(entry.notes), payload: text(entry.payload), declaredType: declaredType(entry.declaredType),
              sessionId: text(entry.sessionId) || null,
              legacy: entry.legacy === true || !Object.prototype.hasOwnProperty.call(entry, 'sessionId'),
              pendingHistoryScope: text(entry.pendingHistoryScope),
              globalHistoryScope: text(entry.globalHistoryScope),
              duplicateReceiptScope: text(entry.duplicateReceiptScope),
              submittedAt: text(entry.submittedAt), findingId, outcome: entry.outcome === 'duplicate' ? 'duplicate' : 'stored',
              saveState: saveState === 'confirmed' && !findingId ? 'unconfirmed' : saveState,
              missing: entry.missing === true, status: normalizeStatus(entry.status, true),
              attempts: Number(entry.attempts) || 0, failureStatus: entry.failureStatus,
              idempotencyKey: text(entry.idempotencyKey) || undefined,
              errorKey, errorParameters: entry.errorParameters,
              error: saveState === 'unconfirmed'
                ? t('Die frühere Speicheranfrage wurde nicht bestätigt. Du kannst die Eingabe bewusst erneut übernehmen.')
                : saveState === 'failed'
                  ? t(errorKey)
                  : '',
            };
          });
          if (stored.draft && typeof stored.draft.url === 'string') {
            urlInput.value = stored.draft.url;
            notesInput.value = text(stored.draft.notes);
            if (declaredTypeInput) declaredTypeInput.value = declaredType(stored.draft.declaredType);
            if (typeof stored.draft.payload === 'string') {
              // Follow changed settings when the saved marker was the default.
              // Legacy idle drafts have no reliable evidence of a per-case edit.
              const followsDefault = typeof stored.draft.defaultPayload === 'string'
                ? stored.draft.payload === stored.draft.defaultPayload
                : !stored.draft.url.trim() && !text(stored.draft.notes).trim();
              payloadInput.value = !configurationEdit && followsDefault ? payloadInput.defaultValue : stored.draft.payload;
            }
          }
        }
      } catch (_) {
        storageNotice.textContent = t('Der frühere Sitzungsverlauf konnte nicht gelesen werden. Gespeicherte Fälle findest du weiterhin im Bestand.');
      }
    }
    restoreState();
    renderConfiguration();

    try {
      const preferences = JSON.parse(localStorage.getItem(preferencesKey) || 'null');
      if (preferences && sessionOnly) {
        sessionOnly.checked = preferences.sessionOnly !== false;
        const period = String(preferences.period);
        const minutes = String(preferences.minutes);
        if (paceOptions.some(option => option.dataset.intakePeriod === period)) pacePeriod = period;
        if (paceOptions.some(option => option.dataset.intakeMinutes === minutes)) paceMinutes = minutes;
      }
    } catch (_) { /* Preferences are optional; server-backed sessions do not depend on web storage. */ }
    syncPaceOptions();

    function syncPaceOptions() {
      for (const option of paceOptions) {
        const selected = option.dataset.intakePeriod === pacePeriod || option.dataset.intakeMinutes === paceMinutes;
        option.setAttribute('aria-checked', String(selected));
      }
    }

    function persistPreferences() {
      try {
        localStorage.setItem(preferencesKey, JSON.stringify({ sessionOnly: sessionOnly.checked, period: pacePeriod, minutes: Number(paceMinutes) }));
      } catch (_) { /* Keep the selected controls usable in memory. */ }
    }

    function element(tag, value, className) {
      const node = document.createElement(tag);
      if (value !== undefined) node.textContent = value;
      if (className) node.className = className;
      return node;
    }

    function assessmentLabel(value) {
      if (value.value === 'confirmed') return t('Verwundbar');
      if (value.value === 'fixed') return t('Behoben');
      if (value.value === 'discarded') return t(value.reason === 'duplicate' ? 'Verworfen · Duplikat' : 'Verworfen');
      return t('Keine aufgezeichnete manuelle Bewertung');
    }

    function entryDraft(entry, classified) {
      return {
        url: (classified.review[0] ?? classified.reject[0])?.value ?? entry.url,
        notes: entry.notes,
        payload: entry.payload ?? payloadInput.defaultValue,
        declaredType: declaredType(entry.declaredType),
      };
    }

    function hasDraft() {
      const current = draft();
      return current.url || current.notes !== notesInput.defaultValue
        || current.payload !== current.defaultPayload || current.declaredType !== 'unclassified';
    }

    function mayReplaceDraft(next) {
      const current = draft();
      return !hasDraft() || Object.keys(next).every((key) => current[key] === next[key])
        || window.confirm(t('Aktuellen Entwurf ersetzen?'));
    }

    function restoreEntryDraft(entry, next, configure = false, savedConfiguration) {
      clearUrlStatus();
      notice.textContent = '';
      editingId = entry.outbox && failedSave(entry) ? entry.localId : undefined;
      configurationEdit = savedConfiguration;
      urlInput.value = next.url;
      notesInput.value = next.notes;
      payloadInput.value = next.payload;
      if (declaredTypeInput) declaredTypeInput.value = next.declaredType;
      options.open = true;
      renderConfiguration();
      renderBatch();
      persist();
      form.scrollIntoView({ block: configure ? 'start' : 'nearest' });
      (configure ? (declaredTypeInput ?? payloadInput) : urlInput).focus();
    }

    function renderConfiguration() {
      configurationBanner.hidden = !configurationEdit;
      if (configurationEdit) configurationLink.href = findingLink(configurationEdit.id);
      urlInput.readOnly = Boolean(configurationEdit);
      clipboardButton.hidden = Boolean(configurationEdit);
      submitLabel.textContent = t(configurationEdit ? 'Änderungen speichern' : 'Hinzufügen');
    }

    function configurationError(data, id) {
      notice.textContent = text(data?.error) || t('Die Änderungen konnten nicht bestätigt werden. Dein Entwurf bleibt erhalten.');
      if (data?.detailUrl === findingLink(id)) {
        const link = element('a', t('Fall öffnen'));
        link.href = findingLink(id);
        notice.append(' ', link);
      }
      notice.scrollIntoView({ block: 'nearest' });
    }

    function configurationSnapshot(data) {
      const { id, url, notes, payload, declaredType } = data;
      const initial = entryDraft(data, { review: [], reject: [] });
      initial.notes = initial.notes.replace(/\r\n?/g, '\n');
      initial.payload = initial.payload.replace(/[\r\n]/g, '');
      return { id, url, initial, previous: { notes, payload, declaredType } };
    }

    async function requestConfiguration(id, changes) {
      const response = await fetch(createEndpoint.replace(/\/$/, '') + '/' + encodeURIComponent(id) + '/intake-configuration', {
        method: changes ? 'PATCH' : 'GET', credentials: 'same-origin', cache: 'no-store',
        headers: changes ? { Accept: 'application/json', 'Content-Type': 'application/json' } : { Accept: 'application/json' },
        body: changes ? JSON.stringify({ ...changes, _token: form.dataset.intakeConfigurationToken }) : undefined,
        signal: AbortSignal.timeout(requestTimeout),
      });
      const data = await response.json();
      return { data, confirmed: response.ok && data.id === id && typeof data.url === 'string'
        && ['notes', 'payload', 'declaredType'].every((key) => typeof data[key] === 'string') };
    }

    async function openSavedConfiguration(entry) {
      if (savingConfiguration) return;
      const request = { draft: draft(), edit: configurationEdit, lifecycle };
      configurationRead = request;
      const current = () => configurationRead === request && pageActive && lifecycle === request.lifecycle
        && configurationEdit === request.edit && sameDraft(request.draft);
      try {
        const { data, confirmed } = await requestConfiguration(entry.findingId);
        if (!current()) return;
        if (!confirmed) return configurationError(data, entry.findingId);
        const edit = configurationSnapshot(data);
        if (mayReplaceDraft(edit.initial)) {
          restoreEntryDraft(entry, edit.initial, true, edit);
        }
      } catch (_) {
        if (current()) configurationError(null, entry.findingId);
      }
    }

    function closeConfiguration() {
      configurationEdit = undefined;
      urlInput.value = '';
      notesInput.value = notesInput.defaultValue;
      payloadInput.value = payloadInput.defaultValue;
      declaredTypeInput.value = 'unclassified';
      renderConfiguration();
      renderBatch();
      persist();
      urlInput.focus();
    }

    configurationBanner.querySelector('[data-intake-configuration-cancel]').addEventListener('click', () => {
      if (savingConfiguration || !mayReplaceDraft(configurationEdit.initial)) return;
      closeConfiguration();
      notice.textContent = '';
    });

    function closeRowDetails(details, restoreFocus = true) {
      details.open = false;
      if (restoreFocus) details.querySelector('summary').focus({ preventScroll: true });
    }

    function rowAction(label, action, handler, icon) {
      const button = element('button', icon ?? t(label), 'lbb-btn lbb-btn--small');
      if (icon) {
        button.classList.add('lbb-btn--ghost');
        button.title = t(label);
        button.setAttribute('aria-label', button.title);
      }
      button.type = 'button';
      button.dataset.intakeRowAction = action;
      button.addEventListener('click', handler);
      return button;
    }

    function chip(label, tone, tooltip = '', quiet = false) {
      const badge = element('span', label, 'lbb-badge lbb-badge--' + tone + (quiet ? ' intake-chip-quiet' : ''));
      if (tooltip) badge.title = tooltip;
      return badge;
    }

    function studioEntry(entry, row = element('tr')) {
      row.dataset.intakeEntry = entry.localId;
      row.dataset.saveState = entry.saveState;
      row.classList.toggle('intake-row-error', failedEntry(entry));
      if (entry.findingId) row.dataset.findingId = entry.findingId;
      else delete row.dataset.findingId;

      const saved = entry.saveState === 'confirmed';
      const href = saved && !entry.missing ? findingLink(entry.findingId) : null;
      const finding = element(href ? 'a' : 'span', undefined, 'intake-finding');
      if (href) {
        finding.href = href;
        finding.dataset.intakeRowAction = 'finding';
      }
      let domain = entry.url;
      let path = '';
      try {
        const url = new URL(entry.url);
        domain = url.host;
        path = url.pathname + url.search + url.hash;
      } catch (_) { /* Keep invalid restored input readable. */ }
      finding.append(element('strong', domain, 'intake-host'), element('span', path, 'intake-path'));
      finding.title = entry.url;
      const name = element('th');
      name.scope = 'row';
      name.append(finding);

      const saveLabels = {
        waiting: 'Wartet', sending: 'Sendet', failed: entry.outbox ? 'Fehlgeschlagen' : 'Nicht gespeichert',
        unconfirmed: 'Nicht bestätigt', 'manual-review': 'Manuell prüfen', deleted: 'Gelöscht',
      };
      const saveLabel = entry.missing ? 'Nicht auffindbar' : saved
        ? (entry.outcome === 'duplicate' ? 'Schon vorhanden' : 'Gespeichert') : saveLabels[entry.saveState];
      const saveText = entry.saveState === 'waiting' && entry.attempts
        ? t('Wartet ({count}. Versuch)', { count: formatNumber(entry.attempts + 1) })
        : t(saveLabel);
      const saveTone = needsAttention(entry) || entry.missing ? 'err' : saved && entry.outcome !== 'duplicate' ? 'info' : 'outline';
      const saveCell = element('td', undefined, 'intake-save-column');
      saveCell.append(chip(saveText, saveTone, '', saveTone === 'info'));

      const screenshot = href ? entry.status?.screenshot : null;
      const imageCell = element('td');
      const captureOnPhone = saved && !entry.missing &&
        (entry.outcome !== 'duplicate' || screenshot?.state === 'failed');
      const imageInfo = element('span', undefined, captureOnPhone ? '' : 'intake-desktop-status');
      if (screenshot) {
        const imageChips = {
          queued: ['Wartet', 'outline'], running: ['Läuft', 'info'], available: ['Verfügbar', 'info'],
          failed: ['Fehlgeschlagen', 'err'], none: ['Kein Auftrag', 'outline'], discarded: ['Verworfen', 'outline'],
        };
        const [label, tone] = imageChips[screenshot.state];
        row.dataset.screenshotState = screenshot.state;
        imageInfo.append(chip(t(label), tone, t(screenshot.labelKey), screenshot.state === 'available'));
      } else {
        delete row.dataset.screenshotState;
        imageInfo.textContent = href ? t('Lädt …') : '—';
      }
      imageCell.append(imageInfo);
      if (!captureOnPhone) {
        const phoneStatus = chip(saveText, saveTone, '', saveTone === 'info');
        phoneStatus.classList.add('intake-phone-status');
        imageCell.append(phoneStatus);
      }

      const machine = href ? entry.status?.machine : null;
      const machineCell = element('td', undefined, 'intake-machine');
      const machineDetails = [machine?.source && t(machine.source), Number.isFinite(Date.parse(machine?.at)) && i18n.dateTime(new Date(machine.at))].filter(Boolean).join(' · ');
      if (machine) machineCell.append(chip(t(machine.label), machine.tone, machineDetails, machine.tone === 'info'));
      else machineCell.textContent = '—';

      const timeCell = element('td', undefined, 'intake-time');
      const time = element('time', formatTime(entry.submittedAt));
      if (Number.isFinite(Date.parse(entry.submittedAt))) {
        time.dateTime = entry.submittedAt;
        time.title = i18n.dateTime(new Date(entry.submittedAt));
      }
      timeCell.append(time);

      const actions = row.lastElementChild ?? element('td', undefined, 'intake-row-action');
      const previousTools = actions.firstElementChild;
      const tools = element('div', undefined, 'intake-row-tools');
      const details = element('details', undefined, 'intake-row-details');
      details.setAttribute('name', 'intake-row-details');
      details.open = previousTools?.querySelector('details').open ?? false;
      const summary = element('summary', '⋯');
      summary.setAttribute('aria-label', t('Details zu {host}', { host: domain }));
      summary.dataset.intakeRowAction = 'details';
      const info = element('div', undefined, 'intake-row-info');
      info.append(element('code', entry.url));
      if (entry.outcome === 'duplicate') info.append(element('p', t('Schon vorhanden')));
      if (machine) info.append(element('p', [t('Maschine'), t(machine.label), machineDetails].filter(Boolean).join(' · ')));
      const error = entry.errorKey ? t(entry.errorKey, entry.errorParameters) : entry.error || screenshot?.error;
      if (error) info.append(element('p', error, 'intake-row-message'));
      const menuActions = element('div', undefined, 'intake-menu-actions');
      if (failedSave(entry)) {
        // Send again / ↻ always sends with the stored values (Tom); it never moves the URL into the form.
        // The server validates the URL and de-duplicates, so an invalid or already saved URL cannot create a second case.
        const resend = async () => {
          if (details.open) closeRowDetails(details);
          // Same client gate as a normal submit (userinfo, invalid hosts/ports, non-http schemes stay blocked).
          // Stored values are sent unchanged, so a URL the gate would rewrite (literal spaces) is not resent.
          if (classifyIntakeText(entry.url, 'form').submit[0]?.url !== entry.url) {
            urlStatus.dataset.tone = 'error';
            urlStatus.textContent = t('Die URL oder ihre Domain ist ungültig.');
            return;
          }
          if (entry.outbox) {
            await updateFailed(entry, true);
            return;
          }
          enqueue([{ ...newEntry({
            url: entry.url, notes: entry.notes ?? '', payload: entry.payload ?? payloadInput.defaultValue,
            declaredType: declaredType(entry.declaredType),
          }), allowDuplicate: true }]);
        };
        tools.append(rowAction('Erneut senden', 'retry', resend, '↻'));
        menuActions.append(rowAction('Erneut senden', 'resend', resend));
      }
      if (entry.outbox && needsAttention(entry)) menuActions.append(rowAction('Entfernen', 'remove', () => updateFailed(entry, false)));
      const configureLabel = entry.findingId ? 'Gespeicherte Konfiguration bearbeiten' : 'Mit anderer Konfiguration senden';
      if (entry.saveState !== 'deleted') menuActions.append(rowAction(configureLabel, 'configure', () => {
        if (entry.findingId) {
          closeRowDetails(details);
          openSavedConfiguration(entry);
          return;
        }
        const next = entryDraft(entry, classifyIntakeText(entry.url, 'configure'));
        if (!mayReplaceDraft(next)) {
          summary.focus({ preventScroll: true });
          return;
        }
        closeRowDetails(details, false);
        restoreEntryDraft(entry, next, true);
      }));
      info.append(menuActions);
      if (entry.notes) info.append(element('p', t('Notiz') + ': ' + entry.notes));
      if (screenshot?.state === 'failed') {
        const evidence = element('a', t('Bildaufnahme öffnen'));
        evidence.href = href + '#studio-technical-actions-title';
        evidence.dataset.intakeRowAction = 'evidence';
        info.append(evidence);
      }
      details.append(summary, info);
      tools.append(details);
      const cells = [name, saveCell, imageCell, machineCell, timeCell];
      if (previousTools) {
        // Keep the live region mounted while status and controls change.
        const status = actions.lastElementChild;
        if (status.textContent !== saveText) status.textContent = saveText;
        previousTools.replaceWith(tools);
        cells.forEach((cell, index) => row.cells[index].replaceWith(cell));
      } else {
        const status = element('span', saveText, 'lbb-visually-hidden');
        status.setAttribute('role', 'status');
        status.setAttribute('aria-live', 'polite');
        status.setAttribute('aria-atomic', 'true');
        actions.append(tools, status);
        row.append(...cells, actions);
      }
      return row;
    }

    function currentSession() {
      return activitySnapshot?.activeSession || activitySnapshot?.resumableSession || null;
    }

    function sessionEntries() {
      const session = currentSession();
      const local = entries.filter((entry) => {
        if (entry.legacy) return activityEntries.some((item) => item.findingId === entry.findingId);
        if (entry.sessionId) return entry.sessionId === session?.id;
        // An interrupted request may have reached the server without returning its session ID.
        return !session || Date.parse(entry.submittedAt) >= Date.parse(session.startedAt);
      });
      const localIds = new Set(local.map((entry) => entry.findingId).filter(Boolean));
      const combined = [...local, ...activityEntries.filter((entry) => !localIds.has(entry.findingId))];
      return combined.sort((a, b) => (Date.parse(b.submittedAt) || 0) - (Date.parse(a.submittedAt) || 0)).slice(0, maxEntries);
    }

    function visibleEntries() {
      const queued = openOutboxEntries();
      const recovering = [...queued.filter(needsAttention), ...queued.filter((entry) => entry.saveState === 'sending'),
        ...queued.filter((entry) => entry.saveState === 'waiting'),
        ...entries.filter((entry) => failedSave(entry) && !staged.has(entry.localId))];
      const recoveringIds = new Set(recovering.map((entry) => entry.localId));
      const offlineGlobal = !activitySnapshot && sessionOnly?.checked === false;
      const globalHistory = [...activityEntries];
      const globalIds = new Set(globalHistory.map((entry) => entry.findingId));
      const duplicateIds = new Set();
      for (const entry of entries) {
        const pending = entry.outcome === 'stored' && entry.pendingHistoryScope && (!activitySnapshot || entry.pendingHistoryScope === knownScope);
        const duplicate = entry.outcome === 'duplicate' && entry.duplicateReceiptScope
          && (!activitySnapshot || entry.duplicateReceiptScope === knownScope);
        const cached = offlineGlobal && entry.globalHistoryScope && (entry.outcome !== 'duplicate' || duplicate);
        if (entry.legacy || entry.saveState !== 'confirmed' || entry.missing || (!pending && !cached && !duplicate)) continue;
        if (duplicate) {
          // The receipt is a recent input attempt, even when the existing case
          // is outside the server's latest 50. Keep only its freshest attempt.
          if (duplicateIds.has(entry.findingId)) continue;
          duplicateIds.add(entry.findingId);
          const index = globalHistory.findIndex((item) => item.findingId === entry.findingId);
          if (index !== -1) {
            globalHistory[index] = entry;
            continue;
          }
        } else if (globalIds.has(entry.findingId)) continue;
        globalHistory.push(entry);
        globalIds.add(entry.findingId);
      }
      globalHistory.sort((a, b) => (Date.parse(b.submittedAt) || 0) - (Date.parse(a.submittedAt) || 0));
      const history = offlineGlobal || activitySnapshot?.history.scope === 'all' ? globalHistory
        : !activitySnapshot ? entries.filter((entry) => !entry.legacy) : sessionEntries();
      // Keep explicit recovery available in the single list, even when the
      // server already has 50 newer cases. An uncertain save is never matched
      // to a stored case merely because they share a URL.
      return [...recovering, ...history.filter((entry) => !recoveringIds.has(entry.localId))]
        .slice(0, maxEntries)
        .sort((a, b) => (Date.parse(b.submittedAt) || 0) - (Date.parse(a.submittedAt) || 0));
    }

    function render() {
      renderBatch();
      const queued = openOutboxEntries();
      const counts = { waiting: 0, sending: 0, failed: 0 };
      for (const entry of queued) counts[needsAttention(entry) ? 'failed' : entry.saveState]++;
      const summary = queued.length ? t('{waiting} warten · {sending} sendet · {failed} fehlgeschlagen', counts) : '';
      if (outboxNotice.textContent !== summary) outboxNotice.textContent = summary;
      const recent = visibleEntries();
      const globalHistory = activitySnapshot ? activitySnapshot.history.scope === 'all' : sessionOnly?.checked === false;
      const failed = recent.filter(failedEntry);
      const displayed = errorsOnly.checked ? failed : recent;
      errorsLabel.textContent = failed.length ? t('Nur Fehler ({count})', { count: formatNumber(failed.length) }) : t('Nur Fehler');
      historyTitle.textContent = t(errorsOnly.checked ? 'Fehler im Verlauf' : 'Verlauf');
      countLabel.textContent = formatNumber(displayed.length);
      countLabel.hidden = displayed.length === 0;
      table.hidden = displayed.length === 0;
      emptyState.hidden = displayed.length > 0;
      emptyState.querySelector('p').textContent = t(errorsOnly.checked ? 'Keine Fehler im Verlauf' : globalHistory ? 'Noch keine Fälle im Bestand' : 'Bereit für die erste URL');
      emptyState.querySelector('span').textContent = t(errorsOnly.checked ? 'Deaktiviere den Fehlerfilter für alle Einträge.' : 'Neue gespeicherte Fälle erscheinen hier.');

      renderRows(displayed);
      const hint = root.querySelector('[data-intake-history-hint]');
      hint.textContent = t(!activitySnapshot ? 'Der lokale Verlauf bleibt sichtbar, bis die Session geladen werden kann.' : globalHistory
        ? 'Bis zu 50 Einträge · unabhängig von Session und Alter.'
        : 'Bis zu 50 Eingaben dieser Session · neue Fälle bleiben über Tabs und Neuladen erhalten.');
    }

    function renderRows(entries) {
      const focused = document.activeElement;
      const focusedRow = focused?.closest('[data-intake-entry]');
      const visibleIds = new Set(entries.map((entry) => entry.localId));
      for (const [id, { row }] of renderedRows) {
        if (visibleIds.has(id)) continue;
        row.remove();
        renderedRows.delete(id);
      }
      entries.forEach((entry, index) => {
        const signature = JSON.stringify(entry);
        let view = renderedRows.get(entry.localId);
        if (view?.signature !== signature) {
          view = { row: studioEntry(entry, view?.row), signature };
          renderedRows.set(entry.localId, view);
        }
        if (list.children[index] !== view.row) list.insertBefore(view.row, list.children[index] ?? null);
      });
      if (focusedRow && document.activeElement !== focused) {
        const row = renderedRows.get(focusedRow.dataset.intakeEntry)?.row;
        const next = row?.querySelector('[data-intake-row-action="' + focused.dataset.intakeRowAction + '"]')
          ?? row?.querySelector('summary') ?? errorsOnly;
        next.focus({ preventScroll: true });
      }
    }

    const formatNumber = (value, decimals = 0) => new Intl.NumberFormat(i18n.languageTag || 'de-DE', { maximumFractionDigits: decimals }).format(Math.max(0, Number(value) || 0));
    const formatTime = (value) => {
      const date = new Date(value);
      return Number.isFinite(date.getTime()) ? new Intl.DateTimeFormat(i18n.languageTag || 'de-DE', { hour: '2-digit', minute: '2-digit', timeZone: 'Europe/Berlin' }).format(date) : '—';
    };
    const formatDuration = (seconds) => {
      const minutes = Math.max(0, Math.floor((Number(seconds) || 0) / 60));
      if (minutes < 1) return t('unter 1 Min');
      if (minutes < 60) return t('{minutes} Min', { minutes });
      return t('{hours} Std {minutes} Min', { hours: Math.floor(minutes / 60), minutes: minutes % 60 });
    };

    const shortDate = new Intl.DateTimeFormat(i18n.languageTag || 'de-DE', { day: '2-digit', month: '2-digit', timeZone: 'Europe/Berlin' });
    const formatCases = (count) => t(count === 1 ? '{count} Fall' : '{count} Fälle', { count: formatNumber(count) });
    const footer = window.LibreBugBountyFooter;
    const nextMilestone = footer.nextMilestone;

    function sessionRange(session) {
      const start = new Date(session.startedAt);
      const end = new Date(session.endedAt || session.lastActivityAt);
      const startDate = shortDate.format(start);
      const endDate = shortDate.format(end);
      return startDate + ' ' + formatTime(start) + '–' + (endDate === startDate ? '' : endDate + ' ') + formatTime(end);
    }

    function renderActivity() {
      if (!activity || !activitySnapshot) return;
      const { activeSession: active, resumableSession: resumable, personalTodayCount, stats } = activitySnapshot;
      const count = active?.count ?? personalTodayCount ?? 0;
      const sessionTitle = root.querySelector('#intake-session-title');
      sessionTitle.textContent = t(active ? 'Diese Session' : 'Heute selbst erfasst');
      const countDisplay = root.querySelector('[data-intake-session-count]');
      countDisplay.querySelector('strong').textContent = formatNumber(count);
      countDisplay.querySelector('[data-intake-case-label]').textContent = t(count === 1 ? 'intake.case' : 'intake.cases');

      const next = nextMilestone(count);
      const stretch = nextMilestone(next);
      const values = { count: formatNumber(count), next: formatNumber(next), rest: formatNumber(next - count), stretch: formatNumber(stretch) };
      const bar = root.querySelector('[data-intake-milestone]');
      bar.max = next;
      bar.value = count;
      bar.parentElement.style.setProperty('--intake-milestone-position', (next / stretch * 100) + '%');
      bar.setAttribute('aria-label', t('Fortschritt zur Etappe {next}', values));
      bar.setAttribute('aria-valuetext', t('{count} von {next}', values));
      root.querySelector('[data-intake-milestone-label]').textContent = t('noch {rest} bis Etappe {next} · Stretch {stretch}', values);

      const meta = root.querySelector('[data-intake-session-meta]');
      root.querySelector('[data-intake-session-loading]').hidden = true;
      meta.hidden = !active;
      if (active) {
        meta.textContent = t('seit {time} · {duration}', { time: formatTime(active.startedAt), duration: formatDuration(active.durationSeconds) });
      }
      if (endSessionTarget && (endSessionTarget.id !== active?.id || endSessionTarget.generation !== knownGeneration)) {
        endSessionTarget = null;
      }
      endSessionButton.hidden = !active || endSessionTarget !== null;
      endSessionButton.disabled = activityActionPending || saving;
      endSessionConfirmation.hidden = endSessionTarget === null;
      confirmEndSessionButton.disabled = activityActionPending || saving;
      paceToggle.disabled = false;

      const minutes = stats.minutes;
      root.querySelector('[data-intake-pace-count]').textContent = formatNumber(stats.currentCount);
      root.querySelector('[data-intake-pace-window]').textContent = t('in den letzten {minutes} Min', { minutes });
      root.querySelector('[data-intake-stat-pace]').textContent = t('Davor {count}', { count: formatNumber(stats.previousCount) });
      const average = root.querySelector('[data-intake-stat-average]');
      average.hidden = stats.period !== 'session' || (!active && !resumable);
      if (!average.hidden) {
        average.textContent = stats.averagePerWindow === null
          ? t('Ø ab {minutes} Min', { minutes })
          : t('Ø {count} pro {minutes} Min', { count: formatNumber(stats.averagePerWindow, 1), minutes });
      }
      if (resumable) {
        previousSession.querySelector('[data-intake-session-summary-text]').textContent = t('Vorige Session · {cases} · {duration}', {
          cases: formatCases(resumable.count), duration: formatDuration(resumable.durationSeconds),
        });
        resumeSessionButton.textContent = t(active ? 'Zusammenführen' : 'Fortsetzen');
        resumeSessionButton.setAttribute('aria-label', t(active ? 'Mit voriger Session zusammenführen' : 'Vorige Session fortsetzen'));
      } else if (previousSession.contains(document.activeElement)) {
        sessionTitle.focus({ preventScroll: true });
      }
      previousSession.hidden = !resumable;
      resumeSessionButton.disabled = activityActionPending || saving;
    }

    function rememberStatus(id, status, missing, sequence) {
      const previous = latestStatuses.get(id);
      if (previous && previous.sequence > sequence) return previous;
      const current = { status, missing, sequence };
      latestStatuses.delete(id);
      latestStatuses.set(id, current);
      while (latestStatuses.size > maxEntries * 3) latestStatuses.delete(latestStatuses.keys().next().value);
      return current;
    }

    function applyActivity(data, statusRead) {
      if (!data || !data.stats || !data.history || !Array.isArray(data.history.findings)) throw new Error('activity unavailable');
      const generation = Number(data.sessionGeneration) || 0;
      if (Object.prototype.hasOwnProperty.call(data, 'scopeId') && text(data.scopeId) !== knownScope) {
        knownScope = text(data.scopeId);
        knownGeneration = 0;
      }
      if (generation < knownGeneration) return false;
      knownGeneration = generation;
      const active = data.activeSession;
      const sameSession = previousMilestoneCount?.id === active?.id;
      const priorCount = sameSession ? previousMilestoneCount?.count ?? 0 : 0;
      if (active && activitySnapshot && (sameSession || !activitySnapshot.activeSession)) {
        const reached = footer.reachedMilestone(active.count);
        if (reached > priorCount) {
          root.querySelector('[data-intake-milestone-notice]').textContent = t('Etappe {count} geschafft', { count: formatNumber(reached) });
        }
      }
      previousMilestoneCount = active ? { id: active.id, count: Math.max(active.count, priorCount) } : null;
      activitySnapshot = data;
      delete activity.dataset.stale;
      activityNotice.textContent = '';
      footer.updateReview(data.reviewReadyCount, data.reviewOverdueCount);
      footer.updateIntake(active?.count ?? data.footerTodayCount, active?.durationSeconds ?? null);
      const session = active || data.resumableSession;
      activityEntries = data.history.findings.filter((finding) => findingLink(finding.id)).map((finding) => {
        const current = rememberStatus(finding.id, normalizeStatus(finding.status), false, statusRead);
        return {
          localId: 'finding-' + finding.id, findingId: finding.id, url: text(finding.url),
          notes: text(finding.notes), payload: typeof finding.payload === 'string' ? finding.payload : undefined,
          declaredType: declaredType(finding.declaredType),
          submittedAt: text(finding.createdAt), saveState: 'confirmed', outcome: 'stored', missing: current.missing,
          status: current.status, errorKey: '', error: '',
        };
      });
      // Keep this tab's richer attempt details, while taking current status from the server.
      let historyReconciled = false;
      for (const entry of entries) {
        const finding = activityEntries.find((item) => item.findingId === entry.findingId);
        if (entry.duplicateReceiptScope && entry.duplicateReceiptScope !== knownScope) {
          entry.duplicateReceiptScope = '';
          historyReconciled = true;
        }
        // Only a successful, accepted snapshot retires this save receipt. A
        // global snapshot is authoritative even when the case is now absent
        // (deleted or outside the latest 50); an outage must retain the receipt.
        if (entry.pendingHistoryScope && (entry.pendingHistoryScope !== knownScope || finding || data.history.scope === 'all')) {
          entry.pendingHistoryScope = '';
          historyReconciled = true;
        }
        // Offline global history may reuse only receipts that this scope's
        // last global snapshot included, never every old local confirmation.
        const globalScope = data.history.scope === 'all'
          ? finding && entry.saveState === 'confirmed' ? knownScope : ''
          : entry.globalHistoryScope === knownScope ? knownScope : '';
        if (text(entry.globalHistoryScope) !== globalScope) {
          entry.globalHistoryScope = globalScope;
          historyReconciled = true;
        }
        if (finding && entry.saveState === 'confirmed') {
          entry.status = finding.status;
          entry.missing = finding.missing;
          if (data.history.scope === 'session' && session) entry.sessionId = session.id;
        }
      }
      if (historyReconciled) persist();
      const filter = root.querySelector('[data-intake-history-filter]');
      if (filter) filter.hidden = false;
      renderActivity();
      render();
      schedulePoll(0);
      return true;
    }

    function activityQuery() {
      return new URLSearchParams({ period: pacePeriod, minutes: paceMinutes, history: sessionOnly?.checked === false ? 'all' : 'session' });
    }

    function scheduleActivity() {
      clearTimeout(activityTimer);
      if (document.visibilityState === 'visible') activityTimer = setTimeout(refreshActivity, idlePollDelay);
    }

    async function refreshActivity({ force = false } = {}) {
      if (!activity || activityActionPending || document.visibilityState !== 'visible') return;
      const query = String(activityQuery());
      // Focus and visibility events share an in-flight read for the same view.
      if (!force && query === pendingActivityQuery) return;
      clearTimeout(activityTimer);
      activityController?.abort();
      const controller = new AbortController();
      activityController = controller;
      pendingActivityQuery = query;
      const sequence = ++activitySequence;
      const statusRead = ++statusReadSequence;
      const requestLifecycle = lifecycle;
      const timeout = setTimeout(() => controller.abort(), activityTimeout);
      activity.setAttribute('aria-busy', 'true');
      try {
        const response = await fetch(activityEndpoint + '?' + query, { headers: { Accept: 'application/json' }, credentials: 'same-origin', cache: 'no-store', signal: controller.signal });
        if (!response.ok) throw new Error('activity unavailable');
        const data = await response.json();
        if (requestLifecycle !== lifecycle || sequence !== activitySequence) return;
        applyActivity(data, statusRead);
      } catch (_) {
        if (requestLifecycle !== lifecycle || sequence !== activitySequence) return;
        if (activitySnapshot) {
          sessionOnly.checked = activitySnapshot.history.scope !== 'all';
          persistPreferences();
          activity.dataset.stale = '';
          activityNotice.textContent = t('Stand {time} · Aktualisierung fehlgeschlagen', { time: formatTime(activitySnapshot.now) });
        } else {
          root.querySelector('[data-intake-session-loading]').hidden = true;
          activityNotice.textContent = t('Erfassungsfortschritt derzeit nicht verfügbar');
        }
      } finally {
        clearTimeout(timeout);
        if (requestLifecycle === lifecycle && sequence === activitySequence) {
          pendingActivityQuery = undefined;
          activity.removeAttribute('aria-busy');
          scheduleActivity();
        }
      }
    }

    async function changeSession(action) {
      const target = action === 'end' ? activitySnapshot?.activeSession : activitySnapshot?.resumableSession;
      if (!target || saving || activityActionPending) return;
      const active = activitySnapshot.activeSession;
      const confirmedMerge = action === 'resume' && active?.count > 0;
      if (confirmedMerge && !window.confirm(t('Aktuelle Session ({activeCases} seit {activeStart}) in vorige Session ({previousCases}, {previousRange}) zusammenführen?', {
        activeCases: formatCases(active.count),
        activeStart: shortDate.format(new Date(active.startedAt)) + ' ' + formatTime(active.startedAt),
        previousCases: formatCases(target.count),
        previousRange: sessionRange(target),
      }))) return;
      sessionActionNotice.textContent = '';
      activityActionPending = true;
      ++activitySequence;
      activityController?.abort();
      pendingActivityQuery = undefined;
      clearTimeout(activityTimer);
      renderActivity();
      const controller = new AbortController();
      activityController = controller;
      const requestLifecycle = lifecycle;
      const statusRead = ++statusReadSequence;
      const timeout = setTimeout(() => controller.abort(), activityTimeout);
      try {
        const body = { _token: form.elements.namedItem('_token').value, action, sessionId: target.id,
          expectedSessionGeneration: Number(activitySnapshot?.sessionGeneration) || 0,
          expectedActiveSessionId: active?.id || null, confirmedMerge };
        const response = await fetch(activityEndpoint + '?' + activityQuery(), { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, credentials: 'same-origin', cache: 'no-store', body: JSON.stringify(body), signal: controller.signal });
        const data = await response.json();
        if (requestLifecycle !== lifecycle) return;
        if (!response.ok) {
          if (response.status === 409) sessionActionNotice.textContent = t('Die Session hat sich in einem anderen Tab geändert. Der aktuelle Stand wird geladen.');
          else throw new Error('session action unavailable');
        } else {
          applyActivity(data, statusRead);
          sessionActionNotice.textContent = t(action === 'end' ? 'Session beendet. Die nächste Erfassung startet eine neue Session.'
            : active ? 'Sessions wurden zusammengeführt.' : 'Vorige Session wird fortgesetzt.');
          channel?.postMessage({ type: 'activity' });
        }
      } catch (_) {
        if (requestLifecycle !== lifecycle) return;
        sessionActionNotice.textContent = t('Die Sessionänderung wurde nicht bestätigt. Der aktuelle Stand wird neu geladen.');
      } finally {
        clearTimeout(timeout);
        if (requestLifecycle !== lifecycle) return;
        activityActionPending = false;
        renderActivity();
        refreshActivity();
      }
    }

    function signature(status) {
      if (!status) return '';
      return JSON.stringify([status.discarded, status.assessment, status.observation, status.screenshot, status.machine, status.contactedAt]);
    }

    function sameStatusPart(first, second) {
      return JSON.stringify(first ?? null) === JSON.stringify(second ?? null);
    }

    function toast(entry, previousStatus, wasMissing) {
      if (document.visibilityState !== 'visible' || !document.hasFocus()) return;
      const status = entry.status;
      let message = t('Fall aktualisiert');
      if (entry.missing) message = t('Fall gelöscht oder nicht auffindbar');
      else if (wasMissing) message = t('Fall wieder verfügbar');
      else if (!previousStatus && status) message = t('Ergebnisstand verfügbar');
      else if (!sameStatusPart(previousStatus?.observation, status?.observation)) {
        message = t('Technische Beobachtung') + ': ' + t(status?.observation?.labelKey || status?.observation?.label || 'Keine gespeicherte technische Beobachtung');
      } else if (!sameStatusPart(previousStatus?.assessment, status?.assessment)) {
        message = t('Manuelle Bewertung') + ': ' + assessmentLabel(status.assessment);
      } else if (previousStatus?.contactedAt !== status?.contactedAt) {
        message = t(status?.contactedAt ? 'Kontaktstatus: Kontaktiert' : 'Kontaktstatus aktualisiert');
      } else if (!sameStatusPart(previousStatus?.screenshot, status?.screenshot)) {
        message = 'Screenshot: ' + t(status?.screenshot.labelKey || status?.screenshot.label || status?.screenshot.state || 'Stand aktualisiert');
      }
      const isError = entry.missing || status?.screenshot.state === 'failed' || status?.observation?.result === 'error';
      const box = element('div', undefined, 'studio-toast');
      box.dataset.tone = isError ? 'error' : 'success';
      box.style.pointerEvents = 'auto';
      box.append(element('strong', message, 'studio-toast-title'), element('p', entry.url));
      if (!entry.missing && entry.findingId) {
        const link = element('a', t('Fall öffnen'), 'studio-toast-link');
        link.href = findingLink(entry.findingId);
        box.append(link);
      }
      // Bound visual notifications while the persistent rows retain every result.
      while (toasts.childElementCount >= 2) toasts.firstElementChild.remove();
      toasts.append(box);
      setTimeout(() => box.remove(), 7000);
    }

    function idsToRefresh() {
      return [...new Set([...visibleEntries(), ...entries].filter((entry) => entry.findingId && entry.saveState === 'confirmed'
        && (refreshAll || (!entry.missing && (!entry.status || ['queued', 'running'].includes(entry.status.screenshot.state)))))
        .map((entry) => entry.findingId))].slice(0, maxEntries);
    }

    function schedulePoll(delay) {
      clearTimeout(pollTimer);
      if (document.visibilityState !== 'visible') return;
      if (idsToRefresh().length > 0) {
        pollTimer = setTimeout(poll, delay);
        return;
      }
      if ([...visibleEntries(), ...entries].some((entry) => entry.findingId && entry.saveState === 'confirmed')) {
        pollTimer = setTimeout(() => {
          refreshAll = true;
          poll();
        }, idlePollDelay);
      }
    }

    async function poll() {
      if (polling || document.visibilityState !== 'visible') return;
      clearTimeout(pollTimer);
      const fullRefresh = refreshAll;
      const ids = idsToRefresh();
      if (ids.length === 0) {
        schedulePoll(idlePollDelay);
        return;
      }
      polling = true;
      const requestLifecycle = lifecycle;
      const statusRead = ++statusReadSequence;
      const controller = new AbortController();
      statusController = controller;
      const timeout = setTimeout(() => controller.abort(), requestTimeout);
      let nextDelay = 2000;
      try {
        const query = new URLSearchParams();
        ids.forEach((id) => query.append('ids[]', id));
        const response = await fetch(statusEndpoint + '?' + query, { headers: { Accept: 'application/json' }, credentials: 'same-origin', cache: 'no-store', signal: controller.signal });
        const data = await response.json();
        if (requestLifecycle !== lifecycle) return;
        if (!response.ok || !Array.isArray(data.findings) || !Array.isArray(data.missingIds)) throw new Error('status unavailable');
        const statuses = new Map(data.findings.map((finding) => normalizeStatus(finding)).filter(Boolean).map((status) => [status.id, status]));
        const missing = new Set(data.missingIds.filter((id) => ids.includes(id)));
        const currentStatuses = new Map();
        ids.forEach((id) => {
          if (statuses.has(id) || missing.has(id)) currentStatuses.set(id, rememberStatus(id, statuses.get(id) || null, missing.has(id), statusRead));
        });
        const changes = new Map();
        let stateChanged = false;
        for (const entry of [...entries, ...activityEntries]) {
          const current = currentStatuses.get(entry.findingId);
          if (!current) continue;
          const previousStatus = entry.status;
          const previous = signature(entry.status);
          const wasMissing = entry.missing;
          entry.missing = current.missing;
          entry.status = current.status;
          const changed = wasMissing !== entry.missing || previous !== signature(entry.status);
          stateChanged ||= changed;
          if (!restored.has(entry.localId) && changed) {
            changes.set(entry.findingId, { entry, previousStatus, wasMissing });
          }
          restored.delete(entry.localId);
        }
        if (refreshAll === fullRefresh) refreshAll = false;
        statusNotice.textContent = '';
        if (stateChanged) {
          render();
          persist();
        }
        changes.forEach((change) => toast(change.entry, change.previousStatus, change.wasMissing));
      } catch (_) {
        if (requestLifecycle !== lifecycle) return;
        statusNotice.textContent = t('Der Ergebnisstand konnte gerade nicht aktualisiert werden. Der letzte bekannte Stand bleibt sichtbar.');
        nextDelay = 5000;
      } finally {
        clearTimeout(timeout);
        if (requestLifecycle !== lifecycle) return;
        polling = false;
        schedulePoll(nextDelay);
      }
    }

    function newId() {
      if (crypto.randomUUID) return crypto.randomUUID();
      const bytes = crypto.getRandomValues(new Uint8Array(16));
      bytes[6] = (bytes[6] & 15) | 64;
      bytes[8] = (bytes[8] & 63) | 128;
      const hex = Array.from(bytes, (byte) => byte.toString(16).padStart(2, '0')).join('');
      return [hex.slice(0, 8), hex.slice(8, 12), hex.slice(12, 16), hex.slice(16, 20), hex.slice(20)].join('-');
    }

    function openOutboxDatabase() {
      return new Promise((resolve) => {
        try {
          const request = indexedDB.open(outboxKey, 1);
          request.onupgradeneeded = () => {
            request.result.createObjectStore('outbox');
          };
          request.onsuccess = () => resolve(request.result);
          request.onerror = request.onblocked = () => resolve(null);
        } catch (_) {
          resolve(null);
        }
      });
    }

    async function withOutboxLock(name, task, db) {
      const key = outboxKey + '.' + name;
      if (navigator.locks) {
        return navigator.locks.request(key, { ifAvailable: true }, (lock) => lock ? task() : false);
      }
      const owner = newId();
      const access = (update) => db
        ? outboxTransaction(db, key, update)
        : localOutboxRecord(key, update);
      const lease = await access((current) => {
        const now = Date.now();
        return !current || current.until <= now ? { owner, until: now + leaseDuration } : current;
      });
      if (lease?.owner !== owner) return false;
      try {
        if (!db) {
          // localStorage has no compare-and-set. Allow competing writes to
          // settle, then verify ownership before entering the critical section.
          await new Promise((resolve) => setTimeout(resolve, 50));
          const current = await access();
          if (current?.owner !== owner || current.until <= Date.now()) return false;
        }
        return await task();
      } finally {
        await access((current) => current?.owner === owner ? null : current);
      }
    }

    function outboxTransaction(db, key, update) {
      return new Promise((resolve, reject) => {
        const transaction = db.transaction('outbox', update ? 'readwrite' : 'readonly');
        const store = transaction.objectStore('outbox');
        const request = store.get(key);
        let value;
        transaction.oncomplete = () => resolve(value);
        transaction.onabort = () => reject(transaction.error);
        request.onsuccess = () => {
          try {
            const current = request.result;
            value = update ? update(current) : current;
            if (update && value !== current) store.put(value, key);
          } catch (error) {
            reject(error);
            transaction.abort();
          }
        };
      });
    }

    async function localOutboxRecord(key, update) {
      const current = JSON.parse(localStorage.getItem(key) || 'null');
      const value = update ? update(current) : current;
      if (update && value !== current) localStorage.setItem(key, JSON.stringify(value));
      return value;
    }

    async function readOutbox(update) {
      const db = await database;
      const change = update && ((items) => update(items || []));
      if (db) return await outboxTransaction(db, outboxKey, change) || [];
      if (!update) return await localOutboxRecord(outboxKey) || [];
      for (;;) {
        const result = await withOutboxLock('storage', () => localOutboxRecord(outboxKey, change));
        if (result !== false) return result;
        await new Promise((resolve) => setTimeout(resolve, 100));
      }
    }

    function openOutboxEntries() {
      const committed = outbox.filter((entry) => entry.saveState !== 'confirmed' && !staged.has(entry.localId));
      return [...committed, ...staged.values()];
    }

    function persistJournal() {
      try {
        if (staged.size) sessionStorage.setItem(journalKey, JSON.stringify([...staged.values()]));
        else sessionStorage.removeItem(journalKey);
      } catch (_) { /* The normal outbox transaction still persists the entries. */ }
    }

    function signalOutbox() {
      channel?.postMessage({ type: 'outbox' });
      try { localStorage.setItem(outboxKey + '.signal', newId()); } catch (_) { /* Broadcast and polling also wake peers. */ }
    }

    function scheduleOutbox(delay = 0) {
      clearTimeout(outboxTimer);
      if (pageActive) outboxTimer = setTimeout(drainOutbox, Math.min(delay, 2147483647));
    }

    function refreshOutbox(update, ownReceipt) {
      const operation = outboxOperations.then(async () => {
        let changed = false;
        const items = await readOutbox(update && ((current) => {
          const next = update(current);
          changed = next !== current;
          return next;
        }));
        outbox = items;
        // Retire the old history row only after the outbox has persisted its retry.
        const ids = new Set(items.map((item) => item.localId));
        const history = entries.filter((entry) => !failedSave(entry) || !ids.has(entry.localId));
        const migrated = history.length !== entries.length;
        entries = history;
        let confirmed = false;
        for (const entry of items) {
          if (entry.saveState !== 'confirmed' || seenReceipts.has(entry.localId)) continue;
          seenReceipts.add(entry.localId);
          if (entries.some((item) => item.localId === entry.localId)) continue;
          acceptReceipt(entry, ownReceipt?.ids.has(entry.localId) ? ownReceipt.sequence : 0);
          confirmed = true;
        }
        render();
        renderActivity();
        if (migrated || confirmed) persist();
        if (confirmed) {
          poll();
          refreshActivity({ force: true });
        }
        if (changed) signalOutbox();
        return items;
      });
      outboxOperations = operation.catch(() => {});
      return operation;
    }

    function wakeOutbox() {
      refreshOutbox().then(() => scheduleOutbox()).catch(showOutboxStorageError);
    }

    function canRecoverSave(entry) {
      if (!['failed', 'unconfirmed'].includes(entry.saveState) || validationStatuses.includes(entry.failureStatus)) return false;
      if (formRejected && authStatuses.includes(entry.failureStatus)) return false;
      const temporary = entry.saveState === 'unconfirmed'
        || authStatuses.includes(entry.failureStatus) || [408, 429].includes(entry.failureStatus) || entry.failureStatus >= 500
        || legacyRetryErrors.some((key) => entry.errorKey === key || entry.error === key || entry.error === t(key));
      return temporary && classifyIntakeText(entry.url, 'form').submit[0]?.url === entry.url;
    }

    function queueRecoveredSave(entry) {
      // History predating the outbox can have a local ID that was never sent to the server.
      const key = entry.idempotencyKey || entry.localId;
      return {
        ...entry, idempotencyKey: uuidPattern.test(key) ? entry.idempotencyKey : newId(),
        saveState: 'waiting', outbox: true, attempts: Number(entry.attempts) || 0, retryAt: 0,
        failureStatus: undefined, errorKey: '', error: '', errorParameters: undefined,
      };
    }

    function deletedResponse() {
      return { saveState: 'deleted', failureStatus: 410, errorKey: receiptGone, errorParameters: undefined, retryAt: 0, manualRetry: false };
    }

    function restoreOutboxEntry(entry) {
      if (entry.saveState === 'confirmed' || entry.saveState === 'deleted') return entry;
      if (entry.failureStatus === 410 || entry.errorKey === receiptGone) {
        return { ...entry, outbox: true, ...deletedResponse() };
      }
      return canRecoverSave(entry) ? queueRecoveredSave(entry) : entry;
    }

    function firstSentTime(entry) {
      // Older records only have the submission time. A newly queued, unsent entry has null.
      return entry.firstSentAt === undefined ? Date.parse(entry.submittedAt) || 0 : entry.firstSentAt;
    }

    function automaticRetryDeadline(entry) {
      const sentAt = firstSentTime(entry);
      return sentAt === null ? Infinity : sentAt + automaticRetryWindow;
    }

    function retryEntry(entry) {
      return {
        ...entry, saveState: 'waiting', attempts: 0, retryAt: 0, errorKey: '', error: '',
        manualRetry: entry.saveState === 'manual-review' || automaticRetryDeadline(entry) <= Date.now(),
      };
    }

    function recoverOutbox() {
      return refreshOutbox((items) => {
        const ids = new Set(items.map((item) => item.localId));
        const fromHistory = entries.flatMap((entry) => {
          if (ids.has(entry.localId)) return [];
          const recovered = restoreOutboxEntry(entry);
          return recovered === entry ? [] : [recovered];
        });
        const updated = items.map(restoreOutboxEntry);
        if (!fromHistory.length && updated.every((item, index) => item === items[index])) return items;
        return [...updated, ...fromHistory];
      });
    }

    function showOutboxStorageError() {
      storageNotice.textContent = t(outboxStorageError);
    }

    function knownUrls(exceptId) {
      const history = activitySnapshot?.history;
      const sessionUrls = history?.scope === 'all' ? history.sessionUrls || [] : activityEntries.filter((entry) => !entry.missing).map((entry) => entry.url);
      const sessionId = currentSession()?.id;
      const snapshotBehind = knownScope && knownGeneration > Number(activitySnapshot?.sessionGeneration);
      const local = entries.filter((entry) => entry.saveState === 'confirmed' && !entry.missing && (!activitySnapshot
        || entry.sessionId === sessionId || (snapshotBehind && entry.pendingHistoryScope === knownScope)));
      return new Set([...sessionUrls, ...local.map((entry) => entry.url),
        ...openOutboxEntries().filter((entry) => entry.localId !== exceptId).map((entry) => entry.url)]);
    }

    function newEntry(submitted) {
      return {
        localId: newId(), url: submitted.url, notes: submitted.notes,
        payload: submitted.payload, declaredType: submitted.declaredType,
        submittedAt: new Date().toISOString(), saveState: 'waiting', outbox: true,
        attempts: 0, retryAt: 0, firstSentAt: null,
      };
    }

    const duplicateNotice = 'Diese URL ist bereits in der Ausgangswarteschlange oder in dieser Session.';

    async function enqueue(pending, onDuplicate = () => { notice.textContent = t(duplicateNotice); }) {
      if (!pending.length) return;
      pending.forEach((entry) => staged.set(entry.localId, entry));
      persistJournal();
      render();
      let duplicate = false;
      let replacementState;
      const replaced = [];
      try {
        await refreshOutbox((items) => {
          const updated = [...items];
          for (const { replaces, allowDuplicate, ...entry } of pending) {
            if (updated.some((item) => item.localId === entry.localId)) continue;
            const previous = replaces && updated.find((item) => item.localId === replaces);
            if (replaces) {
              const original = previous || staged.get(replaces);
              if (!original || !failedSave(original)) {
                replacementState = original?.saveState || 'missing';
                continue;
              }
            }
            if (!allowDuplicate && updated.some((item) => item.localId !== replaces && item.url === entry.url
              && (item.saveState !== 'confirmed' || !activitySnapshot || item.receipt.intakeSessionId === currentSession()?.id))) {
              duplicate = true;
              continue;
            }
            if (previous) updated.splice(updated.indexOf(previous), 1);
            if (replaces) replaced.push(replaces);
            updated.push(entry);
          }
          return updated;
        });
        pending.forEach((entry) => staged.delete(entry.localId));
        replaced.forEach((id) => staged.delete(id));
        persistJournal();
        if (duplicate) onDuplicate?.();
        if (storageNotice.textContent === t(outboxStorageError)) storageNotice.textContent = '';
        render();
        scheduleOutbox();
        return replacementState || (duplicate ? 'duplicate' : undefined);
      } catch (_) {
        for (const entry of pending) {
          staged.set(entry.localId, { ...entry, saveState: 'failed', errorKey: outboxStorageError });
        }
        persistJournal();
        showOutboxStorageError();
        render();
        return 'storage-error';
      }
    }

    async function updateFailed(entry, retry) {
      if (staged.has(entry.localId)) {
        if (retry) return enqueue([{ ...retryEntry(entry), allowDuplicate: true }]);
        else {
          staged.delete(entry.localId);
          forgetRemovedEdit(entry);
          persistJournal();
          render();
        }
        return;
      }
      let skipped;
      try {
        await refreshOutbox((items) => {
          const current = items.find((item) => item.localId === entry.localId);
          if (!current || !(retry ? failedSave(current) : needsAttention(current))) {
            skipped = current?.saveState || 'missing';
            return items;
          }
          if (!retry) return items.filter((item) => item !== current);
          return items.map((item) => item === current ? retryEntry(item) : item);
        });
        if (!retry && !skipped) forgetRemovedEdit(entry);
        scheduleOutbox();
        return skipped;
      } catch (_) {
        showOutboxStorageError();
        return 'storage-error';
      }
    }

    function forgetRemovedEdit(entry) {
      if (editingId !== entry.localId) return;
      editingId = undefined;
      persist();
    }

    function acceptReceipt(entry, statusRead) {
      const data = entry.receipt;
      const scope = text(data.intakeScopeId);
      if (statusRead && scope && scope !== knownScope) {
        knownScope = scope;
        knownGeneration = 0;
      }
      if (scope && scope === knownScope) {
        knownGeneration = Math.max(knownGeneration, Number(data.intakeSessionGeneration) || 0);
      }
      const id = data.finding.id;
      const status = normalizeStatus(data.status);
      const current = rememberStatus(id, status?.id === id ? status : null, false, statusRead);
      const { receipt, outbox, attempts, retryAt, firstSentAt, manualRetry, ...historyEntry } = entry;
      entries = [...entries, {
        ...historyEntry,
        notes: text(data.finding.notes ?? (data.outcome === 'stored' ? entry.notes : '')),
        payload: text(data.finding.payload ?? (data.outcome === 'stored' ? entry.payload : '')),
        declaredType: declaredType(data.finding.declaredType ?? (data.outcome === 'stored' ? entry.declaredType : 'unclassified')),
        findingId: id, outcome: data.outcome, sessionId: text(data.intakeSessionId) || null, legacy: false,
        pendingHistoryScope: data.outcome === 'stored' ? scope : '',
        duplicateReceiptScope: data.outcome === 'duplicate' ? scope : '',
        status: current.status, missing: current.missing,
      }].sort((a, b) => Date.parse(b.submittedAt) - Date.parse(a.submittedAt)).slice(0, maxEntries);
    }

    function retryAfter(response) {
      const value = response.headers.get('Retry-After')?.trim();
      if (!value) return 0;
      if (/^\d+$/.test(value)) return Math.min(Number(value) * 1000, Number.MAX_SAFE_INTEGER - Date.now());
      const date = Date.parse(value);
      return Number.isFinite(date) ? Math.max(0, date - Date.now()) : 0;
    }

    function failedResponse(data, failureStatus) {
      return { saveState: 'failed', failureStatus, errorKey: text(data?.errorKey), errorParameters: data?.errorParameters,
        error: text(data?.error) || t('Die Eingabe wurde nicht gespeichert. Bitte prüfen oder die Seite neu laden.') };
    }

    function confirmedResponse(data, batch) {
      if (!(batch ? ['created', 'duplicate'] : ['stored', 'duplicate']).includes(data?.outcome)
          || !findingLink(data.finding?.id)) return;
      const receipt = batch ? { ...data, outcome: data.stored === true ? 'stored' : 'duplicate' } : data;
      return { saveState: 'confirmed', receipt };
    }

    async function sendOutboxEntries(entriesToSend) {
      const requestLifecycle = lifecycle;
      const controller = new AbortController();
      submissionController = controller;
      const sequence = ++statusReadSequence;
      const timeout = setTimeout(() => controller.abort(), requestTimeout);
      const batch = entriesToSend.length > 1;
      const ids = new Set(entriesToSend.map((entry) => entry.localId));
      const _token = form.elements.namedItem('_token').value;
      const fields = (entry) => ({
        url: entry.url, payload: entry.payload, annotate: entry.notes,
        declaredType: entry.declaredType || 'unclassified', browserIntake: '1',
      });
      let results;
      let fallback = false;
      let wait = 0;
      let retryError;
      let authFailed = false;
      try {
        const first = entriesToSend[0];
        const response = await fetch(batch ? batchEndpoint : createEndpoint, {
          method: 'POST', credentials: 'same-origin', signal: controller.signal,
          body: batch ? JSON.stringify({ _token, entries: entriesToSend.map((entry) => ({
            ...fields(entry), idempotencyKey: entry.idempotencyKey || entry.localId,
          })) }) : new URLSearchParams({ ...fields(first), _token }),
          headers: batch ? { Accept: 'application/json', 'Content-Type': 'application/json' }
            : { Accept: 'application/json', 'Idempotency-Key': first.idempotencyKey || first.localId },
        });
        if (batch && [404, 405].includes(response.status)) {
          batchSupported = false;
          fallback = true;
        } else {
          wait = retryAfter(response);
          const data = await response.json().catch(() => null);
          if (response.status === 410) {
            results = entriesToSend.map(deletedResponse);
          } else if (authStatuses.includes(response.status)) {
            authFailed = true;
            results = entriesToSend.map(() => failedResponse({ errorKey: authError }, response.status));
          } else if (validationStatuses.includes(response.status)) {
            results = entriesToSend.map(() => failedResponse(data, response.status));
          } else if (response.ok && !batch) {
            results = [confirmedResponse(data, false)];
          } else if (response.ok && Array.isArray(data?.results) && data.results.length === entriesToSend.length) {
            results = data.results.map((item) => {
              if (item?.status === 410 || item?.errorKey === receiptGone) return deletedResponse();
              return item?.outcome === 'invalid' ? failedResponse(item) : confirmedResponse(item, true);
            });
          } else if (!response.ok) {
            retryError = { errorKey: text(data?.errorKey), error: text(data?.error), errorParameters: data?.errorParameters };
          }
        }
      } catch (_) { /* Network errors and timeouts use the same retry policy. */ }
      finally {
        clearTimeout(timeout);
        submissionController = undefined;
      }
      if (!pageActive || requestLifecycle !== lifecycle) return;
      if (authFailed) formRejected = true;

      const now = Date.now();
      const jitter = Math.floor(Math.random() * maxJitter);
      const updates = new Map(entriesToSend.map((entry, index) => {
        const backoff = Math.min(maxBackoff - maxJitter, minBackoff * 2 ** (entry.attempts - 1));
        const result = fallback ? { saveState: 'waiting', attempts: entry.attempts - 1, retryAt: 0 } : results?.[index] || {
          ...retryError, saveState: 'waiting', retryAt: now + Math.max(backoff, wait) + jitter,
        };
        return [entry.localId, { attempt: entry.attempts, result }];
      }));
      await refreshOutbox((items) => {
        const updated = items.map((item) => {
          const update = updates.get(item.localId);
          return item.saveState === 'sending' && item.attempts === update?.attempt
            ? { ...item, manualRetry: fallback && item.manualRetry, ...update.result } : item;
        });
        const expired = updated.filter((item) => item.saveState === 'confirmed').slice(0, -maxEntries);
        return updated.filter((item) => !expired.includes(item));
      }, { ids, sequence });
      if (authFailed && pageActive && requestLifecycle === lifecycle) notice.textContent = t(authError);
    }

    async function drainOutbox() {
      if (!pageActive || draining) return;
      if (activityActionPending) { scheduleOutbox(500); return; }
      draining = true;
      let nextDelay = null;
      try {
        const items = await (recoverOutboxOnDrain ? recoverOutbox() : refreshOutbox());
        recoverOutboxOnDrain = false;
        if (!items.some((entry) => ['waiting', 'sending'].includes(entry.saveState))) return;
        nextDelay = await withOutboxLock('sender', async () => {
          if (!pageActive || activityActionPending) return 500;
          const sending = [];
          let delay = null;
          await refreshOutbox((items) => {
            const now = Date.now();
            const online = navigator.onLine !== false;
            const selected = new Map();
            for (const item of items) {
              if (!['waiting', 'sending'].includes(item.saveState)) continue;
              const deadline = item.saveState === 'waiting' && item.manualRetry ? Infinity : automaticRetryDeadline(item);
              if (deadline <= now) {
                selected.set(item.localId, {
                  ...item, saveState: 'manual-review', retryAt: 0, manualRetry: false,
                  errorKey: manualReviewError, errorParameters: undefined,
                });
                continue;
              }
              const sendAt = !online ? Infinity : item.saveState === 'waiting' ? item.retryAt : now;
              if (!online || sendAt > now) {
                const remaining = Math.min(deadline, sendAt) - now;
                if (Number.isFinite(remaining)) delay = delay === null ? remaining : Math.min(delay, remaining);
                continue;
              }
              const next = {
                ...item, saveState: 'sending', failureStatus: undefined, errorKey: '', error: '', errorParameters: undefined,
                firstSentAt: firstSentTime(item) ?? now,
                attempts: (Number(item.attempts) || 0) + 1,
              };
              sending.push(next);
              selected.set(item.localId, next);
              if (sending.length >= (batchSupported ? batchLimit : 1)) break;
            }
            saving = sending.length > 0;
            return selected.size ? items.map((item) => selected.get(item.localId) || item) : items;
          });
          if (sending.length && pageActive) {
            await sendOutboxEntries(sending);
            return 0;
          }
          return delay;
        }, await database);
        if (nextDelay === false) nextDelay = 750;
      } catch (_) {
        showOutboxStorageError();
        nextDelay = 2000;
      } finally {
        draining = saving = false;
        if (pageActive) {
          renderActivity();
          if (nextDelay !== null) scheduleOutbox(nextDelay);
        }
      }
    }

    function confirmDuplicate(confirm, message = duplicateNotice) {
      const button = element('button', t('Trotzdem senden'), 'lbb-btn lbb-btn--small');
      button.type = 'button';
      button.addEventListener('click', confirm);
      notice.replaceChildren(t(message) + ' ', button);
    }

    async function submitDraft(confirmed = false) {
      const submitted = draft();
      if (configurationEdit) {
        await saveConfiguration(submitted);
        return;
      }
      if (/^(?!https?:)[a-z][a-z0-9+.-]*:\/\//i.test(submitted.url.trim())) {
        urlFeedback('Die URL oder ihre Domain ist ungültig.', true);
        return;
      }
      const { submit, review, reject } = classifyIntakeText(submitted.url, 'form');
      const url = submit[0]?.url;
      if (url && url !== submitted.url) {
        // Literal spaces were encoded: show and store exactly the URL that is sent.
        urlInput.value = url;
        submitted.url = url;
        persist();
      }
      if (!url) {
        if (review.length) insertUrls({ submit, review, reject }, 'Die URL oder ihre Domain ist ungültig.');
        else if (reject.length) urlFeedback('Die URL oder ihre Domain ist ungültig.', true);
        return;
      }
      const replaces = editingId;
      if (replaces && submittingEdit) return;
      clearUrlStatus();
      const allowDuplicate = confirmed;
      const confirmSubmission = () => {
        if (urlInput.value === url && form.reportValidity()) submitDraft(true);
      };
      if (!allowDuplicate && knownUrls(replaces).has(url)) {
        confirmDuplicate(confirmSubmission);
        return;
      }

      const original = openOutboxEntries().find((entry) => entry.localId === replaces);
      const unchanged = original && ['url', 'notes', 'payload', 'declaredType'].every((key) => original[key] === (key === 'url' ? url : submitted[key]));
      const pending = { ...newEntry({ ...submitted, url }), replaces, allowDuplicate };
      if (replaces) {
        submittingEdit = true;
        let skipped;
        try {
          skipped = unchanged ? await updateFailed(original, true) : await enqueue([pending], null);
        } finally {
          submittingEdit = false;
        }
        if (editingId !== replaces || Object.entries(draft()).some(([key, value]) => value !== submitted[key])) return;
        if (skipped === 'confirmed' || skipped === 'missing') {
          confirmDuplicate(() => {
            if (editingId !== replaces || urlInput.value !== url || !form.reportValidity()) return;
            editingId = undefined;
            submitDraft(true);
          }, 'Bereits gesendet – Entwurf als neuen Eintrag senden?');
        } else if (skipped === 'deleted') {
          editingId = undefined;
          persist();
          notice.textContent = t('Der Fall wurde entfernt. Dein Entwurf bleibt für eine neue Erfassung erhalten.');
        } else if (skipped === 'duplicate') {
          confirmDuplicate(confirmSubmission);
        } else if (skipped === 'waiting' || skipped === 'sending') {
          notice.textContent = t('Der Eintrag wird bereits gesendet. Dein Entwurf bleibt erhalten.');
        }
        if (skipped) return;
      } else {
        enqueue([pending], () => {
          // Another tab may have queued this URL before the outbox transaction.
          if (!urlInput.value && !notesInput.value && payloadInput.value === submitted.payload
            && declaredType(declaredTypeInput?.value) === submitted.declaredType) {
            urlInput.value = submitted.url;
            notesInput.value = submitted.notes;
            editingId = replaces;
            persist();
          }
          confirmDuplicate(() => {
            if (urlInput.value === url) {
              if (form.reportValidity()) submitDraft(true);
            } else {
              notice.textContent = '';
              enqueue([{ ...pending, allowDuplicate: true }]);
            }
          });
        });
      }
      notice.textContent = '';
      editingId = undefined;
      urlInput.value = '';
      notesInput.value = '';
      persist();
      urlInput.focus();
    }

    async function saveConfiguration(submitted) {
      if (savingConfiguration) return;
      const edit = configurationEdit;
      const version = lifecycle;
      const current = () => pageActive && lifecycle === version && configurationEdit === edit;
      const changes = { expectedPrevious: {} };
      for (const [key, field] of [['notes', 'annotate'], ['payload', 'payload'], ['declaredType', 'declaredType']]) {
        if (submitted[key] !== edit.initial[key]) {
          changes[field] = submitted[key];
          changes.expectedPrevious[field] = edit.previous?.[key] ?? edit.initial[key];
        }
      }
      savingConfiguration = true;
      submitButton.disabled = true;
      notice.textContent = t('Änderungen werden gespeichert …');
      try {
        const { data, confirmed } = await requestConfiguration(edit.id, changes);
        if (!current()) return;
        if (!confirmed) return configurationError(data, edit.id);
        const snapshot = configurationSnapshot(data);
        const saved = snapshot.initial;
        for (const entry of [...entries, ...activityEntries]) {
          if (entry.findingId === edit.id) Object.assign(entry, saved);
        }
        if (sameDraft(submitted)) {
          closeConfiguration();
        } else {
          if (notesInput.value === submitted.notes) notesInput.value = saved.notes;
          if (payloadInput.value === submitted.payload) payloadInput.value = saved.payload;
          if (declaredTypeInput.value === submitted.declaredType) declaredTypeInput.value = saved.declaredType;
          edit.initial = saved;
          edit.previous = snapshot.previous;
        }
        persist();
        render();
        notice.textContent = t('Änderungen am Fall gespeichert.');
        refreshActivity({ force: true });
      } catch (_) {
        if (current()) configurationError(null, edit.id);
      } finally {
        savingConfiguration = false;
        submitButton.disabled = false;
      }
    }

    form.addEventListener('submit', (event) => {
      event.preventDefault();
      submitDraft();
    });

    function checkBatch(rows = batchRows) {
      if (rows.length === 0) return [];
      const known = knownUrls();
      const seen = new Set();
      return rows.map((row) => {
        const { submit, review } = classifyIntakeText(row.value, 'batch-release');
        const url = (submit[0] ?? review[0])?.url;
        const repeated = seen.has(url);
        if (url) seen.add(url);
        return { row, url, approved: submit.length > 0, repeated, duplicate: row.knownDuplicate || known.has(url) };
      });
    }

    function batchRowView(row) {
      if (batchViews.has(row)) return batchViews.get(row);
      const item = element('li');
      const input = element('input');
      input.inputMode = 'url';
      input.spellcheck = false;
      input.value = row.value;
      const status = element('span', undefined, 'studio-status');
      status.id = 'intake-batch-row-' + ++batchRowId;
      input.setAttribute('aria-describedby', status.id);
      input.addEventListener('input', () => {
        row.value = input.value;
        row.error = '';
        row.knownDuplicate = false;
        row.normalized = false;
        renderBatch();
      });
      input.addEventListener('keydown', (event) => {
        if (event.key === 'Enter') event.preventDefault();
      });
      const remove = element('button', t('Entfernen'), 'lbb-btn lbb-btn--small');
      remove.type = 'button';
      remove.addEventListener('click', () => {
        const index = batchRows.indexOf(row);
        batchRows.splice(index, 1);
        renderBatch();
        persist();
        const next = batchViews.get(batchRows[index] || batchRows[index - 1])?.remove;
        (next || batchFallback()).focus();
        batchStatus.textContent = t('Zeilen in der Prüfliste: {count}.', { count: batchRows.length });
      });
      item.append(input, remove, status);
      const view = { item, input, remove, status };
      batchViews.set(row, view);
      return view;
    }

    const batchFallback = () => !batchPanel.hidden && !batchCancel.hidden && !batchCancel.disabled ? batchCancel : urlInput;

    function renderBatch() {
      const cancelFocused = document.activeElement === batchCancel;
      const unsent = new Set(openOutboxEntries().filter((entry) => entry.saveState === 'waiting' && entry.attempts === 0).map((entry) => entry.localId));
      for (const id of batchPending.keys()) {
        if (!unsent.has(id)) batchPending.delete(id);
      }
      batchCancel.hidden = batchPending.size === 0;
      batchCancel.disabled = cancelingBatch;
      batchPanel.hidden = Boolean(configurationEdit) || (batchRows.length === 0 && batchCancel.hidden);
      if (cancelFocused && batchCancel.hidden) (batchPanel.hidden ? urlInput : batchTitle).focus();
      batchOptions.hidden = Boolean(configurationEdit) || batchRows.length === 0;
      singleOptions.hidden = !batchOptions.hidden;
      batchClear.hidden = batchRows.length === 0;
      batchSubmit.hidden = batchRows.length === 0;
      const checked = checkBatch();
      const count = checked.filter(({ url, repeated, duplicate }) => url && !repeated && !duplicate).length;
      batchSubmit.textContent = count ? t('Alle hinzufügen ({count})', { count }) : t('Alle hinzufügen');
      batchSubmit.disabled = count === 0;
      const items = checked.map(({ row, url, approved, repeated, duplicate }, index) => {
        const { item, input, remove, status } = batchRowView(row);
        input.setAttribute('aria-label', t('URL in Zeile {line}', { line: index + 1 }));
        remove.setAttribute('aria-label', t('Zeile {line} entfernen', { line: index + 1 }));
        input.setAttribute('aria-invalid', String(!url));
        if (!url || (row.error && !repeated && !duplicate)) {
          status.textContent = url ? t(row.error) : t('Die URL oder ihre Domain ist ungültig.');
          status.dataset.tone = 'error';
        } else {
          const label = repeated ? 'Doppelt in der Prüfliste' : duplicate ? 'Schon vorhanden'
            : !approved ? 'URL kann normalisiert werden.' : row.normalized ? 'URL normalisiert. Erneut hinzufügen.' : 'Neu';
          status.textContent = t(label);
          status.dataset.tone = repeated || duplicate || !approved || row.normalized ? 'pending' : 'success';
        }
        return item;
      });
      if (items.length !== batchList.children.length || items.some((item, index) => item !== batchList.children[index])) {
        batchList.replaceChildren(...items);
      }
    }

    batchClear.addEventListener('click', () => {
      batchRows = [];
      renderBatch();
      persist();
      urlInput.focus();
      batchStatus.textContent = t('Prüfliste geleert.');
    });

    batchCancel.addEventListener('click', async () => {
      if (cancelingBatch) return;
      cancelingBatch = true;
      batchCancel.disabled = true;
      const candidates = new Map(batchPending);
      const cancelled = [];
      try {
        await refreshOutbox((items) => items.filter((entry) => {
          if (!candidates.has(entry.localId) || entry.saveState !== 'waiting' || entry.attempts !== 0) return true;
          cancelled.push(candidates.get(entry.localId));
          return false;
        }));
        batchRows.unshift(...cancelled);
        batchStatus.textContent = t('{count} URLs zurück in der Prüfliste.', { count: cancelled.length });
        persist();
      } catch (_) {
        showOutboxStorageError();
      } finally {
        cancelingBatch = false;
        renderBatch();
        (!batchPanel.hidden && batchRows.length ? batchTitle : batchFallback()).focus();
      }
    });

    function submitBatch(rows, focusTarget) {
      if (configurationEdit) return false;
      const checked = checkBatch(rows).filter(({ url, repeated, duplicate }) => url && !repeated && !duplicate);
      const queue = checked.filter(({ approved }) => approved);
      const normalizable = checked.filter(({ approved }) => !approved);
      const normalizationMessage = normalizable.length
        ? t('{count} URLs normalisiert. Prüfe die Änderungen und füge sie erneut hinzu.', { count: normalizable.length })
        : '';
      for (const { row, url } of normalizable) {
        // Show a changed URL in the checklist before it can be approved.
        row.value = url;
        row.error = '';
        row.normalized = true;
        batchRowView(row).input.value = url;
      }
      if (!queue.length) {
        renderBatch();
        persist();
        if (normalizationMessage) {
          batchStatus.textContent = normalizationMessage;
          batchRowView(normalizable[0].row).input.focus();
        }
        return false;
      }
      const submitted = draft();
      const queued = new Set(queue.map(({ row }) => row));
      batchRows = batchRows.filter((row) => !queued.has(row));
      const pending = queue.map(({ row, url }) => {
        const entry = newEntry({ ...submitted, url });
        batchPending.set(entry.localId, row);
        return entry;
      });
      enqueue(pending);
      persist();
      const queuedMessage = t('{count} URLs in der Ausgangswarteschlange.', { count: queue.length });
      batchStatus.textContent = [queuedMessage, normalizationMessage].filter(Boolean).join(' ');
      (focusTarget ?? (batchRows.length ? batchTitle : batchFallback())).focus();
      return true;
    }

    batchSubmit.addEventListener('click', (event) => {
      if (event.detail <= 1) submitBatch(batchRows);
    });

    function canAutoSubmitPaste() {
      return pastePreference.checked && !urlInput.value && !(options.open && (payloadInput.value !== payloadInput.defaultValue
        || notesInput.value !== notesInput.defaultValue || declaredType(declaredTypeInput?.value) !== 'unclassified'));
    }

    function clearUrlStatus() {
      clipboardRead = undefined;
      urlStatus.textContent = '';
      delete urlStatus.dataset.tone;
    }

    function urlFeedback(message, error = false) {
      urlStatus.dataset.tone = error ? 'error' : 'success';
      urlStatus.textContent = t(message);
      urlInput.focus();
    }

    function insertUrls({ submit, review, reject }, emptyMessage, keepRejectedText = false, protectDraft = false) {
      clearUrlStatus();
      const values = [...submit, ...review, ...reject].sort((first, second) => first.index - second.index);
      if (values.length > 1) {
        notice.textContent = '';
        const needsReview = new Set(review);
        const rows = values.map((item) => ({
          value: item.url ?? item.value,
          error: needsReview.has(item) ? 'URL vor dem Hinzufügen prüfen.' : '',
          knownDuplicate: false,
        }));
        batchRows.push(...rows);
        if (submit.length && submitBatch(rows, urlInput)) return;
        renderBatch();
        persist();
        batchStatus.textContent = t('Zeilen in der Prüfliste: {count}.', { count: batchRows.length });
        if (!submit.length && !review.length && emptyMessage) urlFeedback(emptyMessage, true);
        batchTitle.focus();
        return;
      }
      if (!submit.length && !review.length) {
        // Keep a single unrecognised line visible for correction; never drop pasted text.
        if (keepRejectedText && values.length === 1 && !urlInput.value) urlInput.value = values[0].value;
        if (emptyMessage) urlFeedback(emptyMessage, true);
        return;
      }
      if (protectDraft && !mayReplaceDraft({ url: values[0].url })) return;
      notice.textContent = '';
      urlInput.value = values[0].url;
      if (submit.length) form.requestSubmit(submitButton);
      else {
        persist();
        urlFeedback('URL ins Feld übernommen.');
      }
    }

    async function readClipboard(source) {
      if (clipboardRead) return;
      clearUrlStatus();
      const request = { draft: draft() };
      clipboardRead = request;
      let value;
      try {
        if (window.isSecureContext) value = await navigator.clipboard?.readText?.();
      } catch (_) { /* Browsers can deny clipboard reads. */ }
      if (clipboardRead !== request) return;
      clipboardRead = undefined;
      if (!sameDraft(request.draft) || !pageActive || configurationEdit) return;
      if (source === 'clipboard-fallback' && !batchPanel.hidden) return;
      if (typeof value !== 'string') {
        // Once a site's clipboard read was blocked, browsers stop asking; say where to allow it again.
        let state;
        try { state = (await navigator.permissions?.query?.({ name: 'clipboard-read' }))?.state; } catch (_) { /* Firefox has no clipboard-read permission. */ }
        urlFeedback(state === 'denied'
          ? 'Der Browser blockiert die Zwischenablage für diese Seite. Klicke links in der Adressleiste auf das Seitensymbol, setze „Zwischenablage“ auf „Zulassen“ und lade neu. Strg+V funktioniert immer.'
          : 'Erlaube den Zugriff auf die Zwischenablage, wenn der Browser fragt (in Firefox auf „Einfügen“ klicken), oder füge mit Strg+V ein.', true);
        return;
      }
      insertUrls(classifyIntakeText(value, source), 'Die Zwischenablage enthält keine gültige URL.', false, source === 'clipboard-button');
    }

    submitButton.addEventListener('click', (event) => {
      if (urlInput.value) {
        // A second click can land after the first clipboard read filled the field.
        if (event.detail > 1) event.preventDefault();
      } else if (event.detail > 0 && batchPanel.hidden) {
        event.preventDefault();
        readClipboard('clipboard-fallback');
      }
    });
    if (/\bFirefox\//.test(navigator.userAgent)) {
      // Firefox asks with a "Paste" menu on every button read; say how to avoid it.
      clipboardButton.title = t('Firefox zeigt beim Button jedes Mal ein „Einfügen“-Menü. Ohne Menü: Strg+V mit „Absenden bei Strg+V“ nutzen, oder in about:config dom.events.testing.asyncClipboard auf true setzen (gilt für alle Seiten). Chrome und Chromium fragen nur beim ersten Mal.');
    }
    clipboardButton.addEventListener('click', (event) => {
      if (event.detail <= 1) readClipboard('clipboard-button');
    });

    urlField.addEventListener('dragover', (event) => {
      if (!event.dataTransfer.types.some((type) => type === 'text/plain' || type === 'text/uri-list')) return;
      event.preventDefault();
      event.dataTransfer.dropEffect = 'copy';
      urlField.dataset.dragOver = '';
    });
    urlField.addEventListener('dragleave', (event) => {
      if (!urlField.contains(event.relatedTarget)) delete urlField.dataset.dragOver;
    });
    urlField.addEventListener('drop', (event) => {
      delete urlField.dataset.dragOver;
      const links = event.dataTransfer.getData('text/uri-list').split(/\r\n?|\n/)
        .filter((line) => !line.startsWith('#')).join('\n');
      const value = links.trim() ? links : event.dataTransfer.getData('text/plain');
      if (!value) return;
      event.preventDefault();
      if (configurationEdit) return;
      insertUrls(classifyIntakeText(value, 'drop'), 'Der abgelegte Text enthält keine gültige URL.', false, true);
    });

    const isPasteKey = (event) => event.key.toLowerCase() === 'v';
    function finishPasteShortcut(shortcut) {
      if (!shortcut?.submit) return;
      clearTimeout(shortcut.timer);
      const submit = shortcut.submit;
      shortcut.submit = undefined;
      submit();
    }
    document.addEventListener('keydown', (event) => {
      if (!isPasteKey(event)) return;
      if (event.repeat) {
        if (pasteShortcut?.handled) event.preventDefault();
      } else {
        const modifier = event.metaKey ? 'Meta' : event.ctrlKey ? 'Control' : null;
        pasteShortcut = modifier ? { modifier, handled: false } : undefined;
      }
    }, true);
    document.addEventListener('keyup', (event) => {
      if (!isPasteKey(event) && event.key !== pasteShortcut?.modifier) return;
      const shortcut = pasteShortcut;
      pasteShortcut = undefined;
      finishPasteShortcut(shortcut);
    }, true);
    window.addEventListener('blur', () => {
      const shortcut = pasteShortcut;
      pasteShortcut = undefined;
      finishPasteShortcut(shortcut);
    });

    function insertPastedUrls(event, classified, emptyMessage, keepRejectedText) {
      event.preventDefault();
      if (pasteShortcut?.handled) return;
      if (pasteShortcut) pasteShortcut.handled = true;
      if (!classified.submit.length) {
        insertUrls(classified, emptyMessage, keepRejectedText);
        const shortcut = pasteShortcut;
        if (shortcut) shortcut.timer = setTimeout(() => {
          if (pasteShortcut === shortcut) pasteShortcut = undefined;
        }, 200);
        return;
      }
      const snapshot = draft();
      const version = lifecycle;
      const submit = () => {
        if (!pageActive || lifecycle !== version || configurationEdit || !sameDraft(snapshot)) return;
        const urls = canAutoSubmitPaste() ? classified : { ...classified, submit: [], review: classified.submit };
        insertUrls(urls, emptyMessage, keepRejectedText);
      };
      const shortcut = pasteShortcut;
      if (shortcut) {
        shortcut.submit = submit;
        // Some platforms omit both keyups. Release only this shortcut when it times out.
        shortcut.timer = setTimeout(() => {
          if (pasteShortcut === shortcut) pasteShortcut = undefined;
          finishPasteShortcut(shortcut);
        }, 200);
      } else setTimeout(submit, 150);
    }

    urlInput.addEventListener('paste', (event) => {
      if (configurationEdit) { event.preventDefault(); return; }
      if (event.defaultPrevented) return;
      const value = event.clipboardData?.getData('text/plain');
      if (!value) return;
      const classified = classifyIntakeText(value, canAutoSubmitPaste() ? 'field-paste' : 'field-paste-review');
      // In a filled field a single pasted string can be a native edit to the URL.
      if (urlInput.value && classified.submit.length + classified.review.length + classified.reject.length <= 1) return;
      insertPastedUrls(event, classified, 'Die Zwischenablage enthält keine gültige URL.', true);
    });

    document.addEventListener('paste', (event) => {
      if (event.defaultPrevented || !(event.target instanceof Element) || !canAutoSubmitPaste()) return;
      const target = event.target;
      // A dialog owns paste even when focus is on one of its buttons.
      if (document.querySelector('dialog[open], [role="dialog"][aria-modal="true"]')
        || target.closest('dialog, [role="dialog"], iframe')) return;
      if (target.isContentEditable || target.closest('input, textarea, select, [contenteditable]:not([contenteditable="false"])')) return;
      const value = event.clipboardData?.getData('text/plain') || '';
      let classified = classifyIntakeText(value, 'background-paste');
      if (!classified.submit.length && !classified.review.length) {
        classified = classifyIntakeText(value, 'field-paste-review');
        if (classified.review.length + classified.reject.length < 2) return;
      }
      insertPastedUrls(event, classified);
    });

    pastePreference.checked = savedPastePreference;
    pastePreference.addEventListener('change', async () => {
      if (savingPastePreference) return;
      savingPastePreference = true;
      preferenceStatus.textContent = '';
      try {
        while (pastePreference.checked !== savedPastePreference) {
          const enabled = pastePreference.checked;
          const value = enabled ? '1' : '0';
          const response = await fetch('/intake/paste-preference', {
            method: 'POST', credentials: 'same-origin', keepalive: true,
            body: new URLSearchParams({ _token: pastePreference.dataset.csrf, paste_submit: value }),
          });
          if (response.status !== 204) throw new Error('Paste preference save failed');
          savedPastePreference = enabled;
          root.dataset.intakePasteSubmit = value;
        }
      } catch (_) {
        pastePreference.checked = savedPastePreference;
        preferenceStatus.textContent = t('Die Einstellung konnte nicht gespeichert werden.');
      } finally {
        savingPastePreference = false;
      }
    });

    urlInput.addEventListener('input', () => {
      if (!urlInput.value.trim()) editingId = undefined;
      clearUrlStatus();
      notice.textContent = '';
    });
    form.addEventListener('input', persist);
    declaredTypeInput?.addEventListener('change', persist);
    const refreshVisible = ({ force = false } = {}) => {
      if (document.visibilityState !== 'visible') {
        clearTimeout(pollTimer);
        clearTimeout(activityTimer);
        return;
      }
      refreshAll = true;
      poll();
      refreshActivity({ force });
      wakeOutbox();
    };
    document.addEventListener('visibilitychange', refreshVisible);
    window.addEventListener('focus', refreshVisible);
    window.addEventListener('pageshow', (event) => {
      const historyNavigation = performance.getEntriesByType('navigation')[0]?.type === 'back_forward';
      if (!event.persisted && !historyNavigation) return;
      // Another page in this tab may have changed the shared draft/history.
      // Both BFCache and native history form restoration can revive stale values.
      // Re-read the shared state after the browser finishes restoring its DOM.
      lifecycle++;
      statusController?.abort();
      activityController?.abort();
      pendingActivityQuery = undefined;
      ++activitySequence;
      restoreState();
      renderConfiguration();
      clearUrlStatus();
      batchStatus.textContent = '';
      pageActive = true;
      recoverOutboxOnDrain = true;
      polling = false;
      activityActionPending = false;
      endSessionTarget = null;
      closePaceMenu();
      openChannel();
      notice.textContent = formRejected ? t(authError) : '';
      toasts.replaceChildren();
      updatePayloadLabel();
      render();
      refreshVisible();
    });
    window.addEventListener('pagehide', () => {
      persist();
      clipboardRead = undefined;
      pasteShortcut = undefined;
      lifecycle++;
      pageActive = false;
      clearTimeout(outboxTimer);
      submissionController?.abort();
      statusController?.abort();
      activityController?.abort();
      clearTimeout(pollTimer);
      clearTimeout(activityTimer);
      channel?.close();
      channel = null;
    });
    function openPaceMenu(option) {
      paceMenu.hidden = false;
      paceToggle.setAttribute('aria-expanded', 'true');
      option.focus({ preventScroll: true });
    }

    function closePaceMenu(restoreFocus = false) {
      if (paceMenu.hidden) return;
      paceMenu.hidden = true;
      paceToggle.setAttribute('aria-expanded', 'false');
      if (restoreFocus) paceToggle.focus({ preventScroll: true });
    }

    const paceSettings = paceToggle.parentElement;
    paceToggle.addEventListener('click', () => {
      if (paceMenu.hidden) openPaceMenu(paceOptions[0]);
      else closePaceMenu(true);
    });
    paceToggle.addEventListener('keydown', (event) => {
      if (!['ArrowDown', 'ArrowUp'].includes(event.key)) return;
      event.preventDefault();
      openPaceMenu(event.key === 'ArrowDown' ? paceOptions[0] : paceOptions.at(-1));
    });
    paceMenu.addEventListener('click', (event) => {
      const option = event.target.closest('[role="menuitemradio"]');
      if (!option) return;
      closePaceMenu(true);
      if (option.getAttribute('aria-checked') === 'true') return;
      pacePeriod = option.dataset.intakePeriod ?? pacePeriod;
      paceMinutes = option.dataset.intakeMinutes ?? paceMinutes;
      syncPaceOptions();
      persistPreferences();
      refreshActivity();
    });
    paceMenu.addEventListener('keydown', (event) => {
      if (event.key === 'Escape' || event.key === 'Tab') {
        if (event.key === 'Escape') event.preventDefault();
        closePaceMenu(true);
      } else if (['ArrowUp', 'ArrowDown', 'Home', 'End'].includes(event.key)) {
        event.preventDefault();
        const index = paceOptions.indexOf(event.target);
        const next = event.key === 'Home' ? 0 : event.key === 'End' ? paceOptions.length - 1
          : (index + (event.key === 'ArrowUp' ? -1 : 1) + paceOptions.length) % paceOptions.length;
        paceOptions[next].focus();
      }
    });
    paceSettings.addEventListener('focusout', (event) => {
      if (!paceSettings.contains(event.relatedTarget)) closePaceMenu();
    });
    document.addEventListener('pointerdown', (event) => {
      if (!paceSettings.contains(event.target)) closePaceMenu();
    });
    if (sessionOnly) {
      sessionOnly.addEventListener('change', () => {
        persistPreferences();
        refreshActivity();
      });
      const cancelEndSession = () => {
        endSessionTarget = null;
        renderActivity();
        endSessionButton.focus({ preventScroll: true });
      };
      endSessionButton?.addEventListener('click', () => {
        if (!activitySnapshot?.activeSession || saving || activityActionPending) return;
        endSessionTarget = { id: activitySnapshot.activeSession.id, generation: knownGeneration };
        renderActivity();
        cancelEndSessionButton.focus({ preventScroll: true });
      });
      confirmEndSessionButton?.addEventListener('click', () => {
        if (!endSessionTarget || saving || activityActionPending) return;
        endSessionTarget = null;
        void changeSession('end');
      });
      cancelEndSessionButton?.addEventListener('click', cancelEndSession);
      document.addEventListener('keydown', (event) => {
        if (event.key !== 'Escape' || event.defaultPrevented || !endSessionTarget) return;
        event.preventDefault();
        cancelEndSession();
      });
      resumeSessionButton?.addEventListener('click', () => changeSession('resume'));
    }
    function openChannel() {
      if (channel) return;
      try {
        channel = new BroadcastChannel('librebugbounty.intake.activity');
        channel.addEventListener('message', (event) => {
          if (event.data?.type === 'activity') refreshActivity({ force: true });
          if (event.data?.type === 'outbox') wakeOutbox();
        });
      } catch (_) { /* Focus and periodic refresh still synchronize tabs. */ }
    }
    openChannel();
    window.addEventListener('storage', (event) => {
      if (event.key === outboxKey || event.key === outboxKey + '.signal') wakeOutbox();
    });
    window.addEventListener('online', wakeOutbox);
    try {
      const pending = JSON.parse(sessionStorage.getItem(journalKey) || '[]');
      const journalEntries = pending.map(restoreOutboxEntry);
      enqueue(journalEntries.filter((entry) => entry.saveState === 'waiting'));
      journalEntries.filter(needsAttention).forEach((entry) => staged.set(entry.localId, entry));
      persistJournal();
    } catch (_) { /* A malformed handoff cannot prevent reading the outbox. */ }
    wakeOutbox();
    function setErrorFilter() {
      persist();
      render();
    }
    errorsOnly.addEventListener('change', setErrorFilter);
    const closeOtherRowDetails = (current) => {
      for (const details of list.querySelectorAll('.intake-row-details[open]')) {
        if (details !== current) closeRowDetails(details, false);
      }
    };
    list.addEventListener('click', (event) => {
      const summary = event.target.closest?.('.intake-row-details > summary');
      if (!summary) return;
      event.preventDefault();
      const details = summary.parentElement;
      const opening = !details.open;
      if (opening) closeOtherRowDetails(details);
      details.open = opening;
      summary.focus({ preventScroll: true });
    });
    list.addEventListener('toggle', (event) => {
      const details = event.target;
      if (details.open && details.matches('.intake-row-details')) closeOtherRowDetails(details);
    }, true);
    document.addEventListener('click', (event) => {
      const details = list.querySelector('.intake-row-details[open]');
      if (!details || details.contains(event.target) || !(event.target instanceof Element)) return;
      const summary = event.target.closest('.intake-row-details > summary');
      if (summary && list.contains(summary)) return;
      const focused = document.activeElement;
      const clickedFocusable = focused === event.target || focused?.tabIndex >= 0 || focused?.isContentEditable;
      closeRowDetails(details, !clickedFocusable || details.contains(focused));
    });
    document.addEventListener('keydown', (event) => {
      if (event.key !== 'Escape' || event.defaultPrevented) return;
      const details = list.querySelector('.intake-row-details[open]');
      if (!details) return;
      event.preventDefault();
      closeRowDetails(details);
    });
    refreshButton.addEventListener('click', () => refreshVisible({ force: true }));
    root.querySelector('[data-intake-history-actions]').hidden = false;
    root.querySelector('[data-intake-shortcuts]').hidden = false;
    updatePayloadLabel();
    render();
    poll();
    refreshActivity();
  }
})();
