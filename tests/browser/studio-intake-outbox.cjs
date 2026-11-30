/* Isolated browser acceptance. Install Playwright Chromium and Firefox, then run run_intake.py outbox. */
'use strict';

const assert = require('node:assert/strict');
const { randomUUID } = require('node:crypto');
const { chromium, firefox } = require('../../playwright-worker/node_modules/playwright');

const base = new URL(process.env.STUDIO_BROWSER_BASE);
const rows = '#intake-history-list [data-intake-entry]';
const summary = '[data-intake-outbox]';

function postEntries(request) {
  if (request.url().endsWith('/batch')) return request.postDataJSON().entries;
  const fields = Object.fromEntries(new URLSearchParams(request.postData()));
  return [{ ...fields, idempotencyKey: request.headers()['idempotency-key'] }];
}

async function checkOutbox(browser, fallback) {
  const context = await browser.newContext({ serviceWorkers: 'block' });
  await context.addCookies([{ name: 'lbb_locale', value: 'en', url: base.origin }]);
  if (fallback) await context.addInitScript(() => {
    Object.defineProperty(window, 'indexedDB', { value: undefined });
    Object.defineProperty(navigator, 'locks', { value: undefined });
    Object.defineProperty(window, 'BroadcastChannel', { value: undefined });
  });
  const errors = [];
  context.on('page', (page) => page.on('pageerror', (error) => errors.push(error.message)));
  const attempts = new Map();
  const ids = new Map();
  const peerRetryUrl = 'https://example.test/outbox/peer-retry';
  const peerReplaceUrl = 'https://example.test/outbox/peer-replace';
  let rejectedBatch;
  let retryGate;
  let releaseRetry;
  const active = new Set();
  let maxActive = 0;
  let releaseFirst;
  const firstGate = new Promise((resolve) => { releaseFirst = resolve; });
  let firstPost;
  const firstStarted = new Promise((resolve) => { firstPost = resolve; });
  let firstRequest;
  let firstFinished;
  const firstInterrupted = new Promise((resolve) => { firstFinished = resolve; });
  const finish = (request) => {
    active.delete(request);
    if (request === firstRequest) firstFinished();
  };
  context.on('requestfailed', finish);
  context.on('requestfinished', finish);

  await context.route('**/*', async (route) => {
    const request = route.request();
    const target = new URL(request.url());
    if (target.origin !== base.origin) {
      errors.push('Unexpected request to ' + target.origin);
      return route.abort();
    }
    const batch = target.pathname === '/api/findings/batch';
    if (request.method() !== 'POST' || (!batch && target.pathname !== '/api/findings')) return route.continue();
    const entries = postEntries(request);
    for (const { url, idempotencyKey } of entries) {
      const requests = attempts.get(url) || [];
      requests.push(idempotencyKey);
      attempts.set(url, requests);
    }
    active.add(request);
    maxActive = Math.max(maxActive, active.size);
    if (!batch && entries[0].url.endsWith('/0') && attempts.get(entries[0].url).length === 1) {
      firstRequest = request;
      firstPost();
      await firstGate;
      return;
    }
    if (batch && !rejectedBatch) {
      rejectedBatch = entries;
      return route.fulfill({ status: 503, json: {} });
    }
    if (!batch && entries[0].url.endsWith('/1') && retryGate) await retryGate;
    const results = entries.map(({ url }) => {
      const peerConflict = url === peerRetryUrl || url === peerReplaceUrl;
      if (url.endsWith('/1') || url.endsWith('/remove') || url.endsWith('/legacy-failed')
        || (peerConflict && attempts.get(url).length === 1)) {
        return { outcome: 'invalid', errorKey: 'Die URL oder ihre Domain ist ungültig.' };
      }
      const duplicate = peerConflict && ids.has(url);
      if (!ids.has(url)) ids.set(url, randomUUID());
      const id = ids.get(url);
      return {
        outcome: duplicate ? 'duplicate' : batch ? 'created' : 'stored', stored: !duplicate, finding: { id, url },
        status: { id, url, screenshot: { state: 'queued' } },
      };
    });
    if (batch) return route.fulfill({ status: 200, json: { results } });
    return route.fulfill({ status: results[0].outcome === 'invalid' ? 422 : results[0].stored ? 201 : 200, json: results[0] });
  });

  try {
    const fixture = await (await context.request.get(new URL('/__studio_acceptance_counts', base).href)).json();
    assert.equal(fixture.isolated, true);
    const page = await context.newPage();
    await page.goto(base.href);
    if (!fallback) assert.equal(await page.evaluate(() => Boolean(indexedDB && navigator.locks)), true);
    const rootUrl = 'https://example.test/outbox/';
    const urlField = page.locator('#studio-url');
    await urlField.fill(rootUrl + '0');
    await urlField.press('Enter');
    await firstStarted;
    await page.locator(rows + '[data-save-state="sending"]').waitFor();
    assert.equal(await urlField.inputValue(), '');

    const queued = await page.evaluate((rootUrl) => {
      const form = document.querySelector('#intake-form');
      const input = form.elements.url;
      const button = form.querySelector('[type="submit"]');
      for (let index = 1; index < 20; index++) {
        form.elements.payload.value = index === 1 ? 'Stored marker' : form.elements.payload.defaultValue;
        form.elements.annotate.value = index === 1 ? 'Stored note' : '';
        form.elements.declaredType.value = index === 1 ? 'information_disclosure' : 'unclassified';
        input.value = rootUrl + index;
        form.requestSubmit(button);
        if (input.value || document.activeElement !== input || button.disabled || input.disabled) return false;
      }
      return true;
    }, rootUrl);
    assert.equal(queued, true, 'Every submission clears and focuses the field. Add remains available while the outbox sends.');
    assert.equal(await page.locator(rows + '[data-save-state="waiting"]').count(), 19);
    assert.equal(await page.locator(summary).getAttribute('aria-live'), 'polite');
    assert.equal(attempts.size, 1, 'The delayed first request leaves 19 queued entries');

    const peer = await context.newPage();
    await peer.goto(base.href);
    await peer.waitForFunction((selector) => document.querySelectorAll(selector + '[data-save-state="waiting"]').length === 19, rows);
    await peer.locator('#studio-url').fill(rootUrl + '17');
    await peer.locator('#intake-form button[type="submit"]').click();
    assert.match(await peer.locator('#intake-notice').innerText(), /outbox/i);
    assert.equal(attempts.size, 1, 'The second tab cannot send while the first is sending');

    await page.reload();
    await firstInterrupted;
    releaseFirst();
    await page.locator(rows + '[data-save-state="failed"]').getByText('Failed', { exact: true }).first().waitFor();
    await page.waitForFunction((selector) => document.querySelectorAll(selector + '[data-save-state="confirmed"]').length === 19, rows);
    await peer.waitForFunction((selector) => document.querySelectorAll(selector + '[data-save-state="confirmed"]').length === 19, rows);
    assert.match(await page.locator(summary).innerText(), /0 queued · 0 sending · 1 failed/);
    assert.equal(maxActive, 1, 'Across two tabs the sender makes at most one concurrent POST');
    assert.ok(rejectedBatch?.some(({ url }) => url === rootUrl + '1'), 'Reload batches the invalid entry with the others');
    for (let index = 0; index < 20; index++) {
      const url = rootUrl + index;
      const keys = attempts.get(url);
      const retries = Number(index === 0) + Number(rejectedBatch.some((entry) => entry.url === url));
      assert.equal(keys.length, 1 + retries, 'Unexpected repeat for URL ' + index);
      assert.match(keys[0], /^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/i);
      assert.equal(new Set(keys).size, 1, 'A retry must reuse the original client ID');
    }

    const openDetails = page.locator('#intake-history-list details[open]');
    const firstSummary = page.locator(rows).nth(0).locator('summary');
    const secondSummary = page.locator(rows).nth(5).locator('summary');
    await firstSummary.click();
    assert.equal(await firstSummary.evaluate((node) => node.parentElement.open), true);
    await secondSummary.click();
    assert.equal(await openDetails.count(), 1);
    assert.equal(await secondSummary.evaluate((node) => node.parentElement.open), true);
    assert.equal(await secondSummary.evaluate((node) => node === document.activeElement), true);
    await openDetails.getByRole('button', { name: 'Send with different config' }).focus();
    await page.keyboard.press('Escape');
    assert.equal(await openDetails.count(), 0);
    assert.equal(await secondSummary.evaluate((node) => node === document.activeElement), true);
    await secondSummary.press('Enter');
    assert.equal(await openDetails.count(), 1);
    await urlField.click();
    await page.keyboard.type('abc');
    assert.equal(await openDetails.count(), 0);
    assert.match(await urlField.inputValue(), /abc/);
    await urlField.fill('');
    await secondSummary.press('Enter');
    assert.equal(await openDetails.count(), 1);
    await page.getByRole('heading', { name: 'Add URL', exact: true }).click();
    assert.equal(await openDetails.count(), 0);
    assert.equal(await secondSummary.evaluate((node) => node === document.activeElement), true);
    console.log('PASS row menu closes on Escape and outside click, with focus preserved when clicking the URL field');

    const failed = page.locator(rows + '[data-save-state="failed"]');
    await failed.locator('summary').press('Enter');
    await failed.getByText('The URL or its domain is invalid.', { exact: true }).waitFor();
    const isRetry = (request) => request.method() === 'POST' && new URLSearchParams(request.postData()).get('url') === rootUrl + '1';
    const manualRetry = context.waitForEvent('response', (response) => isRetry(response.request()) && response.status() === 422);
    await openDetails.getByRole('button', { name: 'Send again', exact: true }).click();
    const menuRequest = (await manualRetry).request();
    await failed.waitFor();
    const manualAttempts = attempts.get(rootUrl + '1');
    assert.equal(manualAttempts.length, 3);
    assert.equal(new Set(manualAttempts).size, 1, 'All three attempts must reuse the original client ID');

    const live = failed.getByRole('status');
    assert.equal(await live.getAttribute('aria-live'), 'polite');
    const liveRegion = await live.elementHandle();
    const retry = failed.locator('[data-intake-row-action="retry"]');
    await retry.scrollIntoViewIfNeeded();
    // Measure after Playwright positions the button and before its handler runs.
    await page.evaluate(() => {
      document.addEventListener('click', () => { window.retryClickScrollY = scrollY; }, { capture: true, once: true });
    });
    retryGate = new Promise((resolve) => { releaseRetry = resolve; });
    const retryStarted = context.waitForEvent('request', isRetry);
    const retryFinished = context.waitForEvent('response', (response) => isRetry(response.request()) && response.status() === 422);
    await retry.click();
    const iconRequest = await retryStarted;
    const scrollBeforeRetry = await page.evaluate(() => window.retryClickScrollY);
    assert.ok(scrollBeforeRetry > 0, 'Retry starts with the page scrolled away from the form');
    const requestFields = (request) => {
      const params = new URLSearchParams(request.postData());
      assert.ok(params.get('_token'));
      params.delete('_token');
      return [...params];
    };
    assert.equal(iconRequest.url(), menuRequest.url());
    assert.equal(iconRequest.headers()['idempotency-key'], menuRequest.headers()['idempotency-key']);
    assert.deepEqual(requestFields(iconRequest), requestFields(menuRequest));
    await page.waitForFunction((node) => node.isConnected && node.textContent === 'Sending', liveRegion);
    assert.equal(await urlField.inputValue(), '');
    assert.equal(await page.evaluate(() => scrollY), scrollBeforeRetry);
    releaseRetry();
    await retryFinished;
    await failed.waitFor();
    assert.equal(await liveRegion.textContent(), 'Failed');
    assert.equal(await urlField.inputValue(), '');
    assert.equal(await page.evaluate(() => scrollY), scrollBeforeRetry);
    console.log('PASS retry icon sends the same request as the menu with live row status and no scroll jump');

    await failed.locator('summary').press('Enter');
    await openDetails.getByRole('button', { name: 'Send with different config', exact: true }).click();
    assert.equal(await openDetails.count(), 0);
    assert.equal(await urlField.inputValue(), rootUrl + '1');
    assert.equal(await page.locator('#studio-payload').inputValue(), 'Stored marker');
    assert.equal(await page.locator('#studio-notes').inputValue(), 'Stored note');
    const declaredType = page.locator('#studio-declared-type');
    assert.equal(await declaredType.inputValue(), 'information_disclosure');
    assert.equal(await declaredType.evaluate((node) => node === document.activeElement), true);
    assert.ok(await page.evaluate(() => scrollY) < scrollBeforeRetry, 'Config action scrolls to the form');
    assert.equal(manualAttempts.length, 4, 'Opening the configuration must not send');
    await urlField.fill(rootUrl + 'edited');
    await page.getByRole('button', { name: 'Add', exact: true }).click();
    await page.waitForFunction((selector) => document.querySelectorAll(selector + '[data-save-state="confirmed"]').length === 20, rows);
    assert.notEqual(attempts.get(rootUrl + '1')[0], attempts.get(rootUrl + 'edited')[0]);
    assert.equal(await failed.count(), 0);
    console.log('PASS different config restores the draft and focuses the first option before Add sends');
    await urlField.fill(rootUrl + 'remove');
    await urlField.press('Enter');
    await failed.waitFor();
    await failed.locator('summary').press('Enter');
    await failed.getByRole('button', { name: 'Remove', exact: true }).click();
    await failed.waitFor({ state: 'detached' });
    await peer.locator(rows + '[data-save-state="failed"]').waitFor({ state: 'detached' });
    assert.equal(await page.locator(summary).innerText(), '');

    await urlField.fill(peerRetryUrl);
    await urlField.press('Enter');
    await failed.locator('summary').press('Enter');
    page.once('dialog', (dialog) => dialog.accept());
    await openDetails.getByRole('button', { name: 'Send with different config', exact: true }).click();
    const marker = page.locator('#studio-payload');
    const notes = page.locator('#studio-notes');
    await marker.fill('Edited marker');
    await notes.fill('Edited note');
    await peer.locator(rows + '[data-save-state="failed"] [data-intake-row-action="retry"]').click();
    await page.locator(rows + '[data-save-state="confirmed"]').filter({ hasText: peerRetryUrl }).waitFor();
    await failed.waitFor({ state: 'detached' });
    await page.getByRole('button', { name: 'Add', exact: true }).click();
    const conflict = page.locator('#intake-notice').filter({ hasText: 'Already sent. Send the draft as a new entry?' });
    await conflict.waitFor();
    assert.equal(await urlField.inputValue(), peerRetryUrl);
    assert.equal(await marker.inputValue(), 'Edited marker');
    assert.equal(await notes.inputValue(), 'Edited note');
    assert.equal(attempts.get(peerRetryUrl).length, 2);
    const draftPost = context.waitForEvent('request', (request) => request.method() === 'POST'
      && new URLSearchParams(request.postData()).get('url') === peerRetryUrl);
    await conflict.getByRole('button', { name: 'Send anyway' }).click();
    const draftRequest = await draftPost;
    const draftFields = new URLSearchParams(draftRequest.postData());
    assert.equal(draftFields.get('payload'), 'Edited marker');
    assert.equal(draftFields.get('annotate'), 'Edited note');
    assert.notEqual(draftRequest.headers()['idempotency-key'], attempts.get(peerRetryUrl)[0]);
    await page.locator(rows + '[data-save-state="confirmed"][data-intake-entry="' + draftRequest.headers()['idempotency-key'] + '"]').waitFor();
    console.log('PASS peer retry preserves the edited draft and requires confirmation before another POST');

    await urlField.fill(peerReplaceUrl);
    await urlField.press('Enter');
    for (const tab of [page, peer]) {
      const row = tab.locator(rows + '[data-save-state="failed"]').filter({ hasText: peerReplaceUrl });
      await row.locator('summary').press('Enter');
      // A leftover draft for another URL asks before it is replaced; accept here.
      const accept = (dialog) => dialog.accept();
      tab.on('dialog', accept);
      await row.getByRole('button', { name: 'Send with different config', exact: true }).click();
      tab.off('dialog', accept);
    }
    await marker.fill('Draft marker in tab A');
    await notes.fill('Draft note in tab A');
    await peer.locator('#studio-payload').fill('Replacement marker in tab B');
    const isReplacementPost = (request) => request.method() === 'POST'
      && new URL(request.url()).pathname === '/api/findings'
      && new URLSearchParams(request.postData()).get('url') === peerReplaceUrl;
    const replacementPost = context.waitForEvent('request', isReplacementPost);
    await peer.getByRole('button', { name: 'Add', exact: true }).click();
    const replacementRequest = await replacementPost;
    assert.equal(new URLSearchParams(replacementRequest.postData()).get('payload'), 'Replacement marker in tab B');
    assert.notEqual(replacementRequest.headers()['idempotency-key'], attempts.get(peerReplaceUrl)[0]);
    await page.locator(rows + '[data-save-state="confirmed"]').filter({ hasText: peerReplaceUrl }).waitFor();
    await failed.waitFor({ state: 'detached' });

    await page.getByRole('button', { name: 'Add', exact: true }).click();
    await conflict.waitFor();
    assert.equal(await urlField.inputValue(), peerReplaceUrl);
    assert.equal(await marker.inputValue(), 'Draft marker in tab A');
    assert.equal(await notes.inputValue(), 'Draft note in tab A');
    assert.equal(attempts.get(peerReplaceUrl).length, 2);
    const staleDraftPost = context.waitForEvent('request', isReplacementPost);
    await conflict.getByRole('button', { name: 'Send anyway' }).click();
    const staleDraftRequest = await staleDraftPost;
    const staleFields = new URLSearchParams(staleDraftRequest.postData());
    assert.equal(staleFields.get('payload'), 'Draft marker in tab A');
    assert.equal(staleFields.get('annotate'), 'Draft note in tab A');
    await page.locator(rows + '[data-save-state="confirmed"][data-intake-entry="' + staleDraftRequest.headers()['idempotency-key'] + '"]').waitFor();
    assert.equal(new Set(attempts.get(peerReplaceUrl)).size, 3);
    console.log('PASS a config replaced in another tab preserves the stale draft until explicit confirmation');

    const paste = (value) => urlField.evaluate((input, value) => {
      const clipboardData = new DataTransfer();
      clipboardData.setData('text/plain', value);
      input.dispatchEvent(new ClipboardEvent('paste', { bubbles: true, cancelable: true, clipboardData }));
    }, value);
    await paste('kontakt@example.test');
    // Field paste keeps the rejected text visible for correction; it is never sent.
    assert.equal(await urlField.inputValue(), 'kontakt@example.test');
    assert.match(await page.locator('#studio-intake-url-status').innerText(), /no valid URL/i);
    await urlField.fill('');
    await paste('example.test/@team');
    assert.equal(await urlField.inputValue(), 'https://example.test/@team');
    await urlField.fill('');
    const invalidIp = 'https://192.0.2.999/review';
    const validUrls = ['https://192.0.2.42/review', 'https://example.test/review'];
    await paste([validUrls[0], invalidIp, validUrls[1]].join('\n'));
    const checklist = page.locator('[data-intake-batch-list] input');
    assert.equal(await checklist.nth(1).getAttribute('aria-invalid'), 'true');
    const batchPost = context.waitForEvent('request', (request) => request.method() === 'POST'
      && new URL(request.url()).pathname === '/api/findings/batch');
    await page.locator('[data-intake-batch-submit]').click();
    assert.deepEqual((await batchPost).postDataJSON().entries.map(({ url }) => url), validUrls);
    assert.equal(await checklist.count(), 1);
    assert.equal(await checklist.inputValue(), invalidIp);
    console.log('PASS clipboard accepts @ in a path, rejects email and keeps the invalid IPv4 row for correction');

    const legacy = await context.newPage();
    const restoredUserinfo = 'https://reviewer@example.test/previously-failed';
    const legacyEntries = [
      { localId: 'legacy-without-uuid', url: rootUrl + 'legacy-failed', saveState: 'failed' },
      { localId: randomUUID(), url: restoredUserinfo, saveState: 'unconfirmed' },
      { localId: randomUUID(), url: rootUrl + 'legacy-unconfirmed', saveState: 'unconfirmed' },
      { localId: randomUUID(), url: rootUrl + 'legacy-timeout', saveState: 'failed', attempts: 4,
        error: 'The save could not be confirmed after several attempts.' },
      { localId: randomUUID(), url: rootUrl + 'legacy-invalid', saveState: 'failed', failureStatus: 409,
        error: 'The URL or its domain is invalid.' },
    ].map((entry) => ({
      ...entry, submittedAt: new Date().toISOString(),
      payload: 'Legacy marker', notes: 'Legacy note', declaredType: 'information_disclosure',
    }));
    await legacy.addInitScript((entries) => {
      const key = 'librebugbounty.intake.v1';
      if (!sessionStorage.getItem(key)) {
        sessionStorage.setItem(key, JSON.stringify({
          version: 1, entries, draft: { url: 'https://example.test/draft', payload: 'Draft marker', notes: 'Draft note' },
        }));
      }
    }, legacyEntries);
    await legacy.goto(base.href);
    for (const entry of legacyEntries.slice(2, 4)) {
      await legacy.locator(rows + '[data-save-state="confirmed"]').filter({ hasText: entry.url }).waitFor();
      assert.deepEqual(attempts.get(entry.url), [entry.localId]);
    }
    await legacy.locator(rows + '[data-save-state="failed"]').filter({ hasText: legacyEntries[4].url }).waitFor();
    assert.equal(attempts.has(legacyEntries[4].url), false);
    // Send again / ↻ sends restored entries directly with their stored values; the draft stays untouched (Tom).
    const [legacyValid, legacyUserinfo] = legacyEntries;
    const validRow = legacy.locator(rows).filter({ hasText: legacyValid.url });
    await validRow.locator('[data-intake-row-action="retry"]').waitFor();
    const legacyPost = context.waitForEvent('request', (request) => request.method() === 'POST'
      && new URLSearchParams(request.postData() || '').get('url') === legacyValid.url);
    await validRow.locator('[data-intake-row-action="retry"]').click();
    const legacyFields = new URLSearchParams((await legacyPost).postData());
    assert.equal(legacyFields.get('payload'), legacyValid.payload);
    assert.equal(legacyFields.get('annotate'), legacyValid.notes);
    assert.equal(await legacy.locator('#studio-url').inputValue(), 'https://example.test/draft');
    const userinfoRow = legacy.locator(rows).filter({ hasText: legacyUserinfo.url });
    await userinfoRow.locator('summary').press('Enter');
    await userinfoRow.locator('[data-intake-row-action="resend"]').click();
    await legacy.locator('#studio-intake-url-status').getByText('The URL or its domain is invalid.').waitFor();
    assert.equal(await legacy.locator('#studio-url').inputValue(), 'https://example.test/draft');
    assert.equal(attempts.has(restoredUserinfo), false);

    const durable = {
      ...legacyEntries[1], localId: randomUUID(), url: 'https://reviewer@example.test/durable-failure',
      saveState: 'failed', outbox: true, attempts: 1, retryAt: 0,
    };
    const durableServerError = {
      ...durable, localId: randomUUID(), url: rootUrl + 'durable-timeout', attempts: 4,
      errorKey: 'Die Speicherung konnte nach mehreren Versuchen nicht bestätigt werden.',
    };
    const durableValidation = {
      ...durable, localId: randomUUID(), url: rootUrl + 'durable-validation', failureStatus: 422,
      errorKey: 'Die URL oder ihre Domain ist ungültig.',
    };
    await legacy.evaluate(async (entries) => {
      const root = document.querySelector('[data-intake]');
      const key = (root.dataset.intakeStorageKey || 'librebugbounty.intake.v1') + '.outbox';
      if (!indexedDB) {
        const items = JSON.parse(localStorage.getItem(key) || '[]');
        localStorage.setItem(key, JSON.stringify([...items, ...entries]));
        return;
      }
      await new Promise((resolve, reject) => {
        const open = indexedDB.open(key, 1);
        open.onerror = () => reject(open.error);
        open.onsuccess = () => {
          const database = open.result;
          const transaction = database.transaction('outbox', 'readwrite');
          const store = transaction.objectStore('outbox');
          const read = store.get(key);
          read.onsuccess = () => store.put([...(read.result || []), ...entries], key);
          transaction.onerror = () => reject(transaction.error);
          transaction.oncomplete = () => { database.close(); resolve(); };
        };
      });
    }, [durable, durableServerError, durableValidation]);
    const savedDraft = [
      ['#studio-url', ''],
      ['#studio-notes', 'Draft note to keep'],
      ['#studio-payload', 'Draft marker to keep'],
    ];
    await legacy.locator('details.intake-options').evaluate((node) => { node.open = true; });
    for (const [selector, value] of savedDraft) await legacy.locator(selector).fill(value);
    await legacy.reload();
    await legacy.locator('details.intake-options').evaluate((node) => { node.open = true; });
    await legacy.locator(rows + '[data-save-state="confirmed"]').filter({ hasText: durableServerError.url }).waitFor();
    assert.deepEqual(attempts.get(durableServerError.url), [durableServerError.localId]);
    await legacy.locator(rows + '[data-save-state="failed"]').filter({ hasText: durableValidation.url }).waitFor();
    assert.equal(attempts.has(durableValidation.url), false);
    const durableRow = legacy.locator(rows).filter({ hasText: durable.url });
    // Send again / ↻ on an invalid stored URL: error message, no POST, draft untouched.
    for (const action of ['retry', 'resend']) {
      if (action !== 'retry') await durableRow.locator('summary').press('Enter');
      await durableRow.locator(`[data-intake-row-action="${action}"]`).click();
      await legacy.locator('#studio-intake-url-status').getByText('The URL or its domain is invalid.').waitFor();
      for (const [selector, value] of savedDraft) assert.equal(await legacy.locator(selector).inputValue(), value);
      assert.equal(await durableRow.getAttribute('data-save-state'), 'failed');
      assert.equal(attempts.has(durable.url), false);
    }
    // "Send with different configuration" still asks before replacing a draft.
    await durableRow.locator('summary').press('Enter');
    let prompt;
    legacy.once('dialog', (dialog) => { prompt = dialog.message(); return dialog.dismiss(); });
    await durableRow.locator('[data-intake-row-action="configure"]').click();
    assert.equal(prompt, 'Replace the current draft?');
    for (const [selector, value] of savedDraft) assert.equal(await legacy.locator(selector).inputValue(), value);
    assert.equal(attempts.has(durable.url), false);
    await legacy.close();
    console.log('PASS reload automatically requeues transient history and durable failures, preserves validation errors and protects drafts');
    assert.deepEqual(errors, []);
    console.log('PASS ' + (fallback ? 'localStorage lease' : 'IndexedDB and Web Locks') +
      ': 20 rapid inputs, reload, two tabs, duplicate suppression, 4xx editing and removal, 5xx retry');
  } finally {
    releaseFirst();
    releaseRetry?.();
    await context.close();
  }
}

