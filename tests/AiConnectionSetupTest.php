<?php

declare(strict_types=1);

namespace App\Tests;

use App\Service\{AiConnectionStore, AiModelImport, CommandCodeAdapter, CommandCodeBudget, HunterContactProvider, OpenAiEmailDraftClient, ReportRoundAdapter, ReportRoundCatalog, SettingsService};
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\{MockHttpClient, Response\MockResponse};
use Symfony\Component\HttpFoundation\{File\UploadedFile, Request, Response, Session\Session, Session\Storage\MockArraySessionStorage};

final class AiConnectionSetupTest extends DatabaseTestCase
{
    private const KEY = 'private-fixture-12345';
    private const MODEL = 'lab/Kimi-K3';
    private Session $session;

    protected function setUp(): void
    {
        // Another suite may have exercised a real setup wizard against the same test root.
        (new Filesystem())->remove(APP_TEST_ROOT.'/ai-setup');
        parent::setUp();
        $this->session = new Session(new MockArraySessionStorage());
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove(APP_TEST_ROOT.'/ai-setup');
        parent::tearDown();
    }

    private function request(string $path, array $form = [], array $files = []): Response
    {
        $req = Request::create($path, $form ? 'POST' : 'GET', $form, [], $files);
        $req->setSession($this->session);
        $response = self::$kernel->handle($req);
        self::$kernel->terminate($req, $response);
        self::assertStringNotContainsString(self::KEY, $response->getContent());
        return $response;
    }

    private function token(string $path): string
    {
        $response = $this->request($path);
        self::assertSame(200, $response->getStatusCode());
        $doc = new \DOMDocument();
        @$doc->loadHTML($response->getContent());
        return (new \DOMXPath($doc))->query('//input[@name="_token"]')->item(0)->getAttribute('value');
    }

    public function testLegacyPlanModelsKeepTheirBillingAndBudgetAfterUpgradeAndKeyRotation(): void
    {
        $rates = ['source'=>'Legacy fixture', 'checked'=>'2026-11-24', 'currency'=>'USD', 'input'=>1000, 'cached'=>500, 'output'=>1000];
        $base = ['key'=>self::KEY, 'generation'=>'1234567890abcdef', 'preferred'=>[], 'prompt'=>[]];
        $path = APP_TEST_ROOT.'/ai-setup/connections.json';
        mkdir(dirname($path), 0700);
        file_put_contents($path, ReportRoundCatalog::json(['budget'=>8191, 'assignment'=>'legacy', 'connections'=>[
            'stepfun'=>$base + ['endpoint'=>AiConnectionStore::PRESETS['stepfun']['base'], 'models'=>['step-metered','step-included'],
                'rates'=>['step-metered'=>$rates, 'step-included'=>$rates], 'planModels'=>['step-included'=>true]],
            'zaicoding'=>$base + ['endpoint'=>AiConnectionStore::PRESETS['zaicoding']['base'], 'models'=>['glm-metered'],
                'rates'=>['glm-metered'=>$rates]],
        ]]));
        chmod($path, 0600);

        $store = self::getContainer()->get(AiConnectionStore::class);
        $catalog = self::getContainer()->get(ReportRoundCatalog::class);
        foreach (['stepfun'=>'step-metered', 'zaicoding'=>'glm-metered'] as $provider => $model) {
            $row = $store->connections()[$provider];
            self::assertFalse($row['planModels'][$model]);
            $profile = $catalog->read()['profiles'][AiConnectionStore::profileId($provider, $model)];
            self::assertSame('metered', $profile['connection']['billing']);
            self::assertSame(26624, ReportRoundCatalog::estimate($profile));
            self::assertSame('over_budget', ReportRoundCatalog::availability($profile, true, 8191));
            self::assertSame('ready', ReportRoundCatalog::availability($profile, true, 26624));
        }
        $stepPlan = $catalog->read()['profiles'][AiConnectionStore::profileId('stepfun', 'step-included')];
        self::assertSame('subscription', $stepPlan['connection']['billing']);
        self::assertSame(0, ReportRoundCatalog::estimate($stepPlan));

        $row = $store->connections()['stepfun'];
        $store->setModelPlan('stepfun', 'step-metered', false, $row['assignmentRevision']);
        $store->connect('stepfun', 'rotated-fixture-key', generation: $row['generation']);
        $rotated = $store->connections()['stepfun'];
        self::assertNotSame($row['generation'], $rotated['generation']);
        $saved = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        self::assertFalse($saved['connections']['stepfun']['planModels']['step-metered']);
        self::assertFalse($saved['connections']['zaicoding']['planModels']['glm-metered']);
        $store->import('stepfun', ['step-metered','step-new'], $rotated['generation'], 'writer', confirmSubscription:true);
        $profiles = $catalog->read()['profiles'];
        self::assertSame(26624, ReportRoundCatalog::estimate($profiles[AiConnectionStore::profileId('stepfun', 'step-metered')]));
        self::assertSame(0, ReportRoundCatalog::estimate($profiles[AiConnectionStore::profileId('stepfun', 'step-new')]));
    }

    public function testWizardBindsKeyModelPromptAndBudgetToActualServerRequest(): void
    {
        $path = '/ai/connections/custom';
        $token = $this->token($path);
        $fields = ['action'=>'connect', 'key'=>self::KEY, 'endpoint'=>'https://models.example.org/api/v1/chat/completions'];
        self::assertSame(403, $this->request($path, ['_token'=>'invalid'] + $fields)->getStatusCode());
        self::assertFileDoesNotExist(APP_TEST_ROOT.'/ai-setup/connections.json');
        self::assertSame(303, $this->request($path, ['_token'=>$token] + $fields)->getStatusCode());
        $store = self::getContainer()->get(AiConnectionStore::class);
        $row = $store->connections()['custom'];
        self::assertSame('https://models.example.org/api/v1', $row['endpoint']);
        self::assertSame(0600, fileperms(APP_TEST_ROOT.'/ai-setup/connections.json') & 0777);
        $form = ['_token'=>$token, 'generation'=>$row['generation']];
        $catalogFile = APP_TEST_ROOT.'/fixture-models.json';
        file_put_contents($catalogFile, '{"models":[{"slug":"lab/Kimi-K3"},{"slug":"lab/Kimi-K3.1"},{"slug":"hidden","visibility":"hide"}]}');
        $file = new UploadedFile($catalogFile, 'models.json', 'application/json', null, true);
        self::assertSame(303, $this->request($path.'?step=models', $form + ['action'=>'import'], ['catalog'=>$file])->getStatusCode());
        self::assertSame([self::MODEL,'lab/Kimi-K3.1'], $store->connections()['custom']['models']);
        $assign = $form + ['assignmentRevision'=>$row['assignmentRevision'],'action'=>'assign','roles'=>['writer'],'model'=>self::MODEL,'prompt'=>'Use short paragraphs.',
            'inputRate'=>'1.5','outputRate'=>'3','cachedRate'=>'0.75','priceSource'=>'Operator test tariff','budget'=>'2.5',
            'confirmGlobalDefault'=>'1'];
        self::assertSame(422, $this->request($path.'?step=assign', ['budget'=>'0'] + $assign)->getStatusCode());
        self::assertSame(303, $this->request($path.'?step=assign', $assign)->getStatusCode());
        self::assertSame(422, $this->request($path.'?step=assign', ['budget'=>'4'] + $assign)->getStatusCode());
        $registry = self::getContainer()->get(ReportRoundCatalog::class)->read();
        $id = self::getContainer()->get(SettingsService::class)->getString('ai.round.writer');
        $profile = $registry['profiles'][$id];
        self::assertSame(2500000, $registry['budget']);
        self::assertSame(55296, ReportRoundCatalog::estimate($profile));
        self::assertStringNotContainsString(self::KEY, ReportRoundCatalog::json([$registry,$store->connections()]));
        $instruction = ReportRoundAdapter::profileInstruction($profile, 'writer');
        self::assertStringContainsString('Use short paragraphs.', $instruction);
        self::assertStringNotContainsString('Use short paragraphs.', ReportRoundAdapter::profileInstruction($profile, 'review'));
        $mock = new MockHttpClient(function ($method, $url, $options) use ($instruction) {
            self::assertSame('POST', $method);
            self::assertSame('https://models.example.org/api/v1/chat/completions', $url);
            self::assertContains('Authorization: Bearer '.self::KEY, $options['headers']);
            $body = json_decode($options['body'], true);
            self::assertSame(self::MODEL, $body['model']);
            self::assertSame($instruction, $body['messages'][0]['content']);
            return new MockResponse(ReportRoundCatalog::json(['model'=>self::MODEL, 'choices'=>[['finish_reason'=>'stop','message'=>[
                'role'=>'assistant','content'=>'{"subject":"Security report","opening":"Hello security team.","closing":"Thank you."}']]]]));
        });
        $adapter = new ReportRoundAdapter($mock, null, $store, $mock);
        self::assertSame('done', $adapter->execute($profile, 'writer', $instruction, ['language'=>'en'])['state']);
        $other = $profile;
        $other['connection']['endpoint'] = 'https://different.example.org/chat/completions';
        self::assertFalse($adapter->ready($other));
        self::assertSame(303, $this->request($path, $form + ['action'=>'connect','key'=>'rotate-fixture-6789'])->getStatusCode());
        self::assertFalse($adapter->ready($profile));
        self::assertSame(422, $this->request($path, $form + ['action'=>'disconnect','confirm'=>'1'])->getStatusCode());
        self::assertSame(1, $mock->getRequestsCount());
    }

