(() => {
  'use strict';
  const form = document.querySelector('[data-ai-profile-form]');
  const summary = document.querySelector('[data-ai-errors]');
  if (summary) summary.focus();
  if (!form) return;
  const values = () => JSON.stringify(Array.from(new FormData(form)).filter(([key]) => key !== '_token'));
  const original = values();
  const retained = form.dataset.unsaved === 'true';
  let submitting = false;
  form.addEventListener('submit', () => { submitting = true; });
  window.addEventListener('pageshow', () => { submitting = false; });
  window.addEventListener('beforeunload', (event) => {
    if (!submitting && (retained || values() !== original)) {
      event.preventDefault();
      event.returnValue = '';
    }
  });

  const preview = form.querySelector('[data-writing-preview]');
  const add = form.querySelector('[data-add-block]');
  const blocks = Array.from(form.querySelectorAll('[data-writing-block]'), (row) => ({
    row,
    name: row.querySelector('[data-block-name]'),
    position: row.querySelector('[data-block-position]'),
    text: row.querySelector('[data-block-text]'),
    remove: row.querySelector('[data-remove-block]'),
    summary: row.querySelector('summary'),
  }));
  const replacements = JSON.parse(preview.dataset.replacements);
  const updatePreview = () => {
    const parts = {start: [], opening: [], closing: []};
    blocks.forEach(({row, name, position, text, summary}) => {
      summary.textContent = name.value.trim() || row.dataset.emptyLabel;
      if (row.hidden || !name.value.trim() || !text.value.trim() || !Object.hasOwn(parts, position.value)) return;
      parts[position.value].push(text.value.replace(/\{[a-z]+\}/gi, (slot) => replacements[slot] ?? slot));
    });
    preview.textContent = [
      ...parts.start, preview.dataset.opening, ...parts.opening, preview.dataset.technical, preview.dataset.closing, ...parts.closing,
    ].filter(Boolean).join('\n\n');
    add.hidden = blocks.every(({row}) => !row.hidden);
  };
  blocks.forEach(({row, name, text, remove}) => {
    row.dataset.emptyLabel = add.dataset.emptyLabel;
    row.hidden = !name.value && !text.value;
    remove.hidden = false;
    remove.addEventListener('click', () => {
      name.value = '';
      text.value = '';
      row.hidden = true;
      updatePreview();
      add.focus();
    });
  });
  add.addEventListener('click', () => {
    // Keep visible rows in profile order even when a middle row was cleared.
    const lastVisible = blocks.findLastIndex(({row}) => !row.hidden);
    const {row, name} = blocks.find(({row}, index) => row.hidden && index > lastVisible)
      ?? blocks.find(({row}) => row.hidden);
    row.hidden = false;
    row.open = true;
    name.focus();
    updatePreview();
  });
  form.addEventListener('input', updatePreview);
  updatePreview();
})();
