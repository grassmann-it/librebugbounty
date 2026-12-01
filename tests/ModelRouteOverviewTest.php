<?php

declare(strict_types=1);

namespace App\Tests;

use App\Service\{AiConnectionStore, AiPlanQuota, CommandCodeBudget, ContactSelection, FindingAnalysisSuggestion, OperatorBundleAssessment, ReportRoundCatalog, SettingsService};
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpFoundation\{Request, Response, Session\Session, Session\Storage\MockArraySessionStorage};

final class ModelRouteOverviewTest extends DatabaseTestCase
{
    private const KEY = 'models-routes-fixture-key';
    private const TOKEN = 'sk-nano-mgmt-models-routes-fixture';
    private const RATES = ['source'=>'Test fixture', 'checked'=>'2026-11-26', 'currency'=>'USD', 'input'=>1000, 'cached'=>500, 'output'=>3000];

    private Session $session;
    private AiConnectionStore $accounts;
    private SettingsService $settings;
    private MockHttpClient $http;

    protected function setUp(): void
    {
        parent::setUp();
        $this->session = new Session(new MockArraySessionStorage());
        $this->accounts = self::getContainer()->get(AiConnectionStore::class);
        $this->settings = self::getContainer()->get(SettingsService::class);
        $this->http = new MockHttpClient(static fn () => throw new \LogicException('Unexpected quota HTTP request.'));
        self::getContainer()->set(AiPlanQuota::class, new AiPlanQuota($this->accounts, $this->http, $this->settings));
    }

    public function testCommandCodeCatalogAndRoutesShowPriceQuotaAndProviderBudget(): void
    {
        $model = 'lab/kimi-fixture';
        $writer = AiConnectionStore::profileId('commandcode', $model);
        $this->accounts->connect('commandcode', self::KEY, models:[$model, 'unpriced-fixture'], role:'writer');
        $row = $this->accounts->connections()['commandcode'];
        $this->accounts->assign('commandcode', $model, ['writer'], null, self::RATES, 1000000, $row['generation']);
        $this->settings->save([
            'ai.round.writer'=>$writer,
            'ai.quota.commandcode.'.$row['generation']=>ReportRoundCatalog::json(['time'=>1795700000, 'windows'=>[
                ['window'=>'organization_model', 'model'=>'other-model', 'unit'=>'usd_credits', 'left'=>0, 'max'=>10],
                ['window'=>'organization_model', 'model'=>$model, 'unit'=>'usd_credits', 'left'=>2, 'max'=>5],
                ['window'=>'organization', 'unit'=>'usd_credits', 'left'=>9, 'max'=>10],
            ]]),
        ]);

        $response = $this->request('/ai/models?role=writer&provider=commandcode');
        $xpath = $this->xpath($response);
        $rowPath = '//*[@id="role-writer"]';
        self::assertStringContainsString('Command Code', $xpath->evaluate('string('.$rowPath.')'));
        self::assertStringContainsString('40 % übrig', $xpath->evaluate('string('.$rowPath.')'));
        self::assertStringContainsString('1 / 3 USD je 1 Mio. Tokens', $xpath->evaluate('string('.$rowPath.')'));
        self::assertStringContainsString('Preis fehlt', $xpath->evaluate('string(//*[@id="catalog-commandcode"])'));
        self::assertGreaterThan(0, $xpath->query('//*[@id="providers"]//a[starts-with(@href,"/ai/connections/commandcode?")]')->length);
        self::assertStringContainsString('2 USD-Guthaben', $this->request('/ai/usage')->getContent());

        self::getContainer()->get(CommandCodeBudget::class)->save('0');
        $xpath = $this->xpath($this->request('/ai/models'));
        self::assertStringContainsString('Command-Code-Budget ausgeschöpft', $xpath->evaluate('string('.$rowPath.')'));
        self::assertSame(1, $xpath->query($rowPath.'//a[@href="/ai/connections/commandcode#provider-budget"]')->length);
        self::assertSame(0, $this->http->getRequestsCount());
    }

    public function testContactChoiceRoutePersistsBudgetConfidenceAndCcSettings(): void
    {
        $model = 'fixture-contact-choice';
        $profile = AiConnectionStore::profileId('openai', $model);
        $this->accounts->connect('openai', self::KEY, models:[$model], role:'reviewer');
        $this->accounts->assign('openai', $model, ['reviewer'], null, self::RATES, 1000000,
            $this->accounts->connections()['openai']['generation']);

        $scope = '//*[@id="role-contact_choice"]//form';
        $page = $this->request('/ai/models');
        $xpath = $this->xpath($page);
        self::assertSame('0.020000', $xpath->evaluate('string('.$scope.'//input[@name="cost"]/@value)'));
        self::assertSame('80', $xpath->evaluate('string('.$scope.'//input[@name="confidence"]/@value)'));
        self::assertSame(0, $xpath->query($scope.'//input[@name="allow_cc" and @checked]')->length);
        $form = $this->fields($page, $scope) + [
            'action'=>'contact-choice-route', 'profile'=>$profile, 'cost'=>'0.018', 'allow_cc'=>'1', 'confirmGlobalDefault'=>'1',
        ];
        self::assertSame(409, $this->request('/ai/models', $form + ['confidence'=>'101'])->getStatusCode());
        self::assertSame(303, $this->request('/ai/models', $form + ['confidence'=>'91'])->getStatusCode());
        self::assertSame(['profile'=>$profile, 'cost'=>18000, 'confidence'=>91, 'allowCc'=>true],
            self::getContainer()->get(ContactSelection::class)->settings());
        self::assertSame(0, $this->http->getRequestsCount());
    }