    public function testGlobalModelAssignmentRequiresConfirmation(): void
    {
        $store = self::getContainer()->get(AiConnectionStore::class);
        $settings = self::getContainer()->get(SettingsService::class);
        $settings->save(['ai.round.writer' => 'dry-run']);
        $store->connect('commandcode', self::KEY, models: [self::MODEL]);
        $row = $store->connections()['commandcode'];
        $path = '/ai/connections/commandcode?step=assign&role=writer&model='.rawurlencode(self::MODEL);

        $response = $this->request($path, [
            '_token' => $this->token($path), 'action' => 'assign', 'model' => self::MODEL, 'roles' => ['writer'],
            'generation' => $row['generation'], 'assignmentRevision' => $row['assignmentRevision'],
        ]);

        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('Bestätige, dass das Modell globaler Standard für die gewählten Rollen werden soll.', $response->getContent());
        self::assertSame('dry-run', $settings->getString('ai.round.writer'));
        self::assertSame($row, $store->connections()['commandcode']);
    }

    public function testCommandCodeSetupUsesTheFixedEndpointAndPreservesUnknownPrices(): void
    {
        $status = 401;
        $http = new MockHttpClient(static function ($method, $url, $options) use (&$status) {
            self::assertSame('GET', $method);
            self::assertSame(CommandCodeAdapter::BASE.'/models', $url);
            self::assertContains('Authorization: Bearer '.self::KEY, $options['headers']);
            self::assertSame(0, $options['max_redirects']);
            return new MockResponse(ReportRoundCatalog::json(['data'=>[['id'=>self::MODEL]]]), ['http_code'=>$status]);
        });
        self::getContainer()->set(AiModelImport::class, new AiModelImport($http));
        $path = '/ai/connections/commandcode';
        $budget = self::getContainer()->get(CommandCodeBudget::class);
        self::assertSame(25000000, $budget->limit());
        $setup = $this->request($path)->getContent();
        self::assertStringContainsString(CommandCodeAdapter::BASE, $setup);
        self::assertStringContainsString('name="key"', $setup);
        self::assertStringNotContainsString('name="endpoint"', $setup);

        $form = ['_token'=>$this->token($path)];
        $saveBudget = ['action'=>'provider-budget'] + $form;
        foreach (['-1','1000.000001'] as $invalid) {
            self::assertSame(422, $this->request($path, $saveBudget + ['providerBudget'=>$invalid])->getStatusCode());
            self::assertSame(25000000, $budget->limit());
        }
        self::assertSame(303, $this->request($path, $saveBudget + ['providerBudget'=>'1000'])->getStatusCode());
        self::assertSame(1000000000, $budget->limit());
        self::assertSame(303, $this->request($path, $saveBudget + ['providerBudget'=>'0'])->getStatusCode());
        self::assertSame(0, $budget->limit());
        self::assertSame(303, $this->request($path, $form + [
            'action'=>'connect', 'key'=>self::KEY, 'endpoint'=>'https://ignored.invalid/v1',
        ])->getStatusCode());
        $store = self::getContainer()->get(AiConnectionStore::class);
        $row = $store->connections()['commandcode'];
        self::assertSame(CommandCodeAdapter::BASE, $row['endpoint']);
        self::assertSame(0, $http->getRequestsCount());
        $form += ['generation'=>$row['generation']];
        foreach ([401=>'hat den API-Schlüssel abgelehnt', 429=>'hat das Anfragelimit erreicht'] as $status=>$message) {
            $response = $this->request($path.'?step=models', $form + ['action'=>'fetch']);
            self::assertSame(422, $response->getStatusCode());
            self::assertStringContainsString($message, $response->getContent());
            self::assertSame([], $store->connections()['commandcode']['models']);
        }
        $status = 200;
        self::assertSame(303, $this->request($path.'?step=models', $form + ['action'=>'fetch'])->getStatusCode());
        $row = $store->connections()['commandcode'];
        self::assertSame([self::MODEL], $row['models']);
        $assign = $form + ['action'=>'assign', 'model'=>self::MODEL, 'roles'=>['writer'], 'confirmGlobalDefault'=>'1'];
        self::assertSame(303, $this->request($path.'?step=assign', $assign + ['assignmentRevision'=>$row['assignmentRevision']])->getStatusCode());
        $profileId = AiConnectionStore::profileId('commandcode', self::MODEL);
        $catalog = self::getContainer()->get(ReportRoundCatalog::class);
        self::assertNull(ReportRoundCatalog::estimate($catalog->read()['profiles'][$profileId]));

        $row = $store->connections()['commandcode'];
        self::assertSame(303, $this->request($path.'?step=assign', $assign + [
            'assignmentRevision'=>$row['assignmentRevision'], 'inputRate'=>'1.5', 'outputRate'=>'3',
            'priceSource'=>'Synthetic tariff fixture', 'budget'=>'1',
        ])->getStatusCode());
        $profile = $catalog->read()['profiles'][$profileId];
        self::assertSame(55296, ReportRoundCatalog::estimate($profile));
        self::assertSame(CommandCodeAdapter::CHAT_ENDPOINT, $profile['connection']['endpoint']);
        self::assertSame(3, $http->getRequestsCount());
    }

