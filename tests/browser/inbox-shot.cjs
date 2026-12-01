'use strict';

// Run inside the DDEV Playwright container against the isolated demo server.
const assert = require('node:assert/strict');
const { mkdir } = require('node:fs/promises');
const { join, resolve } = require('node:path');

const workbasket = '/findings?view=workbasket';
const inbox = '/inbox';
const followUp = '/ai/gmail-follow-up';
const shots = {
  before: [
    ['before-workbasket-light-1440', workbasket],
    ['before-followup-light-1440', followUp],
  ],
  after: [
    ['after-light-1440', inbox],
    ['after-dark-1440', inbox, 1440, 'dark'],
    ['after-light-390', inbox, 390],
    ['after-workbasket-light-1440', workbasket],
  ],
};

async function verifyInbox(page, width) {
  const counts = await page.locator('[data-inbox-count]').allTextContents();
  assert.equal(counts.length, 4);
  assert.ok(counts.every(count => Number(count) > 0), 'Expected synthetic entries in all four groups');
  assert.equal(await page.locator('[data-inbox-row]').count(), counts.reduce((sum, count) => sum + Number(count), 0));
  assert.equal(await page.locator('[data-inbox-row] a').count(), await page.locator('[data-inbox-row]').count());
  assert.equal(await page.evaluate(() => document.documentElement.scrollWidth), width);
  assert.ok(await page.locator('main').evaluate(node => node.scrollWidth <= node.clientWidth));

  if (width === 390) {
    const menu = page.locator('[data-workspace-picker]');
    assert.ok(await menu.locator('summary').isVisible());
    await menu.locator('summary').click();
    assert.deepEqual(await menu.locator('nav a').evaluateAll(links => links.slice(0, 4).map(link => link.pathname)),
      ['/review', inbox, '/findings', '/ai/workflow']);
    const bounds = await menu.locator('nav').boundingBox();
    assert.ok(bounds && bounds.x >= 0 && bounds.x + bounds.width <= width);
    await menu.locator('summary').click();
  }
}

async function verifyNavigation(page, origin) {
  const tabs = page.locator('[data-workspace-tabs="inbox"] a');
  assert.deepEqual(await tabs.evaluateAll(links => links.map(link => link.pathname + link.search)),
    [inbox, workbasket, followUp]);
  await page.locator('.work-inbox-metric[data-urgency="upcoming"]').click();
  await page.locator('[name="source"]').selectOption('gmail');
  await page.locator('.work-inbox-filter button').click();
  const filtered = new URL(page.url()).pathname + new URL(page.url()).search;
  assert.equal(filtered, inbox + '?group=upcoming&source=gmail');
  assert.equal(await page.locator('.work-inbox-source').innerText(), 'Gmail');
  await page.locator('[data-inbox-row] a').click();
  assert.equal(new URL(page.url()).hash, '#gmail-tracking');
  assert.equal(await page.locator('#gmail-tracking').count(), 1);
  const back = page.locator('.studio-detail-back');
  assert.equal(await back.getAttribute('href'), filtered);
  assert.match(await back.innerText(), /Zum Eingang/);
  await back.click();
  assert.equal(page.url(), origin + filtered);

  for (const path of [workbasket, followUp]) {
    const response = await page.goto(origin + path);
    assert.equal(response.status(), 200);
    assert.equal(await page.getByRole('link', { name: 'Alles im Eingang ansehen' }).getAttribute('href'), inbox);
  }
  await page.goto(origin + '/');
  assert.equal(await page.locator('[data-workspace-tabs="intake"] [aria-current]').innerText(), 'URLs erfassen');
}

async function main() {
  const [, , base, output, phase] = process.argv;
  assert.ok(base && output && Object.hasOwn(shots, phase),
    'Usage: inbox-shot.cjs BASE_URL OUTPUT_DIRECTORY before|after');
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
    for (const [name, path, width = 1440, colorScheme = 'light'] of shots[phase]) {
      const page = await browser.newPage({
        viewport: { width, height: width === 390 ? 844 : 900 }, colorScheme, deviceScaleFactor: 1,
        locale: 'de-DE', timezoneId: 'Europe/Berlin', serviceWorkers: 'block',
      });
      try {
        await page.context().addCookies([{ url: origin, name: 'lbb_locale', value: 'de' }]);
        await page.route('**/*', route => {
          const request = route.request();
          return request.method() === 'GET' && new URL(request.url()).origin === origin
            ? route.continue() : route.abort();
        });
        const response = await page.goto(new URL(path, origin).href, { waitUntil: 'load' });
        assert.equal(response.status(), 200);
        assert.equal(response.headers()['x-librebugbounty-demo'], 'synthetic');
        await page.evaluate(() => document.fonts.ready);
        if (phase === 'after' && path === inbox) await verifyInbox(page, width);
        if (phase === 'after' && path === workbasket) {
          const rows = page.locator('.studio-list-workbasket [data-finding-id]');
          assert.ok(await rows.count());
          for (const row of await rows.all()) {
            const open = row.locator('.studio-finding-open');
            assert.match(await open.getAttribute('aria-label'), /Fall .+ öffnen/);
            const target = await open.getAttribute('href');
            const links = await row.locator('a').evaluateAll(items => items.map(link => link.getAttribute('href')));
            assert.equal(links.filter(href => href === target).length, 1);
          }
        }
        const file = join(output, name + '.png');
        await page.screenshot({ path: file, animations: 'disabled', caret: 'hide' });
        console.log(file);
        if (name === 'after-light-1440') await verifyNavigation(page, origin);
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
