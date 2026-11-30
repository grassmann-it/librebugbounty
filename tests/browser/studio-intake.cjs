/*
 * Repeatable, isolated Studio acceptance (DDEV web + existing Playwright sidecar):
 *   ddev exec env STUDIO_BROWSER_ROOT=/tmp/librebugbounty-studio-check php tests/Support/studio_browser_router.php init
 *   ddev exec env STUDIO_BROWSER_ROOT=/tmp/librebugbounty-studio-check php -S 0.0.0.0:8088 -t public tests/Support/studio_browser_router.php
 * In a second terminal:
 *   docker exec --user "$(id -u):$(id -g)" ddev-librebugbounty-playwright node /var/www/html/tests/browser/studio-intake.cjs
 * Stop the temporary server and remove its /tmp root after the run. No worker runs
 * against this database. All browser requests outside the isolated origin abort.
 */
'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs/promises');
const path = require('node:path');
const { chromium } = require('../../playwright-worker/node_modules/playwright');
const base = process.env.STUDIO_BROWSER_BASE || 'http://web:8088';
const origin = new URL(base).origin;
const output = process.env.STUDIO_BROWSER_OUTPUT || path.resolve(__dirname, '../../var/studio-acceptance');

async function main() {
  await fs.mkdir(output, { recursive: true });
  const browser = await chromium.launch({ headless: true, ignoreDefaultArgs: ['--disable-back-forward-cache'] });
  const context = await browser.newContext({ viewport: { width: 960, height: 900 }, reducedMotion: 'reduce' });
  await context.addInitScript(() => {
    window.__studioPageShows = [];
    window.addEventListener('pageshow', (event) => window.__studioPageShows.push(event.persisted));
  });
  const errors = [];
  const blockedExternal = [];
  const posts = [];
  const checks = [];
  const timings = [];
  context.on('page', (page) => {
    page.on('pageerror', (error) => errors.push(error.message));
    page.on('request', (request) => {
      if (request.method() === 'POST' && new URL(request.url()).pathname === '/api/findings') posts.push(request.url());
    });
  });
  await context.route('**/*', async (route) => {
    if (new URL(route.request().url()).origin !== origin) {
      blockedExternal.push(route.request().url());
      return route.abort();
    }
    return route.continue();
  });
  const page = await context.newPage();
  const url = page.locator('#intake-form [name="url"]');
  const payload = page.locator('#intake-form [name="payload"]');
  const notes = page.locator('#intake-form [name="annotate"]');
  const rows = page.locator('#intake-history-list [data-intake-entry]');
  const submit = page.locator('#intake-form button[type="submit"]');

  const counts = async () => {
    const result = await (await context.request.get(base + '/__studio_acceptance_counts')).json();
    assert.equal(result.isolated, true, 'Only the isolated acceptance router may be used');
    return result.counts;
  };
  const mark = (message) => { checks.push(message); console.log('PASS ' + message); };
  const expectHistoryCount = async (target, count) => {
    await target.waitForFunction((count) => document.querySelector('[data-intake-count]')?.textContent.trim() === String(count), count);
    assert.equal(await target.locator('[data-intake-count]').isVisible(), count > 0);
    assert.equal(await target.locator('#intake-history-list [data-intake-entry]').count(), count);
    assert.equal(await target.locator('[data-intake-local-pending], [data-intake-local-list]').count(), 0, 'History must have no second local-review region');
  };
  const idle = () => page.locator('[data-save-state="waiting"], [data-save-state="sending"]').first().waitFor({ state: 'detached' });
  const submitDuplicate = async (value) => {
    const before = posts.length;
    await url.fill(value);
    await url.press('Enter');
    assert.equal(await url.inputValue(), value);
    assert.match(await page.locator('#intake-notice').innerText(), /bereits/);
    await page.getByRole('button', { name: 'Trotzdem senden', exact: true }).waitFor();
    assert.equal(posts.length, before);
  };
  const submitUrl = async (value, expectedStatus = 201) => {
    await url.fill(value);
    const start = Date.now();
    const response = page.waitForResponse((response) => response.request().method() === 'POST' && new URL(response.url()).pathname === '/api/findings');
    await url.press('Enter');
    assert.equal((await response).status(), expectedStatus);
    await idle();
    return Date.now() - start;
  };
  const expandDetails = async () => {
    await page.evaluate(() => {
      for (const node of document.querySelectorAll('#intake-form details')) node.open = true;
    });
  };
  const draftValues = () => page.evaluate(() => {
    const form = document.querySelector('#intake-form');
    return { url: form.elements.url.value, payload: form.elements.payload.value, notes: form.elements.annotate.value };
  });
  const layout = async (width, height, screenshot = false) => {
    await page.setViewportSize({ width, height });
    await page.evaluate(() => {
      for (const node of document.querySelectorAll('#intake-form details')) node.open = false;
      window.scrollTo(0, 0);
    });
    const geometry = await page.evaluate(() => {
      const rect = (node) => {
        const r = node.getBoundingClientRect();
        return { x: r.x, y: r.y, right: r.right, bottom: r.bottom, width: r.width, height: r.height };
      };
      return {
        width: innerWidth, height: innerHeight,
        documentWidth: document.documentElement.scrollWidth,
        input: rect(document.querySelector('#intake-form [name="url"]')),
        button: rect(document.querySelector('#intake-form button[type="submit"]')),
        list: rect(document.querySelector('#intake-history-list')),
        rows: [...document.querySelectorAll('#intake-history-list [data-intake-entry]')].map(rect),
      };
    });
    assert.ok(geometry.documentWidth <= width, `${width}: document overflows horizontally`);
    assert.ok(geometry.input.y >= 0 && geometry.input.bottom <= height, `${width}: URL input outside initial viewport`);
    assert.ok(geometry.button.y >= 0 && geometry.button.bottom <= height, `${width}: submit outside initial viewport`);
    assert.ok(geometry.input.x >= 0 && geometry.input.right <= width, `${width}: URL input extends to ${geometry.input.right}`);
    assert.ok(geometry.button.x >= 0 && geometry.button.right <= width, `${width}: submit extends to ${geometry.button.right}`);
    if (width >= 640) {
      assert.ok(geometry.rows.length >= 3, `${width}: expected populated history`);
      for (const row of geometry.rows) {
        assert.ok(row.x >= 0 && row.right <= width, `${width}: row extends from ${row.x} to ${row.right}`);
      }
      assert.ok(geometry.rows[0].y >= geometry.list.y && geometry.rows[0].bottom <= Math.min(geometry.list.bottom, height), `${width}: newest row is not visible`);
      const table = page.locator('.intake-table');
      const focusables = table.locator('tbody :is(a[href], summary, button):visible');
      assert.ok(await focusables.count() >= geometry.rows.length, `${width}: each history row needs a visible keyboard action`);
      await table.focus();
      await page.keyboard.press('End');
      await rows.last().locator('summary').waitFor({ state: 'visible' });
      await table.focus();
      for (const action of await focusables.all()) {
        await page.keyboard.press('Tab');
        assert.equal(await action.evaluate(node => document.activeElement === node), true, `${width}: skipped a history action`);
      }
      await page.evaluate(() => window.scrollTo(0, 0));
    }
    if (screenshot) await page.screenshot({ path: path.join(output, `studio-${width}x${height}.png`), fullPage: true });
    mark(`${width}×${height}: input/action visible, no horizontal overflow${width >= 640 ? ', history rows accessible' : ''}`);
    return geometry;
  };

  try {
    assert.deepEqual(await counts(), { finding: 0, screenshot_job: 0, retest_run: 0, evidence: 0, queued: 0 });
    const result = await page.goto(base + '/');
    assert.equal(result.status(), 200, 'The canonical intake must exist at /');
    await url.waitFor();
    await page.waitForFunction(() => document.activeElement === document.querySelector('#intake-form [name="url"]'));
    await expectHistoryCount(page, 0);
    mark('The canonical intake exists at / and URL has initial keyboard focus');

    const migrationPage = await context.newPage();
    await migrationPage.route('**/api/findings/status?*', (route) => route.abort('failed'));
    await migrationPage.route('**/api/intake/activity?*', (route) => route.fulfill({
      status: 503, contentType: 'application/json', body: JSON.stringify({ error: 'Acceptance: activity unavailable' }),
    }));
    await migrationPage.addInitScript(() => {
      const findingId = '00000000-0000-4000-8000-000000000777';
      sessionStorage.setItem('librebugbounty.intake.v1', JSON.stringify({
        version: 1,
        draft: { url: 'http://127.0.0.1/old-draft', payload: 'ORIGINAL-PAYLOAD', notes: 'Original note' },
        entries: [
          {
            localId: 'old-english-error', url: 'http://127.0.0.1/failed', notes: 'Keep this note', payload: 'KEEP-ME',
            saveState: 'failed', error: 'The form has expired or is invalid. Reload the page.',
          },
          {
            localId: 'old-english-status', url: 'http://127.0.0.1/status', notes: '', payload: '',
            saveState: 'confirmed', findingId, outcome: 'stored',
            status: {
              id: findingId, url: 'http://127.0.0.1/status', discarded: false,
              assessment: { value: null, reason: null, assessedAt: '' },
              observation: {
                id: '00000000-0000-4000-8000-000000000778', result: 'inconclusive', mode: 'browser',
                observedAt: '2026-10-01T08:00:00+02:00', label: 'Inconclusive (inconclusive)',
              },
              screenshot: { state: 'failed', label: 'Screenshot failed', error: 'No image was stored for this screenshot job.' },
              contactedAt: '',
            },
          },
        ],
      }));
    });
    await migrationPage.goto(base + '/');
    await migrationPage.locator('[data-intake-activity-notice]').filter({ hasText: /\S/ }).waitFor();
    await expectHistoryCount(migrationPage, 1);
    assert.equal(await migrationPage.locator('#intake-history-list [data-save-state="confirmed"]').count(), 0, 'An offline fallback must not reintroduce confirmed legacy history');
    await migrationPage.unroute('**/api/intake/activity?*');
    await migrationPage.evaluate(() => window.dispatchEvent(new Event('focus')));
    await migrationPage.waitForFunction(() => document.querySelector('[data-intake-history-filter]')?.hidden === false);
    await expectHistoryCount(migrationPage, 1);
    await migrationPage.locator('#intake-history-list summary').click();
    const migrationText = await migrationPage.locator('[data-intake]').innerText();
    for (const expected of ['Die Eingabe wurde nicht gespeichert.', 'http://127.0.0.1/failed']) {
      assert.ok(migrationText.includes(expected), `Migrated German history must contain: ${expected}`);
    }
    for (const stale of ['The form has expired', 'Screenshot failed', 'No image was stored for this screenshot job.', 'http://127.0.0.1/status']) {
      assert.ok(!migrationText.includes(stale), `Migrated German history must not retain: ${stale}`);
    }
    assert.deepEqual(await migrationPage.evaluate(() => {
      const form = document.querySelector('#intake-form');
      return { url: form.elements.url.value, payload: form.elements.payload.value, notes: form.elements.annotate.value };
    }), { url: 'http://127.0.0.1/old-draft', payload: 'ORIGINAL-PAYLOAD', notes: 'Original note' });
    const migrated = await migrationPage.evaluate(() => {
      window.dispatchEvent(new PageTransitionEvent('pagehide'));
      return JSON.parse(sessionStorage.getItem('librebugbounty.intake.v1'));
    });
    assert.equal(migrated.entries[0].errorKey, 'Die Eingabe wurde nicht gespeichert. Bitte prüfen oder die Seite neu laden.');
    assert.equal(migrated.entries[1].status.observation.labelKey, 'Uneindeutig (inconclusive)');
    assert.equal(migrated.entries[1].status.screenshot.labelKey, 'Screenshot fehlgeschlagen');
    assert.equal(migrated.entries[1].status.screenshot.errorKey, 'Für diesen Screenshot-Auftrag wurde kein Bild gespeichert.');
    await migrationPage.close();
    await page.bringToFront();
    mark('Legacy failure is recoverable in the only history list; confirmed legacy history stays out of the current session while translated storage and draft remain intact');

    const urls = Array.from({ length: 5 }, (_, index) => `http://127.0.0.1/studio-local-${index + 1}${index === 4 ? '/' + 'a'.repeat(700) : ''}`);
    for (const [index, value] of urls.entries()) {
      timings.push(await submitUrl(value));
      assert.equal(await url.inputValue(), '');
      assert.equal(await submit.isEnabled(), true);
      assert.equal(await url.evaluate((node) => node === document.activeElement), true);
      if (index === 2) await expectHistoryCount(page, 3);
    }
    await expectHistoryCount(page, 5);
    assert.deepEqual(await counts(), { finding: 5, screenshot_job: 5, retest_run: 0, evidence: 0, queued: 5 });
    assert.equal(posts.length, 5);
    mark('History title tracks the real 0/3/5 visible rows; five Enter POSTs create 5 Findings + 5 queued Jobs without RetestRuns or Evidence');

    for (const width of [960, 720, 640, 390]) await layout(width, width === 390 ? 844 : 900, [960, 640].includes(width));
    await page.setViewportSize({ width: 640, height: 900 });
    const firstRow = rows.first();
    await firstRow.locator('a').first().focus();
    await firstRow.evaluate((node) => { node.dataset.identityCheck = 'preserved'; });
    await page.waitForResponse((response) => new URL(response.url()).pathname === '/api/findings/status');
    assert.equal(await firstRow.getAttribute('data-identity-check'), 'preserved', 'Unchanged poll must retain row DOM');
    assert.equal(await firstRow.locator('a').first().evaluate((node) => node === document.activeElement), true);
    mark('Unchanged status poll retains row DOM and keyboard focus');

    // A local read-response fixture changes only the displayed screenshot status.
    // No screenshot worker, target navigation or database status write is needed.
    let changeStatus = false;
    let holdNextStatus = false;
    let releaseHeldStatus;
    let signalHeldStatus;
    const heldStatus = new Promise((resolve) => { signalHeldStatus = resolve; });
    await page.route('**/api/findings/status?*', async (route) => {
      const response = await route.fetch();
      const data = await response.json();
      if (changeStatus && data.findings[0]) {
        data.findings[0].screenshot = { ...data.findings[0].screenshot, state: 'failed', label: 'Screenshot fehlgeschlagen', error: 'Lokale Browser-Abnahme' };
      }
      if (holdNextStatus) {
        holdNextStatus = false;
        signalHeldStatus();
        await new Promise((resolve) => { releaseHeldStatus = resolve; });
      }
      await route.fulfill({ response, json: data });
    });
    await url.fill('http://127.0.0.1/next-draft');
    await url.focus();
    await page.bringToFront();
    changeStatus = true;
    await page.waitForFunction(() => document.querySelector('#intake-toasts').children.length > 0);
    assert.equal(await url.inputValue(), 'http://127.0.0.1/next-draft');
    assert.equal(await url.evaluate((node) => node === document.activeElement), true);
    const overlap = await page.evaluate(() => {
      const a = document.querySelector('#intake-form').getBoundingClientRect();
      return [...document.querySelector('#intake-toasts').children].some((node) => {
        const b = node.getBoundingClientRect();
        return a.left < b.right && a.right > b.left && a.top < b.bottom && a.bottom > b.top;
      });
    });
    assert.equal(overlap, false, '640px toast must not cover the composer');
    await page.screenshot({ path: path.join(output, 'studio-640-toast.png'), fullPage: true });
    mark('640px status toast preserves draft and focus and does not cover composer');
    changeStatus = false;
    await page.evaluate(() => document.querySelector('#intake-toasts').replaceChildren());
    holdNextStatus = true;
    await page.evaluate(() => window.dispatchEvent(new Event('focus')));
    await heldStatus;
    const unfocus = await context.newPage();
    await unfocus.bringToFront();
    // Chromium headless/Playwright emulate focus for every page, including
    // background tabs. Set that browser boundary explicitly for this fixture.
    await page.evaluate(() => Object.defineProperty(document, 'hasFocus', { configurable: true, value: () => false }));
    assert.equal(await page.evaluate(() => document.hasFocus()), false);
    releaseHeldStatus();
    await page.waitForFunction(() => document.querySelector('[data-intake-entry]').dataset.screenshotState === 'queued');
    assert.equal(await page.locator('#intake-toasts > *').count(), 0, 'Status response arriving in an unfocused tab must not toast');
    await page.evaluate(() => { delete document.hasFocus; });
    await unfocus.close();
    await page.bringToFront();
    mark('A status response arriving in an unfocused-state fixture updates silently without a toast');
    await page.unrouteAll({ behavior: 'wait' });

    await submitDuplicate(urls[0]);
    assert.equal((await counts()).finding, 5);
    mark('Duplicate is explicit and preserves the five stored Findings');

    const invalidPostCount = posts.length;
    await url.clear();
    const ftp = 'ftp://127.0.0.1/not-supported';
    await url.evaluate((node, value) => {
      const clipboardData = new DataTransfer();
      clipboardData.setData('text/plain', value);
      node.dispatchEvent(new ClipboardEvent('paste', { clipboardData, bubbles: true, cancelable: true }));
    }, ftp);
    await url.press('Enter');
    assert.equal(await url.inputValue(), ftp);
    assert.match(await page.locator('#studio-intake-url-status').innerText(), /ungültig/);
    assert.equal(posts.length, invalidPostCount);
    mark('Pasted FTP URL stays editable and Enter sends no request');

    const reject = (route) => route.fulfill({
      status: 422, contentType: 'application/json', body: JSON.stringify({ error: 'Acceptance: rejected input' }),
    });
    await page.route('**/api/findings', reject);
    await submitUrl('https://127.0.0.1/rejected', 422);
    await page.unroute('**/api/findings', reject);
    assert.equal(await rows.first().getAttribute('data-save-state'), 'failed');
    assert.match(await rows.first().innerText(), /Fehlgeschlagen/);
    mark('HTTP 422 validation failure retains the submitted URL in the outbox');

    const validToken = await page.locator('#intake-form [name="_token"]').inputValue();
    const csrfUrl = 'http://127.0.0.1/invalid-token';
    await page.locator('#intake-form [name="_token"]').evaluate((node) => { node.value = 'invalid-token'; });
    const csrfResponse = page.waitForResponse((response) => response.status() === 403 && response.url().endsWith('/api/findings'));
    await url.fill(csrfUrl);
    await url.press('Enter');
    await csrfResponse;
    await rows.first().and(page.locator('[data-save-state="failed"]')).waitFor();
    assert.match(await page.locator('#intake-notice').innerText(), /Bitte lade die Seite neu/);
    await rows.first().locator('summary').press('Enter');
    assert.match(await rows.first().innerText(), /abgelaufen|ungültig/);
    await rows.first().locator('summary').press('Escape');
    assert.equal(await rows.first().locator('summary').evaluate(node => node === document.activeElement && !node.parentElement.open), true);
    await page.locator('#intake-form [name="_token"]').evaluate((node, value) => { node.value = value; }, validToken);
    await idle();
    mark('HTTP 403 CSRF error requests a reload and leaves the save failed');

    let abortedPosts = 0;
    await page.route('**/api/findings', async (route) => {
      if (route.request().method() === 'POST') return ++abortedPosts === 1 ? route.abort('failed') : reject(route);
      return route.continue();
    });
    const abortedUrl = 'http://127.0.0.1/network-outage';
    await url.fill(abortedUrl);
    await url.press('Enter');
    await rows.first().locator('.intake-phone-status').filter({ hasText: 'Wartet (2. Versuch)' }).waitFor();
    await rows.first().locator('[data-intake-row-action="retry"]').waitFor();
    assert.equal(await rows.first().getAttribute('data-save-state'), 'failed');
    const postCount = posts.length;
    assert.equal(abortedPosts, 2);
    assert.equal(await url.inputValue(), '');
    await page.unroute('**/api/findings');

    const screenshotId = await rows.evaluateAll((items) => {
      const ids = items.map((row) => row.dataset.findingId).filter(Boolean);
      return ids.find((id, index) => ids.indexOf(id) === index && ids.lastIndexOf(id) === index);
    });
    assert.ok(screenshotId, 'Use a stored case with one visible receipt');
    const showCaptureFailure = (status) => {
      if (status.id !== screenshotId) return;
      status.screenshot = { ...status.screenshot, state: 'failed', labelKey: 'Screenshot fehlgeschlagen', error: 'Lokale Browser-Abnahme' };
      status.machine = { label: 'Bestätigt', tone: 'info', source: 'Cribrum', at: '2026-11-25T10:00:00Z' };
    };
    const refresh = async () => {
      const activity = page.waitForResponse((response) => new URL(response.url()).pathname === '/api/intake/activity');
      await page.locator('[data-intake-refresh]').click();
      assert.equal((await activity).status(), 200);
    };
    await page.route('**/api/intake/activity?*', async (route) => {
      const response = await route.fetch();
      const data = await response.json();
      data.history.findings.forEach((finding) => showCaptureFailure(finding.status));
      await route.fulfill({ response, json: data });
    });
    await page.route('**/api/findings/status?*', async (route) => {
      const response = await route.fetch();
      const data = await response.json();
      data.findings.forEach(showCaptureFailure);
      await route.fulfill({ response, json: data });
    });
    await refresh();
    const captureFailure = rows.and(page.locator('[data-finding-id="' + screenshotId + '"][data-screenshot-state="failed"]'));
    await captureFailure.waitFor();
    assert.match(await captureFailure.locator('.intake-machine .lbb-badge--info').textContent(), /Bestätigt/);
    assert.equal(await page.locator('[data-intake-errors-label]').innerText(), 'Nur Fehler (4)');
    await page.locator('[data-intake-errors-only]').check();
    assert.equal(await page.locator('[data-intake-errors-only]').isChecked(), true);
    assert.equal(await rows.count(), 4);
    assert.equal(await rows.and(page.locator('[data-save-state="failed"]')).count(), 3);
    assert.equal(await rows.and(page.locator('[data-screenshot-state="failed"]')).count(), 1);
    await page.locator('[data-intake-errors-only]').uncheck();
    assert.equal(await page.locator('[data-intake-errors-only]').isChecked(), false);
    assert.ok(await rows.count() > 4);
    assert.equal(await url.inputValue(), '');
    assert.equal(posts.length, postCount);
    await page.unrouteAll({ behavior: 'wait' });
    await refresh();
    await captureFailure.waitFor({ state: 'hidden' });
    mark('The table filter counts save and capture failures; Refresh updates chips without submitting the draft');

    await rows.first().locator('summary').press('Enter');
    await rows.first().locator('[data-intake-row-action="configure"]').click();
    assert.equal(await page.locator('#studio-declared-type').evaluate((node) => node === document.activeElement), true);
    assert.equal(posts.length, postCount, 'Config action only restores the form');
    assert.equal(await url.inputValue(), abortedUrl);
    await rows.first().locator('summary').press('Enter');
    await rows.first().locator('[data-intake-row-action="remove"]').click();
    await rows.first().filter({ hasNotText: 'network-outage' }).waitFor();
    assert.equal(posts.length, postCount);
    assert.equal((await counts()).finding, 5);
    mark('A network error queues a retry, and its later validation failure can be restored to the form and removed');

    await expandDetails();
    await url.fill('http://127.0.0.1/unfinished-studio');
    await payload.fill('LOCAL-STUDIO');
    await notes.fill('Studio draft\nsecond line');
    const studioDraft = await draftValues();
    const historyCount = await rows.count();
    const rejectRecoveredCsrf = (route) => {
      const params = new URLSearchParams(route.request().postData());
      return params.get('url') === csrfUrl ? reject(route) : route.fallback();
    };
    // Keep the session-count fixture unchanged when the outbox replays the
    // earlier CSRF failure with the replacement token.
    await page.route('**/api/findings', rejectRecoveredCsrf);
    await page.reload();
    await url.waitFor();
    await rows.filter({ hasText: csrfUrl }).and(page.locator('[data-save-state="failed"]'))
      .locator('.intake-row-message').filter({ hasText: 'Acceptance: rejected input' }).waitFor({ state: 'attached' });
    await page.unroute('**/api/findings', rejectRecoveredCsrf);
    await expectHistoryCount(page, historyCount);
    assert.deepEqual(await draftValues(), studioDraft);
    assert.equal(await rows.count(), historyCount);
    mark('Reload retains the full tab-local draft and session history');

    const fresh = await context.newPage();
    await fresh.goto(base + '/');
    await fresh.locator('[data-intake-session-count]').filter({ hasText: '5 Fälle' }).waitFor();
    assert.equal(await fresh.locator('#intake-history-list [data-save-state="confirmed"]').count(), 5);
    assert.equal(await fresh.locator('#intake-history-list [data-save-state="failed"]').count(), 2);
    assert.equal(await fresh.locator('#intake-form [name="url"]').inputValue(), '');
    await fresh.close();
    await page.bringToFront();
    mark('A new independent tab shares saved cases and outbox failures and starts with an empty URL draft');

    assert.equal(await page.locator('a[href^="/legacy"]').count(), 0);
    await submitDuplicate(urls[0]);
    assert.equal((await counts()).finding, 5);
    mark('Duplicate handling stays on the canonical intake and no legacy navigation is rendered');

    await expandDetails();
    await url.fill('http://127.0.0.1/after-detail-return');
    await payload.fill('LATEST-STUDIO');
    await notes.fill('Canonical Studio draft');
    const canonicalDraft = await draftValues();
    const canonicalHistoryCount = await rows.count();
    const detail = rows.locator('.intake-finding[href]').first();
    const detailLink = await detail.getAttribute('href');
    assert.match(detailLink, /^\/findings\/[0-9a-f-]+$/);
    await detail.click();
    await page.waitForURL(base + detailLink);
    await page.locator('[data-studio-detail]').waitFor();
    await page.goBack();
    await url.waitFor();
    assert.deepEqual(await draftValues(), canonicalDraft, 'Returning from the canonical detail must retain the draft');
    assert.equal(await rows.count(), canonicalHistoryCount, 'Returning from the canonical detail must retain history');
    const backPersisted = await page.evaluate(() => window.__studioPageShows.at(-1));
    mark(`Intake links to the canonical Studio detail and Back restores draft/history (BFCache: ${backPersisted})`);

    // Exercise persisted-pageshow explicitly as well: request interception can
    // make real BFCache unavailable in some Chromium versions/configurations.
    await page.evaluate(() => {
      const key = document.querySelector('[data-intake]').dataset.intakeStorageKey || 'librebugbounty.intake.v1';
      const stored = JSON.parse(sessionStorage.getItem(key));
      stored.draft = { url: 'http://127.0.0.1/persisted-store', payload: '', notes: 'Latest shared store' };
      stored.entries = stored.entries.slice(0, -1);
      sessionStorage.setItem(key, JSON.stringify(stored));
      window.dispatchEvent(new PageTransitionEvent('pageshow', { persisted: true }));
    });
    assert.deepEqual(await draftValues(), { url: 'http://127.0.0.1/persisted-store', payload: '', notes: 'Latest shared store' });
    await expectHistoryCount(page, canonicalHistoryCount);
    mark('Persisted pageshow rereads the shared store without overwriting newer draft/history');

    // Enter inside the note is a newline, including in Studio's optional details.
    await expandDetails();
    await notes.focus();
    const before = posts.length;
    await notes.press('End');
    await notes.press('Enter');
    assert.equal(posts.length, before);
    mark('Enter in notes inserts a newline without submitting');

    await notes.fill('Keep this duplicate draft');
    await submitDuplicate(urls[0]);
    assert.equal(await notes.inputValue(), 'Keep this duplicate draft');
    const duplicateResponse = () => page.waitForResponse((response) => response.request().method() === 'POST'
      && new URL(response.url()).pathname === '/api/findings');
    const confirmedDuplicate = duplicateResponse();
    await page.getByRole('button', { name: 'Trotzdem senden', exact: true }).click();
    const duplicate = await confirmedDuplicate;
    assert.equal(duplicate.status(), 200);
    assert.equal(new URLSearchParams(duplicate.request().postData()).get('annotate'), 'Keep this duplicate draft');
    await idle();
    assert.equal(posts.length, before + 1);

    const configuredRow = rows.and(page.locator('[data-save-state="confirmed"]')).filter({ hasText: urls[0] }).first();
    await configuredRow.locator('summary').press('Enter');
    page.once('dialog', (dialog) => dialog.accept());
    await configuredRow.locator('[data-intake-row-action="configure"]').click();
    await page.locator('[data-intake-configuration]').waitFor();
    const configuration = await draftValues();
    const previousType = await page.locator('#studio-declared-type').inputValue();
    assert.equal(configuration.url, urls[0]);
    assert.notEqual(configuration.notes, 'Keep this duplicate draft', 'Configuration loads the saved note');
    assert.equal(await url.getAttribute('readonly'), '');
    assert.equal(posts.length, before + 1);
    await payload.fill('CHANGED MARKER');
    await notes.fill('Changed saved note');
    await page.locator('#studio-declared-type').selectOption('information_disclosure');
    const endpoint = '**/api/findings/*/intake-configuration';
    const detailUrl = '/findings/' + await configuredRow.getAttribute('data-finding-id');
    await page.route(endpoint, route => route.request().method() === 'PATCH'
      ? route.fulfill({ status: 409, json: { error: 'Der Fall wurde bereits bewertet oder gemeldet.', detailUrl } })
      : route.continue());
    await submit.click();
    const blocked = page.locator('#intake-notice').getByRole('link', { name: 'Fall öffnen' });
    await blocked.waitFor();
    assert.equal(await blocked.getAttribute('href'), detailUrl);
    assert.equal(await notes.inputValue(), 'Changed saved note');
    assert.equal(await payload.inputValue(), 'CHANGED MARKER');
    await page.unroute(endpoint);
    await page.reload();
    await page.locator('[data-intake-configuration]').waitFor();
    const configuredResponse = page.waitForResponse(response => response.request().method() === 'PATCH'
      && new URL(response.url()).pathname.endsWith('/intake-configuration'));
    await submit.click();
    const configured = await configuredResponse;
    assert.equal(configured.status(), 200);
    await page.locator('#intake-notice').filter({ hasText: 'Änderungen am Fall gespeichert.' }).waitFor();
    const { _token, ...fields } = configured.request().postDataJSON();
    assert.ok(_token);
    assert.deepEqual(fields, {
      annotate: 'Changed saved note', payload: 'CHANGED MARKER', declaredType: 'information_disclosure',
      expectedPrevious: { annotate: configuration.notes, payload: configuration.payload, declaredType: previousType },
    });
    const saved = await (await context.request.get(base + detailUrl.replace('/findings/', '/api/findings/') + '/intake-configuration')).json();
    assert.deepEqual([saved.notes, saved.payload, saved.declaredType], ['Changed saved note', 'CHANGED MARKER', 'information_disclosure']);
    assert.equal(posts.length, before + 1);
    mark('Configure edits the saved case, retains a rejected draft across reload, and reports success only after PATCH confirmation');

    assert.deepEqual(await counts(), { finding: 5, screenshot_job: 5, retest_run: 0, evidence: 0, queued: 5 });
    assert.deepEqual(blockedExternal, [], 'Product must not request external resources');
    assert.deepEqual(errors, [], 'No browser JavaScript exceptions');
    const report = { checks, storedPostMilliseconds: timings, maxStoredMilliseconds: Math.max(...timings), posts: posts.length, blockedExternal, javascriptErrors: errors, database: await counts(), screenshots: output };
    await fs.writeFile(path.join(output, 'result.json'), JSON.stringify(report, null, 2) + '\n');
    console.log(JSON.stringify(report, null, 2));
  } catch (error) {
    await page.screenshot({ path: path.join(output, 'failure.png'), fullPage: true }).catch(() => {});
    console.error(await page.evaluate(() => ({
      location: location.pathname,
      pageShows: window.__studioPageShows,
      storedDraft: JSON.parse(sessionStorage.getItem('librebugbounty.intake.v1') || 'null')?.draft,
    })).catch(() => ({ diagnostic: 'Page unavailable' })));
    throw error;
  } finally {
    await page.unrouteAll({ behavior: 'ignoreErrors' }).catch(() => {});
    await browser.close();
  }
}

main().catch((error) => { console.error(error); process.exitCode = 1; });
