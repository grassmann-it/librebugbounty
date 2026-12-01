const assert = require('node:assert/strict');
const { mkdir } = require('node:fs/promises');
const { join } = require('node:path');
const { chromium } = require('/var/www/html/playwright-worker/node_modules/playwright');

async function main() {
  const [, , base, output, phase] = process.argv;
  assert.ok(base && output && ['before', 'after'].includes(phase),
    'Usage: findings-shot.cjs BASE_URL OUTPUT_DIRECTORY before|after');
  const url = new URL(base);
  assert.ok(url.protocol === 'http:' && ['web', 'localhost', '127.0.0.1'].includes(url.hostname));
  const { origin } = url;
  const fixtures = [
    { width: 1440, height: 900, colorScheme: 'light' },
    { width: 1440, height: 900, colorScheme: 'dark' },
  ];
  if (phase === 'after') fixtures.push({ width: 390, height: 844, colorScheme: 'light' });

  await mkdir(output, { recursive: true });
  const browser = await chromium.launch();
  try {
    for (const { width, height, colorScheme } of fixtures) {
      const page = await browser.newPage({ viewport: { width, height }, colorScheme, serviceWorkers: 'block' });
      try {
        const marker = await page.request.get(new URL('/__demo/fixtures', origin).href, { maxRedirects: 0 });
        assert.equal(marker.headers()['x-librebugbounty-demo'], 'synthetic');
        await page.route('**/*', route => new URL(route.request().url()).origin === origin
          ? route.continue() : route.abort());
        const response = await page.goto(new URL('/findings', origin).href);
        assert.equal(response.status(), 200);
        assert.equal(response.headers()['x-librebugbounty-demo'], 'synthetic');
        // The demo uses the Studio's default System theme, resolved via browser media preference.
        assert.equal(await page.locator('html').getAttribute('data-theme'), 'system');

        const findings = page.locator('.inventory-cribrum-findings');
        let multiFindingRow;
        for (const details of await findings.all()) {
          if (await details.locator('[data-cribrum-code]').count() > 1) {
            multiFindingRow = details;
            break;
          }
        }
        assert.ok(multiFindingRow, 'Expected a demo row with multiple Cribrum findings');
        const preview = multiFindingRow.locator('..').locator('.inventory-cribrum-chip .inventory-cribrum-proof');
        if (phase === 'after') assert.ok(await preview.isVisible());
        await multiFindingRow.locator('summary').click();
        assert.equal(await page.locator('.inventory-cribrum-findings[open]').count(), 1);
        await page.mouse.move(0, 0);
        await page.evaluate(() => document.fonts.ready);
        assert.equal(await page.evaluate(() => document.documentElement.scrollWidth), width);
        const main = page.locator('.studio-list-main');
        assert.ok(await main.evaluate(node => node.scrollWidth <= node.clientWidth));
        const file = join(output, `${phase}-${colorScheme}-${width}.png`);
        await page.screenshot({ path: file, animations: 'disabled' });
        console.log(file);

        if (phase === 'after') {
          const evidence = multiFindingRow.locator('.cribrum-proof-link');
          assert.equal(await evidence.first().getAttribute('href'), await preview.getAttribute('href'));
          for (const link of await evidence.all()) {
            assert.ok(await link.isVisible());
            assert.match(await link.getAttribute('href'), /^\/findings\/[^?]+\?return_to=.*#cribrum-/);
          }
          const review = page.locator('.inventory-review-action').first();
          assert.match(await review.getAttribute('href'), /^\/review\?card=/);
          await review.focus();
          assert.equal(await review.evaluate(node => getComputedStyle(node).opacity), '1');

          const compact = page.locator('.studio-list-density a[href*="density=compact"]');
          await compact.click();
          assert.equal(await main.getAttribute('data-density'), 'compact');
          assert.equal(await page.locator('.studio-inventory-table tbody tr').first().locator('td[data-status-stage]').count(), 4);
          assert.ok(await main.evaluate(node => node.scrollWidth <= node.clientWidth));
        }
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
