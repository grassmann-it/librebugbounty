'use strict';

const assert = require('node:assert/strict');
const { randomUUID } = require('node:crypto');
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
        if (!isBatch(route.request()) && url.pathname !== '/export') return route.abort();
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

    // Every selected case is hidden here, so only the full scope is offered and must be confirmed.
    const scopeText = resultDialog.locator('[data-inventory-bulk-scope-text]');
    const scopeOption = value => resultDialog.locator(`[data-inventory-bulk-scope-option][value="${value}"]`);
    let kept = [...selected];
    for (const action of ['board_add', 'cribrum_reclassify', 'defer']) {
      if (action === 'defer') {
        // Board addition has already removed eligible open cases from the UI selection.
        kept = [...selected];
        await page.evaluate(ids => sessionStorage.setItem('librebugbounty.inventory.selection.v1',
          JSON.stringify(ids.map(id => [id, 'synthetic']))), kept);
        await goto('?q=no-such-synthetic-case&pageSize=25');
      }
      const responsePromise = batch();
      await bulkAction(action).click();
      assert.equal(await scopeText.textContent(), `${kept.length} cases are selected; ${kept.length} of them are hidden in this view.`);
      assert.ok(await scopeOption('visible').isDisabled());
      assert.ok(await scopeOption('all').isChecked());
      if (action === 'defer') await resultDialog.getByLabel('Reason').selectOption('evidence');
      const confirmButton = resultDialog.locator('[data-inventory-bulk-confirm]');
      assert.match(await confirmButton.textContent(), new RegExp(`${kept.length} cases$`));
      await confirmButton.click();
      const response = await responsePromise;
      assert.equal(response.status(), 200);
      const sent = response.request().postDataJSON();
      assert.ok(sent._token);
      assert.equal(sent.action, action);
      assert.deepEqual(sent.ids, kept);
      const data = await response.json();
      assert.deepEqual(data.results.map(item => item.id), kept);
      assert.ok(data.results.every(item => typeof item.message === 'string' && item.message.length > 0));
      await finished();
      assert.equal(await result.count(), kept.length);
      assert.equal(await resultDialog.locator('[data-inventory-bulk-progress-text]').textContent(), `${kept.length} of ${kept.length} processed`);
      const applied = new Set(data.results.filter(item => item.status === 'applied').map(item => item.id));
      kept = kept.filter(id => !applied.has(id));
      assert.match(await summary.textContent(), new RegExp(`succeeded .* skipped .* failed · ${applied.size} successfully processed cases removed from the selection, ${kept.length} remain selected`));
      const reasons = new Set(data.results.map(item => item.reason));
      if (action === 'board_add') {
        assert.ok(reasons.has('board_added') || reasons.has('already_on_board'));
        assert.ok(reasons.has('contact_unavailable'));
      } else if (action === 'cribrum_reclassify') {
        assert.ok(reasons.has('no_observation') || reasons.has('reclassified'));
      } else if (action === 'defer') {
        assert.equal(sent.reason, 'evidence');
        assert.ok(reasons.has('deferred'), [...reasons].join(', '));
      }
      await close.click();
      if (kept.length === 0) break;
    }
    assert.ok(postPaths.length >= 1 && postPaths.every(item => item === '/findings/batch'));
    assert.ok(kept.length > 0, 'The synthetic fixtures keep skipped or failed cases selected');
    assert.match(await count.textContent(), new RegExp(`^${kept.length} selected · ${kept.length} hidden`));

    // Only the visible part of a mixed selection is sent when the operator chooses it.
    const hiddenId = randomUUID();
    await page.evaluate(entry => {
      const key = 'librebugbounty.inventory.selection.v1';
      sessionStorage.setItem(key, JSON.stringify([...JSON.parse(sessionStorage.getItem(key)), entry]));
    }, [hiddenId, 'synthetic']);
    await goto('?pageSize=25');
    await rows.first().locator('[data-inventory-select]').check();
    const visibleIds = await page.locator('[data-inventory-row][data-inventory-selected]').evaluateAll(list => list.map(row => row.dataset.findingId));
    const visibleOnly = batch();
    await bulkAction('cribrum_reclassify').click();
    assert.match(await scopeText.textContent(), /of them are hidden in this view/);
    assert.ok(await scopeOption('visible').isChecked());
    assert.match(await resultDialog.locator('[data-inventory-bulk-confirm]').textContent(), new RegExp(` ${visibleIds.length} cases$`));
    await resultDialog.locator('[data-inventory-bulk-confirm]').click();
    assert.deepEqual((await visibleOnly).request().postDataJSON().ids, visibleIds);
    await finished();
    await close.click();
    const batchPosts = postPaths.length;

    // The selection export opens the existing profile picker with the ZIP report and the selected IDs.
    const exportIds = await page.evaluate(() => JSON.parse(sessionStorage.getItem('librebugbounty.inventory.selection.v1')).map(entry => entry[0]));
    const exportRequest = page.waitForRequest(request => request.method() === 'POST' && new URL(request.url()).pathname === '/export');
    await Promise.all([page.waitForURL('**/export'), bulkAction('export').click()]);
    const posted = new URLSearchParams((await exportRequest).postData());
    assert.ok(posted.get('_token'));
    assert.equal(posted.get('profile'), 'report');
    assert.deepEqual(JSON.parse(posted.get('ids')), exportIds);
    assert.equal(await page.locator('.studio-export-profiles [aria-current="page"][value="report"]').count(), 1);
    assert.equal(await page.locator('.studio-export-profiles [name="ids"]').inputValue(), JSON.stringify(exportIds));
    assert.equal(postPaths.length, batchPosts + 1);

    // The filter export link stays a direct GET to the profile picker.
    await goto('?pageSize=25');
    assert.match(await page.locator('[data-export-selection]:visible').getAttribute('href'), /^\/export\?/);
    await bulkAction('clear').click();
    await page.locator('[data-inventory-bulk]').waitFor({ state: 'hidden' });
    await page.evaluate(ids => sessionStorage.setItem('librebugbounty.inventory.selection.v1', JSON.stringify(ids)),
      Array.from({ length: 201 }, () => [randomUUID(), 'synthetic']));
    await goto('?q=no-such-synthetic-case&pageSize=25');
    assert.match(await count.textContent(), /maximum selection size .* 200/);
    const limited = batch();
    await bulkAction('defer').click();
    await resultDialog.locator('[data-inventory-bulk-confirm]').click();
    assert.equal((await limited).status(), 422);
    await finished();
    assert.equal(await result.count(), 0);
    assert.match(await summary.textContent(), /maximum selection size .* 200/);
    assert.equal(postPaths.length, batchPosts + 2);
    assert.deepEqual(external, []);
    assert.deepEqual(errors, []);
    console.log('PASS cross-page selection, confirmed batch scope, processed IDs leave the selection, selection export via profile picker, disabled controls and selection limit');
  } finally {
    await browser.close();
  }
}

main().catch(error => { console.error(error); process.exitCode = 1; });
