'use strict';

// Run with the pinned Playwright image against a local LBB_DEMO_ENV=dev demo server.
const assert = require('node:assert/strict');
const fs = require('node:fs/promises');
const path = require('node:path');

const root = path.resolve(__dirname, '../..');
const baselines = path.join(__dirname, 'component-catalog.baselines');
const viewports = [
  { width: 1440, height: 900 }, { width: 1100, height: 900 }, { width: 768, height: 900 },
  { width: 390, height: 844 }, { width: 320, height: 844 },
];
const baselineWidths = [1440, 390];

const destinations = ['/review', '/inbox', '/findings', '/ai/workflow', '/ai/models', '/ai/gmail-follow-up', '/statistics', '/export'];
const workspaceNames = {
  de: ['Prüfen', 'Eingang', 'Fälle', 'Melden', 'KI', 'Entwürfe', 'Statistik', 'Export'],
  en: ['Review', 'Inbox', 'Cases', 'Report', 'AI', 'Drafts', 'Statistics', 'Export'],
};

async function openSynthetic(page, base, route) {
  const response = await page.goto(base.origin + route);
  assert.equal(response.status(), 200, route);
  assert.equal(response.headers()['x-librebugbounty-demo'], 'synthetic', route);
}

async function assertContrast(locator, bounds = {}) {
  const { text, border, focus } = await locator.evaluate(node => {
    const ctx = document.createElement('canvas').getContext('2d', { willReadFrequently: true });
    const luminance = colors => {
      ctx.clearRect(0, 0, 1, 1);
      for (const color of colors) {
        ctx.fillStyle = color;
        ctx.fillRect(0, 0, 1, 1);
      }
      const rgb = ctx.getImageData(0, 0, 1, 1).data;
      return [0.2126, 0.7152, 0.0722].reduce((sum, weight, index) => {
        const value = rgb[index] / 255;
        return sum + weight * (value <= 0.04045 ? value / 12.92 : ((value + 0.055) / 1.055) ** 2.4);
      }, 0);
    };
    const ratio = (a, b) => (Math.max(a, b) + 0.05) / (Math.min(a, b) + 0.05);
    const adjacent = [];
    for (let ancestor = node.parentElement; ancestor; ancestor = ancestor.parentElement) {
      adjacent.unshift(getComputedStyle(ancestor).backgroundColor);
    }
    const style = getComputedStyle(node);
    const surface = [...adjacent, style.backgroundColor];
    const ringSurface = parseFloat(style.outlineOffset) < 0 ? surface : adjacent;
    const border = luminance([...surface, style.borderTopColor]);
    return {
      text: ratio(luminance([...surface, style.color]), luminance(surface)),
      border: Math.min(ratio(border, luminance(surface)), ratio(border, luminance(adjacent))),
      focus: ratio(luminance([...ringSurface, style.outlineColor]), luminance(ringSurface)),
    };
  });
  assert.ok(text >= 4.5, `Text contrast ${text.toFixed(2)} for ${locator}`);
  if (bounds.border) assert.ok(border >= 3, `Boundary contrast ${border.toFixed(2)} for ${locator}`);
  if (bounds.focus) assert.ok(focus >= 3, `Focus contrast ${focus.toFixed(2)} for ${locator}`);
}

async function assertFocused(locator) {
  const node = await locator.elementHandle();
  try {
    await locator.page().waitForFunction(element => document.activeElement === element, node, { timeout: 5000 });
  } finally {
    await node.dispose();
  }
}

async function assertVisibleFocus(locator) {
  await assertFocused(locator);
  assert.equal(await locator.evaluate(node => {
    const bounds = node.getBoundingClientRect();
    const style = getComputedStyle(node);
    const outline = parseFloat(style.outlineWidth);
    const outset = Math.max(0, outline + parseFloat(style.outlineOffset));
    const hit = document.elementFromPoint(bounds.x + bounds.width / 2, bounds.y + bounds.height / 2);
    return node.matches(':focus-visible') && style.outlineStyle !== 'none' && outline > 0
      && bounds.top >= outset && bounds.bottom + outset <= innerHeight && node.contains(hit);
  }), true, `Visible keyboard focus for ${locator}`);
  await assertContrast(locator, { focus: true });
}