    public function testIntegrationsUseOnlyTheirOwnKeysAndCliModelImportNeverNeedsACredential(): void
    {
        $store = self::getContainer()->get(AiConnectionStore::class);
        foreach (['openai','hunter','codex','claude','opencode'] as $id) {
            $path = '/ai/connections/'.$id;
            $token = $this->token($path);
            $cli = AiConnectionStore::PRESETS[$id]['kind'] === 'cli';
            self::assertSame(303, $this->request($path, ['action'=>'connect','_token'=>$token,'key'=>$cli ? '' : self::KEY.$id])->getStatusCode());
            $generation = $store->connections()[$id]['generation'];
            if ($cli) {
                $form = ['_token'=>$token,'generation'=>$generation];
                self::assertSame(303, $this->request($path.'?step=models', $form + ['action'=>'import','models'=>"own-model\nown-model"])->getStatusCode());
                self::assertSame(303, $this->request($path.'?step=assign', $form + ['assignmentRevision'=>$store->connections()[$id]['assignmentRevision'],'action'=>'assign','model'=>'own-model','roles'=>['reviewer']])->getStatusCode());
                self::assertSame('own-model', $store->connections()[$id]['preferred']['reviewer']);
            }
        }
        self::assertTrue((new OpenAiEmailDraftClient(new MockHttpClient(), setup:$store))->configured());
        self::assertTrue((new HunterContactProvider(new MockHttpClient(), setup:$store))->configured());
        self::assertNull($store->credential('hunter','https://api.openai.com/v1'));
        self::assertSame('dry-run', self::getContainer()->get(SettingsService::class)->getString('ai.round.reviewer','dry-run'));
        self::assertCount(2, self::getContainer()->get(ReportRoundCatalog::class)->read()['profiles']);
    }

    public function testChangingThePreferredWriterPreservesAnAlreadyPreparedModelProfile(): void
    {
        $store = self::getContainer()->get(AiConnectionStore::class);
        $store->connect('openrouter', self::KEY);
        $generation = $store->connections()['openrouter']['generation'];
        $store->import('openrouter', ['editor-one','editor-two'], $generation);
        $rates = ['source'=>'test tariff','checked'=>'2026-11-01','currency'=>'USD','input'=>1000,'cached'=>500,'output'=>2000];
        $store->assign('openrouter', 'editor-one', ['writer'], 'Short opening.', $rates, 100000, $generation);
        $firstId = AiConnectionStore::profileId('openrouter','editor-one');
        $catalog = self::getContainer()->get(ReportRoundCatalog::class);
        $before = $catalog->read()['profiles'][$firstId];
        $store->assign('openrouter', 'editor-two', ['writer'], 'Keep a formal tone.', $rates, null, $generation);
        $after = $catalog->read()['profiles'];
        self::assertSame($before, $after[$firstId]);
        self::assertSame('Keep a formal tone.', $after[AiConnectionStore::profileId('openrouter','editor-two')]['prompts']['writer']);
    }

    public function testPromptEditorShowsWireInstructionAndEditsOnlyOneRole(): void
    {
        $store = self::getContainer()->get(AiConnectionStore::class);
        $store->connect('custom', self::KEY, 'https://editor.example.org/v1');
        $generation = $store->connections()['custom']['generation'];
        $store->import('custom', ['model-a','model-b'], $generation);
        $rates = ['source'=>'mock', 'checked'=>'2026-11-24', 'currency'=>'USD','input'=>100,'cached'=>20,'output'=>200];
        $store->assign('custom','model-a',['writer','reviewer'],'Initial',$rates,100000,$generation);
        $store->assign('custom','model-b',['writer'],'Preferred',$rates,null,$generation);
        $path = '/settings/ai/model-prompt?role=writer&provider=custom&model=model-a';
        $form = $this->token($path);
        $before = $store->connections()['custom'];
        $fields = ['_token'=>$form, 'revision'=>$before['assignmentRevision']];
        self::assertSame(422, $this->request($path,$fields+['prompt'=>self::KEY])->getStatusCode());
        self::assertSame(303, $this->request($path,$fields+['prompt'=>'Ask one concise question.'])->getStatusCode());
        self::assertSame(409, $this->request($path,$fields+['prompt'=>'Stale'])->getStatusCode());
        $after = $store->connections()['custom'];
        foreach (['generation','models','rates','preferred','prompt','modelRoles'] as $field) self::assertSame($before[$field], $after[$field]);
        self::assertSame('Initial', $after['modelPrompts']['model-a']['reviewer']);
        $profile = self::getContainer()->get(ReportRoundCatalog::class)->read()['profiles'][AiConnectionStore::profileId('custom','model-a')];
        $page = $this->request($path);
        $doc = new \DOMDocument();
        @$doc->loadHTML($page->getContent());
        $xpath = new \DOMXPath($doc);
        self::assertSame('#0d0f11', $xpath->evaluate('string(/html/head/meta[@name="theme-color" and @media="(prefers-color-scheme: dark)"]/@content)'));
        self::assertSame(1, $xpath->query('//nav[@class="studio-workspace-nav"]/a[@href="/ai/models" and @aria-current="true"]')->length);
        $node = $xpath->query('//pre[@data-effective-prompt]')->item(0);
        self::assertSame(ReportRoundAdapter::requestBody($profile, ReportRoundAdapter::profileInstruction($profile,'writer'),[])['messages'][0]['content'], $node->textContent);
        self::assertStringContainsString('Ask one concise question.', $node->textContent);
    }

    public function testRegistryModelPromptEditsPreserveTheOtherRoleAndBindTheCatalogEntry(): void
    {
        $path = '/settings/ai/model-prompt?role=reviewer&profile=dry-run';
        $doc = new \DOMDocument();
        $page = $this->request($path);
        self::assertSame(200,$page->getStatusCode());
        @$doc->loadHTML($page->getContent());
        $xpath = new \DOMXPath($doc);
        $fields = ['_token'=>$xpath->evaluate('string(//input[@name="_token"]/@value)'),
            'revision'=>$xpath->evaluate('string(//input[@name="revision"]/@value)'), 'prompt'=>'Flag conjecture.'];
        $catalog = self::getContainer()->get(ReportRoundCatalog::class);
        $before = $catalog->read()['profiles']['dry-run'];
        self::assertSame(303, $this->request($path,$fields)->getStatusCode());
        self::assertSame(409, $this->request($path,$fields)->getStatusCode());
        $after = $catalog->read()['profiles']['dry-run'];
        self::assertSame(ReportRoundAdapter::profileInstruction($before,'writer'), ReportRoundAdapter::profileInstruction($after,'writer'));
        self::assertStringEndsWith('Flag conjecture.', ReportRoundAdapter::profileInstruction($after,'review'));
        self::assertSame($before['price'],$after['price']);
    }

    private function roleForm(string $role): array
    {
        $page = $this->request('/ai/models?role='.$role);
        self::assertSame(200, $page->getStatusCode());
        $doc = new \DOMDocument();
        @$doc->loadHTML($page->getContent());
        $xpath = new \DOMXPath($doc);
        return [
            '_token' => $xpath->evaluate('string(//input[@name="_token"]/@value)'),
            'revision' => $xpath->evaluate('string(//input[@name="revision"]/@value)'),
        ];
    }

    public function testAddingRoleModelsDiscardsEarlierAssignmentsWhenASelectionHasChanged(): void
    {
        $store = self::getContainer()->get(AiConnectionStore::class);
        $store->connect('openrouter', self::KEY);
        $row = $store->connections()['openrouter'];
        $store->import('openrouter', ['editor-one', 'editor-two'], $row['generation']);
        $before = $store->connections();

        try {
            $store->addRoleModels('writer', [
                ['provider'=>'openrouter', 'model'=>'editor-one', 'revision'=>$before['openrouter']['assignmentRevision']],
                ['provider'=>'openrouter', 'model'=>'editor-two', 'revision'=>'stale'],
            ]);
            self::fail('A stale selection was accepted.');
        } catch (\DomainException $exception) {
            self::assertSame('changed', $exception->getMessage());
        }
        self::assertSame($before, $store->connections());
    }

