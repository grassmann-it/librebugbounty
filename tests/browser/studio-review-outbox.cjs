'use strict';

const assert = require('node:assert/strict');
const { chromium, request } = require('../../playwright-worker/node_modules/playwright');
const origin = new URL(process.env.STUDIO_BROWSER_BASE).origin;
assert.equal(new URL(origin).hostname, '127.0.0.1');

(async () => {
  const browser = await chromium.launch({ headless: true, executablePath: process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH });
  const api = await request.newContext();
  const snapshot = async () => {
    const response = await api.get(origin + '/__studio_review_fixture');
    assert.ok(response.ok());
    const data = await response.json();
    assert.equal(data.isolated, true);
    return data;
  };
  const context = async options => {
    const ctx = await browser.newContext({ reducedMotion: 'reduce', serviceWorkers: 'block', ...options });
    await ctx.route('**/*', route => new URL(route.request().url()).origin === origin ? route.continue() : route.abort());
    return ctx;
  };
  const choose = async (page, selector, next) => {
    await page.locator(selector).click();
    await page.waitForFunction(id => document.body.dataset.currentId === id && document.body.dataset.reviewArriving !== 'true', next);
  };
  const readOutbox = page => page.evaluate(() => Object.keys(localStorage).filter(key => key.startsWith('lbb.review.outbox.')).map(key => JSON.parse(localStorage.getItem(key))));
  try {
    const before = await snapshot(), f = before.fixtures;
    const first = await context();
    let page = await first.newPage();
    await page.addInitScript(() => {
      const schedule = window.setTimeout;
      const realNow = Date.now;
      let offset = 0, deadlines = 0;
      window.retryDelays = [];
      Date.now = () => realNow() + offset;
      window.setTimeout = (fn, delay, ...args) => {
        if (fn.name === 'pump') {
          window.retryDelays.push(delay);
          return schedule(() => { offset += delay; fn(...args); }, 20);
        }
        return schedule(fn, delay === 25000 && deadlines++ === 0 ? 1000 : delay, ...args);
      };
    });
    let reviewGets = 0;
    page.on('request', req => { if (req.method() === 'GET' && new URL(req.url()).pathname === '/review') reviewGets++; });
    await page.goto(origin + '/review');
    await page.waitForFunction(() => document.body.dataset.reviewQueueReady === '5');
    await first.setOffline(true);
    await choose(page, '[data-review-confirm]', f.readyError.id);
    await choose(page, '[data-review-fixed]', f.readyUnchecked.id);
    await choose(page, '[data-review-skip]', f.readyNoJsFixed.id);
    await choose(page, '[data-review-quick-defer]', f.readyNoJsConfirmed.id);
    await page.locator('[data-review-menu] > summary').click();
    await page.locator('#review-recovery summary').click();
    await page.locator('[data-review-defer-form] [name="reason"]').selectOption('evidence');
    await page.locator('[data-review-defer-form] [name="note"]').fill('Offline ausstehend');
    await choose(page, '[data-review-defer-form] button', f.readyTouchConfirm.id);
    assert.equal(reviewGets, 1, 'All five actions advance in the same document while offline');
    const journal = await readOutbox(page);
    assert.equal(journal.length, 5);
    assert.equal(new Set(journal.map(job => job.operationId)).size, 5);
    assert.match(await page.locator('[data-review-save-queue-message]').innerText(), /5 ausstehend \/ 0 fehlgeschlagen/);
    assert.deepEqual((await snapshot()).snapshot, before.snapshot);
    const destination = page.url();
    const storageState = await first.storageState();
    const attempts = new Map();
    let releaseTimeout;
    const timeoutGate = new Promise(resolve => { releaseTimeout = resolve; });
    await page.route('**/review/*/queued-*', async route => {
      const id = new URL(route.request().url()).pathname.split('/')[2];
      const job = journal.find(job => job.id === id);
      assert.ok(job);
      assert.deepEqual([...new URLSearchParams(route.request().postData())], job.fields, 'Retries preserve every captured field and the operation ID');
      const attempt = (attempts.get(id) || 0) + 1;
      attempts.set(id, attempt);
      if (id === f.main.id && attempt === 1) {
        const response = await route.fetch();
        assert.ok(response.ok());
        // Keep the response open after the DB commit until the client aborts
        // on its deadline and replays the same request.
        await timeoutGate;
        await route.abort().catch(() => {});
      } else if (id === f.readyError.id && attempt <= 9) {
        if (attempt === 5 || attempt === 9) {
          const pending = (await readOutbox(page)).find(entry => entry.id === id);
          assert.equal(pending.failed, false, 'Transient failures stay pending beyond the old retry limit');
          assert.equal(pending.attempts, attempt - 1);
          assert.equal(await page.locator('body').getAttribute('data-review-pending'), '4');
        }
        if (attempt === 7) await route.abort('connectionreset');
        else {
          const status = attempt === 5 ? 429 : attempt === 6 ? 408 : 503;
          await route.fulfill({ status, json: { id, operationId: job.operationId, ok: false } });
        }
      } else {
        const response = await route.fetch();
        assert.ok(response.ok(), await response.text());
        if (id === f.main.id) {
          assert.equal((await response.json()).replayed, true);
          releaseTimeout();
        }
        await route.fulfill({ response });
      }
    });
    await first.setOffline(false);
    await page.waitForFunction(() => document.body.dataset.reviewPending === '0', null, { timeout: 30000 });
    assert.deepEqual(await readOutbox(page), []);
    assert.equal(attempts.get(f.main.id), 2);
    assert.equal(attempts.get(f.readyError.id), 10);
    const capped = (await page.evaluate(() => window.retryDelays)).slice(-2);
    assert.equal(capped.length, 2);
    assert.ok(capped.every(delay => delay >= 59000 && delay <= 60000), `Backoff stays capped at 60 seconds: ${capped}`);

    // Restore a persisted intent whose response was lost before a restart.
    // An older client may already have parked it at its retry limit.
    const originData = storageState.origins.find(entry => entry.origin === origin);
    const oldJob = journal.find(job => job.id === f.main.id);
    originData.localStorage = [{ name: 'lbb.review.outbox.' + oldJob.operationId,
      value: JSON.stringify({ ...oldJob, failed: true, retryable: true, attempts: 4, retryAt: 0 }) }];
    await first.close();
    const restored = await context({ storageState });
    page = await restored.newPage();
    const replayed = page.waitForResponse(response => response.url().endsWith(`/review/${oldJob.id}/queued-assessment`));
    await page.goto(destination);
    assert.equal((await (await replayed).json()).replayed, true);
    await page.waitForFunction(() => document.body.dataset.reviewPending === '0');
    assert.deepEqual(await readOutbox(page), []);
    const after = (await snapshot()).snapshot;
    assert.equal(after.finding_assessment.filter(row => row.finding_id === f.main.id && row.assessment === 'confirmed').length, 1);
    assert.equal(after.finding_assessment.filter(row => row.finding_id === f.readyError.id && row.assessment === 'fixed').length, 1);
    for (const entry of [f.readyNoJsFixed, f.readyNoJsConfirmed]) {
      const detail = await api.get(origin + '/findings/' + entry.id + '?tab=review');
      assert.match(await detail.text(), /data-review-recovery-state="deferred"/);
    }
    const detail = await api.get(origin + '/findings/' + f.readyNoJsConfirmed.id + '?tab=review');
    assert.match(await detail.text(), /Offline ausstehend/);
    const skipReview = await api.get(origin + '/review?images=ready&after=' + f.legacyManual.id);
    const skipHtml = await skipReview.text();
    assert.ok(skipHtml.includes('data-current-id="' + f.readyUnchecked.id + '"') && skipHtml.includes('data-review-skip-badge'));
    console.log('PASS review outbox: five offline actions, repeated 503/429/408 and network retries, capped backoff, timeout and restart replay');
  } finally {
    await api.dispose();
    await browser.close();
  }
})().catch(error => { console.error(error); process.exitCode = 1; });
