(() => {
  'use strict';

  const root = document.querySelector('.studio-list-main');
  const menu = root?.querySelector('[data-inventory-menu]');
  if (!menu) return;

  const table = root.querySelector('.studio-inventory-table');
  const rows = [...table.querySelectorAll('[data-inventory-row]')];
  const items = [...menu.querySelectorAll('[role="menuitem"]')];
  const postForm = root.querySelector('[data-inventory-action-form]');
  const feedback = root.querySelector('[data-inventory-feedback]');
  const { t } = window.LibreBugBountyI18n;
  const shortcuts = window.LibreBugBountyShortcuts;
  const dialogs = new Map([...root.querySelectorAll('[data-inventory-dialog]')].map(dialog => [dialog.dataset.inventoryDialog, dialog]));
  const triggerFor = row => row.querySelector('[data-inventory-menu-trigger]');
  const selected = row => row.querySelector('[data-inventory-select]');
  const detailFor = row => row.querySelector('[data-inventory-open]').getAttribute('href');
  let cursor = null;
  let menuRow = null;
  let menuSource = null;
  let pendingDialog = null;
  let submitting = false;

  for (const row of rows) {
    triggerFor(row).hidden = false;
    selected(row).hidden = false;
  }

  const setCursor = (row, focus = false) => {
    if (!row) return;
    cursor?.removeAttribute('data-inventory-cursor');
    cursor = row;
    cursor.dataset.inventoryCursor = '';
    if (focus) {
      cursor.focus({ preventScroll: true });
      cursor.scrollIntoView({ block: 'nearest' });
    }
  };

  const destinations = row => ({
    open: detailFor(row),
    review: row.dataset.review,
    poc: row.dataset.poc,
    defer: row.dataset.discardToken ? detailFor(row) + '#review-recovery' : null,
  });

  const canAct = (row, action) => ({
    copy: !!row.dataset.poc,
    screenshot: !!row.dataset.screenshotToken,
    retest: !!row.dataset.retestToken,
    cribrum: !!row.dataset.cribrumToken,
    board: !!row.dataset.boardToken,
    research: row.dataset.research === 'true',
    discard: !!row.dataset.discardToken,
  })[action] ?? true;

  const closeMenu = (restoreFocus = true) => {
    if (!menuRow) return;
    triggerFor(menuRow).setAttribute('aria-expanded', 'false');
    menu.hidePopover();
    if (restoreFocus) menuSource?.focus({ preventScroll: true });
    menuRow = null;
    menuSource = null;
  };

  const focusItem = item => {
    for (const candidate of items) candidate.tabIndex = candidate === item ? 0 : -1;
    item.focus();
  };

  const openMenu = (row, source, point) => {
    closeMenu(false);
    setCursor(row);
    const links = destinations(row);
    for (const item of items) {
      const action = item.dataset.inventoryAction;
      if (!action) continue;
      const href = links[action];
      if (item.tagName === 'A') {
        if (href) item.setAttribute('href', href);
        else item.removeAttribute('href');
      }
      if (item.tagName === 'A' ? !!href : canAct(row, action)) item.removeAttribute('aria-disabled');
      else item.setAttribute('aria-disabled', 'true');
    }
    menuRow = row;
    menuSource = source;
    const trigger = triggerFor(row);
    trigger.setAttribute('aria-expanded', 'true');
    const box = trigger.getBoundingClientRect();
    menu.showPopover();
    const menuBox = menu.getBoundingClientRect();
    const x = point ? point.x : box.right - menuBox.width;
    const y = point ? point.y : box.bottom;
    menu.style.setProperty('--inventory-menu-x', `${Math.max(0, Math.min(x, innerWidth - menuBox.width))}px`);
    menu.style.setProperty('--inventory-menu-y', `${Math.max(0, Math.min(y, innerHeight - menuBox.height))}px`);
    menu.setAttribute('aria-label', t('Aktionen für {domain}', { domain: row.dataset.domain }));
    focusItem(items[0]);
  };

  const notify = (message, tone = 'success') => {
    feedback.hidden = false;
    feedback.dataset.tone = tone;
    feedback.textContent = message;
  };

  const submit = (path, token, fields = {}) => {
    if (submitting) return;
    submitting = true;
    postForm.action = path;
    postForm.elements._token.value = token;
    for (const [name, value] of Object.entries(fields)) {
      const input = document.createElement('input');
      input.type = 'hidden';
      input.name = name;
      input.value = value;
      postForm.append(input);
    }
    postForm.requestSubmit();
  };
  window.addEventListener('pageshow', event => {
    if (!event.persisted) return;
    if (submitting) {
      for (const dialog of dialogs.values()) {
        if (dialog.open) dialog.close();
      }
    }
    submitting = false;
    const confirm = dialogs.get('retest').querySelector('[data-inventory-confirm]');
    confirm.disabled = false;
    confirm.textContent = t('Retest jetzt');
    const cribrum = dialogs.get('cribrum')?.querySelector('[data-inventory-confirm]');
    if (cribrum) {
      cribrum.disabled = false;
      cribrum.textContent = t('KI-Beleg-Check');
    }
    [...postForm.elements].filter(field => !['_token', 'return_to'].includes(field.name)).forEach(field => field.remove());
  });

  const perform = (row, action, dialog) => {
    const path = '/findings/' + encodeURIComponent(row.dataset.findingId);
    if (action === 'retest') {
      const confirm = dialog.querySelector('[data-inventory-confirm]');
      confirm.textContent = t('Retest läuft …');
      confirm.disabled = true;
      submit(path + '/retest', row.dataset.retestToken);
    } else if (action === 'cribrum') {
      const confirm = dialog.querySelector('[data-inventory-confirm]');
      confirm.textContent = t('cribrum_ai.running');
      confirm.disabled = true;
      submit(path + '/analysis', row.dataset.cribrumToken, { action: 'inventory-suggest' });
    } else if (action === 'note') {
      submit(path + '/notes', pendingDialog.noteToken, { notes: dialog.querySelector('textarea').value });
    } else if (action === 'manual-sql') {
      const options = pendingDialog.manualSql;
      if (options?.canAdd) {
        submit(path + '/manual-sql', options.token, {
          action: 'add', surface: 'inventory', revision: options.revision, observation_id: options.observationId,
          excerpt: dialog.querySelector('textarea').value,
        });
      }
    } else if (action === 'discard') {
      submit(path + '/assessment', row.dataset.discardToken, {
        assessment: 'discarded', discard_reason: dialog.querySelector('[name="discard_reason"]').value,
      });
    } else if (action === 'board' || action === 'research') {
      submit('/ai/contact-queue', row.dataset.boardToken, {
        action: action === 'board' ? 'add' : 'add_research', finding: row.dataset.findingId,
      });
    } else if (action === 'stage') {
      const budget = dialog.querySelector('[name="budget"]');
      if (!budget.reportValidity()) return;
      const confirm = dialog.querySelector('[data-inventory-confirm]');
      confirm.disabled = true;
      fetch('/stages/enqueue', {
        method: 'POST', headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ _token: postForm.dataset.stageToken, ids: [row.dataset.findingId], target: Number(dialog.querySelector('[name="target"]').value), budget: budget.value }),
      }).then(response => response.json()).then(data => {
        const result = data.results?.[0] || data.error;
        notify(result.message, result.status === 'applied' ? 'success' : 'error');
      }).catch(() => notify(t('Ergebnis unbekannt. Prüfe die Fälle vor einem erneuten Versuch.'), 'error'))
        .finally(() => { confirm.disabled = false; if (dialog.open) dialog.close(); });
    } else if (action === 'screenshot') {
      submit(path + '/screenshots', row.dataset.screenshotToken);
    } else if (action === 'export') {
      submit('/export', postForm.dataset.exportToken, { ids: JSON.stringify([row.dataset.findingId]) });
    }
  };

  const showDialog = (row, action, source) => {
    const dialog = dialogs.get(action);
    pendingDialog = { row, action, source };
    const label = dialog.querySelector('[data-inventory-dialog-case]');
    if (label) label.textContent = row.dataset.domain;
    const reason = dialog.querySelector('[name="discard_reason"]');
    if (reason) reason.selectedIndex = 0;
    dialog.showModal();
    if (action === 'note') void loadNote(pendingDialog, dialog);
    if (action === 'manual-sql') void loadManualSql(pendingDialog, dialog);
  };

  async function loadManualSql(context, dialog) {
    const field = dialog.querySelector('textarea');
    const confirm = dialog.querySelector('[data-inventory-confirm]');
    const status = dialog.querySelector('[data-inventory-manual-sql-status]');
    field.value = '';
    field.disabled = true;
    confirm.disabled = true;
    status.textContent = t('Beleg wird geladen …');
    try {
      const response = await fetch('/findings/' + encodeURIComponent(context.row.dataset.findingId) + '/manual-sql');
      if (!response.ok) throw new Error();
      const options = await response.json();
      if (pendingDialog !== context || !dialog.open) return;
      context.manualSql = options;
      field.disabled = confirm.disabled = !options.canAdd;
      status.textContent = options.canAdd ? '' : (options.active
        ? t('Für diesen Fall ist bereits ein manueller SQL-Verdacht gespeichert.')
        : t('Für einen manuellen Befund wird eine gespeicherte HTTP-Beobachtung benötigt.'));
    } catch {
      if (pendingDialog === context && dialog.open) status.textContent = t('manual_claim.evidence_unavailable');
    }
  }

  async function loadNote(context, dialog) {
    const field = dialog.querySelector('textarea');
    const confirm = dialog.querySelector('[data-inventory-confirm]');
    const status = dialog.querySelector('[data-inventory-note-status]');
    field.value = '';
    field.disabled = true;
    confirm.disabled = true;
    status.textContent = t('Notiz wird geladen …');
    try {
      const response = await fetch('/findings/' + encodeURIComponent(context.row.dataset.findingId) + '?inventory_note=1', {
        headers: { Accept: 'application/json' },
      });
      if (!response.ok) throw new Error();
      const note = await response.json();
      if (typeof note.notes !== 'string' || typeof note.token !== 'string') throw new Error();
      if (pendingDialog !== context || !dialog.open) return;
      field.value = note.notes;
      context.noteToken = note.token;
      field.disabled = false;
      confirm.disabled = false;
      status.textContent = '';
    } catch {
      if (pendingDialog === context && dialog.open) status.textContent = t('Die Notiz konnte nicht geladen werden.');
    }
  }

  const copy = async (row, source) => {
    try {
      await navigator.clipboard.writeText(row.dataset.poc);
      notify(t('PoC-URL kopiert.'));
    } catch {
      showDialog(row, 'copy', source);
      const field = dialogs.get('copy').querySelector('input');
      field.value = row.dataset.poc;
      field.focus();
      field.select();
    }
  };

  for (const dialog of dialogs.values()) {
    dialog.querySelector('[data-inventory-cancel]').addEventListener('click', () => dialog.close());
    dialog.querySelector('[data-inventory-confirm]')?.addEventListener('click', () => {
      if (pendingDialog) perform(pendingDialog.row, pendingDialog.action, dialog);
    });
    dialog.addEventListener('close', () => {
      if (pendingDialog?.action === dialog.dataset.inventoryDialog) {
        pendingDialog.source.focus({ preventScroll: true });
        pendingDialog = null;
      }
    });
  }

  menu.addEventListener('click', event => {
    const item = event.target.closest('[role="menuitem"]');
    if (!item || !menuRow) return;
    if (item.getAttribute('aria-disabled') === 'true') {
      event.preventDefault();
      return;
    }
    const row = menuRow;
    const source = menuSource;
    const action = item.dataset.inventoryAction;
    closeMenu();
    if (item.tagName === 'A') return;
    if (action === 'copy') void copy(row, source);
    else if (dialogs.has(action)) showDialog(row, action, source);
    else perform(row, action);
  });

  menu.addEventListener('keydown', event => {
    const current = event.target.closest('[role="menuitem"]');
    const index = items.indexOf(current);
    if (event.key === 'Escape' || event.key === 'Tab') {
      if (event.key === 'Escape') event.preventDefault();
      closeMenu();
    } else if (['ArrowUp', 'ArrowDown', 'Home', 'End'].includes(event.key)) {
      event.preventDefault();
      const next = event.key === 'Home' ? 0 : event.key === 'End' ? items.length - 1
        : (index + (event.key === 'ArrowUp' ? -1 : 1) + items.length) % items.length;
      focusItem(items[next]);
    } else if (current && ['Enter', ' '].includes(event.key) && current.tagName === 'A') {
      event.preventDefault();
      current.click();
    }
  });

  table.addEventListener('focusin', event => setCursor(event.target.closest('[data-inventory-row]')));
  table.addEventListener('click', event => {
    const row = event.target.closest('[data-inventory-row]');
    const trigger = event.target.closest('[data-inventory-menu-trigger]');
    setCursor(row);
    if (trigger) {
      if (menuRow === row) closeMenu();
      else openMenu(row, trigger);
    }
  });
  table.addEventListener('contextmenu', event => {
    const row = event.target.closest('[data-inventory-row]');
    if (!row || window.getSelection()?.toString()) return;
    event.preventDefault();
    openMenu(row, triggerFor(row), { x: event.clientX, y: event.clientY });
  });
  document.addEventListener('pointerdown', event => {
    if (menuRow && !menu.contains(event.target) && !event.target.closest('[data-inventory-menu-trigger]')) closeMenu(false);
  });
  root.addEventListener('scroll', () => { if (menuRow) closeMenu(); }, { passive: true });
  window.addEventListener('resize', () => { if (menuRow) closeMenu(); });

  document.addEventListener('keydown', event => {
    if (event.defaultPrevented || event.isComposing || event.repeat || submitting || menuRow
        || document.querySelector('dialog[open]') || window.getSelection()?.toString()) return;
    const target = event.target;
    const focusedRow = target.closest?.('[data-inventory-row]');
    const menuKey = event.key === 'ContextMenu' || (event.shiftKey && event.key === 'F10');
    if (!menuKey && (target.closest?.('input:not([type="checkbox"]), textarea, select, [contenteditable], [role="textbox"]')
        || (!focusedRow && target.closest?.('button, a, summary, input')))) return;
    if (menuKey && !focusedRow) return;
    const row = focusedRow || cursor || rows[0];
    const matches = action => shortcuts?.matches(event, 'inventory.' + action);
    const direction = matches('next') ? 1 : matches('previous') ? -1 : 0;
    if (direction) {
      const index = cursor ? rows.indexOf(row) + direction : (direction > 0 ? 0 : rows.length - 1);
      setCursor(rows[Math.max(0, Math.min(rows.length - 1, index))], true);
    } else if (matches('select')) {
      selected(row).click();
    } else if (matches('range')) {
      row.dispatchEvent(new CustomEvent('inventory-select-range', { bubbles: true }));
    } else if (matches('menu') || menuKey) {
      openMenu(row, focusedRow ? target : triggerFor(row));
    } else if (matches('search')) {
      root.querySelector('[name="q"]').focus();
    } else if (matches('copy') && canAct(row, 'copy')) {
      void copy(row, focusedRow ? target : row);
    } else if (matches('poc') && row.dataset.poc) {
      window.open(row.dataset.poc, '_blank', 'noopener,noreferrer');
    } else if (matches('board') && canAct(row, 'board')) {
      perform(row, 'board');
    } else if (event.key === 'Enter' && focusedRow === event.target) {
      focusedRow.querySelector('[data-inventory-open]').click();
    } else {
      return;
    }
    event.preventDefault();
  });
})();
