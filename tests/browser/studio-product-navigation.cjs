/* Run with tests/Support/studio_browser_router.php and its isolated SQLite fixture. */
'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs/promises');
const { chromium } = require('../../playwright-worker/node_modules/playwright');

const base = new URL(process.env.STUDIO_BROWSER_BASE);
const output = process.env.STUDIO_BROWSER_OUTPUT;
assert.ok(['web', '127.0.0.1', 'localhost'].includes(base.hostname));
assert.ok(output);

(async () => {
  await fs.mkdir(output, { recursive: true });
  const browser = await chromium.launch({ headless: true });
  try {
    for (const width of [1440, 390]) {
      const context = await browser.newContext({ viewport: { width, height: 844 }, hasTouch: width === 390 });
      const errors = [];
      await context.route('**/*', async route => {
        if (new URL(route.request().url()).origin !== base.origin) {
          errors.push('Unexpected origin: ' + route.request().url());
          await route.abort();
          return;
        }
        await route.continue();
      });
      const seed = await context.request.post(new URL('/__studio_acceptance_health', base).href, {
        form: { scenario: 'gateway-down' },
      });
      assert.equal(seed.status(), 200);
      const page = await context.newPage();
      page.on('pageerror', error => errors.push(error.message));
      const bar = page.locator('.lbb-product-bar');
      const group = bar.locator('nav');
      const tabs = page.locator('[data-workspace-tabs]');
      const open = async path => assert.equal((await page.goto(new URL(path, base).href)).status(), 200, path);
      const active = async (action, section) => {
        assert.equal(await group.locator('[aria-current]').getAttribute('data-shortcut-action'), action);
        assert.equal(await tabs.locator('[aria-current]').getAttribute('href'), section);
      };
      const checkBar = async () => {
        await page.waitForLoadState();
        const bounds = await bar.boundingBox();
        assert.equal(bounds.y + bounds.height, 844, page.url());
        assert.ok(bounds.height <= 48, 'Product bar fits in 48 pixels');
        assert.equal(bounds.width, width);
        assert.equal(await bar.evaluate(node => node.scrollWidth), width);
        const links = await group.locator('a').evaluateAll(nodes => nodes.map(node => {
          const { top, bottom, left, right } = node.getBoundingClientRect();
          return { top, bottom, left, right };
        }));
        assert.equal(links.length, 3);
        for (const link of links) {
          assert.equal(link.top, links[0].top);
          assert.equal(link.bottom, links[0].bottom);
          assert.ok(link.left >= 0 && link.right <= width);
        }
      };

      await open('/');
      await active('nav.intake', '/');
      assert.deepEqual((await group.locator('a').allTextContents()).map(text => text.trim().split(/\s+/)[0]),
        ['Erfassen', 'Prüfen', 'Status']);
      await checkBar();
      await page.locator('#studio-url').blur();
      await page.keyboard.press('Alt+Shift+Digit2');
      await page.waitForURL(url => url.pathname === '/review');
      await page.locator('[data-review-enhanced]').waitFor();
      assert.equal(await group.locator('[aria-current]').getAttribute('data-shortcut-action'), 'nav.review');
      await checkBar();
      await page.locator('[data-review-density-toggle]').click();
      assert.equal(await group.isVisible(), false);
      assert.equal(await tabs.isVisible(), false);
      await page.keyboard.press('f');
      await checkBar();
      await tabs.locator('a[href="/findings?view=workbasket"]').click();
      assert.equal(new URL(page.url()).searchParams.get('view'), 'workbasket');
      assert.match(await tabs.locator('[aria-current]').getAttribute('href'), /view=workbasket/);
      const exportLink = page.locator('a[data-shortcut-action="nav.export"]');
      assert.match(await exportLink.getAttribute('href'), /^\/export\?.*view=workbasket/);
      assert.equal(await group.locator('a[href^="/export"]').count(), 0);
      await checkBar();

      await group.getByRole('link', { name: /^Status/ }).click();
      await active('nav.status', '/status');
      const warning = bar.locator('[data-utility-warning-dot]');
      assert.equal(await warning.isVisible(), true);
      await tabs.getByRole('link', { name: 'Statistik', exact: true }).click();
      await active('nav.status', '/statistics');
      await checkBar();
      assert.equal(await warning.isVisible(), true, 'Last warning follows the product bar between pages');
      const status = bar.locator('[data-utility-open=status]');
      await status.focus();
      await page.keyboard.press('Enter');
      await page.locator('dialog [data-utility-content=status]').waitFor();
      await page.keyboard.press('Escape');
      assert.equal(await status.evaluate(node => node === document.activeElement), true);
      await checkBar();
      assert.equal(await page.locator('html').evaluate(node => node.scrollWidth), width);
      await page.screenshot({ path: `${output}/product-navigation-${width}.png` });
      if (width === 390) {
        const scrollTop = await page.locator('main').evaluate(main => {
          main.scrollTop = main.scrollHeight;
          return main.scrollTop;
        });
        assert.ok(scrollTop > 0);
        await checkBar();
      }

      await page.locator('[data-language=en]').click();
      await page.waitForURL(url => url.pathname === '/statistics');
      await page.locator('html[lang="en"]').waitFor();
      assert.match(await group.innerText(), /Add.*Review.*Status/s);
      assert.deepEqual(errors, []);
      await context.close();
      console.log(`PASS product bar, addressable tabs, keyboard, status snapshot and language return at ${width}px`);
    }

    const context = await browser.newContext({ javaScriptEnabled: false, viewport: { width: 390, height: 844 } });
    await context.route('**/*', route => new URL(route.request().url()).origin === base.origin ? route.continue() : route.abort());
    const page = await context.newPage();
    await page.goto(base.href);
    await page.locator('[data-utility-open=status]').click();
    await page.waitForLoadState();
    assert.equal(new URL(page.url()).pathname, '/status');
    assert.equal(await page.locator('[data-utility-warning-dot]').isVisible(), true);
    await context.close();
    console.log('PASS status warning and GET fallback without JavaScript');
  } finally {
    await browser.close();
  }
})().catch(error => { console.error(error); process.exitCode = 1; });
