(() => {
  'use strict';
  const format = new Intl.NumberFormat(document.documentElement.lang);
  function render(count, period) {
    if (!Number.isInteger(count) || count < 0) return;
    const badge = document.querySelector('[data-footer-count="intake"]');
    const label = document.querySelector('[data-footer-count-label="intake"]');
    if (!badge || !label) return;
    const visible = count > 0;
    const template = period === 'today' ? label.dataset.todayLabel : label.dataset.sessionLabel;
    const description = visible ? template.replace('{count}', format.format(count)) : '';
    const text = visible ? (count > 99 ? '99+' : format.format(count)) : '';
    if (badge.textContent !== text) badge.textContent = text;
    if (label.textContent !== description) label.textContent = description;
    badge.title = description;
    badge.hidden = label.hidden = !visible;
  }

  let today = false;
  try {
    today = JSON.parse(localStorage.getItem('librebugbounty.intake.preferences.v1'))?.period === 'today';
  } catch (_) { /* Keep the server-rendered session default. */ }

  if (document.querySelector('[data-intake]')) {
    window.LibreBugBountyIntakeCount = render;
  } else if (today) {
    let todayCount;
    const renderToday = () => render(todayCount, 'today');
    document.addEventListener('studio:review-shell-replaced', renderToday);
    fetch('/api/intake/activity?view=today-count', { headers: { Accept: 'application/json' } })
      .then(response => response.ok ? response.json() : null)
      .then(data => {
        todayCount = data?.count;
        renderToday();
      })
      .catch(() => { /* Keep the server-rendered session default. */ });
  }
})();