    public function testOperatorAssessmentShowsItsOwnCostLabelAndMatchingAvailability(): void
    {
        $path = '//*[@id="role-operator_bundle"]';
        $status = 'string('.$path.'//*[@data-status]/@data-status)';
        $reason = 'string('.$path.'//ul[contains(@class,"model-route-reasons")]/li)';
        $xpath = $this->xpath($this->request('/ai/models'));
        self::assertSame('blocked', $xpath->evaluate($status));
        self::assertSame('Nicht konfiguriert', $xpath->evaluate($reason));
        self::assertSame('Kostenlimit je Betreiberbewertung (USD)',
            $xpath->evaluate('normalize-space('.$path.'//label[input[@name="cost"]])'));

        $model = 'lab/operator-fixture';
        $this->accounts->connect('commandcode', self::KEY, models:[$model], role:'reviewer');
        $this->accounts->assign('commandcode', $model, ['reviewer'], null, self::RATES, 1000000,
            $this->accounts->connections()['commandcode']['generation']);
        $this->settings->save([OperatorBundleAssessment::ROUTE => AiConnectionStore::profileId('commandcode', $model)]);
        self::assertSame('ready', $this->xpath($this->request('/ai/models'))->evaluate($status));

        $this->accounts->saveBudget(0, $this->accounts->catalogPromptRevision());
        $xpath = $this->xpath($this->request('/ai/models'));
        self::assertSame('blocked', $xpath->evaluate($status));
        self::assertSame('Budget zu niedrig', $xpath->evaluate($reason));

        $this->accounts->saveBudget(1000000, $this->accounts->catalogPromptRevision());
        self::getContainer()->get(CommandCodeBudget::class)->save('0');
        $xpath = $this->xpath($this->request('/ai/models'));
        self::assertSame('blocked', $xpath->evaluate($status));
        self::assertSame('Command-Code-Budget ausgeschöpft', $xpath->evaluate($reason));
        self::assertSame(0, $this->http->getRequestsCount());
    }

    public function testCommandCodeDefaultsStayVisibleOutsideTheCatalogPageAndShowWhatBlocksThem(): void
    {
        $model = 'moonshotai/Kimi-K3';
        $unpriced = 'moonshotai/unpriced-fixture';
        $readyId = AiConnectionStore::profileId('commandcode', $model);
        $unpricedId = AiConnectionStore::profileId('commandcode', $unpriced);
        $models = array_map(static fn (int $n): string => sprintf('aa-model-%02d', $n), range(1, 20));
        $this->accounts->connect('commandcode', self::KEY, models: [...$models, $model, $unpriced], role: 'writer');
        $generation = $this->accounts->connections()['commandcode']['generation'];
        $this->accounts->assign('commandcode', $model, ['writer', 'reviewer'], null, self::RATES, 1000000, $generation);
        $this->accounts->assign('commandcode', $unpriced, ['writer', 'reviewer'], null, null, null, $generation);
        $this->accounts->connect('anthropic', self::KEY);

        $editor = '//form[input[@name="action" and @value="select"]]';
        $sql = '//*[@id="role-writer_sql"]//form';
        $web = '//*[@id="role-contact"]//form';
        $readyOption = '//option[@value="'.$readyId.'" and not(@disabled)]';
        $disabledOption = '//option[@value="'.$unpricedId.'" and @disabled]';
        foreach (['writer', 'reviewer'] as $role) {
            $path = '/ai/models?role='.$role;
            $page = $this->request($path);
            $xpath = $this->xpath($page);
            self::assertSame(0, $xpath->query('//*[@data-catalog-model="'.$model.'"]')->length);
            self::assertSame(1, $xpath->query($editor.$readyOption)->length);
            self::assertStringContainsString('Preis fehlt', $xpath->evaluate('string('.$editor.$disabledOption.')'));
            $form = $this->fields($page, $editor) + ['action'=>'select'];
            self::assertSame(409, $this->request($path, $form + ['profile'=>$unpricedId, 'confirmGlobalDefault'=>'1'])->getStatusCode());
            self::assertSame(409, $this->request($path, $form + ['profile'=>$readyId])->getStatusCode());
            self::assertSame(303, $this->request($path, $form + ['profile'=>$readyId, 'confirmGlobalDefault'=>'1'])->getStatusCode());
            self::assertSame($readyId, $this->defaults()['ai.round.'.$role]);
        }

        $page = $this->request('/ai/models');
        $xpath = $this->xpath($page);
        self::assertSame(1, $xpath->query($sql.$readyOption)->length);
        self::assertSame(1, $xpath->query($sql.$disabledOption)->length);
        self::assertSame(0, $xpath->query($web.'//option[contains(., "Command Code")]')->length);
        self::assertSame(1, $xpath->query($web.'//option[starts-with(@value, "anthropic:")]')->length);
        $form = $this->fields($page, $sql) + ['action'=>'writer-sql-route', 'profile'=>$readyId];
        self::assertSame(409, $this->request('/ai/models', $form)->getStatusCode());
        self::assertSame(303, $this->request('/ai/models', $form + ['confirmGlobalDefault'=>'1'])->getStatusCode());
        self::assertSame($readyId, $this->defaults()['ai.round.writer_sql']);

        $page = $this->request('/ai/models');
        $webId = $this->xpath($page)->evaluate('string('.$web.'//option[starts-with(@value, "anthropic:")]/@value)');
        $form = $this->fields($page, $web) + ['action'=>'web-route', 'profile'=>$webId];
        self::assertSame(409, $this->request('/ai/models', $form)->getStatusCode());
        self::assertSame(303, $this->request('/ai/models', $form + ['confirmGlobalDefault'=>'1'])->getStatusCode());
        self::assertSame($webId, $this->defaults()['ai.round.web']);

        $form = $this->fields($this->request('/ai/models'), $web) + ['action'=>'web-route', 'profile'=>''];
        self::assertSame(409, $this->request('/ai/models', $form)->getStatusCode());
        self::assertSame($webId, $this->defaults()['ai.round.web']);
        self::assertSame(303, $this->request('/ai/models', $form + ['confirmGlobalDefault'=>'1'])->getStatusCode());
        self::assertSame('', $this->defaults()['ai.round.web']);

        self::getContainer()->get(CommandCodeBudget::class)->save('0');
        $xpath = $this->xpath($this->request('/ai/models?role=writer'));
        self::assertStringContainsString('Command-Code-Budget ausgeschöpft', $xpath->evaluate(
            'string('.$editor.'//option[@value="'.$readyId.'" and @disabled])'));
        self::assertSame(0, $this->http->getRequestsCount());
    }

