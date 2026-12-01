/* Run against the disposable app:demo:seed database via scripts/demo-router.php. */
'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs/promises');
const { chromium } = require('../../playwright-worker/node_modules/playwright');

const base = new URL(process.env.STUDIO_BROWSER_BASE);
const output = process.env.STUDIO_BROWSER_OUTPUT;
const todayCountPath = '/api/intake/activity?view=today-count';
assert.equal(base.hostname, '127.0.0.1');
assert.ok(output);

async function verifyIntakeCounter(page, open, width, locale, colorScheme) {
  await open('/');
  const badge = page.locator('[data-footer-count="intake"]');
  const link = page.locator('.lbb-product-intake a');
  const pace = link.locator('[data-footer-pace]');
  const todayCount = async () => {
    const response = await page.request.get(new URL(todayCountPath, base).href);
    assert.equal(response.status(), 200);
    assert.match(response.headers()['cache-control'], /no-store/);
    const data = await response.json();
    assert.deepEqual(Object.keys(data), ['count']);
    return data.count;
  };
  const initialToday = await todayCount();
  assert.equal(await badge.isVisible(), initialToday > 0);
  assert.equal(await pace.isVisible(), false);
  if (initialToday > 0) assert.match(await link.getAttribute('title'), locale === 'de' ? /heute/ : /today/);

  const url = 'https://intake-counter.example.test/' + width + '-' + locale + '-' + colorScheme;
  await page.locator('#studio-url').fill(url);
  await page.locator('#intake-form button[type="submit"]').click();
  const sessionDescription = locale === 'de' ? /1 in dieser Session/ : /1 in this session/;
  await page.waitForFunction(() => document.querySelector('[data-footer-progress]').getAttribute('aria-valuetext')?.startsWith('1 '));
  assert.equal(await badge.innerText(), '1');
  assert.match(await link.getAttribute('title'), sessionDescription);
  assert.equal(await pace.isVisible(), width > 1024);
  assert.equal(await todayCount(), initialToday + 1);

  const requests = [];
  page.on('request', request => {
    if (new URL(request.url()).pathname === '/api/intake/activity') requests.push(request.url());
  });
  await open('/inbox');
  assert.match(await link.getAttribute('title'), sessionDescription);
  assert.deepEqual(requests, []);
  assert.equal((await page.locator('.lbb-product-bar').boundingBox()).height, width <= 1024 ? 56 : 44);
  assert.equal(await page.locator('.lbb-product-bar').evaluate(node => node.scrollWidth), width);
}

