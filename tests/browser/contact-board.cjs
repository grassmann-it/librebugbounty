// Exercise the real PHP board and its batch form against local fixtures.
'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const {execFileSync} = require('node:child_process');
const {chromium} = require('../../playwright-worker/node_modules/playwright');
const root = path.resolve(__dirname, '../..');

function render(locale, partial, rules) {
    const php = String.raw`
require 'vendor/autoload.php';
[, $locale, $partial, $rules] = $argv;
$tr = fn($de, $en) => $locale === 'de' ? $de : $en;
$t = fn($key, $params=[]) => (new App\Service\UiTranslator($locale))->trans($key,$params);
$escape = fn($value) => htmlspecialchars((string)$value, ENT_QUOTES|ENT_SUBSTITUTE, 'UTF-8');
$showBoard=true; $available=true; $hunterConfigured=true; $error=null; $token='test-csrf';
$webSettings=['revision'=>'web-config-fixture','model'=>'fixture-web-model','max_tool_calls'=>1];
$rulesEnabled=$rules==='1'; $rulesRevision='rule-revision';
$page=2; $languageReturnPath='/ai/contact-queue?page=2'; $activeJobs=[];
$writers=['catalog'=>'catalog-test','default'=>'local','defaultProfile'=>['status'=>'ready','label'=>'Local','live'=>false],
    'options'=>[['id'=>'local','label'=>'Local','live'=>false,'estimate'=>0],['id'=>'cloud','label'=>'Hosted Writer','live'=>true,'estimate'=>730]]];
$view=['next'=>true,'rows'=>[]];
foreach (['ready','research','contact','writing','review','closed'] as $i=>$phase) {
    $id='00000000-0000-4000-8000-'.str_pad((string)($i+1),12,'0',STR_PAD_LEFT);
    $host=($i===0?str_repeat('long-domain-label-',3):$phase).'.example.invalid';
    $view['rows'][]=['finding_id'=>$id,'hostname'=>$host,'phase'=>$phase,'batch_eligible'=>$i<3,'provider'=>'security_txt',
        'channel'=>$i===2?'email':null,'destination'=>$i===2?'contact@example.invalid':null,'suggestions'=>[],
        'research_state'=>$i===1?'completed':null,'research_result'=>$i===1?'not_found':null,
        'binding'=>'binding-'.$i,'revision'=>'revision-'.$i,'snapshot'=>'snapshot-'.$i,
        'can_draft'=>true,'can_research'=>$i<2,'can_hunter_direct'=>$i===1,
        'text_state'=>$i===4?'done':($i===3?'running':null),'model'=>$i===3?'Local':null,'gmail_state'=>$i===5?'verified':null,
        'open_draft'=>$i===4, 'draft_href'=>$i===4?'/findings/'.$id.'/prepare-email?round=round&job=job':null];
}
require 'templates/studio/'.($partial==='1'?'contact-board':'contact-worklist').'.php';`;
    return execFileSync('php', ['-r', php, locale, partial ? '1' : '0', rules ? '1' : '0'], {cwd: root, encoding: 'utf8'});
}

