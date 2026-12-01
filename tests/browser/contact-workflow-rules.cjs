// Exercise the actual PHP view: the legacy action editor with two local fixture writer
// profiles, and the staged editor ($stagedRules) that production renders after the stage upgrade.
'use strict';
const assert = require('node:assert/strict');
const {execFileSync} = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');
const {chromium} = require('../../playwright-worker/node_modules/playwright');
const root = path.resolve(__dirname, '../..');
function render(locale, staged) {
    const code = String.raw`
require 'vendor/autoload.php';
$locale=$argv[1]; $stagedRules=$argv[2]==='1'; $cribrumOption=$stagedRules; $i18n=new App\Service\UiTranslator($locale);
$t=fn($key,$params=[])=>$i18n->trans($key,$params);
$tr=fn($de,$en)=>$locale==='de'?$de:$en;
$escape=fn($v)=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$available=$editor=true; $error=$notice=null; $rules=$recent=[];
$form=['id'=>'','revision'=>'','create_id'=>'fixture','name'=>'','profile'=>'local','component'=>'','tld'=>'','action'=>'stage','trigger'=>'manual','language'=>'de','priority'=>'100','enabled'=>'1'];
$components=[''=>'Alle','xss_confirmed'=>'XSS','sql_error_observation'=>'SQL'];$actions=['stage'=>'Board','draft'=>'Writer','prepare'=>'security.txt + Writer'];$triggers=['manual'=>'Manuell','auto'=>'Auto'];
$writers=['options'=>[['id'=>'local','label'=>'Fixture Sim','live'=>false,'estimate'=>0],['id'=>'cloud','label'=>'Fixture Cloud','live'=>true,'estimate'=>24500]],'catalog'=>'frozen'];
if($stagedRules){$form+=['target_stage'=>'1','gmail_mode'=>'batch','hunter_credits'=>'','web_microusd'=>'','cribrum_ai'=>''];$triggers['auto']=$t('stages.trigger_human');$triggers['machine']=$t('stages.trigger_machine');}
$token='fixture';$preview=['total'=>1,'hosts'=>['fixture.invalid']]; $budget=1000000;
require 'templates/studio/contact-workflow-rules.php';`;
    return execFileSync('php',['-d','error_reporting=E_ALL','-d','display_errors=stderr','-r',code,locale,staged?'1':'0'],{cwd:root,encoding:'utf8'});
}
(async () => {
    const executablePath = process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE || (fs.existsSync('/usr/bin/chromium')?'/usr/bin/chromium':undefined);
    const browser = await chromium.launch({headless:true,executablePath,args:['--no-sandbox']});
    try {
        const page = await browser.newPage();
        let language='de', staged=false, posted=0; const bodies=[], visited=[];
        await page.route('**/*', async route => {
            const url=new URL(route.request().url());
            assert.equal(url.hostname,'fixture.invalid');
            if(route.request().method()!=='GET'){posted++;bodies.push(route.request().postData()||'');return route.abort();}
            if(url.pathname!=='/rules'&&!/^\/(css|js)\//.test(url.pathname)&&route.request().resourceType()==='document'){visited.push(url.pathname);return route.fulfill({contentType:'text/html',body:'<!doctype html><title>visited</title>'});}
            if(url.pathname==='/rules')return route.fulfill({contentType:'text/html',body:render(language,staged)});
            if(/^\/(css|js)\/[\w.-]+$/.test(url.pathname))return route.fulfill({path:path.join(root,'public',url.pathname)});
            return route.fulfill({status:204,body:''});
        });
        for (language of ['de','en']) {
            for (const width of [320,768,1440]) {
                await page.setViewportSize({width,height:850});
                await page.goto('http://fixture.invalid/rules');
                assert.equal(await page.locator('h1').textContent(),language==='de'?'Ablaufregeln':'Workflow rules');
                assert.equal(await page.locator('[data-rule-writer]').isVisible(),false);
                await page.locator('[name=action]').selectOption(width===768?'prepare':'draft');
                assert.equal(await page.locator('[name=profile]').isVisible(),true);
                assert.equal(await page.locator('[name=live]').isVisible(),false);
                await page.locator('[name=profile]').selectOption('cloud');
                const live=page.locator('[name=live]');
                assert.ok(await live.isVisible());
                assert.ok(await live.evaluate(el=>el.required));
                await live.check();
                await page.locator('[name=trigger]').selectOption('auto');
                assert.equal(await live.isChecked(),false);
                assert.equal(await page.locator('[data-rule-preview]').isVisible(),false);
                assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));
            }
        }
        assert.equal(posted,0);
        // Enter in a text field submits exactly like "Save rule"; the preview stays its own button.
        await page.goto('http://fixture.invalid/rules');
        await page.locator('[name=tld]').fill('.de');
        await page.locator('[name=tld]').press('Enter');
        await page.waitForTimeout(300);
        assert.equal(bodies.length,1);
        assert.equal(new URLSearchParams(bodies[0]).get('intent'),'save');
        await page.goto('http://fixture.invalid/rules');
        await page.locator('form[data-workflow-rule] button[value=preview]').click();
        await page.waitForTimeout(300);
        assert.equal(new URLSearchParams(bodies[1]).get('intent'),'preview');
        // Navigation chords also work while a button or link has focus, but never inside text entry.
        await page.goto('http://fixture.invalid/rules');
        await page.locator('form[data-workflow-rule] button[value=preview]').focus();
        await page.keyboard.press('Alt+Shift+2');
        await page.waitForURL('http://fixture.invalid/review');
        await page.goto('http://fixture.invalid/rules');
        await page.locator('a[href="/ai/models#role-writer"]').focus();
        await page.keyboard.press('Alt+Shift+2');
        await page.waitForURL('http://fixture.invalid/review');
        await page.goto('http://fixture.invalid/rules');
        await page.locator('[name=tld]').focus();
        await page.keyboard.press('Alt+Shift+2');
        await page.waitForTimeout(300);
        assert.equal(new URL(page.url()).pathname,'/rules');
        assert.equal(bodies.length,2);
        // Staged editor (current production mode): no action/writer block, stage target instead.
        staged=true;
        for (language of ['de','en']) {
            for (const width of [320,768,1440]) {
                await page.setViewportSize({width,height:850});
                await page.goto('http://fixture.invalid/rules');
                assert.equal(await page.locator('h1').textContent(),language==='de'?'Ablaufregeln':'Workflow rules');
                assert.equal(await page.locator('[name=action]').count(),0);
                assert.equal(await page.locator('[data-rule-writer]').count(),0);
                assert.equal(await page.locator('[name=live]').count(),0);
                assert.ok(await page.locator('[name=target_stage]').isVisible());
                assert.ok(await page.locator('[name=gmail_mode]').isVisible());
                assert.ok(await page.locator('[name=cribrum_ai]').isVisible());
                assert.deepEqual(await page.locator('[name=trigger] option').evaluateAll(o=>o.map(e=>e.value)),['manual','auto','machine']);
                await page.locator('[name=target_stage]').selectOption(width===768?'5':'3');
                assert.ok(await page.locator('[data-rule-preview]').isVisible());
                await page.locator('[name=trigger]').selectOption('machine');
                assert.equal(await page.locator('[data-rule-preview]').isVisible(),false);
                assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));
            }
        }
        assert.equal(bodies.length,2);
        await page.goto('http://fixture.invalid/rules');
        await page.locator('[name=target_stage]').selectOption('4');
        await page.locator('[name=tld]').fill('.at');
        await page.locator('[name=tld]').press('Enter');
        await page.waitForTimeout(300);
        assert.equal(bodies.length,3);
        const stagedSave=new URLSearchParams(bodies[2]);
        assert.equal(stagedSave.get('intent'),'save');
        assert.equal(stagedSave.get('target_stage'),'4');
        assert.equal(stagedSave.get('action'),null);
        assert.equal(stagedSave.get('profile'),null);
        await page.goto('http://fixture.invalid/rules');
        await page.locator('form[data-workflow-rule] button[value=preview]').click();
        await page.waitForTimeout(300);
        assert.equal(new URLSearchParams(bodies[3]).get('intent'),'preview');
        await page.goto('http://fixture.invalid/rules');
        await page.locator('form[data-workflow-rule] button[value=preview]').focus();
        await page.keyboard.press('Alt+Shift+2');
        await page.waitForURL('http://fixture.invalid/review');
        await page.goto('http://fixture.invalid/rules');
        await page.locator('[name=tld]').focus();
        await page.keyboard.press('Alt+Shift+2');
        await page.waitForTimeout(300);
        assert.equal(new URL(page.url()).pathname,'/rules');
        assert.equal(bodies.length,4);
        console.log('Staged rule editor passed in DE/EN at 320, 768 and 1440 px, including stage target, preview invalidation, Enter-to-save and navigation chords.');
        console.log('Rule editor passed in DE/EN at 320, 768 and 1440 px, including live writer consent, preview invalidation, Enter-to-save and navigation chords on focused controls.');
    } finally { await browser.close(); }
})().catch(error=>{console.error(error);process.exitCode=1;});
