/* Isolated footer/modal contracts. No DB, real health probes or target browsing. */
const assert = require('node:assert/strict');
const http = require('node:http');
const fs = require('node:fs/promises');
const path = require('node:path');
const { spawnSync } = require('node:child_process');
const { chromium } = require('../../playwright-worker/node_modules/playwright');
const root = path.resolve(__dirname, '../..');
const output = process.env.STUDIO_BROWSER_OUTPUT || '/tmp/lbb-utilities-ui';
const render = spawnSync('php', ['-r', `
require 'vendor/autoload.php';
$locale='en';$i18n=new App\\Service\\UiTranslator($locale);$t=fn($key)=>$i18n->trans($key);
$escape=fn($v)=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$activeWorkspace='intake';
$pageTitle='Utilities fixture';
$pageContent='<main id="main" tabindex="-1"><label>Unsaved draft <input id="draft" value="preserve me"></label></main>';
require 'templates/studio/layout.php';
`], { cwd: root, encoding: 'utf8' });
assert.equal(render.status, 0, render.stderr);
let aboutCalls = 0, statusCalls = 0, fail = false, slow = false;
const server = http.createServer(async (req, res) => {
  const url = new URL(req.url, 'http://fixture.invalid');
  res.setHeader('Cache-Control', 'no-store');
  if (url.pathname === '/') { res.setHeader('Content-Type', 'text/html'); res.end(render.stdout); return; }
  if (['/about', '/status'].includes(url.pathname)) {
    const status = url.pathname === '/status'; if (status) statusCalls++; else aboutCalls++;
    if (slow) await new Promise(resolve => setTimeout(resolve, 300));
    if (fail) { res.writeHead(503); res.end(); return; }
    res.setHeader('Content-Type', 'text/html');
    if (!url.search) { res.end('<h1>Direct fallback page</h1>'); return; }
    res.end('<section data-utility-content data-utility-title="' + (status ? 'System status' : 'About LibreBugBounty') + '" data-utility-warning="true"><h3>' + (status ? 'Worker summary' : 'Moneta release') + '</h3>' + (status ? '<details><summary>Technical details</summary>Local worker details</details><a href="/status">Refresh status</a>' : '<a href="/docs/changelog">Changelog</a>') + '</section>'); return;
  }
  if (/^\/(css|js)\/[a-z0-9.-]+$/.test(url.pathname)) {
    try { res.setHeader('Content-Type', url.pathname.endsWith('.js') ? 'text/javascript' : 'text/css'); res.end(await fs.readFile(root + '/public' + url.pathname)); return; } catch (_) {}
  }
  res.writeHead(404); res.end();
});
(async () => {
  await fs.mkdir(output, { recursive: true });
  await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
  const origin = 'http://127.0.0.1:' + server.address().port;
  const browser = await chromium.launch({ headless: true });
  try {
    const page = await browser.newPage({ viewport: { width: 1440, height: 1000 } });
    const errors = []; page.on('pageerror', error => errors.push(error.message));
    await page.route('**/*', route => { assert.ok(route.request().url().startsWith(origin)); return route.continue(); });
    await page.goto(origin);
    const dialog = page.locator('.studio-utility-dialog');
    const openDialog = page.locator('.studio-utility-dialog[open]');
    const content = openDialog.locator('[data-utility-content]');
    const settings = page.locator('.lbb-utility-tools a[href="/settings"]');
    const about = page.locator('.lbb-utility-tools [data-utility-open="about"]');
    const services = page.locator('.lbb-header-actions [data-utility-open="status"]');
    assert.equal(aboutCalls, 0); assert.equal(statusCalls, 0);
    assert.equal(await page.locator('[data-shortcut-help]').count(), 1);
    assert.equal(await page.locator('[data-shortcut-help]').isVisible(), true);
    await about.click();
    await content.waitFor();
    assert.equal(aboutCalls, 1); assert.equal(statusCalls, 0);
    assert.equal(await page.locator('#draft').inputValue(), 'preserve me');
    assert.equal(await dialog.evaluate(d => d.open && d.matches(':modal')), true);
    await page.keyboard.press('Escape');
    assert.equal(await dialog.evaluate(d => d.open), false);
    assert.equal(await about.evaluate(n => n === document.activeElement), true);
    await services.click();
    await content.waitFor();
    assert.equal(statusCalls, 1);
    assert.equal(await services.locator('[data-utility-warning-dot]').isVisible(), true);
    await content.locator('a[href="/status"]').click();
    await content.waitFor();
    assert.equal(statusCalls, 2);
    assert.equal(await openDialog.evaluate(d => d.contains(document.activeElement)), true, 'Refresh keeps focus inside modal');
    await page.evaluate(() => { window.leakedUtilityKeys = 0; document.addEventListener('keydown', () => window.leakedUtilityKeys++); });
    await page.keyboard.press('ArrowRight');
    assert.equal(await page.evaluate(() => window.leakedUtilityKeys), 0, 'No workspace shortcut key escapes the modal');

    await content.locator('details summary').click();
    await page.screenshot({ path: output + '/status-desktop.png' });
    await page.keyboard.press('Escape');
    fail = true;
    await about.click();
    await openDialog.locator('.studio-utility-dialog-body').getByText('Could not load').waitFor();
    const fallbackLink = openDialog.locator('.studio-utility-dialog-footer a');
    assert.equal(await fallbackLink.getAttribute('href'), '/about');
    await page.keyboard.press('Escape'); fail = false; slow = true;
    await about.click(); await page.keyboard.press('Escape');
    await page.waitForTimeout(400);
    assert.equal(await dialog.locator('[data-utility-content]').count(), 0);
    slow = false;
    for (const width of [390, 760, 1440]) {
      await page.setViewportSize({ width, height: 900 });
      const [settingsBox, aboutBox, servicesBox] = await Promise.all([
        settings.boundingBox(), about.boundingBox(), services.boundingBox(),
      ]);
      const iconSize = width <= 700 ? 44 : 38;
      for (const [label, box, minimum] of [
        ['Settings', settingsBox, iconSize], ['About', aboutBox, iconSize], ['Services', servicesBox, 44],
      ]) {
        assert.ok(box && box.width >= minimum && box.height >= minimum, `${label} meets its minimum control size at ${width}px`);
        assert.ok(box.x >= 0 && box.x + box.width <= width, `${label} is inside the viewport at ${width}px`);
      }
      assert.ok(settingsBox.x + settingsBox.width <= aboutBox.x, 'Settings and About remain separate');
      await about.click();
      await content.waitFor();
      if (width === 390) assert.equal(Math.round((await openDialog.boundingBox()).width), width);
      await page.screenshot({ path: output + '/about-' + width + '.png' });
      await page.keyboard.press('Escape');
    }
    await services.click();
    await content.waitFor();
    await fallbackLink.click();
    await page.waitForURL(origin + '/status');
    assert.ok((await page.textContent('h1')).includes('Direct fallback'));
    const nojs = await browser.newContext({ javaScriptEnabled: false });
    const fallback = await nojs.newPage(); await fallback.goto(origin);
    await fallback.locator('[data-utility-open="about"]').click(); await fallback.waitForURL(origin + '/about');
    assert.ok((await fallback.textContent('h1')).includes('Direct fallback'));
    await nojs.close();
    assert.deepEqual(errors, []);
    console.log('PASS header controls; lazy probes; modal focus/Escape; refresh; warning; failure/fallback; cancellation; responsive; no-JS; unchanged draft');
    console.log('Screenshots:', output);
  } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; }).finally(() => server.close());