async function verifyReviewDayRollover(browser, active) {
  const context = await browser.newContext({ viewport: { width: 1440, height: 900 }, timezoneId: 'America/Los_Angeles', reducedMotion: 'reduce' });
  await context.addCookies([{ name: 'lbb_locale', value: 'en', url: base.origin }]);
  const outside = [];
  await context.route('**/*', route => {
    if (new URL(route.request().url()).origin === base.origin) return route.continue();
    outside.push(route.request().url());
    return route.abort();
  });
  const page = await context.newPage();
  const segment = page.locator('.lbb-product-intake');
  const badge = segment.locator('[data-footer-count="intake"]');
  const progress = segment.locator('[data-footer-progress]');
  const pace = segment.locator('[data-footer-pace]');
  if (active) {
    await page.goto(base.href);
    await page.locator('#studio-url').fill('https://intake-counter.example.test/midnight');
    await page.locator('#intake-form button[type="submit"]').click();
    await page.waitForFunction(() => document.querySelector('[data-footer-progress]').value === 1);
  }

  const today = new Intl.DateTimeFormat('sv-SE', { timeZone: 'Europe/Berlin' }).format(new Date());
  const offset = new Intl.DateTimeFormat('en', { timeZone: 'Europe/Berlin', timeZoneName: 'longOffset' })
    .formatToParts(new Date(`${today}T12:00:00Z`)).find(part => part.type === 'timeZoneName').value.slice(3);
  // Berlin's offset at noon also applies at the end of that day, even on DST change dates.
  const beforeMidnight = Date.parse(`${today}T23:59:59${offset}`);
  await page.clock.setFixedTime(beforeMidnight);
  let dailyRequests = 0;
  await page.route(new URL(todayCountPath, base).href, route => {
    dailyRequests++;
    return route.fulfill({ json: { count: 0 } });
  });
  const preview = page.waitForResponse(response => new URL(response.url()).pathname === '/review/preview' && response.ok());
  assert.equal((await page.goto(new URL('/review', base).href)).status(), 200);
  const { cards } = await (await preview).json();
  const cardsNeeded = active ? 1 : 3;
  assert.ok(cards.length >= cardsNeeded);
  await page.waitForFunction(count => Number(document.body.dataset.reviewQueueReady) >= count, cardsNeeded);
  assert.equal(await segment.getAttribute('data-footer-intake-day'), today);

  const advance = async index => {
    await page.locator('[data-review-skip]').click();
    await page.waitForFunction(id => document.body.dataset.currentId === id && document.body.dataset.reviewArriving !== 'true', cards[index].id);
    assert.equal(await segment.getAttribute('data-footer-intake-day'), today);
  };
  const nextDay = () => page.clock.setFixedTime(beforeMidnight + 2000);
  if (active) {
    const before = Number(await segment.getAttribute('data-footer-intake-duration'));
    await nextDay();
    await advance(0);
    const duration = await segment.getAttribute('data-footer-intake-duration');
    assert.match(duration, /^\d+$/);
    assert.ok(Number(duration) >= before);
    assert.equal(await badge.innerText(), '1');
    assert.match(await segment.locator('a').getAttribute('title'), /1 in this session/);
    assert.equal(await progress.isVisible(), true);
    assert.equal(await progress.getAttribute('value'), '1');
    const expectedPace = new Intl.NumberFormat('en', { maximumFractionDigits: 1 }).format(60 / Math.max(60, Number(duration)));
    assert.equal(await pace.isVisible(), true);
    assert.equal(await pace.innerText(), expectedPace + '/min');
    assert.equal(dailyRequests, 0);
  } else {
    const originalCount = await badge.innerText();
    assert.ok(Number(originalCount) > 0);
    await advance(0);
    assert.equal(await badge.innerText(), originalCount);
    assert.equal(dailyRequests, 0);
    await nextDay();
    await advance(1);
    await badge.waitFor({ state: 'hidden' });
    assert.equal(await badge.textContent(), '0');
    await advance(2);
    assert.equal(await badge.isVisible(), false);
    assert.equal(await badge.textContent(), '0');
    assert.equal(dailyRequests, 1);
  }
  await page.waitForFunction(() => document.body.dataset.reviewPending === '0');
  assert.deepEqual(outside, []);
  await context.close();
  console.log(active ? 'PASS Active session footer crosses Berlin midnight' : 'PASS Prefetched Review footers share one Berlin midnight refresh');
}

