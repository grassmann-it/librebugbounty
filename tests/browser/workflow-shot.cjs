'use strict';

// Run inside the DDEV Playwright container against the isolated demo server.
const assert = require('node:assert/strict');
const { mkdir } = require('node:fs/promises');
const { join, resolve } = require('node:path');

const viewports = [
  { width: 1440, height: 900, colorScheme: 'light' },
  { width: 1440, height: 900, colorScheme: 'dark' },
  { width: 390, height: 844, colorScheme: 'light' },
];

async function main() {
  const [, , base, output, phase] = process.argv;
  assert.ok(base && output && ['before', 'after'].includes(phase),
    'Usage: workflow-shot.cjs BASE_URL OUTPUT_DIRECTORY before|after');
  const url = new URL(base);
  assert.ok(url.protocol === 'http:' && ['web', 'localhost', '127.0.0.1'].includes(url.hostname)
    && Number(url.port) >= 1024 && !url.username && !url.password);
  const { origin } = url;
  const marker = await fetch(new URL('/__demo/fixtures', origin), {
    redirect: 'error', signal: AbortSignal.timeout(5000),
  });
  assert.equal(marker.status, 200);
  assert.equal(marker.headers.get('x-librebugbounty-demo'), 'synthetic');

  const modules = process.env.PLAYWRIGHT_WORKER_NODE_MODULES || '/var/www/html/playwright-worker/node_modules';
  const { chromium } = require(resolve(modules, 'playwright'));
  await mkdir(output, { recursive: true });
  const browser = await chromium.launch();
  try {
    for (const { width, height, colorScheme } of viewports) {
      const page = await browser.newPage({
        viewport: { width, height }, colorScheme, deviceScaleFactor: 1,
        locale: 'de-DE', timezoneId: 'Europe/Berlin', serviceWorkers: 'block',
      });
      try {
        await page.context().addCookies([{ url: origin, name: 'lbb_locale', value: 'de' }]);
        await page.route('**/*', route => {
          const request = route.request();
          return request.method() === 'GET' && new URL(request.url()).origin === origin
            ? route.continue() : route.abort();
        });
        const response = await page.goto(new URL('/ai/workflow', origin).href, { waitUntil: 'load' });
        assert.equal(response.status(), 200);
        assert.equal(response.headers()['x-librebugbounty-demo'], 'synthetic');
        assert.equal(await page.locator('html').getAttribute('data-theme'), 'system');
        const counts = await page.locator('[data-stage-count]').allTextContents();
        assert.equal(counts.length, 6);
        assert.ok(counts.every(count => Number(count) > 0), 'Expected synthetic runs in all segments');
        assert.ok(await page.locator('[data-workflow-row]').count());
        await page.evaluate(() => document.fonts.ready);
        if (phase === 'after') {
          assert.equal(await page.evaluate(() => document.documentElement.scrollWidth), width);
          const scroll = page.locator('.workflow-scroll');
          assert.ok(await scroll.evaluate(node => node.scrollWidth <= node.clientWidth));
        }
        const file = join(output, `${phase}-${colorScheme}-${width}.png`);
        await page.screenshot({ path: file, animations: 'disabled', caret: 'hide' });
        console.log(file, counts.join('/'));
      } finally {
        await page.close();
      }
    }
  } finally {
    await browser.close();
  }
}

main().catch(error => {
  console.error(error);
  process.exitCode = 1;
});
