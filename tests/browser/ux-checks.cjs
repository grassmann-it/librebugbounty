'use strict';

const fs = require('node:fs/promises');
const path = require('node:path');
const assert = require('node:assert/strict');

const root = path.resolve(__dirname, '../..');
const output = path.join(root, 'var/ux-checks');
const baselinePath = path.join(__dirname, 'ux-checks.baseline.json');
const viewports = [{ width: 1440, height: 900 }, { width: 390, height: 844 }];
const intakeSampleSize = 25;
// 25 rows at 36 px plus the hero URL field and the results line (intake redesign after 2.2.1).
const intakePageHeight = { min: 1, max: Number.MAX_SAFE_INTEGER, default: 1450 };
const metricNames = ['reviewImageHeightPx', 'smallTextPercent', 'inventoryRowsAboveFold', 'inventoryRowsFullyAboveFold', 'bottomBarHeightPx', 'footerLinks', 'footerIcons', 'reviewDockHeightPx',
  'reviewPocAboveFold', 'reviewKeysAboveFold', 'reviewHostnameOccurrences', 'intakeRowsRendered', 'intakePageHeightPx', 'paletteOptionsFullyVisible'];
const defaults = {
  '1440x900': { reviewImageMinPx: 560, smallTextMaxPercent: 0, inventoryRowsMin: 12, bottomBarMaxPx: 64, reviewDockMaxPx: 150, reviewPocMin: 1, reviewKeysMin: 5, reviewHostnameMax: 1, intakePageMaxPx: intakePageHeight.default },
  '390x844': { reviewImageMinPx: 220, smallTextMaxPercent: 0, inventoryRowsMin: 1, bottomBarMaxPx: 110, reviewDockMaxPx: 140, reviewPocMin: 0, reviewKeysMin: 5, reviewHostnameMax: 1 },
};

// Config overrides remain useful for different demo fixtures and viewports.
const ranges = {
  reviewDockMaxPx: [0, Number.MAX_SAFE_INTEGER], reviewPocMin: [0, 1],
  reviewKeysMin: [0, 5], reviewHostnameMax: [1, Number.MAX_SAFE_INTEGER],
};

async function readBaseline() {
  try {
    return JSON.parse(await fs.readFile(baselinePath, 'utf8'));
  } catch (error) {
    if (error.code !== 'ENOENT') throw error;
    return {};
  }
}

async function readThresholds() {
  const config = process.env.UX_CHECKS_THRESHOLDS;
  const overrides = config ? JSON.parse(await fs.readFile(config, 'utf8')) : {};
  for (const [viewport, limits] of Object.entries(overrides)) {
    if (!Object.hasOwn(defaults, viewport)) throw new Error(`Unknown threshold viewport ${viewport}`);
    for (const [key, value] of Object.entries(limits)) {
      if (!Object.hasOwn(defaults[viewport], key)) throw new Error(`Unknown threshold ${viewport}.${key}`);
      const [min, max] = ranges[key] ?? [0, Number.MAX_VALUE];
      if (!Number.isFinite(value) || value < min || value > max) {
        throw new Error(`Invalid threshold ${viewport}.${key} (expected ${min}–${max})`);
      }
      if (key === 'intakePageMaxPx' && (!Number.isInteger(value) || value < intakePageHeight.min || value > intakePageHeight.max)) {
        throw new Error(`Invalid threshold ${viewport}.${key}`);
      }
    }
  }
  return Object.fromEntries(Object.entries(defaults).map(([id, limits]) => [id, { ...limits, ...overrides[id] }]));
}

