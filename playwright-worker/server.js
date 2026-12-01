const http = require('http');
const { execFile } = require('child_process');
const { randomBytes, timingSafeEqual, createHash } = require('crypto');
const { mkdtemp, readFile, rm } = require('fs/promises');
const os = require('os');
const path = require('path');
const { chromium, firefox } = require('playwright');

const port = parseInt(process.env.PORT || '3000', 10);
const DEFAULT_SCREENSHOT_SETTLE_MS = 3000;
const DEFAULT_CHALLENGE_WAIT_MS = 30000;
const DESKTOP_CAPTURE_TIMEOUT_MS = 2500;
const DESKTOP_CAPTURE_ATTEMPTS = 2;
const DESKTOP_CAPTURE_RETRY_DELAY_MS = 150;
const CHALLENGE_POLL_MS = 500;
const DIALOG_RENDER_DELAY_MS = 400;
const POST_CAPTURE_DIALOG_GRACE_MS = 50;
const INTERACTIVE_SESSION_TTL_MS = 20 * 60 * 1000;
const INTERACTIVE_INPUT_WAIT_MS = 500;
const MAX_INTERACTIVE_SESSIONS = 1;
const INTERACTIVE_DIALOG_CAPTURE_TIMEOUT_MS = 6000;
const MAX_INTERACTIVE_DIALOG_CAPTURE_ATTEMPTS = 2;
const MAX_INTERACTIVE_DIALOG_EVENTS_PER_ARM = 20;
const MAX_INTERACTIVE_URL_CANDIDATES = 24;
const INTERACTIVE_SWEEP_MS = 30000;
const INTERACTIVE_OPERATION_TIMEOUT_MS = 15000;
const MAX_BODY_BYTES = 64 * 1024;
const SESSION_ID_PATTERN = /^[a-f0-9]{48}$/;
const OBSERVATION_SCHEMA = 1;
const OBSERVATION_MAX_RAW_HTML_BYTES = 1024 * 1024;
const OBSERVATION_MAX_DOM_TEXT_BYTES = 512 * 1024;
// Persistence keeps the reported original size next to the stored, possibly
// truncated text and accepts at most twice the transport limit for it.
const OBSERVATION_MAX_REPORTED_RAW_BYTES = 2 * 1024 * 1024;
const OBSERVATION_MAX_REPORTED_DOM_BYTES = 1024 * 1024;
// Guard for response.body(): a body declared larger than the size persistence
// can record a total for is skipped instead of pulled into worker memory only
// to be truncated away again.
const OBSERVATION_MAX_BODY_READ_BYTES = 2 * 1024 * 1024;
const OBSERVATION_MAX_HEADER_VALUE_BYTES = 1024;
const OBSERVATION_MAX_CONTENT_TYPE_BYTES = 255;
const OBSERVATION_MAX_HEADERS = 24;
const OBSERVATION_MAX_REDIRECTS = 32;
const OBSERVATION_MAX_URL_BYTES = 8192;
const OBSERVATION_MAX_ERROR_BYTES = 500;
const OBSERVATION_READ_TIMEOUT_MS = 5000;
// Header subset that helps classify a response. cookie, set-cookie and
// authorization are deliberately absent: an observation is retained evidence
// and must not carry session or credential material. Every name matches the
// lowercase token pattern the persistence side validates.
const OBSERVATION_HEADERS = new Set([
  'cache-control',
  'content-disposition',
  'content-encoding',
  'content-language',
  'content-length',
  'content-security-policy',
  'content-type',
  'date',
  'etag',
  'expires',
  'last-modified',
  'location',
  'pragma',
  'referrer-policy',
  'server',
  'transfer-encoding',
  'vary',
  'x-aspnet-version',
  'x-aspnetmvc-version',
  'x-content-type-options',
  'x-drupal-cache',
  'x-drupal-dynamic-cache',
  'x-frame-options',
  'x-generator',
  'x-powered-by',
  'x-runtime',
  'x-ua-compatible',
  'x-xss-protection',
]);
// Bodies that cannot carry a reflected marker.
const OBSERVATION_BINARY_CONTENT_TYPE = /^(?:image|video|audio|font|model)\//i;
const OBSERVATION_BINARY_CONTENT_TYPES = new Set([
  'application/octet-stream',
  'application/pdf',
  'application/zip',
  'application/gzip',
  'application/x-tar',
  'application/wasm',
  'application/x-shockwave-flash',
]);

function challengeSnapshotIsActive(snapshot = {}) {
  if (snapshot.selectorMatched === true) {
    return true;
  }

  const title = String(snapshot.title || '').toLowerCase();
  const bodyText = String(snapshot.bodyText || '').toLowerCase();
  const titleMatched = [
    'checking your browser',
    'just a moment',
    'attention required! | cloudflare',
  ].some((marker) => title.includes(marker));
  const bodyMatched = [
    'checking your browser',
    'verify you are human',
    'verifying you are human',
    'performing security verification',
    'enable javascript and cookies to continue',
    'needs to review the security of your connection',
    'überprüfen, ob sie ein mensch sind',
    'sicherheitsüberprüfung wird durchgeführt',
  ].some((marker) => bodyText.includes(marker));

  return titleMatched || bodyMatched;
}

async function inspectChallengePage(page) {
  try {
    const snapshot = await page.evaluate(() => ({
      title: document.title || '',
      bodyText: (document.body?.innerText || '').slice(0, 20000),
      url: window.location.href,
      selectorMatched: Boolean(document.querySelector([
        '#challenge-running',
        '#cf-challenge-running',
        '#challenge-form',
        '[data-translate="checking_browser"]',
        'script[src*="/cdn-cgi/challenge-platform/"]',
        'form[action*="/cdn-cgi/challenge-platform/"]',
      ].join(','))),
    }));

    const active = challengeSnapshotIsActive(snapshot);
    return {
      state: active ? 'detected' : 'cleared',
      active,
      snapshot: {
        title: snapshot.title,
        url: snapshot.url,
        selectorMatched: snapshot.selectorMatched,
      },
    };
  } catch (error) {
    return {
      state: 'unknown',
      active: null,
      snapshot: { error: error.message },
    };
  }
}

async function responseIsChallenge(response) {
  if (response === null) {
    return false;
  }

  try {
    const headers = await response.allHeaders();
    return String(headers['cf-mitigated'] || '').toLowerCase() === 'challenge';
  } catch (error) {
    return false;
  }
}

async function waitForChallengeToClear(page, maximumMs, wait, shouldStop = () => false) {
  const startedAt = Date.now();
  let lastInspection = await inspectChallengePage(page);

  while (lastInspection.active && Date.now() - startedAt < maximumMs && !shouldStop()) {
    const remainingMs = maximumMs - (Date.now() - startedAt);
    await wait(Math.min(CHALLENGE_POLL_MS, remainingMs));
    lastInspection = await inspectChallengePage(page);
  }

  return {
    cleared: lastInspection.active === false ? true : lastInspection.active === true ? false : null,
    waitedMs: Date.now() - startedAt,
    snapshot: lastInspection.snapshot,
  };
}

function sendJson(res, statusCode, payload) {
  res.writeHead(statusCode, { 'Content-Type': 'application/json; charset=utf-8' });
  res.end(JSON.stringify(payload));
}

async function readJson(req) {
  const chunks = [];
  let size = 0;
  if (Number(req.headers['content-length']) > MAX_BODY_BYTES) {
    req.pause();
    throw Object.assign(httpError(413, 'Request body exceeds 65536 bytes.'), { closeConnection: true });
  }
  await new Promise((resolve, reject) => {
    let rejected = false;
    req.on('data', (chunk) => {
      if (rejected) return;
      size += chunk.length;
      if (size > MAX_BODY_BYTES) {
        rejected = true;
        chunks.length = 0;
        req.pause();
        reject(Object.assign(httpError(413, 'Request body exceeds 65536 bytes.'), { closeConnection: true }));
        return;
      }
      chunks.push(chunk);
    });
    req.once('end', resolve);
    req.once('error', reject);
    req.once('aborted', () => reject(httpError(400, 'Request body aborted.')));
  });

  if (!chunks.length) {
    return {};
  }

  let payload;
  try {
    payload = JSON.parse(Buffer.concat(chunks).toString('utf8'));
  } catch {
    throw httpError(400, 'Malformed JSON.');
  }
  if (payload === null || typeof payload !== 'object' || Array.isArray(payload)) {
    throw httpError(400, 'JSON body must be an object.');
  }
  return payload;
}

function httpError(statusCode, message) {
  return Object.assign(new Error(message), { statusCode });
}

function execFileAsync(file, args, options = {}) {
  return new Promise((resolve, reject) => {
    execFile(file, args, options, (error, stdout, stderr) => {
      if (error) {
        error.stdout = stdout;
        error.stderr = stderr;
        reject(error);
        return;
      }

      resolve({ stdout, stderr });
    });
  });
}

async function captureDesktopScreenshot(signal, dependencies = {}) {
  const directory = await mkdtemp(path.join(os.tmpdir(), 'playwright-desktop-'));
  const filePath = path.join(directory, 'screen.png');
  const exec = dependencies.execFileAsync || execFileAsync;
  const wait = dependencies.wait || ((ms) => new Promise((resolve) => setTimeout(resolve, ms)));
  const timeoutMs = dependencies.captureTimeoutMs ?? DESKTOP_CAPTURE_TIMEOUT_MS;
  const attempts = dependencies.captureAttempts ?? DESKTOP_CAPTURE_ATTEMPTS;

  try {
    let lastError = null;
    const failures = [];
    for (let attempt = 1; attempt <= attempts; attempt += 1) {
      const attemptStart = Date.now();
      try {
        await exec('ffmpeg', [
          '-hide_banner',
          '-loglevel', 'error',
          '-nostdin',
          '-y',
          '-f', 'x11grab',
          '-draw_mouse', '0',
          '-video_size', '1440x900',
          '-i', process.env.DISPLAY,
          '-frames:v', '1',
          filePath,
        ], {
          env: {
            ...process.env,
          },
          timeout: timeoutMs,
          signal,
        });
        lastError = null;
        break;
      } catch (error) {
        lastError = error;
        failures.push(describeCaptureError(error, attempt, Date.now() - attemptStart));
        if (signal?.aborted || attempt === attempts) break;
        await wait(DESKTOP_CAPTURE_RETRY_DELAY_MS);
        if (signal?.aborted) break;
      }
    }
    if (lastError !== null) throw new Error(failures.join(' | '));

    const buffer = await readFile(filePath);
    return buffer.toString('base64');
  } finally {
    await rm(directory, { recursive: true, force: true }).catch(() => {});
  }
}

function describeCaptureError(error, attempt = null, elapsedMs = null) {
  const details = [];
  if (attempt !== null) details.push(`attempt ${attempt}`);
  if (elapsedMs !== null) details.push(`${Math.max(0, elapsedMs)}ms`);
  if (error?.code !== undefined && error.code !== null) details.push(`exit ${error.code}`);
  if (error?.signal) details.push(`signal ${error.signal}`);
  else if (error?.killed) details.push('timed out');
  const stderr = String(error?.stderr || '').replace(/\s+/g, ' ').trim().slice(0, 500);
  const suffix = stderr === '' ? '' : `: ${stderr}`;
  return `ffmpeg desktop capture failed${details.length === 0 ? '' : ` (${details.join(', ')})`}${suffix}`;
}

// All headed browsers share the same Xvfb desktop. This FIFO is the final
// ownership boundary even if multiple HTTP or CLI callers reach this process.
let displayLease = Promise.resolve();
const interactiveSessions = new Map();
function withDisplayLease(operation) {
  const current = displayLease.then(operation, operation);
  displayLease = current.catch(() => {});
  return current;
}

function workerMode(dependencies = {}) {
  const mode = dependencies.mode ?? process.env.PLAYWRIGHT_WORKER_MODE ?? 'legacy';
  if (!['legacy', 'retest', 'shot', 'interactive'].includes(mode)) {
    throw new Error(`Invalid PLAYWRIGHT_WORKER_MODE: ${mode}`);
  }
  return mode;
}

function requireGeneration(generation) {
  if (!Number.isSafeInteger(generation) || generation < 1) {
    throw httpError(400, 'generation must be a positive safe integer.');
  }
}

// The gateway owns sockets; this object owns browser state and the synchronous
// input gate. Generation announcements happen before entering the display FIFO,
// so an already queued old request cannot run ahead of the fence acknowledgement.
function createInteractiveRuntime(dependencies = {}) {
  const quiesceListeners = new Set();
  const resumeListeners = new Set();
  const gates = new Set();
  let generation = 0;
  const sessions = () => [...interactiveSessions.values()].filter((session) => session.runtime === runtime);
  const runtime = {
    get generation() { return generation; },
    getSessionState() {
      const session = sessions().find((candidate) => !candidate.closed);
      return {
        active: Boolean(session && session.expiresAt.getTime() > currentTime(dependencies)),
        expiresAt: session ? session.expiresAt.getTime() : null,
        captureLocked: Boolean(gates.size || session?.inputGates || session?.openDialogs?.size || session?.gateFailed || session?.captureResult),
      };
    },
    onQuiesce(fn) { quiesceListeners.add(fn); return () => quiesceListeners.delete(fn); },
    onResume(fn) { resumeListeners.add(fn); return () => resumeListeners.delete(fn); },
    resume() {
      const state = runtime.getSessionState();
      if (state.active && !state.captureLocked) {
        for (const fn of resumeListeners) fn();
      }
    },
    quiesce(session) {
      const gate = {};
      if (session) session.inputGates = (session.inputGates || 0) + 1;
      else gates.add(gate);
      let failure;
      for (const fn of quiesceListeners) {
        try { fn(); } catch (error) { failure ||= error; }
      }
      if (failure) {
        // A failed socket purge cannot be treated as reliable dialog proof.
        if (session) session.gateFailed = true;
        throw failure;
      }
      return () => {
        if (session) session.inputGates -= 1;
        else gates.delete(gate);
        runtime.resume();
      };
    },
    checkStart(expected) {
      requireGeneration(expected);
      if (expected < generation) throw httpError(409, 'Stale interactive generation.');
    },
    acceptStart(expected) { runtime.checkStart(expected); generation = expected; },
    checkMutation(session, expected) {
      requireGeneration(expected);
      if (expected !== generation || (session && expected !== session.generation)) {
        throw httpError(409, 'Stale interactive generation.');
      }
    },
    advanceGeneration(expected) {
      try {
        runtime.checkStart(expected);
        generation = expected;
        const release = runtime.quiesce();
        return withDisplayLease(async () => {
          for (const session of sessions()) session.generation = expected;
        }).finally(release);
      } catch (error) {
        return Promise.reject(error);
      }
    },
  };
  return runtime;
}

