// Render the real PHP view with redacted fixtures. Native forms post to a loopback fixture only.
'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const http = require('node:http');
const path = require('node:path');
const {execFileSync} = require('node:child_process');
const {chromium} = require('../../playwright-worker/node_modules/playwright');

const root = path.resolve(__dirname, '../..');
const exact = 'lab/Kimi-K3';
const sibling = 'lab/Kimi-K3.1';
const fixtureKey = 'synthetic-key-for-ui-test';
const reviewerPrompt = 'Use short paragraphs. </textarea><script>window.promptLeak=true</script>';
const blank = () => ({models: [], rates: {}, preferred: {}, prompt: {}, hasKey: false, generation: '1234567890abcdef', assignmentRevision: 'assignment-fixture-revision'});
const connections = {
    synthetic: {
        ...blank(), hasKey: true, models: [exact, sibling, ...Array.from({length: 10}, (_, i) => 'fixture/other-' + i)],
        preferred: {writer: sibling, reviewer: exact}, prompt: {writer: 'Draft a short opening.', reviewer: reviewerPrompt},
        rates: {[exact]: {input: 1500, cached: 125, output: 3245, source: 'Fixture tariff', checked: '2026-11-24'}},
    },
    codex: blank(),
};
const php = String.raw`
require 'vendor/autoload.php';
extract(json_decode(stream_get_contents(STDIN), true, 32, JSON_THROW_ON_ERROR));
$request = Symfony\Component\HttpFoundation\Request::create($uri);
$forRole = $request->query->getString('forRole');
$presets = App\Service\AiConnectionStore::availablePresets($connections);
$preset = $presets[$provider] ?? null;
$token = 'setup-fixture-csrf';
$languageReturnPath = $uri;
$translator = new App\Service\UiTranslator($locale);
$t = static fn ($s, $params=[]) => $translator->trans($s, $params);
require 'templates/studio/ai-setup.php';`;
let locale = 'en', budgetEditable = true, rejectNextAssignment = false;
const posts = [], external = [], errors = [];

function render(url, provider, assignmentValues = {}) {
    const step = !connections[provider] || provider === 'hunter' ? 'connect' : url.searchParams.get('step') || 'connect';
    const fixture = {
        uri: url.pathname + url.search, locale, connections, provider, step, budgetEditable, budgetUsd: '3.125000',
        assignmentValues, error: Object.keys(assignmentValues).length ? 'Fixture budget error.' : null,
        message: url.searchParams.has('saved') ? 'Saved in fixture.' : null,
    };
    return execFileSync('php', ['-r', php], {cwd: root, input: JSON.stringify(fixture), encoding: 'utf8'});
}

async function serve(request, response) {
    const url = new URL(request.url, 'http://127.0.0.1');
    if (/^\/(css|js)\/[\w.-]+$/.test(url.pathname)) {
        response.writeHead(200, {'Content-Type': url.pathname.endsWith('.js') ? 'text/javascript' : 'text/css'});
        return response.end(await fs.promises.readFile(path.join(root, 'public', url.pathname)));
    }
    if (url.pathname === '/ai/models') {
        response.writeHead(200, {'Content-Type': 'text/html; charset=UTF-8'});
        return response.end('Models &amp; routes');
    }
    const match = url.pathname.match(/^\/ai\/connections\/([a-z]+)$/);
    if (!match) { response.writeHead(404); return response.end(); }
    const provider = match[1];
    if (request.method === 'POST') {
        const chunks = [];
        for await (const chunk of request) chunks.push(chunk);
        const form = await new Response(Buffer.concat(chunks), {headers: {'Content-Type': request.headers['content-type']}}).formData();
        const values = Object.fromEntries(form);
        const fields = {...values, provider, roles: form.getAll('roles[]')};
        if (values.catalog) fields.fileText = await values.catalog.text();
        posts.push(fields);
        let location;
        if (fields.action === 'connect') {
            connections[provider] ||= {...blank(), endpoint: fields.endpoint || '', hasKey: Boolean(fields.key)};
            location = url.pathname + '?step=' + (provider === 'hunter' ? 'connect' : 'models') + '&saved=connected';
        } else if (fields.action === 'disconnect') {
            delete connections[provider];
            location = '/ai/models?saved=removed#providers';
        } else if (fields.action === 'import' || fields.action === 'fetch') {
            if (!connections[provider].models.length) connections[provider].models = [exact, sibling];
            location = url.pathname + '?step=assign&saved=imported';
        } else {
            assert.equal(fields.action, 'assign');
            if (rejectNextAssignment) {
                rejectNextAssignment = false;
                response.writeHead(422, {'Content-Type': 'text/html; charset=UTF-8'});
                return response.end(render(url, provider, fields));
            }
            location = url.pathname + '?' + new URLSearchParams({step: 'assign', saved: 'assigned', model: fields.model, role: fields.roles.length > 1 ? 'both' : fields.roles[0]});
        }
        response.writeHead(303, {Location: location});
        return response.end();
    }
    response.writeHead(200, {'Content-Type': 'text/html; charset=UTF-8'});
    response.end(render(url, provider));
}