function measure(route) {
  const round = (number) => Math.round(number * 100) / 100;
  const scope = route === 'palette' ? document.querySelector('[data-palette][open]') : document.body;
  const visible = (element) => element.getAttribute('type') !== 'hidden'
    && element.checkVisibility({ opacityProperty: true, visibilityProperty: true });
  // Count each element that owns painted text once, including controls. Rects
  // are required, but text below the fold in a scrollable pane still counts.
  const textOwners = new Set();
  const walker = document.createTreeWalker(scope, NodeFilter.SHOW_TEXT);
  for (let node = walker.nextNode(); node; node = walker.nextNode()) {
    const owner = node.parentElement;
    if (!node.nodeValue.trim() || !owner || owner.closest('script, style, noscript, template, select') || !visible(owner)) continue;
    const range = document.createRange();
    range.selectNodeContents(node);
    if (Array.from(range.getClientRects()).some(({ width, height }) => width > 0 && height > 0)) textOwners.add(owner);
  }
  for (const input of scope.querySelectorAll('input, textarea, select')) {
    if (['checkbox', 'radio', 'range', 'color', 'file', 'image', 'hidden'].includes(input.type)) continue;
    if (visible(input) && (input.value || input.placeholder || input.selectedOptions?.[0]?.text)) textOwners.add(input);
  }
  const smallTextElements = [...textOwners].filter((element) => parseFloat(getComputedStyle(element).fontSize) < 12).length;

  const height = (selector) => {
    const element = document.querySelector(selector);
    return element && visible(element) ? round(element.getBoundingClientRect().height) : null;
  };
  const metrics = {
    textElements: textOwners.size,
    smallTextElements,
    smallTextPercent: textOwners.size ? round(100 * smallTextElements / textOwners.size) : null,
    bottomBarHeightPx: height('[data-bottom-nav], .studio-workspace-nav'),
    footerLinks: document.querySelectorAll('.lbb-product-bar a').length,
    footerIcons: document.querySelectorAll('.lbb-product-bar a > svg.lbb-icon').length,
  };
  if (route === 'intake') {
    metrics.intakeRowsRendered = document.querySelectorAll('#intake-history-list [data-intake-entry]').length;
    metrics.intakePageHeightPx = document.documentElement.scrollHeight;
  }
  if (route === 'palette') {
    const list = scope.querySelector('[role="listbox"]');
    const { top, bottom } = list.getBoundingClientRect();
    metrics.paletteOptionsFullyVisible = [...list.children].filter(option => {
      const rect = option.getBoundingClientRect();
      return rect.top >= top && rect.bottom <= Math.min(bottom, window.innerHeight);
    }).length;
  }
  if (route === 'review') {
    const selector = '[data-review-shot]:not([hidden]) [data-review-image]';
    const image = document.querySelector(selector);
    const bar = document.querySelector('[data-bottom-nav], .studio-workspace-nav');
    const dock = document.querySelector('[data-review-action-dock]');
    const bottom = bar && visible(bar) ? bar.getBoundingClientRect().top : innerHeight;
    const aboveFold = (element) => {
      if (!element || !visible(element)) return false;
      const rect = element.getBoundingClientRect();
      let top = 0;
      let limit = bottom;
      if (!dock?.contains(element) && innerWidth < 1000 && dock) limit = Math.min(limit, dock.getBoundingClientRect().top);
      for (let ancestor = element.parentElement; ancestor; ancestor = ancestor.parentElement) {
        if (getComputedStyle(ancestor).overflowY === 'visible') continue;
        const box = ancestor.getBoundingClientRect();
        top = Math.max(top, box.top + ancestor.clientTop);
        limit = Math.min(limit, box.top + ancestor.clientTop + ancestor.clientHeight);
      }
      return rect.top >= top - 1 && rect.bottom <= limit + 1 && rect.left >= -1 && rect.right <= innerWidth + 1;
    };
    metrics.reviewImageHeightPx = image?.naturalHeight ? height(selector) : null;
    metrics.reviewDockHeightPx = height('[data-review-action-dock]');
    metrics.reviewPocAboveFold = Number(aboveFold(document.getElementById('review-url')));
    metrics.reviewKeysAboveFold = ['fixed', 'confirm', 'skip', 'back', 'poc'].filter(action => {
      const control = dock?.querySelector(`[data-review-${action}], [data-shortcut-action="review.${action}"]`);
      return aboveFold(control);
    }).length;
    const hostname = document.getElementById('review-case-host')?.textContent.trim();
    metrics.reviewHostnameOccurrences = hostname ? [...textOwners].filter(owner =>
      [...owner.childNodes].some(node => node.nodeType === Node.TEXT_NODE && node.nodeValue.trim() === hostname)).length : null;
  }
  if (route === 'inventory') {
    const rows = [...document.querySelectorAll('.studio-finding-row[data-finding-id], [data-inventory-row]')];
    const bar = document.querySelector('[data-bottom-nav], .studio-workspace-nav');
    const barBox = bar && visible(bar) ? bar.getBoundingClientRect() : null;
    let partiallyVisible = 0;
    let fullyVisible = 0;
    for (const row of rows) {
      if (!visible(row)) continue;
      const rect = row.getBoundingClientRect();
      let top = 0;
      let bottom = barBox && barBox.bottom >= window.innerHeight - 1 && barBox.left < rect.right && barBox.right > rect.left
        ? Math.min(window.innerHeight, barBox.top) : window.innerHeight;
      for (let ancestor = row.parentElement; ancestor; ancestor = ancestor.parentElement) {
        if (getComputedStyle(ancestor).overflowY === 'visible') continue;
        const box = ancestor.getBoundingClientRect();
        top = Math.max(top, box.top + ancestor.clientTop);
        bottom = Math.min(bottom, box.top + ancestor.clientTop + ancestor.clientHeight);
      }
      if (Math.min(rect.bottom, bottom) > Math.max(rect.top, top)) {
        partiallyVisible++;
        if (rect.top >= top && rect.bottom <= bottom) fullyVisible++;
      }
    }
    metrics.inventoryRowsRendered = rows.length;
    metrics.inventoryRowsAboveFold = partiallyVisible;
    metrics.inventoryRowsFullyAboveFold = fullyVisible;
  }
  return metrics;
}

