(() => {
  'use strict';
  const form = document.getElementById('settings-preferences');
  if (!form) return;

  const controls = [...form.elements].filter(control => control.hasAttribute('data-saved-value'));
  const state = form.querySelector('[data-settings-state]');
  const bar = state.closest('.studio-settings-savebar');
  const discard = bar.querySelector('[data-settings-discard]');
  const save = form.querySelector('button[type="submit"]');
  const serverErrors = form.hasAttribute('data-settings-invalid');
  const guard = event => { event.preventDefault(); event.returnValue = ''; };
  const integerInputs = controls.filter(control => control.hasAttribute('data-integer-validation'));

  const update = () => {
    for (const control of integerInputs) {
      control.setCustomValidity('');
      if (control.validity.valid && (!/^\d+$/.test(control.value) ||
          Number(control.value) < Number(control.min) || Number(control.value) > Number(control.max))) {
        control.setCustomValidity(control.dataset.integerValidation);
      }
    }
    const dirty = controls.some(control => control.validity.badInput ||
      (control.type === 'checkbox' ? (control.checked ? '1' : '0') : control.value) !== control.dataset.savedValue);
    const message = dirty ? state.dataset.dirty : state.dataset.clean;
    if (state.textContent !== message) state.textContent = message;
    state.classList.toggle('lbb-setting-changed', dirty);
    bar.toggleAttribute('data-settings-dirty', dirty);
    discard.hidden = !dirty && !serverErrors;
    save.disabled = !dirty && !serverErrors;
    if (dirty) window.addEventListener('beforeunload', guard);
    else window.removeEventListener('beforeunload', guard);
  };

  form.addEventListener('input', update);
  form.addEventListener('change', update);
  form.addEventListener('submit', () => window.removeEventListener('beforeunload', guard));
  window.addEventListener('pageshow', update);

  discard.addEventListener('click', () => {
    if (serverErrors) {
      window.removeEventListener('beforeunload', guard);
      window.location.assign('/settings');
      return;
    }
    for (const control of controls) {
      if (control.type === 'checkbox') control.checked = control.dataset.savedValue === '1';
      else control.value = control.dataset.savedValue;
    }
    update();
    state.focus({ preventScroll: true });
  });
  update();
  if (serverErrors) (form.querySelector('[aria-invalid="true"]') || form.querySelector('#settings-shortcut-error'))?.focus();
})();
