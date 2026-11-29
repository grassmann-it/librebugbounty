(() => {
  'use strict';

  const bulk = document.querySelector('[data-inventory-bulk]');
  if (!bulk) return;

  const root = bulk.closest('main');
  const rows = [...root.querySelectorAll('[data-inventory-row]')];
  const selectPage = root.querySelector('[data-inventory-select-page]');
  const dialog = root.querySelector('[data-inventory-bulk-dialog]');
  const title = dialog.querySelector('[data-inventory-bulk-title]');
  const close = dialog.querySelector('[data-inventory-bulk-close]');
  const progressPanel = dialog.querySelector('[data-inventory-bulk-progress-panel]');
  const progress = progressPanel.querySelector('[data-inventory-bulk-progress]');
  const progressText = progressPanel.querySelector('[data-inventory-bulk-progress-text]');
  const summary = dialog.querySelector('[data-inventory-bulk-summary]');
  const results = dialog.querySelector('[data-inventory-bulk-results]');
  const count = bulk.querySelector('[data-inventory-selection-count]');
  const exportForm = bulk.querySelector('[data-inventory-selection-export]');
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
    if (selectPage) {
      selectPage.checked = visibleSelected === rows.length && rows.length !== 0;
      selectPage.indeterminate = visibleSelected > 0 && visibleSelected < rows.length;
    }
    bulk.hidden = selection.size === 0;
    const hidden = selection.size - visibleSelected;
    count.textContent = hidden
      ? t('{count} ausgewählt · {hidden} davon ausgeblendet', { count: number(selection.size), hidden: number(hidden) })
      : t('{count} ausgewählt', { count: number(selection.size) });
    if (!storage) count.textContent += ' · ' + t('Auswahl nur auf dieser Seite verfügbar.');
    exportForm.elements.ids.value = JSON.stringify([...selection.keys()]);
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
  if (selectPage) {
    selectPage.hidden = false;
    selectPage.addEventListener('change', () => {
      for (const row of rows) select(row, selectPage.checked);
      changed();
    });
  }

  function show(label, button, processing) {
    opener = button;
    title.textContent = label;
    progressPanel.hidden = !processing;
    close.disabled = processing;
    results.replaceChildren();
    dialog.showModal();
    title.focus();
  }

  function addRow(id, domain, message) {
    const li = document.createElement('li');
    const link = document.createElement('a');
    const params = new URLSearchParams({ return_to: exportForm.elements.return_to.value });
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

  async function runOne(id) {
    const url = '/findings/' + encodeURIComponent(id) + '/screenshots';
    const fields = { _token: bulk.dataset.screenshotToken };
    try {
      const response = await fetch(url, {
        method: 'POST',
        headers: { Accept: 'application/json' },
        body: new URLSearchParams(fields),
        redirect: 'error',
      });
      const data = await response.json();
      const outcomes = ['queued', 'present'];
      if (typeof data.message !== 'string' || (!response.ok && !['unavailable', 'unknown'].includes(data.result))
          || (response.ok && !outcomes.includes(data.result))) throw new Error();
      return data;
    } catch {
      return { result: 'unknown', message: t('Ergebnis unbekannt. Prüfe den Fall vor einem erneuten Versuch.') };
    }
  }

  async function run(button) {
    active = true;
    const pending = [...selection];
    const outcomes = { queued: 0, present: 0, unavailable: 0, unknown: 0 };
    const update = value => {
      progress.value = value;
      progressText.textContent = t('{done} von {total} bearbeitet', { done: number(value), total: number(pending.length) });
    };
    progress.max = pending.length;
    update(0);
    summary.textContent = '';
    show(button.textContent.trim(), button, true);
    let processed = 0;
    for (const [id, domain] of pending) {
      const { result, message } = await runOne(id);
      outcomes[result]++;
      addRow(id, domain, message);
      update(++processed);
    }
    const labels = [
      ['{count} eingereiht', outcomes.queued],
      ['{count} bereits in der Warteschlange', outcomes.present],
      ['{count} nicht verfügbar', outcomes.unavailable],
      ['{count} mit unbekanntem Ergebnis', outcomes.unknown],
    ];
    summary.textContent = labels.filter(([, value]) => value > 0)
      .map(([label, value]) => t(label, { count: number(value) })).join(' · ');
    active = false;
    close.disabled = false;
    close.focus({ preventScroll: true });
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
      show(t('Ausgewählte Fälle'), button, false);
      for (const [id, domain] of selection) addRow(id, domain);
    } else {
      void run(button);
    }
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
