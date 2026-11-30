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
  assert.equal(await badge.isVisible(), false);
  const todayCount = async () => {
    const response = await page.request.get(new URL(todayCountPath, base).href);
    assert.equal(response.status(), 200);
    assert.match(response.headers()['cache-control'], /no-store/);
    const data = await response.json();
    assert.deepEqual(Object.keys(data), ['count']);
    return data.count;
  };
  const initialToday = await todayCount();
  const prefix = 'https://intake-counter.example.test/' + width + '-' + locale + '-' + colorScheme;
  await page.locator('#studio-url').fill(prefix + '-session');
  await page.locator('#intake-form button[type="submit"]').click();
  await badge.waitFor();
  const sessionDescription = locale === 'de' ? '1 in dieser Session' : '1 in this session';
  assert.equal(await badge.innerText(), '1');
  assert.equal(await badge.getAttribute('title'), sessionDescription);

  const imported = await page.locator('#intake-form').evaluate(async (form, url) => {
    const data = new FormData(form);
    data.set('url', url);
    const response = await fetch('/api/findings', { method: 'POST', body: data });
    return response.status;
  }, prefix + '-import');
  assert.equal(imported, 201);
  assert.equal(await todayCount(), initialToday + 2);

  const today = initialToday + 2;
  const todayDescription = today + (locale === 'de' ? ' heute' : ' today');
  const waitForBadge = title => page.locator('[data-footer-count="intake"][title="' + title + '"]').waitFor();
  const selectPeriod = async period => {
    await page.locator('[data-intake-pace-toggle]').click();
    await page.locator('[data-intake-period="' + period + '"]').click();
  };
  await selectPeriod('today');
  await waitForBadge(todayDescription);
  assert.equal(await badge.innerText(), String(today));
  assert.equal(await page.getByRole('link', { name: (locale === 'de' ? 'Erfassen' : 'Intake') + ' ' + todayDescription, exact: true }).count(), 1);

  const requests = [];
  page.on('request', request => {
    if (new URL(request.url()).pathname === '/api/intake/activity') requests.push(request.url());
  });
  await open('/inbox');
  await waitForBadge(todayDescription);
  assert.deepEqual(requests, [new URL(todayCountPath, base).href]);
  assert.equal((await page.locator('.lbb-product-bar').boundingBox()).height, 60);
  assert.equal(await page.locator('.lbb-product-bar').evaluate(node => node.scrollWidth), width);

  await open('/');
  await waitForBadge(todayDescription);
  await selectPeriod('session');
  await waitForBadge(sessionDescription);
  requests.length = 0;
  await open('/inbox');
  await waitForBadge(sessionDescription);
  assert.deepEqual(requests, []);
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
      { width: 390, colorScheme: 'light', locale: 'en' },
      { width: 390, colorScheme: 'dark', locale: 'de' },
    ]) {
      const { width, colorScheme, locale } = scenario;
      const mobile = width === 390;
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
      const summary = picker.locator('summary');
      const productNav = mobile ? picker.locator('nav') : desktop;
      const chooseWorkspace = async path => {
        if (mobile) await summary.click();
        await productNav.locator('a[href="' + path + '"]').click();
        await page.waitForURL(new URL(path, base).href);
      };
      const reviewLink = (mobile ? bar.locator(':scope > a') : desktop.locator('a'))
        .filter({ has: page.locator('[data-footer-count="review"]') });
      const exportLink = (mobile ? productNav.locator('a') : bar.locator(':scope > a'))
        .and(page.locator('[data-shortcut-action="nav.export"]'));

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
      assert.equal((await intakeLink.innerText()).trim(), locale === 'de' ? 'Erfassen' : 'Intake');
      assert.equal(await intakeLink.getAttribute('aria-current'), 'true');
      assert.equal(await exportLink.getAttribute('href'), '/export');
      assert.equal(await exportLink.isVisible(), !mobile);
      assert.equal(await reviewLink.isVisible(), true);
      // Pinned destinations show their own active state; the picker keeps its neutral label.
      if (mobile) assert.equal((await summary.innerText()).trim(), locale === 'de' ? 'Bereiche' : 'Workspaces');

      const bounds = await bar.boundingBox();
      assert.equal(bounds.y + bounds.height, height);
      assert.equal(bounds.height, 60);
      assert.equal(await bar.evaluate(node => node.scrollWidth), width);
      const targets = await productNav.locator('a').evaluateAll(links => links.map(link => link.getAttribute('href')));
      assert.deepEqual(targets, mobile ? ['/inbox', '/findings', '/statistics', '/export'] : ['/review', '/inbox', '/findings', '/statistics']);
      const count = await reviewLink.locator('[data-footer-count="review"]').getAttribute('data-studio-review-ready-count');
      assert.ok(Number(count) > 0);
      const layoutLinks = mobile ? bar.locator(':scope > a:visible') : productNav.locator('a');
      assert.equal(await layoutLinks.evaluateAll((links, compact) => links.every(link => {
          const icon = link.querySelector('svg').getBoundingClientRect();
          const label = link.querySelector('.lbb-product-label').getBoundingClientRect();
          return compact ? icon.bottom <= label.top : icon.right <= label.left;
      }), mobile), true);
      assert.equal(await intakeLink.evaluate(link => getComputedStyle(link, '::before').height), '2px');
      assert.equal(await intakeLink.evaluate(link => getComputedStyle(link).backgroundColor), 'rgba(0, 0, 0, 0)');

      await chooseWorkspace('/inbox');
      const inboxLabel = locale === 'de' ? 'Wiedervorlagen' : 'Follow-ups';
      assert.equal(await page.locator('main h1').innerText(), inboxLabel);
      assert.ok((await page.title()).startsWith(inboxLabel + ' · '));
      assert.equal((await productNav.locator('a[href="/inbox"]').textContent()).trim(), inboxLabel);
      if (mobile) {
        const current = summary.locator('strong');
        assert.equal(await current.innerText(), inboxLabel);
        assert.equal(await current.evaluate(node => node.scrollWidth <= node.clientWidth), true);
      }
      assert.equal(await productNav.locator('a[href="/inbox"]').getAttribute('aria-current'), 'true');
      assert.deepEqual(await page.locator('[data-inbox-count]').allTextContents(), ['1', '1', '1', '1']);
      assert.equal(await page.locator('[data-inbox-row]').count(), 4);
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
      const localized = (locale === 'de' ? 'Strg' : 'Ctrl') + '+Shift+L';
      assert.ok((await reviewLink.getAttribute('title')).endsWith(localized));
      assert.equal(await reviewLink.getAttribute('aria-keyshortcuts'), 'Control+Shift+L');
      assert.equal(await reviewLink.getAttribute('aria-current'), 'true');
      // Pinned destinations show their own active state; the picker keeps its neutral label.
      if (mobile) assert.equal((await summary.innerText()).trim(), locale === 'de' ? 'Bereiche' : 'Workspaces');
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
      await query.fill(inboxLabel);
      assert.match(await palette.locator('[role="option"][data-href="/inbox"]').innerText(), new RegExp(inboxLabel));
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

      await chooseWorkspace('/statistics');
      assert.equal(await productNav.locator('a[href="/statistics"]').getAttribute('aria-current'), 'true');
      assert.equal(await page.locator('html').evaluate(node => node.scrollWidth), width);
      const status = page.locator('[data-utility-open="status"]').first();
      await status.focus();
      await page.keyboard.press('Enter');
      await page.locator('dialog [data-utility-content="status"]').waitFor();
      await page.keyboard.press('Escape');
      assert.equal(await status.evaluate(node => node === document.activeElement), true);
      await verifyIntakeCounter(page, open, width, locale, colorScheme);
      if (mobile) {
        await page.setViewportSize({ width: 320, height });
        await chooseWorkspace('/export');
        assert.equal(await summary.locator('strong').innerText(), 'Export');
        assert.equal(await summary.getAttribute('data-current-workspace'), '');
        assert.equal(await exportLink.getAttribute('aria-current'), 'true');
        assert.equal(await exportLink.isVisible(), false);
        assert.equal(await reviewLink.isVisible(), true);
        assert.equal((await bar.boundingBox()).height, 60);
        assert.equal(await bar.evaluate(node => node.scrollWidth), 320);
        await summary.click();
        assert.equal(await exportLink.isVisible(), true);
        const menu = await productNav.boundingBox();
        assert.ok(menu.x >= 0 && menu.x + menu.width <= 320);
      }
      assert.deepEqual(errors, []);
      await context.close();
      console.log('PASS Studio navigation, inbox and shortcuts at ' + width + ' px in ' + colorScheme + ' (' + locale + ')');
    }

    const native = await browser.newContext({ javaScriptEnabled: false, viewport: { width: 390, height: 844 } });
    await native.route('**/*', route => new URL(route.request().url()).origin === base.origin ? route.continue() : route.abort());
    const page = await native.newPage();
    await page.goto(base.href);
    await page.locator('[data-utility-open="status"]').click();
    await page.waitForURL(new URL('/status', base).href);
    await native.close();
    console.log('PASS Studio status GET fallback without JavaScript');
  } finally {
    await browser.close();
  }
})().catch(error => { console.error(error); process.exitCode = 1; });
