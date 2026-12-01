<?php

declare(strict_types=1);

namespace App\Tests;

use App\Entity\Finding;
use App\Entity\RetestRun;
use App\Service\AiConnectionStore;
use App\Service\ContactResearchError;
use App\Service\ContactResearchQueue;
use App\Service\ContactRouteService;
use App\Service\CaseEmailQueue;
use App\Service\CribrumObservationStore;
use App\Service\DisclosureStageQueue;
use App\Service\EmailLint\EmailBlockLint;
use App\Service\EmailPreparationException;
use App\Service\EmailPreparationService;
use App\Service\EmailWritingBlocks;
use App\Service\EmailWritingProfileService;
use App\Service\FindingService;
use App\Service\GmailDraftGatewayInterface;
use App\Service\GmailDraftService;
use App\Service\GmailDraftTracking;
use App\Service\GmailFollowUpService;
use App\Service\ReportProjectionService;
use App\Service\ReportRoundAdapter;
use App\Service\ReportRoundCatalog;
use App\Service\ReportRoundService;
use App\Service\ReportRoundWorker;
use App\Service\ReportWritingStyle;
use App\Service\SettingsService;
use App\Service\WorkerProofResolver;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Uid\Uuid;

final class CaseEmailQueueTest extends DatabaseTestCase
{
    private const LOCATION = 'https://case-mail.invalid/review?item=one%20two&item=three#Example';
    private const CONTACT = 'disclosure@example.invalid';