    public function testRoutesAndOverviewShareModelFamilyAndCachedTextQuotaWarnings(): void
    {
        $writer = 'z-ai/glm-5.3:thinking';
        $reviewer = 'zai-org/GLM-5.4';
        $generation = $this->nano([$writer, $reviewer], token: self::TOKEN);
        $this->accounts->addRoleModels('writer', [['provider'=>'nanogpt', 'model'=>$writer, 'revision'=>$this->revision('nanogpt')]], confirmSubscription:true);
        $this->accounts->addRoleModels('reviewer', [['provider'=>'nanogpt', 'model'=>$reviewer, 'revision'=>$this->revision('nanogpt')]], confirmSubscription:true);
        $this->settings->save([
            'ai.round.writer'=>AiConnectionStore::profileId('nanogpt', $writer),
            'ai.round.reviewer'=>AiConnectionStore::profileId('nanogpt', $reviewer),
            'ai.quota.nanogpt.'.$generation=>ReportRoundCatalog::json(['time'=>1795700000, 'state'=>'active', 'windows'=>[
                ['window'=>'day', 'unit'=>'images', 'percent'=>0],
                ['window'=>'day', 'unit'=>'input_tokens', 'left'=>12, 'max'=>100],
                ['window'=>'week', 'unit'=>'input_tokens', 'percent'=>30],
            ]]),
        ]);
        foreach (['/ai/models', '/ai'] as $path) {
            $xpath = $this->xpath($this->request($path));
            $writerRow = '//*[@data-ai-role="writer"]';
            $reviewerRow = '//*[@data-ai-role="reviewer"]';
            self::assertSame('warning', $xpath->evaluate('string('.$writerRow.'//*[@data-status]/@data-status)'));
            self::assertSame('warning', $xpath->evaluate('string('.$reviewerRow.'//*[@data-status]/@data-status)'));
            self::assertStringContainsString('Weniger als 15 % Abo-Kontingent übrig.', $xpath->evaluate('string('.$writerRow.')'));
            self::assertStringContainsString('dieselbe Modellfamilie', $xpath->evaluate('string('.$reviewerRow.')'));
            self::assertSame('blocked', $xpath->evaluate('string(//*[@data-ai-role="cribrum"]//*[@data-status]/@data-status)'));
            self::assertStringContainsString('Nicht konfiguriert', $xpath->evaluate('string(//*[@data-ai-role="cribrum"])'));
        }
        self::assertStringContainsString('12 % übrig', $this->request('/ai/models')->getContent());
        self::assertSame(0, $this->http->getRequestsCount());

        $this->accounts->addRoleModels('reviewer', [['provider'=>'nanogpt', 'model'=>$writer, 'revision'=>$this->revision('nanogpt')]], confirmSubscription:true);
        $fields = $this->fields($this->request('/ai/models?role=reviewer'));
        self::assertSame(303, $this->request('/ai/models?role=reviewer', $fields + [
            'action'=>'select', 'profile'=>AiConnectionStore::profileId('nanogpt', $writer),
            'confirmGlobalDefault'=>'1', 'confirmSubscription'=>'1',
        ])->getStatusCode());
        self::assertStringContainsString('dasselbe Modell', $this->request('/ai/models')->getContent());
    }

