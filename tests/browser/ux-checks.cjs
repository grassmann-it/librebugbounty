'use strict';

const fs = require('node:fs/promises');
const path = require('node:path');

const root = path.resolve(__dirname, '../..');
const output = path.join(root, 'var/ux-checks');
const baselinePath = path.join(__dirname, 'ux-checks.baseline.json');
const viewports = [{ width: 1440, height: 900 }, { width: 390, height: 844 }];
const intakeSampleSize = 25;
const intakePageHeight = { min: 1, max: Number.MAX_SAFE_INTEGER, default: 1100 };
const metricNames = ['reviewImageHeightPx', 'smallTextPercent', 'inventoryRowsAboveFold', 'inventoryRowsFullyAboveFold', 'bottomBarHeightPx', 'reviewDockHeightPx',
  'reviewPocAboveFold', 'reviewKeysAboveFold', 'reviewHostnameOccurrences', 'intakeRowsRendered', 'intakePageHeightPx'];
const defaults = {
  '1440x900': { reviewImageMinPx: 560, smallTextMaxPercent: 0, inventoryRowsMin: 12, bottomBarMaxPx: 64, reviewDockMaxPx: 150, reviewPocMin: 1, reviewKeysMin: 5, reviewHostnameMax: 1, intakePageMaxPx: intakePageHeight.default },
  '390x844': { reviewImageMinPx: 220, smallTextMaxPercent: 0, inventoryRowsMin: 1, bottomBarMaxPx: 110, reviewDockMaxPx: 200, reviewPocMin: 0, reviewKeysMin: 5, reviewHostnameMax: 1 },
};

// Config overrides remain useful for different demo fixtures and viewports.
const ranges = {
  reviewDockMaxPx: [0, Number.MAX_SAFE_INTEGER], reviewPocMin: [0, 1],
  reviewKeysMin: [0, 5], reviewHostnameMax: [1, Number.MAX_SAFE_INTEGER],
};

async function readBaseline() {
  try {
    return JSON.parse(await fs.readFile(baselinePath, 'utf8'));
  } catch (error) {
    if (error.code !== 'ENOENT') throw error;
    return {};
  }
}

async function readThresholds() {
  const config = process.env.UX_CHECKS_THRESHOLDS;
  const overrides = config ? JSON.parse(await fs.readFile(config, 'utf8')) : {};
  for (const [viewport, limits] of Object.entries(overrides)) {
    if (!Object.hasOwn(defaults, viewport)) throw new Error(`Unknown threshold viewport ${viewport}`);
    for (const [key, value] of Object.entries(limits)) {
      if (!Object.hasOwn(defaults[viewport], key)) throw new Error(`Unknown threshold ${viewport}.${key}`);
      const [min, max] = ranges[key] ?? [0, Number.MAX_VALUE];
      if (!Number.isFinite(value) || value < min || value > max) {
        throw new Error(`Invalid threshold ${viewport}.${key} (expected ${min}–${max})`);
      }
      if (key === 'intakePageMaxPx' && (!Number.isInteger(value) || value < intakePageHeight.min || value > intakePageHeight.max)) {
        throw new Error(`Invalid threshold ${viewport}.${key}`);
      }
    }
  }
  return Object.fromEntries(Object.entries(defaults).map(([id, limits]) => [id, { ...limits, ...overrides[id] }]));
}

