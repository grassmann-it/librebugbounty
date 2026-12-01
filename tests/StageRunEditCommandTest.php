<?php

declare(strict_types=1);

namespace App\Tests;

use App\Command\{StageAuditDecisionCommand, StageChooseContactCommand, StageConfirmForeignSourceCommand, StageReopenContactCommand, StageResumeCommand, StageSetLanguageCommand};
use App\Entity\{Finding, RetestRun};
use App\Pipeline\Legacy\LegacySource;
use App\Service\EmailLint\EmailBlockLint;
use App\Service\{CaseEmailQueue, ContactRouteService, ContactWorklist, DisclosureBudget, DisclosureStageQueue, EmailPreparationService, EmailWritingBlocks, FindingService,
    GmailDraftGatewayInterface, GmailDraftService, PublishedContactPage, ReportProjectionService, ReportRoundCatalog, ReportRoundService, ReportRoundWorker,
    SettingsService, WorkerProofResolver};
use App\Tests\Support\RecipientDnsFixture;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\{Request, Session\Session, Session\Storage\MockArraySessionStorage};
use Symfony\Component\Uid\Uuid;

final class StageRunEditCommandTest extends DatabaseTestCase
{
    private const HOST = 'case.example.org';
    private const FOREIGN_PAGE = 'https://directory.example.net/contact';
    private const OWN_PAGE = 'https://case.example.org/.well-known/security.txt';
    private const MAILBOX = 'office@unrelated.test';
    private const LANGUAGE = ['--lang'=>'de', '--evidence-url'=>'https://case.example.org/imprint', '--reason'=>'imprint'];
    private Connection $db;
    private DisclosureStageQueue $stages;
    private ContactRouteService $routes;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db = $this->entityManager->getConnection();
        $this->db->executeStatement('DROP TABLE disclosure_stage_run');
        foreach (['20261022000000','20261124000000','20261124030000','20261124040000','20261124060000',
            '20261124070000','20261124080000','20261126020000','20261126030000','20261126160000','20261126160200',
            '20261127110000','20261127120000','20261127140000'] as $version) {
            require_once dirname(__DIR__).'/migrations/Version'.$version.'.php';
            $class = 'DoctrineMigrations\\Version'.$version;
            $migration = new $class($this->db, new NullLogger());
            $migration->up(new Schema());
            foreach ($migration->getSql() as $sql) {
                $this->db->executeStatement($sql->getStatement(), $sql->getParameters(), $sql->getTypes());
            }
        }
        $container = self::getContainer();
        $gateway = $this->createMock(GmailDraftGatewayInterface::class);
        $gateway->method('configured')->willReturn(false);
        foreach (get_class_methods(GmailDraftGatewayInterface::class) as $method) {
            if ($method !== 'configured') $gateway->expects(self::never())->method($method);
        }
        $container->set(GmailDraftGatewayInterface::class, $gateway);
        $container->set(PublishedContactPage::class, new PublishedContactPage(new MockHttpClient(
            static fn (): MockResponse => new MockResponse('', ['http_code'=>404]),
        )));
        $this->stages = $container->get(DisclosureStageQueue::class);
        $this->routes = $container->get(ContactRouteService::class);
        $container->get(SettingsService::class)->save(['ai.round.writer'=>'dry-run', 'stages.email_lint'=>'off']);
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            $this->db->executeStatement('DROP TRIGGER IF EXISTS disclosure_stage_release_claim');
            foreach (['pipeline_claim','pipeline_member','pipeline_bundle','operator_host','disclosure_operator_revision','disclosure_operator',
                'disclosure_evidence','disclosure_protection','legacy_import_membership','legacy_import_entry','legacy_import_head','legacy_import_batch'] as $table) {
                $this->db->executeStatement('DROP TABLE IF EXISTS '.$table);
            }
        }
        parent::tearDown();
    }

    public function testContactBoardAdvanceBindsTheDisplayedRevisionAndTarget(): void
    {
        [$finding, $run] = $this->activeRun();
        $id = $finding->getId();
        self::getContainer()->get(ContactWorklist::class)->add($id);
        $session = new Session(new MockArraySessionStorage());
        $request = Request::create('/ai/contact-queue');
        $request->setSession($session);
        $page = self::$kernel->handle($request);
        self::assertSame(200, $page->getStatusCode());
        $document = new \DOMDocument();
        @$document->loadHTML($page->getContent(), LIBXML_NONET);
        $xpath = new \DOMXPath($document);
        $form = '//form[@data-disclosure-stages]';
        $token = $xpath->evaluate('string('.$form.'//input[@name="_token"]/@value)');
        $revision = $xpath->evaluate('string('.$form.'//input[@name="revisions['.$id.']"]/@value)');
        self::assertSame(DisclosureStageQueue::revision($run), $revision);

        $advance = function (int $target, ?string $revision) use ($id, $session, $token): array {
            $data = ['_token'=>$token, 'target'=>$target, 'ids'=>[$id], 'revisions'=>[$id=>$revision]];
            $request = Request::create('/stages/advance', 'POST', [], [], [], ['CONTENT_TYPE'=>'application/json'],
                json_encode($data, JSON_THROW_ON_ERROR));
            $request->setSession($session);
            $response = self::$kernel->handle($request);
            self::assertSame(200, $response->getStatusCode());
            return json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR)['results'][0];
        };
        self::assertSame('run_changed', $advance(5, null)['reason']);
        self::assertSame(5, $advance(5, $revision)['target']);
        self::assertSame('run_changed', $advance(3, $revision)['reason']);
        self::assertSame(5, $this->stages->current($id)['target']);
    }

    public function testContactOverrideRequiresExplicitConfirmation(): void
    {
        [$finding, $run, $attempt] = $this->activeRun();
        $id = $finding->getId();
        $this->db->executeStatement("UPDATE contact_discovery SET result=json_set(result,'$.expires',NULL,'$.policies',json('[]'),'$.warnings',json('[]')) WHERE id=?",
            [$attempt]);
        $this->db->insert('gmail_sync_receipt', ['id'=>str_repeat('1', 64), 'account'=>'reports@example.org',
            'hostname'=>'previous.example.org', 'message_id'=>'previous', 'status'=>'sent', 'sent_at'=>time()-60]);
        $this->db->update('disclosure_stage_run', ['state'=>'blocked', 'reason'=>'operator_contacted'], ['id'=>$run['id']]);
        $blocked = $this->stages->current($id);
        $session = new Session(new MockArraySessionStorage());
        $request = Request::create('/findings/'.$id.'?tab=disclosure');
        $request->setSession($session);
        $page = self::$kernel->handle($request);
        self::assertSame(200, $page->getStatusCode());
        $document = new \DOMDocument();
        @$document->loadHTML($page->getContent(), LIBXML_NONET);
        $xpath = new \DOMXPath($document);
        $path = '/findings/'.$id.'/contact-override';
        $form = '//form[@action="'.$path.'"]';
        $token = $xpath->evaluate('string('.$form.'//input[@name="_token"]/@value)');
        $revision = $xpath->evaluate('string('.$form.'//input[@name="revision"]/@value)');
        self::assertSame(DisclosureStageQueue::revision($blocked), $revision);
        self::assertSame(1, $xpath->query($form.'//input[@name="confirm" and @required and not(@checked)]')->length);

        $fields = ['_token'=>$token, 'revision'=>$revision];
        $request = Request::create($path, 'POST', $fields);
        $request->setSession($session);
        self::assertSame(303, self::$kernel->handle($request)->getStatusCode());
        self::assertSame($blocked, $this->stages->current($id));

        $request = Request::create($path, 'POST', $fields + ['confirm'=>'1']);
        $request->setSession($session);
        self::assertSame(303, self::$kernel->handle($request)->getStatusCode());
        self::assertSame([$id], $this->stages->current($id)['details']['contactOverrides']);
    }

    public function testForeignConfirmationKeepsTheWriterAndUnblocksAuditDecision(): void
    {
        [$finding, $run] = $this->activeRun(self::FOREIGN_PAGE, self::MAILBOX);
        $run = $this->writeText($finding, $run);
        $this->db->update('disclosure_stage_run', ['stage'=>4, 'state'=>'waiting', 'reason'=>'review_decision'], ['id'=>$run['id']]);
        $run = $this->stages->current($finding->getId());
        $route = $this->routes->state($finding);
        $original = $this->stages->gmailAuditSnapshot(self::HOST, $run['id']);
        $audit = new CommandTester(new StageAuditDecisionCommand($this->stages));
        self::assertTrue(EmailWritingBlocks::foreignMailbox(self::MAILBOX, self::HOST));
        self::assertSame(Command::FAILURE, $audit->execute($this->auditOptions($original)), $audit->getDisplay());
        self::assertSame('foreign_mailbox', $this->commandResult($audit)['code']);

        $command = $this->command(StageConfirmForeignSourceCommand::class);
        self::assertSame(Command::SUCCESS, $command->execute(['--host'=>self::HOST]));
        self::assertSame('preview', $this->commandResult($command)['status']);
        self::assertSame([self::FOREIGN_PAGE], $this->commandResult($command)['sources']);
        self::assertSame($run, $this->stages->current($finding->getId()));
        self::assertSame($route, $this->routes->state($finding));

        self::assertSame(Command::SUCCESS, $command->execute($this->applyOptions($this->commandResult($command))));
        $confirmed = $this->stages->current($finding->getId());
        self::assertNotSame($original['revision'], $this->commandResult($command)['revision']);
        self::assertTrue($this->routes->state($finding)['selected']['provenance']['foreign_own_contact_confirmed']);
        self::assertSame($route['revision'], $this->routes->state($finding)['revision']);
        self::assertSame($run['details']['writer'], $confirmed['details']['writer']);
        self::assertSame('confirm_foreign_source', $confirmed['details']['operatorEdits'][0]['operation']);
        self::assertSame([self::FOREIGN_PAGE], end($confirmed['history'])['sources']);

        self::assertSame(Command::FAILURE, $audit->execute($this->auditOptions($original)));
        self::assertSame('run_changed', $this->commandResult($audit)['code']);
        $fresh = $this->stages->gmailAuditSnapshot(self::HOST, $run['id']);
        self::assertSame($original['content_sha256'], $fresh['content_sha256']);
        self::assertSame($original['route_evidence_sha256'], $fresh['route_evidence_sha256']);
        self::assertSame(Command::SUCCESS, $audit->execute($this->auditOptions($fresh) + ['--yes'=>true]));
        self::assertSame('gmail_ready', $this->commandResult($audit)['reason']);
        self::assertSame(0, (int)$this->db->fetchOne('SELECT COUNT(*) FROM gmail_draft_attempt'));
    }

    #[TestWith(['local'])]
    #[TestWith(['unbound'])]
    #[TestWith(['expired'])]
    #[TestWith(['other_address'])]
    public function testForeignConfirmationRequiresCurrentMatchingEvidence(string $scenario): void
    {
        [$finding, $run, $attempt] = $this->activeRun($scenario === 'local' ? self::OWN_PAGE : self::FOREIGN_PAGE, self::MAILBOX);
        if ($scenario === 'unbound') {
            $this->db->delete('contact_discovery', ['id'=>$attempt]);
        } elseif ($scenario === 'expired') {
            $this->db->executeStatement("UPDATE contact_discovery SET result=json_set(result,'$.expires','2000-01-01') WHERE id=?", [$attempt]);
        } elseif ($scenario === 'other_address') {
            $this->db->executeStatement("UPDATE contact_discovery SET result=json_set(result,'$.contacts[0].value','other@example.net')
                WHERE id=?", [$attempt]);
        }
        $command = $this->command(StageConfirmForeignSourceCommand::class);
        self::assertSame(Command::FAILURE, $command->execute(['--host'=>self::HOST]));
        self::assertSame('foreign_source_missing', $this->commandResult($command)['code']);
        self::assertSame($run, $this->stages->current($finding->getId()));
        self::assertArrayNotHasKey('foreign_own_contact_confirmed', $this->routes->state($finding)['selected']['provenance']);
    }

    public function testForeignConfirmationRejectsNullMxForTheChosenRoute(): void
    {
        [$finding, $run, $attempt] = $this->activeRun(self::FOREIGN_PAGE, self::MAILBOX);
        $route = $this->routes->state($finding);
        self::getContainer()->get(RecipientDnsFixture::class)->answers['unrelated.test'] = [DNS_MX=>[['target'=>'.']]];
        $choice = $this->chooseForeignSource($finding, $run, $attempt);
        self::assertSame(['rejected', 'recipient_mx_missing'], [$choice['status'], $choice['code']]);

        $confirm = $this->command(StageConfirmForeignSourceCommand::class);
        self::assertSame(Command::FAILURE, $confirm->execute($this->applyOptions($this->preview($confirm))));
        self::assertSame('recipient_mx_missing', $this->commandResult($confirm)['code']);
        self::assertSame($route, $this->routes->state($finding));
        self::assertSame($run, $this->stages->current($finding->getId()));
    }

    #[TestWith(['valid', true])]
    #[TestWith(['dns_unknown', true])]
    #[TestWith(['null_mx', false])]
    #[TestWith(['missing_mx', false])]
    #[TestWith(['a_fallback', false])]
    #[TestWith(['agency_credit', false])]
    #[TestWith(['expired_evidence', false])]
    #[TestWith(['missing_proof', false])]
    #[TestWith(['invalid_recipient', false])]
    #[TestWith(['unlisted_attempt', false])]
    public function testForeignConfirmationAppliesExactlyWhenChoosingTheSameEvidenceApplies(string $scenario, bool $applies): void
    {
        [$finding, $run, $attempt] = $this->activeRun(self::FOREIGN_PAGE, self::MAILBOX);
        if ($scenario === 'unlisted_attempt') {
            $this->db->executeStatement("UPDATE disclosure_stage_run SET details=json_remove(details,'$.research') WHERE id=?", [$run['id']]);
            $run = $this->stages->current($finding->getId());
        }
        $route = $this->routes->state($finding);
        $confirm = $this->command(StageConfirmForeignSourceCommand::class);
        $preview = $this->preview($confirm);
        self::getContainer()->get(RecipientDnsFixture::class)->answers['unrelated.test'] = match ($scenario) {
            'dns_unknown' => [DNS_MX=>null],
            'null_mx' => [DNS_MX=>[['target'=>'.']]],
            'missing_mx' => [DNS_MX=>[]],
            'a_fallback' => [DNS_MX=>[], (DNS_A | DNS_AAAA)=>[['ip'=>'192.0.2.1']]],
            default => [],
        };
        $changedEvidence = match ($scenario) {
            'agency_credit' => ['$.contacts[0].quote', 'Webdesign: '.self::MAILBOX],
            'expired_evidence' => ['$.expires', '2000-01-01'],
            'missing_proof' => ['$.source', ''],
            'invalid_recipient' => ['$.contacts[0].value', 'not-an-address'],
            default => null,
        };
        if ($changedEvidence !== null) {
            $this->db->executeStatement('UPDATE contact_discovery SET result=json_set(result,?,?) WHERE id=?', [...$changedEvidence, $attempt]);
        }
        if ($scenario === 'unlisted_attempt') {
            $this->db->insert('contact_discovery', ['id'=>(string)Uuid::v7(), 'finding_id'=>$finding->getId(),
                'provider'=>'security_txt', 'fetched_at'=>date('Y-m-d H:i:s', time()+1), 'result'=>'{"status":"not_found"}']);
        }

        $choice = $this->chooseForeignSource($finding, $run, $attempt);
        $exit = $confirm->execute($this->applyOptions($preview));
        self::assertSame($applies, $choice['status'] === 'applied');
        self::assertSame($choice['status'], $this->commandResult($confirm)['status']);
        self::assertSame($applies ? Command::SUCCESS : Command::FAILURE, $exit);
        if ($applies) {
            self::assertTrue($this->routes->state($finding)['selected']['provenance']['foreign_own_contact_confirmed']);
        } else {
            self::assertSame($route, $this->routes->state($finding));
            self::assertSame($run, $this->stages->current($finding->getId()));
        }
    }

    public function testForeignMailboxInAnOwnContactBlockCanBeConfirmed(): void
    {
        $url = 'https://'.self::HOST.'/contact';
        [$finding, , $attempt] = $this->activeRun($url, self::MAILBOX);
        $this->db->executeStatement("UPDATE contact_discovery SET result=json_set(result,'$.metadata.local_page','contact_page',
            '$.contacts[0].contact_block',json('true'),'$.contacts[0].quote',?) WHERE id=?", ['E-Mail: '.self::MAILBOX, $attempt]);
        $command = $this->command(StageConfirmForeignSourceCommand::class);
        $preview = $this->preview($command);
        self::assertSame(Command::SUCCESS, $command->execute($this->applyOptions($preview)), $command->getDisplay());
        self::assertSame([$url], $this->commandResult($command)['sources']);
        self::assertTrue($this->routes->state($finding)['selected']['provenance']['foreign_own_contact_confirmed']);
    }

    #[TestWith(['$.contacts[0].quote', 'Webdesign: '.self::MAILBOX])]
    #[TestWith(['$.contacts[0].literal_quote', 'Webdesign: '.self::MAILBOX])]
    #[TestWith(['$.contacts[0].ai_web.quote', 'Webdesign: '.self::MAILBOX])]
    #[TestWith(['$.contacts[0].ai_web.literal_quote', 'Webdesign: '.self::MAILBOX])]
    #[TestWith(['$.contacts[0].carrier.evidence', 'Webdesign: '.self::MAILBOX])]
    #[TestWith(['$.contacts[0].carrier.evidence', 'Webagentur: Beispiel GmbH'])]
    #[TestWith(['$.contacts[0].carrier.evidence', 'E-Mail: '.self::MAILBOX.' | Webdesign: '.self::MAILBOX])]
    #[TestWith(['$.contacts[0].carrier.origin.mailboxEvidence', 'Webdesign: '.self::MAILBOX])]
    #[TestWith(['$.contacts[0].context', 'Webdesign: Beispiel GmbH'])]
    #[TestWith(['$.contacts[0].ai_web.context', self::MAILBOX.' (Webdesign)'])]
    #[TestWith(['$.contacts[0].ai_web.context', self::MAILBOX.' (nur für Webdesign)'])]
    #[TestWith(['$.contacts[0].ai_web.context', self::MAILBOX.' – nur für Webdesign'])]
    #[TestWith(['$.contacts[0].ai_web.literal_quote', 'E-Mail: '.self::MAILBOX.' (only for web design and hosting)'])]
    public function testForeignConfirmationAndContactChoiceRejectAnExplicitWebDesignCredit(string $field, string $evidence): void
    {
        [$finding, $run, $attempt] = $this->activeRun('https://'.self::HOST.'/contact', self::MAILBOX);
        $run = $this->writeText($finding, $run);
        $this->db->update('disclosure_stage_run', ['stage'=>4, 'state'=>'waiting', 'reason'=>'review_decision'], ['id'=>$run['id']]);
        $this->db->executeStatement("UPDATE contact_discovery SET result=json_set(result,'$.metadata.local_page','contact_page',
            '$.contacts[0].contact_block',json('true'),'$.contacts[0].quote',?) WHERE id=?", ['E-Mail: '.self::MAILBOX, $attempt]);
        $route = $this->routes->state($finding);
        $command = $this->command(StageConfirmForeignSourceCommand::class);
        $preview = $this->preview($command);
        $this->db->executeStatement('UPDATE contact_discovery SET result=json_set(result,?,?) WHERE id=?', [$field, $evidence, $attempt]);

        $current = $this->stages->current($finding->getId());
        self::assertSame(Command::FAILURE, $command->execute($this->applyOptions($preview)));
        self::assertSame('run_changed', $this->commandResult($command)['code']);
        self::assertSame(['web'], array_column($this->routes->stageEvidence($current, $finding), 'channel'));
        self::assertSame(Command::FAILURE, $command->execute(['--host'=>self::HOST]));
        self::assertSame('foreign_source_missing', $this->commandResult($command)['code']);
        self::assertSame($route, $this->routes->state($finding));

        $audit = $this->command(StageAuditDecisionCommand::class);
        $snapshot = $this->stages->gmailAuditSnapshot(self::HOST, $run['id']);
        self::assertSame(Command::FAILURE, $audit->execute($this->auditOptions($snapshot) + ['--yes'=>true]));
        self::assertSame('foreign_mailbox', $this->commandResult($audit)['code']);

        $choice = $this->chooseForeignSource($finding, $run, $attempt);
        self::assertSame(['rejected', 'contact_unavailable'], [$choice['status'], $choice['code']]);
        self::assertSame($route, $this->routes->state($finding));
        self::assertSame($current, $this->stages->current($finding->getId()));
        self::assertSame('open', $this->roundState($run));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testExpiredEvidenceCannotBackAManualRoute(bool $confirmedBeforeExpiry): void
    {
        [$finding, $run, $attempt] = $this->activeRun(self::FOREIGN_PAGE, self::MAILBOX);
        $this->routes->save($finding, ['mode'=>'manual', 'revision'=>$this->routes->state($finding)['revision'],
            'channel'=>'email', 'destination'=>self::MAILBOX, 'source'=>self::FOREIGN_PAGE]);
        $this->db->executeStatement("UPDATE disclosure_stage_run SET details=json_set(details,'$.contactRevision',?) WHERE id=?",
            [$this->routes->state($finding)['revision'], $run['id']]);
        $this->writeText($finding, $run);
        $this->db->update('disclosure_stage_run', ['stage'=>4, 'state'=>'waiting', 'reason'=>'review_decision'], ['id'=>$run['id']]);
        $command = $this->command(StageConfirmForeignSourceCommand::class);
        $preview = $this->preview($command);
        if ($confirmedBeforeExpiry) {
            self::assertSame(Command::SUCCESS, $command->execute($this->applyOptions($preview)));
        }
        $before = $this->stages->current($finding->getId());
        $this->db->executeStatement("UPDATE contact_discovery SET result=json_set(result,'$.expires','2000-01-01') WHERE id=?", [$attempt]);
        if (!$confirmedBeforeExpiry) {
            self::assertSame(Command::FAILURE, $command->execute($this->applyOptions($preview)));
            self::assertSame('run_changed', $this->commandResult($command)['code']);
            self::assertArrayNotHasKey('foreign_own_contact_confirmed', $this->routes->state($finding)['selected']['provenance']);
        }
        self::assertSame(Command::FAILURE, $command->execute(['--host'=>self::HOST]));
        self::assertSame('foreign_source_missing', $this->commandResult($command)['code']);

        $audit = $this->command(StageAuditDecisionCommand::class);
        $snapshot = $this->stages->gmailAuditSnapshot(self::HOST, $run['id']);
        self::assertSame(Command::FAILURE, $audit->execute($this->auditOptions($snapshot) + ['--yes'=>true]));
        self::assertSame('foreign_mailbox', $this->commandResult($audit)['code']);
        self::assertSame($before, $this->stages->current($finding->getId()));
        self::assertSame('open', $this->roundState($before));
    }

    public function testExpiredConfirmationCannotDispatchAnApprovedDraft(): void
    {
        $container = self::getContainer();
        $container->set(GmailDraftService::class, new GmailDraftService($this->db, $container->get(EmailPreparationService::class),
            $container->get(GmailDraftGatewayInterface::class), 'reports@example.invalid', $container->get(CaseEmailQueue::class)));
        [$finding, $run, $attempt] = $this->activeRun(self::FOREIGN_PAGE, self::MAILBOX);
        $this->writeText($finding, $run);
        $this->db->update('disclosure_stage_run', ['stage'=>4, 'state'=>'waiting', 'reason'=>'review_decision'], ['id'=>$run['id']]);
        $command = $this->command(StageConfirmForeignSourceCommand::class);
        self::assertSame(Command::SUCCESS, $command->execute($this->applyOptions($this->preview($command))));

        $audit = $this->command(StageAuditDecisionCommand::class);
        $snapshot = $this->stages->gmailAuditSnapshot(self::HOST, $run['id']);
        self::assertSame(Command::SUCCESS, $audit->execute($this->auditOptions($snapshot) + ['--yes'=>true]));
        $approved = $this->stages->change($finding->getId(), 'gmail');
        self::assertArrayHasKey('gmailApproved', $approved['details']);
        $this->db->executeStatement("UPDATE contact_discovery SET result=json_set(result,'$.expires','2000-01-01') WHERE id=?", [$attempt]);

        $this->stages->once();
        $current = $this->stages->current($finding->getId());
        self::assertSame('foreign_mailbox', $current['details']['deferredFor'] ?? null);
        self::assertArrayNotHasKey('gmailDispatch', $current['details']);
        self::assertSame(0, (int)$this->db->fetchOne('SELECT COUNT(*) FROM gmail_draft_attempt'));
    }

    public function testForeignConfirmationRollsBackWhenTheRunCannotBeUpdated(): void
    {
        [$finding, $run] = $this->activeRun(self::FOREIGN_PAGE, self::MAILBOX);
        $route = $this->routes->state($finding);
        $command = $this->command(StageConfirmForeignSourceCommand::class);
        $preview = $this->preview($command);
        $this->db->executeStatement("CREATE TRIGGER reject_run_edit BEFORE UPDATE ON disclosure_stage_run
            BEGIN SELECT RAISE(ABORT, 'run update failed'); END");
        self::assertSame(Command::FAILURE, $command->execute($this->applyOptions($preview)));
        self::assertSame('unavailable', $this->commandResult($command)['code']);
        self::assertSame($route, $this->routes->state($finding));
        self::assertSame($run, $this->stages->current($finding->getId()));
    }

    #[TestWith([3])]
    #[TestWith([4])]
    public function testReopenDiscardsTextAndEnablesChooseContact(int $stage): void
    {
        [$finding, $run, $attempt] = $this->activeRun();
        $this->stages->once();
        $run = $this->stages->current($finding->getId());
        self::assertArrayHasKey('writer', $run['details']);
        $this->db->update('disclosure_stage_run', ['stage'=>$stage, 'state'=>'waiting', 'reason'=>'held'], ['id'=>$run['id']]);
        $reopen = $this->command(StageReopenContactCommand::class);
        self::assertSame(Command::SUCCESS, $reopen->execute(['--host'=>self::HOST, '--dry-run'=>true]));
        self::assertSame('preview', $this->commandResult($reopen)['status']);
        self::assertSame($stage, $this->stages->current($finding->getId())['stage']);
        self::assertSame('open', $this->roundState($run));

        self::assertSame(Command::SUCCESS, $reopen->execute($this->applyOptions($this->commandResult($reopen))));
        $reopened = $this->stages->current($finding->getId());
        self::assertTrue(DisclosureStageQueue::awaitsContact($reopened));
        self::assertSame($run['target'], $reopened['target']);
        self::assertSame('contact_changed', $this->roundState($run));
        self::assertSame('cancelled', $this->db->fetchOne('SELECT state FROM ai_text_job WHERE id=?', [$run['details']['writer']]));
        self::assertArrayNotHasKey('writer', $reopened['details']);
        self::assertSame('reopen_contact', $reopened['details']['operatorEdits'][0]['operation']);

        $choose = $this->command(StageChooseContactCommand::class);
        self::assertSame(Command::SUCCESS, $choose->execute(['--host'=>self::HOST]));
        $lines = explode("\n", trim($choose->getDisplay()));
        $web = json_decode($lines[1], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(Command::SUCCESS, $choose->execute(['--host'=>self::HOST, '--attempt'=>$attempt, '--index'=>'1',
            '--revision'=>$web['revision'], '--yes'=>true]));
        self::assertSame('web', $this->routes->state($finding)['selected']['channel']);
        self::assertNotNull($this->stages->chosenContactRevision($this->stages->current($finding->getId())));
    }

    #[TestWith(['de', '/shop/entry-FIX%54URE/detail', null, '/shop/', 'Betroffen ist das Pfadsegment nach „/shop/“ in der URL.'])]
    #[TestWith(['en', '/shop/record%2Fprobe-FIX%54URE?view=list', 'record%2Fprobe-FIXTURE', '/shop/', 'The issue affects the path segment after “/shop/” in the URL.'])]
    #[TestWith(['de', '/entry-FIX%54URE', null, '/', 'Betroffen ist das erste Pfadsegment direkt nach dem Domainnamen in der URL.'])]
    #[TestWith(['en', '/caf%C3%A9/entry-FIXTURE', null, null, 'The issue affects the path segment at position 2 in the URL.'])]
    public function testPathPayloadResumesFromTheOldParameterHold(string $language, string $path, ?string $payload, ?string $prefix, string $location): void
    {
        [$finding, $run] = $this->activeRun(path: $path, payload: $payload, language: $language);
        $this->db->update('disclosure_stage_run', ['stage'=>4, 'state'=>'waiting', 'reason'=>'review_decision'], ['id'=>$run['id']]);
        $reopen = $this->command(StageReopenContactCommand::class);
        $preview = $this->preview($reopen);
        self::assertSame(4, $preview['target']);
        self::assertSame(Command::SUCCESS, $reopen->execute($this->applyOptions($preview)), $reopen->getDisplay());

        $resume = $this->command(StageResumeCommand::class);
        self::assertSame(Command::SUCCESS, $resume->execute(['--host'=>[self::HOST], '--reason'=>'contact_decision',
            '--confirm-route-chosen'=>true, '--yes'=>true]), $resume->getDisplay());
        $this->stages->once();
        self::assertSame(3, $this->stages->current($finding->getId())['stage']);
        $run = $this->writeText($finding, $run);
        self::assertNull($run['reason']);
        $config = json_decode($this->db->fetchOne('SELECT config FROM ai_text_job WHERE id=?', [$run['details']['writer']]), true, flags: JSON_THROW_ON_ERROR);
        self::assertTrue($config[EmailWritingBlocks::TEMPLATE_COPY_V2]);
        $basis = json_decode($this->db->fetchOne('SELECT basis FROM ai_text_round WHERE id=?', [$run['details']['round']]), true, flags: JSON_THROW_ON_ERROR);
        $member = $basis['caseMembers'][$finding->getId()];
        self::assertSame([], $member['parameters']);
        self::assertSame(['type'=>'path_segment', 'position'=>$prefix === '/' ? 1 : 2, 'prefix'=>$prefix], $member['inputLocation']);
        $input = ReportRoundService::modelInput($basis);
        self::assertSame($member['inputLocation'], $input['path_segment']);
        self::assertStringNotContainsString('FIXTURE', ReportRoundCatalog::json($input));
        self::assertStringNotContainsString($finding->getPocUrl(), ReportRoundCatalog::json($input));

        $draft = self::getContainer()->get(CaseEmailQueue::class)->draft($finding, $run['details']['round'], $run['details']['writer'], withLintContext: true);
        self::assertStringContainsString($location, $draft['body']);
        self::assertStringContainsString($finding->getPocUrl(), $draft['body']);
        $cause = $language === 'de'
            ? 'Vermutlich übernimmt die Seite einen Wert aus dem URL-Pfad und gibt ihn ohne die für diese Stelle nötige Kodierung aus.'
            : 'Review where the page renders the value from the URL path. The output may be missing encoding for that context.';
        self::assertStringContainsString("\n\n$cause\n\n", $draft['body']);
        self::assertStringNotContainsString('parameter', strtolower($draft['body']));
        self::assertNotContains('function', DisclosureStageQueue::secondReviewTriggers($draft, self::HOST));
        $lint = new EmailBlockLint();
        self::assertNotContains('affected_location', array_column($lint->inspect($draft, $draft['lintContext']), 'block'));
        $wrongLocation = str_replace(['/shop/', 'position 2', 'erste Pfadsegment direkt nach dem Domainnamen'], ['/elsewhere/', 'position 3', 'Pfadsegment nach „/elsewhere/“'], $location);
        $draft['body'] = str_replace($location, $wrongLocation, $draft['body']);
        self::assertContains('BELEG', array_column($lint->inspect($draft, $draft['lintContext']), 'check_id'));
        $this->stages->once();
        self::assertNotSame('review_decision', $this->stages->current($finding->getId())['reason']);
    }

    #[TestWith(['/shop/FIXTURE/item-FIX%54URE?view=list', null])]
    #[TestWith(['/shop/probe/FIXTURE', 'probe/FIXTURE'])]
    #[TestWith(['/shop?name-FIX%54URE=plain', null])]
    #[TestWith(['/shop/FIXTURE?view=FIX%54URE', null])]
    public function testAmbiguousPathPayloadKeepsTheParameterHold(string $path, ?string $payload): void
    {
        [$finding] = $this->activeRun(path: $path, payload: $payload);
        $this->stages->once();
        $run = $this->stages->current($finding->getId());
        self::assertSame('review_decision', $run['reason']);
        self::assertArrayNotHasKey('writer', $run['details']);
        self::assertSame('Confirm which parameter is affected before writing this case.', $run['details']['lint'][0]['summary']);
    }

    public function testQueryPayloadKeepsTheParameterLocation(): void
    {
        [$finding, $run] = $this->activeRun(path: '/shop?view=FIX%54URE', payload: 'FIXTURE');
        $run = $this->writeText($finding, $run);
        $draft = self::getContainer()->get(CaseEmailQueue::class)->draft($finding, $run['details']['round'], $run['details']['writer'], withLintContext: true);
        $member = $draft['lintContext']['caseMembers'][$finding->getId()];
        self::assertSame(['view'], $member['parameters']);
        self::assertArrayNotHasKey('inputLocation', $member);
        self::assertStringContainsString('The issue affects the URL parameter “view” under “/shop”.', $draft['body']);
        self::assertStringContainsString('Trace the parameter value to the point where the page renders it. That output may be missing encoding for its context.', $draft['body']);
    }

    public function testMissingParameterLocationHoldsTheDraftForWriterCorrection(): void
    {
        self::getContainer()->get(SettingsService::class)->save(['stages.email_lint'=>'enforce']);
        [$finding] = $this->activeRun(path: '/shop?view=FIX%54URE', payload: 'FIXTURE');
        $this->stages->once();
        $run = $this->stages->current($finding->getId());
        $result = ['subject'=>'Fixture', 'opening'=>'The issue affects the parameter “view”.', 'closing'=>'Thank you.'];
        $this->db->update('ai_text_job', ['state'=>'done', 'result'=>ReportRoundCatalog::json($result)], ['id'=>$run['details']['writer']]);
        $this->stages->once();
        $this->stages->once();
        $run = $this->stages->current($finding->getId());

        self::assertSame('review_decision', $run['reason']);
        $hits = array_column($run['details']['lint'], null, 'rule');
        self::assertSame('affected_location', $hits['BELEG']['block']);
        self::assertArrayNotHasKey('review', $run['details']);
    }

    public function testSetLanguageUsesTheOverrideEvenWithDifferentPublishedPreferences(): void
    {
        [$finding, $run] = $this->activeRun();
        $run = $this->writeText($finding, $run);
        $this->db->update('disclosure_stage_run', ['stage'=>4, 'state'=>'waiting', 'reason'=>'review_decision'], ['id'=>$run['id']]);
        $command = $this->command(StageSetLanguageCommand::class);
        $options = ['--host'=>self::HOST] + self::LANGUAGE;
        self::assertSame(Command::SUCCESS, $command->execute($options));
        self::assertSame('preview', $this->commandResult($command)['status']);
        self::assertSame('en', $this->stages->current($finding->getId())['details']['language']);
        self::assertSame('open', $this->roundState($run));

        self::assertSame(Command::SUCCESS, $command->execute($this->applyOptions($this->commandResult($command)) + $options));
        $redraft = $this->stages->current($finding->getId());
        self::assertSame([3, 'running', null], [$redraft['stage'], $redraft['state'], $redraft['reason']]);
        $override = ['language'=>'de', 'evidenceUrl'=>self::LANGUAGE['--evidence-url'], 'reason'=>'imprint'];
        self::assertSame($override, $redraft['details']['languageOverride']);
        self::assertSame($override, end($redraft['history'])['languageOverride']);
        self::assertSame('superseded', $this->roundState($run));
        self::assertSame($run['details']['writer'], $redraft['details']['redraftOf']);

        $rewritten = $this->writeText($finding, $redraft);
        self::assertNotSame($run['details']['round'], $rewritten['details']['round']);
        $basis = json_decode($this->db->fetchOne('SELECT basis FROM ai_text_round WHERE id=?', [$rewritten['details']['round']]),
            true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['en'], $basis['contactDecision']['routes'][$finding->getId()]['preferences']);
        self::assertSame('operator_override', $basis['contactDecision']['source']);
        $draft = self::getContainer()->get(CaseEmailQueue::class)->draft($finding, $rewritten['details']['round'], $rewritten['details']['writer']);
        self::assertSame('de', $draft['language']);
    }

    #[TestWith([['--lang'=>'fr']])]
    #[TestWith([['--evidence-url'=>'']])]
    #[TestWith([['--evidence-url'=>'file:///tmp/imprint']])]
    #[TestWith([['--evidence-url'=>'https://user@example.org/imprint']])]
    #[TestWith([['--reason'=>'guess']])]
    #[TestWith([['--reason'=>'']])]
    public function testSetLanguageRejectsInvalidEvidence(array $invalid): void
    {
        [$finding, $run] = $this->activeRun();
        $command = $this->command(StageSetLanguageCommand::class);
        self::assertSame(Command::INVALID, $command->execute($invalid + self::LANGUAGE + ['--host'=>self::HOST]));
        self::assertSame('invalid_input', $this->commandResult($command)['code']);
        self::assertSame($run, $this->stages->current($finding->getId()));
    }

    public function testSetLanguagePreservesTheRoundAfterWorklistRemoval(): void
    {
        [$finding, $run] = $this->activeRun();
        $run = $this->writeText($finding, $run);
        $budget = self::getContainer()->get(DisclosureBudget::class)->create();
        $this->db->update('disclosure_stage_run', ['stage'=>4, 'state'=>'waiting', 'reason'=>'review_decision',
            'details'=>ReportRoundCatalog::json(array_replace($run['details'], ['budgetId'=>$budget]))], ['id'=>$run['id']]);
        self::assertArrayHasKey($run['id'], $this->stages->pilotRetryPreview('redraft', self::HOST));
        $command = $this->command(StageSetLanguageCommand::class);
        $preview = $this->preview($command, self::LANGUAGE);
        $before = $this->stages->current($finding->getId());

        self::getContainer()->get(ContactWorklist::class)->remove($finding->getId());
        self::assertSame([], $this->stages->pilotRetryPreview('redraft', self::HOST));
        self::assertSame(Command::FAILURE, $command->execute($this->applyOptions($preview) + self::LANGUAGE));
        self::assertSame('first_contact_unavailable', $this->commandResult($command)['code']);
        self::assertSame($before, $this->stages->current($finding->getId()));
        self::assertSame('open', $this->roundState($run));
    }

    #[TestWith([StageSetLanguageCommand::class])]
    #[TestWith([StageReopenContactCommand::class])]
    public function testEditsPreserveTheRoundWhenTheRedraftBudgetRunsOutAfterPreview(string $class): void
    {
        [$finding, $run] = $this->activeRun();
        $run = $this->writeText($finding, $run);
        $this->db->update('disclosure_stage_run', ['stage'=>4, 'state'=>'waiting', 'reason'=>'review_decision'], ['id'=>$run['id']]);
        $before = $this->stages->current($finding->getId());
        $jobs = $this->db->fetchAllAssociative('SELECT * FROM ai_text_job WHERE round_id=?', [$run['details']['round']]);
        $route = $this->routes->state($finding);
        self::assertArrayHasKey($run['id'], $this->stages->pilotRetryPreview('redraft', self::HOST));
        $command = $this->command($class);
        $parameters = $class === StageSetLanguageCommand::class ? self::LANGUAGE : [];
        $preview = $this->preview($command, $parameters);

        self::getContainer()->get(DisclosureBudget::class)->reset($run['details']['budgetId'], 0);
        self::assertSame([], $this->stages->pilotRetryPreview('redraft', self::HOST));
        self::assertSame(Command::FAILURE, $command->execute($this->applyOptions($preview) + $parameters));
        self::assertSame('budget_reached', $this->commandResult($command)['code']);
        self::assertSame('open', $this->roundState($run));
        self::assertSame($jobs, $this->db->fetchAllAssociative('SELECT * FROM ai_text_job WHERE round_id=?', [$run['details']['round']]));
        self::assertSame($before, $this->stages->current($finding->getId()));
        self::assertSame($route, $this->routes->state($finding));
    }

    #[TestWith([StageSetLanguageCommand::class])]
    #[TestWith([StageReopenContactCommand::class])]
    public function testEditsRequireAnEligibleLiveRedraftCandidateToDiscardText(string $class): void
    {
        [$finding, $run] = $this->activeRun();
        $run = $this->writeText($finding, $run);
        self::assertSame('running', $run['state']);
        self::assertSame([], $this->stages->pilotRetryPreview('redraft', self::HOST));
        $command = $this->command($class);
        $parameters = $class === StageSetLanguageCommand::class ? self::LANGUAGE : [];
        self::assertSame(Command::FAILURE, $command->execute(['--host'=>self::HOST] + $parameters));
        self::assertSame('redraft_unavailable', $this->commandResult($command)['code']);
        self::assertSame('open', $this->roundState($run));
        self::assertSame($run, $this->stages->current($finding->getId()));
    }

    #[TestWith(['verified', 'draft_bound'])]
    #[TestWith(['dispatch', 'draft_bound'])]
    #[TestWith(['sent', 'draft_sent'])]
    public function testAllCommandsRejectGmailDraftsAndSentEvidence(string $type, string $code): void
    {
        [$finding, $run] = $this->activeRun(self::FOREIGN_PAGE, self::MAILBOX);
        if ($type === 'verified') {
            $this->recordVerifiedDraft($run);
        } elseif ($type === 'dispatch') {
            $this->db->update('disclosure_stage_run', ['details'=>ReportRoundCatalog::json($run['details'] + ['gmailDispatch'=>time()])],
                ['id'=>$run['id']]);
        } else {
            $this->db->insert('gmail_sync_receipt', ['id'=>str_repeat('1', 64), 'account'=>'reports@example.org',
                'hostname'=>self::HOST, 'message_id'=>'sent-message', 'status'=>'sent', 'sent_at'=>time()]);
        }
        $before = $this->stages->current($finding->getId());
        foreach ([StageConfirmForeignSourceCommand::class, StageReopenContactCommand::class, StageSetLanguageCommand::class] as $class) {
            $options = ['--host'=>self::HOST] + ($class === StageSetLanguageCommand::class ? self::LANGUAGE : []);
            $command = $this->command($class);
            self::assertSame(Command::FAILURE, $command->execute($options), $command->getDisplay());
            self::assertSame($code, $this->commandResult($command)['code']);
        }
        self::assertSame($before, $this->stages->current($finding->getId()));
    }

    #[TestWith(['gmail_sync_receipt'])]
    #[TestWith(['gmail_sent_timestamp'])]
    #[TestWith(['legacy_manual_sent'])]
    #[TestWith(['legacy_sent'])]
    #[TestWith(['legacy_marker'])]
    public function testAllCommandsRejectNewSentEvidenceAfterContactOverride(string $source): void
    {
        [$finding, $run] = $this->activeRun(self::FOREIGN_PAGE, self::MAILBOX);
        $this->db->insert('gmail_sync_receipt', ['id'=>str_repeat('1', 64), 'account'=>'reports@example.org',
            'hostname'=>'previous.example.org', 'message_id'=>'previous', 'status'=>'sent', 'sent_at'=>time()-60]);
        $this->db->update('disclosure_stage_run', ['state'=>'blocked', 'reason'=>'operator_contacted'], ['id'=>$run['id']]);
        $blocked = $this->stages->current($finding->getId());
        $this->stages->overrideContact($finding->getId(), DisclosureStageQueue::revision($blocked));
        $before = $this->stages->current($finding->getId());
        $route = $this->routes->state($finding);
        // The earlier receipt is withdrawn so each preview can precede the new independent evidence.
        $this->db->delete('gmail_sync_receipt', ['id'=>str_repeat('1', 64)]);

        $commands = [];
        foreach ([StageConfirmForeignSourceCommand::class, StageReopenContactCommand::class, StageSetLanguageCommand::class] as $class) {
            $command = $this->command($class);
            $parameters = $class === StageSetLanguageCommand::class ? self::LANGUAGE : [];
            $commands[] = [$command, $this->applyOptions($this->preview($command, $parameters)) + $parameters];
        }
        if (in_array($source, ['gmail_sync_receipt', 'gmail_sent_timestamp'], true)) {
            $this->db->insert('gmail_sync_receipt', ['id'=>str_repeat('2', 64), 'account'=>'reports@example.org',
                'hostname'=>strtoupper(self::HOST).'.', 'message_id'=>'sent-message', 'sent_at'=>time(),
                'status'=>$source === 'gmail_sync_receipt' ? 'sent' : 'draft']);
        } elseif ($source === 'legacy_marker') {
            $sibling = self::getContainer()->get(FindingService::class)->createFinding('https://sibling.example.org/other');
            $this->db->update('finding', ['private_notes'=>LegacySource::MARKER.'fixture]'], ['id'=>$sibling->getId()]);
        } else {
            $this->db->insert('legacy_import_entry', ['id'=>'fixture', 'source_kind'=>'case', 'source_key'=>'fixture',
                'content_hash'=>str_repeat('a', 64), 'mapping_state'=>'matched', 'details_json'=>'{}']);
            $this->db->insert('disclosure_protection', ['id'=>'fixture', 'entry_id'=>'fixture', 'exact_host'=>self::HOST,
                'kind'=>$source, 'source_ref'=>'fixture', 'source_hash'=>str_repeat('a', 64), 'observed_at'=>date(DATE_ATOM)]);
        }
        foreach ($commands as [$command, $options]) {
            self::assertSame(Command::FAILURE, $command->execute($options), $command->getDisplay());
            self::assertSame('draft_sent', $this->commandResult($command)['code']);
        }
        self::assertSame($before, $this->stages->current($finding->getId()));
        self::assertSame($route, $this->routes->state($finding));
    }

    public function testMemberSelectionConfirmsOnlyThatRouteAndReopensTheLead(): void
    {
        [$lead, $run] = $this->activeRun();
        [$member, $memberRun] = $this->activeRun(self::FOREIGN_PAGE, self::MAILBOX, 'member.example.com');
        $this->db->delete('disclosure_stage_run', ['id'=>$memberRun['id']]);
        $this->db->update('disclosure_stage_run', ['details'=>ReportRoundCatalog::json($run['details'] + [
            'members'=>[$member->getId()=>$memberRun['basis']],
        ])], ['id'=>$run['id']]);
        $options = ['--case'=>$member->getId()];
        $confirm = $this->command(StageConfirmForeignSourceCommand::class);
        self::assertSame(Command::FAILURE, $confirm->execute(['--host'=>'wrong.example.net'] + $options));
        self::assertSame('case_missing', $this->commandResult($confirm)['code']);
        $preview = $this->preview($confirm, ['--host'=>'member.example.com'] + $options);
        self::assertSame(Command::SUCCESS, $confirm->execute($this->applyOptions($preview) + $options));
        self::assertSame($run['id'], $this->commandResult($confirm)['run_id']);
        self::assertTrue($this->routes->state($member)['selected']['provenance']['foreign_own_contact_confirmed']);
        self::assertArrayNotHasKey('foreign_own_contact_confirmed', $this->routes->state($lead)['selected']['provenance']);

        $language = $this->command(StageSetLanguageCommand::class);
        self::assertSame(Command::SUCCESS, $language->execute(['--host'=>'member.example.com', '--case'=>$member->getId()] + self::LANGUAGE));
        self::assertSame($run['id'], $this->commandResult($language)['run_id']);

        $reopen = $this->command(StageReopenContactCommand::class);
        $preview = $this->preview($reopen, $options);
        self::assertSame(Command::SUCCESS, $reopen->execute($this->applyOptions($preview) + $options));
        $reopened = $this->stages->current($lead->getId());
        self::assertSame($run['id'], $this->commandResult($reopen)['run_id']);
        self::assertSame(DisclosureStageQueue::revision($reopened), $this->commandResult($reopen)['revision']);
        self::assertTrue(DisclosureStageQueue::awaitsContact($reopened));
        self::assertSame($member->getId(), $reopened['details']['operatorEdits'][1]['case']);
        self::assertSame([$member->getId()=>$memberRun['basis']], $reopened['details']['members']);
    }

    public function testApplyingAPreviewRejectsAChangedRunRevision(): void
    {
        [$finding, $run] = $this->activeRun();
        $command = $this->command(StageReopenContactCommand::class);
        $plan = $this->preview($command);
        $this->stages->change($finding->getId(), 'hold', revision: DisclosureStageQueue::revision($run));
        self::assertSame(Command::FAILURE, $command->execute($this->applyOptions($plan)));
        self::assertSame('run_changed', $this->commandResult($command)['code']);
    }

    public function testApplyingAConfirmationRejectsAChangedRouteRevision(): void
    {
        [$finding, , $attempt] = $this->activeRun(self::FOREIGN_PAGE, self::MAILBOX);
        $command = $this->command(StageConfirmForeignSourceCommand::class);
        $plan = $this->preview($command);
        $this->routes->save($finding, ['mode'=>'suggestion', 'revision'=>$plan['route_revision'], 'attempt_id'=>$attempt,
            'contact_index'=>'1', 'confirm_foreign_source'=>'1']);
        self::assertSame(Command::FAILURE, $command->execute($this->applyOptions($plan)));
        self::assertSame('run_changed', $this->commandResult($command)['code']);
    }

    public function testApplyingAConfirmationRejectsChangedEvidenceWithTheSameRoute(): void
    {
        [$finding, $run, $attempt] = $this->activeRun(self::FOREIGN_PAGE, self::MAILBOX);
        $route = $this->routes->state($finding);
        $command = $this->command(StageConfirmForeignSourceCommand::class);
        $preview = $this->preview($command);
        $this->db->executeStatement("UPDATE contact_discovery SET result=json_set(result,'$.contacts[0].quote',?) WHERE id=?",
            ['Contact: '.self::MAILBOX, $attempt]);

        $changed = $this->preview($command);
        self::assertSame($preview['route_revision'], $changed['route_revision']);
        self::assertSame($preview['address'], $changed['address']);
        self::assertNotSame($preview['revision'], $changed['revision']);
        self::assertSame(Command::FAILURE, $command->execute($this->applyOptions($preview)));
        self::assertSame('run_changed', $this->commandResult($command)['code']);
        self::assertSame($route, $this->routes->state($finding));
        self::assertSame($run, $this->stages->current($finding->getId()));
    }

    public function testYesRequiresThePreviewRevisionAndCannotConfirmANewAddress(): void
    {
        [$finding, $run, $attempt] = $this->activeRun(self::FOREIGN_PAGE, self::MAILBOX);
        $command = $this->command(StageConfirmForeignSourceCommand::class);
        $preview = $this->preview($command);
        self::assertSame(self::MAILBOX, $preview['address']);

        $other = 'another@unrelated.test';
        $this->db->executeStatement("UPDATE contact_discovery SET result=json_insert(result,'$.contacts[#]',
            json_object('channel','email','value',?)) WHERE id=?", [$other, $attempt]);
        $this->routes->save($finding, ['mode'=>'suggestion', 'revision'=>$preview['route_revision'], 'attempt_id'=>$attempt,
            'contact_index'=>'2', 'confirm_foreign_source'=>'1']);
        $route = $this->routes->state($finding);
        $this->db->executeStatement("UPDATE disclosure_stage_run SET details=json_set(details,'$.contactRevision',?) WHERE id=?",
            [$route['revision'], $run['id']]);
        $updated = $this->stages->current($finding->getId());
        self::assertSame(Command::INVALID, $command->execute(['--host'=>self::HOST, '--yes'=>true]));
        self::assertSame('invalid_input', $this->commandResult($command)['code']);
        self::assertSame(Command::FAILURE, $command->execute($this->applyOptions($preview)));
        self::assertSame('run_changed', $this->commandResult($command)['code']);
        self::assertSame($updated, $this->stages->current($finding->getId()));
        self::assertSame($route, $this->routes->state($finding));
        self::assertSame($other, $this->preview($command)['address']);
    }

    #[TestWith(['member'])]
    #[TestWith(['duplicate'])]
    #[TestWith(['merged_into'])]
    public function testReopenRejectsAVerifiedDraftOnAnyAssociatedCase(string $relationship): void
    {
        [$lead, $run] = $this->activeRun();
        $run = $this->writeText($lead, $run);
        $this->db->update('disclosure_stage_run', ['stage'=>4, 'state'=>'waiting', 'reason'=>'review_decision'], ['id'=>$run['id']]);
        [$case, $caseRun] = $this->activeRun('https://alias.example.net/contact', 'info@alias.example.net', 'alias.example.net');
        $reference = ['runId'=>$run['id'], 'findingId'=>$lead->getId()];
        if ($relationship === 'merged_into') {
            $this->db->update('disclosure_stage_run', ['state'=>'blocked', 'reason'=>'merged_into',
                'details'=>ReportRoundCatalog::json($caseRun['details'] + ['mergedInto'=>$reference])], ['id'=>$caseRun['id']]);
        } else {
            $this->db->delete('disclosure_stage_run', ['id'=>$caseRun['id']]);
            $association = $relationship === 'member'
                ? ['members'=>[$case->getId()=>$caseRun['basis']]]
                : ['duplicates'=>[$case->getId()=>$reference + ['basis'=>$caseRun['basis']]]];
            $this->db->update('disclosure_stage_run', ['details'=>ReportRoundCatalog::json($run['details'] + $association)], ['id'=>$run['id']]);
            self::assertSame($run['id'], $this->stages->current($case->getId())['id']);
        }
        $command = $this->command(StageReopenContactCommand::class);
        $preview = $this->preview($command);
        $before = $this->stages->current($lead->getId());
        $this->recordVerifiedDraft($caseRun);

        self::assertSame(Command::FAILURE, $command->execute($this->applyOptions($preview)));
        self::assertSame('draft_bound', $this->commandResult($command)['code']);
        self::assertSame($before, $this->stages->current($lead->getId()));
        self::assertSame('open', $this->roundState($run));
    }

    #[TestWith(['lead', null, 0, 'rejected'])]
    #[TestWith(['member', 'fixture-draft', 1, 'rejected'])]
    #[TestWith(['duplicate', 'fixture-draft', 0, 'rejected'])]
    #[TestWith(['linked_duplicate', 'fixture-draft', 0, 'deleted_internal'])]
    public function testRunEditsRecheckTheLiveDraftGateForEveryBundleCase(string $relationship, ?string $draft, int $safe, string $previewState): void
    {
        [$lead, $run] = $this->activeRun(self::FOREIGN_PAGE, self::MAILBOX);
        $run = $this->writeText($lead, $run);
        $this->db->update('disclosure_stage_run', ['stage'=>4, 'state'=>'waiting', 'reason'=>'review_decision'], ['id'=>$run['id']]);
        $caseRun = $run;
        if ($relationship !== 'lead') {
            [$case, $caseRun] = $this->activeRun('https://alias.example.net/contact', 'info@alias.example.net', 'alias.example.net');
            $reference = ['runId'=>$run['id'], 'findingId'=>$lead->getId()];
            if ($relationship === 'linked_duplicate') {
                $this->db->update('disclosure_stage_run', ['state'=>'blocked', 'reason'=>'duplicate_finding',
                    'details'=>ReportRoundCatalog::json($caseRun['details'] + ['duplicateOf'=>$reference])], ['id'=>$caseRun['id']]);
            } else {
                $this->db->delete('disclosure_stage_run', ['id'=>$caseRun['id']]);
                $association = $relationship === 'member'
                    ? ['members'=>[$case->getId()=>$caseRun['basis']]]
                    : ['duplicates'=>[$case->getId()=>$reference + ['basis'=>$caseRun['basis']]]];
                $this->db->update('disclosure_stage_run', ['details'=>ReportRoundCatalog::json($run['details'] + $association)], ['id'=>$run['id']]);
            }
        }
        $before = $this->stages->current($lead->getId());
        $route = $this->routes->state($lead);
        $this->recordVerifiedDraft($caseRun);
        $this->db->update('gmail_draft_attempt', ['state'=>$previewState, 'safe_to_retry'=>1,
            'draft_id'=>$previewState === 'deleted_internal' ? $draft : null], ['attempt_id'=>$caseRun['id']]);
        $round = $relationship === 'lead' ? $run['details']['round'] : null;
        self::assertTrue(ContactWorklist::openForFirstContact($this->db, $caseRun['finding_id'], $round));

        $commands = [];
        foreach ([StageReopenContactCommand::class, StageConfirmForeignSourceCommand::class, StageSetLanguageCommand::class] as $class) {
            $command = $this->command($class);
            $parameters = $class === StageSetLanguageCommand::class ? self::LANGUAGE : [];
            $commands[] = [$command, $this->applyOptions($this->preview($command, $parameters)) + $parameters];
        }
        $this->db->update('gmail_draft_attempt', ['state'=>'uncertain', 'draft_id'=>$draft, 'safe_to_retry'=>$safe],
            ['attempt_id'=>$caseRun['id']]);
        self::assertFalse(ContactWorklist::openForFirstContact($this->db, $caseRun['finding_id'], $round));

        foreach ($commands as [$command, $options]) {
            self::assertSame(Command::FAILURE, $command->execute($options), $command->getDisplay());
            self::assertSame('draft_bound', $this->commandResult($command)['code']);
        }
        self::assertSame($before, $this->stages->current($lead->getId()));
        self::assertSame($route, $this->routes->state($lead));
        self::assertSame('open', $this->roundState($run));
    }

    public function testOldMemberCannotEditABundleWhoseLeadHasMoved(): void
    {
        [$lead, $oldRun] = $this->activeRun();
        $oldRun = $this->writeText($lead, $oldRun);
        $this->db->update('disclosure_stage_run', ['stage'=>4, 'state'=>'waiting', 'reason'=>'review_decision'], ['id'=>$oldRun['id']]);
        [$member, $memberRun] = $this->activeRun('https://member.example.net/contact', 'info@member.example.net', 'member.example.net');
        [$other, $otherRun] = $this->activeRun('https://other.example.com/contact', 'info@other.example.com', 'other.example.com');
        $this->db->delete('disclosure_stage_run', ['id'=>$memberRun['id']]);
        $this->db->update('disclosure_stage_run', ['details'=>ReportRoundCatalog::json($oldRun['details'] + [
            'members'=>[$member->getId()=>$memberRun['basis']],
        ])], ['id'=>$oldRun['id']]);
        $options = ['--host'=>'member.example.net', '--case'=>$member->getId()];
        $command = $this->command(StageReopenContactCommand::class);
        $preview = $this->preview($command, $options);
        $this->db->update('disclosure_stage_run', ['details'=>ReportRoundCatalog::json($otherRun['details'] + [
            'members'=>[$lead->getId()=>$oldRun['basis']],
        ])], ['id'=>$otherRun['id']]);
        $old = $this->stages->current($member->getId());
        $current = $this->stages->current($other->getId());
        self::assertSame($oldRun['id'], $old['id']);
        self::assertSame($otherRun['id'], $this->stages->current($lead->getId())['id']);

        self::assertSame(Command::FAILURE, $command->execute($this->applyOptions($preview) + $options));
        self::assertSame('run_changed', $this->commandResult($command)['code']);
        self::assertSame(Command::FAILURE, $command->execute($options));
        self::assertSame('run_changed', $this->commandResult($command)['code']);
        self::assertSame($old, $this->stages->current($member->getId()));
        self::assertSame($current, $this->stages->current($other->getId()));
        self::assertSame('open', $this->roundState($oldRun));
    }

    private function activeRun(string $source = self::OWN_PAGE, string $mailbox = 'security@case.example.org', string $host = self::HOST,
        string $path = '/fixture?s=marker', ?string $payload = null, string $language = 'en'): array
    {
        $container = self::getContainer();
        $service = $container->get(FindingService::class);
        $finding = $service->createFinding('https://'.$host.$path, type:'unclassified', payload:$payload, expectedEvidence:'FIXTURE');
        $retest = (new RetestRun())->setFinding($finding)->setMode('browser')->setResult('still_vulnerable')
            ->setFinishedAt(new \DateTimeImmutable())->setRawResult(['proofContext'=>WorkerProofResolver::captureContext($finding),
                'dialogEvents'=>[['message'=>'FIXTURE']]]);
        $this->entityManager->persist($retest);
        $this->entityManager->flush();
        $service->assess($finding, 'confirmed');
        self::assertSame('eligible', $container->get(ReportProjectionService::class)->refresh($finding)['gate']);
        $run = $this->stages->enqueue($finding, 4, ['gmail_mode'=>'batch', 'language'=>$language]);
        $attempt = (string)Uuid::v7();
        $this->db->insert('contact_discovery', ['id'=>$attempt, 'finding_id'=>$finding->getId(), 'provider'=>'security_txt',
            'fetched_at'=>date('Y-m-d H:i:s'), 'result'=>ReportRoundCatalog::json(['status'=>'found', 'source'=>$source,
                'languages'=>[$language], 'contacts'=>[
                    ['channel'=>'email', 'value'=>$mailbox], ['channel'=>'web', 'value'=>'https://'.$host.'/contact'],
                ]])]);
        $this->routes->save($finding, ['mode'=>'suggestion', 'revision'=>'none', 'attempt_id'=>$attempt,
            'contact_index'=>'0', 'confirm_foreign_source'=>'1']);
        $revision = $this->routes->state($finding)['revision'];
        $details = $run['details'] + ['research'=>['security_txt'=>$attempt], 'contactRevision'=>$revision, 'output'=>'email'];
        $this->db->update('disclosure_stage_run', ['stage'=>3, 'details'=>ReportRoundCatalog::json($details)], ['id'=>$run['id']]);
        return [$finding, $this->stages->current($finding->getId()), $attempt];
    }

    private function writeText(Finding $finding, array $previous): array
    {
        $this->stages->once();
        $run = $this->stages->current($finding->getId());
        self::assertArrayHasKey('writer', $run['details'], ReportRoundCatalog::json($run));
        self::assertSame($previous['id'], $run['id']);
        self::assertSame('done', self::getContainer()->get(ReportRoundWorker::class)->once()['state']);
        return $run;
    }

    private function roundState(array $run): string
    {
        return $this->db->fetchOne('SELECT state FROM ai_text_round WHERE id=?', [$run['details']['round']]);
    }

    private function recordVerifiedDraft(array $run): void
    {
        $this->db->insert('gmail_draft_attempt', ['attempt_id'=>$run['id'], 'finding_id'=>$run['finding_id'],
            'case_key'=>'fixture', 'account'=>'reports@example.org', 'fingerprint'=>str_repeat('a', 64), 'language'=>'en',
            'content_sha256'=>str_repeat('b', 64), 'recipient'=>self::MAILBOX, 'subject'=>'fixture', 'state'=>'verified',
            'draft_id'=>'fixture-draft', 'message_id'=>'fixture-message', 'created_at'=>date(DATE_ATOM), 'updated_at'=>date(DATE_ATOM)]);
    }

    private function command(string $class): CommandTester
    {
        return new CommandTester(self::getContainer()->get($class));
    }

    private function chooseForeignSource(Finding $finding, array $run, string $attempt): array
    {
        // Exercise the same route and evidence at the earlier checkpoint, then restore the confirmation fixture.
        $this->db->beginTransaction();
        try {
            $this->db->update('disclosure_stage_run', ['stage'=>2, 'state'=>'waiting', 'reason'=>'contact_decision'], ['id'=>$run['id']]);
            $current = $this->stages->current($finding->getId());
            $choose = $this->command(StageChooseContactCommand::class);
            $choose->execute(['--host'=>self::HOST, '--attempt'=>$attempt, '--index'=>'0', '--yes'=>true,
                '--confirm-foreign-source'=>true, '--revision'=>DisclosureStageQueue::revision($current).':'.$this->routes->state($finding)['revision']]);
            return $this->commandResult($choose);
        } finally {
            $this->db->rollBack();
        }
    }

    private function commandResult(CommandTester $command): array
    {
        return json_decode($command->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
    }

    private function preview(CommandTester $command, array $options = []): array
    {
        self::assertSame(Command::SUCCESS, $command->execute($options + ['--host'=>self::HOST, '--dry-run'=>true]), $command->getDisplay());
        return $this->commandResult($command);
    }

    private function applyOptions(array $preview): array
    {
        return ['--host'=>$preview['host'], '--revision'=>$preview['revision'], '--yes'=>true];
    }

    private function auditOptions(array $snapshot): array
    {
        return [
            '--host'=>self::HOST, '--run-id'=>$snapshot['run_id'], '--revision'=>$snapshot['revision'],
            '--content-sha256'=>$snapshot['content_sha256'], '--route-evidence-sha256'=>$snapshot['route_evidence_sha256'],
            '--audit-version'=>'1', '--verdict'=>'ok',
        ];
    }
}
