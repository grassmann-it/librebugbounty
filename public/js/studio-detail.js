(() => {
  'use strict';

  const t = window.LibreBugBountyI18n?.t || ((key) => key);

  const root = document.querySelector('[data-studio-detail]');
  if (!root) return;

  // A file may disappear or fail decoding after the read-only header check.
  root.querySelectorAll('[data-comparison-image]').forEach((image) => {
    const unavailable = () => {
      image.closest('[data-comparison-image-link]').hidden = true;
      image.closest('[data-comparison-side]').querySelector('[data-comparison-missing]').hidden = false;
    };
    image.addEventListener('error', unavailable);
    if (image.complete && image.naturalWidth === 0) unavailable();
  });

  // CSS handles fragment visibility even without JavaScript.
  const tabs = root.querySelectorAll('[data-case-tab]');
  const pickers = root.querySelectorAll('[data-shot-select]');
  const selectedTab = root.querySelector('[data-case-selected]')?.dataset.casePanel;
  const fragmentTarget = () => {
    // A deferred script can run before the browser applies :target on first load.
    try {
      const target = document.getElementById(decodeURIComponent(window.location.hash.slice(1)));
      return root.contains(target) ? target : null;
    } catch {
      return null;
    }
  };
  const syncNavigation = () => {
    const target = root.querySelector(':target') ?? fragmentTarget();
    let opened = false;
    for (let fold = target?.parentElement?.closest('details'); fold; fold = fold.parentElement?.closest('details')) {
      if (fold.open) continue;
      fold.open = true;
      opened = true;
    }
    if (opened) target.scrollIntoView();

    const activeTab = target?.dataset.caseAnchor ?? target?.closest('[data-case-panel]')?.dataset.casePanel ?? selectedTab;
    tabs.forEach(tab => {
      if (tab.dataset.caseTab === activeTab) tab.setAttribute('aria-current', 'page');
      else tab.removeAttribute('aria-current');
    });
    root.querySelectorAll('.studio-assessment-form input[name="tab"]').forEach(input => { input.value = activeTab; });
    const selected = target?.closest('[data-shot-id]')?.dataset.shotId ?? pickers[0]?.dataset.shotSelect;
    pickers.forEach(picker => {
      if (picker.dataset.shotSelect === selected) picker.setAttribute('aria-current', 'true');
      else picker.removeAttribute('aria-current');
    });
  };
  window.addEventListener('hashchange', syncNavigation);
  syncNavigation();

  const copyStatus = root.querySelector('[data-copy-status]');
  root.querySelectorAll('[data-copy-target]').forEach((button) => {
    const text = document.getElementById(button.dataset.copyTarget);
    if (!text || !navigator.clipboard || !navigator.clipboard.writeText) return;
    button.hidden = false;
    button.addEventListener('click', async () => {
      try {
        await navigator.clipboard.writeText(text.textContent);
        if (copyStatus) copyStatus.textContent = t('URL kopiert.');
      } catch {
        if (copyStatus) copyStatus.textContent = t('Kopieren nicht verfügbar. Markiere die URL und kopiere sie manuell.');
      }
    });
  });

  const noteForm = root.querySelector('[data-studio-notes]');
  const notes = noteForm?.querySelector('textarea');
  const noteState = noteForm?.querySelector('[data-note-state]');
  if (notes && noteState) {
    const initial = notes.value;
    const updateState = () => {
      const dirty = notes.value !== initial;
      noteState.dataset.dirty = String(dirty);
      noteState.textContent = t(dirty ? 'Ungespeichert' : 'Explizit speichern');
    };
    notes.addEventListener('input', updateState);
    // Back/forward form restoration can occur after the initial script run.
    window.addEventListener('pageshow', updateState);
    updateState();
  }
})();
