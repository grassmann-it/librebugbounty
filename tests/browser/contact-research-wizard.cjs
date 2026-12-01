// Server-rendered contact research, using reserved fixture hostnames and no provider access.
'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const {execFileSync} = require('node:child_process');
const {chromium} = require('../../playwright-worker/node_modules/playwright');
const root = path.resolve(__dirname, '../..');
const php = String.raw`
require 'vendor/autoload.php';
[, $locale, $url, $pendingFlag] = $argv;
$request = Symfony\Component\HttpFoundation\Request::create($url);
$tr = fn($de,$en) => $locale==='de' ? $de : $en;
$escape = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$t = fn($k,$params=[]) => (new App\Service\UiTranslator($locale))->trans($k,$params);
$hostname='offizielle-ansprechpartner.example.invalid';
$findingPath='/findings/00000000-0000-4000-8000-000000000001';
$path=$findingPath.'/contact-research'; $binding='fixture'; $token='local'; $error=$blocked=null;
$state=['available'=>true,'selected'=>null,'revision'=>'none']; $draftSnapshot=null; $draftChoices=$styleChoices=[];
$source=$request->query->get('source','security_txt'); $next=$request->query->get('next','none');
$options=['hunter'=>['configured'=>true,'available'=>true],'ai_web'=>['configured'=>true,'available'=>true,'model'=>'test-model','max_tool_calls'=>1,'max_output_tokens'=>900,'revision'=>'sample']];
$sourceLabels=['security_txt'=>'security.txt','ai_web'=>'OpenAI Web Search','hunter'=>'Hunter.io'];
$jobs=$pending=$pendingFlag==='1'?[['provider'=>'ai_web','state'=>'running','error'=>null]]:[];
$history=[]; $hasHunter=true; $filtering=false;
$filter=array_fill_keys(['query','from','kind','verification','origin'],'');
$candidates=[['index'=>1,'attempt_id'=>'sample','provider'=>'hunter','source'=>'','contact'=>['channel'=>'email','value'=>'operator@'.$hostname,'hunter'=>[
'type'=>'personal','position'=>'Support','person'=>'Example Contact','verification'=>'valid','provenance'=>'found','sources'=>[['url'=>'https://'.$hostname.'/imprint']]]]]];
$total=count($candidates); $refresh=$path.'?'.http_build_query(['source'=>$source,'next'=>$next]); $languageReturnPath=$url;
require 'templates/studio/contact-research-wizard'.($request->query->get('view')==='results'?'-results':'').'.php';`;
(async () => {
    const executablePath = process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE || (fs.existsSync('/usr/bin/chromium') ? '/usr/bin/chromium' : undefined);
    const browser = await chromium.launch({headless:true, executablePath, args:['--no-sandbox']});
    try {
        for (const js of [true, false]) {
            const page = await browser.newPage({javaScriptEnabled:js});
            let locale = 'de', pending = false;
            const errors = [], posted = [];
            page.on('pageerror', error => errors.push(error.message));
            await page.route('**/*', route => {
                const url = new URL(route.request().url());
                assert.equal(url.host, 'fixture.invalid');
                if (route.request().method() === 'POST') {
                    posted.push(new URLSearchParams(route.request().postData()));
                    return route.fulfill({status:204});
                }
                if (url.pathname.endsWith('/contact-research')) {
                    const body = execFileSync('php', ['-r',php,locale,url.href,pending ? '1' : '0'], {cwd:root,encoding:'utf8'});
                    return route.fulfill({contentType:'text/html; charset=utf-8',body});
                }
                if (/^\/(css|js)\/[\w.-]+$/.test(url.pathname)) return route.fulfill({path:path.join(root,'public',url.pathname)});
                return route.fulfill({status:204});
            });
            const base = 'http://fixture.invalid/findings/00000000-0000-4000-8000-000000000001/contact-research';
            for (locale of ['de','en']) {
                for (const width of [320, 768, 1440]) {
                    await page.setViewportSize({width,height:860});
                    await page.goto(base);
                    const sources = page.locator('.research-sources a');
                    assert.equal(await sources.count(),3);
                    await sources.nth(2).click();
                    assert.equal(await page.locator('[name="consent_hunter"]').count(),1);
                    assert.match(await page.locator('.research-facts').textContent(),/limit=10&offset=0/);
                    assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
                    assert.ok(await page.locator('.research-section').evaluateAll(es=>es.every(e=>e.scrollWidth <= e.clientWidth+1)));
                    await page.locator('[name="consent_hunter"]').check();
                    assert.ok(await page.locator('[data-lookup-form]').evaluate(form=>form.checkValidity()));
                    await page.locator('.research-filters summary').click();
                    await page.locator('[name="query"]').fill('Support');
                    await page.locator('[name="kind"]').selectOption('personal');
                    await page.locator('[name="candidate"]').check();
                    assert.equal(await page.locator('.research-evidence a').getAttribute('href'),'https://offizielle-ansprechpartner.example.invalid/imprint');
                    await sources.first().click();
                    await page.locator('.research-segment a').nth(1).click();
                    assert.equal(await page.locator('[name="fallback"]').inputValue(),'ai_web');
                    assert.equal(await page.locator('[name="consent_ai_web"]').count(),1);
                }
            }
            await page.locator('[name="consent_ai_web"]').check();
            await page.locator('[data-lookup-form] button').click();
            assert.equal(posted.at(-1).get('web_revision'),'sample');
            assert.equal(posted.at(-1).get('consent_ai_web'),'1');
            await page.locator('[name="candidate"]').check();
            await page.locator('[name="action"][value="select"]').click();
            assert.equal(posted.at(-1).get('candidate'),'sample/1');
            if (js) {
                await page.clock.install();
                pending = true;
                await page.goto(base);
                assert.equal(await page.locator('[data-research-results]').getAttribute('data-pending'),'1');
                pending = false;
                const refreshed = page.waitForResponse(resp => resp.url().includes('view=results'));
                await page.clock.fastForward(6000);
                await refreshed;
                await page.waitForSelector('[data-research-results][data-pending="0"]');
                assert.ok(await page.locator('[data-lookup-form] button').isEnabled());
            }
            assert.deepEqual(errors,[]);
            await page.close();
        }
        console.log('Contact research wizard verified in German and English, with and without JavaScript at 320, 768 and 1440 px.');
    } finally { await browser.close(); }
})().catch(error=>{ console.error(error); process.exitCode=1; });
