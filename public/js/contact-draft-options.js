(() => {
  'use strict';
  const selector = '[data-contact-draft-options]';
  const de = document.documentElement.lang === 'de';
  const prices = new Intl.NumberFormat(de ? 'de' : 'en', {maximumFractionDigits: 6});

  function update(panel) {
    const choiceStep = panel.closest('[data-guided-draft]');
    if (choiceStep) {
      const route = panel.form.querySelector('input[name="candidate"]:checked');
      choiceStep.hidden = choiceStep.dataset.fixedChannel !== 'email' && route?.dataset.channel !== 'email';
      panel.disabled = choiceStep.hidden;
    }
    const options = [...panel.querySelectorAll('select[name="profile"], select[name="reviewer"]')]
      .map(select => select.selectedOptions[0]);
    const cost = options.reduce((total, option) => total + Number(option?.dataset.estimate || 0), 0);
    const overBudget = cost > Number(panel.dataset.budget);
    const output = panel.querySelector('[data-draft-total]');
    output.textContent = (de ? 'Geschätzt für diesen Fall · ' : 'Estimated for this case · ') + prices.format(cost / 1000000) + ' USD';
    output.hidden = false;
    panel.querySelector('[data-draft-budget-warning]').hidden = !overBudget;
    panel.querySelector('button[value="guided_draft"]').disabled = overBudget;
    const consent = panel.querySelector('[data-draft-live-consent]');
    if (consent) {
      const live = options.some(option => option?.dataset.live === '1');
      const checkbox = consent.querySelector('input');
      consent.hidden = !live;
      checkbox.checked = false;
      checkbox.disabled = !live;
      checkbox.required = live;
    }
  }

  function initialize() {
    document.querySelectorAll(selector).forEach(update);
  }
  document.addEventListener('change', event => {
    if (event.target.matches('input[name="candidate"]')) {
      event.target.form?.querySelectorAll(selector).forEach(update);
      return;
    }
    const panel = event.target.closest(selector);
    if (panel && event.target.matches('select, input[name="writingStyle"]')) update(panel);
  });
  document.addEventListener('contact-research:updated', initialize);
  window.addEventListener('pageshow', initialize);
  initialize();
})();