    public function testLegacySingleDefaultRequiresConfirmationForAnExistingSubscriptionRole(): void
    {
        $defaults = $this->legacySubscriptionRoles();
        $path = '/ai/models?role=writer';
        $form = $this->fields($this->request($path)) + ['profile'=>$defaults['writer'], 'confirmGlobalDefault'=>'1'];

        foreach (['select', 'default'] as $action) {
            $rejected = $this->request($path, $form + ['action'=>$action]);
            self::assertSame(409, $rejected->getStatusCode());
            self::assertStringContainsString('Bestätige die Abo-Abdeckung', $rejected->getContent());
            self::assertSame([], $this->defaults());
        }

        self::assertSame(303, $this->request($path, $form + ['action'=>'default', 'confirmSubscription'=>'1'])->getStatusCode());
        self::assertSame(['ai.round.writer'=>$defaults['writer']], $this->defaults());
    }

    public function testLegacyCombinedDefaultsRequireConfirmationAndKeepBothSelectionsOnRejection(): void
    {
        $defaults = $this->legacySubscriptionRoles();
        $path = '/settings/ai/rounds';
        $this->settings->save(['ai.round.writer'=>'dry-run', 'ai.round.reviewer'=>'dry-run']);
        $form = $this->fields($this->request('/ai/models')) + ['writer'=>'dry-run-alternative', 'reviewer'=>$defaults['reviewer']];

        $unconfirmed = $this->request($path, $form + ['confirmSubscription'=>'1']);
        self::assertSame(409, $unconfirmed->getStatusCode());
        self::assertStringContainsString('Bestätige die Änderung der globalen Standardroute.', $unconfirmed->getContent());
        $rejected = $this->request($path, $form + ['confirmGlobalDefault'=>'1', 'confirmSubscription'=>'0']);
        self::assertSame(409, $rejected->getStatusCode());
        self::assertStringContainsString('Bestätige die Abo-Abdeckung', $rejected->getContent());
        self::assertSame(['ai.round.reviewer'=>'dry-run', 'ai.round.writer'=>'dry-run'], $this->defaults());
        $document = new \DOMDocument();
        @$document->loadHTML($rejected->getContent());
        $xpath = new \DOMXPath($document);
        $scope = '//*[@id="round-defaults"]';
        self::assertSame(1, $xpath->query($scope.'//input[@name="confirmSubscription" and @value="1" and not(@checked)]')->length);
        foreach (['writer', 'reviewer'] as $role) {
            self::assertSame($form[$role], $xpath->evaluate('string('.$scope.'//select[@name="'.$role.'"]/option[@selected]/@value)'));
        }

        self::assertSame(303, $this->request($path, $form + ['confirmGlobalDefault'=>'1', 'confirmSubscription'=>'1'])->getStatusCode());
        self::assertSame(['ai.round.reviewer'=>$defaults['reviewer'], 'ai.round.writer'=>'dry-run-alternative'], $this->defaults());
    }

    public function testConfiguredSubscriptionProfileAlsoRequiresConfirmationAsDefault(): void
    {
        $path = APP_TEST_ROOT.'/model-route-subscription-fixture.json';
        file_put_contents($path, ReportRoundCatalog::json([
            'parallel'=>1, 'budgetMicroUsd'=>0,
            'connections'=>['fixture'=>[
                'protocol'=>'chat-completions', 'enabled'=>true, 'endpoint'=>'https://model.example.invalid/v1/chat/completions',
                'billing'=>'subscription', 'host'=>'Fixture provider', 'region'=>'unknown', 'parallel'=>1,
            ]],
            'profiles'=>['fixture-reviewer'=>[
                'connection'=>'fixture', 'model'=>'reviewer-fixture', 'roles'=>['reviewer'], 'origin'=>'unknown', 'context'=>8192, 'output'=>512,
            ]],
        ]));
        self::getContainer()->set(ReportRoundCatalog::class, new ReportRoundCatalog($path, $this->accounts));
        $rolePath = '/ai/models?role=reviewer';
        $editor = '//form[input[@name="action" and @value="select"]]';
        $page = $this->request($rolePath);
        self::assertSame(1, $this->xpath($page)->query($editor.'//input[@name="confirmSubscription"]')->length);
        $form = $this->fields($page, $editor) + ['action'=>'select', 'profile'=>'fixture-reviewer', 'confirmGlobalDefault'=>'1'];

        $rejected = $this->request($rolePath, $form);
        self::assertSame(409, $rejected->getStatusCode());
        self::assertStringContainsString('Bestätige die Abo-Abdeckung', $rejected->getContent());
        self::assertSame([], $this->defaults());
        self::assertSame(303, $this->request($rolePath, $form + ['confirmSubscription'=>'1'])->getStatusCode());
        self::assertSame(['ai.round.reviewer'=>'fixture-reviewer'], $this->defaults());
    }

