<?php

declare(strict_types=1);

namespace App\Tests;

use App\Controller\ReportRoundManualController;
use App\Entity\{Finding, RetestRun};
use App\Mcp\{McpFault, McpJobs, McpStageJobs};
use App\Repository\FindingRepository;
use App\Service\{AiConnectionStore, AiModelPromptStore, ContactResearchQueue, ContactRouteService, ContactSelection, CribrumObservationStore,
    DisclosureBudget, DisclosureStageQueue, FindingAnalysisSuggestion, FindingService, HunterContactProvider, OpenAiWebContactProvider, PublishedContactPage, ReportProjectionService,
    ReportRoundCatalog, ReportRoundJobHandoff, ReportRoundAdapter, ReportRoundService, ReportRoundWorker, SettingsService, StageMcpRoutes,
    UiTranslator, WorkerProofResolver, WorkflowCostLedger};
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\{Request, RequestStack, Response};
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Process\{InputStream, Process};
use Symfony\Component\Security\Csrf\CsrfTokenManager;
use Symfony\Component\Security\Csrf\TokenStorage\SessionTokenStorage;
use Symfony\Component\Uid\Uuid;

final class McpWorkerTest extends KernelTestCase
{
    private const MARKER = 'MCP_WORKER_PROMPT_FIXTURE';
    private const ANSWER = ['subject'=>'Report', 'opening'=>'A report is available for your review.', 'closing'=>'Thank you for your time.'];
    private const MODERN = ['_meta'=>['io.modelcontextprotocol/protocolVersion'=>'2026-07-28']];
    private const WRITER = 'claude-sonnet-fixture';
    private const REVIEWER = 'claude-opus-fixture';

    private string $root;
    private array $env;
    private array $processes = [];
    private int $id = 0;
    private Connection $db;
    private EntityManagerInterface $entities;
    private ReportRoundService $rounds;
    private Session $browserSession;

    protected function setUp(): void
    {
        $this->root = APP_TEST_ROOT.'/mcp-worker-'.bin2hex(random_bytes(5));
        mkdir($this->root, 0700);
        $this->env = [
            'DATABASE_URL'=>'sqlite:///'.$this->root.'/test.sqlite',
            'EVIDENCE_STORAGE_DIR'=>$this->root.'/artifacts', 'AI_SETUP_DIR'=>$this->root.'/ai',
            'LBB_MCP_DIRECTORY'=>$this->root, 'LBB_MCP_TOKEN'=>false, 'LBB_MCP_TOKEN_FILE'=>false,
            'LBB_MCP_RUNTIME'=>'local',
        ];
        foreach (['DATABASE_URL','EVIDENCE_STORAGE_DIR','AI_SETUP_DIR'] as $name) {
            $_ENV[$name] = $_SERVER[$name] = $this->env[$name];
        }
        (new Process([PHP_BINARY, '-d', 'extension=pdo_sqlite', '-d', 'extension=intl',
            'bin/console', 'doctrine:migrations:migrate', '-n'], dirname(__DIR__), $this->env))->mustRun();
        self::bootKernel();
        $container = self::getContainer();
        $this->entities = $container->get(EntityManagerInterface::class);
        $this->db = $this->entities->getConnection();
        self::assertSame($this->root.'/test.sqlite', $this->db->getParams()['path']);
        $store = $container->get(AiConnectionStore::class);
        $store->connect('claude', '');
        $generation = $store->connections()['claude']['generation'];
        $store->import('claude', [self::WRITER, self::REVIEWER], $generation);
        $store->assign('claude', self::WRITER, ['writer'], self::MARKER, null, null, $generation);
        $store->assign('claude', self::REVIEWER, ['reviewer'], 'Review the wording.', null, null, $generation);
        $this->rounds = $container->get(ReportRoundService::class);
        $this->browserSession = new Session(new MockArraySessionStorage());
        $this->configure('worker-a', 'worker');
        $this->configure('worker-b', 'worker', ['lease_seconds'=>90]);
        $this->configure('read', 'read');
    }

    protected function tearDown(): void
    {
        foreach ($this->processes as [$process, $input]) {
            $input->close();
            $process->stop();
        }
        if (isset($this->entities)) $this->entities->close();
        parent::tearDown();
        foreach (['DATABASE_URL'=>'database.sqlite', 'AI_SETUP_DIR'=>'ai-setup', 'EVIDENCE_STORAGE_DIR'=>'artifacts'] as $key => $suffix) {
            $value = APP_TEST_ROOT.'/'.$suffix;
            $_SERVER[$key] = $_ENV[$key] = $key === 'DATABASE_URL' ? 'sqlite:///'.$value : $value;
        }
    }

    public function testClaimsAreAtomicBoundedAndFencedByClientAndExpiry(): void
    {
        [$finding, $writer] = $this->queue('old');
        [, $next] = $this->queue('next');
        $this->db->update('ai_text_job', ['created_at'=>1], ['id'=>$writer]);
        $this->db->update('ai_text_job', ['created_at'=>2], ['id'=>$next]);
        $this->start('worker-a');
        $this->start('worker-b');

        self::assertSame('invalid_arguments', $this->call('worker-a', 'claim', ['role'=>'writer','limit'=>2])['code']);
        self::assertSame('no_job', $this->call('worker-a', 'claim', ['role'=>'reviewer'])['status']);
        $this->sendCall('worker-a', 'claim', ['role'=>'writer']);
        $this->sendCall('worker-b', 'claim', ['role'=>'writer']);
        $a = $this->receive('worker-a')['result']['structuredContent'];
        $b = $this->receive('worker-b')['result']['structuredContent'];
        self::assertSame('claimed', $a['status'], self::json($a));
        self::assertSame('claimed', $b['status'], self::json($b));
        self::assertEqualsCanonicalizing([$writer,$next], [$a['job_id'],$b['job_id']]);
        self::assertEqualsWithDelta(time() + 600, strtotime($a['lease_expires_at']), 4);
        self::assertEqualsWithDelta(time() + 90, strtotime($b['lease_expires_at']), 4);
        self::assertSame('no_job', $this->call('worker-a', 'claim', ['role'=>'writer'])['status']);
        $internal = self::getContainer()->get(ReportRoundWorker::class);
        self::assertFalse($internal->pending());
        self::assertNull($internal->claim());

        $lease = array_intersect_key($a, ['job_id'=>true, 'lease'=>true]);
        self::assertSame('lease_stale', $this->call('worker-b', 'heartbeat', $lease)['code']);
        self::assertSame('lease_stale', $this->call('worker-a', 'submit', ['job_id'=>$b['job_id'], 'lease'=>$a['lease'],
            'answer'=>self::ANSWER])['code']);
        $this->db->update('mcp_job_lease', ['expires_at'=>time()+5], ['job_id'=>$a['job_id']]);
        $heartbeat = $this->call('worker-a', 'heartbeat', $lease);
        self::assertSame('renewed', $heartbeat['status']);
        self::assertEqualsWithDelta(time() + 600, strtotime($heartbeat['lease_expires_at']), 4);
        $this->db->update('mcp_job_lease', ['expires_at'=>time()-1], ['job_id'=>$a['job_id']]);
        self::assertSame('lease_stale', $this->call('worker-a', 'submit', $lease + ['answer'=>self::ANSWER])['code']);
        self::assertSame('lease_stale', $this->call('worker-a', 'heartbeat', $lease)['code']);
        $reclaimed = $this->call('worker-b', 'claim', ['role'=>'writer']);
        self::assertSame($a['job_id'], $reclaimed['job_id']);
        self::assertNotSame($a['lease'], $reclaimed['lease']);
        $released = array_intersect_key($reclaimed, $lease);
        self::assertSame('released', $this->call('worker-b', 'release', $released + ['reason'=>'Deferred'])['status']);
        self::assertSame('lease_stale', $this->call('worker-b', 'release', $released + ['reason'=>'Deferred'])['code']);
        $claim = $this->call('worker-a', 'claim', ['role'=>'writer']);
        self::assertSame($released['job_id'], $claim['job_id']);

        $actualFinding = $claim['job_id'] === $writer ? $finding->getId() : $this->db->fetchOne(
            'SELECT r.finding_id FROM ai_text_round r JOIN ai_text_job j ON r.id=j.round_id WHERE j.id=?', [$claim['job_id']]);
        $this->db->update('finding', ['payload'=>'changed test basis'], ['id'=>$actualFinding]);
        self::assertSame('handoff_changed', $this->call('worker-a', 'submit', array_intersect_key($claim, $lease) + ['answer'=>self::ANSWER])['code']);
    }

