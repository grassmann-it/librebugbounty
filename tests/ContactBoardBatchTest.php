<?php

declare(strict_types=1);

namespace App\Tests;

use App\Dto\ContactDiscoveryResult;
use App\Entity\{Finding, RetestRun};
use App\Repository\FindingRepository;
use App\Service\{AiConnectionStore, CaseEmailQueue, ContactBoardBatch, ContactDiscoveryProviderInterface, ContactDiscoveryService, ContactResearchQueue, ContactRouteService, ContactWorklist, FindingService, FindingWorkPolicy, HunterContactProvider, OpenAiWebContactProvider, PublishedContactPage, ReportProjectionService, ReportRoundService, ReportRoundWorker, SecurityTxtProvider, WorkerProofResolver};
use App\Service\EmailWritingProfileService;
use App\Service\ReportWritingStyle;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Process\Process;
use Symfony\Component\Uid\Uuid;

final class ContactBoardBatchTest extends DatabaseTestCase
{
    private Connection $db;
    private ContactBoardBatch $batch;
    private ContactResearchQueue $research;
    private array $options;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db = $this->entityManager->getConnection();
        foreach (['20261022000000','20261124000000','20261124010000','20261124020000','20261124030000','20261124040000','20261124060000','20261124070000','20261124090000','20261124100000','20261124110000','20261125120808'] as $version) {
            require_once dirname(__DIR__).'/migrations/Version'.$version.'.php';
            $class = 'DoctrineMigrations\\Version'.$version;
            $migration = new $class($this->db, new NullLogger());
            $migration->up(new Schema());
            foreach ($migration->getSql() as $sql) $this->db->executeStatement($sql->getStatement());
        }
        $security = $this->createStub(ContactDiscoveryProviderInterface::class);
        $security->method('id')->willReturn('security_txt');
        $security->method('discover')->willReturnCallback(static fn ($host) =>
            new ContactDiscoveryResult('not_found', 'https://'.$host.'/.well-known/security.txt'));
        $web = new OpenAiWebContactProvider(new MockHttpClient(), new PublishedContactPage(new MockHttpClient()),
            new AiConnectionStore(APP_TEST_ROOT.'/board-web'), 'board-web-test-key');
        $discovery = new ContactDiscoveryService($this->db, new FindingWorkPolicy($this->db),
            [$security, new HunterContactProvider(new MockHttpClient(), 'synthetic-board-test-key'), $web]);
        $findings = self::getContainer()->get(FindingRepository::class);
        $this->research = new ContactResearchQueue($this->db, $findings, $discovery);
        $this->batch = new ContactBoardBatch($this->db, $findings, $this->research, self::getContainer()->get(ReportRoundService::class), $web);
        $catalog = self::getContainer()->get(CaseEmailQueue::class)->writerChoices()['catalog'];
        $this->options = ['language'=>'en','profile'=>'dry-run','catalog'=>$catalog];
    }

    private function case(string $host, bool $review = true, string $path = '/fixture'): Finding
    {
        $service = self::getContainer()->get(FindingService::class);
        $finding = $service->createFinding('https://'.$host.$path, type:'unclassified', expectedEvidence:'EDITORIAL-FIXTURE');
        $run = (new RetestRun())->setFinding($finding)->setMode('browser')->setResult('still_vulnerable')
            ->setFinishedAt(new \DateTimeImmutable())->setRawResult(['proofContext'=>WorkerProofResolver::captureContext($finding),
                'dialogEvents'=>[['message'=>'EDITORIAL-FIXTURE']]]);
        $this->entityManager->persist($run);
        $this->entityManager->flush();
        if ($review) $service->assess($finding, 'confirmed');
        self::assertSame('eligible', self::getContainer()->get(ReportProjectionService::class)->refresh($finding)['gate']);
        self::assertTrue(self::getContainer()->get(ContactWorklist::class)->add($finding->getId()));
        return $finding;
    }

    private function shown(Finding $finding): array
    {
        $binding = ContactDiscoveryService::bindingFor($this->db, $finding);
        return ['hostname'=>$binding['domain'], 'binding'=>$binding['fingerprint'],
            'snapshot'=>$this->db->fetchOne('SELECT snapshot_sha256 FROM finding_report_current WHERE finding_id=?', [$finding->getId()]),
            'revision'=>self::getContainer()->get(ContactRouteService::class)->state($finding)['revision']];
    }

    public function testVerifiedCasesCanPrepareTextWithOrWithoutARecipientAndThenReviewIt(): void
    {
        $first = $this->case('one.example.org');
        $second = $this->case('two.example.org', false);
        $second->setStatus('verified');
        $this->entityManager->flush();
        self::getContainer()->get(ReportProjectionService::class)->refresh($second);
        $stale = $this->case('old.example.org');
        $unreviewed = $this->case('new.example.org', false);
        $route = self::getContainer()->get(ContactRouteService::class);
        $route->save($second, ['mode'=>'manual','revision'=>'none','channel'=>'email','destination'=>'security@example.org']);
        $cases = [];
        foreach ([$first,$second,$stale,$unreviewed] as $finding) $cases[$finding->getId()] = $this->shown($finding);
        $cases[$stale->getId()]['snapshot'] = 'stale';
        $ids = array_keys($cases);
        $result = $this->batch->run('drafts', $ids, $cases, $this->options);
        self::assertSame([true,true,false,false],array_column($result,'ok'));
        $again = $this->batch->run('drafts', $ids, $cases, $this->options);
        self::assertSame(array_column($result,'round'),array_column($again,'round'));
        self::assertSame(2,(int)$this->db->fetchOne('SELECT count(*) FROM ai_text_job'));
        self::assertSame(1,(int)$this->db->fetchOne("SELECT count(*) FROM ai_text_round WHERE json_type(basis,'$.emailContact')='object'"));
        $worker = self::getContainer()->get(ReportRoundWorker::class);
        self::assertSame('done',$worker->once()['state']);
        self::assertSame('done',$worker->once()['state']);
        self::assertNull($worker->once());
        $firstId = $first->getId();
        $round = $result[$firstId]['round'];
        $job = $this->db->fetchOne('SELECT id FROM ai_text_job WHERE round_id=?', [$round]);
        $rounds = self::getContainer()->get(ReportRoundService::class);
        $rounds->act($first,$round,'accept','dry-run',$job,null,[],false,$this->options['catalog']);
        $route->save($first, ['mode'=>'manual','revision'=>'none','channel'=>'email','destination'=>'report@example.org']);
        self::assertFalse($this->batch->run('drafts',[$firstId],$cases,$this->options)[$firstId]['ok']);
        $cases[$firstId] = $this->shown($first);
        self::assertSame($round,$this->batch->run('drafts',[$firstId],$cases,$this->options)[$firstId]['round']);
        $draft = self::getContainer()->get(CaseEmailQueue::class)->draft($first,$round,$job,$rounds->basis($first,'en',true)['hash']);
        self::assertSame('report@example.org',$draft['recipient']);
        self::assertSame(2,(int)$this->db->fetchOne('SELECT count(*) FROM ai_text_job'));
        self::assertSame(0,(int)$this->db->fetchOne('SELECT count(*) FROM gmail_draft_attempt'));
    }

    public function testBatchReuseDistinguishesTheApprovedWritingMaterial(): void
    {
        $finding = $this->case('style.example.org');
        $id = $finding->getId();
        $cases = [$id=>$this->shown($finding)];
        $profiles = new EmailWritingProfileService($this->db);
        $profile = $profiles->save(['action' => 'create', 'name' => 'Batch default', 'mode' => 'structure', 'instructions' => 'Use short paragraphs.',
            'example_names' => ['Example'], 'example_texts' => ['I would be glad to clarify any questions you have.']]);
        $profiles->setDefault($profile['id'], 1, 1);
        $examples = $profiles->save(['action' => 'create', 'name' => 'Example mode', 'mode' => 'examples', 'instructions' => 'Use short paragraphs.',
            'example_names' => ['Example'], 'example_texts' => ['I would be glad to clarify any questions you have.']]);
        $styles = self::getContainer()->get(ReportWritingStyle::class);
        $choices = array_column($styles->choices(), 'name', 'id');
        self::assertSame('Batch default', $choices[$profile['id']]);
        self::assertSame('Example mode', $choices[$examples['id']]);
        self::assertSame($profile['id'], $profiles->defaultSelection()['id']);
        $grant = $styles->grant($profile['id']);
        $draft = fn(?array $style) => $this->batch->run('drafts',[$id],$cases,$this->options+['approvedWritingStyle'=>$style])[$id];
        self::assertTrue($draft(null)['ok']);
        $initial = $draft($grant);
        self::assertTrue($initial['ok']);
        self::assertSame($initial['round'],$draft($grant)['round']);
        self::assertSame(2,(int)$this->db->fetchOne("SELECT count(*) FROM ai_text_job WHERE kind='writer'"));
        $other = $styles->grant($examples['id']);
        self::assertTrue($draft($other)['ok']);
        self::assertSame(3,(int)$this->db->fetchOne("SELECT count(*) FROM ai_text_job WHERE kind='writer'"));
        $worker = self::getContainer()->get(ReportRoundWorker::class);
        for ($i = 0; $i < 3; ++$i) self::assertSame('done', $worker->once()['state']);
    }

    public function testPrepareCommitsBothQueuesAndRollsBackResearchWhenWriterPricingFails(): void
    {
        $finding = $this->case('prepare.example.org');
        $id = $finding->getId();
        $cases = [$id=>$this->shown($finding)];
        $writer = self::getContainer()->get(CaseEmailQueue::class);
        $store = self::getContainer()->get(AiConnectionStore::class);
        $model = 'fixture/missing-rate';
        $store->connect('synthetic','test-only-batch-key');
        $generation = $store->connections()['synthetic']['generation'];
        try {
            $store->import('synthetic',[$model],$generation);
            $store->assign('synthetic',$model,['writer'],null,null,null,$generation);
            $options = ['mode'=>'security','profile'=>AiConnectionStore::profileId('synthetic',$model),
                'catalog'=>$writer->writerChoices()['catalog'],'language'=>'en','live'=>'1'];
            $failed = $this->batch->run('prepare',[$id],$cases,$options)[$id];
            self::assertFalse($failed['ok']);
            self::assertStringContainsString('tariff',$failed['message']);
            self::assertSame(0,(int)$this->db->fetchOne('SELECT count(*) FROM contact_research_job'));
            self::assertNull($this->db->fetchOne('SELECT security_job_id FROM contact_work_item WHERE finding_id=?',[$id]));
            self::assertSame(0,(int)$this->db->fetchOne('SELECT count(*) FROM ai_text_round'));
            self::assertSame(0,(int)$this->db->fetchOne('SELECT count(*) FROM ai_text_job'));

            $options['profile']='dry-run';
            $ok = $this->batch->run('prepare',[$id],$cases,$options)[$id];
            self::assertTrue($ok['ok']);
            self::assertSame($ok,$this->batch->run('prepare',[$id],$cases,$options)[$id]);
            self::assertSame(1,(int)$this->db->fetchOne("SELECT count(*) FROM contact_research_job WHERE provider='security_txt' AND state='queued'"));
            self::assertSame(1,(int)$this->db->fetchOne("SELECT count(*) FROM ai_text_job WHERE kind='writer' AND state='queued'"));
            self::assertSame('done',self::getContainer()->get(ReportRoundWorker::class)->once()['state']);
            self::assertSame('completed',$this->research->once()['state']);

            $source = $this->case('source.example.org');
            $route = $this->case('selected.example.org');
            self::getContainer()->get(ContactRouteService::class)->save($route,['mode'=>'manual','revision'=>'none','channel'=>'email','destination'=>'security@example.org']);
            $this->db->insert('contact_discovery',['id'=>(string)\Symfony\Component\Uid\Uuid::v7(),'finding_id'=>$source->getId(),
                'provider'=>'security_txt','fetched_at'=>'2026-11-24','result'=>json_encode(['status'=>'found','source'=>'https://source.example.org/.well-known/security.txt',
                    'contacts'=>[['channel'=>'email','value'=>'mailto:contact@example.org']]], JSON_THROW_ON_ERROR)]);
            $others = [$source->getId()=>$this->shown($source),$route->getId()=>$this->shown($route)];
            self::assertSame([true,true],array_column($this->batch->run('prepare',array_keys($others),$others,$options),'ok'));
            self::assertSame(1,(int)$this->db->fetchOne('SELECT count(*) FROM contact_research_job'));
            self::assertSame(3,(int)$this->db->fetchOne('SELECT count(*) FROM ai_text_job'));
            self::assertSame(0,(int)$this->db->fetchOne('SELECT count(*) FROM gmail_draft_attempt'));
        } finally {
            $store->disconnect('synthetic',$generation);
        }
    }

    public function testConcurrentWritersOfTheSameSelectionConvergeOnOneJob(): void
    {
        $finding = $this->case('concurrent.example.org');
        $id = $finding->getId();
        $args = json_encode([[$id], [$id=>$this->shown($finding)], $this->options], JSON_THROW_ON_ERROR);
        $child = <<<'PHP'
define('APP_TEST_ROOT', $argv[1]);
require getcwd().'/vendor/autoload.php';
$kernel = new App\Tests\Support\TestKernel('test', false);
$kernel->boot();
$services = $kernel->getContainer()->get('test.service_container');
$db = $services->get(Doctrine\ORM\EntityManagerInterface::class)->getConnection();
if ($db->getParams()['path'] !== APP_TEST_ROOT.'/database.sqlite') exit(2);
$batch = new App\Service\ContactBoardBatch($db, $services->get(App\Repository\FindingRepository::class),
    $services->get(App\Service\ContactResearchQueue::class), $services->get(App\Service\ReportRoundService::class));
[$ids,$cases,$options] = json_decode($argv[2], true, flags: JSON_THROW_ON_ERROR);
echo "ready\n";
$result = $batch->run('drafts', $ids, $cases, $options);
echo json_encode($result[$ids[0]], JSON_THROW_ON_ERROR);
PHP;
        $processes = [];
        $this->db->beginTransaction();
        try {
            $this->db->executeStatement('UPDATE contact_work_item SET added_at=added_at WHERE finding_id=?', [$id]);
            for ($i=0; $i<2; ++$i) {
                $process = new Process([PHP_BINARY, '-r', $child, APP_TEST_ROOT, $args], dirname(__DIR__));
                $process->start();
                $processes[] = $process;
            }
            foreach ($processes as $process) {
                self::assertTrue($process->waitUntil(static fn ($type, $out) => str_contains($out, 'ready')), $process->getErrorOutput());
            }
            $this->db->commit();
            $rounds = [];
            foreach ($processes as $process) {
                self::assertSame(0, $process->wait(), $process->getErrorOutput());
                $result = json_decode(substr($process->getOutput(), strlen("ready\n")), true, flags: JSON_THROW_ON_ERROR);
                self::assertTrue($result['ok'], $result['message']);
                $rounds[] = $result['round'];
            }
            self::assertCount(1,array_unique($rounds));
            self::assertSame(1,(int)$this->db->fetchOne('SELECT count(*) FROM ai_text_job'));
        } finally {
            if ($this->db->isTransactionActive()) $this->db->rollBack();
            foreach ($processes as $process) $process->stop(1);
        }
    }

    public function testResearchRequiresTheSelectedCaseGrantsAndDoesNotRepeatPriorLookups(): void
    {
        $first = $this->case('first.example.org');
        $second = $this->case('second.example.org');
        $id = $first->getId();
        $other = $second->getId();
        $cases = [$id=>$this->shown($first),$other=>$this->shown($second)];
        $options = ['mode'=>'fallback','hunter_consent'=>'1'];
        foreach ([['mode'=>'fallback'], ['mode'=>'hunter','hunter_consent'=>'0']] as $invalid) {
            try { $this->batch->run('research',[$id],$cases,$invalid); self::fail('Consent absent'); }
            catch (\DomainException $e) { self::assertStringContainsString('Hunter',$e->getMessage()); }
        }
        $cases[$other]['hostname']='wrong.example.org';
        $result = $this->batch->run('research',[$id,$other,$id],$cases,['mode'=>'security']);
        self::assertSame([true,false],array_column($result,'ok'));
        self::assertSame('completed',$this->research->once()['state']);
        $this->db->executeStatement("UPDATE contact_research_job SET created_at='2000-01-01 00:00:00'");
        self::assertTrue($this->batch->run('research',[$id],$cases,['mode'=>'security'])[$id]['ok']);
        self::assertSame(1,(int)$this->db->fetchOne('SELECT count(*) FROM contact_research_job'));
        self::assertTrue($this->batch->run('research',[$id],$cases,$options)[$id]['ok']);
        self::assertTrue($this->batch->run('research',[$id],$cases,['mode'=>'hunter','hunter_consent'=>'1'])[$id]['ok']);
        self::assertSame(1,(int)$this->db->fetchOne("SELECT count(*) FROM contact_research_job WHERE provider='hunter'"));
        $this->db->delete('contact_work_item',['finding_id'=>$id]);
        self::assertFalse($this->batch->run('research',[$id],$cases,$options)[$id]['ok']);
        self::assertSame(0,(int)$this->db->fetchOne('SELECT count(*) FROM hunter_domain_lookup'));
    }

    public function testBatchWebFallbackRequiresItsOwnConsentAndQueuesOnlyAfterAMiss(): void
    {
        $first = $this->case('one.example.org');
        $second = $this->case('one.example.org', path:'/another-fixture');
        $unreviewed = $this->case('three.example.org', false);
        $cases = [];
        foreach ([$first, $second, $unreviewed] as $case) $cases[$case->getId()] = $this->shown($case);
        $revision = $this->batch->webSettings()['revision'];
        $options = ['mode'=>'web_fallback', 'web_revision'=>$revision, 'web_consent'=>'1'];
        foreach ([['web_consent'=>'','hunter_consent'=>'1'], ['web_revision'=>'old']] as $invalid) {
            try { $this->batch->run('research', array_keys($cases), $cases, $invalid + $options); self::fail('Expected web grant check'); }
            catch (\DomainException) { self::assertSame(0, (int)$this->db->fetchOne('SELECT count(*) FROM contact_research_job')); }
        }
        $results = $this->batch->run('research', array_keys($cases), $cases, $options);
        self::assertSame([true,true,false], array_column($results, 'ok'));
        self::assertSame(['security_txt','security_txt'], $this->db->fetchFirstColumn('SELECT provider FROM contact_research_job ORDER BY rowid'));
        self::assertSame([$revision,$revision], $this->db->fetchFirstColumn('SELECT web_revision FROM contact_work_item WHERE web_revision IS NOT NULL'));
        self::assertSame('completed', $this->research->once()['state']);
        self::assertSame('completed', $this->research->once()['state']);
        self::assertSame(2, (int)$this->db->fetchOne("SELECT count(*) FROM contact_research_job WHERE provider='ai_web' AND web_revision=?", [$revision]));
        $this->batch->run('research', array_keys($cases), $cases, $options);
        self::assertSame(4, (int)$this->db->fetchOne('SELECT count(*) FROM contact_research_job'));
        self::assertSame(0, (int)$this->db->fetchOne('SELECT count(*) FROM ai_web_domain_lookup'));
        self::assertSame(0, (int)$this->db->fetchOne('SELECT count(*) FROM ai_text_job'));
    }

    public function testContactBoardAndJobHistoryWaitForTheClaimMigration(): void
    {
        $finding = $this->case('board.example.org');
        $job = $this->research->enqueue($finding, 'security_txt', []);
        $worklist = self::getContainer()->get(ContactWorklist::class);
        $this->db->executeStatement('ALTER TABLE contact_research_job DROP COLUMN claim_token');

        self::assertFalse($this->research->available());
        self::assertFalse($worklist->available());
        self::assertSame([], $this->research->history($finding));
        $request = Request::create('/ai/contact-queue');
        $request->setSession(new Session(new MockArraySessionStorage()));
        $response = self::$kernel->handle($request);
        self::$kernel->terminate($request, $response);
        self::assertSame(200, $response->getStatusCode());

        $this->db->executeStatement('ALTER TABLE contact_research_job ADD COLUMN claim_token VARCHAR(36) DEFAULT NULL');
        self::assertTrue($worklist->available());
        self::assertSame([$job], array_column($this->research->history($finding), 'id'));
        self::assertSame([$finding->getId()], array_column($worklist->page(1)['rows'], 'finding_id'));
    }

    public function testBoardShowsTheSafeFailureAndASeparateRecoveryActionForStaleHunter(): void
    {
        $finding = $this->case('board.example.org');
        $http = new MockHttpClient(new MockResponse('secret-fixture-body', ['http_code'=>503, 'response_headers'=>['X-API-Key: secret-fixture-header']]));
        $discovery = new ContactDiscoveryService($this->db, new FindingWorkPolicy($this->db), [new SecurityTxtProvider($http)]);
        $queue = new ContactResearchQueue($this->db, self::getContainer()->get(FindingRepository::class), $discovery);
        $job = $queue->enqueue($finding, 'security_txt', []);
        self::assertSame(['job'=>$job, 'state'=>'failed'], $queue->once());
        self::assertSame('HTTP 503', $this->db->fetchOne('SELECT error FROM contact_research_job WHERE id=?', [$job]));
        self::assertStringNotContainsString('secret-fixture', $this->db->fetchOne('SELECT result FROM contact_discovery WHERE id=?', [$job]));
        $this->db->insert('hunter_domain_lookup', ['id'=>Uuid::v7()->toRfc4122(), 'domain'=>'board.example.org',
            'state'=>'pending', 'result'=>'{}', 'reserved_credits'=>1, 'fetched_at'=>'2020-01-01 00:00:00']);
        foreach (['/ai/contact-queue?view=board-items', '/ai/contact-queue?view=items'] as $path) {
            $request = Request::create($path);
            $request->setSession(new Session(new MockArraySessionStorage()));
            $response = self::$kernel->handle($request);
            self::$kernel->terminate($request, $response);
            self::assertSame(200, $response->getStatusCode());
            self::assertStringContainsString('Die Quelle antwortete mit HTTP 503.', $response->getContent());
            self::assertStringContainsString('Recherche erneut versuchen', $response->getContent());
            self::assertStringContainsString('Hunter-Abfrage mit Zeitüberschreitung auflösen', $response->getContent());
            self::assertStringNotContainsString('secret-fixture', $response->getContent());
        }
    }
}