async function checkShortWorkflow(page, base) {
  await page.setViewportSize({ width: 512, height: 340 });
  await page.context().addCookies([{ name: 'lbb_locale', value: 'de', url: base.origin }]);
  await openSynthetic(page, base, '/ai/workflow');
  assert.equal(await page.locator('.workflow-scroll').evaluate(node => getComputedStyle(node).overflow), 'visible');
  assert.equal(await page.locator('.lbb-product-bar').evaluate(node => getComputedStyle(node).position), 'static');
  assert.equal(await page.locator('html').evaluate(node => node.scrollWidth), 512);
  const row = page.locator('[data-workflow-row]').filter({ has: page.locator('[data-workflow-open][href*="workflow-rules"]') }).first();
  const more = row.locator('.workflow-more > summary');
  await row.locator('[data-workflow-open]').press('Tab');
  await assertVisibleFocus(more);
  await more.press('Enter');
  const defer = row.getByRole('button', { name: 'Zurückstellen', exact: true });
  await defer.waitFor();
  for (const theme of ['light', 'dark', 'system']) {
    await page.locator('html').evaluate((node, theme) => { node.dataset.theme = theme; }, theme);
    await assertContrast(defer, { border: true });
    await defer.hover();
    await assertContrast(defer, { border: true });
    await more.hover();
  }
  await page.keyboard.press('Escape');
  await assertVisibleFocus(more);
  assert.equal(await defer.isVisible(), false);

  // Visible list heights after selection on 21b065d at these CSS viewports.
  for (const [height, baseline] of [[421, 118], [480, 177], [600, 297]]) {
    await page.setViewportSize({ width: 512, height });
    await openSynthetic(page, base, '/ai/workflow');
    const selection = row.locator('[data-workflow-select]');
    await selection.press('Space');
    assert.equal(await selection.isChecked(), true);
    await row.locator('[data-workflow-open]').press('Tab');
    await assertVisibleFocus(more);
    const list = await page.locator('.workflow-scroll').evaluate(node => {
      const rect = node.getBoundingClientRect();
      return { top: Math.max(0, rect.top), bottom: Math.min(innerHeight, rect.bottom) };
    });
    assert.ok(list.bottom - list.top >= Math.max(baseline, Math.min(height * 0.4, 160)),
      `512×${height}: selection shrinks the visible list to ${list.bottom - list.top}px`);
    const action = await more.boundingBox();
    assert.ok(action && action.y >= list.top && action.y + action.height <= list.bottom,
      `512×${height}: the focused row action is clipped by the list`);
  }
}

async function checkRestoredPaletteCommands(page, base) {
  await page.context().addCookies([{ name: 'lbb_locale', value: 'de', url: base.origin }]);
  await openSynthetic(page, base, '/');
  await assertShortcutIgnored(page.locator('#studio-url'), 'Control+k');
  await openSynthetic(page, base, '/statistics');
  const main = page.locator('#main');
  await main.evaluate(node => {
    const editor = document.createElement('div');
    editor.contentEditable = 'true';
    editor.textContent = 'Synthetic editor';
    node.prepend(editor);
  });
  await assertShortcutIgnored(main.locator('[contenteditable="true"]'), 'Control+k');
  await main.press('Control+k');
  const palette = page.locator('[data-palette][open]');
  const input = palette.getByRole('combobox');
  await assertFocused(input);
  for (const [query, label, href] of [
    ['Erfassen', 'URL erfassen', '/#studio-url'],
    ['Eingang', 'Eingang', '/inbox'],
    ['Systemstatus', 'Status', '/status'],
  ]) {
    await input.fill(query);
    // Group labels repeat workspace names (e.g. "Eingang"), so anchor on the destination.
    const option = palette.locator(`[role="option"][data-href="${href}"]`)
      .filter({ has: page.getByText(label, { exact: true }) });
    await option.waitFor();
    assert.equal(await option.getAttribute('data-href'), href);
  }
  await page.keyboard.press('Escape');
  await assertFocused(main);
}

