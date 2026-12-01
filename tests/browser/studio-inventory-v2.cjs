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
  const external = [];
  const errors = [];
  const submitted = [];
  try {
    const marker = await context.request.get(new URL('/__demo/fixtures', base).href, { maxRedirects: 0 });
    assert.equal(marker.headers()['x-librebugbounty-demo'], 'synthetic');
    await context.addCookies([{ name: 'lbb_locale', value: 'en', url: base.origin }]);
    await context.route('**/*', async route => {
      const request = route.request();
      const url = new URL(request.url());
      if (url.origin !== base.origin) {
        external.push(url.href);
        return route.abort();
      }
      if (request.method() === 'POST') {
        const body = new URLSearchParams(request.postData());
        submitted.push({ path: url.pathname, body });
        // Verify the existing forms without running the displayed targets or workers.
        if (/\/(retest|notes|assessment)$/.test(url.pathname) || ['add_research', 'add'].includes(body.get('action'))) {
          return route.fulfill({ status: 303, headers: { location: '/findings' } });
        }
      }
      return route.continue();
    });
    const page = await context.newPage();
    page.on('pageerror', error => errors.push(error.message));
    const goto = async query => assert.equal((await page.goto(new URL('/findings' + (query || ''), base).href)).status(), 200);
    const row = index => page.locator('[data-inventory-row]').nth(index);
    const focusIs = async locator => assert.equal(await locator.evaluate(element => element === document.activeElement), true);
    const menu = page.getByRole('menu');
    const action = name => menu.locator(`[data-inventory-action="${name}"]`);
    const trigger = index => row(index).locator('[data-inventory-menu-trigger]');
    const menuByClick = async index => {
      await trigger(index).click();
      await menu.waitFor();
    };
    const submitDialog = async (name, expectedPath) => {
      const dialog = page.locator(`[data-inventory-dialog="${name}"]`);
      await dialog.waitFor();
      await Promise.all([page.waitForURL('**/findings'), dialog.locator('[data-inventory-confirm]').click()]);
      const request = submitted.at(-1);
      assert.equal(request.path, expectedPath);
      assert.ok(request.body.get('_token'), 'CSRF token required');
      return request.body;
    };

    await goto();
    await page.keyboard.press('j');
    await focusIs(row(0));
    await page.keyboard.press('j');
    await focusIs(row(1));
    await page.keyboard.press('k');
    await focusIs(row(0));
    await page.keyboard.press('x');
    assert.equal(await row(0).locator('[data-inventory-select]').isChecked(), true);
    await page.keyboard.press('.');
    await menu.waitFor();
    await focusIs(action('open'));
    await page.keyboard.press('ArrowDown');
    await focusIs(action('review'));
    await page.keyboard.press('End');
    await focusIs(action('export'));
    await page.keyboard.press('Home');
    await focusIs(action('open'));
    await page.keyboard.press('Escape');
    await menu.waitFor({ state: 'hidden' });
    await focusIs(row(0));

    const id = await row(0).getAttribute('data-finding-id');
    await row(0).click({ button: 'right' });
    await menu.waitFor();
    assert.match(await action('review').getAttribute('href'), new RegExp('/review\\?card=' + id));
    assert.match(await action('defer').getAttribute('href'), /#review-recovery$/);
    assert.equal(await action('poc').getAttribute('target'), '_blank');
    assert.equal(await menu.getByRole('menuitem', { name: 'AI evidence check' }).getAttribute('aria-disabled'), 'true');
    assert.equal(await menu.getByRole('menuitem', { name: 'Models & routes' }).getAttribute('href'), '/ai/models');
    await page.keyboard.press('Escape');
    await focusIs(trigger(0));

    const poc = await row(0).getAttribute('data-poc');
    await page.evaluate(() => {
      window.open = url => { window.__openedInventoryPoc = url; };
      Object.defineProperty(navigator, 'clipboard', { value: undefined, configurable: true });
    });
    await row(0).focus();
    await page.keyboard.press('o');
    assert.equal(await page.evaluate(() => window.__openedInventoryPoc), poc);
    await page.keyboard.press('c');
    assert.equal(await page.locator('[data-inventory-dialog="copy"] input').inputValue(), poc);
    await page.keyboard.press('Escape');
    await focusIs(row(0));
    await Promise.all([page.waitForNavigation(), page.keyboard.press('b')]);
    assert.equal(submitted.at(-1).path, '/ai/contact-queue');
    assert.equal(submitted.at(-1).body.get('action'), 'add');
    assert.ok(submitted.at(-1).body.get('_token'));

    await menuByClick(0);
    await action('retest').click();
    await page.getByText('Wait for the result', { exact: false }).waitFor();
    await page.keyboard.press('Escape');
    await focusIs(trigger(0));
    assert.equal(submitted.length, 1);

    await menuByClick(0);
    await action('retest').click();
    await submitDialog('retest', `/findings/${id}/retest`);
    await menuByClick(0);
    await action('research').click();
    assert.equal((await submitDialog('research', '/ai/contact-queue')).get('action'), 'add_research');

    await menuByClick(0);
    await action('discard').click();
    await page.locator('[data-inventory-dialog="discard"] select').selectOption('duplicate');
    const discard = await submitDialog('discard', `/findings/${id}/assessment`);
    assert.equal(discard.get('assessment'), 'discarded');
    assert.equal(discard.get('discard_reason'), 'duplicate');

    await menuByClick(0);
    await action('note').click();
    const note = page.locator('[data-inventory-dialog="note"] textarea');
    await note.fill('Synthetic browser note');
    assert.equal((await submitDialog('note', `/findings/${id}/notes`)).get('notes'), 'Synthetic browser note');

    await menuByClick(0);
    await Promise.all([page.waitForURL('**/export'), action('export').click()]);
    assert.equal(await page.locator('[data-export-finding-count]').getAttribute('data-export-finding-count'), '1');
    assert.deepEqual(JSON.parse(submitted.at(-1).body.get('ids')), [id]);
    assert.ok(submitted.at(-1).body.get('_token'));

    await goto('?machine=confirmed');
    const confirmedRows = await page.locator('[data-inventory-row]').count();
    assert.ok(confirmedRows > 0);
    const machineSignals = await page.locator('[data-inventory-row] [data-status-stage="Maschine"] .inventory-status-signal > span').allTextContents();
    assert.equal(machineSignals.length, confirmedRows);
    assert.ok(machineSignals.every(label => label.trim() === 'Confirmed'));
    await page.getByRole('link', { name: 'Remove Machine filter' }).click();
    assert.equal(new URL(page.url()).searchParams.has('machine'), false);

    await page.setViewportSize({ width: 390, height: 844 });
    await menuByClick(0);
    const bounds = await menu.boundingBox();
    assert.ok(bounds.x >= 0 && bounds.x + bounds.width <= 390 && bounds.y + bounds.height <= 844);
    await page.keyboard.press('Escape');
    await focusIs(trigger(0));

    assert.deepEqual(external, []);
    assert.deepEqual(errors, []);
    console.log('PASS inventory filters, keyboard, mobile menu, CSRF forms and exact selection export');
  } finally {
    await browser.close();
  }
}

main().catch(error => { console.error(error); process.exitCode = 1; });
