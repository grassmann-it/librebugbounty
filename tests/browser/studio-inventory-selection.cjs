'use strict';

const assert = require('node:assert/strict');
const path = require('node:path');

const modules = process.env.PLAYWRIGHT_WORKER_NODE_MODULES || path.resolve(__dirname, '../../playwright-worker/node_modules');
const { chromium } = require(path.resolve(modules, 'playwright'));
const base = new URL(process.argv[2] || 'http://web:18765');
assert.ok(base.protocol === 'http:' && ['web', 'localhost', '127.0.0.1'].includes(base.hostname) && Number(base.port) >= 1024);

async function main() {
  const browser = await chromium.launch();
  const context = await browser.newContext({ viewport: { width: 1440, height: 900 }, serviceWorkers: 'block' });
  const page = await context.newPage();
  const errors = [];
  const external = [];
  const postPaths = [];
  let pending = 0;
  let maxPending = 0;
  const outcomes = [];
  const isBulk = request => request.method() === 'POST' && request.headers().accept === 'application/json';
  try {
    const marker = await context.request.get(new URL('/__demo/fixtures', base).href, { maxRedirects: 0 });
    assert.equal(marker.headers()['x-librebugbounty-demo'], 'synthetic');
    await context.addCookies([{ name: 'lbb_locale', value: 'en', url: base.origin }]);
    await context.route('**/*', route => {
      const url = new URL(route.request().url());
      if (url.origin !== base.origin) {
        external.push(url.href);
        return route.abort();
      }
      return route.continue();
    });
    page.on('pageerror', error => errors.push(error.message));
    page.on('request', request => {
      if (!isBulk(request)) return;
      pending++;
      maxPending = Math.max(maxPending, pending);
      postPaths.push(new URL(request.url()).pathname);
    });
    page.on('response', response => {
      if (!isBulk(response.request())) return;
      pending--;
      outcomes.push(response.json());
    });

    const goto = async query => assert.equal((await page.goto(new URL('/findings' + query, base).href)).status(), 200);
    const rows = page.locator('[data-inventory-row]');
    const count = page.locator('[data-inventory-selection-count]');
    const resultDialog = page.locator('[data-inventory-bulk-dialog]');
    const result = resultDialog.locator('[data-inventory-bulk-results] li');
    const close = resultDialog.getByRole('button', { name: 'Close' });
    const bulkAction = action => page.locator(`[data-inventory-bulk-action="${action}"]`);

    await goto('?pageSize=25');
    await rows.first().focus();
    await page.keyboard.press('x');
    await page.keyboard.press('j');
    await page.keyboard.press('j');
    await page.keyboard.press('Shift+x');
    assert.equal(await page.locator('[data-inventory-select]:checked').count(), 3);
    await bulkAction('clear').click();
    const selectPage = page.getByRole('checkbox', { name: 'Select all cases on this page' });
    await selectPage.check();
    assert.equal(await count.textContent(), '25 selected');
    const toolbar = await page.locator('[data-inventory-bulk]').boundingBox();
    assert.ok(toolbar && toolbar.y + toolbar.height <= 900, 'The bulk bar stays visible above the product bar');
    await page.locator('[data-page-jump] [name="page"]').fill('2');
    await Promise.all([page.waitForURL('**&page=2'), page.locator('[data-page-jump] button').click()]);
    assert.equal(await count.textContent(), '25 selected · 25 hidden');
    for (let index = 0; index < 5; index++) await rows.nth(index).locator('[data-inventory-select]').check();
    assert.equal(await count.textContent(), '30 selected · 25 hidden');

    await goto('?q=no-such-synthetic-case&pageSize=25');
    assert.equal(await rows.count(), 0);
    assert.equal(await count.textContent(), '30 selected · 30 hidden');
    await bulkAction('view').click();
    assert.equal(await result.count(), 30);
    await page.keyboard.press('Escape');
    assert.equal(await bulkAction('view').evaluate(el => document.activeElement === el), true);
    assert.equal(await page.getByRole('button', { name: 'Schedule retest' }).getAttribute('aria-disabled'), 'true');

    {
      const before = postPaths.length;
      await bulkAction('screenshot').click();
      await close.waitFor();
      await page.waitForFunction(() => !document.querySelector('[data-inventory-bulk-close]').disabled);
      assert.equal(await result.count(), 30);
      assert.equal(await resultDialog.locator('[data-inventory-bulk-progress-text]').textContent(), '30 of 30 processed');
      assert.equal(postPaths.length - before, 30);
      const data = await Promise.all(outcomes.slice(before));
      assert.ok(data.every(item => typeof item.message === 'string' && item.message.length));
      const summary = await resultDialog.locator('[data-inventory-bulk-summary]').textContent();
      assert.ok(postPaths.slice(before).every(p => /^\/findings\/[a-f0-9-]+\/screenshots$/.test(p)));
      assert.ok(data.every(item => ['queued', 'present', 'unavailable'].includes(item.result)));
      assert.match(summary, /queued/);
      await close.click();
    }
    assert.equal(maxPending, 1, 'Only one case POST may be in flight');
    assert.equal(pending, 0);
    const exportRequest = page.waitForRequest(request => request.method() === 'POST' && new URL(request.url()).pathname === '/export');
    await page.getByRole('button', { name: 'Export selection' }).click();
    const form = new URLSearchParams((await exportRequest).postData());
    assert.ok(form.get('_token'));
    assert.equal(new Set(JSON.parse(form.get('ids'))).size, 30);
    assert.equal(await page.locator('[data-export-finding-count]').getAttribute('data-export-finding-count'), '30');
    await goto('?pageSize=25');
    assert.equal(await page.locator('[data-inventory-select]:checked').count(), 25);
    await bulkAction('clear').click();
    await page.locator('[data-inventory-bulk]').waitFor({ state: 'hidden' });
    assert.deepEqual(external, []);
    assert.deepEqual(errors, []);
    console.log('PASS cross-page and hidden selection, 30 sequential screenshot POSTs, results and export');
  } finally {
    await browser.close();
  }
}

main().catch(error => { console.error(error); process.exitCode = 1; });