    public function testAnalysisAndContactRoutesRequireSubscriptionConfirmation(): void
    {
        $profile = $this->legacySubscriptionRoles()['reviewer'];
        $path = '/ai/models';
        $db = $this->entityManager->getConnection();
        foreach ([
            'cribrum' => [FindingAnalysisSuggestion::SETTING, ['excerpt'=>'4096']],
            'operator_bundle' => [OperatorBundleAssessment::ROUTE, []],
            'contact_choice' => [ContactSelection::ROUTE, ['confidence'=>'90']],
        ] as $role => [$setting, $values]) {
            $page = $this->request($path);
            $scope = '//*[@id="role-'.$role.'"]//form';
            $xpath = $this->xpath($page);
            self::assertSame(1, $xpath->query($scope.'//input[@name="confirmSubscription" and @value="1" and not(@checked)]')->length);
            $form = $this->fields($page, $scope) + $values + [
                'action'=>str_replace('_', '-', $role).'-route', 'profile'=>$profile, 'cost'=>'0.01', 'confirmGlobalDefault'=>'1',
            ];

            $previous = $db->fetchAllKeyValue('SELECT id,value FROM setting ORDER BY id');
            $rejected = $this->request($path, $form);
            self::assertSame(409, $rejected->getStatusCode());
            self::assertStringContainsString('Bestätige die Abo-Abdeckung', $rejected->getContent());
            self::assertSame($previous, $db->fetchAllKeyValue('SELECT id,value FROM setting ORDER BY id'));

            self::assertSame(303, $this->request($path, $form + ['confirmSubscription'=>'1'])->getStatusCode());
            self::assertSame($profile, $this->settings->getString($setting));
        }
    }

    public function testCostOnlyEditsPreserveAvailableAndUnavailableRoutes(): void
    {
        $profile = $this->legacySubscriptionRoles()['reviewer'];
        foreach ($this->costRouteForms() as $role => [$setting, $costSetting, $values]) {
            $scope = '//*[@id="role-'.$role.'"]//form';
            foreach ([$profile, 'unavailable-fixture'] as $stored) {
                $this->settings->save([$setting=>$stored]);
                $page = $this->request('/ai/models');
                $xpath = $this->xpath($page);
                $selected = $scope.'//select[@name="profile"]/option[@selected and not(@disabled)]';
                self::assertSame($stored, $xpath->evaluate('string('.$selected.'/@value)'));
                if ($stored !== $profile) {
                    self::assertStringContainsString('Nicht verfügbar', $xpath->evaluate('string('.$selected.')'));
                }
                $form = $this->fields($page, $scope) + $values + ['profile'=>$stored, 'cost'=>'0.012'];
                self::assertSame(303, $this->request('/ai/models', $form)->getStatusCode());
                self::assertSame($stored, $this->settings->getString($setting));
                self::assertSame('12000', $this->settings->getString($costSetting));
            }

            $form = $this->fields($this->request('/ai/models'), $scope) + $values + ['cost'=>'0.013'];
            self::assertSame(303, $this->request('/ai/models', $form)->getStatusCode());
            self::assertSame('unavailable-fixture', $this->settings->getString($setting));
            self::assertSame('13000', $this->settings->getString($costSetting));
        }
    }

    public function testChangingAndClearingCostRoutesRequireExplicitConfirmation(): void
    {
        $profile = $this->legacySubscriptionRoles()['reviewer'];
        foreach ($this->costRouteForms() as $role => [$setting, $costSetting, $values]) {
            $this->settings->save([$setting=>'unavailable-fixture', $costSetting=>'12000']);
            $scope = '//*[@id="role-'.$role.'"]//form';
            $page = $this->request('/ai/models');
            self::assertSame(1, $this->xpath($page)->query(
                $scope.'//input[@name="confirmGlobalDefault" and @value="1" and not(@checked) and not(@required)]'
            )->length);
            $form = $this->fields($page, $scope) + $values + ['profile'=>$profile, 'cost'=>'0.018', 'confirmSubscription'=>'1'];
            $rejected = $this->request('/ai/models', $form);
            self::assertSame(409, $rejected->getStatusCode());
            self::assertStringContainsString('Bestätige die Änderung der globalen Standardroute.', $rejected->getContent());
            self::assertSame('unavailable-fixture', $this->settings->getString($setting));
            self::assertSame('12000', $this->settings->getString($costSetting));
            self::assertSame(303, $this->request('/ai/models', $form + ['confirmGlobalDefault'=>'1'])->getStatusCode());
            self::assertSame($profile, $this->settings->getString($setting));

            $form = $this->fields($this->request('/ai/models'), $scope) + $values + ['profile'=>'', 'cost'=>'0.018'];
            self::assertSame(409, $this->request('/ai/models', $form + ['confirmGlobalDefault'=>'0'])->getStatusCode());
            self::assertSame($profile, $this->settings->getString($setting));
            self::assertSame(303, $this->request('/ai/models', $form + ['confirmGlobalDefault'=>'1'])->getStatusCode());
            self::assertNull($this->defaults()[$setting]);
        }
    }

