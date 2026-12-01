<?php

declare(strict_types=1);

namespace App\Tests;

use App\Entity\Finding;
use App\Entity\RetestRun;
use App\Pipeline\Operator\OperatorDirectory;
use App\Repository\FindingRepository;
use App\Service\{
    CribrumClaimService, CribrumObservationStore, DisclosureBudget, ErrorLeadQueue, EmailPreparationService, FindingAnalysisStore, FindingAnalysisSuggestion, FindingService, ReportProjectionService,
    ReportRoundAdapter, ReportRoundCatalog, ReportRoundService, ReportRoundWorker, SettingsService, UiTranslator, WorkerProofResolver,
};
use App\Tests\Pipeline\A3\OperatorFixture;
use Doctrine\DBAL\Schema\Schema;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\{Request, Response, Session\Session, Session\Storage\MockArraySessionStorage};
use Symfony\Component\Uid\Uuid;

final class FindingAnalysisWorkflowTest extends DatabaseTestCase
{
    private Session $session;
    private FindingAnalysisStore $analysis;

    protected function setUp(): void
    {
        parent::setUp();
        $this->session = new Session(new MockArraySessionStorage());
        $this->analysis = self::getContainer()->get(FindingAnalysisStore::class);
        $this->migrate('20261126160000');
    }

    public function testCribrumConfirmationAndCorrectionsAreRevisionBound(): void
    {
        $finding = $this->create('https://example.org/?s=private-value', 'sql_injection');
        $claims = self::getContainer()->get(CribrumClaimService::class);
        $claims->apply($finding, 'sql_injection', 'suspected', false, 'classifier');
        $view = $this->analysis->view($finding);
        self::assertSame(['value' => 'suspected', 'source' => 'Cribrum', 'confidence' => 'Hoch'], $view['fields']['status']);
        self::assertStringContainsString('SQL_Injection_Prevention_Cheat_Sheet.html', $view['fixLink']);

        $path = $this->path($finding);
        $page = $this->request($path);
        self::assertSame(200, $page->getStatusCode(), $page->getContent());
        $panel = $this->xpath($page)->query('//*[@id="befundanalyse"]')->item(0);
        self::assertNotNull($panel);
        self::assertStringContainsString('Suchfunktion', $panel->textContent);
        self::assertStringContainsString('Herkunft Cribrum · Konfidenz Hoch', $panel->textContent);
        self::assertStringNotContainsString('private-value', $panel->textContent);
        $form = $this->fields($page, '//*[@id="befundanalyse"]//form[input[@name="field" and @value="feature"]]');
        self::assertSame(403, $this->request($path.'/analysis', ['_token' => 'wrong', 'value' => 'Produktsuche'] + $form)->getStatusCode());
        self::assertSame(303, $this->request($path.'/analysis', ['value' => 'Produktsuche'] + $form)->getStatusCode());
        self::assertSame(409, $this->request($path.'/analysis', ['value' => 'Warenkatalog'] + $form)->getStatusCode());
        self::assertSame('Produktsuche', $this->analysis->view($finding)['fields']['feature']['value']);

        $claims->apply($finding, 'sql_injection', 'confirmed', false, 'classifier');
        $confirmed = $this->analysis->view($finding);
        self::assertSame('confirmed', $confirmed['fields']['status']['value']);
        self::assertSame('Suchfunktion', $confirmed['fields']['feature']['value']);
        self::assertSame('Cribrum', $confirmed['fields']['status']['source']);
        $field = ['action' => 'correct', 'field' => 'endpoint', 'revision' => $confirmed['revision'], '_token' => $form['_token']];
        self::assertSame(422, $this->request($path.'/analysis', $field + ['value' => 'example.org/search?q=private-value'])->getStatusCode());
        self::assertSame(303, $this->request($path.'/analysis', $field + ['value' => 'example.org/search'])->getStatusCode());
        self::assertSame('Manuelle Korrektur', $this->analysis->view($finding)['fields']['endpoint']['source']);
    }

