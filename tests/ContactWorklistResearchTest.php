<?php

declare(strict_types=1);

namespace App\Tests;

use App\Command\ReportRoundWorkCommand;
use App\Dto\ContactDiscoveryResult;
use App\Entity\{Domain, Finding};
use App\Repository\FindingRepository;
use App\Service\{AiConnectionStore, DisclosureBudget, ContactDiscoveryProviderInterface, ContactDiscoveryService, ContactResearchError, ContactResearchQueue, ContactRouteService, FindingWorkPolicy, FollowUpService, HunterContactProvider, OpenAiWebContactProvider, PublishedContactPage, SecurityTxtProvider};
use App\Service\{CodeGeneration, ContactWorkflowRules, MigrationStatus, ReportRoundWorker, UiTranslator, WorkerFailure, WorkerHeartbeatService, WorkerRuntime};
use App\Service\ContactLookupRecovery;
use App\Service\ContactResearchClaim;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class ContactWorklistResearchTest extends DatabaseTestCase
{
    private Connection $db;
    private Finding $finding;
    private ContactResearchQueue $queue;
    private ContactDiscoveryService $discovery;
    private MockHttpClient $hunter;
    private int $hunterStatus = 200;
    private MockHttpClient $webSearch;
    private MockHttpClient $contactPages;
    private int $webStatus = 200;
    private array $webRequest = [];
    private string $securityStatus = 'not_found';
    private int $securityCalls = 0;
    private ?\Closure $duringSecurity = null;
    private ?\Closure $duringWeb = null;
    private ?\Closure $duringContactPage = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db = $this->entityManager->getConnection();
        foreach (['20261022000000', '20261124000000', '20261124020000', '20261124030000', '20261124040000', '20261124060000', '20261124070000', '20261124100000'] as $version) {
            $this->migrate($this->db, $version);
        }
        $domain = (new Domain())->setHostname('example.org');
        $this->finding = (new Finding())->setDomain($domain)->setType('fixture')->setTitle('Contact fixture')->setUrl('https://example.org/example');
        $this->entityManager->persist($domain);
        $this->entityManager->persist($this->finding);
        $this->entityManager->flush();
        $this->addMember();
        $security = $this->createStub(ContactDiscoveryProviderInterface::class);
        $security->method('id')->willReturn('security_txt');
        $security->method('discover')->willReturnCallback(function (string $hostname): ContactDiscoveryResult {
            ++$this->securityCalls;
            if ($this->duringSecurity !== null) ($this->duringSecurity)();
            $contacts = $this->securityStatus === 'found' ? [['channel'=>'email', 'value'=>'mailto:security@example.org']] : [];
            return new ContactDiscoveryResult($this->securityStatus, 'https://'.$hostname.'/.well-known/security.txt', $contacts);
        });
        $this->hunter = new MockHttpClient(function (): MockResponse {
            $response = ['data' => ['domain' => 'example.org', 'emails' => [
                ['value' => 'contact@example.org', 'type' => 'personal', 'sources' => [['uri' => 'https://example.org/team']]],
            ]]];
            return new MockResponse(json_encode($response, JSON_THROW_ON_ERROR), ['http_code' => $this->hunterStatus, 'response_headers' => ['Content-Type: application/json']]);
        });
        $this->webSearch = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            if ($this->duringWeb !== null) ($this->duringWeb)();
            $this->webRequest = ['url'=>$url, 'method'=>$method, 'body'=>json_decode($options['body'], true, flags:JSON_THROW_ON_ERROR)];
            $page = 'https://example.org/impressum';
            $candidates = [
                ['source'=>$page,'operator'=>'Fixture Operator','email'=>'public@example.org','person'=>'Legal Representative','role'=>'Director','form'=>false],
                ['source'=>'https://example.org/contact','operator'=>'Invented','email'=>'invented@example.org','person'=>'','role'=>'','form'=>true],
            ];
            return new MockResponse(json_encode(['status'=>'completed','usage'=>['input_tokens'=>1000,'output_tokens'=>200],'output'=>[
                ['type'=>'web_search_call','status'=>'completed','action'=>['sources'=>[['url'=>$page],['url'=>'https://outside.org/imprint']]]],
                ['type'=>'message','role'=>'assistant','content'=>[['type'=>'output_text','text'=>json_encode(['pages'=>$candidates]),
                    'annotations'=>[['type'=>'url_citation','url'=>$page,'title'=>'Legal notice']]]]],
            ]], JSON_THROW_ON_ERROR), ['http_code'=>$this->webStatus]);
        });
        $this->contactPages = new MockHttpClient(function (): MockResponse {
            if ($this->duringContactPage !== null) ($this->duringContactPage)();
            return new MockResponse('<html><body>Fixture Operator, Director: Legal Representative. <a href="mailto:public@example.org">Mail</a></body></html>',
                ['response_headers'=>['Content-Type: text/html']]);
        });
        $this->discovery = new ContactDiscoveryService($this->db, new FindingWorkPolicy($this->db), [
            $security, new HunterContactProvider($this->hunter, 'synthetic-hunter-key'),
            new OpenAiWebContactProvider($this->webSearch, new PublishedContactPage($this->contactPages), new AiConnectionStore(APP_TEST_ROOT.'/contacts-'.$this->finding->getId()), 'fixture-web-secret'),
        ], budgets:new DisclosureBudget($this->db));
        $this->queue = new ContactResearchQueue($this->db, self::getContainer()->get(FindingRepository::class), $this->discovery);
    }

    public function testUnexpectedThrowableIsLoggedWithRedactionAndStoredAsAReference(): void
    {
        $exception = new \TypeError('Research failed at https://user:fixture-password@example.invalid/path?plain=fixture-query '
            .'for /relative?plain=fixture-relative. Bearer: "fixture-bearer", api_key="fixture key", '
            .'access_token=fixture-token, sk-proj-fixture-secret '.str_repeat('x', 600));
        $logger = $this->createMock(LoggerInterface::class);
        $reference = null;
        $logger->expects(self::once())->method('error')->willReturnCallback(function (string $message, array $context) use (&$reference, $exception): void {
            self::assertStringContainsString('{reference}', $message);
            self::assertSame(\TypeError::class, $context['class']);
            self::assertSame($exception->getFile(), $context['file']);
            self::assertSame($exception->getLine(), $context['line']);
            self::assertStringContainsString('https://example.invalid/path', $context['detail']);
            self::assertStringNotContainsString('fixture', $context['detail']);
            self::assertStringNotContainsString('?', $context['detail']);
            self::assertLessThanOrEqual(500, strlen($context['detail']));
            self::assertArrayNotHasKey('exception', $context);
            $reference = $context['reference'];
        });
        $findings = $this->createStub(FindingRepository::class);
        $findings->method('find')->willThrowException($exception);
        $queue = new ContactResearchQueue($this->db, $findings, $this->discovery, new WorkerFailure($logger));
        $job = $queue->enqueue($this->finding, 'security_txt', []);
        self::assertSame(['job' => $job, 'state' => 'failed'], $queue->once());
        $stored = $this->db->fetchOne('SELECT error FROM contact_research_job WHERE id = ?', [$job]);
        self::assertMatchesRegularExpression('/^[a-f0-9]{12}$/', $reference);
        self::assertSame('Interner Fehler (Ref '.$reference.')', $stored);
        self::assertSame($stored, ContactResearchError::safe($stored));
        self::assertSame('Internal error (Ref '.$reference.')', ContactResearchError::translate((new UiTranslator('en'))->trans(...), $stored));
        self::assertNull(ContactResearchError::safe($stored.' private error details'));
    }

    public function testWatchingWorkerFinishesItsClaimBeforeExitingForANewGeneration(): void
    {
        $this->recordMigrationsApplied();
        $first = $this->queue->enqueue($this->finding, 'security_txt', []);
        $second = self::getContainer()->get(\App\Service\FindingService::class)->createFinding('https://second.example.invalid/');
        $secondJob = $this->queue->enqueue($second, 'security_txt', []);
        $seconds = 100;
        $tester = $this->watchingWorker($seconds, new NullLogger());
        $this->duringSecurity = function () use ($first, &$seconds): void {
            file_put_contents(APP_TEST_ROOT.'/worker-code/.git/HEAD', str_repeat('b', 40));
            $seconds += 11;
            self::assertSame('running', $this->db->fetchOne('SELECT state FROM contact_research_job WHERE id = ?', [$first]));
        };

        self::assertSame(0, $tester->execute(['--watch' => true]));
        self::assertStringContainsString('Code generation changed.', $tester->getDisplay());
        self::assertSame(1, $this->securityCalls);
        self::assertSame('completed', $this->db->fetchOne('SELECT state FROM contact_research_job WHERE id = ?', [$first]));
        self::assertSame('queued', $this->db->fetchOne('SELECT state FROM contact_research_job WHERE id = ?', [$secondJob]));
    }

    public function testWatchingWorkerWaitsWithoutClaimingWhenAMigrationIsPending(): void
    {
        $this->recordMigrationsApplied();
        $this->db->executeStatement('DELETE FROM doctrine_migration_versions WHERE version = (SELECT MAX(version) FROM doctrine_migration_versions)');
        $job = $this->queue->enqueue($this->finding, 'security_txt', []);
        $seconds = 100;
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('notice')->willReturnCallback(function (string $message, array $context) use ($job, &$seconds): void {
            self::assertSame(1, $context['count']);
            self::assertSame('queued', $this->db->fetchOne('SELECT state FROM contact_research_job WHERE id = ?', [$job]));
            file_put_contents(APP_TEST_ROOT.'/worker-code/.git/HEAD', str_repeat('c', 40));
            $seconds += 11;
        });
        $tester = $this->watchingWorker($seconds, $logger);

        self::assertSame(0, $tester->execute(['--watch' => true]));
        self::assertStringContainsString('Waiting for 1 pending database migration(s).', $tester->getDisplay());
        self::assertSame(0, $this->securityCalls);
        self::assertSame(['state' => 'queued', 'lease_until' => null], $this->db->fetchAssociative('SELECT state, lease_until FROM contact_research_job WHERE id = ?', [$job]));
    }

    private function watchingWorker(int &$seconds, LoggerInterface $logger): CommandTester
    {
        $root = APP_TEST_ROOT.'/worker-code';
        if (!is_dir($root.'/.git')) mkdir($root.'/.git', 0700, true);
        file_put_contents($root.'/.git/HEAD', str_repeat('a', 40));
        $code = new CodeGeneration($root, monotonicSeconds: static function () use (&$seconds): float { return $seconds; });
        $container = self::getContainer();
        $failures = new WorkerFailure($logger);
        $runtime = new WorkerRuntime($code, $container->get(MigrationStatus::class), $container->get(WorkerHeartbeatService::class), $failures, $logger);

        return new CommandTester(new ReportRoundWorkCommand($container->get(ReportRoundWorker::class), $this->queue,
            $this->entityManager, $container->get(ContactWorkflowRules::class), $runtime, $failures,
            $container->get(\App\Service\SettingsService::class)));
    }

    public function testConsentAfterACurrentMissReusesTheSecurityJobAndPublishesSourcedSuggestionsOnce(): void
    {
        $security = $this->queue->enqueueWorklist($this->finding, 'example.org');
        self::assertSame(0, $this->securityCalls);
        self::assertSame(['job'=>$security, 'state'=>'completed'], $this->queue->once());
        self::assertNull($this->queue->once());
        self::assertSame(0, $this->hunter->getRequestsCount());
        $binding = $this->fingerprint();
        self::assertSame($security, $this->queue->enqueueWorklist($this->finding, 'example.org', $binding));
        self::assertSame($security, $this->queue->enqueueWorklist($this->finding, 'example.org', $binding));
        self::assertSame(0, $this->hunter->getRequestsCount());
        self::assertSame('completed', $this->queue->once()['state']);
        $this->queue->enqueueWorklist($this->finding, 'example.org', $binding);
        self::assertNull($this->queue->once());
        self::assertSame(1, $this->securityCalls);
        self::assertSame(1, $this->hunter->getRequestsCount());
        [$hit, $miss] = $this->discovery->history($this->finding);
        self::assertSame(['hunter', 'security_txt'], [$hit['provider'], $miss['provider']]);
        self::assertSame('contact@example.org', $hit['result']['contacts'][0]['value']);
        self::assertSame('https://example.org/team', $hit['result']['contacts'][0]['hunter']['sources'][0]['url']);
        self::assertSame($binding, $hit['result']['case_binding']);
        self::assertSame(0, (int)$this->db->fetchOne('SELECT count(*) FROM finding_contact_route'));
    }

    public static function nonMisses(): array { return [['found'], ['invalid'], ['expired'], ['error']]; }

    #[DataProvider('nonMisses')]
    public function testOnlyAnExplicitSecurityTxtMissActivatesTheGrant(string $status): void
    {
        $this->securityStatus = $status;
        $this->queue->enqueueWorklist($this->finding, 'example.org', $this->fingerprint());
        $this->queue->once();
        self::assertNull($this->queue->once());
        self::assertSame($status, $this->discovery->history($this->finding)[0]['result']['status']);
        self::assertSame(0, $this->hunter->getRequestsCount());
        self::assertNull($this->db->fetchOne('SELECT hunter_job_id FROM contact_work_item'));
    }

    public function testStaleConsentOrWrongDomainCannotScheduleAnyResearch(): void
    {
        $old = $this->fingerprint();
        $this->db->executeStatement('UPDATE finding SET poc_revision=poc_revision+1 WHERE id=?', [$this->finding->getId()]);
        foreach ([['example.org', $old], ['elsewhere.org', $this->fingerprint()], ['example.org', '']] as [$domain, $binding]) {
            try { $this->queue->enqueueWorklist($this->finding, $domain, $binding); self::fail('Mismatched consent was accepted.'); }
            catch (\InvalidArgumentException) {}
        }
        self::assertFalse($this->queue->pending());
        self::assertSame(0, (int)$this->db->fetchOne('SELECT allow_hunter FROM contact_work_item'));
    }

    public function testManualHunterRequiresAPreviousSecurityAttemptAndCurrentConsent(): void
    {
        $binding = $this->fingerprint();
        try { $this->queue->enqueueWorklistHunter($this->finding, 'example.org', $binding); self::fail('Missing security.txt attempt was accepted.'); }
        catch (\DomainException) {}
        $this->securityStatus = 'error';
        $this->queue->enqueue($this->finding, 'security_txt', []);
        self::assertSame('failed', $this->queue->once()['state']);
        self::assertFalse($this->queue->pending());
        foreach ([['example.org', 'stale'], ['different.org', $binding]] as [$domain, $displayedBinding]) {
            try { $this->queue->enqueueWorklistHunter($this->finding, $domain, $displayedBinding); self::fail('Wrong domain or case accepted.'); }
            catch (\InvalidArgumentException) {}
        }
        $id = $this->queue->enqueueWorklistHunter($this->finding, 'example.org', $binding);
        self::assertSame($id, $this->queue->enqueueWorklistHunter($this->finding, 'example.org', $binding));
        self::assertSame(0, $this->hunter->getRequestsCount());
        self::assertSame(['job'=>$id, 'state'=>'completed'], $this->queue->once());
        self::assertNull($this->queue->once());
        self::assertSame(1, $this->hunter->getRequestsCount());
    }

    public function testManualHunterCanAdoptAnOldSourceOnTheSameDomainAndIsRevokedOnRemoval(): void
    {
        $binding = $this->fingerprint();
        $this->db->insert('contact_discovery', ['id'=>'legacy-attempt', 'finding_id'=>$this->finding->getId(), 'provider'=>'security_txt',
            'result'=>json_encode(['status'=>'not_found', 'source'=>'https://old.example.org/security.txt'], JSON_THROW_ON_ERROR), 'fetched_at'=>'2026-11-01']);
        try { $this->queue->enqueueWorklistHunter($this->finding, 'example.org', $binding); self::fail('Legacy contact attempt for another domain was accepted.'); }
        catch (\DomainException) {}
        $this->db->update('contact_discovery', ['result'=>json_encode(['status'=>'not_found', 'source'=>'https://example.org/security.txt'], JSON_THROW_ON_ERROR)], ['id'=>'legacy-attempt']);
        $hunter = $this->queue->enqueueWorklistHunter($this->finding, 'example.org', $binding);
        $this->db->delete('contact_work_item', ['finding_id'=>$this->finding->getId()]);
        $this->addMember();
        self::assertSame(['job'=>$hunter, 'state'=>'failed'], $this->queue->once());
        self::assertNull($this->queue->once());
        self::assertSame(0, $this->hunter->getRequestsCount());
    }

    public static function withdrawals(): array
    {
        return [['removed'], ['removed-and-readded'], ['permission-withdrawn'], ['route'], ['contacted'], ['fixed'], ['case-blocked'], ['domain-blocked'], ['changed-evidence']];
    }

    #[DataProvider('withdrawals')]
    public function testHunterRechecksMembershipFirstContactRouteAndPermissionBeforeDispatch(string $change): void
    {
        $this->queue->enqueueWorklist($this->finding, 'example.org', $this->fingerprint());
        self::assertSame('completed', $this->queue->once()['state']);
        self::assertTrue($this->queue->pending());
        $id = $this->finding->getId();
        switch ($change) {
            case 'removed':
            case 'removed-and-readded':
                $this->db->delete('contact_work_item', ['finding_id'=>$id]);
                if ($change === 'removed-and-readded') $this->addMember();
                break;
            case 'permission-withdrawn':
                $this->queue->enqueueWorklist($this->finding, 'example.org');
                break;
            case 'route':
                $this->chooseRoute();
                break;
            case 'case-blocked':
            case 'domain-blocked':
                (new FollowUpService($this->db))->save($this->finding, ['scope'=>$change === 'case-blocked' ? 'case' : 'domain', 'contact_blocked'=>'1']);
                break;
            case 'contacted':
                $this->db->update('finding', ['contacted_at'=>'2026-11-24 12:00:00'], ['id'=>$id]);
                break;
            case 'fixed':
                $this->db->update('finding', ['review_state'=>'confirmed_fixed'], ['id'=>$id]);
                break;
            case 'changed-evidence':
                $this->db->executeStatement('UPDATE finding SET poc_revision=poc_revision+1 WHERE id=?', [$id]);
                break;
        }
        self::assertSame('failed', $this->queue->once()['state']);
        self::assertNull($this->queue->once());
        self::assertSame(0, $this->hunter->getRequestsCount());
        self::assertSame(0, (int)$this->db->fetchOne('SELECT count(*) FROM hunter_domain_lookup'));
    }

    public function testSelectionDuringSecurityTxtStopsTheChainBeforeAHunterJobIsCreated(): void
    {
        $this->duringSecurity = fn () => $this->chooseRoute();
        $job = $this->queue->enqueueWorklist($this->finding, 'example.org', $this->fingerprint());
        self::assertSame('failed', $this->queue->once()['state']);
        self::assertSame('job_state_changed', $this->interruptions($job)['failure']['code']);
        self::assertNull($this->queue->once());
        self::assertSame(0, (int)$this->db->fetchOne("SELECT COUNT(*) FROM contact_research_job WHERE provider='hunter'"));
    }

    public function testLateSecurityTxtMissCannotCompleteExpiredJobOrQueueHunter(): void
    {
        $job = $this->queue->enqueueWorklist($this->finding, 'example.org', $this->fingerprint());
        $otherDb = DriverManager::getConnection(['driver'=>'pdo_sqlite', 'path'=>APP_TEST_ROOT.'/database.sqlite']);
        $otherWorker = new ContactResearchQueue($otherDb, self::getContainer()->get(FindingRepository::class), $this->discovery);
        $expired = null;
        $this->duringSecurity = static function () use ($job, $otherDb, $otherWorker, &$expired): void {
            $otherDb->update('contact_research_job', ['lease_until'=>1], ['id'=>$job]);
            $expired = $otherWorker->once();
        };

        try {
            self::assertNull($this->queue->once());
            self::assertSame(['job'=>$job, 'state'=>'failed'], $expired);
            self::assertNull($otherWorker->once());
        } finally {
            $otherDb->close();
        }
        self::assertSame(1, $this->securityCalls);
        self::assertSame(['failed', ContactResearchError::LEASE, null], $this->db->fetchNumeric(
            'SELECT state, error, lease_until FROM contact_research_job WHERE id=?', [$job],
        ));
        self::assertFalse($this->db->fetchOne('SELECT 1 FROM contact_discovery WHERE id=?', [$job]));
        self::assertFalse($this->db->fetchOne("SELECT 1 FROM contact_research_job WHERE provider='hunter'"));
        $details = $this->interruptions($job);
        self::assertSame('lease_expired', $details['failure']['code']);
        self::assertLessThan(0, $details['failure']['lease_remaining_seconds']);
        self::assertIsInt($details['failure']['claimed_at']);
        self::assertFalse($details['failure']['had_provider_result']);
        self::assertTrue($details['discarded_claim']['had_provider_result']);
    }

    public function testSecurityTxtRenewsAroundEachRequestAndCoalescesDuringTheResultGracePeriod(): void
    {
        $job = $this->queue->enqueueWorklist($this->finding, 'example.org');
        $this->db->update('contact_research_job', ['created_at'=>'2020-01-01'], ['id'=>$job]);
        $findings = $this->createStub(FindingRepository::class);
        $findings->method('find')->willReturnCallback(function () use ($job): Finding {
            $this->db->update('contact_research_job', ['lease_until'=>time() + 2], ['id'=>$job]);
            return $this->finding;
        });
        $otherDb = DriverManager::getConnection(['driver'=>'pdo_sqlite', 'path'=>APP_TEST_ROOT.'/database.sqlite']);
        $otherWorker = new ContactResearchQueue($otherDb, self::getContainer()->get(FindingRepository::class), $this->discovery);
        $urls = [];
        $http = new MockHttpClient(function (string $method, string $url) use ($job, $otherDb, $otherWorker, &$urls): MockResponse {
            $urls[] = $url;
            self::assertGreaterThan(time() + 60, $this->db->fetchOne('SELECT lease_until FROM contact_research_job WHERE id=?', [$job]));
            self::assertFalse($otherWorker->pending());
            self::assertNull($otherWorker->once());
            if (count($urls) === 1) {
                $this->db->update('contact_research_job', ['lease_until'=>time() + 2], ['id'=>$job]);
                return new MockResponse('', ['http_code'=>302, 'response_headers'=>['location: /security.txt']]);
            }
            $otherDb->update('contact_research_job', ['lease_until'=>time() - 1], ['id'=>$job]);
            self::assertNull($otherWorker->once());
            self::assertSame($job, $this->queue->enqueueWorklist($this->finding, 'example.org'));
            return new MockResponse("Contact: mailto:security@example.org\nExpires: ".(new \DateTimeImmutable('+1 day'))->format(DATE_ATOM),
                ['response_headers'=>['content-type: text/plain']]);
        });
        $discovery = new ContactDiscoveryService($this->db, new FindingWorkPolicy($this->db), [new SecurityTxtProvider($http)]);
        $worker = new ContactResearchQueue($this->db, $findings, $discovery);
        try {
            self::assertSame(['job'=>$job, 'state'=>'completed'], $worker->once());
            self::assertSame(['https://example.org/.well-known/security.txt', 'https://example.org/security.txt'], $urls);
            self::assertSame('found', $this->db->fetchOne("SELECT json_extract(result,'$.status') FROM contact_discovery WHERE id=?", [$job]));
            self::assertSame(1, (int) $this->db->fetchOne('SELECT count(*) FROM contact_research_job'));
        } finally {
            $otherDb->close();
        }
    }

    public function testLateValidOutcomeIsPublishedEvenIfTheLeaseWasNotRenewed(): void
    {
        $job = $this->queue->enqueueWorklist($this->finding, 'example.org');
        $this->securityStatus = 'found';
        $this->duringSecurity = fn () => $this->db->update('contact_research_job', ['lease_until'=>time() - 1], ['id'=>$job]);

        self::assertSame(['job'=>$job, 'state'=>'completed'], $this->queue->once());
        self::assertSame('found', $this->discovery->history($this->finding)[0]['result']['status']);
        self::assertNull($this->db->fetchOne('SELECT interruption FROM contact_research_job WHERE id=?', [$job]));
    }

    public function testValidSecurityTxtCanBePublishedAfterGraceByTheSameClaim(): void
    {
        $job = $this->queue->enqueueWorklist($this->finding, 'example.org', $this->fingerprint());
        $http = new MockHttpClient(function () use ($job): MockResponse {
            $this->db->update('contact_research_job', ['lease_until'=>time() - ContactResearchClaim::RESULT_GRACE_SECONDS - 1], ['id'=>$job]);
            return new MockResponse("Contact: mailto:security@example.org\nExpires: ".(new \DateTimeImmutable('+1 day'))->format(DATE_ATOM),
                ['response_headers'=>['content-type: text/plain']]);
        });
        $discovery = new ContactDiscoveryService($this->db, new FindingWorkPolicy($this->db), [new SecurityTxtProvider($http)]);
        $worker = new ContactResearchQueue($this->db, self::getContainer()->get(FindingRepository::class), $discovery);

        self::assertSame(['job'=>$job, 'state'=>'completed'], $worker->once());
        $result = $discovery->history($this->finding)[0]['result'];
        self::assertSame('found', $result['status']);
        self::assertSame('mailto:security@example.org', $result['contacts'][0]['value']);
        self::assertSame(1, $http->getRequestsCount());
        self::assertNull($worker->once());
        self::assertFalse($this->db->fetchOne("SELECT 1 FROM contact_research_job WHERE provider='hunter'"));
    }

    public function testSecurityTxtResultAfterGraceYieldsToANewerJobOnTheSameCase(): void
    {
        $job = $this->queue->enqueue($this->finding, 'security_txt', []);
        $this->db->update('contact_research_job', ['created_at'=>'2020-01-01'], ['id'=>$job]);
        $this->securityStatus = 'found';
        $newer = null;
        $this->duringSecurity = function () use ($job, &$newer): void {
            $this->db->update('contact_research_job', ['lease_until'=>time() - 30], ['id'=>$job]);
            $newer = $this->queue->enqueue($this->finding, 'security_txt', []);
        };

        self::assertSame(['job'=>$job, 'state'=>'failed'], $this->queue->once());
        self::assertSame('queued', $this->db->fetchOne('SELECT state FROM contact_research_job WHERE id=?', [$newer]));
        self::assertSame([], $this->discovery->history($this->finding));
        self::assertSame('job_state_changed', $this->interruptions($job)['failure']['code']);
        $this->duringSecurity = null;
        self::assertSame(['job'=>$newer, 'state'=>'completed'], $this->queue->once());
    }

    public function testGracePeriodDoesNotRenewTheLeaseOrFollowARedirect(): void
    {
        $job = $this->queue->enqueueWorklist($this->finding, 'example.org');
        $http = new MockHttpClient(function () use ($job): MockResponse {
            $this->db->update('contact_research_job', ['lease_until'=>time() - 1], ['id'=>$job]);
            return new MockResponse('', ['http_code'=>302, 'response_headers'=>['location: /security.txt']]);
        });
        $discovery = new ContactDiscoveryService($this->db, new FindingWorkPolicy($this->db), [new SecurityTxtProvider($http)]);
        $worker = new ContactResearchQueue($this->db, self::getContainer()->get(FindingRepository::class), $discovery);

        self::assertSame(['job'=>$job, 'state'=>'failed'], $worker->once());
        self::assertSame(1, $http->getRequestsCount());
        self::assertSame([], $discovery->history($this->finding));
        $detail = $this->interruptions($job)['failure'];
        self::assertSame('lease_expired', $detail['code']);
        self::assertLessThan(0, $detail['lease_remaining_seconds']);
    }

    public function testExpiredClaimRecordsAWorkerRestartWhenItsNamedWorkerHasStartedAgain(): void
    {
        $job = $this->queue->enqueueWorklist($this->finding, 'example.org');
        $this->db->update('contact_research_job', [
            'state'=>'running', 'claim_token'=>'fixture-claim', 'claimed_by'=>'contacts-fixture',
            'claimed_at'=>time() - 120, 'lease_until'=>time() - 30,
        ], ['id'=>$job]);
        $now = new \DateTimeImmutable();
        (new WorkerHeartbeatService($this->db))->signal(WorkerHeartbeatService::REPORT, 'contacts-fixture', $now, $now, str_repeat('a', 64));

        self::assertSame(['job'=>$job, 'state'=>'failed'], $this->queue->once());
        $detail = $this->interruptions($job)['failure'];
        self::assertSame('worker_restart', $detail['code']);
        self::assertFalse($detail['had_provider_result']);
        self::assertSame(0, $this->securityCalls);
    }

    public function testSecondWorkersClaimWinsEvenWhenTheOriginalWorkerReturnsFirst(): void
    {
        $job = $this->queue->enqueueWorklist($this->finding, 'example.org');
        $otherDb = DriverManager::getConnection(['driver'=>'pdo_sqlite', 'path'=>APP_TEST_ROOT.'/database.sqlite']);
        $firstWorker = new \Fiber($this->queue->once(...));
        $second = $this->createStub(ContactDiscoveryProviderInterface::class);
        $second->method('id')->willReturn('security_txt');
        $second->method('discover')->willReturnCallback(function () use ($firstWorker, $job): ContactDiscoveryResult {
            $firstWorker->resume();
            self::assertNull($firstWorker->getReturn());
            self::assertSame('running', $this->db->fetchOne('SELECT state FROM contact_research_job WHERE id=?', [$job]));
            self::assertFalse($this->db->fetchOne('SELECT 1 FROM contact_discovery WHERE id=?', [$job]));
            return new ContactDiscoveryResult('not_found', 'https://example.org/.well-known/security.txt');
        });
        $discovery = new ContactDiscoveryService($otherDb, new FindingWorkPolicy($otherDb), [$second]);
        $otherWorker = new ContactResearchQueue($otherDb, self::getContainer()->get(FindingRepository::class), $discovery);
        $this->securityStatus = 'found';
        $this->duringSecurity = static fn () => \Fiber::suspend();
        try {
            $firstWorker->start();
            $originalClaim = $this->db->fetchOne('SELECT claim_token FROM contact_research_job WHERE id=?', [$job]);
            $otherDb->update('contact_research_job', ['state'=>'queued', 'lease_until'=>null], ['id'=>$job]);
            self::assertSame(['job'=>$job, 'state'=>'completed'], $otherWorker->once());
            self::assertNotSame($originalClaim, $otherDb->fetchOne('SELECT claim_token FROM contact_research_job WHERE id=?', [$job]));
        } finally {
            $otherDb->close();
        }
        self::assertSame('not_found', $this->discovery->history($this->finding)[0]['result']['status']);
        self::assertNull($this->db->fetchOne('SELECT error FROM contact_research_job WHERE id=?', [$job]));
        $detail = $this->interruptions($job)['discarded_claim'];
        self::assertSame('worker_replaced', $detail['code']);
        self::assertTrue($detail['had_provider_result']);
    }

    public function testFindingBindingChangeDiscardsValidSecurityTxtResult(): void
    {
        $job = $this->queue->enqueueWorklist($this->finding, 'example.org');
        $this->securityStatus = 'found';
        $this->duringSecurity = fn () => $this->db->update('finding', ['url'=>'https://example.org/changed'], ['id'=>$this->finding->getId()]);

        self::assertSame(['job'=>$job, 'state'=>'failed'], $this->queue->once());
        self::assertSame([], $this->discovery->history($this->finding));
        $detail = $this->interruptions($job)['failure'];
        self::assertSame('binding_mismatch', $detail['code']);
        self::assertTrue($detail['had_provider_result']);
        self::assertGreaterThan(0, $detail['lease_remaining_seconds']);
    }

    public function testWebResultSurvivesShortExpiryInTheLastSourceRequest(): void
    {
        $revision = $this->discovery->providerOptions($this->finding)['ai_web']['revision'];
        $job = $this->queue->enqueueWorklistWeb($this->finding, 'example.org', $this->fingerprint(), false, $revision);
        $this->duringContactPage = fn () => $this->db->update('contact_research_job', ['lease_until'=>time() - 1], ['id'=>$job]);

        self::assertSame(['job'=>$job, 'state'=>'completed'], $this->queue->once());
        self::assertSame('found', $this->discovery->history($this->finding)[0]['result']['status']);
        self::assertSame(1, $this->webSearch->getRequestsCount());
        self::assertSame(1, $this->contactPages->getRequestsCount());
    }

    public function testLateFirstPublicationRequiresTheExactFingerprintAfterManualConfirmation(): void
    {
        $this->securityStatus = 'found';
        $published = $this->queue->enqueueWorklist($this->finding, 'example.org');
        self::assertSame(['job'=>$published, 'state'=>'completed'], $this->queue->once());
        $this->db->update('contact_research_job', ['created_at'=>'2020-01-01'], ['id'=>$published]);
        $late = $this->queue->enqueueWorklist($this->finding, 'example.org');
        $this->duringSecurity = function () use ($late): void {
            $this->db->update('finding', ['status'=>'verified', 'manual_assessment'=>'confirmed'], ['id'=>$this->finding->getId()]);
            $this->db->update('contact_research_job', ['lease_until'=>time() - 1], ['id'=>$late]);
        };

        self::assertSame(['job'=>$late, 'state'=>'failed'], $this->queue->once());
        self::assertSame('binding_mismatch', $this->interruptions($late)['failure']['code']);
        $history = $this->discovery->history($this->finding);
        self::assertSame([$published], array_column($history, 'id'));
        self::assertSame('found', $history[0]['result']['status']);
    }

    public function testRecoveryUsesTheCurrentWebJobLeaseAndItsGracePeriod(): void
    {
        $revision = $this->discovery->providerOptions($this->finding)['ai_web']['revision'];
        $job = $this->queue->enqueueWorklistWeb($this->finding, 'example.org', $this->fingerprint(), false, $revision);
        $other = DriverManager::getConnection($this->db->getParams());
        $this->duringWeb = function () use ($job, $other): void {
            $recovery = new ContactLookupRecovery($other);
            $lookup = $other->fetchOne('SELECT id FROM ai_web_domain_lookup');
            $other->update('ai_web_domain_lookup', ['fetched_at'=>'2020-01-01'], ['id'=>$lookup]);
            foreach ([time() + 60, time() - 1] as $lease) {
                $other->update('contact_research_job', ['lease_until'=>$lease], ['id'=>$job]);
                self::assertFalse($recovery->resolve('example.org', $lookup, provider: 'ai_web'));
                self::assertSame(['running', $lease], $other->fetchNumeric('SELECT state, lease_until FROM contact_research_job WHERE id=?', [$job]));
                self::assertSame('pending', $this->discovery->providerOptions($this->finding)['ai_web']['unsettled'][0]['status']);
            }
            $other->update('contact_research_job', ['lease_until'=>time() - 30], ['id'=>$job]);
            self::assertTrue($recovery->resolve('example.org', $lookup, provider: 'ai_web'));
        };

        try {
            self::assertNull($this->queue->once());
            self::assertSame(['failed', ContactLookupRecovery::WEB_TIMED_OUT, null], $other->fetchNumeric('SELECT state, error, lease_until FROM contact_research_job WHERE id=?', [$job]));
            self::assertSame('failed', $other->fetchOne('SELECT state FROM ai_web_domain_lookup'));
            self::assertSame(0, $this->contactPages->getRequestsCount());
        } finally {
            $other->close();
        }
    }

    public function testBusyLeaseRenewalBeforeDispatchReleasesThePaidReservation(): void
    {
        $revision = $this->discovery->providerOptions($this->finding)['ai_web']['revision'];
        $job = $this->queue->enqueueWorklistWeb($this->finding, 'example.org', $this->fingerprint(), false, $revision);
        $this->db->executeStatement("CREATE TRIGGER shorten_lease_after_web_reservation AFTER INSERT ON ai_web_domain_lookup
            BEGIN UPDATE contact_research_job SET lease_until=unixepoch()+10 WHERE state='running'; END");
        $db = new class($this->db->getParams(), $this->db->getDriver()) extends Connection {
            public Connection $locker;
            public bool $renewalBlocked = false;

            public function fetchOne(string $query, array $params = [], array $types = []): mixed
            {
                if (!str_starts_with($query, 'UPDATE contact_research_job SET lease_until=')) {
                    return parent::fetchOne($query, $params, $types);
                }
                $this->locker->beginTransaction();
                try {
                    $this->locker->executeStatement('UPDATE contact_research_job SET state=state WHERE 0');
                    return parent::fetchOne($query, $params, $types);
                } catch (LockWaitTimeoutException $error) {
                    $this->renewalBlocked = true;
                    throw $error;
                } finally {
                    $this->locker->rollBack();
                }
            }
        };
        $db->locker = DriverManager::getConnection($this->db->getParams());
        try {
            $db->executeStatement('PRAGMA busy_timeout=0');
            $web = new OpenAiWebContactProvider($this->webSearch, new PublishedContactPage($this->contactPages),
                new AiConnectionStore(APP_TEST_ROOT.'/contacts-'.$this->finding->getId()), 'fixture-web-secret');
            $discovery = new ContactDiscoveryService($db, new FindingWorkPolicy($db), [$web], budgets: new DisclosureBudget($db));
            $worker = new ContactResearchQueue($db, self::getContainer()->get(FindingRepository::class), $discovery);

            self::assertSame(['job'=>$job, 'state'=>'failed'], $worker->once());
            self::assertTrue($db->renewalBlocked);
            self::assertSame(0, $this->webSearch->getRequestsCount());
            self::assertSame(['rejected', 0], $this->db->fetchNumeric('SELECT state, reserved_credits FROM ai_web_domain_lookup'));
            self::assertSame(0, $this->db->fetchOne('SELECT charged FROM disclosure_spend'));
            self::assertFalse($discovery->providerOptions($this->finding)['ai_web']['blocked']);
        } finally {
            $db->locker->close();
            $db->close();
        }
    }

    public function testChangedWebRevisionDuringProviderRequestPreventsCasePublication(): void
    {
        $revision = $this->discovery->providerOptions($this->finding)['ai_web']['revision'];
        $job = $this->queue->enqueueWorklistWeb($this->finding, 'example.org', $this->fingerprint(), false, $revision);
        $this->duringWeb = fn () => $this->db->update('contact_work_item', ['web_revision'=>'changed'], ['finding_id'=>$this->finding->getId()]);

        self::assertSame(['job'=>$job, 'state'=>'failed'], $this->queue->once());
        $outcome = $this->discovery->history($this->finding)[0]['result'];
        self::assertSame('error', $outcome['status']);
        self::assertSame([], $outcome['contacts']);
        self::assertSame('completed', $this->db->fetchOne('SELECT state FROM ai_web_domain_lookup'));
        self::assertSame('binding_mismatch', $this->interruptions($job)['failure']['code']);
        self::assertTrue($this->interruptions($job)['failure']['had_provider_result']);
    }

    public static function paidProviders(): array
    {
        return [['hunter'], ['ai_web']];
    }

    #[DataProvider('paidProviders')]
    public function testReaperPublishesASettledPaidLookupWithTheOriginalClaim(string $provider): void
    {
        $job = $provider === 'hunter'
            ? $this->queue->enqueueWorklistHunter($this->finding, 'example.org', $this->fingerprint(), false)
            : $this->queue->enqueueWorklistWeb($this->finding, 'example.org', $this->fingerprint(), false,
                $this->discovery->providerOptions($this->finding)['ai_web']['revision']);
        $this->interruptBeforeCaseCommit($job);
        $ledger = ContactDiscoveryService::ledger($provider);
        $lookup = $this->db->fetchOne('SELECT id FROM '.$ledger);
        $spend = $this->db->fetchAllAssociative('SELECT * FROM disclosure_spend');
        self::assertSame(['completed', 1], $this->db->fetchNumeric('SELECT state,reserved_credits FROM '.$ledger));
        $this->db->update('contact_research_job', ['lease_until'=>time() - 30], ['id'=>$job]);

        self::assertSame(['job'=>$job, 'state'=>'completed'], $this->queue->once());
        $result = $this->discovery->history($this->finding)[0]['result'];
        self::assertSame('found', $result['status']);
        self::assertSame($lookup, $result['metadata']['lookup_id']);
        self::assertSame($this->fingerprint(), $result['case_binding']);
        self::assertArrayNotHasKey('claim_fingerprint', $result);
        self::assertSame(1, $this->db->fetchOne('SELECT COUNT(*) FROM '.$ledger));
        self::assertSame($spend, $this->db->fetchAllAssociative('SELECT * FROM disclosure_spend'));
        self::assertSame(1, $this->hunter->getRequestsCount() + $this->webSearch->getRequestsCount());
        self::assertNull($this->queue->once());
    }

    public static function invalidPaidRecovery(): array
    {
        return [['claim'], ['lookup'], ['binding'], ['superseded'], ['pending'], ['unknown']];
    }

    public function testReaperAndReturningWorkerPublishASettledLookupOnlyOnce(): void
    {
        $db = new class($this->db->getParams(), $this->db->getDriver()) extends Connection {
            public ?\Closure $afterCommit = null;

            public function commit(): void
            {
                parent::commit();
                $callback = $this->afterCommit;
                $this->afterCommit = null;
                if ($callback !== null) $callback();
            }
        };
        $reaped = null;
        $job = $this->queue->enqueueWorklistHunter($this->finding, 'example.org', $this->fingerprint(), false);
        $http = new MockHttpClient(function () use ($db, $job, &$reaped): MockResponse {
            $db->afterCommit = function () use ($job, &$reaped): void {
                $this->db->update('contact_research_job', ['lease_until'=>time() - 30], ['id'=>$job]);
                $reaped = $this->queue->once();
            };
            return new MockResponse('{"data":{"domain":"example.org","emails":[]}}', ['response_headers'=>['Content-Type: application/json']]);
        });
        $discovery = new ContactDiscoveryService($db, new FindingWorkPolicy($db), [new HunterContactProvider($http, 'synthetic-hunter-key')]);
        $worker = new ContactResearchQueue($db, self::getContainer()->get(FindingRepository::class), $discovery);

        try {
            self::assertNull($worker->once());
            self::assertSame(['job'=>$job, 'state'=>'completed'], $reaped);
            self::assertSame('not_found', $this->discovery->history($this->finding)[0]['result']['status']);
            self::assertSame(1, $http->getRequestsCount());
            self::assertSame(1, $this->db->fetchOne('SELECT COUNT(*) FROM contact_discovery'));
            self::assertSame([1, 1], $this->db->fetchNumeric('SELECT COUNT(*),SUM(reserved_credits) FROM hunter_domain_lookup'));
        } finally {
            $db->close();
        }
    }

    #[DataProvider('invalidPaidRecovery')]
    public function testReaperLeavesUnconfirmedPaidLookupUnpublished(string $change): void
    {
        $job = $this->queue->enqueueWorklistHunter($this->finding, 'example.org', $this->fingerprint(), false);
        $this->interruptBeforeCaseCommit($job);
        $this->db->update('contact_research_job', ['lease_until'=>time() - 30], ['id'=>$job]);
        $newer = null;
        switch ($change) {
            case 'claim':
                $this->db->update('contact_research_job', ['claim_token'=>'new-fixture-claim'], ['id'=>$job]);
                break;
            case 'lookup':
                $this->db->executeStatement("INSERT INTO hunter_domain_lookup (id,domain,state,result,fetched_at,reserved_credits)
                    SELECT 'different-lookup',domain,state,result,fetched_at,reserved_credits FROM hunter_domain_lookup");
                $this->db->executeStatement("UPDATE contact_discovery SET result=json_set(result,'$.metadata.lookup_id','different-lookup') WHERE id=?", [$job]);
                break;
            case 'binding':
                $this->db->update('finding', ['status'=>'verified', 'manual_assessment'=>'confirmed'], ['id'=>$this->finding->getId()]);
                break;
            case 'superseded':
                $this->db->executeStatement("INSERT INTO contact_research_job (id,finding_id,provider,hostname,case_binding,consent,state,created_at,worklist_only)
                    SELECT 'newer-job',finding_id,provider,hostname,case_binding,consent,'queued',created_at,worklist_only
                    FROM contact_research_job WHERE id=?", [$job]);
                $newer = 'newer-job';
                break;
            case 'pending':
            case 'unknown':
                $this->db->executeStatement('UPDATE hunter_domain_lookup SET state=?', [$change]);
                break;
        }

        self::assertSame(['job'=>$job, 'state'=>'failed'], $this->queue->once());
        self::assertSame([], $this->discovery->history($this->finding)[0]['result']['contacts']);
        if ($newer !== null) {
            self::assertSame('queued', $this->db->fetchOne('SELECT state FROM contact_research_job WHERE id=?', [$newer]));
        }
        if (in_array($change, ['pending', 'unknown'], true)) {
            self::assertTrue($this->discovery->providerOptions($this->finding)['hunter']['blocked']);
            self::assertSame($change, $this->db->fetchOne('SELECT state FROM hunter_domain_lookup'));
        }
        self::assertSame(1, $this->hunter->getRequestsCount());
    }

    private function interruptBeforeCaseCommit(string $job): void
    {
        $this->db->executeStatement("CREATE TRIGGER interrupt_case_commit BEFORE UPDATE OF state ON contact_research_job
            WHEN NEW.state='completed' BEGIN SELECT RAISE(ABORT, 'fixture interrupted case commit'); END");
        try {
            $this->queue->once();
            self::fail('Expected an interruption before the case commit.');
        } catch (\Doctrine\DBAL\Exception $error) {
            self::assertStringContainsString('fixture interrupted case commit', $error->getMessage());
        } finally {
            $this->db->executeStatement('DROP TRIGGER interrupt_case_commit');
        }
        self::assertSame('running', $this->db->fetchOne('SELECT state FROM contact_research_job WHERE id=?', [$job]));
        self::assertSame('pending', $this->db->fetchOne("SELECT json_extract(result,'$.status') FROM contact_discovery WHERE id=?", [$job]));
    }

    public function testReaperDetectsButCannotAdoptAnUnboundCompletedLedgerEntry(): void
    {
        $revision = $this->discovery->providerOptions($this->finding)['ai_web']['revision'];
        $job = $this->queue->enqueueWorklistWeb($this->finding, 'example.org', $this->fingerprint(), false, $revision);
        self::assertSame('completed', $this->queue->once()['state']);

        // Recreate an exit after ledger settlement and before case publication.
        $this->db->executeStatement("UPDATE contact_discovery SET result=json_object('status','pending',
            'metadata',json_object('lookup_id',json_extract(result,'$.metadata.lookup_id'))) WHERE id=?", [$job]);
        $this->db->update('contact_research_job', ['state'=>'running', 'lease_until'=>time() - 30], ['id'=>$job]);

        self::assertSame(['job'=>$job, 'state'=>'failed'], $this->queue->once());
        self::assertSame('lease_expired', $this->interruptions($job)['failure']['code']);
        self::assertTrue($this->interruptions($job)['failure']['had_provider_result']);
        self::assertSame(1, $this->webSearch->getRequestsCount());
    }

    public function testExpiredPaidJobAndPendingCaseResultFailAtomically(): void
    {
        $job = $this->queue->enqueueWorklistHunter($this->finding, 'example.org', $this->fingerprint(), false);
        self::assertSame(['job'=>$job, 'state'=>'completed'], $this->queue->once());
        $this->db->executeStatement("UPDATE contact_discovery SET result=json_set(result,'$.status','pending') WHERE id=?", [$job]);
        $this->db->update('contact_research_job', ['state'=>'running', 'lease_until'=>time() - 30], ['id'=>$job]);
        $this->db->executeStatement("CREATE TRIGGER fail_case_error BEFORE UPDATE OF result ON contact_discovery
            WHEN json_extract(NEW.result,'$.status')='error' BEGIN SELECT RAISE(ABORT, 'fixture case error write failed'); END");
        $states = "SELECT j.state, json_extract(d.result,'$.status') FROM contact_research_job j
            JOIN contact_discovery d ON d.id=j.id WHERE j.id=?";

        try {
            $this->queue->once();
            self::fail('Expected the failure transaction to roll back.');
        } catch (\Doctrine\DBAL\Exception $error) {
            self::assertStringContainsString('fixture case error write failed', $error->getMessage());
        }
        self::assertSame(['running', 'pending'], $this->db->fetchNumeric($states, [$job]));
        $this->db->executeStatement('DROP TRIGGER fail_case_error');
        self::assertSame(['job'=>$job, 'state'=>'failed'], $this->queue->once());
        self::assertSame(['failed', 'error'], $this->db->fetchNumeric($states, [$job]));
        self::assertSame(1, $this->hunter->getRequestsCount());
    }

    private function interruptions(string $job): array
    {
        return json_decode($this->db->fetchOne('SELECT interruption FROM contact_research_job WHERE id=?', [$job]), true, flags: JSON_THROW_ON_ERROR);
    }

    public function testUnknownPaidOutcomeRemainsReservedEvenAfterAFreshlyAcknowledgedRetry(): void
    {
        $this->hunterStatus = 500;
        for ($attempt = 0; $attempt < 2; ++$attempt) {
            $this->queue->enqueueWorklist($this->finding, 'example.org', $this->fingerprint());
            self::assertSame('completed', $this->queue->once()['state']);
            self::assertSame('failed', $this->queue->once()['state']);
            self::assertFalse($this->queue->pending());
            $this->db->executeStatement("UPDATE contact_research_job SET created_at='2020-01-01'");
        }
        self::assertSame(2, $this->securityCalls);
        self::assertSame(1, $this->hunter->getRequestsCount());
        self::assertSame('unknown', $this->db->fetchOne('SELECT state FROM hunter_domain_lookup'));
        self::assertSame(1, (int)$this->db->fetchOne('SELECT sum(reserved_credits) FROM hunter_domain_lookup'));
    }

    public function testExplicitWebFallbackCreatesOnlyCitedAndPublishedSuggestions(): void
    {
        $revision = $this->discovery->providerOptions($this->finding)['ai_web']['revision'];
        $security = $this->queue->enqueueWorklistWeb($this->finding, 'example.org', $this->fingerprint(), true, $revision);
        self::assertSame(['job'=>$security,'state'=>'completed'], $this->queue->once());
        self::assertSame(0, $this->webSearch->getRequestsCount());
        self::assertSame($security, $this->queue->enqueueWorklistWeb($this->finding, 'example.org', $this->fingerprint(), true, $revision));
        self::assertSame('completed', $this->queue->once()['state']);
        self::assertSame(1, $this->webSearch->getRequestsCount());
        self::assertSame(1, $this->contactPages->getRequestsCount());
        self::assertSame(0, $this->hunter->getRequestsCount());
        self::assertSame(['POST','https://api.openai.com/v1/responses'], [$this->webRequest['method'],$this->webRequest['url']]);
        $body = $this->webRequest['body'];
        self::assertSame(['example.org',1,900,false], [$body['input'],$body['max_tool_calls'],$body['max_output_tokens'],$body['store']]);
        self::assertSame(['example.org'], $body['tools'][0]['filters']['allowed_domains']);
        self::assertStringNotContainsString($this->finding->getId(), json_encode($body));
        self::assertStringNotContainsString($this->finding->getUrl(), json_encode($body));
        $hit = $this->discovery->history($this->finding)[0];
        self::assertSame('ai_web', $hit['provider']);
        self::assertSame(['public@example.org'], array_column($hit['result']['contacts'], 'value'));
        self::assertSame('imprint', $hit['result']['contacts'][0]['ai_web']['source_type']);
        self::assertArrayNotHasKey('person', $hit['result']['contacts'][0]['ai_web']);
        self::assertSame([['url'=>'https://example.org/impressum','title'=>'Legal notice','type'=>'imprint']], $hit['result']['metadata']['sources']);
        self::assertSame('Fixture Operator', $hit['result']['metadata']['operators'][0]['name']);
        self::assertSame(11650, $hit['result']['metadata']['cost_microusd']);
        self::assertSame(11650, (int)$this->db->fetchOne("SELECT charged FROM disclosure_spend WHERE provider='openai'"));
        self::assertSame(0, (int)$this->db->fetchOne('SELECT count(*) FROM finding_contact_route'));
        self::assertTrue($this->discovery->providerOptions($this->finding)['ai_web']['cached']);
        $this->db->executeStatement("UPDATE contact_research_job SET created_at='2020-01-01'");
        $this->queue->enqueueWorklistWeb($this->finding, 'example.org', $this->fingerprint(), false, $revision);
        self::assertSame('completed', $this->queue->once()['state']);
        self::assertSame(1, $this->webSearch->getRequestsCount());
        $routes = new ContactRouteService($this->db);
        $routes->save($this->finding, ['mode'=>'suggestion','revision'=>'none','attempt_id'=>$hit['id'],'contact_index'=>'0']);
        self::assertSame('https://example.org/impressum', $routes->state($this->finding)['selected']['source']);
    }

    public function testWebBudgetIsCheckedBeforeStartingAProviderLookup(): void
    {
        self::getContainer()->get(\App\Service\SettingsService::class)->save(['ai.budget.openai'=>'0']);
        $revision = $this->discovery->providerOptions($this->finding)['ai_web']['revision'];
        $job = $this->queue->enqueueWorklistWeb($this->finding, 'example.org', $this->fingerprint(), false, $revision);
        self::assertSame(['job'=>$job, 'state'=>'failed'], $this->queue->once());
        self::assertSame(ContactResearchError::PROVIDER_BUDGET, $this->db->fetchOne('SELECT error FROM contact_research_job WHERE id=?', [$job]));
        self::assertSame(0, $this->webSearch->getRequestsCount());
        self::assertSame(0, (int)$this->db->fetchOne('SELECT COUNT(*) FROM ai_web_domain_lookup'));
    }

    public function testDirectWebRequiresCurrentGrantAndUnknownChargeBlocksNewRequests(): void
    {
        $revision = $this->discovery->providerOptions($this->finding)['ai_web']['revision'];
        foreach ([['other.org',$revision],['example.org','stale']] as [$domain,$grant]) {
            try { $this->queue->enqueueWorklistWeb($this->finding, $domain, $this->fingerprint(), false, $grant); self::fail('Stale grant'); }
            catch (\InvalidArgumentException) {}
        }
        $this->webStatus = 502;
        $id = $this->queue->enqueueWorklistWeb($this->finding, 'example.org', $this->fingerprint(), false, $revision);
        self::assertSame($id, $this->queue->enqueueWorklistWeb($this->finding, 'example.org', $this->fingerprint(), false, $revision));
        self::assertSame('failed', $this->queue->once()['state']);
        self::assertTrue($this->discovery->providerOptions($this->finding)['ai_web']['blocked']);
        $this->db->executeStatement("UPDATE contact_research_job SET created_at='2020-01-01'");
        $this->queue->enqueueWorklistWeb($this->finding, 'example.org', $this->fingerprint(), false, $revision);
        self::assertSame('failed', $this->queue->once()['state']);
        self::assertSame(1, $this->webSearch->getRequestsCount());
        self::assertSame(0, $this->securityCalls);
    }

    public function testSuccessfulWebOutcomeSurvivesAFailedCaseWriteAndCanBePublishedOnRetry(): void
    {
        $revision = $this->discovery->providerOptions($this->finding)['ai_web']['revision'];
        $job = $this->queue->enqueueWorklistWeb($this->finding, 'example.org', $this->fingerprint(), false, $revision);
        $this->db->executeStatement("CREATE TRIGGER fail_web_publication BEFORE UPDATE OF result ON contact_discovery
            WHEN json_extract(NEW.result, '$.status') = 'found'
            BEGIN SELECT RAISE(ABORT, 'fixture case write failed'); END");

        self::assertSame(['job' => $job, 'state' => 'failed'], $this->queue->once());
        $lookup = $this->db->fetchAssociative('SELECT state, result, reserved_credits FROM ai_web_domain_lookup');
        self::assertSame('completed', $lookup['state']);
        self::assertSame(1, (int) $lookup['reserved_credits']);
        self::assertSame('public@example.org', json_decode($lookup['result'], true)['contacts'][0]['value']);
        self::assertTrue($this->discovery->providerOptions($this->finding)['ai_web']['cached']);

        $this->db->executeStatement('DROP TRIGGER fail_web_publication');
        $this->db->update('contact_research_job', ['created_at' => '2020-01-01'], ['id' => $job]);
        $retry = $this->queue->enqueueWorklistWeb($this->finding, 'example.org', $this->fingerprint(), false, $revision);
        self::assertNotSame($job, $retry);
        self::assertSame(['job' => $retry, 'state' => 'completed'], $this->queue->once());
        self::assertSame(1, $this->webSearch->getRequestsCount());
        $cached = $this->discovery->history($this->finding)[0]['result'];
        self::assertSame('found', $cached['status']);
        self::assertArrayNotHasKey('claim_fingerprint', $cached);
    }

    public function testChangingTheConfirmedConnectionBeforeDispatchDoesNotUseTheNewKey(): void
    {
        $revision = $this->discovery->providerOptions($this->finding)['ai_web']['revision'];
        $this->queue->enqueueWorklistWeb($this->finding, 'example.org', $this->fingerprint(), false, $revision);
        (new AiConnectionStore(APP_TEST_ROOT.'/contacts-'.$this->finding->getId()))->connect('openai', 'other-fixture-key');
        self::assertSame('failed', $this->queue->once()['state']);
        self::assertSame(0, $this->webSearch->getRequestsCount());
        self::assertSame(0, (int)$this->db->fetchOne('SELECT count(*) FROM ai_web_domain_lookup'));
    }

    public function testNewSecurityOnlySelectionWithdrawsPendingWebPermission(): void
    {
        $revision = $this->discovery->providerOptions($this->finding)['ai_web']['revision'];
        $this->queue->enqueueWorklistWeb($this->finding, 'example.org', $this->fingerprint(), false, $revision);
        $this->queue->enqueueWorklist($this->finding, 'example.org');
        self::assertSame('failed', $this->queue->once()['state']);
        self::assertSame('completed', $this->queue->once()['state']);
        self::assertNull($this->queue->once());
        self::assertSame(0, $this->webSearch->getRequestsCount());
    }

    public function testSecurityTxtContactPreventsPaidWebFallback(): void
    {
        $this->securityStatus = 'found';
        $revision = $this->discovery->providerOptions($this->finding)['ai_web']['revision'];
        $this->queue->enqueueWorklistWeb($this->finding, 'example.org', $this->fingerprint(), true, $revision);
        self::assertSame('completed', $this->queue->once()['state']);
        self::assertNull($this->queue->once());
        self::assertSame(0, $this->webSearch->getRequestsCount());
    }

    public function testDirectHunterConsentRequiresNoOtherLookup(): void
    {
        $this->queue->enqueueWorklistHunter($this->finding, 'example.org', $this->fingerprint(), false);
        self::assertSame('completed', $this->queue->once()['state']);
        self::assertSame(0, $this->securityCalls);
        self::assertSame(1, $this->hunter->getRequestsCount());
    }

    public function testUpgradeLeavesExistingJobsIndependentAndOldMembershipWithoutHunterConsent(): void
    {
        $old = DriverManager::getConnection(['driver'=>'pdo_sqlite', 'memory'=>true]);
        $old->executeStatement('CREATE TABLE finding (id TEXT PRIMARY KEY)');
        $old->insert('finding', ['id'=>'fixture']);
        $this->migrate($old, '20261124050000');
        $this->migrate($old, '20261124060000');
        $old->insert('contact_work_item', ['finding_id'=>'fixture', 'added_at'=>1]);
        $old->insert('contact_research_job', ['id'=>'fixture-job', 'finding_id'=>'fixture', 'provider'=>'security_txt',
            'hostname'=>'example.org', 'case_binding'=>'fixture-binding', 'consent'=>0, 'state'=>'queued', 'created_at'=>'2026-11-01']);
        $this->migrate($old, '20261124070000');
        self::assertSame(0, (int)$old->fetchOne('SELECT worklist_only FROM contact_research_job'));
        self::assertSame([null, null, 0], $old->fetchNumeric('SELECT security_job_id, hunter_job_id, allow_hunter FROM contact_work_item'));
        $this->migrate($old, '20261127130000');
        self::assertSame(['queued', null, null, null, null],
            $old->fetchNumeric('SELECT state, claim_token, claimed_at, claimed_by, interruption FROM contact_research_job'));
        $old->close();
    }

    private function migrate(Connection $db, string $version): void
    {
        require_once dirname(__DIR__).'/migrations/Version'.$version.'.php';
        $class = 'DoctrineMigrations\\Version'.$version;
        $migration = new $class($db, new NullLogger());
        $migration->up(new Schema());
        foreach ($migration->getSql() as $sql) $db->executeStatement($sql->getStatement());
    }

    private function addMember(): void
    {
        $this->db->insert('contact_work_item', ['finding_id'=>$this->finding->getId(), 'added_at'=>time()]);
    }

    private function chooseRoute(): void
    {
        (new ContactRouteService($this->db))->save($this->finding, ['mode'=>'manual', 'revision'=>'none',
            'channel'=>'email', 'destination'=>'selected@example.org']);
    }

    private function fingerprint(): string
    {
        return ContactDiscoveryService::bindingFor($this->db, $this->finding)['fingerprint'];
    }
}