function assessments(metrics, limits) {
  const rules = [
    ['reviewImageHeightPx', 'min', limits.reviewImageMinPx],
    ['smallTextPercent', 'max', limits.smallTextMaxPercent],
    ['inventoryRowsFullyAboveFold', 'min', limits.inventoryRowsMin],
    ['bottomBarHeightPx', 'max', limits.bottomBarMaxPx],
    ['reviewDockHeightPx', 'max', limits.reviewDockMaxPx],
    ['reviewPocAboveFold', 'min', limits.reviewPocMin],
    ['reviewKeysAboveFold', 'min', limits.reviewKeysMin],
    ['reviewHostnameOccurrences', 'max', limits.reviewHostnameMax],
    ['intakePageHeightPx', 'max', limits.intakePageMaxPx],
  ];
  return Object.fromEntries(rules.filter(([key, , limit]) => Object.hasOwn(metrics, key) && limit !== undefined).map(([key, direction, limit]) => {
    const value = metrics[key];
    const result = value === null ? 'unavailable' : (direction === 'min' ? value >= limit : value <= limit) ? 'within' : 'outside';
    return [key, { direction, limit, result }];
  }));
}

function waitForSearch(page, query, resultPage = 1) {
  return page.waitForResponse(response => {
    const url = new URL(response.url());
    return url.pathname === '/api/findings/search' && url.searchParams.get('q') === query
      && url.searchParams.get('page') === String(resultPage);
  });
}

async function openPalette(page, mac) {
  const invoker = page.locator('[data-workspace-tabs] a[aria-current="page"]');
  const trigger = page.getByRole('button', { name: 'Command palette' });
  const dialog = page.getByRole('dialog', { name: 'Command palette' });
  const input = dialog.getByRole('combobox');
  await invoker.focus();
  assert.equal(await trigger.getAttribute('aria-keyshortcuts'), mac ? 'Meta+K' : 'Control+K');
  await page.keyboard.press(mac ? 'Meta+k' : 'Control+k');
  await dialog.waitFor({ state: 'visible' });
  assert.equal(await input.evaluate(element => document.activeElement === element), true);
  assert.equal(await input.getAttribute('aria-expanded'), 'true');
  const active = dialog.getByRole('option', { selected: true });
  assert.match(await active.textContent(), /Start review/);
  await input.press('ArrowDown');
  assert.match(await active.textContent(), /Open filtered inventory/);
  assert.equal(await active.getAttribute('data-href'), '/findings?review=open');
  await input.press('ArrowUp');
  assert.equal(await input.getAttribute('aria-activedescendant'), await active.getAttribute('id'));
  assert.match(await active.textContent(), /Start review/);

  await Promise.all([waitForSearch(page, 'example'), input.fill('example')]);
  await dialog.locator('[data-palette-case]').first().waitFor();
  assert.equal(await dialog.evaluate(element => element.scrollWidth <= element.clientWidth), true);

  return { invoker, trigger, dialog, input };
}