function measure(route) {
  const round = (number) => Math.round(number * 100) / 100;
  const visible = (element) => element.getAttribute('type') !== 'hidden'
    && element.checkVisibility({ opacityProperty: true, visibilityProperty: true });
  // Count each element that owns painted text once, including controls. Rects
  // are required, but text below the fold in a scrollable pane still counts.
  const textOwners = new Set();
  const walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
  for (let node = walker.nextNode(); node; node = walker.nextNode()) {
    const owner = node.parentElement;
    if (!node.nodeValue.trim() || !owner || owner.closest('script, style, noscript, template, select') || !visible(owner)) continue;
    const range = document.createRange();
    range.selectNodeContents(node);
    if (Array.from(range.getClientRects()).some(({ width, height }) => width > 0 && height > 0)) textOwners.add(owner);
  }
  for (const input of document.querySelectorAll('input, textarea, select')) {
    if (['checkbox', 'radio', 'range', 'color', 'file', 'image', 'hidden'].includes(input.type)) continue;
    if (visible(input) && (input.value || input.placeholder || input.selectedOptions?.[0]?.text)) textOwners.add(input);
  }
  const smallTextElements = [...textOwners].filter((element) => parseFloat(getComputedStyle(element).fontSize) < 12).length;

  const height = (selector) => {
    const element = document.querySelector(selector);
    return element && visible(element) ? round(element.getBoundingClientRect().height) : null;
  };
  const metrics = {
    textElements: textOwners.size,
    smallTextElements,
    smallTextPercent: textOwners.size ? round(100 * smallTextElements / textOwners.size) : null,
    bottomBarHeightPx: height('[data-bottom-nav], .studio-workspace-nav'),
  };
  if (route === 'intake') {
    metrics.intakeRowsRendered = document.querySelectorAll('#intake-history-list [data-intake-entry]').length;
    metrics.intakePageHeightPx = document.documentElement.scrollHeight;
  }
  if (route === 'review') {
    const selector = '[data-review-shot]:not([hidden]) [data-review-image]';
    const image = document.querySelector(selector);
    const bar = document.querySelector('[data-bottom-nav], .studio-workspace-nav');
    const dock = document.querySelector('[data-review-action-dock]');
    const bottom = bar && visible(bar) ? bar.getBoundingClientRect().top : innerHeight;
    const aboveFold = (element) => {
      if (!element || !visible(element)) return false;
      const rect = element.getBoundingClientRect();
      let top = 0;
      let limit = bottom;
      if (!dock?.contains(element) && innerWidth < 1000 && dock) limit = Math.min(limit, dock.getBoundingClientRect().top);
      for (let ancestor = element.parentElement; ancestor; ancestor = ancestor.parentElement) {
        if (getComputedStyle(ancestor).overflowY === 'visible') continue;
        const box = ancestor.getBoundingClientRect();
        top = Math.max(top, box.top + ancestor.clientTop);
        limit = Math.min(limit, box.top + ancestor.clientTop + ancestor.clientHeight);
      }
      return rect.top >= top - 1 && rect.bottom <= limit + 1 && rect.left >= -1 && rect.right <= innerWidth + 1;
    };
    metrics.reviewImageHeightPx = image?.naturalHeight ? height(selector) : null;
    metrics.reviewDockHeightPx = height('[data-review-action-dock]');
    metrics.reviewPocAboveFold = Number(aboveFold(document.getElementById('review-url')));
    metrics.reviewKeysAboveFold = ['fixed', 'confirm', 'skip', 'back', 'poc'].filter(action => {
      const control = dock?.querySelector(`[data-review-${action}], [data-shortcut-action="review.${action}"]`);
      return aboveFold(control);
    }).length;
    const hostname = document.getElementById('review-case-host')?.textContent.trim();
    metrics.reviewHostnameOccurrences = hostname ? [...textOwners].filter(owner =>
      [...owner.childNodes].some(node => node.nodeType === Node.TEXT_NODE && node.nodeValue.trim() === hostname)).length : null;
  }
  if (route === 'inventory') {
    const rows = [...document.querySelectorAll('.studio-finding-row[data-finding-id], [data-inventory-row]')];
    const bar = document.querySelector('[data-bottom-nav], .studio-workspace-nav');
    const barBox = bar && visible(bar) ? bar.getBoundingClientRect() : null;
    let partiallyVisible = 0;
    let fullyVisible = 0;
    for (const row of rows) {
      if (!visible(row)) continue;
      const rect = row.getBoundingClientRect();
      let top = 0;
      let bottom = barBox && barBox.bottom >= window.innerHeight - 1 && barBox.left < rect.right && barBox.right > rect.left
        ? Math.min(window.innerHeight, barBox.top) : window.innerHeight;
      for (let ancestor = row.parentElement; ancestor; ancestor = ancestor.parentElement) {
        if (getComputedStyle(ancestor).overflowY === 'visible') continue;
        const box = ancestor.getBoundingClientRect();
        top = Math.max(top, box.top + ancestor.clientTop);
        bottom = Math.min(bottom, box.top + ancestor.clientTop + ancestor.clientHeight);
      }
      if (Math.min(rect.bottom, bottom) > Math.max(rect.top, top)) {
        partiallyVisible++;
        if (rect.top >= top && rect.bottom <= bottom) fullyVisible++;
      }
    }
    metrics.inventoryRowsRendered = rows.length;
    metrics.inventoryRowsAboveFold = partiallyVisible;
    metrics.inventoryRowsFullyAboveFold = fullyVisible;
  }
  return metrics;
}