async function checkLongRetries(browser, batch) {
  const context = await browser.newContext({ serviceWorkers: 'block' });
  try {
    await context.addCookies([{ name: 'lbb_locale', value: 'en', url: base.origin }]);
    await context.route('**/*', (route) => new URL(route.request().url()).origin === base.origin ? route.continue() : route.abort());
    const counts = async () => {
      const data = await (await context.request.get(new URL('/__studio_acceptance_counts', base).href)).json();
      assert.equal(data.isolated, true);
      return data.counts;
    };
    const before = await counts();
    const endpoint = batch ? '/api/findings/batch' : '/api/findings';
    const urls = batch ? ['https://example.test/replay/batch-a', 'https://example.test/replay/batch-b'] : ['https://example.test/replay/single'];
    const requests = [];
    let markStored;
    const stored = new Promise((resolve) => { markStored = resolve; });
    let lostResponse;
    let replay;
    await context.route('**' + endpoint, async (route) => {
      if (route.request().method() !== 'POST') return route.fallback();
      requests.push(postEntries(route.request()));
      if (requests.length === 1) {
        const response = await route.fetch();
        lostResponse = route;
        markStored(response.status());
        return; // The real fixture commits while the browser waits for a response that never arrives.
      }
      if (requests.length === 2) return route.fulfill({ status: 429, headers: { 'Retry-After': '7' }, json: {} });
      if (requests.length <= 7) return route.fulfill({ status: 503, json: {} });
      const response = await route.fetch();
      replay = await response.json();
      return route.fulfill({ response });
    });
    const page = await context.newPage();
    await page.clock.install();
    await page.goto(base.href);
    const input = page.locator('#studio-url');
    if (batch) {
      await input.fill('https://example.test/replay/keep-draft');
      await input.evaluate((node, urls) => {
        const clipboardData = new DataTransfer();
        clipboardData.setData('text/plain', urls.join('\n'));
        node.dispatchEvent(new ClipboardEvent('paste', { bubbles: true, cancelable: true, clipboardData }));
      }, urls);
      await page.locator('[data-intake-batch-submit]').click();
    } else {
      await input.fill(urls[0]);
      await input.press('Enter');
    }
    assert.equal(await stored, batch ? 200 : 201);
    assert.equal((await counts()).finding, before.finding + urls.length);
    await page.clock.fastForward(29000);
    assert.equal(await page.locator(rows + '[data-save-state="sending"]').count(), urls.length);
    await page.clock.fastForward(1500);

    const delays = [2000, 7000, 8000, 16000, 32000, 59500, 59500];
    for (const [index, delay] of delays.entries()) {
      const pending = page.locator(rows + '[data-save-state="waiting"] .intake-save-column')
        .getByText('Queued (attempt ' + (index + 2) + ')', { exact: true });
      await pending.first().waitFor();
      assert.equal(await pending.count(), urls.length);
      assert.equal(requests.length, index + 1);
      assert.equal(await page.locator(rows + '.intake-row-error').count(), 0);
      if (index === 0) await lostResponse.abort().catch(() => {});
      await page.clock.fastForward(delay + 500);
    }

    for (const entry of requests[0]) {
      await page.locator(rows + '[data-save-state="confirmed"][data-intake-entry="' + entry.idempotencyKey + '"]').waitFor();
    }
    assert.equal(requests.length, 8);
    for (const request of requests) assert.deepEqual(request, requests[0]);
    assert.deepEqual(batch ? replay.results.map((item) => item.outcome) : [replay.outcome], batch ? ['duplicate', 'duplicate'] : ['stored']);
    const after = await counts();
    for (const table of ['finding', 'screenshot_job']) assert.equal(after[table], before[table] + urls.length);
    console.log('PASS ' + (batch ? 'batch' : 'single') + ' keeps retrying after the 30-second timeout, 429 and 503s without another stored case');
  } finally {
    await context.unrouteAll({ behavior: 'ignoreErrors' });
    await context.close();
  }
}