    public function testPaidAnalysisRedactsEvidenceRetriesAndRequiresIndividualDecisions(): void
    {
        $this->migrateCribrum();
        $db = $this->entityManager->getConnection();
        $http = $this->routes(function (array $input, int $attempt) use ($db): array {
            self::assertFalse($db->isTransactionActive());
            self::assertSame($attempt, (int)$db->fetchOne('SELECT COUNT(*) FROM disclosure_spend WHERE finding_analysis=1'));
            $ref = ['excerpt'=>0, 'startByte'=>strpos($input['observation']['excerpts'][0]['text'], 'SQLSTATE'), 'endByte'=>0];
            $ref['endByte'] = $attempt === 1 ? 99999 : $ref['startByte'] + 8;
            return ['feature'=>'Produktsuche', 'parameters'=>['q'], 'additionalSuspicions'=>[
                ['type'=>'database_error', 'evidenceRef'=>$ref, 'confidence'=>0.8, 'rationale'=>'database_diagnostic'],
                ['type'=>'version_disclosure', 'evidenceRef'=>['header'=>'server','startByte'=>8,'endByte'=>11],
                    'confidence'=>0.6, 'rationale'=>'version_label'],
            ]];
        }, $requests);
        $finding = $this->create('https://example.org/search?q=private-value');
        $case = $this->path($finding);
        $page = $this->request($case);
        $form = $this->fields($page, '//*[@id="befundanalyse"]//form[input[@name="field" and @value="feature"]]');
        self::assertSame(409, $this->request($case.'/analysis', ['action'=>'suggest'] + $form)->getStatusCode());
        self::assertSame(0, $http->getRequestsCount());

        $inventory = $this->request('/findings');
        self::assertSame('true', $this->xpath($inventory)->evaluate('string(//*[@data-inventory-action="cribrum"]/@aria-disabled)'));
        self::assertSame('', $this->xpath($inventory)->evaluate('string(//*[@data-inventory-row]/@data-cribrum-token)'));

        $routePage = $this->request('/ai/models');
        $route = $this->fields($routePage, '//*[@id="role-cribrum"]//form') + ['confirmGlobalDefault'=>'1'];
        self::assertSame(2.0, $this->xpath($routePage)->evaluate('count(//*[@id="role-cribrum"]//option[@value="paid" or @value="included"])'));
        self::assertSame(0.0, $this->xpath($routePage)->evaluate('count(//*[@id="role-cribrum"]//option[@value="unpriced"])'));
        self::assertSame(409, $this->request('/ai/models', ['profile'=>'paid', 'cost'=>'2.01', 'excerpt'=>'1024'] + $route)->getStatusCode());
        self::assertSame(409, $this->request('/ai/models', ['profile'=>'paid', 'cost'=>'0.05', 'excerpt'=>'65537'] + $route)->getStatusCode());
        self::assertSame(303, $this->request('/ai/models', ['profile'=>'paid', 'cost'=>'0.05', 'excerpt'=>'1024'] + $route)->getStatusCode());

        $finding = self::getContainer()->get(FindingRepository::class)->find($finding->getId());
        $store = self::getContainer()->get(CribrumObservationStore::class);
        $prefix = '<p>'.str_repeat('ä', 430).'</p>';
        $html = $prefix.'<p>SQLSTATE test</p><p>Cookie: hidden-cookie</p><p>Authorization: Bearer hidden-auth</p>'
            .'<p>access_token="hidden-token"</p><p>private-value</p><script>private-script</script>';
        $dom = 'SQLSTATE test. API_KEY=private-key';
        $observation = $store->store($finding, [
            'schema'=>1, 'httpStatus'=>500, 'finalUrl'=>$finding->getPocUrl(), 'contentType'=>'text/html',
            'redirectChain'=>[], 'headers'=>['server'=>'Fixture/1.2', 'location'=>'https://example.org/?token=private-location'],
            'rawHtml'=>$html, 'rawHtmlBytes'=>strlen($html), 'rawHtmlTruncated'=>false,
            'domText'=>$dom, 'domTextBytes'=>strlen($dom), 'domTextTruncated'=>false,
        ], requestContextSha256: WorkerProofResolver::requestContextSha256($finding));
        $claims = self::getContainer()->get(CribrumClaimService::class);
        $claims->attachClassification($observation, ['schema'=>1, 'suggestions'=>[
            ['claim'=>'sql_injection', 'state'=>'suspected', 'ruleIds'=>['sql.diagnostic'], 'spans'=>[
                ['representation'=>'raw', 'start'=>mb_strlen($prefix.'<p>'), 'length'=>8, 'excerpt'=>'SQLSTATE'],
            ]],
        ]]);
        $claims->apply($finding, 'sql_injection', 'suspected', false, 'classifier', ['sql.diagnostic'], observationId: $observation->getId());
        self::getContainer()->get(FindingService::class)->updateNotes($finding, 'Bestehende Notiz');

        $inventory = $this->xpath($this->request('/findings'));
        self::assertSame('', $inventory->evaluate('string(//*[@data-inventory-action="cribrum"]/@aria-disabled)'));
        $token = $inventory->evaluate('string(//*[@data-inventory-row]/@data-cribrum-token)');
        self::assertNotSame('', $token);
        $response = $this->request($case.'/analysis', ['action'=>'inventory-suggest', '_token'=>$token, 'return_to'=>'/findings']);
        self::assertSame(303, $response->getStatusCode(), strip_tags($response->getContent()));
        self::assertStringContainsString('?tab=analysis', $response->headers->get('Location'));
        self::assertSame(2, $http->getRequestsCount());
        [$first, $second] = $requests;
        self::assertSame('https://api.openai.com/v1/chat/completions', $first['url']);
        self::assertStringContainsString('prior Cribrum findings', $first['instruction']);
        self::assertStringContainsString('Return only valid JSON', $second['instruction']);
        self::assertSame(['de', 'sql_injection', 'example.org/search', ['q']],
            array_values(array_intersect_key($first['input'], array_flip(['language','findingType','endpoint','parameters']))));
        self::assertSame(['sql.diagnostic'], $first['input']['cribrum']['findings'][0]['ruleIds']);
        self::assertSame('suspected', $first['input']['cribrum']['claims'][0]['status']);
        self::assertSame(mb_strlen($prefix.'<p>'), $first['input']['cribrum']['findings'][0]['spans'][0]['startCodepoint']);
        $excerpt = $first['input']['observation'];
        self::assertSame(500, $excerpt['status']);
        self::assertSame(['server'=>'Fixture/1.2'], $excerpt['headers']);
        self::assertLessThanOrEqual(1024, strlen(ReportRoundCatalog::json($excerpt)));
        self::assertStringContainsString('SQLSTATE', $excerpt['excerpts'][0]['text']);
        foreach (['hidden-cookie','hidden-auth','hidden-token','private-value','private-script','private-key','private-location'] as $private) {
            self::assertStringNotContainsString($private, ReportRoundCatalog::json($first['input']));
        }
        self::assertSame(60, DisclosureBudget::textSpent($db));

        $analysis = $this->analysis->view($finding);
        self::assertSame('Suchfunktion', $analysis['fields']['feature']['value']);
        self::assertSame('Produktsuche', $analysis['suggestion']);
        self::assertSame(strlen($prefix.'<p>'), $analysis['proposals']['suspicions'][0]['evidenceRef']['startByte']);
        self::assertSame('server', $analysis['proposals']['suspicions'][1]['evidenceRef']['header']);
        self::assertSame('Bestehende Notiz', $db->fetchOne('SELECT private_notes FROM finding WHERE id=?', [$finding->getId()]));
        $reviewPath = '/review?images=all';
        $review = $this->request($reviewPath);
        self::assertSame(200, $review->getStatusCode());
        self::assertSame(2.0, $this->xpath($review)->evaluate('count(//*[@data-cribrum-ai-suspicion])'));
        $reject = $this->fields($review, '//*[@data-cribrum-ai-proposals]//form[input[@name="proposal" and @value="1"]]');
        $return = $this->request($case.'/analysis', ['action'=>'reject-suggestion'] + $reject);
        self::assertStringStartsWith('/review?', $return->headers->get('Location'));
        self::assertSame('Bestehende Notiz', $db->fetchOne('SELECT private_notes FROM finding WHERE id=?', [$finding->getId()]));
        self::assertSame(409, $this->request($case.'/analysis', ['action'=>'accept-suggestion'] + $reject)->getStatusCode());

        $casePage = $this->request($case);
        self::assertStringContainsString('KI-Vorschlag für die Funktion', $casePage->getContent());
        $accept = $this->fields($casePage, '//*[@id="befundanalyse"]//form[input[@name="proposal" and @value="0"]]');
        self::assertSame(303, $this->request($case.'/analysis', ['action'=>'accept-suggestion'] + $accept)->getStatusCode());
        $note = $db->fetchOne('SELECT private_notes FROM finding WHERE id=?', [$finding->getId()]);
        self::assertStringStartsWith("Bestehende Notiz\n\nManuell übernommener KI-Vorschlag", $note);
        self::assertStringContainsString($observation->getId(), $note);
        self::assertStringNotContainsString('Softwareversion', $note);
        self::assertNull($db->fetchOne('SELECT manual_assessment FROM finding WHERE id=?', [$finding->getId()]));
        self::assertSame('suspected', $this->analysis->view($finding)['fields']['status']['value']);

        foreach (['parameters', 'feature'] as $item) {
            $accept = $this->fields($this->request($case), '//*[@id="befundanalyse"]//form[input[@name="proposal" and @value="'.$item.'"]]');
            self::assertSame(303, $this->request($case.'/analysis', ['action'=>'accept-suggestion'] + $accept)->getStatusCode());
        }
        $accepted = $this->analysis->view($finding);
        self::assertSame(['q'], $accepted['corrections']['parameter']);
        self::assertSame('Produktsuche', $accepted['fields']['feature']['value']);
        self::assertNull($accepted['suggestion']);
    }

