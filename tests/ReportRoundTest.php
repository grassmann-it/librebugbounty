<?php

declare(strict_types=1);

namespace App\Tests;

use App\Entity\Finding;
use App\Entity\RetestRun;
use App\Controller\ReportRoundManualController;
use App\Repository\FindingRepository;
use App\Service\{AiConnectionStore, AiModelPromptStore, CaseEmailQueue, CommandCodeAdapter, CommandCodeBudget, ContactDiscoveryService, ContactOrigin, ContactRouteService, EmailPreparationService, EmailWritingBlocks, FindingService, FindingWorkPolicy, GmailDraftGatewayInterface, GmailDraftService, PublishedContactPage, ReportOutputException, ReportProjectionService, ReportRoundAdapter, ReportRoundCatalog, ReportRoundService, ReportRoundWorker, SecurityTxtProvider, SettingsService, UiTranslator, WorkerProofResolver};
use App\Service\EmailLint\EmailBlockLint;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Csrf\CsrfTokenManager;
use Symfony\Component\Security\Csrf\TokenStorage\SessionTokenStorage;
use Symfony\Component\Uid\Uuid;

final class ReportRoundTest extends DatabaseTestCase
{
    private Connection $db;
    private ReportRoundService $rounds;
    private ReportRoundWorker $worker;
    private ReportRoundCatalog $catalog;
    private Finding $finding;
    private Session $session;
    private const URL = 'https://round.invalid/report?x=%2b&x=A+B#Exact';

    protected function setUp(): void
    {
        parent::setUp();
        $this->db = $this->entityManager->getConnection();
        foreach (['20261022000000','20261124030000','20261124040000'] as $version) {
            $this->migrate($version);
        }
        $this->finding = $this->createReportableFinding(self::URL);
        $this->rounds = self::getContainer()->get(ReportRoundService::class);
        $this->worker = self::getContainer()->get(ReportRoundWorker::class);
        $this->catalog = new ReportRoundCatalog(ReportRoundCatalog::SIMULATION);
        $this->session = new Session(new MockArraySessionStorage());
    }

    private function createReportableFinding(string $url): Finding
    {
        $finding = self::getContainer()->get(FindingService::class)->createFinding($url, type: 'unclassified', expectedEvidence: 'ROUND');
        $run = (new RetestRun())->setFinding($finding)->setMode('browser')->setResult('still_vulnerable')->setFinishedAt(new \DateTimeImmutable())->setRawResult([
            'proofContext' => WorkerProofResolver::captureContext($finding), 'dialogEvents' => [['message' => 'ROUND private fixture']]],
        );
        $this->entityManager->persist($run);
        $this->entityManager->flush();
        self::assertSame('eligible', self::getContainer()->get(ReportProjectionService::class)->refresh($finding)['gate']);
        return $finding;
    }

    private function hash(): string { return hash('sha256', ReportRoundCatalog::json($this->catalog->read())); }
    private function migrate(string $version, bool $down = false): void
    {
        require_once dirname(__DIR__).'/migrations/Version'.$version.'.php';
        $class = 'DoctrineMigrations\\Version'.$version;
        $migration = new $class($this->db, new NullLogger());
        if ($down) $migration->down(new Schema());
        else $migration->up(new Schema());
        foreach ($migration->getSql() as $sql) $this->db->executeStatement($sql->getStatement());
    }

    public function testPartialInstallationRequiresFollowupAndPreservesEarlierReceipts(): void
    {
        $this->migrate('20261124040000',true);
        self::assertFalse($this->rounds->available());
        self::assertStringContainsString('Version20261124040000',$this->request('/ai')->getContent());
        try { $this->worker->once(); self::fail('Partial schema accepted work.'); }
        catch (\DomainException $e) { self::assertStringContainsString('Version20261124040000',$e->getMessage()); }
        $this->db->insert('ai_text_attempt',['id'=>'old','job_id'=>'old-job','attempt_no'=>1,'pool'=>'fixture','state'=>'unknown',
            'started'=>1,'expires'=>2,'reserved'=>15,'simulated'=>0]);
        $this->migrate('20261124040000');
        self::assertTrue($this->rounds->available());
        $row = $this->db->fetchAssociative("SELECT * FROM ai_text_attempt WHERE id='old'");
        self::assertSame(15,(int)$row['reserved']);
        self::assertNull($row['request_hash']);
        self::assertNull($row['tariff']);
    }
    private function start(array $writers = ['dry-run'], ?string $reviewer = null, bool $revise = false, bool $live = false): string
    {
        return $this->rounds->start($this->finding, (string)Uuid::v7(), 'en', $this->rounds->basis($this->finding,'en')['hash'], $writers, $reviewer, $revise, $live, $this->hash());
    }

