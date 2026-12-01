(() => {
  'use strict';
  const format = new Intl.NumberFormat(document.documentElement.lang);
  const formatPace = new Intl.NumberFormat(document.documentElement.lang, { maximumFractionDigits: 1 });
  const berlinDate = new Intl.DateTimeFormat('sv-SE', { timeZone: 'Europe/Berlin' });
  const milestones = [10, 25, 50, 100];
  const nextMilestone = count => milestones.find(goal => count < goal) ?? (Math.floor(count / 100) + 1) * 100;
  const reachedMilestone = count => count >= 100 ? Math.floor(count / 100) * 100
    : milestones.findLast(goal => count >= goal);
  const countText = count => count > 999 ? '999+' : String(count);
  let paceUpdatedAt = -Infinity;
  let todayRefresh;

  function describe(link, description) {
    const detail = link.querySelector('[data-footer-count-label]');
    const text = description.filter(Boolean).join(', ');
    detail.textContent = text ? ', ' + text : '';
    detail.hidden = !text;
    const name = link.querySelector('.lbb-product-label').textContent;
    const tooltip = name + detail.textContent;
    link.dataset.shortcutTooltip = tooltip;
    const shortcut = window.LibreBugBountyShortcuts?.label(link.dataset.shortcutAction);
    link.title = shortcut ? tooltip + ' · ' + shortcut : tooltip;
  }

  function updateCount(badge, count) {
    badge.textContent = countText(count);
    badge.hidden = count === 0;
  }

  function updateIntake(count, duration) {
    if (!Number.isInteger(count) || count < 0) return;
    const segment = document.querySelector('.lbb-product-intake');
    if (!segment) return;
    const link = segment.querySelector('a');
    const progress = segment.querySelector('[data-footer-progress]');
    const pace = link.querySelector('[data-footer-pace]');
    const active = Number.isFinite(duration);
    const countLabel = active ? segment.dataset.sessionLabel : segment.dataset.todayLabel;
    updateCount(link.querySelector('[data-footer-count="intake"]'), count);
    progress.hidden = !active;

    if (active) {
      const next = nextMilestone(count);
      const stretch = nextMilestone(next);
      progress.max = stretch;
      progress.value = count;
      progress.style.setProperty('--footer-milestone', next / stretch * 100 + '%');
      progress.setAttribute('aria-label', progress.dataset.milestoneLabel.replace('{next}', format.format(next)));
      progress.setAttribute('aria-valuetext', progress.dataset.progressLabel
        .replace('{count}', format.format(count)).replace('{next}', format.format(next)));
      const now = performance.now();
      if (pace.hidden || now - paceUpdatedAt >= 12000) {
        const rate = count * 60 / Math.max(60, duration);
        pace.textContent = (rate > 999 ? '999+' : formatPace.format(rate)) + '/min';
        pace.dataset.description = segment.dataset.paceLabel.replace('{count}', formatPace.format(rate));
        paceUpdatedAt = now;
        pace.hidden = false;
      }
    } else {
      pace.hidden = true;
    }

    describe(link, [
      count > 0 ? countLabel.replace('{count}', format.format(count)) : '',
      active ? pace.dataset.description : '',
    ]);
  }

  function updateReview(count, overdue) {
    if (!Number.isInteger(count) || count < 0 || !Number.isInteger(overdue) || overdue < 0) return;
    for (const link of document.querySelectorAll('[data-footer-review-count]')) {
      const badge = link.querySelector('[data-footer-count="review"]');
      const warning = link.querySelector('[data-footer-warning]');
      const label = link.querySelector('[data-footer-count-label="review"]');
      updateCount(badge, count);
      badge.dataset.studioReviewReadyCount = String(count);
      updateCount(warning.querySelector('span'), overdue);
      warning.hidden = overdue === 0;
      describe(link, [
        count > 0 ? label.dataset.readyLabel.replace('{count}', format.format(count)) : '',
        overdue > 0 ? label.dataset.overdueLabel.replace('{count}', format.format(overdue)) : '',
      ]);
    }
  }

  function renderIntakeFromPage() {
    const segment = document.querySelector('.lbb-product-intake');
    if (!segment) return;
    const duration = segment.dataset.footerIntakeDuration;
    updateIntake(Number(segment.dataset.footerIntakeCount), duration === '' ? null : Number(duration));
    return segment;
  }

  function refreshToday(day) {
    if (todayRefresh?.day === day) return todayRefresh.count;
    const count = fetch('/api/intake/activity?view=today-count', { headers: { Accept: 'application/json' } })
      .then(async response => {
        const data = response.ok ? await response.json() : null;
        if (!Number.isInteger(data?.count) || data.count < 0) throw new Error('Invalid intake count');
        return data.count;
      })
      .catch(() => {
        if (todayRefresh?.count === count) todayRefresh = undefined;
      });
    todayRefresh = { day, count };
    return count;
  }

  window.LibreBugBountyFooter = { nextMilestone, reachedMilestone, updateIntake, updateReview };
  renderIntakeFromPage();
  document.addEventListener('studio:review-shell-replaced', async () => {
    const segment = renderIntakeFromPage();
    if (segment?.dataset.footerIntakeDuration !== '') return;
    const day = berlinDate.format(new Date());
    if (segment.dataset.footerIntakeDay === day) return;
    const count = await refreshToday(day);
    if (segment.isConnected && berlinDate.format(new Date()) === day) updateIntake(count, null);
  });
})();
