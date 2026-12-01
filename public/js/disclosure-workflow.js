(() => {
  const workflow = document.querySelector('[data-workflow]');
  if (!workflow) return;
  const rows = Array.from(workflow.querySelectorAll('[data-workflow-row]'));
  const batch = workflow.querySelector('[data-workflow-batch]');
  const checks = Array.from(workflow.querySelectorAll('[data-workflow-select]'));
  const hint = workflow.querySelector('[data-workflow-shortcuts]');
  if (hint) hint.hidden = false;
  const results = document.getElementById('workflow-results');
  if (results && location.hash === '#workflow-results') results.focus();

  workflow.addEventListener('focusin', ({ target }) => {
    if (target.closest('.workflow-row') && !target.matches('[data-workflow-row]')) {
      target.scrollIntoView({ block: 'nearest' });
    }
  });

  const shell = workflow.closest('.workflow-shell');
  const dockedElements = [shell.querySelector('[data-studio-header]'), batch, shell.querySelector('.lbb-product-bar')].filter(Boolean);
  const updateLayout = () => {
    const viewportHeight = document.documentElement.clientHeight;
    const chromeHeight = dockedElements.reduce((height, element) => height + element.getBoundingClientRect().height, 0);
    // Reserve at least half of the viewport for the rows before docking the controls.
    shell.toggleAttribute('data-workflow-docked', viewportHeight - chromeHeight >= viewportHeight / 2);
    const focused = document.activeElement;
    if (shell.contains(focused)) focused.scrollIntoView({ block: 'nearest' });
  };
  const layoutObserver = new ResizeObserver(updateLayout);
  for (const element of dockedElements) layoutObserver.observe(element, { box: 'border-box' });
  window.addEventListener('resize', updateLayout);
  window.addEventListener('pageshow', updateLayout);

  if (batch) {
    const count = batch.querySelector('[data-workflow-count]');
    const clear = batch.querySelector('[data-workflow-clear]');
    const limit = batch.querySelector('[data-workflow-limit]');
    const buttons = Array.from(batch.querySelectorAll('[data-workflow-bulk]'));
    const targets = batch.elements.namedItem('target');

    const update = () => {
      const selected = checks.filter(check => check.checked);
      const tooMany = selected.length > Number(workflow.dataset.limit);
      limit.hidden = !tooMany;
      clear.hidden = !selected.length;
      batch.toggleAttribute('data-empty', !selected.length);
      if (targets) {
        const minimum = Math.max(1, ...selected.map(check => Number(check.dataset.minTarget)));
        for (const option of targets.options) option.disabled = !!option.value && Number(option.value) < minimum;
        if (targets.selectedOptions[0]?.disabled) targets.value = '';
      }
      let unavailable = false;
      for (const button of buttons) {
        const unsupported = selected.some(check => !check.dataset.actions.split(' ').includes(button.dataset.workflowBulk));
        button.disabled = !selected.length || tooMany || unsupported;
        unavailable ||= unsupported;
      }
      const selection = count.dataset.label.replace('{count}', selected.length);
      count.textContent = unavailable && !tooMany ? selection + '. ' + count.dataset.unavailableLabel : selection;
    };
    workflow.addEventListener('change', update);
    clear.addEventListener('click', () => {
      const first = checks.find(check => check.checked);
      for (const check of checks) check.checked = false;
      update();
      first?.focus();
    });
    count.hidden = false;
    update();
    window.addEventListener('pageshow', update);
  }

  document.addEventListener('keydown', event => {
    if (event.defaultPrevented || event.isComposing || event.ctrlKey || event.metaKey || event.altKey || event.shiftKey
        || document.querySelector('dialog[open]')) return;
    const target = event.target;
    if (!(target instanceof HTMLElement)) return;
    if (event.key === 'Escape') {
      const details = target.closest('.workflow-disclosure[open]');
      if (details) {
        details.open = false;
        details.querySelector('summary').focus();
        event.preventDefault();
      }
      return;
    }
    if (target !== document.body && target !== workflow && target !== results && !target.matches('[data-workflow-row]')) return;
    const key = event.key.toLowerCase();
    let index = rows.indexOf(target);
    if ((key === 'j' || key === 'k') && rows.length) {
      event.preventDefault();
      if (index === -1) index = key === 'j' ? 0 : rows.length - 1;
      else index = Math.max(0, Math.min(rows.length - 1, index + (key === 'j' ? 1 : -1)));
      rows[index].focus();
    } else if (index !== -1 && key === 'x') {
      const check = rows[index].querySelector('[data-workflow-select]');
      if (check) {
        event.preventDefault();
        check.click();
      }
    } else if (index !== -1 && key === 'enter' && !event.repeat) {
      const control = rows[index].querySelector('[data-workflow-open]');
      if (control) {
        event.preventDefault();
        control.focus();
        control.click();
      }
    }
  });
})();
