/* Focused paste acceptance. Run via run_intake.py paste: disposable database,
 * no workers, all browser requests restricted to the isolated fixture origin.
 * Tests can override the HTML flag independently of backend settings.
 */
'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs/promises');
const path = require('node:path');
const { chromium } = require('../../playwright-worker/node_modules/playwright');
const base = process.env.STUDIO_BROWSER_BASE;
assert.ok(base, 'Run with the isolated run_intake.py runner');
const origin = new URL(base).origin;
const output = process.env.STUDIO_BROWSER_OUTPUT;

async function main() {
  const browser = await chromium.launch({ headless: true, args: [`--unsafely-treat-insecure-origin-as-secure=${origin}`] });
  const context = await browser.newContext({ permissions: ['clipboard-read', 'clipboard-write'] });
  const errors = [], external = [], posts = [], checks = [];
  let stored = 0;
  const mark = message => { checks.push(message); console.log('PASS ' + message); };
  context.on('page', page => {
    page.on('pageerror', error => errors.push(error.message));
    page.on('request', request => {
      if (request.method() === 'POST') posts.push({ url: request.url(), body: request.postData() });
    });
  });
  await context.route('**/*', route => {
    if (new URL(route.request().url()).origin !== origin) {
      external.push(route.request().url());
      return route.abort();
    }
    return route.continue();
  });
  const counts = async () => {
    const data = await (await context.request.get(base + '/__studio_acceptance_counts')).json();
    assert.equal(data.isolated, true);
    return data.counts;
  };
  async function open(flag) {
    const page = await context.newPage();
    if (flag !== undefined) await page.route(base + '/', async route => {
      const response = await route.fetch();
      const html = await response.text();
      assert.match(html, /data-intake-paste-submit="[01]"/);
      await route.fulfill({ response, body: html.replace(/data-intake-paste-submit="[01]"/, flag === null ? '' : `data-intake-paste-submit="${flag}"`) });
    });
    assert.equal((await page.goto(base + '/')).status(), 200);
    await page.locator('[data-intake-activity]').waitFor({ state: 'visible' });
    await page.evaluate(() => {
      window.pasteSubmits = 0;
      document.querySelector('#intake-form').addEventListener('submit', () => window.pasteSubmits++);
      document.querySelector('#intake-form details').open = true;
    });
    return page;
  }
  // Synthetic paste makes preventDefault observable without simulating a browser
  // default action. Actual clipboard/keyboard paste is covered separately below.
  const paste = (page, selector, value) => page.locator(selector).evaluate((node, value) => {
    const clipboardData = new DataTransfer();
    clipboardData.setData('text/plain', value);
    const event = new ClipboardEvent('paste', { bubbles: true, cancelable: true, clipboardData });
    node.dispatchEvent(event);
    return event.defaultPrevented;
  }, value);
  async function realPaste(page, selector, value) {
    await page.locator(selector).focus();
    await page.evaluate(value => navigator.clipboard.writeText(value), value);
    await page.keyboard.press('Control+V');
  }
  const idle = page => page.locator('[data-save-state="waiting"], [data-save-state="sending"]').first().waitFor({ state: 'detached' });
  async function capture(page, selector, value, status, nativePaste = false) {
    const options = page.locator('details.intake-options');
    await options.evaluate(node => { node.open = false; });
    const response = page.waitForResponse(response => response.request().method() === 'POST' && new URL(response.url()).pathname === '/api/findings');
    if (nativePaste) await realPaste(page, selector, value);
    else assert.equal(await paste(page, selector, value), true);
    const result = await response;
    assert.equal(result.status(), status);
    if (result.status() === 201) stored++;
    const body = new URLSearchParams(result.request().postData());
    assert.equal(body.get('url'), value.trim());
    assert.equal(body.get('payload'), 'MARKER <>&"');
    assert.equal(body.get('annotate'), 'Keep my notes');
    await idle(page);
    assert.equal(await page.locator('#studio-url').getAttribute('type'), 'url');
    await options.evaluate(node => { node.open = true; });
    return result;
  }
  try {
    assert.deepEqual(await counts(), { finding: 0, screenshot_job: 0, retest_run: 0, evidence: 0, queued: 0 });
    for (const flag of [null, '0']) {
      const page = await open(flag);
      assert.equal(await paste(page, 'body', 'https://paste.example/disabled'), false);
      await page.locator('#studio-url').fill('https://paste.example/redirect?next=');
      await page.locator('#studio-url').press('End');
      await realPaste(page, '#studio-url', 'https://callback.example/finish?case=Exact');
      assert.equal(await page.locator('#studio-url').inputValue(), 'https://paste.example/redirect?next=https://callback.example/finish?case=Exact', 'A different URL pasted into a query remains a native edit');
      assert.equal(await paste(page, '#studio-url', 'partial_marker'), false);
      assert.equal(await paste(page, '#studio-url', 'https://paste.example/a\nhttps://paste.example/b'), true);
      assert.equal(await page.locator('[data-intake-batch-list] > li').count(), 2);
      assert.equal(await page.evaluate(() => window.pasteSubmits), 0);
      await page.close();
    }
    assert.equal(posts.length, 0);
    mark('With background paste disabled, edits to a filled URL field remain native');

    const page = await open();
    assert.equal(await page.locator('[data-intake]').getAttribute('data-intake-paste-submit'), '1');
    await page.locator('#studio-payload').fill('MARKER <>&"');
    await page.locator('#studio-notes').fill('Keep my notes');
    const raw = 'https://paste.example/background?q=<svg/onload=alert("raw")>&x=%2F#Exact';
    await capture(page, 'body', ' \t' + raw + '  ', 201);
    assert.equal(await page.locator('#studio-url').inputValue(), '');
    mark('Background paste trims outer whitespace, submits once and preserves URL payload verbatim');
    const commaUrl = 'https://compare.example.test/?sources=https://one.example.test/r5,https://two.example.test/r5';
    const beforeCommaPaste = posts.length;
    await page.locator('#studio-notes').fill('Keep my notes');
    await capture(page, '[data-intake-clipboard]', commaUrl, 201, true);
    assert.equal(posts.length, beforeCommaPaste + 1);
    mark('Background Ctrl+V submits a comma-separated query value intact as one URL');
    await page.locator('#studio-notes').fill('Keep my notes');
    await capture(page, '#studio-url', 'http://paste.example/url-field?case=Exact', 201, true);
    mark('Native clipboard/keyboard paste into the empty URL field uses the regular AJAX path');

    await page.locator('details.intake-options').evaluate((node) => { node.open = false; });
    const beforeReview = posts.length;
    const fieldReview = page.locator('#studio-url');
    for (const [selector, value, expected] of [
      ['body', 'www.paste.example:65535/no-scheme', 'https://www.paste.example:65535/no-scheme'],
      ['body', 'paste.example/no-scheme?case=Exact%2f', 'https://paste.example/no-scheme?case=Exact%2f'],
      ['body', 'paste.example/?value=a@b', 'https://paste.example/?value=a@b'],
      ['body', 'example.test/@team', 'https://example.test/@team'],
      ['body', 'Protokoll.xlsx', 'https://Protokoll.xlsx'],
      ['body', '//relative.example.test/r7', 'https://relative.example.test/r7'],
      ['body', 'https://trailing.example.test./r7', 'https://trailing.example.test./r7'],
      ['body', 'https://☃.example.test/r7', 'https://☃.example.test/r7'],
      ['#studio-url', '//scheme.example.test/r7', 'https://scheme.example.test/r7'],
      ['#studio-url', 'https://list.example.test/?q=one\u00a0two.example.test/review', 'https://list.example.test/?q=one\u00a0two.example.test/review'],
    ]) {
      assert.equal(await paste(page, selector, value), true);
      assert.equal(await fieldReview.inputValue(), expected);
      await fieldReview.fill('');
    }
    await realPaste(page, '#studio-url', 'bare.example.test/r7\nhttps://absolute.example.test/r7');
    assert.deepEqual(await page.locator('[data-intake-batch-list] input').evaluateAll((inputs) => inputs.map((input) => input.value)),
      ['https://bare.example.test/r7', 'https://absolute.example.test/r7']);
    assert.equal(posts.length, beforeReview);
    await page.locator('[data-intake-batch-clear]').click();
    mark('Paste reviews bare, scheme-relative, filename-like, trailing-dot, Unicode and mixed inputs without posting');
    const beforeInvalid = posts.length;
    const beforeInvalidSubmits = await page.evaluate(() => window.pasteSubmits);
    for (const value of ['https://reviewer@example.test/r5-gate', 'reviewer@example.test/r5-gate']) {
      await realPaste(page, '[data-intake-clipboard]', value);
      assert.equal(await page.locator('#studio-url').inputValue(), '', value);
      // A single unrecognised line pasted into the field stays visible for correction but is not sent.
      await realPaste(page, '#studio-url', value);
      assert.equal(await page.locator('#studio-url').inputValue(), value, value);
      await page.locator('#studio-url').fill('');
    }
    for (const value of ['kontakt@paste.example', 'user@host', 'user:password@paste.example', 'ftp://paste.example/file',
      'https://paste.example:0/invalid', 'https://paste.example:65536/invalid',
      'https://paste.example:99999/invalid', 'https://paste.example:80foo/invalid',
      'https://localhost/invalid', 'https://bad_host.example/invalid', 'https://paste.example/' + 'x'.repeat(4096)]) {
      assert.equal(await paste(page, 'body', value), false, value);
      await realPaste(page, '#studio-url', value);
      assert.equal(await page.locator('#studio-url').inputValue(), value, value);
      await page.locator('#studio-url').fill('');
    }
    assert.equal(posts.length, beforeInvalid);
    assert.equal(await page.evaluate(() => window.pasteSubmits), beforeInvalidSubmits);
    mark('Invalid ports, domains, long URLs and URLs with userinfo never enter the outbox');
    await page.locator('details.intake-options').evaluate((node) => { node.open = true; });

    await page.evaluate(() => {
      const input = document.createElement('input'); input.id = 'other-input'; document.body.append(input);
      const editor = document.createElement('div'); editor.id = 'editor'; editor.contentEditable = 'true'; editor.innerHTML = '<span>Editable</span>'; document.body.append(editor);
      const frame = document.createElement('iframe'); frame.id = 'remote-browser'; frame.srcdoc = '<textarea id="remote"></textarea>'; document.body.append(frame);
    });
    const submissions = await page.evaluate(() => window.pasteSubmits);
    for (const selector of ['#studio-notes', '#studio-payload', '#other-input', '#editor span', '#remote-browser', '#studio-intake-help']) {
      assert.equal(await paste(page, selector, 'https://paste.example/ignored'), false, selector);
    }
    await realPaste(page, '#studio-notes', 'https://paste.example/note-only');
    assert.equal(await page.locator('#studio-notes').inputValue(), 'https://paste.example/note-only');
    await realPaste(page, '#other-input', 'normal text');
    assert.equal(await page.locator('#other-input').inputValue(), 'normal text');
    await page.locator('#studio-intake-help').evaluate(dialog => dialog.showModal());
    assert.equal(await paste(page, 'body', 'https://paste.example/modal'), false);
    await page.locator('#studio-intake-help').evaluate(dialog => dialog.close());
    await page.frameLocator('#remote-browser').locator('#remote').evaluate(node => {
      const clipboardData = new DataTransfer(); clipboardData.setData('text/plain', 'https://paste.example/remote');
      node.dispatchEvent(new ClipboardEvent('paste', { bubbles: true, cancelable: true, clipboardData }));
    });
    await page.locator('#studio-url').fill('https://paste.example/untouched');
    for (const value of ['ordinary text', 'https://paste.example/one\nhttps://paste.example/two', 'https://paste.example/one\ncontinued', 'ftp://paste.example/file', 'javascript:alert(1)', 'https://', 'hello', 'hello world.example']) {
      assert.equal(await paste(page, 'body', value), false, value);
      if (!value.includes('\n')) assert.equal(await paste(page, '#studio-url', value), false, value);
    }
    assert.equal(await page.locator('#studio-url').inputValue(), 'https://paste.example/untouched');
    assert.equal(await page.evaluate(() => window.pasteSubmits), submissions);
    mark('Notes, other inputs, contenteditable, dialogs, iframe and text outside the URL field never auto-submit');

    let release;
    const gate = new Promise(resolve => { release = resolve; });
    await page.route('**/api/findings', async route => { await gate; await route.continue(); });
    await page.locator('#studio-url').fill('');
    await page.locator('details.intake-options').evaluate(node => { node.open = false; });
    const pending = page.waitForResponse(response => response.request().method() === 'POST' && new URL(response.url()).pathname === '/api/findings');
    assert.equal(await paste(page, 'body', 'https://paste.example/pending'), true);
    await page.locator('[data-save-state="sending"]').waitFor();
    assert.equal(await page.locator('#intake-form button[type="submit"]').isEnabled(), true);
    for (const selector of ['body', '#studio-url']) {
      await page.locator('#studio-url').fill('');
      assert.equal(await paste(page, selector, 'https://paste.example/pending'), true);
      await page.getByRole('button', { name: 'Trotzdem senden' }).waitFor();
    }
    assert.equal(await page.locator('#studio-url').inputValue(), 'https://paste.example/pending');
    assert.equal(await page.evaluate(() => window.pasteSubmits), submissions + 3);
    await page.locator('#studio-url').fill('https://paste.example/newer-draft');
    await page.locator('details.intake-options').evaluate(node => { node.open = true; });
    await page.locator('#studio-notes').fill('Newer notes');
    release();
    assert.equal((await pending).status(), 201); stored++;
    await idle(page);
    assert.equal(await page.locator('#studio-url').inputValue(), 'https://paste.example/newer-draft');
    assert.equal(await page.locator('#studio-notes').inputValue(), 'Newer notes');
    await page.close();
    mark('Pending paste duplicates are suppressed; delayed response preserves newer edits');
    const manual = await open('0');
    const manualUrl = 'https://paste.example/manual-pending?q=%3Csvg%2Fonload%3Dalert(1)%3E&case=Exact';
    await manual.locator('#studio-payload').fill('MANUAL MARKER');
    await manual.locator('#studio-url').fill(manualUrl);
    let releaseManual;
    const manualGate = new Promise(resolve => { releaseManual = resolve; });
    await manual.route('**/api/findings', async route => { await manualGate; await route.continue(); });
    const manualPending = manual.waitForResponse(response => response.request().method() === 'POST' && new URL(response.url()).pathname === '/api/findings');
    await manual.locator('#studio-url').press('Enter');
    await manual.locator('[data-save-state="sending"]').waitFor();
    assert.equal(await manual.locator('#studio-url').inputValue(), '');
    await realPaste(manual, '#studio-url', manualUrl);
    assert.equal(await manual.locator('#studio-url').inputValue(), manualUrl, 'Manual paste fills the immediately cleared field');
    assert.equal(await manual.evaluate(() => window.pasteSubmits), 1, 'Changed open options leave paste manual');
    await manual.locator('#studio-url').fill('https://paste.example/manual-newer-draft');
    releaseManual();
    const manualStored = await manualPending;
    assert.equal(manualStored.status(), 201); stored++;
    await idle(manual);
    assert.equal(await manual.locator('#studio-url').inputValue(), 'https://paste.example/manual-newer-draft');
    await manual.unroute('**/api/findings');
    await manual.locator('#studio-url').fill(manualUrl);
    await manual.locator('#studio-url').press('Enter');
    await idle(manual);
    assert.match(await manual.locator('#intake-notice').innerText(), /bereits|already/i);
    assert.equal(await manual.locator('#studio-url').inputValue(), manualUrl);
    assert.equal(await manual.evaluate(() => window.pasteSubmits), 2);
    mark('Manual in-flight paste fills the field, and submitting the same URL in the session skips a second POST');
    assert.deepEqual(await counts(), { finding: stored, screenshot_job: stored, retest_run: 0, evidence: 0, queued: stored });
    assert.equal(posts.length, submissions + 2);
    await manual.close();

    await context.addCookies([{ name: 'lbb_locale', value: 'en', url: origin }]);
    const batch = await open('1');
    const checklist = batch.locator('[data-intake-batch-list] > li');
    const addAll = batch.getByRole('button', { name: /^Add all/ });
    const batchProgress = batch.locator('[data-intake-batch-status]');
    const historyFilter = batch.locator('[data-intake-session-only]');
    const globalHistory = batch.waitForResponse(response => response.url().includes('/api/intake/activity?') && response.url().includes('history=all'));
    await historyFilter.uncheck();
    const globalResponse = await globalHistory;
    assert.equal(globalResponse.status(), 200, await globalResponse.text());
    const activity = await globalResponse.json();
    assert.equal(activity.history.scope, 'all');
    assert.ok(activity.history.sessionUrls.includes(manualUrl));
    await batch.waitForFunction(() => document.querySelector('[data-intake-history-hint]').textContent.includes('regardless of session'));
    await batch.locator('#studio-payload').fill('SHARED MARKER');
    await batch.locator('#studio-declared-type').selectOption('information_disclosure');
    await batch.locator('#studio-notes').fill('Shared note');

    const urls = Array.from({ length: 20 }, (_, index) => `https://batch.example/item-${index}?case=Exact%2f${index}`);
    const rejected = 'https://batch.example/rejected';
    const existing = 'https://batch.example/already-stored';
    const inputs = [...urls, manualUrl, urls[0].slice('https://'.length), 'invalid URL', 'https://batch.example/remove', rejected, existing];
    const firstBatchPost = posts.length;
    await realPaste(batch, '#studio-url', inputs.join('\r\n'));
    await batchProgress.filter({ hasText: 'Lines in the checklist: 26.' }).waitFor();
    assert.equal(await checklist.count(), 26);
    assert.equal(await checklist.nth(20).locator('.studio-status').innerText(), 'Already exists');
    assert.equal(await checklist.nth(21).locator('.studio-status').innerText(), 'Duplicate in checklist');
    assert.equal(await checklist.nth(22).locator('input').getAttribute('aria-invalid'), 'true');
    assert.equal(await batch.evaluate(() => document.activeElement.id), 'studio-intake-batch-title');
    assert.equal(await batch.evaluate(() => window.pasteSubmits), 0);
    assert.equal(posts.length, firstBatchPost);
    await checklist.nth(23).getByRole('button', { name: 'Remove line 24' }).press('Enter');
    assert.equal(await checklist.count(), 25);
    assert.equal(await addAll.innerText(), 'Add all (22)');

    const sessionHistory = batch.waitForResponse(response => response.url().includes('/api/intake/activity?') && response.url().includes('history=session'));
    await historyFilter.check();
    await sessionHistory;
    await batch.waitForFunction(() => document.querySelector('[data-intake-history-hint]').textContent.includes('in this session'));
    await batch.route('**/api/findings/status?*', route => route.fulfill({ json: { findings: [], missingIds: [] } }));
    await batch.route('**/api/findings/batch', route => route.fulfill({ status: 404 }));
    const batchBodies = [];
    let inFlight = 0;
    let maxInFlight = 0;
    let unblock;
    let blockNext = new Promise(resolve => { unblock = resolve; });
    await batch.route('**/api/findings', async route => {
      assert.equal(route.request().method(), 'POST');
      assert.equal(new URL(route.request().url()).origin, origin);
      inFlight++;
      maxInFlight = Math.max(maxInFlight, inFlight);
      const body = new URLSearchParams(route.request().postData());
      batchBodies.push(body);
      const gate = blockNext;
      blockNext = null;
      await gate;
      const url = body.get('url');
      const duplicate = url === existing;
      const id = '00000000-0000-4000-8000-' + String(batchBodies.length).padStart(12, '0');
      inFlight--;
      if (url === rejected) return route.fulfill({ status: 422, json: { errorKey: 'Eingabefelder müssen Text enthalten.' } });
      return route.fulfill({ status: duplicate ? 200 : 201, json: {
        outcome: duplicate ? 'duplicate' : 'stored', finding: { id, url },
        status: { id, url, screenshot: { state: 'queued' } },
        intakeSessionId: activity.activeSession.id, intakeScopeId: activity.scopeId,
        intakeSessionGeneration: activity.sessionGeneration,
      } });
    });
    await addAll.press('Enter');
    await batchProgress.filter({ hasText: '22 URLs added to the outbox.' }).waitFor();
    await batch.waitForFunction(() => document.querySelectorAll('[data-save-state="waiting"]').length === 21);
    await batch.locator('[data-save-state="sending"]').waitFor();
    unblock();
    await idle(batch);
    const postedUrls = batchBodies.map(body => body.get('url'));
    assert.deepEqual(postedUrls, [...urls, rejected, existing]);
    assert.equal(maxInFlight, 1);
    for (const body of batchBodies) {
      assert.equal(body.get('payload'), 'SHARED MARKER');
      assert.equal(body.get('declaredType'), 'information_disclosure');
      assert.equal(body.get('annotate'), 'Shared note');
      assert.ok(body.get('_token'));
      assert.equal(body.get('browserIntake'), '1');
    }
    const savedBatchUrls = await batch.locator('#intake-history-list [data-save-state="confirmed"] .intake-finding').evaluateAll((links) => links.map((link) => link.title));
    assert.deepEqual(savedBatchUrls.filter(url => urls.includes(url)).sort(), [...urls].sort());
    assert.equal(await checklist.count(), 3);
    assert.equal(await checklist.nth(2).locator('.studio-status').innerText(), 'The URL or its domain is invalid.');
    const rejectedRow = batch.locator('[data-save-state="failed"]').filter({ hasText: 'rejected' });
    await rejectedRow.locator('summary').press('Enter');
    assert.match(await rejectedRow.innerText(), /text/i);
    assert.match(await batch.locator('[data-save-state="confirmed"]').filter({ hasText: 'already-stored' }).innerText(), /Already exists/);
    await checklist.nth(2).locator('input').fill('https://batch.example/corrected');
    assert.equal(await checklist.nth(2).locator('.studio-status').innerText(), 'New');
    assert.equal(await addAll.innerText(), 'Add all (1)');
    mark('20 pasted URLs use sequential mocked writes; invalid lines and local duplicates stay in the checklist, while server results appear in history');

    await batch.getByRole('button', { name: 'Clear list' }).click();
    blockNext = new Promise(resolve => { unblock = resolve; });
    await realPaste(batch, '#studio-url', ['one', 'two', 'three'].map(name => `https://batch.example/${name}`).join('\n'));
    await addAll.click();
    await batch.locator('[data-save-state="sending"]').waitFor();
    await batch.getByRole('button', { name: 'Cancel batch' }).press('Enter');
    await batchProgress.filter({ hasText: '2 URLs returned to the checklist.' }).waitFor();
    unblock();
    await idle(batch);
    assert.equal(batchBodies.length, 23);
    assert.equal(posts.length, firstBatchPost + 24);
    assert.equal(await checklist.count(), 2);
    assert.equal(await addAll.innerText(), 'Add all (2)');
    await batch.setViewportSize({ width: 390, height: 844 });
    assert.equal(await batch.evaluate(() => document.documentElement.scrollWidth), 390);
    assert.deepEqual(await counts(), { finding: stored, screenshot_job: stored, retest_run: 0, evidence: 0, queued: stored });
    mark('Keyboard cancellation returns unsent URLs to the checklist and lets the active write finish');

    const direct = await open();
    const directOptions = direct.locator('details.intake-options');
    await directOptions.evaluate(node => { node.open = false; });
    const field = direct.locator('#studio-url');
    const directPosts = posts.length;
    await realPaste(direct, '#studio-url', 'https://paste.example:99999/invalid');
    await direct.locator('#studio-intake-url-status').filter({ hasText: 'The clipboard contains no valid URL.' }).waitFor();
    assert.equal(await field.inputValue(), 'https://paste.example:99999/invalid');
    await field.fill('');
    await field.pressSequentially('https://paste.example/typed');
    assert.equal(await direct.evaluate(() => window.pasteSubmits), 0);
    assert.equal(posts.length, directPosts);
    await field.fill('');
    await direct.clock.install();
    const singleUrl = 'https://paste.example/direct?case=Exact%2f';
    const singlePost = direct.waitForResponse(response => response.request().method() === 'POST' && new URL(response.url()).pathname === '/api/findings');
    await field.focus();
    await field.evaluate((input) => input.addEventListener('paste', () => { window.sawKeyboardPaste = true; }, { once: true }));
    await direct.evaluate((url) => navigator.clipboard.writeText(url), singleUrl);
    await direct.keyboard.down('Control');
    await direct.keyboard.down('v');
    await direct.waitForFunction(() => window.sawKeyboardPaste);
    await direct.keyboard.down('v');
    await direct.clock.runFor(100);
    assert.equal(await direct.evaluate(() => window.pasteSubmits), 0);
    assert.equal(posts.length, directPosts);
    await direct.keyboard.down('v');
    await direct.keyboard.up('Control');
    await direct.keyboard.up('v');
    const single = await singlePost;
    assert.equal(single.status(), 201);
    assert.equal(new URLSearchParams(single.request().postData()).get('url'), singleUrl);
    stored++;
    await idle(direct);
    await direct.clock.runFor(250);
    assert.equal(await direct.evaluate(() => window.pasteSubmits), 1);
    assert.equal(posts.length, directPosts + 1);
    assert.equal(await field.inputValue(), '');
    assert.equal(await direct.evaluate(() => document.activeElement.id), 'studio-url');
    mark('Native Ctrl+V submits once on modifier release despite repeated keydowns');

    const contextUrl = 'https://paste.example/context-menu';
    const contextPost = direct.waitForResponse(response => response.request().method() === 'POST' && new URL(response.url()).pathname === '/api/findings');
    // Headless Chromium does not expose its native context menu to Playwright.
    // Dispatch the paste event alone, with no keyboard events.
    assert.equal(await paste(direct, '#studio-url', contextUrl), true);
    assert.equal(await direct.evaluate(() => window.pasteSubmits), 1);
    await direct.clock.runFor(150);
    const contextResult = await contextPost;
    assert.equal(contextResult.status(), 201);
    assert.equal(new URLSearchParams(contextResult.request().postData()).get('url'), contextUrl);
    stored++;
    await idle(direct);
    assert.equal(await direct.evaluate(() => window.pasteSubmits), 2);
    assert.equal(posts.length, directPosts + 2);
    mark('Paste without a keyup submits once after the context-menu delay');

    await directOptions.evaluate(node => { node.open = true; });
    await direct.locator('#studio-notes').fill('Review before capture');
    const directChecklist = direct.locator('[data-intake-batch-list] input');
    await realPaste(direct, '#studio-url', 'https://paste.example/review-first\nhttps://paste.example/review-second');
    assert.equal(await directChecklist.count(), 2);
    assert.equal(posts.length, directPosts + 2);
    await directOptions.evaluate(node => { node.open = false; });

    const batchUrls = ['https://paste.example/first', 'http://paste.example/second'];
    const batchPost = direct.waitForResponse(response => response.request().method() === 'POST' && new URL(response.url()).pathname === '/api/findings/batch');
    await realPaste(direct, '#studio-url', batchUrls.join('\r\n'));
    const savedBatch = await batchPost;
    assert.equal(savedBatch.status(), 200);
    const batchBody = savedBatch.request().postDataJSON();
    assert.ok(batchBody._token);
    assert.deepEqual(batchBody.entries.map(entry => entry.url), batchUrls);
    stored += batchUrls.length;
    await idle(direct);
    assert.equal(await directChecklist.count(), 2);
    assert.equal(await direct.evaluate(() => document.activeElement.id), 'studio-url');
    assert.equal(await direct.evaluate(() => window.pasteSubmits), 2);
    assert.equal(posts.length, directPosts + 3);
    assert.deepEqual(await counts(), { finding: stored, screenshot_job: stored, retest_run: 0, evidence: 0, queued: stored });
    mark('With paste submission enabled, valid Ctrl+V submits a single URL or an entire batch and keeps focus in the URL field');

    const metaUrl = 'https://paste.example/meta-without-keyup';
    const metaPost = direct.waitForResponse(response => response.request().method() === 'POST' && new URL(response.url()).pathname === '/api/findings');
    // Model macOS on the Linux runner, where Meta+V has no native paste action.
    await direct.keyboard.down('Meta');
    await direct.keyboard.down('v');
    assert.equal(await paste(direct, '#studio-url', metaUrl), true);
    // Advance well past the 200 ms keyup timeout; slower CI runners schedule the timer late.
    await direct.clock.runFor(1000);
    const metaResult = await metaPost;
    assert.equal(metaResult.status(), 201);
    assert.equal(new URLSearchParams(metaResult.request().postData()).get('url'), metaUrl);
    await idle(direct);
    assert.equal(posts.length, directPosts + 4);
    stored++;

    const afterTimeoutUrl = 'https://paste.example/context-after-timeout';
    const afterTimeoutPost = direct.waitForResponse(response => response.request().method() === 'POST' && new URL(response.url()).pathname === '/api/findings');
    assert.equal(await paste(direct, '#studio-url', afterTimeoutUrl), true);
    await direct.clock.runFor(1000);
    const afterTimeoutResult = await afterTimeoutPost;
    assert.equal(afterTimeoutResult.status(), 201);
    assert.equal(new URLSearchParams(afterTimeoutResult.request().postData()).get('url'), afterTimeoutUrl);
    await direct.keyboard.up('Meta');
    await direct.keyboard.up('v');
    await idle(direct);
    assert.equal(posts.length, directPosts + 5);
    stored++;
    mark('Meta+V submits once without either keyup and the next context-menu paste still submits');

    assert.ok(posts.every(post => ['/api/findings', '/api/findings/batch'].includes(new URL(post.url).pathname)));
    assert.deepEqual(errors, []); assert.deepEqual(external, []);
    mark('Only expected intake POSTs, queued jobs without workers, no target requests or JS errors');
    await fs.writeFile(path.join(output, 'result.json'), JSON.stringify({ checks, posts, stored, errors, external }, null, 2) + '\n');
  } catch (error) {
    await fs.writeFile(path.join(output, 'failure.json'), JSON.stringify({ message: error.message, stack: error.stack, checks, posts, errors, external }, null, 2));
    throw error;
  } finally {
    await context.close(); await browser.close();
  }
}
main().catch(error => { console.error(error); process.exitCode = 1; });
