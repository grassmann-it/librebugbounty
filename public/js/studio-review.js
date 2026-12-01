(() => {
  'use strict';

  const t = window.LibreBugBountyI18n?.t || ((key) => key);
  if (!window.LibreReviewViewer || !window.fetch || !window.AbortController || !window.ResizeObserver) return;

  let lifecycle;
  // Visual transitions outlive the outgoing card's listeners, not the next action.
  let finishTransition;
  const cancelTransition = () => finishTransition?.();
  const preferences = { compact: false, hidden: false };
  const savePreferences = () => {
    try { sessionStorage.setItem('lbb.review.density', JSON.stringify(preferences)); } catch (_) {}
  };
  try {
    const legacy = sessionStorage.getItem('lbb.review.focus');
    const current = sessionStorage.getItem('lbb.review.density');
    const stored = JSON.parse(current ?? legacy ?? '{}');
    preferences.compact = (current === null ? stored?.active : stored?.compact) === true;
    preferences.hidden = stored?.hidden === true;
    if (legacy !== null) {
      sessionStorage.setItem('lbb.review.density', JSON.stringify(preferences));
      sessionStorage.removeItem('lbb.review.focus');
    }
  } catch (_) {}
  const layout = { inspector: false, queue: false };
  try {
    const stored = JSON.parse(sessionStorage.getItem('lbb.review.layout') || '{}');
    Object.keys(layout).forEach((key) => { if (typeof stored?.[key] === 'boolean') layout[key] = stored[key]; });
  } catch (_) {}
  const saveLayout = () => { try { sessionStorage.setItem('lbb.review.layout', JSON.stringify(layout)); } catch (_) {} };
  const initialize = () => {
    lifecycle?.abort();
    lifecycle = new AbortController();
    const signal = lifecycle.signal;
    const on = (target, type, listener, options = {}) => target?.addEventListener(type, listener, { ...(typeof options === 'boolean' ? { capture: options } : options), signal });
    const root = document.querySelector('[data-studio-review]');
    if (!root) return;

    root.dataset.reviewEnhanced = 'true';
    delete root.dataset.reviewSubmitting;
    const form = root.querySelector('[data-review-form]');
    const skipForm = root.querySelector('[data-review-skip-form]');
    const backForm = root.querySelector('[data-review-back-form]');
    const resetForm = root.querySelector('[data-review-reset-form]');
    const deferForm = root.querySelector('[data-review-defer-form]');
    const quickDeferForm = root.querySelector('[data-review-quick-defer-form]');
    const resumeForm = root.querySelector('[data-review-deferred-banner] [data-review-resume-form]');
    const fixed = root.querySelector('[data-review-fixed]');
    const confirm = root.querySelector('[data-review-confirm]');
    const keep = root.querySelector('[data-review-keep]');
    const skip = root.querySelector('[data-review-skip]');
    const quickDefer = root.querySelector('[data-review-quick-defer]');
    const back = root.querySelector('[data-review-back]');
    const poc = root.querySelector('[data-review-poc-open][data-shortcut-action="review.poc"]');
    const submitStatus = root.querySelector('[data-review-submit-status]');
    const focusCard = () => ((preferences.compact && preferences.hidden ? null : root.querySelector('[data-review-focus]')) || root.querySelector('#review-main'))?.focus({ preventScroll: true });
    let submitting = false;

    // A tab keeps its own trail across reloads without creating a navigation entry.
    if (root.dataset.reviewTrail) {
      const address = new URL(window.location.href);
      if (!address.searchParams.has('trail')) {
        address.searchParams.set('trail', root.dataset.reviewTrail);
        window.history.replaceState(window.history.state, '', address);
      }
    }
    const inspector = root.querySelector('[data-review-inspector]');
    const chromeToggle = root.querySelector('[data-review-chrome-toggle]');
    const modeToggle = root.querySelector('[data-review-density-toggle]');
    const queuePanel = root.querySelector('[data-review-queue]');
    const menu = root.querySelector('[data-review-menu]');
    const viewer = window.LibreReviewViewer.mount(root, signal);

    const applyPreferences = () => {
      root.dataset.reviewChromeHidden = String(preferences.compact && preferences.hidden);
      chromeToggle.hidden = !preferences.compact;
      chromeToggle.setAttribute('aria-pressed', String(preferences.hidden));
      const label = preferences.hidden ? t('Bedienelemente anzeigen') : t('Bedienelemente ausblenden');
      chromeToggle.querySelector('[data-review-chrome-label]').textContent = label;
      chromeToggle.title = label;
      chromeToggle.setAttribute('aria-label', label);
    };
    const revealControls = () => {
      if (!preferences.compact || !preferences.hidden) return;
      preferences.hidden = false;
      applyPreferences();
      savePreferences();
    };
    const applyMode = () => {
      root.dataset.reviewDensity = preferences.compact ? 'compact' : 'normal';
      modeToggle.hidden = false;
      modeToggle.setAttribute('aria-pressed', String(preferences.compact));
      applyPreferences();
    };
    const toggleMode = () => {
      cancelTransition();
      closeMenu();
      preferences.compact = !preferences.compact;
      applyMode(); savePreferences(); focusCard();
    };
    on(modeToggle, 'click', toggleMode);
    const toggleChrome = () => {
      preferences.hidden = !preferences.hidden;
      closeMenu();
      applyPreferences(); savePreferences(); focusCard();
    };
    on(chromeToggle, 'click', toggleChrome);
    const menuSummary = menu?.querySelector('summary');
    let menuReturnFocus;
    const closeMenu = (returnFocus = false) => {
      if (!menu?.open) return;
      menu.open = false;
      if (returnFocus) (menuReturnFocus || menuSummary).focus({ preventScroll: true });
      menuReturnFocus = null;
    };
    const toggleMenu = () => {
      if (!menu) return;
      if (menu.open) closeMenu(true);
      else {
        revealControls();
        menuReturnFocus = document.activeElement;
        menu.open = true;
        menuSummary.focus({ preventScroll: true });
      }
    };
    on(menuSummary, 'click', () => { menuReturnFocus = menu.open ? null : menuSummary; });
    const toggleInspector = () => {
      if (!inspector) return;
      closeMenu();
      revealControls();
      inspector.open = !inspector.open;
      if (inspector.open) inspector.querySelector('summary').focus();
      else focusCard();
    };
    on(document, 'pointerdown', event => { if (!menu?.contains(event.target)) closeMenu(); });
    if (inspector) inspector.open ||= layout.inspector;
    if (queuePanel && root.querySelector('[data-review-card]')) queuePanel.open = layout.queue;
    [queuePanel, inspector].filter(Boolean).forEach(panel => {
      const summary = panel.querySelector('summary');
      on(summary, 'click', (event) => {
        if (!panel.open) return;
        event.preventDefault(); panel.open = false; focusCard();
      });
      on(panel, 'toggle', () => {
        if (panel === inspector) layout.inspector = panel.open;
        if (panel === queuePanel && root.querySelector('[data-review-card]')) layout.queue = panel.open;
        saveLayout();
        if (!panel.open && panel.contains(document.activeElement) && !summary?.contains(document.activeElement)) focusCard();
      });
    });
    root.querySelectorAll('[data-review-open-details]').forEach((button) => on(button, 'click', (event) => {
      event.preventDefault();
      closeMenu();
      revealControls();
      if (inspector) {
        inspector.open = true;
        const target = button.hasAttribute('data-review-open-evidence')
          ? inspector.querySelector('[data-review-diagnostics]') : inspector;
        target.open = true;
        target.querySelector('summary').focus();
      }
    }));
    on(document, 'keydown', (event) => {
      if (document.querySelector('dialog[open]')) return;
      if (event.key !== 'Escape' || event.defaultPrevented || event.isComposing) return;
      if (menu?.open) {
        event.preventDefault(); closeMenu(true);
        return;
      }
      if (preferences.compact && preferences.hidden) {
        event.preventDefault(); revealControls(); focusCard();
        return;
      }
      const panels = [inspector, queuePanel];
      const panel = panels.find(panel => panel?.open && panel.contains(document.activeElement)) || panels.find(panel => panel?.open);
      if (panel) { event.preventDefault(); panel.open = false; focusCard(); }
    });
    applyMode();
    const claimPanel = root.querySelector('[data-review-claims]');
    const claimList = claimPanel?.querySelector('[data-review-claim-list]');
    const claimCounter = claimPanel?.querySelector('[data-review-claim-count]');
    const claimRows = Array.from(claimList?.querySelectorAll('[data-review-claim]') ?? []);
    const selectedClaims = () => claimRows.filter(row => row.querySelector('input:checked'));
    // Short viewports can show the selection over several scroll positions.
    const viewedClaims = new Set();
    let reviewingClaims = false;
    const updateClaimSummary = () => {
      viewedClaims.clear();
      if (claimCounter) claimCounter.textContent = `${selectedClaims().length}/${claimRows.length}`;
    };
    on(claimPanel, 'change', updateClaimSummary);
    updateClaimSummary();
    const dock = root.querySelector('[data-review-dock]');
    const workspace = root.querySelector('#review-main');
    if (dock && workspace) {
      const dockSize = new ResizeObserver(() => workspace.style.setProperty('--review-dock-height', `${dock.offsetHeight}px`));
      dockSize.observe(dock);
      signal.addEventListener('abort', () => dockSize.disconnect(), { once: true });
    }
    const legend = claimPanel?.querySelector('legend');
    const column = claimPanel?.closest('.review-case-column');
    const visibleClaims = (rows) => {
      if (getComputedStyle(legend).visibility !== 'visible') return [];
      const columnBounds = column.getBoundingClientRect();
      const workspaceBounds = workspace.getBoundingClientRect();
      const dockTop = dock?.getBoundingClientRect().top ?? window.innerHeight;
      const visibleTop = Math.max(0, columnBounds.top, workspaceBounds.top);
      const visibleBottom = Math.min(window.innerHeight, columnBounds.bottom, workspaceBounds.bottom, dockTop);
      const visibleLeft = Math.max(0, columnBounds.left, workspaceBounds.left);
      const visibleRight = Math.min(window.innerWidth, columnBounds.right, workspaceBounds.right);
      return rows.filter(row => {
        const bounds = row.getBoundingClientRect();
        // Vertical visibility decides; a row that is only partly cut off horizontally is still readable
        // and must not trap the keyboard verdict in an endless scroll loop.
        return bounds.height > 0 && bounds.top >= visibleTop - 1 && bounds.bottom <= visibleBottom + 1
          && bounds.right > visibleLeft && bounds.left < visibleRight;
      });
    };
    const rememberVisibleClaims = () => {
      if (reviewingClaims) visibleClaims(selectedClaims()).forEach(row => viewedClaims.add(row));
    };
    on(document, 'scroll', rememberVisibleClaims, true);
    on(window, 'resize', rememberVisibleClaims);
    const showClaimsBeforeVerdict = () => {
      if (!claimPanel) return true;
      const rows = selectedClaims();
      const targets = rows.length ? rows : [claimRows[0] ?? claimPanel.querySelector('#manual-sql summary') ?? legend];
      const visible = visibleClaims(targets);
      const missing = targets.filter(row => !visible.includes(row) && !viewedClaims.has(row));
      if (missing.length === 0) return true;
      revealControls();
      if (reviewingClaims) missing[0].scrollIntoView({ block: 'center', inline: 'nearest' });
      else claimPanel.scrollIntoView({ block: 'start', inline: 'nearest' });
      reviewingClaims = true;
      visible.forEach(row => { if (rows.includes(row)) viewedClaims.add(row); });
      legend.focus({ preventScroll: true });
      return false;
    };
    [fixed, confirm].forEach((button) => on(button, 'click', (event) => {
      if (event.detail === 0 && !showClaimsBeforeVerdict()) event.preventDefault();
    }));
    const network = root.querySelector('[data-review-network]');
    const networkMessage = root.querySelector('[data-review-network-message]');
    const recover = root.querySelector('[data-review-recover]');
    const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)');
    on(window, 'resize', cancelTransition);
    on(document, 'visibilitychange', () => { if (document.hidden) cancelTransition(); });
    on(reducedMotion, 'change', () => { if (reducedMotion.matches) cancelTransition(); });
    const selectedImage = '[data-review-shot]:not([hidden]) [data-review-image]';
    const prepareImage = async (shell) => {
      const image = shell.querySelector(selectedImage);
      if (!image) return true;
      const source = new URL(image.getAttribute('src'), location.href);
      if (source.origin !== location.origin || !source.pathname.startsWith('/artifacts/') || !image.decode) return false;
      image.loading = 'eager';
      // Decode the exact node that will be installed. A slow/broken file must
      // not hold up an already committed assessment indefinitely.
      let deadline;
      try {
        return await Promise.race([
          image.decode().then(() => true, () => false),
          new Promise(resolve => { deadline = window.setTimeout(() => resolve(false), 1200); })
        ]);
      } finally { window.clearTimeout(deadline); }
    };
    const snapshotImage = () => {
      const image = root.querySelector(selectedImage);
      const viewport = image?.closest('[data-review-image-link]');
      if (!image?.complete || !image.naturalWidth || !viewport) return null;
      const box = viewport.getBoundingClientRect();
      // Only the frozen image moves, not captions, controls, forms or listeners.
      const layer = document.createElement('div'); layer.className = 'review-transition-layer';
      layer.setAttribute('aria-hidden', 'true'); layer.inert = true;
      const card = document.createElement('div'); card.className = 'review-transition-image';
      Object.assign(card.style, { left: `${box.x}px`, top: `${box.y}px`, width: `${box.width}px`, height: `${box.height}px` });
      // Retain the already painted image instead of cloning its URL: a clone
      // could refetch/decode a no-cache artifact and flash during the first frame.
      const imageStyle = image.getAttribute('style') || '';
      layer.append(card);
      return { layer, card, image, imageStyle };
    };
    const animateSwap = (snapshot, direction) => new Promise((resolve) => {
      const incoming = root.querySelector('[data-review-shot]:not([hidden]) [data-review-image-link]');
      const animations = [];
      let frame, timeout, finished = false;
      const done = () => {
        if (finished) return;
        finished = true;
        window.cancelAnimationFrame(frame); window.clearTimeout(timeout);
        animations.forEach(animation => animation.cancel());
        snapshot.layer.remove();
        incoming?.classList.remove('review-image-arriving');
        delete root.dataset.reviewArriving;
        delete root.dataset.reviewTransition;
        if (finishTransition === done) finishTransition = undefined;
        resolve();
      };
      finishTransition = done;
      try {
        const x = direction === 'confirmed' ? 1 : direction === 'fixed' ? -1 : 0;
        const distance = Math.min(window.innerWidth * .32, 420);
        const end = x ? `translate3d(${x * distance}px, 14px, 0) rotate(${x * 3}deg)` : 'translate3d(0, -20px, 0)';
        if (x) {
          const stamp = document.createElement('span'); stamp.className = 'review-verdict-stamp';
          stamp.textContent = x > 0 ? t('Verwundbar') : t('Behoben'); stamp.dataset.verdict = direction;
          snapshot.card.append(stamp);
        }
        animations.push(snapshot.card.animate([
          { opacity: 1, transform: 'translate3d(0, 0, 0)' }, { opacity: 0, transform: end }
        ], { duration: x ? 300 : 220, easing: 'cubic-bezier(.4,0,.2,1)', fill: 'both' }));
        if (incoming) {
          incoming.classList.add('review-image-arriving');
          animations.push(incoming.animate([
            { opacity: .35, transform: direction === 'back' ? 'translate3d(0, -18px, 0) scale(.985)' : 'scale(.985)' },
            { opacity: 1, transform: 'none' }
          ], { duration: x ? 360 : 260, easing: 'cubic-bezier(.16,1,.3,1)', fill: 'both' }));
        }
        // Install/layout/decode happens before motion, not between its halves.
        // Give the browser a paint to prepare the temporary compositor layers.
        animations.forEach(animation => { animation.pause(); animation.currentTime = 0; });
        Promise.all(animations.map(animation => animation.finished)).then(done, done);
        frame = window.requestAnimationFrame(() => {
          frame = window.requestAnimationFrame(() => {
            if (!finished) animations.forEach(animation => animation.play());
          });
        });
        timeout = window.setTimeout(done, 1000);
      } catch (_) { done(); } // Cosmetic failure never changes the save outcome.
    });
    const install = (page, url, preparedShell) => {
      const nextShell = preparedShell || document.importNode(page.querySelector('[data-review-shell]'), true);
      const nextRoot = page.querySelector('[data-studio-review]');
      if (!nextShell || !nextRoot) throw new Error('Invalid review response');
      lifecycle.abort();
      root.querySelector('[data-review-shell]').replaceWith(nextShell);
      document.dispatchEvent(new Event('studio:review-shell-replaced'));
      ['reviewTrail', 'reviewDecisionDelay', 'reviewPreloadCount', 'total', 'remaining', 'currentId', 'reviewHost', 'reviewSkipRank', 'reviewCursorRank'].forEach((key) => { root.dataset[key] = nextRoot.dataset[key] || ''; });
      window.LibreBugBountyShortcuts?.update(page);
      document.title = page.title;
      if (url) window.history.pushState(null, '', url);
      initialize();
    };
    const advance = async (page, url, direction) => {
      const nextShell = window.LibreReviewPreload?.importShell(page) || document.importNode(page.querySelector('[data-review-shell]'), true);
      const ready = preferences.compact && !reducedMotion.matches && !document.hidden && await prepareImage(nextShell);
      const snapshot = ready && preferences.compact && !reducedMotion.matches && !document.hidden && Element.prototype.animate ? snapshotImage() : null;
      try {
        if (snapshot) {
          // Lock before mounting the new form, including the preparation frames.
          root.dataset.reviewArriving = 'true';
          root.dataset.reviewTransition = direction;
          snapshot.image.removeAttribute('data-review-image');
          snapshot.card.append(snapshot.image);
          root.append(snapshot.layer);
        }
        install(page, url, nextShell);
        if (snapshot) {
          // Aborting the old viewer restores native image attributes; keep
          // its last zoom/pan geometry for this one inert outgoing layer.
          snapshot.image.setAttribute('style', snapshot.imageStyle);
          await animateSwap(snapshot, direction);
        }
      } finally {
        snapshot?.layer.remove();
        delete root.dataset.reviewArriving;
        delete root.dataset.reviewTransition;
      }
    };
    const send = async (actionForm, submitter) => {
      // A lost response may follow a committed POST. Never retry it automatically.
      const direction = actionForm === backForm ? 'back' : [skipForm, deferForm, quickDeferForm].includes(actionForm) ? 'skip' : submitter.value;
      networkMessage.textContent = submitStatus?.textContent || t('Bewertung wird gespeichert …');
      // Quick saves should not flash a status banner over every card.
      const progressTimer = window.setTimeout(() => { if (!signal.aborted) network.hidden = false; }, 180);
      const request = new AbortController();
      let deadline;
      try {
        const data = window.LibreReviewQueue ? await window.LibreReviewQueue.prepareNative(actionForm) : new FormData(actionForm);
        if (submitter.name) data.append(submitter.name, submitter.value);
        // Queue draining has its own status and timeout; budget the POST only
        // once it starts, allowing SQLite's 60-second contention wait to finish.
        deadline = window.setTimeout(() => request.abort(), 90000);
        const response = await fetch(actionForm.action, { method: 'POST', body: data, credentials: 'same-origin', signal: request.signal, headers: { Accept: 'text/html' } });
        const html = await response.text();
        const page = new DOMParser().parseFromString(html, 'text/html');
        const destination = new URL(response.url);
        if (destination.origin !== location.origin || !page.querySelector('[data-review-shell]')) throw new Error('Invalid review response');
        if (!response.ok) {
          if (page.querySelector('[data-review-error]')) { install(page); return; }
          throw new Error('Review request failed');
        }
        if (!response.redirected || destination.pathname !== '/review') throw new Error('Missing confirmation');
        if (actionForm === resetForm || actionForm === resumeForm) install(page, destination.href);
        else await advance(page, destination.href, direction);
      } catch (_) {
        network.hidden = false; network.setAttribute('role', 'alert');
        networkMessage.textContent = t('Der Speicherstand ist unklar. Bitte lade Review neu, bevor du weiter bewertest.');
        recover.hidden = false;
        network.focus({ preventScroll: true });
      } finally { window.clearTimeout(deadline); window.clearTimeout(progressTimer); }
    };

    const delaySeconds = [3, 5].includes(Number(root.dataset.reviewDecisionDelay)) ? Number(root.dataset.reviewDecisionDelay) : 0;
    const delayStatus = root.querySelector('[data-review-delay-status]');
    const delayProgress = root.querySelector('[data-review-delay-progress]');
    const judgments = Array.from(root.querySelectorAll('button[name="assessment"]:not([value="keep"]), [data-review-quick-defer]'));
    const originalDisabled = new Map(judgments.map((button) => [button, button.disabled]));
    let delayLocked = false;
    let delayTimer = null;
    let readinessGeneration = 0;
    signal.addEventListener('abort', () => { window.clearTimeout(delayTimer); ++readinessGeneration; }, { once: true });
    const setDelayLocked = (locked) => {
      delayLocked = locked;
      root.dataset.reviewDelayLocked = String(locked);
      judgments.forEach((button) => { button.disabled = originalDisabled.get(button) || locked; });
    };
    const startDecisionDelay = () => {
      const generation = ++readinessGeneration;
      window.clearTimeout(delayTimer);
      if (!delaySeconds || !form || !judgments.some((button) => !originalDisabled.get(button))) {
        setDelayLocked(false);
        return;
      }
      setDelayLocked(true);
      if (delayStatus) delayStatus.textContent = t('Bild wird geladen …');
      if (delayProgress) { delayProgress.hidden = true; delayProgress.value = 0; }
      const ready = () => {
        if (generation !== readinessGeneration) return;
        const started = performance.now();
        if (delayProgress) delayProgress.hidden = false;
        const update = () => {
          if (generation !== readinessGeneration) return;
          const elapsed = performance.now() - started;
          const remaining = Math.max(0, Math.ceil(delaySeconds - elapsed / 1000));
          if (delayProgress) delayProgress.value = Math.min(1, elapsed / (delaySeconds * 1000));
          if (remaining === 0) {
            setDelayLocked(false);
            if (delayStatus) delayStatus.textContent = t('Bewertung bereit.');
            if (delayProgress) delayProgress.hidden = true;
            return;
          }
          if (delayStatus) delayStatus.textContent = t('Bewertung in {seconds} s', { seconds: remaining });
          delayTimer = window.setTimeout(update, 100);
        };
        update();
      };
      const image = root.querySelector('[data-review-shot]:not([hidden]) [data-review-image]');
      if (!image || image.complete) ready();
      else {
        on(image, 'load', ready, { once: true });
        on(image, 'error', ready, { once: true });
      }
    };

    // Keep the submitter enabled: its name/value belongs in the native POST.
    const actionForms = [form, skipForm, backForm, resetForm, deferForm, quickDeferForm, resumeForm].filter(Boolean);
    actionForms.forEach((actionForm) => {
      on(actionForm, 'submit', (event) => {
        if (submitting || root.dataset.reviewArriving === 'true' || !event.submitter || event.submitter.disabled || (delayLocked && originalDisabled.has(event.submitter))) {
          event.preventDefault();
          return;
        }
        if (actionForm === form && event.submitter.value !== 'discarded') {
          const reason = form.elements.namedItem('discard_reason');
          if (reason) reason.value = '';
        }
        if (window.LibreReviewQueue?.trySubmit(actionForm, event.submitter)) { event.preventDefault(); return; }
        submitting = true;
        root.dataset.reviewSubmitting = 'true';
        actionForm.dataset.submitting = 'true';
        actionForm.setAttribute('aria-busy', 'true');
        [fixed, confirm, keep, skip, back, quickDefer].forEach((button) => button?.setAttribute('aria-disabled', 'true'));
        if (submitStatus) submitStatus.textContent = actionForm === backForm ? t('Vorheriger Fall wird geöffnet …')
          : actionForm === resetForm ? t('Bewertung wird zurückgesetzt …')
          : actionForm === skipForm ? t('Nächster Fall wird geöffnet …')
            : event.submitter.value === 'keep' ? t('Sichtung wird gespeichert …') : t('Bewertung wird gespeichert …');
        if (window.fetch && window.AbortController) { event.preventDefault(); void send(actionForm, event.submitter); }
      });
    });
    on(root, 'click', (event) => {
      if ((submitting || root.dataset.reviewArriving === 'true') && event.target instanceof Element && event.target.closest('a, button, summary') && !event.target.closest('[data-review-recover], [data-review-save-queue], [data-review-density-toggle], [data-review-chrome-toggle], [data-review-open-details], [data-review-menu] > summary, [data-review-inspector] > summary')) event.preventDefault();
    });
    on(window, 'pageshow', (event) => {
      if (!event.persisted) return;
      submitting = false;
      delete root.dataset.reviewSubmitting;
      [fixed, confirm, keep, skip, back, quickDefer].forEach((button) => button?.removeAttribute('aria-disabled'));
      actionForms.forEach((actionForm) => {
        delete actionForm.dataset.submitting;
        actionForm.removeAttribute('aria-busy');
      });
      if (submitStatus) submitStatus.textContent = '';
      if (event.persisted) startDecisionDelay();
    });

    const selectShot = (id, updateAddress = false) => {
      const shots = Array.from(root.querySelectorAll('[data-review-shot]'));
      const selected = shots.find((shot) => shot.dataset.reviewShot === id);
      if (!selected || submitting || root.dataset.reviewArriving === 'true') return;
      shots.forEach((shot) => { shot.hidden = shot !== selected; });
      root.querySelectorAll('[data-review-shot-link]').forEach((link) => {
        if (link.dataset.reviewShotLink === id) link.setAttribute('aria-current', 'true');
        else link.removeAttribute('aria-current');
      });
      root.querySelectorAll('[data-review-displayed-evidence]').forEach((input) => { input.value = id; });
      if (updateAddress) {
        const url = new URL(window.location.href);
        url.searchParams.set('evidence', id);
        window.history.replaceState(window.history.state, '', url);
        const returnUrl = new URL('/review', window.location.origin);
        ['kind', 'images', 'after', 'after_rank', 'evidence', 'trail', 'card'].forEach((name) => {
          if (url.searchParams.has(name)) returnUrl.searchParams.set(name, url.searchParams.get(name));
        });
        root.querySelectorAll('[data-review-return-link]').forEach((link) => {
          const destination = new URL(link.href);
          destination.searchParams.set('return_to', `${returnUrl.pathname}${returnUrl.search}`);
          link.href = destination.href;
        });
      }
      viewer?.select();
      startDecisionDelay();
      // Selecting a displayed image deliberately leaves the assessment basis alone.
    };
    root.querySelectorAll('[data-review-shot-link]').forEach((link) => {
      on(link, 'click', (event) => {
        if (event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey || submitting) return;
        event.preventDefault();
        selectShot(link.dataset.reviewShotLink, true);
      });
    });

    const copyStatus = root.querySelector('[data-review-copy-status]');
    const copyButton = root.querySelector('[data-review-copy="review-url"]');
    const copyText = copyButton && document.getElementById(copyButton.dataset.reviewCopy);
    const copyPoc = async (event) => {
      if (!copyText || submitting || root.dataset.reviewArriving === 'true') return;
      try {
        if (navigator.clipboard?.writeText) {
          await navigator.clipboard.writeText(copyText.textContent);
        } else {
          // Local HTTP demos may lack the secure-context clipboard API.
          const field = document.createElement('textarea');
          field.className = 'lbb-visually-hidden';
          field.value = copyText.textContent;
          field.readOnly = true;
          field.tabIndex = -1;
          const previous = document.activeElement;
          root.append(field);
          try {
            field.select();
            if (!document.execCommand('copy')) throw new Error('Clipboard unavailable');
          } finally {
            field.remove();
            previous?.focus({ preventScroll: true });
          }
        }
        if (copyStatus) copyStatus.textContent = t('URL kopiert.');
        if (event?.detail > 0 && !hasSelection()) focusCard();
      } catch {
        if (copyStatus) copyStatus.textContent = t('Markiere die URL und kopiere sie manuell.');
      }
    };
    if (copyText) {
      copyButton.hidden = false;
      on(copyButton, 'click', copyPoc);
    }

    const hasSelection = () => Boolean(window.getSelection()?.toString());
    const editable = (target) => target instanceof Element && Boolean(target.closest('input, textarea, select, [contenteditable]:not([contenteditable="false"]), [role="textbox"], [role="combobox"], [role="slider"], [role="grid"]'));
    const interactive = (target) => {
      if (!(target instanceof Element)) return false;
      const control = target.closest('a, button, input, textarea, select, summary, [contenteditable]:not([contenteditable="false"]), [role="textbox"], [role="combobox"]');
      if (control?.matches('[data-review-image-link]:not([href])')) return control.dataset.zoomed === 'true';
      return Boolean(control);
    };
    const submitAction = (actionForm, button) => {
      if (!submitting && actionForm && button && !button.disabled && typeof actionForm.requestSubmit === 'function') actionForm.requestSubmit(button);
    };
    const confirmFinding = () => submitAction(form, confirm);
    const markFixed = () => submitAction(form, fixed);
    root.querySelectorAll('[data-review-poc-open]').forEach((link) => {
      on(link, 'click', (event) => {
        // Mouse opening returns keyboard review focus; Tab/Enter retains native focus.
        if (!submitting && event.detail > 0 && !hasSelection()) focusCard();
      });
    });
    const defaultKeys = { fixed: 'ArrowLeft', confirmed: 'ArrowRight', skip: 'Enter', back: 'ArrowDown', poc: 'ArrowUp', focus: 'f', menu: 'm', details: 'i', controls: 'h', copy: 'c', manual_sql: 's', quick_defer: 'd' };
    const matchesShortcut = (event, action) => window.LibreBugBountyShortcuts
      ? window.LibreBugBountyShortcuts.matches(event, `review.${action}`)
      : !event.ctrlKey && !event.metaKey && !event.altKey && !event.shiftKey && event.key === defaultKeys[action];
    window.LibreBugBountyShortcuts?.refresh(root);
    // At most one eligible claim per number key. Custom Review shortcuts
    // retain priority, and additional findings remain selectable by Tab/click.
    const claimShortcuts = new Map();
    const occupiedKeys = Object.keys(defaultKeys).map(action => window.LibreBugBountyShortcuts?.label(`review.${action}`));
    const availableDigits = [...'123456789'].filter(digit => !occupiedKeys.includes(digit));
    claimList?.querySelectorAll('[data-review-claim]:has(input:enabled)').forEach((row, index) => {
      const digit = availableDigits[index];
      if (!digit) return;
      const hint = row.querySelector('[data-review-claim-key]');
      const checkbox = row.querySelector('input[type="checkbox"]');
      hint.textContent = digit;
      hint.hidden = false;
      checkbox.setAttribute('aria-keyshortcuts', digit);
      claimShortcuts.set(digit, checkbox);
    });
    on(document, 'keydown', (event) => {
      if (document.querySelector('dialog[open]')) return;
      if (event.target instanceof Element && event.target.closest('[data-review-novnc]')) return;
      const nativeActivation = ['Enter', ' '].includes(event.key) && interactive(event.target);
      const displayAction = ['focus', 'menu', 'details', 'copy', ...(preferences.compact ? ['controls'] : [])].find(action => matchesShortcut(event, action));
      if (displayAction && !event.defaultPrevented && !event.isComposing && !editable(event.target) && !nativeActivation && !hasSelection()) {
        event.preventDefault();
        if (!event.repeat) ({ focus: toggleMode, menu: toggleMenu, details: toggleInspector, controls: toggleChrome, copy: copyPoc })[displayAction]();
        return;
      }
      // Native Enter still activates a focused action once, regardless of its
      // configured global shortcut. A held key must not submit a series.
      if (event.repeat && event.key === 'Enter' && event.target instanceof Element
        && event.target.closest('[data-review-poc-open], [data-review-fixed], [data-review-confirm], [data-review-back], [data-review-skip], [data-review-quick-defer], [data-review-keep], [data-review-discard] button[type="submit"], [data-review-form] button[type="submit"]')) {
        event.preventDefault();
        return;
      }
      if (event.defaultPrevented || event.isComposing || interactive(event.target) || hasSelection()) return;
      const manualSql = root.querySelector('[data-review-manual-sql]');
      if (manualSql && matchesShortcut(event, 'manual_sql') && !menu?.open) {
        event.preventDefault();
        if (!event.repeat && !submitting && root.dataset.reviewArriving !== 'true') {
          manualSql.closest('details').open = true;
          manualSql.parentElement.querySelector('textarea')?.focus();
        }
        return;
      }
      const action = ['fixed', 'confirmed', 'skip', 'back', 'poc', 'quick_defer'].find(action => matchesShortcut(event, action));
      if (!action) {
        const checkbox = claimShortcuts.get(event.key);
        if (!checkbox || event.ctrlKey || event.metaKey || event.altKey || event.shiftKey || menu?.open) return;
        event.preventDefault();
        if (!event.repeat && !submitting && root.dataset.reviewArriving !== 'true') checkbox.click();
        return;
      }
      event.preventDefault();
      if (event.repeat || submitting || root.dataset.reviewArriving === 'true') return;
      if (action === 'confirmed' || action === 'fixed') {
        if (!delayLocked && showClaimsBeforeVerdict()) (action === 'confirmed' ? confirmFinding : markFixed)();
      }
      else if (action === 'back') submitAction(backForm, back);
      else if (action === 'skip') submitAction(skipForm, skip);
      else if (action === 'quick_defer') submitAction(quickDeferForm, quickDefer);
      else if (action === 'poc' && poc) poc.click();
    });
    startDecisionDelay();

    // Gestures live on a dedicated strip. The screenshot keeps normal zoom/link
    // behavior, and vertical page scrolling never counts as a decision.
    const gesture = root.querySelector('[data-review-gesture]');
    if (gesture && fixed && !originalDisabled.get(fixed) && confirm && !originalDisabled.get(confirm) && typeof form?.requestSubmit === 'function' && 'PointerEvent' in window) {
      gesture.hidden = false;
      let active = null;
      const pointers = new Set();
      const clearGesture = () => {
        if (active && gesture.hasPointerCapture?.(active.id)) gesture.releasePointerCapture(active.id);
        active = null;
        delete gesture.dataset.direction;
      };
      on(document, 'pointerdown', (event) => {
        if (active && active.id !== event.pointerId) clearGesture();
      }, true);
      // A cancelled multitouch gesture may release capture before the pointer is
      // lifted. Keep the pointer set correct even when it ends outside the strip.
      on(document, 'pointerup', (event) => {
        pointers.delete(event.pointerId);
        if (active?.id === event.pointerId && event.target instanceof Node && !gesture.contains(event.target)) clearGesture();
      }, true);
      on(document, 'pointercancel', (event) => {
        pointers.delete(event.pointerId);
        if (active?.id === event.pointerId) clearGesture();
      }, true);
      on(gesture, 'pointerdown', (event) => {
        pointers.add(event.pointerId);
        if (pointers.size > 1) {
          clearGesture();
          return;
        }
        if (!event.isPrimary || event.button !== 0 || submitting || delayLocked || interactive(event.target) || hasSelection()) return;
        active = { id: event.pointerId, x: event.clientX, y: event.clientY, started: performance.now(), cancelled: false };
        gesture.setPointerCapture?.(event.pointerId);
      });
      on(gesture, 'pointermove', (event) => {
        if (!active || active.id !== event.pointerId) return;
        const dx = event.clientX - active.x;
        const dy = event.clientY - active.y;
        if (Math.abs(dy) > 18 && Math.abs(dy) > Math.abs(dx) * 0.7) active.cancelled = true;
        if (active.cancelled || hasSelection()) {
          delete gesture.dataset.direction;
          return;
        }
        if (Math.abs(dx) > 24 && Math.abs(dx) > Math.abs(dy) * 1.6) gesture.dataset.direction = dx > 0 ? 'right' : 'left';
        else delete gesture.dataset.direction;
      });
      on(gesture, 'pointerup', (event) => {
        pointers.delete(event.pointerId);
        if (!active || active.id !== event.pointerId) return;
        const dx = event.clientX - active.x;
        const dy = event.clientY - active.y;
        const qualifies = !active.cancelled && !submitting && !delayLocked && !hasSelection() && performance.now() - active.started < 1600 && Math.abs(dx) >= 85 && Math.abs(dx) > Math.abs(dy) * 1.8;
        clearGesture();
        if (!qualifies) return;
        if (dx > 0) confirmFinding();
        else markFixed();
      });
      on(gesture, 'pointercancel', (event) => {
        pointers.delete(event.pointerId);
        clearGesture();
      });
      on(gesture, 'lostpointercapture', () => {
        active = null;
        delete gesture.dataset.direction;
      });
    }

    window.LibreReviewPreload?.update(root, signal);
    window.LibreReviewQueue?.update(root, { advance });

    // The new card is the primary destination after a native redirect. Errors
    // receive focus first and retain the form values instead of advancing.
    const focusTarget = root.querySelector('[data-review-error]') || root.querySelector('[data-review-focus]');
    if (focusTarget && window.location.hash === '') { if (root.querySelector('[data-review-error]')) focusTarget.focus({ preventScroll: true }); else focusCard(); }
  };
  window.addEventListener('popstate', () => window.location.reload());
  initialize();
})();