async function checkRowMenus() {
  const browser = await firefox.launch({ headless: true });
  try {
    const page = await browser.newPage();
    await page.route('**/*', (route) => new URL(route.request().url()).origin === base.origin ? route.continue() : route.abort());
    let release;
    const hold = new Promise((resolve) => { release = resolve; });
    await page.route('**/api/findings', async (route) => {
      const [{ url }] = postEntries(route.request());
      if (url.endsWith('/second')) await hold;
      return route.fulfill({ status: 422, json: { error: 'Invalid intake' } });
    });
    await page.goto(base.href);
    const input = page.locator('#studio-url');
    const first = page.locator(rows).filter({ hasText: 'example.test/menu/first' });
    const second = page.locator(rows).filter({ hasText: 'example.test/menu/second' });
    const failed = page.locator('[data-save-state="failed"]');
    const open = page.locator('#intake-history-list details[open]');
    await input.fill('https://example.test/menu/first');
    await input.press('Enter');
    await first.and(failed).waitFor();
    await input.fill('https://example.test/menu/second');
    await input.press('Enter');
    await second.and(page.locator('[data-save-state="sending"]')).waitFor();
    // Exercise the JavaScript even on Firefox builds that support native grouping.
    await page.locator('#intake-history-list details').evaluateAll((items) => items.forEach((item) => item.removeAttribute('name')));
    await first.locator('summary').click();
    await second.locator('summary').press('Enter');
    assert.equal(await open.count(), 1);
    assert.equal(await second.locator('details').evaluate((node) => node.open), true);
    const previous = await second.locator('details').elementHandle();
    release();
    await second.and(failed).waitFor();
    assert.equal(await previous.evaluate((node) => node.isConnected), false);
    assert.equal(await open.count(), 1);
    assert.equal(await second.locator('summary').evaluate((node) => node.parentElement.open && node === document.activeElement), true);
    await first.locator('summary').click();
    assert.equal(await open.count(), 1);
    assert.equal(await first.locator('details').evaluate((node) => node.open), true);
    console.log('PASS Firefox keeps exactly one row menu open across keyboard, click and row rerender');
  } finally {
    await browser.close();
  }
}

