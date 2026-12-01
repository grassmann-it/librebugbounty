// Exercise the real template and cost calculator. All HTTP is fulfilled locally.
'use strict';
const assert = require('node:assert/strict');
const path = require('node:path');
const fs = require('node:fs');
const {execFileSync} = require('node:child_process');
const {chromium} = require('../../playwright-worker/node_modules/playwright');
const root = path.resolve(__dirname, '../..');

function fixture(locale, settings, uri = '/ai/models') {
    const script = String.raw`
require 'vendor/autoload.php';
$locale = $argv[1];
$finding = $argv[2] === '1' ? null : new class {
    public function getId() { return '00000000-0000-4000-8000-000000000001'; }
    public function getDomain() { return $this; }
    public function getHostname() { return 'case.invalid'; }
};
$registry = (new App\Service\ReportRoundCatalog(App\Service\ReportRoundCatalog::SIMULATION))->read();
$profiles = [];
foreach (array_values($registry['profiles']) as $i => $profile) {
    foreach ($profile['roles'] as $role) {
        $profiles[$role][$profile['id']] = $profile + ['ready'=>true,'availability'=>'ready','estimate'=>25*($i+1)];
    }
}
$defaults = ['writer'=>'dry-run','reviewer'=>'dry-run'];
$language = $locale; $available = true; $source = ['hash'=>'fixture','basis'=>['language'=>$language,'selected_findings'=>[]]];
$error = $details = $billingError = null; $history = []; $token = 'fixture'; $catalogHash = 'fixture';
$translator = new App\Service\UiTranslator($locale);
$t = static fn ($s, $p=[]) => $translator->trans($s,$p);
$request = Symfony\Component\HttpFoundation\Request::create($argv[3]);
$modelRow = static fn (string $model, string $status = 'ready', array $reasons = [], array $sources = []): array =>
    ['model'=>['model'=>$model, 'provider'=>null, 'providerName'=>'Fixture', 'billing'=>'simulation', 'sources'=>$sources],
        'manual'=>null, 'status'=>$status, 'reasons'=>$reasons, 'quota'=>[]];
$matrix = [
    'contact'=>['label'=>'Kontaktrecherche'] + $modelRow('gpt-5.4-mini', sources:['security.txt'=>true, 'Hunter.io'=>true]),
    'writer'=>['label'=>'Writer'] + $modelRow('fixture/writer-v1'),
    'reviewer'=>['label'=>'Reviewer'] + $modelRow('fixture/reviewer-v2', 'warning', ['Reviewer und Standard-Writer nutzen dieselbe Modellfamilie.']),
    'cribrum'=>['label'=>'Cribrum-Auswertung', 'model'=>null, 'manual'=>null, 'status'=>'blocked', 'reasons'=>['Nicht konfiguriert'], 'quota'=>[]],
];
if ($argv[2] === '2') {
    $filter = 'open'; $page = 1;
    $formatDate = fn ($n) => $translator->formatDateTime(new DateTimeImmutable('@'.$n));
    $boardAvailable = true;
    $queueCases = [
        ['finding_id'=>'first','hostname'=>'garden.example','phase'=>'ready','channel'=>null,'draft_href'=>null],
        ['finding_id'=>'second','hostname'=>'bicycle.example','phase'=>'contact','channel'=>null,'draft_href'=>null],
        ['finding_id'=>'third','hostname'=>'bookshop.example','phase'=>'review','channel'=>'email','draft_href'=>'/findings/third/prepare-email?round=one&job=two'],
    ];
    $view = ['next'=>false,'rows'=>[['id'=>'round','finding_id'=>'fixture','hostname'=>'example.invalid','state'=>'open',
        'created_at'=>1795478400,'drafts'=>2,'running'=>0,'queued'=>1,'issues'=>0,'fresh'=>1]]];
    require 'templates/studio/ai-workspace.php';
    return;
}
if ($argv[2] === '1') {
    $formatNumber = $translator->formatNumber(...);
    $matrix += App\Service\ModelRouteOverview::unavailableMatrix();
    $role = $request->query->getString('role');
    $query = $request->query->getString('q');
    $provider = '';
    $subscriptionOnly = $request->query->getString('subscription') === '1';
    $registry['budget'] = 0;
    $config = ['revision'=>'fixture', 'registry'=>$registry, 'defaults'=>$defaults, 'profiles'=>[],
        'webChoices'=>[], 'cribrumChoices'=>[], 'contactChoices'=>[], 'budgetLimits'=>[],
        'cribrumSettings'=>['cost'=>0, 'errorLeadCost'=>0, 'errorLeadContext'=>2048, 'excerpt'=>0],
        'contactChoiceSettings'=>['cost'=>0, 'confidence'=>80, 'allowCc'=>false]];
    $sqlChoices = [];
    $pilotRecommendation = [null];
    $legacyDefaults = $choices = $providers = $groups = [];
    $budgetEditable = true;
    $recommendation = ['writer'=>null, 'reviewer'=>null, 'reasons'=>[['message'=>'gpt-6.2-sol ist noch nicht importiert.', 'params'=>[]]]];
    $fixtureModel = ['id'=>'fixture', 'model'=>'fixture/glm-5', 'billing'=>'subscription', 'provider'=>'nanogpt',
        'providerName'=>'NanoGPT', 'family'=>'GLM', 'price'=>null, 'catalogPrice'=>null, 'roles'=>[], 'availability'=>'ready'];
    if ($query === '' || stripos($fixtureModel['model'], $query) !== false) {
        $groups['nanogpt'] = ['models'=>[$fixtureModel], 'count'=>1, 'page'=>1, 'last'=>1];
    }
    $choices = ['fixture'=>$fixtureModel];
    require 'templates/studio/ai-model-routes.php';
    return;
}
require 'templates/studio/report-rounds.php';`;
    return execFileSync('php', ['-r', script, locale, String(Number(settings)), uri], {cwd: root, encoding: 'utf8'});
}

