'use strict';

// Run against a local Studio server using an isolated synthetic database.
const assert = require('node:assert/strict');
const fs = require('node:fs/promises');
const path = require('node:path');

const root = path.resolve(__dirname, '../..');
const baselines = path.join(__dirname, 'component-catalog.baselines');
const viewports = [
  { width: 1440, height: 900 }, { width: 768, height: 900 },
  { width: 390, height: 844 }, { width: 320, height: 844 },
];
const baselineWidths = [1440, 390];

async function assertContrast(locator, bounds = {}) {
  const { text, border, focus } = await locator.evaluate(node => {
    const ctx = document.createElement('canvas').getContext('2d', { willReadFrequently: true });
    const luminance = colors => {
      ctx.clearRect(0, 0, 1, 1);
      for (const color of colors) {
        ctx.fillStyle = color;
        ctx.fillRect(0, 0, 1, 1);
      }
      const rgb = ctx.getImageData(0, 0, 1, 1).data;
      return [0.2126, 0.7152, 0.0722].reduce((sum, weight, index) => {
        const value = rgb[index] / 255;
        return sum + weight * (value <= 0.04045 ? value / 12.92 : ((value + 0.055) / 1.055) ** 2.4);
      }, 0);
    };
    const ratio = (a, b) => (Math.max(a, b) + 0.05) / (Math.min(a, b) + 0.05);
    const adjacent = [];
    for (let ancestor = node.parentElement; ancestor; ancestor = ancestor.parentElement) {
      adjacent.unshift(getComputedStyle(ancestor).backgroundColor);
    }
    const style = getComputedStyle(node);
    const surface = [...adjacent, style.backgroundColor];
    const ringSurface = parseFloat(style.outlineOffset) < 0 ? surface : adjacent;
    const border = luminance([...surface, style.borderTopColor]);
    return {
      text: ratio(luminance([...surface, style.color]), luminance(surface)),
      border: Math.min(ratio(border, luminance(surface)), ratio(border, luminance(adjacent))),
      focus: ratio(luminance([...ringSurface, style.outlineColor]), luminance(ringSurface)),
    };
  });
  assert.ok(text >= 4.5, `Text contrast ${text.toFixed(2)} for ${locator}`);
  if (bounds.border) assert.ok(border >= 3, `Boundary contrast ${border.toFixed(2)} for ${locator}`);
  if (bounds.focus) assert.ok(focus >= 3, `Focus contrast ${focus.toFixed(2)} for ${locator}`);
}