    public function testPaidBudgetLimitsBlockBeforeDispatchWhileIncludedRoutesRemainAvailable(): void
    {
        $this->migrateCribrum();
        $http = $this->routes(static fn (): array => ['feature'=>null, 'parameters'=>[], 'additionalSuspicions'=>[]], $requests, 50000);
        $container = self::getContainer();
        $settings = $container->get(SettingsService::class);
        $budgets = $container->get(DisclosureBudget::class);
        $suggestions = $container->get(FindingAnalysisSuggestion::class);
        $finding = $this->create('https://example.org/search?q=private-value');
        $queue = $budgets->create(0);
        $settings->save([FindingAnalysisSuggestion::SETTING=>'paid']);
        foreach ([
            ['cribrum_cost', [FindingAnalysisSuggestion::COST_SETTING=>'0'], null],
            ['budget_reached', [FindingAnalysisSuggestion::COST_SETTING=>'50000'], $queue],
            ['provider_budget', ['ai.budget.openai'=>'0'], null],
        ] as [$reason, $limits, $budget]) {
            $settings->save($limits);
            try {
                $suggestions->run($finding, 'en', budget:$budget);
                self::fail('Budget should block before dispatch.');
            } catch (\DomainException $error) {
                self::assertSame($reason, $error->getMessage());
            }
        }
        $settings->save(['ai.budget.openai'=>'50000000']);
        $db = $this->entityManager->getConnection();
        self::assertNull($budgets->reserve((string)Uuid::v7(), null, 'anthropic', 50000, 50000));
        try {
            $suggestions->run($finding, 'en');
            self::fail('Global budget should block before dispatch.');
        } catch (\DomainException $error) {
            self::assertSame('route_budget', $error->getMessage());
        }
        self::assertSame(0, $http->getRequestsCount());
        $settings->save([FindingAnalysisSuggestion::SETTING=>'included', FindingAnalysisSuggestion::COST_SETTING=>'0']);
        $suggestions->run($finding, 'en', budget:$queue);
        self::assertSame(1, $http->getRequestsCount());
        self::assertSame('https://provider.example.org/v1/chat/completions', $requests[0]['url']);
        self::assertSame(1, (int)$db->fetchOne('SELECT COUNT(*) FROM disclosure_spend'));
    }

    public function testErrorLeadRoutesGetReasoningAllowanceAndWindowOversizedResponses(): void
    {
        $this->migrateCribrum();
        $this->routes(static fn (): array => ['findings'=>[]], $requests);
        $container = self::getContainer();
        $settings = $container->get(SettingsService::class);
        $suggestions = $container->get(FindingAnalysisSuggestion::class);
        $input = ['cribrumTags'=>[], 'response'=>['html'=>'<p>Fatal error</p>'], 'status'=>500, 'captureTruncated'=>false, 'inputEchoes'=>[], 'credentialLabels'=>[]];

        $settings->save([FindingAnalysisSuggestion::SETTING=>'included']);
        $included = $suggestions->errorLeadRoute($input)['profile'];
        self::assertSame([FindingAnalysisSuggestion::ERROR_LEAD_INCLUDED_OUTPUT, FindingAnalysisSuggestion::ERROR_LEAD_INCLUDED_TIMEOUT],
            [$included['output'], $included['timeout']]);
        $settings->save([FindingAnalysisSuggestion::SETTING=>'paid']);
        $paid = $suggestions->errorLeadRoute($input)['profile'];
        self::assertSame(512, $paid['output']);
        self::assertArrayNotHasKey('timeout', $paid);

        $settings->save([FindingAnalysisSuggestion::SETTING=>'included']);
        $large = $input;
        $large['response']['html'] = str_repeat('<p>filler</p>', 20000).'<b>Fatal error</b>: boom in <b>/var/www/app/x.php</b> on line <b>3</b>'.str_repeat('<p>tail</p>', 20000);
        $start = strpos($large['response']['html'], '<b>Fatal error</b>');
        $large['cribrumSpans'] = [[$start, $start + 18]];
        $route = $suggestions->errorLeadRoute($large);
        self::assertStringContainsString('<b>Fatal error</b>: boom in <b>/var/www/app/x.php</b>', $route['input']['response']['html']);
        self::assertLessThan(strlen($large['response']['html']), strlen($route['input']['response']['html']));
        self::assertNotEmpty($route['input']['htmlSegments']);
        // The generic 8192-byte fixture profile bounds the request, not the 64 KiB default setting.
        self::assertLessThanOrEqual(8192 - 512 - 128 + 128 + FindingAnalysisSuggestion::ERROR_LEAD_INCLUDED_OUTPUT, $route['profile']['context']);

        foreach ([['1000', FindingAnalysisSuggestion::MIN_ERROR_LEAD_CONTEXT], ['999999', FindingAnalysisSuggestion::MAX_ERROR_LEAD_CONTEXT], ['70000', 70000]] as [$value, $expected]) {
            $settings->save([FindingAnalysisSuggestion::ERROR_LEAD_CONTEXT_SETTING=>$value]);
            self::assertSame($expected, $suggestions->settings()['errorLeadContext']);
        }
        self::assertSame(FindingAnalysisSuggestion::DEFAULT_ERROR_LEAD_CONTEXT, 65536);
        $glm = ['model'=>'glm-5.4', 'context'=>16384, 'output'=>8192];
        self::assertGreaterThan(FindingAnalysisSuggestion::DEFAULT_ERROR_LEAD_CONTEXT, FindingAnalysisSuggestion::routeInputBytes($glm));
        self::assertGreaterThan(FindingAnalysisSuggestion::DEFAULT_ERROR_LEAD_CONTEXT, FindingAnalysisSuggestion::routeInputBytes(['model'=>'z-ai/glm-5.3:thinking'] + $glm));
        self::assertSame(16384 - 2048 - 128, FindingAnalysisSuggestion::routeInputBytes(['model'=>'gpt-6.2-sol', 'context'=>16384, 'output'=>2048]));
        self::assertSame(16384 - 2048 - 128, FindingAnalysisSuggestion::routeInputBytes(['model'=>'xglm-50', 'context'=>16384, 'output'=>2048]));
    }

