/* Isolated mixed finding only:
 *   ddev exec env STUDIO_BROWSER_ROOT=/tmp/librebugbounty-studio-review-claim-selection-RUN STUDIO_CLAIM_SELECTION_FIXTURE=1 php tests/Support/studio_review_browser_router.php init
 *   ddev exec env STUDIO_BROWSER_ROOT=/tmp/librebugbounty-studio-review-claim-selection-RUN STUDIO_CLAIM_SELECTION_FIXTURE=1 php -S 0.0.0.0:8098 -t public tests/Support/studio_review_browser_router.php
 *   docker exec -e STUDIO_BROWSER_BASE=http://web:8098 -e STUDIO_BROWSER_OUTPUT=/tmp/librebugbounty-review-claim-selection ddev-librebugbounty-playwright node /var/www/html/tests/browser/studio-review-claim-selection.cjs
 */
'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs/promises');
const path = require('node:path');
const { chromium, request } = require('../../playwright-worker/node_modules/playwright');

const base = process.env.STUDIO_BROWSER_BASE || 'http://web:8098';
const origin = new URL(base).origin;
const output = process.env.STUDIO_BROWSER_OUTPUT || '/tmp/librebugbounty-review-claim-selection';
assert.ok(['web', 'localhost', '127.0.0.1'].includes(new URL(base).hostname));

