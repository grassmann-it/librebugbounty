'use strict';

const assert = require('node:assert/strict');
const { randomUUID } = require('node:crypto');
const { readFile } = require('node:fs/promises');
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
  const isBatch = request => request.method() === 'POST' && new URL(request.url()).pathname === '/findings/batch';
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
      if (route.request().method() === 'POST') {
        postPaths.push(url.pathname);
        if (!isBatch(route.request())) return route.abort();
      }
      return route.continue();
    });
    page.on('pageerror', error => errors.push(error.message));

    const goto = async query => assert.equal((await page.goto(new URL('/findings' + query, base).href)).status(), 200);
    const rows = page.locator('[data-inventory-row]');
    const count = page.locator('[data-inventory-selection-count]');
    const resultDialog = page.locator('[data-inventory-bulk-dialog]');
    const result = resultDialog.locator('[data-inventory-bulk-results] li');
    const summary = resultDialog.locator('[data-inventory-bulk-summary]');
    const close = resultDialog.getByRole('button', { name: 'Close' });
    const bulkAction = action => page.locator(`[data-inventory-bulk-action="${action}"]`);
    const batch = () => page.waitForResponse(response => isBatch(response.request()));
    const finished = () => page.waitForFunction(() => !document.querySelector('[data-inventory-bulk-close]').disabled);

    await goto('?pageSize=25');
    assert.equal(await page.locator('[data-inventory-bulk]').getAttribute('data-batch-limit'), '200');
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
    const selected = await result.locator('a').evaluateAll(links => links.map(link => new URL(link.href).pathname.split('/').at(-1)));
    await page.keyboard.press('Escape');
    assert.equal(await bulkAction('view').evaluate(el => document.activeElement === el), true);
    for (const name of ['Schedule retest', 'Queue screenshots']) {
      const button = page.getByRole('button', { name, exact: true });
      assert.ok(await button.isDisabled());
      const hint = await button.getAttribute('aria-describedby');
      assert.ok(await page.locator('#' + hint).textContent());
    }

    for (const action of ['cribrum_reclassify', 'defer', 'export']) {
      const responsePromise = batch();
      const downloadPromise = action === 'export' ? page.waitForEvent('download') : null;
      await bulkAction(action).click();
      if (action === 'defer') {
        await resultDialog.getByLabel('Reason').selectOption('evidence');
        await resultDialog.getByRole('button', { name: 'Save deferral' }).click();
      }
      const response = await responsePromise;
      assert.equal(response.status(), 200);
      const sent = response.request().postDataJSON();
      assert.ok(sent._token);
      assert.equal(sent.action, action);
      assert.deepEqual(sent.ids, selected);
      const data = await response.json();
      assert.deepEqual(data.results.map(item => item.id), selected);
      assert.ok(data.results.every(item => typeof item.message === 'string' && item.message.length > 0));
      await finished();
      assert.equal(await result.count(), 30);
      assert.equal(await resultDialog.locator('[data-inventory-bulk-progress-text]').textContent(), '30 of 30 processed');
      assert.match(await summary.textContent(), /succeeded .* skipped .* failed/);
      const reasons = new Set(data.results.map(item => item.reason));
      if (action === 'cribrum_reclassify') {
        assert.ok(reasons.has('no_observation') || reasons.has('reclassified'));
      } else if (action === 'defer') {
        assert.equal(sent.reason, 'evidence');
        assert.ok(reasons.has('deferred'));
      } else if (downloadPromise) {
        const download = await downloadPromise;
        assert.equal(download.suggestedFilename(), 'librebugbounty-findings.json');
        const file = JSON.parse(await readFile(await download.path(), 'utf8'));
        assert.deepEqual(file, data.export);
        assert.equal(file.schemaVersion, 1);
        assert.equal(file.includePrivateNotes, false);
        assert.deepEqual(file.findings.map(finding => finding.id).sort(), [...selected].sort());
      }
      await close.click();
    }
    assert.deepEqual(postPaths, Array(4).fill('/findings/batch'));
    await goto('?pageSize=25');
    assert.equal(await page.locator('[data-inventory-select]:checked').count(), 25);
    await bulkAction('clear').click();
    await page.locator('[data-inventory-bulk]').waitFor({ state: 'hidden' });
    await page.evaluate(ids => sessionStorage.setItem('librebugbounty.inventory.selection.v1', JSON.stringify(ids)),
      Array.from({ length: 201 }, () => [randomUUID(), 'synthetic']));
    await goto('?q=no-such-synthetic-case&pageSize=25');
    assert.match(await count.textContent(), /maximum selection size .* 200/);
    const limited = batch();
    await bulkAction('export').click();
    assert.equal((await limited).status(), 422);
    await finished();
    assert.equal(await result.count(), 0);
    assert.match(await summary.textContent(), /maximum selection size .* 200/);
    assert.equal(postPaths.length, 5);
    assert.deepEqual(external, []);
    assert.deepEqual(errors, []);
    console.log('PASS cross-page selection, three batch actions, JSON download, disabled controls and selection limit');
  } finally {
    await browser.close();
  }
}

main().catch(error => { console.error(error); process.exitCode = 1; });