(async () => {
    const executablePath = process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE || (fs.existsSync('/usr/bin/chromium') ? '/usr/bin/chromium' : undefined);
    const browser = await chromium.launch({headless: true, executablePath, args: ['--no-sandbox']});
    try {
        const page = await browser.newPage();
        let locale = 'de', rules = true, refreshes = 0;
        const posts = [], pageErrors = [];
        page.on('pageerror', error => pageErrors.push(error.message));
        await page.clock.install();
        await page.route('**/*', async route => {
            const url = new URL(route.request().url());
            assert.equal(url.hostname, 'fixture.invalid');
            if (route.request().method() === 'POST') {
                posts.push(new URLSearchParams(route.request().postData()));
                return route.fulfill({status: 204, body: ''});
            }
            if (url.pathname === '/ai/contact-queue') {
                const partial = url.searchParams.get('view') === 'board-items';
                if (partial) refreshes++;
                return route.fulfill({contentType: 'text/html', body: render(locale, partial, rules)});
            }
            if (/^\/(css|js)\/[\w.-]+$/.test(url.pathname)) return route.fulfill({path: path.join(root, 'public', url.pathname)});
            return route.fulfill({status: 204, body: ''});
        });
        const load = () => page.goto('http://fixture.invalid/ai/contact-queue?page=2');
        const board = page.locator('[data-contact-board]');
        const lanes = board.locator('[data-phase]');
        const action = board.locator('[name="action"]');
        const mode = board.locator('[name="mode"]');
        const cards = board.locator('[name="ids[]"]');
        const all = board.locator('[data-select-page]');
        const selected = board.locator('[data-selected-cases] li');
        const start = board.locator('[data-start-batch]');
        const hunter = board.locator('[name="hunter_consent"]');
        const live = board.locator('[name="live"]');

        for (locale of ['de','en']) {
            for (const width of [320, 768, 1440]) {
                await page.setViewportSize({width, height: 900});
                await load();
                assert.equal(await lanes.count(), 6);
                assert.deepEqual(await lanes.locator('.contact-lane-heading span').allTextContents(), Array(6).fill('1'));
                assert.equal(await board.locator('[data-phase="review"] .ai-text-link').getAttribute('href'), '/findings/00000000-0000-4000-8000-000000000005/prepare-email?round=round&job=job');
                assert.match(await board.locator('.contact-card-host').first().getAttribute('href'), /view=list&page=2#case-/);
                assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
                assert.equal(await cards.first().isVisible(), false);
            }
        }

        await action.selectOption('batch_research');
        assert.equal(await cards.locator('visible=true').count(), 2);
        await mode.selectOption('fallback');
        await all.check();
        assert.equal(await selected.count(), 2);
        assert.equal(await start.isEnabled(), false);
        await hunter.check();
        assert.equal(await start.isEnabled(), true);
        await mode.selectOption('hunter');
        assert.equal(await selected.count(), 1);
        assert.match(await selected.innerText(), /research\.example\.invalid/);
        assert.equal(await hunter.isChecked(), false);
        assert.equal(await start.isEnabled(), false);
        await hunter.check();
        const reviewedId = await cards.nth(1).getAttribute('value');
        assert.equal(posts.length, 0);
        await Promise.all([page.waitForRequest(r => r.method() === 'POST'), start.click()]);
        const posted = posts[0];
        assert.equal(posted.get('action'), 'batch_research');
        assert.equal(posted.get('hunter_consent'), '1');
        assert.equal(posted.get('_token'), 'test-csrf');
        assert.equal(posted.get('mode'), 'hunter');
        assert.deepEqual(posted.getAll('ids[]'), [reviewedId]);
        assert.equal(posted.get('cases[' + reviewedId + '][hostname]'), 'research.example.invalid');
        assert.equal([...posted.keys()].filter(key => key.startsWith('cases[')).length, 4);
        assert.equal(posted.has('live') || posted.has('profile') || posted.has('rules_revision'), false);

        await action.selectOption('batch_drafts');
        assert.equal(await selected.count(), 0);
        await all.check();
        assert.equal(await selected.count(), 3);
        assert.match(await selected.last().innerText(), /contact@example\.invalid/);
        assert.match(await selected.first().innerText(), /without an email recipient/);
        const writer = board.locator('[name="profile"]');
        await writer.selectOption('cloud');
        assert.equal(await board.locator('[data-total-cost]').innerText(), '0.002190 USD');
        assert.equal(await start.isEnabled(), false);
        await live.check();
        await board.locator('[name="language"]').selectOption('de');
        assert.equal(await live.isChecked(), false);
        await live.check();
        await cards.first().uncheck();
        assert.equal(await live.isChecked(), false);
        assert.equal(await board.locator('[data-total-cost]').innerText(), '0.001460 USD');
        await live.check();
        await page.locator('.ai-heading a').focus();
        await Promise.all([
            page.waitForResponse(response => new URL(response.url()).searchParams.get('view') === 'board-items'),
            page.clock.fastForward(7000),
        ]);
        assert.ok(refreshes > 0);
        assert.equal(await selected.count(), 2);
        assert.equal(await live.isChecked(), true);
        assert.ok(await board.evaluate(el => el.hasAttribute('data-edited')));
        await writer.selectOption('local');
        assert.equal(await start.isEnabled(), true);
        assert.equal(await live.isVisible(), false);
        await action.selectOption('batch_prepare');
        assert.ok(await mode.locator('option[value="hunter"]').evaluate(option => option.disabled && option.hidden));
        await all.check();
        await mode.selectOption('fallback');
        await writer.selectOption('cloud');
        assert.equal(await selected.count(), 3);
        assert.match(await selected.last().innerText(), /No new contact lookup/);
        await hunter.check();
        assert.equal(await start.isEnabled(), false);
        await live.check();
        assert.equal(await start.isEnabled(), true);
        assert.equal(await board.locator('[data-total-cost]').innerText(), '0.002190 USD');
        await Promise.all([page.waitForRequest(r => r.method() === 'POST'), start.click()]);
        assert.equal(posts[1].get('action'), 'batch_prepare');
        assert.equal(posts[1].get('mode'), 'fallback');
        assert.equal(posts[1].get('profile'), 'cloud');
        assert.equal(posts[1].get('live'), '1');
        assert.equal(posts[1].get('hunter_consent'), '1');
        await action.selectOption('batch_rules');
        await all.check();
        assert.equal(await selected.count(), 3);
        assert.ok(await board.locator('[data-rules-note]').isVisible());
        await Promise.all([page.waitForRequest(r => r.method() === 'POST'), start.click()]);
        assert.equal(posts[2].get('rules_revision'), 'rule-revision');
        assert.equal(posts[2].get('action'), 'batch_rules');
        assert.equal(posts[2].has('live') || posts[2].has('hunter_consent') || posts[2].has('profile'), false);
        await action.selectOption('batch_research');
        await mode.selectOption('web_fallback');
        await all.check();
        const web = board.locator('input[name=web_consent]');
        assert.match(await board.locator('[data-approval=web]').innerText(), /fixture-web-model/);
        assert.match(await board.locator('[data-web-search-total]').innerText(), /2/);
        assert.equal(await hunter.isVisible(), false);
        assert.equal(await start.isEnabled(), false);
        await web.check();
        await cards.first().uncheck();
        assert.equal(await web.isChecked(), false);
        assert.match(await board.locator('[data-web-search-total]').innerText(), /1/);
        await web.check();
        await Promise.all([page.waitForRequest(r => r.method() === 'POST'), start.click()]);
        assert.equal(posts[3].getAll('ids[]').length, 1);
        assert.equal(posts[3].get('web_revision'), 'web-config-fixture');
        assert.equal(posts[3].get('web_consent'), '1');
        assert.equal(posts[3].has('hunter_consent') || posts[3].has('live'), false);
        await action.selectOption('batch_prepare');
        assert.equal(await mode.inputValue(), 'security');
        assert.equal(await mode.locator('option[value="web_fallback"]').evaluate(option => option.disabled), true);
        assert.deepEqual(pageErrors, []);
        rules = false;
        await load();
        assert.equal(await action.locator('option[value="batch_rules"]').count(), 0);
        assert.equal(await board.getByText('Create workflow rule', {exact: false}).count(), 1);
        const plain = await browser.newPage({javaScriptEnabled:false});
        let plainPost;
        await plain.route('**/*', route => {
            const req = route.request(), url = new URL(req.url());
            assert.equal(url.hostname, 'fixture.invalid');
            if (req.method() === 'POST') {
                plainPost = new URLSearchParams(req.postData());
                return route.fulfill({status:204});
            }
            if (url.pathname === '/ai/contact-queue') return route.fulfill({contentType:'text/html', body:render('de', false, false)});
            return route.fulfill({status:204});
        });
        await plain.goto('https://fixture.invalid/ai/contact-queue');
        const plainForm = plain.locator('form').filter({has:plain.locator('input[name=mode][value=web_fallback]')});
        const plainIds = plainForm.locator('input[name="ids[]"]');
        assert.equal(await plainIds.count(), 2);
        await plainIds.first().check();
        await plainForm.locator('[name=web_consent]').check();
        assert.match(await plainForm.innerText(), /fixture-web-model/);
        await Promise.all([plain.waitForRequest(req => req.method() === 'POST'), plainForm.locator('button').click()]);
        assert.equal(plainPost.get('web_revision'), 'web-config-fixture');
        assert.equal(plainPost.getAll('ids[]').length, 1);
        assert.equal(plainPost.get('action'), 'batch_research');
        await plain.close();
        console.log('Contact board passed: responsive DE/EN lanes, case links, batch eligibility, confirmations, costs, rule revision and selected-case POST.');
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