(async () => {
  await fs.mkdir(output, { recursive: true });
  const browser = await chromium.launch({ headless: true });
  const contexts = [], outside = [], errors = [];
  const api = await request.newContext();
  const snapshot = async () => {
    const response = await api.get(origin + '/__studio_review_fixture');
    assert.equal(response.status(), 200);
    const data = await response.json();
    assert.equal(data.isolated, true);
    assert.ok(data.fixtures.claimSelection?.claimObservationId, 'Mixed fixture is required');
    return data;
  };
  const context = async (viewport, options = {}) => {
    const ctx = await browser.newContext({ viewport, deviceScaleFactor: 1, serviceWorkers: 'block', ...options });
    contexts.push(ctx);
    ctx.setDefaultTimeout(15000);
    ctx.on('page', page => page.on('pageerror', error => errors.push(error.message)));
    await ctx.route('**/*', route => {
      // Queued assessments have dedicated coverage; verify normal form replay here.
      if (new URL(route.request().url()).pathname === '/js/studio-review-queue.js') return route.abort();
      if (new URL(route.request().url()).origin === origin) return route.continue();
      outside.push(route.request().url()); return route.abort();
    });
    return ctx;
  };
  const openCase = async (page, fixture, name = 'claimSelection', previous = 'legacyManual') => {
    await page.goto(`${origin}/review?images=ready&after=${fixture.fixtures[previous].id}`);
    assert.equal(await page.locator('body').getAttribute('data-current-id'), fixture.fixtures[name].id);
    await page.locator('[data-review-claims] input[type=checkbox]').first().waitFor();
  };
  const badge = (page, claim) => page.locator('[data-review-claim]').filter({ has: page.locator(`input[name="claim_selection[${claim}][selected]"]`) });
  const choice = (page, claim) => page.locator(`input[name="claim_selection[${claim}][selected]"]`);
  const assertVisibleBounds = async (page, selector) => {
    await page.locator(selector).scrollIntoViewIfNeeded();
    const bounds = await page.locator(selector).evaluate(element => {
      const r = element.getBoundingClientRect();
      return { x: r.x, y: r.y, right: r.right, bottom: r.bottom, width: r.width, height: r.height, viewportWidth: innerWidth, viewportHeight: innerHeight };
    });
    assert.ok(bounds.width > 0 && bounds.height > 0, `${selector} has size`);
    assert.ok(bounds.x >= -1 && bounds.right <= bounds.viewportWidth + 1, `${selector} fits horizontally: ${JSON.stringify(bounds)}`);
    assert.ok(bounds.y >= -1 && bounds.bottom <= bounds.viewportHeight + 1, `${selector} fits vertically: ${JSON.stringify(bounds)}`);
  };
  const assertDockContained = async page => {
    const bounds = await page.locator('[data-review-dock]').evaluate(dock => {
      const rect = element => { const r = element.getBoundingClientRect(); return { top: r.top, bottom: r.bottom, left: r.left, right: r.right }; };
      return {
        dock: rect(dock), panel: rect(document.querySelector('[data-review-claims]')),
        helper: rect(document.querySelector('.review-claims-summary')),
        confirm: rect(dock.querySelector('[data-review-confirm]')),
      };
    });
    assert.ok(bounds.panel.bottom <= bounds.dock.top + 2, `Selection remains above the decision block: ${JSON.stringify(bounds)}`);
    assert.ok(bounds.helper.bottom <= bounds.panel.bottom - 1, `Helper stays inside selection panel: ${JSON.stringify(bounds)}`);
    assert.ok(bounds.confirm.top >= bounds.dock.top - 2 && bounds.confirm.bottom <= bounds.dock.bottom + 2, `Verdict stays inside action dock: ${JSON.stringify(bounds)}`);
  };
  const assertInitialClaims = async (page) => {
    const bounds = await page.locator('[data-review-claims]').evaluate(panel => {
      const legend = panel.querySelector('legend').getBoundingClientRect();
      const choice = [...panel.querySelectorAll('.review-claim-badge')].at(-1).getBoundingClientRect();
      const column = panel.closest('.review-case-column');
      const clip = column.getBoundingClientRect();
      const dock = document.querySelector('[data-review-dock]').getBoundingClientRect();
      return { top: legend.top, bottom: choice.bottom, clipTop: clip.top, clipBottom: Math.min(clip.bottom, dock.top, innerHeight), scroll: column.scrollTop, dockHeight: dock.height };
    });
    assert.equal(bounds.scroll, 0);
    assert.ok(bounds.top >= bounds.clipTop && bounds.bottom <= bounds.clipBottom, `First viewport ${JSON.stringify(bounds)}`);
    assert.ok(bounds.dockHeight <= 155, `Offline action fits the existing keypad rows ${JSON.stringify(bounds)}`);
  };
  let failure;
  try {
    const baseline = await snapshot();
    for (const [width, height] of [[1440, 900], [1280, 800], [915, 900]]) {
      const firstView = await (await context({ width, height })).newPage();
      await openCase(firstView, baseline);
      await assertInitialClaims(firstView);
      await firstView.screenshot({ path: path.join(output, `claims-initial-${width}x${height}.png`) });
    }
    const ctx = await context({ width: 1920, height: 1080 });
    const page = await ctx.newPage();
    await openCase(page, baseline);
    assert.deepEqual((await snapshot()).snapshot, baseline.snapshot, 'GET only reads the fixture');
    assert.equal(await page.locator('[data-review-claims]').count(), 1);
    assert.ok(await page.locator('[data-review-claim]').count() >= 8, 'Dense mixed case includes claims and behavior observations');
    assert.equal(await page.locator('[data-review-claim]').first().getAttribute('data-review-claim'), 'xss', 'Important claims lead the selector');
    assert.equal(await choice(page, 'xss').isChecked(), true);
    assert.match(await badge(page, 'xss').innerText(), /Bestätigt/);
    assert.equal(await choice(page, 'sql_injection').isChecked(), true);
    assert.match(await badge(page, 'sql_injection').innerText(), /Verdacht/);
    assert.equal(await choice(page, 'component:sql_error_observation').isChecked(), true);
    const manualClaim = page.locator('#manual-sql details');
    await page.locator('#review-main').focus();
    await page.keyboard.press('Meta+s');
    assert.equal(await manualClaim.evaluate(element => element.open), false);
    await page.keyboard.press('s');
    assert.equal(await manualClaim.evaluate(element => element.open), true);
    assert.equal(await page.locator('#manual-sql textarea').evaluate(element => element === document.activeElement), true);
    await manualClaim.locator('summary').click();
    await page.locator('#review-main').focus();
    assert.match(await badge(page, 'component:sql_error_observation').innerText(), /SQL-Fehler.*Beobachtet/s);
    assert.match(await badge(page, 'observation:input_reflected').innerText(), /Eingabe reflektiert/);
    assert.match(await page.locator('[data-review-claim-count]').innerText(), /^\d+\/\d+$/);
    const formData = await page.locator('#review-assessment-form').evaluate(form => [...new FormData(form).entries()]);
    assert.ok(formData.some(([key, value]) => key === 'claim_selection_version' && value === '1'));
    assert.ok(formData.some(([key, value]) => key === 'claim_selection_observation' && value === baseline.fixtures.claimSelection.claimObservationId));
    assert.ok(formData.some(([key, value]) => key === 'claim_selection[component:sql_error_observation][selected]' && value === '1'));
    assert.equal(formData.filter(([key]) => key.startsWith('claims[')).length, 0, 'Legacy editor does not submit conflicting fields');
    assert.equal(formData.filter(([key]) => key.startsWith('claim_selection[') && key.endsWith('[revision]')).length, await page.locator('[data-review-claim]').count(), 'Every offered row has a revision');
    await assertVisibleBounds(page, '[data-review-claims]');
    await assertDockContained(page);
    await page.screenshot({ path: path.join(output, 'claims-classic-1920x1080.png') });
    await page.setViewportSize({ width: 1440, height: 900 });
    await assertVisibleBounds(page, '[data-review-claims]');
    await assertDockContained(page);
    await page.screenshot({ path: path.join(output, 'claims-classic-de-1440x900.png') });
    for (const width of [960, 720]) {
      await page.setViewportSize({ width, height: 900 });
      await assertVisibleBounds(page, '[data-review-claims]');
      await assertDockContained(page);
      await page.screenshot({ path: path.join(output, `claims-classic-de-${width}x900.png`) });
    }
    await page.setViewportSize({ width: 1920, height: 1080 });

    await page.locator('[data-review-density-toggle]').click();
    assert.equal(await page.locator('body').getAttribute('data-review-density'), 'compact');
    assert.equal(await page.locator('[data-review-inspector]').evaluate(el => el.open), false, 'Inspector starts closed in focus mode');
    assert.equal(await page.locator('[data-review-claims]').isVisible(), true, 'Choices remain outside inspector');
    await assertVisibleBounds(page, '[data-review-claims]');
    await assertDockContained(page);
    await page.screenshot({ path: path.join(output, 'claims-focus-1920x1080.png') });
    await page.setViewportSize({ width: 1440, height: 900 });
    await assertVisibleBounds(page, '[data-review-claims]');
    await assertDockContained(page);
    await page.screenshot({ path: path.join(output, 'claims-focus-de-1440x900.png') });
    await page.locator('[data-review-queue] > summary').click();
    await assertVisibleBounds(page, '.review-queue-content');
    await page.keyboard.press('Escape');
    for (const width of [960, 720]) {
      await page.setViewportSize({ width, height: 900 });
      await assertVisibleBounds(page, '[data-review-claims]');
      await assertDockContained(page);
      await page.screenshot({ path: path.join(output, `claims-focus-de-${width}x900.png`) });
    }
    await page.setViewportSize({ width: 844, height: 390 });
    await page.locator('[data-review-queue] > summary').click();
    await page.locator('.review-filter-panel > summary').click();
    await assertVisibleBounds(page, '.review-queue-content');
    await page.locator('#review-kind').scrollIntoViewIfNeeded();
    await assertVisibleBounds(page, '#review-kind');
    await page.keyboard.press('Escape');
    await page.setViewportSize({ width: 390, height: 844 });
    await assertVisibleBounds(page, '[data-review-claims]');
    await assertDockContained(page);
    await page.screenshot({ path: path.join(output, 'claims-focus-390x844.png') });
    await page.locator('#review-main').focus();
    await page.keyboard.press('m');
    await page.locator('[data-review-density-toggle]').click();
    await assertVisibleBounds(page, '[data-review-claims]');
    await assertDockContained(page);
    await page.screenshot({ path: path.join(output, 'claims-classic-390x844.png') });
    await page.setViewportSize({ width: 1920, height: 1080 });

    const englishCtx = await context({ width: 1440, height: 900 });
    await englishCtx.addCookies([{ name: 'lbb_locale', value: 'en', url: origin }]);
    const englishPage = await englishCtx.newPage();
    await openCase(englishPage, baseline, 'claimSelectionKeyboard', 'claimSelection');
    assert.match(await englishPage.locator('[data-review-claims] legend').innerText(), /Choose findings.*selected/);
    assert.match(await badge(englishPage, 'component:sql_error_observation').innerText(), /SQL error.*Observed/s);
    assert.match(await badge(englishPage, 'observation:input_reflected').innerText(), /Input reflected/);
    assert.match(await englishPage.locator('.review-claims-summary').innerText(), /Suspected stays suspected/);
    await assertVisibleBounds(englishPage, '[data-review-claims]');
    await assertDockContained(englishPage);
    await englishPage.screenshot({ path: path.join(output, 'claims-classic-en-1440x900.png') });
    await englishPage.locator('[data-review-density-toggle]').click();
    await assertVisibleBounds(englishPage, '[data-review-claims]');
    await assertDockContained(englishPage);
    await englishPage.screenshot({ path: path.join(output, 'claims-focus-en-1440x900.png') });

    const skipCtx = await context({ width: 1280, height: 800 });
    const skipPage = await skipCtx.newPage();
    await openCase(skipPage, baseline);
    await choice(skipPage, 'error_disclosure').uncheck();
    await choice(skipPage, 'component:sql_error_observation').uncheck();
    await skipPage.locator('[data-review-skip]').click();
    await skipPage.waitForFunction(id => document.body.dataset.currentId !== id, baseline.fixtures.claimSelection.id);
    assert.deepEqual((await snapshot()).snapshot, baseline.snapshot, 'Skip ignores edited choices and does not write claims or rule hints');

    await choice(page, 'error_disclosure').uncheck();
    await choice(page, 'component:sql_error_observation').uncheck();
    assert.equal(await choice(page, 'xss').isChecked(), true);
    await page.locator('input[name="claim_selection[xss][revision]"]').evaluate(input => { input.value = '999'; });
    await page.locator('[data-review-confirm]').click();
    await page.locator('[data-review-error]').waitFor();
    assert.equal(await page.locator('body').getAttribute('data-current-id'), baseline.fixtures.claimSelection.id, 'Validation error retains card');
    assert.equal(await choice(page, 'error_disclosure').isChecked(), false, 'Validation replay retains deselection');
    assert.equal(await choice(page, 'component:sql_error_observation').isChecked(), false);
    assert.equal(await choice(page, 'xss').isChecked(), true);
    assert.deepEqual((await snapshot()).snapshot, baseline.snapshot, 'Invalid revision leaves database unchanged');
    await page.locator('[data-review-confirm]').click();
    await page.waitForFunction(id => document.body.dataset.currentId !== id, baseline.fixtures.claimSelection.id);
    const saved = (await snapshot()).snapshot;
    const findingId = baseline.fixtures.claimSelection.id;
    assert.ok(saved.finding_assessment.some(row => row.finding_id === findingId && row.assessment === 'confirmed'), 'Case verdict saved');
    assert.ok(saved.finding_claim.some(row => row.finding_id === findingId && row.claim === 'xss' && row.state === 'confirmed'), 'Checked historical certainty stays confirmed');
    assert.ok(saved.finding_claim.some(row => row.finding_id === findingId && row.claim === 'sql_injection' && row.state === 'suspected'), 'Checked suspicion stays suspected');
    assert.ok(saved.finding_claim.some(row => row.finding_id === findingId && row.claim === 'error_disclosure' && row.state === 'rejected'), 'Unchecked proposal is rejected for this case');
    assert.ok(saved.cribrum_review_selection.some(row => row.finding_id === findingId && row.option_key === 'component:sql_error_observation' && Number(row.selected) === 0), 'SQL-error observation is separately deselected');
    assert.ok(saved.cribrum_rule_review_hint.some(row => row.finding_id === findingId && row.claim === 'error_disclosure' && row.status === 'pending'), 'Deselected proposal queues a rule-review hint');

    const keyboardCtx = await context({ width: 1280, height: 800 });
    const keyboardPage = await keyboardCtx.newPage();
    await openCase(keyboardPage, baseline, 'claimSelectionKeyboard', 'claimSelection');
    const keyboardChoice = choice(keyboardPage, 'error_disclosure');
    const number = await keyboardChoice.getAttribute('aria-keyshortcuts');
    assert.match(number, /^[1-9]$/, 'An eligible finding has a number key');
    assert.equal(await keyboardChoice.isChecked(), true);
    await assertInitialClaims(keyboardPage);
    await keyboardPage.locator('#review-main').focus({ preventScroll: true });
    await keyboardPage.keyboard.press(number);
    assert.equal(await keyboardChoice.isChecked(), false, 'Number key deselects the matching finding');
    await keyboardPage.setViewportSize({ width: 1280, height: 500 });
    const beforeHiddenVerdict = (await snapshot()).snapshot;
    await keyboardPage.locator('[data-review-inspector]').evaluate(inspector => {
      inspector.open = true;
      const column = inspector.closest('.review-case-column');
      column.scrollTop = column.scrollHeight;
    });
    await keyboardPage.locator('#review-main').focus({ preventScroll: true });
    await keyboardPage.keyboard.press('ArrowRight');
    assert.equal(await keyboardPage.locator('[data-review-claims] legend').evaluate(legend => document.activeElement === legend), true);
    assert.deepEqual((await snapshot()).snapshot, beforeHiddenVerdict, 'First verdict shortcut reveals clipped claims without saving');
    const lastSelected = keyboardPage.locator('[data-review-claim]:has(input:checked)').last();
    assert.equal(await lastSelected.evaluate(row => {
      const bottom = Math.min(innerHeight, row.closest('.review-case-column').getBoundingClientRect().bottom,
        document.querySelector('[data-review-dock]').getBoundingClientRect().top);
      return row.getBoundingClientRect().bottom > bottom;
    }), true, 'A checked finding is still clipped after the first shortcut');
    let keyboardPosts = 0;
    keyboardPage.on('request', request => { if (request.method() === 'POST') keyboardPosts++; });
    await keyboardPage.keyboard.press('ArrowRight');
    assert.equal(await keyboardPage.locator('body').getAttribute('data-current-id'), baseline.fixtures.claimSelectionKeyboard.id);
    assert.equal(keyboardPosts, 0, 'A second shortcut cannot save with previously unseen selected findings');
    for (const row of await keyboardPage.locator('[data-review-claim]:has(input:checked)').all()) {
      await row.evaluate(element => element.scrollIntoView({ block: 'center' }));
      await keyboardPage.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
    }
    await keyboardPage.locator('#review-main').focus({ preventScroll: true });
    await keyboardPage.keyboard.press('ArrowRight');
    await keyboardPage.waitForFunction(id => document.body.dataset.currentId !== id, baseline.fixtures.claimSelectionKeyboard.id);
    const keyboardSaved = (await snapshot()).snapshot;
    assert.ok(keyboardSaved.finding_claim.some(row => row.finding_id === baseline.fixtures.claimSelectionKeyboard.id && row.claim === 'error_disclosure' && row.state === 'rejected'), 'Keyboard right submits visible deselection');

    const swipeCtx = await context({ width: 1280, height: 800 }, { hasTouch: true });
    const swipePage = await swipeCtx.newPage();
    await openCase(swipePage, baseline, 'claimSelectionSwipe', 'claimSelectionKeyboard');
    await choice(swipePage, 'error_disclosure').uncheck();
    const swipeInspector = swipePage.locator('[data-review-inspector]');
    if (!await swipeInspector.evaluate(element => element.open)) {
      await swipeInspector.locator(':scope > summary').click();
    }
    const strip = swipePage.locator('[data-review-gesture]');
    await strip.scrollIntoViewIfNeeded();
    const box = await strip.boundingBox();
    assert.ok(box && box.width >= 220, 'Swipe target is visible');
    const cdp = await swipeCtx.newCDPSession(swipePage);
    const x = box.x + box.width / 2 - 110, y = box.y + box.height / 2;
    await cdp.send('Input.dispatchTouchEvent', { type: 'touchStart', touchPoints: [{ x, y }] });
    await cdp.send('Input.dispatchTouchEvent', { type: 'touchMove', touchPoints: [{ x: x + 110, y }] });
    await cdp.send('Input.dispatchTouchEvent', { type: 'touchMove', touchPoints: [{ x: x + 220, y }] });
    await cdp.send('Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] });
    await cdp.detach();
    await swipePage.waitForFunction(id => document.body.dataset.currentId !== id, baseline.fixtures.claimSelectionSwipe.id);
    const swipeSaved = (await snapshot()).snapshot;
    assert.ok(swipeSaved.finding_claim.some(row => row.finding_id === baseline.fixtures.claimSelectionSwipe.id && row.claim === 'error_disclosure' && row.state === 'rejected'), 'Swipe right submits visible deselection');

    const nativeCtx = await context({ width: 390, height: 844 }, { javaScriptEnabled: false });
    const nativePage = await nativeCtx.newPage();
    await openCase(nativePage, baseline, 'claimSelectionNoJs', 'claimSelectionSwipe');
    await choice(nativePage, 'error_disclosure').uncheck();
    await nativePage.locator('[data-review-confirm]').click();
    assert.notEqual(await nativePage.locator('body').getAttribute('data-current-id'), baseline.fixtures.claimSelectionNoJs.id);
    const nativeSaved = (await snapshot()).snapshot;
    assert.ok(nativeSaved.finding_claim.some(row => row.finding_id === baseline.fixtures.claimSelectionNoJs.id && row.claim === 'error_disclosure' && row.state === 'rejected'), 'Native no-JS form submits dock checkbox');
    assert.equal(outside.length, 0, 'No external requests');
    assert.deepEqual(errors, [], 'No browser errors');
    console.log('PASS mixed Review choices, classic/focus responsive layout, native form, keyboard, swipe, skip, error replay, saved certainty and rule hint');
  } catch (error) { failure = error; throw error; }
  finally {
    await Promise.allSettled(contexts.map(ctx => ctx.close()));
    await api.dispose();
    await browser.close();
    if (failure) console.error('Screenshots in ' + output);
  }
})().catch(error => { console.error(error); process.exitCode = 1; });