    public function testLostErrorLeadDispatchesAreRetriedOnlyOnIncludedRoutes(): void
    {
        $this->migrateCribrum();
        $this->migrate('20261022000000');
        $this->migrate('20261127050000');
        $this->migrate('20261127090000');
        $answer = ['findings'=>[]];
        $this->routes(static function () use (&$answer): array { return $answer; }, $requests);
        $container = self::getContainer();
        $settings = $container->get(SettingsService::class);
        $queue = $container->get(ErrorLeadQueue::class);
        $suggestions = $container->get(FindingAnalysisSuggestion::class);
        $finding = $container->get(FindingService::class)->createFinding('https://example.org/search', payload:'input-fixture');
        $text = '<b>Fatal error</b>: boom in <b>/var/www/app/x.php</b> on line <b>3</b>';
        $o = $container->get(CribrumObservationStore::class)->store($finding, [
            'schema'=>1, 'httpStatus'=>500, 'finalUrl'=>$finding->getPocUrl(), 'contentType'=>'text/html', 'redirectChain'=>[], 'headers'=>[],
            'rawHtml'=>$text, 'rawHtmlBytes'=>strlen($text), 'rawHtmlTruncated'=>false, 'domText'=>null, 'domTextBytes'=>null, 'domTextTruncated'=>false,
        ], classificationContext:['payload'=>'input-fixture'], requestContextSha256:WorkerProofResolver::requestContextSha256($finding));
        $container->get(CribrumClaimService::class)->attachClassification($o, ['schema'=>1, 'suggestions'=>[['claim'=>'error_disclosure']]]);
        $db = $this->entityManager->getConnection();
        $key = ['observation_id'=>$o->getId(), 'artifact_sha256'=>$o->getArtifactSha256()];
        $db->executeStatement('DELETE FROM error_lead_run');
        $db->insert('error_lead_run', $key + ['state'=>'unknown']);

        self::assertSame([], $queue->candidates(null, 10));
        $row = $queue->candidates(null, 10, true)[0];
        $queue->enqueue($row);
        self::assertSame('unknown', $db->fetchOne('SELECT state FROM error_lead_run'));
        $queue->enqueue($row, true);
        self::assertSame('queued', $db->fetchOne('SELECT state FROM error_lead_run'));
        // A fresh dispatch may still be running elsewhere; only an abandoned one is retried.
        $db->update('error_lead_run', ['state'=>'dispatching', 'updated_at'=>time()], $key);
        self::assertSame([], $queue->candidates(null, 10, true));
        $db->update('error_lead_run', ['updated_at'=>time() - 301], $key);
        self::assertCount(1, $queue->candidates(null, 10, true));
        $queue->release($row);
        self::assertSame('queued', $db->fetchOne('SELECT state FROM error_lead_run'));
        $db->update('error_lead_run', ['state'=>'unknown'], $key);

        $command = new \App\Command\ErrorLeadCommand($queue, $suggestions, $this->entityManager);
        $tester = new \Symfony\Component\Console\Tester\CommandTester($command);
        $settings->save([FindingAnalysisSuggestion::SETTING=>'paid']);
        self::assertFalse($suggestions->includedRoute());
        self::assertSame(0, $tester->execute(['--dry-run'=>true, '--retry-unknown'=>true]));
        self::assertStringContainsString('Beobachtungen: 0', $tester->getDisplay());
        self::assertStringContainsString('--retry-unknown', $tester->getDisplay());
        $settings->save([FindingAnalysisSuggestion::SETTING=>'included']);
        self::assertTrue($suggestions->includedRoute());
        self::assertSame(0, $tester->execute(['--dry-run'=>true, '--retry-unknown'=>true]));
        self::assertStringContainsString('Beobachtungen: 1', $tester->getDisplay());
        $tester->setInputs(['y']);
        self::assertSame(0, $tester->execute(['--retry-unknown'=>true]));
        self::assertSame('done', $db->fetchOne('SELECT state FROM error_lead_run'));

        // invalid_output is retried only on request and only on an included route.
        $db->update('error_lead_run', ['state'=>'invalid_output'], $key);
        self::assertSame([], $queue->candidates(null, 10, true));
        self::assertCount(1, $queue->candidates(null, 10, false, true));
        $settings->save([FindingAnalysisSuggestion::SETTING=>'paid']);
        self::assertSame(0, $tester->execute(['--dry-run'=>true, '--retry-invalid'=>true]));
        self::assertStringContainsString('Beobachtungen: 0', $tester->getDisplay());
        self::assertStringContainsString('--retry-invalid', $tester->getDisplay());
        $settings->save([FindingAnalysisSuggestion::SETTING=>'included']);

        // A well-formed answer whose evidence fails every check completes without proposals.
        $answer = ['findings'=>[['category'=>'stack_trace', 'confidence'=>0.9, 'rationale'=>'call_frames',
            'evidence_span'=>['field'=>'html', 'startByte'=>0, 'endByte'=>3, 'quote'=>'<b>Fatal error</b>']]]];
        $tester->setInputs(['y']);
        self::assertSame(0, $tester->execute(['--retry-invalid'=>true]));
        self::assertSame('done', $db->fetchOne('SELECT state FROM error_lead_run'));
        self::assertStringContainsString('davon evidence_filtered  1', $tester->getDisplay());
        self::assertSame(0, (int)$db->fetchOne('SELECT COUNT(*) FROM error_lead_proposal'));

        // Three provider requests at most; then invalid_output stays final.
        self::assertSame(2, (int)$db->fetchOne('SELECT attempts FROM error_lead_run'), 'Each dispatch counts once.');
        $db->update('error_lead_run', ['state'=>'invalid_output', 'attempts'=>ErrorLeadQueue::MAX_ATTEMPTS], $key);
        self::assertSame([], $queue->candidates(null, 10, true, true));
        $queue->enqueue($row, true, true);
        self::assertSame('invalid_output', $db->fetchOne('SELECT state FROM error_lead_run'));
        $db->update('error_lead_run', ['attempts'=>1], $key);
        self::assertCount(1, $queue->candidates(null, 10, true, true));
        // A repeated request sends at most the retry window.
        $large = ['cribrumTags'=>[], 'response'=>['html'=>str_repeat('<p>x</p>', 10000).'<b>Fatal error</b> in /var/www/a.php'.str_repeat('<p>y</p>', 10000)],
            'status'=>500, 'captureTruncated'=>false, 'inputEchoes'=>[], 'credentialLabels'=>[], 'cribrumSpans'=>[[80000, 80018]]];
        $settings->save([FindingAnalysisSuggestion::SETTING=>'paid', FindingAnalysisSuggestion::ERROR_LEAD_COST_SETTING=>'2000000']);
        $full = $suggestions->errorLeadRoute($large)['profile']['context'];
        self::assertLessThan($full, $suggestions->errorLeadRoute($large, 4096)['profile']['context']);
        self::assertSame(16384, ErrorLeadQueue::RETRY_CONTEXT);

        // A paid route retries invalid_output only on explicit opt-in with a run ceiling.
        $settings->save([FindingAnalysisSuggestion::ERROR_LEAD_COST_SETTING=>'10000']);
        $db->update('error_lead_run', ['state'=>'invalid_output', 'attempts'=>1], $key);
        $before = count($requests);
        self::assertSame(0, $tester->execute(['--dry-run'=>true, '--retry-invalid'=>true]));
        self::assertStringContainsString('Beobachtungen: 0', $tester->getDisplay());
        self::assertSame(2, $tester->execute(['--retry-invalid'=>true, '--allow-paid-retry'=>true]));
        self::assertSame(2, $tester->execute(['--allow-paid-retry'=>true, '--max-usd'=>'1']));
        self::assertSame(2, $tester->execute(['--retry-invalid'=>true, '--cost-per-observation'=>'3']));
        // The ceiling below one observation's cap sends nothing.
        $tester->setInputs(['y']);
        $tester->execute(['--retry-invalid'=>true, '--allow-paid-retry'=>true, '--max-usd'=>'0.005']);
        self::assertStringContainsString('run_budget  1', $tester->getDisplay());
        self::assertSame($before, count($requests));
        self::assertSame('invalid_output', $db->fetchOne('SELECT state FROM error_lead_run'));
        // A per-run cost cap below the estimate blocks before dispatch, without touching the global setting.
        $tester->setInputs(['y']);
        $tester->execute(['--retry-invalid'=>true, '--allow-paid-retry'=>true, '--max-usd'=>'1', '--cost-per-observation'=>'0.000001']);
        self::assertSame('cribrum_cost', $db->fetchOne('SELECT state FROM error_lead_run'));
        self::assertSame(10000, $suggestions->settings()['errorLeadCost']);
        self::assertSame($before, count($requests));
        // Within both caps the retry is sent, charged and counted.
        $db->update('error_lead_run', ['state'=>'invalid_output'], $key);
        $tester->setInputs(['y']);
        self::assertSame(0, $tester->execute(['--retry-invalid'=>true, '--allow-paid-retry'=>true, '--max-usd'=>'1', '--cost-per-observation'=>'0.05']));
        self::assertSame($before + 1, count($requests));
        self::assertSame('done', $db->fetchOne('SELECT state FROM error_lead_run'));
        self::assertSame(2, (int)$db->fetchOne('SELECT attempts FROM error_lead_run'));
        self::assertMatchesRegularExpression('/Kosten dieses Laufs: 0\.0\d{5} USD/', $tester->getDisplay());
        self::assertGreaterThan(0, (int)$db->fetchOne('SELECT COALESCE(charged,reserved) FROM disclosure_spend WHERE id=(SELECT reservation_id FROM error_lead_run)'));
    }