    public function testRolePickerAddsSeveralImportedModelsAndOnlyReadyModelsBecomeDefaults(): void
    {
        $store = self::getContainer()->get(AiConnectionStore::class);
        $catalog = self::getContainer()->get(ReportRoundCatalog::class);
        $settings = self::getContainer()->get(SettingsService::class);
        $store->connect('openrouter', self::KEY);
        $store->connect('codex', '');
        $rows = $store->connections();
        $store->import('openrouter', ['editor-one', 'editor-two'], $rows['openrouter']['generation']);
        $store->import('codex', ['manual-editor'], $rows['codex']['generation']);
        $one = AiConnectionStore::profileId('openrouter', 'editor-one');
        $two = AiConnectionStore::profileId('openrouter', 'editor-two');
        $cli = AiConnectionStore::profileId('codex', 'manual-editor');
        $writer = '/ai/models?role=writer';
        $reviewer = '/ai/models?role=reviewer';
        $firstForm = $this->roleForm('writer');
        self::assertSame(403, $this->request($writer, ['_token'=>'bad', 'action'=>'add', 'models'=>[$one]] + $firstForm)->getStatusCode());
        self::assertSame(409, $this->request($writer, $firstForm + ['action'=>'add', 'models'=>[$one, 'unknown']])->getStatusCode());
        self::assertSame([], $store->connections()['openrouter']['modelRoles']);
        self::assertSame(303, $this->request($writer, $firstForm + ['action'=>'add', 'models'=>[$one, $two, $cli]])->getStatusCode());
        self::assertSame(409, $this->request($writer, $firstForm + ['action'=>'default', 'profile'=>$one])->getStatusCode());
        self::assertSame(['writer'], $catalog->read()['profiles'][$one]['roles']);
        self::assertNull(ReportRoundCatalog::estimate($catalog->read()['profiles'][$one]));
        self::assertSame($catalog->read()['parallel'], $catalog->read()['liveParallel']);
        self::assertSame('dry-run', $settings->getString('ai.round.writer', 'dry-run'));

        $unavailable = $this->request($writer, $this->roleForm('writer') + ['action'=>'default', 'profile'=>$one]);
        self::assertSame(409, $unavailable->getStatusCode());
        self::assertStringContainsString('Dieses Modell ist für die Rolle noch nicht einsatzbereit.', $unavailable->getContent());
        self::assertSame('dry-run', $settings->getString('ai.round.writer', 'dry-run'));
        self::assertStringNotContainsString('name="profile" value="'.$one.'"', $unavailable->getContent());
        self::assertStringContainsString('Tarif ergänzen', $unavailable->getContent());

        $rates = ['source'=>'Fixture rate', 'checked'=>'2026-11-25', 'currency'=>'USD', 'input'=>1000, 'cached'=>1000, 'output'=>2000];
        foreach (['editor-one', 'editor-two'] as $model) {
            $store->assign('openrouter', $model, ['writer'], null, $rates, 1000000, $rows['openrouter']['generation']);
        }
        self::assertSame(303, $this->request($writer, $this->roleForm('writer') + ['action'=>'default', 'profile'=>$one])->getStatusCode());
        self::assertSame($one, $settings->getString('ai.round.writer'));
        self::assertSame('dry-run', $settings->getString('ai.round.reviewer', 'dry-run'));
        self::assertSame(409, $this->request($writer, $this->roleForm('writer') + ['action'=>'default', 'remove'=>$one])->getStatusCode());

        self::assertSame(303, $this->request($reviewer, $this->roleForm('reviewer') + ['action'=>'add', 'models'=>[$one]])->getStatusCode());
        self::assertSame(['writer','reviewer'], $catalog->read()['profiles'][$one]['roles']);
        self::assertSame(303, $this->request($writer, $this->roleForm('writer') + ['action'=>'default', 'profile'=>$cli])->getStatusCode());
        self::assertSame($cli, $settings->getString('ai.manual.writer'));
        self::assertSame($one, $this->entityManager->getConnection()->fetchOne("SELECT value FROM setting WHERE id='ai.round.writer'"));
        self::assertSame(303, $this->request($writer, $this->roleForm('writer') + ['action'=>'default', 'profile'=>$two])->getStatusCode());
        self::assertSame(303, $this->request($writer, $this->roleForm('writer') + ['action'=>'default', 'remove'=>$one])->getStatusCode());
        self::assertSame(['reviewer'], $catalog->read()['profiles'][$one]['roles']);
        self::assertContains('editor-one', $store->connections()['openrouter']['models']);
        self::assertSame(self::KEY, $store->credential('openrouter', AiConnectionStore::PRESETS['openrouter']['base']));
    }

    public function testRoleContextSurvivesConnectingImportingAndEditingRates(): void
    {
        $store = self::getContainer()->get(AiConnectionStore::class);
        $settings = self::getContainer()->get(SettingsService::class);
        $path = '/ai/connections/openrouter?forRole=reviewer&step=connect';
        $token = $this->token($path);
        self::assertSame(422, $this->request($path, ['_token'=>$token, 'action'=>'connect', 'key'=>self::KEY, 'modelIds'=>self::KEY])->getStatusCode());
        self::assertSame([], $store->connections());
        $connected = $this->request($path, ['_token'=>$token, 'action'=>'connect', 'key'=>self::KEY, 'modelIds'=>'first-model']);
        self::assertSame('/ai/models?role=reviewer&saved=add#role-reviewer', $connected->headers->get('Location'));
        $row = $store->connections()['openrouter'];
        self::assertSame(['reviewer'], $row['modelRoles']['first-model']);
        $import = '/ai/connections/openrouter?forRole=reviewer&step=models';
        self::assertStringNotContainsString('name="key"', $this->request($import)->getContent());
        $imported = $this->request($import, ['_token'=>$token, 'action'=>'import', 'generation'=>$row['generation'], 'models'=>"second-model\nthird-model"]);
        self::assertSame('/ai/models?role=reviewer&provider=openrouter&saved=imported#role-reviewer', $imported->headers->get('Location'));
        self::assertArrayNotHasKey('second-model', $store->connections()['openrouter']['modelRoles']);
        $direct = $this->request('/ai/models?role=reviewer', $this->roleForm('reviewer') + [
            'action'=>'import', 'provider'=>'openrouter', 'modelIds'=>"second-model\nfourth-model",
        ]);
        self::assertSame(303, $direct->getStatusCode());
        $row = $store->connections()['openrouter'];
        self::assertSame(['reviewer'], $row['modelRoles']['fourth-model']);
        $tariff = '/ai/connections/openrouter?forRole=reviewer&step=assign&role=reviewer&model=first-model';
        $fields = ['_token'=>$token, 'action'=>'assign', 'model'=>'first-model', 'roles'=>['reviewer'],
            'generation'=>$row['generation'], 'assignmentRevision'=>$row['assignmentRevision'], 'inputRate'=>'1', 'outputRate'=>'2',
            'cachedRate'=>'', 'priceSource'=>'Fixture rates', 'budget'=>'0'];
        self::assertSame(422, $this->request($tariff, ['roles'=>['writer']] + $fields)->getStatusCode());
        $saved = $this->request($tariff, $fields);
        self::assertSame('/ai/models?role=reviewer&saved=configured#role-reviewer', $saved->headers->get('Location'));
        self::assertSame('dry-run', $settings->getString('ai.round.reviewer', 'dry-run'));
        self::assertStringContainsString('Budget zu niedrig', $this->request('/ai/models')->getContent());
        self::assertSame(1, self::getContainer()->get(ReportRoundCatalog::class)->read()['liveParallel']);
    }