async function assertShortcutIgnored(field, shortcut) {
  await field.focus();
  await field.press(shortcut);
  await assertFocused(field);
  assert.equal(await field.page().locator('[data-palette][open]').count(), 0);
}

async function checkServerFeedbackError(page, base) {
  await openSynthetic(page, base, '/ai/gmail-follow-up');
  const reminder = page.locator('.gmail-follow-up-item').filter({ has: page.locator('select[required]') }).first();
  await reminder.locator('summary').press('Enter');
  const formPath = await reminder.locator('form').getAttribute('action');
  const action = base.origin + formPath;
  const casePath = await reminder.locator('a[href$="#gmail-tracking"]').getAttribute('href');
  const errorPost = route => route.request().method() === 'POST' ? route.continue() : route.fallback();
  await page.route(action, errorPost);
  try {
    for (const scope of ['details[open]', '#gmail-tracking']) {
      if (scope === '#gmail-tracking') await openSynthetic(page, base, casePath);
      const form = page.locator(`${scope} form[action="${formPath}"]`);
      const feedback = form.locator('textarea');
      await form.locator('[name="reason"]').selectOption('text_bad');
      await form.locator('[name="redraft"]').check();
      await feedback.fill(' \t ');
      await form.evaluate(node => { node.noValidate = true; });
      const [response] = await Promise.all([
        page.waitForNavigation(),
        form.locator('button[type="submit"]').press('Enter'),
      ]);
      assert.equal(response.status(), 422);
      assert.equal(response.headers()['x-librebugbounty-demo'], 'synthetic');
      await assertVisibleFocus(feedback);
      assert.equal(await feedback.getAttribute('aria-invalid'), 'true');
      assert.equal(await feedback.inputValue(), ' \t ');
      assert.equal(await form.locator('[name="reason"]').inputValue(), 'text_bad');
      assert.equal(await form.locator('[name="redraft"]').isChecked(), true);
      const error = form.getByRole('alert');
      assert.equal(await feedback.getAttribute('aria-describedby'), await error.getAttribute('id'));
      assert.equal(await error.innerText(), 'Bitte gib Feedback zum Entwurf ein.');
    }
  } finally {
    await page.unroute(action, errorPost);
  }
}

async function assertStudioWidth(page, width) {
  assert.equal(await page.evaluate(() => document.documentElement.scrollWidth), width);
  assert.equal(await page.locator('.lbb-product-bar').evaluate(node => node.scrollWidth), width);
  assert.equal(await page.locator('.studio-header').evaluate(node => node.scrollWidth), width);
}