async function checkDeletedReceipt(browser, batch) {
  const context = await browser.newContext({ serviceWorkers: 'block' });
  try {
    await context.addCookies([{ name: 'lbb_locale', value: 'en', url: base.origin }]);
    await context.route('**/*', (route) => new URL(route.request().url()).origin === base.origin ? route.continue() : route.abort());
    const url = 'https://example.test/deleted/case';
    const peer = 'https://example.test/deleted/peer';
    const requests = [];
    await context.route('**/api/findings' + (batch ? '/batch' : ''), async (route) => {
      if (route.request().method() !== 'POST') return route.fallback();
      requests.push(postEntries(route.request()));
      if (!batch) return route.fulfill({ status: 410, json: {} });
      return route.fulfill({ json: { results: [
        { outcome: 'invalid', status: 410 },
        { outcome: 'created', stored: true, finding: { id: randomUUID(), url: peer } },
      ] } });
    });
    const page = await context.newPage();
    await page.clock.install();
    await page.goto(base.href);
    const input = page.locator('#studio-url');
    if (batch) {
      await input.fill('https://example.test/deleted/keep-draft');
      await input.evaluate((node, urls) => {
        const clipboardData = new DataTransfer();
        clipboardData.setData('text/plain', urls.join('\n'));
        node.dispatchEvent(new ClipboardEvent('paste', { bubbles: true, cancelable: true, clipboardData }));
      }, [url, peer]);
      await page.locator('[data-intake-batch-submit]').click();
      await page.locator(rows + '[data-save-state="confirmed"]').filter({ hasText: peer }).waitFor();
    } else {
      await input.fill(url);
      await input.press('Enter');
    }
    const deleted = page.locator(rows + '[data-save-state="deleted"]').filter({ hasText: url });
    await deleted.locator('.intake-save-column').getByText('Deleted', { exact: true }).waitFor();
    await deleted.locator('summary').press('Enter');
    assert.equal(await deleted.locator('[data-intake-row-action="retry"], [data-intake-row-action="resend"], [data-intake-row-action="configure"]').count(), 0);
    await page.reload();
    await deleted.waitFor();
    await page.clock.fastForward(8 * 24 * 60 * 60 * 1000);
    assert.deepEqual(requests.map((entries) => entries.map((entry) => entry.url)), [batch ? [url, peer] : [url]]);
    console.log('PASS ' + (batch ? 'batch' : 'single') + ' keeps a deleted receipt terminal after reload and receipt expiry');
  } finally {
    await context.close();
  }
}

