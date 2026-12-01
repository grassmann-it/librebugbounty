// Render the real editor against local queue fixtures. Every browser request is intercepted.
'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const {execFileSync} = require('node:child_process');
const {chromium} = require('../../playwright-worker/node_modules/playwright');

const root = path.resolve(__dirname, '../..');
const origin = 'https://fixture.invalid';
const finding = '00000000-0000-4000-8000-000000000001';
const round = '018f513f-c721-7000-8000-000000000002';
const job = '018f513f-c721-7000-8000-000000000003';
const stale = '018f513f-c721-7000-8000-000000000004';
const pending = '018f513f-c721-7000-8000-000000000005';
const base = '/findings/' + finding + '/prepare-email';
const csrf = 'synthetic-queue-form';
const script = String.raw`
require 'vendor/autoload.php';
$locale = $argv[1];
$initialState = json_decode($argv[2], true, flags: JSON_THROW_ON_ERROR);
$csrfToken = $argv[3];
$legacyDefaultToken = null;
$finding = new class($argv[4]) {
    public function __construct(private string $id) {}
    public function getId(): string { return $this->id; }
    public function getDomain(): self { return $this; }
    public function getHostname(): string { return 'fixture.invalid'; }
};
$i18n = new App\Service\UiTranslator($locale);
$t = fn ($key, $params=[]) => $i18n->trans($key, $params);
require 'templates/studio/prepare-email.php';`;

const draft = {subject: 'Fixture subject', body: 'Hello team,\n\nA fixture report.\n\nRegards', recipient: 'security@fixture.invalid',
    channel: 'email', language: 'en', model: 'fixture-pro', profileId: 'builtin', fingerprint: 'f'.repeat(64),
    contactBasis: 'a'.repeat(64), roundId: round, jobId: job};
const queue = {
    id: '018f513f-c721-7000-8000-000000000006', basis: 'b'.repeat(64), catalog: 'c'.repeat(64),
    available: true, language: 'en', default: 'local', recipient: draft.recipient,
    options: [
        {id: 'local', label: 'Fixture local', live: false, estimate: 0},
        {id: 'http', label: 'Fixture remote', provider: 'Fixture remote', live: true, estimate: 25},
    ],
    jobs: [
        {id: job, round, language: 'en', state: 'done', model: draft.model, current: true, accepted: true, canOpen: true},
        {id: stale, round: '018f513f-c721-7000-8000-000000000007', language: 'de', state: 'done', model: 'stale-model', current: false, accepted: true, canOpen: false},
        {id: pending, round: '018f513f-c721-7000-8000-000000000008', language: 'en', state: 'queued', model: 'pending-model', current: true, accepted: false, canOpen: false},
    ],
    draft: null, error: null,
};

function render(url, locale, unavailable, locked, pendingState) {
    const jobs = queue.jobs.map(item => item.id === pending ? {...item, state: pendingState, canOpen: pendingState === 'done'} : item);
    const emailQueue = {...queue, jobs, language: url.searchParams.get('queueLang') || 'en'};
    if (url.searchParams.get('job') === job && url.searchParams.get('round') === round) {
        emailQueue.draft = {...draft, reviews: [{model: 'fixture-reviewer', state: pendingState,
            verdict: pendingState === 'done' ? 'changes_requested' : null, feedback: pendingState === 'done' ? 'Shorten the closing.' : null}]};
    }
    if (unavailable) Object.assign(emailQueue, {basis: null, options: [], error: 'Fixture basis unavailable.'});
    const receipt = locked ? {state: 'verified', attemptId: 'existing', draftId: 'prior-draft', account: 'writer@fixture.invalid'} : null;
    const state = {eligible: true, configured: true, model: 'direct-model', language: locale, emailQueue,
        contact: {channel: 'email', destination: draft.recipient},
        gmail: {configured: true, account: 'writer@fixture.invalid', canCreate: !locked, receipt},
    };
    if (url.searchParams.has('missingContact')) {
        Object.assign(state, {eligible: false, code: 'contact_missing', contact: null});
        Object.assign(emailQueue, {recipient: null, basis: '', jobs: []});
    }
    return execFileSync('php', ['-r', script, locale, JSON.stringify(state), csrf, finding], {cwd: root, encoding: 'utf8'});
}