    public function testNewSingleSiteWriterStoresTheOperatorNameGuard(): void
    {
        $round = $this->start();
        $config = json_decode($this->db->fetchOne("SELECT config FROM ai_text_job WHERE round_id=? AND kind='writer'", [$round]),
            true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(EmailWritingBlocks::TEMPLATE_V4_SECURITY_ADVICE, $config[EmailWritingBlocks::TEMPLATE_V4]);
        self::assertTrue(EmailWritingBlocks::usesSingleSiteSalutationGuards($config));
    }

    #[TestWith(['<h2>Betreiber</h2><p>Hotel Beispiel</p><p>Gebrüder Muster GmbH</p><p>post@hotel-fixture.example</p>',
        "Hotel Beispiel\nGebrüder Muster GmbH", 'Gebrüder Muster GmbH'])]
    #[TestWith(['<div><p>Hotel Beispiel</p><p>Gebrüder Muster GmbH</p><p><a href="mailto:post@hotel-fixture.example">E-Mail</a></p></div>',
        "Hotel Beispiel\nGebrüder Muster GmbH", 'Gebrüder Muster GmbH'])]
    #[TestWith(['<h2>Betreiber</h2><p>Muster Hotel<br>Betriebs GmbH<br>post@hotel-fixture.example</p>',
        "Betreiber\nMuster Hotel\nBetriebs GmbH", 'Muster Hotel Betriebs GmbH'])]
    #[TestWith(['<h2>Betreiber</h2><p>Muster Hotel</p><p>Betriebs GmbH</p><p>post@hotel-fixture.example</p>',
        "Muster Hotel\nBetriebs GmbH", 'Muster Hotel Betriebs GmbH'])]
    #[TestWith(['<h2>Betreiber</h2><p>Betriebs GmbH</p><p>post@hotel-fixture.example</p>', "Betreiber\nBetriebs GmbH", 'hotel-fixture.example'])]
    #[TestWith(['<h2>Betreiber</h2><p>Wolkenallee 7</p><p>Verwaltungs GmbH</p><p>post@hotel-fixture.example</p>',
        "Wolkenallee 7\nVerwaltungs GmbH", 'hotel-fixture.example'])]
    #[TestWith(['<h2>Betreiber</h2><p>Hotel Beispiel</p><p>Betriebs GmbH</p><p>post@hotel-fixture.example</p>',
        "Hotel Beispiel\nBetriebs GmbH", 'hotel-fixture.example'])]
    #[TestWith(['<title>Impressum | Muster Hotel</title><h2>Betreiber</h2><p>Muster Hotel</p><p>Service GmbH</p><p>post@hotel-fixture.example</p>',
        "Muster Hotel\nService GmbH", 'hotel-fixture.example'])]
    #[TestWith(['<title>Hotel Beispiel AG | Impressum</title><p>Hotel Beispiel AG</p><p>Gebrüder Muster GmbH</p><p>post@hotel-fixture.example</p>',
        "Hotel Beispiel AG\nGebrüder Muster GmbH", 'Gebrüder Muster GmbH'])]
    public function testDiscoveredImprintQuoteReachesTheReportOnlyEmailHandoff(string $imprint, string $quote, string $addressee): void
    {
        $this->migrate('20261127110000');
        $this->migrate('20261127140000');
        $this->finding = $this->createReportableFinding('https://hotel-fixture.example/report?search=fixture');
        $round = $this->start();
        $done = $this->worker->once();
        self::assertSame('done', $done['state']);

        $homeUrl = 'https://hotel-fixture.example/';
        $source = $homeUrl.'impressum';
        $http = new MockHttpClient(static fn ($method, $url): MockResponse => match ($url) {
            $homeUrl => new MockResponse('<meta property="og:site_name" content="Hotel Beispiel"><a href="/impressum">Impressum</a>',
                ['response_headers'=>['Content-Type: text/html']]),
            $source => new MockResponse($imprint, ['response_headers'=>['Content-Type: text/html']]),
            default => new MockResponse('', ['http_code'=>404]),
        });
        $pages = new PublishedContactPage($http);
        $discovery = new ContactDiscoveryService($this->db, new FindingWorkPolicy($this->db), [new SecurityTxtProvider($http, $pages)]);
        $discovery->discover($this->finding, 'security_txt');
        $attempt = $discovery->history($this->finding)[0];
        self::assertSame($source, $attempt['result']['source']);
        self::assertStringContainsString($quote, $attempt['result']['contacts'][0]['quote']);

        $container = self::getContainer();
        $contacts = $container->get(ContactRouteService::class);
        $contacts->save($this->finding, ['mode'=>'suggestion', 'revision'=>$contacts->state($this->finding)['revision'],
            'attempt_id'=>$attempt['id'], 'contact_index'=>'0']);
        $emailBasis = $this->rounds->basis($this->finding, 'en', true);
        $draft = $container->get(CaseEmailQueue::class)->draft($this->finding, $round, $done['job'], $emailBasis['hash']);
        self::assertStringStartsWith("Dear $addressee team,\n\n", $draft['body']);

        $readingRounds = new ReportRoundService($this->db, $container->get(EmailPreparationService::class), $this->catalog,
            $container->get(ReportRoundAdapter::class), pages: $pages);
        $writerPages = $readingRounds->prepareWriterPages($this->finding, null);
        self::assertArrayHasKey('salutationOperator', $writerPages[$source] ?? []);
        $emailRound = $this->rounds->start($this->finding, (string) Uuid::v7(), 'en', $emailBasis['hash'], ['dry-run'], null,
            false, false, $this->hash(), forEmail: true, writerPages: $writerPages);
        $emailDone = $this->worker->once();
        self::assertSame('done', $emailDone['state']);
        $rereadDraft = $container->get(CaseEmailQueue::class)->draft($this->finding, $emailRound, $emailDone['job']);
        self::assertStringStartsWith("Dear $addressee team,\n\n", $rereadDraft['body']);
    }

    #[TestWith(['hotel-fixture.example', ['Hotel Beispiel'], 'Hotel Beispiel Gebrüder Muster GmbH', 'Gebrüder Muster GmbH'])]
    #[TestWith(['hotel-fixture.example', ['Willkommen im Hotel Beispiel | Zimmer und Preise'], 'Hotel Beispiel Gebrüder Muster GmbH', 'Gebrüder Muster GmbH'])]
    #[TestWith(['hotel-fixture.example', ['Zimmer im Hotel Beispiel'], 'Hotel Beispiel Gebrüder Muster GmbH', 'Gebrüder Muster GmbH'])]
    #[TestWith(['hotelbeispiel.example', [], 'Hotel Beispiel Gebrüder Muster GmbH', 'Gebrüder Muster GmbH'])]
    #[TestWith(['hotel-fixture.example', [], 'Hotel Beispiel Gebrüder Muster GmbH', 'hotel-fixture.example'])]
    #[TestWith(['restaurant-fixture.example', [], 'Restaurant Beispiel Gebrüder Muster GmbH', 'restaurant-fixture.example'])]
    #[TestWith(['hotel-fixture.example', ['Hotel Zum Blauen Anker'], 'Hotel Zum Blauen Anker Gebrüder Muster GmbH', 'Gebrüder Muster GmbH'])]
    #[TestWith(['hotel-fixture.example', ['Muster Hotel'], 'Muster Hotel Betriebs GmbH', 'Muster Hotel Betriebs GmbH'])]
    #[TestWith(['nimbusparcel.example', [], 'Kontakt Nimbus Parcel Sweden AB Org. nr. 556000-0000 info@nimbusparcel.example',
        'Nimbus Parcel Sweden AB', 'info@nimbusparcel.example'])]
    #[TestWith(['nimbusparcel.example', [], 'Nimbus Parcel Wolkenlogistik AB', 'Nimbus Parcel Wolkenlogistik AB'])]
    #[TestWith(['nimbusparcel.example', ['Nimbus Parcel'], 'Nimbus Parcel Sweden AB', 'Nimbus Parcel Sweden AB'])]
    #[TestWith(['nimbusparcel.example', ['Nimbus Parcel'], 'Nimbus Parcel Northern Europe Service Group AB', 'Nimbus Parcel Northern Europe Service Group AB'])]
    #[TestWith(['nimbusparcel.example', ['Nimbus Parcel'], 'Nimbus Parcel Betriebs Holding Verwaltungs GmbH', 'Nimbus Parcel Betriebs Holding Verwaltungs GmbH'])]
    #[TestWith(['nimbusparcel.example', ['Nimbus Parcel'], 'Nimbus Parcel AB', 'Nimbus Parcel AB'])]
    #[TestWith(['nimbusparcel.example', ['Nimbus Parcel'], 'Nimbus Parcel Wolkenlogistik Sweden AB', 'Wolkenlogistik Sweden AB'])]
    #[TestWith(['hotelbeispiel.example', [], 'Hotel Beispiel Sweden AB', 'Hotel Beispiel Sweden AB'])]
    public function testLegacyStoredImprintQuoteReachesTheReportOnlyEmailHandoff(string $host, array $siteNames, string $quotedName, string $addressee,
        ?string $quotedRecipient = null): void
    {
        $this->migrate('20261127110000');
        $this->migrate('20261127140000');
        $this->finding = $this->createReportableFinding("https://$host/report?search=fixture");
        $attempt = (string) Uuid::v7();
        $recipient = $quotedRecipient ?? 'post@'.$host;
        $quote = $quotedRecipient !== null ? $quotedName : "Betreiber $quotedName $recipient";
        $metadata = ['local_page'=>'imprint'];
        if ($siteNames !== []) $metadata['site_names'] = $siteNames;
        $this->db->insert('contact_discovery', ['id'=>$attempt, 'finding_id'=>$this->finding->getId(), 'provider'=>'security_txt',
            'fetched_at'=>time(), 'result'=>json_encode([
                'status'=>'found', 'source'=>"https://$host/impressum", 'metadata'=>$metadata,
                'contacts'=>[['channel'=>'email', 'value'=>$recipient, 'quote'=>$quote]],
            ], JSON_THROW_ON_ERROR)]);

        $round = $this->start();
        $done = $this->worker->once();
        self::assertSame('done', $done['state']);

        $container = self::getContainer();
        $contacts = $container->get(ContactRouteService::class);
        $contacts->save($this->finding, ['mode'=>'suggestion', 'revision'=>$contacts->state($this->finding)['revision'],
            'attempt_id'=>$attempt, 'contact_index'=>'0']);
        $emailBasis = $this->rounds->basis($this->finding, 'en', true);
        $draft = $container->get(CaseEmailQueue::class)->draft($this->finding, $round, $done['job'], $emailBasis['hash']);
        self::assertStringStartsWith("Dear $addressee team,\n\n", $draft['body']);
    }

    public function testMultiFindingBundleUsesCountedSubjectAndNumberedEvidenceAtEmailHandoff(): void
    {
        $this->migrate('20261127110000');
        $this->migrate('20261127140000');
        $container = self::getContainer();
        $url = 'https://round.invalid/preview?title=SECOND-FIXTURE';
        $member = $container->get(FindingService::class)->createFinding($url, type: 'unclassified', expectedEvidence: 'SECOND-FIXTURE');
        $run = (new RetestRun())->setFinding($member)->setMode('browser')->setResult('still_vulnerable')
            ->setFinishedAt(new \DateTimeImmutable())->setRawResult([
                'proofContext'=>WorkerProofResolver::captureContext($member),
                'dialogEvents'=>[['message'=>'SECOND-FIXTURE']],
            ]);
        $this->entityManager->persist($run);
        $this->entityManager->flush();
        self::assertSame('eligible', $container->get(ReportProjectionService::class)->refresh($member)['gate']);
        $contacts = $container->get(ContactRouteService::class);
        foreach ([$this->finding, $member] as $finding) {
            $contacts->save($finding, ['mode'=>'manual', 'revision'=>$contacts->state($finding)['revision'],
                'channel'=>'email', 'destination'=>'security@round.invalid']);
        }

        $members = [$member->getId()];
        $basis = $this->rounds->basis($this->finding, 'en', true, $members);
        $round = $this->rounds->start($this->finding, (string) Uuid::v7(), 'en', $basis['hash'], ['dry-run'], null,
            false, false, $this->hash(), forEmail: true, members: $members, writerPages: []);
        $done = $this->worker->once();
        self::assertSame('done', $done['state']);

        $queue = $container->get(CaseEmailQueue::class);
        $draft = $queue->draft($this->finding, $round, $done['job'], withLintContext: true);
        self::assertSame('Security report: 2 XSS vulnerabilities on round.invalid', $draft['subject']);
        self::assertStringContainsString('on your website round.invalid', $draft['body']);
        self::assertStringContainsString('The issues occur under “/report” and “/preview”.', $draft['body']);
        self::assertStringContainsString("1. XSS – parameter “x” under “/report”.\nProof-of-concept URL:\n".self::URL, $draft['body']);
        self::assertStringContainsString("2. XSS – parameter “title” under “/preview”.\nProof-of-concept URL:\n".$url, $draft['body']);
        self::assertSame([], (new EmailBlockLint())->inspect($draft, $draft['lintContext']));

        $result = json_decode($this->db->fetchOne('SELECT result FROM ai_text_job WHERE id=?', [$done['job']]), true, flags: JSON_THROW_ON_ERROR);
        $this->rounds->act($this->finding, $round, 'edit', '', $done['job'], null, $result, false, $this->hash());
        $edit = $this->db->fetchOne("SELECT id FROM ai_text_job WHERE round_id=? AND kind='edit'", [$round]);
        self::assertSame($draft['body'], $queue->draft($this->finding, $round, $edit)['body']);
    }

    #[TestWith([['q'], false])]
    #[TestWith([['q', 'title'], true])]
    public function testV4OwnDomainSecurityTxtReasonDependsOnDistinctLocations(array $parameters, bool $multiFinding): void
    {
        $host = 'werkstatt.example';
        $source = 'https://'.$host.'/.well-known/security.txt';
        $components = EmailPreparationService::selectedFindings(['xss_confirmed']);
        $basis = [
            'language'=>'en', 'technical'=>"Affected website: $host\n\nFixture technical text.", 'selected_findings'=>$components,
            'emailContact'=>['relation'=>'direct', 'destination'=>'office@'.$host],
            'contactDecision'=>['routes'=>[['source'=>$source, 'purpose'=>'security']]],
            'caseMembers'=>[['host'=>$host, 'path'=>'/search', 'parameters'=>$parameters, 'components'=>$components]],
        ];
        $writer = ['opening'=>'I can share more details.', 'closing'=>'Thank you for confirming receipt.'];
        $service = self::getContainer()->get(EmailPreparationService::class);
        $origin = ContactOrigin::from($source);
        $v2 = [EmailWritingBlocks::TEMPLATE_V2=>true, 'blockValues'=>$service->roundBlockValues($basis, null, $origin, polish: true)];
        $v4 = [EmailWritingBlocks::TEMPLATE_V4=>true] + $v2;
        $v4['blockValues'] = $service->roundBlockValues($basis, null, $origin, polish: true, useV4: true);

        $sentence = 'Your security.txt lists this address for security reports.';
        $v2Body = $service->roundRender($basis, $writer, $v2)['body'];
        $v4Body = $service->roundRender($basis, $writer, $v4)['body'];
        self::assertStringContainsString($sentence, $v2Body);
        self::assertSame($multiFinding ? '' : $sentence, $v4['blockValues']['{contact_reason}']);
        if ($multiFinding) {
            self::assertStringNotContainsString($sentence, $v4Body);
        } else {
            self::assertSame($v2Body, $v4Body);
        }
    }

    public function testReportOnlyEmailHandoffUsesTheStoredFreeMailSalutationVersion(): void
    {
        $this->migrate('20261127110000');
        $this->migrate('20261127140000');
        $container = self::getContainer();
        $contacts = $container->get(ContactRouteService::class);
        $contacts->save($this->finding, ['mode'=>'manual', 'revision'=>$contacts->state($this->finding)['revision'],
            'channel'=>'email', 'destination'=>'r2-office-fixture@gmail.com']);
        $round = $this->start();
        $done = $this->worker->once();
        self::assertSame('done', $done['state']);
        $job = $this->db->fetchAssociative('SELECT * FROM ai_text_job WHERE id=?', [$done['job']]);
        $config = json_decode($job['config'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(EmailWritingBlocks::TEMPLATE_V4_SECURITY_ADVICE, $config[EmailWritingBlocks::TEMPLATE_V4]);

        $emailBasis = $this->rounds->basis($this->finding, 'en', true);
        $queue = $container->get(CaseEmailQueue::class);
        $body = $queue->draft($this->finding, $round, $job['id'], $emailBasis['hash'])['body'];
        self::assertStringStartsWith("Dear round.invalid team,\n\n", $body);

        $config[EmailWritingBlocks::TEMPLATE_V4] = true;
        $configJson = ReportRoundCatalog::json($config);
        $legacyJob = (string) Uuid::v7();
        $this->db->insert('ai_text_job', ['id'=>$legacyJob, 'identity'=>hash('sha256', $configJson), 'config'=>$configJson] + $job);
        $legacy = $queue->draft($this->finding, $round, $legacyJob, $emailBasis['hash'])['body'];
        self::assertSame(str_replace('Dear round.invalid team,', 'Dear gmail.com team,', $body), $legacy);
    }

    public function testManualEmailEditPreservesOperatorWordingForMultipleParameters(): void
    {
        $this->migrate('20261127110000');
        $this->migrate('20261127140000');
        $container = self::getContainer();
        $finding = $container->get(FindingService::class)->createFinding('https://round.invalid/search?q=EDIT-FIXTURE&title=EDIT-FIXTURE',
            type: 'unclassified', payload: 'EDIT-FIXTURE', expectedEvidence: 'EDIT-FIXTURE');
        $run = (new RetestRun())->setFinding($finding)->setMode('browser')->setResult('still_vulnerable')
            ->setFinishedAt(new \DateTimeImmutable())->setRawResult([
                'proofContext'=>WorkerProofResolver::captureContext($finding), 'dialogEvents'=>[['message'=>'EDIT-FIXTURE']],
            ]);
        $this->entityManager->persist($run);
        $this->entityManager->flush();
        self::assertSame('eligible', $container->get(ReportProjectionService::class)->refresh($finding)['gate']);
        $contacts = $container->get(ContactRouteService::class);
        $contacts->save($finding, ['mode'=>'manual', 'revision'=>$contacts->state($finding)['revision'],
            'channel'=>'email', 'destination'=>'security@round.invalid']);

        $basis = $this->rounds->basis($finding, 'en', true);
        self::assertSame(['q', 'title'], $basis['basis']['caseMembers'][$finding->getId()]['parameters']);
        $round = $this->rounds->start($finding, (string) Uuid::v7(), 'en', $basis['hash'], ['dry-run'], null,
            false, false, $this->hash(), forEmail: true, writerPages: []);
        $job = $this->worker->once()['job'];
        $result = json_decode($this->db->fetchOne('SELECT result FROM ai_text_job WHERE id=?', [$job]), true, flags: JSON_THROW_ON_ERROR);
        $result['opening'] = 'The issue affects the URL parameters “q” and “title” in the search form on “/search”.';
        $this->rounds->act($finding, $round, 'edit', '', $job, null, $result, false, $this->hash());
        $edit = $this->db->fetchOne("SELECT id FROM ai_text_job WHERE round_id=? AND kind='edit'", [$round]);

        $draft = $container->get(CaseEmailQueue::class)->draft($finding, $round, $edit, withLintContext: true);
        self::assertStringContainsString('The issues affect the URL parameters “q” and “title” in the search form under “/search”.', $draft['body']);
        self::assertSame([], (new EmailBlockLint())->inspect($draft, $draft['lintContext']));
    }

    public function testExistingRoundIdCanBeRetriedWithItsHistoricalBasis(): void
    {
        $historical = $this->rounds->basis($this->finding, 'en');
        $id = $this->start();
        $this->migrate('20261127110000');
        $this->migrate('20261127140000');
        self::assertNotSame($historical['hash'], $this->rounds->basis($this->finding, 'en')['hash']);
        self::assertSame($id, $this->rounds->start($this->finding, $id, 'en', $historical['hash'], ['dry-run'], null, false, false, $this->hash()));
        self::assertSame(1, (int) $this->db->fetchOne('SELECT COUNT(*) FROM ai_text_job WHERE round_id=?', [$id]));
    }

    public function testNewRoundIdRejectsTheHistoricalBasis(): void
    {
        $historical = $this->rounds->basis($this->finding, 'en');
        $this->start();
        $this->migrate('20261127110000');
        $this->migrate('20261127140000');

        $this->expectExceptionMessage('The report basis changed. Refresh the case.');
        $this->rounds->start($this->finding, (string) Uuid::v7(), 'en', $historical['hash'], ['dry-run'], null, false, false, $this->hash());
    }

    public function testVersionedModelPromptsFollowRoleAndAreFrozenInReportJobs(): void
    {
        $this->migrate('20261127110000');
        $this->migrate('20261127140000');
        $setup = self::getContainer()->get(AiConnectionStore::class);
        $prompts = self::getContainer()->get(AiModelPromptStore::class);
        $catalog = self::getContainer()->get(ReportRoundCatalog::class);
        $profile = $catalog->read()['profiles']['dry-run'];
        $scope = AiConnectionStore::catalogPromptKey('dry-run', $profile['model'], $profile['connectionId'], $profile['connection']);
        $assignment = $setup->catalogPromptRevision();
        $prompts->saveCatalogPrompt($profile, 'writer', 'Prefer a short sentence.', $assignment);
        $prompts->saveCatalogPrompt($profile, 'reviewer', 'Flag redundant wording.', $assignment);

        $hash = hash('sha256', ReportRoundCatalog::json($catalog->read()));
        $basis = $this->rounds->basis($this->finding, 'en');
        $id = $this->rounds->start($this->finding, (string) Uuid::v7(), 'en', $basis['hash'], ['dry-run'], 'dry-run', true, false, $hash);
        $writer = $this->db->fetchOne("SELECT id FROM ai_text_job WHERE round_id=? AND kind='writer'", [$id]);
        $fullReview = $this->rounds->reviewDisclosure($this->finding, ['roundId'=>$id, 'jobId'=>$writer], 'dry-run', $hash, null);
        $prompts->saveCatalogPrompt($catalog->read()['profiles']['dry-run'], 'reviewer', 'Prefer concise feedback.', $assignment);

        $jobs = $this->db->fetchAllAssociative('SELECT id, kind, config FROM ai_text_job WHERE round_id=?', [$id]);
        self::assertCount(4, $jobs);
        foreach ($jobs as $job) {
            $config = json_decode($job['config'], true, flags: JSON_THROW_ON_ERROR);
            $expected = $job['kind'] === 'review' ? 'Flag redundant wording.' : 'Prefer a short sentence.';
            self::assertStringEndsWith($expected, $config['instruction']);
            self::assertSame(['source'=>'db_addendum', 'scope'=>$scope, 'revision'=>1], $config['promptSource']);
            if ($job['id'] === $fullReview) self::assertStringContainsString('Review the assembled recipient', $config['instruction']);
        }
    }

    private function action(string $round, string $action, ?string $target = null, ?string $review = null, array $edit = [], string $model = 'dry-run', int $confirmedQueued = 0): void
    {
        $this->rounds->act($this->finding,$round,$action,$model,$target,$review,$edit,false,$this->hash(), confirmedQueued: $confirmedQueued);
    }

    private function request(string $path, array $form = []): \Symfony\Component\HttpFoundation\Response
    {
        $request = Request::create($path, $form ? 'POST' : 'GET', $form, content: $form ? http_build_query($form) : null);
        $request->setSession($this->session);
        $response = self::$kernel->handle($request);
        self::$kernel->terminate($request, $response);
        return $response;
    }

    public function testDryRunFromCasePageThroughWorkerToHumanAcceptance(): void
    {
        $before = $this->db->fetchAssociative('SELECT * FROM finding WHERE id=?', [$this->finding->getId()]);
        $path = '/findings/'.$this->finding->getId().'/report-rounds';
        $page = $this->request($path);
        self::assertSame(200, $page->getStatusCode());
        $doc = new \DOMDocument(); @$doc->loadHTML($page->getContent());
        $form = [];
        foreach ((new \DOMXPath($doc))->query('//form[@data-round-estimate]//input[@type="hidden"]') as $field) $form[$field->getAttribute('name')] = $field->getAttribute('value');
        $form += ['writers'=>['dry-run'], 'reviewer'=>'dry-run-alternative', 'revise'=>'1'];
        self::assertSame(403, $this->request($path, ['_token'=>'invalid'] + $form)->getStatusCode());
        $response = $this->request($path,$form);
        self::assertSame(303,$response->getStatusCode(),$response->getContent());
        self::assertSame(303,$this->request($path,$form)->getStatusCode());
        self::assertSame(3,(int)$this->db->fetchOne('SELECT COUNT(*) FROM ai_text_job'));
        $this->recordMigrationsApplied();
        $cli = new CommandTester((new Application(self::$kernel))->find('app:ai-round:work'));
        self::assertSame(0,$cli->execute(['--limit'=>'10']));
        self::assertStringContainsString('3 dispatch(es)', $cli->getDisplay());
        $ids = $this->db->fetchFirstColumn('SELECT id FROM ai_text_job ORDER BY rowid');
        $history = $this->rounds->details($this->finding,$form['round']);
        self::assertSame(['done','done','done'],array_values(array_column($history['jobs'],'state')));
        self::assertSame($ids[0],$history['jobs'][$ids[1]]['parent_id']);
        self::assertSame($ids[1],$history['jobs'][$ids[2]]['review_id']);
        $response = $this->request($path, ['action'=>'accept','target'=>$ids[2],'round'=>$form['round'],'_token'=>$form['_token']]);
        self::assertSame(303,$response->getStatusCode());
        $history = $this->rounds->details($this->finding,$form['round']);
        self::assertSame($ids[2],$history['round']['accepted_id']);
        self::assertSame(3,$history['pathCosts']['simulated']);
        self::assertSame($history['caseCosts'],$history['pathCosts']);
        $page = $this->request($path);
        self::assertSame(200,$page->getStatusCode());
        self::assertStringContainsString(self::URL,html_entity_decode($page->getContent()));
        self::assertSame($before,$this->db->fetchAssociative('SELECT * FROM finding WHERE id=?',[$this->finding->getId()]));
        self::assertSame(0,(int)$this->db->fetchOne('SELECT COUNT(*) FROM source_review'));
        self::assertSame(0,(int)$this->db->fetchOne('SELECT COUNT(*) FROM disclosure_activity'));
        self::assertSame(0,(int)$this->db->fetchOne('SELECT COUNT(*) FROM finding_contact_route'));
    }

    #[TestWith(['stop', 'stopped', 'Runde beenden', true])]
    #[TestWith(['accept', 'accepted', 'Diesen Text annehmen', true])]
    #[TestWith(['stop', 'stopped', 'Runde beenden', false])]
    #[TestWith(['accept', 'accepted', 'Diesen Text annehmen', false])]
    public function testClosingReportRoundRequiresConfirmationOnlyForQueuedJobs(string $action, string $closedState, string $label, bool $waiting): void
    {
        $round = $this->start($waiting ? ['dry-run', 'dry-run-alternative'] : ['dry-run']);
        $draft = $this->worker->once()['job'];
        $path = '/findings/'.$this->finding->getId().'/report-rounds?round='.$round;
        $page = $this->request($path);
        self::assertSame(200, $page->getStatusCode());

        $doc = new \DOMDocument();
        @$doc->loadHTML($page->getContent());
        $xpath = new \DOMXPath($doc);
        $form = $xpath->query('//form[input[@name="action" and @value="'.$action.'"]]')->item(0);
        self::assertNotNull($form);
        $fields = [];
        foreach ($xpath->query('.//input[@type="hidden"]', $form) as $field) {
            $fields[$field->getAttribute('name')] = $field->getAttribute('value');
        }
        $confirm = $xpath->query('.//input[@name="confirm_cancel_queued"]', $form)->item(0);

        if ($waiting) {
            self::assertNotNull($confirm);
            self::assertSame('checkbox', $confirm->getAttribute('type'));
            self::assertTrue($confirm->hasAttribute('required'));
            self::assertFalse($confirm->hasAttribute('checked'));
            self::assertSame('1', $confirm->getAttribute('value'));
            self::assertStringContainsString($label.' und 1 wartenden Auftrag abbrechen', $form->textContent);

            $response = $this->request($path, $fields);
            self::assertSame(409, $response->getStatusCode());
            self::assertStringContainsString('Bestätige die aktuelle Anzahl der wartenden Aufträge', $response->getContent());
            $details = $this->rounds->details($this->finding, $round);
            self::assertSame('open', $details['round']['state']);
            self::assertNull($details['round']['accepted_id']);
            self::assertSame(['done', 'queued'], array_values(array_column($details['jobs'], 'state')));

            $this->action($round, 'review', $draft);
            $response = $this->request($path, $fields + ['confirm_cancel_queued' => $confirm->getAttribute('value')]);
            self::assertSame(409, $response->getStatusCode());
            self::assertStringContainsString($label.' und 2 wartende Aufträge abbrechen', $response->getContent());
            $fields['confirm_cancel_queued'] = '2';
        } else {
            self::assertNull($confirm);
            self::assertStringContainsString('0 wartende Aufträge', $form->textContent);
        }

        self::assertSame(303, $this->request($path, $fields)->getStatusCode());
        $details = $this->rounds->details($this->finding, $round);
        self::assertSame($closedState, $details['round']['state']);
        self::assertSame($action === 'accept' ? $draft : null, $details['round']['accepted_id']);
        self::assertSame($waiting ? ['done', 'cancelled', 'cancelled'] : ['done'], array_values(array_column($details['jobs'], 'state')));
    }

    #[DataProvider('platformRoundIndividualContacts')]
    public function testPlatformRoundHandsOffToItsBoundRecipient(?string $individualRecipient): void
    {
        foreach (['20261124000000', '20261127110000', '20261127140000'] as $version) {
            $this->migrate($version);
        }
        $container = self::getContainer();
        $gateway = $this->createMock(GmailDraftGatewayInterface::class);
        $gateway->expects(self::never())->method(self::anything());
        $container->set(GmailDraftService::class, new GmailDraftService($this->db, $container->get(EmailPreparationService::class), $gateway));

        $platform = $this->finding->getDomain()->getHostname();
        $platformRecipient = 'platform@'.$platform;
        $container->get(SettingsService::class)->save(['stages.platform_domains' => $platform]);
        $run = (string) Uuid::v7();
        $this->db->insert('disclosure_stage_run', [
            'id' => $run, 'finding_id' => $this->finding->getId(), 'basis' => hash('sha256', $run),
            'stage' => 3, 'target' => 3, 'state' => 'running', 'history' => '[]', 'updated_at' => time(),
            'details' => ReportRoundCatalog::json(['platform' => $platform, 'platformResearch' => [
                'domain' => $platform, 'status' => 'found', 'sourceChecked' => true,
                'source' => 'https://'.$platform.'/.well-known/security.txt',
                'contacts' => [['channel' => 'email', 'value' => $platformRecipient]],
            ]]),
        ]);
        $contacts = $container->get(ContactRouteService::class);
        if ($individualRecipient !== null) {
            $contacts->save($this->finding, ['mode' => 'manual', 'revision' => $contacts->state($this->finding)['revision'],
                'channel' => 'email', 'destination' => $individualRecipient]);
        }
        self::assertSame($individualRecipient, $contacts->state($this->finding)['selected']['destination'] ?? null);

        $basis = $this->rounds->basis($this->finding, 'en', true, bundleRun: $run);
        $round = $this->rounds->start($this->finding, (string) Uuid::v7(), 'en', $basis['hash'], ['dry-run'], null,
            false, false, $this->hash(), forEmail: true, writerPages: [], bundleRun: $run);
        $done = $this->worker->once();
        self::assertSame('done', $done['state']);

        $path = '/findings/'.$this->finding->getId();
        $page = $this->request($path.'/report-rounds?round='.$round);
        self::assertSame(200, $page->getStatusCode());
        $document = new \DOMDocument();
        @$document->loadHTML($page->getContent(), LIBXML_NONET);
        $xpath = new \DOMXPath($document);
        $links = $xpath->query('//a[starts-with(@href, "'.$path.'/prepare-email?")]');
        self::assertSame(1, $links->length);
        $link = $links->item(0);
        self::assertSame($platformRecipient, $xpath->evaluate('string(following-sibling::span[1])', $link));

        $handoff = $link->getAttribute('href');
        parse_str(parse_url($handoff, PHP_URL_QUERY), $query);
        self::assertSame($basis['hash'], $query['contactBasis'] ?? null);
        $emailPage = $this->request($handoff);
        self::assertSame(200, $emailPage->getStatusCode());
        $emailDocument = new \DOMDocument();
        @$emailDocument->loadHTML($emailPage->getContent(), LIBXML_NONET);
        $config = $emailDocument->getElementById('email-preparation-config');
        self::assertInstanceOf(\DOMElement::class, $config);
        $draft = json_decode($config->textContent, true, flags: JSON_THROW_ON_ERROR)['initialState']['emailQueue']['draft'] ?? null;
        self::assertIsArray($draft);
        self::assertSame($round, $draft['roundId']);
        self::assertSame($done['job'], $draft['jobId']);
        self::assertSame($platformRecipient, $draft['recipient']);
    }

    public static function platformRoundIndividualContacts(): iterable
    {
        yield 'with another individual recipient' => ['individual@round.invalid'];
        yield 'without an individual recipient' => [null];
    }

    public function testCaseUsesRoleDefaultsAndBlocksUnpricedModelsBeforeCreatingAJob(): void
    {
        $store = self::getContainer()->get(AiConnectionStore::class);
        $settings = self::getContainer()->get(\App\Service\SettingsService::class);
        $store->connect('openrouter', 'isolated-fixture-key', models:['writer-a', 'writer-b'], role:'writer');
        $store->connect('codex', '', models:['cli-writer'], role:'writer');
        try {
            $writer = AiConnectionStore::profileId('openrouter', 'writer-b');
            $settings->save(['ai.round.writer'=>$writer, 'ai.manual.writer'=>AiConnectionStore::profileId('codex', 'cli-writer')]);
            $path = '/findings/'.$this->finding->getId().'/report-rounds';
            $response = $this->request($path);
            self::assertSame(200, $response->getStatusCode());
            $doc = new \DOMDocument();
            @$doc->loadHTML($response->getContent());
            $xpath = new \DOMXPath($doc);
            self::assertSame($writer, $xpath->evaluate('string(//input[@name="writers[]" and @checked and @disabled]/@value)'));
            self::assertSame(0, $xpath->query('//input[@name="writers[]" and @checked and not(@disabled)]')->length);
            self::assertSame(0, $xpath->query('//select[@name="reviewer"]/option[@value="'.$writer.'"]')->length);
            self::assertStringContainsString('writer-b · Tarif fehlt', $response->getContent());
            self::assertSame(1, $xpath->query('//a[@href="/ai/connections/openrouter?step=assign&forRole=writer&role=writer&model=writer-b#model-billing"]')->length);
            $manual = $this->request($path.'/manual');
            self::assertSame(200, $manual->getStatusCode());
            @$doc->loadHTML($manual->getContent());
            $xpath = new \DOMXPath($doc);
            self::assertSame(hash('sha256', ReportRoundCatalog::json(['codex','cli-writer'])), $xpath->evaluate('string(//select[@name="selection"]/optgroup/option[@selected]/@value)'));
            self::assertSame(0, $xpath->query('//textarea[@readonly]')->length);

            $registry = self::getContainer()->get(ReportRoundCatalog::class)->read();
            try {
                $this->rounds->start($this->finding, (string)Uuid::v7(), 'en', $this->rounds->basis($this->finding, 'en')['hash'],
                    [$writer], null, false, true, hash('sha256', ReportRoundCatalog::json($registry)));
                self::fail('An unpriced model became runnable.');
            } catch (\DomainException $exception) {
                self::assertStringContainsString('Missing tariff', $exception->getMessage());
            }
            self::assertSame(0, (int)$this->db->fetchOne('SELECT COUNT(*) FROM ai_text_job'));
            self::assertSame(0, (int)$this->db->fetchOne('SELECT COUNT(*) FROM ai_text_attempt'));
        } finally {
            foreach (['openrouter','codex'] as $id) $store->disconnect($id, $store->connections()[$id]['generation']);
        }
    }

    public function testExactRevisionAndIndependentAlternativeWithManualEditing(): void
    {
        $id = $this->start(['dry-run'],'dry-run');
        $first = $this->worker->once()['job'];
        $review = $this->worker->once()['job'];
        $this->action($id,'revision',$first,$review,model:'dry-run-alternative');
        $revision = $this->worker->claim();
        self::assertSame(['language','selected_findings','draft','review'],array_keys($revision['input']));
        self::assertSame('dry-run-alternative',$revision['config']['profile']['id']);
        $this->action($id,'writer',model:'dry-run-alternative');
        $alt = $this->worker->claim();
        self::assertSame(['language','selected_findings'],array_keys($alt['input']));
        self::assertStringNotContainsString('round.invalid',ReportRoundCatalog::json($alt['input']));
        $edited = ['subject'=>'Report','opening'=>'Good afternoon.','closing'=>'Thank you.'];
        $this->action($id,'edit',$first,edit:$edited);
        $manual = $this->db->fetchOne("SELECT id FROM ai_text_job WHERE kind='edit'");
        try { $this->action($id,'accept',$manual,$review); self::fail('Review inherited across edits.'); }
        catch (\DomainException $e) { self::assertStringContainsString('different revision',$e->getMessage()); }
        $this->action($id,'accept',$manual);
        $this->worker->finish($alt,['state'=>'done','result'=>$edited]);
        self::assertSame('lease_lost',$this->worker->finish($alt,['state'=>'done','result'=>$edited])['state']);
        $history = $this->rounds->details($this->finding,$id);
        self::assertSame(4,$history['caseCosts']['attempts']);
        self::assertSame(1,$history['pathCosts']['attempts']);
    }

    public function testInvalidManualEditKeepsItsTextOnTheTargetRevision(): void
    {
        $round = $this->start(['dry-run']);
        $writer = $this->worker->once()['job'];
        $path = '/findings/'.$this->finding->getId().'/report-rounds?round='.$round;
        $document = new \DOMDocument();
        @$document->loadHTML('<?xml encoding="UTF-8">'.$this->request($path)->getContent(), LIBXML_NONET);
        $xpath = new \DOMXPath($document);
        $form = '//form[input[@name="action" and @value="edit"] and input[@name="target" and @value="'.$writer.'"]]';
        $fields = [];
        foreach ($xpath->query($form.'/input[@type="hidden"]') as $input) {
            $fields[$input->getAttribute('name')] = $input->getAttribute('value');
        }
        self::assertSame(1, $xpath->query($form.'//input[@name="edit[subject]"]')->length);
        $edit = ['subject'=>"Line one\nLine two", 'opening'=>"\nPreserve <this> opening.", 'closing'=>'Changed closing.'];
        $response = $this->request($path, $fields + ['edit'=>$edit]);
        self::assertSame(409, $response->getStatusCode());
        @$document->loadHTML('<?xml encoding="UTF-8">'.$response->getContent(), LIBXML_NONET);
        $xpath = new \DOMXPath($document);
        self::assertTrue($xpath->evaluate('boolean('.$form.'/parent::details/@open)'));
        foreach ($edit as $name => $value) {
            // HTML parsers strip the first line feed after a textarea start tag. DOMDocument uses HTML4 rules.
            self::assertSame("\n".$value, $xpath->evaluate('string('.$form.'//textarea[@name="edit['.$name.']"])'));
        }
        self::assertSame(0, (int) $this->db->fetchOne("SELECT COUNT(*) FROM ai_text_job WHERE kind='edit'"));
    }

    #[TestWith([null, 40000, null])]
    #[TestWith([null, 140000, 131072])]
    #[TestWith([65536, 70000, 65536])]
    #[TestWith([1024, 34000, 32768])]
    #[TestWith([2097152, 1050000, 1048576])]
    public function testManualEditPreservesTheFullTextAtTheConfiguredFormLimit(?int $configuredLimit, int $openingBytes, ?int $exceededLimit): void
    {
        if ($configuredLimit !== null) $_ENV['REPORT_ROUND_FORM_MAX_BYTES'] = (string) $configuredLimit;
        try {
            $round = $this->start(['dry-run']);
            $writer = $this->worker->once()['job'];
            $path = '/findings/'.$this->finding->getId().'/report-rounds?round='.$round;
            $document = new \DOMDocument();
            @$document->loadHTML('<?xml encoding="UTF-8">'.$this->request($path)->getContent(), LIBXML_NONET);
            $form = '//form[input[@name="action" and @value="edit"] and input[@name="target" and @value="'.$writer.'"]]';
            $fields = [];
            foreach ((new \DOMXPath($document))->query($form.'/input[@type="hidden"]') as $input) {
                $fields[$input->getAttribute('name')] = $input->getAttribute('value');
            }

            $edit = ['subject'=>'Updated subject', 'opening'=>"\nPrüfen </textarea> & ".str_repeat('x', $openingBytes)."\nEnd of opening.",
                'closing'=>"\nUpdated closing."];
            $response = $this->request($path, $fields + ['edit'=>$edit]);
            self::assertSame(409, $response->getStatusCode());
            @$document->loadHTML('<?xml encoding="UTF-8">'.$response->getContent(), LIBXML_NONET);
            $xpath = new \DOMXPath($document);
            $recovery = '//fieldset[legend="Deine eingegebene Textfassung"]';
            if ($exceededLimit === null) {
                self::assertSame(0, $xpath->query($recovery)->length);
                self::assertTrue($xpath->evaluate('boolean('.$form.'/parent::details/@open)'));
                self::assertSame("\n".$edit['opening'], $xpath->evaluate('string('.$form.'//textarea[@name="edit[opening]"])'));
            } else {
                $alert = $xpath->evaluate('string(//*[@role="alert"])');
                self::assertStringContainsString('Formularlimit von '.$exceededLimit.' Byte', $alert);
                self::assertStringContainsString('schreibgeschützten Feldern', $alert);
                $preserved = [];
                foreach ($xpath->query($recovery.'//textarea[@readonly]') as $field) {
                    $preserved[] = $field->textContent;
                }
                self::assertSame(array_map(static fn (string $value): string => "\n".$value, array_values($edit)), $preserved);
            }
            self::assertSame(0, (int) $this->db->fetchOne("SELECT COUNT(*) FROM ai_text_job WHERE kind='edit'"));
        } finally {
            if ($configuredLimit !== null) unset($_ENV['REPORT_ROUND_FORM_MAX_BYTES']);
        }
    }

    public function testManualCliRoundBindsEditorialInputsAndRejectsStaleOrTamperedImports(): void
    {
        $store = new AiConnectionStore(APP_TEST_ROOT.'/manual-cli');
        $programs = ['codex' => 'gpt-cli', 'claude' => 'claude-test', 'opencode' => 'provider/exact'];
        foreach ($programs as $program => $model) {
            $store->connect($program, '');
            $store->import($program, [$model], $store->connections()[$program]['generation']);
        }
        $writerGeneration = $store->connections()['opencode']['generation'];
        $store->assign('opencode', $programs['opencode'], ['writer'], "Keep the introduction short.\r\nUse plain language.", null, null, $writerGeneration);
        $store->assign('opencode', $programs['opencode'], ['reviewer'], 'Review only for clarity.', null, null, $writerGeneration);
        $stack = new RequestStack();
        $controller = new ReportRoundManualController($this->rounds, $store, self::getContainer()->get(FindingRepository::class),
            new CsrfTokenManager(storage: new SessionTokenStorage($stack)), new UiTranslator('en'));
        $path = '/findings/'.$this->finding->getId().'/report-rounds/manual';
        $request = function (array $query = [], array $form = []) use ($path, $controller, $stack) {
            $req = Request::create($path.'?'.http_build_query($query), $form ? 'POST' : 'GET', $form);
            $req->setSession($this->session);
            $stack->push($req);
            try { return $controller->handoff($this->finding->getId(), $req); }
            finally { $stack->pop(); }
        };
        $inputs = static function ($response): array {
            self::assertSame(200, $response->getStatusCode(), $response->getContent());
            $doc = new \DOMDocument();
            @$doc->loadHTML($response->getContent());
            $xpath = new \DOMXPath($doc);
            $fields = [];
            foreach ($xpath->query('//form[@method="post"]//input[@type="hidden"]') as $field) {
                $fields[$field->getAttribute('name')] = $field->getAttribute('value');
            }
            return [$fields, $xpath->query('//textarea[@readonly]')->item(0)->textContent];
        };
        $new = ['selection' => hash('sha256', ReportRoundCatalog::json(['opencode', $programs['opencode']]))];
        [$form, $prompt] = $inputs($request($new));
        self::assertStringNotContainsString('round.invalid', $prompt);
        self::assertStringNotContainsString('ROUND private fixture', $prompt);
        self::assertStringContainsString('"selected_findings"', $prompt);
        self::assertStringNotContainsString('"draft"', $prompt);
        self::assertStringContainsString("Keep the introduction short.\nUse plain language.", $prompt);
        self::assertStringNotContainsString('Review only for clarity.', $prompt);
        $writerHash = hash('sha256', $prompt);
        self::assertSame(409, $request([], $form + ['answer' => '{invalid'])->getStatusCode());
        self::assertSame(0, (int)$this->db->fetchOne('SELECT COUNT(*) FROM ai_text_round'));
        $draft = ['subject'=>'Report', 'opening'=>'Good afternoon.', 'closing'=>'Thank you.'];
        self::assertSame(403, $request([], ['handoff' => str_repeat('0', 64), 'answer' => json_encode($draft)] + $form)->getStatusCode());
        $store->assign('opencode', $programs['opencode'], ['reviewer'], 'Check for clarity and tone.', null, null, $writerGeneration);
        self::assertSame(303, $request([], $form + ['answer' => json_encode($draft)])->getStatusCode());
        self::assertSame(303, $request([], $form + ['answer' => json_encode(array_reverse($draft, true))])->getStatusCode());
        $round = $form['round'];
        $details = $this->rounds->details($this->finding, $round);
        self::assertCount(1, $details['jobs']);
        $target = array_key_first($details['jobs']);
        $config = json_decode($details['jobs'][$target]['config'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($writerHash, $config['manual']['promptHash']);
        self::assertStringContainsString("Keep the introduction short.\nUse plain language.", $config['instruction']);
        self::assertNull($details['jobs'][$target]['estimate']);
        self::assertSame(1, $details['caseCosts']['manual']);
        self::assertNull($this->worker->claim());
        $reviewSelection = ['round' => $round, 'target' => $target, 'lang' => 'de',
            'selection' => hash('sha256', ReportRoundCatalog::json(['claude', $programs['claude']]))];
        $reviewGeneration = $store->connections()['claude']['generation'];
        $store->assign('claude', $programs['claude'], ['reviewer'], 'Check the greeting.', null, null, $reviewGeneration);
        [$reviewForm, $prompt] = $inputs($request($reviewSelection));
        self::assertSame('en', $reviewForm['lang']);
        self::assertStringContainsString('"language":"en"', $prompt);
        self::assertStringContainsString('"draft"', $prompt);
        self::assertStringContainsString($draft['opening'], $prompt);
        self::assertStringNotContainsString('round.invalid', $prompt);
        self::assertStringContainsString('Check the greeting.', $prompt);
        self::assertSame(403, $request([], ['target' => (string)Uuid::v7(), 'answer' => '{}'] + $reviewForm)->getStatusCode());
        $review = ['verdict' => 'approved', 'feedback' => 'Clear wording.'];
        $store->assign('claude', $programs['claude'], ['reviewer'], 'Check the closing.', null, null, $reviewGeneration);
        $stale = $request([], $reviewForm + ['answer' => json_encode($review)]);
        self::assertSame(409, $stale->getStatusCode());
        self::assertStringNotContainsString('Check the closing.', $stale->getContent());
        [$reviewForm] = $inputs($request($reviewSelection));
        $store->connect('claude', '', generation: $reviewGeneration);
        self::assertNotSame($reviewGeneration, $store->connections()['claude']['generation']);
        self::assertSame(409, $request([], $reviewForm + ['answer' => json_encode($review)])->getStatusCode());
        [$reviewForm, $prompt] = $inputs($request($reviewSelection));
        self::assertSame(303, $request([], $reviewForm + ['answer' => json_encode($review)])->getStatusCode());
        $details = $this->rounds->details($this->finding, $round);
        self::assertSame($target, end($details['jobs'])['parent_id']);
        self::assertSame(2, $details['caseCosts']['manual']);
        self::assertSame(0, $details['caseCosts']['attempts']);
        $page = $this->request('/findings/'.$this->finding->getId().'/report-rounds?round='.$round);
        self::assertSame(200, $page->getStatusCode());
        self::assertStringContainsString('manuell angegeben', $page->getContent());
        self::assertStringContainsString(hash('sha256', $prompt), $page->getContent());
        self::assertStringContainsString('Check the closing.', $page->getContent());
        $doc = new \DOMDocument();
        @$doc->loadHTML($page->getContent());
        foreach ((new \DOMXPath($doc))->query('//article[contains(@class, "ai-card")]/p[1]') as $provenance) {
            self::assertStringContainsString('Kosten unbekannt', $provenance->textContent);
            self::assertStringNotContainsString('0.000000 USD', $provenance->textContent);
        }

        $this->action($round, 'accept', $target, array_key_last($details['jobs']));
        self::assertSame(2, $this->rounds->details($this->finding, $round)['pathCosts']['manual']);
        self::assertSame(303, $request([], $reviewForm + ['answer' => json_encode($review)])->getStatusCode());
        self::assertSame(409, $request([], $reviewForm + ['answer' => json_encode(['verdict' => 'approved', 'feedback' => 'Another review.'])])->getStatusCode());

        $this->db->executeStatement('UPDATE finding SET payload=? WHERE id=?', ['changed basis', $this->finding->getId()]);
        self::assertSame(409, $request([], $reviewForm + ['answer' => json_encode($review)])->getStatusCode());
        self::assertSame(2, (int)$this->db->fetchOne('SELECT COUNT(*) FROM ai_text_job'));
    }

    public function testEvidenceChangeDuringDispatchBlocksAcceptanceAndFurtherStarts(): void
    {
        $id = $this->start(['dry-run'],'dry-run',true);
        $claim = $this->worker->claim();
        self::assertNull($this->worker->claim());
        $this->db->executeStatement('UPDATE finding SET payload=? WHERE id=?',['changed basis',$this->finding->getId()]);
        self::assertSame('stale',$this->worker->finish($claim,['state'=>'done'])['state']);
        self::assertNull($this->worker->claim());
        self::assertFalse($this->rounds->details($this->finding,$id)['current']);
        self::assertSame(2,(int)$this->db->fetchOne("SELECT COUNT(*) FROM ai_text_job WHERE state='dependency_failed'"));
        $this->expectException(\DomainException::class);
        $this->action($id,'accept',$claim['id']);
    }

    public function testLiveApprovalBudgetReservationsAndUnknownLeaseSurviveDeletion(): void
    {
        $this->httpFixture(8192, 2, []);
        try { $this->start(['paid']); self::fail('Missing approval accepted.'); } catch (\DomainException) { self::assertSame(0,(int)$this->db->fetchOne('SELECT COUNT(*) FROM ai_text_round')); }
        $id = $this->start(['paid','paid-b'],live:true);
        $claim = $this->worker->claim();
        self::assertSame('paid',$claim['config']['profile']['id']);
        self::assertNull($this->worker->claim());
        self::assertSame(8192,(int)$this->db->fetchOne('SELECT SUM(reserved) FROM ai_text_attempt'));
        $this->db->executeStatement('UPDATE ai_text_attempt SET expires=0');
        self::assertNull($this->worker->once());
        self::assertSame('unknown',$this->db->fetchOne('SELECT state FROM ai_text_attempt'));
        self::assertSame('lease_expired', $this->db->fetchOne("SELECT json_extract(usage_json, '$.invalid_reason') FROM ai_text_attempt"));
        self::assertSame('lease_lost',$this->worker->finish($claim,['state'=>'done'])['state']);
        self::assertSame(1,$this->rounds->details($this->finding,$id)['caseCosts']['unknown']);
        $this->db->executeStatement('DELETE FROM finding WHERE id=?',[$this->finding->getId()]);
        self::assertSame(0,(int)$this->db->fetchOne('SELECT COUNT(*) FROM ai_text_job'));
        self::assertSame(0,(int)$this->db->fetchOne('SELECT COUNT(*) FROM ai_text_round'));
        self::assertSame(1,(int)$this->db->fetchOne('SELECT COUNT(*) FROM ai_text_attempt'));
    }

    public function testRetryAfterSharedPoolStopAndCalculatedCost(): void
    {
        $rateLimit = new MockResponse('', ['http_code'=>429,'response_headers'=>['retry-after: 60']]);
        $success = new MockResponse(ReportRoundCatalog::json(['model'=>'provider-fixture','choices'=>[['finish_reason'=>'stop','message'=>[
            'role'=>'assistant','content'=>'{"subject":"Report","opening":"Hello team.","closing":"Thank you."}']]],
            'usage'=>['prompt_tokens'=>20,'completion_tokens'=>10,'prompt_tokens_details'=>['cached_tokens'=>6],'completion_tokens_details'=>['reasoning_tokens'=>3]]]));
        $requests = [];
        $this->httpFixture(100000,1,function ($method,$url,$options) use (&$requests,$rateLimit,$success) {
            self::assertFalse($this->db->isTransactionActive());
            $requests[] = $options['body'];
            return count($requests) === 1 ? $rateLimit : $success;
        });
        $id = $this->start(['paid','paid-b'],live:true);
        $first = $this->worker->once();
        self::assertSame('queued',$first['state']);
        self::assertNull($this->worker->claim());
        $this->db->executeStatement('UPDATE ai_text_attempt SET retry_after=0');
        $this->db->executeStatement('UPDATE ai_text_job SET after_time=0');
        self::assertSame('done',$this->worker->once()['state']);
        self::assertSame($requests[0],$requests[1]);
        self::assertStringNotContainsString('round.invalid',$requests[0]);
        self::assertStringNotContainsString('fixture-key',$requests[0]);
        $this->action($id,'accept',$first['job'],confirmedQueued:1);
        self::assertNull($this->worker->once());
        $d = $this->rounds->details($this->finding,$id);
        self::assertSame(27,$d['caseCosts']['calculated']);
        self::assertSame(1,$d['caseCosts']['unknown']);
        self::assertSame(2,$d['caseCosts']['attempts']);
        self::assertNull($d['caseCosts']['providerSubtotal']);
        self::assertSame($d['caseCosts'],$d['pathCosts']);
        self::assertNull($d['attempts'][1]['provider_cost']);
        self::assertNull($d['attempts'][1]['quota_used']);
    }

    public function testGeminiWriterAndReviewerBookTariffAndKeepMissingUsageReserved(): void
    {
        $store = self::getContainer()->get(AiConnectionStore::class);
        $model = 'gemini-4-hydrogen';
        $imported = 'models/'.$model;
        $store->connect('google', 'fixture-google-key', models:[$model, $imported]);
        $generation = $store->connections()['google']['generation'];
        $tariff = ['source'=>'Fixture', 'checked'=>'2026-11-30', 'currency'=>'USD', 'input'=>2000, 'cached'=>500, 'output'=>4000];
        $store->assign('google', $imported, ['writer','reviewer'], null, null, 1000000, $generation);
        $store->saveModelPrices('google', [$model=>$tariff]);
        self::assertSame($tariff, $store->modelPrices('google', [$imported])[0]['price']);

        $completion = static fn (array $content, array $extra = []) => new MockResponse(ReportRoundCatalog::json([
            'model'=>$model, 'choices'=>[['finish_reason'=>'stop', 'message'=>['role'=>'assistant', 'content'=>ReportRoundCatalog::json($content)]]],
        ] + $extra));
        $draft = ['subject'=>'Report', 'opening'=>'Hello team.', 'closing'=>'Thank you.'];
        $http = new MockHttpClient([
            $completion($draft, ['usage'=>['prompt_tokens'=>20,'completion_tokens'=>10,'total_tokens'=>30,
                'completion_tokens_details'=>['reasoning_tokens'=>4]]]),
            $completion(['verdict'=>'approved','feedback'=>'Ready.'], ['usage'=>['prompt_tokens'=>30,'completion_tokens'=>5,'total_tokens'=>47,
                'prompt_tokens_details'=>['cached_tokens'=>8], 'completion_tokens_details'=>['reasoning_tokens'=>12]]]),
            $completion($draft),
        ]);
        $budget = self::getContainer()->get(\App\Service\DisclosureBudget::class);
        $this->catalog = self::getContainer()->get(ReportRoundCatalog::class);
        $adapter = new ReportRoundAdapter($http, setup:$store, publicClient:$http, budgets:$budget);
        $this->rounds = new ReportRoundService($this->db, self::getContainer()->get(EmailPreparationService::class), $this->catalog, $adapter);
        $this->worker = new ReportRoundWorker($this->db, $this->rounds, $this->catalog, self::getContainer()->get(FindingRepository::class), $adapter, budgets:$budget);
        $id = AiConnectionStore::profileId('google', $imported);
        $round = $this->start([$id], $id, live:true);
        self::assertSame('done', $this->worker->once()['state']);
        self::assertSame('done', $this->worker->once()['state']);
        $attempts = $this->rounds->details($this->finding, $round)['attempts'];
        self::assertSame(230, (int)$attempts[0]['expires'] - (int)$attempts[0]['started']);
        self::assertSame([80, 116], array_column($attempts, 'calculated'));
        self::assertSame([null, null], array_column($attempts, 'provider_cost'));
        self::assertSame(['input'=>30,'output'=>17,'cached'=>8,'reasoning'=>12], json_decode($attempts[1]['usage_json'], true));
        self::assertSame(196, $budget->providerSpent('google'));

        $this->rounds->act($this->finding, $round, 'stop', $id, null, null, [], true, $this->hash());
        $round = $this->start([$id], live:true);
        self::assertSame('done', $this->worker->once()['state']);
        $reservation = $this->db->fetchAssociative('SELECT a.reserved, charged, calculated FROM disclosure_spend JOIN ai_text_attempt a USING (id) ORDER BY a.rowid DESC LIMIT 1');
        self::assertGreaterThan(0, $reservation['reserved']);
        self::assertNull($reservation['charged']);
        self::assertNull($reservation['calculated']);
        self::assertSame(196 + $reservation['reserved'], $budget->providerSpent('google'));
        self::getContainer()->get(SettingsService::class)->save(['ai.budget.google'=>(string)($budget->providerSpent('google') + 1)]);
        $this->rounds->act($this->finding, $round, 'stop', $id, null, null, [], true, $this->hash());
        $this->start([$id], live:true);
        self::assertNull($this->worker->once());
        self::assertSame('budget_blocked', $this->db->fetchOne('SELECT state FROM ai_text_job ORDER BY rowid DESC LIMIT 1'));
        self::assertSame(3, $http->getRequestsCount());
    }

    #[TestWith([400, 'INVALID_ARGUMENT', 'invalid_request', 'invalid_request'])]
    #[TestWith([429, 'RESOURCE_EXHAUSTED', 'rate_limited', 'queued'])]
    #[TestWith([503, 'UNAVAILABLE', 'unknown', 'unknown'])]
    #[TestWith([504, 'DEADLINE_EXCEEDED', 'timeout', 'timeout'])]
    public function testGeminiProviderErrorsAreClassifiedAndRedactedInTheAttempt(int $httpCode, string $providerCode, string $attemptState, string $jobState): void
    {
        $message = 'The provider rejected the request. Authorization: Bearer fixture-key. '
            .'Other key AIza-example-token. https://service.invalid/path?key=query-secret '.str_repeat('é', 500);
        $error = ['error'=>['status'=>$providerCode,'code'=>$httpCode,'message'=>$message,
            'details'=>[['secret'=>'unstructured-detail']]]];
        $response = new MockResponse(ReportRoundCatalog::json($httpCode === 400 ? [$error] : $error), [
            'http_code'=>$httpCode, 'response_headers'=>['Retry-After: 42'],
        ]);
        $this->httpFixture(100000, 1, [$response], endpoint:AiConnectionStore::PRESETS['google']['base'].'/chat/completions');
        $this->start(['paid'], live:true);
        $now = time();
        self::assertSame($jobState, $this->worker->once()['state']);
        $attempt = $this->db->fetchAssociative('SELECT state, retry_after, calculated, reserved, usage_json FROM ai_text_attempt');
        self::assertSame($attemptState, $attempt['state']);
        self::assertNull($attempt['calculated']);
        self::assertGreaterThan(0, $attempt['reserved']);
        $diagnostics = json_decode($attempt['usage_json'], true, flags:JSON_THROW_ON_ERROR);
        self::assertSame($httpCode, $diagnostics['http_status']);
        self::assertSame('http_'.$httpCode, $diagnostics['invalid_reason']);
        self::assertSame($providerCode, $diagnostics['provider_error_code']);
        $body = $diagnostics['provider_error_body'];
        self::assertStringStartsWith('The provider rejected the request.', $body);
        self::assertLessThanOrEqual(500, mb_strlen($body));
        foreach (['fixture-key', 'AIza-example-token', 'query-secret', 'unstructured-detail'] as $secret) {
            self::assertStringNotContainsString($secret, $attempt['usage_json']);
        }
        if ($httpCode === 429) self::assertGreaterThanOrEqual($now + 42, $attempt['retry_after']);
    }

    #[DataProvider('formatRetryOutcomes')]
    public function testInvalidWriterOutputUsesOneReservedCorrectionAttempt(int $budget, ?string $secondContent, string $finalState, ?string $reason): void
    {
        $requests = [];
        $this->httpFixture($budget, 1, function ($method, $url, $options) use (&$requests, $secondContent): MockResponse {
            self::assertFalse($this->db->isTransactionActive());
            $requests[] = $options['body'];
            $content = count($requests) === 1 ? '{"subject":"Report","closing":"Thanks."}' : $secondContent;
            return new MockResponse(ReportRoundCatalog::json(['model'=>'provider-fixture',
                'choices'=>[['finish_reason'=>'stop','message'=>['role'=>'assistant','content'=>$content]]],
                'usage'=>['prompt_tokens'=>20,'completion_tokens'=>10,'prompt_tokens_details'=>['cached_tokens'=>6]],
            ]));
        });
        $this->start(['paid'], live:true);
        $first = $this->worker->once();
        self::assertSame('queued', $first['state']);
        self::assertSame('missing_field:opening', $first['invalid_reason']);
        $second = $this->worker->once();
        if ($secondContent === null) {
            self::assertNull($second);
            self::assertSame($finalState, $this->db->fetchOne('SELECT state FROM ai_text_job WHERE id=?', [$first['job']]));
        } else {
            self::assertSame($first['job'], $second['job']);
            self::assertSame($finalState, $second['state']);
            self::assertSame($reason, $second['invalid_reason'] ?? null);
            $original = json_decode($requests[0], true, flags: JSON_THROW_ON_ERROR);
            $retry = json_decode($requests[1], true, flags: JSON_THROW_ON_ERROR);
            $corrected = $retry['messages'][0]['content'];
            self::assertStringStartsWith($original['messages'][0]['content']."\n", $corrected);
            self::assertStringContainsString('Include the required field "opening".', $corrected);
            $retry['messages'][0]['content'] = $original['messages'][0]['content'];
            self::assertSame($original, $retry);
        }
        self::assertNull($this->worker->once());
        $attempts = $this->db->fetchAllAssociative('SELECT state, reserved, calculated, usage_json, request_hash FROM ai_text_attempt ORDER BY attempt_no');
        $expectedStates = $secondContent === null ? ['invalid_output'] : ['invalid_output', $finalState];
        self::assertSame($expectedStates, array_column($attempts, 'state'));
        foreach ($attempts as $i => $attempt) {
            self::assertSame(8192, $attempt['reserved']);
            self::assertSame(27, $attempt['calculated']);
            $body = json_decode($requests[$i], true, flags: JSON_THROW_ON_ERROR);
            self::assertSame(hash('sha256', ReportRoundCatalog::json($body)), $attempt['request_hash']);
            $usage = json_decode($attempt['usage_json'], true, flags: JSON_THROW_ON_ERROR);
            self::assertSame(20, $usage['input']);
            self::assertSame($i === 0 ? 'missing_field:opening' : $reason, $usage['invalid_reason'] ?? null);
        }
    }

    public static function formatRetryOutcomes(): iterable
    {
        yield 'corrected' => [100000, '{"subject":"Report","opening":"Hello.","closing":"Thanks."}', 'done', null];
        yield 'exhausted' => [100000, 'Invalid fixture text after the correction.', 'invalid_output', 'no_json'];
        yield 'budget blocked before the retry' => [8192, null, 'budget_blocked', null];
    }

    public function testProviderAndGlobalConcurrencyAndStop(): void
    {
        $this->httpFixture(100000,1,[]);
        $id = $this->start(['paid','paid-b','dry-run','dry-run-alternative'],live:true);
        $a = $this->worker->claim(); $b = $this->worker->claim();
        self::assertSame('paid',$a['config']['profile']['id']);
        self::assertSame('dry-run',$b['config']['profile']['id']);
        self::assertNull($this->worker->claim());
        $this->action($id,'stop',confirmedQueued:2);
        self::assertNull($this->worker->claim());
        $this->worker->finish($a,['state'=>'unknown']);
        $this->worker->finish($b,['state'=>'refused']);
        self::assertSame(['unknown','cancelled','refused','cancelled'],$this->db->fetchFirstColumn('SELECT state FROM ai_text_job ORDER BY rowid'));
    }

    public function testDifferentProviderModelKeepsUsageAndReportedChargeWithoutApplyingWrongTariff(): void
    {
        $this->httpFixture(100000,1,[new MockResponse(ReportRoundCatalog::json([
            'model'=>'unexpected-model','usage'=>['prompt_tokens'=>12,'completion_tokens'=>4,'prompt_tokens_details'=>['cached_tokens'=>0],'cost'=>0.000123]]))]);
        $id = $this->start(['paid'],live:true);
        self::assertSame('model_mismatch',$this->worker->once()['state']);
        $details = $this->rounds->details($this->finding,$id);
        self::assertNull($details['attempts'][0]['calculated']);
        self::assertSame('unexpected-model',$details['attempts'][0]['provider_model']);
        self::assertSame(123,$details['caseCosts']['providerSubtotal']);
        self::assertSame(1,$details['caseCosts']['unknown']);
    }

    public function testTwoIndependentProcessesCompeteForOneWriterReservation(): void
    {
        $this->start();
        $code = <<<'PHP'
define('APP_TEST_ROOT', $argv[1]);
require getcwd().'/vendor/autoload.php';
$kernel = new App\Tests\Support\TestKernel('test', false);
$kernel->boot();
$worker = $kernel->getContainer()->get('test.service_container')->get(App\Service\ReportRoundWorker::class);
file_put_contents($argv[2], 'ready');
$deadline = microtime(true) + 20;
while (!is_file(APP_TEST_ROOT.'/start-round-race')) {
    if (microtime(true) > $deadline) exit(2);
    usleep(1000);
}
echo $worker->claim() ? 'claimed' : 'idle';
PHP;
        $processes = [];
        try {
            for ($i = 0; $i < 2; ++$i) {
                $process = new \Symfony\Component\Process\Process([PHP_BINARY,'-r',$code,APP_TEST_ROOT,APP_TEST_ROOT.'/round-worker-'.$i],dirname(__DIR__));
                $process->start();
                $processes[] = $process;
            }
            $deadline = microtime(true) + 20;
            while (!is_file(APP_TEST_ROOT.'/round-worker-0') || !is_file(APP_TEST_ROOT.'/round-worker-1')) {
                if (microtime(true) > $deadline) self::fail('Workers failed to reach the claim barrier.');
                usleep(1000);
            }
            touch(APP_TEST_ROOT.'/start-round-race');
            $results = [];
            foreach ($processes as $process) {
                self::assertSame(0,$process->wait(),$process->getErrorOutput());
                $results[] = $process->getOutput();
            }
            sort($results);
            self::assertSame(['claimed','idle'],$results);
            self::assertSame(1,(int)$this->db->fetchOne('SELECT COUNT(*) FROM ai_text_attempt'));
        } finally {
            foreach ($processes as $process) if ($process->isRunning()) $process->stop(1);
        }
    }

    public function testWorkspaceFiltersAndSettingsUseLocalReadsAndLinkToTheExactRound(): void
    {
        $id = $this->start();
        $link = '/findings/'.$this->finding->getId().'/report-rounds?round='.$id;
        $open = $this->request('/ai');
        self::assertSame(200,$open->getStatusCode());
        self::assertStringContainsString($link,$open->getContent());
        self::assertStringContainsString('href="/ai/models"',$open->getContent());
        self::assertStringContainsString('href="/ai" aria-current="page"',$open->getContent());
        self::assertStringNotContainsString($link,$this->request('/ai?filter=ready')->getContent());
        self::assertSame(0,(int)$this->db->fetchOne('SELECT COUNT(*) FROM ai_text_attempt'));
        $this->worker->once();
        self::assertStringContainsString($link,$this->request('/ai?filter=ready')->getContent());
        $this->db->executeStatement('UPDATE finding SET payload=? WHERE id=?',['new basis',$this->finding->getId()]);
        self::assertStringNotContainsString($link,$this->request('/ai?filter=ready')->getContent());
        self::assertStringContainsString($link,$this->request('/ai?filter=issues')->getContent());
        $this->action($id,'stop');
        self::assertStringContainsString($link,$this->request('/ai?filter=closed')->getContent());
        self::assertSame(400,$this->request('/ai?filter=invalid')->getStatusCode());
        $fields = $this->roleSettingsFields($this->request('/ai/models'));
        self::assertSame(303,$this->request('/ai/models',$fields + [
            'writer'=>'dry-run-alternative', 'reviewer'=>'dry-run', 'confirmGlobalDefault'=>'1',
        ])->getStatusCode());
        self::assertSame('dry-run-alternative',self::getContainer()->get(\App\Service\SettingsService::class)->getString('ai.round.writer'));
        self::assertSame(1,(int)$this->db->fetchOne('SELECT COUNT(*) FROM ai_text_attempt'));
        $this->db->executeStatement('DROP TABLE ai_text_attempt');
        $beforeMigration = $this->request('/ai');
        self::assertSame(200,$beforeMigration->getStatusCode());
        self::assertStringContainsString('Version20261124040000',$beforeMigration->getContent());
    }

    public function testLegacyDefaultsRejectMissingAndStaleRevisionsAndRetainBothSelections(): void
    {
        $path = '/settings/ai/rounds';
        $page = $this->request('/ai/models');
        self::assertSame(200, $page->getStatusCode());
        $old = $this->roleSettingsFields($page);
        $selection = ['writer'=>'dry-run', 'reviewer'=>'dry-run-alternative'];
        self::assertSame(409, $this->request($path, ['_token'=>$old['_token']] + $selection)->getStatusCode());
        self::assertSame(303, $this->request($path.'?role=writer', $old + [
            'action'=>'default', 'profile'=>'dry-run-alternative', 'confirmGlobalDefault'=>'1',
        ])->getStatusCode());

        $conflict = $this->request($path, $old + $selection);
        self::assertSame(409, $conflict->getStatusCode());
        self::assertStringContainsString('Die Zuordnung hat sich geändert.', $conflict->getContent());
        self::assertSame('dry-run-alternative', $this->db->fetchOne("SELECT value FROM setting WHERE id='ai.round.writer'"));
        self::assertFalse($this->db->fetchOne("SELECT value FROM setting WHERE id='ai.round.reviewer'"));
        $retry = $this->roleSettingsFields($conflict, '//*[@id="round-defaults"]');
        self::assertNotSame($old['revision'], $retry['revision']);
        self::assertSame($selection['writer'], $retry['writer']);
        self::assertSame($selection['reviewer'], $retry['reviewer']);
        self::assertSame(303, $this->request($path, $retry + ['confirmGlobalDefault'=>'1'])->getStatusCode());
        self::assertSame($selection, $this->db->fetchAllKeyValue("SELECT substr(id, 10), value FROM setting WHERE id LIKE 'ai.round.%' ORDER BY id DESC"));
    }

    public function testLegacyDefaultsRollBackFirstWriteWhenSecondWriteFails(): void
    {
        $path = '/ai/models';
        $initial = $this->roleSettingsFields($this->request($path));
        self::assertSame(303, $this->request($path, $initial + [
            'writer'=>'dry-run', 'reviewer'=>'dry-run', 'confirmGlobalDefault'=>'1',
        ])->getStatusCode());
        $current = $this->roleSettingsFields($this->request($path));
        $this->db->executeStatement("CREATE TEMP TRIGGER reject_reviewer_default BEFORE UPDATE ON setting
            WHEN NEW.id = 'ai.round.reviewer'
                AND (SELECT value FROM setting WHERE id = 'ai.round.writer') = 'dry-run-alternative'
            BEGIN SELECT RAISE(ABORT, 'fixture rejected reviewer update'); END");

        $failed = $this->request($path, $current + [
            'writer'=>'dry-run-alternative', 'reviewer'=>'dry-run-alternative', 'confirmGlobalDefault'=>'1',
        ]);
        self::assertSame(503, $failed->getStatusCode());
        self::assertStringContainsString('Rollenänderung konnte nicht gespeichert werden.', $failed->getContent());
        self::assertStringNotContainsString('fixture rejected reviewer update', $failed->getContent());
        self::assertSame(['dry-run', 'dry-run'], $this->db->fetchFirstColumn("SELECT value FROM setting WHERE id LIKE 'ai.round.%' ORDER BY id"));
        self::assertFalse($this->db->isTransactionActive());
        self::assertSame($current['revision'], $this->roleSettingsFields($failed, '//*[@id="round-defaults"]')['revision']);
    }

    private function roleSettingsFields(\Symfony\Component\HttpFoundation\Response $response, string $scope = ''): array
    {
        $doc = new \DOMDocument();
        @$doc->loadHTML($response->getContent());
        $xpath = new \DOMXPath($doc);
        $fields = [
            '_token' => $xpath->evaluate('string('.$scope.'//input[@name="_token"]/@value)'),
            'revision' => $xpath->evaluate('string('.$scope.'//input[@name="revision"]/@value)'),
        ];
        if ($scope !== '') {
            foreach (['writer', 'reviewer'] as $role) {
                $fields[$role] = $xpath->evaluate('string('.$scope.'//select[@name="'.$role.'"]/option[@selected]/@value)');
            }
        }
        return $fields;
    }

    public function testApprovedReviewSkipsOptionalRevisionAndSecondThrottleStopsRetrying(): void
    {
        $id = $this->start(['dry-run'],'dry-run',true);
        $this->worker->once();
        $review = $this->worker->claim();
        $this->worker->finish($review,['state'=>'done','result'=>['verdict'=>'approved','feedback'=>'Ready.']]);
        self::assertNull($this->worker->once());
        self::assertSame('not_requested',$this->db->fetchOne("SELECT state FROM ai_text_job WHERE kind='revision'"));
        $this->action($id,'stop');
        $this->httpFixture(100000,1,static fn () => new MockResponse('', ['http_code'=>429]));
        $this->start(['paid'],live:true);
        self::assertSame('queued',$this->worker->once()['state']);
        $this->db->executeStatement('UPDATE ai_text_attempt SET retry_after=0');
        $this->db->executeStatement('UPDATE ai_text_job SET after_time=0');
        self::assertSame('rate_limited',$this->worker->once()['state']);
        self::assertNull($this->worker->claim());
        self::assertSame(2,(int)$this->db->fetchOne('SELECT COUNT(*) FROM ai_text_attempt WHERE simulated=0'));
    }

    public function testApprovedStyleBindsTheExactPrivateMaterialToEachActualRequest(): void
    {
        $this->migrate('20261124010000');
        $this->migrate('20261124090000');
        $this->migrate('20261124110000');
        $this->migrate('20261125120808');
        $profiles = new \App\Service\EmailWritingProfileService($this->db);
        $styles = new \App\Service\ReportWritingStyle($profiles, self::getContainer()->get(AiConnectionStore::class));
        $excerpt = 'I would be glad to clarify any questions you have.';
        $profile = $profiles->save(['action'=>'create','name'=>'Private style label','instructions'=>'Use short paragraphs.',
            'example_names'=>['Secret reference title'], 'example_texts'=>["private@example.org\n".$excerpt."\nhttps://secret.invalid/case"]]);
        $choices = $styles->choices();
        self::assertSame([['id'=>$profile['id'], 'name'=>'Private style label']], $choices);
        $page = $this->request('/findings/'.$this->finding->getId().'/report-rounds');
        self::assertSame(200, $page->getStatusCode());
        self::assertStringContainsString('<option value="'.$profile['id'].'">Private style label</option>', $page->getContent());
        foreach ([$excerpt, 'Use short paragraphs.', 'Secret reference title', 'data-material'] as $hidden) {
            self::assertStringNotContainsString($hidden, $page->getContent());
        }
        $ref = $styles->grant($profile['id']);
        $workerProfiles = new \App\Service\EmailWritingProfileService($this->db);
        $workerStyles = new \App\Service\ReportWritingStyle($workerProfiles, self::getContainer()->get(AiConnectionStore::class));
        self::assertSame($choices, $workerStyles->choices());
        self::assertSame($ref, $workerStyles->grant($profile['id']));
        self::assertSame($ref, $workerStyles->grant(implode('.', [$ref['id'], $ref['mode'], $ref['revision'], $ref['hash'], $ref['projection']])));
        self::assertNull($workerStyles->grant(''));
        $approvedMaterial = $workerStyles->forWorker($ref);
        self::assertSame([$excerpt], $approvedMaterial['style_excerpts']);
        $legacyMaterial = [
            'editorial_directions'=>'Use short paragraphs.',
            'example_style'=>[['paragraph_length'=>'brief', 'voice'=>'first person singular', 'closing'=>'offer to clarify']],
            'style_excerpts'=>[$excerpt],
            'excerpt_use'=>'Use for tone only. Do not quote or copy these excerpts.',
        ];
        $legacyRef = $profiles->selectWorkerStyle($profile['id']) + [
            'mode'=>'excerpts', 'projection'=>hash('sha256', ReportRoundCatalog::json($legacyMaterial)),
        ];
        self::assertSame($legacyMaterial, $workerStyles->forWorker($legacyRef));
        $captured = [];
        $this->httpFixture(100000,1,function ($method,$url,$options) use (&$captured, $excerpt) {
            $body = json_decode($options['body'],true,flags:JSON_THROW_ON_ERROR);
            $captured[] = $body;
            $output = ['subject'=>'Contact request','opening'=>$excerpt,'closing'=>'Thank you.'];
            return new MockResponse(ReportRoundCatalog::json(['model'=>'provider-fixture', 'choices'=>[
                ['message'=>['role'=>'assistant','content'=>ReportRoundCatalog::json($output)],'finish_reason'=>'stop']]]));
        }, $workerStyles);
        $basis = $this->rounds->basis($this->finding, 'en');
        $id = Uuid::v7()->toRfc4122();
        $enqueue = fn($style) => $this->rounds->start($this->finding,$id,'en',$basis['hash'],['paid'],null,false,true,$this->hash(),writingStyle:$style);
        $enqueue($ref);
        $enqueue($ref);
        self::assertSame(1,(int)$this->db->fetchOne('SELECT COUNT(*) FROM ai_text_job'));
        $rejected = $this->worker->once();
        self::assertSame('queued', $rejected['state']);
        self::assertSame('writing_style_echo', $rejected['invalid_reason']);
        self::assertSame('invalid_output', $this->worker->once()['state']);
        self::assertStringContainsString('without copying the style examples', $captured[1]['messages'][0]['content']);
        self::assertSame($captured[0]['messages'][1], $captured[1]['messages'][1]);
        self::assertSame($approvedMaterial,json_decode($captured[0]['messages'][1]['content'],true)['writing_style']);
        $wire = ReportRoundCatalog::json($captured[0]);
        self::assertSame(hash('sha256',$wire),$this->db->fetchOne('SELECT request_hash FROM ai_text_attempt WHERE attempt_no=1'));
        foreach (['private@example.org','Secret reference title','secret.invalid','Private style label',$ref['owner']] as $secret) self::assertStringNotContainsString($secret,$wire);
        $stored = ReportRoundCatalog::json($this->db->fetchAllAssociative('SELECT config, result FROM ai_text_job'));
        self::assertStringNotContainsString($excerpt,$stored);
        self::assertStringNotContainsString('Use short paragraphs.',$stored);
        $structure = $profiles->save(['action'=>'create','name'=>'Structure profile','mode'=>'structure',
            'instructions'=>'Use short paragraphs.','example_names'=>['Example'], 'example_texts'=>[$excerpt]]);
        $structureRef = $styles->grant($structure['id']);
        self::assertArrayNotHasKey('style_excerpts', $styles->forWorker($structureRef));
        $enqueue($structureRef);
        $profiles->archive($structure['id'], $structure['revision']);
        $profiles->archive($profile['id'],$profile['revision']);
        self::assertNull($this->worker->once());
        self::assertSame('config_changed',$this->db->fetchOne("SELECT state FROM ai_text_job ORDER BY rowid DESC LIMIT 1"));
        self::assertCount(2,$captured);
    }

    public function testStructureProfileKeepsFixedBlocksAndCaseValuesLocalThroughEmailHandoffAndEdit(): void
    {
        foreach (['20261124010000', '20261124090000', '20261124110000', '20261125120808'] as $version) $this->migrate($version);
        $contacts = self::getContainer()->get(\App\Service\ContactRouteService::class);
        $contacts->save($this->finding, ['mode'=>'manual', 'revision'=>$contacts->state($this->finding)['revision'],
            'channel'=>'email', 'destination'=>'team@example.org']);
        $profiles = self::getContainer()->get(\App\Service\EmailWritingProfileService::class);
        $styles = self::getContainer()->get(\App\Service\ReportWritingStyle::class);
        $directions = str_repeat("Write plain paragraphs.\n", 25)."Mention security.txt when the application supplies it.\nThis fixed phrase has five words.";
        $intro = "  Hello {betreiber},\r\nOur note concerns {fund} for {domain}.\r\nThis fixed phrase has five words.";
        $signature = "Signed by Example Team.\r\nhttps://example.org/security.txt · office@example.org  ";
        $profile = $profiles->save([
            'action' => 'create', 'name' => 'Local blocks', 'mode' => 'structure', 'compactContext' => true,
            'instructions' => $directions, 'example_names' => ['Example'],
            'example_texts' => ["An example from another fictional organization.\nseparate.example.org"],
            'blocks' => [
                ['name' => 'intro', 'text' => $intro],
                ['name' => 'custom-signoff', 'text' => $signature],
            ],
        ]);
        $ref = $styles->grant($profile['id']);
        $material = $styles->forWorker($ref);
        self::assertSame('structure', $ref['mode']);
        self::assertSame($directions, $material['editorial_directions']);
        self::assertSame(['[[block:intro]]', '[[block:custom-signoff]]'], array_column($material['block_slots'], 'slot'));
        self::assertArrayNotHasKey('style_excerpts', $material);
        $draft = ['subject'=>'Contact request', 'opening'=>'Good morning.', 'closing'=>'Thank you.'];
        $this->httpFixture(100000, 1, function ($method, $url, $options) use ($draft) {
            $wire = json_decode($options['body'], true, flags: JSON_THROW_ON_ERROR);
            $instruction = $wire['messages'][0]['content'];
            self::assertStringContainsString('The writing_style.block_slots are reserved for fixed paragraphs', $instruction);
            self::assertStringNotContainsString('finding_analysis.function_hint', $instruction);
            $input = json_decode($wire['messages'][1]['content'], true, flags: JSON_THROW_ON_ERROR);
            self::assertArrayNotHasKey('selected_findings', $input);
            foreach (['separate.example.org', 'round.invalid', 'office@example.org', 'Signed by Example Team.', 'Our note concerns'] as $local) {
                self::assertStringNotContainsString($local, $options['body']);
            }
            return new MockResponse(ReportRoundCatalog::json(['model'=>'provider-fixture', 'choices'=>[
                ['message'=>['role'=>'assistant', 'content'=>ReportRoundCatalog::json($draft)], 'finish_reason'=>'stop']]]));
        }, $styles);
        $basis = $this->rounds->basis($this->finding, 'en', true);
        $round = Uuid::v7()->toRfc4122();
        $this->rounds->start($this->finding, $round, 'en', $basis['hash'], ['paid'], null, false, true, $this->hash(), true, $ref);
        $done = $this->worker->once();
        self::assertSame('done', $done['state']);
        $expectedIntro = "  Hello round.invalid,\r\nOur note concerns Cross-Site Scripting for round.invalid.\r\nThis fixed phrase has five words.";
        $expected = implode("\n\n", [$draft['opening'], $expectedIntro, $basis['basis']['technical'], $draft['closing'], $signature]);
        self::assertSame($expected, $this->rounds->details($this->finding, $round)['bodies'][$done['job']]);
        $queue = self::getContainer()->get(\App\Service\CaseEmailQueue::class);
        $profiles->archive($profile['id'], $profile['revision']);
        self::assertSame($expected, $queue->draft($this->finding, $round, $done['job'])['body']);
        $this->rounds->act($this->finding, $round, 'edit', '', $done['job'], null, $draft, false, $this->hash());
        $edited = $this->db->fetchOne("SELECT id FROM ai_text_job WHERE kind='edit'");
        self::assertSame($expected, $queue->draft($this->finding, $round, $edited)['body']);
    }

    public function testEmailWriterAndReviewerRequireConsentAndCombinedBudgetAtHandoff(): void
    {
        $contacts = self::getContainer()->get(\App\Service\ContactRouteService::class);
        $contacts->save($this->finding, ['mode'=>'manual','revision'=>$contacts->state($this->finding)['revision'],
            'channel'=>'email','destination'=>'disclosure@example.invalid']);
        foreach ([[9000, true, 'Budget'], [17000, false, 'approval'], [17000, true, null]] as [$budget, $consent, $error]) {
            $this->httpFixture($budget, 1, []);
            $registry = $this->catalog->read();
            self::assertSame(8192, ReportRoundCatalog::estimate($registry['profiles']['paid']));
            try {
                $this->rounds->start($this->finding, Uuid::v7()->toRfc4122(), 'en', $this->rounds->basis($this->finding,'en',true)['hash'],
                    ['paid'], 'paid-b', false, $consent, hash('sha256', ReportRoundCatalog::json($registry)), true);
                self::assertNull($error);
            } catch (\DomainException $exception) {
                self::assertNotNull($error);
                self::assertStringContainsStringIgnoringCase($error, $exception->getMessage());
            }
            self::assertSame($error === null ? 2 : 0, (int)$this->db->fetchOne('SELECT COUNT(*) FROM ai_text_job'));
            self::assertSame(0, (int)$this->db->fetchOne('SELECT COUNT(*) FROM ai_text_attempt'));
        }
    }

    public function testManualSubscriptionHandoffKeepsTheDeclaredCoverageOnTheImportedRevision(): void
    {
        $choice = ['program'=>'codex','model'=>'cli-test','generation'=>'account','roleModel'=>'cli-test','instruction'=>'Write briefly.'];
        $ctx = $this->rounds->manualContext($this->finding,null,'en',null);
        $old = ReportRoundService::manualPrompt($ctx['input'],$choice);
        $choice['included'] = true;
        $prompt = ReportRoundService::manualPrompt($ctx['input'],$choice);
        self::assertNotSame($old['fingerprint'],$prompt['fingerprint']);
        try {
            $this->rounds->importManual($this->finding,$ctx['id'],'en',$ctx['source']['hash'],null,$choice,$prompt['fingerprint'],
                ['subject'=>'Report','opening'=>'Good afternoon.','closing'=>'Happy Holidays!']);
            self::fail('The manual writer import accepted a sign-off.');
        } catch (ReportOutputException $e) {
            self::assertSame('writer_sign_off', $e->reason);
        }
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM ai_text_job'));
        $this->rounds->importManual($this->finding,$ctx['id'],'en',$ctx['source']['hash'],null,$choice,$prompt['fingerprint'],
            ['subject'=>'Report','opening'=>'Good afternoon.','closing'=>'Thank you.']);
        $job = $this->db->fetchAssociative('SELECT estimate, config FROM ai_text_job');
        self::assertSame(0,$job['estimate']);
        $config = json_decode($job['config'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('subscription', $config['manual']['billing']);
        self::assertSame(EmailWritingBlocks::TEMPLATE_V4_SECURITY_ADVICE, $config[EmailWritingBlocks::TEMPLATE_V4]);
    }

    public function testSubscriptionAtZeroBudgetDispatchesWithConsentAndRetainsUsageAndComparison(): void
    {
        $this->httpFixture(0,1, []);
        $path = APP_TEST_ROOT.'/rounds.json';
        $config = json_decode(file_get_contents($path), true, flags:JSON_THROW_ON_ERROR);
        $config['connections']['mock-http']['billing'] = 'subscription';
        file_put_contents($path, ReportRoundCatalog::json($config));
        try { $this->start(['paid']); self::fail('Missing explicit approval'); }
        catch (\DomainException $e) { self::assertStringContainsString('approval',$e->getMessage()); }
        $this->start(['paid'], live:true);
        $claim = $this->worker->claim();
        self::assertNotNull($claim);
        $this->worker->finish($claim,['state'=>'done','provider_cost'=>1234,'usage'=>['input'=>10,'cached'=>0,'output'=>2],
            'result'=>['subject'=>'Local test','opening'=>'Test','closing'=>'Test']]);
        $attempt = $this->db->fetchAssociative('SELECT reserved,calculated,provider_cost,comparison_cost,tariff,usage_json FROM ai_text_attempt');
        self::assertSame(0,(int)$attempt['reserved']);
        self::assertSame(0,(int)$attempt['calculated']);
        self::assertSame(1234,(int)$attempt['provider_cost']);
        self::assertSame(12,(int)$attempt['comparison_cost']);
        self::assertSame('subscription',json_decode($attempt['tariff'],true)['billing']);
        self::assertSame(10,json_decode($attempt['usage_json'],true)['input']);
    }

    public function testCodingPlanWriterAndReviewerReserveAndRecordZeroWithoutTokenRates(): void
    {
        $store = self::getContainer()->get(AiConnectionStore::class);
        $store->connect('zaicoding', 'coding-plan-fixture', models: ['glm-writer'], role: 'writer', confirmSubscription: true);
        $row = $store->connections()['zaicoding'];
        $store->import('zaicoding', ['glm-reviewer'], $row['generation'], 'reviewer', confirmSubscription: true);
        $this->catalog = self::getContainer()->get(ReportRoundCatalog::class);
        $writer = AiConnectionStore::profileId('zaicoding', 'glm-writer');
        $reviewer = AiConnectionStore::profileId('zaicoding', 'glm-reviewer');
        $this->start([$writer], $reviewer, live: true);

        $draft = $this->worker->claim();
        self::assertSame($writer, $draft['config']['profile']['id']);
        self::assertNull($draft['config']['profile']['price']);
        $this->worker->finish($draft, [
            'state'=>'done', 'provider_cost'=>1234, 'usage'=>['input'=>10, 'cached'=>0, 'output'=>2],
            'result'=>['subject'=>'Local test', 'opening'=>'Test', 'closing'=>'Test'],
        ]);
        $review = $this->worker->claim();
        self::assertSame($reviewer, $review['config']['profile']['id']);
        $this->worker->finish($review, ['state'=>'provider_error']);
        $attempts = $this->db->fetchAllAssociative('SELECT reserved, calculated, provider_cost, comparison_cost FROM ai_text_attempt ORDER BY rowid');
        self::assertSame([
            ['reserved'=>0, 'calculated'=>0, 'provider_cost'=>1234, 'comparison_cost'=>null],
            ['reserved'=>0, 'calculated'=>0, 'provider_cost'=>null, 'comparison_cost'=>null],
        ], $attempts);
    }

    public function testCommandCodeReservesBeforeDispatchAndSharesTheBudgetAcrossModels(): void
    {
        $budget = self::getContainer()->get(CommandCodeBudget::class);
        self::assertNull($budget->reserve(25000001));
        $store = self::getContainer()->get(AiConnectionStore::class);
        $key = 'commandcode-fixture-credential';
        $model = 'lab/kimi-test';
        $other = 'lab/glm-test';
        $store->connect('commandcode', $key, models:[$model, $other], role:'writer');
        $generation = $store->connections()['commandcode']['generation'];
        $tariff = ['source'=>'Fixture', 'checked'=>'2026-11-26', 'currency'=>'USD', 'input'=>1000, 'cached'=>1000, 'output'=>1000];
        $store->assign('commandcode', $model, ['writer'], null, $tariff, 1000000, $generation);
        $this->catalog = self::getContainer()->get(ReportRoundCatalog::class);
        $id = AiConnectionStore::profileId('commandcode', $model);
        $otherId = AiConnectionStore::profileId('commandcode', $other);
        $profile = $this->catalog->read()['profiles'][$id];
        $status = 401;
        $http = new MockHttpClient(static function ($method, $url, $options) use ($budget, $key, $model, &$status) {
            self::assertSame('POST', $method);
            self::assertSame(CommandCodeAdapter::CHAT_ENDPOINT, $url);
            self::assertContains('Authorization: Bearer '.$key, $options['headers']);
            self::assertContains('x-cmd-zdr: 1', $options['headers']);
            self::assertSame(0, $options['max_redirects']);
            $body = json_decode($options['body'], true, flags: JSON_THROW_ON_ERROR);
            self::assertSame($model, $body['model']);
            self::assertSame(AiConnectionStore::REPORT_OUTPUT, $body['max_tokens']);
            self::assertFalse($body['stream']);
            self::assertSame(['system','user'], array_column($body['messages'], 'role'));
            self::assertSame(0, $budget->remaining());
            self::assertNull($budget->reserve(1));
            if ($status !== 200) return new MockResponse('', ['http_code'=>$status, 'response_headers'=>['Retry-After: 30']]);
            return new MockResponse(ReportRoundCatalog::json(['model'=>$model, 'usage'=>['prompt_tokens'=>10,'completion_tokens'=>5],
                'choices'=>[['finish_reason'=>'stop','message'=>['role'=>'assistant',
                    'content'=>'{"subject":"Report","opening":"Hello.","closing":"Thank you."}']]]]));
        });
        $adapter = new ReportRoundAdapter($http, setup:$store, publicClient:$http, commandCodeBudget:$budget);
        $call = static fn (array $p) => $adapter->execute($p, 'writer', ReportRoundAdapter::instruction('writer'), ['language'=>'en']);
        self::assertSame('missing_price', $call($this->catalog->read()['profiles'][$otherId])['state']);
        $budget->save('0');
        self::assertSame('budget_blocked', $call($profile)['state']);
        self::assertSame(0, $http->getRequestsCount());

        $budget->save('0.026624');
        self::assertSame('provider_error', $call($profile)['state']);
        self::assertSame(26624, $budget->remaining());
        $status = 429;
        $limited = $call($profile);
        self::assertSame('rate_limited', $limited['state']);
        self::assertGreaterThanOrEqual(time() + 25, $limited['retry_after']);
        self::assertSame(26624, $budget->remaining());

        $status = 200;
        $this->rounds = new ReportRoundService($this->db, self::getContainer()->get(EmailPreparationService::class), $this->catalog, $adapter);
        $this->worker = new ReportRoundWorker($this->db, $this->rounds, $this->catalog, self::getContainer()->get(FindingRepository::class), $adapter);
        $this->start([$id], live:true);
        self::assertSame('done', $this->worker->once()['state']);
        self::assertSame(26609, $budget->remaining());
        self::assertSame(['reserved'=>26624, 'calculated'=>15, 'provider_model'=>$model],
            $this->db->fetchAssociative('SELECT reserved, calculated, provider_model FROM ai_text_attempt'));

        $store->assign('commandcode', $other, ['writer'], null, $tariff, null, $generation);
        $this->start([$otherId], live:true);
        self::assertSame('budget_blocked', $this->worker->once()['state']);
        self::assertSame(3, $http->getRequestsCount());
    }

    public function testNanoGptSubscriptionWorkerRecordsZeroAtZeroBudget(): void
    {
        $store = self::getContainer()->get(AiConnectionStore::class);
        $model = 'z-ai/glm-5.3';
        $store->connect('nanogpt', 'nano-api-fixture', models:[$model], role:'writer');
        $store->setModelPlan('nanogpt', $model, true, $store->connections()['nanogpt']['assignmentRevision'], confirmSubscription: true);
        $this->catalog = self::getContainer()->get(ReportRoundCatalog::class);
        $http = new MockHttpClient([
            new MockResponse('{"active":true,"routing":{"paidSpendPolicyAllowsBalance":false}}'),
            new MockResponse(ReportRoundCatalog::json(['model'=>$model, 'usage'=>['prompt_tokens'=>10,'completion_tokens'=>5],
                'choices'=>[['finish_reason'=>'stop','message'=>['role'=>'assistant',
                    'content'=>'{"subject":"Report","opening":"Hello.","closing":"Thank you."}']]]])),
        ]);
        $adapter = new ReportRoundAdapter($http, null, $store, $http);
        $this->rounds = new ReportRoundService($this->db, self::getContainer()->get(EmailPreparationService::class), $this->catalog, $adapter);
        $this->worker = new ReportRoundWorker($this->db, $this->rounds, $this->catalog, self::getContainer()->get(FindingRepository::class), $adapter);

        self::assertSame(0, $this->catalog->read()['budget']);
        $this->start([AiConnectionStore::profileId('nanogpt', $model)], live:true);
        self::assertSame('done', $this->worker->once()['state']);
        $attempt = $this->db->fetchAssociative('SELECT reserved, calculated, provider_model, usage_json FROM ai_text_attempt');
        self::assertSame(0, $attempt['reserved']);
        self::assertSame(0, $attempt['calculated']);
        self::assertSame($model, $attempt['provider_model']);
        self::assertSame(10, json_decode($attempt['usage_json'], true)['input']);
        self::assertSame(2, $http->getRequestsCount());
    }

    public function testHistoricalSubscriptionReceiptIsShownSeparatelyAndDoesNotSpendMeteredBudget(): void
    {
        $this->httpFixture(8209, 1, []);
        $path = APP_TEST_ROOT.'/rounds.json';
        $config = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $config['connections']['mock-plan'] = array_replace($config['connections']['mock-http'], ['billing'=>'subscription']);
        $config['profiles']['paid-b']['connection'] = 'mock-plan';
        file_put_contents($path, ReportRoundCatalog::json($config));
        $round = $this->start(['paid-b','paid'], live: true);
        $plan = $this->worker->claim();
        self::assertSame('paid-b', $plan['config']['profile']['id']);
        // Previously stored attempts could carry both receipt values and have
        // no calculated amount on a failed subscription request.
        $this->db->update('ai_text_attempt', ['state'=>'provider_error', 'calculated'=>null,
            'provider_cost'=>100000, 'comparison_cost'=>12], ['id'=>$plan['attempt']]);
        $this->db->update('ai_text_job', ['state'=>'provider_error'], ['id'=>$plan['id']]);
        $this->db->insert('ai_text_attempt', ['id'=>'before-frozen-tariffs', 'job_id'=>'deleted-legacy-job',
            'attempt_no'=>1, 'pool'=>'fixture', 'state'=>'unknown', 'started'=>1, 'expires'=>2, 'reserved'=>17, 'simulated'=>0]);

        $metered = $this->worker->claim();
        self::assertSame('paid', $metered['config']['profile']['id']);
        self::assertSame(8192, $this->db->fetchOne('SELECT reserved FROM ai_text_attempt WHERE id=?', [$metered['attempt']]));
        $this->worker->finish($metered, ['state'=>'done', 'provider_cost'=>1, 'usage'=>['input'=>10, 'cached'=>0, 'output'=>2],
            'result'=>['subject'=>'Local test', 'opening'=>'Test', 'closing'=>'Test']]);
        $this->action($round, 'stop');
        $blockedRound = $this->start(['paid'], live: true);
        self::assertNull($this->worker->claim());
        self::assertSame('budget_blocked', $this->db->fetchOne('SELECT state FROM ai_text_job WHERE round_id=?', [$blockedRound]));

        $details = $this->rounds->details($this->finding, $round);
        self::assertSame(12, $details['caseCosts']['calculated']);
        self::assertSame(0, $details['caseCosts']['unknown']);
        self::assertSame(1, $details['caseCosts']['providerSubtotal']);
        self::assertSame(1, $details['caseCosts']['providerReceipts']);
        self::assertSame(100000, $details['caseCosts']['planProviderSubtotal']);
        self::assertSame(1, $details['caseCosts']['planProviderReceipts']);
        self::assertSame(12, $details['attempts'][0]['comparison_cost']);
        self::assertStringContainsString('Anbieterbelege für Abo-Versuche (1) 0.100000 USD',
            $this->request('/findings/'.$this->finding->getId().'/report-rounds?round='.$round)->getContent());
    }

    private function httpFixture(int $budget, int $limit, array|callable $responses, ?\App\Service\ReportWritingStyle $styles = null,
        string $endpoint = 'https://provider.invalid/v1/chat/completions'): void
    {
        $config = json_decode(file_get_contents(ReportRoundCatalog::SIMULATION),true);
        $config['budgetMicroUsd'] = $budget;
        $config['connections']['mock-http'] = ['enabled'=>true,'protocol'=>'chat-completions','endpoint'=>$endpoint,
            'credential'=>'AI_ROUND_API_KEY','billing'=>'metered','host'=>'fixture','region'=>'fixture','parallel'=>$limit,'usageCostUsd'=>true];
        foreach (['paid','paid-b'] as $id) $config['profiles'][$id] = ['connection'=>'mock-http','model'=>'provider-fixture','origin'=>'fixture',
            'roles'=>['writer','reviewer'],'context'=>8192,'output'=>512,'price'=>['source'=>'fixture','checked'=>'2026-11-24','currency'=>'USD','input'=>1000,'cached'=>500,'output'=>1000]];
        $path = APP_TEST_ROOT.'/rounds.json';
        file_put_contents($path, ReportRoundCatalog::json($config));
        $this->catalog = new ReportRoundCatalog($path);
        $adapter = new ReportRoundAdapter(new MockHttpClient($responses),'fixture-key');
        $this->rounds = new ReportRoundService($this->db,self::getContainer()->get(EmailPreparationService::class),$this->catalog,$adapter);
        $this->worker = new ReportRoundWorker($this->db,$this->rounds,$this->catalog,self::getContainer()->get(FindingRepository::class),$adapter,$styles);
    }
}