async function main() {
  const args = process.argv.slice(2);
  const update = args.includes('--write-baseline');
  const [url, ...extra] = args.filter(arg => arg !== '--write-baseline');
  const base = new URL(url || process.env.LBB_DEMO_URL || 'http://127.0.0.1:18765');
  assert.ok(!extra.length && base.protocol === 'http:' && ['localhost', '127.0.0.1', '[::1]'].includes(base.hostname)
    && Number(base.port) >= 1024 && !base.username && !base.password && base.pathname === '/' && !base.search && !base.hash,
  'Use a local HTTP demo origin with an explicit non-privileged port.');
  const marker = await fetch(base.origin + '/__demo/fixtures', { redirect: 'error', signal: AbortSignal.timeout(5000) });
  assert.equal(marker.status, 200);
  assert.equal(marker.headers.get('x-librebugbounty-demo'), 'synthetic');

  const screenshots = process.env.LBB_DESIGN_SCREENSHOTS;
  const results = screenshots ?? path.join(root, 'var/component-catalog');
  if (screenshots) {
    assert.ok(path.isAbsolute(screenshots) && path.relative(root, screenshots).startsWith('..' + path.sep));
    await fs.mkdir(screenshots, { recursive: true });
  }
  const modules = process.env.PLAYWRIGHT_WORKER_NODE_MODULES || path.join(root, 'playwright-worker/node_modules');
  const { chromium } = require(path.resolve(modules, 'playwright'));
  const browser = await chromium.launch({ headless: true });
  const mismatches = [];
  try {
    if (update) await fs.mkdir(baselines, { recursive: true });
    for (const colorScheme of ['dark', 'light']) {
      for (const viewport of viewports) {
        const context = await browser.newContext({ viewport, colorScheme, deviceScaleFactor: 1,
          reducedMotion: 'reduce', locale: 'en-US', timezoneId: 'Europe/Berlin', serviceWorkers: 'block' });
        try {
          await context.route('**/*', route => {
            const request = route.request();
            return request.method() === 'GET' && new URL(request.url()).origin === base.origin
              ? route.continue() : route.abort();
          });
          const page = await context.newPage();
          page.setDefaultTimeout(8000);
          await page.clock.setFixedTime(new Date('2026-11-27T12:00:00Z'));
          const response = await page.goto(base.origin + '/dev/components');
          assert.equal(response.status(), 200);
          assert.equal(response.headers()['x-librebugbounty-demo'], 'synthetic');
          const catalog = page.locator('[data-component-catalog]');
          assert.equal(await catalog.getByRole('heading', { name: 'Component catalog' }).count(), 1);
          await page.evaluate(async () => {
            await document.fonts.ready;
          });
          const errorBadge = catalog.locator('.lbb-badge--err').first();
          const errorColor = await errorBadge.evaluate(node => getComputedStyle(node).color);
          assert.equal(await page.locator('html').getAttribute('data-theme'), 'system');
          await page.emulateMedia({ colorScheme: colorScheme === 'dark' ? 'light' : 'dark' });
          assert.notEqual(await errorBadge.evaluate(node => getComputedStyle(node).color), errorColor);
          await page.locator('html').evaluate((node, theme) => { node.dataset.theme = theme; }, colorScheme);
          assert.equal(await errorBadge.evaluate(node => getComputedStyle(node).color), errorColor);
          await assertContrast(errorBadge);
          await page.emulateMedia({ colorScheme });
          await page.locator('html').evaluate(node => { node.dataset.theme = 'system'; });
          const marker = catalog.getByRole('textbox', { name: 'Default marker' });
          await page.keyboard.press('Tab');
          await marker.focus();
          assert.equal(await marker.evaluate(element => element.matches(':focus-visible')), true);
          assert.equal(await page.evaluate(() => document.documentElement.scrollWidth), viewport.width);
          const icons = catalog.locator('[aria-labelledby="catalog-icons"] span[title]:has(> svg.lbb-icon)');
          assert.deepEqual(await icons.evaluateAll(nodes => nodes.map(node => node.title)), [
            'intake', 'download', 'calendar', 'review', 'send', 'activity', 'search', 'settings', 'keyboard',
            'info', 'chev-down', 'external', 'refresh', 'check-circle', 'alert', 'plus', 'x',
          ]);

          const name = `instrument-${colorScheme}-${viewport.width}.png`;
          if (baselineWidths.includes(viewport.width)) {
            const screenshot = await catalog.screenshot({ animations: 'disabled', caret: 'hide' });
            const file = path.join(baselines, name);
            if (update) {
              await fs.writeFile(file, screenshot);
            } else if (!(await fs.readFile(file)).equals(screenshot)) {
              await fs.mkdir(results, { recursive: true });
              await fs.writeFile(path.join(results, name), screenshot);
              mismatches.push(name);
            }
          }

          const footer = page.locator('footer .lbb-product-bar');
          const desktop = footer.locator('.studio-workspace-nav');
          const picker = footer.locator('[data-workspace-picker]');
          const mobile = viewport.width <= 860;
          const navigation = mobile ? picker.locator('nav') : desktop;
          const review = (mobile ? footer.locator(':scope > a') : desktop.locator('a'))
            .filter({ has: page.locator('[data-footer-count="review"]') });
          if (mobile) await picker.locator('summary').click();
          const destinations = mobile ? ['/inbox', '/findings', '/statistics', '/export'] : ['/review', '/inbox', '/findings', '/statistics'];
          assert.deepEqual(await navigation.locator('a').evaluateAll(nodes => nodes.map(node => node.getAttribute('href'))), destinations);
          for (const href of destinations) {
            const link = navigation.locator(`a[href="${href}"]`);
            assert.equal(await link.isVisible(), true);
            assert.equal(await link.locator('svg.lbb-icon').count(), 1);
          }
          assert.equal(await review.isVisible(), true);
          const intake = footer.locator('a[href="/#studio-url"]');
          assert.equal(await intake.isVisible(), true);
          assert.equal(await intake.locator('svg.lbb-icon').count(), 1);
          assert.equal(await footer.locator('a[href="/export"]:visible').count(), 1);
          await intake.click();
          await page.waitForURL(base.origin + '/#studio-url');
          await page.waitForFunction(() => document.activeElement?.id === 'studio-url');
          console.log(`PASS Instrument and product navigation at ${viewport.width}px in ${colorScheme}`);
        } finally {
          await context.close();
        }
      }
    }
  } finally {
    await browser.close();
  }
  assert.deepEqual(mismatches, [], `Catalog screenshots differ. Actual images are in ${results}.`);
  console.log(update ? 'Wrote four component catalog baselines.' : '4/4 component catalog screenshots match.');
}

main().catch(error => { console.error(error); process.exitCode = 1; });