    #[TestWith(['zaicoding', 'glm-5.3'])]
    #[TestWith(['stepfun', 'step-5-preview'])]
    public function testFirstConnectionRequiresConfirmationBeforeAssigningSubscriptionModels(string $provider, string $model): void
    {
        $store = self::getContainer()->get(AiConnectionStore::class);
        $catalog = self::getContainer()->get(ReportRoundCatalog::class);
        $path = '/ai/connections/'.$provider.'?forRole=writer&step=connect';
        $form = ['_token'=>$this->token($path), 'action'=>'connect', 'key'=>self::KEY, 'modelIds'=>$model];
        $profileId = AiConnectionStore::profileId($provider, $model);

        foreach ([[], ['confirmSubscription'=>'0']] as $confirmation) {
            $rejected = $this->request($path, $form + $confirmation);
            self::assertSame(422, $rejected->getStatusCode());
            self::assertStringContainsString('Bestätige die Abo-Abdeckung', $rejected->getContent());
            self::assertStringContainsString('name="confirmSubscription" value="1"', $rejected->getContent());
            self::assertSame([], $store->connections());
            self::assertArrayNotHasKey($profileId, $catalog->read()['profiles']);
        }

        $connected = $this->request($path, $form + ['confirmSubscription'=>'1']);
        self::assertSame(303, $connected->getStatusCode());
        self::assertSame('/ai/models?role=writer&saved=add#role-writer', $connected->headers->get('Location'));
        $profile = $catalog->read()['profiles'][$profileId];
        self::assertSame(['writer'], $profile['roles']);
        self::assertSame('subscription', $profile['connection']['billing']);
    }

    #[TestWith(['zaicoding', 'glm-5.3'])]
    #[TestWith(['stepfun', 'step-5-preview'])]
    public function testSubscriptionModelImportAndCatalogAssignmentRequireSeparateConfirmation(string $provider, string $model): void
    {
        $store = self::getContainer()->get(AiConnectionStore::class);
        $catalog = self::getContainer()->get(ReportRoundCatalog::class);
        $connection = '/ai/connections/'.$provider;
        $path = $connection.'?forRole=writer&step=connect';
        $token = $this->token($path);
        $response = $this->request($path, ['_token'=>$token, 'action'=>'connect', 'key'=>self::KEY, 'modelIds'=>'']);
        self::assertSame(303, $response->getStatusCode());
        self::assertSame($connection.'?step=models&saved=connected&forRole=writer', $response->headers->get('Location'));
        $empty = $store->connections()[$provider];
        self::assertSame([], $empty['models']);
        self::assertSame([], $empty['modelRoles']);

        $profile = AiConnectionStore::profileId($provider, $model);
        $importPath = $connection.'?forRole=writer&step=models';
        $import = ['_token'=>$token, 'action'=>'import', 'generation'=>$empty['generation'], 'models'=>$model];
        $rejected = $this->request($importPath, $import);
        self::assertSame(422, $rejected->getStatusCode());
        self::assertStringContainsString('Bestätige die Abo-Abdeckung', $rejected->getContent());
        self::assertStringContainsString('name="confirmSubscription" value="1"', $rejected->getContent());
        self::assertSame($empty, $store->connections()[$provider]);
        self::assertArrayNotHasKey($profile, $catalog->read()['profiles']);

        self::assertSame(303, $this->request($importPath, $import + ['confirmSubscription'=>'1'])->getStatusCode());
        $imported = $store->connections()[$provider];
        self::assertSame([$model], $imported['models']);
        self::assertSame([], $imported['modelRoles']);
        self::assertArrayNotHasKey($profile, $catalog->read()['profiles']);

        $catalogPath = '/ai/models?role=writer&provider='.$provider;
        $add = $this->roleForm('writer') + ['action'=>'add', 'models'=>[$profile]];
        $rejected = $this->request($catalogPath, $add + ['confirmSubscription'=>'0']);
        self::assertSame(409, $rejected->getStatusCode());
        self::assertStringContainsString('Bestätige die Abo-Abdeckung', $rejected->getContent());
        self::assertSame($imported, $store->connections()[$provider]);
        self::assertArrayNotHasKey($profile, $catalog->read()['profiles']);
        self::assertSame(303, $this->request($catalogPath, $add + ['confirmSubscription'=>'1'])->getStatusCode());
        $registry = $catalog->read();
        self::assertSame(0, $registry['budget']);
        self::assertSame(['writer'], $registry['profiles'][$profile]['roles']);
        self::assertSame('subscription', $registry['profiles'][$profile]['connection']['billing']);

        $direct = $this->roleForm('reviewer') + ['action'=>'import', 'provider'=>$provider, 'modelIds'=>$model];
        $before = $store->connections()[$provider];
        self::assertSame(409, $this->request('/ai/models?role=reviewer', $direct)->getStatusCode());
        self::assertSame($before, $store->connections()[$provider]);
        self::assertSame(303, $this->request('/ai/models?role=reviewer', $direct + ['confirmSubscription'=>'1'])->getStatusCode());
        self::assertSame(['writer', 'reviewer'], $store->connections()[$provider]['modelRoles'][$model]);
    }

    public function testCodingPlanAssignmentDefaultsToSubscriptionAndCanSwitchToTokenRates(): void
    {
        $store = self::getContainer()->get(AiConnectionStore::class);
        $catalog = self::getContainer()->get(ReportRoundCatalog::class);
        $path = '/ai/connections/zaicoding?step=assign&model=glm-5.3&role=both';
        $store->connect('zaicoding', self::KEY, models: ['glm-5.3'], confirmSubscription:true);
        $form = ['_token'=>$this->token($path), 'action'=>'assign', 'model'=>'glm-5.3', 'roles'=>['writer', 'reviewer'], 'confirmGlobalDefault'=>'1'];
        $confirmSubscription = ['confirmSubscription'=>'1'];
        $binding = static function () use ($store): array {
            $row = $store->connections()['zaicoding'];
            return ['generation'=>$row['generation'], 'assignmentRevision'=>$row['assignmentRevision']];
        };
        $doc = new \DOMDocument();
        @$doc->loadHTML($this->request($path)->getContent());
        $xpath = new \DOMXPath($doc);
        self::assertSame('subscription', $xpath->evaluate('string(//select[@name="billing"]/option[@selected]/@value)'));
        self::assertSame(1, $xpath->query('//fieldset[@data-metered-fields and @disabled and @hidden]')->length);
        self::assertSame(0, $xpath->query('//fieldset[contains(@class,"ai-rate-fields")]//input[@required]')->length);
        self::assertStringContainsString('Vergleichspreise (optional)', $xpath->evaluate('string(//legend/span[@data-billing-subscription and not(@hidden)])'));
        self::assertSame(303, $this->request($path, $form + $binding() + $confirmSubscription)->getStatusCode());
        $id = AiConnectionStore::profileId('zaicoding', 'glm-5.3');
        $profile = $catalog->read()['profiles'][$id];
        self::assertSame(['writer', 'reviewer'], $profile['roles']);
        self::assertSame('subscription', $profile['connection']['billing']);
        self::assertNull($profile['price']);
        self::assertSame(0, $catalog->read()['budget']);
        self::assertSame(0, ReportRoundCatalog::estimate($profile));

        $budget = $this->roleForm('writer') + ['action'=>'budget', 'budget'=>'0.20'];
        $saved = $this->request('/ai/models', $budget);
        self::assertSame('/ai/models?saved=budget#round-budget', $saved->headers->get('Location'));
        self::assertSame(409, $this->request('/ai/models', $budget)->getStatusCode());
        self::assertSame(303, $this->request($path, $form + $binding() + $confirmSubscription + ['billing'=>'subscription', 'budget'=>'0'])->getStatusCode());
        self::assertSame(200000, $catalog->read()['budget']);

        $metered = $form + $binding() + ['billing'=>'metered'];
        $rejected = $this->request($path, $metered);
        self::assertSame(422, $rejected->getStatusCode());
        @$doc->loadHTML($rejected->getContent());
        $xpath = new \DOMXPath($doc);
        self::assertSame(3, $xpath->query('//fieldset[contains(@class,"ai-rate-fields")]//input[@required]')->length);
        self::assertSame('subscription', $catalog->read()['profiles'][$id]['connection']['billing']);
        $rates = ['inputRate'=>'1', 'outputRate'=>'2', 'priceSource'=>'Fixture rates'];
        $subscription = $form + $binding() + $confirmSubscription + ['billing'=>'subscription'];
        self::assertSame(422, $this->request($path, $subscription + ['inputRate'=>'1'])->getStatusCode());
        self::assertNull($catalog->read()['profiles'][$id]['price']);
        self::assertSame(303, $this->request($path, $subscription + $rates)->getStatusCode());
        $profile = $catalog->read()['profiles'][$id];
        self::assertSame('subscription', $profile['connection']['billing']);
        self::assertSame(1000, $profile['price']['input']);
        self::assertSame(2000, $profile['price']['output']);
        self::assertSame(0, ReportRoundCatalog::estimate($profile));
        self::assertSame(303, $this->request($path, $form + $binding() + ['billing'=>'metered'] + $rates)->getStatusCode());
        $profile = $catalog->read()['profiles'][$id];
        self::assertSame('metered', $profile['connection']['billing']);
        self::assertGreaterThan(0, ReportRoundCatalog::estimate($profile));
    }