(async () => {
    const executablePath = process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE || (fs.existsSync('/usr/bin/chromium') ? '/usr/bin/chromium' : undefined);
    const browser = await chromium.launch({headless: true, executablePath});
    try {
        const page = await browser.newPage();
        const unexpected = [], errors = [], queueWrites = [], gmailWrites = [], polls = [];
        let locale = 'de', unavailable = false, locked = false, pageReads = 0, pendingState = 'queued', pollFails = false;
        page.on('pageerror', error => errors.push(error.message));
        await page.route('**/*', async route => {
            const request = route.request(), url = new URL(request.url());
            if (url.origin === origin) {
                if (request.method() === 'GET' && /^\/(css|js|fonts)\/[\w.-]+$/.test(url.pathname))
                    return route.fulfill({path: path.join(root, 'public', url.pathname)});
                if (request.method() === 'GET' && url.pathname === base) {
                    if (request.resourceType() === 'fetch') {
                        polls.push(url.href);
                        if (pollFails) return route.fulfill({status: 503, body: 'Synthetic status unavailable'});
                    } else {
                        pageReads++;
                    }
                    return route.fulfill({contentType: 'text/html', body: render(url, locale, unavailable, locked, pendingState)});
                }
                if (request.method() === 'POST' && url.pathname === base + '/queue') {
                    queueWrites.push(Object.fromEntries(new URLSearchParams(request.postData())));
                    return route.fulfill({contentType: 'text/html', body: render(url, locale, unavailable, locked, pendingState)});
                }
                if (request.method() === 'POST' && url.pathname === base + '/gmail-draft') {
                    const body = request.postDataJSON();
                    gmailWrites.push(body);
                    return route.fulfill({json: {ok: true, canCreate: false, receipt: {attemptId: body.attemptId,
                        state: 'verified', account: body.expectedAccount, draftId: 'fixture-draft', stale: false}}});
                }
            }
            unexpected.push(request.method() + ' ' + url.href);
            return route.abort();
        });

        const q = name => page.locator('[data-email-' + name + ']');
        const unloadBlocked = () => page.evaluate(() => {
            const event = new Event('beforeunload', {cancelable: true});
            window.dispatchEvent(event);
            return event.defaultPrevented;
        });
        const form = q('queue-form'), jobs = q('queue-jobs');
        const openLink = jobs.locator('a[href*="job=' + job + '"]');
        const nextPoll = () => Promise.all([
            page.waitForResponse(res => res.request().resourceType() === 'fetch' && new URL(res.url()).pathname === base),
            page.clock.fastForward(7501),
        ]);
        const visibility = hidden => page.evaluate(value => {
            Object.defineProperty(document, 'hidden', {value, configurable: true});
            Object.defineProperty(document, 'visibilityState', {value: value ? 'hidden' : 'visible', configurable: true});
            document.dispatchEvent(new Event('visibilitychange'));
        }, hidden);
        await page.clock.install();
        for (locale of ['de', 'en']) {
            await page.goto(origin + base);
            assert.equal(await page.locator('html').getAttribute('lang'), locale);
            assert.equal(await form.getAttribute('method'), 'post');
            assert.equal(await form.locator('[name=language]').inputValue(), 'en');
            assert.equal(await q('language').inputValue(), locale);
            assert.equal(await openLink.count(), 1);
            assert.equal(await jobs.locator('a[href*="job=' + stale + '"]').count(), 0);
            assert.match(await jobs.innerText(), /pending-model/);
            assert.match(await jobs.innerText(), /stale-model/);
            assert.match(await form.locator('option[value=http]').innerText(), locale === 'en' ? /0\.000025 USD/ : /0,000025 USD/);
            for (const width of [320, 768, 1440]) {
                await page.setViewportSize({width, height: 900});
                assert.ok(await page.locator('main').evaluate(el => el.scrollWidth <= el.clientWidth + 1), locale + ' / ' + width);
            }
            await page.locator('a[href*="queueLang=de"]').first().click();
            assert.equal(await form.locator('[name=language]').inputValue(), 'de');
            assert.equal(await q('language').inputValue(), locale);
        }
        assert.deepEqual(queueWrites, []);
        assert.deepEqual(gmailWrites, []);
        assert.deepEqual(polls, [], 'Loading a pending job does not immediately poll the server');

        const model = page.locator('#email-queue-profile'), live = form.locator('[name=live]');
        await model.selectOption('http');
        assert.match(await model.locator('option:checked').innerText(), /Fixture remote/);
        assert.match(await q('queue-data').innerText(), /Fixture remote receives/);
        assert.equal(await live.evaluate(el => el.required && !el.checked), true);
        assert.equal(await form.evaluate(el => el.checkValidity()), false);
        await live.check();
        assert.equal(await form.evaluate(el => el.checkValidity()), true);
        await model.selectOption('local');
        assert.equal(await live.evaluate(el => el.required), false);
        await model.selectOption('http');
        assert.equal(await live.isChecked(), false, 'Changing models requires new consent');
        await live.check();
        await Promise.all([page.waitForNavigation(), form.locator('[type=submit]').click()]);
        assert.deepEqual(queueWrites, [{_token: csrf, profile: 'http', language: 'de', round: queue.id, basis: queue.basis, catalog: queue.catalog, live: '1'}]);

        await openLink.click();
        await q('editor').waitFor({state: 'visible'});
        assert.equal(await q('subject').inputValue(), draft.subject);
        assert.equal(await q('body').inputValue(), draft.body);
        const review = page.locator('[data-email-review-for="' + job + '"]');
        assert.match(await review.innerText(), /fixture-reviewer/);
        assert.ok(((await q('draft-source').innerText()) + ' ' + (await q('draft-profile').innerText())).includes(draft.model));
        assert.equal(await unloadBlocked(), false);
        assert.equal(await q('gmail-create').isEnabled(), false);
        assert.deepEqual(gmailWrites, []);
        const pendingRow = jobs.locator('li').filter({hasText: 'pending-model'});
        const refresh = pendingRow.getByRole('link', {name: 'Refresh status'});
        const refreshUrl = new URL(await refresh.getAttribute('href'), origin);
        refreshUrl.hash = '';
        assert.equal(refreshUrl.searchParams.get('contactBasis'), draft.contactBasis);
        for (const link of await form.locator('a[lang]').all()) {
            assert.equal(new URL(await link.getAttribute('href'), origin).searchParams.get('contactBasis'), draft.contactBasis);
        }
        await model.selectOption('http');
        await live.check();
        await q('gmail-reviewed').check();
        await q('body').fill(draft.body + '\nEdited.');
        assert.equal(await unloadBlocked(), true);
        assert.equal(await q('gmail-reviewed').isChecked(), false);
        const reads = pageReads;
        await visibility(true);
        await page.clock.fastForward(30000);
        assert.deepEqual(polls, [], 'Polling pauses while the tab is hidden');
        pendingState = 'running';
        await visibility(false);
        await nextPoll();
        await pendingRow.getByText(/Running/).waitFor();
        assert.equal(await jobs.getAttribute('data-email-queue-pending'), '1');
        pendingState = 'done';
        await nextPoll();
        await pendingRow.locator('a[href*="job=' + pending + '"]').waitFor();
        await review.getByText('Shorten the closing.').waitFor();
        assert.equal(await jobs.getAttribute('data-email-queue-pending'), '0');
        const doneReads = polls.length;
        await page.clock.fastForward(30000);
        assert.equal(polls.length, doneReads, 'Polling stops once all jobs finish');
        assert.ok(polls.every(url => url === refreshUrl.href));
        assert.equal(pageReads, reads, 'Automatic status reads never navigate the tab');
        assert.equal(await q('body').evaluate(el => document.activeElement === el), true);
        assert.equal(await q('body').inputValue(), draft.body + '\nEdited.');
        assert.equal(await unloadBlocked(), true);
        assert.equal(await model.inputValue(), 'http');
        assert.equal(await live.isChecked(), true);
        assert.equal(await q('gmail-reviewed').isChecked(), false);
        assert.equal(queueWrites.length, 1);
        assert.deepEqual(gmailWrites, []);
        await q('gmail-reviewed').check();
        await Promise.all([page.waitForResponse(res => res.url().endsWith('/gmail-draft')), q('gmail-create').click()]);
        assert.equal(gmailWrites.length, 1);
        const gmail = gmailWrites[0];
        assert.deepEqual([gmail.roundId, gmail.jobId, gmail.profileId, gmail.fingerprint, gmail.contactBasis, gmail.language, gmail.reviewed, gmail.body],
            [round, job, 'builtin', draft.fingerprint, draft.contactBasis, 'en', true, draft.body + '\nEdited.']);
        await q('gmail-receipt').waitFor({state: 'visible'});
        assert.equal(await unloadBlocked(), false);

        locked = true;
        await page.reload();
        assert.equal(await q('subject').evaluate(el => el.readOnly), true);
        assert.equal(await q('gmail-create').isVisible(), false);
        pendingState = 'queued';
        await page.goto(origin + base);
        pollFails = true;
        await nextPoll();
        assert.equal(await refresh.isVisible(), true, 'Manual refresh stays available after a failed poll');
        pollFails = false;
        unavailable = true;
        await page.goto(origin + base);
        assert.equal(await form.count(), 0);
        assert.equal(await page.getByText('Fixture basis unavailable.').isVisible(), true);
        assert.equal(await jobs.isVisible(), true);
        unavailable = false;
        await page.goto(origin + base + '?missingContact=1');
        assert.equal(await form.count(), 0);
        assert.equal(await page.locator('#email-queue a[href="/findings/' + finding + '#kontakte"]').isVisible(), true);
        assert.deepEqual(unexpected, []);
        assert.deepEqual(errors, []);
        console.log('Email queue UI passed: DE/EN, responsive layout, isolated status polling, explicit queue/Gmail requests, draft restore, stale basis and Gmail locks.');
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
