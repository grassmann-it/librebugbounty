<?php

declare(strict_types=1);

namespace App\Tests;

use App\Command\DisclosureRetryCommand;
use App\Entity\{Finding, RetestRun};
use App\Service\{AiConnectionStore, AnthropicWebContactProvider, ContactResearchQueue, ContactRouteService, DisclosureBudget, DisclosureStageQueue,
    FindingService, OpenAiWebContactProvider, PublishedContactPage, ReportProjectionService, ReportRoundCatalog, SecurityTxtProvider, SettingsService,
    UiTranslator, WorkerProofResolver};
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class RefreshWebRetryTest extends DatabaseTestCase
{
    private const HOST = 'refresh.example.org';
    private const MODEL = 'gpt-6.2-sol';
    private const HAIKU = 'anthropic:'.AnthropicWebContactProvider::MODEL;
    private const OPENAI = 'openai:'.self::MODEL;

    private Connection $db;
    private DisclosureStageQueue $stages;
    private ContactResearchQueue $research;
    private CommandTester $retry;
    private array $models = [];
    private int $localStatus = 404;
    private string $localBody = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->db = $this->entityManager->getConnection();
        $this->db->executeStatement('DROP TABLE disclosure_stage_run');
        foreach (['20261022000000','20261124000000','20261124030000','20261124040000','20261124060000',
            '20261124070000','20261124080000','20261124100000','20261126020000','20261126030000','20261126160000',
            '20261126160200','20261127120000'] as $version) {
            require_once dirname(__DIR__).'/migrations/Version'.$version.'.php';
            $class = 'DoctrineMigrations\\Version'.$version;
            $migration = new $class($this->db, new NullLogger());
            $migration->up(new Schema());
            foreach ($migration->getSql() as $sql) {
                $this->db->executeStatement($sql->getStatement(), $sql->getParameters(), $sql->getTypes());
            }
        }

        $container = self::getContainer();
        $store = $container->get(AiConnectionStore::class);
        $store->connect('anthropic', 'fixture-anthropic-key');
        $store->connect('openai', 'fixture-openai-key', models:[self::MODEL], role:'writer');
        $store->assign('openai', self::MODEL, ['writer'], null,
            ['source'=>'Fixture','checked'=>'2026-11-26','currency'=>'USD','input'=>1000,'cached'=>1000,'output'=>1000],
            1000000, $store->connections()['openai']['generation']);

        $missing = new MockHttpClient(static fn (): MockResponse => new MockResponse('', ['http_code'=>404]));
        $web = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $model = json_decode($options['body'], true, flags:JSON_THROW_ON_ERROR)['model'];
            $this->models[] = $model;
            $usage = ['input_tokens'=>1000, 'output_tokens'=>200];
            $result = $model === AnthropicWebContactProvider::MODEL
                ? ['model'=>$model, 'role'=>'assistant', 'stop_reason'=>'end_turn',
                    'usage'=>$usage + ['server_tool_use'=>['web_search_requests'=>1]], 'content'=>[
                        ['type'=>'web_search_tool_result', 'content'=>[]], ['type'=>'text','text'=>'{"pages":[]}'],
                    ]]
                : ['model'=>$model, 'status'=>'completed', 'usage'=>$usage, 'output'=>[
                    ['type'=>'web_search_call', 'status'=>'completed'], ['type'=>'message', 'role'=>'assistant',
                        'content'=>[['type'=>'output_text', 'text'=>'{"pages":[]}']]],
                ]];
            return new MockResponse(ReportRoundCatalog::json($result));
        });
        $local = new MockHttpClient(fn (): MockResponse => new MockResponse($this->localBody,
            ['http_code'=>$this->localStatus, 'response_headers'=>['Content-Type: text/plain']]));
        $container->set(SecurityTxtProvider::class, new SecurityTxtProvider($local));
        $container->set(OpenAiWebContactProvider::class, new OpenAiWebContactProvider($web, new PublishedContactPage($missing),
            $store, db:$this->db, anthropic:new AnthropicWebContactProvider($web)));
        $this->stages = $container->get(DisclosureStageQueue::class);
        $this->research = $container->get(ContactResearchQueue::class);
        $command = new DisclosureRetryCommand($this->stages, new UiTranslator('en'));
        (new Application())->add($command);
        $this->retry = new CommandTester($command);
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            $this->db->executeStatement('DROP VIEW IF EXISTS lbb_disclosure_guard_v1');
            $this->db->executeStatement('DROP TRIGGER IF EXISTS disclosure_stage_release_claim');
            foreach (['pipeline_claim','pipeline_member','pipeline_bundle','operator_host','disclosure_operator_revision',
                'disclosure_operator','disclosure_evidence','disclosure_protection','legacy_import_membership',
                'legacy_import_entry','legacy_import_head','legacy_import_batch'] as $table) {
                $this->db->executeStatement('DROP TABLE IF EXISTS '.$table);
            }
        }
        parent::tearDown();
    }

    public function testRefreshWebRequiresNamedHostsAndResearchAgain(): void
    {
        $refresh = ['--refresh-web'=>true, '--dry-run'=>true];
        self::assertSame(Command::INVALID, $this->retry->execute($refresh + ['--reason'=>'research_again']));
        self::assertSame(Command::INVALID, $this->retry->execute($refresh + ['--reason'=>'writer_failed', '--host'=>[self::HOST]]));
        self::assertStringContainsString('--refresh-web requires --reason=research_again and at least one --host.', $this->retry->getDisplay());
    }

    public function testRefreshWebUsesTheNewRouteAndKeepsThePaidReceipt(): void
    {
        $finding = $this->waitForEvidence(self::HAIKU, 50000);
        $waiting = $this->currentRun($finding);
        $oldJob = $waiting['details']['research']['ai_web'];
        $oldLookup = $this->db->fetchOne('SELECT id FROM ai_web_domain_lookup');
        $oldSpend = $this->db->fetchAssociative('SELECT * FROM disclosure_spend WHERE id=?', [$oldLookup]);
        $this->useRoute(self::OPENAI);

        $options = ['--reason'=>'research_again', '--refresh-web'=>true, '--web-microusd'=>'100000'];
        self::assertSame(Command::SUCCESS, $this->retry->execute($options + ['--host'=>['other.example.org']]));
        self::assertStringContainsString('No runs qualify', $this->retry->getDisplay());
        self::assertSame(Command::SUCCESS, $this->retry->execute($options + ['--host'=>[self::HOST], '--dry-run'=>true]));
        self::assertStringContainsString(self::HOST, $this->retry->getDisplay());
        self::assertSame($waiting, $this->currentRun($finding));
        $this->confirm($options + ['--host'=>[self::HOST]]);

        $run = $this->currentRun($finding);
        self::assertSame([1, 'running', 100000], [$run['stage'], $run['state'], $run['details']['web']]);
        self::assertArrayNotHasKey('ai_web', $run['details']['research']);
        self::assertArrayNotHasKey('ai_web', $run['details']['summary']);
        $events = array_values(array_filter($run['history'], static fn (array $entry): bool => $entry['reason'] === 'refresh_web'));
        self::assertCount(1, $events);
        self::assertSame([$oldJob, $oldLookup], [$events[0]['lookup'], $events[0]['domainLookup']]);
        self::assertSame([AnthropicWebContactProvider::MODEL], $this->models);
        self::assertNull($this->stages->once(), 'The local lookup cooldown still applies.');
        $this->ageJob($waiting['details']['research']['security_txt']);
        $this->finishLocalLookup();
        $newJob = $this->currentRun($finding)['details']['research']['ai_web'];
        self::assertNotSame($oldJob, $newJob);
        self::assertSame(['job'=>$newJob, 'state'=>'completed'], $this->research->once());
        self::assertSame([AnthropicWebContactProvider::MODEL, self::MODEL], $this->models);
        self::assertSame(['anthropic','openai'], $this->db->fetchFirstColumn('SELECT provider FROM disclosure_spend ORDER BY rowid'));
        self::assertSame($oldSpend, $this->db->fetchAssociative('SELECT * FROM disclosure_spend WHERE id=?', [$oldLookup]));

        $this->stages->once();
        $this->stages->once();
        $app = new \Symfony\Bundle\FrameworkBundle\Console\Application(self::$kernel);
        $close = new CommandTester($app->find('app:stages:close-no-contact'));
        $target = ['--host'=>self::HOST, '--run-id'=>$run['id']];
        self::assertSame(Command::SUCCESS, $close->execute($target), $close->getDisplay());
        $preview = json_decode($close->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(Command::SUCCESS, $close->execute($target + ['--yes'=>true, '--revision'=>$preview['revision']]), $close->getDisplay());
        self::assertSame('no_contact', $this->currentRun($finding)['reason']);

        $reopen = new CommandTester($app->find('app:stages:reopen-contact'));
        $target = ['--host'=>self::HOST, '--case'=>$finding->getId()];
        self::assertSame(Command::SUCCESS, $reopen->execute($target), $reopen->getDisplay());
        $preview = json_decode($reopen->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(Command::SUCCESS, $reopen->execute($target + ['--yes'=>true, '--revision'=>$preview['revision']]), $reopen->getDisplay());
        self::assertSame('contact_decision', $this->currentRun($finding)['reason']);
    }

    public function testRefreshWebRequiresAllowRepeatAfterPlainRetryAndHonorsDomainLimit(): void
    {
        $finding = $this->waitForEvidence(self::OPENAI, 100000);
        $first = $this->currentRun($finding);
        $oldJob = $first['details']['research']['ai_web'];
        $options = ['--reason'=>'research_again', '--host'=>[self::HOST]];
        $this->confirm($options);
        self::assertSame($oldJob, $this->currentRun($finding)['details']['research']['ai_web']);
        $this->ageJob($first['details']['research']['security_txt']);
        $this->finishLocalLookup();
        $this->stages->once();
        $waiting = $this->currentRun($finding);
        self::assertSame('contact_choice_no_evidence', $waiting['details']['contactChoice']['issue']);

        $refresh = $options + ['--refresh-web'=>true];
        self::assertSame(Command::SUCCESS, $this->retry->execute($refresh));
        self::assertStringContainsString('No runs qualify', $this->retry->getDisplay());
        self::assertSame($waiting, $this->currentRun($finding));
        $this->confirm($refresh + ['--allow-repeat'=>true]);
        self::assertContains('allow_repeat', array_column($this->currentRun($finding)['history'], 'reason'));
        $this->ageJob($waiting['details']['research']['security_txt']);
        $this->finishLocalLookup();
        self::assertArrayNotHasKey('ai_web', $this->currentRun($finding)['details']['research'], 'The web cooldown still applies on the same route.');
        $this->ageJob($oldJob);
        $this->stages->once();
        self::assertSame('completed', $this->research->once()['state']);
        self::assertSame([self::MODEL, self::MODEL], $this->models, 'A current cached result is refreshed as well.');
        $this->stages->once();
        $this->stages->once();
        $waiting = $this->currentRun($finding);

        $oldReceipt = $this->db->fetchAssociative('SELECT * FROM ai_web_domain_lookup ORDER BY rowid LIMIT 1');
        foreach (['earlier-lookup-1', 'earlier-lookup-2'] as $id) {
            $this->db->insert('ai_web_domain_lookup', ['id'=>$id] + $oldReceipt);
        }
        $this->confirm($refresh + ['--allow-repeat'=>true]);
        $this->ageJob($waiting['details']['research']['security_txt']);
        $this->ageJob($waiting['details']['research']['ai_web']);
        $this->finishLocalLookup();
        self::assertSame('failed', $this->research->once()['state']);
        self::assertSame([self::MODEL, self::MODEL], $this->models);
        self::assertSame(4, (int)$this->db->fetchOne('SELECT SUM(reserved_credits) FROM ai_web_domain_lookup WHERE domain=?', [self::HOST]));
    }

    #[TestWith([503, '', 'error', 'contact_choice_no_evidence', 'contact_research_incomplete'])]
    #[TestWith([200, "Contact: https://refresh.example.org/report\n", 'invalid', 'security_txt_invalid', 'security_txt_invalid'])]
    public function testCloseNoContactRefusesAnUnsuccessfulLocalRefresh(int $httpStatus, string $body, string $outcome, string $issue, string $rejection): void
    {
        $finding = $this->waitForEvidence(self::HAIKU, 50000);
        $oldLocal = $this->currentRun($finding)['details']['research']['security_txt'];
        $this->useRoute(self::OPENAI);
        $this->confirm(['--reason'=>'research_again', '--refresh-web'=>true, '--web-microusd'=>'100000', '--host'=>[self::HOST]]);
        $this->localStatus = $httpStatus;
        $this->localBody = $body;
        $this->ageJob($oldLocal);

        self::assertNotNull($this->stages->once());
        self::assertSame('failed', $this->research->once()['state']);
        $this->stages->once();
        self::assertSame('completed', $this->research->once()['state']);
        $this->stages->once();
        $this->stages->once();
        $before = $this->currentRun($finding);
        self::assertSame([2, 'waiting', 'contact_decision', $issue],
            [$before['stage'], $before['state'], $before['reason'], $before['details']['contactChoice']['issue']]);
        self::assertSame($outcome, $before['details']['summary']['security_txt']['state']);
        self::assertSame('not_found', $before['details']['summary']['ai_web']['state']);
        if ($outcome === 'invalid') {
            $result = json_decode($this->db->fetchOne('SELECT result FROM contact_discovery WHERE id=?',
                [$before['details']['research']['security_txt']]), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame([['channel'=>'web', 'value'=>'https://'.self::HOST.'/report']], $result['contacts']);
            self::assertNull($result['expires']);
        }

        $app = new \Symfony\Bundle\FrameworkBundle\Console\Application(self::$kernel);
        $close = new CommandTester($app->find('app:stages:close-no-contact'));
        self::assertSame(Command::FAILURE, $close->execute(['--host'=>self::HOST, '--run-id'=>$before['id']]), $close->getDisplay());
        self::assertSame($rejection, json_decode($close->getDisplay(), true, flags: JSON_THROW_ON_ERROR)['status']);
        self::assertSame($before, $this->currentRun($finding));
    }

    public function testLookupCompletedDuringRefreshIsReused(): void
    {
        $finding = $this->waitForEvidence(self::OPENAI, 100000);
        $waiting = $this->currentRun($finding);
        $this->confirm(['--reason'=>'research_again', '--host'=>[self::HOST], '--refresh-web'=>true]);
        // Another worker completes a lookup for this host while the stage waits for its cooldown.
        $receipt = $this->db->fetchAssociative('SELECT * FROM ai_web_domain_lookup');
        $this->db->insert('ai_web_domain_lookup', ['id'=>'concurrent-lookup'] + $receipt);
        $this->ageJob($waiting['details']['research']['security_txt']);
        $this->ageJob($waiting['details']['research']['ai_web']);
        $this->finishLocalLookup();
        $job = $this->research->once();
        self::assertSame('completed', $job['state']);
        self::assertSame([self::MODEL], $this->models);
        self::assertSame('concurrent-lookup', $this->db->fetchOne(
            "SELECT json_extract(result,'$.metadata.cached_from') FROM contact_discovery WHERE id=?", [$job['job']]));
    }

    public function testContactSelectedDuringRefreshIsPreserved(): void
    {
        $finding = $this->waitForEvidence(self::OPENAI, 100000);
        $this->confirm(['--reason'=>'research_again', '--host'=>[self::HOST], '--refresh-web'=>true]);
        $routes = self::getContainer()->get(ContactRouteService::class);
        $routes->save($finding, ['mode'=>'manual', 'revision'=>'none', 'channel'=>'email', 'destination'=>'security@'.self::HOST]);
        $route = $routes->state($finding);
        $this->stages->once();
        $this->stages->once();
        self::assertSame($route['selected'], $routes->state($finding)['selected']);
        self::assertNull($this->research->once());
        self::assertSame([self::MODEL], $this->models);
    }

    public function testRaisingBudgetDoesNotRefreshAnUnconfirmedRun(): void
    {
        $first = $this->waitForEvidence(self::OPENAI, 100000);
        $otherHost = 'other.example.net';
        $other = $this->waitForEvidence(self::OPENAI, 100000, $otherHost);
        $id = $this->currentRun($other)['id'];
        $this->db->update('disclosure_stage_run', ['state'=>'running'], ['id'=>$id]);
        $question = $this->createMock(QuestionHelper::class);
        $question->method('getName')->willReturn('question');
        $question->expects(self::once())->method('ask')->willReturnCallback(function () use ($id): bool {
            $this->db->update('disclosure_stage_run', ['state'=>'waiting'], ['id'=>$id]);
            return true;
        });
        $command = new DisclosureRetryCommand($this->stages, new UiTranslator('en'));
        $app = new Application();
        $app->getHelperSet()->set($question);
        $app->add($command);
        $status = (new CommandTester($command))->execute(['--reason'=>'research_again', '--host'=>[self::HOST, $otherHost],
            '--refresh-web'=>true, '--web-microusd'=>'150000']);
        self::assertSame(Command::FAILURE, $status);
        foreach ([$first, $other] as $finding) {
            $run = $this->currentRun($finding);
            self::assertSame(['waiting', 100000], [$run['state'], $run['details']['web']]);
        }
    }

    private function waitForEvidence(string $route, int $webBudget, string $host = self::HOST): Finding
    {
        $this->useRoute($route);
        $container = self::getContainer();
        $service = $container->get(FindingService::class);
        $evidence = 'die bestätigte Fundstelle';
        $finding = $service->createFinding('https://'.$host.'/', type:'unclassified', expectedEvidence:$evidence);
        $proof = (new RetestRun())->setFinding($finding)->setMode('browser')->setResult('still_vulnerable')
            ->setFinishedAt(new \DateTimeImmutable())->setRawResult(['proofContext'=>WorkerProofResolver::captureContext($finding),
                'dialogEvents'=>[['message'=>$evidence]]]);
        $this->entityManager->persist($proof);
        $this->entityManager->flush();
        $service->assess($finding, 'confirmed');
        self::assertSame('eligible', $container->get(ReportProjectionService::class)->refresh($finding)['gate']);
        $budget = $container->get(DisclosureBudget::class)->create(25000000);
        $this->stages->enqueue($finding, 4, ['web_microusd'=>$webBudget, 'hunter_credits'=>0], $budget, 'pilot-refresh-web');
        $this->stages->change($finding->getId(), 'advance');
        $this->finishLocalLookup();
        self::assertSame('completed', $this->research->once()['state']);
        $this->stages->once();
        $this->stages->once();
        $run = $this->currentRun($finding);
        self::assertSame('contact_choice_no_evidence', $run['details']['contactChoice']['issue']);
        self::assertSame('not_found', $run['details']['summary']['ai_web']['state']);
        return $finding;
    }

    private function finishLocalLookup(): void
    {
        self::assertNotNull($this->stages->once());
        self::assertSame('completed', $this->research->once()['state']);
        $this->stages->once();
    }

    private function useRoute(string $route): void
    {
        self::getContainer()->get(SettingsService::class)->save([OpenAiWebContactProvider::SETTING=>$route]);
    }

    private function confirm(array $options): void
    {
        $this->retry->setInputs(['y']);
        self::assertSame(Command::SUCCESS, $this->retry->execute($options), $this->retry->getDisplay());
        self::assertStringContainsString('Requeued 1 runs.', $this->retry->getDisplay());
    }

    private function currentRun(Finding $finding): array
    {
        return $this->stages->current($finding->getId());
    }

    private function ageJob(string $id): void
    {
        $this->db->update('contact_research_job', ['created_at'=>(new \DateTimeImmutable('-2 minutes'))->format('Y-m-d H:i:s')], ['id'=>$id]);
    }
}