async function checkProductDock(page, base, fixture, viewport, locale, take) {
  const mobile = viewport.width <= 1024;
  const footer = page.locator('.lbb-product-bar');
  const picker = footer.locator('[data-workspace-picker]');
  const summary = picker.locator('summary');
  const desktopLinks = footer.locator('.studio-workspace-nav');
  const menu = mobile ? picker.locator('nav') : desktopLinks;
  const finding = '/findings/' + fixture.detailId;
  await openSynthetic(page, base, finding);
  const names = workspaceNames[locale];
  const entries = destinations.map((href, i) => [href, names[i]]);
  const visibleEntries = mobile ? entries.slice(2) : entries;
  const links = menu.locator('a');
  const selected = menu.locator('a[aria-current="true"]');
  const bar = await footer.boundingBox();
  assert.equal(bar.y + bar.height, viewport.height);
  assert.equal(bar.height, mobile ? 56 : 44);
  await assertStudioWidth(page, viewport.width);
  assert.equal(await desktopLinks.isVisible(), !mobile);
  assert.equal(await picker.isVisible(), mobile);
  const quickIntake = footer.locator('[data-shortcut-action="nav.intake"]');
  const quickReview = footer.locator(':scope > a[data-shortcut-action="nav.review"]');
  const quickInbox = footer.locator(':scope > a[href="/inbox"]');
  const quickExport = desktopLinks.locator('[data-shortcut-action="nav.export"]');
  assert.equal(await quickIntake.isVisible(), true);
  assert.equal(await quickIntake.getAttribute('href'), '/#studio-url');
  assert.equal(await quickReview.isVisible(), mobile);
  assert.equal(await quickInbox.isVisible(), mobile);
  assert.equal(await quickExport.isVisible(), !mobile);
  if (mobile) assert.ok(Number(await quickReview.locator('[data-footer-count="review"]').innerText()) > 0);
  if (viewport.width <= 700) {
    const help = await page.locator('[data-shortcut-help]').boundingBox();
    assert.ok(help.width >= 44 && help.height >= 44);
  }
  assert.ok((await quickIntake.boundingBox()).height >= 44);
  assert.equal(await quickIntake.evaluate(link => getComputedStyle(link).flexDirection), mobile ? 'column' : 'row');
  assert.equal(await (mobile ? summary : selected).evaluate(link => getComputedStyle(link, '::before').height), '2px');
  assert.equal(await selected.getAttribute('aria-current'), 'true');
  assert.deepEqual(await links.evaluateAll(anchors => anchors.map(a => [a.getAttribute('href'), a.querySelector('.lbb-product-label').firstChild.textContent.trim()])),
    visibleEntries);
  assert.doesNotMatch(await footer.innerText(), /Alt\+Shift/);
  assert.equal(await page.locator('[data-shortcut-action="nav.intake"]').getAttribute('aria-keyshortcuts'), 'Alt+Shift+1');
  assert.equal(await page.locator('[data-shortcut-action="nav.status"]').getAttribute('aria-keyshortcuts'), 'Alt+Shift+4');
  assert.equal(await menu.locator('[href="/ai/workflow"]').getAttribute('aria-keyshortcuts'), 'Alt+Shift+3');
  const inbox = mobile ? quickInbox : desktopLinks.locator('a[href="/inbox"]');
  assert.match(await inbox.getAttribute('title'), locale === 'de' ? /heute fällig, .*überfällig/ : /due today, .*overdue/);
  assert.equal(await inbox.locator('[data-footer-count="inbox"]').getAttribute('aria-hidden'), 'true');
  assert.equal(await inbox.locator('[data-footer-warning] > span').isVisible(), !mobile);
  await assertContrast(inbox.locator('[data-footer-warning]'));
  await take?.('fall');

  if (mobile) {
    assert.equal(await summary.locator(':scope > span:not(.lbb-visually-hidden)').innerText(), locale === 'de' ? 'Mehr' : 'More');
    assert.equal(await summary.locator('.lbb-visually-hidden').textContent(), ', ' + names[2]);
    assert.equal(await summary.getAttribute('data-current-workspace'), '');
    assert.ok((await summary.boundingBox()).height >= 48);
    await summary.press('Space');
    await menu.waitFor();
    await take?.('bereiche');
  }
  const boxes = await links.evaluateAll(anchors => anchors.map(anchor => anchor.getBoundingClientRect().toJSON()));
  for (const box of boxes) {
    assert.ok(box.width >= 44 && box.height >= 44 && box.x >= 0 && box.right <= viewport.width);
  }
  if (!mobile) {
    const groups = desktopLinks.locator('[role="group"]');
    assert.equal(await groups.count(), 2);
    assert.deepEqual(await groups.evaluateAll(nodes => nodes.map(node => getComputedStyle(node).borderInlineStartWidth)), ['1px', '1px']);
    const tools = desktopLinks.locator('.lbb-product-tools a');
    for (const tool of await tools.all()) {
      await assertContrast(tool);
      const labelBox = await tool.locator('.lbb-product-label').boundingBox();
      assert.equal(labelBox.width === 1, viewport.width < 1280);
      assert.ok(await tool.getAttribute('title'));
    }
  }
  await assertContrast(selected);
  const report = menu.locator('a[href="/ai/workflow"]');
  await assertContrast(report);
  await report.hover();
  await assertContrast(report);
  await report.press('Tab');
  const ai = menu.locator('a[href="/ai/models"]');
  assert.equal(await ai.evaluate(node => document.activeElement === node && node.matches(':focus-visible')), true);
  await assertContrast(ai, { focus: true });
  if (mobile) {
    await ai.press('Escape');
    await assertFocused(summary);
    assert.equal(await menu.isVisible(), false);
  }
  const workspaceTargets = ['/ai/models', '/statistics', '/ai/gmail-follow-up', '/export'];
  for (const target of workspaceTargets) {
    if (mobile) {
      await summary.press('Enter');
      await menu.waitFor();
      for (const [href] of visibleEntries) {
        await page.keyboard.press('Tab');
        if (href === target) break;
      }
      await assertFocused(menu.locator(`a[href="${target}"]`));
    }
    await menu.locator(`a[href="${target}"]`).press('Enter');
    await page.waitForURL(base.origin + target);
    await assertFocused(page.locator('#main'));
    assert.equal(await menu.locator('[aria-current]').getAttribute('href'), target);
    if (mobile) {
      assert.equal(await summary.locator('.lbb-visually-hidden').textContent(), ', ' + visibleEntries.find(([href]) => href === target)[1]);
      assert.equal(await summary.getAttribute('data-current-workspace'), '');
    }
    await assertStudioWidth(page, viewport.width);
    await openSynthetic(page, base, finding);
  }
  await quickIntake.click();
  await page.waitForURL(base.origin + '/#studio-url');
  await assertFocused(page.locator('#studio-url'));
  if (mobile) {
    // Pinned destinations show their own active state; the picker keeps its neutral label.
    assert.equal(await summary.getAttribute('data-current-workspace'), null);
    assert.equal(await quickIntake.getAttribute('aria-current'), 'true');
    await openSynthetic(page, base, '/review');
    assert.equal(await summary.getAttribute('data-current-workspace'), null);
    assert.equal(await quickReview.getAttribute('aria-current'), 'true');
    await quickInbox.click();
    await page.waitForURL(base.origin + '/inbox');
    assert.equal(await summary.getAttribute('data-current-workspace'), null);
    assert.equal(await quickInbox.getAttribute('aria-current'), 'true');
    assert.equal(await footer.evaluate(node => node.scrollWidth), viewport.width);
  }
  return bar;
}