    public function testSwitchingModelBillingToSubscriptionRequiresConfirmation(): void
    {
        $store = self::getContainer()->get(AiConnectionStore::class);
        $model = 'glm-5.3';
        $store->connect('zaicoding', self::KEY, models: [$model], confirmSubscription:true);
        $store->setModelPlan('zaicoding', $model, false, $store->connections()['zaicoding']['assignmentRevision']);
        $row = $store->connections()['zaicoding'];
        $path = '/ai/connections/zaicoding?step=assign&role=writer&model='.$model;

        $response = $this->request($path, [
            '_token' => $this->token($path), 'action' => 'assign', 'model' => $model, 'roles' => ['writer'],
            'generation' => $row['generation'], 'assignmentRevision' => $row['assignmentRevision'],
            'billing' => 'subscription', 'confirmGlobalDefault' => '1',
        ]);

        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('Bestätige die Abo-Abdeckung und dass kostenpflichtige Mehrnutzung beim Anbieter ausgeschaltet ist.', $response->getContent());
        self::assertSame($row, $store->connections()['zaicoding']);
    }

    public function testRemoteCatalogImportFiltersCredentialEchoAndPreservesExactIds(): void
    {
        $service = new AiModelImport(new MockHttpClient([
            new MockResponse('{"data":[{"id":"lab/Kimi-K3.1"},{"id":"lab/Kimi-K3"},{"id":"lab/Kimi-K3"}]}'),
            new MockResponse('{"data":[{"id":"private-fixture-\\u00312345"}]}'),
        ]));
        self::assertSame(['lab/Kimi-K3.1', self::MODEL], $service->fetch('https://example.invalid/v1', self::KEY));
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('fetch');
        $service->fetch('https://example.invalid/v1', self::KEY);
    }

    public function testNanoGptSetupTestsKeyAndImportsSubscriptionModelsAndRates(): void
    {
        $model = 'z-ai/glm-5.3';
        $paid = 'openai/gpt-6.1-sol';
        $pricing = ['prompt'=>2, 'completion'=>10, 'currency'=>'USD', 'unit'=>'per_million_tokens'];
        $status = 401;
        $urls = [];
        $http = new MockHttpClient(static function ($method, $url, $options) use (&$status, &$urls, $model, $paid, $pricing) {
            $urls[] = $url;
            self::assertSame('GET', $method);
            self::assertContains('Authorization: Bearer '.self::KEY, $options['headers']);
            self::assertSame(0, $options['max_redirects']);
            if ($url === 'https://api.nano-gpt.com/api/subscription/v1/usage') {
                return new MockResponse('{"active":true,"routing":{"paidSpendPolicyAllowsBalance":false}}', ['http_code'=>$status]);
            }
            $rows = match ($url) {
                'https://api.nano-gpt.com/api/v1/models?detailed=true' => [['id'=>$paid, 'pricing'=>$pricing], ['id'=>'paused','available'=>false]],
                'https://api.nano-gpt.com/api/subscription/v1/models?detailed=true' => [['id'=>$model]],
            };
            return new MockResponse(ReportRoundCatalog::json(['data'=>$rows]));
        });
        self::getContainer()->set(AiModelImport::class, new AiModelImport($http));
        $overview = $this->request('/ai/models#providers')->getContent();
        self::assertStringContainsString('href="https://nano-gpt.com/r/cJTE7kJm" target="_blank" rel="sponsored noopener noreferrer" referrerpolicy="no-referrer"', $overview);
        self::assertStringContainsString('Der Betreiber kann einen Vorteil erhalten.', $overview);
        $path = '/ai/connections/nanogpt';
        self::assertStringContainsString('API-Key unter nano-gpt.com/api erstellen', $this->request($path)->getContent());
        $form = ['_token'=>$this->token($path)];
        self::assertSame(303, $this->request($path, $form + ['action'=>'connect', 'key'=>self::KEY])->getStatusCode());
        $store = self::getContainer()->get(AiConnectionStore::class);
        $row = $store->connections()['nanogpt'];
        $form += ['generation'=>$row['generation']];
        self::assertSame('https://api.nano-gpt.com/api/v1', $row['endpoint']);
        self::assertSame([], $urls);
        $fetch = $form + ['action'=>'fetch'];
        $response = $this->request($path.'?step=models', $fetch);
        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('NanoGPT hat den API-Key abgelehnt.', $response->getContent());
        $status = 429;
        $response = $this->request($path.'?step=models', $fetch);
        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('NanoGPT hat das Anfragelimit erreicht.', $response->getContent());
        self::assertSame([], $store->connections()['nanogpt']['models']);
        $status = 200;
        $response = $this->request($path.'?step=models', $fetch);
        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('Bestätige die Abo-Abdeckung', $response->getContent());
        self::assertSame($row, $store->connections()['nanogpt']);
        self::assertSame(303, $this->request($path.'?step=models', $fetch + ['confirmSubscription'=>'1'])->getStatusCode());
        self::assertCount(8, $urls);

        $row = $store->connections()['nanogpt'];
        self::assertSame([$paid, $model], $row['models']);
        self::assertSame('metered', AiConnectionStore::modelBilling('nanogpt', $row, $paid));
        self::assertStringContainsString($model.' · Im NanoGPT-Abo enthalten', $this->request($path.'?step=assign')->getContent());
        self::assertStringContainsString($model.' · NanoGPT · Im NanoGPT-Abo enthalten', $this->request('/ai/models?role=writer&provider=nanogpt')->getContent());
        $assign = $path.'?'.http_build_query(['step'=>'assign', 'model'=>$model, 'role'=>'writer']);
        self::assertStringContainsString('value="subscription" selected>NanoGPT-Abo', $this->request($assign)->getContent());
        $form += ['action'=>'assign', 'roles'=>['writer'], 'confirmGlobalDefault'=>'1'];
        self::assertSame(303, $this->request($assign, $form + [
            'model'=>$model, 'assignmentRevision'=>$row['assignmentRevision'], 'confirmSubscription'=>'1',
        ])->getStatusCode());
        $catalog = self::getContainer()->get(ReportRoundCatalog::class);
        $registry = $catalog->read();
        self::assertSame(0, $registry['budget']);
        self::assertSame(0, ReportRoundCatalog::estimate($registry['profiles'][AiConnectionStore::profileId('nanogpt', $model)]));

        $assign = $path.'?'.http_build_query(['step'=>'assign', 'model'=>$paid, 'role'=>'writer']);
        $doc = new \DOMDocument();
        @$doc->loadHTML($this->request($assign)->getContent());
        $xpath = new \DOMXPath($doc);
        self::assertSame('metered', $xpath->evaluate('string(//select[@name="billing"]/option[@selected]/@value)'));
        self::assertSame('2.000', $xpath->evaluate('string(//input[@name="inputRate"]/@value)'));
        self::assertSame('10.000', $xpath->evaluate('string(//input[@name="outputRate"]/@value)'));
        $metered = $form + ['model'=>$paid, 'billing'=>'metered', 'assignmentRevision'=>$store->connections()['nanogpt']['assignmentRevision'],
            'inputRate'=>'2', 'outputRate'=>'10', 'priceSource'=>'NanoGPT model catalog'];
        self::assertSame(422, $this->request($assign, $metered + ['budget'=>'0'])->getStatusCode());
        self::assertSame(303, $this->request($assign, $metered + ['budget'=>'1'])->getStatusCode());
        self::assertGreaterThan(0, ReportRoundCatalog::estimate($catalog->read()['profiles'][AiConnectionStore::profileId('nanogpt', $paid)]));

        $managementToken = 'sk-nano-mgmt-setup-fixture';
        $tokenForm = array_replace($form, ['action'=>'connect', 'managementToken'=>$managementToken]);
        self::assertSame(303, $this->request($path, $tokenForm)->getStatusCode());
        $row = $store->connections()['nanogpt'];
        self::assertTrue($row['hasManagementToken']);
        self::assertStringNotContainsString($managementToken, $this->request($path)->getContent());
        self::assertSame(303, $this->request($path, array_replace($tokenForm, [
            'generation'=>$row['generation'], 'managementToken'=>'', 'removeManagementToken'=>'1',
        ]))->getStatusCode());
        self::assertFalse($store->connections()['nanogpt']['hasManagementToken']);
    }