function assessments(metrics, limits) {
  const rules = [
    ['reviewImageHeightPx', 'min', limits.reviewImageMinPx],
    ['smallTextPercent', 'max', limits.smallTextMaxPercent],
    ['inventoryRowsFullyAboveFold', 'min', limits.inventoryRowsMin],
    ['bottomBarHeightPx', 'max', limits.bottomBarMaxPx],
    ['reviewDockHeightPx', 'max', limits.reviewDockMaxPx],
    ['reviewPocAboveFold', 'min', limits.reviewPocMin],
    ['reviewKeysAboveFold', 'min', limits.reviewKeysMin],
    ['reviewHostnameOccurrences', 'max', limits.reviewHostnameMax],
    ['intakePageHeightPx', 'max', limits.intakePageMaxPx],
  ];
  return Object.fromEntries(rules.filter(([key, , limit]) => Object.hasOwn(metrics, key) && limit !== undefined).map(([key, direction, limit]) => {
    const value = metrics[key];
    const result = value === null ? 'unavailable' : (direction === 'min' ? value >= limit : value <= limit) ? 'within' : 'outside';
    return [key, { direction, limit, result }];
  }));
}

async function probe(context, base, viewport, name, route, limits, baseline) {
  const result = { viewport, name, route, httpStatus: null, errors: [], blockedExternal: [], metrics: {} };
  // Each route has its own page so late console messages cannot be carried into
  // the next measurement. Only the verified local demo origin can be reached.
  const page = await context.newPage();
  await page.route('**/*', async (interception) => {
    const url = new URL(interception.request().url());
    if (url.origin === base && name === 'intake' && url.pathname === '/api/intake/activity') {
      // Keep exactly 25 real demo rows in the rendered sample, including their
      // persisted status. The demo database and the application's limit stay intact.
      const response = await interception.fetch({ maxRedirects: 0 });
      if (!response.ok()) return interception.fulfill({ response });
      const data = await response.json();
      data.history.findings = data.history.findings.slice(0, intakeSampleSize);
      return interception.fulfill({ response, json: data });
    }
    if (url.origin === base) return interception.continue();
    result.blockedExternal.push(url.href);
    return interception.abort();
  });
  await page.routeWebSocket('**/*', (socket) => {
    result.blockedExternal.push(socket.url());
    return socket.close();
  });
  page.on('pageerror', (error) => result.errors.push({ kind: 'js', message: error.message }));
  page.on('console', (entry) => {
    if (entry.type() === 'error') result.errors.push({ kind: 'console', message: entry.text(), url: entry.location().url });
  });
  page.on('response', (response) => {
    if (response.status() >= 400) result.errors.push({ kind: 'http', status: response.status(), url: response.url() });
  });
  try {
    if (name === 'intake') {
      await page.addInitScript(() => localStorage.setItem('librebugbounty.intake.preferences.v1', JSON.stringify({ sessionOnly: false })));
    }
    const response = await page.goto(base + route, { waitUntil: 'networkidle', timeout: 20000 });
    result.httpStatus = response?.status() ?? null;
    if (result.httpStatus !== 200 || response?.headers()['x-librebugbounty-demo'] !== 'synthetic') {
      result.errors.push({ kind: 'http', message: 'Expected HTTP 200 from the synthetic demo server.' });
    }
    if (name === 'intake') {
      await page.waitForFunction((size) => document.querySelectorAll('#intake-history-list [data-intake-entry]').length === size, intakeSampleSize);
    }
    await page.evaluate(async () => { await document.fonts.ready; });
    result.metrics = await page.evaluate(measure, name);
    result.thresholds = assessments(result.metrics, limits);
    if (name === 'intake') {
      for (const [metric, threshold] of Object.entries(result.thresholds)) {
        if (['smallTextPercent', 'intakePageHeightPx'].includes(metric) && threshold.result !== 'within') {
          result.errors.push({ kind: 'smoke', message: `${metric} measured ${result.metrics[metric]} (limit ${threshold.limit})` });
        }
      }
    }
    if (name === 'inventory') {
      for (const metric of ['smallTextPercent', 'inventoryRowsFullyAboveFold']) {
        if (result.thresholds[metric]?.result !== 'within') {
          result.errors.push({ kind: 'metric', message: `${metric} is ${result.metrics[metric]}.` });
        }
      }
    }
    result.baselineDelta = Object.fromEntries(metricNames.filter((key) =>
      Number.isFinite(result.metrics[key]) && Number.isFinite(baseline?.[key]))
      .map((key) => [key, Math.round(100 * (result.metrics[key] - baseline[key])) / 100]));
    if (name === 'review') {
      for (const [metric, verdict] of Object.entries(result.thresholds)) {
        if (verdict.result !== 'within') {
          result.errors.push({ kind: 'threshold', metric, ...verdict, measured: result.metrics[metric] });
        }
      }
    }
    result.screenshot = `${viewport}-${name}.png`;
    await page.screenshot({ path: path.join(output, result.screenshot), animations: 'disabled' });
  } catch (error) {
    result.errors.push({ kind: 'smoke', message: error.message });
  } finally {
    await page.close();
  }
  return result;
}