// Keep legacy/offline workers independent of the optional gateway dependency.
function createGateway(server, options) {
  return require('./vnc-gateway').createGateway(server, options);
}

async function dismissCommonConsentOverlays(page) {
  const patterns = [
    /^(accept|accept all|agree|allow|ok|okay)$/i,
    /^(akzeptieren|alles akzeptieren|zustimmen|erlauben|ok)$/i,
    /^(aceptar|aceptar todo|aceptar todas|de acuerdo|permitir|ok)$/i,
    /^(acceptar|accepta|d'acord|permetre|ok)$/i,
  ];

  const scopes = [page, ...page.frames()];
  for (const scope of scopes) {
    for (const pattern of patterns) {
      for (const role of ['button', 'link']) {
        const locator = scope.getByRole(role, { name: pattern }).first();
        try {
          if (await locator.isVisible({ timeout: 1000 })) {
            await locator.click({ timeout: 1000 });
            return true;
          }
        } catch (error) {
          // Ignore and keep trying other consent variants.
        }
      }
    }
  }

  return false;
}

function normalizeBrowserName(browserName) {
  const normalized = String(browserName || 'chromium').trim().toLowerCase();
  return {
    chrome: 'chromium',
    chromium: 'chromium',
    firefox: 'firefox',
  }[normalized] || normalized;
}

async function launchBrowser(browserName, headless) {
  switch (browserName) {
    case 'firefox':
      return firefox.launch({ headless });
    case 'chromium':
      return chromium.launch({
        headless,
        args: headless ? [] : ['--window-size=1440,900', '--window-position=0,0', '--start-maximized'],
      });
    default:
      throw new Error(`Unsupported browser "${browserName}". Use chromium or firefox.`);
  }
}

async function launchScreenshotBrowser(_name, _headless, { signal } = {}) {
  const server = await chromium.launchServer({
    headless: false,
    timeout: 10000,
    args: ['--window-size=1440,900', '--window-position=0,0', '--start-maximized'],
  });

  const abort = () => terminateBrowserServer(server);
  signal?.addEventListener('abort', abort, { once: true });
  try {
    if (signal?.aborted) throw httpError(504, 'Interactive start timed out.');
    const browser = await chromium.connect(server.wsEndpoint());
    if (signal?.aborted) throw httpError(504, 'Interactive start timed out.');
    return { browser, server };
  } catch (error) {
    terminateBrowserServer(server);
    throw error;
  } finally {
    signal?.removeEventListener('abort', abort);
  }
}

async function finishWithin(task, timeoutMs) {
  let timeout;
  try {
    return await Promise.race([
      task.then(() => true, () => false),
      new Promise((resolve) => {
        timeout = setTimeout(() => resolve(false), timeoutMs);
      }),
    ]);
  } finally {
    clearTimeout(timeout);
  }
}

// Tombstones distinguish recently expired IDs from unknown IDs, and make close
// retries idempotent without retaining browser resources. Their memory is bounded.
const interactiveTombstones = new Map();
function rememberSession(id, reason, now = Date.now()) {
  interactiveTombstones.delete(id);
  interactiveTombstones.set(id, { reason, until: now + INTERACTIVE_SESSION_TTL_MS });
  while (interactiveTombstones.size > 1024) {
    interactiveTombstones.delete(interactiveTombstones.keys().next().value);
  }
}

function currentTime(dependencies = {}) {
  return dependencies.now ? dependencies.now().getTime() : Date.now();
}

// Browser URLs are evidence: never canonicalize their spelling or collapse
// payload encodings while collecting a small, session-local choice list.
function observeInteractiveUrl(session, page, url, role, dependencies = {}) {
  if (session.closed || session.captureResult || typeof url !== 'string' || url.length > 8192) return;
  try {
    if (!['http:', 'https:'].includes(new URL(url).protocol)) return;
  } catch { return; }
  const provenance = session.pageProvenance.get(page);
  if (!provenance) return;
  const existing = session.urlCandidates.find((candidate) => candidate.pageId === provenance.pageId && candidate.url === url);
  if (existing) {
    if (!existing.roles.includes(role)) existing.roles.push(role);
    return;
  }
  if (session.urlCandidates.length >= MAX_INTERACTIVE_URL_CANDIDATES) {
    // Retain the exact submitted entry; recent observed URLs displace the
    // oldest other entry. Captured snapshots are independent immutable copies.
    const index = session.urlCandidates.findIndex((candidate) => !candidate.roles.includes('entry'));
    if (index < 0) return;
    session.urlCandidates.splice(index, 1);
    session.urlCandidatesTruncated = true;
  }
  session.urlCandidates.push({
    url, roles: [role], observedAt: new Date(currentTime(dependencies)).toISOString(),
    pageId: provenance.pageId, pageType: provenance.pageType, openerPageId: provenance.openerPageId,
    navigationSequence: session.pageNavigationSequence.get(page) ?? 0,
  });
}

function interactiveUrlSnapshot(session) {
  return Object.freeze(session.urlCandidates.map((candidate) => Object.freeze({
    ...candidate, roles: Object.freeze([...candidate.roles]),
  })));
}

function interactiveSessionView(session) {
  const urlCandidates = session.captureResult?.metadata.urlCandidates || interactiveUrlSnapshot(session);
  return {
    id: session.id,
    generation: session.generation,
    captureLocked: Boolean(session.captureResult || session.inputGates || session.openDialogs.size || session.gateFailed),
    captureFinalized: Boolean(session.captureResult),
    captureId: session.captureResult?.metadata.captureId || null,
    captureGeneration: session.captureResult?.metadata.captureGeneration ?? null,
    createdAt: session.createdAt.toISOString(),
    expiresAt: session.expiresAt.toISOString(),
    initialUrl: session.initialUrl,
    initialFinalUrl: session.initialFinalUrl,
    finalUrl: session.page.url(),
    httpStatus: session.currentHttp.status,
    initialHttpStatus: session.initialHttp.status,
    currentHttpStatus: session.currentHttp.status,
    initialHttp: session.initialHttp,
    currentHttp: session.currentHttp,
    challenge: session.lastChallenge,
    initialChallenge: session.initialChallenge,
    navigationError: session.navigationError,
    urlCandidates,
    urlCandidatesTruncated: session.captureResult?.metadata.urlCandidatesTruncated ?? session.urlCandidatesTruncated,
    dialogSeen: session.dialogInfo !== null,
    dialogObservation: session.dialogInfo ? { ...session.dialogInfo } : null,
    dialogCapture: {
      state: session.dialogCaptureState,
      revision: session.dialogCaptureRevision,
      armed: session.dialogCaptureArmed,
      pending: session.openDialogs.size > 0,
      attemptsRemaining: Math.max(0, MAX_INTERACTIVE_DIALOG_CAPTURE_ATTEMPTS - session.dialogCaptureAttempts),
    },
    retainedDialog: session.dialogFrame ? {
      id: session.dialogFrame.id,
      capturedAt: session.dialogFrame.capturedAt, detectedAt: session.dialogFrame.detectedAt,
      pageUrl: session.dialogFrame.pageUrl, type: session.dialogFrame.type, message: session.dialogFrame.message,
      urlCandidates: session.dialogFrame.urlCandidates,
      urlCandidatesTruncated: session.dialogFrame.urlCandidatesTruncated,
    } : null,
    dialogFrameCapturedAt: session.dialogFrame?.capturedAt || null,
    dialogFramePageUrl: session.dialogFrame?.pageUrl || null,
    dialogFrameDetectedAt: session.dialogFrame?.detectedAt || null,
  };
}

function updateDialogCapture(session, state = session.dialogCaptureState) {
  session.dialogCaptureState = state;
  session.dialogCaptureRevision += 1;
}

function heldDialogError() {
  return httpError(409, 'A native dialog is waiting; retry its image or dismiss it explicitly.');
}

// A failed native dialog can stop an already running navigation, key command or
// DOM inspection. Stop waiting on that command without closing the live browser;
// the original promise is observed and may finish after explicit dismissal.
async function pageOperationUnlessHeld(session, operation) {
  if (session.heldDialog) throw heldDialogError();
  const generation = session.generation;
  let wake;
  let active = true;
  const checkCurrent = () => {
    if (!active || session.closed || session.heldDialog) throw heldDialogError();
    session.runtime?.checkMutation(session, generation);
  };
  const held = new Promise((_, reject) => { wake = () => reject(heldDialogError()); });
  session.dialogHoldWaiters.add(wake);
  try {
    return await Promise.race([Promise.resolve().then(() => operation(checkCurrent)), held]);
  } finally {
    active = false;
    session.dialogHoldWaiters.delete(wake);
  }
}

function holdInteractiveDialog(session, item, error) {
  item.held = true;
  session.heldDialog ||= item;
  item.info.captureError = error.message;
  updateDialogCapture(session, session.dialogCaptureAttempts >= MAX_INTERACTIVE_DIALOG_CAPTURE_ATTEMPTS
    || session.dialogEventsSinceArm > MAX_INTERACTIVE_DIALOG_EVENTS_PER_ARM ? 'exhausted' : 'failed');
  for (const wake of session.dialogHoldWaiters) wake();
}

async function dismissInteractiveDialog(session, item) {
  try {
    await item.dialog.dismiss();
    item.info.dismissed = true;
  } catch (error) {
    // Do not release the input gate if the native dialog may still be present.
    if (!session.closed && !item.sourcePage.isClosed?.()) {
      holdInteractiveDialog(session, item, error);
      throw error;
    }
  }
  session.openDialogs.delete(item);
  if (session.heldDialog === item) {
    session.heldDialog = [...session.openDialogs].find((other) => other.held) || null;
  }
  updateDialogCapture(session);
  item.releaseInput?.();
  item.releaseInput = null;
}

async function captureInteractiveDialog(session, item, dependencies = {}) {
  if (session.closed) return;
  if (session.dialogCaptureAttempts >= MAX_INTERACTIVE_DIALOG_CAPTURE_ATTEMPTS) {
    holdInteractiveDialog(session, item, new Error('Dialog capture attempt limit reached; dismiss and arm again.'));
    return;
  }
  session.dialogCaptureAttempts += 1;
  updateDialogCapture(session, 'capturing');
  try {
    if (item.gateError || session.gateFailed) throw item.gateError || new Error('Session input gate failed.');
    if (session.openDialogs.size !== 1) throw new Error('Multiple native dialogs are open; dismiss one before retrying.');
    // Always focus the actual dialog owner, including a main page whose popup
    // had previously stolen foreground. No DOM work is needed for this.
    await item.sourcePage.bringToFront();
    const wait = dependencies.wait || ((ms) => new Promise((resolve) => setTimeout(resolve, ms)));
    await wait(dependencies.dialogRenderDelayMs ?? DIALOG_RENDER_DELAY_MS);
    const captureDesktop = dependencies.captureDesktopScreenshot || captureDesktopScreenshot;
    const screenshotBase64 = await captureDialogWithin(captureDesktop);
    if (!screenshotBase64) throw new Error('Dialog desktop capture returned no image.');
    if (session.closed) return;
    // A second popup can steal the X11 foreground while ffmpeg runs. Its image
    // must never be attributed to the first dialog's URL/message.
    if (session.openDialogs.size !== 1 || !session.openDialogs.has(item)) {
      throw new Error('Another native dialog appeared during capture; dismiss one before retrying.');
    }
    const capturedAt = new Date(currentTime(dependencies)).toISOString();
    item.info.capturedAt = capturedAt;
    item.info.captureSucceeded = true;
    item.info.captureError = null;
    session.dialogFrame = Object.freeze({
      id: randomBytes(24).toString('hex'), screenshotBase64, capturedAt,
      pageUrl: item.info.pageUrl, page: item.sourcePage,
      navigationSequence: session.pageNavigationSequence.get(item.sourcePage),
      detectedAt: item.info.detectedAt, type: item.info.type, message: item.info.message,
      http: item.sourcePage === session.page ? { ...session.currentHttp } : emptyHttp(item.info.pageUrl),
      urlCandidates: item.urlCandidates, urlCandidatesTruncated: item.urlCandidatesTruncated,
    });
    session.dialogCaptureArmed = false;
    updateDialogCapture(session, 'captured');
    await dismissInteractiveDialog(session, item);
  } catch (error) {
    if (!session.closed) holdInteractiveDialog(session, item, error);
  }
}

async function captureDialogWithin(captureDesktop) {
  let timer;
  const controller = new AbortController();
  try {
    return await Promise.race([
      Promise.resolve().then(() => captureDesktop(controller.signal)),
      new Promise((_, reject) => {
        timer = setTimeout(() => {
          controller.abort();
          reject(new Error('Dialog desktop capture timed out.'));
        }, INTERACTIVE_DIALOG_CAPTURE_TIMEOUT_MS);
      }),
    ]);
  } finally {
    clearTimeout(timer);
  }
}

async function drainActiveDialogs(session) {
  while (session.activeDialogTasks.size) {
    await Promise.allSettled([...session.activeDialogTasks]);
  }
}

async function processPendingDialogs(session) {
  while (session.pendingDialogs.length) {
    await session.pendingDialogs.shift()();
  }
}

function terminateBrowserServer(server) {
  if (!server) return;
  try {
    const child = server.process();
    if (child && child.exitCode === null && child.signalCode === null) child.kill('SIGKILL');
  } catch {
    // The server may already have exited/disconnected.
  }
}

function closeInteractiveSession(session, dependencies = {}) {
  if (session.closeTask) return session.closeTask;
  session.closed = true;
  // Notify before any asynchronous teardown; close/expiry must purge input too.
  try { session.runtime?.quiesce(session); } catch { /* Teardown remains mandatory. */ }
  session.closeTask = (async () => {
    const graceMs = dependencies.cleanupTimeoutMs ?? 2000;
    try {
      if (session.context) await finishWithin(Promise.resolve().then(() => session.context.close()), graceMs);
      if (session.browser) await finishWithin(Promise.resolve().then(() => session.browser.close()), graceMs);
    } finally {
      terminateBrowserServer(session.browserServer);
      if (session.responseHandler) session.page.off('response', session.responseHandler);
      if (session.navigationHandler) session.page.off('framenavigated', session.navigationHandler);
      if (session.contextPageHandler) session.context?.off?.('page', session.contextPageHandler);
      if (session.contextDialogHandler) session.context?.off?.('dialog', session.contextDialogHandler);
      for (const [page, handler] of session.pageHandlers || []) {
        page.off('dialog', handler.dialog);
        page.off('framenavigated', handler.navigation);
        page.off('request', handler.request);
      }
    }
  })();
  return session.closeTask;
}

async function interactiveWatchdog(session, operation, milliseconds, dependencies = {}) {
  let timer;
  let timedOut = false;
  const registered = interactiveSessions.get(session.id) === session;
  const remainingTtlMs = registered ? Math.max(0, session.expiresAt.getTime() - currentTime(dependencies)) : Infinity;
  const expiresFirst = remainingTtlMs <= milliseconds;
  const deadlineMs = Math.min(milliseconds, remainingTtlMs);
  const controller = new AbortController();
  session.displayOperationActive = true;
  // Passing the signal also lets a late launchServer result be killed before
  // connect/newContext can create a page after this lease has been released.
  try {
    return await Promise.race([
      Promise.resolve().then(() => operation(controller.signal)),
      new Promise((_, reject) => {
        timer = setTimeout(() => {
          timedOut = true;
          controller.abort();
          session.closed = true;
          if (interactiveSessions.get(session.id) === session) {
            interactiveSessions.delete(session.id);
            rememberSession(session.id, expiresFirst ? 'expired' : 'closed', currentTime(dependencies));
          }
          terminateBrowserServer(session.browserServer);
          reject(expiresFirst
            ? httpError(410, 'Interactive browser session expired.')
            : httpError(504, 'Interactive browser operation timed out; session closed.'));
        }, deadlineMs);
      }),
    ]);
  } finally {
    clearTimeout(timer);
    if (timedOut) await closeInteractiveSession(session, dependencies);
    session.displayOperationActive = false;
  }
}

function emptyHttp(url = null) {
  return { url, status: null, cfMitigated: null };
}

async function inspectInteractiveChallenge(session, dependencies = {}) {
  if (session.openDialogs.size) {
    return { state: 'unknown', active: null, snapshot: { reason: 'Native dialog is still open.' } };
  }
  const inspect = dependencies.inspectChallengePage || inspectChallengePage;
  const navigationBefore = session.pageNavigationSequence.get(session.page);
  let inspection;
  try {
    inspection = await pageOperationUnlessHeld(session, () => inspect(session.page));
  } catch (error) {
    inspection = { state: 'unknown', active: null, snapshot: { error: error.message } };
  }
  let state = 'unknown';
  const navigationChanged = session.pageNavigationSequence.get(session.page) !== navigationBefore;
  if (!inspection?.snapshot?.error && !navigationChanged) {
    if (inspection?.state === 'detected' || inspection?.active === true) state = 'detected';
    else if (inspection?.state === 'cleared' || inspection?.active === false) state = 'cleared';
  }
  // Response headers belong to the current document, not forever to the start URL.
  if (String(session.currentHttp.cfMitigated).toLowerCase() === 'challenge') state = 'detected';
  return {
    state,
    active: state === 'unknown' ? null : state === 'detected',
    snapshot: navigationChanged
      ? { reason: 'Main document navigated during challenge inspection.' }
      : inspection?.snapshot || {},
  };
}

function validateInteractiveStart(payload) {
  if (payload.sessionId !== undefined && (typeof payload.sessionId !== 'string'
      || payload.sessionId.length !== 48 || !SESSION_ID_PATTERN.test(payload.sessionId))) {
    throw httpError(400, 'sessionId must contain exactly 48 lowercase hex characters.');
  }
  let url;
  try {
    if (typeof payload.url !== 'string' || payload.url.length > 8192) throw new Error();
    url = new URL(payload.url);
    if (!['http:', 'https:'].includes(url.protocol)) throw new Error();
  } catch {
    throw httpError(400, 'Interactive url must be an HTTP(S) URL of at most 8192 characters.');
  }
  if (payload.timeoutMs !== undefined && (typeof payload.timeoutMs !== 'number' || !Number.isFinite(payload.timeoutMs))) {
    throw httpError(400, 'timeoutMs must be a finite number.');
  }
  return Math.min(120000, Math.max(1000, payload.timeoutMs ?? 45000));
}

async function launchInteractiveSession(payload, dependencies = {}) {
  const timeoutMs = validateInteractiveStart(payload);
  const launch = dependencies.launchBrowser || launchScreenshotBrowser;
  const createdAt = new Date(currentTime(dependencies));
  const record = {
    id: payload.sessionId ?? (dependencies.randomId || (() => randomBytes(24).toString('hex')))(),
    generation: payload.generation ?? 0,
    runtime: dependencies.runtime || null, inputGates: 0, gateFailed: false,
    createdAt,
    expiresAt: new Date(createdAt.getTime() + INTERACTIVE_SESSION_TTL_MS),
    initialUrl: payload.url,
    browser: null, browserServer: null, context: null, page: null,
    currentHttp: emptyHttp(), initialHttp: emptyHttp(),
    lastChallenge: null, initialChallenge: null, navigationError: null,
    dialogInfo: null, dialogFrame: null, activeDialogTasks: new Set(), observedDialogs: new WeakSet(),
    pendingDialogs: [], backgroundDialogScheduled: false,
    dialogCaptureAttempts: 0, dialogEventsSinceArm: 0,
    dialogCaptureState: 'waiting', dialogCaptureRevision: 0, dialogCaptureArmed: true,
    heldDialog: null, openDialogs: new Set(), dialogHoldWaiters: new Set(),
    dialogWorkTail: Promise.resolve(),
    pageNavigationSequence: new WeakMap(), pageHandlers: new Map(),
    pageProvenance: new WeakMap(), pageSequence: 0,
    urlCandidates: [], urlCandidatesTruncated: false,
    closed: false, captureResult: null,
  };
  if (!SESSION_ID_PATTERN.test(record.id)) throw new Error('Invalid generated interactive session ID.');
  try {
    return await interactiveWatchdog(record, async (signal) => {
      const launched = await launch('chromium', false, { signal });
      // A launch promise can resolve after its watchdog. Clean up its resources
      // separately; it must never register a session or continue navigation.
      if (signal.aborted) {
        const late = { browser: launched.browser || launched, browserServer: launched.server || null };
        terminateBrowserServer(late.browserServer);
        await closeInteractiveSession(late, dependencies);
        throw httpError(504, 'Interactive start timed out.');
      }
      record.browser = launched.browser || launched;
      record.browserServer = launched.server || null;
      record.context = await record.browser.newContext({
        ignoreHTTPSErrors: true,
        viewport: { width: 1440, height: 900 },
      });
      if (signal.aborted) {
        await finishWithin(Promise.resolve().then(() => record.context.close()), dependencies.cleanupTimeoutMs ?? 2000);
        throw httpError(504, 'Interactive start timed out.');
      }
      const scheduleBackgroundDialogs = () => {
        if (record.backgroundDialogScheduled || !record.pendingDialogs.length) return;
        record.backgroundDialogScheduled = true;
        void withDisplayLease(async () => {
          try {
            if (record.closed || interactiveSessions.get(record.id) !== record) {
              await processPendingDialogs(record);
              return;
            }
            await interactiveWatchdog(record, () => processPendingDialogs(record),
              dependencies.operationTimeoutMs ?? INTERACTIVE_OPERATION_TIMEOUT_MS, dependencies);
          } finally {
            record.backgroundDialogScheduled = false;
            if (record.pendingDialogs.length) scheduleBackgroundDialogs();
          }
        }).catch(() => {});
      };
      record.contextPageHandler = (newPage) => {
        if (record.pageHandlers.has(newPage)) return;
        record.pageNavigationSequence.set(newPage, 0);
        const main = record.pageSequence === 0;
        const provenance = {
          pageId: `page-${++record.pageSequence}`, pageType: main ? 'main' : 'popup', openerPageId: null,
        };
        record.pageProvenance.set(newPage, provenance);
        if (main) observeInteractiveUrl(record, newPage, payload.url, 'entry', dependencies);
        // Playwright resolves opener asynchronously. Resolve it only into the
        // live list; already captured image context must remain immutable.
        if (!main && newPage.opener) {
          void Promise.resolve().then(() => newPage.opener()).then((opener) => {
            if (record.closed || record.captureResult) return;
            provenance.openerPageId = record.pageProvenance.get(opener)?.pageId || null;
            for (const candidate of record.urlCandidates) {
              if (candidate.pageId === provenance.pageId) candidate.openerPageId = provenance.openerPageId;
            }
          }).catch(() => {});
        }
        const request = (request) => {
          try {
            if (request.isNavigationRequest() && request.frame() === newPage.mainFrame()) {
              observeInteractiveUrl(record, newPage, request.url(), request.redirectedFrom?.() ? 'redirect' : 'navigation', dependencies);
            }
          } catch { /* A detached frame has no useful navigation context. */ }
        };
        const navigation = (frame) => {
          if (frame === newPage.mainFrame()) {
            record.pageNavigationSequence.set(newPage, record.pageNavigationSequence.get(newPage) + 1);
            observeInteractiveUrl(record, newPage, frame.url(), 'navigation', dependencies);
          }
        };
        const dialogHandler = (dialog) => {
          // Context and page can report the same Dialog. The context listener
          // also covers a synchronous popup alert before its page event.
          if (record.observedDialogs.has(dialog)) return;
          record.observedDialogs.add(dialog);
          if (record.closed) {
            void dialog.dismiss().catch(() => {});
            return;
          }
          const sourcePage = dialog.page?.() || newPage;
          observeInteractiveUrl(record, sourcePage, sourcePage.url(), 'dialog', dependencies);
          const info = {
            seen: true,
            type: dialog.type(), message: dialog.message().slice(0, 10000),
            pageUrl: sourcePage.url(), detectedAt: new Date(currentTime(dependencies)).toISOString(),
            dismissed: false, capturedAt: null, captureSucceeded: false, captureError: null,
          };
          record.dialogInfo = info;
          record.dialogEventsSinceArm += 1;
          const item = {
            dialog, sourcePage, info, releaseInput: null, gateError: null, held: false,
            urlCandidates: interactiveUrlSnapshot(record), urlCandidatesTruncated: record.urlCandidatesTruncated,
          };
          record.openDialogs.add(item);
          updateDialogCapture(record);
          try { item.releaseInput = record.runtime?.quiesce(record); }
          catch (error) { item.gateError = error; }
          const handle = async () => {
            if (record.closed) return;
            // Never automatically dismiss a dialog held after failure. A second
            // popup must wait for the operator too, rather than stealing proof.
            if (record.heldDialog && record.heldDialog !== item) {
              holdInteractiveDialog(record, item, new Error('Another native dialog is waiting for a decision.'));
              return;
            }
            if (record.dialogEventsSinceArm > MAX_INTERACTIVE_DIALOG_EVENTS_PER_ARM) {
              record.dialogCaptureArmed = false;
              holdInteractiveDialog(record, item, new Error('Dialog loop limit reached; dismiss and arm again.'));
              return;
            }
            if (!record.captureResult && record.dialogCaptureArmed) {
              await captureInteractiveDialog(record, item, dependencies);
            } else {
              // An unarmed later dialog is only observed; it cannot replace the
              // selected candidate or mutate an already finalized capture.
              try { await dismissInteractiveDialog(record, item); }
              catch { /* Dismiss failure is retained for explicit recovery. */ }
            }
          };
          const enqueueHandle = () => {
            // Even background work already inside processPendingDialogs can
            // receive another popup while awaiting capture/dismiss.
            const task = record.dialogWorkTail.then(handle, handle);
            record.dialogWorkTail = task.catch(() => {});
            record.activeDialogTasks.add(task);
            void task.finally(() => record.activeDialogTasks.delete(task)).catch(() => {});
            return task;
          };
          // Dialogs triggered by navigation or input already own the display.
          // Between requests, queue capture behind the current desktop owner.
          if (record.displayOperationActive) {
            // Page and context events can report distinct popups in the same
            // turn. They still share one desktop and must not capture at once.
            void enqueueHandle();
          } else {
            record.pendingDialogs.push(enqueueHandle);
            scheduleBackgroundDialogs();
          }
        };
        newPage.on('framenavigated', navigation);
        newPage.on('request', request);
        newPage.on('dialog', dialogHandler);
        record.pageHandlers.set(newPage, { navigation, request, dialog: dialogHandler });
      };
      record.contextDialogHandler = (dialog) => {
        const sourcePage = dialog.page?.() || record.page;
        if (!sourcePage) return;
        record.contextPageHandler(sourcePage);
        record.pageHandlers.get(sourcePage).dialog(dialog);
      };
      record.context.on?.('dialog', record.contextDialogHandler);
      record.context.on?.('page', record.contextPageHandler);
      const page = record.page = await record.context.newPage();
      record.contextPageHandler(page);
      if (signal.aborted) throw httpError(504, 'Interactive start timed out.');
      page.setDefaultTimeout?.(INTERACTIVE_OPERATION_TIMEOUT_MS);
      page.setDefaultNavigationTimeout?.(45000);
      let currentResponse = null;
      const readResponse = (response) => {
        const headers = response.headers?.() || {};
        return {
          url: response.url?.() || page.url(),
          status: response.status(),
          cfMitigated: headers['cf-mitigated'] ?? null,
        };
      };
      record.responseHandler = (response) => {
        const request = response.request();
        if (request.isNavigationRequest() && request.frame() === page.mainFrame()) {
          currentResponse = response;
          record.currentHttp = readResponse(response);
        }
      };
      record.navigationHandler = (frame) => {
        if (frame === page.mainFrame() && record.currentHttp.url !== frame.url()) {
          record.currentHttp = emptyHttp(frame.url());
        }
      };
      page.on('response', record.responseHandler);
      page.on('framenavigated', record.navigationHandler);
      try {
        const response = await pageOperationUnlessHeld(record, () => page.goto(payload.url, { waitUntil: 'domcontentloaded', timeout: timeoutMs }));
        if (signal.aborted) throw httpError(504, 'Interactive start timed out.');
        if (response) {
          record.initialHttp = readResponse(response);
          // Read complete navigation headers where available.
          if (response.allHeaders) {
            try {
              const headers = await response.allHeaders();
              record.initialHttp = { ...record.initialHttp, cfMitigated: headers['cf-mitigated'] ?? record.initialHttp.cfMitigated };
            } catch { /* DOM inspection can still report unknown/detected. */ }
          }
          // A second document may already have arrived while allHeaders was
          // pending. Do not overwrite its current response with the start one.
          if ((currentResponse === null && record.currentHttp.url === null)
              || (currentResponse === response && record.currentHttp.url === record.initialHttp.url)) {
            record.currentHttp = { ...record.initialHttp };
          }
        } else {
          record.initialHttp = { ...record.currentHttp };
        }
      } catch (error) {
        if (signal.aborted) throw error;
        record.initialHttp = { ...record.currentHttp };
        record.navigationError = error.message;
        if (page.url() === 'about:blank') {
          throw new Error(`Navigation did not reach the target page: ${error.message}`);
        }
      }
      record.initialFinalUrl = record.initialHttp.url || page.url();
      observeInteractiveUrl(record, page, record.initialFinalUrl, 'navigation', dependencies);
      await drainActiveDialogs(record);
      if (!record.openDialogs.size) await page.bringToFront();
      const initialInspectionNavigation = record.pageNavigationSequence.get(page);
      record.lastChallenge = await inspectInteractiveChallenge(record, dependencies);
      if (signal.aborted) throw httpError(504, 'Interactive start timed out.');
      record.initialChallenge = structuredClone(record.lastChallenge);
      if (record.pageNavigationSequence.get(page) !== initialInspectionNavigation) {
        record.initialChallenge = {
          state: 'unknown', active: null,
          snapshot: { reason: 'Main document navigated during initial challenge inspection.' },
        };
      }
      await drainActiveDialogs(record);
      if (String(record.initialHttp.cfMitigated).toLowerCase() === 'challenge') {
        record.initialChallenge.state = 'detected';
        record.initialChallenge.active = true;
      }
      return record;
    }, dependencies.startTimeoutMs ?? timeoutMs + INTERACTIVE_OPERATION_TIMEOUT_MS, dependencies);
  } catch (error) {
    await closeInteractiveSession(record, dependencies);
    throw error;
  }
}

async function sweepExpiredSessions(dependencies = {}) {
  return withDisplayLease(async () => {
    const now = currentTime(dependencies);
    for (const [id, tombstone] of interactiveTombstones) {
      if (tombstone.until <= now) interactiveTombstones.delete(id);
    }
    for (const [id, session] of interactiveSessions) {
      if (session.expiresAt.getTime() > now) continue;
      interactiveSessions.delete(id);
      rememberSession(id, 'expired', now);
      await closeInteractiveSession(session, dependencies);
    }
  });
}

async function startInteractiveSession(payload, dependencies = {}) {
  validateInteractiveStart(payload);
  const explicit = workerMode(dependencies) === 'interactive';
  if (explicit) {
    requireGeneration(payload.generation);
    dependencies.runtime ||= createInteractiveRuntime(dependencies);
  }
  return withDisplayLease(async () => {
    if (explicit) dependencies.runtime.checkStart(payload.generation);
    // The count and insertion share the lease; concurrent starts cannot exceed one.
    for (const [id, session] of interactiveSessions) {
      if (session.expiresAt.getTime() <= currentTime(dependencies)) {
        interactiveSessions.delete(id);
        rememberSession(id, 'expired', currentTime(dependencies));
        await closeInteractiveSession(session, dependencies);
      }
    }
    // Expiry teardown can await browser cleanup while a newer fence arrives.
    if (explicit) dependencies.runtime.checkStart(payload.generation);
    const existing = payload.sessionId && interactiveSessions.get(payload.sessionId);
    if (existing) {
      if (existing.runtime !== (dependencies.runtime || null) || existing.generation !== (payload.generation ?? 0)
          || existing.initialUrl !== payload.url) {
        throw httpError(409, 'Interactive session ID is bound to a different start.');
      }
      return interactiveSessionView(existing);
    }
    if (payload.sessionId && interactiveTombstones.has(payload.sessionId)) {
      throw httpError(409, 'Interactive session ID has already been closed.');
    }
    if (interactiveSessions.size >= MAX_INTERACTIVE_SESSIONS) {
      throw httpError(409, 'Interactive browser capacity reached (maximum one session).');
    }
    if (explicit) dependencies.runtime.acceptStart(payload.generation);
    const session = await launchInteractiveSession(payload, dependencies);
    if (interactiveSessions.has(session.id) || interactiveTombstones.has(session.id)) {
      await closeInteractiveSession(session, dependencies);
      throw new Error('Interactive session ID collision.');
    }
    interactiveSessions.set(session.id, session);
    session.runtime?.resume();
    return interactiveSessionView(session);
  });
}

async function getInteractiveSession(sessionId, dependencies) {
  if (!SESSION_ID_PATTERN.test(sessionId)) throw httpError(404, 'Interactive browser session not found.');
  const session = interactiveSessions.get(sessionId);
  const now = currentTime(dependencies);
  if (session && session.expiresAt.getTime() <= now) {
    interactiveSessions.delete(sessionId);
    rememberSession(sessionId, 'expired', now);
    await closeInteractiveSession(session, dependencies);
    throw httpError(410, 'Interactive browser session expired.');
  }
  if (!session) {
    const tombstone = interactiveTombstones.get(sessionId);
    if (tombstone?.reason === 'expired' && tombstone.until > now) {
      throw httpError(410, 'Interactive browser session expired.');
    }
    throw httpError(404, 'Interactive browser session not found.');
  }
  return session;
}

// Pure retained-memory read: never enter the display FIFO, inspect a page,
// drain/dismiss dialogs, capture pixels or tear down an expired browser.
function getInteractiveDialogFrame(sessionId, generation, dependencies = {}, candidateId = null) {
  requireGeneration(generation);
  dependencies.runtime?.checkMutation(null, generation);
  if (!SESSION_ID_PATTERN.test(sessionId)) throw httpError(404, 'Interactive browser session not found.');
  const session = interactiveSessions.get(sessionId);
  if (!session) {
    const tombstone = interactiveTombstones.get(sessionId);
    if (tombstone?.reason === 'expired' && tombstone.until > currentTime(dependencies)) {
      throw httpError(410, 'Interactive browser session expired.');
    }
    throw httpError(404, 'Interactive browser session not found.');
  }
  session.runtime?.checkMutation(session, generation);
  if (session.generation !== generation) throw httpError(409, 'Stale interactive generation.');
  if (session.closed || session.expiresAt.getTime() <= currentTime(dependencies)) {
    throw httpError(410, 'Interactive browser session expired.');
  }
  if (!session.dialogFrame) throw httpError(404, 'No retained dialog image.');
  if (candidateId !== null && candidateId !== session.dialogFrame.id) throw httpError(409, 'Stale retained dialog candidate.');
  const image = Buffer.from(session.dialogFrame.screenshotBase64, 'base64');
  if (!image.subarray(0, 8).equals(Buffer.from('89504e470d0a1a0a', 'hex'))) {
    throw httpError(502, 'Invalid retained dialog PNG.');
  }
  return image;
}

function withInteractiveSession(sessionId, operation, dependencies = {}, timeoutMs = INTERACTIVE_OPERATION_TIMEOUT_MS, mutation = null) {
  return withDisplayLease(async () => {
    if (mutation && dependencies.runtime) dependencies.runtime.checkMutation(null, mutation.generation);
    // Resolve inside the lease: a queued request may have expired or been closed.
    const session = await getInteractiveSession(sessionId, dependencies);
    if (mutation && session.runtime) session.runtime.checkMutation(session, mutation.generation);
    const releaseInput = mutation?.capture ? session.runtime?.quiesce(session) : null;
    try {
      return await interactiveWatchdog(session, async () => {
        // A dialog may have queued after this request but before its lease was
        // entered. Capture/dismiss it here so a page API cannot wait on it.
        await processPendingDialogs(session);
        await drainActiveDialogs(session);
        if (!session.openDialogs.size) await session.page.bringToFront();
        if (session.expiresAt.getTime() <= currentTime(dependencies)) {
          interactiveSessions.delete(session.id);
          rememberSession(session.id, 'expired', currentTime(dependencies));
          await closeInteractiveSession(session, dependencies);
          throw httpError(410, 'Interactive browser session expired.');
        }
        if (session.closed) throw httpError(410, 'Interactive browser session closed.');
        const result = await operation(session);
        // A dialog may have arrived at the end of an input operation. Keep the
        // desktop lease until its before-dismiss capture has finished.
        await drainActiveDialogs(session);
        if (session.expiresAt.getTime() <= currentTime(dependencies)) {
          interactiveSessions.delete(session.id);
          rememberSession(session.id, 'expired', currentTime(dependencies));
          await closeInteractiveSession(session, dependencies);
          throw httpError(410, 'Interactive browser session expired.');
        }
        return result;
      }, dependencies.operationTimeoutMs ?? timeoutMs, dependencies);
    } finally {
      releaseInput?.();
    }
  });
}

function validateInteractiveInput(payload) {
  const allowedKeys = new Set(['Enter', 'Tab', 'Escape', 'Backspace', 'Delete', 'ArrowLeft', 'ArrowRight', 'ArrowUp', 'ArrowDown', 'Home', 'End', 'PageUp', 'PageDown']);
  const finite = (value) => typeof value === 'number' && Number.isFinite(value);
  switch (payload.action) {
    case 'click':
      if (!finite(payload.x) || !finite(payload.y) || payload.x < 0 || payload.x > 1439 || payload.y < 0 || payload.y > 899) {
        throw httpError(400, 'Click coordinates must be within the 1440x900 viewport.');
      }
      return { action: 'click', x: Math.round(payload.x), y: Math.round(payload.y) };
    case 'type':
      if (typeof payload.text !== 'string' || payload.text.length < 1 || payload.text.length > 10000) {
        throw httpError(400, 'Interactive text must contain 1 to 10000 characters.');
      }
      break;
    case 'key':
      if (!allowedKeys.has(payload.key)) throw httpError(400, 'Unsupported interactive key.');
      break;
    case 'scroll':
      if (!finite(payload.deltaY) || Math.abs(payload.deltaY) > 2000) throw httpError(400, 'Scroll delta must be between -2000 and 2000.');
      break;
    case 'reload': case 'back': break;
    default: throw httpError(400, 'Unsupported interactive action.');
  }
  return payload;
}

async function runInteractiveInput(sessionId, payload, dependencies = {}) {
  const input = validateInteractiveInput(payload);
  const wait = dependencies.wait || ((milliseconds) => new Promise((resolve) => setTimeout(resolve, milliseconds)));
  return withInteractiveSession(sessionId, async (session) => {
    if (session.openDialogs.size) throw heldDialogError();
    if (session.captureResult || session.gateFailed) throw httpError(409, 'Session input is locked; retry capture or close it.');
    const page = session.page;
    await pageOperationUnlessHeld(session, async (checkCurrent) => {
      switch (input.action) {
        case 'click':
          await page.mouse.move(input.x, input.y);
          checkCurrent();
          await page.mouse.down();
          checkCurrent();
          await page.mouse.up();
          break;
        case 'type': await page.keyboard.insertText(input.text); break;
        case 'key':
          await page.keyboard.down(input.key);
          checkCurrent();
          await page.keyboard.up(input.key);
          break;
        case 'scroll': await page.mouse.wheel(0, Math.round(input.deltaY)); break;
        case 'reload': await page.reload({ waitUntil: 'domcontentloaded', timeout: 45000 }); break;
        case 'back': await page.goBack({ waitUntil: 'domcontentloaded', timeout: 45000 }); break;
      }
    });
    await wait(INTERACTIVE_INPUT_WAIT_MS);
    if (session.closed) throw httpError(410, 'Interactive browser session closed.');
    await drainActiveDialogs(session);
    session.lastChallenge = await inspectInteractiveChallenge(session, dependencies);
    return interactiveSessionView(session);
  }, dependencies, ['reload', 'back'].includes(input.action) ? 50000 : INTERACTIVE_OPERATION_TIMEOUT_MS, payload);
}

async function getInteractiveStatus(sessionId, dependencies = {}) {
  return withInteractiveSession(sessionId, async (session) => {
    await drainActiveDialogs(session);
    session.lastChallenge = await inspectInteractiveChallenge(session, dependencies);
    return interactiveSessionView(session);
  }, dependencies);
}

async function getInteractiveFrame(sessionId, dependencies = {}) {
  return withInteractiveSession(sessionId, async (session) => {
    if (session.openDialogs.size) throw heldDialogError();
    const priorDialog = session.dialogInfo;
    try {
      return await pageOperationUnlessHeld(session, () => session.page.screenshot({ type: 'png', timeout: 10000 }));
    } catch (error) {
      await drainActiveDialogs(session);
      if (session.openDialogs.size) throw heldDialogError();
      // A dialog may have interrupted the viewport screenshot. Its handler
      // dismisses it after preserving the desktop image; retry the live frame.
      if (session.dialogInfo === priorDialog || session.closed) throw error;
      return pageOperationUnlessHeld(session, () => session.page.screenshot({ type: 'png', timeout: 10000 }));
    }
  }, dependencies);
}

async function runInteractiveDialog(sessionId, payload, dependencies = {}) {
  if (!['arm', 'retry', 'dismiss'].includes(payload.action)) throw httpError(400, 'Unsupported dialog action.');
  if (!Number.isSafeInteger(payload.dialogRevision) || payload.dialogRevision < 0) {
    throw httpError(400, 'dialogRevision must be a nonnegative safe integer.');
  }
  return withInteractiveSession(sessionId, async (session) => {
    if (session.captureResult) throw httpError(409, 'Capture is finalized; dialog selection is immutable.');
    if (payload.dialogRevision !== session.dialogCaptureRevision) throw httpError(409, 'Stale dialog capture revision.');
    if (payload.action === 'arm') {
      if (session.openDialogs.size) throw heldDialogError();
      if (session.gateFailed) throw httpError(409, 'Session input gate failed; close the session.');
      session.dialogCaptureAttempts = 0;
      session.dialogEventsSinceArm = 0;
      session.dialogCaptureArmed = true;
      updateDialogCapture(session, 'waiting');
    } else {
      const item = session.heldDialog;
      if (!item) throw httpError(409, 'No native dialog is waiting.');
      if (payload.action === 'retry') {
        if (session.dialogCaptureAttempts >= MAX_INTERACTIVE_DIALOG_CAPTURE_ATTEMPTS) {
          throw httpError(409, 'Dialog capture attempt limit reached; dismiss and arm again.');
        }
        session.dialogInfo = item.info;
        await captureInteractiveDialog(session, item, dependencies);
      } else {
        session.dialogCaptureArmed = false;
        await dismissInteractiveDialog(session, item);
        updateDialogCapture(session, session.heldDialog
          ? 'failed' : session.dialogCaptureAttempts >= MAX_INTERACTIVE_DIALOG_CAPTURE_ATTEMPTS
            ? 'exhausted' : session.dialogFrame ? 'captured' : 'failed');
      }
    }
    return interactiveSessionView(session);
  }, dependencies, INTERACTIVE_OPERATION_TIMEOUT_MS, payload);
}

async function captureInteractiveSession(sessionId, dependencies = {}, payload = {}) {
  const captureDesktop = dependencies.captureDesktopScreenshot || captureDesktopScreenshot;
  const hasCandidateSelection = Object.hasOwn(payload, 'expectedCandidateId');
  if (workerMode(dependencies) === 'interactive') {
    requireGeneration(payload.generation);
    dependencies.runtime?.checkMutation(null, payload.generation);
    if (!hasCandidateSelection) throw httpError(400, 'expectedCandidateId is required (null for the current page).');
  }
  if (hasCandidateSelection && payload.expectedCandidateId !== null
      && (typeof payload.expectedCandidateId !== 'string' || !SESSION_ID_PATTERN.test(payload.expectedCandidateId))) {
    throw httpError(400, 'expectedCandidateId must be null or exactly 48 lowercase hex characters.');
  }
  return withInteractiveSession(sessionId, async (session) => {
    // Bind fenced saves to the image the operator selected. The optional legacy
    // API keeps its automatic selection only when no selector was supplied.
    const expectedCandidateId = payload.expectedCandidateId;
    const checkCandidate = () => {
      if (!hasCandidateSelection) return;
      const actualCandidateId = session.captureResult
        ? session.captureResult.metadata.dialogCandidateId : session.dialogFrame?.id ?? null;
      if (actualCandidateId !== expectedCandidateId) throw httpError(409, 'Screenshot candidate changed; refresh the preview before saving.');
    };
    checkCandidate();
    // Returning the exact bytes/timestamp lets persistence retry without creating
    // different evidence. Manual input is locked after this first capture.
    if (session.captureResult) return { ...session.captureResult, generation: session.generation };
    await drainActiveDialogs(session);
    checkCandidate();
    if (session.openDialogs.size) throw heldDialogError();
    session.lastChallenge = await inspectInteractiveChallenge(session, dependencies);
    checkCandidate();
    const captureInspectionAt = new Date(currentTime(dependencies)).toISOString();
    const inspectionSequence = session.pageNavigationSequence.get(session.page);
    const view = interactiveSessionView(session);
    let normalImage = null;
    let pageImageContext = null;
    if (!session.dialogFrame) {
      const pageSequenceBeforeFocus = session.pageSequence;
      await session.page.bringToFront();
      checkCandidate();
      if (session.openDialogs.size) throw heldDialogError();
      if (session.pageSequence !== pageSequenceBeforeFocus) {
        throw httpError(409, 'Another browser page opened during screenshot capture; refresh the preview before saving.');
      }
      const sourceURL = session.page.url();
      observeInteractiveUrl(session, session.page, sourceURL, 'navigation', dependencies);
      pageImageContext = {
        sourceURL, navigationSequence: session.pageNavigationSequence.get(session.page),
        pageSequence: session.pageSequence,
        urlCandidates: interactiveUrlSnapshot(session), urlCandidatesTruncated: session.urlCandidatesTruncated,
      };
      normalImage = await captureDesktop();
      checkCandidate();
      // A popup can take the X11 foreground without navigating the main page.
      // Even one already closed again makes these desktop bytes ambiguous.
      if (session.pageSequence !== pageImageContext.pageSequence) {
        throw httpError(409, 'Another browser page opened during screenshot capture; refresh the preview before saving.');
      }
      if (session.pageNavigationSequence.get(session.page) !== pageImageContext.navigationSequence
          || session.page.url() !== pageImageContext.sourceURL) {
        throw httpError(409, 'Page navigated during screenshot capture; refresh the preview before saving.');
      }
    }
    await drainActiveDialogs(session);
    checkCandidate();
    if (session.openDialogs.size) throw heldDialogError();
    const useDialogFrame = session.dialogFrame !== null;
    const screenshotBase64 = useDialogFrame ? session.dialogFrame.screenshotBase64 : normalImage;
    if (!screenshotBase64) throw new Error('Interactive screenshot capture completed without an image.');
    if (session.closed) throw httpError(410, 'Interactive browser session closed.');
    const navigationAfterInspection = session.pageNavigationSequence.get(session.page) !== inspectionSequence;
    const sourceURL = useDialogFrame ? session.dialogFrame.pageUrl : pageImageContext.sourceURL;
    const urlCandidates = useDialogFrame ? session.dialogFrame.urlCandidates : pageImageContext.urlCandidates;
    const urlCandidatesTruncated = useDialogFrame ? session.dialogFrame.urlCandidatesTruncated : pageImageContext.urlCandidatesTruncated;
    const imageHttp = useDialogFrame ? session.dialogFrame.http
      : session.currentHttp.url === sourceURL ? { ...session.currentHttp } : emptyHttp(sourceURL);
    const imageChallenge = useDialogFrame || navigationAfterInspection
      ? { state: 'unknown', active: null, snapshot: { reason: useDialogFrame
        ? 'Native dialog image; page inspection occurred later.'
        : 'Main document navigated after challenge inspection.' } }
      : view.challenge;
    const captureSelection = useDialogFrame ? 'retained-dialog' : 'current-page';
    session.captureResult = {
      generation: session.generation,
      screenshotBase64,
      capturedAt: useDialogFrame ? session.dialogFrame.capturedAt : new Date(currentTime(dependencies)).toISOString(),
      dialogCapturedAt: useDialogFrame ? session.dialogFrame.capturedAt : null,
      sourceURL,
      urlCandidates,
      urlCandidatesTruncated,
      captureSelection,
      finalUrl: sourceURL,
      httpStatus: imageHttp.status,
      dialogSeen: session.dialogInfo !== null,
      dialogType: (useDialogFrame ? session.dialogFrame : session.dialogInfo)?.type || null,
      dialogText: (useDialogFrame ? session.dialogFrame : session.dialogInfo)?.message || null,
      captureMethod: useDialogFrame ? 'desktop-dialog' : 'interactive-desktop-page',
      metadata: {
        captureId: randomBytes(24).toString('hex'),
        captureGeneration: session.generation,
        dialogCandidateId: session.dialogFrame?.id ?? null,
        ...(session.runtime ? { inputMethod: 'vnc', manualInteraction: null, manualActionCount: null } : {}),
        interactive: true,
        manual: true,
        contextMode: 'fresh-retry',
        initialUrl: view.initialUrl,
        initialFinalUrl: view.initialFinalUrl,
        finalUrl: sourceURL,
        sourceURL,
        urlCandidates,
        urlCandidatesTruncated,
        captureSelection,
        dialogCapturedAt: useDialogFrame ? session.dialogFrame.capturedAt : null,
        captureInspectionAt,
        captureInspectionUrl: view.finalUrl,
        initialChallenge: view.initialChallenge,
        currentChallenge: imageChallenge,
        captureInspectionChallenge: view.challenge,
        initialChallengeState: view.initialChallenge.state,
        currentChallengeState: imageChallenge.state,
        initialChallengeDetected: view.initialChallenge.active,
        challengeDetected: imageChallenge.active,
        challengeCleared: imageChallenge.state === 'unknown' ? null : imageChallenge.state === 'cleared',
        initialHttpStatus: view.initialHttpStatus,
        currentHttpStatus: imageHttp.status,
        initialHttp: view.initialHttp,
        currentHttp: imageHttp,
        captureInspectionHttp: view.currentHttp,
        navigationError: session.navigationError,
        challengeSnapshot: imageChallenge.snapshot,
        dialogObservation: session.dialogInfo ? { ...session.dialogInfo } : null,
        dialogFrameCapturedAt: session.dialogFrame?.capturedAt || null,
        dialogFramePageUrl: session.dialogFrame?.pageUrl || null,
        dialogFrameDetectedAt: session.dialogFrame?.detectedAt || null,
        dialogFrameType: session.dialogFrame?.type || null,
        dialogFrameText: session.dialogFrame?.message || null,
        dialogImageCaptured: useDialogFrame,
        browserName: 'chromium',
      },
    };
    session.dialogCaptureArmed = false;
    updateDialogCapture(session);
    return session.captureResult;
  }, dependencies, INTERACTIVE_OPERATION_TIMEOUT_MS, { ...payload, capture: true });
}

async function closeInteractiveSessionById(sessionId, dependencies = {}, payload = {}) {
  return withDisplayLease(async () => {
    if (dependencies.runtime) dependencies.runtime.checkMutation(null, payload.generation);
    if (!SESSION_ID_PATTERN.test(sessionId)) throw httpError(404, 'Interactive browser session not found.');
    const session = interactiveSessions.get(sessionId);
    if (!session) {
      const tombstone = interactiveTombstones.get(sessionId);
      if (tombstone && tombstone.until > currentTime(dependencies)) return { closed: true, id: sessionId };
      throw httpError(404, 'Interactive browser session not found.');
    }
    if (session.runtime && dependencies.runtime) session.runtime.checkMutation(session, payload.generation);
    // Removal and teardown both own the FIFO. A racing input/frame/capture
    // resolves the ID only after this teardown, and cannot revive the session.
    interactiveSessions.delete(sessionId);
    rememberSession(sessionId, session.expiresAt.getTime() <= currentTime(dependencies) ? 'expired' : 'closed', currentTime(dependencies));
    await closeInteractiveSession(session, dependencies);
    return { closed: true, id: sessionId };
  });
}

// ---- Cribrum observation transport --------------------------------------
//
// A screenshot or retest run already loads the target once. Cribrum classifies
// that same main-document response, so an observation is assembled only from
// data the browser already holds: the navigation response, its buffered body
// and the rendered DOM text. Nothing here contacts the target again, and no
// failure here may fail the run it belongs to. A representation that cannot be
// read becomes a null field plus a short diagnostic token in `error`.

// Cut on a character boundary: 0x80..0xBF is a UTF-8 continuation byte, so
// backing up to the leading byte drops the split character instead of storing
// a replacement character that would shift every later span offset.
function truncateObservationText(text, maxBytes) {
  const bytes = Buffer.byteLength(text, 'utf8');
  if (bytes <= maxBytes) return { text, bytes, truncated: false };
  const buffer = Buffer.from(text, 'utf8');
  let end = maxBytes;
  while (end > 0 && (buffer[end] & 0xc0) === 0x80) end -= 1;
  return { text: buffer.subarray(0, end).toString('utf8'), bytes, truncated: true };
}

function observationDiagnostic(diagnostics, token) {
  if (!diagnostics.includes(token)) diagnostics.push(token);
}

// Run one browser read under a deadline without leaving an unhandled rejection
// behind: both outcomes are attached before the race starts.
async function boundedAttempt(operation, timeoutMs) {
  let started;
  try {
    started = Promise.resolve(operation());
  } catch {
    return { done: false };
  }
  const settled = started.then((value) => ({ done: true, value }), () => ({ done: false }));
  let timer = null;
  try {
    return await Promise.race([
      settled,
      new Promise((resolve) => {
        timer = setTimeout(() => resolve({ done: false, timedOut: true }), timeoutMs);
      }),
    ]);
  } finally {
    if (timer !== null) clearTimeout(timer);
  }
}

function observationHeaders(response, diagnostics) {
  const headers = {};
  let raw = null;
  try {
    raw = typeof response.headers === 'function' ? response.headers() : null;
  } catch {
    raw = null;
  }
  if (raw === null || typeof raw !== 'object') {
    observationDiagnostic(diagnostics, 'headers_unavailable');
    return headers;
  }
  for (const required of ['content-type', 'content-length']) {
    if (typeof raw[required] === 'string') {
      headers[required] = truncateObservationText(raw[required], OBSERVATION_MAX_HEADER_VALUE_BYTES).text;
    }
  }
  let eligible = 0;
  for (const [name, value] of Object.entries(raw)) {
    const key = String(name).toLowerCase();
    if (!OBSERVATION_HEADERS.has(key) || typeof value !== 'string') continue;
    eligible += 1;
    if (Object.hasOwn(headers, key) || Object.keys(headers).length >= OBSERVATION_MAX_HEADERS) continue;
    headers[key] = truncateObservationText(value, OBSERVATION_MAX_HEADER_VALUE_BYTES).text;
  }
  if (eligible > OBSERVATION_MAX_HEADERS) observationDiagnostic(diagnostics, 'headers_truncated');
  return headers;
}

function observationRedirectChain(response, diagnostics) {
  const chain = [];
  try {
    const request = typeof response.request === 'function' ? response.request() : null;
    let previous = request && typeof request.redirectedFrom === 'function' ? request.redirectedFrom() : null;
    while (previous !== null && previous !== undefined) {
      if (chain.length >= OBSERVATION_MAX_REDIRECTS) {
        observationDiagnostic(diagnostics, 'redirect_chain_truncated');
        break;
      }
      const url = typeof previous.url === 'function' ? previous.url() : null;
      if (typeof url === 'string' && url !== '') {
        if (Buffer.byteLength(url, 'utf8') > OBSERVATION_MAX_URL_BYTES) {
          observationDiagnostic(diagnostics, 'redirect_url_oversized');
        } else {
          chain.unshift(url);
        }
      }
      previous = typeof previous.redirectedFrom === 'function' ? previous.redirectedFrom() : null;
    }
  } catch {
    observationDiagnostic(diagnostics, 'redirect_chain_unavailable');
  }
  return chain;
}

function observationStatus(response, diagnostics = []) {
  try {
    const status = typeof response.status === 'function' ? response.status() : null;
    const valid = Number.isInteger(status) && status >= 100 && status <= 599;
    if (!valid) observationDiagnostic(diagnostics, 'http_status_unavailable');
    return valid ? status : null;
  } catch {
    observationDiagnostic(diagnostics, 'http_status_unavailable');
    return null;
  }
}

function observationFinalUrl(response, page, diagnostics = []) {
  let pageUrl = null;
  let responseUrl = null;
  for (const [source, target] of [[page, 'page'], [response, 'response']]) {
    try {
      const url = source !== null && typeof source.url === 'function' ? source.url() : null;
      if (typeof url === 'string' && url !== '') {
        if (target === 'page') pageUrl = url; else responseUrl = url;
      }
    } catch {
      observationDiagnostic(diagnostics, 'final_url_unavailable');
    }
  }
  const selected = pageUrl ?? responseUrl;
  if (selected === null) observationDiagnostic(diagnostics, 'final_url_unavailable');
  if (selected !== null && Buffer.byteLength(selected, 'utf8') > OBSERVATION_MAX_URL_BYTES) {
    observationDiagnostic(diagnostics, 'final_url_oversized');
    return null;
  }
  if (pageUrl !== null && responseUrl !== null && pageUrl !== responseUrl) {
    observationDiagnostic(diagnostics, 'response_page_mismatch');
  }
  return selected;
}

function declaredCharset(contentType) {
  const match = /(?:^|;)\s*charset\s*=\s*(?:"([^"]*)"|'([^']*)'|([^;\s]+))/i.exec(contentType);
  return match?.[1] ?? match?.[2] ?? match?.[3];
}