async function verifyPalette(page, { invoker, trigger, dialog, input }, detailId) {
  const cases = dialog.locator('[data-palette-case]');
  const firstPage = await cases.evaluateAll(options => options.map(option => option.dataset.paletteCase));
  const next = dialog.getByRole('button', { name: 'More results' });
  await next.focus();
  await Promise.all([waitForSearch(page, 'example', 2), next.press('Enter')]);
  await page.waitForFunction(id => document.querySelector('[data-palette-case]')?.dataset.paletteCase !== id, firstPage[0]);
  const secondPage = await cases.evaluateAll(options => options.map(option => option.dataset.paletteCase));
  assert.ok(secondPage.length && secondPage.every(id => !firstPage.includes(id)));
  const previous = dialog.getByRole('button', { name: 'Previous page' });
  await Promise.all([waitForSearch(page, 'example'), previous.click()]);
  await dialog.locator(`[data-palette-case="${firstPage[0]}"]`).waitFor();

  await input.press('Escape');
  await dialog.waitFor({ state: 'hidden' });
  await page.waitForFunction(() => document.activeElement.matches('[data-workspace-tabs] a[aria-current="page"]'));
  assert.equal(await invoker.evaluate(element => document.activeElement === element), true);
  await trigger.click();
  await dialog.waitFor({ state: 'visible' });
  await input.press('Escape');
  await dialog.waitFor({ state: 'hidden' });
  await page.waitForFunction(() => document.activeElement.matches('[data-palette-open]'));
  await trigger.click();

  await Promise.all([waitForSearch(page, detailId), input.fill(detailId)]);
  await dialog.locator(`[data-palette-case="${detailId}"][aria-selected="true"]`).waitFor();
  await Promise.all([
    page.waitForURL(url => url.pathname === '/findings/' + detailId),
    input.press('Enter'),
  ]);
  assert.match(new URL(page.url()).searchParams.get('return_to'), /^\/review(?:\?|$)/);

  const diagnostics = await page.goto(new URL('/findings/' + detailId + '/diagnostics', page.url()).href);
  assert.equal(diagnostics.status(), 200);
  await trigger.click();
  await dialog.waitFor({ state: 'visible' });
  await Promise.all([waitForSearch(page, 'models routes'), input.fill('models routes')]);
  assert.match(await dialog.getByRole('option', { selected: true }).textContent(), /Models & routes/);
  await Promise.all([page.waitForURL(url => url.pathname === '/ai/models'), input.press('Enter')]);
}

async function verifyPaletteWithoutJavascript(browser, base) {
  const context = await browser.newContext({ javaScriptEnabled: false, serviceWorkers: 'block' });
  try {
    const page = await context.newPage();
    await page.route('**/*', interception => new URL(interception.request().url()).origin === base
      ? interception.continue() : interception.abort());
    const response = await page.goto(base + '/review');
    assert.equal(response.headers()['x-librebugbounty-demo'], 'synthetic');
    assert.equal(await page.locator('[data-palette-open]').isVisible(), false);
    const inventory = page.locator('[data-workspace-tabs]').getByRole('link', { name: 'Inventory' });
    await Promise.all([page.waitForURL(url => url.pathname === '/findings'), inventory.click()]);
    await page.goto(base + '/ai/workflow');
    const setup = page.locator('[data-workspace-setup]');
    await setup.locator('summary').click();
    const models = setup.getByRole('link', { name: 'Models & routes' });
    await Promise.all([page.waitForURL(url => url.pathname === '/ai/models'), models.click()]);
  } finally {
    await context.close();
  }
}

async function verifyCaseTabs(page, limits) {
  const tabs = ['overview', 'evidence', 'review', 'analysis', 'contacts', 'disclosure', 'technical'];
  const metrics = {};
  for (const tab of tabs) {
    await page.locator(`[data-case-tab="${tab}"]`).click();
    await page.waitForLoadState('load');
    const selected = page.locator('[data-case-panel]:visible');
    assert.equal(await selected.count(), 1, `${tab}: one panel should be visible`);
    assert.equal(await selected.getAttribute('data-case-panel'), tab);
    assert.equal(new URL(page.url()).searchParams.get('tab'), tab);
    await selected.locator('details').evaluateAll(nodes => nodes.forEach(node => { node.open = true; }));
    const measured = await page.evaluate(measure, 'detail');
    assert.ok(measured.smallTextPercent <= limits.smallTextMaxPercent, `${tab} has ${measured.smallTextElements} text elements below 12 px`);
    assert.ok(await page.locator('#studio-detail-main').evaluate(node =>
      node.scrollWidth <= node.clientWidth + 1 && document.documentElement.scrollWidth <= innerWidth + 1), `${tab} overflows horizontally`);
    metrics[tab] = measured.smallTextPercent;
  }
  await page.goBack();
  await page.waitForLoadState('load');
  assert.equal(await page.locator('[data-case-panel]:visible').getAttribute('data-case-panel'), 'disclosure');
  return metrics;
}