(async () => {
  const fixture = await fetch(new URL('/__demo/fixtures', base));
  assert.equal(fixture.headers.get('x-librebugbounty-demo'), 'synthetic');
  const { reviewId } = await fixture.json();
  await fs.mkdir(output, { recursive: true });
  const browser = await chromium.launch({ headless: true, executablePath: process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH });
  try {
    for (const scenario of [
      { width: 1440, colorScheme: 'dark', locale: 'de' },
      { width: 1025, colorScheme: 'light', locale: 'en' },
      { width: 390, colorScheme: 'light', locale: 'en' },
      { width: 390, colorScheme: 'dark', locale: 'de' },
    ]) {
      const { width, colorScheme, locale } = scenario;
      const mobile = width <= 1024;
      const height = 844;
      const context = await browser.newContext({ viewport: { width, height }, hasTouch: mobile, colorScheme });
      const errors = [];
      await context.addCookies([{ name: 'lbb_locale', value: locale, url: base.origin }]);
      await context.route('**/*', route => {
        if (new URL(route.request().url()).origin === base.origin) return route.continue();
        errors.push('Unexpected origin: ' + route.request().url());
        return route.abort();
      });
      const page = await context.newPage();
      page.on('pageerror', error => errors.push(error.message));
      const open = async path => {
        const response = await page.goto(new URL(path, base).href);
        assert.equal(response.status(), 200, path);
        assert.equal(response.headers()['x-librebugbounty-demo'], 'synthetic');
      };
      const bar = page.locator('.lbb-product-bar');
      const desktop = bar.locator('.studio-workspace-nav');
      const picker = bar.locator('[data-workspace-picker]');
      const productNav = mobile ? picker.locator('nav') : desktop;
      const reviewLink = (mobile ? bar.locator(':scope > a[data-shortcut-action="nav.review"]') : desktop.locator('[data-shortcut-action="nav.review"]'));
      const chooseWorkspace = async path => {
        const pinned = mobile && path === '/inbox';
        if (mobile && !pinned) await picker.locator('summary').click();
        await (pinned ? bar.locator(':scope > a[href="/inbox"]') : productNav.locator('a[href="' + path + '"]')).click();
        await page.waitForURL(new URL(path, base).href);
      };

      await open('/settings');
      const binding = page.locator('[name="shortcut_bindings[nav.review]"]');
      if (await binding.inputValue() !== 'Ctrl+Shift+L') {
        await page.locator('.studio-shortcut-editor summary').click();
        await binding.fill('Ctrl+Shift+L');
        await Promise.all([
          page.waitForNavigation(),
          page.locator('.studio-settings-form button[type="submit"]').click(),
        ]);
      }

      await open('/');
      assert.equal(await page.locator('html').getAttribute('lang'), locale);
      assert.equal(await desktop.isVisible(), !mobile);
      assert.equal(await picker.isVisible(), mobile);
      const intakeLink = bar.locator('[data-shortcut-action="nav.intake"]');
      assert.equal(await intakeLink.isVisible(), true);
      assert.equal(await page.locator('[data-studio-header] [data-shortcut-action="nav.intake"]').count(), 0);
      assert.equal(await intakeLink.getAttribute('href'), '/#studio-url');
      assert.equal(await intakeLink.locator('.lbb-product-label').innerText(), locale === 'de' ? 'Erfassen' : 'Intake');
      const exportLink = productNav.locator('[data-shortcut-action="nav.export"]');
      assert.equal(await exportLink.getAttribute('href'), '/export');
      assert.equal(await page.locator('[data-intake-submit-label]').innerText(), locale === 'de' ? 'Hinzufügen' : 'Add URL');
      assert.equal(await page.getByRole('textbox', { name: 'URL', exact: true }).getAttribute('id'), 'studio-url');

      const bounds = await bar.boundingBox();
      assert.equal(bounds.y + bounds.height, height);
      assert.equal(bounds.height, mobile ? 56 : 44);
      assert.equal(await bar.evaluate(node => node.scrollWidth), width);
      const targets = await productNav.locator('a').evaluateAll(links => links.map(link => link.getAttribute('href')));
      const otherTargets = ['/findings', '/ai/workflow', '/ai/models', '/ai/gmail-follow-up', '/statistics', '/export'];
      assert.deepEqual(targets, mobile ? otherTargets : ['/review', '/inbox', ...otherTargets]);
      const count = await reviewLink.locator('[data-footer-count="review"]').getAttribute('data-studio-review-ready-count');
      assert.ok(Number(count) > 0);
      if (!mobile) {
        const besideLabel = await productNav.locator('a').evaluateAll(links => links.every(link => {
          const icon = link.querySelector('svg').getBoundingClientRect();
          if (link.classList.contains('lbb-product-tool') && innerWidth < 1280) return true;
          const label = link.querySelector('.lbb-product-label').getBoundingClientRect();
          return icon.right <= label.left;
        }));
        assert.equal(besideLabel, true);
      }

      await chooseWorkspace('/inbox');
      assert.equal(await page.locator('main h1').innerText(), locale === 'de' ? 'Eingang' : 'Inbox');
      assert.equal(await bar.locator('a[href="/inbox"]:visible').getAttribute('aria-current'), 'true');
      assert.ok(await page.locator('[data-inbox-row]').count() > 0);
      assert.ok(await page.locator('[data-workspace-tabs="inbox"] a[href="/ai/gmail-follow-up"]').isVisible());
      assert.ok(await page.locator('[data-inbox-row] a[href$="#wiedervorlage"]').count() > 0);
      assert.ok(await page.locator('[data-inbox-row] a[href$="#gmail-tracking"]').count() > 0);
      assert.equal(await page.locator('.work-inbox-main').evaluate(node => node.scrollWidth === node.clientWidth), true);
      await page.screenshot({ path: output + '/inbox-' + colorScheme + '-' + width + '.png' });
      await page.locator('main').focus();
      await page.keyboard.press('Alt+Shift+Digit1');
      await page.waitForURL(new URL('/#studio-url', base).href);
      assert.equal(await page.locator('#studio-url').evaluate(field => field === document.activeElement), true);
      await page.locator('main').focus();
      await page.keyboard.press('Control+Shift+L');
      await page.waitForURL(new URL('/review', base).href);

      await open('/review?after=' + reviewId);
      const density = page.locator('[data-review-density-toggle]');
      await density.click();
      assert.equal(await bar.isVisible(), false);
      await density.getByText(locale === 'de' ? 'Navigation einblenden' : 'Show navigation').click();
      assert.equal(await bar.isVisible(), true);
      const localized = (locale === 'de' ? 'Strg' : 'Ctrl') + '+Shift+L';
      assert.ok((await reviewLink.getAttribute('title')).endsWith(localized));
      assert.equal(await reviewLink.getAttribute('aria-keyshortcuts'), 'Control+Shift+L');
      assert.equal(await page.locator('[data-workspace-tabs] [data-shortcut-action="nav.review"]').count(), 0);
      assert.equal(await reviewLink.locator('[data-footer-count="review"]').getAttribute('data-studio-review-ready-count'), count);
      await page.locator('[data-shortcut-help]').click();
      assert.equal(await page.locator('[data-shortcut-dialog] [data-shortcut-hint="nav.review"]').textContent(), localized);
      await page.keyboard.press('Escape');

      await page.locator('[data-palette-open]').click();
      const palette = page.locator('dialog[data-palette]');
      const options = palette.locator('[role="option"]');
      assert.equal(await options.nth(0).getAttribute('data-href'), '/review');
      assert.equal(await options.nth(1).getAttribute('data-href'), '/findings?review=open');
      assert.equal(await palette.locator('[role="option"][data-href="/status"]').count(), 1);
      const reviewTargets = await options.evaluateAll(rows => rows.map(row => row.dataset.href).filter(href => href.startsWith('/review')));
      assert.ok(reviewTargets.includes('/review'));
      assert.ok(reviewTargets.some(href => href.includes('after=')));
      const query = palette.locator('[role="combobox"]');
      await query.fill('Review');
      assert.equal(await palette.locator('[role="option"][data-href^="/review?after="]').count(), 1);
      for (const alias of locale === 'de' ? ['Dienste', 'Systemstatus'] : ['Services', 'System status']) {
        await query.fill(alias);
        assert.equal(await palette.locator('[role="option"][data-href="/status"]').count(), 1);
      }
      await page.keyboard.press('Escape');

      if (mobile) {
        const shot = page.locator('[data-review-shot]:not([hidden])');
        const image = shot.locator('[data-review-image-link]');
        const caption = shot.locator('[data-review-image-caption]');
        const [imageBounds, captionBounds] = await Promise.all([image.boundingBox(), caption.boundingBox()]);
        assert.ok(imageBounds.y + imageBounds.height <= captionBounds.y);
        await caption.locator('summary').click();
        assert.equal(await caption.locator('.review-image-metadata > span').count(), 2);
        assert.equal(await caption.locator('a[target="_blank"]').isVisible(), true);
        assert.equal(await page.locator('[data-review-poc-open]').count(), 1);
        await page.screenshot({ path: output + '/review-' + colorScheme + '-' + width + '.png' });
        const zoom = page.locator('[data-review-zoom-value]');
        const originalZoom = await zoom.textContent();
        await page.locator('[data-review-zoom="in"]').click();
        assert.notEqual(await zoom.textContent(), originalZoom);
      }

      const tabs = page.locator('[data-workspace-tabs]');
      await chooseWorkspace('/findings');
      await tabs.locator('a[data-inventory-view="workbasket"]').click();
      assert.match(await exportLink.getAttribute('href'), /^\/export\?.*view=workbasket/);
      const activeTab = new URL(await tabs.locator('[aria-current]').getAttribute('href'), base);
      assert.equal(activeTab.searchParams.get('view'), 'workbasket');
      const exportUrl = new URL(await exportLink.getAttribute('href'), base);
      assert.equal(exportUrl.searchParams.has('page'), false);
      assert.equal(await tabs.locator('[data-shortcut-action="nav.export"]').count(), 0);

      if (mobile) {
        await open('/findings');
        const checkbox = page.locator('[data-inventory-page-selection] input');
        assert.equal(await checkbox.isVisible(), true);
        await checkbox.check();
        assert.equal(await page.locator('[data-inventory-row][data-inventory-selected]').count(), await page.locator('[data-inventory-row]').count());
        await checkbox.uncheck();
        const reviewAction = page.locator('.inventory-review-action').first();
        assert.equal(await reviewAction.isVisible(), true);
        assert.equal(await reviewAction.locator('span[aria-hidden]').innerText(), locale === 'de' ? 'Prüfen' : 'Review');
      }

      await chooseWorkspace('/ai/workflow');
      assert.equal(await productNav.locator('a[href="/ai/workflow"]').getAttribute('aria-current'), 'true');
      for (const href of ['/ai/contact-queue', '/ai?filter=open#ai-rounds-heading']) {
        await tabs.locator(`a[href="${href}"]`).click();
        assert.equal(await tabs.locator('[aria-current]').getAttribute('href'), href);
      }
      await chooseWorkspace('/ai/models');
      for (const href of ['/ai/usage', '/settings/ai/workflow-rules', '/settings/ai']) {
        await tabs.locator(`a[href="${href}"]`).click();
        assert.equal(await tabs.locator('[aria-current]').getAttribute('href'), href);
      }

      await chooseWorkspace('/ai/gmail-follow-up');
      assert.equal(await productNav.locator('a[href="/ai/gmail-follow-up"]').getAttribute('aria-current'), 'true');

      await chooseWorkspace('/statistics');
      const activityColor = await page.evaluate(() => ({
        legend: getComputedStyle(document.querySelector('.stat-series-controls [data-metric="reported"] .stat-legend-line')).borderTopColor,
        plot: getComputedStyle(document.querySelector('[data-series-path="reported"]')).stroke,
        kpi: getComputedStyle(document.querySelector('[data-stat-kpi="reported"]'), '::before').backgroundColor,
      }));
      assert.equal(activityColor.legend, activityColor.plot);
      assert.equal(activityColor.legend, activityColor.kpi);
      assert.equal(await productNav.locator('a[href="/statistics"]').getAttribute('aria-current'), 'true');
      assert.equal(await page.locator('html').evaluate(node => node.scrollWidth), width);
      const status = page.locator('[data-utility-open="status"]').first();
      await status.focus();
      await page.keyboard.press('Enter');
      await page.locator('dialog [data-utility-content="status"]').waitFor();
      await page.keyboard.press('Escape');
      assert.equal(await status.evaluate(node => node === document.activeElement), true);
      await verifyIntakeCounter(page, open, width, locale, colorScheme);
      assert.deepEqual(errors, []);
      await context.close();
      console.log('PASS Studio navigation, inbox and shortcuts at ' + width + ' px in ' + colorScheme + ' (' + locale + ')');
    }

    await verifyReviewDayRollover(browser, true);
    await verifyReviewDayRollover(browser, false);

    const native = await browser.newContext({ javaScriptEnabled: false, viewport: { width: 390, height: 844 } });
    await native.route('**/*', route => new URL(route.request().url()).origin === base.origin ? route.continue() : route.abort());
    const page = await native.newPage();
    await page.goto(base.href);
    await page.locator('[data-workspace-picker] > summary').click();
    await page.locator('[data-workspace-picker] a[href="/ai/models"]').click();
    await page.waitForURL(new URL('/ai/models', base).href);
    await page.locator('[data-utility-open="status"]').click();
    await page.waitForURL(new URL('/status', base).href);
    await native.close();
    console.log('PASS Studio status GET fallback without JavaScript');
  } finally {
    await browser.close();
  }
})().catch(error => { console.error(error); process.exitCode = 1; });