    public function testNanoGptChatUsesSelectedBillingAndBlocksUnsafeSubscriptionDispatch(): void
    {
        $store = self::getContainer()->get(AiConnectionStore::class);
        $store->connect('nanogpt', self::KEY, models:[self::MODEL], role:'writer');
        $profile = self::getContainer()->get(ReportRoundCatalog::class)->read()['profiles'][AiConnectionStore::profileId('nanogpt', self::MODEL)];
        $paidAllowed = true;
        $chatStatus = 200;
        $usageStatus = 200;
        $expectedBilling = null;
        $http = new MockHttpClient(static function ($method, $url, $options) use (&$paidAllowed, &$chatStatus, &$usageStatus, &$expectedBilling) {
            self::assertContains('Authorization: Bearer '.self::KEY, $options['headers']);
            self::assertSame(0, $options['max_redirects']);
            if ($method === 'GET') {
                self::assertSame('https://api.nano-gpt.com/api/subscription/v1/usage', $url);
                return new MockResponse(ReportRoundCatalog::json(['active'=>true,'routing'=>['paidSpendPolicyAllowsBalance'=>$paidAllowed]]), ['http_code'=>$usageStatus]);
            }
            self::assertSame('POST', $method);
            self::assertSame('https://api.nano-gpt.com/api/v1/chat/completions', $url);
            $body = json_decode($options['body'], true);
            self::assertSame($expectedBilling, $body['billing_mode'] ?? null);
            self::assertSame(self::MODEL, $body['model']);
            self::assertSame(AiConnectionStore::REPORT_OUTPUT, $body['max_tokens']);
            self::assertSame(['type'=>'json_object'], $body['response_format']);
            return new MockResponse(ReportRoundCatalog::json(['model'=>self::MODEL, 'usage'=>['prompt_tokens'=>10, 'completion_tokens'=>5],
                'choices'=>[['finish_reason'=>'stop','message'=>['role'=>'assistant','content'=>'{"subject":"Report","opening":"Hello.","closing":"Thank you."}']]]]),
                ['http_code'=>$chatStatus, 'response_headers'=>['retry-after: 30']]);
        });
        $adapter = new ReportRoundAdapter($http, null, $store, $http);
        $run = static fn (array $p) => $adapter->execute($p, 'writer', ReportRoundAdapter::instruction('writer'), ['language'=>'en']);
        $plan = $profile;
        $plan['connection']['billing'] = 'subscription';
        self::assertSame(['state'=>'provider_error','undispatched'=>true], $run($plan));
        $usageStatus = 401;
        self::assertSame(['state'=>'provider_error','undispatched'=>true], $run($plan));
        self::assertSame(2, $http->getRequestsCount());
        $usageStatus = 200;
        $paidAllowed = false;
        $result = $run($plan);
        self::assertSame('done', $result['state']);
        self::assertSame(10, $result['usage']['input']);

        $expectedBilling = 'paygo';
        $chatStatus = 401;
        self::assertSame('provider_error', $run($profile)['state']);
        $chatStatus = 429;
        $result = $run($profile);
        self::assertSame('rate_limited', $result['state']);
        self::assertGreaterThanOrEqual(time() + 29, $result['retry_after']);
        self::assertSame(6, $http->getRequestsCount());
    }

    public function testKiloCanOnlyBeManagedWhenAlreadySaved(): void
    {
        $path = '/ai/connections/kilo';
        self::assertStringNotContainsString($path, $this->request('/ai/models#providers')->getContent());
        self::assertSame(404, $this->request($path)->getStatusCode());
        $dir = APP_TEST_ROOT.'/ai-setup';
        if (!is_dir($dir)) mkdir($dir, 0700);
        $row = ['endpoint'=>'https://ai-gateway.kilo.ai/api/v1', 'generation'=>'1234567890abcdef', 'key'=>self::KEY,
            'models'=>[], 'preferred'=>[], 'rates'=>[], 'prompt'=>[]];
        file_put_contents($dir.'/connections.json', ReportRoundCatalog::json(['connections'=>['kilo'=>$row]]));
        chmod($dir.'/connections.json', 0600);
        self::assertStringContainsString($path, $this->request('/ai/models#providers')->getContent());
        $token = $this->token($path);
        self::assertSame(303, $this->request($path, ['action'=>'disconnect','_token'=>$token,'confirm'=>'1','generation'=>$row['generation']])->getStatusCode());
        self::assertSame(404, $this->request($path, ['action'=>'connect','_token'=>$token,'key'=>self::KEY])->getStatusCode());
        $this->expectException(\DomainException::class);
        self::getContainer()->get(AiConnectionStore::class)->connect('kilo', self::KEY);
    }