async function verifyCaseReviewReturn(page, base) {
  await page.goto(base + '/review?images=all');
  const reviewCard = page.locator('[data-review-card]');
  const reviewId = await reviewCard.getAttribute('data-current-id');
  const activeShot = reviewCard.locator('[data-review-shot]:visible');
  const evidence = await activeShot.count() ? await activeShot.getAttribute('data-review-shot') : null;
  const link = reviewCard.locator('[data-review-return-link]');
  const returnTo = new URL(await link.getAttribute('href'), base).searchParams.get('return_to');
  assert.ok(new URL(returnTo, base).searchParams.get('trail'));
  await link.click();
  await page.locator('[data-case-tab="evidence"]').click();
  assert.equal(new URL(page.url()).searchParams.get('return_to'), returnTo);
  assert.equal(await page.locator('.studio-detail-back').getAttribute('href'), returnTo);
  await page.locator('.studio-detail-back').click();
  assert.equal(await reviewCard.getAttribute('data-current-id'), reviewId);
  if (evidence !== null) assert.equal(await activeShot.getAttribute('data-review-shot'), evidence);
  assert.equal(page.url(), new URL(returnTo, base).href);
}

async function verifyCaseWithoutJavascript(browser, base, route) {
  const context = await browser.newContext({ javaScriptEnabled: false, viewport: { width: 390, height: 844 }, serviceWorkers: 'block' });
  try {
    await context.route('**/*', interception => {
      const request = interception.request();
      return new URL(request.url()).origin === base && request.method() === 'GET' ? interception.continue() : interception.abort();
    });
    await context.addCookies([{ name: 'lbb_locale', value: 'de', url: base }]);
    const page = await context.newPage();
    for (const [fragment, tab] of Object.entries({
      beleg: 'evidence',
      vergleich: 'evidence',
      'review-notice': 'review',
      'studio-observation-history-title': 'review',
      befundanalyse: 'analysis',
      kontakte: 'contacts',
      meldung: 'disclosure',
      nachverfolgung: 'disclosure',
      verlauf: 'technical',
    })) {
      await page.goto(base + route + '#' + fragment);
      await page.locator('#' + fragment).waitFor({ state: 'visible', timeout: 4000 });
      assert.equal(await page.locator('[data-case-panel]:visible').getAttribute('data-case-panel'), tab, fragment);
    }
    await page.locator('[data-case-tab="evidence"]').click();
    await page.waitForLoadState('load');
    assert.equal(await page.locator('[data-case-panel]:visible').getAttribute('data-case-panel'), 'evidence');
    const availableShot = page.locator('[data-shot-stage] img:visible');
    assert.ok(await availableShot.evaluate(image => image.decode().then(() => image.naturalWidth > 0)));
    const shots = page.locator('[data-shot-select]');
    assert.equal(await shots.count(), 2, 'The demo case has two filmstrip entries');
    const secondShot = shots.nth(1);
    const id = await secondShot.getAttribute('data-shot-select');
    await secondShot.click();
    assert.equal(await page.locator('[data-shot-id]:visible').getAttribute('data-shot-id'), id);
    assert.equal(new URL(page.url()).hash, '#bild-' + id);
  } finally {
    await context.close();
  }
}