    public function testMissingPriceMissingKeyAndMissingManagementTokenAreVisible(): void
    {
        $this->nano(['metered-model', 'z-ai/glm-5.3'], included: ['z-ai/glm-5.3']);
        $this->accounts->addRoleModels('writer', [['provider'=>'nanogpt', 'model'=>'metered-model', 'revision'=>$this->revision('nanogpt')]]);
        $path = APP_TEST_ROOT.'/model-route-fixture.json';
        file_put_contents($path, ReportRoundCatalog::json([
            'parallel'=>1, 'budgetMicroUsd'=>1000000,
            'connections'=>['fixture'=>[
                'protocol'=>'chat-completions', 'enabled'=>true, 'endpoint'=>'https://model.example.invalid/v1/chat/completions',
                'credential'=>'AI_ROUND_API_KEY', 'billing'=>'metered', 'host'=>'Fixture provider', 'region'=>'unknown', 'parallel'=>1,
            ]],
            'profiles'=>['fixture-reviewer'=>[
                'connection'=>'fixture', 'model'=>'claude-fixture', 'roles'=>['reviewer'], 'origin'=>'unknown',
                'context'=>8192, 'output'=>512, 'price'=>self::RATES,
            ]],
        ]));
        self::getContainer()->set(ReportRoundCatalog::class, new ReportRoundCatalog($path, $this->accounts));
        $this->settings->save([
            'ai.round.writer'=>AiConnectionStore::profileId('nanogpt', 'metered-model'),
            'ai.round.reviewer'=>'fixture-reviewer',
        ]);
        $xpath = $this->xpath($this->request('/ai/models'));
        self::assertSame('blocked', $xpath->evaluate('string(//*[@id="role-writer"]//*[@data-status]/@data-status)'));
        self::assertStringContainsString('Preis fehlt', $xpath->evaluate('string(//*[@id="role-writer"])'));
        self::assertSame('blocked', $xpath->evaluate('string(//*[@id="role-reviewer"]//*[@data-status]/@data-status)'));
        self::assertStringContainsString('API-Schlüssel fehlt.', $xpath->evaluate('string(//*[@id="role-reviewer"])'));

        $this->accounts->addRoleModels('writer', [['provider'=>'nanogpt', 'model'=>'z-ai/glm-5.3', 'revision'=>$this->revision('nanogpt')]], confirmSubscription:true);
        $this->settings->save(['ai.round.writer'=>AiConnectionStore::profileId('nanogpt', 'z-ai/glm-5.3')]);
        $xpath = $this->xpath($this->request('/ai/models'));
        self::assertSame('ready', $xpath->evaluate('string(//*[@id="role-writer"]//*[@data-status]/@data-status)'));
        self::assertSame('Management-Token fehlt', $xpath->evaluate('string(//*[@id="role-writer"]//a[@href="/ai/connections/nanogpt"])'));
        self::assertSame(0, $this->http->getRequestsCount());
    }

    public function testRecommendationNeedsBothModelsCsrfConfirmationAndTheCurrentRevision(): void
    {
        $reviewerModel = 'z-ai/glm-5.3:thinking';
        $writerModel = 'gpt-6.2-sol';
        $this->nano([$reviewerModel]);
        $initial = $this->request('/ai/models');
        self::assertStringContainsString('gpt-6.2-sol ist noch nicht importiert.', $initial->getContent());
        self::assertSame(0, $this->xpath($initial)->query('//input[@name="action" and @value="recommendation"]')->length);

        $form = ['action'=>'recommendation', 'confirm'=>'1', 'writer'=>AiConnectionStore::profileId('zaicoding', $writerModel),
            'reviewer'=>AiConnectionStore::profileId('nanogpt', $reviewerModel)];
        self::assertSame(409, $this->request('/ai/models', $form + $this->fields($initial))->getStatusCode());
        self::assertSame([], $this->defaults());
        self::assertSame([], $this->accounts->connections()['nanogpt']['modelRoles']);

        $this->accounts->connect('synthetic', self::KEY, models: [$writerModel]);
        $this->accounts->setModelPlan('synthetic', $writerModel, true, $this->revision('synthetic'), confirmSubscription:true);
        $form['writer'] = AiConnectionStore::profileId('synthetic', $writerModel);
        $page = $this->request('/ai/models');
        $fields = $this->fields($page, '//form[input[@name="action" and @value="recommendation"]]');
        self::assertSame(403, $this->request('/ai/models', ['_token'=>'wrong'] + $form + $fields)->getStatusCode());
        self::assertSame(409, $this->request('/ai/models', ['confirm'=>'0'] + $form + $fields)->getStatusCode());
        self::assertSame(409, $this->request('/ai/models', ['reviewer'=>'different-model'] + $form + $fields)->getStatusCode());
        $unconfirmed = $this->request('/ai/models', $form + $fields);
        self::assertSame(409, $unconfirmed->getStatusCode());
        self::assertStringContainsString('Bestätige die Abo-Abdeckung', $unconfirmed->getContent());
        self::assertSame([], $this->defaults());
        self::assertSame([], $this->accounts->connections()['synthetic']['modelRoles']);
        self::assertSame([], $this->accounts->connections()['nanogpt']['modelRoles']);

        $form['confirmSubscription'] = '1';
        $this->accounts->import('synthetic', ['new-model'], $this->accounts->connections()['synthetic']['generation']);
        self::assertSame(409, $this->request('/ai/models', $form + $fields)->getStatusCode());
        self::assertSame([], $this->defaults());
        $reply = $this->request('/ai/models', $form + $this->fields($this->request('/ai/models')));
        self::assertSame(303, $reply->getStatusCode());
        self::assertSame('/ai/models?saved=recommendation#routes', $reply->headers->get('Location'));
        self::assertSame(['ai.round.reviewer'=>$form['reviewer'], 'ai.round.writer'=>$form['writer']], $this->defaults());
        self::assertSame(['reviewer'], $this->accounts->connections()['nanogpt']['modelRoles'][$reviewerModel]);
        self::assertSame(['writer'], $this->accounts->connections()['synthetic']['modelRoles'][$writerModel]);
    }