async function checkDesign(page, base, fixture, viewport, colorScheme, screenshots) {
  const context = page.context();
  const footer = page.locator('.lbb-product-bar');
  const finding = '/findings/' + fixture.detailId;
  const assertWidth = () => assertStudioWidth(page, viewport.width);
  const take = async (name, locale) => {
    if (screenshots && locale === 'de') {
      await page.evaluate(() => document.fonts.ready);
      await page.screenshot({ path: path.join(screenshots, `design-p1-${colorScheme}-${viewport.width}-${name}.png`),
        animations: 'disabled', caret: 'hide' });
    }
  };
  for (const locale of ['de', 'en']) {
    await context.addCookies([{ name: 'lbb_locale', value: locale, url: base.origin }]);
    await openSynthetic(page, base, '/about');
    assert.match(await page.locator('[data-about-release] .studio-about-version').innerText(), /v2\.2\.1/);
    assert.equal(await page.locator('[data-release-notes] li').first().locator('strong').innerText(),
      locale === 'de' ? 'Navigation und Darstellung' : 'Navigation and appearance');
    const bar = await checkProductDock(page, base, fixture, viewport, locale, name => take(name, locale));
    await openSynthetic(page, base, finding);
    await assertContrast(page.locator('.studio-detail-back'));
    const caseAction = page.locator('[data-disclosure-stepper] [aria-current="step"] .lbb-btn');
    assert.ok((await caseAction.boundingBox()).height >= 44);
    await assertContrast(caseAction);
    const skip = page.locator('.lbb-skip-link');
    await skip.press('Enter');
    await assertFocused(page.locator('#main'));
    const search = page.locator('[data-palette-open]');
    await search.press('Enter');
    const dialog = page.locator('[data-palette][open]');
    await dialog.waitFor();
    await assertFocused(dialog.getByRole('combobox'));
    const commands = await dialog.locator('template').evaluate(template => [...template.content.querySelectorAll('a')].map(a => a.getAttribute('href')));
    for (const href of destinations) assert.ok(commands.includes(href));
    // Native focus restoration can precede the palette's queued close handler.
    await dialog.evaluate(node => {
      node.addEventListener('close', () => { node.dataset.paletteClosed = ''; }, { once: true });
    });
    await page.keyboard.press('Escape');
    await page.locator('[data-palette][data-palette-closed]').waitFor({ state: 'attached' });
    await assertFocused(search);
    const services = page.locator('[data-utility-open="status"]');
    await services.focus();
    await assertFocused(services);
    const [statusResponse] = await Promise.all([
      page.waitForResponse(response => response.url() === base.origin + '/status?fragment=1', { timeout: 20000 }),
      page.keyboard.press('Enter'),
    ]);
    assert.equal(statusResponse.status(), 200);
    const status = page.locator('dialog [data-utility-content="status"]');
    await status.waitFor({ timeout: 20000 });
    const warning = await status.getAttribute('data-utility-warning');
    await page.keyboard.press('Escape');
    await assertFocused(services);
    if (warning === 'true') {
      assert.match(await services.locator('.lbb-service-warning').innerText(), locale === 'de' ? /Warnung/ : /Warning/);
      await assertContrast(services.locator('.lbb-service-warning'));
    }
    await assertWidth();

    await openSynthetic(page, base, '/ai/workflow');
    const row = page.locator('[data-workflow-row]').filter({ has: page.locator('[data-workflow-open][href*="workflow-rules"]') }).first();
    await row.scrollIntoViewIfNeeded();
    await assertWidth();
    const primary = row.locator('[data-workflow-open]');
    assert.equal(await primary.count(), 1);
    assert.ok((await primary.boundingBox()).height >= 44);
    await assertContrast(primary);
    await take('ablauf', locale);
    const more = row.locator('.workflow-more > summary');
    await more.press('Enter');
    assert.equal(await more.evaluate(node => node.parentElement.open), true);
    const actions = row.locator('.lbb-form-actions button');
    const actionBoxes = await actions.evaluateAll(buttons => buttons.map(button => button.getBoundingClientRect().toJSON()));
    assert.ok(actionBoxes.length > 1);
    assert.ok(actionBoxes.every(box => box.height >= 44 && box.right <= viewport.width));
    if (viewport.width <= 390) {
      assert.ok(actionBoxes.every((box, index) => index === 0 || box.top > actionBoxes[index - 1].bottom),
        'Form actions stack on narrow viewports');
    }
    await assertWidth();
    const history = row.locator('.workflow-more-content details > summary').last();
    await history.press('Escape');
    await assertFocused(more);
    assert.equal(await more.evaluate(node => node.parentElement.open), false);
    const caseLink = row.locator('.workflow-cases a').first();
    const caseTarget = await caseLink.getAttribute('href');
    await caseLink.press('Enter');
    await page.waitForURL(base.origin + caseTarget);
    await openSynthetic(page, base, '/ai/workflow');
    const primaryTarget = await primary.getAttribute('href');
    await row.press('Enter');
    await page.waitForURL(base.origin + primaryTarget);

    await openSynthetic(page, base, '/ai/workflow?stage=decision');
    const evidence = page.locator('[data-workflow-row]').filter({ has: page.locator('summary[data-workflow-open]') }).first();
    const evidenceSummary = evidence.locator('summary[data-workflow-open]');
    await evidence.press('Enter');
    await assertFocused(evidenceSummary);
    assert.equal(await evidenceSummary.evaluate(node => node.parentElement.open), true);
    await evidenceSummary.press('Escape');
    await assertFocused(evidenceSummary);
    assert.equal(await evidenceSummary.evaluate(node => node.parentElement.open), false);

    await openSynthetic(page, base, '/ai/gmail-follow-up');
    const reminder = page.locator('.gmail-follow-up-item').filter({ has: page.locator('select[required]') }).first();
    await reminder.locator('summary').press('Enter');
    const submit = reminder.locator('button[type="submit"]');
    const select = reminder.locator('select');
    await submit.press('Enter');
    await assertFocused(select);
    await assertContrast(select, { border: true });
    assert.ok((await submit.boundingBox()).height >= 44);
    assert.equal(await submit.evaluate((node, footerTop) => node.getBoundingClientRect().bottom <= footerTop, bar.y), true);
    await take('formular', locale);
    const feedback = reminder.locator('textarea');
    await select.selectOption('text_bad');
    assert.equal(await feedback.evaluate(node => node.required), true);
    for (const value of ['', ' \t ']) {
      await feedback.fill(value);
      await submit.press('Enter');
      await assertFocused(feedback);
      assert.equal(await feedback.getAttribute('aria-invalid'), 'true');
      assert.equal(await reminder.getByRole('alert').innerText(),
        locale === 'de' ? 'Bitte gib Feedback zum Entwurf ein.' : 'Enter feedback on the draft.');
    }
    await assertShortcutIgnored(feedback, 'Control+k');
    await assertShortcutIgnored(feedback, 'Alt+Shift+Digit3');
    await feedback.fill('Synthetic feedback');
    assert.equal(await feedback.getAttribute('aria-invalid'), null);
    assert.equal(await reminder.getByRole('alert').count(), 0);
    await select.selectOption('other');
    assert.equal(await feedback.evaluate(node => node.required), false);

    await openSynthetic(page, base, '/review');
    const compact = page.locator('[data-review-density-toggle]');
    await compact.press('Enter');
    assert.equal(await footer.isVisible(), false);
    assert.match(await compact.innerText(), locale === 'de' ? /Navigation einblenden/ : /Show navigation/);
    await compact.press('Enter');
    assert.equal(await footer.isVisible(), true);
  }
}