async function verifyWorkflow(page, limits) {
  const rows = page.locator('[data-workflow-row]');
  const segment = key => page.locator(`[data-stage-segment="${key}"]`);
  const verifySize = async () => {
    await page.waitForLoadState('load');
    await page.evaluate(() => document.fonts.ready);
    assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true, `Workflow navigation fits its viewport at ${page.url()}`);
    const { smallTextPercent } = await page.evaluate(measure, 'workflow');
    assert.ok(smallTextPercent <= limits.smallTextMaxPercent, `${smallTextPercent}% of workflow text is below 12 px at ${page.url()}`);
  };
  assert.equal(await rows.count(), 2);
  assert.equal(await page.locator('[data-shortcut-action="nav.ai"] .lbb-footer-count').textContent(), '2');
  assert.equal(await page.locator('[data-workflow-preview]').count(), 2);
  assert.match(await rows.first().locator('[data-workflow-preview]').innerText(), /security@.*\bApproved\b/s);
  const submit = page.getByRole('button', { name: 'File selected in Gmail' });
  assert.ok(await submit.isDisabled());
  await page.keyboard.press('j');
  await page.keyboard.press('j');
  assert.equal(await rows.nth(1).evaluate(row => document.activeElement === row), true, 'J focuses the next bundle');
  await page.keyboard.press('k');
  await page.keyboard.press('x');
  assert.ok(await rows.first().locator('[data-workflow-select]').isChecked());
  assert.equal(await page.locator('[data-workflow-count]').innerText(), '1 selected');
  assert.ok(await submit.isEnabled());
  const batch = await page.locator('[data-workflow-batch]').evaluate(form => new FormData(form).getAll('selection[]'));
  assert.equal(batch.length, 1);
  assert.match(batch[0], /^[a-f0-9-]{36}:[a-f0-9]{64}$/);
  await page.getByRole('button', { name: 'Clear selection' }).click();
  assert.ok(await submit.isDisabled());

  await segment('decision').click();
  assert.equal(await rows.count(), 1);
  assert.equal(await rows.locator('.workflow-cases li').count(), 2);
  await page.locator('[data-workflow-shortcuts]').waitFor({ state: 'visible' });
  await rows.first().focus();
  await page.keyboard.press('Enter');
  const summary = rows.getByText('Research results', { exact: true });
  assert.equal(await summary.evaluate(node => node.parentElement.open), true, 'Enter opens research evidence');
  assert.ok(await rows.getByRole('link', { name: 'https://shop.example.com/.well-known/security.txt' }).isVisible());
  assert.equal(await rows.getByRole('button', { name: 'Use contact' }).count(), 2);
  await verifySize();
  await page.keyboard.press('Escape');
  assert.equal(await summary.evaluate(node => !node.parentElement.open && document.activeElement === node), true,
    'Escape closes evidence and restores focus');

  await segment('research').click();
  await page.locator('select[name="tld"]').selectOption('other');
  await page.locator('select[name="state"]').selectOption('budget');
  await page.getByRole('button', { name: 'Apply', exact: true }).click();
  assert.equal(await rows.count(), 1);
  assert.ok(await rows.getByText('Budget limit reached').isVisible());
  assert.equal(await segment('research').locator('[data-stage-count]').innerText(), '1');
  await verifySize();
  await page.getByRole('link', { name: 'Reset filters' }).click();
  await segment('draft').click();
  assert.ok(await page.getByRole('button', { name: /AI evidence/i }).isDisabled());
  assert.ok(await rows.getByText('0.015000 USD', { exact: true }).isVisible());
  assert.ok(await page.getByRole('link', { name: 'Compare drafts' }).isVisible());
  await verifySize();
  const tabs = page.locator('[data-workspace-tabs]');
  assert.deepEqual(await tabs.locator(':scope > a, :scope > details').evaluateAll(items =>
    items.map(item => item.getAttribute('href') ?? item.querySelector('summary').innerText.trim())),
  ['/ai/workflow', '/ai/gmail-follow-up', '/ai/contact-queue', '/ai?filter=open#ai-rounds-heading', 'Setup']);
  const setup = tabs.locator('[data-workspace-setup]');
  const trigger = setup.locator('summary');
  assert.equal(await setup.getAttribute('open'), null);
  await trigger.press('Enter');
  const setupLinks = setup.locator('a');
  assert.deepEqual(await setupLinks.evaluateAll(links => links.map(link => link.getAttribute('href'))),
    ['/ai/models', '/settings/ai/workflow-rules', '/ai/usage', '/settings/ai', '/ai']);
  await setupLinks.first().focus();
  await page.keyboard.press('Escape');
  await setupLinks.first().waitFor({ state: 'hidden' });
  assert.equal(await trigger.evaluate(element => element === document.activeElement), true);
  await trigger.click();
  await setupLinks.first().click();
  assert.equal(await setup.getAttribute('data-current'), '');
  assert.equal(await setup.locator('[aria-current="page"]').getAttribute('href'), '/ai/models');
  await verifySize();
  await tabs.locator('a[href="/ai/gmail-follow-up"]').click();
  assert.equal(await tabs.locator('[aria-current="page"]').getAttribute('href'), '/ai/gmail-follow-up');
  assert.ok(await page.locator('.gmail-follow-up-item').first().isVisible());
  await verifySize();
}

