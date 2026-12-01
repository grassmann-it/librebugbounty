// Real PHP templates and refresh code with local fixture responses.
'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const {execFileSync} = require('node:child_process');
const {chromium} = require('../../playwright-worker/node_modules/playwright');
const root = path.resolve(__dirname, '../..');
const id = '00000000-0000-4000-8000-000000000001';
function render(locale, partial, state) {
    const php = String.raw`
require 'vendor/autoload.php';
[$script,$locale,$partial,$state,$id]=$argv;
$translator=new App\Service\UiTranslator($locale);
$t=fn($s,$params=[])=>$translator->trans($s,$params);
$tr=fn($de,$en)=>$locale==='de'?$de:$en;
$escape=fn($v)=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$available=true; $error=null; $token='fixture'; $page=1; $languageReturnPath='/ai/contact-queue';
$writers=['defaultProfile'=>['label'=>'Local Alpha','live'=>false,'status'=>'ready'],'catalog'=>'fixture','default'=>'alpha','options'=>[
    ['id'=>'alpha','label'=>'Local Alpha','live'=>false,'estimate'=>0],['id'=>'beta','label'=>'Cloud Beta','live'=>true,'estimate'=>111]]];
$hunterConfigured=true;
$view=['next'=>false,'rows'=>[['finding_id'=>$id,'hostname'=>'contact-queue.example.invalid','provider'=>'security_txt',
    'research_state'=>$state,'research_result'=>$state==='completed'?'found':null,'channel'=>null,'text_state'=>null,'text_kind'=>null,
    'round_id'=>null,'model'=>null,'gmail_state'=>null,'reusable_draft'=>false,'open_draft'=>false,'can_hunter_direct'=>false,'hunter_blocked'=>false,'destination'=>null,'revision'=>'none','attempt_id'=>'fixture',
    'binding'=>'fixture','snapshot'=>'fixture','can_research'=>true,'can_draft'=>true,
    'suggestions'=>$state==='completed'?[['channel'=>'email','value'=>'security@example.invalid'],['channel'=>'web','value'=>'https://example.invalid/contact']]:[]]]];
$activeJobs=$state==='running'?[['finding_id'=>$id,'hostname'=>'contact-queue.example.invalid','task'=>'security_txt','state'=>'running','round_id'=>null,'model'=>null]]:[];
require 'templates/studio/'.($partial==='1'?'contact-work-items':'contact-worklist').'.php';`;
    return execFileSync('php',['-r',php,locale,partial?'1':'0',state,id],{cwd:root,encoding:'utf8'});
}
(async () => {
    const executablePath = process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE || (fs.existsSync('/usr/bin/chromium') ? '/usr/bin/chromium' : undefined);
    const browser = await chromium.launch({headless:true, executablePath,args:['--no-sandbox']});
    try {
        const page = await browser.newPage();
        let locale='de', refreshes=0, posts=0;
        await page.clock.install();
        await page.route('**/*', async route => {
            const url = new URL(route.request().url());
            assert.equal(url.hostname,'fixture.invalid');
            if (route.request().method()==='POST') { posts++; return route.abort(); }
            if (url.pathname==='/ai/contact-queue') {
                const partial=url.searchParams.get('view')==='items';
                if (partial) refreshes++;
                return route.fulfill({contentType:'text/html',body:render(locale,partial,partial?'completed':'running')});
            }
            if (/^\/(css|js)\/[\w.-]+$/.test(url.pathname)) {
                return route.fulfill({path:path.join(root,'public',url.pathname)});
            }
            return route.fulfill({status:204,body:''});
        });
        for (locale of ['de','en']) {
            for (const width of [320,768,1440]) {
                await page.setViewportSize({width,height:900});
                await page.goto('http://fixture.invalid/ai/contact-queue');
                assert.equal(await page.locator('[data-workspace-tabs] [aria-current]').getAttribute('href'),'/ai/contact-queue');
                assert.match(await page.locator('.contact-worker-job').innerText(),/Läuft|Running/);
                assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));
            }
        }
        await page.locator('.contact-add-panel > summary').click();
        await page.locator('#contact-finding').fill(id);
        await page.clock.fastForward(7000);
        await page.getByText('Suggested contacts',{exact:true}).waitFor();
        assert.equal(await page.locator('#contact-finding').inputValue(),id);
        assert.equal(await page.locator('.contact-worker-job').count(),0);
        assert.ok(refreshes>=1);
        const handoff = page.locator('[data-handoff]');
        await handoff.locator('[name=contact_index]').selectOption('1');
        assert.equal(await handoff.locator('[value=draft]').isVisible(),false);
        await handoff.locator('[name=contact_index]').selectOption('0');
        await handoff.locator('[name=profile]').selectOption('beta');
        await handoff.locator('[name=live]').check();
        await page.locator('#contact-finding').focus();
        const previous = refreshes;
        await page.clock.fastForward(7000);
        await page.waitForFunction(() => !!document.querySelector('[data-handoff]'));
        assert.ok(refreshes>previous);
        assert.equal(await handoff.locator('[name=profile]').inputValue(),'beta');
        assert.equal(await handoff.locator('[name=live]').isChecked(),true);
        await handoff.locator('[name=profile]').selectOption('alpha');
        assert.equal(await handoff.locator('[name=live]').isChecked(),false);
        assert.equal(await handoff.locator('[name=live]').isVisible(),false);
        assert.equal(posts,0);
        console.log('Contact queue passed: desktop and mobile, DE/EN, read-only live refresh and retained input.');
    } finally { await browser.close(); }
})().catch(error=>{console.error(error);process.exitCode=1;});
