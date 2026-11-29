/* Run via run_intake.py clipboard with a disposable database and mocked intake writes. */
'use strict';

const assert = require('node:assert/strict');
const { randomUUID } = require('node:crypto');
const { chromium } = require('../../playwright-worker/node_modules/playwright');
const base = process.env.STUDIO_BROWSER_BASE;
assert.ok(base, 'Run with the isolated run_intake.py runner');
const origin = new URL(base).origin;

async function main() {
  const browser = await chromium.launch({ headless: true });
  try {
    const context = await browser.newContext({ permissions: ['clipboard-read', 'clipboard-write'] });
    await context.addCookies([{ name: 'lbb_locale', value: 'en', url: origin }]);
    const external = [], errors = [], posts = [];
    await context.route('**/*', (route) => {
      const url = new URL(route.request().url());
      if (url.origin !== origin) {
        external.push(url.href);
        return route.abort();
      }
      if (url.pathname === '/api/findings/status') return route.fulfill({ json: { findings: [], missingIds: [] } });
      if (route.request().method() !== 'POST' || !['/api/findings', '/api/findings/batch'].includes(url.pathname)) return route.continue();
      const batch = url.pathname.endsWith('/batch');
      const urls = batch ? route.request().postDataJSON().entries.map(({ url }) => url)
        : [new URLSearchParams(route.request().postData()).get('url')];
      posts.push(urls);
      const results = urls.map((url) => {
        const id = randomUUID();
        return { outcome: batch ? 'created' : 'stored', stored: true, finding: { id, url }, status: { id, url, screenshot: { state: 'queued' } } };
      });
      return route.fulfill({ status: batch ? 200 : 201, json: batch ? { results } : results[0] });
    });
    const page = await context.newPage();
    await page.clock.install();
    page.on('pageerror', (error) => errors.push(error.message));
    await page.addInitScript(() => {
      const clipboard = navigator.clipboard;
      const state = { mode: 'text', text: '', reads: 0 };
      window.clipboardFixture = state;
      const mock = {
        writeText: clipboard.writeText.bind(clipboard),
        readText() {
          state.reads++;
          if (state.mode === 'denied') return Promise.reject(new DOMException('Denied', 'NotAllowedError'));
          if (state.mode === 'pending') return new Promise((resolve) => { state.resolve = resolve; });
          return Promise.resolve(state.text);
        },
      };
      Object.defineProperty(navigator, 'clipboard', { get: () => state.mode === 'unavailable' ? undefined : mock });
      document.addEventListener('submit', (event) => {
        if (event.target.id === 'intake-form') (state.submitted ??= []).push(event.target.elements.url.value);
      }, true);
    });
    await page.goto(base + '/');
    const field = page.getByRole('textbox', { name: 'URL', exact: true });
    const add = page.getByRole('button', { name: 'Add', exact: true });
    const paste = page.getByRole('button', { name: 'Paste from clipboard', exact: true });
    const preference = page.locator('.intake-head').getByRole('checkbox', { name: 'Submit on Ctrl+V', exact: true });
    const feedback = page.locator('#studio-intake-url-status');
    const checklist = page.locator('[data-intake-batch-list] input');
    await paste.waitFor();
    assert.equal(await preference.isChecked(), true);
    assert.equal(await feedback.getAttribute('aria-live'), 'polite');
    assert.equal(await field.getAttribute('aria-describedby'), 'studio-intake-url-status');
    const clipboard = (text, mode = 'text') => page.evaluate(({ text, mode }) => Object.assign(window.clipboardFixture, { text, mode }), { text, mode });
    const focused = () => field.evaluate((input) => document.activeElement === input);
    const intakeResponse = (path) => page.waitForResponse((response) => new URL(response.url()).pathname === path && response.request().method() === 'POST');
    const idle = () => page.locator('[data-save-state="waiting"], [data-save-state="sending"]').first().waitFor({ state: 'detached' });
    const listed = () => checklist.evaluateAll((inputs) => inputs.map((input) => input.value));
    const setPreference = async (enabled) => {
      const saved = intakeResponse('/intake/paste-preference');
      await preference.press('Space');
      assert.equal(await preference.isChecked(), enabled);
      assert.equal((await saved).status(), 204);
      await page.locator(`[data-intake-paste-submit="${enabled ? '1' : '0'}"]`).waitFor();
    };

    const singleUrl = 'https://compare.example.test/?sources=https://one.example.test/r5,https://two.example.test/r5';
    const userinfoUrl = 'https://reviewer@example.test/r5-gate';
    const bareUserinfo = 'reviewer@example.test/r5-gate';
    await clipboard(`  ${singleUrl}  `);
    const emptyReads = await page.evaluate(() => window.clipboardFixture.reads);
    await field.press('Enter');
    await add.press('Enter');
    assert.equal(await page.evaluate(() => window.clipboardFixture.reads), emptyReads);
    assert.equal(await field.inputValue(), '');
    await add.dblclick();
    await feedback.filter({ hasText: 'URL added to the field.' }).waitFor();
    assert.equal(await field.inputValue(), singleUrl);
    assert.equal(posts.length, 0);
    const single = intakeResponse('/api/findings');
    await field.press('Enter');
    assert.equal((await single).status(), 201);
    await idle();
    assert.deepEqual(posts, [[singleUrl]]);
    assert.deepEqual(await page.evaluate(() => window.clipboardFixture.submitted), posts[0]);
    assert.equal(await focused(), true);

    const nbspQuery = 'https://list.example.test/?q=one\u00a0two.example.test/review';
    const batchUrls = ['https://example.test/one', 'https://example.test/two', 'http://example.test/three', nbspQuery];
    await clipboard([
      'https://example.test/one',
      'example.test/two', '\thttp://example.test/three\t', nbspQuery,
      'invalid URL', userinfoUrl, bareUserinfo,
    ].join('\r\n'));
    await add.click();
    assert.deepEqual(await listed(), [...batchUrls, 'invalid URL', userinfoUrl, bareUserinfo]);
    assert.equal(posts.length, 1);
    await clipboard('https://unrelated.example.test/clipboard');
    const openListReads = await page.evaluate(() => window.clipboardFixture.reads);
    await field.press('Enter');
    await add.click();
    assert.equal(await page.evaluate(() => window.clipboardFixture.reads), openListReads);
    assert.equal(await field.inputValue(), '');
    assert.equal(posts.length, 1);
    const batch = intakeResponse('/api/findings/batch');
    await page.getByRole('button', { name: 'Add all (4)', exact: true }).click();
    assert.equal((await batch).status(), 200);
    await idle();
    assert.deepEqual(posts[1], batchUrls);
    assert.deepEqual(await listed(), ['invalid URL', userinfoUrl, bareUserinfo]);
    assert.deepEqual(await checklist.evaluateAll((inputs) => inputs.map((input) => input.getAttribute('aria-invalid'))),
      ['true', 'true', 'true']);
    await page.getByRole('button', { name: 'Clear list', exact: true }).click();
    console.log('PASS empty Add click imports for review, Enter and an open checklist block the fallback, and approval preserves the NBSP query');

    const clipboardAccess = /Allow clipboard access .*paste with Ctrl\+V\.|Ctrl\+V always works\./;
    for (const [text, mode, message] of [
      ['', 'denied', clipboardAccess],
      ['', 'unavailable', clipboardAccess],
      ['ordinary clipboard text', 'text', 'The clipboard contains no valid URL.'],
      ['kontakt@example.test', 'text', 'The clipboard contains no valid URL.'],
      ['user@host', 'text', 'The clipboard contains no valid URL.'],
      ['user:password@example.test', 'text', 'The clipboard contains no valid URL.'],
      [userinfoUrl, 'text', 'The clipboard contains no valid URL.'],
      ['https://example.test:99999/invalid', 'text', 'The clipboard contains no valid URL.'],
    ]) {
      await clipboard(text, mode);
      await add.click();
      await feedback.filter({ hasText: message }).waitFor();
      assert.equal(await focused(), true);
      assert.equal(await field.inputValue(), '');
    }
    await page.evaluate(() => Object.defineProperty(window, 'isSecureContext', { value: false, configurable: true }));
    await clipboard('https://example.test/insecure');
    const secureReads = await page.evaluate(() => window.clipboardFixture.reads);
    await add.click();
    await feedback.filter({ hasText: clipboardAccess }).waitFor();
    assert.equal(await focused(), true);
    assert.equal(await page.evaluate(() => window.clipboardFixture.reads), secureReads);
    await page.evaluate(() => Object.defineProperty(window, 'isSecureContext', { value: true, configurable: true }));
    assert.equal(posts.length, 2);
    console.log('PASS clipboard denial, missing API, insecure context and invalid content show field feedback without submitting');

    const pastedUrl = 'https://example.test/pasted';
    await clipboard(pastedUrl);
    const buttonSingle = intakeResponse('/api/findings');
    await paste.press('Enter');
    assert.equal((await buttonSingle).status(), 201);
    await idle();
    assert.equal(await field.inputValue(), '');
    assert.equal(await focused(), true);
    assert.deepEqual(posts.slice(2), [[pastedUrl]]);
    const sameLine = 'https://example.test/list-a, https://example.test/list-b';
    await clipboard(sameLine);
    await paste.click();
    assert.equal(await field.inputValue(), sameLine);
    assert.deepEqual(await listed(), []);
    await field.fill('');
    const buttonUrls = ['https://example.test/list-a', 'https://example.test/list-b'];
    await clipboard(buttonUrls.join('\n'));
    const buttonBatch = intakeResponse('/api/findings/batch');
    await paste.dblclick();
    assert.equal((await buttonBatch).status(), 200);
    await idle();
    assert.deepEqual(posts.slice(2), [[pastedUrl], buttonUrls]);
    assert.deepEqual(await listed(), []);

    const reviewUrls = ['https://example.test/mixed', userinfoUrl];
    await clipboard(reviewUrls.join('\n'));
    await paste.click();
    assert.deepEqual(await listed(), reviewUrls);
    assert.equal(await checklist.last().getAttribute('aria-invalid'), 'true');
    assert.equal(posts.length, 4);
    await page.getByRole('button', { name: 'Clear list', exact: true }).click();
    console.log('PASS clipboard button submits one valid URL or one all-valid batch immediately and holds a mixed batch for review');

    const drop = (type, value) => field.evaluate((input, { type, value }) => {
      const dataTransfer = new DataTransfer();
      dataTransfer.setData(type, value);
      return !input.dispatchEvent(new DragEvent('drop', { dataTransfer, bubbles: true, cancelable: true }));
    }, { type, value });
    for (const value of ['', 'ordinary clipboard text', 'kontakt@example.test', 'user@host', userinfoUrl, bareUserinfo,
      'https://example.test:65536/invalid', 'https://bad_host.example/invalid', 'ftp://example.test/invalid']) {
      await clipboard(value);
      await paste.click();
      await feedback.filter({ hasText: 'The clipboard contains no valid URL.' }).waitFor();
      assert.equal(await field.inputValue(), '');
      if (value) {
        assert.equal(await drop('text/plain', value), true);
        await feedback.filter({ hasText: 'The dropped text contains no valid URL.' }).waitFor();
        assert.equal(await field.inputValue(), '');
      }
    }
    assert.equal(posts.length, 4);
    assert.equal(await drop('text/uri-list', '# Bookmark\r\nhttps://example.test/link'), true);
    assert.equal(await field.inputValue(), 'https://example.test/link');
    const draftUrl = 'https://example.test/unfinished-draft';
    await field.fill(draftUrl);
    let prompts = 0;
    const rejectReplacement = async (dialog) => {
      assert.equal(dialog.message(), 'Replace the current draft?');
      prompts++;
      await dialog.dismiss();
    };
    const storedUrl = () => page.evaluate(() => JSON.parse(sessionStorage.getItem('librebugbounty.intake.v1')).draft.url);
    await clipboard('https://example.test/replacement');
    const clipboardPrompt = page.waitForEvent('dialog').then(rejectReplacement);
    await Promise.all([clipboardPrompt, paste.click()]);
    assert.equal(await field.inputValue(), draftUrl);
    assert.equal(await storedUrl(), draftUrl);
    page.once('dialog', rejectReplacement);
    assert.equal(await drop('text/plain', 'https://example.test/drop-replacement'), true);
    assert.equal(await field.inputValue(), draftUrl);
    assert.equal(await storedUrl(), draftUrl);
    assert.equal(prompts, 2);
    assert.equal(posts.length, 4);
    page.once('dialog', dialog => dialog.accept());
    const replacement = intakeResponse('/api/findings');
    await paste.click();
    assert.equal((await replacement).status(), 201);
    await idle();
    assert.deepEqual(posts[4], ['https://example.test/replacement']);
    await field.fill(draftUrl);
    page.once('dialog', dialog => dialog.accept());
    assert.equal(await drop('text/plain', 'https://example.test/confirmed-replacement'), true);
    assert.equal(await field.inputValue(), 'https://example.test/confirmed-replacement');
    await field.fill(draftUrl);
    const withDraftUrls = ['https://example.test/clipboard-a', 'https://example.test/clipboard-b'];
    await clipboard(withDraftUrls.join('\n'));
    const batchWithDraft = intakeResponse('/api/findings/batch');
    await paste.click();
    assert.equal((await batchWithDraft).status(), 200);
    await idle();
    assert.deepEqual(posts[5], withDraftUrls);
    assert.equal(await field.inputValue(), draftUrl);
    assert.equal(await drop('text/plain', 'https://example.test/drop-a\nhttps://example.test/drop-b'), true);
    assert.deepEqual(await listed(), ['https://example.test/drop-a', 'https://example.test/drop-b']);
    assert.equal(await field.inputValue(), draftUrl);
    assert.equal(await storedUrl(), draftUrl);
    const afterClipboard = posts.length;
    await page.getByRole('button', { name: 'Clear list', exact: true }).click();
    await field.fill('');
    console.log('PASS invalid clipboard button and drop inputs never post, and both paths protect the URL draft');

    await clipboard('', 'pending');
    const reads = await page.evaluate(() => window.clipboardFixture.reads);
    await add.click();
    await add.click();
    assert.equal(await page.evaluate(() => window.clipboardFixture.reads), reads + 1);
    await field.fill('https://example.test/newer-draft');
    await page.evaluate(() => window.clipboardFixture.resolve('https://example.test/stale'));
    assert.equal(await field.inputValue(), 'https://example.test/newer-draft');
    assert.equal(posts.length, afterClipboard);
    await field.fill('');

    const keyboardPaste = async (url) => {
      await page.evaluate((value) => navigator.clipboard.writeText(value), url);
      await field.press('Control+V');
    };
    await setPreference(false);
    await page.reload();
    assert.equal(await preference.isChecked(), false);
    await keyboardPaste('https://example.test/manual');
    assert.equal(await field.inputValue(), 'https://example.test/manual');
    assert.equal(posts.length, afterClipboard);
    assert.equal(await page.evaluate(() => window.clipboardFixture.submitted), undefined);
    await field.fill(userinfoUrl);
    await add.click();
    await feedback.filter({ hasText: 'The URL or its domain is invalid.' }).waitFor();
    assert.equal(await field.inputValue(), userinfoUrl);
    assert.equal(posts.length, afterClipboard);
    await field.fill('');
    await setPreference(true);
    await page.reload();
    assert.equal(await preference.isChecked(), true);

    for (const [source, insert] of [
      ['URL field', keyboardPaste],
      ['background', async (value) => {
        await paste.focus();
        await page.evaluate((value) => navigator.clipboard.writeText(value), value);
        await page.keyboard.press('Control+V');
      }],
      ['drop', (value) => drop('text/plain', value)],
      ['clipboard button', async (value) => { await clipboard(value); await paste.click(); }],
    ]) {
      for (const [values, expected, message] of [
        [
          ['https://example.test/?q=a\tb', 'https://other.example.test/?q=c\td'],
          ['https://example.test/?q=a\tb', 'https://other.example.test/?q=c\td'],
          'The URL or its domain is invalid.',
        ],
        [
          ['https://example.test./review', 'bare.example.test/review'],
          ['https://example.test./review', 'https://bare.example.test/review'],
          'Review the URL before adding it.',
        ],
      ]) {
        await insert(values.join('\n'));
        await checklist.nth(1).waitFor();
        assert.deepEqual(await listed(), expected, source);
        await page.reload();
        await checklist.nth(1).waitFor();
        assert.deepEqual(await listed(), expected, source);
        assert.deepEqual(await page.locator('[data-intake-batch-list] .studio-status').allTextContents(), [message, message], source);
        assert.equal(await checklist.first().isEditable(), true, source);
        await page.getByRole('button', { name: 'Clear list', exact: true }).click();
        assert.equal(posts.length, afterClipboard, source);
      }
    }
    console.log('PASS fully rejected and review-only multiline input stays editable after reload from all four entry points');

    const automatic = intakeResponse('/api/findings');
    await keyboardPaste('https://example.test/automatic');
    assert.equal((await automatic).status(), 201);
    await idle();
    assert.deepEqual(posts[afterClipboard], ['https://example.test/automatic']);
    await setPreference(false);
    await page.reload();
    assert.equal(await preference.isChecked(), false);
    const disabledButtonUrl = 'https://example.test/button-with-preference-off';
    await clipboard(disabledButtonUrl);
    const disabledButtonPost = intakeResponse('/api/findings');
    await paste.click();
    assert.equal((await disabledButtonPost).status(), 201);
    await idle();
    assert.deepEqual(posts.slice(afterClipboard), [['https://example.test/automatic'], [disabledButtonUrl]]);
    const afterPreference = posts.length;
    console.log('PASS Ctrl+V defaults to on and remembers both choices, while the clipboard button also submits with Ctrl+V off');

    await context.addCookies([{ name: 'lbb_locale', value: 'de', url: origin }]);
    await page.reload();
    await page.getByRole('button', { name: 'Aus Zwischenablage einfügen', exact: true }).waitFor();
    assert.equal(await page.getByRole('checkbox', { name: 'Bei Strg+V absenden' }).isChecked(), false);
    await clipboard('Kein Link');
    await page.getByRole('button', { name: 'Hinzufügen', exact: true }).click();
    await feedback.filter({ hasText: 'Die Zwischenablage enthält keine gültige URL.' }).waitFor();
    await page.setViewportSize({ width: 320, height: 720 });
    assert.equal(await page.evaluate(() => document.documentElement.scrollWidth), 320);
    assert.equal(posts.length, afterPreference);
    console.log('PASS German labels and error messages');

    const typedUrl = 'https://example.test/double-click-typed';
    const clipboardOnlyUrl = 'https://example.test/double-click-clipboard';
    await field.fill(typedUrl);
    await clipboard(clipboardOnlyUrl);
    const typedResponse = intakeResponse('/api/findings');
    await page.getByRole('button', { name: 'Hinzufügen', exact: true }).dblclick();
    assert.equal((await typedResponse).status(), 201);
    await feedback.filter({ hasText: 'URL ins Feld übernommen.' }).waitFor();
    await idle();
    assert.equal(await field.inputValue(), clipboardOnlyUrl);
    assert.deepEqual(posts.slice(afterPreference), [[typedUrl]]);
    assert.deepEqual(await page.evaluate(() => window.clipboardFixture.submitted), [typedUrl]);

    await context.addCookies([{ name: 'lbb_locale', value: 'en', url: origin }]);
    await page.reload();
    await clipboard('https://example.test/edit-batch\ninvalid URL');
    await paste.click();
    await checklist.first().fill('example.test/review-before-batch');
    const releaseBatch = page.locator('[data-intake-batch-submit]');
    const beforeRelease = posts.length;
    await releaseBatch.dblclick();
    assert.equal(await checklist.first().inputValue(), 'https://example.test/review-before-batch');
    assert.equal(posts.length, beforeRelease);
    const released = intakeResponse('/api/findings');
    await releaseBatch.click();
    assert.equal((await released).status(), 201);
    assert.deepEqual(posts.slice(beforeRelease), [['https://example.test/review-before-batch']]);
    assert.deepEqual(external, []);
    assert.deepEqual(errors, []);
    console.log('PASS double clicks preserve review for clipboard fallback and a newly normalized checklist row');
  } finally {
    await browser.close();
  }
}

main().catch((error) => { console.error(error); process.exitCode = 1; });