async function probe(context, base, viewport, name, route, limits, baseline, detailId) {
  const result = { viewport, name, route, httpStatus: null, errors: [], blockedExternal: [], metrics: {} };
  // Each route has its own page so late console messages cannot be carried into
  // the next measurement. Only the verified local demo origin can be reached.
  const page = await context.newPage();
  await page.route('**/*', async (interception) => {
    const url = new URL(interception.request().url());
    if (url.origin === base && name === 'intake' && url.pathname === '/api/intake/activity') {
      // Keep exactly 25 real demo rows in the rendered sample, including their
      // persisted status. The demo database and the application's limit stay intact.
      const response = await interception.fetch({ maxRedirects: 0 });
      if (!response.ok()) return interception.fulfill({ response });
      const data = await response.json();
      data.history.findings = data.history.findings.slice(0, intakeSampleSize);
      return interception.fulfill({ response, json: data });
    }
    if (url.origin === base) return interception.continue();
    result.blockedExternal.push(url.href);
    return interception.abort();
  });
  await page.routeWebSocket('**/*', (socket) => {
    result.blockedExternal.push(socket.url());
    return socket.close();
  });
  page.on('pageerror', (error) => result.errors.push({ kind: 'js', message: error.message }));
  page.on('console', (entry) => {
    if (entry.type() === 'error') result.errors.push({ kind: 'console', message: entry.text(), url: entry.location().url });
  });
  page.on('response', (response) => {
    if (response.status() >= 400) result.errors.push({ kind: 'http', status: response.status(), url: response.url() });
  });
  try {
    const mac = viewport === '390x844';
    if (name === 'intake') {
      await page.addInitScript(() => localStorage.setItem('librebugbounty.intake.preferences.v1', JSON.stringify({ sessionOnly: false })));
    }
    if (name === 'palette') {
      await page.addInitScript(platform => Object.defineProperty(navigator, 'platform', { get: () => platform }), mac ? 'MacIntel' : 'Linux x86_64');
    }
    const response = await page.goto(base + route, { waitUntil: 'networkidle', timeout: 20000 });
    result.httpStatus = response?.status() ?? null;
    if (result.httpStatus !== 200 || response?.headers()['x-librebugbounty-demo'] !== 'synthetic') {
      result.errors.push({ kind: 'http', message: 'Expected HTTP 200 from the synthetic demo server.' });
    }
    if (name === 'intake') {
      await page.waitForFunction((size) => document.querySelectorAll('#intake-history-list [data-intake-entry]').length === size, intakeSampleSize);
    }
    await page.evaluate(async () => { await document.fonts.ready; });
    const palette = name === 'palette' ? await openPalette(page, mac) : null;
    result.metrics = await page.evaluate(measure, name);
    result.thresholds = assessments(result.metrics, limits);
    if (result.metrics.footerLinks === 0 || result.metrics.footerLinks !== result.metrics.footerIcons) {
      result.errors.push({ kind: 'metric', message: `Expected one footer icon per link, found ${result.metrics.footerIcons} icons and ${result.metrics.footerLinks} links.` });
    }
    if (await page.locator('.studio-workspace-nav a').evaluateAll(links =>
      links.some(link => link.querySelectorAll(':scope > svg.lbb-icon').length !== 1 || link.querySelector('kbd')))) {
      result.errors.push({ kind: 'smoke', message: 'Each workspace link needs one icon and a tooltip-only shortcut.' });
    }
    if (baseline && (result.metrics.smallTextPercent > baseline.smallTextPercent ||
      result.metrics.inventoryRowsFullyAboveFold < baseline.inventoryRowsFullyAboveFold)) {
      result.errors.push({ kind: 'metric', message: 'Text size or inventory rows regressed against the committed baseline.' });
    }
    if (name === 'intake') {
      for (const [metric, threshold] of Object.entries(result.thresholds)) {
        if (['smallTextPercent', 'intakePageHeightPx'].includes(metric) && threshold.result !== 'within') {
          result.errors.push({ kind: 'smoke', message: `${metric} measured ${result.metrics[metric]} (limit ${threshold.limit})` });
        }
      }
    }
    if (name === 'inventory') {
      for (const metric of ['smallTextPercent', 'inventoryRowsFullyAboveFold']) {
        if (result.thresholds[metric]?.result !== 'within') {
          result.errors.push({ kind: 'metric', message: `${metric} is ${result.metrics[metric]}.` });
        }
      }
    }
    if (['detail', 'workflow'].includes(name) && result.thresholds.smallTextPercent?.result !== 'within') {
      result.errors.push({ kind: 'metric', message: `smallTextPercent is ${result.metrics.smallTextPercent}.` });
    }
    result.baselineDelta = Object.fromEntries(metricNames.filter((key) =>
      Number.isFinite(result.metrics[key]) && Number.isFinite(baseline?.[key]))
      .map((key) => [key, Math.round(100 * (result.metrics[key] - baseline[key])) / 100]));
    if (name === 'review') {
      for (const [metric, verdict] of Object.entries(result.thresholds)) {
        if (verdict.result !== 'within') {
          result.errors.push({ kind: 'threshold', metric, ...verdict, measured: result.metrics[metric] });
        }
      }
    }
    result.screenshot = `${viewport}-${name}.png`;
    await page.screenshot({ path: path.join(output, result.screenshot), animations: 'disabled' });
    if (name === 'detail') {
      result.caseTabSmallTextPercent = await verifyCaseTabs(page, limits);
      await verifyCaseReviewReturn(page, base);
      if (mac) await verifyCaseWithoutJavascript(context.browser(), base, route);
    }
    if (name === 'workflow') await verifyWorkflow(page, limits);
    if (palette) {
      await verifyPalette(page, palette, detailId);
      if (!mac) await verifyPaletteWithoutJavascript(context.browser(), base);
    }
  } catch (error) {
    result.errors.push({ kind: 'smoke', message: error.message });
  } finally {
    await page.close();
  }
  return result;
}

