<?php

declare(strict_types=1);

namespace App\Tests;

use App\Command\{ContactEvidenceBackfillCommand, DisclosureRecipientAuditCommand, StageGmailAuditSnapshotCommand};
use App\Entity\{Finding, RetestRun};
use App\Repository\FindingRepository;
use App\Service\{CaseEmailQueue, ContactEvidenceBackfill, ContactRouteService, ContactSelection, CribrumObservationStore,
    DisclosureStageQueue, EmailPreparationService, FindingService, PublishedContactPage, RecipientDnsResolverInterface,
    RecipientDomainCheck, RecipientEvidence, ReportProjectionService, ReportRoundAdapter, ReportRoundCatalog, ReportRoundService, ReportRoundWorker,
    SecurityTxtProvider, SettingsService, WorkerProofResolver};
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Uid\Uuid;

final class ReviewContactEvidenceTest extends DatabaseTestCase
{
    private Connection $db;
    private const HOST = 'fixture.example.org';
    private const ADDRESS = 'security@'.self::HOST;
    private const SOURCE = 'https://'.self::HOST.'/contact';
    private const DATE = '2026-11-25 12:00:00';
    private const QUOTE = 'Sicherheitskontakt: '.self::ADDRESS;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db = $this->entityManager->getConnection();
        foreach (['20261022000000', '20261124000000', '20261124030000', '20261124040000',
            '20261124060000', '20261124070000', '20261124080000'] as $version) {
            require_once dirname(__DIR__).'/migrations/Version'.$version.'.php';
            $class = 'DoctrineMigrations\\Version'.$version;
            $migration = new $class($this->db, new NullLogger());
            $migration->up(new Schema());
            foreach ($migration->getSql() as $sql) $this->db->executeStatement($sql->getStatement());
        }
    }

    #[TestWith(['ai_web'])]
    #[TestWith(['published_page'])]
    public function testFirstAndSecondReviewReceiveTheSelectedAddressEvidence(string $provider): void
    {
        $finding = $this->finding();
        $this->select($finding, self::SOURCE, $this->discovery($finding, $provider));
        [$rounds, $worker, $draft, $catalog] = $this->writer($finding);
        $expected = ['address'=>self::ADDRESS, 'url'=>self::SOURCE, 'quote'=>self::QUOTE, 'provider'=>$provider, 'fetched_at'=>self::DATE];
        self::assertSame($expected, $draft['contactEvidence']);
        $first = $rounds->reviewDisclosure($finding, $draft, 'dry-run', $catalog, null);
        $claim = $worker->claim();
        self::assertSame($first, $claim['id']);
        self::assertSame($expected, $claim['input']['contact_evidence']);
        $worker->finish($claim, ['state'=>'done', 'result'=>self::approved()]);

        $second = $rounds->reviewDisclosure($finding, $draft, 'dry-run-alternative', $catalog, null);
        $claim = $worker->claim();
        self::assertSame($second, $claim['id']);
        self::assertSame($expected, $claim['input']['contact_evidence']);
    }

    public function testBackfillUsesStoredDiscoveryAndMarksMissingWithoutChangingTheDraftBinding(): void
    {
        $finding = $this->finding();
        $this->select($finding, self::SOURCE, $this->discovery($finding));
        [, , $draft] = $this->writer($finding);
        $missing = $this->finding('missing.example.org');
        $this->select($missing, 'https://outside.example.org/contact');
        $this->stage($finding);
        $this->stage($missing);
        $http = new MockHttpClient();
        $command = $this->backfill($http);
        $before = $this->db->fetchAllKeyValue('SELECT finding_id,provenance FROM finding_contact_route');
        $preview = $this->runJsonCommand($command, ['--dry-run'=>true, '--yes'=>true]);
        self::assertTrue($preview['dry_run']);
        self::assertSame(['belegt', 'unbelegt'], array_column($preview['results'], 'status'));
        self::assertSame($before, $this->db->fetchAllKeyValue('SELECT finding_id,provenance FROM finding_contact_route'));

        self::assertCount(1, $this->runJsonCommand($command, ['--host'=>self::HOST, '--yes'=>true])['results']);
        self::assertSame(self::QUOTE, $this->saved($finding)['quote']);
        $remaining = $this->runJsonCommand($command, ['--yes'=>true])['results'];
        self::assertSame([['host'=>'missing.example.org', 'finding_id'=>$missing->getId(), 'address'=>'security@missing.example.org',
            'status'=>'unbelegt', 'note'=>'kein Zitat gespeichert']], $remaining);
        self::assertSame('unbelegt', $this->saved($missing)['status']);
        self::assertSame(0, $http->getRequestsCount());
        $after = self::getContainer()->get(CaseEmailQueue::class)->draft($finding, $draft['roundId'], $draft['jobId'], withReviewMembers: true);
        self::assertSame($draft['fingerprint'], $after['fingerprint']);
        self::assertSame(DisclosureStageQueue::reviewHash($draft), DisclosureStageQueue::reviewHash($after));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testBackfillReadsAnExactStoredPageBeforeTryingOneOwnPageRequest(bool $visible): void
    {
        $finding = $this->finding();
        $this->select($finding, self::SOURCE);
        $this->stage($finding);
        $missing = $this->finding('missing.example.org');
        $missingSource = 'https://missing.example.org/contact';
        $this->select($missing, $missingSource);
        $this->stage($missing);
        $this->storePage($finding, '<p>'.self::QUOTE.'</p>');
        $http = new MockHttpClient(function (string $method, string $url) use ($missingSource, $visible): MockResponse {
            self::assertSame('GET', $method);
            self::assertSame($missingSource, $url);
            $body = $visible ? '<p>Kontakt (security@missing.example.org)</p>'
                : '<p><a href="mailto:security@missing.example.org">Kontakt</a></p>';
            return new MockResponse($body, ['response_headers'=>['content-type: text/html']]);
        });
        $command = $this->backfill($http);
        $result = $this->runJsonCommand($command, ['--yes'=>true]);
        self::assertSame(['belegt', $visible ? 'belegt' : 'unbelegt'], array_column($result['results'], 'status'));
        self::assertSame(self::QUOTE, $this->saved($finding)['quote']);
        if ($visible) {
            self::assertSame('Kontakt (security@missing.example.org)', $this->saved($missing)['quote']);
            self::assertSame([], $this->runJsonCommand($command, ['--yes'=>true])['results']);
        }
        self::assertSame(1, $http->getRequestsCount());
    }

    #[TestWith(['hidden'])]
    #[TestWith(['aria-hidden="true"'])]
    public function testBackfillUsesVisibleStoredHtmlInsteadOfDomText(string $attribute): void
    {
        $finding = $this->finding();
        $this->select($finding, self::SOURCE);
        $this->stage($finding);
        $this->storePage($finding, '<p '.$attribute.'>'.self::QUOTE.'</p>', self::QUOTE);
        $http = new MockHttpClient(new MockResponse('<p>Kontakt</p>', ['response_headers'=>['content-type: text/html']]));

        $result = $this->runJsonCommand($this->backfill($http), ['--yes'=>true])['results'];
        self::assertSame(['unbelegt'], array_column($result, 'status'));
        self::assertNull($this->saved($finding)['quote']);
    }

    #[TestWith(['display: none', false])]
    #[TestWith(['display: none', true])]
    #[TestWith(['color: inherit; VISIBILITY : Hidden !important', false])]
    #[TestWith(['color: inherit; VISIBILITY : Hidden !important', true])]
    public function testBackfillIgnoresAddressesHiddenByInlineCss(string $style, bool $stored): void
    {
        $finding = $this->finding();
        $this->select($finding, self::SOURCE);
        $this->stage($finding);
        $html = '<div style="'.$style.'"><p>'.self::QUOTE.'</p></div>';
        if ($stored) $this->storePage($finding, $html, self::QUOTE);
        $http = new MockHttpClient(new MockResponse($stored ? '<p>Kontakt</p>' : $html,
            ['response_headers'=>['content-type: text/html']]));

        $result = $this->runJsonCommand($this->backfill($http), ['--yes'=>true])['results'];
        self::assertSame(['unbelegt'], array_column($result, 'status'));
        self::assertNull($this->saved($finding)['quote']);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testBackfillRejectsParserSuffixInAiWebEvidence(bool $object): void
    {
        $finding = $this->finding();
        $suffix = 'Kontakt (mailto:'.self::ADDRESS.')';
        $web = ['source'=>self::SOURCE, 'evidence'=>$object ? ['quote'=>$suffix] : $suffix];
        $attempt = $this->discovery($finding, 'ai_web', [['channel'=>'email', 'value'=>self::ADDRESS, 'ai_web'=>$web]]);
        $this->select($finding, self::SOURCE, $attempt);
        $this->stage($finding);
        $this->db->executeStatement("UPDATE finding_contact_route SET provenance=json_set(provenance,'$.ai_web',json(?)) WHERE finding_id=?",
            [ReportRoundCatalog::json($web), $finding->getId()]);
        $http = new MockHttpClient(new MockResponse('<p>Kontakt</p>', ['response_headers'=>['content-type: text/html']]));

        $result = $this->runJsonCommand($this->backfill($http), ['--yes'=>true])['results'];
        self::assertSame(['unbelegt'], array_column($result, 'status'));
        $saved = $this->saved($finding);
        self::assertNull($saved['quote']);
        self::assertArrayNotHasKey('literal_quote', $saved);
    }

    public function testBackfillPreservesInlineAddressBoundaries(): void
    {
        $finding = $this->finding();
        $this->select($finding, self::SOURCE);
        $this->stage($finding);
        $html = '<div>Kontakt</div><p><span>'.self::ADDRESS.'</span><strong>.support</strong><br>oder <em>per</em> Formular</p>';
        $http = new MockHttpClient(static fn (): MockResponse => new MockResponse($html, ['response_headers'=>['content-type: text/html']]));
        $page = (new PublishedContactPage($http))->read(self::SOURCE);

        self::assertSame('Kontakt '.self::ADDRESS.'.support oder per Formular', trim($page['text']));
        self::assertSame([self::ADDRESS.'.support'=>true], $page['emails']);
        $result = $this->runJsonCommand($this->backfill($http), ['--yes'=>true])['results'];
        self::assertSame(['unbelegt'], array_column($result, 'status'));
        self::assertNull($this->saved($finding)['quote']);
    }

    #[TestWith(['', false, false])]
    #[TestWith(['.', false, false])]
    #[TestWith(['', false, true])]
    #[TestWith(['. Oder per Formular', true, false])]
    #[TestWith([',', true, false])]
    public function testBackfillRequiresARightBoundaryInTruncatedHtml(string $tail, bool $stored, bool $fresh): void
    {
        $finding = $this->finding();
        $this->select($finding, self::SOURCE);
        $this->stage($finding);
        $this->storePage($finding, '<p>'.self::QUOTE.$tail, rawTruncated: true);
        $freshQuote = $fresh ? 'Kontakt für Sicherheitsmeldungen: '.self::ADDRESS : null;
        $http = new MockHttpClient(new MockResponse('<p>'.($freshQuote ?? 'Kontakt').'</p>', ['response_headers'=>['content-type: text/html']]));

        $result = $this->runJsonCommand($this->backfill($http), ['--yes'=>true])['results'];
        self::assertSame([$stored || $fresh ? 'belegt' : 'unbelegt'], array_column($result, 'status'));
        self::assertSame($stored ? self::QUOTE.$tail : $freshQuote, $this->saved($finding)['quote']);
        self::assertSame($stored ? 0 : 1, $http->getRequestsCount());
    }

    #[TestWith([true, false])]
    #[TestWith([true, true])]
    #[TestWith([false, false])]
    public function testDiscoveryRequiresTheCompleteVisibleAddressForAMailtoQuote(bool $extended, bool $legacy): void
    {
        $finding = $this->finding();
        $linkText = 'Unsere Kontaktadresse ist '.self::ADDRESS;
        $html = '<a href="mailto:'.self::ADDRESS.'">'.$linkText.'</a>'.($extended ? '<strong>.support</strong>' : '');
        $http = new MockHttpClient(static fn (string $method, string $url): MockResponse => $url === self::SOURCE
            ? new MockResponse($html, ['response_headers'=>['content-type: text/html']])
            : new MockResponse('', ['http_code'=>404]));
        $pages = new PublishedContactPage($http);
        self::assertSame($linkText.($extended ? '.support' : ''), $pages->read(self::SOURCE)['text']);

        $discovery = (new SecurityTxtProvider($http, $pages))->discover(self::HOST);
        self::assertSame(self::SOURCE, $discovery->source);
        self::assertSame($extended ? [self::ADDRESS, self::ADDRESS.'.support'] : [self::ADDRESS], array_column($discovery->contacts, 'value'));
        $contacts = $discovery->contacts;
        self::assertSame($extended ? null : $linkText, $contacts[0]['literal_quote']);
        if ($legacy) unset($contacts[0]['literal_quote']);
        $this->select($finding, self::SOURCE, $this->discovery($finding, 'published_page', $contacts));

        $route = $this->db->fetchAssociative('SELECT * FROM finding_contact_route WHERE finding_id=?', [$finding->getId()]);
        self::assertSame($extended ? null : $linkText, RecipientEvidence::stored($this->db, $route)['quote']);
    }

    #[TestWith([false, false])]
    #[TestWith([false, true])]
    #[TestWith([true, true])]
    public function testBackfillRequiresVisibleTextForAStandaloneParserSuffix(bool $visible, bool $previouslyBackfilled): void
    {
        $finding = $this->finding();
        $emptyLink = '<a href="mailto:'.self::ADDRESS.'"></a>';
        $page = (new PublishedContactPage(new MockHttpClient(new MockResponse($emptyLink,
            ['response_headers'=>['content-type: text/html']]))))->read(self::SOURCE);
        $generated = $page['evidence'][self::ADDRESS]['quote'];
        self::assertSame('(mailto:'.self::ADDRESS.')', $generated);
        $this->select($finding, self::SOURCE, $this->discovery($finding, 'published_page', [
            ['channel'=>'email', 'value'=>self::ADDRESS, 'quote'=>$generated],
        ]));
        $this->stage($finding);
        $this->db->executeStatement("UPDATE finding_contact_route SET provenance=json_set(provenance,'$.quote',?) WHERE finding_id=?",
            [$generated, $finding->getId()]);
        if ($previouslyBackfilled) {
            $legacy = ['url'=>self::SOURCE, 'quote'=>$generated, 'provider'=>'published_page', 'fetched_at'=>self::DATE,
                'status'=>'belegt', 'literal_quote'=>true];
            $this->db->executeStatement("UPDATE finding_contact_route SET provenance=json_set(provenance,'$.recipient_evidence',json(?)) WHERE finding_id=?",
                [ReportRoundCatalog::json($legacy), $finding->getId()]);
            $route = $this->db->fetchAssociative('SELECT * FROM finding_contact_route WHERE finding_id=?', [$finding->getId()]);
            $evidence = RecipientEvidence::stored($this->db, $route);
            self::assertNull($evidence['quote']);
            self::assertSame('unbelegt', $evidence['status']);
        }

        $html = $visible ? '<p>'.$generated.'</p>' : $emptyLink;
        $http = new MockHttpClient(new MockResponse($html, ['response_headers'=>['content-type: text/html']]));
        $command = $this->backfill($http);
        $result = $this->runJsonCommand($command, ['--yes'=>true])['results'];
        self::assertSame([$visible ? 'belegt' : 'unbelegt'], array_column($result, 'status'));
        self::assertSame($visible ? $generated : null, $this->saved($finding)['quote']);
        self::assertSame(RecipientEvidence::BACKFILL_VERSION, $this->saved($finding)['version']);
        if ($visible) self::assertSame([], $this->runJsonCommand($command, ['--yes'=>true])['results']);
        self::assertSame(1, $http->getRequestsCount());
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testAuditCommandsIncludeContactEvidenceOnlyWhenRequested(bool $legacy): void
    {
        $this->db->executeStatement('ALTER TABLE contact_workflow_rule ADD COLUMN target_stage INTEGER NOT NULL DEFAULT 0');
        $finding = $this->finding();
        $this->select($finding, self::SOURCE, $legacy ? null : $this->discovery($finding, 'published_page'));
        if ($legacy) {
            $evidence = ['url'=>self::SOURCE, 'quote'=>self::QUOTE, 'provider'=>'published_page', 'fetched_at'=>self::DATE,
                'status'=>'belegt', 'literal_quote'=>true];
            $this->db->executeStatement("UPDATE finding_contact_route SET provenance=json_set(provenance,'$.recipient_evidence',json(?)) WHERE finding_id=?",
                [ReportRoundCatalog::json($evidence), $finding->getId()]);
            $this->storePage($finding, null, self::QUOTE);
        }
        [$rounds, $worker, $draft, $catalog] = $this->writer($finding);
        $expected = $legacy
            ? ['address'=>self::ADDRESS, 'url'=>self::SOURCE, 'quote'=>null, 'provider'=>'manual', 'fetched_at'=>null,
                'status'=>'unbelegt', 'note'=>'kein Zitat gespeichert']
            : ['address'=>self::ADDRESS, 'url'=>self::SOURCE, 'quote'=>self::QUOTE, 'provider'=>'published_page', 'fetched_at'=>self::DATE];
        self::assertSame($expected, $draft['contactEvidence']);
        $review = $rounds->reviewDisclosure($finding, $draft, 'dry-run', $catalog, null);
        $claim = $worker->claim();
        self::assertSame($expected, $claim['input']['contact_evidence']);
        $worker->finish($claim, ['state'=>'done', 'result'=>self::approved()]);
        $run = (string) Uuid::v7();
        $this->db->insert('disclosure_stage_run', ['id'=>$run, 'finding_id'=>$finding->getId(), 'stage'=>5, 'target'=>5,
            'basis'=>str_repeat('0', 64), 'state'=>'waiting', 'reason'=>'gmail_ready', 'history'=>'[]', 'updated_at'=>time(),
            'details'=>ReportRoundCatalog::json(['round'=>$draft['roundId'], 'writer'=>$draft['jobId'],
                'review'=>$review, 'reviewHash'=>DisclosureStageQueue::reviewHash($draft)])]);

        $container = self::getContainer();
        $queue = $container->get(DisclosureStageQueue::class);
        $dns = $this->createStub(RecipientDnsResolverInterface::class);
        $dns->method('records')->willReturn([['target'=>'mx.'.self::HOST]]);
        $recipient = new DisclosureRecipientAuditCommand($queue, $container->get(FindingRepository::class),
            $container->get(CaseEmailQueue::class), $container->get(ContactSelection::class), new RecipientDomainCheck($dns));
        $snapshot = new CommandTester(new StageGmailAuditSnapshotCommand($queue));
        $scope = ['--host'=>self::HOST, '--run-id'=>$run];
        $default = $this->runJsonCommand($snapshot, $scope);
        self::assertSame('gmail_ready', $default['status']);
        self::assertArrayNotHasKey('contact_evidence', $default);
        self::assertSame($default + ['contact_evidence'=>$expected],
            $this->runJsonCommand($snapshot, $scope + ['--with-contact-evidence'=>true]));

        $audit = new CommandTester($recipient);
        $scope = ['--host'=>self::HOST];
        $default = $this->runJsonCommand($audit, $scope)['recipient_audit'];
        self::assertSame(['mx', 'other_candidates'], array_keys($default));
        self::assertSame($default + ['contact_evidence'=>$expected],
            $this->runJsonCommand($audit, $scope + ['--with-contact-evidence'=>true])['recipient_audit']);

        if ($legacy) {
            $http = new MockHttpClient(new MockResponse('<p>Kontakt</p>', ['response_headers'=>['content-type: text/html']]));
            $result = $this->runJsonCommand($this->backfill($http), ['--yes'=>true])['results'];
            self::assertSame(['unbelegt'], array_column($result, 'status'));
            self::assertNull($this->saved($finding)['quote']);
            self::assertSame(RecipientEvidence::BACKFILL_VERSION, $this->saved($finding)['version']);
            self::assertSame(1, $http->getRequestsCount());
        }
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testHaikuGetsExactlyOneCorrectionForInvalidChecks(bool $corrects): void
    {
        $finding = $this->finding();
        $this->select($finding, self::SOURCE);
        $requests = [];
        $http = new MockHttpClient(static function ($method, $url, array $options) use (&$requests, $corrects): MockResponse {
            $requests[] = json_decode($options['body'], true, flags: JSON_THROW_ON_ERROR);
            $result = self::approved();
            if (count($requests) === 1 || !$corrects) $result['checks']['contact_and_scope'] = 'true';
            return new MockResponse(ReportRoundCatalog::json(['type'=>'message', 'role'=>'assistant', 'stop_reason'=>'end_turn',
                'model'=>'haiku-fixture', 'content'=>[['type'=>'text', 'text'=>ReportRoundCatalog::json($result)]],
                'usage'=>['input_tokens'=>100, 'output_tokens'=>30]]));
        });
        [$rounds, $worker, $draft, $catalog] = $this->writer($finding, $http);
        $review = $rounds->reviewDisclosure($finding, $draft, 'haiku', $catalog, null);
        self::assertSame(['job'=>$review, 'state'=>'queued', 'invalid_reason'=>'invalid_disclosure_checks'], $worker->once());
        self::assertSame($corrects ? 'done' : 'invalid_output', $worker->once()['state']);
        self::assertNull($worker->once());
        self::assertCount(2, $requests);
        self::assertStringContainsString('checks (a JSON object with exactly these keys', $requests[0]['system']);
        self::assertStringContainsString('Use true or false for every value, without quotes.', $requests[1]['system']);
        self::assertStringContainsString('exactly 1 Booleans', $requests[1]['system']);
        self::assertSame($requests[0]['model'], $requests[1]['model']);
        self::assertSame($requests[0]['messages'], $requests[1]['messages']);
        $input = json_decode($requests[0]['messages'][0]['content'], true, flags: JSON_THROW_ON_ERROR);
        self::assertNull($input['contact_evidence']['quote']);
        self::assertSame('kein Zitat gespeichert', $input['contact_evidence']['note']);
    }

    private function finding(string $host = self::HOST): Finding
    {
        $container = self::getContainer();
        $finding = $container->get(FindingService::class)->createFinding('https://'.$host.'/', type: 'unclassified', expectedEvidence: 'die bestätigte Fundstelle');
        $run = (new RetestRun())->setFinding($finding)->setMode('browser')->setResult('still_vulnerable')->setFinishedAt(new \DateTimeImmutable())
            ->setRawResult(['proofContext'=>WorkerProofResolver::captureContext($finding), 'dialogEvents'=>[['message'=>'die bestätigte Fundstelle']]]);
        $this->entityManager->persist($run);
        $this->entityManager->flush();
        self::assertSame('eligible', $container->get(ReportProjectionService::class)->refresh($finding)['gate']);
        return $finding;
    }

    private function discovery(Finding $finding, string $provider = 'ai_web', ?array $contacts = null): string
    {
        $id = (string) Uuid::v7();
        $local = $provider === 'published_page';
        $this->db->insert('contact_discovery', ['id'=>$id, 'finding_id'=>$finding->getId(), 'provider'=>$local ? 'security_txt' : $provider, 'fetched_at'=>self::DATE,
            'result'=>ReportRoundCatalog::json(['status'=>'found', 'source'=>self::SOURCE, 'contacts'=>$contacts ?? [
                ['channel'=>'email', 'value'=>'other@'.self::HOST, 'quote'=>'Other mailbox: other@'.self::HOST],
                ['channel'=>'email', 'value'=>self::ADDRESS, 'quote'=>'Kontaktieren (mailto:'.self::ADDRESS.')'],
                ['channel'=>'email', 'value'=>'mailto:'.self::ADDRESS] + ($local ? ['quote'=>self::QUOTE]
                    : ['ai_web'=>['source'=>self::SOURCE, 'evidence'=>self::QUOTE]]),
            ]] + ($local ? ['metadata'=>['local_page'=>'contact_page']] : []))]);
        return $id;
    }

    private function select(Finding $finding, string $source, ?string $attempt = null): void
    {
        self::getContainer()->get(ContactRouteService::class)->save($finding, ['mode'=>'manual', 'revision'=>'none',
            'channel'=>'email', 'destination'=>'security@'.$finding->getDomain()->getHostname(), 'source'=>$source]);
        if ($attempt !== null) {
            $this->db->update('finding_contact_route', ['provenance'=>ReportRoundCatalog::json(['origin'=>'manual', 'attempt_id'=>$attempt])],
                ['finding_id'=>$finding->getId()]);
        }
    }

    private function writer(Finding $finding, ?MockHttpClient $http = null): array
    {
        $path = ReportRoundCatalog::SIMULATION;
        if ($http !== null) {
            $registry = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
            $registry['budgetMicroUsd'] = 100000;
            $registry['connections']['fixture'] = ['enabled'=>true, 'protocol'=>'anthropic-messages', 'endpoint'=>'https://api.anthropic.com/v1/messages',
                'credential'=>'AI_ROUND_API_KEY', 'billing'=>'metered', 'host'=>'fixture', 'region'=>'fixture', 'parallel'=>1];
            $registry['profiles']['haiku'] = ['connection'=>'fixture', 'model'=>'haiku-fixture', 'origin'=>'fixture',
                'roles'=>['reviewer'], 'context'=>16384, 'output'=>1024, 'price'=>['source'=>'fixture','checked'=>'2026-11-24',
                    'currency'=>'USD','input'=>1000,'cached'=>500,'output'=>1000]];
            $path = APP_TEST_ROOT.'/review-contact-rounds.json';
            file_put_contents($path, ReportRoundCatalog::json($registry));
        }
        $catalog = new ReportRoundCatalog($path);
        $container = self::getContainer();
        $projection = $container->get(EmailPreparationService::class);
        $adapter = new ReportRoundAdapter($http ?? new MockHttpClient(), 'fixture-key');
        $rounds = new ReportRoundService($this->db, $projection, $catalog, $adapter);
        $emails = new CaseEmailQueue($this->db, $rounds, $catalog, $adapter, $container->get(SettingsService::class), $projection);
        $worker = new ReportRoundWorker($this->db, $rounds, $catalog, $container->get(FindingRepository::class), $adapter, emailQueue: fn () => $emails);
        $hash = hash('sha256', ReportRoundCatalog::json($catalog->read()));
        $round = $rounds->start($finding, (string) Uuid::v7(), 'de', $rounds->basis($finding, 'de', true)['hash'], ['dry-run'],
            null, false, false, $hash, forEmail: true);
        $writer = $worker->once();
        self::assertSame('done', $writer['state']);
        $draft = $emails->draft($finding, $round, $writer['job'], withReviewMembers: true);
        return [$rounds, $worker, $draft, $hash];
    }

    private static function approved(): array
    {
        return ['verdict'=>'approved', 'feedback'=>'', 'checks'=>array_fill_keys(ReportRoundAdapter::DISCLOSURE_CHECKS, true),
            'coverage'=>[true], 'openPoints'=>[]];
    }

    private function stage(Finding $finding): void
    {
        $this->db->insert('disclosure_stage_run', ['id'=>(string) Uuid::v7(), 'finding_id'=>$finding->getId(), 'stage'=>3, 'target'=>5,
            'basis'=>str_repeat('0', 64), 'state'=>'waiting', 'reason'=>'writer', 'details'=>'{}', 'history'=>'[]', 'updated_at'=>time()]);
    }

    private function backfill(MockHttpClient $http): CommandTester
    {
        return new CommandTester(new ContactEvidenceBackfillCommand(new ContactEvidenceBackfill($this->db, new PublishedContactPage($http),
            $this->entityManager, self::getContainer()->get(CribrumObservationStore::class))));
    }

    private function storePage(Finding $finding, ?string $html, ?string $domText = null, bool $rawTruncated = false): void
    {
        self::getContainer()->get(CribrumObservationStore::class)->store($finding, [
            'schema'=>1, 'httpStatus'=>200, 'finalUrl'=>self::SOURCE, 'contentType'=>'text/html', 'redirectChain'=>[], 'headers'=>[],
            'rawHtml'=>$html, 'rawHtmlBytes'=>$html === null || $rawTruncated ? null : strlen($html), 'rawHtmlTruncated'=>$rawTruncated,
            'domText'=>$domText, 'domTextBytes'=>$domText === null ? null : strlen($domText), 'domTextTruncated'=>false,
        ], contextUrl: self::SOURCE);
    }

    private function runJsonCommand(CommandTester $command, array $options): array
    {
        self::assertSame(0, $command->execute($options));
        return json_decode($command->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
    }

    private function saved(Finding $finding): array
    {
        return json_decode($this->db->fetchOne('SELECT provenance FROM finding_contact_route WHERE finding_id=?', [$finding->getId()]),
            true, flags: JSON_THROW_ON_ERROR)['recipient_evidence'];
    }
}