    public function testLegacyPricedModelsKeepBothRolesAndTheirTariffsDuringTheFirstRoleEdit(): void
    {
        $directory = APP_TEST_ROOT.'/ai-setup';
        if (!is_dir($directory)) mkdir($directory, 0700);
        $price = ['source'=>'Legacy fixture', 'checked'=>'2026-11-01', 'currency'=>'USD', 'input'=>500, 'cached'=>250, 'output'=>1000];
        $row = ['endpoint'=>AiConnectionStore::PRESETS['openrouter']['base'], 'generation'=>'1234567890abcdef',
            'key'=>self::KEY, 'models'=>['legacy-a','legacy-b'], 'rates'=>['legacy-a'=>$price, 'legacy-b'=>$price],
            'preferred'=>['writer'=>'legacy-a'], 'prompt'=>['writer'=>'Plain language.']];
        file_put_contents($directory.'/connections.json', ReportRoundCatalog::json(['connections'=>['openrouter'=>$row]]));
        chmod($directory.'/connections.json', 0600);
        $catalog = self::getContainer()->get(ReportRoundCatalog::class);
        $first = AiConnectionStore::profileId('openrouter', 'legacy-a');
        $second = AiConnectionStore::profileId('openrouter', 'legacy-b');
        self::assertSame(['writer','reviewer'], $catalog->read()['profiles'][$first]['roles']);
        $store = self::getContainer()->get(AiConnectionStore::class);
        $store->removeRoleModel('openrouter', 'legacy-a', 'writer', $store->connections()['openrouter']['assignmentRevision']);
        $profiles = $catalog->read()['profiles'];
        self::assertSame(['reviewer'], $profiles[$first]['roles']);
        self::assertSame(['writer','reviewer'], $profiles[$second]['roles']);
        self::assertSame($price, $profiles[$first]['price']);
        self::assertSame('Plain language.', $profiles[$first]['prompts']['writer']);
    }

    public function testNativeAnthropicConnectionFromCatalogToWorker(): void
    {
        $store = self::getContainer()->get(AiConnectionStore::class);
        $base = 'https://api.anthropic.com/v1';
        $model = 'claude-fixture';
        $key = self::KEY;
        $mock = new MockHttpClient(function (string $method, string $url, array $options) use ($base, $model, $key) {
            self::assertContains('x-api-key: '.$key, $options['headers']);
            self::assertContains('anthropic-version: 2023-06-01', $options['headers']);
            self::assertArrayNotHasKey('authorization', $options['normalized_headers']);
            if ($method === 'GET') {
                self::assertSame($base.'/models?limit=1000', $url);
                return new MockResponse(ReportRoundCatalog::json(['data'=>[['id'=>$model, 'type'=>'model']]]));
            }
            self::assertSame('POST', $method);
            self::assertSame($base.'/messages', $url);
            $body = json_decode($options['body'], true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('Editorial instruction', $body['system']);
            self::assertSame(AiConnectionStore::REPORT_OUTPUT, $body['max_tokens']);
            self::assertSame($model, $body['model']);
            self::assertSame([['role'=>'user', 'content'=>'{"language":"en"}']], $body['messages']);
            self::assertArrayNotHasKey('response_format', $body);
            return new MockResponse(ReportRoundCatalog::json([
                'type'=>'message', 'role'=>'assistant', 'model'=>$model, 'stop_reason'=>'end_turn',
                'content'=>[['type'=>'thinking','thinking'=>'internal fixture'], ['type'=>'text','text'=>'{"verdict":"approved","feedback":"Clear."}']],
                'usage'=>['input_tokens'=>10,'cache_read_input_tokens'=>5,'output_tokens'=>4],
            ]));
        });
        $store->connect('anthropic', $key);
        $generation = $store->connections()['anthropic']['generation'];
        $models = (new AiModelImport($mock))->fetch($base, $key);
        $store->import('anthropic', $models, $generation);
        $rates = ['source'=>'fixture', 'checked'=>'2026-11-01', 'currency'=>'USD', 'input'=>1000, 'cached'=>100, 'output'=>2000];
        $store->assign('anthropic', $model, ['reviewer'], null, $rates, 100000, $generation);
        $profile = self::getContainer()->get(ReportRoundCatalog::class)->read()['profiles'][AiConnectionStore::profileId('anthropic', $model)];
        self::assertNull($store->roundKey($profile['connection']['credential'], $base.'/chat/completions'));
        $adapter = new ReportRoundAdapter($mock, setup:$store, publicClient:$mock);
        $result = $adapter->execute($profile, 'review', 'Editorial instruction', ['language'=>'en']);
        self::assertSame('done', $result['state']);
        self::assertSame(['verdict'=>'approved','feedback'=>'Clear.'], $result['result']);
        self::assertSame(['input'=>15,'output'=>4,'cached'=>5,'reasoning'=>null], $result['usage']);
        self::assertStringNotContainsString($key, ReportRoundCatalog::json([$profile, $result]));
        self::assertStringNotContainsString('internal fixture', ReportRoundCatalog::json($result));
        self::assertSame(2, $mock->getRequestsCount());
    }

    public function testChatPresetsApplyTheTokenLimitAndReasoningSettingForTheSelectedModel(): void
    {
        $store = self::getContainer()->get(AiConnectionStore::class);
        $catalog = self::getContainer()->get(ReportRoundCatalog::class);
        $rates = ['source'=>'fixture', 'checked'=>'2026-11-01', 'currency'=>'USD', 'input'=>1000, 'cached'=>100, 'output'=>2000];
        foreach ([
            ['synthetic', 'hf:zai-org/GLM-4.7-Flash', 'max_completion_tokens', 'low'],
            ['synthetic', 'hf:zai-org/GLM-5.3', 'max_completion_tokens', 'low'],
            ['synthetic', 'hf:lab/other-model', 'max_completion_tokens', null],
            ['stepfun', 'step-5-preview', 'max_tokens', 'low'],
            ['openrouter', 'lab/model', 'max_tokens', null],
            ['zai', 'glm-5.2', 'max_tokens', null, ['type'=>'disabled']],
            ['zai', 'glm-5.3', 'max_tokens', 'low'],
            ['zaicoding', 'glm-5.3', 'max_tokens', 'low'],
            ['zaicoding', 'glm-5.4', 'max_tokens', 'low'],
            ['commandcode', 'moonshotai/Kimi-K3', 'max_tokens', null],
        ] as $case) {
            [$id, $model, $tokenField, $effort, $thinking] = $case + [4=>null];
            $store->connect($id, self::KEY.$id);
            $generation = $store->connections()[$id]['generation'];
            $confirmSubscription = in_array($id, ['stepfun', 'zaicoding'], true);
            $store->import($id, [$model], $generation, confirmSubscription:$confirmSubscription);
            $store->assign($id, $model, ['writer'], null, $rates, 100000, $generation, confirmSubscription:$confirmSubscription);
            $profile = $catalog->read()['profiles'][AiConnectionStore::profileId($id, $model)];
            $body = ReportRoundAdapter::requestBody($profile, 'Test.', []);
            self::assertSame(AiConnectionStore::REPORT_OUTPUT, $body[$tokenField]);
            self::assertSame($effort, $body['reasoning_effort'] ?? null);
            self::assertSame($thinking, $body['thinking'] ?? null);
        }
        $coding = $catalog->read()['profiles'][AiConnectionStore::profileId('zaicoding', 'glm-5.3')]['connection'];
        self::assertSame('https://api.z.ai/api/coding/paas/v4/chat/completions', $coding['endpoint']);
        self::assertSame(self::KEY.'zaicoding', $store->roundKey($coding['credential'], $coding['endpoint']));
        self::assertNull($store->roundKey($coding['credential'], 'https://api.z.ai/api/paas/v4/chat/completions'));
    }
}