function* observationCharsets(body, contentType) {
  if (body[0] === 0xEF && body[1] === 0xBB && body[2] === 0xBF) yield 'utf-8';
  if (body[0] === 0xFF && body[1] === 0xFE) yield 'utf-16le';
  if (body[0] === 0xFE && body[1] === 0xFF) yield 'utf-16be';
  yield declaredCharset(contentType);
  if (contentType && !/^\s*text\/html\s*(?:;|$)/i.test(contentType)) return;

  // Charset declarations in HTML belong in the first 1024 bytes. Read
  // markup as ASCII-compatible bytes and skip comments and quoted attributes.
  const head = body.subarray(0, 1024).toString('latin1');
  const tags = /<!--[\s\S]*?(?:-->|$)|<(\/?[a-z][\w:-]*)((?:"[^"]*"|'[^']*'|[^'">])*)>/gi;
  for (let tag; (tag = tags.exec(head)) !== null;) {
    const name = tag[1]?.toLowerCase();
    if (name === 'script' || name === 'style' || name === 'title') {
      const closing = new RegExp(`</${name}\\s*>`, 'gi');
      closing.lastIndex = tags.lastIndex;
      if (!closing.exec(head)) return;
      tags.lastIndex = closing.lastIndex;
    }
    if (name !== 'meta') continue;
    const attributes = new Map();
    const tokens = /([^\s"'<>\/=]+)(?:\s*=\s*(?:"([^"]*)"|'([^']*)'|([^\s"'=<>`]+)))?/g;
    for (const [, key, doubleQuoted, singleQuoted, bare] of tag[2].matchAll(tokens)) {
      const lower = key.toLowerCase();
      if (!attributes.has(lower)) attributes.set(lower, doubleQuoted ?? singleQuoted ?? bare ?? '');
    }
    yield attributes.get('charset');
    if (attributes.get('http-equiv')?.trim().toLowerCase() === 'content-type') {
      yield declaredCharset(attributes.get('content') ?? '');
    }
  }
}

function decodeObservationBody(body, contentType) {
  for (const candidate of observationCharsets(body, contentType)) {
    const charset = candidate?.trim().toLowerCase();
    if (!charset || !/^[a-z0-9][a-z0-9._:-]{0,63}$/.test(charset)) continue;
    try {
      return { text: new TextDecoder(charset).decode(body), charset };
    } catch (error) {
      if (!(error instanceof RangeError)) throw error;
      // An unknown label leaves the next declaration or UTF-8 fallback usable.
    }
  }
  return { text: new TextDecoder().decode(body), charset: null };
}

async function observationRawHtml(response, headers, diagnostics, timeoutMs) {
  const absent = { rawHtml: null, rawHtmlBytes: null, rawHtmlTruncated: false };
  if (typeof response.body !== 'function') {
    observationDiagnostic(diagnostics, 'raw_html_unavailable');
    return absent;
  }
  const contentType = String(headers['content-type'] || '').split(';')[0].trim().toLowerCase();
  if (OBSERVATION_BINARY_CONTENT_TYPE.test(contentType) || OBSERVATION_BINARY_CONTENT_TYPES.has(contentType)) {
    observationDiagnostic(diagnostics, 'raw_html_skipped_binary');
    return absent;
  }
  const declared = Number.parseInt(headers['content-length'] ?? '', 10);
  if (Number.isFinite(declared) && declared > OBSERVATION_MAX_BODY_READ_BYTES) {
    observationDiagnostic(diagnostics, 'raw_html_skipped_oversize');
    // The read was skipped, so the true total size stays unknown.
    return { ...absent, rawHtmlTruncated: true };
  }
  // response.body() reads the bytes already buffered for this
  // navigation; it does not send another request to the target.
  const read = await boundedAttempt(() => response.body(), timeoutMs);
  if (!read.done) {
    observationDiagnostic(diagnostics, read.timedOut === true ? 'raw_html_read_timeout' : 'raw_html_read_failed');
    return absent;
  }
  if (!Buffer.isBuffer(read.value)) {
    observationDiagnostic(diagnostics, 'raw_html_not_text');
    return absent;
  }
  const decoded = decodeObservationBody(read.value, headers['content-type'] ?? '');
  const bounded = truncateObservationText(decoded.text, OBSERVATION_MAX_RAW_HTML_BYTES);
  return {
    rawHtml: bounded.text,
    rawHtmlBytes: bounded.bytes <= OBSERVATION_MAX_REPORTED_RAW_BYTES ? bounded.bytes : null,
    rawHtmlTruncated: bounded.truncated,
    ...(decoded.charset === null ? {} : { rawHtmlCharset: decoded.charset }),
  };
}

async function observationDomText(page, diagnostics, timeoutMs) {
  if (page === null || typeof page.textContent !== 'function') {
    observationDiagnostic(diagnostics, 'dom_text_unavailable');
    return null;
  }
  const read = await boundedAttempt(() => page.textContent('body'), timeoutMs);
  if (!read.done) {
    observationDiagnostic(diagnostics, read.timedOut === true ? 'dom_text_read_timeout' : 'dom_text_unavailable');
    return null;
  }
  return typeof read.value === 'string' && read.value !== '' ? read.value : null;
}

/**
 * Assemble the Cribrum observation for one already completed navigation.
 * `source.domText` lets a caller reuse DOM text it read anyway, which keeps the
 * target at exactly one load; without it the text is read from the live page.
 * Returns null when neither response nor DOM produced anything worth storing.
 */
async function buildHttpObservation(source = {}, dependencies = {}) {
  const response = source.response ?? null;
  const page = source.page ?? null;
  const timeoutMs = Number.isFinite(dependencies.observationReadTimeoutMs)
    ? Math.min(60000, Math.max(100, dependencies.observationReadTimeoutMs))
    : OBSERVATION_READ_TIMEOUT_MS;
  const diagnostics = [];
  try {
    if (response === null) observationDiagnostic(diagnostics, 'response_unavailable');
    const headers = response === null ? {} : observationHeaders(response, diagnostics);
    const domText = Object.hasOwn(source, 'domText')
      ? (typeof source.domText === 'string' && source.domText !== '' ? source.domText : null)
      : await observationDomText(page, diagnostics, timeoutMs);
    if (domText === null) observationDiagnostic(diagnostics, 'dom_text_unavailable');
    if (response === null && domText === null) return null;
    const raw = response === null
      ? { rawHtml: null, rawHtmlBytes: null, rawHtmlTruncated: false }
      : await observationRawHtml(response, headers, diagnostics, timeoutMs);
    const boundedDom = domText === null ? null : truncateObservationText(domText, OBSERVATION_MAX_DOM_TEXT_BYTES);
    const rawContentType = headers['content-type'];
    const observation = {
      schema: OBSERVATION_SCHEMA,
      contentType: typeof rawContentType === 'string' && rawContentType !== ''
        ? truncateObservationText(rawContentType, OBSERVATION_MAX_CONTENT_TYPE_BYTES).text
        : null,
      httpStatus: response === null ? null : observationStatus(response, diagnostics),
      finalUrl: observationFinalUrl(response, page, diagnostics),
      redirectChain: response === null ? [] : observationRedirectChain(response, diagnostics),
      headers,
      rawHtml: raw.rawHtml,
      rawHtmlBytes: raw.rawHtmlBytes,
      rawHtmlTruncated: raw.rawHtmlTruncated,
      ...(raw.rawHtmlCharset === undefined ? {} : { rawHtmlCharset: raw.rawHtmlCharset }),
      domText: boundedDom === null ? null : boundedDom.text,
      domTextBytes: boundedDom !== null && boundedDom.bytes <= OBSERVATION_MAX_REPORTED_DOM_BYTES
        ? boundedDom.bytes
        : null,
      domTextTruncated: boundedDom === null ? false : boundedDom.truncated,
    };
    if (diagnostics.length > 0) {
      observation.error = truncateObservationText(diagnostics.join('; '), OBSERVATION_MAX_ERROR_BYTES).text;
    }
    return observation;
  } catch {
    // Supporting evidence for the classifier never replaces the run's result.
    return null;
  }
}

async function runRetest(payload, dependencies = {}) {
  const url = payload.url;
  const expectedEvidence = payload.expectedEvidence || '';
  const timeoutMs = Math.min(120000, Math.max(1000, Number(payload.timeoutMs || 120000)));
  const screenshot = Boolean(payload.screenshot);
  const headless = payload.headless !== false;
  const browserName = normalizeBrowserName(payload.browser);
  const wait = dependencies.wait || ((ms) => new Promise((resolve) => setTimeout(resolve, ms)));
  const launch = dependencies.launchBrowser || launchBrowser;
  const captureDesktop = dependencies.captureDesktopScreenshot || captureDesktopScreenshot;

  const browser = await launch(browserName, headless);
  let context = null;
  try {
  context = await browser.newContext({
    ignoreHTTPSErrors: true,
    viewport: { width: 1440, height: 900 },
  });
  const page = await context.newPage();
  let mainDocumentResponse = null;
  page.on('response', (candidate) => {
    try {
      const request = candidate.request();
      const mainFrame = typeof page.mainFrame === 'function' ? page.mainFrame() : null;
      const candidateFrame = typeof candidate.frame === 'function' ? candidate.frame() : null;
      if (request.resourceType() === 'document' && (candidateFrame === null || mainFrame === null || candidateFrame === mainFrame)) {
        mainDocumentResponse = candidate;
      }
    } catch {
      // Keep the goto response fallback; never issue another request.
    }
  });
  const consoleLogs = [];
  const dialogEvents = [];
  const pageErrors = [];
  let resolveDialogSeen = null;
  let classificationReason = null;
  let screenshotBase64 = null;
  let screenshotCapturedFromDialog = false;
  let screenshotCaptureMethod = null;
  let screenshotCaptureError = null;
  const dialogSeen = new Promise((resolve) => {
    resolveDialogSeen = resolve;
  });

  page.on('console', (message) => {
    consoleLogs.push({ type: message.type(), text: message.text() });
  });

  page.on('pageerror', (error) => {
    pageErrors.push(error.message);
  });

  await page.addInitScript(() => {
    const nativeAlert = window.alert.bind(window);
    const nativeConfirm = window.confirm.bind(window);
    const nativePrompt = window.prompt.bind(window);

    window.__xssDialogs = [];

    window.alert = (message) => {
      window.__xssDialogs.push({ type: 'alert', message: String(message) });
      return nativeAlert(message);
    };

    window.confirm = (message) => {
      window.__xssDialogs.push({ type: 'confirm', message: String(message) });
      return nativeConfirm(message);
    };

    window.prompt = (message, defaultValue) => {
      window.__xssDialogs.push({ type: 'prompt', message: String(message) });
      return nativePrompt(message, defaultValue);
    };
  });

  page.on('dialog', async (dialog) => {
    dialogEvents.push({
      origin: 'native',
      type: dialog.type(),
      message: dialog.message(),
    });
    if (screenshot && screenshotBase64 === null && !headless) {
      await wait(400);

      try {
        screenshotBase64 = await captureDesktop();
        screenshotCapturedFromDialog = screenshotBase64 !== null;
        screenshotCaptureMethod = screenshotCapturedFromDialog ? 'desktop-dialog' : null;
      } catch (error) {
        screenshotCaptureError = error.message;
      }
    }
    try {
      await dialog.dismiss();
    } catch (error) {
      // The dialog may already be gone if the page advanced while we were capturing.
    }
    resolveDialogSeen?.(dialog.message());
    resolveDialogSeen = null;
  });

  let response = null;
  let errorMessage = null;
  try {
    response = await page.goto(url, {
      waitUntil: 'domcontentloaded',
      timeout: timeoutMs,
    });
    await dismissCommonConsentOverlays(page);
    await Promise.race([dialogSeen, wait(timeoutMs)]);
  } catch (error) {
    errorMessage = error.message;
  }

  const dialogText = dialogEvents.map((item) => item.message).join('\n') || null;
  const hookedDialogEvents = await page.evaluate(() => window.__xssDialogs || []).catch(() => []);
  const hookedDialogText = hookedDialogEvents.map((item) => item.message).join('\n') || null;
  const pageText = (await page.textContent('body').catch(() => null)) || '';
  const observationResponse = mainDocumentResponse ?? response;
  const responseStatus = observationResponse ? observationResponse.status() : null;
  const finalUrl = page.url();
  // Cribrum observation from this same run: the navigation response plus the
  // DOM text already read above, so the target is still loaded exactly once.
  const observation = await buildHttpObservation({ response: observationResponse, page, domText: pageText }, dependencies);
  let observedEvidence = null;
  let result = 'inconclusive';

  const allDialogText = dialogText || hookedDialogText;

  if (allDialogText) {
    observedEvidence = allDialogText;
    result = 'still_vulnerable';
    classificationReason = expectedEvidence && allDialogText.includes(expectedEvidence)
      ? 'Dialog matched expected evidence.'
      : 'Browser dialog appeared during the retest.';
  } else if (expectedEvidence && pageText.includes(expectedEvidence)) {
    classificationReason = 'Expected evidence appeared in HTML only; manual review required.';
  } else if (expectedEvidence && responseStatus && responseStatus >= 200 && responseStatus < 400) {
    if (pageErrors.length > 0) {
      classificationReason = 'Loaded successfully, but browser page errors were observed before matching expected evidence.';
    } else {
      classificationReason = 'Loaded successfully, but expected evidence did not appear within the timeout window.';
    }
  } else if (!expectedEvidence && responseStatus && responseStatus >= 200 && responseStatus < 400) {
    result = 'inconclusive';
    classificationReason = 'Loaded successfully, but no expected evidence marker was configured.';
  }

  let httpFallback = null;
  if (result === 'inconclusive' && expectedEvidence && observation?.rawHtml !== null) {
    const matched = observation?.rawHtml?.includes(expectedEvidence) === true;
    httpFallback = { source: 'observation', matched, excerpt: observation?.rawHtml?.slice(0, 4096) ?? null };
    if (matched) {
      classificationReason = 'Raw browser response contained expected evidence only; manual review required.';
    } else if (classificationReason === null) {
      classificationReason = 'Raw browser response did not contain expected evidence.';
    }
  }

  if (errorMessage) {
    result = 'error';
    classificationReason = errorMessage;
  } else if (result === 'inconclusive' && classificationReason === null) {
    classificationReason = 'No alert or evidence detected within the timeout window.';
  }

  if (screenshot && screenshotBase64 === null && !headless && result === 'still_vulnerable') {
    try {
      screenshotBase64 = await captureDesktop();
      screenshotCaptureMethod = 'desktop';
    } catch (error) {
      screenshotCaptureError = screenshotCaptureError || error.message;
    }
    if (screenshotBase64 === null && screenshotCaptureError === null) {
      screenshotCaptureError = 'Failed to capture screenshot after the retest finished.';
    }
  }

  return {
    result,
    finalUrl,
    httpStatus: responseStatus,
    observedEvidence,
    dialogText,
    screenshotBase64,
    errorMessage,
    observation,
    raw: {
      consoleLogs,
      dialogEvents,
      hookedDialogEvents,
      pageErrors,
      pageTextExcerpt: pageText.slice(0, 4096),
      classificationReason,
      screenshotCapturedFromDialog,
      screenshotCaptureMethod,
      screenshotCaptureError,
      httpFallback,
      timeoutMs,
      browserName,
    },
  };
  } finally {
    if (context !== null) {
      await finishWithin(context.close(), dependencies.cleanupTimeoutMs ?? 2000);
    }
    await finishWithin(browser.close(), dependencies.cleanupTimeoutMs ?? 2000);
  }
}

async function runScreenshot(payload, dependencies = {}) {
  const url = String(payload.url || '');
  const timeoutMs = Math.min(120000, Math.max(1000, Number(payload.timeoutMs || 45000)));
  const settleValue = Number(payload.settleMs ?? DEFAULT_SCREENSHOT_SETTLE_MS);
  const settleMs = Number.isFinite(settleValue)
    ? Math.min(10000, Math.max(250, settleValue))
    : DEFAULT_SCREENSHOT_SETTLE_MS;
  const challengeWaitValue = Number(payload.challengeWaitMs ?? DEFAULT_CHALLENGE_WAIT_MS);
  const challengeWaitMs = Number.isFinite(challengeWaitValue)
    ? Math.min(60000, Math.max(1000, challengeWaitValue))
    : DEFAULT_CHALLENGE_WAIT_MS;
  const wait = dependencies.wait || ((ms) => new Promise((resolve) => setTimeout(resolve, ms)));
  const captureDesktop = dependencies.captureDesktopScreenshot || captureDesktopScreenshot;
  const launch = dependencies.launchBrowser || launchScreenshotBrowser;
  const now = dependencies.now || (() => new Date());
  const inspectChallenge = dependencies.inspectChallengePage || inspectChallengePage;
  const checkResponseChallenge = dependencies.responseIsChallenge || responseIsChallenge;
  const waitForChallenge = dependencies.waitForChallengeToClear || waitForChallengeToClear;
  const dialogRenderDelayMs = dependencies.dialogRenderDelayMs ?? DIALOG_RENDER_DELAY_MS;
  const postCaptureDialogGraceMs = dependencies.postCaptureDialogGraceMs ?? POST_CAPTURE_DIALOG_GRACE_MS;
  let browser = null;
  let browserServer = null;
  let context = null;
  let page = null;
  let openDialog = null;
  let dialogInfo = null;
  let dialogTask = null;
  let dialogHandler = null;
  let acceptingDialogs = true;
  let resolveDialogSeen = null;
  let screenshotBase64 = null;
  let capturedAt = null;
  let captureMethod = null;
  let normalCaptureTask = null;
  let screenshotCaptureError = null;
  let navigationError = null;
  let navigationWatchdog = null;
  let challengeDetected = false;
  let challengeCleared = null;
  let challengeWaitedMs = 0;
  let challengeSnapshot = null;
  const dialogSeen = new Promise((resolve) => {
    resolveDialogSeen = resolve;
  });

  async function captureAndStore(method) {
    const captured = await captureDesktop();
    screenshotBase64 = captured;
    capturedAt = now().toISOString();
    captureMethod = method;
  }

  function stopDialogObservation(removeListener = true) {
    acceptingDialogs = false;
    if (removeListener && page !== null && dialogHandler !== null) {
      page.off('dialog', dialogHandler);
    }
  }

  function armBrowserWatchdog(milliseconds) {
    clearTimeout(navigationWatchdog);
    if (browserServer === null) return;
    navigationWatchdog = setTimeout(() => {
      const process = browserServer.process();
      if (process.exitCode === null && process.signalCode === null) {
        process.kill('SIGKILL');
      }
    }, milliseconds);
  }

  async function failWithoutScreenshot(cause = null, response = null, mainDocumentResponse = null) {
    armBrowserWatchdog((OBSERVATION_READ_TIMEOUT_MS * 2) + 2000);
    const observation = await buildHttpObservation({ response: mainDocumentResponse ?? response, page }, dependencies);
    const error = cause ?? new Error('Screenshot capture completed without an image.');
    error.observation = observation;
    error.httpStatus = (mainDocumentResponse ?? response)?.status?.() ?? null;
    error.finalUrl = page.url();
    error.dialogSeen = dialogInfo !== null;
    error.dialogType = dialogInfo?.type || null;
    error.dialogText = dialogInfo?.message || null;
    throw error;
  }

  async function awaitDialogCapture() {
    if (dialogTask === null) return;
    try {
      await dialogTask;
    } catch (error) {
      screenshotCaptureError = error;
    }
  }

  try {
    const launched = await launch('chromium', false);
    browser = launched.browser || launched;
    browserServer = launched.server || null;
    context = await browser.newContext({
      ignoreHTTPSErrors: true,
      viewport: { width: 1440, height: 900 },
    });
    page = await context.newPage();
    page.on('response', (candidate) => {
      try {
        const request = candidate.request();
        const mainFrame = typeof page.mainFrame === 'function' ? page.mainFrame() : null;
        const candidateFrame = typeof candidate.frame === 'function' ? candidate.frame() : null;
        if (request.resourceType() === 'document' && (candidateFrame === null || mainFrame === null || candidateFrame === mainFrame)) {
          mainDocumentResponse = candidate;
        }
      } catch {
        // The goto response below remains the fallback.
      }
    });
    await page.addInitScript(() => {
      const nativeAlert = window.alert.bind(window);
      const nativeConfirm = window.confirm.bind(window);
      const nativePrompt = window.prompt.bind(window);
      let nativeDialogShown = false;

      window.alert = (message) => {
        if (nativeDialogShown) return undefined;
        nativeDialogShown = true;
        return nativeAlert(message);
      };
      window.confirm = (message) => {
        if (nativeDialogShown) return false;
        nativeDialogShown = true;
        return nativeConfirm(message);
      };
      window.prompt = (message, defaultValue) => {
        if (nativeDialogShown) return null;
        nativeDialogShown = true;
        return nativePrompt(message, defaultValue);
      };
    });
    dialogHandler = (dialog) => {
      if (!acceptingDialogs || dialogTask !== null) {
        dialog.dismiss().catch(() => {});
        return;
      }
      openDialog = dialog;
      dialogInfo = { type: dialog.type(), message: dialog.message() };
      resolveDialogSeen?.();
      resolveDialogSeen = null;
      dialogTask = (async () => {
        try {
          // If the dialog arrives at the end of the normal-page settle
          // period, let that capture finish and then replace it with an
          // image that is guaranteed to contain the still-open dialog.
          if (normalCaptureTask !== null) {
            await normalCaptureTask.catch(() => {});
          }
          await wait(dialogRenderDelayMs);
          await captureAndStore('desktop-dialog');
        } finally {
          await dialog.dismiss().catch(() => {});
          openDialog = null;
        }
      })();
      // EventEmitter does not await listener promises. Attach a rejection
      // handler immediately so a capture error is reported by this request
      // instead of becoming an unhandled process-level rejection.
      dialogTask.catch(() => {});
    };
    page.on('dialog', dialogHandler);

    let response = null;
    let mainDocumentResponse = null;
    armBrowserWatchdog(timeoutMs + 2000);
    const navigationTask = (async () => {
      try {
        response = await page.goto(url, { waitUntil: 'domcontentloaded', timeout: timeoutMs });
      } catch (error) {
        navigationError = error.message;
      } finally {
        // Keep the watchdog armed after a navigation failure: even a simple
        // DOM query can hang on the renderer that caused the timeout.
        if (navigationError === null) {
          clearTimeout(navigationWatchdog);
          navigationWatchdog = null;
        }
      }
    })();
    await Promise.race([navigationTask, dialogSeen]);
    if (dialogTask !== null) {
      // A real dialog is already conclusive evidence for this neutral capture.
      // Do not let an alert loop keep page.goto() blocked until its timeout.
      await awaitDialogCapture();
    } else {
      await navigationTask;
    }
    if (navigationError === null && screenshotBase64 === null) {
      armBrowserWatchdog(challengeWaitMs + (settleMs * 2) + 5000);
    }

    if (screenshotBase64 === null) {
      await Promise.race([dialogSeen, wait(settleMs)]);
      if (dialogTask !== null) {
        await awaitDialogCapture();
      }
    }
    if (screenshotBase64 === null) {
      const inspection = await inspectChallenge(page);
      challengeDetected = inspection.active || await checkResponseChallenge(response);
      challengeSnapshot = inspection.snapshot;

      if (challengeDetected) {
        const challengeResult = await waitForChallenge(
          page,
          challengeWaitMs,
          wait,
          () => dialogTask !== null,
        );
        challengeCleared = challengeResult.cleared;
        challengeWaitedMs = challengeResult.waitedMs;
        challengeSnapshot = challengeResult.snapshot;

        if (dialogTask === null && challengeCleared) {
          await dismissCommonConsentOverlays(page);
          await Promise.race([dialogSeen, wait(settleMs)]);
        }
        if (dialogTask !== null) {
          await awaitDialogCapture();
        }
      }
    }
    if (screenshotBase64 === null && navigationError !== null && page.url() === 'about:blank') {
      await failWithoutScreenshot(
        new Error(`Navigation did not reach the target page: ${navigationError}`),
        response,
        mainDocumentResponse,
      );
    }
    if (screenshotBase64 === null) {
      normalCaptureTask = (async () => {
        const captured = await captureDesktop();
        if (dialogTask === null) {
          screenshotBase64 = captured;
          capturedAt = now().toISOString();
          captureMethod = 'desktop-page';
        }
      })();
      try {
        await normalCaptureTask;
      } catch (error) {
        screenshotCaptureError = error;
      }
      // Playwright can deliver a dialog event just after ffmpeg's child-process
      // callback. Keep the listener alive for one short grace period so such a
      // dialog replaces the normal image instead of racing with teardown.
      await wait(postCaptureDialogGraceMs);
    }

    // From this point onward, no new capture task may start while the browser
    // context is closing. A task registered before the boundary is still part
    // of this request and must finish before its result is returned.
    // Keep a dismiss-only handler attached during context shutdown. Removing
    // the listener first makes Playwright auto-dismiss a racing alert, which
    // can reject after the browser session has already closed.
    stopDialogObservation(false);
    if (dialogTask !== null) {
      await awaitDialogCapture();
    }
    if (screenshotBase64 === null) {
      await failWithoutScreenshot(screenshotCaptureError, response, mainDocumentResponse);
    }

    // The image is already stored, so a hanging body or DOM read can only cost
    // the observation. Re-arm the watchdog to cover that bounded read.
    armBrowserWatchdog((OBSERVATION_READ_TIMEOUT_MS * 2) + 2000);
    const observation = await buildHttpObservation({ response: mainDocumentResponse ?? response, page }, dependencies);

    return {
      screenshotBase64,
      capturedAt,
      finalUrl: page.url(),
      httpStatus: (mainDocumentResponse ?? response)?.status?.() ?? null,
      observation,
      dialogSeen: dialogInfo !== null,
      dialogType: dialogInfo?.type || null,
      dialogText: dialogInfo?.message || null,
      dialogOrigin: dialogInfo ? 'native' : null,
      dialogEvents: dialogInfo ? [{ type: dialogInfo.type, message: dialogInfo.message, origin: 'native' }] : [],
      hookedDialogEvents: [],
      captureMethod,
      metadata: {
        timeoutMs,
        settleMs,
        challengeWaitMs,
        challengeDetected,
        challengeCleared,
        challengeWaitedMs,
        challengeSnapshot,
        navigationError,
        browserName: 'chromium',
      },
    };
  } finally {
    clearTimeout(navigationWatchdog);
    stopDialogObservation(false);
    if (dialogTask !== null) {
      await dialogTask.catch(() => {});
    }
    if (openDialog !== null) {
      await openDialog.dismiss().catch(() => {});
    }
    if (context !== null) {
      await finishWithin(context.close(), 2000);
    }
    stopDialogObservation();
    if (browser !== null) {
      await finishWithin(browser.close(), 2000);
    }
    if (browserServer !== null) {
      const process = browserServer.process();
      if (process.exitCode === null && process.signalCode === null) {
        process.kill('SIGKILL');
      }
    }
  }
}

function requireWorkerToken(req, token) {
  if (typeof token !== 'string' || token.length === 0) {
    throw httpError(503, 'Worker mutations disabled: PLAYWRIGHT_WORKER_TOKEN is not configured.');
  }
  const header = req.headers.authorization;
  const supplied = typeof header === 'string' && header.startsWith('Bearer ') ? header.slice(7) : '';
  // Compare fixed-size digests so different secret lengths take the same compare path.
  const digest = (value) => createHash('sha256').update(value).digest();
  const matches = timingSafeEqual(digest(supplied), digest(token));
  if (!matches || supplied.length === 0) throw httpError(401, 'Invalid or missing worker token.');
}

function createWorkerServer(dependencies = {}) {
  const mode = workerMode(dependencies);
  dependencies = { ...dependencies, mode };
  if (mode === 'interactive') dependencies.runtime ||= createInteractiveRuntime(dependencies);
  const workerToken = dependencies.workerToken ?? process.env.PLAYWRIGHT_WORKER_TOKEN;
  let gateway;
  const worker = http.createServer(async (req, res) => {
    let pathname;
    try {
      const requestUrl = new URL(req.url, 'http://localhost');
      pathname = requestUrl.pathname;
      if (req.method === 'GET' && pathname === '/health') return sendJson(res, 200, { ok: true });
      const interactiveRoute = pathname === '/interactive-sessions' || pathname.startsWith('/interactive-sessions/');
      const controlRoute = pathname === '/vnc-control' || pathname.startsWith('/vnc-control/');
      if ((mode !== 'legacy' && mode !== 'interactive' && (interactiveRoute || controlRoute))
          || (mode === 'interactive' && ['/retest', '/screenshot'].includes(pathname))) {
        return sendJson(res, 404, { errorMessage: 'Not found.' });
      }
      // Gateway control uses its own service token, never the worker credential.
      if (gateway && await gateway.handleControl(req, res)) return;
      if (controlRoute) return sendJson(res, 404, { errorMessage: 'Not found.' });
      // This covers existing screenshot/retest mutations as well as interactive
      // routes. An internal network is still required; the app has no user login.
      if (!['GET', 'HEAD', 'OPTIONS'].includes(req.method)) requireWorkerToken(req, workerToken);

      if (req.method === 'POST' && pathname === '/interactive-sessions') {
        const session = await startInteractiveSession(await readJson(req), dependencies);
        return sendJson(res, 201, session);
      }
      const match = pathname.match(/^\/interactive-sessions\/([^/]+)(?:\/(status|frame|dialog-frame|dialog|input|capture|close))?$/);
      if (match) {
        const [, sessionId, operation = 'status'] = match;
        if (req.method === 'GET' && operation === 'status') {
          return sendJson(res, 200, await getInteractiveStatus(sessionId, dependencies));
        }
        if (req.method === 'GET' && operation === 'dialog-frame') {
          requireWorkerToken(req, workerToken);
          const values = requestUrl.searchParams.getAll('generation');
          if (values.length !== 1 || !/^[1-9][0-9]*$/.test(values[0])) {
            throw httpError(400, 'generation query required.');
          }
          const candidates = requestUrl.searchParams.getAll('candidateId');
          if (candidates.length > 1 || (candidates.length && !SESSION_ID_PATTERN.test(candidates[0]))) {
            throw httpError(400, 'candidateId must contain exactly 48 lowercase hex characters.');
          }
          const image = getInteractiveDialogFrame(sessionId, Number(values[0]), dependencies, candidates[0] ?? null);
          res.writeHead(200, { 'Content-Type': 'image/png', 'Content-Length': image.length, 'Cache-Control': 'no-store' });
          return res.end(image);
        }
        if (req.method === 'GET' && operation === 'frame') {
          const image = await getInteractiveFrame(sessionId, dependencies);
          res.writeHead(200, { 'Content-Type': 'image/png', 'Content-Length': image.length, 'Cache-Control': 'no-store' });
          return res.end(image);
        }
        if (req.method === 'POST' && ['dialog', 'input', 'capture', 'close'].includes(operation)) {
          // Even empty-body operations must enforce the global transport limit.
          const payload = await readJson(req);
          const result = operation === 'dialog' ? await runInteractiveDialog(sessionId, payload, dependencies)
            : operation === 'input' ? await runInteractiveInput(sessionId, payload, dependencies)
            : operation === 'capture' ? await captureInteractiveSession(sessionId, dependencies, payload)
              : await closeInteractiveSessionById(sessionId, dependencies, payload);
          return sendJson(res, 200, result);
        }
        return sendJson(res, 405, { errorMessage: 'Method not allowed.' });
      }
      if (req.method === 'POST' && ['/retest', '/screenshot'].includes(pathname)) {
        const payload = await readJson(req);
        if (!payload.url) throw httpError(400, 'Missing url.');
        const result = pathname === '/screenshot'
          ? await withDisplayLease(() => runScreenshot(payload))
          : payload.headless === false ? await withDisplayLease(() => runRetest(payload)) : await runRetest(payload);
        return sendJson(res, 200, result);
      }
      return sendJson(res, 404, { errorMessage: 'Not found.' });
    } catch (error) {
      if (!res.destroyed && !res.headersSent) {
        if (error.closeConnection) {
          res.shouldKeepAlive = false;
          res.setHeader('Connection', 'close');
          res.once('finish', () => req.socket.destroy());
        }
        sendJson(res, error.statusCode || 500, {
          errorMessage: error.message,
          ...(pathname === '/screenshot' && error.observation ? {
            observation: error.observation,
            httpStatus: error.httpStatus ?? null,
            finalUrl: error.finalUrl ?? null,
            dialogSeen: error.dialogSeen === true,
            dialogType: error.dialogType ?? null,
            dialogText: error.dialogText ?? null,
          } : {}),
          ...(pathname === '/retest' ? { result: 'error', raw: {} } : {}),
        });
      }
    }
  });
  if (mode === 'interactive') {
    const runtime = dependencies.runtime;
    gateway = (dependencies.createGateway || createGateway)(worker, {
      upstream: { host: '127.0.0.1', port: 6080 },
      getSessionState: () => runtime.getSessionState(),
      onQuiesce: (fn) => runtime.onQuiesce(fn),
      onResume: (fn) => runtime.onResume(fn),
      advanceGeneration: (generation) => runtime.advanceGeneration(generation),
      ...(dependencies.authorize ? { authorize: dependencies.authorize } : {}),
    });
  }
  worker.requestTimeout = 15000;
  worker.headersTimeout = 10000;
  let sweepTimer;
  worker.on('listening', () => {
    sweepTimer = setInterval(() => { void sweepExpiredSessions(dependencies).catch(() => {}); }, INTERACTIVE_SWEEP_MS);
    sweepTimer.unref();
  });
  worker.on('close', () => {
    clearInterval(sweepTimer);
    gateway?.close();
    void withDisplayLease(async () => {
      for (const [id, session] of interactiveSessions) {
        interactiveSessions.delete(id);
        rememberSession(id, 'closed', currentTime(dependencies));
        await closeInteractiveSession(session, dependencies);
      }
    }).catch(() => {});
  });
  worker.once('worker-shutdown', () => gateway?.close());
  return worker;
}

if (require.main === module) {
  const server = createWorkerServer();
  const shutdown = () => {
    // Closing the HTTP server drains active requests, then its close handler
    // stops sweeping and tears down the remaining sessions under the FIFO.
    // Upgraded sockets otherwise keep HTTP close waiting indefinitely.
    server.emit('worker-shutdown');
    server.close();
    server.closeIdleConnections();
  };
  process.once('SIGTERM', shutdown);
  process.once('SIGINT', shutdown);
  server.listen(port, '0.0.0.0', () => {
    console.log(`Playwright worker listening on ${port}`);
  });
}

module.exports = {
  DEFAULT_SCREENSHOT_SETTLE_MS,
  DEFAULT_CHALLENGE_WAIT_MS,
  INTERACTIVE_SESSION_TTL_MS,
  challengeSnapshotIsActive,
  launchInteractiveSession,
  startInteractiveSession,
  sweepExpiredSessions,
  createWorkerServer,
  INTERACTIVE_SWEEP_MS,
  MAX_INTERACTIVE_SESSIONS,
  MAX_BODY_BYTES,
  getInteractiveStatus,
  getInteractiveDialogFrame,
  getInteractiveFrame,
  runInteractiveInput,
  runInteractiveDialog,
  captureInteractiveSession,
  closeInteractiveSessionById,
  runScreenshot,
  runRetest,
  buildHttpObservation,
  describeCaptureError,
  captureDesktopScreenshot,
  DESKTOP_CAPTURE_TIMEOUT_MS,
  DESKTOP_CAPTURE_ATTEMPTS,
  DESKTOP_CAPTURE_RETRY_DELAY_MS,
  INTERACTIVE_DIALOG_CAPTURE_TIMEOUT_MS,
  truncateObservationText,
  OBSERVATION_SCHEMA,
  OBSERVATION_HEADERS,
  OBSERVATION_READ_TIMEOUT_MS,
  OBSERVATION_MAX_RAW_HTML_BYTES,
  OBSERVATION_MAX_DOM_TEXT_BYTES,
  OBSERVATION_MAX_BODY_READ_BYTES,
  OBSERVATION_MAX_REPORTED_RAW_BYTES,
  OBSERVATION_MAX_REPORTED_DOM_BYTES,
  interactiveSessions,
  withDisplayLease,
  createInteractiveRuntime,
  createGateway,
};