(async () => {
    const executablePath = process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE || (fs.existsSync('/usr/bin/chromium') ? '/usr/bin/chromium' : undefined);
    const browser = await chromium.launch({headless: true, executablePath});
    try {
        const page = await browser.newPage();
        const errors = [];
        page.on('pageerror', error => errors.push(error.message));
        let html, locale;
        await page.route('**/*', async route => {
            const url = new URL(route.request().url());
            assert.equal(url.origin, 'http://fixture.invalid');
            if (/^\/(css|js)\/[\w.-]+$/.test(url.pathname)) {
                return route.fulfill({path: path.join(root, 'public', url.pathname)});
            }
            const body = url.pathname === '/ai/models' ? fixture(locale, true, url.pathname + url.search) : html;
            return route.fulfill({contentType: 'text/html', body});
        });
        for (locale of ['en','de']) {
            html = fixture(locale, false);
            for (const width of [320, 768, 1440]) {
                await page.setViewportSize({width, height: 900});
                await page.goto('http://fixture.invalid/case');
                assert.match(await page.locator('output').innerText(), /0\.000025 USD/);
                await page.locator('[name="writers[]"]').nth(1).check();
                await page.locator('[name=reviewer]').selectOption('dry-run');
                await page.locator('[name=revise]').check();
                assert.match(await page.locator('output').innerText(), /0\.000200 USD/);
                await page.locator('[name=reviewer]').selectOption('');
                assert.equal(await page.locator('[name=revise]').isEnabled(), false);
                assert.match(await page.locator('output').innerText(), /0\.000075 USD/);
                assert.ok(await page.locator('main').evaluate(el => el.scrollWidth <= el.clientWidth + 1));
            }
            for (const width of [320, 768, 1440]) {
                await page.setViewportSize({width, height: 900});
                await page.goto('http://fixture.invalid/ai/models');
                assert.equal(await page.locator('#role-writer [data-status="ready"]').count(), 1);
                assert.equal(await page.locator('#role-reviewer [data-status="warning"]').count(), 1);
                await page.locator('#role-writer a').click();
                assert.equal(await page.locator('.model-route-editor select[name="profile"] option[value="fixture"]').count(), 1);
                const filter = page.locator('[data-catalog-filter] input[type="search"]');
                await filter.fill('absent');
                await page.locator('#catalog-results .ai-hint').waitFor();
                await filter.fill('GLM');
                await page.locator('#catalog-results [data-catalog-model]').waitFor();
                assert.ok(await page.locator('main,.model-matrix').evaluateAll(items => items.every(el => el.scrollWidth <= el.clientWidth + 1)));
                assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
            }
            html = fixture(locale, 2);
            for (const width of [320, 768, 1440]) {
                await page.setViewportSize({width, height: 900});
                await page.goto('http://fixture.invalid/ai');
                assert.equal(await page.locator('.studio-workspace-nav a[href="/ai/workflow"][aria-current="true"]').count(), 1);
                assert.deepEqual(await page.locator('[data-workspace-tabs] a').evaluateAll(links => links.map(link => link.getAttribute('href'))),
                    ['/ai/workflow','/ai/costs','/ai/gmail-follow-up','/ai/contact-queue','/ai?filter=open#ai-rounds-heading','/ai/models','/settings/ai/workflow-rules','/ai/usage','/settings/ai','/ai']);
                const roles = page.locator('[data-ai-role]');
                assert.deepEqual(await roles.evaluateAll(cards => cards.map(card => card.dataset.aiRole)), ['contact','writer','reviewer','cribrum']);
                assert.match(await roles.nth(0).locator('dd').innerText(), /security.txt · Hunter.io/);
                assert.equal(await roles.nth(1).locator('code').innerText(), 'fixture/writer-v1');
                assert.equal(await roles.nth(2).locator('code').innerText(), 'fixture/reviewer-v2');
                for (const role of ['contact', 'writer', 'reviewer', 'cribrum']) {
                    assert.equal(await page.locator(`[data-ai-role="${role}"] a`).getAttribute('href'), '/ai/models#role-' + role);
                }
                assert.ok(await page.locator('main').evaluate(el => el.scrollWidth <= el.clientWidth + 1));
                assert.deepEqual(await page.locator('.workspace-case-list a').evaluateAll(links => links.map(link => link.getAttribute('href'))),
                    ['/findings/first/contact-research', '/findings/second/contact-research', '/findings/third/prepare-email?round=one&job=two']);
                assert.ok(await page.locator('.workspace-cases').evaluate(el => el.getBoundingClientRect().top < innerHeight));
                assert.equal(await page.locator('.ai-round-list a').getAttribute('href'), '/findings/fixture/report-rounds?round=round');
                assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
                assert.ok(await page.locator('.studio-workspace-nav a').evaluateAll(links => links.every(link => {
                    const slot = link.getBoundingClientRect();
                    const text = link.querySelector('span').getBoundingClientRect();
                    return text.left >= slot.left - 1 && text.right <= slot.right + 1 && slot.right <= innerWidth + 1;
                })));
                if (locale === 'de' && process.env.AI_ROUND_SCREENSHOTS) {
                    await page.screenshot({path: path.join(process.env.AI_ROUND_SCREENSHOTS, 'workspace-' + width + '.png')});
                }
            }
        }
        assert.deepEqual(errors, []);
        console.log('AI workspace and report rounds: DE/EN, 320/768/1440px, route statuses, inline role selection and catalog search, case links and estimates passed.');
    } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