    private Connection $db;
    private Finding $finding;
    private Session $session;
    private ReportRoundWorker $worker;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db = $this->entityManager->getConnection();
        foreach (['20261022000000', '20261124000000', '20261124030000', '20261124040000', '20261124060000', '20261124070000'] as $version) {
            require_once dirname(__DIR__).'/migrations/Version'.$version.'.php';
            $class = 'DoctrineMigrations\\Version'.$version;
            $migration = new $class($this->db, new NullLogger());
            $migration->up(new Schema());
            foreach ($migration->getSql() as $sql) $this->db->executeStatement($sql->getStatement());
        }
        $this->session = new Session(new MockArraySessionStorage());
        $this->worker = self::getContainer()->get(ReportRoundWorker::class);
        $this->finding = $this->finding(self::LOCATION);
    }

    public function testQueuedDraftOpensInTheCaseAndOnlyTheApprovedModelInputsLeaveTheCase(): void
    {
        $this->contact($this->finding, self::CONTACT);
        $before = $this->caseState();
        $form = $this->form();
        self::assertSame('en', $form['language']);
        $otherTab = $this->form();
        self::assertSame($form['round'], $otherTab['round']);
        self::assertSame(0, (int)$this->db->fetchOne('SELECT COUNT(*) FROM ai_text_job'));
        self::assertSame(403, $this->request($this->path().'/queue', ['_token' => 'invalid'] + $form)->getStatusCode());
        self::assertSame(0, (int)$this->db->fetchOne('SELECT COUNT(*) FROM ai_text_job'));
        $this->queue($form);
        $this->queue($form);
        self::assertSame(1, (int)$this->db->fetchOne('SELECT COUNT(*) FROM ai_text_job'));
        $jobs = $this->config($this->request($this->path()))['initialState']['emailQueue']['jobs'];
        self::assertCount(1, $jobs);
        self::assertSame('queued', $jobs[0]['state']);
        self::assertFalse($jobs[0]['canOpen']);

        $done = $this->worker->once();
        self::assertSame('done', $done['state']);
        $row = $this->db->fetchAssociative('SELECT j.config, j.result, r.basis, a.request_hash, a.simulated
            FROM ai_text_job j JOIN ai_text_round r ON r.id=j.round_id JOIN ai_text_attempt a ON a.job_id=j.id WHERE j.id=?', [$done['job']]);
        $config = json_decode($row['config'], true, flags: JSON_THROW_ON_ERROR);
        self::assertTrue($config[EmailWritingBlocks::TEMPLATE_V2]);
        $basis = json_decode($row['basis'], true, flags: JSON_THROW_ON_ERROR);
        $result = json_decode($row['result'], true, flags: JSON_THROW_ON_ERROR);
        $request = ReportRoundAdapter::requestBody($config['profile'], $config['instruction'], [
            'language' => 'en', 'selected_findings' => $basis['selected_findings'],
        ]);
        self::assertSame(1, (int)$row['simulated']);
        self::assertSame(hash('sha256', ReportRoundCatalog::json($request)), $row['request_hash']);
        self::assertStringNotContainsString(self::CONTACT, ReportRoundCatalog::json($request));
        self::assertStringNotContainsString('case-mail.invalid', ReportRoundCatalog::json($request));
        self::assertCount(1, $this->config($this->request($this->path()))['initialState']['emailQueue']['jobs']);
        self::assertNull(EmailWritingBlocks::compositionStyle($config));
        $this->db->executeStatement('DROP TABLE IF EXISTS disclosure_stage_run');
        self::assertFalse($this->db->fetchOne("SELECT 1 FROM sqlite_master WHERE name='disclosure_stage_run'"));
        $page = $this->open($form['round'], $done['job']);
        self::assertSame(200, $page->getStatusCode());
        self::assertStringContainsString('no-store', $page->headers->get('Cache-Control'));
        $queue = $this->config($page)['initialState']['emailQueue'];
        self::assertTrue($queue['jobs'][0]['canOpen']);
        self::assertFalse($queue['jobs'][0]['accepted']);
        $draft = $queue['draft'];
        self::assertSame($done['job'], $draft['jobId']);
        self::assertSame($form['round'], $draft['roundId']);
        self::assertSame(self::CONTACT, $draft['recipient']);
        self::assertSame('en', $draft['language']);
        self::assertSame('fixture-editor', $draft['model']);
        self::assertSame('Security report: XSS on case-mail.invalid', $draft['subject']);
        self::assertSame(implode("\n\n", [$result['opening'], $basis['technical'], $result['closing']]), $draft['body']);
        self::assertStringContainsString(self::LOCATION, $draft['body']);
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $draft['fingerprint']);
        self::assertSame($before, $this->caseState());
        self::assertSame(0, (int)$this->db->fetchOne('SELECT COUNT(*) FROM gmail_draft_attempt'));
        self::getContainer()->get(ReportRoundService::class)->act($this->finding, $form['round'], 'accept', '', $done['job'], null, [], false, $form['catalog']);
        $this->queue($otherTab);
        self::assertSame(1, (int)$this->db->fetchOne('SELECT COUNT(*) FROM ai_text_job'));
        self::assertNotSame($form['round'], $this->form()['round']);
    }

    public function testQueuedEmailWriterWaitsForReviewOfANewerSqlObservation(): void
    {
        $this->contact($this->finding, self::CONTACT);
        $form = $this->form();
        $this->queue($form);
        $job = $this->db->fetchOne("SELECT id FROM ai_text_job WHERE kind='writer' AND state='queued'");
        self::assertIsString($job);

        $container = self::getContainer();
        $store = $container->get(CribrumObservationStore::class);
        $finding = $container->get(EntityManagerInterface::class)->find(Finding::class, $this->finding->getId());
        $capture = static function (string $html) use ($store, $finding): void {
            $store->store($finding, [
                'schema'=>1, 'contentType'=>'text/html', 'httpStatus'=>200, 'finalUrl'=>self::LOCATION,
                'redirectChain'=>[], 'headers'=>[], 'rawHtml'=>$html, 'rawHtmlBytes'=>strlen($html),
                'rawHtmlTruncated'=>false, 'domText'=>null, 'domTextBytes'=>null, 'domTextTruncated'=>false,
            ], requestContextSha256: WorkerProofResolver::requestContextSha256($finding));
        };
        $capture('<p>SQLSTATE&#91;42000&#93;: 1064</p>');
        self::assertSame($this->finding->getId(), $container->get(ReportRoundService::class)->unreviewedSqlFinding($this->finding, []));
        self::assertNull($this->worker->once());
        self::assertSame(DisclosureStageQueue::SQL_SIGNAL_UNREVIEWED,
            $this->db->fetchOne('SELECT state FROM ai_text_job WHERE id=?', [$job]));
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM ai_text_attempt'));

        $capture('<p>Search results</p>');
        $this->queue($form);
        self::assertSame(['job'=>$job, 'state'=>'done'], $this->worker->once());
    }

    public function testStyledRoundOpensWithoutTheStageTable(): void
    {
        foreach (['20261124010000', '20261124090000', '20261124110000', '20261125120808'] as $version) {
            require_once dirname(__DIR__).'/migrations/Version'.$version.'.php';
            $class = 'DoctrineMigrations\\Version'.$version;
            $migration = new $class($this->db, new NullLogger());
            $migration->up(new Schema());
            foreach ($migration->getSql() as $sql) $this->db->executeStatement($sql->getStatement());
        }
        $container = self::getContainer();
        $profiles = $container->get(EmailWritingProfileService::class);
        $id = $profiles->save(['action'=>'create', 'name'=>'Synthetic queue profile'])['id'];
        $slot = 'Synthetic cause for the independent email queue.';
        $profiles->setTechnicalSlot($id, 'xss_cause', 'en', $slot, false);
        $this->contact($this->finding, self::CONTACT);
        $form = $this->form();
        $this->queue($form + ['writingStyle'=>$id]);
        $done = $this->worker->once();
        self::assertSame('done', $done['state']);
        $this->db->executeStatement('DROP TABLE IF EXISTS disclosure_stage_run');
        $draft = $container->get(CaseEmailQueue::class)->draft($this->finding, $form['round'], $done['job']);
        self::assertSame(ReportWritingStyle::revisionIdentity($profiles->get($id)), $draft['slot_check']['profile_revision']);
        self::assertStringContainsString($slot, $draft['body']);
    }

    public function testEmailQueueExplainsAndLinksToFixesWhenEveryWriterIsBlocked(): void
    {
        $this->contact($this->finding, self::CONTACT);
        $container = self::getContainer();
        $store = $container->get(AiConnectionStore::class);
        $store->connect('openrouter', 'isolated-email-fixture', models: ['lab/unpriced', 'lab/priced'], role: 'writer');
        $row = $store->connections()['openrouter'];
        $store->assign('openrouter', 'lab/priced', ['writer'], null,
            ['source'=>'Test tariff', 'checked'=>'2026-11-25', 'currency'=>'USD', 'input'=>1000, 'cached'=>1000, 'output'=>2000], 0, $row['generation']);
        $container->set(CaseEmailQueue::class, new CaseEmailQueue(
            $this->db, $container->get(ReportRoundService::class), new ReportRoundCatalog(null, $store),
            $container->get(ReportRoundAdapter::class), $container->get(SettingsService::class), $container->get(EmailPreparationService::class),
        ));
        $page = $this->request($this->path());
        self::assertSame(200, $page->getStatusCode());
        $doc = new \DOMDocument();
        @$doc->loadHTML($page->getContent(), LIBXML_NONET);
        $xpath = new \DOMXPath($doc);
        self::assertSame(1, $xpath->query('//*[@id="email-queue"]')->length);
        self::assertSame(0, $xpath->query('//form[@data-email-queue-form]')->length);
        self::assertStringContainsString('lab/unpriced · Tarif fehlt', $page->getContent());
        self::assertSame(1, $xpath->query('//*[@id="email-queue"]//a[@href="/ai/connections/openrouter?step=assign&forRole=writer&role=writer&model=lab%2Funpriced#model-billing"]')->length);
        self::assertStringContainsString('lab/priced · Budget zu niedrig', $page->getContent());
        self::assertSame(1, $xpath->query('//*[@id="email-queue"]//a[@href="/ai/models#round-budget"]')->length);
    }

    public function testPoorWritingCanQueueASeparateLocalDraftAndKeepsFeedbackOnTheOriginalRevision(): void
    {
        $this->contact($this->finding, self::CONTACT);
        $container = self::getContainer();
        $container->get(SettingsService::class)->save(['ai.round.writer' => 'dry-run']);
        $form = $this->form();
        $this->queue($form);
        $original = $this->db->fetchOne("SELECT id FROM ai_text_job WHERE kind='writer'");
        $attempt = (string) Uuid::v7();
        $receipt = ['attempt_id' => $attempt, 'case_key' => str_repeat('a', 64), 'finding_id' => $this->finding->getId(),
            'account' => 'me@example.invalid', 'fingerprint' => 'round-v1:'.$form['round'].':'.$original.':basis:hash',
            'language' => 'en', 'content_sha256' => str_repeat('b', 64), 'recipient' => self::CONTACT,
            'subject' => 'Fixture', 'state' => 'verified', 'draft_id' => 'fixture-draft', 'message_id' => 'fixture-message',
            'created_at' => date(DATE_ATOM), 'updated_at' => date(DATE_ATOM)];
        $this->db->insert('gmail_draft_attempt', $receipt);
        GmailDraftTracking::register($this->db, $receipt + ['profile_id' => 'selected-style', 'profile_revision' => 4, 'profile_sha256' => str_repeat('c', 64)]);
        $this->db->update('gmail_draft_follow_up', ['status' => 'deleted', 'due_at' => time()], ['attempt_id' => $attempt]);

        $feedback = $container->get(GmailFollowUpService::class);
        $round = $feedback->resolve($this->finding, $attempt, [
            'reason' => 'text_bad', 'feedback' => 'A shorter subject would be clearer.', 'redraft' => '1',
        ]);

        self::assertSame($form['round'], $round);
        $jobs = $this->db->fetchAllAssociative("SELECT id,state,config FROM ai_text_job WHERE kind='writer' ORDER BY rowid");
        self::assertCount(2, $jobs);
        self::assertSame($original, $jobs[0]['id']);
        self::assertSame('queued', $jobs[1]['state']);
        $config = json_decode($jobs[1]['config'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($attempt, $config['replacesGmailDraft']);
        self::assertStringContainsString('the wording needed work', $config['instruction']);
        self::assertStringNotContainsString('shorter subject', $jobs[1]['config']);
        self::assertSame(1, (int) $this->db->fetchOne('SELECT COUNT(*) FROM gmail_draft_attempt'));
        $entry = $feedback->profileFeedback('selected-style')[0];
        self::assertSame(4, $entry['style_revision']);
        self::assertSame('fixture-editor', $entry['writer_model']);
        self::assertSame('A shorter subject would be clearer.', $entry['feedback']);
    }

    public function testOneWatchingProcessCanResearchThenPrepareAnEmailForTheSelectedSuggestion(): void
    {
        $this->recordMigrationsApplied();
        $this->finding = $this->finding('https://mail-workflow.example.org/report');
        $store = self::getContainer()->get(\App\Service\AiConnectionStore::class);
        $id = 'synthetic';
        $model = 'fixture/editor';
        $store->connect($id, 'integration-fixture-key');
        $generation = $store->connections()[$id]['generation'];
        $store->import($id, [$model], $generation);
        $store->assign($id, $model, ['writer'], 'Prefer short paragraphs.', [
            'source'=>'integration fixture', 'checked'=>'2026-11-24', 'currency'=>'USD', 'input'=>1000, 'cached'=>1000, 'output'=>2000,
        ], 100000, $generation);

        $child = <<<'PHP'
define('APP_TEST_ROOT', $argv[1]);
require getcwd().'/vendor/autoload.php';
$kernel = new App\Tests\Support\TestKernel('test', false);
$kernel->boot();
$services = $kernel->getContainer()->get('test.service_container');
$fixture = new Symfony\Component\HttpClient\Response\MockResponse("Contact: mailto:disclosure@example.invalid\nExpires: 2099-12-12T12:00:00Z", ['response_headers'=>['Content-Type: text/plain']]);
$services->set(App\Service\SecurityTxtProvider::class, new App\Service\SecurityTxtProvider(new Symfony\Component\HttpClient\MockHttpClient($fixture)));
$http = new Symfony\Component\HttpClient\MockHttpClient(static function ($method, $url, $options) {
    $body = json_decode($options['body'], true);
    if ($method !== 'POST' || $url !== 'https://api.synthetic.new/openai/v1/chat/completions' || $body['model'] !== 'fixture/editor'
        || !str_contains($body['messages'][0]['content'], 'Prefer short paragraphs.')
        || str_contains($options['body'], 'example.') || !in_array('Authorization: Bearer integration-fixture-key', $options['headers'], true)) {
        throw new RuntimeException('Unexpected editorial request');
    }
    return new Symfony\Component\HttpClient\Response\MockResponse(json_encode(['model'=>'fixture/editor','choices'=>[['finish_reason'=>'stop',
        'message'=>['role'=>'assistant','content'=>'{"subject":"Security report","opening":"Hello security team.","closing":"Thank you."}']]]]));
});
$services->set(App\Service\ReportRoundAdapter::class, new App\Service\ReportRoundAdapter($http, null, $services->get(App\Service\AiConnectionStore::class), $http));
$app = new Symfony\Bundle\FrameworkBundle\Console\Application($kernel);
$app->setAutoExit(false);
exit($app->run(new Symfony\Component\Console\Input\ArrayInput(['command'=>'app:ai-round:work','--watch'=>true])));
PHP;
        $process = new \Symfony\Component\Process\Process([PHP_BINARY, '-r', $child, APP_TEST_ROOT], dirname(__DIR__));
        $queryUntil = function (string $sql, string $id, string $expected) use ($process): void {
            $deadline = microtime(true) + 20;
            do {
                $state = $this->db->fetchOne($sql, [$id]);
                if ($state === $expected) return;
                usleep(50000);
            } while ($process->isRunning() && microtime(true) < $deadline);
            self::fail('Worker state '.(string)$state.'; '.$process->getOutput().' '.$process->getErrorOutput());
        };
        try {
            $process->start();
            $job = self::getContainer()->get(\App\Service\ContactResearchQueue::class)->enqueue($this->finding, 'security_txt', []);
            $queryUntil('SELECT state FROM contact_research_job WHERE id=?', $job, 'completed');
            $contacts = self::getContainer()->get(ContactRouteService::class);
            self::assertNull($contacts->state($this->finding)['selected']);
            $contacts->save($this->finding, ['mode'=>'suggestion', 'attempt_id'=>$job, 'contact_index'=>'0', 'revision'=>'none']);
            $form = $this->form();
            $form['profile'] = \App\Service\AiConnectionStore::profileId($id, $model);
            $form['live'] = '1';
            $this->queue($form);
            $queryUntil('SELECT state FROM ai_text_job WHERE round_id=?', $form['round'], 'done');
            $jobId = $this->db->fetchOne('SELECT id FROM ai_text_job WHERE round_id=?', [$form['round']]);
            $draft = $this->config($this->open($form['round'], $jobId))['initialState']['emailQueue']['draft'];
            self::assertSame(self::CONTACT, $draft['recipient']);
            self::assertSame('Security report: XSS on mail-workflow.example.org', $draft['subject']);
            self::assertSame(0, (int)$this->db->fetchOne('SELECT COUNT(*) FROM gmail_draft_attempt'));
        } finally {
            $process->stop(5);
            $store->disconnect($id, $generation);
            (new \Symfony\Component\Filesystem\Filesystem())->remove(APP_TEST_ROOT.'/ai-setup');
        }
    }

    public function testManualContactWorklistAndObservedWorkerProgress(): void
    {
        $url = '/ai/contact-queue';
        $id = $this->finding->getId();
        $detail = $this->request('/findings/'.$id);
        self::assertSame(200, $detail->getStatusCode());
        self::assertStringContainsString('action="/ai/contact-queue"', $detail->getContent());
        $page = $this->request($url);
        self::assertSame(200, $page->getStatusCode());
        $doc = new \DOMDocument();
        @$doc->loadHTML($page->getContent(), LIBXML_NONET);
        $token = (new \DOMXPath($doc))->query('//form[@action="/ai/contact-queue"]//input[@name="_token"]')->item(0)->getAttribute('value');
        $form = ['_token'=>$token,'action'=>'add','finding'=>$id];
        self::assertSame(403, $this->request($url, ['_token'=>'wrong'] + $form)->getStatusCode());
        self::assertSame(303, $this->request($url, $form)->getStatusCode());
        self::assertSame(303, $this->request($url, $form)->getStatusCode());
        self::assertStringContainsString('/ai/contact-queue?page=1#case-'.$id, $this->request('/findings/'.$id)->getContent());
        self::assertSame(1, (int)$this->db->fetchOne('SELECT count(*) FROM contact_work_item'));
        foreach (['contact_research_job','ai_text_job','gmail_draft_attempt'] as $table) {
            self::assertSame(0, (int)$this->db->fetchOne('SELECT count(*) FROM '.$table));
        }
        $list = self::getContainer()->get(\App\Service\ContactWorklist::class);
        self::assertSame($id, $list->page(1)['rows'][0]['finding_id']);
        $researchForm = ['action'=>'research','hostname'=>$this->finding->getDomain()->getHostname()] + $form;
        self::assertSame(409, $this->request($url, ['hostname'=>'different.invalid'] + $researchForm)->getStatusCode());
        self::assertSame(303, $this->request($url, $researchForm)->getStatusCode());
        self::assertSame(303, $this->request($url, $researchForm)->getStatusCode());
        self::assertSame(1, (int)$this->db->fetchOne('SELECT count(*) FROM contact_research_job'));
        $research = $this->db->fetchOne('SELECT id FROM contact_research_job');
        self::assertSame('queued', $list->activeJobs()[0]['state']);
        $this->db->update('contact_research_job', [
            'state'=>'running', 'lease_until'=>time() + ContactResearchQueue::LEASE_SECONDS,
        ], ['id'=>$research]);
        self::assertSame('running', $list->page(1)['rows'][0]['research_state']);
        self::assertSame('running', $list->activeJobs()[0]['state']);
        self::assertStringContainsString('security.txt', $this->request($url.'?view=items')->getContent());

        $this->db->update('contact_research_job', ['lease_until'=>time() - 1], ['id'=>$research]);
        $expired = $list->page(1)['rows'][0];
        self::assertSame('failed', $expired['research_state']);
        self::assertSame(ContactResearchError::LEASE, $expired['research_error']);
        self::assertSame([], $list->activeJobs());
        $queue = self::getContainer()->get(ContactResearchQueue::class);
        self::assertSame(['job'=>$research, 'state'=>'failed'], $queue->once());
        self::assertSame(ContactResearchError::LEASE, $this->db->fetchOne('SELECT error FROM contact_research_job WHERE id=?', [$research]));

        $this->contact($this->finding, self::CONTACT);
        $this->queue($this->form());
        self::assertSame('writer', $list->activeJobs()[0]['task']);
        $this->worker->once();
        $row = $list->page(1)['rows'][0];
        self::assertSame('email', $row['channel']);
        self::assertSame('done', $row['text_state']);
        self::assertStringContainsString('/findings/'.$id.'/prepare-email', $this->request($url.'?view=items')->getContent());
        self::assertSame([], $list->activeJobs());
        self::assertSame(303, $this->request($url, ['action'=>'remove'] + $form)->getStatusCode());
        self::assertSame([], $list->page(1)['rows']);
        self::assertSame(1, (int)$this->db->fetchOne('SELECT count(*) FROM ai_text_job'));
        self::assertSame(409, $this->request($url, $form)->getStatusCode());
        $this->db->update('finding', ['contacted_at'=>'2026-11-24 10:00:00'], ['id'=>$id]);
        self::assertSame(409, $this->request($url, $form)->getStatusCode());
    }

    public function testWorklistCanStartResearchAndHandOffASourcedRecipientToTheSelectedWriter(): void
    {
        $url = '/ai/contact-queue';
        $id = $this->finding->getId();
        $xpath = function (string $path): \DOMXPath {
            $response = $this->request($path);
            self::assertSame(200, $response->getStatusCode());
            $doc = new \DOMDocument();
            @$doc->loadHTML($response->getContent(), LIBXML_NONET);
            return new \DOMXPath($doc);
        };
        $token = $xpath($url)->query('//form//input[@name="_token"]')->item(0)->getAttribute('value');
        $form = ['_token'=>$token,'finding'=>$id,'action'=>'add_research'];
        self::assertSame(409, $this->request($url, ['allow_hunter'=>'1','binding'=>'stale'] + $form)->getStatusCode());
        self::assertSame(0, (int)$this->db->fetchOne('SELECT COUNT(*) FROM contact_work_item'));
        self::assertSame(303, $this->request($url, $form)->getStatusCode());
        self::assertSame(303, $this->request($url, $form)->getStatusCode());
        self::assertSame(1, (int)$this->db->fetchOne('SELECT COUNT(*) FROM contact_research_job'));
        $job = $this->db->fetchAssociative('SELECT id,hostname,case_binding FROM contact_research_job');
        $this->db->update('contact_research_job',['state'=>'completed'],['id'=>$job['id']]);
        $this->db->insert('contact_discovery',['id'=>$job['id'],'finding_id'=>$id,'provider'=>'security_txt','fetched_at'=>'2026-11-24 00:00:00',
            'result'=>json_encode(['status'=>'found','case_binding'=>$job['case_binding'],'queried_domain'=>$job['hostname'],
                'source'=>'https://case-mail.invalid/.well-known/security.txt','contacts'=>[
                    ['channel'=>'web','value'=>'https://case-mail.invalid/contact'], ['channel'=>'email','value'=>self::CONTACT]]], JSON_THROW_ON_ERROR)]);
        $fields = ['action'=>'draft','contact_index'=>'1','profile'=>'dry-run-alternative','language'=>'en'];
        $dom = $xpath($url.'?view=list');
        self::assertSame(2, $dom->query('//form[@data-handoff]//select[@name="contact_index"]/option[@data-channel]')->length);
        foreach ($dom->query('//form[@data-handoff]//input[@type="hidden"]') as $field) $fields[$field->getAttribute('name')] = $field->getAttribute('value');
        foreach ([['binding'=>'stale'],['catalog'=>'stale'],['snapshot'=>'stale'],['contact_index'=>'0']] as $invalid) {
            self::assertSame(409, $this->request($url, $invalid + $fields)->getStatusCode());
            self::assertFalse($this->db->fetchOne('SELECT destination FROM finding_contact_route WHERE finding_id=?', [$id]));
            self::assertSame(0, (int)$this->db->fetchOne('SELECT COUNT(*) FROM ai_text_job'));
        }
        self::assertSame(303, $this->request($url, $fields)->getStatusCode());
        self::assertSame(self::CONTACT, $this->db->fetchOne('SELECT destination FROM finding_contact_route WHERE finding_id=?', [$id]));
        self::assertSame(409, $this->request($url, $fields)->getStatusCode());
        self::assertSame(1, (int)$this->db->fetchOne('SELECT COUNT(*) FROM ai_text_job'));
        $this->worker->once();
        $dom = $xpath($url.'?view=list');
        $link = $dom->query('//a[contains(@href,"/prepare-email?round=")]')->item(0);
        self::assertInstanceOf(\DOMElement::class,$link);
        $draft = $this->config($this->request($link->getAttribute('href')))['initialState']['emailQueue']['draft'];
        self::assertSame(self::CONTACT,$draft['recipient']);
        self::assertSame('fixture-editor-alternative',$draft['model']);
        self::assertSame(0, (int)$this->db->fetchOne('SELECT COUNT(*) FROM gmail_draft_attempt'));
    }

    public function testWizardAtomicallyQueuesAWriterAndReviewsThatExactSavedDraft(): void
    {
        $id = $this->finding->getId();
        $path = '/findings/'.$id.'/contact-research';
        $attempt = Uuid::v7()->toRfc4122();
        $binding = \App\Service\ContactDiscoveryService::bindingFor($this->db, $this->finding);
        $this->db->insert('contact_discovery', ['id'=>$attempt, 'finding_id'=>$id, 'provider'=>'security_txt',
            'fetched_at'=>'2026-11-24 00:00:00', 'result'=>json_encode([
                'status'=>'found', 'case_binding'=>$binding['fingerprint'], 'queried_domain'=>'case-mail.invalid',
                'source'=>'https://case-mail.invalid/.well-known/security.txt', 'contacts'=>[
                    ['channel'=>'web', 'value'=>'https://case-mail.invalid/report'], ['channel'=>'email', 'value'=>self::CONTACT],
                ],
            ], JSON_THROW_ON_ERROR)]);
        $wizard = $this->request($path);
        self::assertSame(200, $wizard->getStatusCode());
        $doc = new \DOMDocument();
        @$doc->loadHTML($wizard->getContent(), LIBXML_NONET);
        $xpath = new \DOMXPath($doc);
        $form = $xpath->query('//form[.//button[@value="guided_draft"]]')->item(0);
        self::assertInstanceOf(\DOMElement::class, $form);
        $fields = ['action'=>'guided_draft', 'profile'=>'dry-run', 'reviewer'=>'dry-run-alternative', 'language'=>'en',
            'candidate'=>$attempt.'/1'];
        foreach ($xpath->query('.//input[@type="hidden"]', $form) as $input) $fields[$input->getAttribute('name')] = $input->getAttribute('value');
        foreach ([['candidate'=>$attempt.'/0'], ['reviewer'=>'missing'], ['snapshot'=>'stale'], ['catalog'=>'stale']] as $invalid) {
            self::assertSame(409, $this->request($path, $invalid + $fields)->getStatusCode());
            foreach (['finding_contact_route','contact_work_item','ai_text_job'] as $table) {
                self::assertSame(0, (int)$this->db->fetchOne('SELECT count(*) FROM '.$table));
            }
        }
        $next = $this->request($path, $fields);
        self::assertSame(303, $next->getStatusCode());
        self::assertSame($this->path().'?queueLang=en#email-queue', $next->headers->get('Location'));
        self::assertSame(409, $this->request($path, $fields)->getStatusCode());
        [$writer, $review] = $this->db->fetchAllAssociative('SELECT id, round_id, kind, parent_id FROM ai_text_job ORDER BY rowid');
        self::assertSame('writer', $writer['kind']);
        self::assertSame('review', $review['kind']);
        self::assertSame($writer['id'], $review['parent_id']);
        self::assertSame($writer['id'], $this->worker->once()['job']);
        $pending = $this->open($writer['round_id'], $writer['id']);
        self::assertStringContainsString('data-email-queue-pending="1"', $pending->getContent());
        self::assertSame('queued', $this->config($pending)['initialState']['emailQueue']['draft']['reviews'][0]['state']);
        self::assertSame($review['id'], $this->worker->once()['job']);
        $list = self::getContainer()->get(\App\Service\ContactWorklist::class);
        $row = $list->page(1)['rows'][0];
        self::assertSame('review', $row['phase']);
        $page = $this->request($row['draft_href']);
        $draft = $this->config($page)['initialState']['emailQueue']['draft'];
        self::assertSame($writer['id'], $draft['jobId']);
        self::assertSame(self::CONTACT, $draft['recipient']);
        self::assertSame('changes_requested', $draft['reviews'][0]['verdict']);
        self::assertSame('fixture-editor-alternative', $draft['reviews'][0]['model']);
        $doc = new \DOMDocument();
        @$doc->loadHTML($page->getContent(), LIBXML_NONET);
        $panel = (new \DOMXPath($doc))->query('//*[@data-email-review-for="'.$writer['id'].'"]')->item(0);
        self::assertStringContainsString($draft['reviews'][0]['feedback'], $panel->textContent);
        self::assertStringContainsString('data-email-queue-pending="0"', $page->getContent());
        self::assertSame(2, (int)$this->db->fetchOne('SELECT count(*) FROM ai_text_job'));
        self::assertSame(0, (int)$this->db->fetchOne('SELECT count(*) FROM gmail_draft_attempt'));
        $this->queue(['profile'=>'dry-run-alternative'] + $this->form());
        $alternative = $this->worker->once()['job'];
        self::assertSame([], $this->config($this->open($writer['round_id'], $alternative))['initialState']['emailQueue']['draft']['reviews']);
    }

    public function testBoardQueuesWriterBeforeContactAndOpensTheSameDraftWithTheSelectedRecipient(): void
    {
        $this->finding->setStatus('verified');
        $this->entityManager->flush();
        self::assertSame('eligible',self::getContainer()->get(ReportProjectionService::class)->refresh($this->finding)['gate']);
        $id = $this->finding->getId();
        $url = '/ai/contact-queue';
        $list = self::getContainer()->get(\App\Service\ContactWorklist::class);
        self::assertTrue($list->add($id));
        $dom = new \DOMDocument();
        $page = $this->request($url);
        self::assertSame(200,$page->getStatusCode());
        @$dom->loadHTML($page->getContent(),LIBXML_NONET);
        $xpath = new \DOMXPath($dom);
        $token = $xpath->evaluate('string(//form[@data-board-form]//input[@name="_token"]/@value)');
        self::assertNotEmpty($token);
        $row = $list->page(1)['rows'][0];
        self::assertTrue($row['batch_eligible']);
        $writers = self::getContainer()->get(CaseEmailQueue::class)->writerChoices();
        $input = ['_token'=>$token,'action'=>'batch_drafts','ids'=>[$id],'cases'=>[$id=>$row],
            'profile'=>'dry-run','language'=>'en','catalog'=>$writers['catalog']];
        self::assertSame(403,$this->request($url,['_token'=>'bad']+$input)->getStatusCode());
        $queued = $this->request($url,$input);
        self::assertSame(303,$queued->getStatusCode());
        self::assertStringContainsString('1/1',$this->request($queued->headers->get('Location'))->getContent());
        $done = $this->worker->once();
        self::assertSame('done',$done['state']);
        $round = $this->db->fetchOne('SELECT round_id FROM ai_text_job WHERE id=?',[$done['job']]);
        $attempt = Uuid::v7()->toRfc4122();
        $this->db->insert('contact_discovery',['id'=>$attempt,'finding_id'=>$id,'provider'=>'security_txt','fetched_at'=>'2026-11-24 00:00:00',
            'result'=>json_encode(['status'=>'found','case_binding'=>$row['binding'],'queried_domain'=>$row['hostname'],
                'contacts'=>[['channel'=>'email','value'=>self::CONTACT]]],JSON_THROW_ON_ERROR)]);
        $row = $list->page(1)['rows'][0];
        self::assertSame('review',$row['phase']);
        self::assertSame(1,(int)$row['reusable_draft']);
        self::assertStringContainsString('value="use_draft"',$this->request($url.'?view=list')->getContent());
        $form = ['action'=>'use_draft','_token'=>$token,'finding'=>$id,'language'=>'en','contact_index'=>'0','round'=>$round,'job'=>$done['job']] + $row;
        self::assertSame(409,$this->request($url,['job'=>Uuid::v7()->toRfc4122()]+$form)->getStatusCode());
        self::assertFalse($this->db->fetchOne('SELECT destination FROM finding_contact_route WHERE finding_id=?',[$id]));
        $open = $this->request($url,$form);
        self::assertSame(303,$open->getStatusCode());
        $draft = $this->config($this->request($open->headers->get('Location')))['initialState']['emailQueue']['draft'];
        self::assertSame($done['job'],$draft['jobId']);
        self::assertSame(self::CONTACT,$draft['recipient']);
        self::assertSame(1,(int)$this->db->fetchOne('SELECT count(*) FROM ai_text_job'));
        self::assertSame(0,(int)$this->db->fetchOne('SELECT count(*) FROM gmail_draft_attempt'));
    }

    public function testAnEmailContactIsRequiredAndAReplacementInvalidatesTheQueueBasis(): void
    {
        $initial = $this->config($this->request($this->path()))['initialState'];
        self::assertFalse($initial['eligible']);
        self::assertEmpty($initial['emailQueue']['basis'] ?? null);
        $this->contact($this->finding, 'https://portal.example.invalid/report', 'web');
        self::assertEmpty($this->config($this->request($this->path()))['initialState']['emailQueue']['basis'] ?? null);
        $this->contact($this->finding, self::CONTACT);
        $form = $this->form();
        $this->contact($this->finding, 'other@example.invalid');
        self::assertSame(409, $this->request($this->path().'/queue', $form)->getStatusCode());
        self::assertSame(0, (int)$this->db->fetchOne('SELECT COUNT(*) FROM ai_text_job'));
        $this->queue($this->form());
        $this->contact($this->finding, self::CONTACT);
        self::assertNull($this->worker->once());
        self::assertSame('stale', $this->db->fetchOne('SELECT state FROM ai_text_job'));
        self::assertSame(0, (int)$this->db->fetchOne('SELECT COUNT(*) FROM ai_text_attempt'));
    }

    public function testChangingTheContactOrEvidenceAfterCompletionBlocksReopening(): void
    {
        $this->contact($this->finding, self::CONTACT);
        $form = $this->form();
        $this->queue($form);
        $job = $this->worker->once()['job'];
        $this->contact($this->finding, 'changed@example.invalid');
        $this->assertUnavailable($this->open($form['round'], $job));
        $form = $this->form();
        $this->queue($form);
        $job = $this->worker->once()['job'];
        $this->db->update('finding', ['payload' => 'revised fixture evidence'], ['id' => $this->finding->getId()]);
        $this->assertUnavailable($this->open($form['round'], $job));
    }

    public function testReviewerOtherCaseAndSupersededChoiceCannotBecomeTheCaseEmail(): void
    {
        $this->contact($this->finding, self::CONTACT);
        $form = $this->form();
        $this->queue($form);
        $round = $form['round'];
        $writer = $this->worker->once()['job'];
        $rounds = self::getContainer()->get(ReportRoundService::class);
        $rounds->act($this->finding, $round, 'review', 'dry-run', $writer, null, [], false, $form['catalog']);
        $review = $this->worker->once()['job'];
        $this->assertUnavailable($this->open($round, $review));
        $other = $this->finding('https://other-case.invalid/fixture');
        $this->contact($other, 'other-case@example.invalid');
        $this->assertUnavailable($this->open($round, $writer, $other));

        $rounds->act($this->finding, $round, 'writer', 'dry-run-alternative', null, null, [], false, $form['catalog']);
        $alternative = $this->worker->once()['job'];
        $rounds->act($this->finding, $round, 'accept', '', $alternative, null, [], false, $form['catalog']);
        $this->assertUnavailable($this->open($round, $writer));
        $selected = $this->config($this->open($round, $alternative))['initialState']['emailQueue']['draft'];
        self::assertSame($alternative, $selected['jobId']);
        self::assertSame('fixture-editor-alternative', $selected['model']);
    }

    #[TestWith(['%s'])]
    #[TestWith(["  -  “%s” \t"])]
    #[TestWith(['  •   %s  '])]
    #[TestWith(['  2)  «%s»  '])]
    public function testFinalWriterLintBlocksRetiredEnglishSentenceInDryRunMode(string $format): void
    {
        $hashes = new \ReflectionProperty(EmailBlockLint::class, 'retiredEnglishSentenceHashes');
        $original = $hashes->getValue();
        $sentence = 'The workshop keeps an archive copy.';
        $hashes->setValue(null, [hash('sha256', strtolower($sentence))]);
        try {
            $queue = self::getContainer()->get(CaseEmailQueue::class);
            self::assertSame('dry_run', self::getContainer()->get(SettingsService::class)->emailLintMode());
            $input = ['body' => 'The workshop is open.', 'roundId' => (string) Uuid::v7()];
            $queue->enforceFinalWriterLint($this->finding, $input);

            $input['body'] .= "\nDetails:\n".sprintf($format, $sentence);
            self::assertContains('WEICH', array_column((new EmailBlockLint())->inspect($input), 'rule'));
            $this->expectException(EmailPreparationException::class);
            $this->expectExceptionMessage('Replace retired soft phrasing before creating the draft.');
            $queue->enforceFinalWriterLint($this->finding, $input);
        } finally {
            $hashes->setValue(null, $original);
        }
    }

    public function testReviewedGmailDraftTracksTheExactRevisionAndKeepsItsSourceLocal(): void
    {
        $this->contact($this->finding, self::CONTACT);
        $account = 'queue-mail@example.invalid';
        $gateway = $this->createMock(GmailDraftGatewayInterface::class);
        $gateway->method('configured')->willReturn(true);
        $gmail = new GmailDraftService($this->db, self::getContainer()->get(EmailPreparationService::class),
            $gateway, $account, self::getContainer()->get(CaseEmailQueue::class));
        self::getContainer()->set(GmailDraftService::class, $gmail);
        $form = $this->form();
        $this->queue($form);
        $writer = $this->worker->once()['job'];
        $rounds = self::getContainer()->get(ReportRoundService::class);
        $rounds->act($this->finding, $form['round'], 'writer', 'dry-run-alternative', null, null, [], false, $form['catalog']);
        $alternative = $this->worker->once()['job'];
        $draft = $this->config($this->open($form['round'], $writer))['initialState']['emailQueue']['draft'];
        $input = array_intersect_key($draft, array_flip(['language', 'fingerprint', 'profileId', 'roundId', 'jobId', 'contactBasis', 'body', 'subject']));
        $input['body'] .= "\n\nReviewed by the editor.";
        $input += ['_token' => $form['_token'], 'attemptId' => (string)Uuid::v7(), 'expectedAccount' => $account, 'reviewed' => true];
        $submit = function (array $values): Response {
            $request = Request::create($this->path().'/gmail-draft', 'POST', [], [], [],
                ['CONTENT_TYPE' => 'application/json'], json_encode($values, JSON_THROW_ON_ERROR));
            $request->setSession($this->session);
            $response = self::$kernel->handle($request);
            self::$kernel->terminate($request, $response);
            return $response;
        };
        $partial = $input;
        unset($partial['contactBasis']);
        self::assertSame(400, $submit($partial)->getStatusCode());
        self::assertSame(409, $submit(array_replace($input, ['jobId' => (string)Uuid::v7()]))->getStatusCode());
        self::assertSame(0, (int)$this->db->fetchOne('SELECT COUNT(*) FROM gmail_draft_attempt'));
        $gatewayRequest = null;
        $pendingStates = [];
        $gateway->expects(self::once())->method('submit')->willReturnCallback(function (array $request) use (&$gatewayRequest, &$pendingStates, $gmail, $rounds, $form, $alternative) {
            $gatewayRequest = $request;
            $pendingStates[] = $gmail->state($this->finding)['receipt']['stale'];
            $rounds->act($this->finding, $form['round'], 'accept', '', $alternative, null, [], false, $form['catalog']);
            $pendingStates[] = $gmail->state($this->finding)['receipt']['stale'];
            return ['ok' => true, 'state' => 'verified', 'attempt_id' => $request['attempt_id'], 'account' => $request['account'],
                'content_sha256' => $request['content_sha256'], 'draft_id' => 'fixture-draft', 'message_id' => 'fixture-message'];
        });
        $response = $submit($input);
        self::assertSame(200, $response->getStatusCode(), $response->getContent());
        $receipt = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('verified', $receipt['state']);
        self::assertTrue($receipt['stale']);
        self::assertSame([false, true], $pendingStates);
        self::assertSame(1, (int)$this->db->fetchOne('SELECT stale FROM gmail_draft_attempt'));
        self::assertSame($input['body'], $gatewayRequest['body']);
        self::assertSame($draft['fingerprint'], $gatewayRequest['fingerprint']);
        self::assertSame(self::CONTACT, $gatewayRequest['recipient']);
        self::assertStringNotContainsString($writer, json_encode($gatewayRequest, JSON_THROW_ON_ERROR));
        foreach (['roundId', 'jobId', 'contactBasis'] as $field) self::assertArrayNotHasKey($field, $gatewayRequest);
        self::assertTrue($gmail->state($this->finding)['receipt']['stale']);
        self::assertTrue(json_decode($submit($input)->getContent(), true, flags: JSON_THROW_ON_ERROR)['reused']);
        self::assertSame(409, $submit(array_replace($input, ['jobId' => $alternative]))->getStatusCode());
        self::assertSame(1, (int)$this->db->fetchOne('SELECT COUNT(*) FROM gmail_draft_attempt'));
    }

    public function testChosenWizardRouteCanQueueADraftWithoutACandidateRadio(): void
    {
        $this->contact($this->finding, self::CONTACT);
        $path = '/findings/'.$this->finding->getId().'/contact-research';
        $page = $this->request($path);
        self::assertSame(200, $page->getStatusCode());
        $document = new \DOMDocument();
        @$document->loadHTML($page->getContent(), LIBXML_NONET);
        $xpath = new \DOMXPath($document);
        $chosen = $xpath->query('//*[@id="chosen-route"]//form[@data-fixed-channel="email"]')->item(0);
        self::assertInstanceOf(\DOMElement::class, $chosen);
        self::assertSame(1, $xpath->query('.//button[@value="guided_draft"]', $chosen)->length);
        self::assertSame(0, $xpath->query('.//input[@name="candidate"]', $chosen)->length);
        $fields = ['action'=>'guided_draft', 'profile'=>'dry-run', 'language'=>'en'];
        foreach ($xpath->query('.//input[@type="hidden"]', $chosen) as $input) {
            $fields[$input->getAttribute('name')] = $input->getAttribute('value');
        }
        $queued = $this->request($path, $fields);
        self::assertSame(303, $queued->getStatusCode());
        self::assertSame(1, (int) $this->db->fetchOne("SELECT COUNT(*) FROM ai_text_job WHERE kind='writer'"));
    }

    public function testReopenedWriterIdentifiesTheUnchangedGmailReceiptAndExplainsManualTracking(): void
    {
        $account = 'queue-mail@example.invalid';
        $gateway = $this->createMock(GmailDraftGatewayInterface::class);
        $gateway->expects(self::never())->method('submit');
        $gmail = new GmailDraftService($this->db, self::getContainer()->get(EmailPreparationService::class),
            $gateway, $account, self::getContainer()->get(CaseEmailQueue::class));
        self::getContainer()->set(GmailDraftService::class, $gmail);
        $this->contact($this->finding, self::CONTACT);
        $form = $this->form();
        $this->queue($form);
        $writer = $this->worker->once()['job'];
        $page = $this->open($form['round'], $writer);
        $draft = $this->config($page)['initialState']['emailQueue']['draft'];
        self::assertStringContainsString('aria-describedby="email-mail-client-help"', $page->getContent());
        self::assertStringContainsString('markiere die Meldung als versendet', html_entity_decode($page->getContent()));

        $source = [$draft['roundId'], $draft['jobId'], $draft['contactBasis'], $draft['fingerprint']];
        $attempt = [
            'attempt_id'=>(string) Uuid::v7(), 'case_key'=>hash('sha256', $this->finding->getId()),
            'finding_id'=>$this->finding->getId(), 'account'=>$account, 'fingerprint'=>'round-v1:'.implode(':', $source),
            'language'=>$draft['language'], 'recipient'=>$draft['recipient'], 'subject'=>$draft['subject'], 'state'=>'verified',
            'draft_id'=>'fixture-draft', 'message_id'=>'fixture-message', 'created_at'=>date(DATE_ATOM), 'updated_at'=>date(DATE_ATOM),
        ];
        $hash = static fn (string $body): string => GmailDraftService::contentHash($account, $draft['recipient'], $draft['subject'], $body);
        $this->db->insert('gmail_draft_attempt', $attempt + ['content_sha256'=>$hash($draft['body'])]);
        $reopened = $this->config($this->open($form['round'], $writer));
        self::assertTrue($reopened['writerMatchesReceipt']);
        self::assertSame($source, $reopened['initialState']['gmail']['receipt']['writerSource']);

        $this->db->update('gmail_draft_attempt', ['content_sha256'=>$hash($draft['body']."\nChanged in Gmail.")],
            ['attempt_id'=>$attempt['attempt_id']]);
        self::assertFalse($this->config($this->open($form['round'], $writer))['writerMatchesReceipt']);
    }

    public function testExistingReportRoundOpensOnlyForTheContactChosenAtHandoff(): void
    {
        $rounds = self::getContainer()->get(ReportRoundService::class);
        $registry = self::getContainer()->get(ReportRoundCatalog::class)->read();
        $catalogHash = hash('sha256', ReportRoundCatalog::json($registry));
        $round = $rounds->start($this->finding, (string) Uuid::v7(), 'en',
            $rounds->basis($this->finding, 'en')['hash'], ['dry-run'], null, false, false, $catalogHash);
        $job = $this->worker->once()['job'];
        $this->assertUnavailable($this->open($round, $job));

        $this->contact($this->finding, self::CONTACT);
        $this->assertUnavailable($this->open($round, $job));
        $roundPage = $this->request('/findings/'.$this->finding->getId().'/report-rounds?round='.$round);
        self::assertSame(200, $roundPage->getStatusCode());
        $document = new \DOMDocument();
        @$document->loadHTML($roundPage->getContent(), LIBXML_NONET);
        $links = (new \DOMXPath($document))->query('//a[contains(@href, "/prepare-email?") and contains(@href, "contactBasis=")]');
        self::assertSame(1, $links->length);
        $handoff = $links->item(0)->getAttribute('href');
        $draft = $this->config($this->request($handoff))['initialState']['emailQueue']['draft'];
        self::assertSame(self::CONTACT, $draft['recipient']);
        self::assertSame($job, $draft['jobId']);
        self::assertSame($round, $draft['roundId']);

        $this->contact($this->finding, 'replacement@example.invalid');
        $this->assertUnavailable($this->request($handoff));
    }

    private function finding(string $url): Finding
    {
        $finding = self::getContainer()->get(FindingService::class)->createFinding($url, type: 'unclassified', expectedEvidence: 'CASE-EMAIL');
        $run = (new RetestRun())->setFinding($finding)->setMode('browser')->setResult('still_vulnerable')
            ->setFinishedAt(new \DateTimeImmutable())->setRawResult([
                'proofContext' => WorkerProofResolver::captureContext($finding),
                'dialogEvents' => [['message' => 'CASE-EMAIL fixture']],
            ]);
        $this->entityManager->persist($run);
        $this->entityManager->flush();
        self::assertSame('eligible', self::getContainer()->get(ReportProjectionService::class)->refresh($finding)['gate']);
        return $finding;
    }

    private function contact(Finding $finding, string $destination, string $channel = 'email'): void
    {
        $contacts = self::getContainer()->get(ContactRouteService::class);
        $contacts->save($finding, ['mode' => 'manual', 'revision' => $contacts->state($finding)['revision'], 'channel' => $channel, 'destination' => $destination]);
    }

    private function path(?Finding $finding = null): string
    {
        return '/findings/'.($finding ?? $this->finding)->getId().'/prepare-email';
    }

    private function form(): array
    {
        $page = $this->request($this->path().'?queueLang=en');
        $config = $this->config($page);
        $document = new \DOMDocument();
        @$document->loadHTML($page->getContent(), LIBXML_NONET);
        $xpath = new \DOMXPath($document);
        $form = $xpath->query('//form[@data-email-queue-form]')->item(0);
        self::assertInstanceOf(\DOMElement::class, $form);
        self::assertSame('post', strtolower($form->getAttribute('method')));
        self::assertSame($this->path().'/queue', $form->getAttribute('action'));
        self::assertSame(1, $xpath->query('.//select[@name="profile"]/option[@value="dry-run" and not(@disabled)]', $form)->length);
        $fields = ['profile' => 'dry-run'];
        foreach ($xpath->query('.//input[@type="hidden"]', $form) as $input) {
            $fields[$input->getAttribute('name')] = $input->getAttribute('value');
        }
        self::assertSame($config['csrfToken'], $fields['_token']);
        return $fields;
    }

    private function queue(array $form): void
    {
        $response = $this->request($this->path().'/queue', $form);
        self::assertSame(303, $response->getStatusCode(), $response->getContent());
    }

    private function open(string $round, string $job, ?Finding $finding = null): Response
    {
        return $this->request($this->path($finding).'?'.http_build_query(['round' => $round, 'job' => $job]));
    }

    private function assertUnavailable(Response $response): void
    {
        self::assertContains($response->getStatusCode(), [200, 404, 409, 422]);
        if ($response->getStatusCode() === 200) {
            $queue = $this->config($response)['initialState']['emailQueue'];
            self::assertNull($queue['draft'] ?? null);
            self::assertNotEmpty($queue['error']);
        }
    }

    private function request(string $path, array $form = []): Response
    {
        $request = Request::create($path, $form ? 'POST' : 'GET', $form);
        $request->setSession($this->session);
        $response = self::$kernel->handle($request);
        self::$kernel->terminate($request, $response);
        return $response;
    }

    private function config(Response $response): array
    {
        self::assertSame(200, $response->getStatusCode());
        $document = new \DOMDocument();
        @$document->loadHTML($response->getContent(), LIBXML_NONET);
        $script = $document->getElementById('email-preparation-config');
        self::assertInstanceOf(\DOMElement::class, $script);
        return json_decode($script->textContent, true, flags: JSON_THROW_ON_ERROR);
    }

    private function caseState(): array
    {
        $id = $this->finding->getId();
        return [$this->db->fetchAssociative('SELECT * FROM finding WHERE id=?', [$id]),
            $this->db->fetchAssociative('SELECT * FROM finding_contact_route WHERE finding_id=?', [$id]),
            $this->db->fetchAllAssociative('SELECT * FROM disclosure_activity WHERE finding_id=?', [$id])];
    }
}
