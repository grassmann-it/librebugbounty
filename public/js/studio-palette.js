(() => {
  'use strict';

  const shortcuts = window.LibreBugBountyShortcuts;
  if (!shortcuts || typeof HTMLDialogElement === 'undefined' || !HTMLDialogElement.prototype.showModal) return;

  function openPalette(dialog, invoker) {
    const input = dialog.querySelector('[role="combobox"]');
    const list = dialog.querySelector('[role="listbox"]');
    const status = dialog.querySelector('[role="status"]');
    const pages = dialog.querySelector('[data-palette-pages]');
    const previous = dialog.querySelector('[data-palette-prev]');
    const next = dialog.querySelector('[data-palette-next]');
    const returnTo = dialog.dataset.returnTo;
    const normalize = text => text.toLocaleLowerCase().normalize('NFD').replace(/\p{M}/gu, '');
    const commands = new Map();
    for (const link of dialog.querySelector('[data-palette-commands]').content.querySelectorAll('a')) {
      const href = link.getAttribute('href');
      const label = link.textContent;
      const description = link.dataset.description;
      if (!commands.has(href)) commands.set(href, { href, label, description, aliases: [] });
      commands.get(href).aliases.push(label, description || '');
    }

    const events = new AbortController();
    const listen = { signal: events.signal };
    let request;
    let timer;
    let options = [];
    let selected = -1;
    let manualSelection = false;
    let currentPage = 1;
    let nextPage = null;

    function select(index, scroll = false) {
      options[selected]?.setAttribute('aria-selected', 'false');
      selected = index;
      const option = options[index];
      if (option) {
        option.setAttribute('aria-selected', 'true');
        input.setAttribute('aria-activedescendant', option.id);
        if (scroll) option.scrollIntoView({ block: 'nearest', inline: 'nearest' });
      } else {
        input.removeAttribute('aria-activedescendant');
      }
    }

    function render(cases, preserveSelection = false) {
      const selection = preserveSelection && manualSelection ? options[selected] : null;
      const words = normalize(input.value.trim()).split(/\s+/);
      const matchingCommands = [...commands.values()].filter(command =>
        words.every(word => normalize(command.aliases.join(' ')).includes(word)));
      options = [...cases, ...matchingCommands].map(({ href, label, description, id }, index) => {
        const option = document.createElement('li');
        option.id = 'studio-palette-option-' + index;
        option.dataset.href = href;
        option.setAttribute('role', 'option');
        option.setAttribute('aria-selected', 'false');
        if (id) {
          option.dataset.paletteCase = id;
          option.title = id;
        }
        const name = document.createElement('span');
        name.textContent = label;
        option.append(name);
        if (description) {
          const detail = document.createElement('small');
          detail.textContent = description;
          option.append(detail);
        }
        return option;
      });
      list.replaceChildren(...options);
      list.hidden = options.length === 0;
      input.setAttribute('aria-expanded', String(!list.hidden));
      selected = -1;
      const index = selection ? options.findIndex(option =>
        option.dataset.href === selection.dataset.href && option.textContent === selection.textContent) : -1;
      select(options.length ? Math.max(index, 0) : -1, index > 0);
      if (index < 1) list.scrollTop = 0;
    }

    function pagination(pending = false) {
      list.setAttribute('aria-busy', String(pending));
      previous.disabled = pending || currentPage === 1;
      next.disabled = pending || nextPage === null;
      pages.hidden = currentPage === 1 && nextPage === null;
    }

    function announce(message, visible = true) {
      status.classList.toggle('lbb-visually-hidden', !visible);
      status.textContent = message;
    }

    async function load(page) {
      const pending = new AbortController();
      request = pending;
      announce(dialog.dataset.searchPending);
      pagination(true);
      try {
        const query = new URLSearchParams({ q: input.value.trim(), page });
        const response = await fetch('/api/findings/search?' + query, { signal: pending.signal, cache: 'no-store' });
        const result = await response.json();
        if (pending.signal.aborted || !dialog.open) return;
        if (!response.ok) {
          announce(response.status === 400 && result.error ? result.error : dialog.dataset.searchError);
          return;
        }
        const cases = result.items.map(({ id, host, title }) => ({
          id,
          href: '/findings/' + encodeURIComponent(id) + (returnTo ? '?' + new URLSearchParams({ return_to: returnTo }) : ''),
          label: title || host,
          description: title ? host : id,
        }));
        render(cases, page === 1);
        currentPage = page;
        nextPage = result.nextPage;
        if (options.length) {
          announce(dialog.dataset.searchCount.replace('{page}', currentPage).replace('{count}', cases.length), false);
        } else {
          announce(dialog.dataset.searchEmpty);
        }
      } catch (_) {
        if (!pending.signal.aborted && dialog.open) announce(dialog.dataset.searchError);
      } finally {
        if (request === pending) {
          request = null;
          pagination();
        }
      }
    }

    function search() {
      clearTimeout(timer);
      request?.abort();
      request = null;
      currentPage = 1;
      nextPage = null;
      manualSelection = false;
      pagination();
      render([]);
      const query = input.value.trim();
      if (Array.from(query).length > Number(dialog.dataset.searchMax)) {
        announce(dialog.dataset.searchTooLong);
        return;
      }
      announce('');
      if (query) timer = setTimeout(() => load(1), 150);
    }

    function activate(option) {
      dialog.close();
      window.location.assign(option.dataset.href);
    }

    function changePage(page) {
      input.focus();
      manualSelection = false;
      load(page);
    }

    input.addEventListener('input', event => { if (!event.isComposing) search(); }, listen);
    input.addEventListener('compositionend', search, listen);
    dialog.addEventListener('keydown', event => {
      // Keep Review and navigation bindings behind the open dialog.
      event.stopPropagation();
      if (event.target !== input || event.isComposing || event.ctrlKey || event.metaKey || event.altKey || event.shiftKey) return;
      if ((event.key === 'ArrowDown' || event.key === 'ArrowUp') && options.length) {
        event.preventDefault();
        manualSelection = true;
        const delta = event.key === 'ArrowDown' ? 1 : -1;
        select((selected + delta + options.length) % options.length, true);
      } else if (event.key === 'Enter' && options[selected]) {
        event.preventDefault();
        if (!event.repeat) activate(options[selected]);
      }
    }, listen);
    list.addEventListener('click', event => {
      const option = event.target.closest('[role="option"]');
      if (option) activate(option);
    }, listen);
    previous.addEventListener('click', () => changePage(currentPage - 1), listen);
    next.addEventListener('click', () => changePage(nextPage), listen);
    dialog.querySelector('[data-palette-close]').addEventListener('click', () => dialog.close(), listen);
    dialog.addEventListener('close', () => {
      events.abort();
      request?.abort();
      clearTimeout(timer);
      const target = invoker instanceof HTMLElement && invoker !== document.body && invoker.isConnected
        ? invoker : document.querySelector('[data-palette-open]');
      target?.focus({ preventScroll: true });
    }, listen);

    input.value = '';
    search();
    dialog.showModal();
    input.focus();
  }

  function show(invoker) {
    const dialog = document.querySelector('[data-palette]');
    if (dialog && !document.querySelector('dialog[open], [data-review-submitting="true"], [data-review-arriving="true"]')) {
      openPalette(dialog, invoker);
    }
  }

  document.addEventListener('click', event => {
    const trigger = event.target.closest?.('[data-palette-open]');
    if (trigger) show(trigger);
  });
  document.addEventListener('keydown', event => {
    if (event.defaultPrevented || !shortcuts.matches(event, 'palette.open')
      || shortcuts.isEditingTarget(event.target)
      || event.target.closest?.('[data-recording="true"], [data-review-novnc], canvas, iframe')
      || document.querySelector('dialog[open]') || !document.querySelector('[data-palette]')) return;
    event.preventDefault();
    if (!event.repeat) show(document.activeElement);
  });
})();