async function main() {
  const args = process.argv.slice(2);
  const writeBaseline = args.includes('--write-baseline');
  const [url, ...extra] = args.filter((arg) => arg !== '--write-baseline');
  const base = new URL(url || process.env.LBB_DEMO_URL || 'http://web:18765');
  if (extra.length || base.protocol !== 'http:' || !['web', 'localhost', '127.0.0.1', '[::1]'].includes(base.hostname)
      || Number(base.port) < 1024 || base.username || base.password || base.pathname !== '/' || base.search || base.hash) {
    throw new Error('Use a local HTTP demo origin with an explicit port of 1024 or higher.');
  }
  const run = { base: base.origin, generatedAt: new Date().toISOString(), results: [] };
  await fs.mkdir(output, { recursive: true });
  try {
    const response = await fetch(`${base.origin}/__demo/fixtures`, { redirect: 'error', signal: AbortSignal.timeout(5000) });
    if (response.status !== 200 || response.headers.get('x-librebugbounty-demo') !== 'synthetic') {
      throw new Error('The server did not provide the synthetic demo marker.');
    }
    const { detailId, findingCount } = await response.json();
    if (!/^[a-f0-9-]{36}$/.test(detailId) || !Number.isInteger(findingCount)) throw new Error('Invalid demo fixture metadata.');
    run.findingCount = findingCount;
    const routes = { intake: '/', review: '/review', inventory: '/findings', detail: `/findings/${detailId}`,
      status: '/status', settings: '/settings' };
    const thresholds = await readThresholds();
    const baseline = await readBaseline();
    const modules = process.env.PLAYWRIGHT_WORKER_NODE_MODULES || path.join(root, 'playwright-worker/node_modules');
    const { chromium } = require(path.resolve(modules, 'playwright'));
    const browser = await chromium.launch({ headless: true });
    try {
      for (const viewport of viewports) {
        const id = `${viewport.width}x${viewport.height}`;
        const context = await browser.newContext({ viewport, locale: 'en-US', serviceWorkers: 'block' });
        try {
          for (const [name, route] of Object.entries(routes)) {
            run.results.push(await probe(context, base.origin, id, name, route, thresholds[id], baseline[id]?.[name]));
          }
        } finally {
          await context.close();
        }
      }
    } finally {
      await browser.close();
    }
    if (writeBaseline && run.results.every(({ errors }) => errors.length === 0)) {
      const values = {};
      for (const { viewport, name, metrics } of run.results) {
        values[viewport] ??= {};
        values[viewport][name] = Object.fromEntries(metricNames.filter((key) => Object.hasOwn(metrics, key)).map((key) => [key, metrics[key]]));
      }
      await fs.writeFile(baselinePath, `${JSON.stringify(values, null, 2)}\n`);
    }
  } catch (error) {
    run.error = error.message;
  }

  const failed = run.results.filter(({ errors }) => errors.length).length;
  await fs.writeFile(path.join(output, 'results.json'), `${JSON.stringify(run, null, 2)}\n`);
  console.log(`${run.results.length - failed}/${run.results.length} route checks passed. See var/ux-checks/results.json.`);
  if (run.error) console.error(run.error);
  if (run.error || failed) process.exitCode = 1;
}

main().catch((error) => { console.error(error); process.exitCode = 1; });
