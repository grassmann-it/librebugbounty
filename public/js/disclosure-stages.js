(() => {
  const lead = document.querySelector('[data-operator-bundle-lead]');
  const members = [...document.querySelectorAll('[data-lead-order]')]
    .sort((a, b) => Number(a.dataset.leadOrder) - Number(b.dataset.leadOrder));
  if (lead && members.length) {
    const updateLead = () => {
      lead.textContent = members.find(member => member.checked)?.dataset.leadLabel || lead.dataset.default;
    };
    for (const member of members) member.addEventListener('change', updateLead);
    window.addEventListener('pageshow', updateLead);
  }
  for (const form of document.querySelectorAll('[data-disclosure-stages]')) {
    const { t } = window.LibreBugBountyI18n;
    form.addEventListener('submit', async event => {
      event.preventDefault();
      const button = event.submitter;
      if (form.dataset.submitting) return;
      const fields = new FormData(form);
      const ids = fields.getAll('ids[]');
      const path = button?.getAttribute('formaction') || form.getAttribute('action');
      const results = form.querySelector('[data-stage-results]');
      const label = id => [...form.querySelectorAll('[name="ids[]"]')]
        .find(input => input.value === id)?.closest('label')?.textContent.trim() || id;
      const show = (message, id = '') => {
        const entry = document.createElement('li');
        entry.textContent = id ? label(id) + ' · ' + message : message;
        results.append(entry);
      };
      results.replaceChildren();
      if (!ids.length) {
        show(t('stages.case_missing'));
        return;
      }
      const body = { ids, _token: fields.get('_token') };
      if (path === '/stages/enqueue' || path === '/stages/advance') body.target = Number(fields.get('target'));
      if (path === '/stages/advance') {
        body.revisions = Object.fromEntries(ids.map(id => [id, fields.get(`revisions[${id}]`)]));
      }
      if (path === '/stages/enqueue' || path === '/stages/advance') body.budget = fields.get('budget');
      if (path === '/stages/feedback') body.feedback = fields.get('feedback');
      form.dataset.submitting = '1';
      try {
        const response = await fetch(path, {
          method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body),
        });
        const data = await response.json();
        if (!response.ok) show(data.error.message);
        else for (const result of data.results) show(result.message, result.id);
      } catch {
        show(t('Ergebnis unbekannt. Prüfe die Fälle vor einem erneuten Versuch.'));
      } finally {
        delete form.dataset.submitting;
      }
    });
  }
})();
