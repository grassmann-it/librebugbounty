(() => {
  'use strict';
  if (!window.fetch || !window.AbortController || !window.crypto?.getRandomValues) return;

  const t = window.LibreBugBountyI18n?.t || ((key) => key);
  const batchSize = 5;
  const preloadLimit = root => {
    const value = root.dataset.reviewPreloadCount;
    return /^\d+$/.test(value || '') ? Math.min(50, Number(value)) : 5;
  };
  const maxBackoff = 60000;
  const outboxPrefix = 'lbb.review.outbox.';
  const storageError = t('Die Ausgangswarteschlange konnte im Browser nicht gespeichert werden.');
  const lifetime = 60000;
  const operationId = () => {
    if (crypto.randomUUID) return crypto.randomUUID();
    const bytes = crypto.getRandomValues(new Uint8Array(16));
    bytes[6] = (bytes[6] & 15) | 64; bytes[8] = (bytes[8] & 63) | 128;
    const hex = Array.from(bytes, byte => byte.toString(16).padStart(2, '0')).join('');
    return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`;
  };
  let jobs = [], failures = [];
  let state, cards = [], terminal, fetching, pumping, timer, expiryTimer, stoppedAt, advancingCard, departed, dirty = false, native = false, suspended = false;
  let status, statusText, recovery, dismiss, failureList, nextButton, retryTimer, notice = '', skipPrompt;
  const allowed = () => !suspended && !document.hidden && !navigator.connection?.saveData && !['slow-2g', '2g'].includes(navigator.connection?.effectiveType);
  const generationOf = form => {
    try { return JSON.parse(atob(form?.querySelector('[name="queued_card"]')?.value || '')).generation ?? null; }
    catch (_) { return null; }
  };
  const jobKey = job => outboxPrefix + job.operationId;
  const saveJob = job => localStorage.setItem(jobKey(job), JSON.stringify(job));
  const readOutbox = () => {
    try {
      const entries = Object.keys(localStorage).filter(key => key.startsWith(outboxPrefix)).flatMap(key => {
        try {
          const job = JSON.parse(localStorage.getItem(key));
          if (job && key === jobKey(job) && Array.isArray(job.fields) && /^[a-f0-9-]{36}$/.test(job.id)
              && ['assessment', 'skip', 'defer'].includes(job.action)) return [job];
        } catch (_) { /* Other records remain available. */ }
        return [];
      }).sort((a, b) => a.createdAt - b.createdAt || a.operationId.localeCompare(b.operationId));
      // Resume intents parked by older clients after their retry limit.
      jobs = [];
      failures = [];
      for (const job of entries) {
        const pending = !job.failed || (job.retryable && job.fields.length > 0);
        (pending ? jobs : failures).push(job);
      }
    } catch (_) { notice = storageError; }
  };
  const updateOutbox = operation => {
    try { operation(); }
    catch (_) { notice = storageError; renderStatus(); return false; }
    readOutbox(); renderStatus(); return true;
  };
  const restoreLegacyJournal = trail => {
    const key = 'lbb.review.queue.' + trail;
    try {
      const journal = JSON.parse(sessionStorage.getItem(key) || 'null');
      if (!journal) return;
      for (const entry of [...(journal.pending || []), ...(journal.failures || [])]) {
        if (!/^[a-f0-9-]{36}$/.test(entry.id) || !/^[a-f0-9-]{36}$/.test(entry.operationId)) continue;
        if (localStorage.getItem(jobKey(entry)) === null) {
          saveJob({ ...entry, fields: [], action: 'assessment', failed: true, createdAt: Date.now() });
        }
      }
      sessionStorage.removeItem(key);
    } catch (_) { /* Leave the original journal available. */ }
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
      dismiss.addEventListener('click', () => updateOutbox(() => {
        failures.forEach(job => localStorage.removeItem(jobKey(job)));
      }));
      nextButton = document.createElement('button'); nextButton.type = 'button'; nextButton.dataset.reviewQueueNext = '';
      nextButton.textContent = t('Nächsten Fall laden');
      nextButton.addEventListener('click', () => { stoppedAt = null; void prefetch(true); });
      failureList = document.createElement('ul'); failureList.dataset.reviewSaveQueueFailures = '';
      status.append(statusText, recovery, dismiss, nextButton, failureList);
      state.root.append(status);
    }
    state.root.dataset.reviewPending = String(jobs.length);
    state.root.dataset.reviewQueueReady = String(cards.length);
    clearTimeout(expiryTimer);
    const soonest = cards[0] || terminal;
    if (soonest) expiryTimer = setTimeout(() => {
      if (expireCards()) { renderStatus(); schedule(true); }
    }, Math.max(1, soonest.at + lifetime - Date.now() + 1));
    const waitingForCard = Boolean(departed && stoppedAt?.reason === 'error');
    status.hidden = !jobs.length && !failures.length && !notice && !waitingForCard;
    status.dataset.failed = String(failures.length > 0 || Boolean(notice));
    recovery.hidden = failures.length === 0;
    dismiss.hidden = failures.length === 0;
    nextButton.hidden = !waitingForCard;
    recovery.href = recoveryUrl();
    const counts = t('{pending} ausstehend / {failed} fehlgeschlagen', { pending: jobs.length, failed: failures.length });
    statusText.textContent = notice ? `${counts} · ${notice}` : counts;
    failureList.replaceChildren(...failures.map(job => {
      const item = document.createElement('li');
      const link = document.createElement('a');
      link.href = '/findings/' + encodeURIComponent(job.id) + '?tab=review#review-recovery';
      link.textContent = job.host || job.id;
      item.append(link, ' · ', job.message || t('Die Speicherung konnte nicht bestätigt werden.'));
      return item;
    }));
    failureList.hidden = failures.length === 0;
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
  const parse = (html, id) => {
    const page = new DOMParser().parseFromString(html, 'text/html');
    const body = page.querySelector('[data-studio-review]');
    if (!page.querySelector('[data-review-shell]') || body?.dataset.currentId !== id || body?.dataset.reviewTrail !== state.trail) throw new Error('Invalid review preview');
    return page;
  };
  const discardCards = () => {
    cards = []; terminal = null; stoppedAt = null;
    clearTimeout(expiryTimer);
    if (state) state.context = {};
    fetching?.abort(); fetching = null;
  };
  const expireCards = () => {
    if (!cards.some(card => Date.now() - card.at >= lifetime) && !(terminal && Date.now() - terminal.at >= lifetime)) return false;
    // Dropping only expired entries would skip their cases and leave a newer
    // suffix from later batches. Rebuild the contiguous buffer from this case.
    discardCards();
    return true;
  };
  const tail = () => cards.at(-1) || advancingCard || state;
  const schedule = (immediate = false) => {
    clearTimeout(timer);
    if (expireCards()) renderStatus();
    if (!state?.generation || !state.limit || native || state.root.dataset.reviewSubmitting === 'true' || !allowed()
        || fetching || advancingCard || jobs.some(job => job.action === 'skip') || cards.length >= state.limit || stoppedAt?.cursor === tail()?.id) return;
    timer = setTimeout(() => { void prefetch(); }, immediate === true ? 0 : 200);
  };
  const prefetch = async (required = false) => {
    if (!state) return;
    const limit = required ? Math.max(1, state.limit) : state.limit;
    if (!state?.generation || !limit || native || fetching || advancingCard || !state.id || navigator.onLine === false
        || (!required && (state.root.dataset.reviewSubmitting === 'true' || !allowed() || jobs.some(job => job.action === 'skip') || stoppedAt?.cursor === tail()?.id))
        || cards.length >= limit) return;
    const context = state.context;
    const { id: after, skipRank: afterRank } = tail();
    const url = new URL('/review/preview', location.href);
    for (const key of ['trail', 'kind', 'images']) url.searchParams.set(key, state[key]);
    url.searchParams.set('after', after);
    url.searchParams.set('after_rank', afterRank);
    // Make the first cards usable promptly, then fill a larger configured buffer
    // without one large render request or parallel speculative requests.
    const count = Math.min(batchSize, limit - cards.length);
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
      if (request.signal.aborted || state?.context !== context || native || tail()?.id !== after || tail()?.skipRank !== afterRank) return;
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
      let end;
      if (batch.end) {
        const destination = new URL(batch.end.url, location.href);
        if (destination.origin !== location.origin || destination.pathname !== '/review' || destination.username || destination.password
            || destination.searchParams.get('trail') !== state.trail || destination.searchParams.get('after') !== cursor
            || destination.searchParams.get('after_rank') !== cursorRank) throw new Error('Invalid review end');
        end = { id: '', after: cursor, skipRank: cursorRank, page: parse(batch.end.html, ''), url: destination.href, at: Date.now() };
      }
      // A malformed middle entry must not leave a gap and silently bypass its
      // case. Commit only a complete, contiguous batch.
      cards.push(...staged);
      terminal = end;
      progressed = staged.length > 0 || Boolean(end);
      stoppedAt = end ? { cursor, reason: 'end' } : progressed ? null : { cursor, reason: 'error' };
    } catch (_) {
      // Retry only after another real interaction/network visibility update,
      // never spin on a failed, malformed or empty speculative response.
      if (fetching === request && state?.context === context && !native) stoppedAt = { cursor: tail()?.id, reason: 'error' };
    } finally {
      clearTimeout(deadline);
      if (fetching === request) fetching = null;
      if (departed && progressed) moveNext();
      renderStatus();
      if (progressed || state?.context !== context || tail()?.id !== after || tail()?.skipRank !== afterRank) schedule(true);
    }
  };
  const sendJob = async job => {
    const request = new AbortController();
    const deadline = setTimeout(() => request.abort(), 25000);
    let problem = { retryable: true };
    try {
      const response = await fetch(`/review/${job.id}/queued-${job.action}`, {
        method: 'POST', body: new URLSearchParams(job.fields), credentials: 'same-origin',
        signal: request.signal, headers: { Accept: 'application/json' }
      });
      const receipt = await response.json();
      if (receipt.id !== job.id || receipt.operationId !== job.operationId || typeof receipt.ok !== 'boolean') throw new Error('Invalid review receipt');
      if (response.ok && receipt.ok) {
        if (receipt.prompt === true) skipPrompt = job.id;
        return updateOutbox(() => localStorage.removeItem(jobKey(job)));
      }
      const validationFailure = response.status >= 400 && response.status < 500
        && ![408, 425, 429].includes(response.status) && receipt.ok === false && receipt.retryable !== true;
      problem = { message: receipt.message, retryable: !validationFailure };
    } catch (_) {
      // An interrupted response can follow a commit. Retry the exact payload
      // against the same transaction receipt.
    } finally { clearTimeout(deadline); }
    const attempts = job.attempts + (navigator.onLine === false ? 0 : 1);
    return updateOutbox(() => {
      if (localStorage.getItem(jobKey(job)) !== JSON.stringify(job)) return;
      const backoff = Math.min(maxBackoff, 750 * 2 ** Math.max(0, attempts - 1));
      saveJob({ ...job, ...problem, attempts, failed: !problem.retryable,
        retryAt: problem.retryable ? Date.now() + backoff : 0 });
    });
  };
  const pump = () => {
    if (pumping) return pumping;
    clearTimeout(retryTimer);
    if (navigator.onLine === false || suspended) return;
    const flush = async () => {
      readOutbox(); renderStatus();
      while (!suspended && navigator.onLine !== false) {
        const job = jobs[0];
        if (!job) break;
        if (job.retryAt > Date.now()) {
          retryTimer = setTimeout(pump, job.retryAt - Date.now());
          break;
        }
        if (!await sendJob(job)) break;
      }
    };
    // Every intent has its own storage key. Web Locks serialize tabs when
    // available; server receipts also cover simultaneous transport retries.
    pumping = (navigator.locks ? navigator.locks.request(outboxPrefix, flush) : flush()).finally(() => {
      pumping = null; schedule();
    });
    return pumping;
  };
  const drain = async () => {
    await pump();
    if (jobs.some(job => job.trail === state.trail)) throw new Error('Review actions are pending');
  };
  const moveNext = () => {
    if (!departed || advancingCard) return;
    const next = cards.shift() || (terminal?.after === state.id && terminal.skipRank === state.skipRank ? terminal : null);
    if (!next) {
      if (!fetching && navigator.onLine !== false) void prefetch(true);
      else if (navigator.onLine === false) stoppedAt = { cursor: state.id, reason: 'error' };
      renderStatus();
      return;
    }
    const { direction, staleSkipOrder } = departed;
    departed = null; advancingCard = next;
    if (next === terminal) terminal = null;
    if (staleSkipOrder) {
      // The new skip can invalidate an already-skipped suffix.
      const firstUncertain = cards.findIndex(card => Number(card.skipRank) > 0);
      if (firstUncertain !== -1) { cards.splice(firstUncertain); terminal = null; }
      stoppedAt = null;
      fetching?.abort(); fetching = null;
    }
    const callback = state.callbacks.advance;
    Promise.resolve().then(() => callback(next.page, next.url, direction)).catch(() => {
      departed = { direction, staleSkipOrder };
      stoppedAt = { cursor: state.id, reason: 'error' };
    }).finally(() => {
      advancingCard = null;
      if (!departed) delete state.root.dataset.reviewArriving;
      renderStatus(); schedule(true);
      window.LibreReviewPreload?.refill();
    });
  };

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
      state = { root, callbacks, trail, kind, images, id, host: root.dataset.reviewHost, skipRank: root.dataset.reviewCursorRank, generation, limit, context };
      native = false;
      if (dirty) {
        const back = root.querySelector('[data-review-back]');
        if (back) back.disabled = false;
      }
      restoreLegacyJournal(trail);
      readOutbox();
      renderStatus(); schedule();
      if (jobs.length) void pump();
    },

    trySubmit(form, submitter) {
      const skip = form.matches('[data-review-skip-form]');
      const defer = form.matches('[data-review-defer-form], [data-review-quick-defer-form]');
      const action = skip ? 'skip' : defer ? 'defer' : 'assessment';
      if (!state?.generation || (!skip && !defer && !form.matches('[data-review-form]'))) return false;
      if (departed || advancingCard) return true;
      readOutbox();
      if (jobs.some(job => job.id === state.id)) return true;
      const bindingForm = state.root.querySelector('[data-review-form]');
      const binding = bindingForm?.elements.namedItem('queued_card')?.value;
      const token = bindingForm?.elements.namedItem('queued_token')?.value;
      const skipToken = form.elements.namedItem('queued_skip_token')?.value;
      if (!binding || !token || (skip && !skipToken)) return false;
      if (expireCards()) renderStatus();
      const data = new FormData(form);
      if (submitter.name) data.append(submitter.name, submitter.value);
      if (skip) {
        data.set('_token', skipToken);
        data.delete('queued_skip_token');
      }
      const schedule = data.get('schedule');
      if (defer && ['tomorrow', 'offline'].includes(schedule)) {
        // Keep the same Berlin calendar date across retries and reloads.
        const parts = new Intl.DateTimeFormat('en-CA', { timeZone: 'Europe/Berlin', year: 'numeric', month: '2-digit', day: '2-digit' }).formatToParts();
        const day = Object.fromEntries(parts.map(part => [part.type, part.value]));
        const days = schedule === 'offline' ? Number(form.elements.namedItem('schedule').dataset.days) : 1;
        const due = new Date(Date.UTC(Number(day.year), Number(day.month) - 1, Number(day.day) + days));
        if (schedule === 'tomorrow') data.set('schedule', 'date');
        data.set('due_date', due.toISOString().slice(0, 10));
      }
      const operation = operationId();
      data.set('queued_card', binding);
      data.set('queued_token', token);
      data.set('operation_id', operation);
      data.set('outbox', '1');
      const direction = skip || defer ? 'skip' : submitter.value;
      const job = { id: state.id, host: state.host, trail: state.trail, operationId: operation,
        fields: [...data], action, createdAt: Date.now(), attempts: 0, retryAt: 0 };
      notice = '';
      if (!updateOutbox(() => saveJob(job))) { renderStatus(); return true; }
      dirty = true;
      departed = { direction, staleSkipOrder: skip };
      state.root.dataset.reviewArriving = 'true';
      moveNext();
      void pump();
      return true;
    },

    async prepareNative(form) {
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
    if (departed) moveNext();
    if (jobs.length) void pump();
    schedule();
  };
  document.addEventListener('visibilitychange', resume);
  window.addEventListener('online', resume);
  window.addEventListener('storage', event => {
    if (event.key === null || event.key.startsWith(outboxPrefix)) { readOutbox(); renderStatus(); resume(); }
  });
  navigator.connection?.addEventListener('change', resume);
  window.addEventListener('pagehide', () => {
    suspended = true; clearTimeout(timer); clearTimeout(expiryTimer);
    // BFCache can resume before an aborted fetch settles. Detach it now so
    // pageshow can refill, and a late rejection cannot pause the new request.
    if (state) state.context = {};
    const request = fetching; fetching = null; request?.abort();
    clearTimeout(retryTimer);
  });
  window.addEventListener('pageshow', event => {
    if (event.persisted) { suspended = false; readOutbox(); renderStatus(); resume(); }
  });
})();