    public function testPilotRoutesOnlyChangeAfterExplicitConfirmation(): void
    {
        $xss = 'gpt-6.2-sol';
        $sql = 'glm-5.4';
        $review = 'claude-opus-5-5';
        $this->accounts->connect('openai', self::KEY, models:[$xss], role:'writer');
        $this->accounts->connect('zaicoding', self::KEY, models:[$sql], confirmSubscription:true);
        $this->accounts->connect('anthropic', self::KEY, models:[$review], role:'reviewer');
        foreach ([['openai',$xss,'writer'], ['anthropic',$review,'reviewer']] as [$provider,$model,$role]) {
            $this->accounts->assign($provider, $model, [$role], null, self::RATES, 1000000, $this->accounts->connections()[$provider]['generation']);
        }
        $page = $this->request('/ai/models');
        $xpath = $this->xpath($page);
        self::assertSame(['writer','writer_sql','reviewer','contact','contact_choice','cribrum'],
            array_map(static fn (\DOMAttr $attr) => $attr->value, iterator_to_array($xpath->query('//tr/@data-ai-role'))));
        self::assertSame([], $this->defaults());
        $form = ['action'=>'pilot-recommendation', 'writer'=>AiConnectionStore::profileId('openai', $xss),
            'writer_sql'=>AiConnectionStore::profileId('zaicoding', $sql),'reviewer'=>AiConnectionStore::profileId('anthropic', $review),
            'contact'=>'anthropic:claude-haiku-5-5'];
        $fields = $this->fields($page, '//form[input[@value="pilot-recommendation"]]');
        self::assertSame(409, $this->request('/ai/models', $fields + $form)->getStatusCode());
        self::assertSame([], $this->defaults());
        self::assertSame(409, $this->request('/ai/models', $fields + $form + ['confirm'=>'1'])->getStatusCode());
        self::assertSame([], $this->defaults());
        self::assertSame(303, $this->request('/ai/models', $fields + $form + ['confirm'=>'1', 'confirmSubscription'=>'1'])->getStatusCode());
        $xpath = $this->xpath($this->request('/ai/models'));
        foreach (['writer'=>$xss,'writer_sql'=>$sql,'reviewer'=>$review,'contact'=>'claude-haiku-5-5'] as $task=>$model) {
            self::assertSame($model, $xpath->evaluate('string(//*[@id="role-'.$task.'"]//code[1])'));
        }
        self::assertSame(0, $this->http->getRequestsCount());
    }

    public function testCatalogFiltersBeforePaginationAndProvidesNativeRoleForms(): void
    {
        $included = array_map(static fn (int $n): string => sprintf('z-ai/glm-%02d', $n), range(1, 25));
        $paid = 'glm-paid';
        $this->nano([...$included, $paid], included: $included, rates: [$paid=>self::RATES]);
        $this->accounts->connect('codex', '', models: ['cli-model']);
        $html = $this->request('/ai/models');
        $xpath = $this->xpath($html);
        self::assertSame('catalog-nanogpt', $xpath->evaluate('string((//details[starts-with(@id,"catalog-")])[1]/@id)'));
        self::assertSame(0, $xpath->query('//*[@id="catalog-nanogpt" and @open]')->length);
        self::assertSame(20, $xpath->query('//*[@id="catalog-nanogpt"]//*[@data-catalog-model]')->length);
        self::assertStringContainsString('Katalogpreis 1 / 3 USD', $html->getContent());
        $second = $this->xpath($this->request('/ai/models?subscription=1&q=GLM&provider=nanogpt&page=2'));
        self::assertSame(5, $second->query('//*[@data-catalog-model]')->length);
        self::assertSame('z-ai/glm-21', $second->evaluate('string((//*[@data-catalog-model])[1]/@data-catalog-model)'));
        self::assertSame(0, $second->query('//*[@data-catalog-model="glm-paid" or @data-catalog-model="cli-model"]')->length);
        $filtered = $this->request('/ai/models?subscription=1&q=25');
        $xpath = $this->xpath($filtered);
        self::assertSame(1, $xpath->query('//*[@data-catalog-model]')->length);
        $profile = AiConnectionStore::profileId('nanogpt', 'z-ai/glm-25');
        $scope = '//*[@data-catalog-model="z-ai/glm-25"]//form[contains(@action,"role=writer")]';
        self::assertSame($profile, $xpath->evaluate('string('.$scope.'//button[@name="models[]"]/@value)'));
        self::assertSame(1, $xpath->query($scope.'//input[@name="confirmSubscription" and @required and not(@checked)]')->length);
        $action = '/ai/models?role=writer&q=25&subscription=1&provider=nanogpt&page=1';
        $fields = $this->fields($filtered, $scope);
        $add = $fields + ['action'=>'add', 'models'=>[$profile]];
        self::assertSame(409, $this->request($action, $add)->getStatusCode());
        self::assertSame([], $this->accounts->connections()['nanogpt']['modelRoles']);
        self::assertSame(303, $this->request($action, $add + ['confirmSubscription'=>'1'])->getStatusCode());
        self::assertSame(['writer'], $this->accounts->connections()['nanogpt']['modelRoles']['z-ai/glm-25']);
        self::assertSame(409, $this->request($action, $fields + ['action'=>'remove', 'remove'=>$profile])->getStatusCode());
        $fields = $this->fields($this->request($action), $scope);
        self::assertSame(303, $this->request($action, $fields + ['action'=>'remove', 'remove'=>$profile])->getStatusCode());
        self::assertArrayNotHasKey('z-ai/glm-25', $this->accounts->connections()['nanogpt']['modelRoles']);
        self::assertSame(0, $this->http->getRequestsCount());
    }