async function main() {
    const server = http.createServer((req, res) => serve(req, res).catch(err => {
        errors.push(err.message);
        res.writeHead(500); res.end();
    }));
    let browser;
    try {
        await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
        const origin = 'http://127.0.0.1:' + server.address().port;
        const executablePath = process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE || (fs.existsSync('/usr/bin/chromium') ? '/usr/bin/chromium' : undefined);
        browser = await chromium.launch({headless: true, executablePath});
        const makePage = async (js = true) => {
            const context = await browser.newContext({javaScriptEnabled: js});
            await context.route('**/*', route => {
                if (new URL(route.request().url()).origin === origin) return route.continue();
                external.push(route.request().url()); return route.abort();
            });
            const page = await context.newPage();
            page.on('pageerror', err => errors.push(err.message));
            return page;
        };
        const page = await makePage();
        const go = (p, suffix) => p.goto(origin + '/ai/connections' + suffix);
        const form = (p, action) => p.locator('form').filter({has: p.locator('input[name="action"][value="' + action + '"]')});
        const submit = async (p, f) => {
            const result = p.waitForResponse(response => response.request().method() === 'POST');
            await f.locator('button[type="submit"]').click();
            const response = await result;
            await p.waitForLoadState();
            return response.status();
        };
        const edit = (provider, model, role) => '/' + provider + '?' + new URLSearchParams({step: 'assign', model, role});
        for (locale of ['de', 'en']) {
            for (const width of [320, 768, 1440]) {
                await page.setViewportSize({width, height: 900});
                for (const view of ['/custom', '/codex?step=models', '/synthetic?step=assign', edit('synthetic', exact, 'reviewer')]) {
                    await go(page, view);
                    assert.equal(await page.locator('html').getAttribute('lang'), locale);
                    assert.equal(await page.locator('[data-workspace-tabs] [aria-current="page"]').getAttribute('href'), '/ai/models');
                    assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
                    assert.ok(await page.locator('main, .ai-card').evaluateAll(nodes => nodes.every(el => el.scrollWidth <= el.clientWidth + 1)), locale + '/' + width + '/' + view);
                }
            }
        }
        assert.equal(posts.length, 0, 'Passive navigation performs no action');
        assert.equal(await page.locator('[name=prompt]').inputValue(), reviewerPrompt);
        assert.equal(await page.evaluate(() => window.promptLeak), undefined);
        assert.deepEqual(await page.locator('[name$=Rate]').evaluateAll(nodes => nodes.map(el => el.value)), ['1.500', '3.245', '0.125']);
        assert.equal(await page.locator('[name=priceSource]').inputValue(), 'Fixture tariff');
        console.log('PASS DE/EN layout, active navigation, saved model-specific prices and escaped role instructions.');

        await go(page, '/synthetic?step=connect');
        const referral = page.getByRole('link', {name: /affiliate link/i});
        assert.equal(await referral.getAttribute('href'), 'https://synthetic.new/?referral=TteV9RBa');
        assert.equal(await referral.getAttribute('rel'), 'sponsored noopener noreferrer');
        assert.equal(await referral.getAttribute('referrerpolicy'), 'no-referrer');
        await go(page, '/custom?step=connect');
        await page.locator('[name=endpoint]').fill('https://api.example.invalid/v1');
        await page.locator('[name=key]').fill(fixtureKey);
        assert.equal(await submit(page, form(page, 'connect')), 303);
        assert.equal(posts.at(-1).endpoint, 'https://api.example.invalid/v1');
        assert.equal(posts.at(-1).generation, undefined);
        assert.equal(posts.at(-1).key, fixtureKey);
        await go(page, '/custom?step=connect');
        assert.ok(await page.locator('[name=endpoint]').evaluate(el => el.readOnly));
        assert.equal(await page.locator('[name=key]').inputValue(), '');
        assert.equal(await page.locator('[name=key]').evaluate(el => el.required), false);
        assert.ok(!(await page.content()).includes(fixtureKey));
        const remove = form(page, 'disconnect');
        await page.getByText('Remove connection', {exact: true}).click();
        assert.equal(await remove.evaluate(f => f.checkValidity()), false);
        await remove.locator('[name=confirm]').check();
        assert.equal(await submit(page, remove), 303);
        assert.equal(posts.at(-1).confirm, '1');
        assert.equal(posts.at(-1).generation, '1234567890abcdef');
        console.log('PASS custom HTTPS setup, immutable saved destination, key replacement, explicit disconnect and labeled optional referral.');

        await go(page, '/stepfun?forRole=writer&step=connect');
        const connectPlan = form(page, 'connect');
        const confirmPlan = connectPlan.locator('[name=confirmSubscription]');
        await connectPlan.locator('[name=key]').fill(fixtureKey);
        assert.equal(await connectPlan.evaluate(form => form.checkValidity()), true);
        await connectPlan.locator('[name=modelIds]').fill('step-5-preview');
        assert.equal(await connectPlan.evaluate(form => form.checkValidity()), false);
        await confirmPlan.check();
        assert.equal(await submit(page, connectPlan), 303);
        assert.equal(posts.at(-1).confirmSubscription, '1');
        console.log('PASS first connection prompts for subscription confirmation when model IDs are assigned directly.');

        await go(page, '/synthetic?step=models');
        assert.equal(await submit(page, form(page, 'fetch')), 303);
        await page.getByRole('searchbox').fill('KIMI-K3');
        assert.deepEqual(await page.locator('#ai-model option:enabled').evaluateAll(options => options.map(o => o.value)), [exact, sibling]);
        await page.locator('#ai-model').selectOption(exact);
        await page.getByRole('searchbox').fill('unmatched');
        assert.equal(await page.locator('#ai-model').inputValue(), '');
        await page.getByRole('searchbox').fill('Kimi-K3');
        await page.locator('#ai-model').selectOption(sibling);
        await page.locator('#ai-role').selectOption('both');
        await page.getByRole('button', {name: 'Continue to assignment'}).click();
        assert.deepEqual(await page.locator('[name="roles[]"]').evaluateAll(inputs => inputs.map(input => input.value)), ['writer','reviewer']);
        assert.equal(await page.locator('[name=prompt]').count(), 0, 'Different existing prompts must survive a joint assignment');
        assert.equal(await page.locator('[name=inputRate]').inputValue(), '');
        await page.locator('[name=inputRate]').fill('0');
        assert.equal(await page.locator('[name=inputRate]').evaluate(el => el.checkValidity()), false);
        await page.locator('[name=inputRate]').fill('1.007');
        await page.locator('[name=outputRate]').fill('4.012');
        await page.locator('[name=priceSource]').fill('Fixture B');
        const confirmDefault = page.locator('[name=confirmGlobalDefault]');
        await confirmDefault.check();
        assert.equal(await submit(page, form(page, 'assign')), 303);
        assert.equal(posts.at(-1).model, sibling);
        assert.equal(posts.at(-1).prompt, undefined);
        assert.equal(posts.at(-1).cachedRate, '');
        assert.deepEqual(posts.at(-1).roles, ['writer','reviewer']);
        assert.equal(posts.at(-1).budget, '3.125000');
        assert.equal(posts.at(-1).confirmGlobalDefault, '1');
        await page.getByRole('link', {name: 'Set a shared system prompt'}).click();
        await page.locator('[name=prompt]').fill('Shared fixture instructions.');
        await page.locator('[name=inputRate]').fill('1.007');
        await page.locator('[name=outputRate]').fill('4.012');
        await page.locator('[name=priceSource]').fill('Retry fixture');
        await confirmDefault.check();
        rejectNextAssignment = true;
        assert.equal(await submit(page, form(page, 'assign')), 422);
        assert.equal(await page.getByRole('alert').innerText(), 'Fixture budget error.');
        assert.equal(await page.locator('[name=prompt]').inputValue(), 'Shared fixture instructions.');
        assert.equal(await page.locator('[name=inputRate]').inputValue(), '1.007');
        assert.equal(await page.locator('[name=priceSource]').inputValue(), 'Retry fixture');
        await page.locator('[name=budget]').fill('5.000001');
        await confirmDefault.check();
        assert.equal(await submit(page, form(page, 'assign')), 303);
        assert.equal(posts.at(-1).prompt, 'Shared fixture instructions.');
        budgetEditable = false;
        await go(page, edit('synthetic', exact, 'reviewer'));
        assert.equal(await page.locator('#ai-budget').evaluate(el => el.readOnly), true);
        assert.equal(await page.locator('[name=budget]').count(), 0);
        await confirmDefault.check();
        assert.equal(await submit(page, form(page, 'assign')), 303);
        assert.equal(posts.at(-1).budget, undefined);
        console.log('PASS provider fetch, exact-ID search, joint assignment, retained validation errors and operator-managed budget.');

        const native = await makePage(false);
        await go(native, '/claude?step=connect');
        assert.equal(await native.locator('[name=key], [name=endpoint]').count(), 0);
        assert.equal(await submit(native, form(native, 'connect')), 303);
        assert.equal(await form(native, 'fetch').count(), 0);
        await native.locator('[name=models]').fill(exact + '\n' + sibling);
        assert.equal(await submit(native, native.locator('form').filter({has: native.locator('[name=models]')})), 303);
        assert.equal(posts.at(-1).models, exact + '\r\n' + sibling);
        await native.locator('#ai-model').selectOption(exact);
        await native.locator('#ai-role').selectOption('reviewer');
        await native.getByRole('button', {name: 'Continue to assignment'}).click();
        assert.equal(await native.locator('[name$=Rate], [name=budget], [name=priceSource]').count(), 0);
        assert.equal(await submit(native, form(native, 'assign')), 303);
        assert.deepEqual(posts.at(-1).roles, ['reviewer']);
        await go(native, '/codex?step=models');
        const file = JSON.stringify({models: [{slug: exact}]});
        await native.locator('[name=catalog]').setInputFiles({name: 'models_cache.json', mimeType: 'application/json', buffer: Buffer.from(file)});
        assert.equal(await submit(native, native.locator('form[enctype="multipart/form-data"]')), 303);
        assert.equal(posts.at(-1).fileText, file);
        assert.equal(posts.at(-1).models, undefined);
        await go(native, '/synthetic?step=assign');
        assert.equal(await native.locator('#ai-model-search').isVisible(), false);
        assert.ok(await native.locator('#ai-model option:enabled').count() >= 8);
        for (const provider of ['openai','hunter']) {
            await go(native, '/' + provider + '?step=connect');
            await native.locator('[name=key]').fill(fixtureKey);
            assert.equal(await submit(native, form(native, 'connect')), 303);
            const destination = provider === 'openai' ? '/settings/ai' : '/findings';
            assert.ok(await native.locator('main .ai-text-link[href="' + destination + '"]').isVisible());
        }
        assert.ok(posts.every(post => post._token === 'setup-fixture-csrf'));
        assert.ok(posts.filter(post => post.action !== 'connect').every(post => post.generation === '1234567890abcdef'));
        assert.ok(posts.every(post => post.assignmentRevision === (post.action === 'assign' ? 'assignment-fixture-revision' : undefined)));
        assert.deepEqual(errors, []);
        assert.deepEqual(external, []);
        console.log('PASS native no-JS CLI, text and file import, OpenAI mail shortcut and Hunter case shortcut without provider traffic.');
    } finally {
        await browser?.close();
        await new Promise(resolve => server.close(resolve));
    }
}
main().catch(error => { console.error(error); process.exitCode = 1; });