    public function testErrorLeadReviewsWholeStoredBodyOnceAndUpdatesMailOnlyAfterDecision(): void
    {
        $this->migrateCribrum();
        $this->migrate('20261022000000');
        $this->migrate('20261127050000');
        $this->migrate('20261127090000');
        $db = $this->entityManager->getConnection();
        $http = $this->routes(function (array $input, int $attempt) use ($db): array {
            self::assertFalse($db->isTransactionActive());
            self::assertGreaterThan(0, $db->fetchOne('SELECT COUNT(*) FROM disclosure_spend WHERE charged IS NULL'));
            self::assertStringNotContainsString('secret-fixture', ReportRoundCatalog::json($input));
            self::assertStringNotContainsString('input-fixture', ReportRoundCatalog::json($input));
            self::assertStringEndsWith('END', $input['response']['html']);
            $queue = self::getContainer()->get(ErrorLeadQueue::class);
            self::assertNull($queue->once(), 'A concurrent worker cannot claim a dispatched observation.');
            if ($attempt === 2) return ['findings'=>[['category'=>'sql_injection', 'confidence'=>1]]];
            $items = [];
            foreach ([
                ['sql_injection','input_in_query_diagnostic','SQL diagnostic'],
                ['version_disclosure','version_label','Fixture/1.2'],
                ['credential_exposure','credential_field','API_KEY'],
            ] as [$category,$rationale,$quote]) {
                $field = $category === 'version_disclosure' ? 'header.server' : 'html';
                $start = strpos($input['response'][$field], $quote);
                $items[] = ['category'=>$category, 'rationale'=>$rationale, 'confidence'=>0.8,
                    'evidence_span'=>['field'=>$field, 'startByte'=>$start, 'endByte'=>$start+strlen($quote), 'quote'=>$quote]];
            }
            return ['findings'=>$items];
        }, $requests);
        $container = self::getContainer();
        $settings = $container->get(SettingsService::class);
        $settings->save([FindingAnalysisSuggestion::SETTING=>'paid', FindingAnalysisSuggestion::EXCERPT_SETTING=>'100']);
        $queue = $container->get(ErrorLeadQueue::class);
        $finding = $container->get(FindingService::class)->createFinding('https://example.org/search', payload:'input-fixture');
        $store = $container->get(CribrumObservationStore::class);
        $claims = $container->get(CribrumClaimService::class);
        $capture = function (string $prefix, array $tags) use ($finding,$store,$claims) {
            $finding = $this->entityManager->find(Finding::class, $finding->getId());
            $text = $prefix.' SQL diagnostic near input-fixture. API_KEY=secret-fixture Echo: secret-fixture END';
            $o = $store->store($finding, [
                'schema'=>1, 'httpStatus'=>500, 'finalUrl'=>$finding->getPocUrl(), 'contentType'=>'text/html',
                'redirectChain'=>[], 'headers'=>['server'=>'Fixture/1.2'], 'rawHtml'=>$text,
                'rawHtmlBytes'=>strlen($text), 'rawHtmlTruncated'=>false, 'domText'=>null,
                'domTextBytes'=>null, 'domTextTruncated'=>false,
            ], classificationContext:['payload'=>'input-fixture'], requestContextSha256:WorkerProofResolver::requestContextSha256($finding));
            $claims->attachClassification($o, ['schema'=>1] + $tags);
            return $o;
        };
        $capture('untagged', ['suggestions'=>[]]);
        self::assertFalse($queue->pending());
        $first = $capture(str_repeat('ä ', 450), ['suggestions'=>[['claim'=>'error_disclosure']]]);
        $reports = $container->get(ReportProjectionService::class);
        $before = $reports->refresh($finding);
        self::assertSame([], $before['components']);
        $rows = $queue->candidates(null, 10);
        self::assertCount(1, $rows);
        // Historical rows predate the migration's triggers. Only a confirmed CLI run may enqueue these.
        $db = $this->entityManager->getConnection();
        $db->delete('error_lead_run', ['observation_id'=>$first->getId()]);
        $command = new \App\Command\ErrorLeadCommand($queue, $container->get(FindingAnalysisSuggestion::class), $this->entityManager);
        $tester = new \Symfony\Component\Console\Tester\CommandTester($command);
        self::assertSame(2, $tester->execute(['--since'=>'invalid']));
        self::assertSame(0, $tester->execute(['--dry-run'=>true, '--since'=>'2000-01-01', '--limit'=>'1']));
        self::assertStringContainsString('Fälle: 1 · Beobachtungen: 1', $tester->getDisplay());
        $tester->setInputs(['']);
        self::assertSame(0, $tester->execute([]));
        self::assertFalse($queue->pending());
        self::assertSame(0, $http->getRequestsCount());
        $tester->setInputs(['y']);
        self::assertSame(0, $tester->execute([]));
        self::assertStringContainsString('Befundkategorie', $tester->getDisplay());
        self::assertNull($queue->once());
        self::assertSame('claimed', $queue->once($rows[0])['state']);
        self::assertSame(1, $http->getRequestsCount());
        self::assertSame($before, $reports->current($finding));
        self::assertTrue($reports->isCurrent($finding));
        self::assertSame('ai', $db->fetchOne('SELECT DISTINCT source FROM error_lead_proposal'));
        self::assertSame('suspected', $db->fetchOne('SELECT DISTINCT state FROM error_lead_proposal'));
        self::assertSame(0, (int)$db->fetchOne('SELECT COUNT(*) FROM finding_claim'));

        $case = $this->path($finding);
        $page = $this->request($case);
        self::assertSame(3.0, $this->xpath($page)->evaluate('count(//*[@data-error-lead-review]//mark)'));
        self::assertSame(3.0, $this->xpath($this->request('/review?images=all'))->evaluate('count(//*[@data-error-lead-review]//mark)'));
        foreach (['sql_injection'=>'accept', 'version_disclosure'=>'accept', 'credential_exposure'=>'reject'] as $category=>$decision) {
            $id = $db->fetchOne('SELECT id FROM error_lead_proposal WHERE category=?', [$category]);
            $form = $this->fields($this->request($case), '//*[@data-error-lead-review]//form[input[@name="proposal" and @value="'.$id.'"]]');
            $post = ['action'=>$decision.'-error-lead'] + $form;
            self::assertSame(303, $this->request($case.'/analysis', $post)->getStatusCode());
            self::assertSame(409, $this->request($case.'/analysis', $post)->getStatusCode());
        }
        $mail = $container->get(EmailPreparationService::class)->roundBasis($finding, 'de');
        self::assertStringContainsString('Verdacht auf SQL-Injection', $mail['technical']);
        self::assertStringContainsString('interne technische Informationen', $mail['technical']);
        self::assertSame('suspected', $db->fetchOne("SELECT state FROM finding_claim WHERE claim='sqli_suspected'"));
        self::assertSame($first->getId(), $db->fetchOne("SELECT observation_id FROM finding_claim WHERE claim='sqli_suspected'"));
        self::assertSame([], $queue->candidates(null, 10));

        // Historical captures can be reviewed and dismissed, but cannot authorize a current mail.
        $db->executeStatement("UPDATE http_observation SET metadata=json_remove(metadata,'$.requestContextSha256') WHERE id=?", [$first->getId()]);
        $db->update('error_lead_proposal', ['decision'=>null], ['category'=>'credential_exposure']);
        $old = $this->request($case);
        self::assertSame(1.0, $this->xpath($old)->evaluate('count(//*[@data-error-lead-review]//button[@value="accept-error-lead" and @disabled])'));
        $form = $this->fields($old, '//*[@data-error-lead-review]//form');
        self::assertSame(409, $this->request($case.'/analysis', ['action'=>'accept-error-lead'] + $form)->getStatusCode());
        self::assertSame(303, $this->request($case.'/analysis', ['action'=>'reject-error-lead'] + $form)->getStatusCode());

        $capture('vollständiger', ['signals'=>[['code'=>'sql_error_observed','mode'=>'active']]]);
        $settings->save([FindingAnalysisSuggestion::ERROR_LEAD_COST_SETTING=>'1']);
        self::assertSame('cribrum_cost', $queue->once()['state']);
        self::assertSame(1, $http->getRequestsCount());
        $settings->save([FindingAnalysisSuggestion::ERROR_LEAD_COST_SETTING=>'10000', 'ai.budget.openai'=>'0']);
        $second = $queue->candidates(null, 10)[0];
        $queue->enqueue($second);
        self::assertSame('provider_budget', $queue->once()['state']);
        self::assertSame(1, $http->getRequestsCount());
        $settings->save(['ai.budget.openai'=>'50000000']);
        $queue->enqueue($second);
        self::assertSame('invalid_output', $queue->once()['state']);
        self::assertSame(2, $http->getRequestsCount());
        self::assertSame(3, (int)$db->fetchOne('SELECT COUNT(*) FROM error_lead_proposal'));
        self::assertSame([], $queue->candidates(null, 10));
    }

