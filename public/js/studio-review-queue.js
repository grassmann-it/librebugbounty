(() => {
  'use strict';
  if (!window.fetch || !window.AbortController || !window.crypto?.getRandomValues) return;

  const t = window.LibreBugBountyI18n?.t || ((key) => key);
  const batchSize = 5;
  const preloadLimit = root => {
    const value = root.dataset.reviewPreloadCount;
    return /^\d+$/.test(value || '') ? Math.min(50, Number(value)) : 5;
  };
  const maxPending = 10;
  const lifetime = 60000;
  const operationId = () => {
    if (crypto.randomUUID) return crypto.randomUUID();
    const bytes = crypto.getRandomValues(new Uint8Array(16));
    bytes[6] = (bytes[6] & 15) | 64; bytes[8] = (bytes[8] & 63) | 128;
    const hex = Array.from(bytes, byte => byte.toString(16).padStart(2, '0')).join('');
    return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`;
  };
  const jobs = [];
  const failures = [];
  let state, cards = [], fetching, pumping, timer, expiryTimer, stoppedAt, advancingCard, dirty = false, blocked = false, native = false, suspended = false;
  let restoredTrail, status, statusText, recovery, dismiss;
  let skipPrompt;
  const allowed = () => !suspended && !document.hidden && !navigator.connection?.saveData && !['slow-2g', '2g'].includes(navigator.connection?.effectiveType);
  const generationOf = form => {
    try { return JSON.parse(atob(form?.querySelector('[name="queued_card"]')?.value || '')).generation ?? null; }
    catch (_) { return null; }
  };
  const storageKey = () => `lbb.review.queue.${state?.trail || ''}`;
  const persist = () => {
    try {
      if (!jobs.length && !failures.length) sessionStorage.removeItem(storageKey());
      else sessionStorage.setItem(storageKey(), JSON.stringify({
        pending: jobs.map(job => ({ id: job.id, operationId: job.operationId })),
        failures: failures.slice(-maxPending)
      }));
    } catch (_) {}
  };
  const recoveryUrl = () => {
    const url = new URL('/review', location.href);
    for (const key of ['kind', 'images', 'trail']) if (state?.[key]) url.searchParams.set(key, state[key]);
    return url.href;
  };
  const renderStatus = () => {
    if (!state) return;
    if (!status?.isConnected) {
      status = document.createElement('div');
      status.className = 'review-save-queue'; status.dataset.reviewSaveQueue = '';
      status.setAttribute('role', 'status'); status.setAttribute('aria-live', 'polite');
      statusText = document.createElement('span'); statusText.dataset.reviewSaveQueueMessage = '';
      recovery = document.createElement('a'); recovery.dataset.reviewSaveQueueRecovery = '';
      recovery.textContent = t('Offene Fälle prüfen');
      dismiss = document.createElement('button'); dismiss.type = 'button'; dismiss.textContent = '×';
      dismiss.setAttribute('aria-label', t('Meldung schließen'));
      dismiss.addEventListener('click', () => { failures.length = 0; persist(); renderStatus(); });
      recovery.addEventListener('click', async (event) => {
        if (!jobs.length || event.button || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        event.preventDefault(); await drain(); window.location.assign(recoveryUrl());
      });
      status.append(statusText, recovery, dismiss);
      state.root.append(status);
    }
    state.root.dataset.reviewPending = String(jobs.length);
    state.root.dataset.reviewQueueReady = String(cards.length);
    clearTimeout(expiryTimer);
    if (cards.length) expiryTimer = setTimeout(() => {
      if (expireCards()) { renderStatus(); schedule(true); }
    }, Math.max(1, cards[0].at + lifetime - Date.now() + 1));
    status.hidden = jobs.length === 0 && failures.length === 0;
    status.dataset.failed = String(failures.length > 0);
    recovery.hidden = dismiss.hidden = failures.length === 0;
    recovery.href = recoveryUrl();
    statusText.textContent = failures.length
      ? t('{count} Review-Aktionen nicht bestätigt. Offene Fälle bitte erneut prüfen.', { count: failures.length })
        + (jobs.length ? ' ' + t('{count} Review-Aktionen werden gespeichert …', { count: jobs.length }) : '')
      : t('{count} Review-Aktionen werden gespeichert …', { count: jobs.length });
    if (skipPrompt && state.id !== skipPrompt) {
      const template = state.root.querySelector('[data-review-queued-prompt-template]');
      if (template) {
        const prompt = template.content.cloneNode(true);
        prompt.querySelector('details').dataset.reviewRecoveryPrompt = '';
        prompt.querySelector('a').href = '/findings/' + encodeURIComponent(skipPrompt) + '#review-recovery';
        template.before(prompt);
      }
      skipPrompt = null;
    }
  };
  const fail = (job, uncertain, message) => {
    const existing = failures.find(failure => failure.operationId === job.operationId && failure.id === job.id);
    if (existing) { existing.uncertain ||= uncertain; existing.message ||= message; return; }
    failures.push({ id: job.id, operationId: job.operationId, uncertain, message });
    if (failures.length > maxPending) failures.shift();
  };
  const parse = (html, id) => {
    const page = new DOMParser().parseFromString(html, 'text/html');
    const body = page.querySelector('[data-studio-review]');
    if (!page.querySelector('[data-review-shell]') || body?.dataset.currentId !== id || body?.dataset.reviewTrail !== state.trail) throw new Error('Invalid review preview');
    return page;
  };
  const discardCards = () => {
    cards = []; stoppedAt = null;
    clearTimeout(expiryTimer);
    if (state) state.context = {};
    fetching?.abort(); fetching = null;
  };
  const expireCards = () => {
    if (!cards.some(card => Date.now() - card.at >= lifetime)) return false;
    // Dropping only expired entries would skip their cases and leave a newer
    // suffix from later batches. Rebuild the contiguous buffer from this case.
    discardCards();
    return true;
  };
  const tail = () => cards.at(-1) || advancingCard || state;
  const schedule = (immediate = false) => {
    clearTimeout(timer);
    if (expireCards()) renderStatus();
    if (!state?.generation || !state.limit || native || blocked || state.root.dataset.reviewSubmitting === 'true' || !allowed()
        || fetching || advancingCard || jobs.some(job => job.action === 'skip') || cards.length >= state.limit || stoppedAt?.cursor === tail()?.id) return;
    timer = setTimeout(() => { void prefetch(); }, immediate === true ? 0 : 200);
  };
  const prefetch = async () => {
    if (!state?.generation || !state.limit || native || blocked || state.root.dataset.reviewSubmitting === 'true' || !allowed()
        || fetching || advancingCard || jobs.some(job => job.action === 'skip') || cards.length >= state.limit || !state.id || stoppedAt?.cursor === tail()?.id) return;
    const context = state.context;
    const { id: after, skipRank: afterRank } = tail();
    const url = new URL('/review/preview', location.href);
    for (const key of ['trail', 'kind', 'images']) url.searchParams.set(key, state[key]);
    url.searchParams.set('after', after);
    url.searchParams.set('after_rank', afterRank);
    // Make the first cards usable promptly, then fill a larger configured buffer
    // without one large render request or parallel speculative requests.
    const count = Math.min(batchSize, state.limit - cards.length);
    url.searchParams.set('limit', String(count));
    const request = new AbortController();
    fetching = request;
    const deadline = setTimeout(() => request.abort(), 15000);
    let progressed = false;
    try {
      const response = await fetch(url, { credentials: 'same-origin', headers: { Accept: 'application/json' }, signal: request.signal });
      if (!response.ok) throw new Error('Review preview unavailable');
      const batch = await response.json();
      // A normal forward transition preserves context and the tail cursor. Do
      // not throw away an in-flight refill merely because its first card moved.
      if (request.signal.aborted || state?.context !== context || native || blocked || tail()?.id !== after || tail()?.skipRank !== afterRank) return;
      if (!Array.isArray(batch.cards) || batch.cards.length > count) throw new Error('Invalid review preview batch');
      const staged = [];
      let cursor = after;
      let cursorRank = afterRank;
      for (const card of batch.cards) {
        if (typeof card.id !== 'string' || typeof card.html !== 'string' || typeof card.url !== 'string') throw new Error('Invalid review preview card');
        const destination = new URL(card.url, location.href);
        if (destination.origin !== location.origin || destination.pathname !== '/review' || destination.username || destination.password
            || card.id === state.id || card.id === advancingCard?.id || cards.some(c => c.id === card.id) || staged.some(c => c.id === card.id) || jobs.some(job => job.id === card.id)) throw new Error('Invalid review preview destination');
        const page = parse(card.html, card.id);
        const form = page.querySelector('[data-review-form]');
        const skipRank = page.body.dataset.reviewSkipRank;
        if (!/^\d+$/.test(skipRank || '') || !form?.querySelector('[name="queued_card"]')?.value || !form.querySelector('[name="queued_token"]')?.value
            || generationOf(form) !== state.generation || form.querySelector('[name="after"]')?.value !== cursor
            || form.querySelector('[name="kind"]')?.value !== state.kind || form.querySelector('[name="images"]')?.value !== state.images
            || destination.searchParams.get('after') !== cursor || destination.searchParams.get('after_rank') !== cursorRank || destination.searchParams.get('trail') !== state.trail
            || (destination.searchParams.get('kind') || 'all') !== state.kind || (destination.searchParams.get('images') || 'ready') !== state.images) throw new Error('Invalid review preview context');
        staged.push({ id: card.id, skipRank, url: destination.href, page, at: Date.now() });
        cursor = card.id;
        cursorRank = skipRank;
      }
      // A malformed middle entry must not leave a gap and silently bypass its
      // case. Commit only a complete, contiguous batch.
      cards.push(...staged);
      progressed = staged.length > 0;
      stoppedAt = batch.exhausted === true || !progressed ? { cursor: tail()?.id, reason: 'end' } : null;
    } catch (_) {
      // Retry only after another real interaction/network visibility update,
      // never spin on a failed, malformed or empty speculative response.
      if (fetching === request && state?.context === context && !native && !blocked) stoppedAt = { cursor: tail()?.id, reason: 'error' };
    } finally {
      clearTimeout(deadline);
      if (fetching === request) fetching = null;
      renderStatus();
      if (progressed || state?.context !== context || tail()?.id !== after || tail()?.skipRank !== afterRank) schedule(true);
    }
  };
  const pump = () => {
    if (pumping) return pumping;
    pumping = (async () => {
      while (jobs.length) {
        const job = jobs[0];
        const request = new AbortController();
        const deadline = setTimeout(() => request.abort(), 90000);
        try {
          const response = await fetch(job.url, { method: 'POST', body: job.data, credentials: 'same-origin', signal: request.signal, headers: { Accept: 'application/json' } });
          const receipt = await response.json();
          if (receipt.id !== job.id || receipt.operationId !== job.operationId || typeof receipt.ok !== 'boolean') throw new Error('Invalid review receipt');
          if (!response.ok || !receipt.ok) fail(job, receipt.outcome === 'unknown', receipt.message || '');
          else if (job.action === 'skip' && receipt.prompt === true) skipPrompt = job.id;
        } catch (_) {
          // A response can be lost after commit. Do not retry or relabel it as
          // unsaved: the authoritative open queue decides what needs review.
          fail(job, true, '');
        } finally {
          clearTimeout(deadline); jobs.shift(); persist(); renderStatus();
        }
      }
    })().finally(() => { pumping = null; schedule(); });
    return pumping;
  };
  const drain = async () => { while (jobs.length || pumping) await (pumping || pump()); };

  window.LibreReviewQueue = {
    update(root, callbacks) {
      const form = root.querySelector('[data-review-form]');
      const trail = root.dataset.reviewTrail;
      const kind = form?.querySelector('[name="kind"]')?.value || 'all';
      const images = form?.querySelector('[name="images"]')?.value || 'ready';
      const id = root.dataset.currentId;
      const generation = generationOf(form);
      const limit = preloadLimit(root);
      const same = state?.trail === trail && state?.kind === kind && state?.images === images && state?.generation === generation && state?.limit === limit;
      if (!same || !limit) discardCards();
      else {
        cards = cards.filter(card => card.id !== id).slice(0, limit);
        expireCards();
        if (state.id !== id && stoppedAt?.reason === 'error') stoppedAt = null;
      }
      const context = same ? state.context : {};
      state = { root, callbacks, trail, kind, images, id, skipRank: root.dataset.reviewCursorRank, generation, limit, context };
      native = false;
      if (dirty) {
        const back = root.querySelector('[data-review-back]');
        if (back) back.disabled = false;
      }
      if (restoredTrail !== trail) {
        restoredTrail = trail;
        try {
          const journal = JSON.parse(sessionStorage.getItem(storageKey()) || '{}');
          for (const entry of [...(journal.pending || []), ...(journal.failures || [])].slice(-maxPending)) {
            if (entry && typeof entry.id === 'string') fail(entry, true, '');
          }
          persist();
        } catch (_) {}
      }
      renderStatus(); schedule();
    },

    trySubmit(form, submitter) {
      if (blocked) return true;
      if (!state?.limit || advancingCard || jobs.length >= maxPending) return false;
      const skip = form.matches('[data-review-skip-form]');
      if (!skip && (!form.matches('[data-review-form]') || !['confirmed', 'fixed', 'keep'].includes(submitter.value))) return false;
      const skipToken = form.elements.namedItem('queued_skip_token')?.value;
      if (skip && !skipToken) return false;
      const bindingForm = skip ? state.root.querySelector('[data-review-form]') : form;
      const binding = bindingForm?.elements.namedItem('queued_card')?.value;
      const token = bindingForm?.elements.namedItem('queued_token')?.value;
      if (!binding || !token) return false;
      if (expireCards()) renderStatus();
      const next = cards[0];
      if (!next || !state.callbacks?.advance) { schedule(); return false; }
      const data = new FormData(form);
      if (submitter.name) data.append(submitter.name, submitter.value);
      if (skip) {
        data.set('_token', skipToken);
        data.delete('queued_skip_token');
      }
      data.set('queued_card', binding);
      data.set('queued_token', token);
      const operation = operationId();
      data.set('operation_id', operation);
      const url = new URL(form.action, location.href);
      const action = skip ? 'skip' : 'assessment';
      if (url.origin !== location.origin || !url.pathname.endsWith('/' + action)) return false;
      url.pathname = url.pathname.slice(0, -action.length) + 'queued-' + action;
      const job = { id: state.id, operationId: operation, data, url: url.href, action };
      jobs.push(job);
      cards.shift();
      if (skip) {
        // Skip can reinsert the outgoing card among the prepared suffix.
        // The next card and any unseen cards still come first. Refill the
        // rest from the updated server order once the writes settle.
        const firstUncertain = cards.findIndex(card => Number(card.skipRank) > 0);
        if (firstUncertain !== -1) cards.splice(firstUncertain);
        stoppedAt = null;
        fetching?.abort(); fetching = null;
      }
      dirty = true; advancingCard = next;
      state.root.dataset.reviewArriving = 'true';
      persist(); renderStatus();
      const callback = state.callbacks.advance;
      void pump();
      Promise.resolve().then(() => callback(next.page, next.url, skip ? 'skip' : submitter.value)).catch(() => {
        // Saving is independent of a cosmetic/rendering failure. Recovery GET
        // refreshes the actual state; never submit the old card a second time.
        fail(job, true, ''); persist(); renderStatus();
        blocked = true;
        state.root.dataset.reviewSubmitting = 'true';
        state.root.querySelectorAll('[data-review-confirm], [data-review-fixed], [data-review-keep], [data-review-skip], [data-review-quick-defer], [data-review-back], [data-review-discard] button[type="submit"], [data-review-form] button[type="submit"], [data-review-defer-form] button[type="submit"]').forEach(button => { button.disabled = true; });
      }).finally(() => {
        advancingCard = null; delete state.root.dataset.reviewArriving;
        schedule(true);
        window.LibreReviewPreload?.refill();
      });
      return true;
    },

    async prepareNative(form) {
      if (blocked) throw new Error('Review needs recovery');
      const data = new FormData(form);
      native = true; clearTimeout(timer); discardCards(); renderStatus();
      if (!dirty) return data;
      if (form.matches('[data-review-reset-form]')) throw new Error('Reload before resetting a review assessment');
      await drain();
      // Native actions use the current audited trail. Refresh only their
      // navigation credentials; user-selected claims/evidence stay captured.
      const request = new AbortController();
      const deadline = setTimeout(() => request.abort(), 15000);
      let page;
      try {
        const response = await fetch(location.href, { credentials: 'same-origin', headers: { Accept: 'text/html' }, signal: request.signal });
        if (!response.ok) throw new Error('Could not synchronize review');
        page = parse(await response.text(), state.id);
      } finally { clearTimeout(deadline); }
      const selector = form.matches('[data-review-back-form]') ? '[data-review-back-form]'
        : form.matches('[data-review-skip-form]') ? '[data-review-skip-form]'
          : form.matches('[data-review-quick-defer-form]') ? '[data-review-quick-defer-form]'
            : form.matches('[data-review-defer-form]') ? '[data-review-defer-form]' : '[data-review-form]';
      const fresh = page.querySelector(selector);
      if (!fresh) throw new Error('Missing synchronized review form');
      const previousContext = data.get('context_token');
      const nextContext = fresh.querySelector('[name="context_token"]')?.value;
      if (previousContext && previousContext.split(':')[0] !== nextContext?.split(':')[0]) throw new Error('Review context changed');
      for (const name of ['_token', 'trail_id', 'trail_version', 'context_token']) {
        if (!data.has(name)) continue;
        const value = fresh.querySelector(`[name="${name}"]`)?.value;
        if (value === undefined) throw new Error('Missing review credential');
        data.set(name, value);
      }
      cards = []; dirty = false; renderStatus();
      return data;
    },

    drain
  };
  window.addEventListener('beforeunload', event => {
    if (!jobs.length) return;
    event.preventDefault(); event.returnValue = '';
  });
  const resume = () => {
    if (stoppedAt?.reason === 'error') stoppedAt = null;
    schedule();
  };
  document.addEventListener('visibilitychange', resume);
  navigator.connection?.addEventListener('change', resume);
  window.addEventListener('pagehide', () => {
    suspended = true; clearTimeout(timer); clearTimeout(expiryTimer);
    // BFCache can resume before an aborted fetch settles. Detach it now so
    // pageshow can refill, and a late rejection cannot pause the new request.
    if (state) state.context = {};
    const request = fetching; fetching = null; request?.abort();
    persist();
  });
  window.addEventListener('pageshow', event => {
    if (event.persisted) { suspended = false; renderStatus(); resume(); }
  });
})();
