(() => {
  'use strict';

  const bulk = document.querySelector('[data-inventory-bulk]');
  if (!bulk) return;

  const root = bulk.closest('main');
  const rows = [...root.querySelectorAll('[data-inventory-row]')];
  const pageSelectors = root.querySelectorAll('[data-inventory-select-page]');
  const dialog = root.querySelector('[data-inventory-bulk-dialog]');
  const title = dialog.querySelector('[data-inventory-bulk-title]');
  const close = dialog.querySelector('[data-inventory-bulk-close]');
  const confirm = dialog.querySelector('[data-inventory-bulk-confirm]');
  const deferral = dialog.querySelector('[data-inventory-bulk-defer]');
  const reason = deferral.querySelector('[name="reason"]');
  const progressPanel = dialog.querySelector('[data-inventory-bulk-progress-panel]');
  const progress = progressPanel.querySelector('[data-inventory-bulk-progress]');
  const progressText = progressPanel.querySelector('[data-inventory-bulk-progress-text]');
  const summary = dialog.querySelector('[data-inventory-bulk-summary]');
  const results = dialog.querySelector('[data-inventory-bulk-results]');
  const count = bulk.querySelector('[data-inventory-selection-count]');
  const batchLimit = Number(bulk.dataset.batchLimit);
  const { t, number } = window.LibreBugBountyI18n;
  const storageKey = 'librebugbounty.inventory.selection.v1';
  const checkbox = row => row.querySelector('[data-inventory-select]');
  const idPattern = /^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/;
  let selection = new Map();
  let anchor = null;
  let active = false;
  let opener = null;
  let storage = true;

  function read() {
    try {
      const value = JSON.parse(sessionStorage.getItem(storageKey) || '[]');
      if (Array.isArray(value)) {
        selection = new Map(value.filter(entry => Array.isArray(entry) && entry.length === 2
          && typeof entry[0] === 'string' && idPattern.test(entry[0]) && typeof entry[1] === 'string'));
      }
    } catch {
      // A malformed browser value is replaceable on the next selection change.
    }
  }

  function persist() {
    try {
      sessionStorage.setItem(storageKey, JSON.stringify([...selection]));
      storage = true;
    } catch {
      storage = false;
    }
  }

  function render() {
    let visibleSelected = 0;
    for (const row of rows) {
      const checked = selection.has(row.dataset.findingId);
      checkbox(row).checked = checked;
      row.toggleAttribute('data-inventory-selected', checked);
      if (checked) visibleSelected++;
    }
    for (const selectPage of pageSelectors) {
      selectPage.checked = visibleSelected === rows.length && rows.length !== 0;
      selectPage.indeterminate = visibleSelected > 0 && visibleSelected < rows.length;
    }
    bulk.hidden = selection.size === 0;
    const hidden = selection.size - visibleSelected;
    count.textContent = hidden
      ? t('{count} ausgewählt · {hidden} davon ausgeblendet', { count: number(selection.size), hidden: number(hidden) })
      : t('{count} ausgewählt', { count: number(selection.size) });
    if (!storage) count.textContent += ' · ' + t('Auswahl nur auf dieser Seite verfügbar.');
    if (selection.size > batchLimit) {
      count.textContent += ' · ' + t('inventory.batch.limit_exceeded', { limit: number(batchLimit) });
    }
  }

  function select(row, checked) {
    const id = row.dataset.findingId;
    if (checked) selection.set(id, row.dataset.domain);
    else selection.delete(id);
  }

  function changed() {
    persist();
    render();
  }

  function range(row, checked) {
    const start = rows.indexOf(anchor || row);
    const end = rows.indexOf(row);
    for (const member of rows.slice(Math.min(start, end), Math.max(start, end) + 1)) select(member, checked);
    changed();
  }

  for (const row of rows) {
    checkbox(row).addEventListener('click', event => {
      const checked = event.currentTarget.checked;
      if (event.shiftKey) range(row, checked);
      else {
        select(row, checked);
        anchor = row;
        changed();
      }
    });
  }
  root.addEventListener('inventory-select-range', event => range(event.target, !checkbox(event.target).checked));
  for (const selectPage of pageSelectors) {
    selectPage.hidden = false;
    selectPage.closest('[data-inventory-page-selection]')?.removeAttribute('hidden');
    selectPage.addEventListener('change', () => {
      for (const row of rows) select(row, selectPage.checked);
      changed();
    });
  }

  function show(label, button, confirmDeferral = false) {
    opener = button;
    title.textContent = label;
    progressPanel.hidden = true;
    close.disabled = false;
    deferral.hidden = confirm.hidden = !confirmDeferral;
    results.replaceChildren();
    dialog.showModal();
    title.focus();
  }

  function addRow(id, domain, message) {
    const li = document.createElement('li');
    const link = document.createElement('a');
    const params = new URLSearchParams({ return_to: bulk.dataset.returnTo });
    link.href = '/findings/' + encodeURIComponent(id) + '?' + params;
    link.textContent = domain + ' · ' + id.slice(0, 8);
    li.append(link);
    if (message) {
      const status = document.createElement('span');
      status.textContent = message;
      li.append(status);
    }
    results.append(li);
  }

  function download(data) {
    const url = URL.createObjectURL(new Blob([JSON.stringify(data)], { type: 'application/json' }));
    const link = document.createElement('a');
    link.href = url;
    link.download = 'librebugbounty-findings.json';
    link.click();
    setTimeout(() => URL.revokeObjectURL(url), 60000);
  }

  async function run(action, button) {
    if (!dialog.open) show(button.textContent.trim(), button);
    active = true;
    deferral.hidden = confirm.hidden = true;
    title.focus();
    close.disabled = true;
    progressPanel.hidden = false;
    progress.hidden = false;
    progress.max = selection.size;
    progress.removeAttribute('value');
    progressText.textContent = t('{count} Fälle werden bearbeitet …', { count: number(selection.size) });
    summary.textContent = '';
    const body = { _token: bulk.dataset.batchToken, action, ids: [...selection.keys()] };
    if (action === 'defer') body.reason = reason.value;
    try {
      const response = await fetch('/findings/batch', {
        method: 'POST',
        headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
        body: JSON.stringify(body),
        redirect: 'error',
      });
      const data = await response.json();
      if (!response.ok && typeof data.error?.message === 'string') {
        summary.textContent = data.error.message;
        return;
      }
      if (!response.ok || !Array.isArray(data.results) || data.results.length !== body.ids.length
          || (action === 'export' && !data.export)) throw new Error();
      const outcomes = { applied: 0, skipped: 0, failed: 0 };
      for (const { id, status, message } of data.results) {
        outcomes[status]++;
        addRow(id, selection.get(id) ?? id, message);
      }
      progress.value = data.results.length;
      progressText.textContent = t('{done} von {total} bearbeitet', { done: number(data.results.length), total: number(body.ids.length) });
      summary.textContent = [
        t('{count} erfolgreich', { count: number(outcomes.applied) }),
        t('{count} übersprungen', { count: number(outcomes.skipped) }),
        t('{count} fehlgeschlagen', { count: number(outcomes.failed) }),
      ].join(' · ');
      if (action === 'export') download(data.export);
    } catch {
      summary.textContent = t('Ergebnis unbekannt. Prüfe die Fälle vor einem erneuten Versuch.');
    } finally {
      if (!progress.hasAttribute('value')) {
        progress.hidden = true;
        progressText.textContent = '';
      }
      active = false;
      close.disabled = false;
      close.focus({ preventScroll: true });
    }
  }

  bulk.addEventListener('click', event => {
    const button = event.target.closest('[data-inventory-bulk-action]');
    if (!button || active || selection.size === 0) return;
    const action = button.dataset.inventoryBulkAction;
    if (action === 'clear') {
      selection.clear();
      anchor = null;
      changed();
      (rows.find(row => row.hasAttribute('data-inventory-cursor')) || rows[0] || root.querySelector('[name="q"]'))?.focus();
    } else if (action === 'view') {
      show(t('Ausgewählte Fälle'), button);
      for (const [id, domain] of selection) addRow(id, domain);
    } else if (action === 'defer') {
      reason.value = 'other';
      show(t('Zurückstellen'), button, true);
    } else {
      void run(button);
    }
  });
  confirm.addEventListener('click', () => {
    if (!active) void run('defer', opener);
  });
  close.addEventListener('click', () => dialog.close());
  dialog.addEventListener('cancel', event => {
    if (active) event.preventDefault();
  });
  dialog.addEventListener('close', () => opener?.focus({ preventScroll: true }));
  window.addEventListener('pageshow', event => {
    if (event.persisted) {
      read();
      render();
    }
  });
  read();
  render();
})();