async function main() {
  const args = process.argv.slice(2);
  const writeBaseline = args.includes('--write-baseline');
  const [url, ...extra] = args.filter((arg) => arg !== '--write-baseline');
  const base = new URL(url || process.env.LBB_DEMO_URL || 'http://web:18765');
  if (extra.length || base.protocol !== 'http:' || !['web', 'localhost', '127.0.0.1', '[::1]'].includes(base.hostname)
      || Number(base.port) < 1024 || base.username || base.password || base.pathname !== '/' || base.search || base.hash) {
    throw new Error('Use a local HTTP demo origin with an explicit port of 1024 or higher.');
  }
  const run = { base: base.origin, generatedAt: new Date().toISOString(), results: [] };
  await fs.mkdir(output, { recursive: true });
  try {
    const response = await fetch(`${base.origin}/__demo/fixtures`, { redirect: 'error', signal: AbortSignal.timeout(5000) });
    if (response.status !== 200 || response.headers.get('x-librebugbounty-demo') !== 'synthetic') {
      throw new Error('The server did not provide the synthetic demo marker.');
    }
    const { detailId, findingCount } = await response.json();
    if (!/^[a-f0-9-]{36}$/.test(detailId) || !Number.isInteger(findingCount)) throw new Error('Invalid demo fixture metadata.');
    run.findingCount = findingCount;
    const routes = { intake: '/', review: '/review', inventory: '/findings', detail: `/findings/${detailId}`,
      workflow: '/ai/workflow?stage=gmail', models: '/ai/models', status: '/status', settings: '/settings', palette: '/review' };
    const thresholds = await readThresholds();
    const baseline = await readBaseline();
    const modules = process.env.PLAYWRIGHT_WORKER_NODE_MODULES || path.join(root, 'playwright-worker/node_modules');
    const { chromium } = require(path.resolve(modules, 'playwright'));
    const browser = await chromium.launch({ headless: true });
    try {
      for (const viewport of viewports) {
        const id = `${viewport.width}x${viewport.height}`;
        const context = await browser.newContext({ viewport, locale: 'en-US', colorScheme: 'dark', serviceWorkers: 'block' });
        try {
          for (const [name, route] of Object.entries(routes)) {
            run.results.push(await probe(context, base.origin, id, name, route, thresholds[id], baseline[id]?.[name], detailId));
          }
        } finally {
          await context.close();
        }
      }
    } finally {
      await browser.close();
    }
    if (writeBaseline && run.results.every(({ errors }) => errors.length === 0)) {
      const values = {};
      for (const { viewport, name, metrics } of run.results) {
        values[viewport] ??= {};
        values[viewport][name] = Object.fromEntries(metricNames.filter((key) => Object.hasOwn(metrics, key)).map((key) => [key, metrics[key]]));
      }
      await fs.writeFile(baselinePath, `${JSON.stringify(values, null, 2)}\n`);
    }
  } catch (error) {
    run.error = error.message;
  }

  const failed = run.results.filter(({ errors }) => errors.length).length;
  await fs.writeFile(path.join(output, 'results.json'), `${JSON.stringify(run, null, 2)}\n`);
  console.log(`${run.results.length - failed}/${run.results.length} route checks passed. See var/ux-checks/results.json.`);
  if (run.error) console.error(run.error);
  if (run.error || failed) process.exitCode = 1;
}

main().catch((error) => { console.error(error); process.exitCode = 1; });
