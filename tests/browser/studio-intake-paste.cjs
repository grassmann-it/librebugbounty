/* Focused paste acceptance. Run via run_intake.py paste: disposable database,
 * no workers, all browser requests restricted to the isolated fixture origin.
 * Enabled pages override only the HTML flag, independently of backend settings.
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
  const idle = page => page.waitForFunction(() => !document.querySelector('#intake-form').hasAttribute('aria-busy'));
  async function capture(page, selector, value, status, nativePaste = false) {
    const response = page.waitForResponse(response => response.request().method() === 'POST' && new URL(response.url()).pathname === '/api/findings');
    if (nativePaste) await realPaste(page, selector, value);
    else assert.equal(await paste(page, selector, value), true);
    const result = await response;
    if (status) assert.equal(result.status(), status);
    else assert.ok([200, 201, 422].includes(result.status()), 'Candidate reaches normal server validation');
    if (result.status() === 201) stored++;
    const body = new URLSearchParams(result.request().postData());
    assert.equal(body.get('url'), value.trim());
    assert.equal(body.get('payload'), 'MARKER <>&"');
    assert.equal(body.get('annotate'), 'Keep my notes');
    await idle(page);
    assert.equal(await page.locator('#studio-url').getAttribute('type'), 'url');
    return result;
  }
  try {
    assert.deepEqual(await counts(), { finding: 0, screenshot_job: 0, retest_run: 0, evidence: 0, queued: 0 });
    const disabled = await open();
    assert.equal(await disabled.locator('[data-intake]').getAttribute('data-intake-paste-submit'), '0');
    for (const flag of [undefined, null, '0']) {
      const page = flag === undefined ? disabled : await open(flag);
      assert.equal(await paste(page, 'body', 'https://paste.example/disabled'), false);
      await realPaste(page, '#studio-url', 'https://paste.example/manual');
      assert.equal(await page.locator('#studio-url').inputValue(), 'https://paste.example/manual');
      await page.locator('#studio-url').press('End');
      await realPaste(page, '#studio-url', 'https://paste.example/manual');
      assert.equal(await page.locator('#studio-url').inputValue(), 'https://paste.example/manual', 'Repeating the complete URL must not append a second copy');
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
    mark('Default, missing and disabled flag prevent identical full-URL append without auto-submit; nested URL and partial edits remain native');

    const page = await open('1');
    await page.locator('#studio-payload').fill('MARKER <>&"');
    await page.locator('#studio-notes').fill('Keep my notes');
    const raw = 'https://paste.example/background?q=<svg/onload=alert("raw")>&x=%2F#Exact';
    await capture(page, 'body', ' \t' + raw + '  ', 201);
    assert.equal(await page.locator('#studio-url').inputValue(), '');
    mark('Background paste trims outer whitespace, submits once and preserves URL payload verbatim');
    await page.locator('#studio-notes').fill('Keep my notes');
    await page.locator('#studio-url').fill('https://old.example/replace-entire-value');
    await capture(page, '#studio-url', 'http://paste.example/url-field?case=Exact', 201, true);
    mark('Native clipboard/keyboard URL-field paste replaces the old value and uses the regular AJAX path');

    for (const value of ['www.paste.example/no-scheme', 'paste.example/no-scheme']) {
      await page.locator('#studio-notes').fill('Keep my notes');
      await capture(page, 'body', value);
    }
    mark('Schema-less www/host.domain candidates reach server validation unchanged');
    await page.locator('#studio-notes').fill('Keep my notes');
    await capture(page, 'body', 'https://paste.example:99999/invalid', 422);
    assert.equal(await page.locator('#studio-url').inputValue(), 'https://paste.example:99999/invalid');
    assert.ok((await page.locator('#intake-notice').innerText()).trim());
    assert.ok(await page.locator('[data-save-state="failed"]').count());
    await page.locator('#studio-url').fill('https://paste.example/corrected');
    const correction = page.waitForResponse(response => response.request().method() === 'POST' && new URL(response.url()).pathname === '/api/findings');
    await page.locator('#studio-url').press('Enter');
    assert.equal((await correction).status(), 201);
    stored++;
    await idle(page);
    mark('Invalid URL shows normal server error, retains the draft and allows correction with Enter');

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
    await page.locator('#studio-notes').fill('Keep my notes');
    const pending = page.waitForResponse(response => response.request().method() === 'POST' && new URL(response.url()).pathname === '/api/findings');
    assert.equal(await paste(page, 'body', 'https://paste.example/pending'), true);
    await page.waitForFunction(() => document.querySelector('#intake-form').getAttribute('aria-busy') === 'true');
    for (const selector of ['body', '#studio-url']) assert.equal(await paste(page, selector, 'https://paste.example/duplicate'), true);
    assert.equal(await page.locator('#studio-url').inputValue(), 'https://paste.example/pending');
    assert.equal(await page.evaluate(() => window.pasteSubmits), submissions + 1);
    await page.locator('#studio-url').fill('https://paste.example/newer-draft');
    await page.locator('#studio-notes').fill('Newer notes');
    release();
    assert.equal((await pending).status(), 201); stored++;
    await idle(page);
    assert.equal(await page.locator('#studio-url').inputValue(), 'https://paste.example/newer-draft');
    assert.equal(await page.locator('#studio-notes').inputValue(), 'Newer notes');
    mark('Pending paste duplicates are suppressed; delayed response preserves newer edits');
    const manual = await open('0');
    const manualUrl = 'https://paste.example/manual-pending?q=%3Csvg%2Fonload%3Dalert(1)%3E&case=Exact';
    await manual.locator('#studio-url').fill(manualUrl);
    let releaseManual;
    const manualGate = new Promise(resolve => { releaseManual = resolve; });
    await manual.route('**/api/findings', async route => { await manualGate; await route.continue(); });
    const manualPending = manual.waitForResponse(response => response.request().method() === 'POST' && new URL(response.url()).pathname === '/api/findings');
    await manual.locator('#studio-url').press('Enter');
    await manual.waitForFunction(() => document.querySelector('#intake-form').getAttribute('aria-busy') === 'true');
    await manual.locator('#studio-url').press('End');
    await realPaste(manual, '#studio-url', manualUrl);
    assert.equal(await manual.locator('#studio-url').inputValue(), manualUrl, 'An exact repeat while saving must not concatenate the request URL');
    assert.equal(await manual.evaluate(() => window.pasteSubmits), 1, 'Paste with the setting disabled cannot submit again');
    await manual.locator('#studio-url').fill('https://paste.example/manual-newer-draft');
    releaseManual();
    const manualStored = await manualPending;
    assert.equal(manualStored.status(), 201); stored++;
    const manualFinding = (await manualStored.json()).finding.id;
    await idle(manual);
    assert.equal(await manual.locator('#studio-url').inputValue(), 'https://paste.example/manual-newer-draft');
    await manual.unroute('**/api/findings');
    await manual.locator('#studio-url').fill(manualUrl);
    const manualDuplicate = manual.waitForResponse(response => response.request().method() === 'POST' && new URL(response.url()).pathname === '/api/findings');
    await manual.locator('#studio-url').press('Enter');
    const duplicateResponse = await manualDuplicate;
    assert.equal(duplicateResponse.status(), 200);
    const duplicate = await duplicateResponse.json();
    assert.equal(duplicate.outcome, 'duplicate');
    assert.equal(duplicate.finding.id, manualFinding);
    await idle(manual);
    assert.match(await manual.locator('#intake-notice').innerText(), /Bereits vorhanden|Already exists/);
    assert.equal(await manual.evaluate(() => window.pasteSubmits), 2);
    mark('Manual in-flight repeat preserves the request and newer draft; explicit same-URL submission still returns the existing case');
    assert.deepEqual(await counts(), { finding: stored, screenshot_job: stored, retest_run: 0, evidence: 0, queued: stored });
    assert.equal(posts.length, submissions + 3);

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
    await batchProgress.filter({ hasText: '0 of 22 processed' }).waitFor();
    await checklist.first().locator('.studio-status').filter({ hasText: 'Saving' }).waitFor();
    unblock();
    await batchProgress.filter({ hasText: 'Batch complete · 22 of 22 processed · 20 added' }).waitFor();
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
    assert.equal(await checklist.count(), 5);
    assert.equal(await checklist.nth(2).locator('.studio-status').innerText(), 'The URL or its domain is invalid.');
    assert.match(await checklist.nth(3).locator('.studio-status').innerText(), /text/i);
    assert.equal(await checklist.nth(4).locator('.studio-status').innerText(), 'Already exists');
    await checklist.nth(2).locator('input').fill('https://batch.example/corrected');
    assert.equal(await checklist.nth(2).locator('.studio-status').innerText(), 'New');
    assert.equal(await addAll.innerText(), 'Add all (2)');
    mark('20 pasted URLs use sequential mocked writes and normal history; invalid URLs, duplicates and failures stay in the editable checklist');

    await batch.getByRole('button', { name: 'Clear list' }).click();
    blockNext = new Promise(resolve => { unblock = resolve; });
    await realPaste(batch, '#studio-url', ['one', 'two', 'three'].map(name => `https://batch.example/${name}`).join('\n'));
    await addAll.click();
    await batch.getByRole('button', { name: 'Cancel batch' }).press('Enter');
    await batchProgress.filter({ hasText: 'Waiting for the current save' }).waitFor();
    unblock();
    await batchProgress.filter({ hasText: 'Cancelled · 1 of 3 processed · 1 added' }).waitFor();
    assert.equal(batchBodies.length, 23);
    assert.equal(posts.length, firstBatchPost + 23);
    assert.equal(await checklist.count(), 2);
    assert.equal(await addAll.innerText(), 'Add all (2)');
    await batch.setViewportSize({ width: 390, height: 844 });
    assert.equal(await batch.evaluate(() => document.documentElement.scrollWidth), 390);
    assert.deepEqual(await counts(), { finding: stored, screenshot_job: stored, retest_run: 0, evidence: 0, queued: stored });
    mark('Keyboard cancellation waits for the active write, keeps unsent URLs and makes no real batch writes');

    assert.ok(posts.every(post => new URL(post.url).pathname === '/api/findings'));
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