    public function testSubmissionSharesBrowserHandoffAndPreservesReviewDependenciesAndAudit(): void
    {
        [$finding, $writer, $review, $revision] = $this->queue('submit', withReview: true, checkUnapproved: true);
        $manual = $this->browser($finding, $writer);
        self::assertSame(200, $manual->getStatusCode(), $manual->getContent());
        $doc = new \DOMDocument();
        @$doc->loadHTML('<?xml encoding="UTF-8">'.$manual->getContent());
        $browserPrompt = (new \DOMXPath($doc))->query('//textarea[@readonly]')->item(0)->textContent;
        $this->start('worker-a');
        $tools = $this->request('worker-a', 'tools/list')['result']['tools'];
        self::assertSame(['lbb_job_claim','lbb_job_heartbeat','lbb_job_submit','lbb_job_release'], array_column($tools, 'name'));
        self::assertFalse($tools[0]['annotations']['readOnlyHint']);
        self::assertSame('no_job', $this->call('worker-a', 'claim', ['role'=>'reviewer'])['status']);
        $claim = $this->call('worker-a', 'claim', ['role'=>'writer']);
        self::assertSame($writer, $claim['job_id'], self::json($claim));
        self::assertSame(self::WRITER, $claim['suggested_model']);
        self::assertSame($browserPrompt, $claim['prompt']);
        self::assertStringContainsString(self::MARKER, $claim['prompt']);
        self::assertSame(409, $this->browser($finding, $writer)->getStatusCode());
        $lease = array_intersect_key($claim, ['job_id'=>true,'lease'=>true]);
        self::assertSame('invalid_answer', $this->call('worker-a', 'submit', $lease + ['answer'=>['verdict'=>'approved','feedback'=>'']])['code']);
        self::assertSame('answer_too_large', $this->call('worker-a', 'submit', $lease + ['answer'=>str_repeat('z', 65537)])['code']);
        self::assertSame('submitted', $this->call('worker-a', 'submit', $lease + ['answer'=>self::ANSWER])['status']);
        self::assertSame('lease_stale', $this->call('worker-a', 'submit', $lease + ['answer'=>self::ANSWER])['code']);
        $row = $this->db->fetchAssociative('SELECT state,result FROM ai_text_job WHERE id=?', [$writer]);
        self::assertSame('done', $row['state']);
        self::assertEquals(self::ANSWER, json_decode($row['result'], true, flags: JSON_THROW_ON_ERROR));

        $claim = $this->call('worker-a', 'claim', ['role'=>'reviewer']);
        self::assertSame($review, $claim['job_id']);
        self::assertSame(self::REVIEWER, $claim['suggested_model']);
        self::assertStringContainsString(self::ANSWER['opening'], $claim['prompt']);
        self::assertSame('submitted', $this->call('worker-a', 'submit', array_intersect_key($claim, $lease)
            + ['answer'=>'{"verdict":"approved","feedback":""}'])['status']);
        self::assertSame('approved', $this->db->fetchOne("SELECT json_extract(result,'$.verdict') FROM ai_text_job WHERE id=?", [$review]));
        self::assertSame('not_requested', $this->db->fetchOne('SELECT state FROM ai_text_job WHERE id=?', [$revision]));
        self::assertSame('no_job', $this->call('worker-a', 'claim', ['role'=>'writer'])['status']);
        $costs = iterator_to_array(self::getContainer()->get(WorkflowCostLedger::class)->entries());
        self::assertCount(2, $costs);
        foreach ($costs as $cost) {
            self::assertSame(1, (int)$cost['subscription']);
            self::assertSame(0, (int)$cost['charged']);
        }
        self::assertSame(['worker-a','worker-a'], $this->db->fetchFirstColumn('SELECT client FROM mcp_budget'));
        self::assertSame([$claim['session_id']], $this->db->fetchFirstColumn('SELECT DISTINCT session FROM mcp_budget'));

        $this->configure('read', 'read', ['workspace_costs'=>true]);
        $this->start('read', 'read');
        $summary = $this->request('read', 'tools/call', ['name'=>'lbb_cost_summary', 'arguments'=>[
            'from'=>gmdate('Y-m-d\TH:i:s\Z', time() - 300), 'until'=>gmdate('Y-m-d\TH:i:s\Z', time() + 300),
            'group_by'=>'client',
        ]])['result']['structuredContent'];
        self::assertSame(['charged_microusd'=>0, 'reserved_open_microusd'=>0, 'unknown_count'=>0], $summary['groups']['worker-a']);
        $read = $this->request('read', 'tools/list');
        self::assertNotContains('lbb_job_claim', array_column($read['result']['tools'], 'name'));
        self::assertSame(-32602, $this->request('read', 'tools/call', ['name'=>'lbb_job_claim','arguments'=>['role'=>'writer']])['error']['code']);
        $case = $this->request('read', 'tools/call', ['name'=>'lbb_case_get','arguments'=>['case_id'=>$finding->getId(), 'view'=>'draft']]);
        self::assertStringNotContainsString(self::MARKER, self::json($case));
        self::assertStringNotContainsString(self::ANSWER['opening'], self::json($case));

        $audit = new \PDO('sqlite:'.$this->root.'/audit.sqlite');
        $events = $audit->query("SELECT * FROM event WHERE tool='lbb_job_submit' AND result<>'received' ORDER BY seq")->fetchAll(\PDO::FETCH_ASSOC);
        self::assertSame(['invalid_answer','answer_too_large','submitted','lease_stale','submitted'], array_column($events, 'result'));
        foreach ($events as $event) {
            self::assertSame('worker-a', $event['client']);
            self::assertSame($claim['session_id'], $event['session']);
            self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $event['input_hash']);
        }
        $contents = file_get_contents($this->root.'/audit.sqlite');
        self::assertStringNotContainsString(self::MARKER, $contents);
        self::assertStringNotContainsString(self::ANSWER['opening'], $contents);
        self::assertStringNotContainsString($claim['lease'], $contents);
        $this->configure('worker-a', 'worker', ['revoked'=>true]);
        self::assertSame(-32000, $this->request('worker-a', 'tools/list')['error']['code']);
    }

    public function testBrowserCanSubmitAnUnleasedJob(): void
    {
        [$finding, $writer] = $this->queue('browser');
        $page = $this->browser($finding, $writer);
        self::assertSame(200, $page->getStatusCode());
        $doc = new \DOMDocument();
        @$doc->loadHTML('<?xml encoding="UTF-8">'.$page->getContent());
        $fields = [];
        foreach ((new \DOMXPath($doc))->query('//form[@method="post"]//input[@type="hidden"]') as $field) {
            $fields[$field->getAttribute('name')] = $field->getAttribute('value');
        }
        self::assertSame(403, $this->browser($finding, $writer, ['handoff'=>str_repeat('0', 64)] + $fields)->getStatusCode());
        self::assertSame(409, $this->browser($finding, $writer, $fields + ['answer'=>'{}'])->getStatusCode());
        self::assertSame(303, $this->browser($finding, $writer, $fields + ['answer'=>self::json(self::ANSWER)])->getStatusCode());
        self::assertSame('done', $this->db->fetchOne('SELECT state FROM ai_text_job WHERE id=?', [$writer]));
    }

    public function testStageUsesCliDefaultsAndConsumesAFullReview(): void
    {
        [$finding, $run] = $this->queueStageWriter('stage');
        $this->start('worker-a');
        $this->submitStageWriter($run['details']['writer']);
        $review = $this->queueStageReview($finding)['details']['review'];
        $this->approveStageReview($finding, $review);
    }

    public function testWriterRouteOverrideKeepsStageReviewerAvailableInBrowserAndMcp(): void
    {
        [$finding, $run] = $this->queueStageWriter('writer-override', 'dry-run');
        self::assertSame(['profile'=>'dry-run', 'round'=>$run['details']['round']],
            array_intersect_key($run['details']['writerRouteOverride'], ['profile'=>true, 'round'=>true]));
        $worker = self::getContainer()->get(ReportRoundWorker::class);
        self::assertSame('done', $worker->once()['state'] ?? null);
        $run = $this->queueStageReview($finding);
        self::assertSame('dry-run', $run['details']['writerRouteOverride']['profile']);
        self::assertFalse($worker->pending());
        self::assertSame(200, $this->browser($finding, $run['details']['review'])->getStatusCode());

        $this->start('worker-a');
        $this->approveStageReview($finding, $run['details']['review']);
    }

    public function testStaleCliReviewerAssignmentReachesStageRecovery(): void
    {
        [$finding, $run] = $this->queueStageWriter('reviewer-changed');
        $this->start('worker-a');
        $this->submitStageWriter($run['details']['writer']);
        $oldReview = $this->queueStageReview($finding)['details']['review'];

        $container = self::getContainer();
        $store = $container->get(AiConnectionStore::class);
        $connection = $store->connections()['claude'];
        $store->removeRoleModel('claude', self::REVIEWER, 'reviewer', $connection['assignmentRevision']);
        $worker = $container->get(ReportRoundWorker::class);
        self::assertTrue($worker->pending());
        self::assertNull($worker->once());
        self::assertSame('config_changed', $this->db->fetchOne('SELECT state FROM ai_text_job WHERE id=?', [$oldReview]));
        self::assertSame('no_job', $this->call('worker-a', 'claim', ['role'=>'reviewer'])['status']);

        $stages = $container->get(DisclosureStageQueue::class);
        $stages->once();
        $run = $stages->current($finding->getId());
        self::assertSame([4, 'blocked', 'route_reviewer'], [$run['stage'], $run['state'], $run['reason']], self::json($run));

        $store->assign('claude', self::WRITER, ['reviewer'], null, null, null, $connection['generation']);
        $container->get(SettingsService::class)->save(['ai.manual.reviewer'=>AiConnectionStore::profileId('claude', self::WRITER)]);
        $stages->change($finding->getId(), 'advance', revision: DisclosureStageQueue::revision($run));
        $stages->once();
        $replacement = $stages->current($finding->getId())['details']['review'];
        self::assertNotSame($oldReview, $replacement);
        $this->approveStageReview($finding, $replacement);
    }

    public function testChangingTheStageWriterRouteInvalidatesAnExistingCliLease(): void
    {
        [$finding, $run] = $this->queueStageWriter('writer-changed');
        $this->start('worker-a');
        $old = $this->call('worker-a', 'claim', ['role'=>'writer']);
        self::assertSame($run['details']['writer'], $old['job_id'], self::json($old));

        $container = self::getContainer();
        $container->get(SettingsService::class)->save(['ai.round.writer'=>'dry-run']);
        $worker = $container->get(ReportRoundWorker::class);
        self::assertTrue($worker->pending());
        self::assertNull($worker->once());
        self::assertSame('config_changed', $this->db->fetchOne('SELECT state FROM ai_text_job WHERE id=?', [$old['job_id']]));
        self::assertFalse($this->db->fetchOne('SELECT 1 FROM mcp_job_lease WHERE job_id=?', [$old['job_id']]));
        self::assertSame('lease_stale', $this->call('worker-a', 'heartbeat', array_intersect_key($old, ['job_id'=>true, 'lease'=>true]))['code']);

        $stages = $container->get(DisclosureStageQueue::class);
        $stages->once();
        $run = $stages->current($finding->getId());
        self::assertSame([3, 'blocked', 'route_writer'], [$run['stage'], $run['state'], $run['reason']], self::json($run));
        $stages->change($finding->getId(), 'advance', revision: DisclosureStageQueue::revision($run));
        $stages->once();
        self::assertSame('done', $worker->once()['state'] ?? null);
        $review = $this->queueStageReview($finding)['details']['review'];
        $this->approveStageReview($finding, $review);
    }

    public function testResearchAndContactCanFeedWriterAndReviewerWithoutApiKeys(): void
    {
        [$finding, $stages, $job] = $this->queueStageResearch('stage-research');
        $hostname = 'stage-research.example.org';
        $source = 'https://'.$hostname.'/contact';
        $http = new MockHttpClient(static function (string $method, string $url) use ($source): MockResponse {
            self::assertSame(['GET', $source], [$method, $url]);
            return new MockResponse('<h1>Disclosure contact</h1><p>Use this form to contact Fixture Ltd.</p><form><textarea></textarea></form>',
                ['response_headers'=>['content-type: text/html']]);
        });
        $container = self::getContainer();
        $queue = $container->get(ContactResearchQueue::class);
        $jobs = $this->researchJobs($http);
        $grant = ['client'=>'worker-a', 'lease_seconds'=>90];
        $claim = $jobs->call('lbb_job_claim', ['role'=>'research'], $grant, 'test-session', 'research-claim');
        self::assertSame(['claimed', $job, $hostname, 'en', 'web_research'],
            [$claim['status'], $claim['job_id'], $claim['hostname'], $claim['language'], $claim['kind']]);
        self::assertStringContainsString('Use one web search restricted to the official domain.', $claim['prompt']);
        self::assertFalse($queue->pending());
        self::assertNull($queue->once());
        self::assertSame('no_job', $jobs->call('lbb_job_claim', ['role'=>'research'], ['client'=>'worker-b'] + $grant,
            'test-session', 'research-second-claim')['status']);

        $lease = array_intersect_key($claim, ['job_id'=>true, 'lease'=>true]);
        $this->db->update('mcp_job_lease', ['expires_at'=>time()+5], ['job_id'=>$job]);
        $heartbeat = $jobs->call('lbb_job_heartbeat', $lease, $grant, 'test-session', 'research-heartbeat');
        self::assertGreaterThan(time()+60, strtotime($heartbeat['lease_expires_at']));
        $this->db->update('mcp_job_lease', ['expires_at'=>time()-1], ['job_id'=>$job]);
        $this->assertWorkerFault('lease_stale', fn () => $jobs->call('lbb_job_heartbeat', $lease, $grant, 'test-session', 'stale-heartbeat'));
        $reclaimed = $jobs->call('lbb_job_claim', ['role'=>'research'], $grant, 'test-session', 'research-reclaim');
        self::assertSame($job, $reclaimed['job_id']);
        self::assertNotSame($claim['lease'], $reclaimed['lease']);
        $lease = array_intersect_key($reclaimed, $lease);

        $valid = ['source'=>$source, 'operator'=>'Fixture Ltd.', 'email'=>'', 'person'=>'', 'role'=>'', 'form'=>true,
            'quote'=>'Use this form to contact Fixture Ltd.'];
        $report = ['queries'=>['site:'.$hostname.' contact'], 'result_urls'=>[$source],
            'checked_pages'=>[['url'=>$source,'outcome'=>'fetched']]];
        $submit = fn (array $pages): array => $jobs->call('lbb_job_submit',
            $lease + ['answer'=>self::json(['pages'=>$pages, 'search_report'=>$report])],
            $grant, 'test-session', 'research-submit');
        $this->assertWorkerFault('invalid_answer', fn () => $submit([['source'=>'https://offsite.example.org/contact'] + $valid]));
        $this->assertWorkerFault('invalid_answer', fn () => $submit([$valid, $valid, $valid]));
        self::assertSame(0, $http->getRequestsCount());
        $this->assertWorkerFault('invalid_answer', fn () => $submit([['quote'=>'Invented quote'] + $valid]));
        $this->assertWorkerFault('invalid_answer', fn () => $submit([['email'=>'unpublished@'.$hostname] + $valid]));
        self::assertFalse($this->db->fetchOne('SELECT result FROM contact_discovery WHERE id=?', [$job]));
        self::assertSame('submitted', $submit([$valid])['status']);
        $result = json_decode($this->db->fetchOne('SELECT result FROM contact_discovery WHERE id=? AND provider=?', [$job, 'ai_web']),
            true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($source, $result['contacts'][0]['value']);
        self::assertSame($source, $result['contacts'][0]['ai_web']['source']);
        self::assertSame('Fixture Ltd.', $result['metadata']['operators'][0]['name']);
        self::assertSame(0, $result['metadata']['cost_microusd']);
        self::assertSame(0, (int)$this->db->fetchOne('SELECT COUNT(*) FROM ai_web_domain_lookup'));

        $stages->once();
        $stages->once();
        $this->start('worker-a');
        $contact = $this->call('worker-a', 'claim', ['role'=>'contact']);
        self::assertSame('contact_choice', $contact['kind'] ?? null, self::json($contact));
        self::assertStringContainsString('Choose a published reporting contact', $contact['prompt']);
        self::assertStringContainsString($source, $contact['prompt']);
        $answer = ['primary'=>['address'=>$source, 'channel'=>'form', 'sourceRef'=>$job.':0',
            'rationale'=>'The official contact page publishes a contact form.'], 'alternatives'=>[], 'cc'=>[], 'confidence'=>0.95];
        $contactLease = array_intersect_key($contact, $lease);
        $wrong = $answer;
        $wrong['primary']['address'] = 'https://wrong.example.org/contact';
        self::assertSame('invalid_answer', $this->call('worker-a', 'submit', $contactLease + ['answer'=>$wrong])['code']);
        self::assertNull($container->get(ContactRouteService::class)->state($finding)['selected']);
        self::assertSame('submitted', $this->call('worker-a', 'submit', $contactLease + ['answer'=>$answer])['status']);
        self::assertSame($source, $container->get(ContactRouteService::class)->state($finding)['selected']['destination']);
        $stages->once();
        $stages->once();
        $writer = $stages->current($finding->getId())['details']['writer'];
        $this->submitStageWriter($writer);
        $this->approveStageReview($finding, $this->queueStageReview($finding)['details']['review']);
        self::assertSame(4, (int)$this->db->fetchOne('SELECT COUNT(*) FROM disclosure_spend WHERE mcp_booked_at IS NOT NULL AND reserved=0 AND charged=0'));
    }

    public function testEmptyResearchRequiresAReportAndReadableOfficialContactEvidence(): void
    {
        [, , $job] = $this->queueStageResearch('research-miss');
        $hostname = 'research-miss.example.org';
        $contact = 'https://'.$hostname.'/en/contact';
        $imprint = 'https://'.$hostname.'/impressum';
        $requests = [];
        $status = 503;
        $http = new MockHttpClient(static function (string $method, string $url) use (&$requests, &$status): MockResponse {
            $requests[] = [$method, $url];
            return new MockResponse('<h1>Fixture Ltd.</h1><p>Our office is open on weekdays.</p>',
                ['http_code'=>$status, 'response_headers'=>['content-type: text/html']]);
        });
        $jobs = $this->researchJobs($http);
        $grant = ['client'=>'worker-a', 'lease_seconds'=>90];
        $claim = $jobs->call('lbb_job_claim', ['role'=>'research'], $grant, 'test-session', 'miss-claim');
        self::assertSame($job, $claim['job_id']);
        self::assertContains('search_report', $claim['answer_shape']['required']);
        $lease = array_intersect_key($claim, ['job_id'=>true, 'lease'=>true]);
        $submit = fn (array $answer): array => $jobs->call('lbb_job_submit', $lease + ['answer'=>self::json($answer)],
            $grant, 'test-session', 'miss-submit');
        $report = ['queries'=>['site:'.$hostname.' contact'], 'result_urls'=>[$contact],
            'checked_pages'=>[['url'=>$contact,'outcome'=>'fetched']]];

        $this->assertWorkerFault('invalid_answer', fn () => $submit(['pages'=>[]]));
        $this->assertWorkerFault('invalid_answer', fn () => $submit(['pages'=>[], 'search_report'=>['queries'=>[]] + $report]));
        $this->assertWorkerFault('invalid_answer', fn () => $submit(['pages'=>[], 'search_report'=>['checked_pages'=>[]] + $report]));
        $this->assertWorkerFault('invalid_answer', fn () => $submit(['pages'=>[], 'search_report'=>[
            'checked_pages'=>[['url'=>$contact,'outcome'=>'unknown']],
        ] + $report]));
        self::assertSame([], $requests);

        $answer = ['pages'=>[], 'search_report'=>$report];
        $this->assertWorkerFault('invalid_answer', fn () => $submit($answer));
        self::assertSame([['GET', $contact], ['GET', $imprint]], $requests);
        self::assertSame('queued', $this->db->fetchOne('SELECT state FROM contact_research_job WHERE id=?', [$job]));
        self::assertFalse($this->db->fetchOne('SELECT result FROM contact_discovery WHERE id=?', [$job]));

        $requests = [];
        $status = 200;
        self::assertSame('submitted', $submit($answer)['status']);
        self::assertSame([['GET', $contact], ['GET', $imprint]], $requests);
        self::assertSame('completed', $this->db->fetchOne('SELECT state FROM contact_research_job WHERE id=?', [$job]));
        $result = json_decode($this->db->fetchOne('SELECT result FROM contact_discovery WHERE id=?', [$job]), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('not_found', $result['status']);
        self::assertSame($report, $result['metadata']['search_report']);
        self::assertSame([['url'=>$contact, 'outcome'=>'fetched'], ['url'=>$imprint, 'outcome'=>'fetched']], $result['metadata']['source_checks']);
    }

    public function testOfficialContactFoundWhenWorkerReportsNoSearchResults(): void
    {
        $domain = 'research-no-hits.example.org';
        $url = 'https://'.$domain.'/kontakt';
        $http = new MockHttpClient(static function (string $method, string $source) use ($url): MockResponse {
            self::assertSame(['GET', $url], [$method, $source]);
            return new MockResponse('<h1>Contact</h1><form><textarea></textarea></form>',
                ['response_headers'=>['content-type: text/html']]);
        });
        $provider = new OpenAiWebContactProvider($http, new PublishedContactPage($http), self::getContainer()->get(AiConnectionStore::class));
        $answer = json_decode(self::json(['pages'=>[], 'search_report'=>[
            'queries'=>['site:'.$domain.' contact'], 'result_urls'=>[], 'checked_pages'=>[],
        ]]), flags: JSON_THROW_ON_ERROR);

        $result = $provider->verifyWorkerAnswer($domain, ['model'=>self::WRITER, 'connectionId'=>'claude'], $answer);
        self::assertSame('found', $result['status']);
        self::assertSame([['url'=>$url, 'outcome'=>'fetched']], $result['metadata']['source_checks']);
        self::assertSame($url, $result['contacts'][0]['value']);
    }

    public function testQueuedHunterCannotDispatchAfterTheSharedBudgetFills(): void
    {
        $container = self::getContainer();
        $http = new MockHttpClient(new MockResponse('{"data":{"domain":null,"emails":[]}}',
            ['response_headers'=>['content-type: application/json']]));
        $container->set(HunterContactProvider::class, new HunterContactProvider($http, 'fixture-hunter'));
        $budget = $container->get(DisclosureBudget::class);
        $budgetId = $budget->create(1000);
        [$finding, $stages, $job] = $this->queueStageResearch('hunter-budget', 1, $budgetId);
        $this->db->update('contact_research_job', ['state'=>'completed'], ['id'=>$job]);
        $this->db->insert('contact_discovery', ['id'=>$job, 'finding_id'=>$finding->getId(), 'provider'=>'ai_web',
            'result'=>self::json(['status'=>'not_found','source'=>'','contacts'=>[]]), 'fetched_at'=>date('Y-m-d H:i:s')]);
        $stages->once();
        $run = $stages->current($finding->getId());
        self::assertArrayHasKey('hunter', $run['details']['research'], self::json($run));
        $hunter = $run['details']['research']['hunter'];
        self::assertSame('queued', $this->db->fetchOne('SELECT state FROM contact_research_job WHERE id=?', [$hunter]));

        self::assertNull($budget->reserve((string)Uuid::v7(), $budgetId, 'openai', 1000));
        self::assertTrue($budget->queueBlocked($budgetId));
        self::assertSame('running', $stages->current($finding->getId())['state']);
        $queue = $container->get(ContactResearchQueue::class);
        self::assertNull($queue->once());
        self::assertSame(['queued', null], $this->db->fetchNumeric('SELECT state, claim_token FROM contact_research_job WHERE id=?', [$hunter]));
        self::assertSame(0, $http->getRequestsCount());
        self::assertSame(0, (int)$this->db->fetchOne('SELECT COUNT(*) FROM hunter_domain_lookup'));

        $stages->once();
        $run = $stages->current($finding->getId());
        self::assertSame(['blocked', 'budget_reached'], [$run['state'], $run['reason']]);

        $budget->reset($budgetId, 2000);
        $stages->change($finding->getId(), 'advance', revision: DisclosureStageQueue::revision($run));
        self::assertSame('completed', $queue->once()['state'] ?? null);
        self::assertSame(1, $http->getRequestsCount());
    }

    public function testResearchRouteChangeRetiresTheOldJobThroughTheStageRecoveryPath(): void
    {
        [$finding, $stages, $job] = $this->queueStageResearch('research-switch');
        $this->start('worker-a');
        $claim = $this->call('worker-a', 'claim', ['role'=>'research']);
        self::assertSame($job, $claim['job_id'] ?? null, self::json($claim));
        self::getContainer()->get(SettingsService::class)->save([OpenAiWebContactProvider::SETTING=>null]);
        $queue = self::getContainer()->get(ContactResearchQueue::class);
        self::assertTrue($queue->pending());
        self::assertNull($queue->once());
        self::assertSame('lease_stale', $this->call('worker-a', 'heartbeat', array_intersect_key($claim, ['job_id'=>true, 'lease'=>true]))['code']);
        $stages->once();
        $run = $stages->current($finding->getId());
        self::assertSame(['blocked', 'route_contact'], [$run['state'], $run['reason']]);
        self::getContainer()->get(SettingsService::class)->save([OpenAiWebContactProvider::SETTING=>AiConnectionStore::profileId('claude', self::WRITER)]);
        $this->db->update('contact_research_job', ['created_at'=>'2000-01-01 00:00:00'], ['id'=>$job]);
        $stages->change($finding->getId(), 'advance', revision: DisclosureStageQueue::revision($run));
        $stages->once();
        $replacement = $this->call('worker-a', 'claim', ['role'=>'research']);
        self::assertSame('claimed', $replacement['status'], self::json($replacement));
        self::assertNotSame($job, $replacement['job_id']);

        $this->db->update('contact_work_item', ['web_job_id'=>null], ['finding_id'=>$finding->getId()]);
        $lease = array_intersect_key($replacement, ['job_id'=>true, 'lease'=>true]);
        self::assertSame('handoff_changed', $this->call('worker-a', 'heartbeat', $lease)['code']);
        self::assertTrue($queue->pending());
        self::assertNull($queue->once());
        self::assertSame('lease_stale', $this->call('worker-a', 'heartbeat', $lease)['code']);
        $stages->once();
        $run = $stages->current($finding->getId());
        self::assertSame(['blocked', 'research_uncertain'], [$run['state'], $run['reason']]);
    }

    public function testContactRouteChangeReleaseAndLowConfidenceUseTheExistingHold(): void
    {
        [$finding, $stages, $job] = $this->queueStageResearch('contact-hold');
        $hostname = 'contact-hold.example.org';
        $source = 'https://'.$hostname.'/contact';
        $binding = $this->db->fetchOne('SELECT case_binding FROM contact_research_job WHERE id=?', [$job]);
        $this->db->update('contact_research_job', ['state'=>'completed'], ['id'=>$job]);
        $this->db->insert('contact_discovery', ['id'=>$job, 'finding_id'=>$finding->getId(), 'provider'=>'ai_web', 'fetched_at'=>date('Y-m-d H:i:s'),
            'result'=>self::json(['status'=>'found', 'source'=>$source, 'case_binding'=>$binding, 'queried_domain'=>$hostname,
                'contacts'=>[['channel'=>'web','value'=>$source,'ai_web'=>['source'=>$source,'source_type'=>'contact_page']]]])]);
        $stages->once();
        $stages->once();
        $this->start('worker-a');
        $first = $this->call('worker-a', 'claim', ['role'=>'contact']);
        self::assertSame('claimed', $first['status'], self::json($first));
        $keys = ['job_id'=>true, 'lease'=>true];
        $settings = self::getContainer()->get(SettingsService::class);
        $settings->save([ContactSelection::ROUTE=>AiConnectionStore::profileId('claude', self::REVIEWER)]);
        self::assertSame('handoff_changed', $this->call('worker-a', 'heartbeat', array_intersect_key($first, $keys))['code']);
        $stages->once();
        $run = $stages->current($finding->getId());
        self::assertSame(['blocked', 'route_contact_choice'], [$run['state'], $run['reason']]);
        $stages->change($finding->getId(), 'advance', revision: DisclosureStageQueue::revision($run));
        $stages->once();
        $claim = $this->call('worker-a', 'claim', ['role'=>'contact']);
        self::assertSame(self::REVIEWER, $claim['suggested_model'] ?? null, self::json($claim));
        self::assertNotSame($first['job_id'], $claim['job_id']);
        self::assertSame('released', $this->call('worker-a','release',array_intersect_key($claim, $keys) + ['reason'=>'Test the retry'])['status']);
        $retry = $this->call('worker-a', 'claim', ['role'=>'contact']);
        self::assertSame($claim['job_id'], $retry['job_id']);
        self::assertNotSame($claim['lease'], $retry['lease']);
        $answer = ['primary'=>['address'=>$source,'channel'=>'form','sourceRef'=>$job.':0','rationale'=>'Published contact form.'],
            'alternatives'=>[], 'cc'=>[], 'confidence'=>0.1];
        self::assertSame('submitted', $this->call('worker-a','submit',array_intersect_key($retry, $keys) + ['answer'=>$answer])['status']);
        $run = $stages->current($finding->getId());
        self::assertSame(['waiting', 'contact_decision', 'contact_choice_confidence'],
            [$run['state'], $run['reason'], $run['details']['contactChoice']['issue']]);
        self::assertNull(self::getContainer()->get(ContactRouteService::class)->state($finding)['selected']);
    }

    public function testFindingAnalysisUsesReviewerLeaseAndOnlyRedactedEvidence(): void
    {
        $container = self::getContainer();
        $reviewer = AiConnectionStore::profileId('claude', self::REVIEWER);
        $container->get(SettingsService::class)->save([
            'ai.manual.writer'=>AiConnectionStore::profileId('claude', self::WRITER),
            FindingAnalysisSuggestion::SETTING=>$reviewer,
        ]);
        $finding = $this->finding('finding-analysis');
        $container->get(FindingService::class)->assess($finding, 'confirmed');
        $body = '<p>Recorded diagnostic.</p><p>password=fixture-private-value</p>';
        $container->get(CribrumObservationStore::class)->store($finding, [
            'schema'=>1, 'contentType'=>'text/html', 'httpStatus'=>200, 'finalUrl'=>$finding->getPocUrl(), 'redirectChain'=>[],
            'headers'=>['server'=>'Bearer fixture-cookie-value'], 'rawHtml'=>$body, 'rawHtmlBytes'=>strlen($body),
            'rawHtmlTruncated'=>false, 'domText'=>null, 'domTextBytes'=>null, 'domTextTruncated'=>false,
        ], requestContextSha256:WorkerProofResolver::requestContextSha256($finding));
        $container->get(ReportProjectionService::class)->refresh($finding);
        $container->get(ContactRouteService::class)->save($finding, [
            'mode'=>'manual', 'revision'=>'none', 'channel'=>'web', 'destination'=>'https://finding-analysis.example.test/contact',
        ]);
        $stages = $container->get(DisclosureStageQueue::class);
        $stages->enqueue($finding, 3, ['cribrum_ai'=>1]);
        $stages->once();
        $stages->once();
        $stages->once();
        $run = $stages->current($finding->getId());
        self::assertArrayHasKey('cribrumDispatch', $run['details'], self::json($run));
        $this->start('worker-a');
        $claim = $this->call('worker-a', 'claim', ['role'=>'reviewer']);
        self::assertSame('finding_analysis', $claim['kind'] ?? null, self::json($claim));
        self::assertStringContainsString('Recorded diagnostic.', $claim['prompt']);
        self::assertStringNotContainsString('fixture-private-value', $claim['prompt']);
        self::assertStringNotContainsString('fixture-cookie-value', $claim['prompt']);
        $lease = array_intersect_key($claim, ['job_id'=>true, 'lease'=>true]);
        $answer = ['additionalSuspicions'=>[], 'feature'=>null, 'parameters'=>[]];
        self::assertSame('invalid_answer', $this->call('worker-a','submit',$lease + ['answer'=>['parameters'=>['unbound']] + $answer])['code']);
        self::assertSame('submitted', $this->call('worker-a','submit',$lease + ['answer'=>$answer])['status']);
        $stages->once();
        $run = $stages->current($finding->getId());
        self::assertSame([$finding->getId()], $run['details']['cribrumDone']);
        self::assertArrayHasKey('writer', $run['details'], self::json($run));
    }

    private function researchJobs(MockHttpClient $http): McpJobs
    {
        $container = self::getContainer();
        $provider = new OpenAiWebContactProvider($http, new PublishedContactPage($http), $container->get(AiConnectionStore::class));
        $stageJobs = new McpStageJobs($this->db, $container->get(StageMcpRoutes::class), $container->get(ContactResearchQueue::class),
            $container->get(DisclosureStageQueue::class), $provider);
        return new McpJobs($this->db, $this->rounds, $container->get(ReportRoundJobHandoff::class), $stageJobs);
    }

    private function queueStageResearch(string $name, int $hunterCredits = 0, ?string $budget = null): array
    {
        $container = self::getContainer();
        $writer = AiConnectionStore::profileId('claude', self::WRITER);
        $container->get(SettingsService::class)->save([
            'ai.manual.writer'=>$writer,
            'ai.manual.reviewer'=>AiConnectionStore::profileId('claude', self::REVIEWER),
            OpenAiWebContactProvider::SETTING=>$writer, ContactSelection::ROUTE=>$writer,
        ]);
        $finding = $this->finding($name, 'example.org');
        $container->get(FindingService::class)->assess($finding, 'confirmed');
        $container->get(ReportProjectionService::class)->refresh($finding);
        $stages = $container->get(DisclosureStageQueue::class);
        $stages->enqueue($finding, 4, ['web_microusd'=>0, 'hunter_credits'=>$hunterCredits, 'language'=>'en'], $budget);
        $stages->once();
        $run = $stages->current($finding->getId());
        $security = $run['details']['research']['security_txt'];
        $this->db->update('contact_research_job', ['state'=>'completed'], ['id'=>$security]);
        $this->db->insert('contact_discovery', ['id'=>$security, 'finding_id'=>$finding->getId(), 'provider'=>'security_txt',
            'result'=>self::json(['status'=>'not_found','source'=>'','contacts'=>[]]), 'fetched_at'=>date('Y-m-d H:i:s')]);
        $stages->once();
        $run = $stages->current($finding->getId());
        self::assertArrayHasKey('ai_web', $run['details']['research'], self::json($run));
        return [$finding, $stages, $run['details']['research']['ai_web']];
    }

    private function assertWorkerFault(string $code, callable $call): void
    {
        try {
            $call();
            self::fail('Expected MCP worker error.');
        } catch (McpFault $error) {
            self::assertSame($code, $error->getMessage());
        }
    }

    private function queueStageWriter(string $host, ?string $writerOverride = null): array
    {
        $container = self::getContainer();
        $container->get(SettingsService::class)->save([
            'ai.manual.writer'=>AiConnectionStore::profileId('claude', self::WRITER),
            'ai.manual.reviewer'=>AiConnectionStore::profileId('claude', self::REVIEWER),
        ]);
        $finding = $this->finding($host);
        $container->get(FindingService::class)->assess($finding, 'confirmed');
        self::assertSame('eligible', $container->get(ReportProjectionService::class)->refresh($finding)['gate']);
        $container->get(ContactRouteService::class)->save($finding, [
            'mode'=>'manual', 'revision'=>'none', 'channel'=>'web', 'destination'=>'https://'.$host.'.example.test/contact',
        ]);

        $stages = $container->get(DisclosureStageQueue::class);
        $run = $stages->enqueue($finding, 4);
        // Start after contact research. The normal stage worker consumes the selected form route.
        $details = $run['details'];
        if ($writerOverride !== null) $details['writerRouteOverride'] = ['profile'=>$writerOverride, 'at'=>time()];
        $this->db->update('disclosure_stage_run', ['stage'=>2, 'details'=>self::json($details)], ['id'=>$run['id']]);
        $stages->once();
        $stages->once();
        $run = $stages->current($finding->getId());
        self::assertSame(3, $run['stage'], self::json($run));
        self::assertArrayHasKey('writer', $run['details'], self::json($run));
        return [$finding, $run];
    }

    private function submitStageWriter(string $job): void
    {
        $writer = $this->call('worker-a', 'claim', ['role'=>'writer']);
        self::assertSame($job, $writer['job_id'], self::json($writer));
        $answer = ['subject'=>'Report', 'opening'=>'The issue affects the “view” parameter under “/report”.', 'closing'=>'Thank you for your time.'];
        self::assertSame('submitted', $this->call('worker-a', 'submit', array_intersect_key($writer, ['job_id'=>true, 'lease'=>true])
            + ['answer'=>$answer])['status']);
    }

    private function queueStageReview(Finding $finding): array
    {
        $stages = self::getContainer()->get(DisclosureStageQueue::class);
        $stages->once();
        $stages->once();
        $run = $stages->current($finding->getId());
        self::assertSame(4, $run['stage'], self::json($run));
        self::assertArrayHasKey('review', $run['details'], self::json($run));
        return $run;
    }

    private function approveStageReview(Finding $finding, string $job): void
    {
        $review = $this->call('worker-a', 'claim', ['role'=>'reviewer']);
        self::assertSame($job, $review['job_id'], self::json($review));
        self::assertStringContainsString('Defensive quality review of a coordinated disclosure', $review['prompt']);
        $answer = ['verdict'=>'approved','feedback'=>'','checks'=>array_fill_keys(ReportRoundAdapter::DISCLOSURE_CHECKS, true),
            'coverage'=>[true], 'openPoints'=>[]];
        self::assertSame('submitted', $this->call('worker-a', 'submit', array_intersect_key($review, ['job_id'=>true, 'lease'=>true])
            + ['answer'=>$answer])['status']);
        $stages = self::getContainer()->get(DisclosureStageQueue::class);
        $stages->once();
        $run = $stages->current($finding->getId());
        self::assertSame([4, 'done'], [$run['stage'], $run['state']], self::json($run));
    }

    private function queue(string $host, bool $withReview = false, bool $checkUnapproved = false): array
    {
        $container = self::getContainer();
        $finding = $this->finding($host);
        $catalog = $container->get(ReportRoundCatalog::class);
        $hash = hash('sha256', ReportRoundCatalog::json($catalog->withCli($catalog->read())));
        $basis = $this->rounds->basis($finding, 'en')['hash'];
        $round = (string) Uuid::v7();
        $writer = AiConnectionStore::profileId('claude', self::WRITER);
        $reviewer = $withReview ? AiConnectionStore::profileId('claude', self::REVIEWER) : null;
        if ($checkUnapproved) {
            try {
                $this->rounds->start($finding, $round, 'en', $basis, [$writer], $reviewer, $withReview, false, $hash);
                self::fail('An unapproved job was queued.');
            } catch (\DomainException $error) {
                self::assertStringContainsString('Explicit external processing approval', $error->getMessage());
            }
            self::assertSame(0, (int)$this->db->fetchOne('SELECT COUNT(*) FROM ai_text_job'));
        }
        $this->rounds->start($finding, $round, 'en', $basis, [$writer], $reviewer, $withReview, true, $hash);
        return [$finding, ...$this->db->fetchFirstColumn('SELECT id FROM ai_text_job WHERE round_id=? ORDER BY rowid', [$round])];
    }

    private function finding(string $host, string $suffix = 'example.test'): Finding
    {
        $container = self::getContainer();
        $finding = $container->get(FindingService::class)->createFinding('https://'.$host.'.'.$suffix.'/report?view=Fixture',
            type: 'unclassified', expectedEvidence: 'Fixture');
        $run = (new RetestRun())->setFinding($finding)->setMode('browser')->setResult('still_vulnerable')
            ->setFinishedAt(new \DateTimeImmutable())->setRawResult([
                'proofContext'=>WorkerProofResolver::captureContext($finding), 'dialogEvents'=>[['message'=>'Fixture']],
            ]);
        $this->entities->persist($run);
        $this->entities->flush();
        self::assertSame('eligible', $container->get(ReportProjectionService::class)->refresh($finding)['gate']);
        return $finding;
    }

    private function browser(Finding $finding, string $job, array $fields = []): Response
    {
        $container = self::getContainer();
        $stack = new RequestStack();
        $controller = new ReportRoundManualController($this->rounds, $container->get(AiConnectionStore::class),
            $container->get(FindingRepository::class), new CsrfTokenManager(storage: new SessionTokenStorage($stack)),
            new UiTranslator('en'), $container->get(SettingsService::class), $container->get(AiModelPromptStore::class),
            jobs: $container->get(ReportRoundJobHandoff::class));
        $request = Request::create('/findings/'.$finding->getId().'/report-rounds/manual?job='.$job, $fields ? 'POST' : 'GET', $fields);
        $request->setSession($this->browserSession);
        $stack->push($request);
        return $controller->handoff($finding->getId(), $request);
    }

    private function configure(string $client, string $profile, array $options = []): void
    {
        $token = hash('sha256', 'test-'.$client);
        file_put_contents($this->root.'/'.$client.'.token', $token);
        chmod($this->root.'/'.$client.'.token', 0600);
        file_put_contents($this->root.'/'.$client.'.json', self::json($options + [
            'profile'=>$profile, 'token_sha256'=>hash('sha256', $token), 'expires_at'=>time()+600,
            'database'=>$this->root.'/test.sqlite',
        ]));
        chmod($this->root.'/'.$client.'.json', 0600);
    }

    private function start(string $client, string $profile = 'worker'): void
    {
        $input = new InputStream();
        $process = new Process([PHP_BINARY, '-d', 'extension=pdo_sqlite', '-d', 'extension=intl', 'bin/console',
            'app:mcp:serve', '--mcp-profile='.$profile, '--client='.$client], dirname(__DIR__), $this->env, $input, 10);
        $process->start();
        $this->processes[$client] = [$process, $input];
    }

    private function call(string $client, string $tool, array $args): array
    {
        $this->sendCall($client, $tool, $args);
        return $this->receive($client)['result']['structuredContent'];
    }

    private function sendCall(string $client, string $tool, array $args): void
    {
        $this->send($client, 'tools/call', ['name'=>'lbb_job_'.$tool, 'arguments'=>(object)$args]);
    }

    private function request(string $client, string $method, array $params = []): array
    {
        $this->send($client, $method, $params);
        return $this->receive($client);
    }

    private function send(string $client, string $method, array $params): void
    {
        $this->processes[$client][1]->write(self::json(['jsonrpc'=>'2.0', 'id'=>++$this->id,
            'method'=>$method, 'params'=>self::MODERN + $params])."\n");
    }

    private function receive(string $client): array
    {
        $process = $this->processes[$client][0];
        $line = '';
        self::assertTrue($process->waitUntil(static function (string $type, string $output) use (&$line): bool {
            if ($type === Process::OUT) $line .= $output;
            return str_contains($line, "\n");
        }), $process->getErrorOutput());
        $process->getIncrementalOutput();
        return json_decode($line, true, flags: JSON_THROW_ON_ERROR);
    }

    private static function json(array $data): string
    {
        return ReportRoundCatalog::json($data);
    }
}
