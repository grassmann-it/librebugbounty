/*
 * Run against a fresh studio_browser_router.php fixture with isolated storage.
 * Only the local settings form is submitted; no intake or browser work is used.
 * Initialize the router once with STUDIO_BROWSER_ROOT set to a fresh
 * /tmp/librebugbounty-studio-* directory, then serve it on a dedicated port.
 * Run in the Playwright container with STUDIO_BROWSER_BASE=http://web:<port>
 * and STUDIO_BROWSER_OUTPUT=/var/www/html/var/preferences-acceptance-<run>.
 * Stop only that temporary server and remove its fixture directory afterward.
 */
'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs/promises');
const path = require('node:path');
const { createHash } = require('node:crypto');
const { chromium } = require('../../playwright-worker/node_modules/playwright');
const base = process.env.STUDIO_BROWSER_BASE;
const output = process.env.STUDIO_BROWSER_OUTPUT;
assert.ok(base && ['web', '127.0.0.1', 'localhost'].includes(new URL(base).hostname), 'A local fixture URL is required');
assert.ok(output && path.dirname(path.resolve(output)) === path.resolve(__dirname, '../../var') && /^preferences-acceptance-[a-zA-Z0-9_-]+$/.test(path.basename(output)), 'A dedicated private output directory is required');
const origin = new URL(base).origin;