async function main() {
  const args = process.argv.slice(2);
  const update = args.includes('--write-baseline');
  const navigationOnly = args.includes('--navigation-only');
  const withoutBaselines = args.includes('--without-baselines');
  assert.ok(!update || (!navigationOnly && !withoutBaselines), 'Baseline updates require the full catalog.');
  const [url, ...extra] = args.filter(arg => !['--write-baseline', '--navigation-only', '--without-baselines'].includes(arg));
  const base = new URL(url || process.env.LBB_DEMO_URL || 'http://web:18765');
  assert.ok(!extra.length && base.protocol === 'http:' && ['web', 'localhost', '127.0.0.1', '[::1]'].includes(base.hostname)
    && Number(base.port) >= 1024 && !base.username && !base.password && base.pathname === '/' && !base.search && !base.hash,
  'Use a local HTTP demo origin with an explicit non-privileged port.');
  const marker = await fetch(base.origin + '/__demo/fixtures', { redirect: 'error', signal: AbortSignal.timeout(5000) });
  assert.equal(marker.status, 200);
  assert.equal(marker.headers.get('x-librebugbounty-demo'), 'synthetic');

  const fixture = await marker.json();
  const screenshots = process.env.LBB_DESIGN_SCREENSHOTS;
  const results = screenshots ?? path.join(root, 'var/component-catalog');
  if (screenshots) {
    assert.ok(path.isAbsolute(screenshots) && path.relative(root, screenshots).startsWith('..' + path.sep));
    await fs.mkdir(screenshots, { recursive: true });
  }
  const modules = process.env.PLAYWRIGHT_WORKER_NODE_MODULES || path.join(root, 'playwright-worker/node_modules');
  const { chromium } = require(path.resolve(modules, 'playwright'));
  const browser = await chromium.launch({ headless: true });
  const mismatches = [];
  try {
    if (update) await fs.mkdir(baselines, { recursive: true });
    for (const colorScheme of ['dark', 'light']) {
      for (const viewport of viewports) {
        const context = await browser.newContext({ viewport, colorScheme, deviceScaleFactor: 1,
          reducedMotion: 'reduce', locale: 'en-US', timezoneId: 'Europe/Berlin', serviceWorkers: 'block' });
        try {
          await context.route('**/*', route => {
            const request = route.request();
            return request.method() === 'GET' && new URL(request.url()).origin === base.origin
              ? route.continue() : route.abort();
          });
          const page = await context.newPage();
          page.setDefaultTimeout(8000);
          await page.clock.setFixedTime(new Date('2026-11-27T12:00:00Z'));
          if (navigationOnly) {
            for (const locale of ['de', 'en']) {
              await context.addCookies([{ name: 'lbb_locale', value: locale, url: base.origin }]);
              await checkProductDock(page, base, fixture, viewport, locale);
            }
            console.log(`PASS product dock at ${viewport.width}px in ${colorScheme} (DE and EN)`);
            continue;
          }
          const response = await page.goto(base.origin + '/dev/components');
          assert.equal(response.status(), 200);
          assert.equal(response.headers()['x-librebugbounty-demo'], 'synthetic');
          const catalog = page.locator('[data-component-catalog]');
          assert.equal(await catalog.getByRole('heading', { name: 'Component catalog' }).count(), 1);
          await page.evaluate(async () => {
            await document.fonts.ready;
          });
          const errorBadge = catalog.locator('.lbb-badge--err').first();
          const errorColor = await errorBadge.evaluate(node => getComputedStyle(node).color);
          assert.equal(await page.locator('html').getAttribute('data-theme'), 'system');
          await page.emulateMedia({ colorScheme: colorScheme === 'dark' ? 'light' : 'dark' });
          assert.notEqual(await errorBadge.evaluate(node => getComputedStyle(node).color), errorColor);
          await page.locator('html').evaluate((node, theme) => { node.dataset.theme = theme; }, colorScheme);
          assert.equal(await errorBadge.evaluate(node => getComputedStyle(node).color), errorColor);
          await assertContrast(errorBadge);
          await page.emulateMedia({ colorScheme });
          await page.locator('html').evaluate(node => { node.dataset.theme = 'system'; });
          const marker = catalog.getByRole('textbox', { name: 'Default marker' });
          await page.keyboard.press('Tab');
          await marker.focus();
          assert.equal(await marker.evaluate(element => element.matches(':focus-visible')), true);
          assert.equal(await page.evaluate(() => document.documentElement.scrollWidth), viewport.width);
          const icons = catalog.locator('[aria-labelledby="catalog-icons"] span[title]:has(> svg.lbb-icon)');
          assert.deepEqual(await icons.evaluateAll(nodes => nodes.map(node => node.title)), [
            'intake', 'download', 'inbox', 'mail', 'clipboard-list', 'review', 'send', 'activity', 'search', 'settings',
            'keyboard', 'info', 'chev-down', 'external', 'refresh', 'check-circle', 'alert', 'plus', 'x',
          ]);

          const name = `instrument-${colorScheme}-${viewport.width}.png`;
          if (!withoutBaselines && baselineWidths.includes(viewport.width)) {
            const screenshot = await catalog.screenshot({ animations: 'disabled', caret: 'hide' });
            const file = path.join(baselines, name);
            if (update) {
              await fs.writeFile(file, screenshot);
            } else if (!(await fs.readFile(file)).equals(screenshot)) {
              await fs.mkdir(results, { recursive: true });
              await fs.writeFile(path.join(results, name), screenshot);
              mismatches.push(name);
            }
          }

          await checkDesign(page, base, fixture, viewport, colorScheme, screenshots);
          if (viewport.width === 390) {
            await checkRestoredPaletteCommands(page, base);
            await checkServerFeedbackError(page, base);
            await checkShortWorkflow(page, base);
            console.log(`PASS workflow focus at 512×340/421/480/600, restored commands, server feedback and contrast in ${colorScheme} system mode`);
          }
          console.log(`PASS navigation and object actions at ${viewport.width}px in ${colorScheme} (DE and EN)`);
        } finally {
          await context.close();
        }
      }
    }
  } finally {
    await browser.close();
  }
  if (navigationOnly || withoutBaselines) return;
  assert.deepEqual(mismatches, [], `Catalog screenshots differ. Actual images are in ${results}.`);
  console.log(update ? 'Wrote four component catalog baselines.' : '4/4 component catalog screenshots match.');
}

main().catch(error => { console.error(error); process.exitCode = 1; });