    private function migrateCribrum(): void
    {
        foreach (['20261124060000', '20261124080000'] as $version) $this->migrate($version);
        $this->entityManager->getConnection()->executeStatement('ALTER TABLE disclosure_spend DROP COLUMN finding_analysis');
        $this->migrate('20261126173800');
    }

    private function routes(callable $result, ?array &$requests, int $budget = 1000000): MockHttpClient
    {
        $requests = [];
        $path = APP_TEST_ROOT.'/finding-analysis-model.json';
        $connection = ['protocol'=>'chat-completions', 'enabled'=>true, 'host'=>'Fixture provider', 'region'=>'unknown', 'parallel'=>1];
        $profile = ['roles'=>['writer'], 'origin'=>'fixture', 'context'=>8192, 'output'=>512];
        file_put_contents($path, ReportRoundCatalog::json([
            'parallel'=>1, 'budgetMicroUsd'=>$budget,
            'connections'=>[
                'openai'=>$connection + ['billing'=>'metered', 'endpoint'=>'https://api.openai.com/v1/chat/completions'],
                'included'=>$connection + ['billing'=>'subscription', 'endpoint'=>'https://provider.example.org/v1/chat/completions'],
            ],
            'profiles'=>[
                'paid'=>$profile + ['connection'=>'openai', 'model'=>'gpt-6.2-sol', 'price'=>[
                    'source'=>'Fixture', 'checked'=>'2026-11-26', 'currency'=>'USD', 'input'=>1000, 'cached'=>1000, 'output'=>1000,
                ]],
                'included'=>$profile + ['connection'=>'included', 'model'=>'included-fixture', 'price'=>null],
                'unpriced'=>$profile + ['connection'=>'openai', 'model'=>'unpriced-fixture', 'price'=>null],
            ],
        ]));
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use ($result, &$requests): MockResponse {
            $body = json_decode($options['body'], true, flags: JSON_THROW_ON_ERROR);
            $input = json_decode($body['messages'][1]['content'], true, flags: JSON_THROW_ON_ERROR);
            $requests[] = ['url'=>$url, 'instruction'=>$body['messages'][0]['content'], 'input'=>$input];
            return new MockResponse(ReportRoundCatalog::json(['model'=>$body['model'], 'choices'=>[[
                'finish_reason'=>'stop', 'message'=>['role'=>'assistant', 'content'=>ReportRoundCatalog::json($result($input, count($requests)))],
            ]], 'usage'=>['prompt_tokens'=>20, 'completion_tokens'=>10]]));
        });
        self::getContainer()->set(ReportRoundCatalog::class, new ReportRoundCatalog($path));
        self::getContainer()->set(ReportRoundAdapter::class, new ReportRoundAdapter($http));
        return $http;
    }

    public function testStoredRequestNamesAndKnownPathValuesStaySeparate(): void
    {
        $finding = self::getContainer()->get(FindingService::class)->createFinding(
            'https://example.org/catalog/private-marker?q=private-query',
            method: 'POST', requestParams: ['order' => 'private-order'], payload: 'private-marker',
        );
        $view = $this->analysis->view($finding);
        self::assertNull($view['fields']['endpoint']['value']);
        self::assertSame(['q', 'order'], $view['fields']['parameter']['value']);
        self::assertStringNotContainsString('private-', ReportRoundCatalog::json($view));
    }

    public function testGroupingUsesCurrentOperatorAssignments(): void
    {
        $fixture = new OperatorFixture();
        $fixture->now = new \DateTimeImmutable('-1 day');
        $db = $this->entityManager->getConnection();
        $this->migrate('20261126030000');
        try {
            $directory = self::getContainer()->get(OperatorDirectory::class);
            $owner = $fixture->operator($directory, 'example-owner', 'example.org');
            $directory->recordHost($owner, 'operator', $fixture->evidence('shop.example.org'));
            $shop = $this->create('https://shop.example.org/search?s=one', 'xss');
            $site = $this->create('https://example.org/search?s=one', 'xss');
            $unrelated = $this->create('https://other.example.org/search?s=one', 'xss');
            self::assertSame([
                'operator:'.$owner => [[$shop->getId()], [$site->getId()]],
                'host:other.example.org' => [[$unrelated->getId()]],
            ], $this->analysis->group([$shop, $site, $unrelated]));
        } finally {
            // The operator tests use their own database; clean up this fixture on the shared test connection.
            foreach (['pipeline_claim', 'pipeline_bundle', 'pipeline_member', 'operator_host',
                'disclosure_operator_revision', 'disclosure_operator', 'disclosure_evidence'] as $table) {
                $db->executeStatement('DROP TABLE '.$table);
            }
        }
    }

    public function testWorkerAndManualWriterUseTheSameFrozenSlots(): void
    {
        $this->migrateCribrum();
        foreach (['20261022000000', '20261124030000', '20261124040000'] as $version) {
            $this->migrate($version);
        }
        $finding = self::getContainer()->get(FindingService::class)
            ->createFinding('https://example.org/search?q=private-value', expectedEvidence: 'ANALYSIS');
        $run = (new RetestRun())->setFinding($finding)->setMode('browser')->setResult('still_vulnerable')
            ->setFinishedAt(new \DateTimeImmutable())->setRawResult([
                'proofContext' => WorkerProofResolver::captureContext($finding),
                'dialogEvents' => [['message' => 'ANALYSIS private evidence']],
            ]);
        $this->entityManager->persist($run);
        $this->entityManager->flush();
        self::assertSame('eligible', self::getContainer()->get(ReportProjectionService::class)->refresh($finding)['gate']);
        $analysis = $this->analysis->view($finding);
        self::assertMatchesRegularExpression('/^worker_proof:[a-f0-9]{64}$/', $analysis['fields']['evidence']['value']);
        self::assertStringNotContainsString('private evidence', ReportRoundCatalog::json($analysis));

        $rounds = self::getContainer()->get(ReportRoundService::class);
        $catalog = self::getContainer()->get(ReportRoundCatalog::class);
        $adapter = self::getContainer()->get(ReportRoundAdapter::class);
        $worker = self::getContainer()->get(ReportRoundWorker::class);
        $catalogHash = hash('sha256', ReportRoundCatalog::json($catalog->read()));
        $legacy = new ReportRoundService($this->entityManager->getConnection(), self::getContainer()->get(EmailPreparationService::class), $catalog, $adapter);
        $legacyId = $legacy->start($finding, (string) Uuid::v7(), 'en', $legacy->basis($finding, 'en')['hash'], ['dry-run'], null, false, false, $catalogHash);
        $legacyClaim = $worker->claim();
        self::assertArrayNotHasKey('finding_analysis', $legacyClaim['input']);
        self::assertSame($legacyClaim['input'], $rounds->manualContext($finding, $legacyId, 'en', null)['input']);
        self::assertSame('done', $worker->finish($legacyClaim, ['state' => 'done'])['state']);

        $source = $rounds->basis($finding, 'en');
        $id = $rounds->start($finding, (string) Uuid::v7(), 'en', $source['hash'], ['dry-run'], null, false, false, $catalogHash);
        $claim = $worker->claim();
        $slots = $claim['input']['finding_analysis'];
        self::assertSame(['feature'=>'Search', 'endpoint'=>'example.org/search', 'parameter'=>['q'], 'parameter_location'=>'/search', 'function_hint'=>'search'], $slots);
        $reviewSlots = ReportRoundService::modelInput($source['basis'], forReview: true)['finding_analysis'];
        self::assertSame('Confirmed', $reviewSlots['status']);
        self::assertStringContainsString('Cross_Site_Scripting_Prevention_Cheat_Sheet.html', $reviewSlots['fix']);
        self::assertStringContainsString('Copy parameter_location exactly when it is supported and use it as the sole location.', $claim['config']['instruction']);
        self::assertStringContainsString('A function_hint alone never establishes a function', $claim['config']['instruction']);
        self::assertStringContainsString('A field type alone does not establish a labelled search field.', $claim['config']['instruction']);
        $input = ReportRoundCatalog::json($claim['input']);
        foreach (['private-value', 'private evidence', 'worker_proof', 'finding_analysis_revision', $analysis['fields']['evidence']['value']] as $excluded) {
            self::assertStringNotContainsString($excluded, $input);
        }
        self::assertSame($claim['input'], $rounds->manualContext($finding, $id, 'en', null)['input']);

        $this->analysis->saveProposals($finding, $analysis['revision'], ['feature'=>'Site search','parameters'=>[],'additionalSuspicions'=>[]], 'en');
        self::assertSame($source['hash'], $rounds->basis($finding, 'en')['hash']);
        $this->analysis->decideProposal($finding, $this->analysis->view($finding)['revision'], 'feature', true, new UiTranslator('en'));
        self::assertNotSame($source['hash'], $rounds->basis($finding, 'en')['hash']);
        self::assertSame('stale', $worker->finish($claim, ['state' => 'done'])['state']);
        $this->analysis->correct($finding, $this->analysis->view($finding)['revision'], 'feature', '');
        self::assertSame(array_diff_key($reviewSlots, ['parameter_location'=>true, 'function_hint'=>true]), $rounds->basis($finding, 'en')['basis']['finding_analysis']);
        self::assertNotSame($source['hash'], $rounds->basis($finding, 'en')['hash']);
    }

    public function testExistingRoundKeepsItsBasisHashWhenTheWriterKeepsAFixedFilename(): void
    {
        foreach (['20261022000000', '20261124030000', '20261124040000'] as $version) $this->migrate($version);
        $container = self::getContainer();
        $url = 'https://example.org/v2/reisen/hotel.html';
        $finding = $container->get(FindingService::class)->createFinding($url, expectedEvidence: 'ANALYSIS');
        $run = (new RetestRun())->setFinding($finding)->setMode('browser')->setResult('still_vulnerable')
            ->setFinishedAt(new \DateTimeImmutable())->setRawResult([
                'proofContext' => WorkerProofResolver::captureContext($finding),
                'dialogEvents' => [['message' => 'ANALYSIS']],
            ]);
        $this->entityManager->persist($run);
        $this->entityManager->flush();
        self::assertSame('eligible', $container->get(ReportProjectionService::class)->refresh($finding)['gate']);

        $rounds = $container->get(ReportRoundService::class);
        $legacyBasis = $rounds->basis($finding, 'en')['basis'];
        // The original basis treated the leading v2 segment as a record and stored the page kind.
        $legacyBasis['finding_analysis']['page_title'] = 'Hotel';
        $legacyBasis['finding_analysis']['page_kind'] = 'content';
        $html = '<title>Hotel</title>';
        $container->get(CribrumObservationStore::class)->store($finding, [
            'schema'=>1, 'httpStatus'=>200, 'finalUrl'=>$url, 'contentType'=>'text/html',
            'redirectChain'=>[], 'headers'=>[], 'rawHtml'=>$html, 'rawHtmlBytes'=>strlen($html), 'rawHtmlTruncated'=>false,
            'domText'=>null, 'domTextBytes'=>null, 'domTextTruncated'=>false,
        ]);

        $roundId = (string) Uuid::v7();
        $serializedBasis = ReportRoundCatalog::json($legacyBasis);
        $legacyHash = hash('sha256', $serializedBasis);
        $this->entityManager->getConnection()->insert('ai_text_round', [
            'id'=>$roundId, 'finding_id'=>$finding->getId(), 'basis'=>$serializedBasis,
            'basis_hash'=>$legacyHash, 'state'=>'open', 'created_at'=>time(),
        ]);

        self::assertSame($legacyHash, $rounds->basis($finding, 'en')['hash']);
        $handoff = $rounds->manualContext($finding, $roundId, 'en', null);
        self::assertSame('/v2/reisen/hotel.html', $handoff['input']['finding_analysis']['parameter_location']);
        self::assertArrayNotHasKey('page_kind', $handoff['input']['finding_analysis']);
    }

    private function create(string $url, string $type = 'unclassified'): Finding
    {
        return self::getContainer()->get(FindingService::class)->createFinding($url, type: $type);
    }

    private function path(Finding $finding): string
    {
        return '/findings/'.$finding->getId();
    }

    private function migrate(string $version): void
    {
        require_once dirname(__DIR__).'/migrations/Version'.$version.'.php';
        $class = 'DoctrineMigrations\\Version'.$version;
        $db = $this->entityManager->getConnection();
        $migration = new $class($db, new NullLogger());
        $migration->up(new Schema());
        foreach ($migration->getSql() as $sql) {
            $db->executeStatement($sql->getStatement());
        }
    }

    private function request(string $path, array $data = []): Response
    {
        $request = Request::create($path, $data === [] ? 'GET' : 'POST', $data);
        $request->setSession($this->session);
        $response = self::$kernel->handle($request);
        self::$kernel->terminate($request, $response);
        return $response;
    }

    private function xpath(Response $response): \DOMXPath
    {
        $doc = new \DOMDocument();
        @$doc->loadHTML($response->getContent());
        return new \DOMXPath($doc);
    }

    private function fields(Response $response, string $selector): array
    {
        $fields = [];
        foreach ($this->xpath($response)->query($selector.'//input[@type="hidden"]') as $input) {
            $fields[$input->getAttribute('name')] = $input->getAttribute('value');
        }
        self::assertNotEmpty($fields, $selector.' should have form inputs.');
        return $fields;
    }
}