async function checkRetryDeadline(browser) {
  const context = await browser.newContext({ serviceWorkers: 'block' });
  try {
    await context.addCookies([{ name: 'lbb_locale', value: 'en', url: base.origin }]);
    await context.route('**/*', (route) => new URL(route.request().url()).origin === base.origin ? route.continue() : route.abort());
    const url = 'https://example.test/expired/retry';
    const finding = { id: randomUUID(), url };
    const status = { ...finding, screenshot: { state: 'queued' } };
    const requests = [];
    await context.route('**/api/findings/status?*', (route) => {
      const ids = new URL(route.request().url()).searchParams.getAll('ids[]');
      return route.fulfill({ json: {
        findings: ids.includes(finding.id) ? [status] : [],
        missingIds: ids.filter((id) => id !== finding.id),
      } });
    });
    await context.route('**/api/findings', async (route) => {
      if (route.request().method() !== 'POST') return route.fallback();
      const [{ _token, ...entry }] = postEntries(route.request());
      assert.ok(_token, 'The current page supplies the CSRF token after reload');
      requests.push(entry);
      if (requests.length <= 3) {
        const delay = requests.length === 1 ? '86400' : '777600';
        return route.fulfill({ status: 503, headers: { 'Retry-After': delay }, json: {} });
      }
      return route.fulfill({ json: { outcome: 'duplicate', finding, status } });
    });
    const page = await context.newPage();
    await page.clock.install();
    await page.goto(base.href);
    const input = page.locator('#studio-url');
    await input.fill(url);
    await input.press('Enter');
    const waiting = page.locator(rows + '[data-save-state="waiting"] .intake-save-column');
    await waiting.getByText('Queued (attempt 2)', { exact: true }).waitFor();
    const day = 24 * 60 * 60 * 1000;
    await page.clock.fastForward(day + 1000);
    await waiting.getByText('Queued (attempt 3)', { exact: true }).waitFor();
    await page.clock.fastForward(5 * day - 61000);
    await page.reload();
    await waiting.getByText('Queued (attempt 3)', { exact: true }).waitFor();
    assert.equal(requests.length, 2);
    assert.equal(await page.locator(rows + '[data-save-state="manual-review"]').count(), 0);
    await page.clock.fastForward(61000);
    const review = page.locator(rows + '[data-save-state="manual-review"]').filter({ hasText: url });
    await review.locator('.intake-save-column').getByText('Check manually', { exact: true }).waitFor();
    await page.reload();
    await review.waitFor();
    assert.equal(requests.length, 2);

    const retry = review.locator('[data-intake-row-action="retry"]');
    const unavailable = page.waitForResponse((response) => response.url().endsWith('/api/findings')
      && response.request().method() === 'POST' && response.status() === 503);
    await retry.click();
    await unavailable;
    await review.waitFor();
    await page.clock.fastForward(10 * day);
    assert.equal(requests.length, 3, 'A transient failure after the deadline must wait for another explicit send');
    const poll = page.waitForResponse((response) => new URL(response.url()).pathname === '/api/findings/status');
    await retry.click();
    assert.equal((await poll).status(), 200);
    const duplicate = page.locator(rows + '[data-save-state="confirmed"]').filter({ hasText: url });
    await duplicate.locator('.intake-save-column').getByText('Already exists', { exact: true }).waitFor();
    assert.equal(requests.length, 4);
    for (const request of requests) assert.deepEqual(request, requests[0]);
    assert.equal(await input.inputValue(), '');
    console.log('PASS the retry deadline survives reload, and Send again checks for a duplicate with the original key');
  } finally {
    await context.close();
  }
}

