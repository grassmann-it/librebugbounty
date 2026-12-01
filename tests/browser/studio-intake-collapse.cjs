/*
 * Focused acceptance for the intake cards and pace menu. Use a fresh isolated
 * tests/Support/studio_browser_router.php fixture; never the live application.
 * STUDIO_BROWSER_BASE and STUDIO_BROWSER_OUTPUT select the fixture/artifacts.
 * No target URL is visited, and no screenshot/recheck worker runs.
 */
'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs/promises');
const path = require('node:path');
const { chromium } = require('../../playwright-worker/node_modules/playwright');

const base = process.env.STUDIO_BROWSER_BASE || 'http://127.0.0.1:8097';
const origin = new URL(base).origin;
const output = process.env.STUDIO_BROWSER_OUTPUT || path.resolve(__dirname, '../../var/211-intake-collapse-browser');
const preferencesKey = 'librebugbounty.intake.preferences.v1';
const toggleSelector = '[data-intake-pace-toggle]';
const menuSelector = '#intake-pace-menu';
const summarySelector = '[data-intake-session-count]';

async function main() {
  await fs.mkdir(output, { recursive: true });
  const browser = await chromium.launch({ headless: true });
  const contexts = [];
  const pages = [];
  const checks = [];
  const errors = [];
  const blockedExternal = [];
  const posts = [];
  const mark = message => { checks.push(message); console.log('PASS ' + message); };

  async function makeContext(locale = 'de', storageFails = false) {
    const context = await browser.newContext({ viewport: { width: 960, height: 900 }, reducedMotion: 'reduce' });
    contexts.push(context);
    await context.addCookies([{ name: 'lbb_locale', value: locale, url: origin }]);
    if (storageFails) await context.addInitScript(() => {
      for (const method of ['getItem', 'setItem', 'removeItem']) {
        const original = Storage.prototype[method];
        Storage.prototype[method] = function (key, ...args) {
          if (String(key).startsWith('librebugbounty.intake')) throw new DOMException('Acceptance: storage unavailable', 'SecurityError');
          return original.call(this, key, ...args);
        };
      }
    });
    context.on('page', page => {
      pages.push(page);
      page.on('pageerror', error => errors.push(error.message));
      page.on('request', request => { if (request.method() === 'POST') posts.push({ url: request.url(), body: request.postData() }); });
    });
    await context.route('**/*', route => {
      if (new URL(route.request().url()).origin !== origin) {
        blockedExternal.push(route.request().url());
        return route.abort();
      }
      return route.continue();
    });
    return context;
  }

  async function openIntake(context) {
    const page = await context.newPage();
    assert.equal((await page.goto(base + '/')).status(), 200);
    await ready(page);
    return page;
  }

  async function ready(page) {
    await page.locator('[data-intake-activity]').waitFor({ state: 'visible' });
    await page.waitForFunction(() => document.querySelector('[data-intake-history-filter]')?.hidden === false);
  }

  const draft = page => page.locator('#intake-form').evaluate(form => ({ url: form.elements.url.value, payload: form.elements.payload.value, notes: form.elements.annotate.value }));
  const preferences = page => page.evaluate(key => JSON.parse(localStorage.getItem(key)), preferencesKey);

  async function assertMenu(page, open) {
    assert.equal(await page.locator(toggleSelector).getAttribute('aria-expanded'), String(open));
    assert.equal(await page.locator(toggleSelector).getAttribute('aria-controls'), 'intake-pace-menu');
    assert.equal(await page.locator(toggleSelector).getAttribute('aria-haspopup'), 'menu');
    assert.equal(await page.locator(menuSelector).isVisible(), open);
    assert.equal(await page.locator(menuSelector).getAttribute('aria-labelledby'), 'intake-pace-toggle');
    assert.equal(await page.locator('.intake-pace [data-intake-stat-pace]').isVisible(), true);
    assert.equal(await page.locator(summarySelector).isVisible(), true);
    assert.equal(await page.locator('[data-intake-milestone]').isVisible(), true);
    const active = await page.locator('[data-intake-session-meta]').isVisible();
    assert.equal(await page.locator('[data-intake-session-end]').isVisible(), active);
    assert.equal(await page.locator('[data-intake-session-loading]').isVisible(), false);
    assert.ok((await page.locator(toggleSelector).getAttribute('aria-label')).trim());
  }

  const option = (page, parameter, value) => page.locator(`[data-intake-${parameter}="${value}"]`);
  const focused = locator => locator.evaluate(node => node === document.activeElement);
  const checkedOptions = page => page.locator(`${menuSelector} [aria-checked="true"]`).evaluateAll(nodes =>
    nodes.map(node => node.dataset.intakePeriod ?? node.dataset.intakeMinutes));

  async function selectPace(page, parameter, value) {
    const response = page.waitForResponse(response => new URL(response.url()).pathname === '/api/intake/activity' && new URL(response.url()).searchParams.get(parameter) === value);
    await page.locator(toggleSelector).click();
    await option(page, parameter, value).click();
    assert.equal((await response).status(), 200);
  }

  async function enter(page, url) {
    const response = page.waitForResponse(response => response.request().method() === 'POST' && new URL(response.url()).pathname === '/api/findings');
    await page.locator('#studio-url').fill(url);
    await page.locator('#studio-url').press('Enter');
    assert.equal((await response).status(), 201);
    await page.waitForFunction(() => !document.querySelector('#intake-form').hasAttribute('aria-busy'));
    await page.locator(summarySelector).filter({ hasText: /^1 / }).waitFor();
  }

  async function layout(page, locale, width) {
    await page.setViewportSize({ width, height: width === 320 ? 844 : 900 });
    await page.evaluate(() => { document.querySelector('#intake-form details').open = false; window.scrollTo(0, 0); });
    const geometry = await page.evaluate(() => {
      const rect = selector => { const { x, right, height } = document.querySelector(selector).getBoundingClientRect(); return { x, right, height }; };
      return { width: innerWidth, scrollWidth: document.documentElement.scrollWidth, activity: rect('[data-intake-activity]'), toggle: rect('[data-intake-pace-toggle]'), summary: rect('[data-intake-session-count]') };
    });
    assert.ok(geometry.scrollWidth <= width, `${locale} ${width}: horizontal overflow: ${JSON.stringify(geometry)}`);
    for (const key of ['activity', 'toggle', 'summary']) assert.ok(geometry[key].x >= 0 && geometry[key].right <= width + 1, `${locale} ${width}: ${key} outside viewport`);
    await assertMenu(page, false);
    await page.screenshot({ path: path.join(output, `intake-collapse-${locale}-${width}.png`), fullPage: true });
    mark(`${locale.toUpperCase()} ${width}px: result count and accessible toggle fit the viewport`);
  }

  async function checkLivePace(context) {
    const page = await context.newPage();
    let count = 37;
    let readyCount = 7;
    let offline = true;
    let releaseActivity;
    let activityRequests = 0;
    await page.route('**/api/intake/activity?*', async route => {
      ++activityRequests;
      if (releaseActivity) await new Promise(resolve => { releaseActivity = resolve; });
      if (offline) return route.fulfill({ status: 503, json: {} });
      const response = await route.fetch();
      const data = await response.json();
      data.now = '2026-11-29T22:35:00+01:00';
      data.activeSession = {
        id: '00000000-0000-4000-8000-000000000001', startedAt: '2026-11-29T21:48:00+01:00',
        durationSeconds: 47 * 60, count,
      };
      data.resumableSession = {
        id: '00000000-0000-4000-8000-000000000002', startedAt: '2026-11-27T13:40:00+01:00',
        endedAt: '2026-11-27T22:00:00+01:00', durationSeconds: 500 * 60, count: 642,
      };
      Object.assign(data.stats, { currentCount: 12, previousCount: 9, averagePerWindow: 17 });
      data.reviewReadyCount = readyCount;
      await route.fulfill({ response, json: data });
    });
    await page.addInitScript(key => localStorage.removeItem(key), preferencesKey);
    await page.clock.install();
    await page.setViewportSize({ width: 900, height: 900 });
    await page.goto(base + '/');
    const notice = page.locator('[data-intake-activity-notice]');
    await notice.filter({ hasText: 'Erfassungsfortschritt derzeit nicht verfügbar' }).waitFor();
    const progress = page.locator('[data-intake-milestone]');
    assert.equal(await progress.isVisible(), true);
    assert.equal(await progress.getAttribute('value'), null);
    assert.equal(await page.locator(menuSelector).isVisible(), false);
    assert.equal(await page.locator('#studio-url').isEditable(), true);
    const refresh = () => page.locator('[data-intake-refresh]').click();
    offline = false;
    await refresh();

    const links = page.locator('[data-footer-review-count]');
    const badges = links.locator('[data-footer-count="review"]');
    const labels = links.locator('[data-footer-count-label="review"]');
    await badges.first().filter({ hasText: /^7$/ }).waitFor({ state: 'attached' });
    assert.deepEqual(await badges.allTextContents(), ['7', '7']);
    assert.deepEqual(await links.evaluateAll(nodes => nodes.map(node => node.getAttribute('href'))), ['/review', '/review']);
    assert.equal(await page.locator('footer a[href="/findings"] .lbb-footer-count').count(), 0);
    assert.equal(await progress.getAttribute('aria-valuetext'), '37 von 50');
    assert.equal(await progress.getAttribute('max'), '50');
    assert.equal(await progress.locator('..').evaluate(node => node.style.getPropertyValue('--intake-milestone-position')), '50%');
    assert.equal(await page.locator('[data-intake-milestone-label]').innerText(), 'noch 13 bis Etappe 50 · Stretch 100');
    const previous = page.locator('.intake-session [data-intake-session-summary]');
    assert.equal(await previous.isVisible(), true);
    assert.equal(await page.locator('[data-intake-pace-count]').innerText(), '12');
    assert.equal(await page.locator('[data-intake-stat-pace]').innerText(), 'Davor 9');
    assert.equal(await page.locator('[data-intake-stat-average]').innerText(), 'Ø 17 pro 15 Min');
    await selectPace(page, 'period', 'today');
    await page.locator('[data-intake-stat-average]').waitFor({ state: 'hidden' });
    assert.equal(await progress.getAttribute('aria-valuetext'), '37 von 50');
    await selectPace(page, 'period', 'session');
    await page.locator('[data-intake-stat-average]').waitFor();
    await page.setViewportSize({ width: 320, height: 844 });
    await page.locator(toggleSelector).click();
    const menuBox = await page.locator(menuSelector).boundingBox();
    assert.ok(menuBox.x >= 0 && menuBox.x + menuBox.width <= 320, 'The menu fits on a 320px viewport');
    assert.equal(await previous.isVisible(), true);
    await page.keyboard.press('Escape');

    const screenshotDir = process.env.STUDIO_PACE_SCREENSHOT_DIR || output;
    await fs.mkdir(screenshotDir, { recursive: true });
    await page.setViewportSize({ width: 915, height: 900 });
    await page.screenshot({ path: path.join(screenshotDir, 'pace-collapsed.png') });
    await page.locator(toggleSelector).click();
    await page.screenshot({ path: path.join(screenshotDir, 'pace-expanded.png') });
    await page.locator(toggleSelector).click();

    readyCount = 999;
    count = 199;
    await page.clock.fastForward(31000);
    await badges.first().filter({ hasText: /^999$/ }).waitFor({ state: 'attached' });
    assert.deepEqual(await badges.allTextContents(), ['999', '999']);
    assert.deepEqual(await labels.allTextContents(), [', 999 bereit', ', 999 bereit']);
    assert.equal(await badges.first().getAttribute('aria-hidden'), 'true');
    assert.equal(await badges.first().getAttribute('data-studio-review-ready-count'), '999');
    assert.match(await links.first().getAttribute('title'), /Alt\+Shift\+2/);
    count = 200;
    readyCount = 1000;
    await refresh();
    const milestoneNotice = page.locator('[data-intake-milestone-notice]');
    assert.equal(await milestoneNotice.getAttribute('role'), 'status');
    await page.waitForFunction(() => document.querySelector('[data-intake-milestone-notice]').textContent === 'Etappe 200 geschafft');
    assert.equal(await progress.getAttribute('aria-valuetext'), '200 von 300');
    await assertMenu(page, false);

    releaseActivity = () => {};
    const requestsBefore = activityRequests;
    await refresh();
    await page.waitForFunction(() => document.querySelector('[data-intake-activity]').hasAttribute('aria-busy'));
    await page.evaluate(() => window.dispatchEvent(new Event('focus')));
    await page.clock.fastForward(6000);
    assert.equal(activityRequests, requestsBefore + 1, 'Focus shares the pending activity request');
    assert.equal(await notice.textContent(), '');
    const release = releaseActivity;
    releaseActivity = undefined;
    release();
    await page.locator('[data-intake-activity][aria-busy]').waitFor({ state: 'detached' });

    offline = true;
    await refresh();
    await notice.filter({ hasText: 'Stand 22:35 · Aktualisierung fehlgeschlagen' }).waitFor();
    assert.equal(await notice.getAttribute('role'), 'status');
    assert.equal(await page.locator('[data-intake-activity]').getAttribute('data-stale'), '');
    assert.equal(await progress.getAttribute('aria-valuetext'), '200 von 300');
    assert.deepEqual(await badges.allTextContents(), ['999+', '999+']);
    assert.equal(await page.locator('#studio-url').isEditable(), true);
    offline = false;
    readyCount = 8;
    count = 4;
    await refresh();
    await badges.first().filter({ hasText: /^8$/ }).waitFor({ state: 'attached' });
    assert.equal(await page.locator('[data-intake-activity]').getAttribute('data-stale'), null);
    assert.equal(await notice.textContent(), '');
    assert.equal(await previous.isVisible(), true);

    const desktop = page.locator('.lbb-product-bar > .studio-workspace-nav');
    const picker = page.locator('[data-workspace-picker]');
    for (const width of [700, 701, 820, 860, 960, 1024, 1025, 1440]) {
      await page.setViewportSize({ width, height: 844 });
      assert.equal(await desktop.isVisible(), width > 1024, `${width}px desktop navigation`);
      assert.equal(await picker.isVisible(), width <= 1024, `${width}px workspace picker`);
      if (width > 1024) {
        const boxes = await desktop.locator('a').evaluateAll(links => links.map(link => {
          const { left, right } = link.getBoundingClientRect();
          return { left, right, scroll: link.scrollWidth, client: link.clientWidth };
        }));
        assert.equal(boxes.length, 8);
        assert.ok(boxes.every(({ left, right, scroll, client }) => left >= 0 && right <= width && scroll <= client), JSON.stringify(boxes));
      }
    }
    await page.setViewportSize({ width: 390, height: 844 });
    const mobileReview = page.locator('.lbb-product-mobile[data-footer-review-count]');
    assert.equal(await mobileReview.isVisible(), true);
    assert.match(await mobileReview.getAttribute('title'), /Prüfen, 8 bereit/);
    assert.equal(await picker.locator('[data-footer-review-count]').count(), 0);
    assert.equal(await mobileReview.getAttribute('href'), '/review');
    await page.close();
    mark('Live Review badge in both footers, stale and recovery states, milestone announcement and previous-session summary');
  }

  try {
    const context = await makeContext();
    const initial = await (await context.request.get(base + '/__studio_acceptance_counts')).json();
    assert.equal(initial.isolated, true, 'Use the isolated acceptance router');
    assert.deepEqual(initial.counts, { finding: 0, screenshot_job: 0, retest_run: 0, evidence: 0, queued: 0 }, 'Use a fresh fixture');
    const page = await openIntake(context);
    const toggle = page.locator(toggleSelector);
    await assertMenu(page, false);
    assert.deepEqual(await checkedOptions(page), ['session', '15']);
    assert.equal(await page.locator('[data-intake-session-summary]').isVisible(), false);
    const historyTop = async () => (await page.locator('#intake-history').boundingBox()).y;
    const closedTop = await historyTop();
    await toggle.click();
    await assertMenu(page, true);
    assert.equal(await historyTop(), closedTop, 'Opening the menu keeps the history in place');
    assert.equal(await page.getByRole('group', { name: 'Bezug' }).getByRole('menuitemradio').count(), 2);
    assert.equal(await page.getByRole('group', { name: 'Zeitfenster' }).getByRole('menuitemradio').count(), 3);
    await page.locator('#studio-url').click();
    await assertMenu(page, false);
    mark('The cards remain visible, the radio menu overlays the layout and an outside click closes it');

    await page.locator('#intake-form details').evaluate(node => { node.open = true; });
    await page.locator('#studio-url').fill('https://intake-collapse.example/draft');
    await page.locator('#studio-payload').fill('UNCHANGED MARKER');
    await page.locator('#studio-notes').fill('Draft note\nkept across collapse and reload');
    const before = await draft(page);
    await selectPace(page, 'period', 'today');
    await selectPace(page, 'minutes', '30');
    const scopeResponse = page.waitForResponse(response => new URL(response.url()).pathname === '/api/intake/activity' && new URL(response.url()).searchParams.get('history') === 'all');
    await page.locator('[data-intake-session-only]').uncheck();
    assert.equal((await scopeResponse).status(), 200);
    await assertMenu(page, false);
    assert.deepEqual(await draft(page), before);
    assert.deepEqual(await preferences(page), { sessionOnly: false, period: 'today', minutes: 30 });

    await toggle.press('Enter');
    await assertMenu(page, true);
    assert.equal(await focused(option(page, 'period', 'session')), true);
    await page.keyboard.press('ArrowDown');
    assert.equal(await focused(option(page, 'period', 'today')), true);
    await page.keyboard.press('End');
    assert.equal(await focused(option(page, 'minutes', '60')), true);
    await page.keyboard.press('ArrowDown');
    assert.equal(await focused(option(page, 'period', 'session')), true);
    await page.keyboard.press('ArrowUp');
    assert.equal(await focused(option(page, 'minutes', '60')), true);
    await page.keyboard.press('Home');
    assert.equal(await focused(option(page, 'period', 'session')), true);
    await page.keyboard.press('Escape');
    await assertMenu(page, false);
    assert.equal(await focused(toggle), true);
    await toggle.press('ArrowUp');
    assert.equal(await focused(option(page, 'minutes', '60')), true);
    const sixty = page.waitForResponse(response => new URL(response.url()).pathname === '/api/intake/activity' && new URL(response.url()).searchParams.get('minutes') === '60');
    await page.keyboard.press('Space');
    assert.equal((await sixty).status(), 200);
    await assertMenu(page, false);
    assert.equal(await focused(toggle), true);
    assert.deepEqual(await checkedOptions(page), ['today', '60']);
    await toggle.press('ArrowDown');
    assert.equal(await focused(option(page, 'period', 'session')), true);
    await page.keyboard.press('Tab');
    await assertMenu(page, false);
    assert.equal(await focused(page.locator('[data-intake-errors-only]')), true);
    await toggle.press('Space');
    await assertMenu(page, true);
    assert.equal(posts.length, 0);
    await page.reload();
    await ready(page);
    await assertMenu(page, false);
    assert.deepEqual(await draft(page), before);
    assert.deepEqual(await checkedOptions(page), ['today', '60']);
    assert.equal(await page.locator('[data-intake-session-only]').isChecked(), false);
    mark('Keyboard navigation, Escape, Tab and radio selection manage focus; only the selected filters and draft survive reload');

    const nextTab = await openIntake(context);
    await assertMenu(nextTab, false);
    assert.deepEqual(await checkedOptions(nextTab), ['today', '60']);
    assert.equal(await nextTab.locator('[data-intake-session-only]').isChecked(), false);
    assert.equal(await nextTab.locator('#studio-url').inputValue(), '');
    await nextTab.close();
    mark('A new tab uses the saved filters and keeps a separate draft');

    await enter(page, 'https://intake-collapse.example/new');
    await assertMenu(page, false);
    assert.equal(await page.locator(summarySelector).innerText(), '1 Fall');
    mark('New intake updates the compact count while the settings menu stays closed');
    for (const width of [960, 390, 320]) await layout(page, 'de', width);

    const englishContext = await makeContext('en');
    const english = await openIntake(englishContext);
    assert.equal(await english.locator('html').getAttribute('lang'), 'en');
    await assertMenu(english, false);
    await english.evaluate(key => localStorage.setItem(key, JSON.stringify({ sessionOnly: true, period: 'window', minutes: 120, statsExpanded: true })), preferencesKey);
    await english.reload();
    await ready(english);
    await assertMenu(english, false);
    assert.deepEqual(await checkedOptions(english), ['session', '15']);
    mark('Legacy settings outside the available options fall back to Session and 15 min');
    for (const width of [960, 390, 320]) await layout(english, 'en', width);

    const storageContext = await makeContext('de', true);
    const storage = await openIntake(storageContext);
    await assertMenu(storage, false);
    await enter(storage, 'https://intake-collapse-storage.example/new');
    await selectPace(storage, 'minutes', '30');
    await assertMenu(storage, false);
    assert.deepEqual(await checkedOptions(storage), ['session', '30']);
    mark('Unavailable browser storage still permits intake and in-memory pace settings');

    await checkLivePace(context);

    const database = await (await context.request.get(base + '/__studio_acceptance_counts')).json();
    assert.deepEqual(database.counts, { finding: 2, screenshot_job: 2, retest_run: 0, evidence: 0, queued: 2 });
    assert.equal(posts.length, 2, 'Only the two explicitly submitted URLs may post');
    assert.ok(posts.every(post => new URL(post.url).pathname === '/api/findings'));
    assert.deepEqual(blockedExternal, []);
    assert.deepEqual(errors, []);
    mark('Only explicit intake creates cases/jobs; no session mutations, target requests, retests, evidence or JavaScript errors');
    await fs.rm(path.join(output, 'failure.json'), { force: true });
    await fs.writeFile(path.join(output, 'result.json'), JSON.stringify({ checks, database: database.counts, posts, blockedExternal, javascriptErrors: errors }, null, 2) + '\n');
  } catch (error) {
    for (const [index, page] of pages.entries()) if (!page.isClosed()) await page.screenshot({ path: path.join(output, `failure-${index}.png`), fullPage: true }).catch(() => {});
    await fs.writeFile(path.join(output, 'failure.json'), JSON.stringify({ message: error.message, stack: error.stack, checks, posts, blockedExternal, javascriptErrors: errors }, null, 2));
    throw error;
  } finally {
    await Promise.allSettled(contexts.map(context => context.close()));
    await browser.close();
  }
}

main().catch(error => { console.error(error); process.exitCode = 1; });