    public function testOldUrlsRedirectToRelevantSectionsAndProviderSetupStaysReachable(): void
    {
        foreach ([
            '/settings/ai/rounds'=>'/ai/models#routes',
            '/settings/ai/rounds?role=reviewer'=>'/ai/models?role=reviewer#role-reviewer',
            '/ai/connections'=>'/ai/models#providers',
        ] as $path=>$target) {
            $response = $this->request($path);
            self::assertSame(302, $response->getStatusCode());
            self::assertSame($target, $response->headers->get('Location'));
        }
        $xpath = $this->xpath($this->request('/ai/connections/nanogpt'));
        self::assertSame('/ai/models', $xpath->evaluate('string(//nav[@data-workspace-tabs="ai"]/a[@aria-current="page"]/@href)'));
        self::assertSame(1, $xpath->query('//form[.//input[@name="action" and @value="connect"]]')->length);
    }

    private function nano(array $models, ?array $included = null, array $rates = [], ?string $token = null): string
    {
        $this->accounts->connect('nanogpt', self::KEY, managementToken: $token);
        $generation = $this->accounts->connections()['nanogpt']['generation'];
        $this->accounts->import('nanogpt', $models, $generation, nanoCatalog:[
            'included'=>array_fill_keys($included ?? $models, true), 'rates'=>$rates,
        ], confirmSubscription:true);
        return $generation;
    }

    private function revision(string $provider): string
    {
        return $this->accounts->connections()[$provider]['assignmentRevision'];
    }

    private function legacySubscriptionRoles(): array
    {
        $connections = $defaults = [];
        foreach (['writer'=>['stepfun', 'step-5-preview'], 'reviewer'=>['zaicoding', 'glm-5.4']] as $role=>[$provider, $model]) {
            $connections[$provider] = [
                'key'=>self::KEY, 'generation'=>'1234567890abcdef', 'endpoint'=>AiConnectionStore::PRESETS[$provider]['base'],
                'models'=>[$model], 'modelRoles'=>[$model=>[$role]], 'planModels'=>[$model=>true],
                'preferred'=>[], 'prompt'=>[], 'rates'=>[],
            ];
            $defaults[$role] = AiConnectionStore::profileId($provider, $model);
        }
        $path = APP_TEST_ROOT.'/ai-setup/connections.json';
        mkdir(dirname($path), 0700);
        file_put_contents($path, ReportRoundCatalog::json(['budget'=>0, 'assignment'=>'legacy', 'connections'=>$connections]));
        chmod($path, 0600);
        return $defaults;
    }

    private function defaults(): array
    {
        return $this->entityManager->getConnection()->fetchAllKeyValue("SELECT id, value FROM setting WHERE id LIKE 'ai.round.%' ORDER BY id");
    }

    private function costRouteForms(): array
    {
        return [
            'cribrum' => [FindingAnalysisSuggestion::SETTING, FindingAnalysisSuggestion::COST_SETTING,
                ['action'=>'cribrum-route', 'excerpt'=>'4096']],
            'operator_bundle' => [OperatorBundleAssessment::ROUTE, OperatorBundleAssessment::COST,
                ['action'=>'operator-bundle-route']],
            'contact_choice' => [ContactSelection::ROUTE, ContactSelection::COST,
                ['action'=>'contact-choice-route', 'confidence'=>'90']],
        ];
    }

    private function request(string $path, array $form = []): Response
    {
        $request = Request::create($path, $form ? 'POST' : 'GET', $form);
        $request->setSession($this->session);
        $response = self::$kernel->handle($request);
        self::$kernel->terminate($request, $response);
        self::assertStringNotContainsString(self::KEY, $response->getContent());
        self::assertStringNotContainsString(self::TOKEN, $response->getContent());
        return $response;
    }

    private function xpath(Response $response): \DOMXPath
    {
        self::assertSame(200, $response->getStatusCode());
        $document = new \DOMDocument();
        @$document->loadHTML($response->getContent());
        return new \DOMXPath($document);
    }

    private function fields(Response $response, string $scope = ''): array
    {
        $xpath = $this->xpath($response);
        $values = [];
        foreach (['_token', 'revision'] as $name) {
            $values[$name] = $xpath->evaluate('string('.$scope.'//input[@name="'.$name.'"]/@value)');
            self::assertNotSame('', $values[$name]);
        }
        return $values;
    }
}