async function checkExpiredCsrf(browser) {
  const context = await browser.newContext({ serviceWorkers: 'block' });
  try {
    await context.addCookies([{ name: 'lbb_locale', value: 'en', url: base.origin }]);
    const requests = [];
    await context.route('**/*', async (route) => {
      const request = route.request();
      const target = new URL(request.url());
      if (target.origin !== base.origin) return route.abort();
      if (request.method() !== 'POST' || target.pathname !== '/api/findings/batch') return route.continue();
      const { _token, entries } = request.postDataJSON();
      requests.push({ token: _token, entries });
      return route.continue();
    });

    const page = await context.newPage();
    await page.clock.install();
    await page.goto(base.href);
    await page.locator('#intake-form [name="_token"]').evaluate((input) => { input.value = 'expired-token'; });
    const list = ['https://example.test/outbox/csrf-first', 'https://example.test/outbox/csrf-second'];
    await page.locator('#studio-url').evaluate((input, urls) => {
      const clipboardData = new DataTransfer();
      clipboardData.setData('text/plain', urls.join('\n'));
      input.dispatchEvent(new ClipboardEvent('paste', { bubbles: true, cancelable: true, clipboardData }));
    }, list);
    await page.clock.runFor(300);
    await page.waitForFunction((selector) => document.querySelectorAll(selector + '[data-save-state="failed"]').length === 2, rows);
    assert.match(await page.locator('#intake-notice').textContent(), /reload the page/i);
    await page.clock.fastForward(60 * 60 * 1000);
    assert.equal(requests.length, 1, 'Rejected CSRF must not schedule another attempt on this page');
    await page.evaluate(() => {
      window.dispatchEvent(new PageTransitionEvent('pagehide', { persisted: true }));
      window.dispatchEvent(new PageTransitionEvent('pageshow', { persisted: true }));
    });
    await page.clock.runFor(1000);
    assert.equal(requests.length, 1, 'A cached document still contains the rejected token');
    assert.match(await page.locator('#intake-notice').textContent(), /reload the page/i);

    const saved = page.waitForResponse((response) => response.url().endsWith('/api/findings/batch') && response.status() === 200);
    await page.reload();
    await saved;
    await page.waitForFunction((selector) => document.querySelectorAll(selector + '[data-save-state="confirmed"]').length === 2, rows);
    assert.equal(requests.length, 2);
    assert.equal(requests[0].token, 'expired-token');
    assert.ok(requests[1].token && requests[1].token !== requests[0].token);
    assert.deepEqual(requests[1].entries, requests[0].entries);
    console.log('PASS an expired CSRF token stops retries until reload restores the batch with its original keys');
  } finally {
    await context.close();
  }
}

(async () => {
  const browser = await chromium.launch({
    headless: true,
    args: ['--unsafely-treat-insecure-origin-as-secure=' + base.origin],
  });
  try {
    await checkOutbox(browser, false);
    await checkOutbox(browser, true);
    await checkLongRetries(browser, false);
    await checkLongRetries(browser, true);
    await checkDeletedReceipt(browser, false);
    await checkDeletedReceipt(browser, true);
    await checkRetryDeadline(browser);
    await checkExpiredCsrf(browser);
  } finally {
    await browser.close();
  }
  await checkRowMenus();
})().catch((error) => { console.error(error); process.exitCode = 1; });