async function main() {
  await fs.mkdir(output, { recursive: true });
  const browser = await chromium.launch({ headless: true });
  let expectingValidation = false;
  const checks = [], errors = [], failures = [], external = [], writes = [];
  const mark = description => { checks.push(description); console.log('PASS ' + description); };
  const protect = async context => {
    context.on('page', page => {
      page.on('pageerror', error => errors.push(error.message));
      page.on('request', request => { if (request.method() !== 'GET') writes.push(new URL(request.url()).pathname); });
      page.on('response', response => { if (new URL(response.url()).origin === origin && response.status() >= 400 && !(expectingValidation && response.status() === 422 && new URL(response.url()).pathname === '/settings')) failures.push(response.status() + ' ' + response.url()); });
    });
    await context.route('**/*', route => {
      if (new URL(route.request().url()).origin !== origin) { external.push(route.request().url()); return route.abort(); }
      return route.continue();
    });
  };
  const context = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
  await protect(context);
  const page = await context.newPage();
  const goto = async (target, route) => assert.equal((await target.goto(base + route)).status(), 200);
  const select = (target, name) => target.locator(`.studio-settings-form select[name="${name}"]`);
  const downloadQuery = async target => {
    assert.equal(await target.locator('[data-export-download]').getAttribute('formaction'), '/export/download');
    return target.locator('#export-filters').evaluate(form => Object.fromEntries(new FormData(form)));
  };
  const save = async (target, size, profile, screenshots, interval, backoff) => {
    await goto(target, '/settings');
    await select(target, 'inventory_page_size').selectOption(size);
    await select(target, 'export_profile').selectOption(profile);
    await select(target, 'export_screenshot_mode').selectOption(screenshots);
    await target.locator('[name=default_payload]').fill('SMOKE-MARKER');
    await target.locator('[name=review_timeout_ms]').fill('60000');
    await select(target, 'review_decision_delay_seconds').selectOption('3');
    await target.locator('[name=recheck_interval_days]').fill(interval);
    await target.locator('[name=recheck_error_backoff_days]').fill(backoff);
    await Promise.all([target.waitForNavigation(), target.locator('.studio-settings-form button[type="submit"]').click()]);
    assert.equal(new URL(target.url()).pathname, '/settings');
    assert.equal(await target.locator('.studio-settings-feedback[role="status"]').count(), 1);
    await target.reload();
    assert.equal(await select(target, 'inventory_page_size').inputValue(), size);
    assert.equal(await select(target, 'export_profile').inputValue(), profile);
    assert.equal(await select(target, 'export_screenshot_mode').inputValue(), screenshots);
    assert.equal(await target.locator('[name=default_payload]').inputValue(), 'SMOKE-MARKER');
    assert.equal(await target.locator('[name=review_timeout_ms]').inputValue(), '60000');
    assert.equal(await select(target, 'review_decision_delay_seconds').inputValue(), '3');
    assert.equal(await target.locator('[name=recheck_interval_days]').inputValue(), interval);
    assert.equal(await target.locator('[name=recheck_error_backoff_days]').inputValue(), backoff);
  };
  const counts = async () => {
    const response = await context.request.get(base + '/__studio_acceptance_counts');
    assert.equal(response.status(), 200);
    const fixture = await response.json();
    assert.equal(fixture.isolated, true);
    return fixture.counts;
  };
  try {
    const before = await counts();
    assert.ok(Object.values(before).every(value => value === 0), 'An empty disposable fixture is required');
    await goto(page, '/settings');
    const cssHash = createHash('sha256').update(await fs.readFile(path.join(__dirname, '../../public/css/studio.css'))).digest('hex').slice(0, 16);
    assert.equal(await page.locator('link[rel="stylesheet"][href^="/css/studio.css"]').getAttribute('href'), '/css/studio.css?v=' + cssHash);
    assert.equal(await select(page, 'inventory_page_size').inputValue(), '25');
    assert.equal(await select(page, 'export_profile').inputValue(), 'report');
    assert.equal(await select(page, 'export_screenshot_mode').inputValue(), 'latest');
    assert.equal(await page.locator('.studio-settings-form .setting-row [data-saved-value]').count(), 30);
    assert.deepEqual(await page.locator('[data-settings-index] a').evaluateAll(links => links.map(link => link.getAttribute('href'))), [
      '#settings-general', '#settings-review', '#settings-disclosure', '#settings-inventory', '#settings-export', '#restrictions',
      '#settings-shortcuts', '/settings/ai', '/ai/models', '#settings-setup',
    ]);
    await page.locator('[data-settings-index] a[href="#settings-setup"]').click();
    assert.equal(await page.locator('[data-setup-step]').count(), 8);
    assert.equal(await page.locator('[data-setup-step=cribrum] a').getAttribute('href'), '/ai/models#role-cribrum');
    assert.equal(await page.locator('[data-setup-step=backup] a').getAttribute('href'), '/docs/backup');
    const marker = page.locator('[name="default_payload"]');
    const savedMarker = await marker.inputValue();
    await marker.fill('UNSAVED-MARKER');
    const saveBar = page.locator('.studio-settings-savebar');
    assert.equal(await saveBar.locator('[data-settings-state]').innerText(), 'Ungespeicherte Änderungen');
    const leaving = page.waitForEvent('dialog');
    const linkClick = page.locator('[data-settings-index] a[href="/ai/models"]').click();
    const guard = await leaving;
    assert.equal(guard.type(), 'beforeunload');
    await guard.dismiss();
    await linkClick;
    assert.equal(await marker.inputValue(), 'UNSAVED-MARKER');
    await saveBar.locator('[data-settings-discard]').click();
    assert.equal(await marker.inputValue(), savedMarker);
    assert.equal(await saveBar.locator('button[type=submit]').isDisabled(), true);
    await page.setViewportSize({ width: 390, height: 844 });
    const reviewWindow = page.locator('[name="recheck_fixed_review_days"]');
    await reviewWindow.fill('1e1');
    assert.equal(await reviewWindow.evaluate(control => control.checkValidity()), false);
    const [barBox, navBox] = await Promise.all([saveBar.boundingBox(), page.locator('.lbb-product-bar').boundingBox()]);
    assert.ok(barBox.y >= 0 && barBox.y + barBox.height <= navBox.y);
    await saveBar.locator('[data-settings-discard]').click();
    assert.equal(await reviewWindow.inputValue(), '14');
    await page.setViewportSize({ width: 1440, height: 1000 });
    assert.equal(await page.locator('[name="review_preload_count"]').inputValue(), '5');
    assert.equal(await page.locator('[name="paste_submit"]').isChecked(), true);
    const shortcutActions = await page.locator('[name^="shortcut_bindings"]').evaluateAll(inputs => inputs.map(input => input.name.slice('shortcut_bindings['.length, -1)).sort());
    assert.deepEqual(shortcutActions, [
      'review.fixed', 'review.confirmed', 'review.skip', 'review.back', 'review.poc', 'review.focus',
      'review.menu', 'review.details', 'review.controls', 'review.copy', 'review.quick_defer', 'review.manual_sql',
      'inventory.next', 'inventory.previous', 'inventory.select', 'inventory.range', 'inventory.poc',
      'inventory.copy', 'inventory.board', 'inventory.menu', 'inventory.search',
      'nav.intake', 'nav.review', 'nav.inventory', 'nav.statistics', 'nav.export', 'nav.ai', 'nav.settings', 'nav.status',
    ].sort(), 'Settings exposes every rebindable shortcut');
    for (const [action, key] of [
      ['review.menu', 'M'], ['review.details', 'I'], ['review.controls', 'H'],
      ['review.quick_defer', 'D'], ['review.manual_sql', 'S'],
    ]) {
      assert.equal(await page.locator(`[name="shortcut_bindings[${action}]"]`).inputValue(), key);
    }
    assert.equal(await page.locator('[name=recheck_interval_days]').inputValue(), '14');
    assert.equal(await page.locator('[name=recheck_error_backoff_days]').inputValue(), '3');
    assert.equal(await page.locator('[data-health-kind], [data-about-release], [data-documentation-links]').count(), 0);
    assert.equal(await page.locator('[data-restrictions]').count(), 1);
    mark('Settings retain the 14/3-day cadence, enable paste by default, and show rebindable shortcuts');
    await goto(page, '/status');
    assert.equal(await page.locator('[data-health-kind=screenshot]').getAttribute('data-health-state'), 'unknown');
    assert.equal(await page.locator('[data-utility-content=status]').getAttribute('data-utility-warning'), 'true');
    assert.equal(await page.locator('[data-health-worker]:visible').count(), 8);
    mark('Status starts with unknown signals and visible worker diagnostics');

    for (const locale of ['de', 'en']) {
      await goto(page, '/settings');
      if (await page.locator('html').getAttribute('lang') !== locale) {
        await Promise.all([page.waitForNavigation(), page.locator(`[data-language-switcher] a[href^="/language/${locale}?"]`).click()]);
      }
      assert.equal(await page.locator('label[for="settings-review-preload-count"]').innerText(), locale === 'de' ? 'Fälle vorladen' : 'Cases to preload');
      assert.equal(await page.locator('[name="review_preload_count"]').inputValue(), '5');
      await page.locator('.studio-shortcut-editor').evaluate(node => { node.open = true; });
      for (const width of [320, 375, 390, 960, 1440]) {
        await page.setViewportSize({ width, height: 900 });
        const geometry = await page.evaluate(() => ({
          width: document.documentElement.scrollWidth,
          brandCenters: ['.studio-brand-mark', '.studio-brand-name', '.studio-brand-copy'].map(selector => {
            const box = document.querySelector(selector).getBoundingClientRect();
            return box.top + box.height / 2;
          }),
          sections: [...document.querySelectorAll('.studio-settings-form > section')].map(section => section.id),
          controls: [...document.querySelectorAll('.studio-settings-form input:not([type="hidden"]), .studio-settings-form select, .studio-settings-form button')].filter(node => node.getClientRects().length > 0).map(node => {
            const box = node.getBoundingClientRect();
            return { left: box.left, right: box.right, width: box.width };
          }),
        }));
        assert.ok(geometry.width <= width, `${locale}/${width}: no horizontal overflow`);
        assert.ok(Math.max(...geometry.brandCenters) - Math.min(...geometry.brandCenters) < 1,
          `${locale}/${width}: logo, name and two-line release block share a vertical center`);
        assert.deepEqual(geometry.sections, [
          'settings-general', 'settings-review', 'settings-disclosure', 'settings-inventory', 'settings-export', 'settings-shortcuts',
        ]);
        for (const box of geometry.controls) assert.ok(box.width > 0 && box.left >= 0 && box.right <= width + 1, `${locale}/${width}: controls remain inside the viewport`);
        await page.screenshot({ path: path.join(output, `settings-${locale}-${width}.png`), fullPage: true });
        await page.locator('#settings-export-screenshots').scrollIntoViewIfNeeded();
        await page.screenshot({ path: path.join(output, `settings-preferences-${locale}-${width}.png`), fullPage: true });
        await page.locator('.studio-settings-main').evaluate(node => { node.scrollTop = 0; });
        mark(`${locale}/${width}: all six settings sections and their native controls remain usable`);
      }
      const aboutResponse = await page.goto(base + '/about');
      assert.equal(aboutResponse.status(), 200);
      assert.match(aboutResponse.headers()['cache-control'], /no-store/);
      assert.equal(await page.locator('[data-utility-content=about][data-utility-title]').count(), 1);
      assert.equal(await page.locator('[data-about-release]').count(), 1);
      assert.equal(await page.locator('[data-release-notes] > ul > li').count(), 3);
      assert.equal(await page.locator('#about details, .studio-settings-form, [data-health-kind]').count(), 0);
      assert.equal(await page.locator('#about .studio-about-facts > div').count(), 5);
      assert.equal(await page.locator('[data-release-history] [data-release-entry]').count(), 6);
      assert.equal(await page.locator('#support a').count(), 1);
      for (const slug of ['usage', 'readme', 'backup', 'changelog', 'roadmap']) {
        assert.equal(await page.locator(`[data-documentation-links] a[href="/docs/${slug}"]`).count(), 1);
      }
      await page.screenshot({ path: path.join(output, `about-${locale}.png`), fullPage: true });
      mark(`${locale}: About contains current release, documentation, visible profiles, release history and support`);
    }

    await save(page, '25', 'urls', 'none', '7', '5');
    await goto(page, '/findings');
    assert.equal(await page.locator('#studio-list-page-size').inputValue(), '25');
    await goto(page, '/findings?pageSize=all');
    assert.equal(await page.locator('#studio-list-page-size').inputValue(), 'all');
    await goto(page, '/export');
    assert.equal(await page.locator('#export-filters input[name="profile"]').inputValue(), 'urls');
    await Promise.all([page.waitForNavigation(), page.locator('[data-export-profile="report"]').click()]);
    assert.equal(await page.locator('#export-screenshots').inputValue(), 'none');
    let download = await downloadQuery(page);
    assert.equal(download.profile, 'report');
    assert.equal(download.screenshots, 'none');
    assert.equal(download.include_notes, '0');
    mark('Saved defaults reach Inventory and Export; explicit page size wins and report links pin their options');

    const native = await browser.newContext({ javaScriptEnabled: false, viewport: { width: 375, height: 844 } });
    await protect(native);
    const fallback = await native.newPage();
    await goto(fallback, '/settings');
    assert.equal(await select(fallback, 'inventory_page_size').inputValue(), '25', 'Preferences apply to another browser');
    await save(fallback, '100', 'report', 'all', '14', '2');
    await goto(fallback, '/export');
    assert.equal(await fallback.locator('#export-screenshots').inputValue(), 'all');
    await goto(fallback, '/export?profile=report&screenshots=basis');
    assert.equal(await fallback.locator('#export-screenshots').inputValue(), 'basis');
    await goto(fallback, '/export?profile=state');
    assert.equal(await fallback.locator('#export-filters input[name="profile"]').inputValue(), 'state');
    download = await downloadQuery(fallback);
    assert.equal(download.profile, 'state');
    await goto(page, '/settings');
    assert.equal(await select(page, 'inventory_page_size').inputValue(), '100');
    assert.equal(await select(page, 'export_profile').inputValue(), 'report');
    assert.equal(await select(page, 'export_screenshot_mode').inputValue(), 'all');
    assert.equal(await page.locator('[name=recheck_interval_days]').inputValue(), '14');
    assert.equal(await page.locator('[name=recheck_error_backoff_days]').inputValue(), '2');
    for (const locale of ['de', 'en']) {
      await goto(fallback, '/settings');
      if (await fallback.locator('html').getAttribute('lang') !== locale) {
        await Promise.all([fallback.waitForNavigation(), fallback.locator(`[data-language-switcher] a[href^="/language/${locale}?"]`).click()]);
      }
      assert.equal(await fallback.locator('[name=recheck_interval_days]').inputValue(), '14');
      assert.equal(await fallback.locator('[data-health-worker], [data-about-release]').count(), 0);
      assert.equal(await fallback.evaluate(() => document.documentElement.scrollWidth), 375);
      await goto(fallback, '/status');
      assert.equal(await fallback.locator('[data-health-worker]').count(), 8);
      assert.equal(await fallback.locator('[data-health-kind] details').count(), 0);
      assert.equal(await fallback.locator('[data-health-kind=screenshot] [data-health-worker]:visible').count(), 4);
      assert.equal(await fallback.evaluate(() => document.documentElement.scrollWidth), 375);
      await goto(fallback, '/about');
      assert.equal(await fallback.locator('[data-about-release]').count(), 1);
      assert.equal(await fallback.locator('[data-documentation-links] a').count(), 5);
      assert.equal(await fallback.locator('.studio-settings-form, [data-health-kind]').count(), 0);
      assert.equal(await fallback.evaluate(() => document.documentElement.scrollWidth), 375);
    }
    await goto(fallback, '/settings');
    await fallback.locator('[name=recheck_interval_days]').fill('91');
    await fallback.locator('[name=recheck_error_backoff_days]').fill('31');
    const invalidWindow = fallback.locator('[name=recheck_fixed_review_days]');
    for (const [days, valid] of [['0', false], ['91', false], ['14.5', false], ['1', true], ['90', true]]) {
      await invalidWindow.fill(days);
      assert.equal(await invalidWindow.evaluate(control => control.checkValidity()), valid, days);
    }
    await invalidWindow.fill('14');
    assert.equal(await fallback.locator('.studio-settings-form').evaluate(form => form.checkValidity()), false);
    expectingValidation = true;
    const [invalid] = await Promise.all([fallback.waitForNavigation(), fallback.locator('.studio-settings-form').evaluate(form => form.submit())]);
    expectingValidation = false;
    assert.equal(invalid.status(), 422);
    assert.equal(await fallback.locator('[name=recheck_interval_days]').inputValue(), '91');
    assert.equal(await fallback.locator('[name=recheck_error_backoff_days]').inputValue(), '31');
    assert.equal(await fallback.locator('[aria-invalid=true]').count(), 2);
    await goto(fallback, '/settings');
    assert.equal(await fallback.locator('[name=recheck_interval_days]').inputValue(), '14');
    assert.equal(await fallback.locator('[name=recheck_error_backoff_days]').inputValue(), '2');
    await native.close();
    mark('Native saving, validation, export choices and separate Status/About pages work without JavaScript');

    for (const locale of ['de', 'en']) {
      await goto(page, '/status');
      if (await page.locator('html').getAttribute('lang') !== locale) {
        await Promise.all([page.waitForNavigation(), page.locator(`[data-language-switcher] a[href^="/language/${locale}?"]`).click()]);
      }
      for (const [scenario, state, active, browsers] of [
        ['healthy', 'ok', 4, 4], ['partial', 'degraded', 1, 4],
        ['stale', 'stale', 0, 4], ['browser-down', 'degraded', 4, 3], ['unknown', 'unknown', 0, 4],
      ]) {
        const seeded = await context.request.post(base + '/__studio_acceptance_health', { form: { scenario } });
        assert.equal(seeded.status(), 200);
        assert.equal((await seeded.json()).isolated, true);
        await page.reload();
        assert.equal(new URL(page.url()).pathname, '/status');
        assert.equal(await page.locator('[data-utility-content=status]').getAttribute('data-utility-warning'), scenario === 'healthy' ? 'false' : 'true');
        assert.equal(await page.locator('.studio-settings-form, [data-about-release]').count(), 0);
        const card = page.locator('[data-health-kind=screenshot]');
        assert.equal(await card.getAttribute('data-health-state'), state);
        assert.ok((await card.locator('[data-health-summary]').innerText()).includes(`${active}/4`));
        assert.ok((await card.locator('[data-health-browser-summary]').innerText()).includes(`${browsers}/4`));
        assert.equal(await card.locator('[data-health-worker]').count(), 4);
        if (scenario === 'partial') {
          assert.equal(await card.locator('[data-health-worker=shot-2]').getAttribute('data-worker-state'), 'stale');
          assert.equal(await card.locator('[data-health-worker=shot-4]').getAttribute('data-worker-state'), 'unknown');
        }
        if (scenario === 'browser-down') {
          assert.equal(await card.locator('[data-health-worker=shot-2]').getAttribute('data-worker-state'), 'ok');
          assert.equal(await card.locator('[data-health-worker=shot-2]').getAttribute('data-browser-state'), 'unavailable');
          assert.equal(await page.locator('[data-health-kind=recheck]').getAttribute('data-health-state'), 'degraded');
        }
        if (scenario === 'healthy') {
          assert.equal(await page.locator('.studio-health-refresh').getAttribute('href'), '/status');
          await Promise.all([page.waitForNavigation(), page.locator('.studio-health-refresh').click()]);
          assert.equal(new URL(page.url()).pathname, '/status');
          assert.equal(await card.getAttribute('data-health-state'), 'ok');
        }
        assert.equal(await card.locator('[data-health-meter=workers]').getAttribute('value'), String(active));
        assert.equal(await card.locator('[data-health-meter=browsers]').getAttribute('value'), String(browsers));
        assert.equal(await card.locator('[data-health-worker]:visible').count(), 4);
        await page.screenshot({ path: path.join(output, `health-${locale}-${scenario}.png`), fullPage: true });
      }
      mark(`${locale}: Status distinguishes healthy, partial, stale, unavailable browser and unknown states`);
    }

    assert.deepEqual(await counts(), before, 'Settings changes must not create cases, evidence, retests or screenshot jobs');
    assert.ok(writes.length === 3 && writes.every(route => route === '/settings'));
    assert.deepEqual(errors, []);
    assert.deepEqual(failures, []);
    assert.deepEqual(external, []);
    mark('Only the three intended settings submissions write; no worker work, external requests or browser errors');
    await fs.writeFile(path.join(output, 'result.json'), JSON.stringify({ checks, errors, failures, external, writes }, null, 2) + '\n');
  } catch (error) {
    await page.screenshot({ path: path.join(output, 'failure.png'), fullPage: true }).catch(() => {});
    throw error;
  } finally {
    await browser.close();
  }
}
main().catch(error => { console.error(error); process.exitCode = 1; });
