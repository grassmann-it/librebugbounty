/* Isolated fixtures only; see run_review.py. All outside requests are blocked. */
'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs/promises');
const path = require('node:path');
const { chromium, request } = require('../../playwright-worker/node_modules/playwright');
const base = process.env.STUDIO_BROWSER_BASE || 'http://web:8095';
const origin = new URL(base).origin;
const output = process.env.STUDIO_BROWSER_OUTPUT || '/tmp/librebugbounty-review-focus';
assert.ok(['web', 'localhost', '127.0.0.1'].includes(new URL(base).hostname));

(async () => {
  await fs.mkdir(output, { recursive: true });
  const browser = await chromium.launch({ headless: true });
  const contexts = [], errors = [], outside = [], checks = [], metrics = [];
  let page;
  const mark = (text) => { checks.push(text); console.log('PASS ' + text); };
  const context = async (options = {}) => {
    const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 }, serviceWorkers: 'block', ...options });
    contexts.push(ctx);
    ctx.setDefaultTimeout(10000);
    ctx.on('page', p => p.on('pageerror', e => errors.push(e.message)));
    await ctx.route('**/*', route => {
      // Keep this suite on the normal save path; queued saves have their own suite.
      if (new URL(route.request().url()).pathname === '/js/studio-review-queue.js') return route.abort();
      if (new URL(route.request().url()).origin === origin) return route.continue();
      outside.push(route.request().url()); return route.abort();
    });
    return ctx;
  };
  const snap = async () => {
    const response = await request.newContext();
    try { const r = await response.get(origin + '/__studio_review_fixture'); assert.equal(r.status(), 200); const data = await r.json(); assert.equal(data.isolated, true); return data; }
    finally { await response.dispose(); }
  };
  const resetSkips = async ctx => {
    const result = await ctx.request.delete(origin + '/__studio_review_fixture');
    assert.equal(result.status(), 204);
  };
  const idle = async p => p.waitForFunction(() => document.body.dataset.reviewSubmitting !== 'true' && document.body.dataset.reviewArriving !== 'true');
  const id = p => p.locator('body').getAttribute('data-current-id');
  const focus = p => p.locator('#review-main').focus();
  const enterCompact = async p => {
    await p.locator('[data-review-density-toggle]').click();
    assert.equal(await p.locator('body').getAttribute('data-review-density'), 'compact');
  };
  const image = p => p.locator('[data-review-shot]:not([hidden]) [data-review-image]');
  const openMenu = async p => {
    if (await p.locator('[data-review-menu]').evaluate(e => e.open)) return;
    if (await p.locator('body').getAttribute('data-review-chrome-hidden') === 'true') {
      await focus(p);
      await p.keyboard.press('m');
    } else {
      await p.locator('[data-review-menu] > summary').click();
    }
  };
  const openDetails = async p => {
    if (await p.locator('[data-review-inspector]').evaluate(e => e.open)) return;
    if (await p.locator('body').getAttribute('data-review-density') === 'compact') { await focus(p); await p.keyboard.press('i'); }
    else await p.locator('[data-review-inspector] > summary').click();
  };
  const toggleChrome = async p => { await focus(p); await p.keyboard.press('h'); };
  const closeDetails = async p => { if (await p.locator('[data-review-inspector]').evaluate(e => e.open)) await p.keyboard.press('Escape'); };
  const openReset = async p => {
    await openMenu(p);
    await p.locator('.review-reset > summary').click();
    const form = p.locator('[data-review-reset-form]');
    await form.locator('[name="confirm_reset"]').check();
    return form.locator('button');
  };
  const change = async (p, trigger) => {
    const before = await id(p); await trigger();
    await p.waitForFunction(previous => document.body.dataset.currentId !== previous, before);
    await idle(p);
  };
  const baseline = await snap(); const f = baseline.fixtures;
  let failure;
  try {
    const legacyContext = await context();
    await legacyContext.addInitScript(fixtureOrigin => {
      if (location.origin === fixtureOrigin && !sessionStorage.getItem('lbb.review.density')) {
        sessionStorage.setItem('lbb.review.focus', JSON.stringify({ active: true, hidden: false, pinned: true }));
      }
    }, origin);
    page = await legacyContext.newPage();
    await page.goto(origin + '/review');
    assert.equal(await page.locator('body').getAttribute('data-review-density'), 'compact');
    assert.deepEqual(await page.evaluate(() => JSON.parse(sessionStorage.getItem('lbb.review.density'))), { compact: true, hidden: false });
    assert.equal(await page.evaluate(() => sessionStorage.getItem('lbb.review.focus')), null);
    await page.reload();
    assert.equal(await page.locator('body').getAttribute('data-review-density'), 'compact');
    await page.close();
    mark('A stored Focus preference migrates to Compact and survives reload');

    for (const locale of ['de', 'en']) {
      const ctx = await context();
      await ctx.addCookies([{ name: 'lbb_locale', value: locale, url: origin }]);
      page = await ctx.newPage();
      await page.goto(origin + '/review');
      await image(page).evaluate(img => img.decode());
      const density = page.locator('[data-review-density-toggle]');
      const menu = page.locator('[data-review-menu]');
      const inspector = page.locator('[data-review-inspector]');
      const header = page.locator('[data-studio-header]');
      const children = await page.locator('[data-review-card]').evaluate(element =>
        [...element.firstElementChild.children].map(node => node.tagName));
      assert.deepEqual(children, ['SECTION', 'ASIDE', 'SECTION']);
      assert.equal(await density.getAttribute('aria-pressed'), 'false');
      assert.equal(await density.getAttribute('aria-keyshortcuts'), 'f');
      assert.match(await density.innerText(), locale === 'de' ? /Kompakt/ : /Compact/);
      assert.equal(await header.isVisible(), true);
      assert.equal(await page.locator('.lbb-product-bar').isVisible(), true);
      assert.equal(await page.locator('[data-review-viewer-tools]').isVisible(), true);
      assert.equal(await page.locator('[data-review-chrome-toggle]').isVisible(), false);
      await toggleChrome(page);
      assert.equal(await page.locator('body').getAttribute('data-review-chrome-hidden'), 'false');
      const fullWidth = (await page.locator('.review-evidence').boundingBox()).width;
      await focus(page);
      await page.keyboard.press('i');
      assert.equal(await inspector.evaluate(el => el.open), true);
      assert.equal((await page.locator('.review-evidence').boundingBox()).width, fullWidth, 'Details leave the evidence column in place');
      await page.reload();
      assert.equal(await inspector.evaluate(el => el.open), true, 'Details preference survives reload');
      await inspector.locator(':scope > summary').click();
      assert.equal(await inspector.evaluate(el => el.open), false);
      await page.locator('[data-review-queue] > summary').click();
      await page.locator('.review-filter-panel > summary').click();
      assert.equal(await page.locator('#review-kind').isVisible(), true);
      await page.keyboard.press('Escape');
      assert.equal(await page.locator('[data-review-queue]').evaluate(el => el.open), false);

      await focus(page);
      await page.keyboard.press('m');
      assert.equal(await menu.evaluate(el => el.open), true);
      assert.equal(await menu.locator(':scope > summary').evaluate(el => el === document.activeElement), true);
      await page.keyboard.press('Escape');
      assert.equal(await menu.evaluate(el => el.open), false);
      assert.equal(await page.locator('#review-main').evaluate(el => el === document.activeElement), true);
      await menu.locator(':scope > summary').focus();
      await page.keyboard.press('Enter');
      await page.keyboard.press('Enter');
      assert.equal(await menu.evaluate(el => el.open), false, 'Native Enter toggles More without skipping');
      assert.equal(await id(page), f.main.id);
      await openMenu(page);
      await page.mouse.click(720, 420);
      assert.equal(await menu.evaluate(el => el.open), false, 'Outside click closes More');

      if (await page.evaluate(() => Boolean(navigator.clipboard))) {
        await ctx.grantPermissions(['clipboard-read', 'clipboard-write'], { origin });
      }
      await focus(page);
      await page.keyboard.press('c');
      await page.waitForFunction(() => Boolean(document.querySelector('[data-review-copy-status]').textContent));
      assert.match(await page.locator('[data-review-copy-status]').innerText(), locale === 'de' ? /URL kopiert/ : /URL copied/);
      if (await page.evaluate(() => Boolean(navigator.clipboard))) {
        assert.equal(await page.evaluate(() => navigator.clipboard.readText()), f.main.url);
      }

      const currentFigure = page.locator('[data-review-shot]:not([hidden])');
      const nativePlacement = await currentFigure.evaluate(node => node.getAttribute('data-review-shot'));
      await page.screenshot({ path: path.join(output, `${locale}-normal-1440.png`) });
      await enterCompact(page);
      assert.equal(await header.isVisible(), false);
      assert.equal(await page.locator('.lbb-product-bar').isVisible(), false);
      assert.equal(await page.locator('[data-review-chrome-toggle]').isVisible(), true);
      assert.equal((await page.locator('.review-evidence').boundingBox()).width, fullWidth);
      assert.equal(await currentFigure.getAttribute('data-review-shot'), nativePlacement);
      assert.equal(await currentFigure.locator(':scope > figcaption').isVisible(), true);
      await openDetails(page);
      await page.locator('.review-basis > summary').click();
      const basis = page.locator('#review-evidence-basis');
      await basis.selectOption(f.main.olderEvidenceId);
      await basis.focus();
      await page.keyboard.press('f');
      assert.equal(await density.getAttribute('aria-pressed'), 'true', 'F is native in fields');
      await page.evaluate(() => {
        const field = document.createElement('textarea');
        field.id = 'test-typing';
        document.querySelector('[data-review-inspector] .review-source').append(field);
        field.focus();
      });
      await page.keyboard.type('fmihc1');
      assert.equal(await page.locator('#test-typing').inputValue(), 'fmihc1');
      assert.equal(await page.locator('#review-evidence-basis').inputValue(), f.main.olderEvidenceId);
      assert.equal(await menu.evaluate(el => el.open), false);
      await page.locator('#test-typing').evaluate(el => el.remove());
      await closeDetails(page);
      await page.locator('[data-review-zoom="actual"]').click();
      for (let i = 0; i < 3; i++) {
        await page.keyboard.press('f');
        assert.equal(await page.locator('.review-image-link').first().getAttribute('role'), 'region');
        assert.equal(await basis.inputValue(), f.main.olderEvidenceId);
        await page.keyboard.press('f');
      }
      await page.keyboard.down('f'); await page.keyboard.down('f'); await page.keyboard.up('f');
      assert.equal(await density.getAttribute('aria-pressed'), 'false', 'Held F toggles once');
      await page.reload();
      assert.equal(await density.getAttribute('aria-pressed'), 'false');
      await enterCompact(page);
      await page.reload();
      assert.equal(await density.getAttribute('aria-pressed'), 'true');

      for (const [width, height] of [[1440, 900], [1024, 600], [960, 900], [844, 390], [390, 844]]) {
        await page.setViewportSize({ width, height });
        await page.waitForFunction(() => {
          const img = document.querySelector('[data-review-shot]:not([hidden]) img');
          const viewport = img.closest('[data-review-image-link]');
          const ratio = Math.min(viewport.clientWidth / img.naturalWidth, viewport.clientHeight / img.naturalHeight);
          return Math.abs(img.getBoundingClientRect().width - img.naturalWidth * ratio) < 2;
        });
        const geometry = await page.evaluate(() => {
          const rect = selector => document.querySelector(selector).getBoundingClientRect().toJSON();
          return { image: rect('[data-review-shot]:not([hidden]) img'), dock: rect('[data-review-dock]'),
            tools: rect('[data-review-image-tools]'), scrollWidth: document.documentElement.scrollWidth };
        });
        assert.ok(geometry.scrollWidth <= width);
        assert.ok(geometry.dock.bottom <= height + 1, 'Sticky decisions fit inside the viewport');
        if (width === 390) assert.ok(geometry.dock.height <= 140);
        assert.ok(geometry.tools.right <= geometry.dock.left + 1 || geometry.tools.bottom <= geometry.dock.top + 1,
          'Zoom never collides with the decision controls');
        metrics.push({ locale, width, height, ...geometry });
      }
      await page.setViewportSize({ width: 1440, height: 900 });
      await toggleChrome(page);
      assert.equal(await page.locator('[data-review-dock]').isVisible(), false);
      assert.equal(await page.locator('[data-review-chrome-toggle]').isVisible(), true);
      await page.keyboard.press('f');
      assert.equal(await page.locator('[data-review-dock]').isVisible(), true);
      await page.keyboard.press('f');
      assert.equal(await page.locator('[data-review-dock]').isVisible(), false);
      await page.keyboard.press('Escape');
      assert.equal(await page.locator('[data-review-dock]').isVisible(), true);

      await page.locator('[data-review-zoom="actual"]').click();
      let b = await image(page).boundingBox();
      assert.equal(Math.round(b.width), 960);
      assert.equal(Math.round(b.height), 540);
      for (let i = 0; i < 3; i++) await page.locator('[data-review-zoom="in"]').click();
      b = await image(page).boundingBox();
      assert.ok(b.width > 1440);
      await page.mouse.move(740, 420);
      await page.mouse.down();
      await page.mouse.move(500, 470, { steps: 8 });
      await page.mouse.up();
      assert.ok((await image(page).boundingBox()).x < b.x - 100);
      await page.locator('.review-image-link').first().focus();
      await page.keyboard.press('ArrowRight');
      assert.equal(await id(page), f.main.id, 'Pan keys never vote');
      await page.locator('[data-review-zoom="fit"]').click();
      await page.locator(`[data-review-shot-link="${f.main.missingEvidenceId}"]`).click();
      assert.equal(await page.locator('[data-review-viewer-tools]').isVisible(), false);
      await page.locator(`[data-review-shot-link="${f.main.olderEvidenceId}"]`).click();
      await page.locator('[data-review-viewer-tools]').waitFor({ state: 'visible' });
      assert.equal(await page.evaluate(() => window.__reviewFixtureExecuted), undefined);
      await page.close();
      mark(`${locale}: shared two-column controls, M/I/C/F/H, persistence, touch-width layout, zoom and image selection`);
    }
    // Upcoming image requests may warm evidence only: never speculative review GETs.
    let preloadOrder = f._expect.readyOrder;
    for (const mode of ['classic', 'focus']) {
      const pc = await context();
      await pc.addInitScript(() => {
        const NativeImage = window.Image;
        window.__speculated = [];
        window.Image = function(...args) { const img = new NativeImage(...args); window.__speculated.push(img); return img; };
        window.Image.prototype = NativeImage.prototype;
      });
      const pp = await pc.newPage(); page = pp;
      const requested = [];
      pp.on('request', r => requested.push({ url: r.url(), method: r.method() }));
      await pp.goto(origin + '/review');
      assert.equal(await id(pp), preloadOrder[0]);
      if (mode === 'focus') await enterCompact(pp);
      const hints = await pp.locator('[data-review-preloads]').evaluate(el => JSON.parse(el.dataset.reviewPreloads));
      assert.equal(hints.length, 5);
      await pp.waitForFunction(count => window.__speculated.length === count && window.__speculated.every(img => img.complete && img.naturalWidth > 0), hints.length);
      assert.equal(await pp.evaluate(hints => {
        const build = (hint) => {
          const doc = document.implementation.createHTMLDocument();
          const shell = doc.createElement('div'); shell.dataset.reviewShell = '';
          const figure = doc.createElement('figure'); figure.dataset.reviewShot = hint.evidenceId;
          const img = doc.createElement('img'); img.loading = 'lazy'; img.dataset.reviewImage = '';
          img.dataset.reviewSha256 = hint.sha256; img.src = hint.url;
          figure.append(img); shell.append(figure); doc.body.append(shell);
          return window.LibreReviewPreload.importShell(doc).querySelector('img');
        };
        const hint = hints[0];
        for (const changed of [{ ...hint, evidenceId: 'changed' }, { ...hint, sha256: 'changed' }, { ...hint, url: hints[1].url }]) {
          if (window.__speculated.includes(build(changed))) return false;
        }
        const now = Date.now;
        try {
          Date.now = () => now() + 60001;
          return !window.__speculated.includes(build(hint));
        } finally { Date.now = now; }
      }, hints), true, 'Fresh evidence ID, path and hash must all match; images older than one minute are not reused');
      assert.equal(requested.filter(r => new URL(r.url).pathname === '/review').length, 1, 'No speculative trail-changing GET');
      assert.equal(requested.filter(r => r.method === 'POST').length, 0);
      for (const hint of hints) assert.equal(requested.filter(r => r.url === origin + hint.url).length, 1);
      assert.deepEqual((await snap()).snapshot, baseline.snapshot, 'Preloading never creates assessments, jobs or rechecks');
      await pp.evaluate(() => { window.__firstPreload = window.__speculated[0]; window.__secondPreload = window.__speculated[1]; });
      await change(pp, () => pp.locator('[data-review-skip]').click());
      assert.equal(await id(pp), preloadOrder[1]);
      assert.equal(await image(pp).evaluate(img => img === window.__firstPreload && img.complete && img.naturalWidth > 0), true, 'Use the exact decoded node, not just its URL');
      await change(pp, () => pp.locator('[data-review-skip]').click());
      assert.equal(await id(pp), preloadOrder[2]);
      assert.equal(await image(pp).evaluate(img => img === window.__secondPreload), true, 'Keep the second hint across card lifecycles');
      for (const hint of hints) assert.equal(requested.filter(r => r.url === origin + hint.url).length, 1, 'No second artifact fetch on arrival');
      assert.equal(await image(pp).getAttribute('alt') !== '', true, 'Fresh image semantics survive adoption');
      assert.equal(await pp.locator('[data-review-back]').isEnabled(), true);
      assert.deepEqual((await snap()).snapshot, baseline.snapshot, 'Preloading and Skip leave all stored case data unchanged');
      await pp.waitForTimeout(600);
      assert.ok(await pp.evaluate(() => window.__speculated.filter(img => !img.isConnected && !img.hasAttribute('alt') && img.hasAttribute('src')).length <= 5), 'Retain at most five speculative images');
      await pp.goto(origin + '/review?images=missing');
      assert.deepEqual(await pp.locator('[data-review-preloads]').evaluate(el => JSON.parse(el.dataset.reviewPreloads)), []);
      await pp.close();
      mark(mode + ': next five screenshots decoded before action, reused without refetch, bounded and trail-neutral');
      preloadOrder = [...preloadOrder.slice(2), ...preloadOrder.slice(0, 2)];
    }

    // One in-flight preload is transferred, not cancelled/restarted on a quick vote.
    const pendingContext = await context();
    await resetSkips(pendingContext);
    const pendingPage = await pendingContext.newPage(); page = pendingPage;
    let pendingRequests = 0, pendingSecondRequests = 0, pendingRelease;
    pendingPage.on('request', r => { if (r.url().includes('/artifacts/' + f.readyUnchecked.id + '/')) pendingSecondRequests++; });
    const pendingGate = new Promise(resolve => { pendingRelease = resolve; });
    await pendingPage.route(`**/artifacts/${f.readyError.id}/**`, async route => { pendingRequests++; await pendingGate; await route.continue(); });
    try {
      await pendingPage.goto(origin + '/review'); await enterCompact(pendingPage);
      for (let i = 0; i < 200 && !pendingRequests; i++) await pendingPage.waitForTimeout(20);
      assert.equal(pendingRequests, 1, 'First upcoming image starts while current case is displayed');
      await pendingPage.waitForTimeout(250);
      assert.equal(pendingSecondRequests, 0, 'Only one speculative download is active');
      await pendingPage.locator('[data-review-skip]').click();
      await pendingPage.waitForFunction(() => document.querySelector('[data-review-network]')?.hidden === false);
      assert.equal(await id(pendingPage), f.main.id);
      assert.equal(pendingRequests, 1, 'Adopt the existing request during next-image preparation');
      pendingRelease();
      await pendingPage.waitForFunction(previous => document.body.dataset.currentId !== previous, f.main.id);
      await idle(pendingPage);
      assert.equal(await id(pendingPage), f.readyError.id);
      assert.equal(pendingRequests, 1);
    } finally { pendingRelease(); await pendingPage.close(); }
    mark('In-flight preload survives a quick action without a duplicate image request');

    const guardedContext = await context();
    await resetSkips(guardedContext);
    await guardedContext.addInitScript(() => {
      const connection = new EventTarget(); connection.saveData = true;
      Object.defineProperty(navigator, 'connection', { value: connection });
      window.__testHidden = true;
      Object.defineProperty(document, 'hidden', { get: () => window.__testHidden });
    });
    const gp = await guardedContext.newPage(); page = gp;
    let guardedRequests = 0;
    gp.on('request', r => { if (r.url().includes('/artifacts/' + f.readyError.id + '/')) guardedRequests++; });
    await gp.goto(origin + '/review');
    await gp.waitForTimeout(600); assert.equal(guardedRequests, 0);
    await gp.evaluate(() => { window.__testHidden = false; document.dispatchEvent(new Event('visibilitychange')); });
    await gp.waitForTimeout(600); assert.equal(guardedRequests, 0, 'Save-Data suppresses speculation');
    await gp.evaluate(() => { navigator.connection.saveData = false; navigator.connection.effectiveType = '2g'; navigator.connection.dispatchEvent(new Event('change')); });
    await gp.waitForTimeout(600); assert.equal(guardedRequests, 0, 'Very slow connections suppress speculation');
    await gp.evaluate(() => { navigator.connection.effectiveType = '4g'; navigator.connection.dispatchEvent(new Event('change')); });
    for (let i = 0; i < 200 && !guardedRequests; i++) await gp.waitForTimeout(20);
    assert.equal(guardedRequests, 1);
    await gp.close();
    mark('Background tabs and Save-Data pause speculative downloads; visibility/connection changes resume them');

    const failedContext = await context(); const fp = await failedContext.newPage(); page = fp;
    let failedRequests = 0;
    await fp.route(`**/artifacts/${f.readyError.id}/**`, async route => {
      failedRequests++;
      if (failedRequests === 1) await route.abort(); else await route.continue();
    });
    await fp.goto(origin + '/review');
    for (let i = 0; i < 200 && !failedRequests; i++) await fp.waitForTimeout(20);
    await fp.waitForTimeout(600);
    assert.equal(failedRequests, 1, 'Failed preloads never retry in a loop');
    await change(fp, () => fp.locator('[data-review-skip]').click());
    await image(fp).evaluate(img => img.decode());
    assert.equal(failedRequests, 2, 'Actual arrival can load a failed speculative image normally');
    await fp.close();
    assert.deepEqual((await snap()).snapshot, baseline.snapshot);
    mark('Failed speculative images fall back to a normal read; all preload tests remain read-only');

    const touch=await context({viewport:{width:375,height:812},hasTouch:true,isMobile:true});
    await resetSkips(touch);
    const tp=await touch.newPage();await tp.goto(origin+'/review');await enterCompact(tp);await image(tp).evaluate(img=>img.decode());
    const cdp=await touch.newCDPSession(tp);
    const imageBox=await image(tp).boundingBox();
    const fitted=imageBox.width, y=imageBox.y+imageBox.height/2;
    await cdp.send('Input.dispatchTouchEvent',{type:'touchStart',touchPoints:[{x:135,y,id:1},{x:235,y,id:2}]});
    await cdp.send('Input.dispatchTouchEvent',{type:'touchMove',touchPoints:[{x:60,y,id:1},{x:315,y,id:2}]});
    await cdp.send('Input.dispatchTouchEvent',{type:'touchEnd',touchPoints:[]});
    assert.ok((await image(tp).boundingBox()).width>fitted*1.5,'Pinch enlarges the screenshot');
    assert.equal(await id(tp),f.main.id);
    assert.deepEqual((await snap()).snapshot,baseline.snapshot,'All viewing operations are read-only');
    mark('Touch pinch zoom changes only the image viewport, never case data');

    // An interrupted visual effect must never strand the newly installed card.
    const motionContext=await context();
    await motionContext.addInitScript(() => Object.defineProperty(navigator, 'connection', { value: { saveData: true, addEventListener() {} }, configurable: true }));
    const mp=await motionContext.newPage(); page=mp;
    await mp.goto(origin+'/review'); await enterCompact(mp);
    await mp.evaluate(()=>{
      window.__motionCalls=0;
      const animate=Element.prototype.animate;
      Element.prototype.animate=function(...args){
        window.__motionCalls++;
        const animation=animate.apply(this,args);
        animation.play=()=>{}; // Keep the arrival paused until its cancellation.
        return animation;
      };
    });
    for (const cancel of ['focus', 'resize', 'reduced']) {
      const previous=await id(mp);
      await mp.locator('[data-review-skip]').click();
      await mp.waitForFunction(()=>document.body.dataset.reviewArriving==='true'&&document.querySelector('.review-image-arriving'));
      assert.notEqual(await id(mp),previous);
      if(cancel==='focus') await mp.keyboard.press('f');
      if(cancel==='resize') await mp.setViewportSize({width:1360,height:850});
      if(cancel==='reduced') await mp.emulateMedia({reducedMotion:'reduce'});
      await idle(mp);
      assert.equal(await mp.locator('.review-transition-layer, .review-image-arriving').count(),0);
      assert.equal(await mp.locator('body').getAttribute('data-review-transition'),null);
      assert.equal(await mp.locator('[data-review-confirm]').isEnabled(),true);
      if(cancel==='focus') await mp.keyboard.press('f');
      if(cancel==='reduced') await mp.emulateMedia({reducedMotion:'no-preference'});
    }
    const motionCalls=await mp.evaluate(()=>window.__motionCalls);
    let slowRequested=false, releaseSlow;
    const slowGate=new Promise(resolve=>{releaseSlow=resolve;});
    await mp.route('**/artifacts/**',async route=>{slowRequested=true;await slowGate;await route.abort();});
    try {
      const previous=await id(mp);
      await mp.locator('[data-review-skip]').click();
      for(let i=0;i<200&&!slowRequested;i++) await mp.waitForTimeout(20);
      assert.ok(slowRequested);
      await mp.waitForFunction(previous=>document.body.dataset.currentId!==previous,previous,{timeout:5000});
      await idle(mp);
      assert.equal(await mp.evaluate(()=>window.__motionCalls),motionCalls,'Slow decode falls back without an empty-image animation');
      assert.equal(await mp.locator('.review-transition-layer').count(),0);
    } finally { releaseSlow(); }
    await mp.locator('[data-review-image-warning]').waitFor();
    await mp.unroute('**/artifacts/**'); await mp.close();
    assert.deepEqual((await snap()).snapshot,baseline.snapshot,'Cancellation and slow-image fallback never assess a case');
    mark('Focus/resize/reduced-motion cancel cleanly; bounded slow/broken-image fallback keeps review usable');

    // Hold a real POST before the server handles it: no optimistic exit or duplicate write.
    const ctx=await context();
    await resetSkips(ctx);
    await ctx.addInitScript(() => Object.defineProperty(navigator, 'connection', { value: { saveData: true, addEventListener() {} }, configurable: true }));
    page=await ctx.newPage();
    const imageRequests=[];page.on('request',request=>{if(request.resourceType()==='image')imageRequests.push(request.url());});
    await page.goto(origin+'/review'); await enterCompact(page);
    const outgoingUrl=await image(page).evaluate(img=>img.src);
    await page.evaluate(()=>{window.__documentIdentity='retained';window.__outgoing=document.querySelector('[data-review-shot]:not([hidden]) img');window.__animations=[];const animate=Element.prototype.animate;Element.prototype.animate=function(frames,options){const animation=animate.call(this,frames,options);window.__animations.push({frames,options,kind:this.className,retainsImage:!this.classList.contains('review-transition-image')||this.querySelector('img')===window.__outgoing,imageReady:document.querySelector('[data-review-shot]:not([hidden]) img')?.complete});(window.__liveAnimations ||= []).push(animation);return animation;};});
    // Hold the next image too: saving must not start an empty-image transition.
    let nextImageRelease, imageRequested=false;
    const nextImageGate=new Promise(resolve=>{nextImageRelease=resolve;});
    await page.route(`**/artifacts/${f.readyError.id}/**`,async route=>{imageRequested=true;await nextImageGate;await route.continue();});
    let release, posts=0;
    const gate=new Promise(resolve=>{release=resolve;});
    await page.route('**/review/*/assessment',async route=>{posts++;await gate;await route.continue();});
    await focus(page);
    await page.keyboard.press('m');
    await page.keyboard.press('Escape');
    await page.keyboard.press('ArrowRight'); // Regression: no mouse vote/refocus needed.
    await page.waitForFunction(()=>document.body.dataset.reviewSubmitting==='true');
    await page.keyboard.press('ArrowRight'); await page.keyboard.press('ArrowLeft');
    await page.waitForTimeout(150);
    assert.equal(posts,1); assert.equal(await id(page),f.main.id);
    assert.equal(await page.evaluate(()=>window.__animations.length),0,'No exit before save confirmation');
    release();
    await page.waitForFunction(()=>document.querySelector('[data-review-network]')?.hidden===false);
    for(let i=0;i<200&&!imageRequested;i++) await page.waitForTimeout(20);
    assert.ok(imageRequested,'Next stored screenshot is prepared before swapping');
    assert.equal(await id(page),f.main.id,'Keep the outgoing image while decoding the next one');
    assert.equal(await page.evaluate(()=>window.__animations.length),0);
    nextImageRelease();
    await page.waitForFunction(()=>document.body.dataset.reviewArriving==='true' && window.__liveAnimations?.length===2);
    const overlap=await page.evaluate(()=>{
      window.__liveAnimations.forEach(a=>a.pause());
      window.__liveAnimations.forEach(a=>a.currentTime=120);
      const layer=document.querySelector('.review-transition-layer');
      // Check the lock in the same browser task as the paused animation. A
      // screenshot/runner round-trip may legitimately exceed the 1s safety
      // timeout; the application must not stay locked forever for a paused test.
      const state={
        arriving:document.body.dataset.reviewArriving,
        layers:document.querySelectorAll('.review-transition-layer').length,
        hidden:layer?.getAttribute('aria-hidden'),
        controls:layer?.querySelectorAll('a, button, [data-review-image]').length,
        blur:getComputedStyle(document.querySelector('[data-review-dock]')).backdropFilter,
        mid:window.__liveAnimations.map(a=>({progress:a.effect.getComputedTiming().progress,time:a.currentTime}))
      };
      document.querySelector('#review-main').dispatchEvent(new KeyboardEvent('keydown',{key:'ArrowRight',bubbles:true,cancelable:true}));
      document.querySelector('[data-review-confirm]').click();
      return {...state,submitting:document.body.dataset.reviewSubmitting};
    });
    assert.equal(overlap.arriving,'true');
    assert.notEqual(overlap.submitting,'true','Neither keyboard nor button starts a save during the overlap');
    assert.equal(overlap.layers,1);
    assert.equal(overlap.hidden,'true');
    assert.equal(overlap.controls,0);
    assert.equal(overlap.blur,'none','Moving evidence is not re-blurred by the overlays');
    assert.ok(overlap.mid.every(a=>a.progress>0&&a.progress<1),'Exit and arrival overlap instead of a blank gap');
    await page.screenshot({path:path.join(output,'transition-overlap.png')});
    await page.evaluate(()=>{if(document.body.dataset.reviewArriving==='true')window.__liveAnimations.forEach(a=>a.play());});
    await page.waitForFunction(previous=>document.body.dataset.currentId!==previous,f.main.id); await idle(page);
    assert.equal(posts,1,'Next card stays locked throughout the overlapping animation');
    assert.equal(await id(page),f.readyError.id);
    assert.equal(await page.locator('.lbb-status4-cell').filter({ hasText: 'Technischer Fehler' }).isVisible(),true);
    assert.equal(await page.evaluate(()=>window.__documentIdentity),'retained','Document stays mounted');
    const transitions=await page.evaluate(()=>window.__animations);
    assert.ok(transitions.some(a=>a.frames.some(frame=>String(frame.transform).includes('translate3d(420px'))));
    assert.ok(transitions.every(a=>a.imageReady && a.retainsImage));
    assert.equal(imageRequests.filter(url=>url===outgoingUrl).length,1,'No second fetch/decode of the outgoing evidence');
    assert.equal(await page.locator('.review-transition-layer, .review-image-arriving').count(),0,'Temporary layers are released');
    assert.equal(await page.locator('body').getAttribute('data-review-transition'),null);
    await page.unroute(`**/artifacts/${f.readyError.id}/**`);
    let current=await snap();
    assert.equal(current.snapshot.finding_assessment.length,baseline.snapshot.finding_assessment.length+1);
    assert.equal(current.snapshot.finding.find(r=>r.id===f.main.id).manual_assessment,'confirmed');
    await page.unroute('**/review/*/assessment');
    mark('Decoded-image overlapping transition after confirmed save; no blank gap, blur work, stale layers or duplicate writes');

    await toggleChrome(page);
    assert.equal(await page.locator('[data-review-dock]').isVisible(),false);
    assert.equal(await page.locator('.lbb-status4-cell').filter({ hasText: 'Technischer Fehler' }).isVisible(),true);
    const viewer = page.locator('[data-review-shot]:not([hidden]) [data-review-image-link]');
    await viewer.click();
    assert.equal(await viewer.getAttribute('data-zoomed'), 'false');
    await change(page,()=>page.keyboard.press('ArrowLeft'));
    assert.equal(await id(page),f.readyUnchecked.id);
    current=await snap();assert.equal(current.snapshot.finding.find(r=>r.id===f.readyError.id).manual_assessment,'fixed');
    assert.ok((await page.evaluate(()=>window.__animations)).some(a=>a.frames.some(frame=>String(frame.transform).includes('translate3d(-420px'))));
    await change(page,()=>page.keyboard.press('Enter'));
    assert.equal(await id(page),f.readyNoJsFixed.id);
    await change(page,()=>page.keyboard.press('ArrowDown'));
    assert.equal(await id(page),f.readyUnchecked.id);
    await change(page,()=>page.keyboard.press('ArrowDown'));
    assert.equal(await id(page),f.readyError.id);
    assert.equal((await snap()).snapshot.finding.find(r=>r.id===f.readyError.id).manual_assessment,'fixed');
    await toggleChrome(page);
    await (await openReset(page)).click();
    await page.locator('[data-review-reset-form]').waitFor({state:'detached'});
    assert.equal(await id(page),f.readyError.id);
    assert.equal((await snap()).snapshot.finding.find(r=>r.id===f.readyError.id).manual_assessment,null);
    await toggleChrome(page);
    await change(page,()=>page.keyboard.press('ArrowDown'));
    assert.equal(await id(page),f.main.id);
    assert.equal((await snap()).snapshot.finding.find(r=>r.id===f.main.id).manual_assessment,'confirmed');
    await (await openReset(page)).click();
    await page.locator('[data-review-reset-form]').waitFor({state:'detached'});
    current=await snap();assert.equal(current.snapshot.finding.find(r=>r.id===f.main.id).manual_assessment,null);
    assert.equal(current.snapshot.finding_assessment_reset.length,2);
    mark('Hidden controls retain keyboard navigation. Resetting either assessment requires the confirmed form');

    // CSRF rejection is served before the current card or its trail is loaded.
    const beforeError = await snap();
    const invalidForm = await page.locator('[data-review-form]').evaluate(form => {
      const values = Object.fromEntries(new FormData(form));
      return { ...values, _token: 'invalid', assessment: 'confirmed' };
    });
    const rejected = await page.request.post(origin + '/review/' + f.main.id + '/assessment', {
      form: invalidForm, maxRedirects: 0,
    });
    assert.equal(rejected.status(), 403);
    assert.ok(/Formular bitte neu laden|reload the form/i.test(await rejected.text()), 'CSRF response directs the operator to reload');
    assert.equal(await id(page), f.main.id);
    assert.deepEqual((await snap()).snapshot, beforeError.snapshot);
    mark('Invalid CSRF returns a reload message and preserves the active case');

    // A response lost AFTER the server commits must not cause an automatic retry.
    let lostPosts=0;
    await page.route('**/review/*/assessment',async route=>{lostPosts++;await route.fetch({maxRedirects:0,timeout:15000});await route.abort('connectionreset');});
    await focus(page); await page.keyboard.press('ArrowRight');
    await page.locator('[data-review-recover]').waitFor();
    await page.keyboard.press('ArrowRight');
    assert.equal(lostPosts,1);assert.equal(await id(page),f.main.id);
    assert.equal((await snap()).snapshot.finding.find(r=>r.id===f.main.id).manual_assessment,'confirmed');
    await page.unroute('**/review/*/assessment');
    await page.locator('[data-review-recover]').click();
    await page.waitForFunction(()=>document.body.dataset.reviewSubmitting!=='true');
    assert.equal(await id(page),f.readyError.id);
    mark('Lost response after commit blocks duplicate assessment and offers explicit GET recovery');

    const reduced=await context({reducedMotion:'reduce'});const rp=await reduced.newPage();
    await rp.goto(origin+'/review'); await enterCompact(rp);
    await reduced.route(f.readyError.url, route=>route.fulfill({status:200,contentType:'text/html',body:'<!doctype html><title>Local PoC fixture</title>'}));
    const popup=rp.waitForEvent('popup'); await focus(rp); await rp.keyboard.press('ArrowUp');
    const pop=await popup; await pop.waitForLoadState(); assert.equal(pop.url(),f.readyError.url); await pop.close();
    assert.equal(await id(rp),f.readyError.id);
    mark('PoC shortcut opens exactly the stored URL in a separate tab');
    await rp.evaluate(()=>{window.__animateCalls=0;const a=Element.prototype.animate;Element.prototype.animate=function(...args){window.__animateCalls++;return a.apply(this,args);};});
    await change(rp,()=>rp.locator('[data-review-skip]').click());
    assert.equal(await rp.evaluate(()=>window.__animateCalls),0);
    mark('Reduced-motion preference suppresses card movement');

    const native=await context({javaScriptEnabled:false,viewport:{width:1440,height:900}});const np=await native.newPage();
    await np.goto(origin+'/review');
    const nativeId=await id(np);
    await Promise.all([np.waitForNavigation(),np.locator('[data-review-fixed]').click()]);
    assert.notEqual(await id(np),nativeId);
    assert.equal((await snap()).snapshot.finding.find(r=>r.id===nativeId).manual_assessment,'fixed');
    await Promise.all([np.waitForNavigation(),np.locator('[data-review-back]').click()]);
    assert.equal(await id(np),nativeId);assert.equal((await snap()).snapshot.finding.find(r=>r.id===nativeId).manual_assessment,'fixed');
    const nativeReset = await openReset(np);
    await Promise.all([np.waitForNavigation(),nativeReset.click()]);
    assert.equal(await id(np),nativeId);assert.equal((await snap()).snapshot.finding.find(r=>r.id===nativeId).manual_assessment,null);
    await np.screenshot({path:path.join(output,'native.png')});
    mark('Native forms still save and reset without JavaScript');

    const delayed=await context({reducedMotion:'reduce'});const dp=await delayed.newPage();
    await dp.goto(origin+'/settings');
    await dp.locator('[name="review_decision_delay_seconds"]').selectOption('3');
    await Promise.all([dp.waitForNavigation(),dp.locator('.studio-settings-actions button[type="submit"]').click()]);
    let imageRelease, imageBlocked=false;
    const imageGate=new Promise(resolve=>{imageRelease=resolve;});
    await delayed.route('**/artifacts/**',async route=>{if(!imageBlocked&&route.request().resourceType()==='image'){imageBlocked=true;await imageGate;}await route.continue();});
    try {
      await dp.goto(origin+'/review',{waitUntil:'domcontentloaded'});
      await dp.waitForFunction(()=>document.body.dataset.reviewDelayLocked==='true');
      await dp.waitForTimeout(3100);
      assert.equal(await dp.locator('[data-review-confirm]').isDisabled(),true,'Loading does not consume the decision pause');
      const beforePause=await snap(); await focus(dp);await dp.keyboard.press('ArrowRight');
      assert.deepEqual((await snap()).snapshot,beforePause.snapshot);
      imageRelease();await image(dp).evaluate(img=>img.decode());
      const readyAt=Date.now();
      await dp.waitForFunction(()=>document.body.dataset.reviewDelayLocked==='false');
      assert.ok(Date.now()-readyAt>=2800,'Full pause starts with the loaded image');
      await change(dp,()=>dp.locator('[data-review-skip]').click());
      assert.equal(await dp.locator('[data-review-confirm]').isDisabled(),true,'Next case starts its own pause');
      await change(dp,()=>dp.locator('[data-review-back]').click());
    } finally { imageRelease(); }
    await dp.goto(origin+'/settings');await dp.locator('[name="review_decision_delay_seconds"]').selectOption('0');
    await Promise.all([dp.waitForNavigation(),dp.locator('.studio-settings-actions button[type="submit"]').click()]);
    mark('Image readiness starts the full decision pause; skip/back still work during it');

    const empty=await context({reducedMotion:'reduce'});const ep=await empty.newPage();
    await ep.goto(origin+'/review?images=missing'); await enterCompact(ep);
    assert.equal(await ep.locator('[data-review-viewer-tools]').isVisible(),false);
    for (let rank = 0; rank <= 3; rank++) {
      for (const finding of [f.noImage, f.missing, f.queued]) {
        assert.equal(await id(ep), finding.id);
        assert.equal(await ep.locator('body').getAttribute('data-review-skip-rank'), String(rank));
        await change(ep, () => ep.locator('[data-review-skip]').click());
      }
    }
    assert.equal(await id(ep),'');assert.equal(await ep.locator('.review-empty').isVisible(),true);
    await change(ep,()=>ep.locator('[data-review-back]').click());assert.equal(await id(ep),f.queued.id);
    mark('Missing images and end-of-round screen remain usable, including Back');

    const final=await snap();
    for(const table of ['domain','screenshot_job','retest_run','evidence']) assert.deepEqual(final.snapshot[table],baseline.snapshot[table],`${table} unchanged`);
    assert.deepEqual(errors,[]);assert.deepEqual(outside,[]);
    mark('No JavaScript errors, target requests, screenshot jobs or technical rechecks');
  } catch(error) {failure=error;console.error(error);if(page&&!page.isClosed())await page.screenshot({path:path.join(output,'failure.png')}).catch(()=>{});}
  finally {await fs.writeFile(path.join(output,'result.json'),JSON.stringify({checks,metrics,errors,outside,failure:failure?.stack},null,2));for(const c of contexts)await c.close();await browser.close();}
  if(failure)process.exitCode=1;
})();
