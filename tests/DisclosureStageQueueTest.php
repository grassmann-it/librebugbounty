<?php

declare(strict_types=1);

namespace App\Tests;

use PHPUnit\Framework\Attributes\TestWith;
use App\Command\{
    DisclosureBundleMailboxesCommand, DisclosureLintCommand, DisclosureRetryCommand, DisclosureReviewProbeCommand,
    StageAuditDecisionCommand, StageGmailApproveExactCommand, StageGmailAuditSnapshotCommand, StageGmailDeleteCommand, StageGmailReplaceCommand,
    StageRestoreContactDecisionCommand,
};
use App\Cribrum\{CribrumClassifier, ObservationInput};
use App\Entity\{Finding, HttpObservation, RetestRun};
use App\Pipeline\Legacy\LegacySource;
use App\Pipeline\Operator\{ClaimLease, OperatorClaims, OperatorDirectory, OperatorTime};
use App\Tests\Pipeline\A3\OperatorFixture;
use App\Repository\FindingRepository;
use App\Service\EmailLint\EmailBlockLint;
use App\Service\{
    AiConnectionStore, AnthropicWebContactProvider, CaseEmailQueue, ContactBoardBatch, ContactDiscoveryProviderInterface, ContactDiscoveryService,
    ContactLookupRecovery, ContactOrigin, ContactResearchClaim, ContactResearchError, ContactResearchQueue, ContactSelection,
    ContactRouteService, ContactWorklist, ContactWorkflowRules, CribrumClaimService, CribrumObservationStore, CribrumReviewSelectionService, DisclosureBudget, DisclosurePilot, DisclosureStageGuard, DisclosureStageQueue,
    EmailPreparationService, EmailWritingProfileService, FindingAnalysisObservation, FindingAnalysisStore, FindingAnalysisSuggestion,
    DisclosureGrouping, DisclosureRecordService, FindingService, FindingWorkPolicy, GmailDraftGatewayInterface,
    GmailDraftService, GmailDraftTracking, GmailFollowUpService, GmailReceiptSync, HunterContactProvider, ModelRouteOverview, OpenAiWebContactProvider, PublishedContactPage, ReportProjectionService,
    ReportRoundAdapter, ReportRoundCatalog, ReportRoundService, ReportRoundWorker, ReportWritingStyle, SecurityTxtProvider, SettingsService,
    UiTranslator, UnixSocketGmailDraftGateway, WorkerFailure, WorkerProofResolver, WorkflowCostLedger
};
use App\Dto\ContactDiscoveryResult;
use Doctrine\DBAL\{Connection, DriverManager};
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Component\Console\{Application, Tester\CommandTester};
use Symfony\Component\Uid\Uuid;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\{Request, RequestStack, Session\Session, Session\Storage\MockArraySessionStorage};
use Symfony\Component\Process\Process;

final class DisclosureStageQueueTest extends DatabaseTestCase
{
    private Connection $db;
    private DisclosureStageQueue $queue;
    private ContactDiscoveryService $discovery;
    private ContactResearchQueue $research;
    private MockHttpClient $cribrumHttp;
    private MockHttpClient $webContactHttp;
    private MockHttpClient $contactChoiceHttp;
    private MockHttpClient $publishedPageHttp;
    private int $gmailCalls = 0;
    private array $gmailReplacements = [];
    private array $gmailDeletions = [];
    private array $gmailSyncReceipts = [];
    private GmailDraftGatewayInterface $gmailGateway;
    private ?\Closure $beforeGmailReservation = null;
    private ?string $gmailReplaceError = null;
    private ?bool $gmailReplacementPending = null;
    private ?string $gmailDeleteError = null;
    private ?string $gmailReadbackCode = null;
    private ?\Closure $replacementReadback = null;
    private ?\Closure $duringGmailReplacement = null;
    private ?\Closure $duringGmailDeletion = null;
    private ?\Closure $replacementBackoff = null;
    private int $researchCalls = 0;
    private array $contacts = [];
    private ?ContactDiscoveryResult $securityOutcome = null;
    private ?\Closure $duringSecurityResearch = null;
    private array $cribrumSuspicions = [];

    protected function usesGermanCopy(): bool
    {
        return false;
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->db = $this->entityManager->getConnection();
        $this->dropClaims();
        $this->db->executeStatement('DROP TABLE disclosure_stage_run');
        foreach (['20261022000000','20261124000000','20261124030000','20261124040000','20261124060000',
            '20261124070000','20261124080000','20261126020000','20261126030000','20261126160000','20261126160200','20261127120000'] as $version) {
            $this->migrate($version);
        }
        $container = self::getContainer();
        $container->set(UiTranslator::class, new UiTranslator(null, $container->get(RequestStack::class)));
        $this->publishedPageHttp = new MockHttpClient();
        $container->set(PublishedContactPage::class, new PublishedContactPage($this->publishedPageHttp));
        $provider = $this->createStub(ContactDiscoveryProviderInterface::class);
        $provider->method('id')->willReturn('security_txt');
        $provider->method('discover')->willReturnCallback(function (string $host): ContactDiscoveryResult {
            ++$this->researchCalls;
            $hook = $this->duringSecurityResearch;
            $this->duringSecurityResearch = null;
            $hook?->__invoke();
            return $this->securityOutcome ?? new ContactDiscoveryResult($this->contacts ? 'found' : 'not_found',
                'https://'.$host.'/.well-known/security.txt', $this->contacts);
        });
        $this->webContactHttp = new MockHttpClient();
        $web = new OpenAiWebContactProvider(new MockHttpClient(), new PublishedContactPage(new MockHttpClient()),
            $container->get(AiConnectionStore::class), failures:new WorkerFailure(new NullLogger()), db:$this->db,
            anthropic:new AnthropicWebContactProvider($this->webContactHttp));
        $budgets = $container->get(DisclosureBudget::class);
        $this->discovery = $discovery = new ContactDiscoveryService($this->db, $container->get(FindingWorkPolicy::class), [$provider, $web], budgets:$budgets);
        $findings = $container->get(FindingRepository::class);
        $this->research = new ContactResearchQueue($this->db, $findings, $discovery);
        $board = new ContactBoardBatch($this->db, $findings, $this->research, $container->get(ReportRoundService::class), $web);
        $this->gmailGateway = $gateway = $this->createMock(GmailDraftGatewayInterface::class);
        $gateway->method('configured')->willReturnCallback(function (): bool {
            if ($this->beforeGmailReservation !== null && !$this->db->isTransactionActive()) {
                $hook = $this->beforeGmailReservation;
                $this->beforeGmailReservation = null;
                $hook();
            }
            return true;
        });
        $gateway->method('submit')->willReturnCallback(function (array $request): array {
            self::assertFalse($this->db->isTransactionActive());
            ++$this->gmailCalls;
            return ['state'=>'verified','ok'=>true,'draft_id'=>'draft-'.$this->gmailCalls,'message_id'=>'message-'.$this->gmailCalls] + $request;
        });
        $gateway->method('reconcile')->willReturnCallback(fn (array $request): array => $this->replacementReadback === null
            ? ['state'=>'verification_failed','ok'=>false,'error_code'=>$this->gmailReadbackCode] + $request
            : ($this->replacementReadback)($request));
        $gateway->method('replace')->willReturnCallback(function (array $request): array {
            self::assertFalse($this->db->isTransactionActive());
            $this->gmailReplacements[] = $request;
            if ($this->duringGmailReplacement !== null) ($this->duringGmailReplacement)();
            if ($this->gmailReplaceError !== null) {
                $state = in_array($this->gmailReplaceError, ['busy','gmail_rate_limited'], true) ? 'busy' : 'rejected';
                return ['ok'=>false,'state'=>$state,'error_code'=>$this->gmailReplaceError,'retry_after'=>45]
                    + ($this->gmailReplacementPending === null ? [] : ['replacement_pending'=>$this->gmailReplacementPending]);
            }
            $attempt = $this->db->fetchOne('SELECT attempt_id FROM gmail_draft_attempt WHERE draft_id=?', [$request['draft_id']]);
            return ['ok'=>true,'state'=>'verified','attempt_id'=>$attempt,'account'=>$request['account'],
                'draft_id'=>$request['draft_id'],
                'message_id'=>'replacement-message','content_sha256'=>hash('sha256',
                    implode("\0", [$request['account'],$request['recipient'],$request['subject'],$request['body']]))];
        });
        $gateway->method('delete')->willReturnCallback(function (array $request): array {
            self::assertFalse($this->db->isTransactionActive());
            $this->gmailDeletions[] = $request;
            if ($this->duringGmailDeletion !== null) ($this->duringGmailDeletion)();
            if ($this->gmailDeleteError !== null) {
                return ['ok'=>false,'state'=>'rejected','error_code'=>$this->gmailDeleteError,'retry_after'=>45,
                    'safe_to_retry'=>$this->gmailDeleteError === 'gmail_rate_limited'];
            }
            return ['ok'=>true,'state'=>'deleted_internal','message_id'=>'message-1','deleted_at'=>time()] + $request;
        });
        $gateway->method('sync')->willReturnCallback(fn (array $request): array => [
            'ok'=>true,'state'=>'synced','account'=>$request['account'],'receipts'=>$this->gmailSyncReceipts,
            'checked'=>count($this->gmailSyncReceipts),'messages_checked'=>0,'errors'=>0,'next_offset'=>null,
        ]);

        $this->cribrumHttp = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            self::assertFalse($this->db->isTransactionActive());
            self::assertSame(0, (int)$this->db->fetchOne('SELECT COUNT(*) FROM ai_text_job'));
            self::assertNotFalse($this->db->fetchOne('SELECT budget_id FROM disclosure_spend WHERE finding_analysis=1 AND charged IS NULL'));
            // Machine-confirmed pilot SQL uses the strict body recheck; manual SQL claims use the evidence requirement.
            if ($this->cribrumSuspicions && !str_contains($options['body'], 'Check whether the recorded response contains evidence of a SQL error')) {
                self::assertStringContainsString('Independently recheck the existing SQL finding', $options['body']);
                self::assertStringContainsString('SQLSTATE', $options['body']);
            }
            $content = ReportRoundCatalog::json(['feature'=>'Product search','parameters'=>['s'],'additionalSuspicions'=>$this->cribrumSuspicions]);
            return new MockResponse(ReportRoundCatalog::json([
                'model'=>'fixture-analysis', 'choices'=>[['finish_reason'=>'stop',
                    'message'=>['role'=>'assistant','content'=>$content]]],
                'usage'=>['prompt_tokens'=>100, 'completion_tokens'=>25],
            ]));
        });
        $cribrum = new FindingAnalysisSuggestion($this->db, new ReportRoundCatalog(APP_TEST_ROOT.'/cribrum-stage-registry.json'),
            new ReportRoundAdapter($this->cribrumHttp), $container->get(DisclosureBudget::class),
            $container->get(FindingAnalysisObservation::class), $container->get(FindingAnalysisStore::class));

        $guard = new DisclosureStageGuard($this->db, $container->get(OperatorDirectory::class));
        $this->contactChoiceHttp = new MockHttpClient(static fn () => throw new \LogicException('Unexpected contact selection HTTP request.'));
        $contactSelection = new ContactSelection($this->db, $guard, new ReportRoundCatalog(APP_TEST_ROOT.'/cribrum-stage-registry.json'),
            new ReportRoundAdapter($this->contactChoiceHttp), $budgets);
        $this->queue = new DisclosureStageQueue($this->db, $findings, $container->get(ContactWorklist::class),
            $this->research, $container->get(ContactRouteService::class), $board,
            $container->get(HunterContactProvider::class), $container->get(ReportRoundService::class), $container->get(CaseEmailQueue::class),
            $container->get(ModelRouteOverview::class), $container->get(EmailWritingProfileService::class),
            fn () => new GmailDraftService($this->db, $container->get(EmailPreparationService::class), $this->gmailGateway,
                'reports@example.org', $container->get(CaseEmailQueue::class), $this->draftTracking()),
            $guard, $container->get(SettingsService::class), new ContactLookupRecovery($this->db), $contactSelection,
            $container->get(\App\Service\DisclosureGrouping::class),
            budgets:$budgets, cribrum:$cribrum, writingStyles:$container->get(ReportWritingStyle::class),
            replacementBusyRetry: new \App\Service\SqliteBusyRetry([0], function (): void {
                if ($this->replacementBackoff !== null) ($this->replacementBackoff)();
            }));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testStageCliAddsVerifiedFindingAtBothCheckpoints(bool $filed): void
    {
        $host = 'late-member.example.org';
        $lead = $filed ? $this->findingWithGmailDraft($host) : $this->finding($host);
        if (!$filed) $this->queue->enqueue($lead, 4);
        $member = $this->finding($host, path: '/other?detail=fixture');
        $command = new CommandTester(new \App\Command\StageAddFindingCommand($this->queue));
        $args = ['--host'=>$host, '--case'=>$lead->getId(), '--finding'=>$member->getId()];
        self::assertSame(0, $command->execute($args), $command->getDisplay());
        $preview = json_decode($command->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($filed ? 'replace_draft' : 'member', $preview['action']);
        self::assertNull($this->queue->current($member->getId()));
        self::assertSame(1, $command->execute($args + ['--yes'=>true, '--revision'=>'invalid']));
        self::assertSame(0, $command->execute($args + ['--yes'=>true, '--revision'=>$preview['revision']]), $command->getDisplay());
        $run = $this->state($lead, $filed ? 3 : 1, 'running');
        self::assertArrayHasKey($member->getId(), $run['details']['members']);
        self::assertSame('add_finding', end($run['history'])['operation']);
        self::assertSame($run['id'], $this->queue->current($member->getId())['id']);
        if ($filed) self::assertSame('draft-1', $run['details']['replaceOf']['draftId']);
        self::assertSame([], $this->gmailReplacements);

        if ($filed) {
            $this->reviewReplacement($lead, true);
            $this->gmailReplaceError = 'update_unsupported';
            $replace = new CommandTester(new StageGmailReplaceCommand($this->queue));
            self::assertSame(1, $replace->execute(['--host'=>[$host], '--yes'=>true]), $replace->getDisplay());
            self::assertStringContainsString('update_unsupported', $replace->getDisplay());
            self::assertCount(1, $this->gmailReplacements);
            self::assertTrue($this->gmailReplacements[0]['in_place_only']);
            self::assertSame([], $this->gmailDeletions);
            $waiting = $this->state($lead, 4, 'waiting', 'replace_ready');
            self::assertArrayNotHasKey('replaceRequest', $waiting['details']);
            self::assertSame('draft-1', $this->db->fetchOne('SELECT draft_id FROM gmail_draft_attempt WHERE attempt_id=?', [$run['id']]));

            $this->gmailReplaceError = null;
            self::assertSame(0, $replace->execute(['--host'=>[$host], '--yes'=>true]), $replace->getDisplay());
            $done = $this->state($lead, 5, 'done');
            self::assertSame('draft-1', $done['details']['gmailReceipt']['draftId']);
        }
    }

    public function testStageCliPilotScopesOtherTlds(): void
    {
        $es = $this->finding('stage-pilot.example.es');
        $this->finding('stage-pilot.example.pt');
        $this->finding('stage-pilot.example.de');
        $pilot = self::getContainer()->get(DisclosurePilot::class);
        $command = new CommandTester(new \App\Command\DisclosurePilotCommand($pilot, new UiTranslator('en')));
        $args = ['--tld'=>'.ES', '--sql-min'=>'0'];
        self::assertSame(0, $command->execute($args), $command->getDisplay());
        self::assertStringContainsString('stage-pilot.example.es', $command->getDisplay());
        self::assertStringNotContainsString('stage-pilot.example.pt', $command->getDisplay());
        self::assertStringNotContainsString('stage-pilot.example.de', $command->getDisplay());
        self::assertNull($this->queue->current($es->getId()));
        self::assertSame(0, $command->execute($args + ['--yes'=>true]), $command->getDisplay());
        $this->state($es, 1, 'waiting', 'pilot_ready');
    }

    #[TestWith(['cribrum_failed'])]
    #[TestWith(['step_unavailable'])]
    public function testStageCliRetriesOnlySettledInterruptions(string $reason): void
    {
        $host = 'retry-interrupted.example.org';
        $finding = $this->finding($host);
        $queued = $this->queue->enqueue($finding, 4);
        $this->db->update('disclosure_stage_run', ['stage'=>3, 'state'=>'blocked', 'reason'=>$reason], ['id'=>$queued['id']]);
        $run = $this->state($finding, 3, 'blocked', $reason);
        $command = new CommandTester(new DisclosureRetryCommand($this->queue, new UiTranslator('en')));
        $args = ['--reason'=>$reason, '--host'=>[$host]];
        self::assertSame(0, $command->execute($args), $command->getDisplay());
        self::assertSame($run, $this->queue->current($finding->getId()));
        self::assertSame(0, $command->execute($args + ['--yes'=>true]), $command->getDisplay());
        $after = $this->state($finding, 3, 'running');
        self::assertSame($reason, end($after['history'])['retryReason']);
    }

    public function testResearchBlockedBySavedRouteRecordsStepUnavailableDiagnostics(): void
    {
        $host = 'legacy-research-route.example.org';
        $finding = $this->finding($host);
        $source = 'https://'.$host.'/imprint';
        $mailbox = 'security@'.$host;
        $this->researchContact($finding, 'ai_web', $source, [
            ['channel'=>'email', 'value'=>$mailbox, 'ai_web'=>['source'=>$source, 'quote'=>'Email: '.$mailbox]],
        ]);
        $routes = self::getContainer()->get(ContactRouteService::class);
        $routes->save($finding, ['mode'=>'suggestion', 'revision'=>'none', 'contact_index'=>'0',
            'attempt_id'=>$this->db->fetchOne('SELECT id FROM contact_discovery WHERE finding_id=?', [$finding->getId()])]);
        // Older automatically selected routes can lack mailbox proof without losing their case binding.
        $this->db->executeStatement("UPDATE contact_discovery SET result=json_remove(result, '$.contacts[0].ai_web.quote')");
        $this->db->executeStatement("UPDATE finding_contact_route SET provenance=json_remove(provenance, '$.manual_confirmation')");
        $this->queue->enqueue($finding, 4);
        $this->queue->once();
        $run = $this->state($finding, 1, 'blocked', 'step_unavailable');
        $diagnostic = $run['details']['stepUnavailable'];
        self::assertSame('DomainException', $diagnostic['class']);
        self::assertSame('Dieser Fall ist für die Kontaktrecherche nicht verfügbar.', $diagnostic['message']);
        self::assertIsInt($diagnostic['at']);
    }

    #[TestWith([false], 'apply')]
    #[TestWith([true], 'dry run')]
    public function testRestoreContactDecisionMovesOnlyTheNamedRun(bool $dryRun): void
    {
        [$finding, $run, $route, $member] = $this->blockedContactRestoreRun(4);
        $otherFinding = $this->finding('other-restore-contact.example.net');
        $otherRun = $this->queue->enqueue($otherFinding, 4);
        self::assertNotSame($run['id'], $otherRun['id']);
        $this->db->update('disclosure_stage_run', ['state'=>'blocked', 'reason'=>'step_unavailable'], ['id'=>$otherRun['id']]);
        $otherBefore = $this->queue->current($otherFinding->getId());
        $before = $this->db->fetchAssociative('SELECT * FROM disclosure_stage_run WHERE id=?', [$run['id']]);
        $command = new CommandTester(new StageRestoreContactDecisionCommand($this->queue));

        self::assertSame(0, $command->execute(['--run'=>$run['id'], '--dry-run'=>$dryRun]), $command->getDisplay());
        self::assertSame($otherBefore, $this->queue->current($otherFinding->getId()));
        self::assertSame($route, self::getContainer()->get(ContactRouteService::class)->state($finding));
        if ($dryRun) {
            self::assertStringContainsString('would move', $command->getDisplay());
            self::assertSame($before, $this->db->fetchAssociative('SELECT * FROM disclosure_stage_run WHERE id=?', [$run['id']]));
            return;
        }

        $after = $this->state($finding, 2, 'waiting', 'contact_decision');
        self::assertSame($run['id'], $after['id']);
        self::assertSame($run['target'], $after['target']);
        self::assertSame($run['details']['budgetId'], $after['details']['budgetId']);
        self::assertArrayHasKey($member->getId(), $after['details']['members']);
        self::assertCount(count($run['history']) + 1, $after['history']);
        $history = end($after['history']);
        self::assertSame(['contact_decision', 'restore_contact_decision', 'step_unavailable'],
            [$history['reason'], $history['operation'], $history['previousReason']]);
        self::assertSame([null, 'route_unchanged'], $this->queue->contactAdvance($after));
        self::assertNull($this->queue->once());
        self::assertSame($after, $this->queue->current($finding->getId()));
        self::assertSame(0, (int)$this->db->fetchOne('SELECT COUNT(*) FROM contact_research_job'));
    }

    #[TestWith(['target', 'The target stage must be at least 2.'])]
    #[TestWith(['worklist', 'is no longer in the contact worklist.'], 'removed lead')]
    #[TestWith(['member', 'is no longer in the contact worklist.'], 'removed member')]
    #[TestWith(['stale', 'The selected contact source expired.'], 'stale route')]
    #[TestWith(['expired', 'The selected contact source expired.'], 'expired route')]
    #[TestWith(['unselected', 'Choose a reporting contact or submission form in the case first.'])]
    #[TestWith(['state', 'The run is waiting/step_unavailable.'])]
    #[TestWith(['reason', 'The run is blocked/stale.'])]
    #[TestWith(['unknown', 'No disclosure stage run has that ID.'])]
    public function testRestoreContactDecisionRefusesIneligibleRuns(string $scenario, string $message): void
    {
        [$finding, $run, , $member] = $this->blockedContactRestoreRun($scenario === 'target' ? 1 : 2);
        $container = self::getContainer();
        $worklist = $container->get(ContactWorklist::class);
        $case = ['finding_id'=>$finding->getId()];
        $id = ['id'=>$run['id']];
        match ($scenario) {
            'worklist' => $worklist->remove($finding->getId()),
            'member' => $worklist->remove($member->getId()),
            'stale' => $this->db->executeStatement(
                "UPDATE finding_contact_route SET provenance=json_set(provenance, '$.case_binding', 'stale') WHERE finding_id=?",
                [$finding->getId()],
            ),
            'expired' => $this->db->executeStatement(
                "UPDATE finding_contact_route SET provenance=json_set(provenance, '$.expires', ?) WHERE finding_id=?",
                [gmdate(DATE_ATOM, time() - 3600), $finding->getId()],
            ),
            'unselected' => $this->db->delete('finding_contact_route', $case),
            'state' => $this->db->update('disclosure_stage_run', ['state'=>'waiting'], $id),
            'reason' => $this->db->update('disclosure_stage_run', ['reason'=>'stale'], $id),
            default => null,
        };
        if ($scenario === 'expired') {
            self::assertTrue($container->get(ContactRouteService::class)->state($finding)['selected']['provenance']['source_current']);
        }
        if ($scenario === 'member') {
            self::assertTrue($worklist->contains($finding->getId()));
            $message = sprintf('Finding %s %s', $member->getId(), $message);
        }
        $before = $this->db->fetchAssociative('SELECT * FROM disclosure_stage_run WHERE id=?', [$run['id']]);
        $command = new CommandTester(new StageRestoreContactDecisionCommand($this->queue));
        self::assertSame(1, $command->execute(['--run'=>$scenario === 'unknown' ? $finding->getId() : $run['id']]));
        self::assertStringContainsString($message, $command->getDisplay());
        self::assertSame($before, $this->db->fetchAssociative('SELECT * FROM disclosure_stage_run WHERE id=?', [$run['id']]));
    }

    public function testRestoreContactDecisionRefusesStaleInheritedManualRoute(): void
    {
        [$finding, $run, , $member] = $this->blockedContactRestoreRun(4);
        $routes = self::getContainer()->get(ContactRouteService::class);
        $manual = ['mode'=>'manual', 'revision'=>'none', 'channel'=>'email', 'destination'=>'security@restore-contact.example.org'];
        $routes->save($member, $manual);
        $source = $routes->state($member)['selected'];
        $this->db->delete('finding_contact_route', ['finding_id'=>$finding->getId()]);
        $routes->inheritBundleContact($member, $finding, $source);
        $routes->save($member, ['revision'=>$source['revision']] + $manual);

        $selected = $routes->state($finding);
        self::assertFalse($selected['selected']['provenance']['source_current']);
        self::assertSame($selected, ContactRouteService::requireCurrentSelection($selected));
        $before = $this->queue->current($finding->getId());
        $command = new CommandTester(new StageRestoreContactDecisionCommand($this->queue));
        self::assertSame(1, $command->execute(['--run'=>$run['id']]));
        self::assertStringContainsString('The selected route is no longer current.', $command->getDisplay());
        self::assertSame($before, $this->queue->current($finding->getId()));
    }

    private function blockedContactRestoreRun(int $target): array
    {
        $host = 'restore-contact.example.org';
        $finding = $this->finding($host);
        $container = self::getContainer();
        $budget = $container->get(DisclosureBudget::class)->create(100000);
        $run = $this->queue->enqueue($finding, $target, budget: $budget);
        $member = $this->finding('member.restore-contact.example.org');
        self::assertTrue($container->get(ContactWorklist::class)->add($member->getId()));
        $source = 'https://'.$host.'/.well-known/security.txt';
        $this->researchContact($finding, 'security_txt', $source, [['channel'=>'email', 'value'=>'security@'.$host]]);
        $routes = $container->get(ContactRouteService::class);
        $routes->save($finding, ['mode'=>'suggestion', 'revision'=>'none', 'contact_index'=>'0',
            'attempt_id'=>$this->db->fetchOne('SELECT id FROM contact_discovery WHERE finding_id=?', [$finding->getId()])]);
        $route = $routes->state($finding);
        self::assertTrue($route['selected']['provenance']['source_current']);
        $details = $run['details'] + ['contactChoice'=>['dnsRetryAt'=>time() - 1],
            'members'=>[$member->getId()=>$this->queue->basis($member)['hash']]];
        $this->db->update('disclosure_stage_run', ['state'=>'blocked', 'reason'=>'step_unavailable',
            'details'=>ReportRoundCatalog::json($details)], ['id'=>$run['id']]);
        return [$finding, $run, $route, $member];
    }

    public function testStageCliResumesRetargetedResearch(): void
    {
        $host = 'resume-research.example.org';
        $finding = $this->finding($host);
        $queued = $this->queue->enqueue($finding, 1);
        $this->db->update('disclosure_stage_run', ['state'=>'done', 'target'=>4], ['id'=>$queued['id']]);
        $container = self::getContainer();
        $command = new CommandTester(new \App\Command\StageResumeCommand($this->queue,
            $container->get(ContactWorkflowRules::class), new UiTranslator('en')));
        $options = ['--host'=>[$host], '--stage'=>'1', '--state'=>'done'];
        self::assertSame(0, $command->execute($options), $command->getDisplay());
        $this->state($finding, 1, 'done');
        self::assertSame(0, $command->execute($options + ['--yes'=>true]), $command->getDisplay());
        self::assertSame(4, $this->state($finding, 2, 'running')['target']);
    }

    public function testStageCliSqlSuspicionUsesFixedWordingOutsideWriterFields(): void
    {
        $choice = ['instruction'=>'Use editorial prose.', 'program'=>'fixture', 'model'=>'fixture', 'generation'=>'fixture', 'roleModel'=>'fixture'];
        $selection = [['label'=>'SQL injection', 'certainty'=>'suspected']];
        $prompt = ReportRoundService::manualPrompt(['selected_findings'=>$selection], $choice);
        self::assertStringContainsString(ReportRoundAdapter::SQL_SUSPICION_SCOPE, $prompt['instruction']);
        $draft = ['subject'=>'Security report', 'opening'=>'The issue affects the reported parameter.', 'closing'=>'Thank you.'];
        self::assertSame($draft, ReportRoundAdapter::validate('writer', $draft));
        try {
            ReportRoundAdapter::validate('writer', ['opening'=>'I found no evidence of exploitable SQL injection.'] + $draft);
            self::fail('The writer must leave the certainty statement to the fixed text.');
        } catch (\App\Service\EmailPreparationException $error) {
            self::assertSame('forbidden_prose', $error->outputReason);
        }
    }

    public function testStageCliReplacesACompletedDraftWithLegacyStageMetadata(): void
    {
        $host = 'legacy-replace.example.org';
        $finding = $this->findingWithGmailDraft($host);
        $run = $this->state($finding, 5, 'done');
        $details = $run['details'];
        unset($details['gmailDispatch'], $details['round'], $details['writer']);
        $this->db->update('disclosure_stage_run', ['details'=>ReportRoundCatalog::json($details)], ['id'=>$run['id']]);
        $command = new CommandTester(new DisclosureRetryCommand($this->queue, new UiTranslator('en')));
        $args = ['--reason'=>'replace_draft', '--host'=>[$host]];
        self::assertSame(0, $command->execute($args), $command->getDisplay());
        self::assertStringContainsString($host, $command->getDisplay());
        $this->state($finding, 5, 'done');
        self::assertSame(0, $command->execute($args + ['--yes'=>true]), $command->getDisplay());
        $after = $this->state($finding, 3, 'running');
        self::assertSame($run['details']['writer'], $after['details']['redraftOf']);
        self::assertSame('draft-1', $after['details']['replaceOf']['draftId']);
        self::assertSame([], $this->gmailReplacements);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    #[TestWith([true, true])]
    #[TestWith([true, false, 'edited'])]
    #[TestWith([true, true, 'sent'])]
    public function testStageCliReconcilesOnlyTheAuditedReplacement(bool $matches, bool $throughReplace = false, ?string $backoffChange = null): void
    {
        $host = 'reconcile-replacement.example.org';
        $finding = $this->findingWithGmailDraft($host);
        $preview = $this->queue->pilotRetryPreview('replace_draft', $host);
        self::assertSame(1, $this->queue->retryPilot('replace_draft', $preview, $host));
        $run = $this->reviewReplacement($finding, true);
        $draft = $this->queue->reviewedEmail($run, $finding);
        $hash = GmailDraftService::contentHash('reports@example.org', $draft['recipient'], $draft['subject'], $draft['body']);
        $view = self::getContainer()->get(\App\Service\DisclosureStageOverview::class)->page('review', '', '', 'replacement_pending', 1);
        self::assertSame([$run['id']], array_column($view['rows'], 'id'));
        $command = new CommandTester(new \App\Command\StageGmailReconcileCommand($this->queue));
        $args = ['--host'=>$host, '--run-id'=>$run['id']];
        if (!$throughReplace) {
            $details = $run['details'] + ['replaceCompleted'=>['reviewHash'=>$run['details']['reviewHash'], 'contentSha256'=>$hash]];
            $this->db->update('disclosure_stage_run', ['details'=>ReportRoundCatalog::json($details)], ['id'=>$run['id']]);
            self::assertSame(0, $command->execute($args), $command->getDisplay());
        }
        $reads = $backoffs = 0;
        $this->replacementReadback = function (array $request) use (&$reads, &$backoffs, $hash, $matches, $throughReplace, $backoffChange): array {
            self::assertFalse($this->db->isTransactionActive());
            ++$reads;
            self::assertSame('draft-1', $request['replacement_draft_id']);
            self::assertSame('message-1', $request['expected_message_id']);
            self::assertSame($hash, $request['content_sha256']);
            if (!$matches || ($backoffs > 0 && $backoffChange === 'sent')) {
                return ['ok'=>false, 'state'=>'verification_failed', 'error_code'=>$matches ? 'already_sent' : 'gmail_changed_by_user'];
            }
            return ['ok'=>true, 'state'=>'verified', 'draft_id'=>'draft-1',
                'message_id'=>$backoffs > 0 && $backoffChange === 'edited' ? 'later-message' : 'replacement-message'] + $request;
        };
        if ($matches) {
            $this->db->executeStatement("CREATE TEMP TRIGGER test_replacement_busy BEFORE UPDATE ON gmail_draft_attempt
                WHEN NEW.message_id='replacement-message' BEGIN SELECT RAISE(ABORT, 'SQLITE_BUSY'); END");
            $this->replacementBackoff = function () use (&$backoffs): void {
                ++$backoffs;
                $this->db->executeStatement('DROP TRIGGER test_replacement_busy');
            };
        }
        $success = $matches && $backoffChange === null;
        $apply = $throughReplace ? new CommandTester(new StageGmailReplaceCommand($this->queue)) : $command;
        $options = $throughReplace ? ['--host'=>[$host]] : $args;
        self::assertSame($success ? 0 : 1, $apply->execute($options + ['--yes'=>true]), $apply->getDisplay());
        if (!$success) self::assertStringContainsString('gmail_changed_by_user', $apply->getDisplay());
        $expectedReads = (int)!$throughReplace + (int)$matches;
        self::assertSame($expectedReads, $reads);
        self::assertSame((int)$matches, $backoffs);
        $after = $this->state($finding, $success ? 5 : 4, $success ? 'done' : 'waiting', $success ? null : 'gmail_changed_by_user');
        self::assertArrayNotHasKey('replaceRequest', $after['details']);
        self::assertSame($success ? 'replacement-message' : 'message-1',
            $this->db->fetchOne('SELECT message_id FROM gmail_draft_attempt WHERE attempt_id=?', [$run['id']]));
        if ($success && !$throughReplace) {
            self::assertSame(0, $command->execute($args + ['--yes'=>true]), $command->getDisplay());
            self::assertSame($expectedReads, $reads);
        }
        self::assertCount((int)$throughReplace, $this->gmailReplacements);
        if ($throughReplace) self::assertSame('message-1', $this->gmailReplacements[0]['expected_message_id']);
    }

    public function testStageCliReconcileWaitsForReplacementAndRecoversAfterRevisionChange(): void
    {
        $host = 'in-flight-replace.example.org';
        $finding = $this->findingWithGmailDraft($host);
        self::assertSame(1, $this->queue->retryPilot('replace_draft', $this->queue->pilotRetryPreview('replace_draft', $host), $host));
        $run = $this->reviewReplacement($finding, true);
        $reconcile = new CommandTester(new \App\Command\StageGmailReconcileCommand($this->queue));
        $close = new CommandTester(new \App\Command\StageCloseSentReplacementCommand(
            self::getContainer()->get(\App\Service\DisclosureStageAdmin::class)));
        $args = ['--host'=>$host, '--run-id'=>$run['id']];
        $confirmSent = $args + ['--confirm-sent'=>true];
        $attempt = ['attempt_id'=>$run['details']['replaceOf']['attemptId']];
        $tracking = ['status'=>'sent', 'sent_message_id'=>$run['details']['replaceOf']['messageId']];
        $this->db->update('gmail_draft_follow_up', $tracking, $attempt);
        self::assertSame(0, $close->execute($confirmSent), $close->getDisplay());
        $preview = json_decode($close->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        $applyClose = ['--yes'=>true, '--revision'=>$preview['revision'], '--draft-id'=>$preview['draft_id'],
            '--message-id'=>$preview['message_id'], '--sent-message-id'=>$preview['sent_message_id']];
        $replacing = ['status'=>'replacing', 'sent_message_id'=>null];
        $this->db->update('gmail_draft_follow_up', $replacing, $attempt);
        $reads = 0;
        $this->replacementReadback = static function (array $request) use (&$reads): array {
            ++$reads;
            return ['ok'=>true, 'state'=>'verified', 'draft_id'=>'draft-1', 'message_id'=>'replacement-message'] + $request;
        };
        $this->duringGmailReplacement = function () use ($reconcile, $close, $args, $confirmSent, $applyClose, $run, $attempt, $tracking, $replacing, &$reads): void {
            foreach ([[], ['--yes'=>true]] as $options) {
                self::assertSame(1, $reconcile->execute($args + $options));
                self::assertStringContainsString('replacement_in_flight', $reconcile->getDisplay());
            }
            $this->db->update('gmail_draft_follow_up', $tracking, $attempt);
            foreach ([[], $applyClose] as $options) {
                self::assertSame(1, $close->execute($confirmSent + $options), $close->getDisplay());
                self::assertStringContainsString('replacement_in_flight', $close->getDisplay());
            }
            $this->db->update('gmail_draft_follow_up', $replacing, $attempt);
            self::assertSame(0, $reads);
            $this->db->executeStatement("UPDATE disclosure_stage_run SET history=json_insert(history, '$[#]',
                json_object('operation','fixture_revision_change')) WHERE id=?", [$run['id']]);
        };
        $replace = new CommandTester(new StageGmailReplaceCommand($this->queue));
        self::assertSame(1, $replace->execute(['--host'=>[$host], '--yes'=>true]), $replace->getDisplay());
        self::assertStringContainsString('run_changed', $replace->getDisplay());
        $waiting = $this->state($finding, 4, 'waiting', 'replace_ready');
        self::assertArrayNotHasKey('replaceRequest', $waiting['details']);
        self::assertSame('message-1', $this->db->fetchOne('SELECT message_id FROM gmail_draft_attempt WHERE attempt_id=?', [$run['id']]));
        self::assertSame(0, $reconcile->execute($args + ['--yes'=>true]), $reconcile->getDisplay());
        $done = $this->state($finding, 5, 'done');
        self::assertSame('draft-1', $done['details']['gmailReceipt']['draftId']);
        self::assertSame(1, $reads);
        self::assertCount(1, $this->gmailReplacements);
    }

    public function testReconcileLeavesTheNextAuditedReplacementReady(): void
    {
        $host = 'second-replacement.example.org';
        $finding = $this->findingWithGmailDraft($host);
        $replace = new CommandTester(new StageGmailReplaceCommand($this->queue));
        self::assertSame(1, $this->queue->retryPilot('replace_draft', $this->queue->pilotRetryPreview('replace_draft', $host), $host));
        $this->reviewReplacement($finding, true);
        self::assertSame(0, $replace->execute(['--host'=>[$host], '--yes'=>true]), $replace->getDisplay());
        $m2 = $this->state($finding, 5, 'done')['details']['gmailReceipt'];

        self::assertSame(1, $this->queue->retryPilot('replace_draft', $this->queue->pilotRetryPreview('replace_draft', $host), $host));
        $run = $this->reviewReplacement($finding, true, opening: 'A third independently reviewed opening.');
        $this->seedHistoricalRejection($run);
        $snapshot = $this->queue->gmailAuditSnapshot($host, $run['id']);
        $this->queue->decideExternalAudit($host, $run['id'], $snapshot['content_sha256'], 7,
            $snapshot['revision'], $snapshot['route_evidence_sha256'], null, true);
        $ready = $this->state($finding, 4, 'waiting', 'replace_ready');
        $this->replacementReadback = static function (array $request) use ($m2): array {
            self::assertSame($m2['messageId'], $request['expected_message_id']);
            self::assertSame($m2['contentSha256'], $request['expected_content_sha256']);
            self::assertNotSame($m2['contentSha256'], $request['content_sha256']);
            return ['ok'=>true, 'state'=>'verified', 'unchanged'=>true, 'draft_id'=>$m2['draftId'],
                'message_id'=>$m2['messageId'], 'content_sha256'=>$m2['contentSha256']] + $request;
        };
        $reconcile = new CommandTester(new \App\Command\StageGmailReconcileCommand($this->queue));
        self::assertSame(0, $reconcile->execute(['--host'=>$host, '--run-id'=>$run['id'], '--yes'=>true]), $reconcile->getDisplay());
        self::assertSame('unchanged', json_decode($reconcile->getDisplay(), true, flags: JSON_THROW_ON_ERROR)['status']);
        self::assertSame($ready, $this->queue->current($finding->getId()));
        self::assertCount(1, $this->gmailReplacements);
        self::assertSame([], $this->gmailDeletions);
    }

    public function testStageCliPlatformSourcesAndAuditedNote(): void
    {
        $this->publishedPageHttp->setResponseFactory(static function (string $method, string $url): MockResponse {
            $text = str_contains($url, 'stage-platform-note.org')
                ? '<title>Vanliga frågor</title><p>Kontakt service@stage-platform-note.org</p>'
                : '<footer>Cookies | Sidan tillhandahålls av stage-platform-note.org.</footer>';
            return new MockResponse($text, ['response_headers'=>['content-type: text/html; charset=UTF-8']]);
        });
        $grouping = self::getContainer()->get(\App\Service\DisclosureGrouping::class);
        foreach (['vanliga-fragor'=>'faq', 'villkor'=>'terms'] as $path => $type) {
            $details = $grouping->verifyManualPlatform('service@stage-platform-note.org', 'https://stage-platform-note.org/'.$path,
                ['tenant-a.example.se'=>'https://tenant-a.example.se/', 'tenant-b.example.fi'=>'https://tenant-b.example.fi/']);
            self::assertSame($type, $details['research']['source_type']);
            self::assertStringContainsString('Sidan tillhandahålls av stage-platform-note.org.', $details['evidence']['tenant-a.example.se']['quote']);
        }
        $note = 'The board received its report on 28 November.';
        $lead = $this->finding('tenant-a.example.se');
        $member = $this->finding('tenant-b.example.fi');
        $this->queue->enqueue($lead, 5);
        $this->queue->enqueue($member, 5);
        $command = new CommandTester(new DisclosureBundleMailboxesCommand($this->queue));
        $options = ['--lead'=>'tenant-a.example.se', '--member'=>['tenant-b.example.fi'], '--reason'=>'Shared platform',
            '--platform-source'=>'https://stage-platform-note.org/vanliga-fragor',
            '--platform-recipient'=>'service@stage-platform-note.org',
            '--member-evidence'=>['tenant-a.example.se=https://tenant-a.example.se/', 'tenant-b.example.fi=https://tenant-b.example.fi/'],
            '--bundle-note'=>$note];
        self::assertSame(0, $command->execute($options), $command->getDisplay());
        self::assertStringContainsString($note, $command->getDisplay());
        $before = $this->queue->current($lead->getId());
        self::assertArrayNotHasKey('manualBundle', $before['details']);
        self::assertSame(0, $command->execute($options + ['--yes'=>true]), $command->getDisplay());
        self::assertSame($note, $grouping->reportGrouping($before['id'], $lead, [$member->getId()])['bundleNote']);
        $rendered = self::getContainer()->get(ReportRoundService::class)->draftRender(
            ['language'=>'en', 'bundleSites'=>['one.example', 'two.example'], 'bundleExternal'=>false,
                'bundleOutline'=>[], 'technical'=>'Fixture findings.', 'bundleNote'=>$note],
            ['opening'=>'Placeholder opening.', 'closing'=>'Thank you.'], []);
        self::assertSame(1, substr_count($rendered['body'], $note));
    }

    #[TestWith(['<footer>Partner: <a href=https://partner.example>Acme</a>. Website operated by Acme</footer>', false, 'partner.example'])]
    #[TestWith(['<footer>Partner: Acme. Website operated by <a href=https://partner.example> Acme </a>.</footer>', true, 'partner.example'])]
    #[TestWith(['<footer>Website operated by Acme | Partner: <a href="https://acme-example.org/">Acme</a></footer>', false])]
    #[TestWith(['<footer>Website operated by Acme<br>Partner: <a href="https://acme-example.org/">Acme</a></footer>', false])]
    #[TestWith(['<footer>Website operated by Acme<div>Partner: <a href="https://acme-example.org/">Acme</a></div></footer>', false])]
    #[TestWith(['<footer>Website operated by <span><a href="https://acme-example.org/">Acme</a></span> | Partner: Acme</footer>', true])]
    #[TestWith(['<footer>Website operated by <a href="https://acme-example.org/">Acme</a>.</footer>', true])]
    #[TestWith(['<footer>Cookies | RSS Sidan tillhandahålls av acme-example.org.</footer>', true])]
    public function testStageCliPlatformFooterBindsAttributionToItsOwnSegment(string $footer, bool $allowed,
        string $platform = 'acme-example.org'): void
    {
        $this->publishedPageHttp->setResponseFactory(static fn (string $method, string $url): MockResponse => new MockResponse(
            str_contains($url, $platform) ? '<p>Contact: contact@'.$platform.'</p>' : $footer,
            ['response_headers'=>['content-type: text/html; charset=UTF-8']],
        ));
        if (!$allowed) {
            $this->expectException(\DomainException::class);
            $this->expectExceptionMessage('fehlt ein sichtbarer Plattformbeleg');
        }
        $proof = self::getContainer()->get(\App\Service\DisclosureGrouping::class)->verifyManualPlatform(
            'contact@'.$platform, 'https://'.$platform.'/contact', ['tenant.example.se'=>'https://tenant.example.se/']
        )['evidence']['tenant.example.se'];
        self::assertStringNotContainsString('Partner', $proof['excerpt']);
        if (str_contains($footer, '<a')) self::assertSame($platform, $proof['linkedHost']);
    }

    public function testRebasedPlatformAttributionKeepsTheFooterAndItsOwnLinkedExcerpt(): void
    {
        $quote = 'Cookies | RSS Sidan tillhandahålls av Acme.';
        $this->publishedPageHttp->setResponseFactory(static fn (string $method, string $url): MockResponse => new MockResponse(
            str_contains($url, 'acme-example.org') ? '<p>Contact: contact@acme-example.org</p>'
                : '<footer>Cookies | RSS Sidan tillhandahålls av <a href="https://acme-example.org/">Acme</a>.</footer>',
            ['response_headers'=>['content-type: text/html; charset=UTF-8']],
        ));
        $proof = self::getContainer()->get(\App\Service\DisclosureGrouping::class)->verifyManualPlatform(
            'contact@acme-example.org', 'https://acme-example.org/contact', ['tenant.example.se'=>'https://tenant.example.se/']
        )['evidence']['tenant.example.se'];
        self::assertSame($quote, $proof['quote']);
        self::assertSame('Sidan tillhandahålls av Acme.', $proof['excerpt']);
        self::assertSame('acme-example.org', $proof['linkedHost']);
        self::assertTrue($proof['footer']);
        self::assertSame($proof, \App\Service\DisclosureGrouping::platformBundleProof([$proof], 'acme-example.org'));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testLegacyPlatformPartnerLinkCannotSelectTheSavedMailbox(bool $withExcerpt): void
    {
        $grouping = self::getContainer()->get(\App\Service\DisclosureGrouping::class);
        $host = 'tenant.example.se';
        $platform = 'acme-example.org';
        $address = 'contact@'.$platform;
        $this->publishedPageHttp->setResponseFactory(static fn (string $method, string $url): MockResponse => new MockResponse(
            str_contains($url, $platform) ? '<p>Contact: '.$address.'</p>' : '<footer>Website operated by '.$platform.'.</footer>',
            ['response_headers'=>['content-type: text/html; charset=UTF-8']],
        ));
        $checked = $grouping->verifyManualPlatform($address, 'https://'.$platform.'/contact', [$host=>'https://'.$host.'/']);
        $details = ['platform'=>$platform, 'manualBundle'=>['platform'=>$platform, 'evidence'=>$checked['evidence']],
            'platformResearch'=>$checked['research'] + ['expires'=>(new \DateTimeImmutable('+1 day'))->format(DATE_ATOM)]];
        self::assertNull($grouping::boundPlatformStatus($this->db, [$host], $details)['hold']);
        self::assertSame($address, $grouping->platformContact(['details'=>$details])['destination']);

        $legacy = array_replace($checked['evidence'][$host], ['quote'=>'Partner: Acme. Website operated by Acme',
            'linkedHost'=>$platform, 'name'=>'Acme', 'excerpt'=>'Website operated by Acme']);
        if (!$withExcerpt) unset($legacy['excerpt']);
        $details['manualBundle']['evidence'][$host] = $legacy;
        self::assertSame('platform_contact_missing', $grouping::boundPlatformStatus($this->db, [$host], $details)['hold']);
        self::assertNull($grouping->platformContact(['details'=>$details]));
        self::assertNull($grouping::platformBundleProof([$legacy], $platform));
    }

    #[TestWith([true, 'legacy', 'platform_contact_missing'])]
    #[TestWith([false, 'legacy', 'platform_contact_missing'])]
    #[TestWith([true, 'expired', 'platform_contact_missing'])]
    #[TestWith([false, 'expired', 'platform_contact_missing'])]
    #[TestWith([true, 'expired', 'held'])]
    #[TestWith([true, 'expired', 'deferred'])]
    #[TestWith([false, 'expired', 'deferred'])]
    #[TestWith([true, 'legacy', 'platform_contact_missing', true])]
    #[TestWith([true, 'legacy', 'deferred', true])]
    public function testAdvanceAndResumeReverifyManualPlatformEvidence(bool $valid, string $evidenceState, string $reason,
        bool $plainText = false): void
    {
        $host = 'tenant.example.se';
        $memberHost = 'tenant.example.fi';
        $platform = 'acme-example.org';
        $address = 'contact@'.$platform;
        $source = 'https://'.$platform.'/contact';
        $requests = [];
        $this->publishedPageHttp->setResponseFactory(function (string $method, string $url) use ($valid, $platform, $address,
            $source, $host, $plainText, &$requests): MockResponse {
            self::assertFalse($this->db->isTransactionActive());
            $requests[] = $url;
            $anchor = '<a href="https://'.$platform.'/">Acme</a>';
            $operator = $plainText ? $platform : $anchor;
            $html = $url === $source ? '<p>Contact: '.$address.'</p>' : '<footer>Website operated by '.$operator.'.</footer>';
            if (!$valid && $url === 'https://'.$host.'/') {
                $html = '<footer>Partner: '.$anchor.'. Website operated by Acme.</footer>';
            }
            return new MockResponse($html, ['response_headers'=>['content-type: text/html; charset=UTF-8']]);
        });

        $lead = $this->finding($host);
        $member = $this->finding($memberHost);
        $queued = $this->queue->enqueue($lead, 5);
        $this->queue->enqueue($member, 5);
        $run = $this->queue->current($lead->getId());
        $proof = ['type'=>'platform', 'linkedHost'=>$platform, 'quote'=>'Website operated by Acme', 'name'=>'Acme'];
        if ($evidenceState === 'expired') $proof += ['excerpt'=>$proof['quote'], 'operatorLinkVerified'=>true];
        $details = $run['details'];
        $details['platform'] = $platform;
        $details['members'][$member->getId()] = 'fixture-member-basis';
        $details['manualBundle'] = ['platform'=>$platform, 'evidence'=>[
            $host=>$proof + ['source'=>'https://'.$host.'/'], $memberHost=>$proof + ['source'=>'https://'.$memberHost.'/'],
        ]];
        $expires = new \DateTimeImmutable($evidenceState === 'expired' ? '-1 day' : '+1 day');
        $details['platformResearch'] = ['domain'=>$platform, 'source'=>$source, 'sourceChecked'=>true, 'status'=>'found',
            'contacts'=>[['channel'=>'email', 'value'=>$address, 'literal_quote'=>'Contact: '.$address]],
            'expires'=>$expires->format(DATE_ATOM)];
        if ($reason === 'deferred') $details['deferred'] = ['state'=>'waiting', 'reason'=>'platform_contact_missing'];
        $this->db->update('disclosure_stage_run', ['details'=>ReportRoundCatalog::json($details), 'stage'=>2, 'state'=>'waiting',
            'reason'=>$reason], ['id'=>$queued['id']]);
        $before = $this->state($lead, 2, 'waiting', $reason);

        $command = new CommandTester(new \App\Command\StageResumeCommand($this->queue,
            self::getContainer()->get(ContactWorkflowRules::class), new UiTranslator('en')));
        $options = ['--host'=>[$host], '--reason'=>$reason];
        self::assertSame(0, $command->execute($options + ['--dry-run'=>true]), $command->getDisplay());
        self::assertSame([], $requests);
        self::assertSame($before, $this->queue->current($lead->getId()));
        self::assertSame($valid ? 0 : 1, $command->execute($options + ['--yes'=>true]), $command->getDisplay());
        if (!$valid) {
            self::assertSame([$source, 'https://'.$host.'/'], $requests);
            self::assertSame($before, $this->queue->current($lead->getId()));
            return;
        }

        self::assertSame([$source, 'https://'.$host.'/', 'https://'.$memberHost.'/'], $requests);
        $after = $this->state($lead, 1, 'running');
        self::assertSame($before['details']['members'], $after['details']['members']);
        self::assertArrayNotHasKey('deferred', $after['details']);
        self::assertSame($plainText ? [] : [true, true], array_column($after['details']['manualBundle']['evidence'], 'operatorLinkVerified'));
        self::assertSame('platform_evidence_reverified', end($after['history'])['operation']);
        $grouping = self::getContainer()->get(\App\Service\DisclosureGrouping::class);
        self::assertSame($address, $grouping->platformContact($after)['destination']);
        if (!$plainText) return;

        $details = $after['details'];
        self::assertSame([], array_column($details['manualBundle']['evidence'], 'linkedHost'));
        $details['platformResearch']['expires'] = (new \DateTimeImmutable('-1 day'))->format(DATE_ATOM);
        if ($reason === 'deferred') $details['deferred'] = ['state'=>'waiting', 'reason'=>'platform_contact_missing'];
        $this->db->update('disclosure_stage_run', ['details'=>ReportRoundCatalog::json($details), 'stage'=>2,
            'state'=>'waiting', 'reason'=>$reason], ['id'=>$after['id']]);
        $requests = [];
        self::assertSame(0, $command->execute($options + ['--dry-run'=>true]), $command->getDisplay());
        self::assertSame([], $requests);
        self::assertSame(0, $command->execute($options + ['--yes'=>true]), $command->getDisplay());
        self::assertSame([$source, 'https://'.$host.'/', 'https://'.$memberHost.'/'], $requests);
        $refreshed = $this->state($lead, 1, 'running');
        self::assertSame('platform_evidence_reverified', end($refreshed['history'])['operation']);
        self::assertSame($address, $grouping->platformContact($refreshed)['destination']);
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) $this->dropClaims();
        parent::tearDown();
    }

    private function dropClaims(): void
    {
        $this->db->executeStatement('DROP VIEW IF EXISTS lbb_disclosure_guard_v1');
        $this->db->executeStatement('DROP TRIGGER IF EXISTS disclosure_stage_release_claim');
        foreach (['pipeline_claim','pipeline_member','pipeline_bundle','operator_host','disclosure_operator_revision','disclosure_operator','disclosure_evidence',
            'disclosure_protection','legacy_import_membership','legacy_import_entry','legacy_import_head','legacy_import_batch'] as $table) {
            $this->db->executeStatement('DROP TABLE IF EXISTS '.$table);
        }
    }

    private function migrate(string $version, bool $down = false): void
    {
        require_once dirname(__DIR__).'/migrations/Version'.$version.'.php';
        $class = 'DoctrineMigrations\\Version'.$version;
        $migration = new $class($this->db, new NullLogger());
        if ($down) $migration->down(new Schema());
        else $migration->up(new Schema());
        foreach ($migration->getSql() as $sql) $this->db->executeStatement($sql->getStatement(), $sql->getParameters(), $sql->getTypes());
    }

    private function finding(string $host, bool $manual = true, string $path = '/fixture?s=marker', ?\DateTimeImmutable $submitted = null): Finding
    {
        $service = self::getContainer()->get(FindingService::class);
        $finding = $service->createFinding('https://'.$host.$path, type:'unclassified',expectedEvidence:'FIXTURE',submittedAt:$submitted);
        $run = (new RetestRun())->setFinding($finding)->setMode('browser')->setResult('still_vulnerable')
            ->setFinishedAt(new \DateTimeImmutable())->setRawResult(['proofContext'=>WorkerProofResolver::captureContext($finding),
                'dialogEvents'=>[['message'=>'FIXTURE']]]);
        $this->entityManager->persist($run);
        $this->entityManager->flush();
        if ($manual) $service->assess($finding,'confirmed');
        else self::getContainer()->get(CribrumClaimService::class)->apply($finding,'xss','confirmed',false,'classifier');
        self::assertSame('eligible', self::getContainer()->get(ReportProjectionService::class)->refresh($finding)['gate']);
        return $finding;
    }

    private function state(Finding $finding, int $stage, string $state, ?string $reason = null): array
    {
        $row = $this->queue->current($finding->getId());
        self::assertNotNull($row);
        self::assertSame([$stage,$state,$reason], [$row['stage'],$row['state'],$row['reason']]);
        return $row;
    }

    private function machineSql(string $host, string $state = 'confirmed', ?\DateTimeImmutable $submitted = null): Finding
    {
        $container = self::getContainer();
        $finding = $container->get(FindingService::class)->createFinding('https://'.$host.'/fixture?s=marker',
            type:'unclassified', expectedEvidence:'FIXTURE', submittedAt:$submitted);
        $body = 'SQLSTATE fixture diagnostic';
        $observation = $container->get(CribrumObservationStore::class)->store($finding, [
            'schema'=>1, 'httpStatus'=>500, 'finalUrl'=>$finding->getPocUrl(), 'contentType'=>'text/html',
            'redirectChain'=>[], 'headers'=>['server'=>'Fixture'],
            'rawHtml'=>$body, 'rawHtmlBytes'=>strlen($body), 'rawHtmlTruncated'=>false,
            'domText'=>null, 'domTextBytes'=>null, 'domTextTruncated'=>false,
        ], requestContextSha256: WorkerProofResolver::requestContextSha256($finding));
        $claims = $container->get(CribrumClaimService::class);
        $claims->attachClassification($observation, ['schema'=>1, 'suggestions'=>[
            ['claim'=>'sql_injection','state'=>$state,'ruleIds'=>['fixture/sql-diagnostic'],
                'spans'=>[['representation'=>'raw','start'=>0,'length'=>8,'excerpt'=>'SQLSTATE']]],
        ]]);
        $claims->apply($finding, 'sql_injection', $state, false, 'classifier', ['fixture/sql-diagnostic'], observationId: $observation->getId());
        self::assertSame('no_mail', $container->get(ReportProjectionService::class)->refresh($finding)['gate']);
        return $finding;
    }

    private function stepResearch(): void
    {
        self::assertNotNull($this->queue->once());
        self::assertNotNull($this->research->once());
        self::assertNotNull($this->queue->once());
    }

    public function testReadOnlyGetRoutesSeeCommittedStateWhileAnotherConnectionHoldsTheWriter(): void
    {
        $finding = $this->finding('wal-visible.example.org');
        $this->queue->enqueue($finding, 1);
        $session = new Session(new MockArraySessionStorage());
        $this->db->executeStatement('PRAGMA busy_timeout=1');
        $writer = \Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => APP_TEST_ROOT.'/database.sqlite']);
        $writer->executeStatement('BEGIN IMMEDIATE');
        try {
            $writer->executeStatement('UPDATE domain SET hostname=?', ['wal-uncommitted.example.org']);
            $workflow = $this->workflowRequest($session, '/ai/workflow?stage=research');
            self::assertSame(200, $workflow->getStatusCode());
            self::assertStringContainsString('wal-visible.example.org', $workflow->getContent());
            self::assertStringNotContainsString('wal-uncommitted.example.org', $workflow->getContent());

            $detail = $this->workflowRequest($session, '/findings/'.$finding->getId());
            self::assertSame(200, $detail->getStatusCode());
            self::assertStringContainsString('wal-visible.example.org', $detail->getContent());
            self::assertStringNotContainsString('wal-uncommitted.example.org', $detail->getContent());

            $this->workflowRequest($session, '/');
            $scope = self::getContainer()->get(\App\Service\IntakeActivityService::class);
            $request = Request::create('/');
            $request->setSession($session);
            $scope->browserId($request, true);
            $activity = $this->workflowRequest($session, '/api/intake/activity?history=all');
            self::assertSame(200, $activity->getStatusCode());
            self::assertStringContainsString('wal-visible.example.org', $activity->getContent());
        } finally {
            $writer->executeStatement('ROLLBACK');
            $writer->close();
        }
    }

    public function testWaitingChildrenDoNotTakeTheWriterAndTheNextSliceFindsTheReadyStage(): void
    {
        for ($index = 0; $index < 26; ++$index) {
            $finding = $this->finding('waiting-'.$index.'.example');
            $run = $this->queue->enqueue($finding, 1, ['web_microusd' => 0, 'hunter_credits' => 0]);
            $result = $this->queue->once() ?? $this->queue->once();
            self::assertSame($run['id'], $result['job'] ?? null);
        }
        $next = $this->finding('ready.example.test');
        $ready = $this->queue->enqueue($next, 1, ['web_microusd' => 0, 'hunter_credits' => 0]);
        $before = $this->db->fetchAllAssociative('SELECT * FROM pipeline_claim ORDER BY rowid');

        $this->db->executeStatement('PRAGMA busy_timeout=1');
        $writer = \Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => APP_TEST_ROOT.'/database.sqlite']);
        $writer->executeStatement('BEGIN IMMEDIATE');
        try {
            self::assertNull($this->queue->once(), 'The first bounded slice contains only waiting children.');
        } finally {
            $writer->executeStatement('ROLLBACK');
            $writer->close();
        }
        self::assertSame($before, $this->db->fetchAllAssociative('SELECT * FROM pipeline_claim ORDER BY rowid'));
        self::assertSame($ready['id'], $this->queue->once()['job']);
    }

    #[TestWith([90, false])]
    #[TestWith([20, true])]
    #[TestWith([-5, true])]
    public function testStageClaimRenewsWhileAChildIsRunningOnlyNearOrAfterExpiry(int $seconds, bool $renews): void
    {
        $finding = $this->finding('claim-interval.example.test');
        $run = $this->queue->enqueue($finding, 3, ['web_microusd' => 0, 'hunter_credits' => 0]);
        self::assertSame($run['id'], $this->queue->once()['job']);
        $waiting = $this->state($finding, 1, 'running');
        $job = $waiting['details']['research']['security_txt'];
        $this->db->update('contact_research_job', ['state'=>'running', 'lease_until'=>time() + 60], ['id'=>$job]);
        $until = OperatorTime::stamp(new \DateTimeImmutable(sprintf('%+d seconds', $seconds)));
        $this->db->update('pipeline_claim', ['lease_until' => $until], ['item_id' => $run['id']]);
        self::assertSame($renews ? ['job'=>$run['id'], 'state'=>'lease_renewed'] : null, $this->queue->once());
        $leases = $this->db->fetchFirstColumn('SELECT DISTINCT lease_until FROM pipeline_claim WHERE item_id=?', [$run['id']]);
        self::assertCount(1, $leases);
        if ($renews) {
            self::assertGreaterThan($until, $leases[0]);
            self::assertGreaterThan(OperatorTime::stamp(new \DateTimeImmutable('+30 seconds')), $leases[0]);
        } else {
            self::assertSame($until, $leases[0]);
        }
        self::assertSame($waiting, $this->state($finding, 1, 'running'));
        self::assertSame('running', $this->db->fetchOne('SELECT state FROM contact_research_job WHERE id=?', [$job]));
    }

    public function testAnotherRunsClaimSurvivesTheContactSelectionRequest(): void
    {
        $host = 'claim-contact.example.org';
        $finding = $this->finding($host);
        $this->localContacts($host, [['channel'=>'email','value'=>'hello@'.$host]]);
        $this->queue->enqueue($finding, 2, ['web_microusd'=>0, 'hunter_credits'=>0]);
        $this->stepResearch();
        $this->state($finding, 2, 'running');
        $this->queue->change($finding->getId(), 'hold');

        $waiting = $this->finding('claim-waiting.example.test');
        $run = $this->queue->enqueue($waiting, 1, ['web_microusd'=>0, 'hunter_credits'=>0]);
        self::assertSame($run['id'], $this->queue->once()['job']);
        $this->queue->change($finding->getId(), 'advance');

        $until = new \DateTimeImmutable('+45 seconds');
        $this->db->update('pipeline_claim', ['lease_until'=>OperatorTime::stamp($until)], ['item_id'=>$run['id']]);
        $reader = OperatorFixture::connection(APP_TEST_ROOT.'/database.sqlite');
        try {
            $fixture = new OperatorFixture();
            $lease = new ClaimLease($run['id'], 1, 'disclosure-stages', 1, $until);
            $this->contactModel(static function (array $input) use ($reader, $fixture, $lease): array {
                $fixture->now = $lease->leaseUntil->modify('+15 seconds');
                $claims = new OperatorClaims($reader, new OperatorDirectory($reader), $fixture, fn () => $fixture->now);
                $claims->assertCurrent($lease, requireBundle:false);
                return self::modelChoice($input, 0.95);
            });
            $this->queue->once();
            self::assertSame(1, $this->contactChoiceHttp->getRequestsCount());
            self::assertNotEmpty($fixture->checks, 'The claim is current on another connection at the end of the request window.');
        } finally {
            $reader->close();
        }
    }

    public function testManualConfirmationRebasesWhileResearchIsAlreadyQueued(): void
    {
        $container = self::getContainer();
        $finding = $this->finding('queued-rebase.example.test', manual:false);
        $this->queue->enqueue($finding, 1, ['web_microusd'=>0,'hunter_credits'=>0]);
        $this->queue->once();
        $before = $this->state($finding, 1, 'running');
        $job = $before['details']['research']['security_txt'];

        $container->get(FindingService::class)->assess($finding, 'confirmed');
        $container->get(ReportProjectionService::class)->refresh($finding);
        $basis = $this->queue->basis($finding);
        self::assertNotSame($before['basis'], $basis['hash']);
        self::assertTrue(DisclosureStageQueue::dispatchPaused($this->db, $job, 'security_txt'));
        $this->queue->once();
        $rebased = $this->state($finding, 1, 'running');
        self::assertSame([$before['id'], $basis['hash'], $basis['snapshot'], $job],
            [$rebased['id'], $rebased['basis'], $rebased['details']['snapshot'], $rebased['details']['research']['security_txt']]);
        self::assertSame($job, $this->research->once()['job']);
        $this->queue->once();
        $this->state($finding, 1, 'done');
    }

    public function testManualConfirmationReplacesTheQueuedWriterOnTheSameRun(): void
    {
        $container = self::getContainer();
        $finding = $this->finding('queued-writer-rebase.example.test', manual:false);
        $container->get(ContactRouteService::class)->save($finding,
            ['mode'=>'manual','revision'=>'none','channel'=>'email','destination'=>'security@example.test']);
        $container->get(SettingsService::class)->save(['ai.round.writer'=>'dry-run']);
        $this->queue->enqueue($finding, 3);
        for ($step = 0; $step < 3; ++$step) $this->queue->once();
        $before = $this->state($finding, 3, 'running');
        $writer = $before['details']['writer'];
        self::assertSame('queued', $this->db->fetchOne('SELECT state FROM ai_text_job WHERE id=?', [$writer]));

        $container->get(FindingService::class)->assess($finding, 'confirmed');
        $container->get(ReportProjectionService::class)->refresh($finding);
        $this->queue->once();
        self::assertSame('cancelled', $this->db->fetchOne('SELECT state FROM ai_text_job WHERE id=?', [$writer]));
        $this->queue->once();
        $rebased = $this->state($finding, 3, 'running');
        self::assertSame($before['id'], $rebased['id']);
        self::assertNotSame($writer, $rebased['details']['writer']);
        $result = $container->get(ReportRoundWorker::class)->once();
        self::assertSame([$rebased['details']['writer'], 'done'], [$result['job'], $result['state']]);
        $this->queue->once();
        $this->state($finding, 3, 'done');
    }

    #[TestWith(['auto'])]
    #[TestWith(['batch'])]
    public function testManualConfirmationBeforeGmailRequiresAFreshDraftAndReview(string $mode): void
    {
        $container = self::getContainer();
        $finding = $this->finding('gmail-rebase.example.org', manual:false);
        $container->get(ContactRouteService::class)->save($finding,
            ['mode'=>'manual','revision'=>'none','channel'=>'email','destination'=>'security@gmail-rebase.example.org']);
        $container->get(SettingsService::class)->save(['ai.round.writer'=>'dry-run','ai.round.reviewer'=>'dry-run']);
        $worker = $container->get(ReportRoundWorker::class);
        $this->queue->enqueue($finding, 5, ['gmail_mode'=>$mode]);
        for ($step = 0; $step < 3; ++$step) $this->queue->once();
        self::assertSame('done', $worker->once()['state']);
        $this->queue->once();
        $this->queue->once();
        $this->approveDisclosureReview($worker);
        $this->queue->once();
        $before = $this->state($finding, 5, 'running');

        $container->get(FindingService::class)->assess($finding, 'confirmed');
        $container->get(ReportProjectionService::class)->refresh($finding);
        $basis = $this->queue->basis($finding);
        self::assertNotSame($before['basis'], $basis['hash']);
        $this->queue->once();
        $rebased = $this->state($finding, 3, 'running');
        self::assertSame([$before['id'], 5, $basis['snapshot']], [$rebased['id'], $rebased['target'], $rebased['details']['snapshot']]);
        self::assertSame('superseded', $this->db->fetchOne('SELECT state FROM ai_text_round WHERE id=?', [$before['details']['round']]));
        self::assertArrayNotHasKey('review', $rebased['details']);
        self::assertSame(0, $this->gmailCalls);

        $this->queue->once();
        $drafting = $this->state($finding, 3, 'running');
        self::assertNotSame($before['details']['writer'], $drafting['details']['writer']);
        self::assertSame($drafting['details']['writer'], $worker->once()['job']);
        $this->queue->once();
        $this->queue->once();
        $reviewing = $this->state($finding, 4, 'running');
        self::assertNotSame($before['details']['review'], $reviewing['details']['review']);
        self::assertSame(0, $this->gmailCalls);
        $this->approveDisclosureReview($worker);
        $this->queue->once();
        $this->queue->once();
        if ($mode === 'batch') $this->state($finding, 5, 'waiting', 'gmail_ready');
        else $this->state($finding, 5, 'done');
        self::assertSame((int)($mode === 'auto'), $this->gmailCalls);
    }

    #[TestWith([false, 'unrelated'])]
    #[TestWith([false, 'own_run'])]
    #[TestWith([true, 'none'])]
    public function testWriterReadsContactAndHomePagesOutsideTheWriter(bool $guided, string $change): void
    {
        $container = self::getContainer();
        foreach (['20261124010000', '20261124090000', '20261124110000', '20261125120808'] as $version) $this->migrate($version);
        $profiles = $container->get(EmailWritingProfileService::class);
        $profile = $profiles->save(['action'=>'create', 'name'=>'Stage profile', 'mode'=>'structure',
            'instructions'=>'Write clear paragraphs.', 'blocks'=>[['name'=>'intro', 'text'=>'Hello {betreiber}.']]]);
        $profiles->setDefault($profile['id'], 1, 1);
        $finding = $this->finding('writer-pages.example.test');
        $source = 'https://writer-pages.example.test/contact';
        $destination = 'security@stage-firm.example.org';
        if ($guided) {
            $this->researchContact($finding, 'security_txt', $source, [['channel'=>'email','value'=>$destination]], ['local_page'=>'contact_page']);
        } else {
            $container->get(ContactRouteService::class)->save($finding,
                ['mode'=>'manual', 'revision'=>'none', 'channel'=>'email', 'destination'=>$destination, 'source'=>$source]);
        }
        $container->get(SettingsService::class)->save(['ai.round.writer'=>'dry-run']);
        $writer = \Doctrine\DBAL\DriverManager::getConnection(['driver'=>'pdo_sqlite', 'path'=>APP_TEST_ROOT.'/database.sqlite']);
        $reads = [];
        $this->publishedPageHttp->setResponseFactory(function (string $method, string $url) use ($writer, $finding, $change, &$reads): MockResponse {
            $transaction = $this->db->isTransactionActive();
            if (!$reads) {
                $writer->executeStatement('BEGIN IMMEDIATE');
                try {
                    if ($change === 'unrelated') {
                        $writer->insert('setting', ['id'=>'fixture.worker_heartbeat', 'value'=>'active', 'updated_at'=>'2026-11-27 10:00:00']);
                    }
                    if ($change === 'own_run') {
                        $writer->update('disclosure_stage_run', ['reason'=>'fixture_changed'], ['finding_id'=>$finding->getId()]);
                    }
                    $writer->executeStatement('COMMIT');
                } catch (\Throwable $error) {
                    $writer->executeStatement('ROLLBACK');
                    throw $error;
                }
            }
            $reads[] = [$url, $transaction];
            return new MockResponse('<title>Writer Pages</title><p>Website operated by Stage Firm BV.</p>',
                ['response_headers'=>['content-type: text/html']]);
        });
        try {
            if ($guided) {
                $worklist = $container->get(ContactWorklist::class);
                $id = $finding->getId();
                $options = $container->get(CaseEmailQueue::class)->writerChoices();
                self::assertNotNull($worklist->handoff($id, [
                    'revision'=>'none', 'attempt_id'=>$this->db->fetchOne('SELECT id FROM contact_discovery WHERE finding_id=?', [$id]),
                    'contact_index'=>'0', 'confirm_foreign_source'=>'1', 'snapshot'=>$worklist->draftSnapshot($id),
                    'binding'=>ContactDiscoveryService::bindingFor($this->db, $finding)['fingerprint'],
                    'language'=>'en', 'profile'=>'dry-run', 'catalog'=>$options['catalog'],
                    'approvedWritingStyle'=>$container->get(ReportWritingStyle::class)->grantDefault(),
                ], 'guided_draft'));
            } else {
                $this->queue->enqueue($finding, 3);
                for ($step = 0; $step < 3; ++$step) $this->queue->once();
                $this->state($finding, 3, 'running', $change === 'own_run' ? 'fixture_changed' : null);
            }
        } finally {
            $writer->close();
        }
        self::assertSame([[$source, false], ['https://writer-pages.example.test/', false]], $reads);
        $writerConfig = $this->db->fetchOne("SELECT config FROM ai_text_job WHERE kind='writer'");
        if ($change === 'unrelated') {
            self::assertSame('active', $this->db->fetchOne("SELECT value FROM setting WHERE id='fixture.worker_heartbeat'"));
        }
        if ($change === 'own_run') {
            self::assertFalse($writerConfig);
        } else {
            $config = json_decode($writerConfig, true, flags: JSON_THROW_ON_ERROR);
            self::assertSame($source, $config['lintContactSource']);
            self::assertSame($profile['id'], $config['writingStyle']['id']);
            self::assertSame('provider', $config['contactRole']);
            self::assertSame('Website operated by Stage Firm BV.', $config['contactEvidence']);
        }
    }

    public function testContactProtectionSearchesTheFindingMarkerIndex(): void
    {
        $finding = $this->finding('indexed-contact.example.test');
        $this->db->update('finding', ['private_notes'=>LegacySource::MARKER.'fixture]'], ['id'=>$finding->getId()]);
        $queries = [];
        $logger = $this->createMock(\Psr\Log\LoggerInterface::class);
        $logger->method('debug')->willReturnCallback(static function (string $message, array $context) use (&$queries): void {
            $sql = $context['sql'] ?? '';
            if (str_contains($sql, 'SELECT domain_id FROM finding')) $queries['scopes'] = $context;
            if (str_contains($sql, 'SELECT 1 FROM finding JOIN domain')) $queries['local'] = $context;
        });
        $logging = new \Doctrine\DBAL\Configuration();
        $logging->setMiddlewares([new \Doctrine\DBAL\Logging\Middleware($logger)]);
        $reader = \Doctrine\DBAL\DriverManager::getConnection(['driver'=>'pdo_sqlite', 'path'=>APP_TEST_ROOT.'/database.sqlite'], $logging);
        try {
            $scopes = DisclosureStageGuard::contactedScopes($reader, ['domains'=>['example.test'=>true], 'operators'=>[]]);
            self::assertSame(['example.test'=>true], $scopes['domains']);
            self::assertTrue(DisclosureStageGuard::locallyProtected($reader, ['indexed-contact.example.test']));
            self::assertFalse(DisclosureStageGuard::locallyProtected($reader, ['uncontacted.example.test']));
            $this->db->update('finding', ['private_notes'=>null, 'reported_at'=>'2026-11-27 09:00:00'], ['id'=>$finding->getId()]);
            self::assertFalse(DisclosureStageGuard::locallyProtected($reader, ['indexed-contact.example.test']));
            self::assertSame(['scopes','local'], array_keys($queries));
            foreach ($queries as $query) {
                $plan = $this->db->fetchAllAssociative('EXPLAIN QUERY PLAN '.$query['sql'], $query['params'], $query['types']);
                self::assertStringContainsString('SEARCH finding USING INDEX finding_contact_markers', implode("\n", array_column($plan, 'detail')));
            }
        } finally {
            $reader->close();
        }
    }

    public function testSeedRulesAreAppliedOnlyForTheirTriggerAndCanBeDisabled(): void
    {
        $rules = self::getContainer()->get(ContactWorkflowRules::class);
        self::assertSame(['de'=>4,'at'=>4,'ch'=>4,''=>1], array_column($rules->rules(), 'target_stage', 'tld'));
        $this->migrate('20261126173600');
        $this->assertW7Rules($rules->rules());
        $de = $this->finding('example.de');
        $nl = $this->finding('example.nl');
        $is = $this->finding('example.is');
        $other = $this->finding('example.org');
        $rules->afterMachineConfirmation($de);
        self::assertNull($this->queue->current($de->getId()));
        foreach ([[$de, 4, 'de'], [$nl, 4, 'en'], [$is, 4, 'en'], [$other, 1, 'en']] as [$finding, $target, $language]) {
            $rules->afterReview($finding);
            $run = $this->state($finding, 1, 'running');
            self::assertSame($target, $run['target']);
            self::assertSame($language, $run['details']['language']);
            self::assertSame('batch', $run['details']['gmail']);
        }

        $machine = $this->finding('machine-example.de', false);
        $rules->save(['name'=>'Machine','tld'=>'de','trigger'=>'machine','priority'=>1,'enabled'=>1,'target_stage'=>2]);
        $rules->afterReview($machine);
        self::assertNull($this->queue->current($machine->getId()));
        $rules->afterMachineConfirmation($machine);
        self::assertSame(2, $this->state($machine, 1, 'running')['target']);
        $rule = $rules->stagedRule($machine, 'machine');
        $rules->disable($rule['id'], $rule['revision']);
        self::assertNull($rules->stagedRule($machine, 'machine'));
    }

    public function testW7SeedsAnEmptyTableAndCanBeAppliedAgain(): void
    {
        $this->db->executeStatement('DELETE FROM contact_workflow_rule');
        $rules = self::getContainer()->get(ContactWorkflowRules::class);
        $this->migrate('20261126173600');
        $seeded = $rules->rules();
        $this->assertW7Rules($seeded);
        $this->migrate('20261126173600');
        self::assertSame($seeded, $rules->rules());
    }

    public function testW7DoesNotUpgradeEditedOrExtendedSeedRules(): void
    {
        $rules = self::getContainer()->get(ContactWorkflowRules::class);
        $original = $rules->rules();
        // A configuration can carry the original revision if it was edited outside the UI.
        $this->db->update('contact_workflow_rule', ['gmail_mode'=>'auto'], ['tld'=>'de']);
        $edited = $rules->rules();
        $this->migrate('20261126173600');
        self::assertSame($edited, $rules->rules());
        $this->db->update('contact_workflow_rule', ['gmail_mode'=>'batch'], ['tld'=>'de']);
        self::assertSame($original, $rules->rules());

        $rules->save(['name'=>'Custom rule','tld'=>'nl','trigger'=>'auto','priority'=>1,'enabled'=>1,'target_stage'=>1]);
        $extended = $rules->rules();
        $this->migrate('20261126173600');
        self::assertSame($extended, $rules->rules());
    }

    private function assertW7Rules(array $rules): void
    {
        self::assertSame(['de','at','ch','nl','be','lu','dk','se','no','fi','is',''], array_column($rules, 'tld'));
        self::assertSame([...array_fill(0, 11, 4), 1], array_column($rules, 'target_stage'));
        self::assertSame(['de','de','de',...array_fill(0, 9, 'en')], array_column($rules, 'language'));
        self::assertSame(['batch'], array_unique(array_column($rules, 'gmail_mode')));
    }

    public function testStopsAtTargetThenHoldsOnAnAmbiguousContact(): void
    {
        $finding = $this->finding('example.org');
        $this->localContacts('example.org', [['channel'=>'email','value'=>'one@example.org'],['channel'=>'email','value'=>'two@example.org']]);
        $this->contactModel(static fn () => ['primary'=>null, 'alternatives'=>[], 'cc'=>[], 'confidence'=>0.2]);
        $first = $this->queue->enqueue($finding, 1);
        self::assertSame($first['id'], $this->queue->enqueue($finding, 1)['id']);
        $this->stepResearch();
        self::assertCount(2, $this->state($finding, 1, 'done')['history']);
        self::assertNull($this->queue->once());
        $this->queue->change($finding->getId(), 'advance');
        $this->queue->once();
        $waiting = $this->state($finding, 2, 'waiting', 'contact_decision');
        self::assertSame('contact_choice_conflict', $waiting['details']['contactChoice']['issue']);
        self::assertSame(['state'=>'found','contacts'=>2], $waiting['details']['summary']['security_txt']);
        self::assertSame(1, $this->researchCalls);
    }

    public function testHoldFencesQueuedResearchAndUnconfiguredWriterHasNoFallback(): void
    {
        $finding = $this->finding('example.de');
        $this->contacts = [['channel'=>'email','value'=>'security@example.de']];
        $this->queue->enqueue($finding, 3);
        $this->queue->once();
        $this->queue->change($finding->getId(), 'hold');
        self::assertNull($this->research->once());
        $this->queue->change($finding->getId(), 'advance');
        $this->research->once();
        $this->queue->once();
        $this->queue->once();
        $this->queue->once();
        $this->state($finding, 3, 'blocked', 'route_writer');
        self::assertSame('/ai/models#role-writer', DisclosureStageQueue::reasonLink('route_writer'));
        self::assertSame(0, (int)$this->db->fetchOne('SELECT COUNT(*) FROM ai_text_job'));
    }

    public function testSecurityTxtEmailTakesPriorityOverFormAndPreviouslyResearchedContacts(): void
    {
        $finding = $this->finding('security-priority.de');
        $this->contacts = [
            ['channel'=>'web','value'=>'https://security-priority.de/report'],
            ['channel'=>'email','value'=>'mailto:security@security-priority.de'],
        ];
        $this->researchContact($finding, 'ai_web', 'https://security-priority.de/impressum', [
            ['channel'=>'email','value'=>'info@security-priority.de','ai_web'=>['source'=>'https://security-priority.de/impressum','quote'=>'E-Mail: info@security-priority.de']],
        ]);
        $this->queue->enqueue($finding, 2);
        $this->stepResearch();
        $this->queue->once();
        $decision = $this->state($finding, 2, 'done')['details']['contactChoice'];
        self::assertSame('security@security-priority.de', $decision['primary']['address']);
        self::assertSame(['https://security-priority.de/report','info@security-priority.de'], array_column($decision['alternatives'], 'address'));
        self::assertSame([], $decision['cc']);
        self::assertSame('security_txt', $decision['method']);
        self::assertSame(0, $this->contactChoiceHttp->getRequestsCount());
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testUnverifiedWebMailboxCannotDisplacePublishedContact(bool $withEmail): void
    {
        $host = 'source-contact.example.org';
        $finding = $this->finding($host);
        $form = ['channel'=>'web', 'value'=>'https://'.$host.'/kontakt'];
        $published = ['channel'=>'email', 'value'=>'hello@'.$host, 'quote'=>'E-Mail: hello [at] source-contact [dot] example [dot] org'];
        $this->localContacts($host, $withEmail ? [$published, $form] : [$form]);
        $home = 'https://'.$host.'/';
        $this->researchContact($finding, 'ai_web', $home, [
            ['channel'=>'email','value'=>'security@'.$host,'ai_web'=>['source'=>$home, 'person'=>'Fixture Name']],
            ['channel'=>'email','value'=>'office@'.$host,'ai_web'=>['source'=>$home, 'quote'=>'E-Mail: help@'.$host]],
        ]);
        $expected = $withEmail ? $published['value'] : $form['value'];
        $this->contactModel(static function (array $input) use ($expected): array {
            self::assertSame([$expected], array_column($input['candidates'], 'address'));
            return self::modelChoice($input, 0.95);
        });
        $this->queue->enqueue($finding, 2);
        $this->stepResearch();
        $this->queue->once();
        $this->queue->once();
        $decision = $this->state($finding, 2, 'done')['details']['contactChoice'];
        self::assertSame($expected, $decision['primary']['address']);
        self::assertSame($expected, self::getContainer()->get(ContactRouteService::class)->state($finding)['selected']['destination']);
    }

    #[TestWith([3, 'running', null])]
    #[TestWith([5, 'running', null])]
    #[TestWith([5, 'waiting', 'gmail_ready'])]
    #[TestWith([5, 'waiting', 'deferred'])]
    public function testLegacyWebMailboxRequiresConfirmationBeforeRedraftOrGmail(int $stage, string $state, ?string $reason): void
    {
        $host = 'legacy-contact.example.org';
        $finding = $this->finding($host);
        $home = 'https://'.$host.'/';
        $quote = $reason === 'gmail_ready' ? ['quote'=>'E-Mail: security@'.$host] : [];
        $this->researchContact($finding, 'ai_web', $home, [
            ['channel'=>'email','value'=>'security@'.$host,'ai_web'=>['source'=>$home, 'person'=>'Fixture Name', 'operator'=>'Weak Name'] + $quote],
        ]);
        $route = self::getContainer()->get(ContactRouteService::class);
        $selection = ['mode'=>'suggestion','revision'=>'none','attempt_id'=>$this->db->fetchOne('SELECT id FROM contact_discovery WHERE finding_id=?',
            [$finding->getId()]),'contact_index'=>'0'];
        $route->save($finding, $selection);
        $selected = $route->state($finding)['selected'];
        self::assertTrue($selected['provenance']['manual_confirmation']);
        self::assertNull($selected['person']);
        $run = $this->queue->enqueue($finding, 5, ['gmail_mode'=>'batch']);
        if ($quote) {
            self::assertSame($quote['quote'], $selected['provenance']['ai_web']['quote']);
            $this->db->executeStatement("UPDATE contact_discovery SET result=json_remove(result,'$.contacts[0].ai_web.quote') WHERE id=?",
                [$selection['attempt_id']]);
        }
        $this->db->executeStatement("UPDATE finding_contact_route SET provenance=json_remove(provenance,'$.manual_confirmation') WHERE finding_id=?",
            [$finding->getId()]);
        $this->db->update('disclosure_stage_run', ['stage'=>$stage, 'state'=>$state, 'reason'=>$reason,
            'details'=>ReportRoundCatalog::json($run['details'] + ['contactRevision'=>$selected['revision'], 'output'=>'email'])], ['id'=>$run['id']]);
        self::assertSame('', ContactOrigin::forFinding($this->db, $finding->getId())['operator']);
        if ($reason === null) {
            $this->queue->once();
        } else {
            $current = $this->queue->current($finding->getId());
            $this->queue->change($finding->getId(), $reason === 'gmail_ready' ? 'gmail' : 'resume', revision: DisclosureStageQueue::revision($current));
        }
        $waiting = $this->state($finding, 2, 'waiting', 'contact_decision');
        self::assertSame('contact_choice_mailbox_evidence', $waiting['details']['contactChoice']['issue']);
        self::assertSame(0, $this->gmailCalls);
        $this->queue->saveContactRoute($finding, ['revision'=>$selected['revision']] + $selection);
        $this->queue->once();
        $this->state($finding, 3, 'running');
        self::assertSame('security@'.$host, $route->state($finding)['selected']['destination']);
        self::assertSame(0, $this->gmailCalls);
    }

    public function testModelUsesBoundWebAndHunterSourcesAndKeepsTheFallbackOrder(): void
    {
        $host = 'model-choice.nl';
        $finding = $this->finding($host);
        $this->localContacts($host, [['channel'=>'email','value'=>'hello@'.$host]]);
        $this->researchContact($finding, 'ai_web', 'https://'.$host.'/security', [
            ['channel'=>'email','value'=>'security@'.$host,'ai_web'=>['source'=>'https://'.$host.'/security','quote'=>'Security team: security@'.$host,'role'=>'Security team']],
        ]);
        $this->researchContact($finding, 'hunter', 'https://hunter.io/', [
            ['channel'=>'email','value'=>'support@'.$host,'hunter'=>['sources'=>[['url'=>'https://'.$host.'/support']]]],
            ['channel'=>'email','value'=>'tech@'.$host,'hunter'=>['role'=>'Technical operations','sources'=>[['url'=>'https://'.$host.'/team']]]],
        ]);
        $this->contactModel(static function (array $input): array {
            self::assertSame('en', $input['language']);
            self::assertArrayNotHasKey('url', $input);
            self::assertSame(['https://model-choice.nl/security'], $input['candidates'][1]['sources']);
            return [
                'primary'=>self::modelContact($input['candidates'][1]) + ['rationale'=>'The security team publishes this mailbox.'],
                'alternatives'=>[self::modelContact($input['candidates'][2]), self::modelContact($input['candidates'][0])],
                'cc'=>[self::modelContact($input['candidates'][3])],
                'confidence'=>0.93,
            ];
        }, [ContactSelection::ALLOW_CC=>'1']);
        $run = $this->queue->enqueue($finding, 2);
        $this->stepResearch();
        $this->queue->once();
        $this->queue->once();
        $decision = $this->state($finding, 2, 'done')['details']['contactChoice'];
        self::assertSame('security@'.$host, $decision['primary']['address']);
        self::assertSame(['support@'.$host,'hello@'.$host], array_column($decision['alternatives'], 'address'));
        self::assertSame(['tech@'.$host], array_column($decision['cc'], 'address'));
        self::assertSame(125, $decision['costMicrousd']);
        self::assertSame(['budget_id'=>$run['details']['budgetId'],'charged'=>125],
            $this->db->fetchAssociative('SELECT budget_id,charged FROM disclosure_spend WHERE contact_choice=1'));
        self::assertSame(125, DisclosureBudget::textSpent($this->db));
        $session = new Session(new MockArraySessionStorage());
        foreach (['/ai/workflow?stage=decision', '/findings/'.$finding->getId().'?tab=contacts'] as $path) {
            $html = $this->workflowRequest($session, $path)->getContent();
            self::assertStringContainsString('The security team publishes this mailbox.', $html);
            self::assertStringContainsString('https://'.$host.'/security', $html);
        }
        self::assertSame(1, $this->contactChoiceHttp->getRequestsCount());
    }

    public static function contactOverrideChannels(): array
    {
        return ['form'=>['web','form_text'], 'email'=>['email','email']];
    }

    #[DataProvider('contactOverrideChannels')]
    public function testModelChoiceAdvancesOnlyItsOwnStageTwoInTheSamePass(string $channel, string $output): void
    {
        $host = 'same-pass-choice.de';
        $finding = $this->finding($host);
        $destination = $channel === 'email' ? 'hello@'.$host : 'https://'.$host.'/kontakt';
        $this->localContacts($host, [['channel'=>$channel,'value'=>$destination]]);
        $this->contactModel(static fn (array $input): array => self::modelChoice($input, 0.95));
        $run = $this->queue->enqueue($finding, 3, ['web_microusd'=>0, 'hunter_credits'=>0]);
        $this->stepResearch();
        $peer = $this->finding('other-case.example.test');
        $peerRun = $this->queue->enqueue($peer, 2, ['web_microusd'=>0, 'hunter_credits'=>0]);

        self::assertSame($run['id'], $this->queue->once()['job']);
        $details = $this->state($finding, 3, 'running')['details'];
        $route = self::getContainer()->get(ContactRouteService::class)->state($finding);
        self::assertSame($destination, $route['selected']['destination']);
        self::assertSame($route['revision'], $details['contactChoice']['revision']);
        self::assertSame($route['revision'], $details['contactRevision']);
        self::assertSame($output, $details['output']);
        self::assertArrayNotHasKey('round', $details);
        self::assertSame(1, $this->contactChoiceHttp->getRequestsCount());

        $phases = $this->queue->phaseMetrics();
        self::assertSame(1, $phases['contact_model_count']);
        self::assertSame(1, $phases['contact_followups']);
        self::assertSame($channel === 'email' ? 1 : 0, $phases['mx_count'] ?? 0);
        if ($channel === 'email') self::assertSame('ok', $details['recipientMx']['status']);
        self::assertSame($peerRun['id'], $this->queue->once()['job']);
        self::assertArrayNotHasKey('contact_followups', $this->queue->phaseMetrics());
    }

    public function testConcurrentManualRouteChangeDuringModelSkipsDirectFollowUp(): void
    {
        $host = 'choice-revision.de';
        $finding = $this->finding($host);
        $this->localContacts($host, [['channel'=>'email','value'=>'hello@'.$host]]);
        $routes = self::getContainer()->get(ContactRouteService::class);
        $this->contactModel(static function (array $input) use ($routes, $finding, $host): array {
            $routes->save($finding, ['mode'=>'manual','revision'=>'none','channel'=>'email','destination'=>'manual@'.$host]);
            return self::modelChoice($input, 0.95);
        });
        $this->queue->enqueue($finding, 3, ['web_microusd'=>0, 'hunter_credits'=>0]);
        $this->stepResearch();

        $this->queue->once();
        $details = $this->state($finding, 2, 'running')['details'];
        self::assertArrayNotHasKey('contactDispatch', $details);
        self::assertArrayNotHasKey('contactChoice', $details);
        self::assertArrayNotHasKey('contact_followups', $this->queue->phaseMetrics());
        self::assertSame('manual@'.$host, $routes->state($finding)['selected']['destination']);
    }

    public function testModelChoiceFollowUpHonorsFreshMxFailure(): void
    {
        $host = 'same-pass-no-mx.de';
        $finding = $this->finding($host);
        $this->localContacts($host, [['channel'=>'email','value'=>'hello@'.$host]]);
        $this->contactModel(static fn (array $input): array => self::modelChoice($input, 0.95));
        $this->queue->enqueue($finding, 3, ['web_microusd'=>0, 'hunter_credits'=>0]);
        $this->stepResearch();
        $dns = self::getContainer()->get(\App\Tests\Support\RecipientDnsFixture::class);
        // Prime a valid cached result before replacing the answer on the authoritative path.
        self::assertNull(self::getContainer()->get(EmailPreparationService::class)->recipientMx('hello@'.$host)['code']);
        $dns->answers[$host][DNS_MX] = [['target'=>'.']];
        $dns->beforeLookup = function () use ($finding): void {
            self::assertFalse($this->db->isTransactionActive());
            self::assertNotNull(self::getContainer()->get(ContactRouteService::class)->state($finding)['selected']);
        };

        $this->queue->once();
        $details = $this->state($finding, 2, 'waiting', 'contact_decision')['details'];
        self::assertSame('recipient_mx_null', $details['recipientMx']['code']);
        self::assertSame(1, $this->queue->phaseMetrics()['mx_count']);
        self::assertSame(1, $this->queue->phaseMetrics()['contact_followups']);
        self::assertSame(1, $this->contactChoiceHttp->getRequestsCount());
    }

    #[DataProvider('contactOverrideChannels')]
    public function testExistingCaseFormCanOverrideAnAutomaticContact(string $channel, string $output): void
    {
        $host = 'form-choice.de';
        $finding = $this->finding($host);
        $contact = $channel === 'web' ? 'https://'.$host.'/kontakt' : 'first@'.$host;
        $this->localContacts($host, [['channel'=>$channel,'value'=>$contact]]);
        $this->contactModel(static function (array $input): array {
            self::assertSame('de', $input['language']);
            return self::modelChoice($input, 0.95);
        });
        self::getContainer()->get(SettingsService::class)->save(['ai.round.writer'=>'dry-run']);
        $this->queue->enqueue($finding, 3);
        $this->stepResearch();
        $this->queue->once();
        $this->queue->once();
        $this->queue->once();
        $old = $this->state($finding, 3, 'running')['details'];
        self::assertSame($output, $old['output']);
        $session = new Session(new MockArraySessionStorage());
        $path = '/findings/'.$finding->getId().'?tab=contacts';
        $html = $this->workflowRequest($session, $path)->getContent();
        self::assertSame(1, preg_match('/data-contact-route-manual>\s*<input type="hidden" name="_token" value="([^"]+)"/', $html, $token));
        self::assertSame(303, $this->workflowRequest($session, '/findings/'.$finding->getId().'/contact-route', [
            '_token'=>html_entity_decode($token[1]), 'mode'=>'manual', 'revision'=>$old['contactRevision'],
            'channel'=>'email', 'destination'=>'manual@'.$host, 'tab'=>'contacts',
        ])->getStatusCode());
        $this->queue->once();
        $this->state($finding, 2, 'running');
        $this->queue->once();
        $this->queue->once();
        $new = $this->state($finding, 3, 'running')['details'];
        self::assertSame('email', $new['output']);
        self::assertNotSame($old['round'], $new['round']);
        self::assertSame('contact_changed', $this->db->fetchOne('SELECT state FROM ai_text_round WHERE id=?', [$old['round']]));
        self::assertSame('cancelled', $this->db->fetchOne('SELECT state FROM ai_text_job WHERE id=?', [$old['writer']]));
        self::assertStringContainsString('Manually overridden', $this->workflowRequest($session, $path)->getContent());
        self::assertSame(1, $this->contactChoiceHttp->getRequestsCount());
    }

    public function testUnprovenExternalDestinationHoldsWithoutModelDispatch(): void
    {
        // A freemail box on the contact page does not show whose box it is.
        $finding = $this->finding('foreign-contact.de');
        $this->localContacts('foreign-contact.de', [['channel'=>'email','value'=>'lbb-fixture-desk@gmail.com']]);
        $this->queue->enqueue($finding, 2);
        $this->stepResearch();
        $this->queue->once();
        $choice = $this->state($finding, 2, 'waiting', 'contact_decision')['details']['contactChoice'];
        self::assertSame('contact_choice_foreign', $choice['issue']);
        self::assertSame(['https://foreign-contact.de/kontakt'], $choice['reviewCandidates'][0]['sources']);
        self::assertSame(0, $this->contactChoiceHttp->getRequestsCount());

        // A same-site source still needs to identify the carrier of a foreign mailbox.
        $own = $this->finding('own-page.de');
        $this->localContacts('own-page.de', [['channel'=>'email','value'=>'administration@provider.example']]);
        $this->queue->enqueue($own, 2);
        $this->stepResearch();
        $research = $this->queue->current($own->getId())['details']['research'];
        $candidates = self::getContainer()->get(ContactSelection::class)->candidates($own, $research);
        self::assertFalse(array_values($candidates)[0]['usable']);

        // A mailbox the page lists for a customer's location is no provider contact.
        $location = $this->finding('parking-site.nl');
        $this->researchContact($location, 'security_txt', 'https://parking-site.nl/contact',
            [['channel'=>'email','value'=>'parking@university.example','quote'=>'Parkeren locatie Campus: parking@university.example']], ['local_page'=>'contact_page']);
        $locationCandidates = self::getContainer()->get(ContactSelection::class)->candidates($location, []);
        self::assertFalse(array_values($locationCandidates)[0]['usable']);

        // The site's /.well-known/security.txt redirects to the file of its agency: that file is the site's official channel.
        $referred = $this->finding('referred-site.nl');
        $this->researchContact($referred, 'security_txt', 'https://www.agency-example.nl/.well-known/security.txt',
            [['channel'=>'email','value'=>'mailto:tech@agency-example.nl']]);
        $referredCandidates = array_values(self::getContainer()->get(ContactSelection::class)->candidates($referred, []));
        self::assertTrue($referredCandidates[0]['official'] && $referredCandidates[0]['usable']);
        // Another domain's security.txt without the redirect from this host is no official channel.
        $other = $this->finding('unreferred-site.nl');
        $this->researchContact($other, 'ai_web', 'https://www.agency-example.nl/.well-known/security.txt',
            [['channel'=>'email','value'=>'tech@agency-example.nl']]);
        $otherCandidates = array_values(self::getContainer()->get(ContactSelection::class)->candidates($other, []));
        self::assertFalse($otherCandidates[0]['official'] ?? false);
    }

    public function testCarrierMailboxKeepsItsPageEvidenceThroughSelectionAndRouteSave(): void
    {
        $host = 'noordster.example';
        $address = 'info.noordster@kaderveld.example';
        $quote = 'Noordster is onderdeel van Stichting Kaderveld.';
        $finding = $this->finding($host);
        $http = new MockHttpClient(static function (string $method, string $url) use ($host, $address, $quote): MockResponse {
            return match ($url) {
                'https://'.$host.'/' => new MockResponse('<a href="/contact">Contact</a>', ['response_headers'=>['Content-Type: text/html']]),
                'https://'.$host.'/contact' => new MockResponse('<p>'.$quote.'</p><p><a href="mailto:'.$address.'">'.$address.'</a></p>',
                    ['response_headers'=>['Content-Type: text/html']]),
                default => new MockResponse('', ['http_code'=>404]),
            };
        });
        $this->securityOutcome = (new SecurityTxtProvider($http, new PublishedContactPage($http)))->discover($host);
        $this->contactModel(static function (array $input) use ($address, $quote): array {
            $candidate = $input['candidates'][0];
            self::assertSame($address, $candidate['address']);
            self::assertSame('parent', $candidate['role']);
            self::assertSame($quote, $candidate['origin']['mailboxEvidence']);
            return ['primary'=>self::modelContact($candidate) + ['rationale'=>'Published school carrier.'], 'alternatives'=>[], 'cc'=>[], 'confidence'=>0.93];
        });
        $this->queue->enqueue($finding, 2);
        $this->stepResearch();
        $this->queue->once();
        $this->queue->once();
        $primary = $this->state($finding, 2, 'done')['details']['contactChoice']['primary'];
        self::assertTrue($primary['usable']);
        $origin = ContactOrigin::forFinding($this->db, $finding->getId());
        self::assertSame('Stichting Kaderveld', $origin['mailboxOrgName']);
        self::assertSame('parent', $origin['mailboxRole']);
        self::assertSame($quote, $origin['mailboxEvidence']);
    }

    public function testLowConfidenceHoldsAndLegacyContactDecisionsCanBeRetried(): void
    {
        $finding = $this->finding('contact-retry.de');
        $this->localContacts('contact-retry.de', [['channel'=>'email','value'=>'info@contact-retry.de']]);
        $this->contactModel(static fn (array $input): array => self::modelChoice($input, 0.79));
        $run = $this->queue->enqueue($finding, 2);
        $this->stepResearch();
        $this->queue->once();
        $waiting = $this->state($finding, 2, 'waiting', 'contact_decision');
        self::assertSame('contact_choice_confidence', $waiting['details']['contactChoice']['issue']);
        self::assertNull(self::getContainer()->get(ContactRouteService::class)->state($finding)['selected']);

        $details = $waiting['details'];
        unset($details['contactChoice']);
        $this->db->update('disclosure_stage_run', ['details'=>ReportRoundCatalog::json($details)], ['id'=>$run['id']]);
        $this->contactModel(static fn (array $input): array => self::modelChoice($input, 0.8));
        $command = new \App\Command\DisclosureRetryCommand($this->queue, new UiTranslator('en'));
        (new \Symfony\Component\Console\Application())->add($command);
        $tester = new \Symfony\Component\Console\Tester\CommandTester($command);
        self::assertSame(0, $tester->execute(['--reason'=>'contact_decision','--dry-run'=>true], ['interactive'=>false]));
        self::assertStringContainsString('contact-retry.de', $tester->getDisplay());
        $this->state($finding, 2, 'waiting', 'contact_decision');
        $tester->setInputs(['y']);
        self::assertSame(0, $tester->execute(['--reason'=>'contact_decision']));
        self::assertSame($run['id'], $this->state($finding, 2, 'running')['id']);
        $this->queue->once();
        $this->queue->once();
        self::assertSame(0.8, $this->state($finding, 2, 'done')['details']['contactChoice']['confidence']);
        self::assertSame(1, $this->researchCalls);
    }

    public function testDecisionCapPreventsReservationAndProviderRequests(): void
    {
        $finding = $this->finding('choice-budget.de');
        $this->localContacts('choice-budget.de', [['channel'=>'email','value'=>'hello@choice-budget.de']]);
        $this->contactModel(static fn (array $input): array => self::modelChoice($input, 0.9), [ContactSelection::COST=>'1']);
        $this->queue->enqueue($finding, 2);
        $this->stepResearch();
        $this->queue->once();
        $this->state($finding, 2, 'blocked', 'contact_choice_cost');
        self::assertSame(0, $this->contactChoiceHttp->getRequestsCount());
        self::assertSame(0, (int)$this->db->fetchOne('SELECT COUNT(*) FROM disclosure_spend'));
    }

    public function testModelCannotSelectAnAddressOutsideItsEvidenceOrAddDefaultCc(): void
    {
        $candidates = [
            ['address'=>'hello@example.org','sourceRef'=>'first','channel'=>'email','role'=>''],
            ['address'=>'dev@example.org','sourceRef'=>'second','channel'=>'email','role'=>'Engineering'],
        ];
        $input = ['candidates'=>$candidates, 'allowCc'=>false];
        $choice = self::modelChoice($input, 0.9);
        $choice['cc'] = [self::modelContact($input['candidates'][1])];
        try {
            ContactSelection::validate($choice, $input);
            self::fail('CC must be opt-in.');
        } catch (\DomainException $error) {
            self::assertSame('Invalid CC for contact selection.', $error->getMessage());
        }
        $choice['cc'] = [];
        $choice['primary']['address'] = 'unguessed@example.org';
        $this->expectExceptionMessage('Contact selection did not match a proven candidate.');
        ContactSelection::validate($choice, $input);
    }

    private function localContacts(string $host, array $contacts): void
    {
        $this->securityOutcome = new ContactDiscoveryResult('found', 'https://'.$host.'/kontakt', $contacts,
            metadata:['local_page'=>'contact_page']);
    }

    private function researchContact(Finding $finding, string $provider, string $source, array $contacts, array $metadata = []): void
    {
        $binding = ContactDiscoveryService::bindingFor($this->db, $finding);
        $result = (new ContactDiscoveryResult('found', $source, $contacts, expires:(new \DateTimeImmutable('+7 days'))->format(DATE_ATOM), metadata:$metadata))->toArray();
        $this->db->insert('contact_discovery', [
            'id'=>(string) \Symfony\Component\Uid\Uuid::v7(), 'finding_id'=>$finding->getId(), 'provider'=>$provider,
            'result'=>ReportRoundCatalog::json($result + ['queried_domain'=>$binding['domain'], 'case_binding'=>$binding['fingerprint']]),
            'fetched_at'=>(new \DateTimeImmutable())->format('Y-m-d H:i:s'),
        ]);
    }

    private function contactModel(callable $respond, array $settings = []): void
    {
        $this->installCribrumRoute();
        self::getContainer()->get(SettingsService::class)->save($settings + [ContactSelection::ROUTE=>'fixture']);
        $this->contactChoiceHttp->setResponseFactory(function (string $method, string $url, array $options) use ($respond): MockResponse {
            self::assertFalse($this->db->isTransactionActive());
            self::assertSame(1, (int)$this->db->fetchOne('SELECT COUNT(*) FROM disclosure_spend WHERE contact_choice=1 AND charged IS NULL'));
            $body = json_decode($options['body'], true, flags: JSON_THROW_ON_ERROR);
            $input = json_decode($body['messages'][1]['content'], true, flags: JSON_THROW_ON_ERROR);
            return new MockResponse(ReportRoundCatalog::json([
                'model'=>'fixture-analysis', 'usage'=>['prompt_tokens'=>100,'completion_tokens'=>25],
                'choices'=>[['finish_reason'=>'stop','message'=>['role'=>'assistant','content'=>ReportRoundCatalog::json($respond($input))]]],
            ]));
        });
    }

    private static function modelContact(array $candidate): array
    {
        return array_intersect_key($candidate, array_flip(['address','channel','sourceRef']));
    }

    private static function modelChoice(array $input, float $confidence): array
    {
        return ['primary'=>self::modelContact($input['candidates'][0]) + ['rationale'=>'Published on the official contact page.'],
            'alternatives'=>[], 'cc'=>[], 'confidence'=>$confidence];
    }

    public function testLocalMarkersAndHostClaimsPreventDuplicateWork(): void
    {
        $foreign = $this->finding('busy.example.test');
        $this->queue->enqueue($foreign, 1);
        $this->stepResearch();
        $this->state($foreign, 1, 'done');
        $marked = $this->finding('marked.example.de');
        $this->queue->enqueue($marked, 1);
        $this->db->update('finding', ['private_notes'=>LegacySource::MARKER.'fixture]'], ['id'=>$marked->getId()]);
        $this->queue->once();
        $this->state($marked, 1, 'blocked', 'legacy_protected');
        $one = $this->finding('example.org');
        $lead = $this->queue->enqueue($one, 1);
        $this->queue->once();
        $other = self::getContainer()->get(FindingService::class)->createFinding('https://example.org/another', type:'unclassified',expectedEvidence:'FIXTURE');
        $this->entityManager->persist((new RetestRun())->setFinding($other)->setMode('browser')->setResult('still_vulnerable')
            ->setFinishedAt(new \DateTimeImmutable())->setRawResult(['proofContext'=>WorkerProofResolver::captureContext($other),'dialogEvents'=>[['message'=>'FIXTURE']]]));
        $this->entityManager->flush();
        self::getContainer()->get(FindingService::class)->assess($other,'confirmed');
        self::getContainer()->get(ReportProjectionService::class)->refresh($other);
        $bundled = $this->queue->enqueue($other, 1);
        self::assertSame($lead['id'], $bundled['id']);
        self::assertArrayHasKey($other->getId(), $bundled['details']['members']);
        self::assertSame(2, (int)$this->db->fetchOne('SELECT COUNT(*) FROM contact_research_job'));
    }

    public function testLocalCostCeilingStopsWebBeforeDispatch(): void
    {
        $finding = $this->finding('example.org');
        $this->queue->enqueue($finding, 1, ['web_microusd'=>1,'hunter_credits'=>1]);
        $this->queue->once();
        $this->research->once();
        $this->queue->once();
        self::assertSame(1, (int)$this->db->fetchOne('SELECT COUNT(*) FROM contact_research_job'));
        $this->state($finding, 1, 'blocked', 'research_budget');
    }

    public function testEarlyDeduplicationAndRegistrableDomainGrouping(): void
    {
        foreach (['fixture.co.uk', 'fixture.com.au'] as $domain) {
            $lead = $this->finding('www.'.$domain, path:'/initial?s=first');
            $duplicate = $this->finding('www.'.$domain, path:'/later?s=second');
            $otherParameter = $this->finding('www.'.$domain, path:'/initial?q=marker');
            $subdomain = $this->finding('shop.'.$domain);
            $differentType = $this->finding('www.'.$domain, path:'/initial?s=marker');
            $this->setSnapshotComponents($differentType, ['sqli_suspected']);
            $run = $this->queue->enqueue($lead, 2);
            $this->queue->enqueue($duplicate, 2);
            $blocked = $this->state($duplicate, 1, 'blocked', 'duplicate_finding');
            self::assertSame(['runId'=>$run['id'],'findingId'=>$lead->getId()], $blocked['details']['duplicateOf']);
            self::assertSame($run['id'], $this->queue->enqueue($otherParameter, 2)['id']);
            self::assertSame($run['id'], $this->queue->enqueue($subdomain, 2)['id']);
            self::assertSame($run['id'], $this->queue->enqueue($differentType, 2)['id']);
            self::assertSame([$otherParameter->getId(), $subdomain->getId(), $differentType->getId()],
                array_keys($this->queue->current($lead->getId())['details']['members']));
        }
        self::assertSame(2, (int)$this->db->fetchOne('SELECT COUNT(*) FROM disclosure_stage_run'));
    }

    public function testRegistrableDomainKeepsProvenDifferentOperatorsApart(): void
    {
        $directory = self::getContainer()->get(OperatorDirectory::class);
        $fixture = new OperatorFixture();
        $fixture->operator($directory, 'first-company', 'fixture.co.uk');
        $fixture->operator($directory, 'another-company', 'tenant.fixture.co.uk');
        $one = $this->queue->enqueue($this->finding('fixture.co.uk'), 2);
        $two = $this->queue->enqueue($this->finding('tenant.fixture.co.uk'), 2);
        self::assertNotSame($one['id'], $two['id']);
    }

    public function testLaterOperatorEvidenceSplitsAProvisionalDomainBundle(): void
    {
        $lead = $this->finding('fixture.co.uk');
        $member = $this->finding('tenant.fixture.co.uk');
        $leadRun = $this->queue->enqueue($lead, 2);
        self::assertSame($leadRun['id'], $this->queue->enqueue($member, 2)['id']);
        $directory = self::getContainer()->get(OperatorDirectory::class);
        $fixture = new OperatorFixture();
        $fixture->operator($directory, 'first-company', 'fixture.co.uk');
        $fixture->operator($directory, 'tenant-company', 'tenant.fixture.co.uk');
        self::getContainer()->get(ContactRouteService::class)->save($lead, [
            'mode'=>'manual','revision'=>'none','channel'=>'email','destination'=>'security@fixture.co.uk',
        ]);
        $this->queue->once();
        $this->queue->once();
        self::assertEmpty($this->state($lead, 2, 'done')['details']['members']);
        self::assertNotSame($leadRun['id'], $this->state($member, 1, 'running')['id']);
    }

    public function testUpgradedAutomaticSplitPreservesTheReactivatedMembersRejections(): void
    {
        $lead = $this->finding('fixture.co.uk');
        $member = $this->finding('tenant.fixture.co.uk');
        $leadRun = $this->queue->enqueue($lead, 2);
        self::assertSame($leadRun['id'], $this->queue->enqueue($member, 2)['id']);
        $memberRun = $this->legacyRun($member, $leadRun, 'blocked', 'merged_into');
        $fix = ['id'=>(string)Uuid::v7(), 'auditVersion'=>7, 'hint'=>'Revise the earlier draft.',
            'contentSha256'=>str_repeat('c', 64), 'at'=>time()];
        $prior = ['id'=>(string)Uuid::v7(), 'auditVersion'=>5, 'hint'=>'Revise the first draft.',
            'contentSha256'=>str_repeat('b', 64), 'at'=>time(), 'supersededAt'=>time()];
        $this->db->executeStatement("UPDATE disclosure_stage_run SET details=json_set(details,
            '$.externalFix',json(?),'$.externalFixHistory',json(?),'$.mergedInto',json(?)) WHERE id=?",
            [ReportRoundCatalog::json($fix), ReportRoundCatalog::json([$prior]),
                ReportRoundCatalog::json(['runId'=>$leadRun['id'], 'findingId'=>$lead->getId()]), $memberRun]);
        $oldHash = $this->seedHistoricalRejection(DisclosureStageQueue::decode(
            $this->db->fetchAssociative('SELECT * FROM disclosure_stage_run WHERE id=?', [$memberRun]),
        ));

        $this->assertAutomaticSplitKeepsRejections($lead, $member, $memberRun, $fix, $prior, $oldHash);
    }

    private function assertAutomaticSplitKeepsRejections(
        Finding $lead, Finding $member, string $memberRun, array $fix, array $prior, string $oldHash,
    ): void {
        $directory = self::getContainer()->get(OperatorDirectory::class);
        $fixture = new OperatorFixture();
        $fixture->operator($directory, 'first-company', 'fixture.co.uk');
        $fixture->operator($directory, 'tenant-company', 'tenant.fixture.co.uk');
        self::getContainer()->get(ContactRouteService::class)->save($lead, [
            'mode'=>'manual','revision'=>'none','channel'=>'email','destination'=>'security@fixture.co.uk',
        ]);
        $this->queue->once();
        $this->queue->once();
        self::assertEmpty($this->state($lead, 2, 'done')['details']['members']);
        $restored = $this->state($member, 1, 'running');
        self::assertSame($memberRun, $restored['id']);
        self::assertSame($fix, $restored['details']['externalFix']);
        self::assertSame([$prior], $restored['details']['externalFixHistory']);
        self::assertContains($oldHash, array_column(array_column($restored['history'], 'reviewDecision'), 'contentSha256'));
    }

    private function legacyRun(Finding $finding, array $template, string $state = 'running', ?string $reason = null): string
    {
        self::getContainer()->get(ContactWorklist::class)->add($finding->getId());
        $basis = $this->queue->basis($finding);
        $id = (string)Uuid::v7();
        $details = array_intersect_key($template['details'], array_flip(['budgetId','language','hunter','web','gmail','policyHash','operatorBasis']));
        $this->db->insert('disclosure_stage_run', [
            'id'=>$id,'finding_id'=>$finding->getId(),'basis'=>$basis['hash'],'stage'=>1,'target'=>$template['target'],
            'state'=>$state,'reason'=>$reason,'details'=>ReportRoundCatalog::json($details + ['snapshot'=>$basis['snapshot'],'coverage'=>'unchecked']),
            'history'=>'[]','updated_at'=>time(),
        ]);
        return $id;
    }

    public function testClaimConflictClassifiesDuplicateAndDistinctParametersBeforeWriter(): void
    {
        $lead = $this->finding('claims-fixture.nl');
        $run = $this->queue->enqueue($lead, 2);
        $this->queue->once();
        $duplicate = $this->finding('claims-fixture.nl', path:'/fixture?s=second');
        $duplicateId = $this->legacyRun($duplicate, $run);
        $member = $this->finding('claims-fixture.nl', path:'/fixture?q=marker');
        $memberId = $this->legacyRun($member, $run);
        $this->queue->once();
        $this->state($duplicate, 1, 'blocked', 'duplicate_finding');
        self::assertSame($lead->getId(), $this->queue->current($duplicate->getId())['details']['duplicateOf']['findingId']);
        self::assertSame('duplicate_finding', $this->db->fetchOne('SELECT reason FROM disclosure_stage_run WHERE id=?', [$duplicateId]));
        $this->queue->once();
        self::assertSame('merged_into', $this->db->fetchOne('SELECT reason FROM disclosure_stage_run WHERE id=?', [$memberId]));
        self::assertSame($run['id'], $this->queue->current($member->getId())['id']);
        self::assertSame(1, (int)$this->db->fetchOne('SELECT COUNT(*) FROM contact_research_job'));
        self::assertSame(0, $this->gmailCalls);
    }

    public function testClaimConflictMergeKeepsAllHashedReviewDecisions(): void
    {
        $host = 'claims-audit-fixture.nl';
        $lead = $this->finding($host);
        $run = $this->queue->enqueue($lead, 2);
        $this->queue->once();
        $member = $this->finding($host, path:'/fixture?q=marker');
        $id = $this->legacyRun($member, $run, 'blocked', 'claim_conflict');
        $rejections = [
            ['verdict'=>'fix', 'auditVersion'=>6, 'contentSha256'=>str_repeat('a', 64)],
            ['verdict'=>'fix', 'auditVersion'=>7, 'contentSha256'=>str_repeat('b', 64)],
        ];
        $this->db->update('disclosure_stage_run', [
            'history'=>ReportRoundCatalog::json(array_map(static fn (array $decision): array => ['reviewDecision'=>$decision], $rejections)),
        ], ['id'=>$id]);
        $preview = $this->queue->pilotRetryPreview('claim_conflict', $host);
        self::assertSame('member', $preview[$id]['action']);
        self::assertSame(1, $this->queue->retryPilot('claim_conflict', $preview, $host));

        $bundle = $this->queue->current($member->getId());
        self::assertSame($run['id'], $bundle['id']);
        foreach ($rejections as $decision) self::assertContains($decision, $bundle['details']['externalFixHistory']);
    }

    public function testClaimConflictRecheckUsesOnlySnapshotCandidates(): void
    {
        $host = 'claim-snapshot.example.org';
        $lead = $this->finding($host);
        $run = $this->queue->enqueue($lead, 2);
        $this->queue->once();
        $member = $this->finding($host, path:'/fixture?q=marker');
        $memberId = $this->legacyRun($member, $run);
        $outside = $this->finding('unrelated-claim.example.net');
        $outsideId = $this->legacyRun($outside, $run);
        $guard = self::getContainer()->get(DisclosureStageGuard::class);
        self::assertNull($guard->reserve($this->queue->current($outside->getId()), $outside->getDomain()->getHostname())['reason']);

        $candidate = $this->queue->current($member->getId()) + ['hostname'=>$host];
        $snapshot = (new \ReflectionMethod(DisclosureStageQueue::class, 'claimSnapshot'))->invoke($this->queue, $candidate);
        self::assertSame([$run['id']], $snapshot['reservation']['active']);
        $outsideDetails = $this->db->fetchOne('SELECT details FROM disclosure_stage_run WHERE id=?', [$outsideId]);
        // An inventory scan through this newer row would fail. Its claim is also outside the snapshot's resource keys.
        $this->db->update('disclosure_stage_run', ['details'=>'invalid JSON'], ['id'=>$outsideId]);
        $step = new \ReflectionMethod(DisclosureStageQueue::class, 'step');
        try {
            $this->db->transactional(fn (): ?array => $step->invoke($this->queue, $candidate, [], [], $snapshot,
                ['platform'=>null, 'hold'=>null]));
        } finally {
            $this->db->update('disclosure_stage_run', ['details'=>$outsideDetails], ['id'=>$outsideId]);
        }
        self::assertSame('merged_into', $this->db->fetchOne('SELECT reason FROM disclosure_stage_run WHERE id=?', [$memberId]));
        self::assertSame($run['id'], $this->queue->current($member->getId())['id']);
        self::assertGreaterThan(0, (int)$this->db->fetchOne('SELECT COUNT(*) FROM pipeline_claim WHERE item_id=? AND released_at IS NULL', [$outsideId]));
    }

    public function testClaimSnapshotReleasesTheRunSupersededByMembership(): void
    {
        $host = 'claim-superseded.example.org';
        $lead = $this->finding($host);
        $obsolete = $this->queue->enqueue($lead, 2);
        $guard = self::getContainer()->get(DisclosureStageGuard::class);
        self::assertNull($guard->reserve($obsolete, $host)['reason']);

        $newLead = $this->finding($host, path:'/fixture?q=marker');
        $newId = $this->legacyRun($newLead, $obsolete);
        $run = $this->queue->current($newLead->getId());
        $this->db->update('disclosure_stage_run', ['details'=>ReportRoundCatalog::json($run['details']
            + ['members'=>[$lead->getId()=>$obsolete['basis']]])], ['id'=>$newId]);
        $run = $this->queue->current($newLead->getId());
        $snapshot = $guard->reservationCandidates($run, $host);
        self::assertSame([$obsolete['id']], $snapshot['inactive']);
        self::assertNull($this->db->transactional(fn (): ?string => $guard->reserve($run, $host, $snapshot)['reason']));
        self::assertSame(0, (int)$this->db->fetchOne('SELECT COUNT(*) FROM pipeline_claim WHERE item_id=? AND released_at IS NULL', [$obsolete['id']]));
        self::assertSame($newId, $this->db->fetchOne("SELECT item_id FROM pipeline_claim WHERE resource_key=? AND released_at IS NULL", ['host:'.$host]));
    }

    public function testClaimConflictRetryPreviewsThenRedraftsAndReleasesStaleClaims(): void
    {
        $lead = $this->finding('redraft-fixture.nl');
        self::getContainer()->get(SettingsService::class)->save(['ai.round.writer'=>'dry-run']);
        $this->contacts = [['channel'=>'email','value'=>'security@redraft-fixture.nl']];
        $run = $this->queue->enqueue($lead, 3);
        $this->stepResearch();
        $this->queue->once();
        $this->queue->once();
        $this->queue->change($lead->getId(), 'hold');
        $written = $this->state($lead, 3, 'waiting', 'held');
        $member = $this->finding('redraft-fixture.nl', path:'/fixture?q=marker');
        $memberId = $this->legacyRun($member, $run, 'blocked', 'claim_conflict');
        $duplicate = $this->finding('redraft-fixture.nl', path:'/fixture?s=second');
        $duplicateId = $this->legacyRun($duplicate, $run, 'blocked', 'claim_conflict');
        $stale = $this->finding('stale-fixture.nl');
        $staleRun = $this->queue->enqueue($stale, 1);
        $guard = self::getContainer()->get(DisclosureStageGuard::class);
        self::assertNull($guard->reserve($staleRun, 'stale-fixture.nl')['reason']);
        $this->db->update('disclosure_stage_run', ['state'=>'blocked','reason'=>'stale'], ['id'=>$staleRun['id']]);
        $resume = $this->finding('stale-fixture.nl', path:'/fixture?q=marker');
        $resumeId = $this->legacyRun($resume, $staleRun, 'blocked', 'claim_conflict');
        $rejectedHash = $this->seedHistoricalRejection($this->queue->current($resume->getId()));
        $preview = $this->queue->pilotRetryPreview('claim_conflict');
        self::assertSame('redraft', $preview[$memberId]['action']);
        self::assertSame('duplicate_finding', $preview[$duplicateId]['action']);
        self::assertSame('resumed', $preview[$resumeId]['action']);
        self::assertSame('claim_conflict', $this->db->fetchOne('SELECT reason FROM disclosure_stage_run WHERE id=?', [$memberId]));
        self::assertSame(3, $this->queue->retryPilot('claim_conflict', $preview));
        $redraft = $this->state($lead, 3, 'running');
        self::assertSame($written['details']['writer'], $redraft['details']['redraftOf']);
        self::assertArrayNotHasKey('round', $redraft['details']);
        self::assertSame('superseded', $this->db->fetchOne('SELECT state FROM ai_text_round WHERE id=?', [$written['details']['round']]));
        self::assertArrayHasKey($member->getId(), $redraft['details']['members']);
        $another = $this->finding('redraft-fixture.nl', path:'/fixture?sort=marker');
        self::assertSame($run['id'], $this->queue->enqueue($another, 3)['id']);
        self::assertSame($written['details']['writer'], $this->queue->current($another->getId())['details']['redraftOf']);
        $resumed = $this->state($resume, 1, 'running');
        self::assertSame($rejectedHash, $resumed['details']['externalFix']['contentSha256']);
        self::assertSame(0, (int)$this->db->fetchOne('SELECT COUNT(*) FROM pipeline_claim WHERE item_id=? AND released_at IS NULL', [$staleRun['id']]));
        self::assertGreaterThan(0, (int)$this->db->fetchOne('SELECT COUNT(*) FROM pipeline_claim WHERE item_id=? AND released_at IS NULL', [$run['id']]));
    }

    public function testClaimConflictRetryLeavesAConcurrentlyClosedCaseAlone(): void
    {
        $host = 'retry-fence-fixture.nl';
        $lead = $this->finding($host);
        $run = $this->queue->enqueue($lead, 2);
        self::assertNull(self::getContainer()->get(DisclosureStageGuard::class)->reserve($run, $host)['reason']);
        $member = $this->finding($host, path:'/fixture');
        $id = $this->legacyRun($member, $run, 'blocked', 'claim_conflict');
        $preview = $this->queue->pilotRetryPreview('claim_conflict');
        self::assertSame('member', $preview[$id]['action']);

        $other = \Doctrine\DBAL\DriverManager::getConnection(['driver'=>'pdo_sqlite', 'path'=>APP_TEST_ROOT.'/database.sqlite']);
        try {
            $this->observeSql(static function (string $message, array $context) use ($other, $member): void {
                if (($context['sql'] ?? '') === 'BEGIN IMMEDIATE') {
                    $other->update('finding', ['review_state'=>'confirmed_fixed'], ['id'=>$member->getId()]);
                }
            }, fn () => self::assertSame(0, $this->queue->retryPilot('claim_conflict', $preview)));
        } finally {
            $other->close();
        }
        self::assertSame('confirmed_fixed', $this->db->fetchOne('SELECT review_state FROM finding WHERE id=?', [$member->getId()]));
        self::assertSame('claim_conflict', $this->db->fetchOne('SELECT reason FROM disclosure_stage_run WHERE id=?', [$id]));
        self::assertEmpty($this->queue->current($lead->getId())['details']['members'] ?? []);
    }

    #[TestWith([null])]
    #[TestWith(['en'])]
    #[TestWith(['de'])]
    public function testSharedMailboxBundlesBeforeWriterAndKeepsOneSiteSectionEach(?string $slotLanguage): void
    {
        $container = self::getContainer();
        $texts = [];
        if ($slotLanguage !== null) {
            $this->migrate('20261127110000');
            $profiles = $this->installTechnicalSlotProfile();
            $slotProfile = $profiles->defaultSelection()['id'];
            foreach (['xss_cause', 'xss_remediation', 'xss_owasp_intro', 'xss_impact'] as $slot) {
                $texts[$slot] = "SYNTHETIC_BUNDLE_{$slotLanguage}_{$slot}.";
                $profiles->setTechnicalSlot($slotProfile, $slot, $slotLanguage, $texts[$slot], false);
            }
        }
        $container->get(SettingsService::class)->save(['ai.round.writer'=>'dry-run']);
        $route = $container->get(ContactRouteService::class);
        $lead = $this->finding('first-fixture.nl');
        $member = $this->finding('second-fixture.nl', path:'/fixture?q=marker');
        $choice = ['mode'=>'manual','revision'=>'none','channel'=>'email','destination'=>'security@agency.invalid'];
        $published = (string)Uuid::v7();
        $this->db->insert('contact_discovery', [
            'id'=>$published,'finding_id'=>$lead->getId(),'provider'=>'security_txt',
            'result'=>ReportRoundCatalog::json(['status'=>'found','source'=>'https://first-fixture.nl/.well-known/security.txt',
                'contacts'=>[['channel'=>'email','value'=>$choice['destination']]]]),'fetched_at'=>date('Y-m-d H:i:s'),
        ]);
        $route->save($lead, ['mode'=>'suggestion','revision'=>'none','attempt_id'=>$published,'contact_index'=>'0']);
        $route->save($member, $choice);
        $container->get(SettingsService::class)->save(['ai.round.reviewer'=>'dry-run']);
        $rule = $slotLanguage === null ? null : ['language'=>$slotLanguage];
        $a = $this->queue->enqueue($lead, 5, $rule);
        $b = $this->queue->enqueue($member, 5, $rule);
        $this->queue->once();
        $this->queue->once();
        $this->queue->once();
        self::assertSame('merged_into', $this->db->fetchOne('SELECT reason FROM disclosure_stage_run WHERE id=?', [$b['id']]));
        self::assertSame(0, (int)$this->db->fetchOne('SELECT COUNT(*) FROM ai_text_round'));
        $this->queue->once();
        $duplicate = $this->finding('second-fixture.nl', path:'/another?q=marker');
        $duplicateId = $this->legacyRun($duplicate, $a, 'blocked', 'claim_conflict');
        $preview = $this->queue->pilotRetryPreview('claim_conflict');
        self::assertSame('duplicate_finding', $preview[$duplicateId]['action']);
        self::assertSame($member->getId(), $preview[$duplicateId]['duplicates'][$duplicate->getId()]['findingId']);
        $container->get(ReportRoundWorker::class)->once();
        $this->queue->once();
        $run = $this->state($member, 4, 'running');
        self::assertSame($a['id'], $run['id']);
        $draft = $container->get(CaseEmailQueue::class)->draft($lead, $run['details']['round'], $run['details']['writer'], withLintContext:true);
        $de = $slotLanguage === 'de';
        self::assertSame($de ? 'Sicherheitsmeldung: mehrere Befunde auf first-fixture.nl, second-fixture.nl'
            : 'Security report: multiple findings on first-fixture.nl, second-fixture.nl', $draft['subject']);
        self::assertStringContainsString($de ? 'folgenden Websites' : 'for the following websites', $draft['body']);
        $heading = $de ? 'Website:' : 'Site:';
        self::assertSame(1, substr_count($draft['body'], $heading.' first-fixture.nl'));
        self::assertSame(1, substr_count($draft['body'], $heading.' second-fixture.nl'));
        self::assertStringContainsString($de ? 'Betroffen ist der Parameter „q“.' : 'The issue affects the parameter “q”.', $draft['body']);
        foreach ($texts as $text) self::assertSame(1, substr_count($draft['body'], $text));
        if ($texts !== []) {
            self::assertLessThan(strpos($draft['body'], $heading), strpos($draft['body'], $texts['xss_impact']));
            self::assertStringContainsString(implode("\n\n", [$texts['xss_cause'], $texts['xss_remediation'],
                $texts['xss_owasp_intro'], EmailPreparationService::OWASP_XSS]), $draft['body']);
            self::assertSame($a['details']['writingProfileRevision'], $draft['profile_revision']);
        }
        $this->queue->once();
        $this->approveDisclosureReview($container->get(ReportRoundWorker::class), 2);
        $this->queue->once();
        $this->queue->once();
        $ready = $this->state($member, 5, 'waiting', 'gmail_ready');
        $this->assertEmailLintCommandReads('first-fixture.nl', 'ready');
        self::assertSame(1, (int)$this->db->fetchOne('SELECT COUNT(*) FROM ai_text_round'));
        if ($texts === []) return;

        $snapshot = new CommandTester(new StageGmailAuditSnapshotCommand($this->queue));
        $scope = ['--host'=>'first-fixture.nl', '--run-id'=>$ready['id']];
        self::assertSame(0, $snapshot->execute($scope), $snapshot->getDisplay());
        $original = json_decode($snapshot->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        $check = $original['slot_check'];
        self::assertTrue($check['matches_active_revision']);
        self::assertSame($draft['profile_revision'], $check['profile_revision']);
        self::assertSame(['profile', 'profile', 'profile', 'profile'], array_column($check['slots'], 'variant'));
        self::assertSame([true, true, true, true], array_column($check['slots'], 'present'));
        self::assertStringNotContainsString('SYNTHETIC_BUNDLE_', $snapshot->getDisplay());

        $styles = $container->get(ReportWritingStyle::class);
        $previous = $styles->grantDefault();
        self::assertStringNotContainsString('SYNTHETIC_BUNDLE_', ReportRoundCatalog::json($styles->forWorker($previous)));

        $probe = new CommandTester(new DisclosureReviewProbeCommand($this->db, $container->get(FindingRepository::class),
            $container->get(CaseEmailQueue::class), $container->get(ReportRoundCatalog::class), new ReportRoundAdapter(new MockHttpClient()), $styles));
        $edited = APP_TEST_ROOT.'/probe-edited-body.txt';
        file_put_contents($edited, str_replace($texts['xss_cause']."\n\n", '', $draft['body']));
        $probeOptions = ['--host'=>'first-fixture.nl', '--show-input'=>true, '--body-file'=>$edited];
        self::assertSame(0, $probe->execute($probeOptions));
        $display = $probe->getDisplay();
        $probeInput = json_decode(substr($display, strpos($display, "\n{") + 1), true, flags: JSON_THROW_ON_ERROR);
        self::assertFalse($probeInput['slot_check']['slots']['xss_cause']['present']);
        self::assertTrue($probeInput['slot_check']['slots']['xss_remediation']['present']);
        self::assertTrue($probeInput['slot_check']['matches_active_revision']);

        $profiles->setDefault('builtin', 1, $profiles->defaultSelection()['revision']);
        self::assertSame(0, $snapshot->execute($scope));
        $switched = json_decode($snapshot->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        self::assertFalse($switched['slot_check']['matches_active_revision']);
        self::assertSame($original['review_hash'], $switched['review_hash']);
        self::assertTrue($profiles->isActiveRevision($check['profile_revision']));
        $profiles->setDefault($slotProfile, $previous['revision'], $profiles->defaultSelection()['revision']);

        // The same text can be explicitly approved again, producing a new revision even with identical bytes.
        $profiles->setTechnicalSlot($slotProfile, 'xss_cause', $slotLanguage, $texts['xss_cause'], false);
        $next = $styles->grantDefault();
        self::assertSame($previous['hash'], $next['hash']);
        self::assertNotSame($previous['projection'], $next['projection']);
        self::assertNull($styles->forWorker($previous));
        self::assertNotSame($a['details']['policyHash'], $this->queue->enqueue($this->finding('different-fixture.nl'), 5, $rule)['details']['policyHash']);

        self::assertSame(0, $snapshot->execute($scope), $snapshot->getDisplay());
        $historical = json_decode($snapshot->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        self::assertFalse($historical['slot_check']['matches_active_revision']);
        self::assertSame($original['review_hash'], $historical['review_hash']);
        self::assertSame($original['content_sha256'], $historical['content_sha256']);
        $sameText = array_replace($draft, ['profile_revision'=>ReportWritingStyle::revisionIdentity($next)]);
        self::assertNotSame(DisclosureStageQueue::reviewHash($draft), DisclosureStageQueue::reviewHash($sameText));
        self::assertSame(1, $probe->execute($probeOptions));
        self::assertStringContainsString('config_changed', $probe->getDisplay());
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testWriterStartRebindsTheEnqueuedPolicyToTheRenderedRevision(bool $switchDefault): void
    {
        $profiles = $this->installTechnicalSlotProfile();
        $id = $profiles->defaultSelection()['id'];
        $before = 'Synthetic earlier slot.';
        $after = 'Synthetic later slot.';
        $profiles->setTechnicalSlot($id, 'xss_cause', 'en', $before, false);
        $container = self::getContainer();
        $container->get(SettingsService::class)->save(['ai.round.writer'=>'dry-run', 'ai.round.reviewer'=>'dry-run']);
        $finding = $this->finding('revision-binding.example.org');
        $this->contacts = [['channel'=>'email', 'value'=>'security@revision-binding.example.org']];
        $enqueued = $this->queue->enqueue($finding, 5)['details'];
        if ($switchDefault) {
            $profiles->setDefault('builtin', 1, $profiles->defaultSelection()['revision']);
        } else {
            $profiles->setTechnicalSlot($id, 'xss_cause', 'en', $after, false);
        }
        $active = ReportWritingStyle::revisionIdentity($profiles->get($profiles->defaultSelection()['id']));
        self::assertNotSame($enqueued['writingProfileRevision'], $active);
        $this->stepResearch();
        $this->queue->once();
        $this->queue->once();
        $details = $this->queue->current($finding->getId())['details'];
        self::assertSame($enqueued['writingProfileRevision'], $details['enqueuedWritingProfileRevision']);
        self::assertSame($active, $details['writingProfileRevision']);
        self::assertSame(hash('sha256', ReportRoundCatalog::json([
            'enqueuedPolicyHash'=>$enqueued['policyHash'], 'writingProfileRevision'=>$active,
        ])), $details['policyHash']);
        $worker = $container->get(ReportRoundWorker::class);
        self::assertSame('done', $worker->once()['state']);
        $draft = $container->get(CaseEmailQueue::class)->draft($finding, $details['round'], $details['writer'], withReviewMembers: true);
        self::assertSame($active, $draft['profile_revision']);
        self::assertTrue($draft['slot_check']['matches_active_revision']);
        self::assertStringNotContainsString($before, $draft['body']);
        self::assertSame(!$switchDefault, str_contains($draft['body'], $after));
        $this->queue->once();
        $this->queue->once();
        $review = $this->queue->current($finding->getId())['details']['review'];
        $config = json_decode((string)$this->db->fetchOne('SELECT config FROM ai_text_job WHERE id=?', [$review]), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(DisclosureStageQueue::reviewHash($draft), $config['disclosureHash']);
        $old = array_replace($draft, ['profile_revision'=>$enqueued['writingProfileRevision']]);
        self::assertNotSame(DisclosureStageQueue::reviewHash($old), $config['disclosureHash']);
        if (!$switchDefault) {
            $profiles->setTechnicalSlot($id, 'xss_cause', 'en', $before, false);
            self::assertNull($worker->claim());
            self::assertSame('config_changed', $this->db->fetchOne('SELECT state FROM ai_text_job WHERE id=?', [$review]));
        }
    }

    private function installTechnicalSlotProfile(): EmailWritingProfileService
    {
        foreach (['20261124010000', '20261124090000', '20261124110000', '20261125120808'] as $version) {
            $this->migrate($version);
        }
        $profiles = self::getContainer()->get(EmailWritingProfileService::class);
        $profile = $profiles->save(['action'=>'create', 'name'=>'Synthetic technical slots']);
        $profiles->setDefault($profile['id'], $profile['revision'], $profiles->defaultSelection()['revision']);
        return $profiles;
    }

    public function testContactChoiceBundleRequiresAnExternalAuditAfterMemberRejections(): void
    {
        $container = self::getContainer();
        $container->get(SettingsService::class)->save(['ai.round.writer'=>'dry-run', 'ai.round.reviewer'=>'dry-run']);
        $host = 'contact-audit-lead.nl';
        $lead = $this->finding($host);
        $member = $this->finding('contact-audit-member.nl', path:'/fixture?q=marker');
        $nested = $this->finding('contact-audit-nested.nl', path:'/fixture?sort=marker');
        $this->publishManualBundleMailbox($lead);
        $this->publishManualBundleMailbox($member);
        $this->publishManualBundleMailbox($nested);
        $a = $this->queue->enqueue($lead, 5);
        $b = $this->queue->enqueue($member, 5);
        $c = $this->queue->enqueue($nested, 5);
        $hash = $this->seedHistoricalRejection($b);
        $nestedFix = ['id'=>(string) Uuid::v7(), 'hint'=>'Revise the nested member draft.', 'auditVersion'=>5,
            'contentSha256'=>str_repeat('b', 64), 'at'=>time(), 'supersededAt'=>time()];
        $this->db->update('disclosure_stage_run', [
            'details'=>ReportRoundCatalog::json($b['details'] + ['members'=>[$nested->getId()=>$c['basis']]]),
        ], ['id'=>$b['id']]);
        $this->db->update('disclosure_stage_run', ['state'=>'blocked', 'reason'=>'merged_into',
            'details'=>ReportRoundCatalog::json($c['details'] + ['externalFixHistory'=>[$nestedFix],
                'mergedInto'=>['runId'=>$b['id'], 'findingId'=>$member->getId()]]),
        ], ['id'=>$c['id']]);

        for ($step = 0; $step < 4; ++$step) $this->queue->once();
        $worker = $container->get(ReportRoundWorker::class);
        self::assertSame('done', $worker->once()['state'] ?? null);
        $this->queue->once();
        $this->queue->once();
        $this->approveDisclosureReview($worker, 3);
        $this->queue->once();
        $this->queue->once();

        $held = $this->state($lead, 5, 'waiting', 'external_fix_open');
        self::assertSame($a['id'], $held['id']);
        self::assertSame($held['id'], $this->queue->current($member->getId())['id']);
        self::assertSame($held['id'], $this->queue->current($nested->getId())['id']);
        self::assertContains($hash, array_column($held['details']['externalFixHistory'], 'contentSha256'));
        self::assertContains($nestedFix, $held['details']['externalFixHistory']);
        self::assertArrayNotHasKey('gmailApproved', $held['details']);
        self::assertSame(0, $this->gmailCalls);
        try {
            $this->queue->change($lead->getId(), 'gmail');
            self::fail('A local review must not approve a new bundle after a rejection.');
        } catch (\DomainException $error) {
            self::assertSame('external_fix_open', $error->getMessage());
        }
        $audit = $this->queue->gmailAuditSnapshot($host, $a['id']);
        self::assertSame('external_fix_open', $audit['status']);
        self::assertNotSame($hash, $audit['content_sha256']);
        $approved = new CommandTester(new StageGmailApproveExactCommand($this->queue));
        self::assertSame(0, $approved->execute(['--host'=>$host, '--run-id'=>$a['id'], '--content-sha256'=>$audit['content_sha256'],
            '--audit-version'=>'7', '--revision'=>$audit['revision'], '--route-evidence-sha256'=>$audit['route_evidence_sha256'], '--yes'=>true]),
            $approved->getDisplay());
        $this->queue->once();
        $this->state($lead, 5, 'done');
        self::assertSame(1, $this->gmailCalls);
    }

    #[TestWith(['history'])]
    #[TestWith(['externalFix'])]
    #[TestWith(['externalFixHistory'])]
    public function testUpgradedBundleGmailApprovalReadsMemberRejections(string $record): void
    {
        $container = self::getContainer();
        $container->get(SettingsService::class)->save(['ai.round.writer'=>'dry-run', 'ai.round.reviewer'=>'dry-run']);
        $host = 'contact-audit-lead.nl';
        $lead = $this->finding($host);
        $member = $this->finding('contact-audit-member.nl', path:'/fixture?q=marker');
        $this->publishManualBundleMailbox($lead);
        $this->publishManualBundleMailbox($member);
        $this->queue->enqueue($lead, 5);
        $source = $this->queue->enqueue($member, 5);
        for ($step = 0; $step < 4; ++$step) $this->queue->once();
        $worker = $container->get(ReportRoundWorker::class);
        self::assertSame('done', $worker->once()['state'] ?? null);
        $this->queue->once();
        $this->queue->once();
        $this->approveDisclosureReview($worker, 2);
        $this->queue->once();
        $this->queue->once();

        // 741f10c left the rejection on the member row when it merged the bundle.
        if ($record === 'history') {
            $this->seedHistoricalRejection(DisclosureStageQueue::decode(
                $this->db->fetchAssociative('SELECT * FROM disclosure_stage_run WHERE id=?', [$source['id']]),
            ));
        } else {
            $fix = ['id'=>(string)Uuid::v7(), 'auditVersion'=>6, 'hint'=>'Revise the earlier draft.',
                'contentSha256'=>str_repeat('a', 64), 'at'=>time()];
            $value = $record === 'externalFix' ? $fix : [$fix + ['supersededAt'=>time()]];
            $this->db->executeStatement('UPDATE disclosure_stage_run SET details=json_set(details,?,json(?)) WHERE id=?',
                ['$.'.$record, ReportRoundCatalog::json($value), $source['id']]);
        }

        $this->assertUpgradedBundleGmailApprovalRequiresAudit($lead);
    }

    private function assertUpgradedBundleGmailApprovalRequiresAudit(Finding $lead): void
    {
        $id = $lead->getId();
        $host = $lead->getDomain()->getHostname();
        $ready = $this->state($lead, 5, 'waiting', 'gmail_ready');
        self::assertArrayNotHasKey('externalFix', $ready['details']);
        self::assertArrayNotHasKey('externalFixHistory', $ready['details']);
        try {
            $this->queue->change($id, 'gmail', revision: DisclosureStageQueue::revision($ready));
            self::fail('The upgraded bundle requires an audit for its current draft.');
        } catch (\DomainException $error) {
            self::assertSame('external_fix_open', $error->getMessage());
        }
        self::assertSame($ready, $this->queue->current($id));
        self::assertSame(0, $this->gmailCalls);

        $audit = $this->queue->gmailAuditSnapshot($host, $ready['id']);
        self::assertSame('external_fix_open', $audit['status']);
        $approve = new CommandTester(new StageGmailApproveExactCommand($this->queue));
        $args = ['--host'=>$host, '--run-id'=>$ready['id'], '--content-sha256'=>$audit['content_sha256'],
            '--revision'=>$audit['revision'], '--route-evidence-sha256'=>$audit['route_evidence_sha256'], '--yes'=>true];
        self::assertSame(1, $approve->execute($args + ['--audit-version'=>'6']));
        self::assertStringContainsString('external_fix_open', $approve->getDisplay());
        self::assertSame(0, $approve->execute($args + ['--audit-version'=>'7']), $approve->getDisplay());
        $this->queue->once();
        $this->state($lead, 5, 'done');
        self::assertSame(1, $this->gmailCalls);
    }

    public function testFollowUpAndSentMailboxGroupRemainSeparate(): void
    {
        $sent = $this->findingWithGmailDraft('already-sent-fixture.nl');
        $prior = $this->queue->current($sent->getId());
        $this->db->update('gmail_draft_follow_up', ['status'=>'sent'], ['finding_id'=>$sent->getId()]);
        $new = $this->finding('shop.already-sent-fixture.nl');
        $followUp = $this->queue->enqueue($new, 5);
        self::assertSame('follow_up_contact', $followUp['reason']);
        self::assertSame($prior['id'], $followUp['details']['followUpOf']);
        $other = $this->finding('other-sent-fixture.nl');
        self::getContainer()->get(ContactRouteService::class)->save($other, [
            'mode'=>'manual','revision'=>'none','channel'=>'email','destination'=>'security@already-sent-fixture.nl',
        ]);
        $run = $this->queue->enqueue($other, 3);
        $preview = $this->queue->bundleMailboxesPreview();
        self::assertSame([], $preview['groups']);
        self::assertSame([$prior['id']=>'already-sent-fixture.nl'], $preview['sent'][$run['id']]['sent']);
        $this->queue->once();
        $this->queue->once();
        self::assertSame($prior['id'], $this->state($other, 2, 'blocked', 'follow_up_contact')['details']['followUpOf']);
        self::assertSame(1, $this->gmailCalls);
    }

    public function testMailboxCommandKeepsVerifiedDraftsAndQueuesLeadReplacement(): void
    {
        $mailbox = 'security@agency.invalid';
        $lead = $this->findingWithGmailDraft('first-draft-fixture.nl', $mailbox);
        $member = $this->findingWithGmailDraft('second-draft-fixture.nl', $mailbox);
        $old = $this->queue->current($lead->getId());
        $source = $this->queue->current($member->getId());
        $app = new \Symfony\Component\Console\Application();
        $command = new \App\Command\DisclosureBundleMailboxesCommand($this->queue);
        $app->add($command);
        $tester = new \Symfony\Component\Console\Tester\CommandTester($command);
        self::assertSame(0, $tester->execute(['--dry-run'=>true,'--host'=>['second-draft-fixture.nl']]));
        self::assertStringContainsString('Läufe vorher 2 / nachher 1', $tester->getDisplay());
        self::assertStringContainsString('Betroffene Gmail-Entwürfe 2', $tester->getDisplay());
        self::assertSame($source['id'], $this->queue->current($member->getId())['id']);
        $tester->setInputs(['j']);
        self::assertSame(0, $tester->execute(['--host'=>['second-draft-fixture.nl']]));
        $replacement = $this->state($lead, 3, 'running');
        self::assertSame($old['id'], $replacement['id']);
        self::assertSame($old['details']['writer'], $replacement['details']['redraftOf']);
        self::assertSame('draft-1', $replacement['details']['replaceOf']['draftId']);
        self::assertSame('merged_into', $this->db->fetchOne('SELECT reason FROM disclosure_stage_run WHERE id=?', [$source['id']]));
        self::assertSame([], $this->gmailDeletions);
        $this->reviewReplacement($lead, true);
        $deletion = $this->queue->gmailDeletionPreview(['second-draft-fixture.nl'])[0];
        self::assertSame('draft-2', $deletion['draftId']);
        $held = $this->queue->deleteGmailDraft($deletion['id'], $deletion['revision'], 'review_decision', $deletion['runId']);
        self::assertSame(['job'=>$source['id'],'state'=>'waiting','reason'=>'auto_mutations_disabled'], $held);
        self::assertSame([], $this->gmailDeletions);
        self::assertSame('waiting', $this->db->fetchOne('SELECT state FROM disclosure_stage_run WHERE id=?', [$source['id']]));
        self::assertSame($old['id'], $this->queue->current($member->getId())['id']);

        $settings = self::getContainer()->get(SettingsService::class);
        $settings->save(['gmail.auto_mutations'=>'1']);
        $deletion = $this->queue->gmailDeletionPreview(['second-draft-fixture.nl'])[0];
        $this->gmailDeleteError = 'auto_mutations_disabled';
        self::assertSame($held, $this->queue->deleteGmailDraft(
            $deletion['id'], $deletion['revision'], 'review_decision', $deletion['runId'],
        ));
        self::assertSame('auto', $this->gmailDeletions[0]['origin']);
        $deletion = $this->queue->gmailDeletionPreview(['second-draft-fixture.nl'])[0];
        self::assertNull($deletion['pendingTarget']);
        self::assertSame('auto_mutations_disabled', $deletion['pauseReason']);
        self::assertSame('draft', $this->db->fetchOne('SELECT status FROM gmail_draft_follow_up WHERE finding_id=?', [$member->getId()]));

        $settings->save(['gmail.auto_mutations'=>'0']);
        $this->gmailDeleteError = null;
        $command = new CommandTester(new StageGmailDeleteCommand($this->queue));
        self::assertSame(0, $command->execute(['--host'=>['second-draft-fixture.nl'], '--to'=>'review_decision', '--yes'=>true], ['interactive'=>false]));
        self::assertStringContainsString('auto_mutations_disabled', $command->getDisplay());
        self::assertSame('manual', $this->gmailDeletions[1]['origin']);
        self::assertCount(2, $this->gmailDeletions);
        self::assertSame('blocked', $this->db->fetchOne('SELECT state FROM disclosure_stage_run WHERE id=?', [$source['id']]));
        self::assertSame('merged_into', $this->db->fetchOne('SELECT reason FROM disclosure_stage_run WHERE id=?', [$source['id']]));
        $this->state($member, 4, 'waiting', 'replace_ready');
    }

    public function testMailboxBundleReplacementRequiresItsOwnExternalAudit(): void
    {
        $mailbox = 'security@agency.invalid';
        $host = 'mailbox-audit-lead.nl';
        $memberHost = 'mailbox-audit-member.nl';
        $lead = $this->findingWithGmailDraft($host, $mailbox);
        $member = $this->findingWithGmailDraft($memberHost, $mailbox);
        $old = $this->queue->current($lead->getId());
        $source = $this->queue->current($member->getId());
        $fix = ['id'=>(string) Uuid::v7(), 'hint'=>'Revise the earlier individual draft.', 'auditVersion'=>7,
            'contentSha256'=>str_repeat('a', 64), 'writer'=>(string) Uuid::v7(), 'at'=>time()];
        $dispatch = array_intersect_key($source['details'], ['gmailDispatch'=>true]);
        $details = array_diff_key($source['details'], $dispatch) + ['externalFix'=>$fix];
        $this->db->update('disclosure_stage_run', ['stage'=>4, 'state'=>'waiting', 'reason'=>'review_decision',
            'details'=>ReportRoundCatalog::json($details)], ['id'=>$source['id']]);
        $prior = $this->queue->gmailAuditSnapshot($memberHost, $source['id']);
        $this->queue->decideExternalAudit($memberHost, $source['id'], $prior['content_sha256'], 8, $prior['revision'],
            $prior['route_evidence_sha256'], null, true);
        $memberReady = $this->state($member, 5, 'waiting', 'gmail_ready');
        $resolved = $memberReady['details']['externalFixHistory'][0];
        $this->db->update('disclosure_stage_run', ['state'=>'done', 'reason'=>null,
            'details'=>ReportRoundCatalog::json($memberReady['details'] + $dispatch)], ['id'=>$source['id']]);
        $this->queue->reviewedEmail($this->queue->current($member->getId()), $member);

        self::assertSame(1, $this->queue->bundleMailboxes($this->queue->bundleMailboxesPreview([$memberHost]), [$memberHost]));
        $held = $this->reviewReplacement($lead, true, 'review_decision');
        self::assertSame($old['id'], $held['id']);
        self::assertSame($held['id'], $this->queue->current($member->getId())['id']);
        self::assertContains($resolved, $held['details']['externalFixHistory']);
        self::assertSame($fix['contentSha256'], $held['details']['externalFix']['contentSha256']);
        self::assertSame([], $this->queue->gmailReplacementPreview([$host]));
        self::assertSame([], $this->gmailReplacements);

        $audit = $this->queue->gmailAuditSnapshot($host, $held['id']);
        self::assertNotSame($prior['content_sha256'], $audit['content_sha256']);
        $this->queue->decideExternalAudit($host, $held['id'], $audit['content_sha256'], 9, $audit['revision'],
            $audit['route_evidence_sha256'], null, true);
        $ready = $this->state($lead, 4, 'waiting', 'replace_ready');
        $this->queue->replaceGmailDraft($lead->getId(), DisclosureStageQueue::revision($ready), 'manual');
        self::assertCount(1, $this->gmailReplacements);
        $this->state($lead, 5, 'done');
    }

    public function testUpgradedMailboxBundleReplacementRequiresItsOwnExternalAudit(): void
    {
        $mailbox = 'security@agency.invalid';
        $lead = $this->findingWithGmailDraft('mailbox-audit-lead.nl', $mailbox);
        $member = $this->findingWithGmailDraft('mailbox-audit-member.nl', $mailbox);
        $memberHost = $member->getDomain()->getHostname();
        $source = $this->state($member, 5, 'done');
        $dispatch = array_intersect_key($source['details'], ['gmailDispatch'=>true]);
        $details = array_diff_key($source['details'], $dispatch);
        $this->db->update('disclosure_stage_run', ['stage'=>4, 'state'=>'waiting', 'reason'=>'review_decision',
            'details'=>ReportRoundCatalog::json($details)], ['id'=>$source['id']]);
        $prior = $this->queue->gmailAuditSnapshot($memberHost, $source['id']);
        $this->queue->decideExternalAudit($memberHost, $source['id'], $prior['content_sha256'], 8, $prior['revision'],
            $prior['route_evidence_sha256'], null, true);
        $memberReady = $this->state($member, 5, 'waiting', 'gmail_ready');
        $this->db->update('disclosure_stage_run', ['state'=>'done', 'reason'=>null,
            'details'=>ReportRoundCatalog::json($memberReady['details'] + $dispatch)], ['id'=>$source['id']]);

        self::assertSame(1, $this->queue->bundleMailboxes($this->queue->bundleMailboxesPreview([$memberHost]), [$memberHost]));
        $this->reviewReplacement($lead, true);
        // The member's individual audit and resolved objection remained on its own row in 741f10c.
        $resolved = ['id'=>(string)Uuid::v7(), 'auditVersion'=>7, 'hint'=>'Revise the earlier draft.',
            'contentSha256'=>str_repeat('a', 64), 'at'=>time(), 'resolvedAt'=>time(),
            'resolvedBy'=>$source['details']['writer'], 'approvalAuditVersion'=>8, 'approvalContentSha256'=>$prior['content_sha256']];
        $this->db->executeStatement("UPDATE disclosure_stage_run SET details=json_set(details,'$.externalFixHistory',json(?)) WHERE id=?",
            [ReportRoundCatalog::json([$resolved]), $source['id']]);

        $this->assertUpgradedMailboxReplacementRequiresAudit($lead, $prior['content_sha256']);
    }

    private function assertUpgradedMailboxReplacementRequiresAudit(Finding $lead, string $memberHash): void
    {
        $host = $lead->getDomain()->getHostname();
        $ready = $this->state($lead, 4, 'waiting', 'replace_ready');
        self::assertArrayNotHasKey('externalFixHistory', $ready['details']);
        $replace = new CommandTester(new StageGmailReplaceCommand($this->queue));
        $args = ['--host'=>[$host], '--yes'=>true];
        self::assertSame(0, $replace->execute($args));
        self::assertStringContainsString('audit_required', $replace->getDisplay());
        self::assertSame([], $this->gmailReplacements);
        self::assertSame($ready, $this->queue->current($lead->getId()));

        $snapshot = $this->queue->gmailAuditSnapshot($host, $ready['id']);
        self::assertNotSame($memberHash, $snapshot['content_sha256']);
        $audit = new CommandTester(new StageAuditDecisionCommand($this->queue));
        $options = ['--host'=>$host, '--run-id'=>$ready['id'], '--audit-version'=>'9', '--verdict'=>'ok',
            '--revision'=>$snapshot['revision'], '--route-evidence-sha256'=>$snapshot['route_evidence_sha256'], '--yes'=>true];
        self::assertSame(1, $audit->execute($options + ['--content-sha256'=>$memberHash]));
        self::assertStringContainsString('gmail_content_changed', $audit->getDisplay());
        self::assertSame(0, $audit->execute($options + ['--content-sha256'=>$snapshot['content_sha256']]), $audit->getDisplay());
        self::assertSame(0, $replace->execute($args), $replace->getDisplay());
        self::assertCount(1, $this->gmailReplacements);
        $this->state($lead, 5, 'done');
    }

    public function testUserEditedSupersededDraftIsFlaggedAndKeptForTom(): void
    {
        $mailbox = 'security@agency.example';
        $lead = $this->findingWithGmailDraft('carrier-edit.example.org', $mailbox);
        $other = $this->findingWithGmailDraft('source-edit.example.net', $mailbox);
        $this->queue->bundleMailboxes($this->queue->bundleMailboxesPreview());
        $preview = $this->queue->gmailDeletionPreview(['source-edit.example.net'])[0];
        $this->gmailDeleteError = 'gmail_changed_by_user';
        try {
            $this->queue->deleteGmailDraft($preview['id'], $preview['revision'], 'review_decision', $preview['runId'], origin: 'manual');
            self::fail('The modified draft must be kept.');
        } catch (\DomainException $error) {
            self::assertSame('gmail_changed_by_user', $error->getMessage());
        }
        $preview = $this->queue->gmailDeletionPreview(['source-edit.example.net'])[0];
        self::assertSame('gmail_changed_by_user', $preview['issue']);
        self::assertSame('draft-2', $preview['draftId']);
        self::assertNull($preview['pendingTarget']);
        self::assertSame('draft', $this->db->fetchOne('SELECT status FROM gmail_draft_follow_up WHERE finding_id=?', [$other->getId()]));
        self::assertSame($this->queue->current($lead->getId())['id'], $this->queue->current($other->getId())['id']);
    }

    public function testMailboxInventoryAppliesDomainAndDuplicateRulesToEarlyRuns(): void
    {
        $lead = $this->finding('first.fixture.com.au');
        $duplicate = $this->finding('first.fixture.com.au', path:'/another?s=marker');
        $member = $this->finding('shop.fixture.com.au');
        $run = $this->queue->enqueue($lead, 2);
        $duplicateId = $this->legacyRun($duplicate, $run);
        $memberId = $this->legacyRun($member, $run);
        $preview = $this->queue->bundleMailboxesPreview();
        self::assertSame([3, 1, 1, 1, 0], array_values(array_intersect_key($preview,
            array_flip(['before','after','duplicates','merged','drafts']))));
        self::assertSame(1, $this->queue->bundleMailboxes($preview));
        self::assertSame('duplicate_finding', $this->db->fetchOne('SELECT reason FROM disclosure_stage_run WHERE id=?', [$duplicateId]));
        self::assertSame('merged_into', $this->db->fetchOne('SELECT reason FROM disclosure_stage_run WHERE id=?', [$memberId]));
        self::assertSame($run['id'], $this->queue->current($member->getId())['id']);
    }

    #[TestWith(['owner', false, false, false])]
    #[TestWith(['owner', false, false, true])]
    #[TestWith(['owner', true, false, true])]
    #[TestWith(['owner', false, true, true])]
    #[TestWith(['owner', true, true, false])]
    #[TestWith(['claim', false, false, true])]
    #[TestWith(['claim', true, true, true])]
    #[TestWith(['edited_draft', false, true, true])]
    #[TestWith(['edited_draft', true, false, false])]
    #[TestWith(['draft_binding', false, false, true])]
    #[TestWith(['draft_binding', true, true, true])]
    public function testBulkMailboxPreservesProtectedDuplicates(string $change, bool $late, bool $platform, bool $hostFilter): void
    {
        $root = 'bulk-platform-fixture.org';
        $leadHost = $platform ? 'town-one.'.$root : 'bulk-lead-fixture.nl';
        $sourceHost = $platform ? 'town-two.'.$root : 'bulk-source-fixture.nl';
        if ($platform) self::getContainer()->get(SettingsService::class)->save(['stages.platform_domains'=>$root]);
        $lead = $this->finding($leadHost);
        $source = $this->finding($sourceHost);
        $child = $this->finding($sourceHost, path:'/child?s=marker');
        $foreign = $this->finding('other-owner-fixture.test');
        $routes = self::getContainer()->get(ContactRouteService::class);
        $choice = ['mode'=>'manual','revision'=>'none','channel'=>'email','destination'=>'security@bulk-fixture.example'];
        $routes->save($lead, $choice);
        $routes->save($source, $choice);
        $leadRun = $this->queue->enqueue($lead, 2);
        $leadId = $leadRun['id'];
        $childId = $this->legacyRun($child, $leadRun, 'waiting', 'fixture_child');
        $sourceId = $this->legacyRun($source, $leadRun, 'waiting', 'fixture_source');
        $foreignId = $this->legacyRun($foreign, $leadRun, 'blocked', 'case_ineligible');
        $childCase = $child->getId();
        $basis = $this->queue->basis($child)['hash'];
        $sourceDetails = $this->queue->current($source->getId())['details'] + ['duplicates'=>[
            $childCase=>['runId'=>$sourceId,'findingId'=>$source->getId(),'basis'=>$basis],
        ]];
        if (in_array($change, ['edited_draft', 'draft_binding'], true)) {
            $hash = str_repeat('0', 64);
            $sourceDetails['supersededDrafts'][$childCase] = ['attemptId'=>'fixture-attempt','draftId'=>'fixture-draft',
                'messageId'=>'fixture-message','contentSha256'=>$hash,'receiptRevision'=>1];
            $this->db->insert('gmail_draft_attempt', [
                'attempt_id'=>'fixture-attempt','case_key'=>'fixture-case','finding_id'=>$childCase,'account'=>'fixture','fingerprint'=>'fixture-fingerprint',
                'language'=>'en','content_sha256'=>$hash,'recipient'=>$choice['destination'],'subject'=>'Fixture draft',
                'state'=>'verified','draft_id'=>'fixture-draft','message_id'=>'fixture-message','receipt_revision'=>1,
                'created_at'=>'2026-11-27 20:00:00','updated_at'=>'2026-11-27 20:00:00',
            ]);
        }
        $this->db->update('disclosure_stage_run', ['details'=>ReportRoundCatalog::json($sourceDetails)], ['id'=>$sourceId]);
        $claim = static fn (string $finding, string $item): array => [
            'resource_key'=>'finding:'.$finding,'item_id'=>$item,'holder'=>'disclosure-stages','generation'=>1,'fence'=>1,
            'acquired_at'=>OperatorTime::stamp(new \DateTimeImmutable()),'lease_until'=>OperatorTime::stamp(new \DateTimeImmutable('+15 minutes')),
        ];
        $this->db->insert('pipeline_claim', $claim($source->getId(), $sourceId));
        self::assertSame($sourceId, $this->queue->current($childCase)['id']);
        $hosts = $hostFilter ? [$sourceHost] : [];
        if ($late) {
            $prepare = new \ReflectionMethod(DisclosureStageQueue::class, 'mailboxPreview');
            [$preview, $versions] = $prepare->invoke($this->queue, $hosts, true);
            self::assertSame([$sourceId], array_keys($preview['groups'][$leadId]['sources']));
        }
        $other = OperatorFixture::connection(APP_TEST_ROOT.'/database.sqlite');
        try {
            match ($change) {
                'owner' => $other->executeStatement("UPDATE disclosure_stage_run SET details=json_set(details,'$.members',json_object(?,?)) WHERE id=?",
                    [$childCase, $basis, $foreignId]),
                'claim' => $other->insert('pipeline_claim', $claim($childCase, $foreignId)),
                'edited_draft' => $other->executeStatement("UPDATE disclosure_stage_run SET details=json_set(details,'$.deleteIssue','gmail_changed_by_user') WHERE id=?",
                    [$childId]),
                'draft_binding' => $other->update('gmail_draft_attempt',
                    ['content_sha256'=>str_repeat('1', 64), 'receipt_revision'=>2], ['attempt_id'=>'fixture-attempt']),
            };
        } finally {
            $other->close();
        }
        $snapshot = fn (): array => [
            $this->db->fetchAllAssociative('SELECT * FROM disclosure_stage_run ORDER BY rowid'),
            $this->db->fetchAllAssociative('SELECT * FROM pipeline_claim ORDER BY id'),
            $this->db->fetchAllAssociative('SELECT * FROM gmail_draft_attempt ORDER BY attempt_id'),
        ];
        $before = $snapshot();
        if ($late) {
            $write = new \ReflectionMethod(DisclosureStageQueue::class, 'write');
            $apply = new \ReflectionMethod(DisclosureStageQueue::class, 'applyMailboxGroup');
            self::assertSame(0, $write->invoke($this->queue, fn (): int => $apply->invoke(
                $this->queue, $leadId, $preview['groups'][$leadId], $versions['groups'][$leadId])));
            try {
                $this->queue->bundleMailboxes($preview, $hosts);
                self::fail('The confirmed batch must reject a stale group.');
            } catch (\DomainException $error) {
                self::assertSame('bundle_preview_changed', $error->getMessage());
            }
        }
        self::assertSame([], $this->queue->bundleMailboxesPreview($hosts)['groups']);
        $command = new CommandTester(new DisclosureBundleMailboxesCommand($this->queue));
        self::assertSame(0, $command->execute($hostFilter ? ['--host'=>$hosts] : []));
        self::assertSame($before, $snapshot());
        self::assertSame($change === 'owner' ? $foreignId : $sourceId, $this->queue->current($childCase)['id']);
        self::assertSame(0, $this->gmailCalls);
    }

    public function testManualCrossTldMailboxPreviewAndApplyUseOnlyExplicitHosts(): void
    {
        $lead = $this->finding('sibling-fixture.test');
        $member = $this->finding('sibling-fixture.invalid');
        $second = $this->finding('sibling-fixture.example');
        $outside = $this->finding('sibling-fixture.localhost');
        $memberRun = $this->queue->enqueue($member, 1);
        $leadRun = $this->queue->enqueue($lead, 4, ['gmail_mode'=>'auto']);
        $secondRun = $this->queue->enqueue($second, 2);
        $outsideRun = $this->queue->enqueue($outside, 4);
        foreach ([$lead, $second, $outside] as $finding) $this->publishManualBundleMailbox($finding);
        $this->publishManualBundleMailbox($member, select: false);

        $command = new DisclosureBundleMailboxesCommand($this->queue);
        $app = new Application();
        $app->add($command);
        $tester = new CommandTester($command);
        $options = ['--lead'=>'sibling-fixture.test', '--member'=>['sibling-fixture.invalid', 'sibling-fixture.example'],
            '--reason'=>'Mailbox auf allen ausgewählten Hosts veröffentlicht.'];
        self::assertSame(0, $tester->execute($options + ['--dry-run'=>true]));
        self::assertStringContainsString('Manuelle Zuordnung | Target 4', $tester->getDisplay());
        self::assertStringContainsString('security@operator.invalid', $tester->getDisplay());
        self::assertStringContainsString('Läufe vorher 3 / nachher 1', $tester->getDisplay());
        self::assertStringNotContainsString('sibling-fixture.localhost', $tester->getDisplay());
        self::assertSame($memberRun['id'], $this->queue->current($member->getId())['id']);
        self::assertSame($secondRun['id'], $this->queue->current($second->getId())['id']);
        self::assertSame(2, $tester->execute($options, ['interactive'=>false]));
        $tester->setInputs(['j']);
        self::assertSame(0, $tester->execute($options));

        $combined = $this->queue->current($lead->getId());
        self::assertSame($leadRun['id'], $combined['id']);
        self::assertSame(4, $combined['target']);
        self::assertSame('batch', $combined['details']['gmail']);
        self::assertSame([$member->getId(), $second->getId()], array_keys($combined['details']['members']));
        self::assertSame($outsideRun['id'], $this->queue->current($outside->getId())['id']);
        $audit = end($combined['history']);
        self::assertSame('manual_mailbox_bundle', $audit['event']);
        self::assertSame($options['--reason'], $audit['manualBundle']['reason']);
        self::assertSame(1, $audit['manualBundle']['participants']['sibling-fixture.invalid']['target']);
        self::assertSame('https://sibling-fixture.invalid/.well-known/security.txt',
            $audit['manualBundle']['evidence']['sibling-fixture.invalid']['member']['source']);
        self::assertNull($audit['manualBundle']['evidence']['sibling-fixture.invalid']['member']['revision']);
        self::assertSame(0, $this->gmailCalls);
        self::assertSame([], $this->gmailReplacements);
        self::assertSame([], $this->gmailDeletions);
    }

    public function testManualCrossTldRequiresHighestTargetAndEvidence(): void
    {
        $lead = $this->finding('sibling-proof.test');
        $member = $this->finding('sibling-proof.invalid');
        $this->queue->enqueue($lead, 4);
        $this->queue->enqueue($member, 1);
        $routes = self::getContainer()->get(ContactRouteService::class);
        foreach ([$lead, $member] as $finding) {
            $routes->save($finding, ['mode'=>'manual', 'revision'=>'none', 'channel'=>'email',
                'destination'=>'security@operator.invalid', 'source'=>'https://'.$finding->getDomain()->getHostname().'/contact']);
        }
        $tester = new CommandTester(new DisclosureBundleMailboxesCommand($this->queue));
        $options = ['--lead'=>'sibling-proof.invalid', '--member'=>['sibling-proof.test'], '--reason'=>'Prüfung', '--dry-run'=>true];
        self::assertSame(1, $tester->execute($options));
        self::assertStringContainsString('höchsten Target-Stufe', $tester->getDisplay());
        $options['--lead'] = 'sibling-proof.test';
        $options['--member'] = ['sibling-proof.invalid'];
        self::assertSame(1, $tester->execute($options));
        self::assertStringContainsString('belegtes Betreiberpostfach', $tester->getDisplay());
        $this->publishManualBundleMailbox($lead);
        self::assertSame(1, $tester->execute($options));
        $directory = self::getContainer()->get(OperatorDirectory::class);
        $fixture = new OperatorFixture();
        $id = $fixture->operator($directory, 'sibling-proof', 'sibling-proof.test');
        $directory->recordHost($id, 'agent', $fixture->evidence('sibling-proof.invalid', 'agency'));
        self::assertSame(1, $tester->execute($options));
        $directory->recordHost($id, 'operator', $fixture->evidence('sibling-proof.invalid', 'operator'));
        self::assertSame(0, $tester->execute($options));
        self::assertStringContainsString('Betreiber '.$id, $tester->getDisplay());
        unset($options['--reason']);
        self::assertSame(2, $tester->execute($options));
        self::assertSame(2, $tester->execute($options + ['--reason'=>'   ']));
    }

    public function testManualCrossTldRejectsAmbiguousLead(): void
    {
        $lead = $this->finding('siblings-ambiguous.test');
        $other = $this->finding('siblings-ambiguous.test', path: '/second?q=marker');
        $member = $this->finding('siblings-ambiguous.invalid');
        $run = $this->queue->enqueue($lead, 4);
        $this->legacyRun($other, $run);
        $this->queue->enqueue($member, 1);
        foreach ([$lead, $other, $member] as $finding) $this->publishManualBundleMailbox($finding);
        $tester = new CommandTester(new DisclosureBundleMailboxesCommand($this->queue));
        self::assertSame(1, $tester->execute(['--lead'=>'siblings-ambiguous.test', '--member'=>['siblings-ambiguous.invalid'],
            '--reason'=>'Veröffentlichte Mailbox', '--dry-run'=>true]));
        self::assertStringContainsString('siblings-ambiguous.test braucht genau einen', $tester->getDisplay());
    }

    public function testManualCrossTldRejectsChangedMembershipOwner(): void
    {
        $lead = $this->finding('siblings-owner.test');
        $member = $this->finding('siblings-owner.invalid');
        $existing = $this->finding('siblings-owner.invalid', path: '/second?q=marker');
        $other = $this->finding('other-owner.invalid');
        $this->queue->enqueue($lead, 4);
        $this->queue->enqueue($member, 1);
        $source = $this->queue->enqueue($existing, 1);
        self::assertSame($source['id'], $this->queue->current($member->getId())['id']);
        self::assertNotEmpty($source['details']['members']);
        foreach ([$lead, $member, $existing] as $finding) $this->publishManualBundleMailbox($finding);
        $selection = ['lead'=>'siblings-owner.test', 'members'=>['siblings-owner.invalid'], 'reason'=>'Veröffentlichte Mailbox'];
        $preview = $this->queue->bundleMailboxesPreview(manual: $selection);
        $otherRun = $this->queue->enqueue($other, 1);
        $otherRun['details']['members'] = $source['details']['members'];
        $this->db->update('disclosure_stage_run', ['details'=>ReportRoundCatalog::json($otherRun['details'])], ['id'=>$otherRun['id']]);
        $existingId = array_key_first($source['details']['members']);
        self::assertSame($otherRun['id'], $this->queue->current($existingId)['id']);
        $this->expectExceptionMessage('bundle_preview_changed');
        $this->queue->bundleMailboxes($preview, manual: $selection);
    }

    public function testManualCrossTldKeepsBothDraftsWithAutomaticMutationsEnabled(): void
    {
        $lead = $this->findingWithGmailDraft('sibling-drafts.test', 'security@operator.invalid');
        $member = $this->findingWithGmailDraft('sibling-drafts.invalid', 'security@operator.invalid');
        self::getContainer()->get(SettingsService::class)->save(['gmail.auto_mutations'=>'1']);
        $selection = ['lead'=>'sibling-drafts.test', 'members'=>['sibling-drafts.invalid'], 'reason'=>'Veröffentlichte Mailbox'];
        $preview = $this->queue->bundleMailboxesPreview(manual: $selection);
        self::assertSame(2, $preview['drafts']);
        self::assertSame(1, $this->queue->bundleMailboxes($preview, manual: $selection));
        $replacement = $this->state($lead, 3, 'running');
        self::assertSame(5, $replacement['target']);
        self::assertSame('draft-1', $replacement['details']['replaceOf']['draftId']);
        $deletion = $this->queue->gmailDeletionPreview(['sibling-drafts.invalid'])[0];
        self::assertSame('draft-2', $deletion['draftId']);
        $held = $this->queue->deleteGmailDraft($deletion['id'], $deletion['revision'], 'review_decision', $deletion['runId']);
        self::assertSame('auto_mutations_disabled', $held['reason']);
        self::assertSame(2, $this->gmailCalls);
        self::assertSame([], $this->gmailReplacements);
        self::assertSame([], $this->gmailDeletions);
        self::assertSame($replacement['id'], $this->queue->current($member->getId())['id']);
    }

    #[TestWith(['owner', 'duplicates', false])]
    #[TestWith(['owner', 'duplicates', true])]
    #[TestWith(['claim', 'duplicates', false])]
    #[TestWith(['claim', 'duplicates', true])]
    #[TestWith(['edited', 'members', false])]
    #[TestWith(['edited', 'members', true])]
    #[TestWith(['replacing', 'duplicates', false])]
    #[TestWith(['replacing', 'members', true])]
    public function testManualCrossTldProtectsAllTransferredCases(string $change, string $membership, bool $afterPreview): void
    {
        $child = $this->findingWithGmailDraft('siblings-protected.invalid', 'security@operator.invalid');
        $childId = $child->getId();
        $childRun = $this->queue->current($childId);
        $draftMethod = new \ReflectionMethod(DisclosureStageQueue::class, 'bundleDraft');
        $draft = $draftMethod->invoke($this->queue, $childRun);
        self::assertNotNull($draft);
        self::getContainer()->get(ReportRoundService::class)->supersede($child, $childRun['details']['round']);

        $lead = $this->finding('siblings-protected.test');
        $member = $this->finding('siblings-protected.invalid', path: '/second?q=marker');
        $foreign = $this->finding('foreign-owner.invalid');
        $leadRun = $this->queue->enqueue($lead, 4);
        $memberId = $this->legacyRun($member, array_replace($leadRun, ['target'=>1]));
        $memberRun = $this->queue->current($member->getId());
        $memberRun['details'][$membership][$childId] = $membership === 'duplicates'
            ? ['runId'=>$memberId, 'findingId'=>$member->getId(), 'basis'=>$childRun['basis']]
            : $childRun['basis'];
        $memberRun['details']['supersededDrafts'][$childId] = $draft;
        $this->db->update('disclosure_stage_run', ['details'=>ReportRoundCatalog::json($memberRun['details'])], ['id'=>$memberId]);
        self::assertSame($memberId, $this->queue->current($childId)['id']);
        foreach ([$lead, $member] as $finding) $this->publishManualBundleMailbox($finding);
        $selection = ['lead'=>'siblings-protected.test', 'members'=>['siblings-protected.invalid'], 'reason'=>'Veröffentlichtes Postfach'];
        $preview = $afterPreview ? $this->queue->bundleMailboxesPreview(manual: $selection) : null;

        $foreignId = $this->legacyRun($foreign, $leadRun);
        $other = OperatorFixture::connection(APP_TEST_ROOT.'/database.sqlite');
        try {
            match ($change) {
                'owner' => $other->executeStatement("UPDATE disclosure_stage_run
                    SET details=json_set(details, '$.members', json_object(?, ?)) WHERE id=?",
                    [$childId, $childRun['basis'], $foreignId]),
                'claim' => $other->insert('pipeline_claim', [
                    'resource_key'=>'finding:'.$childId, 'item_id'=>$foreignId, 'holder'=>'disclosure-stages',
                    'generation'=>1, 'fence'=>1, 'acquired_at'=>OperatorTime::stamp(new \DateTimeImmutable()),
                    'lease_until'=>OperatorTime::stamp(new \DateTimeImmutable('+15 minutes')),
                ]),
                'edited' => $other->executeStatement(
                    "UPDATE disclosure_stage_run SET details=json_set(details, '$.deleteIssue', 'gmail_changed_by_user') WHERE id=?",
                    [$childRun['id']]),
                'replacing' => $other->executeStatement(
                    "UPDATE disclosure_stage_run SET details=json_set(details, '$.replaceRequest', json_object('fixture', 1)) WHERE id=?",
                    [$childRun['id']]),
            };
        } finally {
            $other->close();
        }
        $state = fn (): array => [
            'runs'=>$this->db->fetchAllAssociative('SELECT id,state,reason,details,history FROM disclosure_stage_run
                WHERE id IN (?, ?, ?, ?) ORDER BY id', [$leadRun['id'], $memberId, $childRun['id'], $foreignId]),
            'draft'=>$this->db->fetchAssociative('SELECT * FROM gmail_draft_attempt WHERE attempt_id=?', [$draft['attemptId']]),
            'tracking'=>$this->db->fetchAssociative('SELECT * FROM gmail_draft_follow_up WHERE attempt_id=?', [$draft['attemptId']]),
            'claim'=>$this->db->fetchAssociative('SELECT * FROM pipeline_claim WHERE resource_key=?', ['finding:'.$childId]),
        ];
        $before = $state();
        try {
            if ($afterPreview) {
                $write = new \ReflectionMethod(DisclosureStageQueue::class, 'write');
                $commit = new \ReflectionMethod(DisclosureStageQueue::class, 'commitManualMailboxGroup');
                $write->invoke($this->queue, fn (): int => $commit->invoke($this->queue, $preview, $selection));
            } else {
                $this->queue->bundleMailboxesPreview(manual: $selection);
            }
            self::fail('The manual bundle must not take over a protected case or draft.');
        } catch (\DomainException $error) {
            self::assertStringContainsString($afterPreview ? 'bundle_preview_changed' : 'geschützt', $error->getMessage());
        }
        self::assertSame($before, $state());
        self::assertSame($change === 'owner' ? $foreignId : $memberId, $this->queue->current($childId)['id']);
        self::assertSame(1, $this->gmailCalls);
        self::assertSame([], $this->gmailReplacements);
        self::assertSame([], $this->gmailDeletions);
    }

    #[TestWith(['claim'])]
    #[TestWith(['lead'])]
    #[TestWith(['operator'])]
    #[TestWith(['reason'])]
    #[TestWith(['recipient'])]
    #[TestWith(['basis'])]
    #[TestWith(['gmail'])]
    public function testManualCrossTldRejectsChangedPreview(string $change): void
    {
        $lead = $this->finding('changed-sibling.test');
        $member = $this->finding('changed-sibling.invalid');
        $this->queue->enqueue($lead, 4);
        $memberRun = $this->queue->enqueue($member, 1);
        $this->publishManualBundleMailbox($lead);
        $this->publishManualBundleMailbox($member);
        $selection = ['lead'=>'changed-sibling.test', 'members'=>['changed-sibling.invalid'], 'reason'=>'Veröffentlichte Mailbox'];
        $preview = $this->queue->bundleMailboxesPreview(manual: $selection);
        $other = OperatorFixture::connection(APP_TEST_ROOT.'/database.sqlite');
        try {
            $directory = new OperatorDirectory($other);
            $fixture = new OperatorFixture();
            match ($change) {
                'claim' => $other->insert('pipeline_claim', [
                    'resource_key'=>'host:changed-sibling.invalid', 'item_id'=>$memberRun['id'], 'holder'=>'disclosure-stages',
                    'generation'=>1, 'fence'=>1, 'acquired_at'=>OperatorTime::stamp(new \DateTimeImmutable()),
                    'lease_until'=>OperatorTime::stamp(new \DateTimeImmutable('+15 minutes')),
                ]),
                'lead' => $other->update('disclosure_stage_run', ['target'=>5], ['id'=>$memberRun['id']]),
                'operator' => $directory->recordHost(
                    $fixture->operator($directory, 'changed-sibling', 'changed-sibling.test'),
                    'operator', $fixture->evidence('changed-sibling.invalid', 'operator')),
                'reason' => $selection['reason'] = 'Andere Begründung',
                'recipient' => $other->update('finding_contact_route', ['destination'=>'another@operator.invalid'],
                    ['finding_id'=>$member->getId()]),
                'basis' => $other->update('finding', ['poc_revision'=>999], ['id'=>$member->getId()]),
                'gmail' => $other->insert('gmail_sync_receipt', ['id'=>str_repeat('a', 64), 'account'=>'fixture@example.invalid',
                    'finding_id'=>$member->getId(), 'status'=>'sent', 'sent_at'=>time()]),
            };
        } finally {
            $other->close();
        }
        $write = new \ReflectionMethod(DisclosureStageQueue::class, 'write');
        $commit = new \ReflectionMethod(DisclosureStageQueue::class, 'commitManualMailboxGroup');
        try {
            $write->invoke($this->queue, fn (): int => $commit->invoke($this->queue, $preview, $selection));
            self::fail('The stale manual decision must not be applied.');
        } catch (\DomainException $error) {
            self::assertSame('bundle_preview_changed', $error->getMessage());
        }
        self::assertSame($memberRun['id'], $this->queue->current($member->getId())['id']);
    }

    private function publishManualBundleMailbox(Finding $finding, bool $select = true): void
    {
        $host = $finding->getDomain()->getHostname();
        $id = (string)Uuid::v7();
        $this->db->insert('contact_discovery', [
            'id'=>$id, 'finding_id'=>$finding->getId(), 'provider'=>'security_txt', 'fetched_at'=>date('Y-m-d H:i:s'),
            'result'=>ReportRoundCatalog::json(['status'=>'found', 'source'=>'https://'.$host.'/.well-known/security.txt',
                'contacts'=>[['channel'=>'email', 'value'=>'security@operator.invalid']]]),
        ]);
        if (!$select) return;
        $routes = self::getContainer()->get(ContactRouteService::class);
        $routes->save($finding, ['mode'=>'suggestion', 'revision'=>$routes->state($finding)['revision'],
            'attempt_id'=>$id, 'contact_index'=>'0']);
    }

    public function testContactResearchCacheReusesCurrentDomainSuggestion(): void
    {
        $first = $this->finding('cache-fixture.co.uk');
        $this->contacts = [['channel'=>'email','value'=>'security@cache-fixture.co.uk']];
        $old = $this->queue->enqueue($first, 1);
        $this->stepResearch();
        $this->db->update('disclosure_stage_run', ['state'=>'blocked','reason'=>'stale'], ['id'=>$old['id']]);
        $later = $this->finding('second.cache-fixture.co.uk');
        $this->queue->enqueue($later, 2);
        $this->queue->once();
        $this->queue->once();
        $this->queue->once();
        $run = $this->state($later, 2, 'done');
        $result = json_decode($this->db->fetchOne('SELECT result FROM contact_discovery WHERE id=?', [$run['details']['research']['security_txt']]), true);
        self::assertSame('cache-fixture.co.uk', $result['queried_domain']);
        self::assertSame('second.cache-fixture.co.uk', $result['binding_domain']);
        self::assertSame(1, $this->researchCalls);
        $selected = self::getContainer()->get(ContactRouteService::class)->state($later)['selected'];
        self::assertSame('security@cache-fixture.co.uk', $selected['destination']);
        self::assertNotNull($selected['provenance']['expires']);
    }

    public function testContactCacheDoesNotBorrowAnotherHostsSecurityTxtDelegation(): void
    {
        $first = $this->finding('a.cache-research.co.uk');
        $this->securityOutcome = new ContactDiscoveryResult('found', 'https://external.example/.well-known/security.txt',
            [['channel'=>'email','value'=>'security@external.example']]);
        $old = $this->queue->enqueue($first, 1);
        $this->stepResearch();
        $donorJob = $this->queue->current($first->getId())['details']['research']['security_txt'];
        $this->db->update('disclosure_stage_run', ['state'=>'blocked','reason'=>'stale'], ['id'=>$old['id']]);
        $later = $this->finding('b.cache-research.co.uk');
        $this->securityOutcome = null;
        $this->queue->enqueue($later, 2);
        $this->stepResearch();
        $this->queue->once();
        $this->state($later, 2, 'waiting', 'contact_decision');
        self::assertSame(2, $this->researchCalls);
        self::assertNull(self::getContainer()->get(ContactRouteService::class)->state($later)['selected']);
        $forged = (string)Uuid::v7();
        $binding = ContactDiscoveryService::bindingFor($this->db, $later);
        $this->db->insert('contact_discovery', [
            'id'=>$forged,'finding_id'=>$later->getId(),'provider'=>'security_txt','fetched_at'=>date('Y-m-d H:i:s'),
            'result'=>ReportRoundCatalog::json(['status'=>'found','queried_domain'=>$binding['domain'],'case_binding'=>$binding['fingerprint'],
                'source'=>'https://external.example/.well-known/security.txt','contacts'=>[['channel'=>'email','value'=>'security@external.example']],
                'metadata'=>['reused_from'=>$donorJob]]),
        ]);
        self::assertSame([], self::getContainer()->get(ContactSelection::class)->candidates($later, ['security_txt'=>$forged]));

    }

    public function testSelectedMailboxesPreventDomainOnlyGroupingAtEnqueueDecisionAndWriter(): void
    {
        $a = $this->finding('www.mail-choice.co.uk');
        $b = $this->finding('shop.mail-choice.co.uk');
        $routes = self::getContainer()->get(ContactRouteService::class);
        $choice = ['mode'=>'manual','revision'=>'none','channel'=>'email'];
        $routes->save($a, $choice + ['destination'=>'first@mail-choice.co.uk']);
        $routes->save($b, $choice + ['destination'=>'second@mail-choice.co.uk']);
        $lead = $this->queue->enqueue($a, 2);
        $other = $this->queue->enqueue($b, 2);
        self::assertNotSame($lead['id'], $other['id']);
        self::assertSame([], $this->queue->bundleMailboxesPreview()['groups']);
        for ($i=0; $i<4; ++$i) $this->queue->once();
        self::assertSame($other['id'], $this->state($b, 2, 'done')['id']);
        self::assertSame($lead['id'], $this->state($a, 2, 'done')['id']);
        $this->expectExceptionMessage('Disclosure bundle contact changed.');
        self::getContainer()->get(ReportRoundService::class)->basis($a, 'en', true, [$b->getId()]);
    }

    #[TestWith([false], 'inherited mailbox without member publication')]
    #[TestWith([true], 'manual bundle with independent publication')]
    public function testWriterBundleContactRequiresEvidenceAcrossSiblingHosts(bool $manual): void
    {
        $this->migrate('20261127110000');
        $this->migrate('20261127140000');
        self::assertTrue(ReportRoundService::supportsWriterRules($this->db));
        $container = self::getContainer();
        $container->get(SettingsService::class)->save(['ai.round.writer'=>'dry-run']);
        $leadHost = 'www.bundle-fixture.co.uk';
        $memberHost = 'dev.bundle-fixture.co.uk';
        $lead = $this->finding($leadHost);
        $member = $this->finding($memberHost);
        if ($manual) {
            $directory = $container->get(OperatorDirectory::class);
            (new OperatorFixture())->operator($directory, 'lead-company', $leadHost);
        }
        $mailbox = 'security@bundle-fixture.co.uk';
        $routes = $container->get(ContactRouteService::class);
        $grouping = $container->get(DisclosureGrouping::class);
        $choice = ['mode'=>'manual', 'revision'=>'none', 'channel'=>'email'];
        foreach ($manual ? [$lead, $member] : [$lead] as $finding) {
            $source = 'https://'.$finding->getDomain()->getHostname().'/.well-known/security.txt';
            $this->researchContact($finding, 'security_txt', $source, [['channel'=>'email', 'value'=>$mailbox]]);
        }
        $routes->save($lead, $choice + ['destination'=>$mailbox]);
        $queued = $this->queue->enqueue($lead, 4);
        self::assertTrue($container->get(ContactWorklist::class)->add($member->getId()));
        $details = $queued['details'] + [
            'members'=>[$member->getId()=>$this->queue->basis($member)['hash']],
            'contactRevision'=>$routes->state($lead)['revision'], 'output'=>'email',
        ];
        if ($manual) {
            $routes->save($member, $choice + ['destination'=>$mailbox]);
            $leadProof = $grouping->publishedMailbox($lead, $mailbox, $routes->state($lead)['selected']);
            $memberProof = $grouping->publishedMailbox($member, $mailbox, $routes->state($member)['selected']);
            self::assertNotNull($leadProof);
            self::assertNotNull($memberProof);
            $details['manualBundle'] = [
                'participants'=>[$memberHost=>['finding'=>$member->getId()]],
                'evidence'=>[$memberHost=>['type'=>'mailbox', 'lead'=>$leadProof, 'member'=>$memberProof]],
            ];
        } else {
            $routes->inheritBundleContact($lead, $member, $routes->state($lead)['selected']);
            self::assertSame([$lead->getId(), $routes->state($lead)['revision']],
                $routes->state($member)['selected']['provenance']['bundle_source']);
            self::assertNull($grouping->publishedMailbox($member, $mailbox, null));
        }
        $this->db->update('disclosure_stage_run', ['stage'=>3, 'state'=>'running', 'reason'=>null,
            'details'=>ReportRoundCatalog::json($details)], ['id'=>$queued['id']]);
        $this->queue->once();
        if ($manual) {
            $run = $this->state($lead, 3, 'running');
            self::assertSame('queued', $this->db->fetchOne('SELECT state FROM ai_text_job WHERE id=?', [$run['details']['writer']]));
        } else {
            $run = $this->state($lead, 3, 'blocked', 'step_unavailable');
            self::assertSame('Disclosure bundle contact changed.', $run['details']['stepUnavailable']['message']);
            self::assertArrayNotHasKey('writer', $run['details']);
        }
        self::assertSame($details['members'], $run['details']['members']);
        self::assertSame(0, $this->gmailCalls);
    }

    public function testContactBundleCandidateSnapshotUsesFullMailboxOrDomain(): void
    {
        $routes = self::getContainer()->get(ContactRouteService::class);
        $lead = $this->finding('one.candidate-fixture.co.uk');
        $choice = ['mode'=>'manual','revision'=>'none','channel'=>'email','destination'=>'lbb-fixture-selected@gmail.com'];
        $routes->save($lead, $choice);
        $run = $this->queue->enqueue($lead, 2);
        $expected = [];
        foreach ([
            ['two.candidate-fixture.co.uk','lbb-fixture-unrelated@gmail.com',true],
            ['selected.example.net','lbb-fixture-selected@gmail.com',true],
            ['unrelated.example.org','lbb-fixture-other@gmail.com',false],
        ] as [$host,$address,$candidate]) {
            $case = $this->finding($host);
            $routes->save($case, array_replace($choice, ['destination'=>$address]));
            $id = $this->legacyRun($case, $run);
            if ($candidate) $expected[] = $id;
        }
        $this->queue->once();
        $deciding = $this->state($lead, 2, 'running');
        $method = new \ReflectionMethod(DisclosureStageQueue::class, 'contactBundleCandidates');
        $snapshot = $this->db->transactional(fn (): array => $method->invoke(
            $this->queue, $deciding, $lead, $lead->getDomain()->getHostname(), ['platform'=>null, 'hold'=>null],
        ));
        self::assertEqualsCanonicalizing([$run['id'], ...$expected], array_keys($snapshot['hints']));
        self::assertFalse($this->db->isTransactionActive());
        for ($i = 0; $i < 4; ++$i) $this->queue->once();
        $this->state($lead, 2, 'done');
    }

    public function testContactRecheckReadsOnlyTheSnapshotRunIds(): void
    {
        $lead = $this->finding('lead.scope-fixture.org');
        $candidate = $this->finding('candidate.scope-fixture.net');
        $unrelated = $this->finding('unrelated.scope-fixture.com');
        $choice = ['mode'=>'manual','revision'=>'none','channel'=>'email','destination'=>'security@fixture.example'];
        $routes = self::getContainer()->get(ContactRouteService::class);
        $routes->save($lead, $choice);
        $routes->save($candidate, $choice);
        $run = $this->queue->enqueue($lead, 2) + ['hostname'=>$lead->getDomain()->getHostname()];
        $candidateId = $this->legacyRun($candidate, $run);
        $outsideId = $this->legacyRun($unrelated, $run);
        $method = new \ReflectionMethod(DisclosureStageQueue::class, 'contactBundleCandidates');
        $snapshot = $this->db->transactional(fn (): array => $method->invoke(
            $this->queue, $run, $lead, $run['hostname'], ['platform'=>null, 'hold'=>null],
        ));
        self::assertEqualsCanonicalizing([$run['id'], $candidateId], array_keys($snapshot['hints']));
        $prepare = new \ReflectionMethod(DisclosureStageQueue::class, 'planContactBundle');
        $plan = $prepare->invoke($this->queue, $run, $snapshot);
        $outsideDetails = $this->db->fetchOne('SELECT details FROM disclosure_stage_run WHERE id=?', [$outsideId]);
        // Reading an unrelated row through json_each would raise a SQLite error.
        $this->db->update('disclosure_stage_run', ['details'=>'invalid JSON'], ['id'=>$outsideId]);
        $recheck = new \ReflectionMethod(DisclosureStageQueue::class, 'contactBundleCurrent');
        $apply = new \ReflectionMethod(DisclosureStageQueue::class, 'applyContactBundle');
        try {
            $details = $this->db->transactional(function () use (&$run, $plan, $recheck, $apply): array {
                self::assertTrue($recheck->invoke($this->queue, $plan, null));
                return $apply->invokeArgs($this->queue, [&$run, $run['details'], $plan]);
            });
        } finally {
            $this->db->update('disclosure_stage_run', ['details'=>$outsideDetails], ['id'=>$outsideId]);
        }
        self::assertArrayHasKey($candidate->getId(), $details['members']);
        self::assertSame('merged_into', $this->db->fetchOne('SELECT reason FROM disclosure_stage_run WHERE id=?', [$candidateId]));
    }

    #[TestWith(['run'])]
    #[TestWith(['route'])]
    #[TestWith(['claim'])]
    #[TestWith(['candidate_platform'])]
    #[TestWith(['new_owner'])]
    #[TestWith(['reported'])]
    #[TestWith(['draft_added'])]
    #[TestWith(['joins_mailbox'])]
    public function testContactTransitionRejectsChangesToItsCandidate(string $change): void
    {
        $lead = $this->finding('lead.transition-fixture.org');
        $candidate = $this->finding('candidate.transition-fixture.net');
        $routes = self::getContainer()->get(ContactRouteService::class);
        $choice = ['mode'=>'manual','revision'=>'none','channel'=>'email','destination'=>'security@transition.example'];
        $routes->save($lead, $choice);
        $routes->save($candidate, $choice);
        $run = $this->queue->enqueue($lead, 2);
        $candidateId = $this->legacyRun($candidate, $run, 'waiting', 'fixture_candidate');
        $outside = $this->finding('other.transition-fixture.com');
        $routes->save($outside, array_replace($choice, ['destination'=>'other@transition.example']));
        $outsideId = $this->legacyRun($outside, $run, 'waiting', 'fixture_other');
        $this->queue->once();
        $this->state($lead, 2, 'running');

        $prepare = new \ReflectionMethod(DisclosureStageQueue::class, 'nextCandidate');
        $commit = new \ReflectionMethod(DisclosureStageQueue::class, 'commitCandidate');
        [$row, $artifacts, $snapshot] = \App\Doctrine\SqliteConnection::readTransactional($this->db, fn () => $prepare->invoke($this->queue));
        self::assertSame($run['id'], $row['id']);
        self::assertArrayHasKey($candidateId, $snapshot['contacts']['hints']);

        $other = \Doctrine\DBAL\DriverManager::getConnection(['driver'=>'pdo_sqlite', 'path'=>APP_TEST_ROOT.'/database.sqlite']);
        try {
            $other->transactional(fn () => match ($change) {
                'run' => $other->update('disclosure_stage_run', ['reason'=>'fixture_changed'], ['id'=>$candidateId]),
                'new_owner' => $other->executeStatement("UPDATE disclosure_stage_run SET details=json_set(details, '$.members', json_object(?,?)) WHERE id=?",
                    [$candidate->getId(), $run['basis'], $outsideId]),
                'reported' => $other->update('finding', ['contacted_at'=>'2026-11-27 20:00:00'], ['id'=>$candidate->getId()]),
                'draft_added' => $other->insert('gmail_draft_attempt', [
                    'attempt_id'=>'fixture-draft','case_key'=>'fixture-case','finding_id'=>$candidate->getId(),
                    'account'=>'fixture','fingerprint'=>'fixture-fingerprint','language'=>'en','content_sha256'=>str_repeat('0', 64),
                    'recipient'=>$choice['destination'],'subject'=>'Fixture draft','state'=>'verified','draft_id'=>'fixture-only',
                    'created_at'=>'2026-11-27 20:00:00','updated_at'=>'2026-11-27 20:00:00',
                ]),
                'joins_mailbox' => $other->update('finding_contact_route', ['destination'=>$choice['destination']],
                    ['finding_id'=>$outside->getId()]),
                'candidate_platform' => $other->executeStatement("INSERT INTO setting (id,value,updated_at)
                    VALUES ('stages.platform_domains','transition-fixture.net',CURRENT_TIMESTAMP)
                    ON CONFLICT(id) DO UPDATE SET value=excluded.value"),
                'route' => $other->update('finding_contact_route', ['destination'=>'another@transition.example'],
                    ['finding_id'=>$candidate->getId()]),
                'claim' => $other->insert('pipeline_claim', [
                    'resource_key'=>'host:'.$candidate->getDomain()->getHostname(), 'item_id'=>$candidateId, 'holder'=>'disclosure-stages',
                    'generation'=>1, 'fence'=>1, 'acquired_at'=>OperatorTime::stamp(new \DateTimeImmutable()),
                    'lease_until'=>OperatorTime::stamp(new \DateTimeImmutable('+15 minutes')),
                ]),
            });
        } finally {
            $other->close();
        }
        $result = $this->db->transactional(fn () => $artifacts->commit(fn () => $commit->invoke($this->queue, $row, [], $snapshot)));
        self::assertNull($result);
        self::assertEmpty($this->state($lead, 2, 'running')['details']['members'] ?? []);
        if (in_array($change, ['candidate_platform', 'draft_added'], true)) {
            $this->queue->once();
            $this->state($lead, 2, 'done');
            self::assertSame('fixture_candidate', $this->db->fetchOne('SELECT reason FROM disclosure_stage_run WHERE id=?', [$candidateId]));
        }
    }

    #[TestWith(['owner', false])]
    #[TestWith(['owner', true])]
    #[TestWith(['claim', false])]
    #[TestWith(['claim', true])]
    #[TestWith(['draft_edit', false])]
    #[TestWith(['draft_edit', true])]
    #[TestWith(['draft_receipt', false])]
    #[TestWith(['draft_receipt', true])]
    #[TestWith(['older_draft_edit', false])]
    #[TestWith(['older_draft_edit', true])]
    public function testStageTwoPreservesNestedCasesOnTheNextPlan(string $protection, bool $duringPlan): void
    {
        $choice = ['mode'=>'manual','revision'=>'none','channel'=>'email','destination'=>'security@ownership.example'];
        $routes = self::getContainer()->get(ContactRouteService::class);
        $lead = $this->finding('owner-lead-fixture.nl');
        $source = $this->finding('owner-source-fixture.nl');
        $member = $this->finding('owner-member-fixture.nl');
        $other = $this->finding('owner-other-fixture.nl');
        $available = $this->finding('owner-available-fixture.nl');
        foreach ([$lead, $source, $member, $available] as $case) $routes->save($case, $choice);
        $run = $this->queue->enqueue($lead, 2);
        $memberId = $this->legacyRun($member, $run, 'waiting', 'fixture_child');
        if ($protection === 'older_draft_edit') {
            $memberRun = $this->db->fetchAssociative('SELECT * FROM disclosure_stage_run WHERE id=?', [$memberId]);
            $this->db->insert('disclosure_stage_run', ['id'=>(string)Uuid::v7(), 'basis'=>'fixture-older-basis'] + $memberRun);
            $this->db->executeStatement("UPDATE disclosure_stage_run SET details=json_set(details, '$.supersededDraft.attemptId', 'fixture-attempt') WHERE id=?",
                [$memberId]);
        }
        $sourceId = $this->legacyRun($source, $run, 'waiting', 'fixture_source');
        $otherId = $this->legacyRun($other, $run, 'waiting', 'fixture_other');
        $availableId = $this->legacyRun($available, $run, 'waiting', 'fixture_available');
        $memberBasis = $this->queue->basis($member)['hash'];
        $sourceDetails = $this->queue->current($source->getId())['details'] + ['members'=>[$member->getId()=>$memberBasis]];
        if (in_array($protection, ['draft_receipt', 'older_draft_edit'], true)) {
            $sourceDetails['supersededDrafts'][$member->getId()] = ['attemptId'=>'fixture-attempt','draftId'=>'fixture-draft',
                'messageId'=>'fixture-message','contentSha256'=>str_repeat('0', 64),'receiptRevision'=>1];
            $this->db->insert('gmail_draft_attempt', [
                'attempt_id'=>'fixture-attempt','case_key'=>'fixture-case','finding_id'=>$member->getId(),
                'account'=>'fixture','fingerprint'=>'fixture-fingerprint','language'=>'en','content_sha256'=>str_repeat('0', 64),
                'recipient'=>$choice['destination'],'subject'=>'Fixture draft','state'=>'verified','draft_id'=>'fixture-draft',
                'message_id'=>'fixture-message','receipt_revision'=>1,'created_at'=>'2026-11-27 20:00:00','updated_at'=>'2026-11-27 20:00:00',
            ]);
        }
        $this->db->update('disclosure_stage_run', ['details'=>ReportRoundCatalog::json($sourceDetails)], ['id'=>$sourceId]);
        $claim = static fn (string $finding, string $item): array => [
            'resource_key'=>'finding:'.$finding,'item_id'=>$item,'holder'=>'disclosure-stages','generation'=>1,'fence'=>1,
            'acquired_at'=>OperatorTime::stamp(new \DateTimeImmutable()),'lease_until'=>OperatorTime::stamp(new \DateTimeImmutable('+15 minutes')),
        ];
        $this->db->insert('pipeline_claim', $claim($source->getId(), $sourceId));
        $this->queue->once();
        $this->state($lead, 2, 'running');
        self::assertSame($sourceId, $this->queue->current($member->getId())['id']);

        $prepare = new \ReflectionMethod(DisclosureStageQueue::class, 'nextCandidate');
        $commit = new \ReflectionMethod(DisclosureStageQueue::class, 'commitCandidate');
        if ($duringPlan) {
            [$row, $artifacts, $snapshot] = \App\Doctrine\SqliteConnection::readTransactional($this->db,
                fn () => $prepare->invoke($this->queue));
            self::assertSame($run['id'], $row['id']);
            self::assertContains($sourceId, array_map(static fn (array $merge): string => $merge[0]['id'], $snapshot['contacts']['plan']['merges']));
        }
        $otherDb = \Doctrine\DBAL\DriverManager::getConnection(['driver'=>'pdo_sqlite', 'path'=>APP_TEST_ROOT.'/database.sqlite']);
        try {
            match ($protection) {
                'owner' => $otherDb->executeStatement("UPDATE disclosure_stage_run SET details=json_set(details, '$.members', json_object(?,?)) WHERE id=?",
                    [$member->getId(), $memberBasis, $otherId]),
                'claim' => $otherDb->insert('pipeline_claim', $claim($member->getId(), $otherId)),
                'draft_edit', 'older_draft_edit' => $otherDb->executeStatement("UPDATE disclosure_stage_run SET details=json_set(details, '$.deleteIssue', 'gmail_changed_by_user') WHERE id=?",
                    [$memberId]),
                'draft_receipt' => $otherDb->update('gmail_draft_attempt', ['receipt_revision'=>2, 'content_sha256'=>str_repeat('1', 64)],
                    ['attempt_id'=>'fixture-attempt']),
            };
        } finally {
            $otherDb->close();
        }
        $sourceBefore = $this->db->fetchAssociative('SELECT * FROM disclosure_stage_run WHERE id=?', [$sourceId]);
        $memberBefore = $this->db->fetchAssociative('SELECT * FROM disclosure_stage_run WHERE id=?', [$memberId]);
        $claimsBefore = $this->db->fetchAllAssociative('SELECT * FROM pipeline_claim WHERE item_id IN (?,?) ORDER BY id', [$sourceId, $otherId]);
        $draftBefore = $this->db->fetchAllAssociative('SELECT * FROM gmail_draft_attempt WHERE finding_id=?', [$member->getId()]);
        if ($duringPlan) {
            self::assertNull($this->db->transactional(fn () => $artifacts->commit(fn () => $commit->invoke($this->queue, $row, [], $snapshot))));
            self::assertArrayNotHasKey('members', $this->state($lead, 2, 'running')['details']);
        }

        $this->queue->once();
        $finished = $this->state($lead, 2, 'done');
        self::assertSame([$available->getId()], array_keys($finished['details']['members']));
        self::assertSame('merged_into', $this->db->fetchOne('SELECT reason FROM disclosure_stage_run WHERE id=?', [$availableId]));
        self::assertSame($protection === 'owner' ? $otherId : $sourceId, $this->queue->current($member->getId())['id']);
        self::assertSame($sourceBefore, $this->db->fetchAssociative('SELECT * FROM disclosure_stage_run WHERE id=?', [$sourceId]));
        self::assertSame($memberBefore, $this->db->fetchAssociative('SELECT * FROM disclosure_stage_run WHERE id=?', [$memberId]));
        self::assertSame($claimsBefore, $this->db->fetchAllAssociative('SELECT * FROM pipeline_claim WHERE item_id IN (?,?) ORDER BY id', [$sourceId, $otherId]));
        self::assertSame($draftBefore, $this->db->fetchAllAssociative('SELECT * FROM gmail_draft_attempt WHERE finding_id=?', [$member->getId()]));
    }

    public function testStageTwoPlansLargeMailboxGroupsBeforeTakingTheWriter(): void
    {
        $choice = ['mode'=>'manual','revision'=>'none','channel'=>'email','destination'=>'security@queue.example'];
        $routes = self::getContainer()->get(ContactRouteService::class);
        $lead = $this->finding('mailbox-lead-fixture.nl');
        $routes->save($lead, $choice);
        $run = $this->queue->enqueue($lead, 2);
        $sources = [];
        for ($i = 0; $i < 23; ++$i) {
            $case = $this->finding("mailbox-source-$i-fixture.nl");
            $routes->save($case, $choice);
            $sources[] = $this->legacyRun($case, $run, 'waiting', 'fixture_candidate');
        }
        $this->queue->once();
        $this->state($lead, 2, 'running');

        $writerLocked = false;
        $signatureReads = $lockedBasisReads = $lockedMembershipReads = 0;
        $this->observeSql(static function (string $message, array $context) use (
            &$writerLocked, &$signatureReads, &$lockedBasisReads, &$lockedMembershipReads,
        ): void {
            $sql = $context['sql'] ?? null;
            if ($sql === 'BEGIN IMMEDIATE') $writerLocked = true;
            if ($sql === 'COMMIT') $writerLocked = false;
            if ($writerLocked && $sql !== null) {
                if (str_contains($sql, 'SELECT p.snapshot_sha256, p.snapshot_json')) ++$lockedBasisReads;
                if (str_contains($sql, 'JOIN json_each(CASE WHEN json_valid(r.details)')) ++$lockedMembershipReads;
                self::assertStringNotContainsString("FROM json_each(details,'$.members') WHERE key=:finding", $sql);
                self::assertStringNotContainsString('newer.rowid>r.rowid', $sql);
            }
            if ($sql !== null && str_contains($sql, 'SELECT COALESCE(poc_url,url) FROM finding')) {
                self::assertFalse($writerLocked);
                ++$signatureReads;
            }
        }, fn () => $this->queue->once());

        self::assertSame(24, $signatureReads);
        self::assertSame(1, $lockedBasisReads);
        self::assertSame(2, $lockedMembershipReads);
        $finished = $this->state($lead, 2, 'done');
        self::assertCount(23, $finished['details']['members']);
        foreach ($sources as $source) {
            self::assertSame('merged_into', $this->db->fetchOne('SELECT reason FROM disclosure_stage_run WHERE id=?', [$source]));
        }
    }

    public function testMailboxCandidateIndexIsAdditiveAndReversible(): void
    {
        $index = 'idx_finding_contact_route_email_mailbox';
        $this->migrate('20261127060000');
        $this->migrate('20261127060000');
        $detail = $this->db->fetchOne('SELECT sql FROM sqlite_master WHERE name=?', [$index]);
        self::assertStringContainsString('lower(destination)', $detail);
        $plan = $this->db->fetchAssociative("EXPLAIN QUERY PLAN SELECT finding_id FROM finding_contact_route
            WHERE channel='email' AND lower(destination)=lower(?)", ['security@fixture.example']);
        self::assertStringContainsString($index, $plan['detail']);
        $this->migrate('20261127060000', down:true);
        self::assertFalse($this->db->fetchOne('SELECT 1 FROM sqlite_master WHERE name=?', [$index]));
    }

    public function testMailboxInventoryResolvesTransitiveGroupsThroughMembersAndHostFilter(): void
    {
        $a = $this->finding('agency-member.example.org');
        $b = $this->finding('www.transitive.co.uk');
        $c = $this->finding('shop.transitive.co.uk');
        $choice = ['mode'=>'manual','revision'=>'none','channel'=>'email','destination'=>'security@agency.example'];
        $routes = self::getContainer()->get(ContactRouteService::class);
        $routes->save($a, $choice);
        $routes->save($b, $choice);
        $run = $this->queue->enqueue($a, 2);
        $cRun = $this->legacyRun($c, $run);
        $bRun = $this->legacyRun($b, $run);
        self::assertSame([], $this->queue->bundleMailboxesPreview(['unrelated.example'])['groups']);
        $hosts = ['shop.transitive.co.uk'];
        $preview = $this->queue->bundleMailboxesPreview($hosts);
        self::assertSame([$bRun, $cRun], array_keys($preview['groups'][$run['id']]['sources']));
        self::assertSame(1, $this->queue->bundleMailboxes($preview, $hosts));
        self::assertSame($run['id'], $this->queue->current($c->getId())['id']);
        self::assertSame([], $this->queue->bundleMailboxesPreview()['groups']);
        $this->queue->once();
        $this->queue->once();
        $this->state($c, 2, 'done');
        self::assertSame($choice['destination'], $routes->state($c)['selected']['destination']);
    }

    public function testMailboxConfirmationMarksSentMatchForFollowUp(): void
    {
        $sent = $this->findingWithGmailDraft('sent-match.example.org');
        $prior = $this->queue->current($sent->getId());
        $this->db->update('gmail_draft_follow_up', ['status'=>'sent'], ['finding_id'=>$sent->getId()]);
        $open = $this->finding('open-match.example.net');
        self::getContainer()->get(ContactRouteService::class)->save($open, [
            'mode'=>'manual','revision'=>'none','channel'=>'email','destination'=>'security@sent-match.example.org',
        ]);
        $run = $this->queue->enqueue($open, 5);
        $this->db->update('disclosure_stage_run', ['stage'=>5,'state'=>'waiting','reason'=>'gmail_ready'], ['id'=>$run['id']]);
        $app = new Application();
        $command = new \App\Command\DisclosureBundleMailboxesCommand($this->queue);
        $app->add($command);
        $test = new CommandTester($command);
        $filter = ['--host'=>[$sent->getDomain()->getHostname()]];
        self::assertSame(0, $test->execute($filter + ['--dry-run'=>true]));
        self::assertStringContainsString($open->getDomain()->getHostname(), $test->getDisplay());
        $this->state($open, 5, 'waiting', 'gmail_ready');
        $test->setInputs(['j']);
        self::assertSame(0, $test->execute($filter));
        self::assertSame($prior['id'], $this->state($open, 5, 'blocked', 'follow_up_contact')['details']['followUpOf']);
        self::assertSame([], $this->queue->bundleMailboxesPreview()['sent']);
        self::assertSame(1, $this->gmailCalls);
    }

    public function testWaitingAndIncompleteStageClaimsStayActive(): void
    {
        $guard = self::getContainer()->get(DisclosureStageGuard::class);
        foreach ([[3,'waiting'], [4,'waiting'], [5,'waiting'], [3,'done'], [4,'done']] as [$stage,$state]) {
            $host = "$state-$stage.claim-status.example.org";
            $lead = $this->finding($host);
            $run = $this->queue->enqueue($lead, 5);
            self::assertNull($guard->reserve($run, $host)['reason']);
            $this->db->update('disclosure_stage_run', ['stage'=>$stage,'state'=>$state], ['id'=>$run['id']]);
            $member = $this->finding($host, path:'/distinct?q=');
            $other = ['id'=>$this->legacyRun($member, $run), 'finding_id'=>$member->getId(), 'details'=>[]];
            self::assertSame([$run['id']], $guard->holders($other, $host, true));
            self::assertSame('claim_conflict', $guard->reserve($other, $host)['reason']);
            self::assertGreaterThan(0, (int)$this->db->fetchOne('SELECT COUNT(*) FROM pipeline_claim WHERE item_id=? AND released_at IS NULL', [$run['id']]));
        }
    }

    public function testFirstConfirmedEvidenceReplacesContentWhileKeepingVerifiedCarrier(): void
    {
        $host = 'confirmed-order.example.org';
        $lead = $this->findingWithGmailDraft($host);
        $run = $this->queue->current($lead->getId());
        $earlier = $this->finding($host, path:'/earlier?s=');
        $assessment = $this->db->fetchAssociative('SELECT * FROM finding_assessment WHERE finding_id=?', [$earlier->getId()]);
        $assessment['id'] = (string)Uuid::v7();
        $assessment['assessed_at'] = '2020-01-01 00:00:00';
        $this->db->insert('finding_assessment', $assessment);
        self::getContainer()->get(ReportProjectionService::class)->refresh($earlier);
        $earlierRun = $this->legacyRun($earlier, $run);
        $choice = ['mode'=>'manual','revision'=>'none','channel'=>'email','destination'=>'security@'.$host];
        $routes = self::getContainer()->get(ContactRouteService::class);
        $routes->save($earlier, $choice);
        $preview = $this->queue->bundleMailboxesPreview();
        self::assertSame([$earlierRun], array_keys($preview['groups'][$run['id']]['sources']));
        self::assertSame(1, $preview['duplicates']);
        self::assertSame(1, $this->queue->bundleMailboxes($preview));
        $replacement = $this->state($lead, 3, 'running');
        self::assertSame($run['id'], $replacement['id']);
        self::assertSame($earlier->getId(), $replacement['details']['evidenceLead']);
        self::assertSame('draft-1', $replacement['details']['replaceOf']['draftId']);
        $details = $replacement['details'];
        $basis = self::getContainer()->get(ReportRoundService::class)->basis($lead, 'en', true, array_keys($details['members']), bundleRun:$run['id'])['basis'];
        self::assertTrue(str_contains($basis['technical'], $earlier->getPocUrl()));
        self::assertFalse(str_contains($basis['technical'], $lead->getPocUrl()));
        self::assertSame([], $this->queue->bundleMailboxesPreview()['groups']);
    }

    public function testDifferentCompleteComponentSetsStayAsSeparateFindingsInBundle(): void
    {
        $lead = $this->finding('components.example.org');
        $case = $this->finding('components.example.org', path:'/distinct?s=');
        $this->setSnapshotComponents($case, ['xss_confirmed','lfi_suspected']);
        $run = $this->queue->enqueue($lead, 2);
        $this->queue->enqueue($case, 2);
        $current = $this->queue->current($case->getId());
        self::assertSame($run['id'], $current['id']);
        self::assertArrayHasKey($case->getId(), $current['details']['members']);
        self::assertArrayNotHasKey($case->getId(), $current['details']['duplicates'] ?? []);
    }

    public function testInventoryRestoresSuppressedComponentsAndEarlierEvidenceOnTheVerifiedCarrier(): void
    {
        $host = 'restore-fixture.example.org';
        $lead = $this->findingWithGmailDraft($host);
        $run = $this->queue->current($lead->getId());
        $earlier = $this->finding($host, path:'/first?s=fixture');
        $distinct = $this->finding($host, path:'/distinct?s=fixture');
        $later = $this->finding($host, path:'/later?s=fixture');
        $this->setSnapshotComponents($distinct, ['xss_confirmed','lfi_suspected'], ['xss_confirmed'=>'confirmed','lfi_suspected'=>'suspected']);
        $assessment = $this->db->fetchAssociative('SELECT * FROM finding_assessment WHERE finding_id=?', [$earlier->getId()]);
        $assessment['id'] = (string)Uuid::v7();
        $assessment['assessed_at'] = '2020-01-01 00:00:00';
        $this->db->insert('finding_assessment', $assessment);
        self::getContainer()->get(ReportProjectionService::class)->refresh($earlier);
        $reference = ['runId'=>$run['id'], 'findingId'=>$lead->getId()];
        foreach ([$earlier, $distinct, $later] as $finding) {
            $obsolete = $this->legacyRun($finding, $run, 'blocked', 'duplicate_finding');
            $this->db->update('disclosure_stage_run', ['details'=>ReportRoundCatalog::json(['duplicateOf'=>$reference])], ['id'=>$obsolete]);
            $run['details']['duplicates'][$finding->getId()] = $reference + ['basis'=>$this->queue->basis($finding)['hash']];
        }
        $this->db->update('disclosure_stage_run', ['details'=>ReportRoundCatalog::json($run['details'])], ['id'=>$run['id']]);
        $command = new CommandTester(new \App\Command\DisclosureBundleMailboxesCommand($this->queue));
        self::assertSame(0, $command->execute(['--dry-run'=>true]));
        self::assertStringContainsString('Befunde wiederhergestellt 2', $command->getDisplay());
        $preview = $this->queue->bundleMailboxesPreview();
        self::assertSame(2, $preview['restored']);
        self::assertSame(1, $this->queue->bundleMailboxes($preview));
        $details = $this->state($lead, 3, 'running')['details'];
        self::assertSame($run['id'], $this->queue->current($distinct->getId())['id']);
        self::assertEqualsCanonicalizing([$earlier->getId(), $distinct->getId()], array_keys($details['members']));
        self::assertSame($earlier->getId(), $details['evidenceLead']);
        self::assertSame($earlier->getId(), $this->queue->current($later->getId())['details']['duplicateOf']['findingId']);
        self::assertSame('draft-1', $details['replaceOf']['draftId']);
        $basis = self::getContainer()->get(ReportRoundService::class)->basis($lead, 'en', true, array_keys($details['members']), bundleRun:$run['id'])['basis'];
        self::assertTrue(str_contains($basis['technical'], $earlier->getPocUrl()));
        self::assertFalse(str_contains($basis['technical'], $lead->getPocUrl()));
        self::assertSame([], $this->queue->bundleMailboxesPreview()['groups']);
    }

    public function testInventoryRestoresAnIndependentDuplicateAtItsOwnContactChoice(): void
    {
        $host = 'restore-separate.example.org';
        $distinct = $this->finding($host, path:'/components?s=marker');
        $this->setSnapshotComponents($distinct, ['xss_confirmed','lfi_suspected']);
        $obsolete = $this->legacyRun($distinct, ['target'=>5, 'details'=>[]], 'blocked', 'duplicate_finding');
        $lead = $this->findingWithGmailDraft($host);
        $run = $this->queue->current($lead->getId());
        $withoutLegacyRun = $this->finding($host, path:'/fixture?q=marker');
        $trueDuplicate = $this->finding($host, path:'/later?s=marker');
        $route = self::getContainer()->get(ContactRouteService::class);
        $worklist = self::getContainer()->get(ContactWorklist::class);
        $mailbox = 'office@example.net';
        $reference = ['runId'=>$run['id'], 'findingId'=>$lead->getId()];
        $this->db->update('disclosure_stage_run', ['details'=>ReportRoundCatalog::json(['duplicateOf'=>$reference])], ['id'=>$obsolete]);
        foreach ([$distinct, $withoutLegacyRun, $trueDuplicate] as $finding) {
            self::assertTrue($worklist->add($finding->getId()));
            $route->save($finding, ['mode'=>'manual','revision'=>'none','channel'=>'email','destination'=>$mailbox]);
            $run['details']['duplicates'][$finding->getId()] = $reference + ['basis'=>$this->queue->basis($finding)['hash']];
        }
        $this->db->update('disclosure_stage_run', ['details'=>ReportRoundCatalog::json($run['details'])], ['id'=>$run['id']]);
        $preview = $this->queue->bundleMailboxesPreview([$host]);
        self::assertSame([2,2,1,3,0], [$preview['restored'], $preview['standalone'], $preview['before'], $preview['after'], $preview['drafts']]);
        self::assertSame(1, $this->queue->bundleMailboxes($preview, [$host]));

        $details = $this->state($lead, 5, 'done')['details'];
        self::assertSame([$trueDuplicate->getId()], array_keys($details['duplicates']));
        self::assertSame($obsolete, $this->state($distinct, 2, 'waiting', 'contact_decision')['id']);
        foreach ([$distinct, $withoutLegacyRun] as $finding) {
            $restored = $this->state($finding, 2, 'waiting', 'contact_decision');
            self::assertSame($finding->getId(), $restored['finding_id']);
            self::assertSame($mailbox, $route->state($finding)['selected']['destination']);
        }
        self::assertSame([], $this->queue->bundleMailboxesPreview([$host])['groups']);
        self::assertSame(1, $this->gmailCalls);
    }

    public function testSuspectedPlatformStaysSeparateAndConfirmedPlatformUsesRootOnly(): void
    {
        $container = self::getContainer();
        $settings = $container->get(SettingsService::class);
        self::assertSame([], SettingsService::parsePlatformDomains($settings->platformDomainsSetting()));
        self::assertNull(SettingsService::parsePlatformDomains('tenant.platform.example'));
        $root = 'shared-platform-example.org';
        $leads = $runs = [];
        // Persist the hint before the runs to exercise the early-enqueue path.
        foreach (['borough-one','borough-two','borough-three'] as $tenant) $leads[] = $this->finding("$tenant.$root");
        $route = $container->get(ContactRouteService::class);
        foreach ($leads as $i => $case) {
            if ($i > 0) $route->save($case, ['mode'=>'manual','revision'=>'none','channel'=>'email','destination'=>"tenant-$i@example.net"]);
            $runs[] = $this->queue->enqueue($case, 5)['id'];
        }
        self::assertCount(3, array_unique($runs));
        $suspect = $this->queue->bundleMailboxesPreview();
        self::assertSame([], $suspect['groups']);
        self::assertCount(3, $suspect['suspected'][$root]);
        $settings->save(['stages.platform_domains'=>$root,'ai.round.writer'=>'dry-run','ai.round.reviewer'=>'dry-run']);
        $this->securityOutcome = new ContactDiscoveryResult('found', "https://$root/impressum",
            [['channel'=>'email','value'=>"security@$root"]], metadata:['local_page'=>'imprint','operator'=>'Example Platform']);
        $confirmed = $this->queue->bundleMailboxesPreview();
        self::assertCount(1, $confirmed['platforms'][$root]);
        self::assertSame([], $confirmed['suspected']);
        self::assertSame(1, $this->queue->bundleMailboxes($confirmed));
        self::assertSame([], $this->queue->bundleMailboxesPreview()['groups']);
        for ($i=0; $i<4; ++$i) $this->queue->once();
        $container->get(ReportRoundWorker::class)->once();
        $this->queue->once();
        $run = $this->queue->current($leads[0]->getId());
        $draft = $container->get(CaseEmailQueue::class)->draft($leads[0], $run['details']['round'],$run['details']['writer']);
        self::assertSame("security@$root", $draft['recipient']);
        self::assertStringContainsString('Hello Example Platform,', $draft['body']);
        foreach ($leads as $i => $case) {
            self::assertSame(1, substr_count($draft['body'], 'Site: '.$case->getDomain()->getHostname()));
            self::assertSame($i === 0 ? null : "tenant-$i@example.net", $route->state($case)['selected']['destination'] ?? null);
        }
        self::assertSame(1, $this->researchCalls);
        self::assertSame(0, (int)$this->db->fetchOne('SELECT COUNT(*) FROM contact_research_job'));
        self::assertSame(1, (int)$this->db->fetchOne('SELECT COUNT(*) FROM ai_text_round'));
        $this->queue->once();
        $this->approveDisclosureReview($container->get(ReportRoundWorker::class), 3);
        $this->queue->once();
        $this->queue->once();
        $this->state($leads[0], 5, 'waiting', 'gmail_ready');
        $this->assertEmailLintCommandReads($leads[0]->getDomain()->getHostname(), 'ready');
        $this->queue->change($leads[0]->getId(), 'gmail');
        $this->queue->once();
        $this->state($leads[0], 5, 'done');
        self::assertSame(1, $this->gmailCalls);
        self::assertSame("security@$root", $this->db->fetchOne('SELECT recipient FROM gmail_draft_attempt WHERE finding_id=?', [$leads[0]->getId()]));
    }

    public function testPlatformBundleCapsTenantsAndPlansEachCaseBeforeTakingTheWriter(): void
    {
        $container = self::getContainer();
        $settings = $container->get(SettingsService::class);
        self::assertSame(25, $settings->platformBundleTenants());
        $settings->save(['stages.platform_bundle_tenants'=>'250']);
        self::assertSame(25, $settings->platformBundleTenants());
        $root = 'large-platform-example.org';
        $cases = [];
        for ($i = 0; $i < 27; ++$i) $cases[] = $this->finding("tenant-$i.$root");
        $runs = [];
        foreach ($cases as $finding) $runs[] = $this->queue->enqueue($finding, 3)['id'];
        self::assertCount(27, array_unique($runs));
        $settings->save(['stages.platform_domains'=>$root, 'ai.round.writer'=>'dry-run']);
        $this->securityOutcome = new ContactDiscoveryResult('found', 'https://'.$root.'/.well-known/security.txt',
            [['channel'=>'email','value'=>'security@'.$root]]);

        $preview = $this->queue->bundleMailboxesPreview();
        $sizes = array_map('count', array_values($preview['platforms'][$root]));
        self::assertSame([25, 2], $sizes);
        $queries = [];
        $this->observeSql(static function (string $message, array $context) use (&$queries): void {
            if (isset($context['sql'])) $queries[] = $context['sql'];
        }, fn () => self::assertSame(2, $this->queue->bundleMailboxes($preview)));
        $writerLocked = false;
        $writeTransactions = $lockedMembershipReads = 0;
        $basisReads = $signatureReads = 0;
        foreach ($queries as $sql) {
            if ($sql === 'BEGIN IMMEDIATE') {
                $writerLocked = true;
                ++$writeTransactions;
            }
            if ($sql === 'COMMIT') $writerLocked = false;
            if ($writerLocked) {
                if (str_contains($sql, 'JOIN json_each(CASE WHEN json_valid(r.details)')) ++$lockedMembershipReads;
                self::assertStringNotContainsString("FROM json_each(details,'$.members') WHERE key=:finding", $sql);
            }
            if (str_contains($sql, 'SELECT p.snapshot_sha256, p.snapshot_json')) {
                self::assertFalse($writerLocked);
                ++$basisReads;
            }
            if (str_contains($sql, 'SELECT COALESCE(poc_url,url) FROM finding')) {
                self::assertFalse($writerLocked);
                ++$signatureReads;
            }
        }
        self::assertSame(2, $writeTransactions);
        self::assertSame(2, $lockedMembershipReads);
        self::assertSame(27, $basisReads);
        self::assertSame(27, $signatureReads);

        for ($i = 0; $i < 8; ++$i) $this->queue->once();
        $grouping = $container->get(\App\Service\DisclosureGrouping::class);
        foreach (array_keys($preview['groups']) as $id) {
            $run = $this->queue->current($preview['groups'][$id]['finding']);
            self::assertSame('security@'.$root, $grouping->platformContact($run)['destination']);
            self::assertArrayHasKey('writer', $run['details']);
        }
    }

    private function observeSql(callable $listener, callable $operation): void
    {
        $logger = $this->createMock(\Psr\Log\LoggerInterface::class);
        $logger->method('debug')->willReturnCallback($listener);
        $logging = new \Doctrine\DBAL\Logging\Middleware($logger);
        $observed = new \App\Doctrine\SqliteDriver($logging->wrap(new \Doctrine\DBAL\Driver\PDO\SQLite\Driver()), 1000, true, new NullLogger(), false);
        $driver = new \ReflectionProperty(Connection::class, 'driver');
        $original = $this->db->getDriver();
        $this->db->close();
        $driver->setValue($this->db, $observed);
        try {
            $operation();
        } finally {
            $this->db->close();
            $driver->setValue($this->db, $original);
        }
    }

    public function testConfiguredPlatformTenantLimitAlsoAppliesAtEnqueue(): void
    {
        $root = 'limited-platform-example.org';
        self::getContainer()->get(SettingsService::class)->save(['stages.platform_domains'=>$root, 'stages.platform_bundle_tenants'=>'2']);
        $ids = [];
        foreach (['first', 'www.first', 'second', 'third', 'fourth'] as $tenant) {
            $ids[] = $this->queue->enqueue($this->finding("$tenant.$root"), 3)['id'];
        }
        self::assertSame([$ids[0], $ids[0], $ids[0], $ids[3], $ids[3]], $ids);
        self::assertNotSame($ids[0], $ids[3]);
        self::assertSame([], $this->queue->bundleMailboxesPreview()['groups']);
    }

    public function testIpv4ClaimDoesNotInterruptThePoll(): void
    {
        $ipv4 = $this->finding('192.0.2.10');
        $regular = $this->finding('regular-claim.example.org');
        $ipRun = $this->queue->enqueue($ipv4, 1);
        $regularRun = $this->queue->enqueue($regular, 1);

        self::assertSame($ipRun['id'], $this->queue->once()['job']);
        $this->state($ipv4, 1, 'blocked', 'claims_unavailable');
        self::assertSame([], $this->db->fetchFirstColumn('SELECT resource_key FROM pipeline_claim WHERE item_id=?', [$ipRun['id']]));
        self::assertSame($regularRun['id'], $this->queue->once()['job']);
        self::assertNotNull($this->research->once());
        self::assertSame($regularRun['id'], $this->queue->once()['job']);
        $this->state($regular, 1, 'done');
    }

    #[DataProvider('platformContactSources')]
    public function testPlatformContactRequiresAnOfficialFinalSource(array $redirectHosts, bool $allowed): void
    {
        $root = 'platform-source.org';
        $tenant = 'tenant.'.$root;
        self::getContainer()->get(SettingsService::class)->save(['stages.platform_domains'=>$root]);
        $path = '/.well-known/security.txt';
        $responses = [];
        foreach ($redirectHosts as $host) {
            $responses[] = new MockResponse('', ['http_code'=>301, 'response_headers'=>['Location: https://'.$host.$path]]);
        }
        $responses[] = new MockResponse("Contact: mailto:security@operator.example.net\nExpires: 2099-10-10T12:00:00Z\n",
            ['response_headers'=>['Content-Type: text/plain']]);
        $this->securityOutcome = (new SecurityTxtProvider(new MockHttpClient($responses)))->discover($root);
        self::assertSame('https://'.($redirectHosts ? end($redirectHosts) : $root).$path, $this->securityOutcome->source);
        $finding = $this->finding($tenant);
        $this->queue->enqueue($finding, 2);
        for ($step = 0; $step < 3; ++$step) $this->queue->once();
        if ($allowed) {
            $this->state($finding, 2, 'done');
        } else {
            $this->state($finding, 1, 'waiting', 'platform_contact_missing');
            self::assertSame(0, $this->gmailCalls);
        }
    }

    public static function platformContactSources(): iterable
    {
        yield 'apex' => [[], true];
        yield 'www' => [['www.platform-source.org'], true];
        yield 'tenant file' => [['tenant.platform-source.org'], false];
        yield 'operator domain' => [['operator.example.net'], true];
        yield 'www delegates' => [['www.platform-source.org','operator.example.net'], true];
        yield 'tenant delegates' => [['tenant.platform-source.org','operator.example.net'], false];
    }

    public function testLegacyPlatformContactIsResearchedAgainBeforeGmail(): void
    {
        $root = 'legacy-platform.org';
        self::getContainer()->get(SettingsService::class)->save(['stages.platform_domains'=>$root]);
        $finding = $this->finding('tenant.'.$root);
        $run = $this->queue->enqueue($finding, 5);
        $run['details']['platformResearch'] = ['domain'=>$root, 'source'=>'https://'.$root.'/.well-known/security.txt', 'status'=>'found',
            'contacts'=>[['channel'=>'email','value'=>'security@old-contact.example']]];
        $this->db->update('disclosure_stage_run', ['stage'=>5,'details'=>ReportRoundCatalog::json($run['details'])], ['id'=>$run['id']]);
        $this->queue->once();
        self::assertArrayNotHasKey('platformResearch', $this->state($finding, 1, 'running')['details']);
        $this->queue->once();
        $this->queue->once();
        $this->state($finding, 1, 'waiting', 'platform_contact_missing');
        self::assertSame(1, $this->researchCalls);
        self::assertSame(0, $this->gmailCalls);
    }

    public function testSinglePlatformTenantCreatesTheWriterRoundAndReportsChangedMembership(): void
    {
        $root = 'writer-platform.org';
        $container = self::getContainer();
        $container->get(SettingsService::class)->save(['stages.platform_domains'=>$root, 'ai.round.writer'=>'dry-run']);
        $this->contacts = [['channel'=>'email','value'=>'security@'.$root]];
        $tenant = $this->finding('tenant.'.$root);
        $this->queue->enqueue($tenant, 3);
        for ($step = 0; $step < 4; ++$step) $this->queue->once();
        $run = $this->state($tenant, 3, 'running');
        self::assertNotEmpty($run['details']['writer']);
        self::assertNotNull($container->get(ReportRoundWorker::class)->once());
        $this->queue->once();
        $this->state($tenant, 3, 'done');
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('Disclosure bundle changed.');
        $container->get(\App\Service\DisclosureGrouping::class)->reportGrouping($run['id'], $tenant, [$tenant->getId()]);
    }

    #[DataProvider('preGmailStages')]
    public function testExistingBundleIsHeldWhenAnotherTenantMakesItsPlatformSuspect(int $stage): void
    {
        $root = 'suspected-fixture.org';
        $lead = $this->finding('borough-one.'.$root);
        $member = $this->finding('borough-two.'.$root);
        $run = $this->queue->enqueue($lead, 5);
        $this->queue->enqueue($member, 5);
        $members = $this->queue->current($lead->getId())['details']['members'];
        self::assertArrayHasKey($member->getId(), $members);
        $this->finding('borough-three.'.$root);
        $this->db->update('disclosure_stage_run', ['stage'=>$stage], ['id'=>$run['id']]);
        $preview = $this->queue->bundleMailboxesPreview();
        self::assertArrayHasKey($run['id'], $preview['suspected'][$root]);
        self::assertSame([], $preview['groups']);

        $this->queue->once();
        $held = $this->state($lead, $stage, 'waiting', 'platform_suspected');
        self::assertSame($members, $held['details']['members']);
        self::assertSame(1, (int)$this->db->fetchOne('SELECT COUNT(*) FROM disclosure_stage_run'));
        self::assertSame(0, $this->gmailCalls);
        $this->queue->change($lead->getId(), 'advance');
        $this->state($lead, $stage, 'waiting', 'platform_suspected');
    }

    public static function preGmailStages(): iterable
    {
        foreach (range(1, 5) as $stage) yield 'stage '.$stage => [$stage];
    }

    public function testAlreadyQueuedWriterPausesWhenBundleBecomesSuspect(): void
    {
        $root = 'writer-suspicion.org';
        $container = self::getContainer();
        $container->get(SettingsService::class)->save(['ai.round.writer'=>'dry-run']);
        $lead = $this->finding('borough-one.'.$root);
        $member = $this->finding('borough-two.'.$root);
        $routes = $container->get(ContactRouteService::class);
        $contact = ['mode'=>'manual','revision'=>'none','channel'=>'email','destination'=>'security@'.$root];
        $routes->save($lead, $contact);
        $routes->save($member, $contact);
        $this->queue->enqueue($lead, 3);
        $this->queue->enqueue($member, 3);
        for ($step = 0; $step < 3; ++$step) $this->queue->once();
        $writer = $this->state($lead, 3, 'running')['details']['writer'];
        $this->finding('borough-three.'.$root);
        self::assertNull($container->get(ReportRoundWorker::class)->claim());
        $this->queue->once();
        self::assertSame($writer, $this->state($lead, 3, 'waiting', 'platform_suspected')['details']['writer']);
        self::assertSame('queued', $this->db->fetchOne('SELECT state FROM ai_text_job WHERE id=?', [$writer]));
    }

    #[DataProvider('sameTenantRuns')]
    public function testSuspectedPlatformHoldsRunsWithOnlyOneTenantHost(bool $bundle): void
    {
        $root = 'single-suspicion.org';
        $host = 'borough-one.'.$root;
        $lead = $this->finding($host);
        $run = $this->queue->enqueue($lead, 5);
        if ($bundle) $this->queue->enqueue($this->finding($host, path:'/fixture?q=marker'), 5);
        $this->finding('borough-two.'.$root);
        $this->finding('borough-three.'.$root);
        $this->db->update('disclosure_stage_run', ['stage'=>5,'state'=>'running'], ['id'=>$run['id']]);
        $this->queue->once();
        $held = $this->state($lead, 5, 'waiting', 'platform_suspected');
        self::assertCount((int)$bundle, $held['details']['members'] ?? []);
        self::assertSame(0, $this->gmailCalls);
    }

    public static function sameTenantRuns(): iterable
    {
        yield 'single finding' => [false];
        yield 'two findings on one host' => [true];
    }

    public function testConfirmedPlatformMemberHoldsAnAlreadyQueuedWriterAndGmailApproval(): void
    {
        $container = self::getContainer();
        $settings = $container->get(SettingsService::class);
        $settings->save(['ai.round.writer'=>'dry-run']);
        $root = 'confirmed-mix.org';
        $lead = $this->finding('other-operator.example.org');
        $member = $this->finding('borough-one.'.$root);
        $route = $container->get(ContactRouteService::class);
        foreach ([$lead, $member] as $finding) {
            $route->save($finding, ['mode'=>'manual','revision'=>'none','channel'=>'email','destination'=>'security@example.net']);
            $this->queue->enqueue($finding, 5);
        }
        for ($step = 0; $step < 4; ++$step) $this->queue->once();
        $run = $this->state($lead, 3, 'running');
        $writer = $run['details']['writer'];
        $members = $run['details']['members'];
        self::assertArrayHasKey($member->getId(), $members);

        $settings->save(['stages.platform_domains'=>$root]);
        self::assertNull($container->get(ReportRoundWorker::class)->claim());
        $preview = $this->queue->bundleMailboxesPreview();
        self::assertEqualsCanonicalizing(['other-operator.example.org', 'borough-one.'.$root], $preview['mixed'][$run['id']]);
        self::assertSame([], $preview['groups']);
        $this->queue->once();
        self::assertSame($members, $this->state($lead, 3, 'waiting', 'platform_mixed_group')['details']['members']);
        self::assertSame('queued', $this->db->fetchOne('SELECT state FROM ai_text_job WHERE id=?', [$writer]));

        $this->db->update('disclosure_stage_run', ['stage'=>5,'state'=>'waiting','reason'=>'gmail_ready'], ['id'=>$run['id']]);
        $this->queue->change($lead->getId(), 'gmail');
        $held = $this->state($lead, 5, 'waiting', 'platform_mixed_group');
        self::assertSame($members, $held['details']['members']);
        self::assertArrayNotHasKey('gmailApproved', $held['details']);
        self::assertSame(0, $this->gmailCalls);

        $independent = $this->finding('www.independent-bundle.example.org');
        $other = $this->finding('shop.independent-bundle.example.org');
        $independentRun = $this->queue->enqueue($independent, 2);
        $this->legacyRun($other, $independentRun);
        $app = new Application();
        $command = new \App\Command\DisclosureBundleMailboxesCommand($this->queue);
        $app->add($command);
        $test = new CommandTester($command);
        $filter = ['--host'=>['other-operator.example.org', 'shop.independent-bundle.example.org']];
        self::assertSame(0, $test->execute($filter + ['--dry-run'=>true]));
        self::assertStringContainsString('Plattform-Mischgruppen: 1', $test->getDisplay());
        self::assertStringContainsString('Lead ', $test->getDisplay());
        self::assertStringContainsString($independentRun['id'], $test->getDisplay());
        $test->setInputs(['j']);
        self::assertSame(0, $test->execute($filter), $test->getDisplay());
        self::assertSame($this->queue->current($independent->getId())['id'], $this->queue->current($other->getId())['id']);
    }

    public function testGmailBulkApprovalReportsThePlatformHoldAtTheCheckpoint(): void
    {
        $root = 'gmail-suspicion.org';
        $lead = $this->finding('borough-one.'.$root);
        $member = $this->finding('borough-two.'.$root);
        $run = $this->queue->enqueue($lead, 5);
        $this->queue->enqueue($member, 5);
        $this->db->update('disclosure_stage_run', ['stage'=>5,'state'=>'waiting','reason'=>'gmail_ready'], ['id'=>$run['id']]);
        $this->finding('borough-three.'.$root);
        $command = new CommandTester(new \App\Command\StageGmailCommand($this->queue,
            self::getContainer()->get(ContactWorkflowRules::class), new UiTranslator('en')));
        self::assertSame(0, $command->execute(['--host'=>[$lead->getDomain()->getHostname()], '--yes'=>true], ['interactive'=>false]));
        self::assertStringContainsString('1 held for platform confirmation.', $command->getDisplay());
        $held = $this->state($lead, 5, 'waiting', 'platform_suspected');
        self::assertArrayHasKey($member->getId(), $held['details']['members']);
        self::assertArrayNotHasKey('gmailApproved', $held['details']);
        self::assertSame(0, $this->gmailCalls);
    }

    public function testResearchUncertainRetryPreservesMeteredWebSpendAndExternalObjection(): void
    {
        $this->migrate('20261124100000');
        $model = AnthropicWebContactProvider::MODEL;
        $container = self::getContainer();
        $container->get(AiConnectionStore::class)->connect('anthropic', 'fixture-claude-key');
        $container->get(SettingsService::class)->save([OpenAiWebContactProvider::SETTING=>'anthropic:'.$model]);
        $this->securityOutcome = new ContactDiscoveryResult('invalid', '', warnings:['Die Antwort ist keine Textdatei.']);
        $finding = $this->finding('retry-web.example.de');
        $budget = $container->get(DisclosureBudget::class)->create(25000000);
        $pilot = $this->queue->enqueue($finding, 4, ['web_microusd'=>50000,'hunter_credits'=>0], $budget, 'pilot-web');
        $this->queue->change($finding->getId(), 'advance');
        $this->stepResearch();
        $payload = ['model'=>$model,'role'=>'assistant','stop_reason'=>'end_turn',
            'usage'=>['input_tokens'=>1000,'output_tokens'=>200,'server_tool_use'=>['web_fetch_requests'=>1]],
            'content'=>[['type'=>'web_fetch_tool_result','content'=>['type'=>'web_fetch_result','url'=>'https://retry-web.example.de/']],
                ['type'=>'text','text'=>'Unusable output.']]];
        $this->webContactHttp->setResponseFactory([new MockResponse(ReportRoundCatalog::json($payload))]);
        $this->research->once();
        $this->queue->once();
        $blocked = $this->state($finding, 1, 'blocked', 'research_uncertain');
        $rejectedHash = $this->seedHistoricalRejection($blocked);
        $blocked = $this->queue->current($finding->getId());
        foreach ($blocked['details']['research'] as $job) {
            $this->db->update('contact_research_job', ['created_at'=>'2026-01-01 00:00:00'], ['id'=>$job]);
        }
        self::assertSame('invalid', $blocked['details']['summary']['security_txt']['state']);
        $error = $blocked['details']['error'];
        $ref = WorkerFailure::reference($error);
        self::assertNotNull($ref);
        self::assertSame($error, $this->db->fetchOne("SELECT error FROM contact_research_job WHERE provider='ai_web'"));
        self::assertStringContainsString('Internal error (Ref '.$ref.')', $this->workflowRequest(new Session(new MockArraySessionStorage()),
            '/ai/workflow?stage=research&state=blocked')->getContent());
        self::assertSame(200, (int)$this->db->fetchOne('SELECT charged FROM disclosure_spend WHERE budget_id=?', [$budget]));
        $lookup = $this->db->fetchOne("SELECT id FROM ai_web_domain_lookup WHERE state='unknown'");

        $command = new \App\Command\DisclosureRetryCommand($this->queue, new UiTranslator('en'));
        (new \Symfony\Component\Console\Application())->add($command);
        $tester = new \Symfony\Component\Console\Tester\CommandTester($command);
        $args = ['--reason'=>'research_uncertain', '--web-microusd'=>'60000'];
        self::assertSame(0, $tester->execute($args + ['--dry-run'=>true], ['interactive'=>false]));
        self::assertStringContainsString('retry-web.example.de · Budget '.$budget, $tester->getDisplay());
        self::assertSame(0, $tester->execute($args, ['interactive'=>false]));
        self::assertSame(0, $tester->execute($args));
        self::assertSame($blocked, $this->queue->current($finding->getId()));
        self::assertSame('unknown', $this->db->fetchOne('SELECT state FROM ai_web_domain_lookup WHERE id=?', [$lookup]));
        self::assertSame(0, $tester->execute($args + ['--yes'=>true]));
        self::assertStringContainsString('Requeued 1 runs.', $tester->getDisplay());
        self::assertSame(1, $this->webContactHttp->getRequestsCount());
        $running = $this->state($finding, 1, 'running');
        self::assertSame($rejectedHash, $running['details']['externalFix']['contentSha256']);
        self::assertSame([$pilot['id'],4,$budget], [$running['id'],$running['target'],$running['details']['budgetId']]);
        self::assertSame('failed', $this->db->fetchOne('SELECT state FROM ai_web_domain_lookup WHERE id=?', [$lookup]));
        self::assertSame(1, (int)$this->db->fetchOne('SELECT reserved_credits FROM ai_web_domain_lookup WHERE id=?', [$lookup]));
        self::assertSame(0, $tester->execute($args));
        self::assertStringContainsString('No runs qualify', $tester->getDisplay());
        self::assertSame(1, $this->webContactHttp->getRequestsCount());

        $payload['content'][1]['text'] = '{"pages":[]}';
        $this->webContactHttp->setResponseFactory([new MockResponse(ReportRoundCatalog::json($payload))]);
        $this->stepResearch();
        $this->research->once();
        $this->queue->once();
        $this->state($finding, 2, 'running');
        self::assertSame(2, $this->researchCalls);
        self::assertSame(['failed','completed'], $this->db->fetchFirstColumn('SELECT state FROM ai_web_domain_lookup ORDER BY rowid'));
        self::assertSame(400, (int)$this->db->fetchOne('SELECT SUM(charged) FROM disclosure_spend WHERE budget_id=?', [$budget]));
    }

    public function testResearchUncertainRetryRestartsAnUnbudgetedLegacyRunAfterTheDomainLookupTimesOut(): void
    {
        $this->migrate('20261124100000');
        $host = 'interrupted-domain.example.org';
        $finding = $this->finding($host);
        $run = $this->queue->enqueue($finding, 2, ['web_microusd'=>50000, 'hunter_credits'=>0]);
        $this->queue->once();
        $run = $this->state($finding, 1, 'running');
        $security = $run['details']['research']['security_txt'];
        $this->db->update('contact_research_job', ['created_at'=>'2026-01-01 00:00:00'], ['id'=>$security]);
        $web = (string)Uuid::v7();
        $this->db->insert('contact_research_job', ['id'=>$web, 'finding_id'=>$finding->getId(), 'hostname'=>$host,
            'case_binding'=>str_repeat('a', 64), 'provider'=>'ai_web', 'state'=>'failed', 'consent'=>1,
            'created_at'=>'2026-01-01 00:00:00', 'error'=>ContactResearchError::BLOCKED]);
        $details = $run['details'];
        $details['budgetId'] = null;
        $details['research']['ai_web'] = $web;
        $details['researchRetried']['ai_web'] = (string)Uuid::v7();
        $details['researchRetryAt']['ai_web'] = time() - 1;
        $details['summary']['ai_web'] = ['state'=>'failed'];
        $details['error'] = ContactResearchError::BLOCKED;
        $this->db->update('disclosure_stage_run', ['state'=>'blocked', 'reason'=>'research_uncertain',
            'details'=>ReportRoundCatalog::json($details)], ['id'=>$run['id']]);
        $lookup = (string)Uuid::v7();
        $this->db->insert('ai_web_domain_lookup', ['id'=>$lookup, 'domain'=>$host, 'state'=>'pending', 'reserved_credits'=>1,
            'result'=>'{"status":"pending"}', 'fetched_at'=>'2026-01-01 00:00:00']);
        $this->db->insert('contact_discovery', ['id'=>$details['researchRetried']['ai_web'], 'finding_id'=>$finding->getId(),
            'provider'=>'ai_web', 'result'=>ReportRoundCatalog::json(['status'=>'pending', 'metadata'=>['lookup_id'=>$lookup]]),
            'fetched_at'=>'2026-01-01 00:00:00']);
        $this->db->insert('disclosure_spend', ['id'=>$lookup, 'provider'=>'openai', 'reserved'=>50000]);
        $command = new CommandTester(new DisclosureRetryCommand($this->queue, new UiTranslator('en')));
        $options = ['--reason'=>'research_uncertain', '--host'=>[$host], '--web-microusd'=>'60000'];
        foreach ([$options, $options + ['--yes'=>true, '--dry-run'=>true]] as $input) {
            self::assertSame(0, $command->execute($input, ['interactive'=>false]));
            self::assertStringContainsString($host, $command->getDisplay());
            self::assertSame($details, $this->state($finding, 1, 'blocked', 'research_uncertain')['details']);
            self::assertSame('pending', $this->db->fetchOne('SELECT state FROM ai_web_domain_lookup WHERE id=?', [$lookup]));
        }
        self::assertSame(0, $command->execute($options + ['--yes'=>true], ['interactive'=>false]));
        self::assertStringContainsString('Requeued 1 runs.', $command->getDisplay());
        $running = $this->state($finding, 1, 'running');
        self::assertSame([$run['id'], 2, null, 60000], [$running['id'], $running['target'], $running['details']['budgetId'], $running['details']['web']]);
        self::assertSame([], array_intersect(['research','researchRetried','researchRetryAt','summary','error'], array_keys($running['details'])));
        $audit = end($running['history']);
        self::assertSame('research_uncertain', $audit['retryReason']);
        self::assertSame($details['research'], $audit['research']);
        self::assertSame([$security], $audit['abandonedJobs']);
        self::assertSame(['ai_web'=>[$lookup=>'pending']], $audit['lookups']);
        self::assertSame('failed', $this->db->fetchOne('SELECT state FROM contact_research_job WHERE id=?', [$security]));
        self::assertSame(['state'=>'failed', 'reserved_credits'=>1], $this->db->fetchAssociative(
            'SELECT state,reserved_credits FROM ai_web_domain_lookup WHERE id=?', [$lookup]));
        self::assertSame([50000, null], $this->db->fetchNumeric('SELECT reserved,charged FROM disclosure_spend WHERE id=?', [$lookup]));
        $costs = (new WorkflowCostLedger($this->db))->forRuns([$run['id']]);
        self::assertSame([null], array_column($costs, 'charged'));
        self::assertSame([50000], array_column($costs, 'reserved'));
        self::assertSame(0, $this->webContactHttp->getRequestsCount());
        self::assertSame(0, $this->gmailCalls);

        $this->queue->once();
        $fresh = $this->state($finding, 1, 'running')['details']['research']['security_txt'];
        self::assertNotSame($security, $fresh);
        self::assertSame('queued', $this->db->fetchOne('SELECT state FROM contact_research_job WHERE id=?', [$fresh]));
    }

    #[TestWith(['rejected', 0, false, 50000])]
    #[TestWith(['completed', 50000, false, 25000000])]
    #[TestWith(['rejected', 0, true, 25000000])]
    public function testResearchUncertainRetryKeepsWebBookingsWithinTheCaseBudget(
        string $lookupState, int $charge, bool $competingReservation, int $queueBudget,
    ): void
    {
        $this->migrate('20261124100000');
        $container = self::getContainer();
        $model = AnthropicWebContactProvider::MODEL;
        $container->get(AiConnectionStore::class)->connect('anthropic', 'fixture-claude-key');
        $container->get(SettingsService::class)->save([OpenAiWebContactProvider::SETTING=>'anthropic:'.$model]);
        $budgets = $container->get(DisclosureBudget::class);
        $budget = $budgets->create(25000000);
        $host = 'retry-case-budget.example.org';
        $finding = $this->finding($host);
        $run = $this->queue->enqueue($finding, 2, ['web_microusd'=>60000,'hunter_credits'=>0], $budget);
        $this->stepResearch();
        $jobs = $this->state($finding, 1, 'running')['details']['research'];
        $lookup = (string)Uuid::v7();
        $old = '2026-01-01 00:00:00';
        $this->db->insert('ai_web_domain_lookup', ['id'=>$lookup, 'domain'=>$host, 'state'=>$lookupState, 'reserved_credits'=>1,
            'result'=>ReportRoundCatalog::json(['status'=>$lookupState === 'completed' ? 'not_found' : 'pending']), 'fetched_at'=>$old]);
        $this->db->insert('contact_discovery', ['id'=>$jobs['ai_web'], 'finding_id'=>$finding->getId(), 'provider'=>'ai_web',
            'result'=>ReportRoundCatalog::json(['status'=>'pending','metadata'=>['lookup_id'=>$lookup]]), 'fetched_at'=>$old]);
        self::assertNull($budgets->reserve($lookup, $budget, 'anthropic', 50000));
        self::assertSame(50000, $budgets->caseWebSpent($finding->getId()));
        foreach ($jobs as $job) $this->db->update('contact_research_job', ['created_at'=>$old], ['id'=>$job]);
        $this->db->update('contact_research_job', ['state'=>'failed', 'error'=>ContactResearchError::BLOCKED], ['id'=>$jobs['ai_web']]);
        $this->queue->once();
        $this->state($finding, 1, 'blocked', 'research_uncertain');
        $budgets->reset($budget, $queueBudget);

        $preview = $this->queue->pilotRetryPreview('research_uncertain', $host);
        self::assertSame([$run['id']], array_keys($preview));
        self::assertNull($this->db->fetchOne('SELECT charged FROM disclosure_spend WHERE id=?', [$lookup]));
        self::assertSame(1, $this->queue->retryPilot('research_uncertain', $preview, $host));
        self::assertSame($charge, $this->db->fetchOne('SELECT charged FROM disclosure_spend WHERE id=?', [$lookup]));
        $this->stepResearch();
        if ($charge === 50000) {
            $this->state($finding, 1, 'blocked', 'budget_pending');
        } else {
            $this->state($finding, 1, 'running');
            if ($competingReservation) {
                // Another booking appears for the same case between enqueue and dispatch.
                $other = (string)Uuid::v7();
                self::assertNull($budgets->reserve($other, $budget, 'anthropic', 50000));
                $this->db->insert('contact_discovery', ['id'=>(string)Uuid::v7(), 'finding_id'=>$finding->getId(), 'provider'=>'ai_web',
                    'result'=>ReportRoundCatalog::json(['status'=>'pending','metadata'=>['lookup_id'=>$other]]), 'fetched_at'=>$old]);
            } else {
                $this->webContactHttp->setResponseFactory(function () use ($model, $host, $budgets, $finding): MockResponse {
                    self::assertSame(50000, $budgets->caseWebSpent($finding->getId()));
                    return new MockResponse(ReportRoundCatalog::json(['model'=>$model, 'stop_reason'=>'end_turn',
                        'usage'=>['input_tokens'=>1000,'output_tokens'=>200],
                        'content'=>[['type'=>'web_fetch_tool_result','content'=>['type'=>'web_fetch_result','url'=>'https://'.$host.'/']],
                            ['type'=>'text','text'=>'{"pages":[]}']]]));
                });
            }
            $this->research->once();
            if ($competingReservation) $this->state($finding, 1, 'blocked', 'budget_pending');
        }
        self::assertSame($charge === 0 && !$competingReservation ? 1 : 0, $this->webContactHttp->getRequestsCount());
        self::assertLessThanOrEqual(60000, $budgets->caseWebSpent($finding->getId()));
    }

    #[TestWith([60000])]
    #[TestWith([100000])]
    public function testResearchUncertainRetryRetainsTheUnmeteredTimeoutReservation(int $webBudget): void
    {
        $this->migrate('20261124100000');
        $container = self::getContainer();
        $model = AnthropicWebContactProvider::MODEL;
        $container->get(AiConnectionStore::class)->connect('anthropic', 'fixture-claude-key');
        $container->get(SettingsService::class)->save([OpenAiWebContactProvider::SETTING=>'anthropic:'.$model]);
        $budgets = $container->get(DisclosureBudget::class);
        $host = 'retry-timeout.example.org';
        $finding = $this->finding($host);
        $budget = $budgets->create(25000000);
        $this->queue->enqueue($finding, 2, ['web_microusd'=>$webBudget, 'hunter_credits'=>0], $budget);
        $this->stepResearch();
        $this->webContactHttp->setResponseFactory([new MockResponse((static function (): iterable { yield ''; })())]);
        $this->research->once();
        $this->queue->once();
        $run = $this->state($finding, 1, 'blocked', 'research_uncertain');
        self::assertSame(1, $this->webContactHttp->getRequestsCount());
        self::assertSame(ContactResearchError::TIMEOUT, $run['details']['error']);
        $lookup = $this->db->fetchOne("SELECT id FROM ai_web_domain_lookup WHERE state='unknown'");
        self::assertIsString($lookup);
        self::assertSame([50000, null], $this->db->fetchNumeric('SELECT reserved,charged FROM disclosure_spend WHERE id=?', [$lookup]));
        foreach ($run['details']['research'] as $job) {
            $this->db->update('contact_research_job', ['created_at'=>'2026-01-01 00:00:00'], ['id'=>$job]);
        }

        $preview = $this->queue->pilotRetryPreview('research_uncertain', $host);
        self::assertSame(1, $this->queue->retryPilot('research_uncertain', $preview, $host));
        self::assertSame(50000, $budgets->caseWebSpent($finding->getId()));
        $this->stepResearch();

        if ($webBudget === 60000) {
            $this->state($finding, 1, 'blocked', 'budget_pending');
            self::assertNull($this->research->once());
            self::assertSame(1, $this->webContactHttp->getRequestsCount());
            self::assertSame(50000, $budgets->caseWebSpent($finding->getId()));
        } else {
            $this->webContactHttp->setResponseFactory(function () use ($budgets, $finding): MockResponse {
                self::assertSame(100000, $budgets->caseWebSpent($finding->getId()));
                return new MockResponse('{}', ['http_code'=>429]);
            });
            $this->research->once();
            self::assertSame(2, $this->webContactHttp->getRequestsCount());
        }
        self::assertSame([50000, null], $this->db->fetchNumeric('SELECT reserved,charged FROM disclosure_spend WHERE id=?', [$lookup]));
    }

    #[TestWith(['claim'])]
    #[TestWith(['recent-job'])]
    #[TestWith(['recent-lookup'])]
    #[TestWith(['sibling-lookup'])]
    #[TestWith(['same-host-security'])]
    #[TestWith(['sibling-security'])]
    #[TestWith(['queued-sibling-security'])]
    public function testResearchUncertainRetryReportsInFlightProviderWork(string $active): void
    {
        $this->migrate('20261124100000');
        $host = 'research-in-flight.example.co.uk';
        $finding = $this->finding($host);
        $run = $this->queue->enqueue($finding, 2, ['web_microusd'=>50000, 'hunter_credits'=>0]);
        $this->db->update('disclosure_stage_run', ['state'=>'blocked', 'reason'=>'research_uncertain'], ['id'=>$run['id']]);
        $before = $this->state($finding, 1, 'blocked', 'research_uncertain');
        $job = (string)Uuid::v7();
        if (str_ends_with($active, '-lookup')) {
            $lookupHost = $active === 'sibling-lookup' ? 'shop.example.co.uk' : $host;
            $this->db->insert('ai_web_domain_lookup', ['id'=>$job, 'domain'=>$lookupHost, 'state'=>'pending', 'reserved_credits'=>1,
                'result'=>'{"status":"pending"}', 'fetched_at'=>(new \DateTimeImmutable())->format('Y-m-d H:i:s')]);
        } elseif (str_ends_with($active, '-security')) {
            $peerHost = $active === 'same-host-security' ? $host : 'shop.example.co.uk';
            $peer = $this->finding($peerHost, path:'/another');
            $queued = $active === 'queued-sibling-security';
            $this->db->insert('contact_research_job', ['id'=>$job, 'finding_id'=>$peer->getId(), 'hostname'=>$peerHost,
                'case_binding'=>str_repeat('a', 64), 'provider'=>'security_txt', 'state'=>$queued ? 'queued' : 'running', 'consent'=>0,
                'created_at'=>'2026-01-01 00:00:00', 'lease_until'=>$queued ? null : time() + 60]);
        } else {
            $claimed = $active === 'claim';
            $this->db->insert('contact_research_job', ['id'=>$job, 'finding_id'=>$finding->getId(), 'hostname'=>$host,
                'case_binding'=>str_repeat('a', 64), 'provider'=>'ai_web', 'state'=>$claimed ? 'running' : 'queued', 'consent'=>1,
                'created_at'=>$claimed ? '2026-01-01 00:00:00' : (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
                'claim_token'=>$claimed ? (string)Uuid::v7() : null, 'lease_until'=>$claimed ? time() - 2 : null]);
        }

        $command = new CommandTester(new DisclosureRetryCommand($this->queue, new UiTranslator('en')));
        $options = ['--reason'=>'research_uncertain', '--host'=>[$host]];
        foreach ([$options, $options + ['--yes'=>true]] as $input) {
            self::assertSame(0, $command->execute($input, ['interactive'=>false]));
            self::assertStringContainsString($host.' · research_in_flight', $command->getDisplay());
            self::assertSame($before, $this->queue->current($finding->getId()));
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testResearchUncertainRetryRunsSecurityTxtWhilePeerWebResearchIsBudgetPaused(bool $oldJob): void
    {
        $this->migrate('20261124100000');
        $container = self::getContainer();
        $container->get(AiConnectionStore::class)->connect('anthropic', 'fixture-claude-key');
        $container->get(SettingsService::class)->save([
            OpenAiWebContactProvider::SETTING=>'anthropic:'.AnthropicWebContactProvider::MODEL,
        ]);
        $budgets = $container->get(DisclosureBudget::class);
        $budget = $budgets->create(25000000);
        $peer = $this->finding('shop.budget-pause.example.org');
        $this->queue->enqueue($peer, 2, ['web_microusd'=>50000, 'hunter_credits'=>0], $budget);
        $this->stepResearch();
        $web = $this->state($peer, 1, 'running')['details']['research']['ai_web'];
        $budgets->reset($budget, 10000);
        self::assertNull($this->research->once());
        $paused = $this->state($peer, 1, 'blocked', 'budget_reached');
        self::assertSame('queued', $this->db->fetchOne('SELECT state FROM contact_research_job WHERE id=?', [$web]));
        if ($oldJob) {
            $this->db->update('contact_research_job', ['created_at'=>'2026-01-01 00:00:00'], ['id'=>$web]);
        }

        $host = 'www.budget-pause.example.org';
        $finding = $this->finding($host);
        // Seed an independent run so intake does not bundle it with the paused case.
        $run = $this->legacyRun($finding, [
            'target'=>2, 'details'=>['budgetId'=>$budgets->create(25000000), 'web'=>0] + $paused['details'],
        ], 'blocked', 'research_uncertain');
        $preview = $this->queue->pilotRetryPreview('research_uncertain', $host);
        self::assertSame([$run], array_keys($preview));
        self::assertSame(1, $this->queue->retryPilot('research_uncertain', $preview, $host));
        self::assertSame($run, $this->queue->once()['job'] ?? null);
        $security = $this->state($finding, 1, 'running')['details']['research']['security_txt'];
        self::assertSame(['job'=>$security, 'state'=>'completed'], $this->research->once());
        self::assertSame($finding->getId(), $this->db->fetchOne('SELECT finding_id FROM contact_discovery WHERE id=?', [$security]));
        self::assertSame($paused, $this->queue->current($peer->getId()));
        self::assertSame('queued', $this->db->fetchOne('SELECT state FROM contact_research_job WHERE id=?', [$web]));
        self::assertSame(2, $this->researchCalls);
        self::assertSame(0, $this->webContactHttp->getRequestsCount());
    }

    public function testResearchUncertainRetryIgnoresAnExpiredPeerClaimCreatedRecently(): void
    {
        $host = 'expired-claim.example.org';
        $peer = $this->finding($host, path:'/peer');
        $peerJob = $this->research->enqueue($peer, 'security_txt', []);
        $this->db->update('contact_research_job', ['state'=>'running', 'claim_token'=>(string)Uuid::v7(),
            'lease_until'=>time() - ContactResearchClaim::RESULT_GRACE_SECONDS - 1], ['id'=>$peerJob]);

        $finding = $this->finding($host);
        $run = $this->queue->enqueue($finding, 2, ['web_microusd'=>0, 'hunter_credits'=>0]);
        $this->db->update('disclosure_stage_run', ['state'=>'blocked', 'reason'=>'research_uncertain'], ['id'=>$run['id']]);
        $preview = $this->queue->pilotRetryPreview('research_uncertain', $host);
        self::assertSame([$run['id']], array_keys($preview));
        self::assertSame(1, $this->queue->retryPilot('research_uncertain', $preview, $host));
        self::assertSame($run['id'], $this->queue->once()['job'] ?? null);
        $security = $this->state($finding, 1, 'running')['details']['research']['security_txt'];
        self::assertSame('running', $this->db->fetchOne('SELECT state FROM contact_research_job WHERE id=?', [$peerJob]));
        self::assertSame(['job'=>$peerJob, 'state'=>'failed'], $this->research->once());
        self::assertSame(['job'=>$security, 'state'=>'completed'], $this->research->once());
        self::assertSame(1, $this->researchCalls);
    }

    #[TestWith([false, 'www.retry.example.co.uk'])]
    #[TestWith([false, 'shop.example.co.uk'])]
    #[TestWith([true, 'www.retry.example.co.uk'])]
    #[TestWith([true, 'shop.example.co.uk'])]
    public function testResearchUncertainRetrySerializesWithPeerResearch(bool $retryFirst, string $peerHost): void
    {
        $host = 'www.retry.example.co.uk';
        $finding = $this->finding($host);
        $run = $this->queue->enqueue($finding, 2, ['web_microusd'=>0, 'hunter_credits'=>0]);
        $this->db->update('disclosure_stage_run', ['state'=>'blocked', 'reason'=>'research_uncertain'], ['id'=>$run['id']]);
        $preview = $this->queue->pilotRetryPreview('research_uncertain', $host);
        self::assertSame(1, $this->queue->retryPilot('research_uncertain', $preview, $host));

        $peer = $this->finding($peerHost, path:'/peer');
        if ($retryFirst) {
            self::assertNotNull($this->queue->once());
            $job = $this->state($finding, 1, 'running')['details']['research']['security_txt'];
        }
        $peerJob = $this->research->enqueue($peer, 'security_txt', []);
        $otherDb = DriverManager::getConnection(['driver'=>'pdo_sqlite', 'path'=>APP_TEST_ROOT.'/database.sqlite']);
        $otherWorker = new ContactResearchQueue($otherDb, self::getContainer()->get(FindingRepository::class), $this->discovery);
        try {
            if ($retryFirst) {
                $this->duringSecurityResearch = static function () use ($otherWorker, $otherDb, $peerJob): void {
                    self::assertNull($otherWorker->once('second-worker'));
                    self::assertSame('queued', $otherDb->fetchOne('SELECT state FROM contact_research_job WHERE id=?', [$peerJob]));
                };
                self::assertSame(['job'=>$job, 'state'=>'completed'], $this->research->once('first-worker'));
                self::assertSame(['job'=>$peerJob, 'state'=>'completed'], $otherWorker->once('second-worker'));
            } else {
                self::assertNull($this->queue->once());
                self::assertSame([$peerJob], $this->db->fetchFirstColumn('SELECT id FROM contact_research_job'));

                $this->duringSecurityResearch = function () use ($otherWorker): void {
                    self::assertNull($this->queue->once());
                    self::assertNull($otherWorker->once('second-worker'));
                };
                self::assertSame(['job'=>$peerJob, 'state'=>'completed'], $this->research->once('first-worker'));
                self::assertNotNull($this->queue->once());
                $job = $this->state($finding, 1, 'running')['details']['research']['security_txt'];
                self::assertSame(['job'=>$job, 'state'=>'completed'], $otherWorker->once('second-worker'));
            }
        } finally {
            $otherDb->close();
        }
        self::assertNotSame($peerJob, $job);
        self::assertSame($peer->getId(), $this->db->fetchOne('SELECT finding_id FROM contact_discovery WHERE id=?', [$peerJob]));
        self::assertSame($finding->getId(), $this->db->fetchOne('SELECT finding_id FROM contact_discovery WHERE id=?', [$job]));
        self::assertSame(2, $this->researchCalls);
    }

    #[TestWith(['revision'])]
    #[TestWith(['budget'])]
    #[TestWith(['claim'])]
    public function testResearchUncertainRetryRevalidatesThePreviewBeforeWriting(string $changed): void
    {
        $host = 'research-preview.example.org';
        $finding = $this->finding($host);
        $budgets = self::getContainer()->get(DisclosureBudget::class);
        $budget = $budgets->create(100000);
        $run = $this->queue->enqueue($finding, 2, ['web_microusd'=>50000, 'hunter_credits'=>0], $budget);
        $this->db->update('disclosure_stage_run', ['state'=>'blocked', 'reason'=>'research_uncertain'], ['id'=>$run['id']]);
        $preview = $this->queue->pilotRetryPreview('research_uncertain', $host);
        self::assertSame([$run['id']], array_keys($preview));
        if ($changed === 'revision') {
            $this->db->update('disclosure_stage_run', ['target'=>3], ['id'=>$run['id']]);
        } elseif ($changed === 'budget') {
            $budgets->reset($budget, 0);
        } else {
            $other = $this->finding('shop.example.org');
            $this->db->insert('contact_research_job', ['id'=>(string)Uuid::v7(), 'finding_id'=>$other->getId(), 'hostname'=>'shop.example.org',
                'case_binding'=>str_repeat('a', 64), 'provider'=>'security_txt', 'state'=>'running', 'consent'=>0,
                'created_at'=>'2026-01-01 00:00:00', 'claim_token'=>(string)Uuid::v7(), 'lease_until'=>time() + 60]);
        }
        $before = $this->state($finding, 1, 'blocked', 'research_uncertain');
        try {
            $this->queue->retryPilot('research_uncertain', $preview, $host, webBudget: 75000);
            self::fail('The prior preview must not apply after a change.');
        } catch (\DomainException $error) {
            self::assertSame('pilot_retry_changed', $error->getMessage());
        }
        self::assertSame($before, $this->queue->current($finding->getId()));
    }

    public function testFunctionEvidenceIsFrozenForNewRoundsAndPreservesExistingStageAndRoundBases(): void
    {
        $finding = $this->finding('function-evidence.example.de', path: '/aanbod?p=fixture');
        $container = self::getContainer();
        $html = '<h2>Botenaanbod</h2><a href="?p=2">Volgende</a><a href="?p=2">2</a>';
        $observation = $container->get(CribrumObservationStore::class)->store($finding, [
            'schema'=>1, 'httpStatus'=>200, 'finalUrl'=>$finding->getPocUrl(), 'contentType'=>'text/html',
            'redirectChain'=>[], 'headers'=>[], 'rawHtml'=>$html, 'rawHtmlBytes'=>strlen($html), 'rawHtmlTruncated'=>false,
            'domText'=>null, 'domTextBytes'=>null, 'domTextTruncated'=>false,
        ], requestContextSha256: WorkerProofResolver::requestContextSha256($finding));
        $container->get(ReportProjectionService::class)->refresh($finding);
        $run = $this->queue->enqueue($finding, 2);
        $rounds = $container->get(ReportRoundService::class);
        $worker = $container->get(ReportRoundWorker::class);
        $catalog = hash('sha256', ReportRoundCatalog::json($container->get(ReportRoundCatalog::class)->read()));
        $source = $rounds->basis($finding, 'en');
        $start = fn (?string $reviewer = null) => $rounds->start($finding, (string) Uuid::v7(), 'en', $source['hash'],
            ['dry-run'], $reviewer, false, false, $catalog);
        self::assertSame(['p'], $source['basis']['finding_analysis']['parameter']);
        $old = $start();
        $legacyContext = $rounds->manualContext($finding, $old, 'en', null);
        self::assertTrue($this->queue->basisCurrent($finding, $this->queue->basis($finding), $run['basis']));

        $this->migrate('20261127110000');
        self::assertTrue($this->queue->basisCurrent($finding, $this->queue->basis($finding), $run['basis']));
        self::assertSame($old, $start());
        self::assertSame($legacyContext['input'], $rounds->manualContext($finding, $old, 'en', null)['input']);
        $legacyWriter = $worker->claim();
        self::assertArrayNotHasKey('function_evidence', $legacyWriter['input']);
        $worker->finish($legacyWriter, ['state'=>'done']);
        $rounds->act($finding, $old, 'stop', 'dry-run', null, null, [], false, $catalog);

        $new = $start('dry-run');
        $stored = $this->db->fetchAssociative('SELECT * FROM ai_text_round WHERE id=?', [$new]);
        self::assertNotSame($old, $new);
        self::assertTrue($rounds->current($finding, $stored));
        self::assertSame($source['hash'], $stored['basis_hash']);
        self::assertSame($source['basis'], json_decode($stored['basis'], true, flags: JSON_THROW_ON_ERROR));
        self::assertSame($source, $rounds->basis($finding, 'en'));
        self::assertTrue($this->queue->basisCurrent($finding, $this->queue->basis($finding), $run['basis']));

        $writer = $worker->claim();
        $evidence = ['p'=>['kind'=>'pagination', 'pagination'=>true, 'links'=>[['text'=>'2','count'=>1], ['text'=>'Volgende','count'=>1]], 'heading'=>'Botenaanbod']];
        self::assertSame($evidence, $writer['input']['function_evidence']);
        self::assertStringContainsString('paging through a list', $writer['config']['instruction']);
        self::assertSame($writer['input'], $rounds->manualContext($finding, $new, 'en', null)['input']);
        $result = $container->get(ReportRoundAdapter::class)->execute($writer['config']['profile'], 'writer', $writer['config']['instruction'], $writer['input']);
        self::assertSame('done', $worker->finish($writer, $result)['state']);
        self::assertSame($evidence, $rounds->manualContext($finding, $new, 'en', $writer['id'])['input']['function_evidence']);
        $review = $worker->claim();
        self::assertSame($evidence, $review['input']['function_evidence']);
        self::assertStringContainsString('A search limited to listings', $review['config']['instruction']);
        $worker->finish($review, ['state'=>'done']);
        $rounds->act($finding, $new, 'stop', 'dry-run', null, null, [], false, $catalog);

        $manual = $rounds->manualContext($finding, null, 'en', null);
        self::assertSame($evidence, $manual['input']['function_evidence']);
        $choice = ['instruction'=>ReportRoundAdapter::instruction('writer'), 'program'=>'fixture', 'model'=>'fixture',
            'generation'=>'test-generation', 'roleModel'=>'fixture'];
        $handoff = ReportRoundService::manualPrompt($manual['input'], $choice);
        $manualId = $rounds->importManual($finding, $manual['id'], 'en', $source['hash'], null, $choice, $handoff['fingerprint'], $result['result']);
        $this->db->update('http_observation', ['artifact_sha256'=>str_repeat('0', 64)], ['id'=>$observation->getId()]);
        self::assertSame($evidence, $rounds->manualContext($finding, $manualId, 'en', null)['input']['function_evidence']);
        $rounds->act($finding, $manualId, 'stop', 'dry-run', null, null, [], false, $catalog);
        $preview = $rounds->manualContext($finding, null, 'en', null);
        self::assertArrayNotHasKey('function_evidence', $preview['input']);
    }

    public function testErrorLeadProposalPreservesRunningStageAndAcceptanceAllowsRedraft(): void
    {
        $this->migrate('20261127050000');
        $this->migrate('20261127090000');
        $finding = $this->finding('error-lead.example.de');
        $container = self::getContainer();
        $text = 'Debug mode enabled';
        $observation = $container->get(CribrumObservationStore::class)->store($finding, [
            'schema'=>1, 'httpStatus'=>500, 'finalUrl'=>$finding->getPocUrl(), 'contentType'=>'text/plain',
            'redirectChain'=>[], 'headers'=>[], 'rawHtml'=>$text, 'rawHtmlBytes'=>strlen($text), 'rawHtmlTruncated'=>false,
            'domText'=>null, 'domTextBytes'=>null, 'domTextTruncated'=>false,
        ], requestContextSha256:WorkerProofResolver::requestContextSha256($finding));
        $container->get(CribrumClaimService::class)->attachClassification($observation, ['schema'=>1,'suggestions'=>[['claim'=>'stack_trace']]]);
        $run = $this->queue->enqueue($finding, 2);
        $this->db->insert('error_lead_proposal', ['observation_id'=>$observation->getId(),
            'artifact_sha256'=>$observation->getArtifactSha256(), 'category'=>'debug_mode', 'confidence'=>0.8,
            'rationale'=>'debug_enabled', 'evidence_span'=>ReportRoundCatalog::json([
                'field'=>'html','startByte'=>0,'endByte'=>strlen($text),'quote'=>$text])]);
        $id = (string)$this->db->lastInsertId();
        self::assertTrue($this->queue->basisCurrent($finding, $this->queue->basis($finding), $run['basis']));
        self::assertSame($run['id'], $this->queue->enqueue($finding, 2)['id']);
        $container->get(\App\Service\ErrorLeadReview::class)->decide($finding, $id, '0', true);
        $basis = $this->queue->basis($finding);
        self::assertContains('information_disclosure', $basis['components']);
        self::assertFalse($this->queue->basisCurrent($finding, $basis, $run['basis']));
        $redraft = $this->queue->enqueue($finding, 2);
        self::assertNotSame($run['id'], $redraft['id']);
        self::assertSame($basis['hash'], $redraft['basis']);
    }

    public function testLaterManualConfirmationKeepsThePilotRunAndStaleRetryRebasesItOnce(): void
    {
        $container = self::getContainer();
        $finding = $this->finding('rebase.example.nl', manual:false);
        $budget = $container->get(DisclosureBudget::class)->create(25000000);
        $pilot = $this->queue->enqueue($finding, 4, ['web_microusd'=>0,'hunter_credits'=>0], $budget, 'pilot-rebase');
        $this->queue->change($finding->getId(), 'advance');
        $before = $this->state($finding, 1, 'running');

        // The operator confirms the machine-confirmed case later: status, assessment and decision counters change.
        $container->get(FindingService::class)->assess($finding, 'confirmed');
        self::assertSame('eligible', $container->get(ReportProjectionService::class)->refresh($finding)['gate']);
        $basis = $this->queue->basis($finding);
        self::assertNotSame($before['basis'], $basis['hash']);
        self::assertTrue($this->queue->basisCurrent($finding, $basis, $before['basis']));
        self::assertFalse($this->queue->basisCurrent($finding, $basis, str_repeat('0', 64)));
        self::assertSame($pilot['id'], $this->queue->current($finding->getId())['id']);
        $this->stepResearch();
        $row = $this->queue->current($finding->getId());
        self::assertSame($pilot['id'], $row['id']);
        self::assertNotContains('stale', array_column($row['history'], 'reason'));
        self::assertSame([$basis['hash'], $basis['snapshot']], [$row['basis'], $row['details']['snapshot']]);

        // A run blocked as stale before this fix is re-based explicitly, within its budget and target.
        $this->db->update('disclosure_stage_run', ['basis'=>$before['basis'],'state'=>'blocked','reason'=>'stale'], ['id'=>$pilot['id']]);
        $blocked = $this->queue->current($finding->getId());
        $command = new \App\Command\DisclosureRetryCommand($this->queue, new UiTranslator('en'));
        (new \Symfony\Component\Console\Application())->add($command);
        $tester = new \Symfony\Component\Console\Tester\CommandTester($command);
        $args = ['--reason'=>'stale'];
        self::assertSame(0, $tester->execute($args + ['--dry-run'=>true], ['interactive'=>false]));
        self::assertStringContainsString('rebase.example.nl · Budget '.$budget, $tester->getDisplay());
        self::assertSame(2, $tester->execute($args, ['interactive'=>false]));
        $tester->setInputs(['']);
        self::assertSame(0, $tester->execute($args));
        self::assertSame($blocked, $this->queue->current($finding->getId()));
        $tester->setInputs(['y']);
        self::assertSame(0, $tester->execute($args));
        self::assertStringContainsString('Requeued 1 runs.', $tester->getDisplay());
        $running = $this->queue->current($finding->getId());
        self::assertSame([$pilot['id'], $blocked['stage'], 'running', null, 4, $budget, $basis['hash']],
            [$running['id'], $running['stage'], $running['state'], $running['reason'], $running['target'],
                $running['details']['budgetId'], $running['basis']]);
        self::assertSame(['from'=>$before['basis'], 'basis'=>$basis['hash']],
            array_intersect_key($running['details']['pilotRetries']['stale'], ['from'=>1, 'basis'=>1]));
        self::assertSame(0, $tester->execute($args));
        self::assertStringContainsString('No runs qualify', $tester->getDisplay());

        // A draft written for the old basis is retired and written again.
        $drafted = $running['details'] + ['round'=>'old-round', 'writer'=>'old-writer', 'review'=>'old-review'];
        $this->db->update('disclosure_stage_run', ['basis'=>$before['basis'], 'state'=>'blocked', 'reason'=>'stale', 'stage'=>4,
            'details'=>ReportRoundCatalog::json($drafted)], ['id'=>$pilot['id']]);
        $preview = $this->queue->pilotRetryPreview('stale');
        self::assertSame([$pilot['id']], array_keys($preview));
        self::assertSame(1, $this->queue->retryPilot('stale', $preview));
        $redraft = $this->queue->current($finding->getId());
        self::assertSame([3, 'running', 'old-writer'], [$redraft['stage'], $redraft['state'], $redraft['details']['redraftOf']]);
        self::assertArrayNotHasKey('round', $redraft['details']);
        $running = $redraft;

        // Runs without a pilot group and budget are not part of the explicit retry.
        $details = $running['details'];
        unset($details['pilotGroup']);
        $this->db->update('disclosure_stage_run', ['state'=>'blocked','reason'=>'stale',
            'details'=>ReportRoundCatalog::json($details)], ['id'=>$pilot['id']]);
        self::assertSame([], $this->queue->pilotRetryPreview('stale'));
    }

    public function testBatchAndAutomaticGmailRequireTheExactFullReviewAndAreIdempotent(): void
    {
        self::getContainer()->get(SettingsService::class)->save(['ai.round.writer'=>'dry-run','ai.round.reviewer'=>'dry-run']);
        $worker = self::getContainer()->get(ReportRoundWorker::class);
        foreach (['batch'=>'example.org', 'auto'=>'example.de'] as $mode => $host) {
            $finding = $this->finding($host);
            $this->contacts = [['channel'=>'email','value'=>'security@'.$host]];
            $start = $this->queue->enqueue($finding, 5, ['gmail_mode'=>$mode]);
            $this->stepResearch();
            $this->queue->once(); // contact choice
            $this->queue->once(); // writer enqueue
            self::assertSame('writer', $this->state($finding, 3, 'running')['details']['writerTask']);
            self::assertNotNull($worker->once());
            $this->queue->once(); // writer done
            $this->queue->once(); // reviewer enqueue
            $claim = $worker->claim();
            self::assertNotNull($claim);
            self::assertSame('security@'.$host, $claim['input']['disclosure']['recipient']);
            self::assertStringContainsString('https://'.$host.'/fixture?s=marker', $claim['input']['disclosure']['body']);
            $worker->finish($claim, ['state'=>'done','result'=>['verdict'=>'approved','feedback'=>'Fixture passed.',
                'checks'=>array_fill_keys(ReportRoundAdapter::DISCLOSURE_CHECKS, true),'coverage'=>[true],'openPoints'=>[]],
                'usage'=>['input'=>100,'output'=>20,'cached'=>null]]);
            $this->queue->once(); // review done
            $this->queue->once(); // Gmail checkpoint or create
            if ($mode === 'batch') {
                $this->state($finding, 5, 'waiting', 'gmail_ready');
                $this->assertEmailLintCommandReads($host, 'ready');
                self::assertSame(0, $this->gmailCalls);
                $session = new Session(new MockArraySessionStorage());
                $board = $this->workflowRequest($session, '/ai/workflow?stage=gmail');
                $html = $board->getContent();
                self::assertSame(200, $board->getStatusCode());
                self::assertStringContainsString('File selected in Gmail', $html);
                self::assertStringContainsString('data-workflow-preview', $html);
                self::assertStringContainsString('security@example.org', $html);
                self::assertStringContainsString('Approved', $html);
                $fields = $this->workflowFields($html, $finding->getId());
                $post = $this->workflowRequest($session, '/gmail/batch', $fields);
                self::assertSame(303, $post->getStatusCode());
                self::assertSame('/ai/workflow?stage=gmail#workflow-results', $post->headers->get('Location'));
                self::assertSame(0, $this->gmailCalls, 'The HTTP action only schedules a reviewed draft.');
                $this->state($finding, 5, 'running');
                $this->queue->change($finding->getId(), 'gmail');
                $this->queue->once();
                self::assertSame(1, $this->gmailCalls);
            }
            $this->state($finding, 5, 'done');
            $this->assertEmailLintCommandReads($host, 'drafted');
            self::assertSame('draft', $this->db->fetchOne('SELECT status FROM gmail_draft_follow_up WHERE attempt_id=?', [$start['id']]));
            self::assertSame($start['id'], $this->queue->enqueue($finding, 5)['id']);
            self::assertNull($this->queue->once());
            if ($mode === 'batch') {
                $this->gmailReadbackCode = 'draft_removed';
                $this->db->executeStatement("UPDATE disclosure_stage_run SET details=json_set(details,'$.draftCheckAt',0) WHERE id=?", [$start['id']]);
                self::assertNull($this->queue->once(), 'Raw draft absence alone cannot trigger deletion feedback.');
                $this->state($finding, 5, 'done');
                $this->db->update('gmail_draft_follow_up', ['status'=>'deleted'], ['attempt_id'=>$start['id']]);
                $this->db->executeStatement("UPDATE disclosure_stage_run SET details=json_set(details,'$.draftCheckAt',0) WHERE id=?", [$start['id']]);
                $this->queue->once();
                $this->state($finding, 5, 'waiting', 'draft_removed');
                $feedback = $this->queue->feedback($finding->getId(), 'writing');
                self::assertSame('writing', $feedback['details']['feedback']['reason']);
                self::assertSame($feedback, $this->queue->feedback($finding->getId(), 'writing'));
                self::assertSame($feedback['details']['feedback']['revisionJob'], $worker->once()['job']);
                self::assertSame(1, $this->gmailCalls);
            }
        }
        self::assertSame(2, $this->gmailCalls);
    }

    public function testGmailReceiptRecordsTheRenderedProfileRevision(): void
    {
        $container = self::getContainer();
        $profiles = $this->installTechnicalSlotProfile();
        $id = $profiles->defaultSelection()['id'];
        $cause = 'Synthetic cause paragraph for the Gmail receipt.';
        $profiles->setTechnicalSlot($id, 'xss_cause', 'en', $cause, false);
        $revision = ReportWritingStyle::revisionIdentity($profiles->get($id));
        $container->get(SettingsService::class)->save(['ai.round.writer'=>'dry-run', 'ai.round.reviewer'=>'dry-run']);
        $worker = $container->get(ReportRoundWorker::class);
        $host = 'profile-receipt.example.org';
        $finding = $this->finding($host);
        $this->contacts = [['channel'=>'email', 'value'=>'security@'.$host]];
        $run = $this->queue->enqueue($finding, 5, ['gmail_mode'=>'batch']);
        $this->stepResearch();
        $this->queue->once();
        $this->queue->once();
        self::assertSame('done', $worker->once()['state']);
        $this->queue->once();
        $this->queue->once();
        $this->approveDisclosureReview($worker);
        $this->queue->once();
        $this->queue->once();

        $ready = $this->state($finding, 5, 'waiting', 'gmail_ready');
        $draft = $this->queue->reviewedEmail($ready, $finding);
        self::assertStringContainsString($cause, $draft['body']);
        self::assertSame($revision, $draft['slot_check']['profile_revision']);
        $this->queue->change($finding->getId(), 'gmail');
        $this->queue->once();
        $this->state($finding, 5, 'done');
        self::assertSame(1, $this->gmailCalls);
        self::assertSame(['state'=>'verified', 'stale'=>0, 'profile_id'=>$revision['id'],
            'profile_revision'=>$revision['revision'], 'profile_sha256'=>$revision['hash']],
            $this->db->fetchAssociative('SELECT state, stale, profile_id, profile_revision, profile_sha256 FROM gmail_draft_attempt WHERE attempt_id=?',
                [$run['id']]));
        $gmail = new GmailDraftService($this->db, $container->get(EmailPreparationService::class), $this->gmailGateway,
            'reports@example.org', $container->get(CaseEmailQueue::class));
        $replay = $gmail->create($finding, $draft + ['attemptId'=>$run['id'], 'reviewed'=>true, 'expectedAccount'=>'reports@example.org']);
        self::assertTrue($replay['reused']);
        self::assertFalse($replay['stale']);
        self::assertSame($revision['id'], $replay['profileId']);
        self::assertSame(1, $this->gmailCalls);
    }

    #[TestWith(['unchanged'])]
    #[TestWith(['approval_changed'])]
    #[TestWith(['rejected_before_reservation'])]
    #[TestWith(['newer_run'])]
    #[TestWith(['newer_bundle_lead'])]
    public function testGmailExactApprovalBindsTheCurrentRunThroughDispatch(string $race): void
    {
        $container = self::getContainer();
        $container->get(SettingsService::class)->save(['ai.round.writer'=>'dry-run', 'ai.round.reviewer'=>'dry-run']);
        $worker = $container->get(ReportRoundWorker::class);
        $host = 'audit-binding.example.org';
        $finding = $this->finding($host);
        $this->contacts = [['channel'=>'email', 'value'=>'security@'.$host]];
        $this->queue->enqueue($finding, 5, ['gmail_mode'=>'batch']);
        $this->stepResearch();
        $this->queue->once(); // Choose contact.
        $this->queue->once(); // Queue writer.
        self::assertSame('done', $worker->once()['state']);
        $this->queue->once(); // Accept writer.
        $this->queue->once(); // Queue review.
        $this->approveDisclosureReview($worker);
        $this->queue->once(); // Accept review.
        $this->queue->once(); // Reach Gmail checkpoint.

        $ready = $this->state($finding, 5, 'waiting', 'gmail_ready');
        $draft = $this->queue->reviewedEmail($ready, $finding);
        $digest = static fn (array $fields): string => hash('sha256', implode('', array_map(
            static fn (string $value): string => pack('N', strlen($value)).$value,
            [$fields['recipient'], $fields['subject'], $fields['body']],
        )));
        $scope = ['--host'=>$host, '--run-id'=>$ready['id']];
        $snapshotCommand = new CommandTester(new StageGmailAuditSnapshotCommand($this->queue));
        $this->db->executeStatement('PRAGMA query_only=ON');
        try {
            self::assertSame(0, $snapshotCommand->execute($scope), $snapshotCommand->getDisplay());
        } finally {
            $this->db->executeStatement('PRAGMA query_only=OFF');
        }
        $snapshot = json_decode($snapshotCommand->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame([
            'status'=>'gmail_ready', 'host'=>$host, 'run_id'=>$ready['id'], 'finding_id'=>$finding->getId(),
            'revision'=>DisclosureStageQueue::revision($ready), 'review_hash'=>$ready['details']['reviewHash'],
            'content_sha256'=>$digest($draft), 'route_evidence_sha256'=>$snapshot['route_evidence_sha256'],
            'route_evidence_present'=>true,
            'slot_check'=>$draft['slot_check'],
        ], $snapshot);
        self::assertSame(['generic', 'generic', 'generic', 'generic'], array_column($snapshot['slot_check']['slots'], 'variant'));
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $snapshot['route_evidence_sha256']);
        $input = $scope + [
            '--content-sha256'=>$snapshot['content_sha256'], '--audit-version'=>'7',
            '--revision'=>$snapshot['revision'], '--route-evidence-sha256'=>$snapshot['route_evidence_sha256'], '--yes'=>true,
        ];
        $command = new CommandTester(new StageGmailApproveExactCommand($this->queue));
        self::assertSame(2, $command->execute(['--yes'=>false] + $input));
        foreach (['--revision', '--route-evidence-sha256'] as $required) {
            self::assertSame(2, $command->execute(array_diff_key($input, [$required=>true])));
            self::assertSame($ready, $this->state($finding, 5, 'waiting', 'gmail_ready'));
        }
        foreach ([
            ['--host'=>'different.example.org'],
            ['--run-id'=>Uuid::v7()->toRfc4122()],
            ['--revision'=>str_repeat('0', 64)],
            ['--route-evidence-sha256'=>str_repeat('0', 64)],
            ['--content-sha256'=>$digest(['recipient'=>'different@'.$host] + $draft)],
            ['--content-sha256'=>$digest(['subject'=>$draft['subject'].' '] + $draft)],
            ['--content-sha256'=>$digest(['body'=>$draft['body']."\r\n"] + $draft)],
        ] as $different) {
            self::assertSame(1, $command->execute($different + $input));
            self::assertSame('rejected', json_decode($command->getDisplay(), true, flags: JSON_THROW_ON_ERROR)['status']);
            self::assertSame($ready, $this->state($finding, 5, 'waiting', 'gmail_ready'));
        }

        $successor = Uuid::v7()->toRfc4122();
        $this->db->executeStatement('INSERT INTO disclosure_stage_run (id,finding_id,basis,stage,target,state,reason,details,history,updated_at)
            SELECT ?,finding_id,?,stage,target,state,reason,details,history,updated_at FROM disclosure_stage_run WHERE id=?',
            [$successor, str_repeat('0', 64), $ready['id']]);
        $current = $this->state($finding, 5, 'waiting', 'gmail_ready');
        self::assertSame($successor, $current['id']);
        self::assertSame(1, $snapshotCommand->execute($scope));
        self::assertSame('run_changed', json_decode($snapshotCommand->getDisplay(), true, flags: JSON_THROW_ON_ERROR)['code']);
        self::assertSame(1, $command->execute($input));
        self::assertSame('run_changed', json_decode($command->getDisplay(), true, flags: JSON_THROW_ON_ERROR)['code']);
        self::assertSame($current, $this->state($finding, 5, 'waiting', 'gmail_ready'));
        $this->db->delete('disclosure_stage_run', ['id'=>$successor]);

        self::assertSame(0, $command->execute($input), $command->getDisplay());
        self::assertSame([
            'status'=>'approved', 'host'=>$host, 'run_id'=>$ready['id'], 'finding_id'=>$finding->getId(),
            'content_sha256'=>$input['--content-sha256'], 'review_hash'=>$ready['details']['reviewHash'],
            'revision'=>$input['--revision'], 'audit_version'=>7,
            'route_evidence_sha256'=>$snapshot['route_evidence_sha256'],
        ], json_decode($command->getDisplay(), true, flags: JSON_THROW_ON_ERROR));
        self::assertSame(0, $this->gmailCalls);
        self::assertSame(0, $snapshotCommand->execute($scope), $snapshotCommand->getDisplay());
        $pending = json_decode($snapshotCommand->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('pending', $pending['status']);
        self::assertSame($snapshot['revision'], $pending['approved_revision']);
        self::assertSame(7, $pending['audit_version']);
        self::assertArrayNotHasKey('draft_id', $pending);

        self::assertSame(1, $command->execute(['--revision'=>$pending['revision']] + $input));
        if ($race === 'approval_changed') {
            $this->db->executeStatement("UPDATE disclosure_stage_run SET details=json_set(details,'$.gmailApproved.contentSha256',?) WHERE id=?",
                [str_repeat('0', 64), $ready['id']]);
            $this->queue->once();
            $this->state($finding, 5, 'blocked', 'stale');
            self::assertSame(0, $this->gmailCalls);
            self::assertSame(1, $snapshotCommand->execute($scope));
            return;
        }
        if ($race === 'rejected_before_reservation') {
            $this->beforeGmailReservation = function () use ($finding, $snapshot): void {
                $dispatch = $this->state($finding, 5, 'running');
                $event = ['source'=>'external_audit', 'verdict'=>'fix', 'auditVersion'=>8, 'contentSha256'=>$snapshot['content_sha256']];
                $history = [...$dispatch['history'], ['reviewDecision'=>$event]];
                $this->db->update('disclosure_stage_run', ['history'=>ReportRoundCatalog::json($history)], ['id'=>$dispatch['id']]);
            };
            $this->queue->once();
            $blocked = $this->state($finding, 5, 'blocked', 'rejected_content');
            self::assertArrayNotHasKey('gmailApproved', $blocked['details']);
            self::assertArrayNotHasKey('gmailDispatch', $blocked['details']);
            self::assertSame($snapshot['content_sha256'], $blocked['details']['externalFix']['contentSha256']);
            self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM gmail_draft_attempt WHERE attempt_id=?', [$ready['id']]));
            self::assertSame(0, $this->gmailCalls);
            return;
        }
        if (in_array($race, ['newer_run', 'newer_bundle_lead'], true)) {
            $lead = $race === 'newer_bundle_lead' ? $this->finding('newer-lead.example.org') : $finding;
            $this->beforeGmailReservation = function () use ($ready, $finding, $lead, $successor): void {
                $dispatch = $this->state($finding, 5, 'running');
                self::assertIsInt($dispatch['details']['gmailDispatch']);
                $details = $ready['details'];
                if ($lead !== $finding) $details['members'][$finding->getId()] = $ready['basis'];
                // Commit another lead after dispatch preparation, without introducing a competing claim.
                $writer = \Doctrine\DBAL\DriverManager::getConnection(['driver'=>'pdo_sqlite', 'path'=>APP_TEST_ROOT.'/database.sqlite']);
                try {
                    $writer->insert('disclosure_stage_run', [
                        'id'=>$successor, 'finding_id'=>$lead->getId(), 'basis'=>str_repeat('0', 64),
                        'stage'=>5, 'target'=>5, 'state'=>'waiting', 'reason'=>'gmail_ready', 'updated_at'=>time(),
                        'details'=>ReportRoundCatalog::json($details), 'history'=>ReportRoundCatalog::json($ready['history']),
                    ]);
                } finally {
                    $writer->close();
                }
            };
            $this->queue->once();
            self::assertNull($this->beforeGmailReservation);
            self::assertSame($successor, $this->queue->current($finding->getId())['id']);
            self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM pipeline_claim WHERE item_id=?', [$successor]));
            self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM gmail_draft_attempt WHERE attempt_id=?', [$ready['id']]));
            self::assertSame(0, $this->gmailCalls);
            return;
        }
        $this->queue->once();
        $done = $this->state($finding, 5, 'done');
        self::assertSame($input['--content-sha256'], $done['details']['gmailApproved']['contentSha256']);
        self::assertSame(1, $this->gmailCalls);
        self::assertSame(1, $command->execute(['--revision'=>DisclosureStageQueue::revision($done)] + $input));
        self::assertSame(0, $snapshotCommand->execute($scope), $snapshotCommand->getDisplay());
        $receipt = json_decode($snapshotCommand->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        $attempt = $this->db->fetchAssociative('SELECT * FROM gmail_draft_attempt WHERE attempt_id=?', [$ready['id']]);
        self::assertSame(array_replace($snapshot, [
            'status'=>'gmail_draft', 'revision'=>DisclosureStageQueue::revision($done),
            'approved_revision'=>$snapshot['revision'], 'audit_version'=>7,
            'attempt_id'=>$ready['id'], 'draft_id'=>'draft-1', 'message_id'=>'message-1',
            'case_key'=>$attempt['case_key'], 'gmail_content_sha256'=>$attempt['content_sha256'],
        ]), $receipt);
        $this->db->update('gmail_draft_attempt', ['state'=>'verification_failed'], ['attempt_id'=>$ready['id']]);
        self::assertSame(1, $snapshotCommand->execute($scope));
        self::assertSame('gmail_receipt_unverified', json_decode($snapshotCommand->getDisplay(), true, flags: JSON_THROW_ON_ERROR)['code']);
    }

    private function assertEmailLintCommandReads(string $host, string $status): void
    {
        $command = new CommandTester(new DisclosureLintCommand(fn () => $this->db, new EmailBlockLint()));
        self::assertSame(0, $command->execute(['--host'=>$host, '--status'=>$status, '--format'=>'json']), $command->getDisplay());
        $output = json_decode($command->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(1, $output['statuses'][$status]['readable']);
        self::assertSame(0, $output['rules']['P01'][$status]);
        self::assertSame(0, $output['rules']['S01'][$status]);
    }

    #[DataProvider('emailLintModes')]
    public function testEmailLintAtReviewAndGmailCheckpoint(string $mode, string $checkpoint = 'approval'): void
    {
        $settings = self::getContainer()->get(SettingsService::class);
        $settings->save(['ai.round.writer'=>'dry-run','ai.round.reviewer'=>'dry-run','stages.email_lint'=>$mode]);
        $worker = self::getContainer()->get(ReportRoundWorker::class);
        $host = 'lint.example.org';
        $finding = $this->finding($host);
        $this->contacts = [['channel'=>'email','value'=>'security@'.$host]];
        $this->queue->enqueue($finding, 5, ['gmail_mode'=>'batch']);
        $this->stepResearch();
        $this->queue->once(); // contact choice
        $this->queue->once(); // writer enqueue
        $writer = $worker->claim();
        self::assertSame('writer', $writer['kind']);
        $usage = ['input'=>100,'output'=>20,'cached'=>null];
        $worker->finish($writer, ['state'=>'done','usage'=>$usage,'result'=>[
            'subject'=>'Example notice',
            'opening'=>'The issue affects the page “example-catalog” via the URL parameter “s”.',
            'closing'=>'Please let me know if you have any questions.',
        ]]);
        $this->queue->once(); // writer done
        $this->queue->once(); // lint and reviewer enqueue or lint hold

        if ($mode === 'enforce') {
            $run = $this->state($finding, 4, 'waiting', 'review_decision');
            self::assertSame(['F01'], array_column($run['details']['lint'], 'rule'));
            self::assertSame($run['details']['reviewHash'], $run['details']['lintReviewHash']);
            self::assertNotEmpty($run['details']['rulesetVersion']);
            self::assertNull($worker->claim());
            return;
        }

        $running = $this->state($finding, 4, 'running');
        self::assertSame(['F01'], array_column($running['details']['lintDryRun'], 'rule'));
        self::assertArrayNotHasKey('lint', $running['details']);
        $review = $worker->claim();
        self::assertSame('review', $review['kind']);
        $worker->finish($review, ['state'=>'done','usage'=>$usage,'result'=>['verdict'=>'approved','feedback'=>'Fixture passed.',
            'checks'=>array_fill_keys(ReportRoundAdapter::DISCLOSURE_CHECKS, true),'coverage'=>[true],'openPoints'=>[]]]);
        $this->queue->once(); // review done
        $this->queue->once(); // Gmail checkpoint
        $ready = $this->state($finding, 5, 'waiting', 'gmail_ready');
        self::assertSame(['F01'], array_column($ready['details']['lintDryRun'], 'rule'));

        if ($checkpoint === 'missing_revision') {
            $this->db->executeStatement("UPDATE disclosure_stage_run SET details=json_remove(details,'$.reviewHash') WHERE id=?", [$ready['id']]);
            $ready = $this->state($finding, 5, 'waiting', 'gmail_ready');
        }
        if ($checkpoint === 'draft_worker') {
            $this->queue->change($finding->getId(), 'gmail', revision: DisclosureStageQueue::revision($ready));
            self::assertTrue($this->state($finding, 5, 'running')['details']['gmailApproved']);
            $settings->save(['stages.email_lint'=>'enforce']);
            $this->queue->once();
        } else {
            $settings->save(['stages.email_lint'=>'enforce']);
            $this->queue->change($finding->getId(), 'gmail', revision: DisclosureStageQueue::revision($ready));
        }
        $run = $this->state($finding, 4, 'waiting', 'review_decision');
        self::assertSame([$checkpoint === 'missing_revision' ? 'X00' : 'F01'], array_column($run['details']['lint'], 'rule'));
        self::assertArrayNotHasKey('gmailApproved', $run['details']);
        self::assertSame(0, $this->gmailCalls);
    }

    public static function emailLintModes(): iterable
    {
        yield 'dry run' => ['dry_run'];
        yield 'enforced' => ['enforce'];
        yield 'enforced after approval' => ['dry_run', 'draft_worker'];
        yield 'missing reviewed revision' => ['dry_run', 'missing_revision'];
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testGmailReplacementRequiresAnAuditAfterHistoricalRejection(bool $beforeRetry): void
    {
        $finding = $this->findingWithGmailDraft('replace-audit.example.org');
        $id = $finding->getId();
        $host = $finding->getDomain()->getHostname();
        $filed = $this->state($finding, 5, 'done');
        if ($beforeRetry) $hash = $this->seedHistoricalRejection($filed);
        $preview = $this->queue->pilotRetryPreview('replace_draft', $host);
        self::assertSame(1, $this->queue->retryPilot('replace_draft', $preview, $host));
        if ($beforeRetry) {
            self::assertSame($hash, $this->queue->current($id)['details']['externalFix']['contentSha256']);
            $held = $this->reviewReplacement($finding, different: true, reason: 'review_decision');
        } else {
            $ready = $this->reviewReplacement($finding, different: true);
            $hash = $this->seedHistoricalRejection($ready);
            $ready = $this->queue->current($id);
            self::assertFalse($this->queue->gmailReplacementPreview([$host])[0]['approved']);
            try {
                $this->queue->replaceGmailDraft($id, DisclosureStageQueue::revision($ready), 'manual');
                self::fail('An unaudited replacement must not be filed.');
            } catch (\DomainException $error) {
                self::assertSame('external_fix_open', $error->getMessage());
            }
            $held = $this->state($finding, 4, 'waiting', 'review_decision');
        }
        self::assertSame($hash, $held['details']['externalFix']['contentSha256']);
        self::assertSame(1, $this->gmailCalls);
        $audit = $this->queue->gmailAuditSnapshot($host, $held['id']);
        self::assertSame('review_decision', $audit['status']);
        $this->queue->decideExternalAudit($host, $held['id'], $audit['content_sha256'], 7, $audit['revision'],
            $audit['route_evidence_sha256'], null, true);
        $ready = $this->state($finding, 4, 'waiting', 'replace_ready');
        self::assertTrue($this->queue->gmailReplacementPreview([$host])[0]['approved']);
        $this->queue->replaceGmailDraft($id, DisclosureStageQueue::revision($ready), 'manual');
        $this->state($finding, 5, 'done');
    }

    public function testGmailReplacementRetryReviewPreviewAndVerifiedBinding(): void
    {
        $this->migrate('20261124010000');
        $finding = $this->findingWithGmailDraft('replace.example.org');
        $old = $this->state($finding, 5, 'done');
        $id = $old['id'];
        $host = $finding->getDomain()->getHostname();
        $retryCommand = new DisclosureRetryCommand($this->queue, new UiTranslator('en'));
        (new Application())->add($retryCommand);
        $retry = new CommandTester($retryCommand);
        $args = ['--reason'=>'replace_draft','--host'=>['other.example.org', $host]];
        self::assertSame(2, $retry->execute(['--reason'=>'replace_draft','--dry-run'=>true], ['interactive'=>false]));
        self::assertSame(0, $retry->execute($args + ['--dry-run'=>true], ['interactive'=>false]));
        self::assertStringContainsString($host, $retry->getDisplay());
        self::assertSame($old, $this->queue->current($finding->getId()));
        self::assertSame([], $this->queue->pilotRetryPreview('redraft', $host));

        $container = self::getContainer();
        $settings = $container->get(SettingsService::class);
        $disclosures = $container->get(DisclosureRecordService::class);
        $sync = new GmailReceiptSync($this->db, $this->gmailGateway, $settings, $disclosures, 'reports@example.org');
        $tracking = new GmailDraftTracking($this->db, $this->gmailGateway, $settings, $disclosures, 'reports@example.org');
        $followUp = $container->get(GmailFollowUpService::class);
        $receiptKey = hash('sha256', 'lbb'."\0".$id);
        $receiptId = hash('sha256', 'reports@example.org'."\0".$receiptKey);
        $attempt = $this->db->fetchAssociative('SELECT * FROM gmail_draft_attempt WHERE attempt_id=?', [$id]);
        $this->db->update('gmail_draft_follow_up', ['style_id'=>'old-style-fixture'], ['attempt_id'=>$id]);
        $receipt = ['id'=>$receiptKey,'attempt_id'=>$id,'case_key'=>$attempt['case_key'],'status'=>'draft',
            'draft_id'=>$attempt['draft_id'],'message_id'=>$attempt['message_id'],'recipient_domain'=>'replace.example.org'];
        $now = time();
        $this->gmailSyncReceipts = [$receipt];
        self::assertSame('synced', $sync->once($now)['state']);
        self::assertTrue($tracking->pending());

        $retry->setInputs(['yes']);
        self::assertSame(0, $retry->execute($args));
        self::assertStringContainsString('Requeued 1 runs.', $retry->getDisplay());
        $running = $this->state($finding, 3, 'running');
        $replaceOf = $running['details']['replaceOf'];
        self::assertSame(['draft-1','message-1',$old['details']['gmailDispatch']],
            [$replaceOf['draftId'],$replaceOf['messageId'],$replaceOf['gmailDispatch']]);
        self::assertSame(4, $running['target']);
        self::assertSame($old['details']['writer'], $running['details']['redraftOf']);
        foreach (['round','writer','review','reviewHash','style','gmailApproved','gmailDispatch'] as $key) {
            self::assertArrayNotHasKey($key, $running['details']);
        }
        self::assertSame('superseded', $this->db->fetchOne('SELECT state FROM ai_text_round WHERE id=?', [$old['details']['round']]));
        self::assertSame('replacing', $followUp->forFinding($finding->getId())[0]['status']);
        self::assertTrue($tracking->pending(), 'A draft being replaced is still checked for a send by Tom.');
        $this->gmailSyncReceipts = [array_replace($receipt, ['status'=>'deleted'])];
        self::assertSame('synced', $sync->once($now += 3600)['state']);
        self::assertSame('draft', $this->db->fetchOne('SELECT status FROM gmail_sync_receipt WHERE id=?', [$receiptId]));
        self::assertSame([], $followUp->queue()['rows']);

        $ready = $this->reviewReplacement($finding, different: true);
        self::assertSame($replaceOf, $ready['details']['replaceOf']);
        self::assertNotSame($old['details']['round'], $ready['details']['round']);
        self::assertSame(['defer'], DisclosureStageQueue::actions($ready));
        self::assertSame($ready, $this->queue->enqueue($finding, 5));
        self::assertNull($this->queue->once());
        self::assertSame(1, $this->gmailCalls);

        $command = new CommandTester(new StageGmailReplaceCommand($this->queue));
        self::assertSame(0, $command->execute(['--host'=>[$host], '--dry-run'=>true], ['interactive'=>false]));
        self::assertStringContainsString($host.'  old draft draft-1  approved yes  differs yes', $command->getDisplay());
        self::assertSame([], $this->gmailReplacements);
        self::assertSame($ready, $this->queue->current($finding->getId()));
        $replaceArgs = ['--host'=>[$host], '--yes'=>true, '--max'=>'1'];
        $this->gmailReplaceError = 'uncertain';
        self::assertSame(1, $command->execute($replaceArgs, ['interactive'=>false]));
        self::assertStringContainsString($host.'  uncertain', $command->getDisplay());
        $this->state($finding, 4, 'waiting', 'replace_ready');
        self::assertSame('replacing', $followUp->forFinding($finding->getId())[0]['status']);
        self::assertSame([], $this->queue->pilotRetryPreview('redraft', $host));
        $this->gmailReplaceError = 'gmail_rate_limited';
        self::assertSame(1, $command->execute($replaceArgs, ['interactive'=>false]));
        self::assertStringContainsString('gmail_rate_limited. Retry in 45 s.', $command->getDisplay());
        $this->state($finding, 4, 'waiting', 'replace_ready');
        self::assertSame('replacing', $followUp->forFinding($finding->getId())[0]['status']);
        $this->gmailReplaceError = null;
        self::assertSame(1, $command->execute($replaceArgs, ['interactive'=>false]));
        self::assertCount(2, $this->gmailReplacements);
        $this->db->delete('setting', ['id'=>'gmail.sync.backoff.'.hash('sha256', 'reports@example.org')]);
        self::assertSame(0, $command->execute($replaceArgs, ['interactive'=>false]));
        self::assertStringContainsString('1 Gmail drafts replaced.', $command->getDisplay());
        self::assertCount(3, $this->gmailReplacements);
        self::assertSame($this->gmailReplacements[0], $this->gmailReplacements[1]);
        self::assertTrue($this->gmailReplacements[0]['in_place_only']);
        self::assertSame($attempt['content_sha256'], $this->gmailReplacements[0]['expected_content_sha256']);
        self::assertStringContainsString('New independently reviewed opening.', $this->gmailReplacements[0]['body']);
        $done = $this->state($finding, 5, 'done');
        self::assertSame($replaceOf, $done['details']['replaceOf']);
        self::assertIsInt($done['details']['gmailDispatch']);
        $new = $this->db->fetchAssociative('SELECT * FROM gmail_draft_attempt WHERE attempt_id=?', [$id]);
        self::assertSame(['draft-1','replacement-message'], [$new['draft_id'],$new['message_id']]);
        self::assertSame([$new['draft_id'],$new['message_id'],$new['content_sha256']],
            array_values(array_intersect_key($done['details']['gmailReceipt'], ['draftId'=>true,'messageId'=>true,'contentSha256'=>true])));
        self::assertNotSame($attempt['content_sha256'], $new['content_sha256']);
        self::assertStringContainsString($ready['details']['round'], $new['fingerprint']);
        self::assertSame('builtin', $new['profile_id']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/D', $new['profile_sha256']);
        $entry = $followUp->forFinding($finding->getId())[0];
        self::assertSame(['replaced_internal','replaced_internal',null], [$entry['status'],$entry['reason'],$entry['feedback']]);
        self::assertSame($ready['details']['contactRevision'], $entry['contact_revision']);
        self::assertSame('builtin', $entry['style_id']);
        self::assertSame([], $followUp->stats()['reasons']);
        self::assertSame([], $followUp->queue()['rows']);
        self::assertTrue($tracking->pending());
        self::assertSame('synced', $sync->once($now += 3600)['state']);
        self::assertSame(['draft','draft-1','replacement-message'], array_values($this->db->fetchAssociative(
            'SELECT status,draft_id,message_id FROM gmail_sync_receipt WHERE id=?', [$receiptId])));
        self::assertSame(0, $command->execute(['--host'=>[$host], '--yes'=>true], ['interactive'=>false]));
        self::assertCount(3, $this->gmailReplacements);
        self::assertSame(1, $this->gmailCalls);
    }

    public function testAReplacedDraftDoesNotBlockAnotherContactResearch(): void
    {
        $finding = $this->findingWithGmailDraft('research-replace.example.org');
        $host = $finding->getDomain()->getHostname();
        $this->db->executeStatement('DELETE FROM finding_contact_route WHERE finding_id=?', [$finding->getId()]);
        self::assertFalse(\App\Service\ContactWorklist::researchAllowed($this->db, $finding->getId()), 'A live Gmail draft is a first contact.');
        $preview = $this->queue->pilotRetryPreview('replace_draft', $host);
        self::assertSame(1, $this->queue->retryPilot('replace_draft', $preview, $host));
        self::assertTrue(\App\Service\ContactWorklist::researchAllowed($this->db, $finding->getId()), 'The draft being replaced belongs to this run.');
    }

    public function testGmailReplacementKeepsAUserEditedDraftAndHoldsTheRun(): void
    {
        $host = 'gmail-change-fixture.org';
        $finding = $this->findingWithGmailDraft($host);
        $preview = $this->queue->pilotRetryPreview('replace_draft', $host);
        self::assertSame(1, $this->queue->retryPilot('replace_draft', $preview, $host));
        $run = $this->reviewReplacement($finding, true);
        $this->gmailReplaceError = 'gmail_changed_by_user';
        $this->gmailReplacementPending = false;
        $command = new CommandTester(new StageGmailReplaceCommand($this->queue));
        self::assertSame(1, $command->execute(['--host'=>[$host], '--yes'=>true], ['interactive'=>false]));
        self::assertStringContainsString('gmail_changed_by_user', $command->getDisplay());
        $held = $this->state($finding, 4, 'waiting', 'gmail_changed_by_user');
        self::assertArrayNotHasKey('replaceRequest', $held['details']);
        self::assertSame($run['details']['replaceOf'], $held['details']['replaceOf']);
        self::assertSame('draft-1', $this->db->fetchOne('SELECT draft_id FROM gmail_draft_attempt WHERE finding_id=?', [$finding->getId()]));
        self::assertSame([], $this->queue->gmailReplacementPreview([$host]));
        self::assertCount(1, $this->gmailReplacements);
    }

    #[TestWith(['already_sent', false])]
    #[TestWith(['already_sent', false, true])]
    #[TestWith(['invalid_request', null])]
    #[TestWith(['authentication_failed', false])]
    #[TestWith(['gmail_rate_limited', false])]
    #[TestWith(['busy', false])]
    #[TestWith(['busy', null])]
    #[TestWith(['gmail_rate_limited', null])]
    #[TestWith(['invalid_request', true])]
    #[TestWith(['already_sent', true])]
    public function testReplacementReleasesOnlyARejectedIntent(string $code, ?bool $pending, bool $paused = false): void
    {
        $host = 'replacement-rejection.example.org';
        $finding = $this->findingWithGmailDraft($host);
        self::assertSame(1, $this->queue->retryPilot('replace_draft', $this->queue->pilotRetryPreview('replace_draft', $host), $host));
        $run = $this->reviewReplacement($finding, true);
        if ($paused) {
            $this->queue->replaceGmailDraft($finding->getId(), DisclosureStageQueue::revision($run));
            $run = $this->state($finding, 4, 'waiting', 'auto_mutations_disabled');
        }
        $this->gmailReplaceError = $code;
        $this->gmailReplacementPending = $pending;
        $early = in_array($code, ['busy', 'gmail_rate_limited'], true);
        if ($early) {
            $this->duringGmailReplacement = function () use ($finding): void {
                $current = $this->queue->current($finding->getId());
                try {
                    $this->queue->replaceGmailDraft($finding->getId(), DisclosureStageQueue::revision($current), 'manual');
                    self::fail('A second replacement acquired the dispatch lock.');
                } catch (\DomainException $error) {
                    self::assertSame('busy', $error->getMessage());
                }
            };
        }
        $replace = new CommandTester(new StageGmailReplaceCommand($this->queue));
        self::assertSame(1, $replace->execute(['--host'=>[$host], '--yes'=>true]), $replace->getDisplay());
        self::assertStringContainsString($code, $replace->getDisplay());
        $waiting = $this->state($finding, 4, 'waiting', $paused ? 'auto_mutations_disabled' : 'replace_ready');
        self::assertSame($pending === true || ($early && $pending === null), isset($waiting['details']['replaceRequest']));
        self::assertSame([], $this->gmailDeletions);
        if ($pending !== false || (!$early && $code !== 'already_sent')) return;

        $close = new CommandTester(new \App\Command\StageCloseSentReplacementCommand(
            self::getContainer()->get(\App\Service\DisclosureStageAdmin::class)));
        $args = ['--host'=>$host, '--run-id'=>$run['id']];
        $binding = $run['details']['replaceOf'];
        $this->db->update('gmail_draft_follow_up', ['status'=>'sent', 'sent_message_id'=>$binding['messageId'],
            'content_verified'=>(int)$early], ['attempt_id'=>$binding['attemptId']]);
        if (!$early) $args['--confirm-sent'] = true;
        self::assertSame(0, $close->execute($args), $close->getDisplay());
        $preview = json_decode($close->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        $apply = $args + ['--yes'=>true, '--revision'=>$preview['revision'], '--draft-id'=>$preview['draft_id'],
            '--message-id'=>$preview['message_id'], '--sent-message-id'=>$preview['sent_message_id']];
        self::assertSame(0, $close->execute($apply), $close->getDisplay());
        $this->state($finding, 5, 'done', 'draft_sent');
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testReplacementConnectionFailureOnlyReleasesAFreshIntent(bool $resuming): void
    {
        $host = 'replacement-offline.example.org';
        $finding = $this->findingWithGmailDraft($host);
        self::assertSame(1, $this->queue->retryPilot('replace_draft', $this->queue->pilotRetryPreview('replace_draft', $host), $host));
        $run = $this->reviewReplacement($finding, true);
        $replace = new CommandTester(new StageGmailReplaceCommand($this->queue));
        $replaceArgs = ['--host'=>[$host], '--yes'=>true];
        if ($resuming) {
            $this->gmailReplaceError = 'gmail_uncertain';
            self::assertSame(1, $replace->execute($replaceArgs));
            self::assertArrayHasKey('replaceRequest', $this->queue->current($finding->getId())['details']);
        }

        $socket = APP_TEST_ROOT.'/offline-'.bin2hex(random_bytes(4)).'.sock';
        $bound = stream_socket_server('unix://'.$socket, flags: STREAM_SERVER_BIND);
        self::assertIsResource($bound);
        try {
            $this->gmailGateway = new UnixSocketGmailDraftGateway($socket);
            self::assertTrue($this->gmailGateway->configured());
            self::assertSame(1, $replace->execute($replaceArgs), $replace->getDisplay());
            self::assertStringContainsString('gmail_unavailable', $replace->getDisplay());
        } finally {
            fclose($bound);
            unlink($socket);
        }
        $waiting = $this->state($finding, 4, 'waiting', 'replace_ready');
        self::assertSame($resuming, isset($waiting['details']['replaceRequest']));
        if ($resuming) return;

        $binding = $run['details']['replaceOf'];
        $this->db->update('gmail_draft_follow_up', ['status'=>'sent','sent_message_id'=>$binding['messageId'],
            'content_verified'=>1], ['attempt_id'=>$binding['attemptId']]);
        $close = new CommandTester(new \App\Command\StageCloseSentReplacementCommand(
            self::getContainer()->get(\App\Service\DisclosureStageAdmin::class)));
        $args = ['--host'=>$host, '--run-id'=>$run['id']];
        self::assertSame(0, $close->execute($args), $close->getDisplay());
        $preview = json_decode($close->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(0, $close->execute($args + ['--yes'=>true, '--revision'=>$preview['revision'],
            '--draft-id'=>$preview['draft_id'], '--message-id'=>$preview['message_id']]), $close->getDisplay());
        $this->state($finding, 5, 'done', 'draft_sent');
    }

    public function testAutomaticGmailReplacementWaitsForAnOperator(): void
    {
        $host = 'auto-replace.example.org';
        $finding = $this->findingWithGmailDraft($host);
        $preview = $this->queue->pilotRetryPreview('replace_draft', $host);
        self::assertSame(1, $this->queue->retryPilot('replace_draft', $preview, $host));
        $ready = $this->reviewReplacement($finding, true);
        $id = $finding->getId();

        $hold = ['job'=>$ready['id'],'state'=>'waiting','reason'=>'auto_mutations_disabled'];
        self::assertSame($hold, $this->queue->replaceGmailDraft($id, DisclosureStageQueue::revision($ready)));
        self::assertSame([], $this->gmailReplacements);
        $waiting = $this->state($finding, 4, 'waiting', 'auto_mutations_disabled');
        self::assertNull($this->queue->once());

        $settings = self::getContainer()->get(SettingsService::class);
        $settings->save(['gmail.auto_mutations'=>'1']);
        $this->gmailReplaceError = 'auto_mutations_disabled';
        self::assertSame($hold, $this->queue->replaceGmailDraft($id, DisclosureStageQueue::revision($waiting)));
        self::assertSame('auto', $this->gmailReplacements[0]['origin']);
        $waiting = $this->state($finding, 4, 'waiting', 'auto_mutations_disabled');
        self::assertArrayNotHasKey('replaceRequest', $waiting['details']);

        $settings->save(['gmail.auto_mutations'=>'0']);
        $this->gmailReplaceError = null;
        $command = new CommandTester(new StageGmailReplaceCommand($this->queue));
        self::assertSame(0, $command->execute(['--host'=>[$host], '--yes'=>true], ['interactive'=>false]));
        self::assertStringContainsString('auto_mutations_disabled', $command->getDisplay());
        self::assertSame('manual', $this->gmailReplacements[1]['origin']);
        $this->state($finding, 5, 'done');
        self::assertSame(1, $this->gmailCalls);
    }

    public function testGmailReplacementHoldsWhenOnlyAMemberIsOnAConfirmedPlatform(): void
    {
        $host = 'gmail-mixed-lead.example.org';
        $lead = $this->findingWithGmailDraft($host);
        $preview = $this->queue->pilotRetryPreview('replace_draft', $host);
        self::assertSame(1, $this->queue->retryPilot('replace_draft', $preview, $host));
        $run = $this->reviewReplacement($lead, true);
        $root = 'replacement-platform.org';
        $member = $this->finding('borough-one.'.$root);
        $members = [$member->getId()=>$this->queue->basis($member)['hash']];
        $this->db->update('disclosure_stage_run', ['details'=>ReportRoundCatalog::json($run['details'] + ['members'=>$members])], ['id'=>$run['id']]);
        self::getContainer()->get(SettingsService::class)->save(['stages.platform_domains'=>$root]);
        $revision = DisclosureStageQueue::revision($this->queue->current($lead->getId()));
        try {
            $this->queue->replaceGmailDraft($lead->getId(), $revision, origin: 'manual');
            self::fail('The platform hold must precede Gmail replacement.');
        } catch (\DomainException $error) {
            self::assertSame('platform_mixed_group', $error->getMessage());
        }
        self::assertSame($members, $this->state($lead, 4, 'waiting', 'platform_mixed_group')['details']['members']);
        self::assertSame([], $this->gmailReplacements);
        self::assertSame(1, $this->gmailCalls);
    }

    public function testReplacementReBasesARunWhoseReportChanged(): void
    {
        $finding = $this->findingWithGmailDraft('rebase-replace.example.org');
        $host = $finding->getDomain()->getHostname();
        $id = $this->state($finding, 5, 'done')['id'];
        // A refreshed report projection changes the basis; the draft is replaced for the new one.
        $this->db->executeStatement('UPDATE disclosure_stage_run SET basis=? WHERE id=?', [str_repeat('0', 64), $id]);
        self::assertSame([], $this->queue->pilotRetryPreview('redraft', $host));
        $preview = $this->queue->pilotRetryPreview('replace_draft', $host);
        self::assertSame([$id], array_keys($preview));
        self::assertSame(1, $this->queue->retryPilot('replace_draft', $preview, $host));
        $run = $this->db->fetchAssociative('SELECT basis, stage, target FROM disclosure_stage_run WHERE id=?', [$id]);
        self::assertSame($this->queue->basis($finding)['hash'], $run['basis']);
        self::assertSame([3, 4], [(int) $run['stage'], (int) $run['target']]);
    }

    public function testGmailReplacementSkipsIdenticalOrUnapprovedText(): void
    {
        $finding = $this->findingWithGmailDraft('same.example.org');
        $host = $finding->getDomain()->getHostname();
        $preview = $this->queue->pilotRetryPreview('replace_draft', $host);
        self::assertSame(1, $this->queue->retryPilot('replace_draft', $preview, $host));
        $command = new CommandTester(new StageGmailReplaceCommand($this->queue));
        $args = ['--host'=>[$host], '--yes'=>true];
        self::assertSame(0, $command->execute($args, ['interactive'=>false]));
        self::assertSame([], $this->gmailReplacements);
        $ready = $this->reviewReplacement($finding, different: false);
        self::assertSame(0, $command->execute($args, ['interactive'=>false]));
        self::assertStringContainsString('approved yes  differs no', $command->getDisplay());
        $this->db->executeStatement("UPDATE disclosure_stage_run SET details=json_remove(details,'$.reviewHash') WHERE id=?", [$ready['id']]);
        self::assertSame(0, $command->execute($args, ['interactive'=>false]));
        self::assertStringContainsString('approved no  differs', $command->getDisplay());
        self::assertSame([], $this->gmailReplacements);
        $this->state($finding, 4, 'waiting', 'replace_ready');
        self::assertSame(1, $this->gmailCalls);
    }

    public function testGmailReplacementRetryRequiresVerifiedReceiptAndRejectsBothLocalSentSources(): void
    {
        $finding = $this->findingWithGmailDraft('sent-replace.example.org');
        $host = $finding->getDomain()->getHostname();
        $id = $this->state($finding, 5, 'done')['id'];
        self::assertSame([], $this->queue->pilotRetryPreview('replace_draft'));
        self::assertSame([$id], array_keys($this->queue->pilotRetryPreview('replace_draft', $host)));
        $this->db->update('gmail_draft_attempt', ['state'=>'verification_failed'], ['attempt_id'=>$id]);
        self::assertSame([], $this->queue->pilotRetryPreview('replace_draft', $host));
        $this->db->update('gmail_draft_attempt', ['state'=>'verified'], ['attempt_id'=>$id]);
        $this->db->update('gmail_draft_follow_up', ['sent_message_id'=>'fixture-sent'], ['attempt_id'=>$id]);
        self::assertSame([], $this->queue->pilotRetryPreview('replace_draft', $host));
        $this->db->update('gmail_draft_follow_up', ['sent_message_id'=>null], ['attempt_id'=>$id]);
        $this->db->insert('gmail_sync_receipt', ['id'=>str_repeat('a', 64),'account'=>'reports@example.org','draft_id'=>'draft-1',
            'message_id'=>'fixture-sent','status'=>'sent','sent_at'=>time()]);
        self::assertSame([], $this->queue->pilotRetryPreview('replace_draft', $host));
        $this->state($finding, 5, 'done');
        self::assertSame([], $this->gmailReplacements);
    }

    public function testGmailDeletionArchivesTheDispatchAndReturnsToContactDecision(): void
    {
        $this->migrate('20261127100000');
        $finding = $this->findingWithGmailDraft('delete-contact.example.org');
        $old = $this->state($finding, 5, 'done');
        $host = $finding->getDomain()->getHostname();
        $command = new CommandTester(new StageGmailDeleteCommand($this->queue));
        $args = ['--host'=>['other.example.org',$host]];
        self::assertSame(0, $command->execute($args + ['--dry-run'=>true], ['interactive'=>false]));
        self::assertSame([], $this->gmailDeletions);
        self::assertStringContainsString('other.example.org  no_current_run', $command->getDisplay());
        self::assertSame($old, $this->queue->current($finding->getId()));

        $later = $this->findingWithGmailDraft('later-delete.example.org');
        $this->gmailDeleteError = 'gmail_rate_limited';
        $limitedArgs = ['--host'=>[...$args['--host'], $later->getDomain()->getHostname()]];
        self::assertSame(1, $command->execute($limitedArgs + ['--yes'=>true], ['interactive'=>false]));
        self::assertStringContainsString($host.'  gmail_rate_limited. Retry in 45 s.', $command->getDisplay());
        self::assertStringContainsString('later-delete.example.org  skipped_rate_limited', $command->getDisplay());
        self::assertArrayNotHasKey('deleteRequest', $this->state($finding, 5, 'done')['details']);
        self::assertSame('draft', $this->db->fetchOne('SELECT status FROM gmail_draft_follow_up WHERE attempt_id=?', [$old['id']]));
        $this->db->delete('setting', ['id'=>'gmail.sync.backoff.'.hash('sha256', 'reports@example.org')]);
        $this->gmailDeleteError = 'delete_readback_pending';
        self::assertSame(1, $command->execute($args + ['--yes'=>true], ['interactive'=>false]));
        $this->state($finding, 5, 'done');
        self::assertSame('deleting', $this->db->fetchOne('SELECT status FROM gmail_draft_follow_up WHERE attempt_id=?', [$old['id']]));
        $this->gmailDeleteError = null;
        self::assertSame(0, $command->execute($args + ['--yes'=>true], ['interactive'=>false]));
        self::assertSame($this->gmailDeletions[1], $this->gmailDeletions[2]);
        self::assertStringContainsString($host.'  deleted_internal  draft-1', $command->getDisplay());
        $run = $this->state($finding, 2, 'waiting', 'contact_decision');
        self::assertSame($old['id'], $run['id']);
        self::assertArrayNotHasKey('gmailDispatch', $run['details']);
        self::assertArrayNotHasKey('round', $run['details']);
        $deleted = $run['details']['deletedDraft'];
        self::assertSame(['attemptId'=>$old['id'],'draftId'=>'draft-1','messageId'=>'message-1',
            'at'=>$deleted['at'],'gmailDispatch'=>$old['details']['gmailDispatch']], $deleted);
        self::assertIsInt($deleted['at']);
        self::assertSame('deleted_internal', $this->db->fetchOne('SELECT state FROM gmail_draft_attempt WHERE attempt_id=?', [$old['id']]));
        self::assertSame('deleted_internal', $this->db->fetchOne('SELECT status FROM gmail_draft_follow_up WHERE attempt_id=?', [$old['id']]));
        self::assertTrue(ContactWorklist::openForFirstContact($this->db, $finding->getId()));
        self::assertSame(0, (int)$this->db->fetchOne('SELECT COUNT(*) FROM lbb_disclosure_guard_v1 WHERE attempt_ref=?', [$old['id']]));
        $followUp = self::getContainer()->get(GmailFollowUpService::class);
        self::assertSame(['reasons'=>[],'text'=>[]], $followUp->stats());
        self::assertSame([], $followUp->queue()['rows']);
        self::assertSame(0, $command->execute($args + ['--yes'=>true], ['interactive'=>false]));
        self::assertCount(3, $this->gmailDeletions);
    }

    public function testADraftUnderReplacementCanBeDeletedAfterAnUnrelatedRunRevision(): void
    {
        $this->migrate('20261127100000');
        $finding = $this->findingWithGmailDraft('delete-replacing.example.org');
        $host = $finding->getDomain()->getHostname();
        $old = $this->state($finding, 5, 'done');
        $preview = $this->queue->pilotRetryPreview('replace_draft', $host);
        self::assertSame(1, $this->queue->retryPilot('replace_draft', $preview, $host));
        $ready = $this->reviewReplacement($finding, different: true);
        $this->duringGmailDeletion = function () use ($ready): void {
            $this->db->executeStatement("UPDATE disclosure_stage_run SET history=json_insert(history,'$[#]',
                json_object('operation','fixture_revision_change')) WHERE id=?", [$ready['id']]);
        };
        $command = new CommandTester(new StageGmailDeleteCommand($this->queue));
        self::assertSame(0, $command->execute(['--host'=>[$host], '--to'=>'review_decision', '--yes'=>true]), $command->getDisplay());
        self::assertCount(1, $this->gmailDeletions);
        self::assertSame([], $this->gmailReplacements);
        $run = $this->state($finding, 4, 'waiting', 'review_decision');
        self::assertContains('fixture_revision_change', array_column($run['history'], 'operation'));
        self::assertSame($old['details']['gmailDispatch'], $run['details']['deletedDraft']['gmailDispatch']);
        self::assertArrayNotHasKey('replaceOf', $run['details']);
        self::assertArrayNotHasKey('deleteRequest', $run['details']);
        self::assertNotSame($old['id'], $run['details']['gmailAttemptId']);
        self::assertSame('deleted_internal', $this->db->fetchOne('SELECT status FROM gmail_draft_follow_up WHERE attempt_id=?', [$old['id']]));
    }

    #[TestWith([false, false])]
    #[TestWith([true, false])]
    #[TestWith([false, true])]
    public function testGmailDeletionReconcileCompletesTheExactLedgerDeletion(bool $pending, bool $interrupted): void
    {
        $host = 'reconcile-deletion.example.org';
        $finding = $this->findingWithGmailDraft($host);
        $old = $this->state($finding, 5, 'done');
        if ($interrupted) {
            $this->db->update('disclosure_stage_run', ['state'=>'waiting','reason'=>'draft_removed'], ['id'=>$old['id']]);
            $this->db->update('gmail_draft_attempt', ['state'=>'verification_failed','error_code'=>'draft_removed'], ['attempt_id'=>$old['id']]);
            $this->db->update('gmail_draft_follow_up', ['status'=>'deleted'], ['attempt_id'=>$old['id']]);
            $run = $this->state($finding, 5, 'waiting', 'draft_removed');
        } else {
            self::assertSame(1, $this->queue->retryPilot('replace_draft', $this->queue->pilotRetryPreview('replace_draft', $host), $host));
            $run = $this->reviewReplacement($finding, different: true);
        }
        if ($pending) {
            $details = $run['details'] + ['deleteRequest'=>['to'=>'review_decision','leaseUntil'=>time()+100,'status'=>'replacing']];
            $this->db->update('disclosure_stage_run', ['details'=>ReportRoundCatalog::json($details)], ['id'=>$run['id']]);
            $this->db->update('gmail_draft_follow_up', ['status'=>'deleting'], ['attempt_id'=>$old['id']]);
        }
        $attempt = $this->db->fetchAssociative('SELECT * FROM gmail_draft_attempt WHERE attempt_id=?', [$old['id']]);
        self::assertNotFalse($attempt);
        $socket = APP_TEST_ROOT.'/deletion-'.bin2hex(random_bytes(4)).'.sock';
        $bridge = $this->startDeletionLedgerBridge($socket, $attempt, $interrupted);
        $command = new CommandTester(new \App\Command\StageGmailReconcileCommand($this->queue));
        $args = ['--host'=>$host, '--run-id'=>$run['id'], '--deletion'=>true];
        $before = $this->queue->current($finding->getId());
        try {
            self::assertTrue($bridge->waitUntil(static fn ($type, $output): bool => str_contains($output, 'READY')), $bridge->getErrorOutput());
            $this->gmailGateway = new UnixSocketGmailDraftGateway($socket);
            self::assertSame(0, $command->execute($args + ['--dry-run'=>true]), $command->getDisplay());
            $preview = json_decode($command->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame(['preview', $interrupted ? 'delete_readback_pending' : 'deleted_internal',
                $run['reason'], 'complete_internal_deletion', 'review_decision'],
                [$preview['status'],$preview['ledger_state'],$preview['stage_reason'],$preview['action'],$preview['target']]);
            self::assertSame($before, $this->queue->current($finding->getId()));

            self::assertSame(0, $command->execute($args + ['--yes'=>true]), $command->getDisplay());
            self::assertSame(0, $bridge->wait(), $bridge->getErrorOutput());
        } finally {
            $bridge->stop(0.1);
        }
        self::assertSame('deleted_internal', json_decode($command->getDisplay(), true, flags: JSON_THROW_ON_ERROR)['status']);
        $complete = $this->state($finding, 4, 'waiting', 'review_decision');
        self::assertSame('draft-1', $complete['details']['deletedDraft']['draftId']);
        self::assertSame($old['id'], $complete['details']['deletedDraft']['attemptId']);
        self::assertNotSame($old['id'], $complete['details']['gmailAttemptId']);
        self::assertArrayNotHasKey('deleteRequest', $complete['details']);
        self::assertArrayNotHasKey('replaceOf', $complete['details']);
        self::assertSame('deleted_internal', $this->db->fetchOne('SELECT state FROM gmail_draft_attempt WHERE attempt_id=?', [$old['id']]));
        self::assertSame('deleted_internal', $this->db->fetchOne('SELECT status FROM gmail_draft_follow_up WHERE attempt_id=?', [$old['id']]));
        self::assertSame(0, $command->execute($args + ['--yes'=>true]));
        self::assertSame('unchanged', json_decode($command->getDisplay(), true, flags: JSON_THROW_ON_ERROR)['status']);
        self::assertSame($complete, $this->queue->current($finding->getId()));
        self::assertSame([], $this->gmailDeletions);
    }

    public function testGmailDeletionReconcileRecordsSentTrackingFromTheBridge(): void
    {
        $host = 'reconcile-sent.example.org';
        $finding = $this->findingWithGmailDraft($host);
        $run = $this->state($finding, 5, 'done');
        $attempt = $this->db->fetchAssociative('SELECT * FROM gmail_draft_attempt WHERE attempt_id=?', [$run['id']]);
        self::assertNotFalse($attempt);
        $socket = APP_TEST_ROOT.'/deletion-'.bin2hex(random_bytes(4)).'.sock';
        $bridge = $this->startDeletionLedgerBridge($socket, $attempt, true, sent: true);
        $command = new CommandTester(new \App\Command\StageGmailReconcileCommand($this->queue));
        $args = ['--host'=>$host, '--run-id'=>$run['id'], '--deletion'=>true];
        try {
            self::assertTrue($bridge->waitUntil(static fn ($type, $output): bool => str_contains($output, 'READY')), $bridge->getErrorOutput());
            $this->gmailGateway = new UnixSocketGmailDraftGateway($socket);
            self::assertSame(0, $command->execute($args + ['--dry-run'=>true]), $command->getDisplay());
            self::assertSame('draft', $this->db->fetchOne('SELECT status FROM gmail_draft_follow_up WHERE attempt_id=?', [$run['id']]));
            self::assertSame(1, $command->execute($args + ['--yes'=>true]), $command->getDisplay());
            self::assertSame('draft_sent', json_decode($command->getDisplay(), true, flags: JSON_THROW_ON_ERROR)['status']);
            $gmail = new GmailDraftService($this->db, self::getContainer()->get(EmailPreparationService::class),
                $this->gmailGateway, $attempt['account'], tracking: $this->draftTracking());
            $retry = new CommandTester(new \App\Command\StageGmailDeleteConfirmedCommand($gmail));
            self::assertSame(1, $retry->execute(['--draft-id'=>$attempt['draft_id'], '--recipient'=>$attempt['recipient'],
                '--message-id'=>$attempt['message_id'], '--yes'=>true]), $retry->getDisplay());
            self::assertSame('draft_sent', json_decode($retry->getDisplay(), true, flags: JSON_THROW_ON_ERROR)['status']);
            self::assertSame(0, $bridge->wait(), $bridge->getErrorOutput());
        } finally {
            $bridge->stop(0.1);
        }
        $tracking = $this->db->fetchAssociative('SELECT status,sent_message_id,sent_match FROM gmail_draft_follow_up WHERE attempt_id=?', [$run['id']]);
        self::assertSame(['status'=>'sent','sent_message_id'=>$attempt['message_id'],'sent_match'=>'draft_message_id'], $tracking);
        self::assertSame($attempt['recipient'], $this->db->fetchOne("SELECT recipient FROM disclosure_activity WHERE id=? AND activity='reported'", [$run['id']]));
        self::assertSame('verified', $this->db->fetchOne('SELECT state FROM gmail_draft_attempt WHERE attempt_id=?', [$run['id']]));
        self::assertArrayNotHasKey('deletedDraft', $this->queue->current($finding->getId())['details']);
    }

    public function testGmailDeletionReconcileRequiresTheExactDraftIdToConfirmAnUnresolvedDeletion(): void
    {
        $host = 'reconcile-unresolved.example.org';
        $finding = $this->findingWithGmailDraft($host);
        $run = $this->state($finding, 5, 'done');
        $attempt = $this->db->fetchAssociative('SELECT * FROM gmail_draft_attempt WHERE attempt_id=?', [$run['id']]);
        self::assertNotFalse($attempt);
        $socket = APP_TEST_ROOT.'/deletion-'.bin2hex(random_bytes(4)).'.sock';
        $bridge = $this->startDeletionLedgerBridge($socket, $attempt, true, unresolved: true);
        $command = new CommandTester(new \App\Command\StageGmailReconcileCommand($this->queue));
        $args = ['--host'=>$host, '--run-id'=>$run['id'], '--deletion'=>true];
        $confirm = $args + ['--confirm-deleted'=>$attempt['draft_id']];
        $status = fn (): string => json_decode($command->getDisplay(), true, flags: JSON_THROW_ON_ERROR)['status'];
        $before = $this->queue->current($finding->getId());
        try {
            self::assertTrue($bridge->waitUntil(static fn ($type, $output): bool => str_contains($output, 'READY')), $bridge->getErrorOutput());
            $this->gmailGateway = new UnixSocketGmailDraftGateway($socket);
            self::assertSame(1, $command->execute($args + ['--yes'=>true]));
            self::assertSame('delete_tracking_unresolved', $status());
            self::assertSame(1, $command->execute($args + ['--confirm-deleted'=>'other-draft']));
            self::assertSame('gmail_attempt_changed', $status());
            self::assertSame(0, $command->execute($confirm + ['--dry-run'=>true]));
            self::assertSame('preview', $status());
            self::assertSame($before, $this->queue->current($finding->getId()));
            self::assertSame(0, $command->execute($confirm), $command->getDisplay());
            self::assertSame('deleted_internal', $status());
            self::assertSame(0, $bridge->wait(), $bridge->getErrorOutput());
        } finally {
            $bridge->stop(0.1);
        }
        $complete = $this->state($finding, 4, 'waiting', 'review_decision');
        self::assertSame($attempt['draft_id'], $complete['details']['deletedDraft']['draftId']);
        self::assertSame('deleted_internal', $this->db->fetchOne('SELECT status FROM gmail_draft_follow_up WHERE attempt_id=?', [$run['id']]));
        self::assertSame([], $this->gmailDeletions);
    }

    private function draftTracking(): GmailDraftTracking
    {
        $container = self::getContainer();
        return new GmailDraftTracking($this->db, $this->gmailGateway, $container->get(SettingsService::class),
            $container->get(DisclosureRecordService::class), 'reports@example.org');
    }

    private function startDeletionLedgerBridge(string $socket, array $attempt, bool $interrupted, bool $sent = false, bool $unresolved = false): Process
    {
        $script = <<<'PY'
import json, runpy, sys, time
from pathlib import Path
from types import SimpleNamespace

bridge = runpy.run_path(sys.argv[1])
socket_path = Path(sys.argv[2])
attempt = json.load(sys.stdin)
interrupted = sys.argv[3] != 'complete'
sent = sys.argv[3] == 'sent'
unresolved = sys.argv[3] == 'unresolved'
root = socket_path.with_suffix('.root')
(root / '.local').mkdir(parents=True)
readbacks = []

def read_draft(draft_id, *, raw=False):
    assert interrupted and draft_id == attempt['draft_id']
    readbacks.append(draft_id)

def read_message(message_id):
    assert message_id == attempt['message_id']
    if sent:
        return {"id": message_id, "internalDate": str(int(time.time() * 1000)), "threadId": "fixture-thread",
                "labelIds": ["SENT"], "payload": {"headers": [{"name": "From", "value": attempt['account']},
                                                             {"name": "To", "value": attempt['recipient']}]}}

def gmail_client():
    reader = SimpleNamespace(draft=read_draft, message=read_message, recipient_subject_ids=lambda *args: set())
    return SimpleNamespace(authenticate=lambda account: None, tracking=reader)

coordinator = bridge['Coordinator'](
    root, attempt['account'], socket_path.with_suffix('.ledger'),
    client_factory=gmail_client, helper_receipt_dir=socket_path.with_suffix('.helper'),
)
row = coordinator.ledger.reserve(attempt)
coordinator.ledger.update(row, 'verified', draft_id=attempt['draft_id'], message_id=attempt['message_id'])
coordinator.ledger.begin_confirmed_deletion(
    attempt['account'], attempt['draft_id'], attempt['message_id'], attempt['recipient'],
    coordinator._save_confirmed_delete_backup(b'fixture'),
)
if not sent and not unresolved:
    coordinator.ledger.dispatch_confirmed_deletion(attempt['account'], attempt['draft_id'])
if not interrupted:
    coordinator.ledger.finish_confirmed_deletion(attempt['account'], attempt['draft_id'])
with bridge['Server'](str(socket_path), bridge['Handler']) as server:
    server.coordinator = coordinator
    server.timeout = 5
    print('READY', flush=True)
    readback_requests = {1, 4} if unresolved else ({2} if interrupted else set())
    requests = 5 if unresolved else (4 if sent else (3 if interrupted else 2))
    for index in range(requests):
        server.handle_request()
        assert readbacks == [attempt['draft_id']] * sum(request <= index for request in readback_requests)
PY;
        $bridge = new Process(['python3', '-c', $script, dirname(__DIR__).'/bin/gmail-draft-bridge.py', $socket,
            $unresolved ? 'unresolved' : ($sent ? 'sent' : ($interrupted ? 'interrupted' : 'complete'))],
            input: json_encode($attempt + ['body'=>'Fixture body'], JSON_THROW_ON_ERROR), timeout: 12);
        $bridge->start();
        return $bridge;
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testGmailDeletionReconcileOnlyRestoresADraftAfterReadback(bool $exists): void
    {
        $host = 'draft-removed.example.org';
        $finding = $this->findingWithGmailDraft($host);
        $run = $this->state($finding, 5, 'done');
        $this->db->update('disclosure_stage_run', ['state'=>'waiting','reason'=>'draft_removed'], ['id'=>$run['id']]);
        $this->db->update('gmail_draft_attempt', ['state'=>'verification_failed','error_code'=>'draft_removed'], ['attempt_id'=>$run['id']]);
        $this->db->update('gmail_draft_follow_up', ['status'=>'deleted'], ['attempt_id'=>$run['id']]);
        $before = $this->state($finding, 5, 'waiting', 'draft_removed');
        $reads = [];
        $this->replacementReadback = static function (array $request) use ($run, $exists, &$reads): array {
            self::assertSame($run['id'], $request['attempt_id']);
            $reads[] = $request['verify_draft'];
            return !$exists && $request['verify_draft']
                ? ['ok'=>false, 'state'=>'rejected', 'error_code'=>'draft_missing']
                : ['ok'=>true, 'state'=>'verified', 'draft_id'=>'draft-1', 'message_id'=>'message-1'] + $request;
        };

        $delete = new CommandTester(new StageGmailDeleteCommand($this->queue));
        self::assertSame(0, $delete->execute(['--host'=>[$host, 'missing.example.org'], '--dry-run'=>true]));
        self::assertStringContainsString($host.'  draft_removed (use gmail-reconcile --deletion --run-id='.$run['id'], $delete->getDisplay());
        self::assertStringContainsString('missing.example.org  no_current_run', $delete->getDisplay());
        self::assertSame([], $reads);

        $command = new CommandTester(new \App\Command\StageGmailReconcileCommand($this->queue));
        $args = ['--host'=>$host, '--run-id'=>$run['id'], '--deletion'=>true];
        self::assertSame(0, $command->execute($args + ['--dry-run'=>true]), $command->getDisplay());
        $preview = json_decode($command->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['preview','verified','draft_removed','restore_verified_draft'],
            [$preview['status'],$preview['ledger_state'],$preview['stage_reason'],$preview['action']]);
        self::assertSame([false], $reads);
        self::assertSame($before, $this->queue->current($finding->getId()));

        self::assertSame($exists ? 0 : 1, $command->execute($args + ['--yes'=>true]), $command->getDisplay());
        self::assertSame($exists ? 'verified' : 'draft_missing', json_decode($command->getDisplay(), true, flags: JSON_THROW_ON_ERROR)['status']);
        self::assertSame([false,false,true], $reads);
        if ($exists) {
            $this->state($finding, 5, 'done');
            self::assertSame('verified', $this->db->fetchOne('SELECT state FROM gmail_draft_attempt WHERE attempt_id=?', [$run['id']]));
            self::assertSame('draft', $this->db->fetchOne('SELECT status FROM gmail_draft_follow_up WHERE attempt_id=?', [$run['id']]));
        } else {
            self::assertSame($before, $this->queue->current($finding->getId()));
        }
        self::assertSame([], $this->gmailDeletions);
    }

    public function testGmailDeletionReturnsToReviewAndCanCreateWithANewAttemptOnTheSameRun(): void
    {
        $this->migrate('20261127100000');
        $finding = $this->findingWithGmailDraft('delete-review.example.org');
        $old = $this->state($finding, 5, 'done');
        $id = $finding->getId();
        $this->queue->deleteGmailDraft($id, DisclosureStageQueue::revision($old), 'review_decision', origin: 'manual');
        $run = $this->state($finding, 4, 'waiting', 'review_decision');
        self::assertSame($old['details']['round'], $run['details']['round']);
        self::assertNotSame($old['id'], $run['details']['gmailAttemptId']);
        $this->queue->change($id, 'advance');
        $this->queue->once();
        $this->queue->once();
        $done = $this->state($finding, 5, 'done');
        self::assertSame($old['id'], $done['id']);
        self::assertSame(2, $this->gmailCalls);
        self::assertSame(['deleted_internal','verified'], $this->db->fetchFirstColumn('SELECT state FROM gmail_draft_attempt ORDER BY rowid'));
        self::assertSame('draft-2', $this->db->fetchOne('SELECT draft_id FROM gmail_draft_attempt WHERE attempt_id=?', [$done['details']['gmailAttemptId']]));
    }

    public function testGmailDeletionReconcileExplainsTheFreshAttemptAfterDeletion(): void
    {
        $this->migrate('20261127100000');
        $host = 'deletion-retry.example.org';
        $finding = $this->findingWithGmailDraft($host);
        $id = $finding->getId();
        $old = $this->state($finding, 5, 'done');
        $this->queue->deleteGmailDraft($id, DisclosureStageQueue::revision($old), 'review_decision', origin: 'manual');
        $review = $this->state($finding, 4, 'waiting', 'review_decision');
        $this->replacementReadback = static fn () => self::fail('An already recorded deletion needs no bridge readback.');
        $command = new CommandTester(new \App\Command\StageGmailReconcileCommand($this->queue));
        $args = ['--host'=>$host, '--run-id'=>$review['id'], '--deletion'=>true];

        self::assertSame(0, $command->execute($args + ['--yes'=>true]), $command->getDisplay());
        $result = json_decode($command->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('unchanged', $result['status']);
        self::assertStringContainsString('fresh Gmail attempt', $result['message']);
        self::assertSame($review, $this->queue->current($id));
        self::assertSame(1, $command->execute($args + ['--confirm-deleted'=>'other-draft']), $command->getDisplay());
        self::assertSame('gmail_attempt_changed', json_decode($command->getDisplay(), true, flags: JSON_THROW_ON_ERROR)['status']);

        $details = $review['details'];
        unset($details['deletedDraft']);
        $this->db->update('disclosure_stage_run', ['details'=>ReportRoundCatalog::json($details)], ['id'=>$review['id']]);
        self::assertSame(0, $command->execute($args + ['--yes'=>true]), $command->getDisplay());
        $result = json_decode($command->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('unchanged', $result['status']);
        self::assertStringContainsString('fresh Gmail attempt', $result['message']);
        $this->db->update('gmail_draft_attempt', ['safe_to_retry'=>0], ['attempt_id'=>$old['id']]);
        self::assertSame(1, $command->execute($args + ['--yes'=>true]), $command->getDisplay());
        self::assertSame('gmail_attempt_missing', json_decode($command->getDisplay(), true, flags: JSON_THROW_ON_ERROR)['status']);
        $this->db->update('gmail_draft_attempt', ['safe_to_retry'=>1], ['attempt_id'=>$old['id']]);
        $this->db->update('disclosure_stage_run', ['details'=>ReportRoundCatalog::json($review['details'])], ['id'=>$review['id']]);

        $this->queue->change($id, 'advance');
        $this->queue->once();
        $this->queue->once();
        $done = $this->state($finding, 5, 'done');
        self::assertSame($review['details']['gmailAttemptId'], $done['details']['gmailAttemptId']);
        self::assertSame(['deleted_internal','verified'], $this->db->fetchFirstColumn('SELECT state FROM gmail_draft_attempt ORDER BY rowid'));
    }

    public function testLedgerReconcileTurnsADeletedReplacementIntoAVerifiedCreate(): void
    {
        $this->migrate('20261127100000');
        $host = 'deleted-replacement.example.org';
        $finding = $this->findingWithGmailDraft($host);
        $old = $this->state($finding, 5, 'done');
        self::assertSame(1, $this->queue->retryPilot('replace_draft', $this->queue->pilotRetryPreview('replace_draft', $host), $host));
        $replacement = $this->reviewReplacement($finding, different: true);
        $this->db->update('gmail_draft_attempt', ['state'=>'uncertain', 'error_code'=>'gmail_changed_by_user'], ['attempt_id'=>$old['id']]);
        $this->replacementReadback = function (array $request) use ($old): array {
            self::assertFalse($this->db->isTransactionActive());
            self::assertSame($old['id'], $request['attempt_id']);
            self::assertFalse($request['verify_draft']);
            return ['ok'=>true, 'state'=>'deleted_internal', 'draft_id'=>'draft-1', 'message_id'=>'message-1',
                'deleted_at'=>time()] + $request;
        };
        $command = new CommandTester(new \App\Command\StageGmailReconcileCommand($this->queue));
        $args = ['--host'=>$host, '--run-id'=>$replacement['id'], '--deletion'=>true];
        self::assertSame(0, $command->execute($args), $command->getDisplay());
        self::assertSame('preview', json_decode($command->getDisplay(), true, flags: JSON_THROW_ON_ERROR)['status']);
        self::assertSame(0, $command->execute($args + ['--yes'=>true]), $command->getDisplay());
        $review = $this->state($finding, 4, 'waiting', 'review_decision');
        self::assertArrayNotHasKey('replaceOf', $review['details']);
        self::assertNotSame($old['id'], $review['details']['gmailAttemptId']);
        self::assertSame('gmail_reconcile_deletion', end($review['history'])['operation']);
        self::assertSame(1, $this->gmailCalls);

        $this->queue->change($finding->getId(), 'advance');
        $this->queue->once();
        $this->queue->once();
        $filed = $this->state($finding, 5, 'done');
        self::assertSame($review['details']['gmailAttemptId'], $filed['details']['gmailAttemptId']);
        self::assertSame('draft-2', $this->db->fetchOne('SELECT draft_id FROM gmail_draft_attempt WHERE attempt_id=?',
            [$filed['details']['gmailAttemptId']]));
        self::assertSame(2, $this->gmailCalls);
        self::assertSame([], $this->gmailReplacements);
        self::assertSame([], $this->gmailDeletions);
    }

    public function testLedgerReconcileMarksOnlyTheDeletedBundleMemberDraft(): void
    {
        $lead = $this->findingWithGmailDraft('bundle-lead.example.org');
        $memberHost = 'bundle-member.example.net';
        $member = $this->findingWithGmailDraft($memberHost);
        $leadRun = $this->state($lead, 5, 'done');
        $memberRun = $this->state($member, 5, 'done');
        $binding = ['attemptId'=>$memberRun['id'], 'draftId'=>'draft-2', 'messageId'=>'message-2',
            'contentSha256'=>$this->db->fetchOne('SELECT content_sha256 FROM gmail_draft_attempt WHERE attempt_id=?', [$memberRun['id']])];
        $this->db->update('disclosure_stage_run', ['state'=>'blocked', 'reason'=>'merged_into',
            'details'=>ReportRoundCatalog::json($memberRun['details'] + [
                'supersededDraft'=>$binding, 'mergedInto'=>['runId'=>$leadRun['id'], 'findingId'=>$lead->getId()],
            ])], ['id'=>$memberRun['id']]);
        $this->db->update('disclosure_stage_run', ['details'=>ReportRoundCatalog::json(array_replace($leadRun['details'], [
            'members'=>[$member->getId()=>$memberRun['basis']], 'supersededDrafts'=>[$member->getId()=>$binding],
        ]))], ['id'=>$leadRun['id']]);
        $this->replacementReadback = function (array $request) use ($memberRun): array {
            self::assertFalse($this->db->isTransactionActive());
            self::assertSame($memberRun['id'], $request['attempt_id']);
            self::assertFalse($request['verify_draft']);
            return ['ok'=>true, 'state'=>'deleted_internal', 'draft_id'=>'draft-2', 'message_id'=>'message-2',
                'deleted_at'=>time()] + $request;
        };
        $command = new CommandTester(new \App\Command\StageGmailReconcileCommand($this->queue));
        $args = ['--host'=>$memberHost, '--run-id'=>$memberRun['id'], '--deletion'=>true, '--yes'=>true];
        self::assertSame(0, $command->execute($args), $command->getDisplay());
        self::assertSame('deleted_internal', json_decode($command->getDisplay(), true, flags: JSON_THROW_ON_ERROR)['status']);
        $leadAfter = $this->state($lead, 5, 'done');
        self::assertSame([$member->getId()=>$memberRun['basis']], $leadAfter['details']['members']);
        self::assertArrayNotHasKey('supersededDrafts', $leadAfter['details']);
        self::assertSame('draft-2', $leadAfter['details']['deletedMemberDrafts'][$member->getId()]['draftId']);
        self::assertSame('gmail_member_draft_removed', end($leadAfter['history'])['operation']);
        $source = DisclosureStageQueue::decode($this->db->fetchAssociative('SELECT * FROM disclosure_stage_run WHERE id=?', [$memberRun['id']]));
        self::assertSame('merged_into', $source['reason']);
        self::assertSame('draft-2', $source['details']['deletedDraft']['draftId']);
        self::assertArrayNotHasKey('gmailDispatch', $source['details']);
        self::assertSame(['verified','deleted_internal'], $this->db->fetchFirstColumn('SELECT state FROM gmail_draft_attempt ORDER BY rowid'));
        self::assertSame(0, $command->execute($args), $command->getDisplay());
        self::assertSame('unchanged', json_decode($command->getDisplay(), true, flags: JSON_THROW_ON_ERROR)['status']);
        self::assertSame([], $this->gmailDeletions);
    }

    public function testUnsettledGmailStatusBlocksStageDeleteRedraftAndReplacement(): void
    {
        $finding = $this->findingWithGmailDraft('unsettled.example.org');
        $host = $finding->getDomain()->getHostname();
        $run = $this->state($finding, 5, 'done');
        $key = ['attempt_id'=>$run['id']];
        $command = new CommandTester(new StageGmailDeleteCommand($this->queue));
        foreach (GmailDraftTracking::UNSETTLED as $status) {
            $this->db->update('gmail_draft_follow_up', ['status'=>$status], $key);
            self::assertSame([], $this->queue->pilotRetryPreview('replace_draft', $host));
            self::assertSame(0, $command->execute(['--host'=>[$host],'--yes'=>true], ['interactive'=>false]));
            self::assertStringContainsString('gmail_status_unresolved', $command->getDisplay());
        }
        self::assertSame([], $this->gmailDeletions);
        $this->db->update('gmail_draft_follow_up', ['status'=>'missing'], $key);
        $this->db->update('gmail_draft_attempt', ['state'=>'verification_failed','error_code'=>'draft_removed'], $key);
        $this->db->update('disclosure_stage_run', ['state'=>'waiting','reason'=>'draft_removed'], ['id'=>$run['id']]);
        $this->gmailGateway->expects(self::once())->method('track')->willReturnCallback(static fn (array $request): array =>
            ['ok'=>true,'state'=>'exists','draft_id'=>'draft-1'] + $request);
        $container = self::getContainer();
        $tracking = new GmailDraftTracking($this->db, $this->gmailGateway, $container->get(SettingsService::class),
            $container->get(DisclosureRecordService::class), 'reports@example.org');
        self::assertSame('draft', $tracking->resync($run['id'], 'missing'));
        $this->state($finding, 5, 'done');
        $preview = $this->queue->pilotRetryPreview('replace_draft', $host);
        self::assertSame(1, $this->queue->retryPilot('replace_draft', $preview, $host));
        $ready = $this->reviewReplacement($finding, different: true);
        $ready['details']['budgetId'] = self::getContainer()->get(DisclosureBudget::class)->create(25000000);
        $this->db->update('disclosure_stage_run', ['details'=>ReportRoundCatalog::json($ready['details'])], ['id'=>$ready['id']]);
        self::assertSame([$ready['id']], array_keys($this->queue->pilotRetryPreview('redraft', $host)));
        self::assertTrue($this->queue->gmailReplacementPreview([$host])[0]['eligible']);
        $this->db->update('gmail_draft_follow_up', ['status'=>'unresolved'], $key);
        self::assertSame([], $this->queue->pilotRetryPreview('redraft', $host));
        self::assertFalse($this->queue->gmailReplacementPreview([$host])[0]['eligible']);
        self::assertSame([], $this->gmailReplacements);
    }

    private function findingWithGmailDraft(string $host, ?string $mailbox = null): Finding
    {
        $container = self::getContainer();
        $container->get(SettingsService::class)->save(['ai.round.writer'=>'dry-run','ai.round.reviewer'=>'dry-run']);
        $worker = $container->get(ReportRoundWorker::class);
        $finding = $this->finding($host);
        $this->contacts = [['channel'=>'email','value'=>$mailbox ?? 'security@'.$host]];
        $this->queue->enqueue($finding, 5, ['gmail_mode'=>'auto']);
        $this->stepResearch();
        $this->queue->once();
        $this->queue->once();
        self::assertNotNull($worker->once());
        $this->queue->once();
        $this->queue->once();
        $this->approveDisclosureReview($worker);
        $this->queue->once();
        $this->queue->once();
        $this->state($finding, 5, 'done');
        return $finding;
    }

    private function seedHistoricalRejection(array $run): string
    {
        $hash = hash('sha256', 'Previously rejected fixture');
        $event = ['source'=>'external_audit', 'verdict'=>'fix', 'auditVersion'=>6, 'contentSha256'=>$hash];
        $this->db->update('disclosure_stage_run', [
            'history'=>ReportRoundCatalog::json([...$run['history'], [
                'stage'=>$run['stage'], 'state'=>$run['state'], 'target'=>$run['target'], 'reason'=>$run['reason'],
                'at'=>time(), 'reviewDecision'=>$event,
            ]]),
        ], ['id'=>$run['id']]);
        return $hash;
    }

    private function reviewReplacement(Finding $finding, bool $different, string $reason = 'replace_ready',
        string $opening = 'New independently reviewed opening.'): array
    {
        $worker = self::getContainer()->get(ReportRoundWorker::class);
        $run = $this->state($finding, 3, 'running');
        $old = json_decode($this->db->fetchOne('SELECT result FROM ai_text_job WHERE id=?', [$run['details']['redraftOf']]), true);
        $this->queue->once();
        $writer = $worker->claim();
        self::assertNotNull($writer);
        self::assertSame('writer', $writer['kind']);
        if ($different) $old['opening'] = $opening;
        $worker->finish($writer, ['state'=>'done','result'=>$old,'usage'=>['input'=>100,'output'=>20,'cached'=>null]]);
        $this->queue->once();
        $this->queue->once();
        $this->approveDisclosureReview($worker, 1 + count($run['details']['members'] ?? []));
        $this->queue->once();
        return $this->state($finding, 4, 'waiting', $reason);
    }

    private function approveDisclosureReview(ReportRoundWorker $worker, int $members = 1): void
    {
        $review = $worker->claim();
        self::assertNotNull($review);
        self::assertSame('review', $review['kind']);
        $worker->finish($review, ['state'=>'done','result'=>['verdict'=>'approved','feedback'=>'Fixture passed.',
            'checks'=>array_fill_keys(ReportRoundAdapter::DISCLOSURE_CHECKS, true),'coverage'=>array_fill(0, $members, true),'openPoints'=>[]],
            'usage'=>['input'=>100,'output'=>20,'cached'=>null]]);
    }

    public function testAnUnchangedRevisionStopsAtTheDecisionInsteadOfAnotherReview(): void
    {
        self::getContainer()->get(SettingsService::class)->save(['ai.round.writer'=>'dry-run','ai.round.reviewer'=>'dry-run','stages.review_revisions'=>'4']);
        $worker = self::getContainer()->get(ReportRoundWorker::class);
        $finding = $this->finding('review-loop.example.org');
        $this->contacts = [['channel'=>'email','value'=>'security@review-loop.example.org']];
        $this->queue->enqueue($finding, 5, ['gmail_mode'=>'batch']);
        $this->stepResearch();
        $this->queue->once();
        $this->queue->once();
        self::assertNotNull($worker->once());
        $this->queue->once();
        $this->queue->once();
        $usage = ['input'=>100,'output'=>20,'cached'=>null];
        $objection = ['verdict'=>'changes_requested','feedback'=>'style_matches_examples: add the path.',
            'checks'=>['style_matches_examples'=>false] + array_fill_keys(ReportRoundAdapter::DISCLOSURE_CHECKS, true),'coverage'=>[true],'openPoints'=>['Add the path.']];
        $claim = $worker->claim();
        $worker->finish($claim, ['state'=>'done','result'=>$objection,'usage'=>$usage]);
        $this->queue->once();
        $revision = $worker->claim();
        $worker->finish($revision, ['state'=>'done','result'=>$revision['input']['draft'],'usage'=>$usage]);
        $this->queue->once();
        $run = $this->state($finding, 4, 'waiting', 'review_decision');
        self::assertSame('revision_unchanged', $run['details']['reviewNote']);
        self::assertNull($worker->claim(), 'No second review of the same text.');
    }

    public function testChangesRequestedByTheFullReviewGoBackToTheWriterUpToTheSettingBeforeADecision(): void
    {
        self::getContainer()->get(SettingsService::class)->save(['ai.round.writer'=>'dry-run','ai.round.reviewer'=>'dry-run','stages.review_revisions'=>'2']);
        $worker = self::getContainer()->get(ReportRoundWorker::class);
        $finding = $this->finding('review-revise.example.org');
        $this->contacts = [['channel'=>'email','value'=>'security@review-revise.example.org']];
        $this->queue->enqueue($finding, 5, ['gmail_mode'=>'batch']);
        $this->stepResearch();
        $this->queue->once(); // contact choice
        $this->queue->once(); // writer enqueue
        self::assertNotNull($worker->once());
        $this->queue->once(); // writer done
        $this->queue->once(); // reviewer enqueue
        $usage = ['input'=>100,'output'=>20,'cached'=>null];
        $checks = array_fill_keys(ReportRoundAdapter::DISCLOSURE_CHECKS, true);
        $objection = ['verdict'=>'changes_requested','feedback'=>'function_not_record_path: "/thought/5937" names a record.',
            'checks'=>['function_not_record_path'=>false] + $checks,'coverage'=>[true],'openPoints'=>['Describe the page instead of its ID path.']];
        $writers = [];
        for ($round = 0; $round < 2; ++$round) {
            $claim = $worker->claim();
            self::assertSame('review', $claim['kind']);
            $worker->finish($claim, ['state'=>'done','result'=>$objection,'usage'=>$usage]);
            $this->queue->once(); // objection: revision requested
            $revising = $this->state($finding, 4, 'running');
            self::assertSame($revising['details']['writer'], $revising['details']['autoRevision']);
            self::assertArrayNotHasKey('review', $revising['details']);
            $writers[] = $revising['details']['writer'];
            self::assertNull($this->queue->once(), 'The revision has not been written yet.');
            $revision = $worker->claim();
            self::assertSame('revision', $revision['kind']);
            self::assertSame('changes_requested', $revision['input']['review']['verdict']);
            $changed = $revision['input']['draft'];
            $changed['opening'] = 'Revised opening '.$round.'.';
            $worker->finish($revision, ['state'=>'done','result'=>$changed,'usage'=>$usage]);
            $this->queue->once(); // reviewer enqueue for the revision
        }
        self::assertCount(2, array_unique($writers));
        $claim = $worker->claim();
        $worker->finish($claim, ['state'=>'done','result'=>$objection,'usage'=>$usage]);
        $this->queue->once();
        $waiting = $this->state($finding, 4, 'waiting', 'review_unresolved');
        self::assertCount(2, $waiting['details']['autoRevisions'], 'A third objection waits for the operator with its own reason.');
    }

    public function testReviewWithoutVerdictBlocksAsFailedAndContinueRequestsANewReview(): void
    {
        self::getContainer()->get(SettingsService::class)->save(['ai.round.writer'=>'dry-run','ai.round.reviewer'=>'dry-run']);
        $worker = self::getContainer()->get(ReportRoundWorker::class);
        $finding = $this->finding('review-retry.example.org');
        $this->contacts = [['channel'=>'email','value'=>'security@review-retry.example.org']];
        $this->queue->enqueue($finding, 5, ['gmail_mode'=>'batch']);
        $this->stepResearch();
        $this->queue->once(); // contact choice
        $this->queue->once(); // writer enqueue
        self::assertNotNull($worker->once());
        $this->queue->once(); // writer done
        $this->queue->once(); // reviewer enqueue
        $usage = ['input'=>100,'output'=>20,'cached'=>null];
        $approved = ['verdict'=>'approved','feedback'=>'Fixture passed.',
            'checks'=>array_fill_keys(ReportRoundAdapter::DISCLOSURE_CHECKS, true),'coverage'=>[true],'openPoints'=>[]];

        foreach (['refused', 'invalid_output'] as $failure) {
            $claim = $worker->claim();
            self::assertNotNull($claim);
            $worker->finish($claim, ['state'=>$failure, 'usage'=>$usage]);
            $this->queue->once();
            $failed = $this->state($finding, 4, 'blocked', 'review_failed');
            self::assertSame($claim['id'], $failed['details']['review']);
            self::assertContains('advance', DisclosureStageQueue::actions($failed));
            $this->queue->change($finding->getId(), 'advance', revision: DisclosureStageQueue::revision($failed));
            $retry = $this->state($finding, 4, 'running');
            self::assertSame($claim['id'], $retry['details']['reviewRetry']);
            self::assertArrayNotHasKey('review', $retry['details']);
            $this->queue->once(); // a fresh review job for the same draft
            self::assertNotSame($claim['id'], $this->state($finding, 4, 'running')['details']['review']);
        }
        $claim = $worker->claim();
        $worker->finish($claim, ['state'=>'done', 'result'=>$approved, 'usage'=>$usage]);
        $this->queue->once();
        $this->queue->once();
        $this->state($finding, 5, 'waiting', 'gmail_ready');
        self::assertSame(3, (int)$this->db->fetchOne("SELECT COUNT(*) FROM ai_text_job WHERE kind='review'"));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testReviewProbeReportsBothAttemptsWithoutUnvalidatedText(bool $mask): void
    {
        $container = self::getContainer();
        $profiles = $this->installTechnicalSlotProfile();
        $id = $profiles->defaultSelection()['id'];
        $slot = 'Synthetic probe cause paragraph.';
        $profiles->setTechnicalSlot($id, 'xss_cause', 'en', $slot, false);
        $container->get(SettingsService::class)->save(['ai.round.writer'=>'dry-run']);
        $host = 'probe-review.example.org';
        $finding = $this->finding($host, path:'/fixture?s=%22marker%22');
        $this->contacts = [['channel'=>'email', 'value'=>'security@'.$host]];
        $this->queue->enqueue($finding, 3);
        $this->stepResearch();
        $this->queue->once();
        $this->queue->once();
        self::assertSame('done', $container->get(ReportRoundWorker::class)->once()['state']);
        $details = $this->queue->current($finding->getId())['details'];
        $draft = $container->get(CaseEmailQueue::class)->draft($finding, $details['round'], $details['writer']);
        $poc = $finding->getPocUrl();
        $expectedBody = $mask ? str_replace($poc, 'https://'.$host.'/fixture?s=[XSS-test-pattern-removed]', $draft['body']) : $draft['body'];
        self::assertSame(!$mask, str_contains($expectedBody, $poc));

        $store = $container->get(AiConnectionStore::class);
        $model = 'gpt-6.2-sol';
        $store->connect('openai', 'fixture-probe-key', models:[$model], role:'reviewer');
        $store->assign('openai', $model, ['reviewer'], null,
            ['source'=>'Fixture','checked'=>'2026-11-26','currency'=>'USD','input'=>1000,'cached'=>1000,'output'=>1000],
            1000000, $store->connections()['openai']['generation']);
        $calls = 0;
        $http = new MockHttpClient(static function ($method, $url, $options) use ($model, &$calls, $id, $slot, $expectedBody): MockResponse {
            $messages = json_decode($options['body'], true, flags: JSON_THROW_ON_ERROR)['messages'];
            $instruction = $messages[0]['content'];
            $input = json_decode($messages[1]['content'], true, flags: JSON_THROW_ON_ERROR);
            self::assertArrayNotHasKey('slot_check', $input);
            self::assertArrayNotHasKey('slot_check_body', $input);
            self::assertStringNotContainsString($id, $messages[1]['content']);
            self::assertStringNotContainsString(hash('sha256', $slot), $messages[1]['content']);
            self::assertStringContainsString($slot, $input['disclosure']['body']);
            self::assertSame($expectedBody, $input['disclosure']['body']);
            $result = ['verdict'=>'approved', 'feedback'=>'Unvalidated fixture text',
                'checks'=>array_fill_keys(ReportRoundAdapter::DISCLOSURE_CHECKS, true), 'openPoints'=>[]];
            if (++$calls === 2) {
                self::assertStringContainsString('Include the required field "coverage".', $instruction);
                $result['coverage'] = [true];
                $result['feedback'] = '';
            }
            return new MockResponse(ReportRoundCatalog::json([
                'model'=>$model, 'choices'=>[['finish_reason'=>'stop','message'=>['role'=>'assistant',
                    'content'=>"```json\n".ReportRoundCatalog::json($result)."\n```"]]],
                'usage'=>['prompt_tokens'=>20, 'completion_tokens'=>10],
            ]));
        });
        $command = new DisclosureReviewProbeCommand($this->db, $container->get(FindingRepository::class), $container->get(CaseEmailQueue::class),
            $container->get(ReportRoundCatalog::class), new ReportRoundAdapter($http, setup:$store, publicClient:$http, budgets:$container->get(DisclosureBudget::class)),
            $container->get(\App\Service\ReportWritingStyle::class));
        $tester = new CommandTester($command);
        $options = ['--host'=>$host, '--route'=>[AiConnectionStore::profileId('openai', $model)], '--mask'=>$mask];
        self::assertSame(0, $tester->execute($options));
        $display = $tester->getDisplay();
        self::assertStringNotContainsString('Unvalidated fixture text', $display);
        $outcome = json_decode($display, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('done', $outcome['state']);
        self::assertSame(['invalid_output', 'done'], array_column($outcome['attempts'], 'state'));
        self::assertSame('missing_field:coverage', $outcome['attempts'][0]['invalid_reason']);
        self::assertSame('json_in_fence', $outcome['output_format']);
        self::assertTrue($outcome['slot_check']['slots']['xss_cause']['present']);
        self::assertSame($mask ? 'before_masking' : null, $outcome['slot_check_body'] ?? null);
        if ($mask) {
            self::assertSame(0, $tester->execute($options + ['--show-input'=>true]));
            $display = $tester->getDisplay();
            $shown = json_decode(substr($display, strpos($display, "\n{") + 1), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame($expectedBody, $shown['disclosure']['body']);
            self::assertSame('before_masking', $shown['slot_check_body']);
            self::assertSame($outcome['slot_check'], $shown['slot_check']);
        }

        $profiles->setTechnicalSlot($id, 'xss_cause', 'en', 'Synthetic changed probe cause.', false);
        self::assertSame(1, $tester->execute($options));
        self::assertStringContainsString('config_changed', $tester->getDisplay());
        self::assertSame(2, $http->getRequestsCount());
        self::assertSame(60, $outcome['microusd']);
        self::assertSame([30, 30], $this->db->fetchFirstColumn("SELECT charged FROM disclosure_spend WHERE provider='openai' ORDER BY rowid"));
        self::assertSame(2, $calls);
    }

    public function testSyntheticReportBenchmarkSeparatesRolesAndRequiresAnExactTariffAndBudget(): void
    {
        $container = self::getContainer();
        $store = $container->get(AiConnectionStore::class);
        $model = 'fixture-benchmark';
        $store->connect('openai', 'fixture-benchmark-key', models:[$model], role:'writer');
        $database = $this->createMock(Connection::class);
        $database->expects(self::never())->method('fetchAssociative');
        $sent = [];
        $drafts = [
            'de'=>['subject'=>'Hinweis', 'opening'=>'Ich schreibe wegen der Seite.', 'closing'=>'Für Rückfragen stehe ich zur Verfügung.'],
            'en'=>['subject'=>'Operator notice', 'opening'=>'I am writing about the page.', 'closing'=>'I can clarify if needed.'],
        ];
        $http = new MockHttpClient(static function ($method, $url, $options) use ($model, $drafts, &$sent): MockResponse {
            $sent[] = $messages = json_decode($options['body'], true, flags: JSON_THROW_ON_ERROR)['messages'];
            $language = json_decode($messages[1]['content'], true, flags: JSON_THROW_ON_ERROR)['language'];
            $draft = $drafts[$language];
            if (count($sent) === 1) $draft['closing'] = 'Happy Holidays!';
            $content = ReportRoundCatalog::json($draft);
            return new MockResponse(ReportRoundCatalog::json(['model'=>$model, 'choices'=>[
                ['finish_reason'=>'stop', 'message'=>['role'=>'assistant', 'content'=>$content]],
            ]]));
        });
        $command = new DisclosureReviewProbeCommand($database, $container->get(FindingRepository::class), $container->get(CaseEmailQueue::class),
            $container->get(ReportRoundCatalog::class), new ReportRoundAdapter($http, setup:$store, publicClient:$http),
            $container->get(ReportWritingStyle::class));
        $tester = new CommandTester($command);
        $base = ['--synthetic'=>true];
        $plans = [];
        foreach (['writer', 'reviewer'] as $role) {
            self::assertSame(0, $tester->execute($base + ['--role'=>$role, '--show-input'=>true]));
            $plans[$role] = json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
            self::assertCount(8, $plans[$role]['cases']);
            self::assertSame(['de'=>4, 'en'=>4], array_count_values(array_column($plans[$role]['cases'], 'language')));
        }
        $cases = json_decode(file_get_contents(__DIR__.'/Fixtures/report-benchmark-v1.json'), true, flags: JSON_THROW_ON_ERROR);
        foreach (['de', 'en'] as $language) {
            $inLanguage = array_filter($cases, static fn (array $case): bool => $case['language'] === $language);
            $counts = array_count_values(array_column($inLanguage, 'expected_verdict'));
            ksort($counts);
            self::assertSame(['approved'=>2, 'changes_requested'=>2], $counts);
        }
        foreach ($plans['writer']['cases'] as $case => $writer) {
            self::assertSame(['language', 'facts'], array_keys($writer));
            self::assertSame(['language', 'facts', 'disclosure'], array_keys($plans['reviewer']['cases'][$case]));
            self::assertSame($cases[$case]['review_draft']['body'], $plans['reviewer']['cases'][$case]['disclosure']['body']);
        }
        self::assertSame(2, $tester->execute($base + ['--host'=>'actual.invalid', '--show-input'=>true]));
        self::assertSame(2, $tester->execute(['--max-usd'=>'1.00']));
        $run = $base + ['--role'=>'writer', '--route'=>[AiConnectionStore::profileId('openai', $model)]];
        self::assertSame(2, $tester->execute($run + ['--max-usd'=>'1.00']));
        $store->assign('openai', $model, ['writer'], 'private fixture style that must never be sent',
            ['source'=>'Fixture','checked'=>'2026-11-26','currency'=>'USD','input'=>1000,'cached'=>1000,'output'=>1000],
            1000000, $store->connections()['openai']['generation']);
        self::assertSame(2, $tester->execute($run + ['--max-usd'=>'0.001']));
        self::assertSame([], $sent);
        self::assertSame(0, $tester->execute($run + ['--max-usd'=>'1.00']));
        $rows = array_map(static fn (string $row): array => json_decode($row, true, flags: JSON_THROW_ON_ERROR),
            explode("\n", trim($tester->getDisplay())));
        self::assertSame(array_keys($cases), array_column($rows, 'case'));
        self::assertSame(['invalid_output', 'done'], array_column($rows[0]['attempts'], 'state'));
        self::assertSame('writer_sign_off', $rows[0]['attempts'][0]['invalid_reason']);
        self::assertSame($drafts[$cases[$rows[0]['case']]['language']], $rows[0]['result']);
        self::assertStringNotContainsString('Happy Holidays!', $tester->getDisplay());
        self::assertCount(9, $sent);
        self::assertSame($sent[0][1], $sent[1][1]);
        self::assertSame($plans['writer']['instruction'], $sent[0][0]['content']);
        self::assertStringStartsWith($plans['writer']['instruction']."\nCorrection: ", $sent[1][0]['content']);
        self::assertSame(array_column($plans['writer']['cases'], 'facts'), array_map(
            static fn (array $messages): array => json_decode($messages[1]['content'], true, flags: JSON_THROW_ON_ERROR)['facts'],
            [$sent[0], ...array_slice($sent, 2)],
        ));
    }

    public function testSyntheticBenchmarkResolvesUnassignedModelsAndOnlyAllowsProtectedPlansAtZeroCost(): void
    {
        $container = self::getContainer();
        $store = $container->get(AiConnectionStore::class);
        $paid = 'fixture-benchmark-paid';
        $plan = 'fixture-benchmark-plan';
        $store->connect('openai', 'fixture-paid-key', models:[$paid]);
        $store->saveModelPrices('openai', [$paid=>['source'=>'Fixture','checked'=>'2026-11-26','currency'=>'USD',
            'input'=>1000,'cached'=>1000,'output'=>1000]]);
        $store->connect('zaicoding', 'fixture-coding-key', models:[$plan], confirmSubscription:true);
        $store->connect('nanogpt', 'fixture-nanogpt-key', models:[$paid]);
        $store->assign('nanogpt', $paid, ['writer'], null, ['source'=>'Fixture','checked'=>'2026-11-26','currency'=>'USD',
            'input'=>0,'cached'=>0,'output'=>0], null, $store->connections()['nanogpt']['generation'], billing:'metered');
        $store->connect('synthetic', 'fixture-synthetic-key', models:[$plan]);
        $store->setModelPlan('synthetic', $plan, true, $store->connections()['synthetic']['assignmentRevision'], confirmSubscription:true);
        $catalog = APP_TEST_ROOT.'/benchmark-catalog.json';
        file_put_contents($catalog, ReportRoundCatalog::json(['parallel'=>1,'budgetMicroUsd'=>1000000,
            'connections'=>['free-claim'=>['protocol'=>'chat-completions','enabled'=>true,
                'endpoint'=>'https://api.nano-gpt.com/api/v1/chat/completions','billing'=>'free','host'=>'fixture','region'=>'fixture','parallel'=>1]],
            'profiles'=>['free-claim'=>['connection'=>'free-claim','model'=>$paid,'origin'=>'fixture','roles'=>['writer'],
                'context'=>8192,'output'=>2048,'price'=>['source'=>'Fixture','checked'=>'2026-11-26','currency'=>'USD','input'=>0,'cached'=>0,'output'=>0]]],
        ]));
        $profiles = new ReportRoundCatalog($catalog, $store);
        self::assertArrayNotHasKey(AiConnectionStore::profileId('openai', $paid), $profiles->read()['profiles']);
        $http = new MockHttpClient(static function ($method, $url, $options) use ($plan): MockResponse {
            self::assertSame(AiConnectionStore::PRESETS['zaicoding']['base'].'/chat/completions', $url);
            $request = json_decode($options['body'], true, flags: JSON_THROW_ON_ERROR);
            self::assertSame($plan, $request['model']);
            $language = json_decode($request['messages'][1]['content'], true, flags: JSON_THROW_ON_ERROR)['language'];
            $draft = $language === 'de'
                ? ['subject'=>'Hinweis', 'opening'=>'Ich schreibe wegen der Seite.', 'closing'=>'Für Rückfragen stehe ich zur Verfügung.']
                : ['subject'=>'Operator notice', 'opening'=>'I am writing about the page.', 'closing'=>'I can clarify if needed.'];
            return new MockResponse(ReportRoundCatalog::json(['model'=>$plan, 'choices'=>[
                ['finish_reason'=>'stop', 'message'=>['role'=>'assistant', 'content'=>ReportRoundCatalog::json($draft)]],
            ]]));
        });
        $command = new DisclosureReviewProbeCommand($this->createMock(Connection::class), $container->get(FindingRepository::class),
            $container->get(CaseEmailQueue::class), $profiles, new ReportRoundAdapter($http, setup:$store, publicClient:$http),
            $container->get(ReportWritingStyle::class), $store);
        $tester = new CommandTester($command);
        $base = ['--synthetic'=>true, '--role'=>'writer'];
        self::assertSame(0, $tester->execute($base + ['--plan'=>true, '--model'=>['openai='.$paid]]));
        $summary = json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(131072, $summary['maxMicrousd']);
        self::assertSame(2, $tester->execute($base + ['--model'=>['openai='.$paid], '--max-usd'=>'0']));
        self::assertSame(2, $tester->execute($base + ['--model'=>['nanogpt='.$paid], '--max-usd'=>'0']));
        self::assertStringContainsString('cannot authorize a metered route', $tester->getDisplay());
        self::assertSame(2, $tester->execute($base + ['--model'=>['nanogpt='.$paid], '--max-usd'=>'1']));
        self::assertStringContainsString('configured model tariff', $tester->getDisplay());
        self::assertSame(2, $tester->execute($base + ['--route'=>['free-claim'], '--max-usd'=>'0']));
        self::assertStringContainsString('cannot verify', $tester->getDisplay());
        self::assertSame(2, $tester->execute($base + ['--model'=>['synthetic='.$plan], '--max-usd'=>'0']));
        self::assertStringContainsString('no app-verifiable protection', $tester->getDisplay());
        self::assertSame(0, $http->getRequestsCount());
        self::assertSame(0, $tester->execute($base + ['--model'=>['zaicoding='.$plan], '--max-usd'=>'0']));
        self::assertSame(8, $http->getRequestsCount());
        $rows = array_map(static fn (string $row): array => json_decode($row, true, flags: JSON_THROW_ON_ERROR),
            explode("\n", trim($tester->getDisplay())));
        self::assertSame(array_fill(0, 8, 'done'), array_column($rows, 'state'));
        self::assertSame(array_fill(0, 8, 0), array_column($rows, 'charge_microusd'));
        self::assertSame(array_fill(0, 8, null), array_column($rows, 'microusd'));
    }

    public function testProvenOperatorMembersShareOneDraftAndAnIndependentContactGate(): void
    {
        $container = self::getContainer();
        $directory = $container->get(OperatorDirectory::class);
        $fixture = new OperatorFixture();
        $operator = $fixture->operator($directory, 'fixture-operator', 'example.org');
        $directory->recordHost($operator, 'operator', $fixture->evidence('shop.example.org', 'second website'));
        $lead = $this->finding('example.org');
        $member = $this->finding('shop.example.org');
        $contact = $container->get(ContactRouteService::class);
        $choice = ['mode'=>'manual','revision'=>'none','channel'=>'email','destination'=>'security@example.org'];
        $contact->save($lead, $choice);
        $container->get(SettingsService::class)->save(['ai.round.writer'=>'dry-run']);
        $run = $this->queue->enqueue($lead, 3);
        self::assertSame($run['id'], $this->queue->enqueue($member, 3)['id']);
        $this->queue->once();
        $this->queue->once();
        $this->state($member, 2, 'waiting', 'bundle_contact');
        $contact->save($member, $choice);
        $this->queue->change($member->getId(), 'advance');
        $this->queue->once();
        $this->queue->once();
        $container->get(ReportRoundWorker::class)->once();
        $this->queue->once();
        $draft = $this->state($member, 3, 'done')['details'];
        $body = $container->get(CaseEmailQueue::class)->draft($lead, $draft['round'], $draft['writer'])['body'];
        self::assertStringContainsString('https://example.org/fixture?s=marker', $body);
        self::assertStringContainsString('https://shop.example.org/fixture?s=marker', $body);
        self::assertSame(1, (int)$this->db->fetchOne('SELECT COUNT(*) FROM ai_text_round'));
        self::assertSame(1, (int)$this->db->fetchOne("SELECT COUNT(*) FROM pipeline_claim WHERE resource_key=? AND released_at IS NULL", ['finding:'.$member->getId()]));
    }

    #[TestWith([3, 'writer', false])]
    #[TestWith([4, 'review', false])]
    #[TestWith([3, 'writer', true])]
    #[TestWith([4, 'review', true])]
    public function testIneligibleBundleMemberBlocksTheWaitingChildAndReleasesClaims(int $stage, string $kind, bool $separateWriter): void
    {
        $container = self::getContainer();
        $directory = $container->get(OperatorDirectory::class);
        $fixture = new OperatorFixture();
        $operator = $fixture->operator($directory, 'removed-member-operator', 'example.org');
        $directory->recordHost($operator, 'operator', $fixture->evidence('shop.example.org', 'second website'));
        $lead = $this->finding('example.org');
        $member = $this->finding('shop.example.org');
        $contact = $container->get(ContactRouteService::class);
        $choice = ['mode'=>'manual','revision'=>'none','channel'=>'email','destination'=>'security@example.org'];
        $contact->save($lead, $choice);
        $contact->save($member, $choice);
        $container->get(SettingsService::class)->save(['ai.round.writer'=>'dry-run', 'ai.round.reviewer'=>'dry-run']);
        $run = $this->queue->enqueue($lead, $stage);
        self::assertSame($run['id'], $this->queue->enqueue($member, $stage)['id']);
        for ($step = 0; $step < 3; ++$step) $this->queue->once();
        $worker = $container->get(ReportRoundWorker::class);
        if ($stage === 4) {
            self::assertSame('done', $worker->once()['state']);
            $this->queue->once();
            $this->queue->once();
        }
        $job = $this->state($lead, $stage, 'running')['details'][$kind];
        self::assertSame('queued', $this->db->fetchOne('SELECT state FROM ai_text_job WHERE id=?', [$job]));
        self::assertGreaterThan(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM pipeline_claim WHERE item_id=? AND released_at IS NULL', [$run['id']]));
        $worklist = $container->get(ContactWorklist::class);
        if ($separateWriter) {
            $basis = $this->queue->basis($member)['hash'];
            $emails = $container->get(CaseEmailQueue::class);
            $source = $container->get(ReportRoundService::class)->basis($member, 'en', forEmail:true);
            $round = $emails->enqueue($member, (string)Uuid::v7(), 'en', $source['hash'], 'dry-run', false, $emails->writerChoices()['catalog']);
            $this->db->update('ai_text_job', ['after_time'=>time() + 3600], ['round_id'=>$round]);
            self::assertTrue($worklist->contains($member->getId()));
            self::assertSame($basis, $this->queue->basis($member)['hash']);
            self::assertFalse(ContactWorklist::openForFirstContact($this->db, $member->getId()));
        } else {
            $worklist->remove($member->getId());
        }
        self::assertNull($worker->once(), 'The child is fenced before the stage worker has recorded the stale state.');
        self::assertSame(0, (int)$this->db->fetchOne('SELECT COUNT(*) FROM ai_text_attempt WHERE job_id=?', [$job]));
        $this->queue->once();
        $this->state($lead, $stage, 'blocked', 'stale');
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM pipeline_claim WHERE item_id=? AND released_at IS NULL', [$run['id']]));
        self::assertSame(['stale'], $this->db->fetchFirstColumn('SELECT DISTINCT reason FROM pipeline_claim WHERE item_id=?', [$run['id']]));
    }

    public function testMigrationStageTableMatchesOrm(): void
    {
        $metadata = $this->entityManager->getClassMetadata(\App\Entity\DisclosureStageRun::class);
        $schema = (new SchemaTool($this->entityManager))->getSchemaFromMetadata([$metadata]);
        $actual = $this->db->createSchemaManager()->introspectTable('disclosure_stage_run');
        $diff = $this->db->createSchemaManager()->createComparator()->compareTables($actual, $schema->getTable('disclosure_stage_run'));
        self::assertSame([], $this->db->getDatabasePlatform()->getAlterTableSQL($diff));
    }

    public function testMigrationRetainsExistingRulesAndDoesNotInsertSeedsAlongsideThem(): void
    {
        $this->migrate('20261126160200', down:true);
        $this->db->insert('contact_workflow_rule', [
            'id'=>(string)Uuid::v7(),'revision'=>(string)Uuid::v7(),'name'=>'Existing rule','priority'=>1,'enabled'=>1,
            'tld'=>'de','component'=>'','trigger'=>'manual','action'=>'prepare','profile'=>'dry-run','language'=>'de',
            'catalog'=>'fixture','live'=>0,'estimate'=>0,'label'=>'Fixture writer',
        ]);
        $this->migrate('20261126160200');
        $rules = self::getContainer()->get(ContactWorkflowRules::class);
        $existing = $rules->rules();
        self::assertCount(1, $existing);
        self::assertSame(3, $existing[0]['target_stage']);
        self::assertSame('batch', $existing[0]['gmail_mode']);
        self::assertSame('dry-run', $existing[0]['profile']);
        $this->migrate('20261126173600');
        self::assertSame($existing, $rules->rules());
    }

    public function testFormTextUsesItsOwnBoundOutput(): void
    {
        $finding = $this->finding('example.org');
        $container = self::getContainer();
        $container->get(ContactRouteService::class)->save($finding, [
            'mode'=>'manual','revision'=>'none','channel'=>'web','destination'=>'https://example.org/security/form',
        ]);
        $container->get(SettingsService::class)->save(['ai.round.writer'=>'dry-run']);
        $this->queue->enqueue($finding, 3);
        $this->queue->once();
        $this->queue->once();
        $this->queue->once();
        $worker = $container->get(ReportRoundWorker::class);
        $claim = $worker->claim();
        self::assertSame('form_text', $claim['input']['output_kind']);
        self::assertStringContainsString('submission-form text', $claim['config']['instruction']);
        $worker->finish($claim, ['state'=>'done','result'=>['subject'=>'Contact form','opening'=>'Security finding.',
            'closing'=>'Thank you.'],'usage'=>['input'=>80,'output'=>35,'cached'=>null]]);
        $this->queue->once();
        $stage = $this->state($finding, 3, 'done');
        $draft = $container->get(CaseEmailQueue::class)->draft($finding, $stage['details']['round'], $stage['details']['writer']);
        self::assertSame(['web',''], [$draft['channel'],$draft['subject']]);
        self::assertStringContainsString('https://example.org/fixture?s=marker', $draft['body']);
        self::assertSame(0,$this->gmailCalls);
    }

    public function testOptInAnalysisRunsBeforeWriterAndSharesItsQueueBudget(): void
    {
        $this->installCribrumMigration();
        $container = self::getContainer();
        $rules = $container->get(ContactWorkflowRules::class);
        self::assertSame([0], array_unique(array_column($rules->rules(), 'cribrum_ai')));
        $id = $rules->save([
            'name'=>'Review before draft', 'priority'=>'1', 'trigger'=>'manual', 'target_stage'=>'3', 'enabled'=>'1', 'cribrum_ai'=>'1',
        ]);
        $rule = array_column($rules->rules(), null, 'id')[$id];
        self::assertSame(1, (int)$rule['cribrum_ai']);

        $this->installCribrumRoute();
        $settings = $container->get(SettingsService::class);
        $settings->save(['ai.round.writer'=>'dry-run']);
        $finding = $this->finding('cribrum.example.de');
        $container->get(ContactRouteService::class)->save($finding, [
            'mode'=>'manual','revision'=>'none','channel'=>'email','destination'=>'security@cribrum.example.de',
        ]);
        $run = $this->queue->enqueue($finding, 3, $rule);
        for ($i = 0; $i < 3; ++$i) $this->queue->once();
        $this->state($finding, 3, 'blocked', 'route_cribrum');
        self::assertSame(0, $this->cribrumHttp->getRequestsCount());
        $settings->save([FindingAnalysisSuggestion::SETTING=>'fixture']);
        $this->queue->change($finding->getId(), 'advance');
        $this->queue->once();
        $analysis = $this->state($finding, 3, 'running');
        self::assertSame([$finding->getId()], $analysis['details']['cribrumDone']);
        self::assertArrayNotHasKey('writer', $analysis['details']);
        self::assertSame(['budget_id'=>$run['details']['budgetId'], 'charged'=>125],
            $this->db->fetchAssociative('SELECT budget_id, charged FROM disclosure_spend WHERE finding_analysis=1'));

        $this->queue->once();
        $claim = $container->get(ReportRoundWorker::class)->claim();
        self::assertNotNull($claim);
        self::assertArrayHasKey('finding_analysis', $claim['input']);
        self::assertStringNotContainsString('Product search', ReportRoundCatalog::json($claim['input']['finding_analysis']));
        self::assertSame(1, $this->cribrumHttp->getRequestsCount());
        self::assertSame(0, $this->gmailCalls);
    }

    public static function sqlEvidenceScenarios(): iterable
    {
        yield 'manual SQL in a staged run' => [true, false, true];
        yield 'manual SQL in the pilot without SQL evidence' => [true, true, false];
        yield 'machine-confirmed SQL in the pilot without SQL evidence' => [false, true, false];
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testUnreviewedDatabaseErrorBlocksTheStageThreeWriter(bool $alreadyQueued): void
    {
        $container = self::getContainer();
        $finding = $this->finding('writer-review.example.org');
        $container->get(SettingsService::class)->save(['ai.round.writer'=>'dry-run']);
        $container->get(ContactRouteService::class)->save($finding, [
            'mode'=>'manual', 'revision'=>'none', 'channel'=>'email', 'destination'=>'security@writer-review.example.org',
        ]);
        $worker = $container->get(ReportRoundWorker::class);
        if ($alreadyQueued) {
            $this->queue->enqueue($finding, 3);
            for ($step = 0; $step < 3; ++$step) $this->queue->once();
            self::assertSame('queued', $this->db->fetchOne("SELECT state FROM ai_text_job WHERE kind='writer'"));
        }

        $diagnostic = 'Erreur de connexion &agrave; la base de donn&eacute;es';
        $observation = $this->storeWriterObservation($finding, null, $diagnostic);
        if (!$alreadyQueued) {
            $this->migrate('20261127050000');
            $this->migrate('20261128120000');
            $result = $container->get(CribrumClassifier::class)->classify(ObservationInput::fromArray([
                'url'=>$finding->getPocUrl(), 'domText'=>$diagnostic, 'httpStatus'=>200,
            ]));
            self::assertNotContains('sql_injection', array_column($result->toArray()['suggestions'], 'claim'));
            $container->get(CribrumClaimService::class)->attachClassification($observation, $result->toArray());
            self::assertSame('queued', $this->db->fetchOne('SELECT state FROM error_lead_run WHERE observation_id=?', [$observation->getId()]));
            $container->get(ReportProjectionService::class)->refresh($finding, $observation);
            $this->queue->enqueue($finding, 3);
            for ($step = 0; $step < 3; ++$step) $this->queue->once();
        }
        self::assertNull($worker->claim());
        $run = $this->state($finding, 3, 'blocked', DisclosureStageQueue::SQL_SIGNAL_UNREVIEWED);
        self::assertSame($finding->getId(), $run['details']['sqlReviewFinding']);
        self::assertSame($alreadyQueued ? DisclosureStageQueue::SQL_SIGNAL_UNREVIEWED : false,
            $this->db->fetchOne("SELECT state FROM ai_text_job WHERE kind='writer'"));
        self::assertSame(0, (int)$this->db->fetchOne('SELECT COUNT(*) FROM ai_text_attempt'));

        if (!$alreadyQueued) {
            // Record the completion of the offline review with no proposal in this fixture.
            $this->db->update('error_lead_run', ['state'=>'done'], ['observation_id'=>$observation->getId()]);
        }
        $this->storeWriterObservation($finding, '<p>Open the database settings.</p>', null);
        $this->queue->change($finding->getId(), 'advance');
        $this->queue->once();
        $run = $this->state($finding, 3, 'running');
        self::assertArrayNotHasKey('sqlReviewFinding', $run['details']);
        self::assertSame($run['details']['writer'], $worker->claim()['id'] ?? null);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testReflectedSqlRequiresReviewBeforeTheStageThreeWriter(bool $alreadyQueued): void
    {
        $this->migrate('20261127050000');
        $this->migrate('20261128120000');
        $container = self::getContainer();
        $finding = $this->finding('query-review.example.org', path:'/fixture?q=fixture-term');
        $container->get(SettingsService::class)->save(['ai.round.writer'=>'dry-run']);
        $container->get(ContactRouteService::class)->save($finding, [
            'mode'=>'manual', 'revision'=>'none', 'channel'=>'email', 'destination'=>'security@query-review.example.org',
        ]);
        $worker = $container->get(ReportRoundWorker::class);
        if ($alreadyQueued) {
            $this->queue->enqueue($finding, 3);
            for ($step = 0; $step < 3; ++$step) $this->queue->once();
            self::assertSame('queued', $this->db->fetchOne("SELECT state FROM ai_text_job WHERE kind='writer'"));
        }

        $fragment = "WHERE records.title LIKE '%fixture-term%'";
        $observation = $this->storeWriterObservation($finding, null, $fragment);
        $result = $container->get(CribrumClassifier::class)->classify(ObservationInput::fromArray([
            'url'=>$finding->getPocUrl(), 'domText'=>$fragment, 'httpStatus'=>200,
        ]));
        $claims = $container->get(CribrumClaimService::class);
        if (!$alreadyQueued) {
            $claims->attachClassification($observation, $result->toArray());
            $container->get(ReportProjectionService::class)->refresh($finding, $observation);
            $this->queue->enqueue($finding, 3);
            for ($step = 0; $step < 3; ++$step) $this->queue->once();
        }

        self::assertNull($worker->claim());
        $run = $this->state($finding, 3, 'blocked', DisclosureStageQueue::SQL_SIGNAL_UNREVIEWED);
        self::assertSame($finding->getId(), $run['details']['sqlReviewFinding']);
        self::assertSame(0, (int)$this->db->fetchOne('SELECT COUNT(*) FROM ai_text_attempt'));
        if ($alreadyQueued) $claims->attachClassification($observation, $result->toArray());
        self::assertSame('queued', $this->db->fetchOne('SELECT state FROM error_lead_run WHERE observation_id=?', [$observation->getId()]));

        $quote = 'WHERE records.title LIKE';
        $this->db->insert('error_lead_proposal', ['observation_id'=>$observation->getId(),
            'artifact_sha256'=>$observation->getArtifactSha256(), 'category'=>'sql_query', 'confidence'=>0.9,
            'rationale'=>'query_visible', 'evidence_span'=>ReportRoundCatalog::json([
                'field'=>'dom', 'startByte'=>0, 'endByte'=>strlen($quote), 'quote'=>$quote])]);
        $proposal = (string)$this->db->lastInsertId();
        $this->db->update('error_lead_run', ['state'=>'done'], ['observation_id'=>$observation->getId()]);
        $container->get(\App\Service\ErrorLeadReview::class)->decide($finding, $proposal, '0', true);

        $this->queue->change($finding->getId(), 'advance');
        $this->queue->once();
        $run = $this->state($finding, 3, 'running');
        self::assertArrayNotHasKey('sqlReviewFinding', $run['details']);
        self::assertSame($run['details']['writer'], $worker->claim()['id'] ?? null);
    }

    private function storeWriterObservation(Finding $finding, ?string $html, ?string $text): HttpObservation
    {
        return self::getContainer()->get(CribrumObservationStore::class)->store($finding, [
            'schema'=>1, 'contentType'=>'text/html', 'httpStatus'=>200, 'finalUrl'=>$finding->getPocUrl(),
            'redirectChain'=>[], 'headers'=>[], 'rawHtml'=>$html, 'rawHtmlBytes'=>$html === null ? null : strlen($html),
            'rawHtmlTruncated'=>false, 'domText'=>$text, 'domTextBytes'=>$text === null ? null : strlen($text), 'domTextTruncated'=>false,
        ], requestContextSha256:WorkerProofResolver::requestContextSha256($finding));
    }

    #[DataProvider('sqlEvidenceScenarios')]
    public function testSqlStageRequiresRecordedSqlEvidenceBeforeWriter(bool $manual, bool $pilot, bool $supported): void
    {
        $this->db->executeStatement('ALTER TABLE disclosure_spend DROP COLUMN finding_analysis');
        $this->migrate('20261126173800');
        $container = self::getContainer();
        $finding = $this->finding('sql-gate.example.de', false);
        $body = 'SQL syntax error';
        $raw = '<p>'.$body.'</p>';
        $observation = $container->get(CribrumObservationStore::class)->store($finding, [
            'schema'=>1, 'contentType'=>'text/html', 'httpStatus'=>500, 'finalUrl'=>$finding->getPocUrl(),
            'redirectChain'=>[], 'headers'=>[], 'rawHtml'=>$raw, 'rawHtmlBytes'=>strlen($raw), 'rawHtmlTruncated'=>false,
            'domText'=>null, 'domTextBytes'=>null, 'domTextTruncated'=>false,
        ], requestContextSha256:WorkerProofResolver::requestContextSha256($finding));
        if ($manual) {
            $container->get(CribrumReviewSelectionService::class)->changeManualClaim($finding, 'sqli_suspected', 0, $observation->getId(), $body);
        } else {
            $this->setSnapshotComponents($finding, ['xss_confirmed','sql_error_observation']);
        }
        $this->installCribrumRoute();
        $container->get(SettingsService::class)->save(['ai.round.writer_sql'=>'dry-run', FindingAnalysisSuggestion::SETTING=>'fixture']);
        $container->get(ContactRouteService::class)->save($finding, [
            'mode'=>'manual', 'revision'=>'none', 'channel'=>'email', 'destination'=>'security@sql-gate.example.de',
        ]);
        if ($supported) {
            $this->cribrumSuspicions = [[
                'type'=>'database_error', 'rationale'=>'database_diagnostic', 'confidence'=>0.9,
                'evidenceRef'=>['excerpt'=>0, 'startByte'=>3, 'endByte'=>3 + strlen($body)],
            ]];
        }

        if ($pilot) {
            $selector = $container->get(DisclosurePilot::class);
            $preview = $selector->preview(1);
            self::assertSame('writer_sql', $preview['groups'][0]['task']);
            self::assertSame(1, $selector->enqueue(1, $preview, 1000000));
            $this->queue->change($finding->getId(), 'advance');
        } else {
            $this->queue->enqueue($finding, 3);
        }
        for ($step = 0; $step < 3; ++$step) $this->queue->once();
        $run = $this->state($finding, 3, $supported ? 'running' : 'blocked', $supported ? null : 'cribrum_sql_unsupported');
        self::assertSame('writer_sql', $run['details']['writerTask']);
        self::assertSame(1, $this->cribrumHttp->getRequestsCount());
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM ai_text_job'));
        if ($supported) {
            self::assertSame([$finding->getId()], $run['details']['sqlEvidenceChecked']);
            $this->queue->once();
            self::assertSame(1, (int) $this->db->fetchOne("SELECT COUNT(*) FROM ai_text_job WHERE kind='writer'"));
        }
    }

    private function installCribrumRoute(): void
    {
        file_put_contents(APP_TEST_ROOT.'/cribrum-stage-registry.json', ReportRoundCatalog::json([
            'parallel'=>1, 'budgetMicroUsd'=>1000000,
            'connections'=>['fixture'=>['protocol'=>'chat-completions','enabled'=>true,'billing'=>'metered',
                'endpoint'=>'https://api.openai.com/v1/chat/completions','host'=>'Fixture','region'=>'unknown','parallel'=>1]],
            'profiles'=>['fixture'=>['connection'=>'fixture','model'=>'fixture-analysis','origin'=>'fixture','roles'=>['writer'],
                'context'=>8192,'output'=>512,'price'=>['source'=>'Fixture','checked'=>'2026-11-26','currency'=>'USD',
                    'input'=>1000,'cached'=>1000,'output'=>1000]]],
        ]));
    }

    private function installCribrumMigration(): void
    {
        $this->db->executeStatement('ALTER TABLE disclosure_spend DROP COLUMN finding_analysis');
        $this->migrate('20261126173800');
    }

    public function testQueueAndProviderBudgetPauseTheSameWriterAndResumeAfterFunding(): void
    {
        $container = self::getContainer();
        $finding = $this->finding('budget.example.de');
        $store = $container->get(AiConnectionStore::class);
        $model = 'fixture-writer';
        $store->connect('openai', 'openai-fixture-key', models:[$model], role:'writer');
        try {
            $store->assign('openai', $model, ['writer'], null,
                ['source'=>'Fixture','checked'=>'2026-11-26','currency'=>'USD','input'=>1000,'cached'=>1000,'output'=>1000],
                1000000, $store->connections()['openai']['generation']);
            $settings = $container->get(SettingsService::class);
            $settings->save(['ai.round.writer'=>AiConnectionStore::profileId('openai', $model), 'ai.budget.openai'=>'0']);
            $container->get(ContactRouteService::class)->save($finding, [
                'mode'=>'manual','revision'=>'none','channel'=>'email','destination'=>'security@budget.example.de',
            ]);
            $budget = $container->get(DisclosureBudget::class)->create(1000);
            $this->queue->enqueue($finding, 3, budget:$budget);
            for ($step = 0; $step < 3; ++$step) $this->queue->once();
            $worker = $container->get(ReportRoundWorker::class);
            self::assertNull($worker->claim());
            $job = $this->state($finding, 3, 'blocked', 'budget_reached')['details']['writer'];
            self::assertSame(0, (int)$this->db->fetchOne('SELECT COUNT(*) FROM ai_text_attempt'));

            $this->queue->change($finding->getId(), 'advance', budget:16384);
            self::assertNull($worker->claim());
            self::assertSame($job, $this->state($finding, 3, 'blocked', 'provider_budget')['details']['writer']);
            $settings->save(['ai.budget.openai'=>'16384']);
            $this->queue->change($finding->getId(), 'advance');
            $claim = $worker->claim();
            self::assertSame($job, $claim['id']);
            self::assertSame(['budget_id'=>$budget,'reserved'=>16384,'charged'=>null],
                $this->db->fetchAssociative('SELECT budget_id,reserved,charged FROM disclosure_spend WHERE id=?', [$claim['attempt']]));
            $worker->finish($claim, ['state'=>'done','result'=>['subject'=>'Security report','opening'=>'Hello.','closing'=>'Thank you.'],
                'usage'=>['input'=>50,'cached'=>0,'output'=>20]]);
            self::assertSame(70, (int)$this->db->fetchOne('SELECT charged FROM disclosure_spend WHERE id=?', [$claim['attempt']]));
            $this->queue->once();
            $this->state($finding, 3, 'done');
        } finally {
            $store->disconnect('openai', $store->connections()['openai']['generation']);
        }
    }

    #[TestWith(['revision'])]
    #[TestWith(['second review'])]
    public function testReportFollowupsMustFitTheRemainingStageBudget(string $followup): void
    {
        $container = self::getContainer();
        $finding = $this->finding('followup-budget.example.org');
        $store = $container->get(AiConnectionStore::class);
        $model = 'fixture-followup';
        $revision = $followup === 'revision';
        $role = $revision ? 'writer' : 'reviewer';
        $store->connect('openai', 'openai-fixture-key', models:[$model], role:$role);
        $store->assign('openai', $model, [$role], null,
            ['source'=>'Fixture','checked'=>'2026-11-26','currency'=>'USD','input'=>1000,'cached'=>1000,'output'=>1000],
            1000000, $store->connections()['openai']['generation']);
        $profile = AiConnectionStore::profileId('openai', $model);
        $container->get(SettingsService::class)->save([
            'ai.round.writer'=>$revision ? $profile : 'dry-run', 'ai.round.reviewer'=>'dry-run', 'stages.review_revisions'=>'1',
            DisclosureStageQueue::SECOND_REVIEW_SETTING=>$revision ? '' : $profile,
        ]);
        $container->get(ContactRouteService::class)->save($finding,
            ['mode'=>'manual','revision'=>'none','channel'=>'email','destination'=>'security@fixture-mail.net']);
        $budgets = $container->get(DisclosureBudget::class);
        $budget = $budgets->create(1000000);
        $this->queue->enqueue($finding, 4, budget:$budget);
        for ($step = 0; $step < 3; ++$step) $this->queue->once();
        $worker = $container->get(ReportRoundWorker::class);
        $claim = $worker->claim();
        self::assertSame('writer', $claim['kind']);
        $usage = ['input'=>50,'cached'=>0,'output'=>20];
        $worker->finish($claim, ['state'=>'done','result'=>['subject'=>'Security report','opening'=>'Hello.','closing'=>'Thank you.'],'usage'=>$usage]);
        $this->queue->once();
        $this->queue->once();
        if ($revision) {
            $claim = $worker->claim();
            self::assertSame('review', $claim['kind']);
            $worker->finish($claim, ['state'=>'done','result'=>['verdict'=>'changes_requested','feedback'=>'Add context.',
                'checks'=>['function_not_record_path'=>false] + array_fill_keys(ReportRoundAdapter::DISCLOSURE_CHECKS, true),
                'coverage'=>[true],'openPoints'=>['Add context.']], 'usage'=>$usage]);
        } else {
            $this->approveDisclosureReview($worker);
        }
        $this->queue->once();
        $details = $this->state($finding, 4, 'running')['details'];
        $job = $revision ? $details['autoRevision'] : $details['secondReview']['job'];
        $estimate = (int)$this->db->fetchOne('SELECT estimate FROM ai_text_job WHERE id=?', [$job]);
        self::assertGreaterThan(1, $estimate);
        $spent = (int)$this->db->fetchOne('SELECT SUM(charged) FROM disclosure_spend WHERE budget_id=?', [$budget]);
        $budgets->reset($budget, $spent + $estimate - 1);
        self::assertFalse($budgets->queueBlocked($budget));
        self::assertNull($worker->claim());
        $this->state($finding, 4, 'blocked', 'budget_reached');
        self::assertSame('queued', $this->db->fetchOne('SELECT state FROM ai_text_job WHERE id=?', [$job]));
        self::assertSame(0, (int)$this->db->fetchOne('SELECT COUNT(*) FROM ai_text_attempt WHERE job_id=?', [$job]));

        $this->queue->change($finding->getId(), 'advance', budget:$spent + $estimate);
        $claim = $worker->claim();
        self::assertSame($job, $claim['id']);
        self::assertSame(['budget_id'=>$budget,'reserved'=>$estimate,'charged'=>null],
            $this->db->fetchAssociative('SELECT budget_id,reserved,charged FROM disclosure_spend WHERE id=?', [$claim['attempt']]));
    }

    public function testResearchAgainReadsTheSitePagesOnceMoreWhenNoContactWasFound(): void
    {
        $finding = $this->finding('again.example.nl');
        $budget = self::getContainer()->get(DisclosureBudget::class)->create(25000000);
        $this->contacts = [];
        $this->queue->enqueue($finding, 4, ['hunter_credits'=>0, 'web_microusd'=>0], $budget, 'pilot-again');
        $this->queue->change($finding->getId(), 'advance');
        $this->stepResearch();
        $this->queue->once();
        $waiting = $this->state($finding, 2, 'waiting', 'contact_decision');
        self::assertSame('contact_choice_no_evidence', $waiting['details']['contactChoice']['issue']);
        $old = $waiting['details']['research']['security_txt'];

        $preview = $this->queue->pilotRetryPreview('research_again');
        self::assertSame([$waiting['id']], array_keys($preview));
        self::assertSame(1, $this->queue->retryPilot('research_again', $preview));
        $running = $this->state($finding, 1, 'running');
        self::assertArrayNotHasKey('security_txt', $running['details']['research'] ?? []);
        self::assertArrayNotHasKey('contactChoice', $running['details']);

        $this->contacts = [['channel'=>'email', 'value'=>'info@again.example.nl']];
        self::assertNull($this->queue->once(), 'The original lookup is still within its cooldown.');
        $this->db->update('contact_research_job', ['created_at'=>(new \DateTimeImmutable('-2 minutes'))->format('Y-m-d H:i:s')], ['id'=>$old]);
        self::assertNotNull($this->queue->once());
        $fresh = $this->queue->current($finding->getId())['details']['research']['security_txt'] ?? null;
        self::assertNotNull($fresh, 'A new lookup of the site pages is queued.');
        self::assertNotSame($old, $fresh);
    }

    public function testAWebBudgetCanBeRaisedBeforeTheContactDecisionOnly(): void
    {
        $finding = $this->finding('web-raise.example.nl');
        $budget = self::getContainer()->get(DisclosureBudget::class)->create(25000000);
        $this->contacts = [];
        $this->queue->enqueue($finding, 4, ['hunter_credits'=>0, 'web_microusd'=>0], $budget, 'pilot-web-raise');
        $run = $this->queue->current($finding->getId());
        self::assertSame(0, $run['details']['web']);
        self::assertNotNull($this->queue->raiseWebBudget($run['id'], 50000));
        self::assertSame(50000, $this->queue->current($finding->getId())['details']['web']);
        $this->queue->raiseWebBudget($run['id'], 1000);
        self::assertSame(50000, $this->queue->current($finding->getId())['details']['web'], 'Never lowered.');
        $this->db->update('disclosure_stage_run', ['stage'=>4], ['id'=>$run['id']]);
        self::assertNull($this->queue->raiseWebBudget($run['id'], 90000), 'Not after the contact decision.');
    }

    #[\PHPUnit\Framework\Attributes\TestWith([null])]
    #[\PHPUnit\Framework\Attributes\TestWith(['lease_expired'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['worker_restart'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['binding_mismatch'])]
    public function testAnInterruptedLookupIsAskedOnceMoreOnlyAfterALeaseTimeout(?string $reason): void
    {
        $finding = $this->finding('interrupted.example.nl');
        $budget = self::getContainer()->get(DisclosureBudget::class)->create(25000000);
        $this->contacts = [];
        $this->queue->enqueue($finding, 4, ['hunter_credits'=>0, 'web_microusd'=>0], $budget, 'pilot-interrupted');
        $this->queue->change($finding->getId(), 'advance');
        $this->queue->once();
        $run = $this->state($finding, 1, 'running');
        $first = $run['details']['research']['security_txt'];
        $this->db->update('contact_research_job', ['state'=>'failed', 'error'=>\App\Service\ContactResearchError::LEASE,
            'interruption'=>$reason === null ? null : json_encode(['failure'=>['code'=>$reason]], JSON_THROW_ON_ERROR),
            'created_at'=>(new \DateTimeImmutable('-2 minutes'))->format('Y-m-d H:i:s')], ['id'=>$first]);
        $this->queue->once();
        if ($reason === 'binding_mismatch') {
            self::assertArrayNotHasKey('security_txt', $this->queue->current($finding->getId())['details']['researchRetryAt'] ?? []);
            return;
        }
        $run = $this->state($finding, 1, 'running');
        self::assertIsInt($run['details']['researchRetryAt']['security_txt']);
        $run['details']['researchRetryAt']['security_txt'] = time() - 1;
        $this->db->update('disclosure_stage_run', ['details'=>ReportRoundCatalog::json($run['details'])], ['id'=>$run['id']]);
        $this->queue->once();
        $this->queue->once();
        $run = $this->state($finding, 1, 'running');
        self::assertSame($first, $run['details']['researchRetried']['security_txt']);
        self::assertNotSame($first, $run['details']['research']['security_txt'], 'A second lookup is queued.');
        // A second interruption is final.
        $this->db->update('contact_research_job', ['state'=>'failed', 'error'=>\App\Service\ContactResearchError::LEASE], ['id'=>$run['details']['research']['security_txt']]);
        $this->queue->once();
        self::assertArrayNotHasKey('security_txt', $this->queue->current($finding->getId())['details']['researchRetryAt'] ?? []);
    }

    public function testResearchAgainAlsoRereadsTheSitePagesForAForeignOnlyContact(): void
    {
        $finding = $this->finding('foreign-again.example.nl');
        $budget = self::getContainer()->get(DisclosureBudget::class)->create(25000000);
        $this->localContacts('foreign-again.example.nl', [['channel'=>'email','value'=>'parking@university.example',
            'quote'=>'Parkeren locatie Campus: parking@university.example']]);
        $this->queue->enqueue($finding, 4, ['hunter_credits'=>0, 'web_microusd'=>0], $budget, 'pilot-foreign-again');
        $this->queue->change($finding->getId(), 'advance');
        $this->stepResearch();
        $this->queue->once();
        $waiting = $this->state($finding, 2, 'waiting', 'contact_decision');
        self::assertSame('contact_choice_foreign', $waiting['details']['contactChoice']['issue']);
        $preview = $this->queue->pilotRetryPreview('research_again');
        self::assertSame([$waiting['id']], array_keys($preview));
        self::assertSame(1, $this->queue->retryPilot('research_again', $preview));
        $run = $this->state($finding, 1, 'running');
        // Back at the decision after the first retry: only a named host gets one more.
        $details = ['contactChoice'=>['issue'=>'contact_choice_foreign']] + $run['details'];
        $details['research']['security_txt'] = 'lookup-2';
        $this->db->update('disclosure_stage_run', ['stage'=>2, 'state'=>'waiting', 'reason'=>'contact_decision',
            'details'=>ReportRoundCatalog::json($details)], ['id'=>$run['id']]);
        self::assertSame([$run['id']], array_keys($this->queue->pilotRetryPreview('research_again', 'foreign-again.example.nl')));
    }

    #[TestWith(['contact_choice_changed'])]
    #[TestWith(['contact_choice_uncertain'])]
    #[TestWith(['contact_choice_confidence'])]
    #[TestWith(['contact_choice_failed'])]
    public function testResearchAgainForContactChoiceRequiresNoPreviousWebResearch(string $issue): void
    {
        $budget = self::getContainer()->get(DisclosureBudget::class)->create(25000000);
        $findings = [];
        foreach (['never-web', 'web-job', 'web-discovery'] as $kind) {
            $host = $kind.'-fixture.nl';
            $finding = $this->finding($host);
            $run = $this->queue->enqueue($finding, 4, ['web_microusd'=>0], $budget);
            $details = $run['details'];
            $details['research']['security_txt'] = 'local-lookup';
            $details['contactChoice']['issue'] = $issue;
            if ($kind === 'web-job') $details['research']['ai_web'] = 'web-lookup';
            if ($kind === 'web-discovery') $this->researchContact($finding, 'ai_web', 'https://'.$host.'/contact', []);
            $this->db->update('disclosure_stage_run', ['stage'=>2, 'state'=>'waiting', 'reason'=>'contact_decision',
                'details'=>ReportRoundCatalog::json($details)], ['id'=>$run['id']]);
            $findings[$kind] = $finding;
        }

        self::assertSame(['never-web-fixture.nl'], array_column($this->queue->pilotRetryPreview('research_again'), 'host'));
        $command = new DisclosureRetryCommand($this->queue, new UiTranslator('en'));
        (new Application())->add($command);
        $tester = new CommandTester($command);
        $tester->setInputs(['y']);
        self::assertSame(0, $tester->execute(['--reason'=>'research_again', '--web-microusd'=>'50000']));
        self::assertStringContainsString('Requeued 1 runs.', $tester->getDisplay());
        self::assertSame(50000, $this->state($findings['never-web'], 1, 'running')['details']['web']);
        foreach (['web-job', 'web-discovery'] as $kind) {
            self::assertSame(0, $this->state($findings[$kind], 2, 'waiting', 'contact_decision')['details']['web']);
        }
    }

    public function testResearchAgainForANamedHostRetiresAFinishedDraftAndTheChosenRoute(): void
    {
        $finding = $this->finding('again-done.example.nl');
        $budget = self::getContainer()->get(DisclosureBudget::class)->create(25000000);
        $this->contacts = [['channel'=>'email', 'value'=>'security@again-done.example.nl']];
        $this->queue->enqueue($finding, 4, ['hunter_credits'=>0, 'web_microusd'=>0], $budget, 'pilot-again-done');
        $this->queue->change($finding->getId(), 'advance');
        $this->stepResearch();
        $this->queue->once();
        $run = $this->queue->current($finding->getId());
        self::assertNotNull(self::getContainer()->get(ContactRouteService::class)->state($finding)['selected']);
        $details = $run['details'] + ['round'=>'old-round', 'writer'=>'old-writer', 'output'=>'email'];
        $this->db->update('disclosure_stage_run', ['stage'=>4, 'state'=>'done', 'reason'=>null, 'details'=>ReportRoundCatalog::json($details)], ['id'=>$run['id']]);

        self::assertSame([], $this->queue->pilotRetryPreview('research_again'), 'Finished runs are only researched again by name.');
        $preview = $this->queue->pilotRetryPreview('research_again', 'again-done.example.nl');
        self::assertSame([$run['id']], array_keys($preview));
        self::assertSame(1, $this->queue->retryPilot('research_again', $preview, 'again-done.example.nl'));
        $again = $this->state($finding, 1, 'running');
        self::assertArrayNotHasKey('round', $again['details']);
        self::assertSame('old-writer', $again['details']['redraftOf'], 'The next draft gets a round of its own.');
        self::assertNull(self::getContainer()->get(ContactRouteService::class)->state($finding)['selected'], 'The machine-chosen route is decided again.');
    }

    public function testPilotWriterRetryKeepsTheBudgetAndRequiresAllowRepeatAndHostForAnotherJob(): void
    {
        $container = self::getContainer();
        $finding = $this->finding('retry-writer.example.nl');
        $model = 'gpt-6.2-sol';
        $store = $container->get(AiConnectionStore::class);
        $store->connect('openai', 'openai-fixture-key', models:[$model], role:'writer');
        $store->assign('openai', $model, ['writer'], null,
            ['source'=>'Fixture','checked'=>'2026-11-26','currency'=>'USD','input'=>1000,'cached'=>1000,'output'=>1000],
            1000000, $store->connections()['openai']['generation']);
        $container->get(SettingsService::class)->save(['ai.round.writer'=>AiConnectionStore::profileId('openai', $model)]);
        $container->get(ContactRouteService::class)->save($finding, [
            'mode'=>'manual','revision'=>'none','channel'=>'email','destination'=>'security@retry-writer.example.nl',
        ]);
        $budgets = $container->get(DisclosureBudget::class);
        $budget = $budgets->create(25000000);
        $pilot = $this->queue->enqueue($finding, 4, ['hunter_credits'=>0], $budget, 'pilot-writer');
        $this->queue->change($finding->getId(), 'advance');
        for ($step = 0; $step < 3; ++$step) $this->queue->once();
        $worker = $container->get(ReportRoundWorker::class);
        $first = $worker->claim();
        $usage = ['input'=>344,'cached'=>0,'output'=>107,'reasoning'=>0];
        $invalid = ['state'=>'invalid_output', 'invalid_reason'=>'no_json', 'usage'=>$usage];
        self::assertSame('queued', $worker->finish($first, $invalid)['state']);
        $correction = $worker->claim();
        self::assertSame($first['id'], $correction['id']);
        self::assertSame('invalid_output', $worker->finish($correction, $invalid)['state']);
        $this->queue->once();
        $blocked = $this->state($finding, 3, 'blocked', 'writer_failed');
        $rejectedHash = $this->seedHistoricalRejection($blocked);
        $blocked = $this->queue->current($finding->getId());
        self::assertSame(WorkerFailure::attemptReference($correction['attempt']), WorkerFailure::reference($blocked['details']['error']));

        $budgets->reset($budget, 902);
        self::assertSame([], $this->queue->pilotRetryPreview('writer_failed'));
        $budgets->reset($budget, 25000000);
        $preview = $this->queue->pilotRetryPreview('writer_failed');
        self::assertSame([$pilot['id']], array_keys($preview));
        $details = $blocked['details'];
        unset($details['pilotGroup']);
        $this->db->update('disclosure_stage_run', ['details'=>ReportRoundCatalog::json($details)], ['id'=>$pilot['id']]);
        self::assertSame([], $this->queue->pilotRetryPreview('writer_failed'));
        try {
            $this->queue->retryPilot('writer_failed', $preview);
            self::fail('Accepted a changed selection.');
        } catch (\DomainException $error) {
            self::assertSame('pilot_retry_changed', $error->getMessage());
        }
        $this->db->update('disclosure_stage_run', ['details'=>ReportRoundCatalog::json($blocked['details'])], ['id'=>$pilot['id']]);
        self::assertSame(1, $this->queue->retryPilot('writer_failed', $preview));
        $this->queue->once();
        $running = $this->state($finding, 3, 'running');
        self::assertSame($rejectedHash, $running['details']['externalFix']['contentSha256']);
        self::assertSame([$blocked['details']['round'],4,$budget], [$running['details']['round'],$running['target'],$running['details']['budgetId']]);
        $second = $worker->claim();
        self::assertSame($running['details']['writer'], $second['id']);
        self::assertNotSame($first['id'], $second['id']);
        self::assertSame('queued', $worker->finish($second, $invalid)['state']);
        $secondCorrection = $worker->claim();
        self::assertSame($second['id'], $secondCorrection['id']);
        self::assertSame('invalid_output', $worker->finish($secondCorrection, $invalid)['state']);
        self::assertSame(array_fill(0, 4, $budget), $this->db->fetchFirstColumn('SELECT budget_id FROM disclosure_spend ORDER BY rowid'));
        $this->queue->once();
        $blockedAgain = $this->state($finding, 3, 'blocked', 'writer_failed');
        self::assertSame([], $this->queue->pilotRetryPreview('writer_failed'));
        self::assertSame([], $this->queue->pilotRetryPreview('writer_failed', 'retry-writer.example.nl'));
        self::assertSame(array_fill(0, 4, 'invalid_output'), $this->db->fetchFirstColumn('SELECT state FROM ai_text_attempt ORDER BY rowid'));

        $command = new DisclosureRetryCommand($this->queue, new UiTranslator('en'));
        (new Application())->add($command);
        $tester = new CommandTester($command);
        $args = ['--reason'=>'writer_failed', '--allow-repeat'=>true];
        self::assertSame(2, $tester->execute($args));
        self::assertStringContainsString('At least one --host is required', $tester->getDisplay());
        self::assertSame(0, $tester->execute($args + ['--host'=>['other.example.nl']]));
        self::assertSame($blockedAgain, $this->queue->current($finding->getId()));

        $start = time();
        $tester->setInputs(['y']);
        self::assertSame(0, $tester->execute($args + ['--host'=>['retry-writer.example.nl']]));
        $running = $this->state($finding, 3, 'running');
        $events = array_values(array_filter($running['history'], static fn (array $entry): bool => $entry['reason'] === 'allow_repeat'));
        self::assertCount(1, $events);
        self::assertSame('writer_failed', $events[0]['retryReason']);
        self::assertGreaterThanOrEqual($start, $events[0]['at']);
        self::assertLessThanOrEqual(time(), $events[0]['at']);
        $this->queue->once();
        $third = $worker->claim();
        self::assertSame($this->state($finding, 3, 'running')['details']['writer'], $third['id']);
        self::assertNotContains($third['id'], [$first['id'], $second['id']]);
    }

    public function testMixedComponentsBlockForMissingSqlWriterEvenWhenXssWriterIsReady(): void
    {
        $finding = $this->finding('mixed-route.example.de');
        $this->setSnapshotComponents($finding, ['xss_confirmed','sql_error_observation']);
        $container = self::getContainer();
        $container->get(SettingsService::class)->save(['ai.round.writer'=>'dry-run']);
        $container->get(ContactRouteService::class)->save($finding, [
            'mode'=>'manual','revision'=>'none','channel'=>'email','destination'=>'security@mixed-route.example.de',
        ]);
        $this->queue->enqueue($finding, 3);
        for ($step = 0; $step < 3; ++$step) $this->queue->once();
        $this->state($finding, 3, 'blocked', 'route_writer_sql');
        self::assertSame('/ai/models#role-writer_sql', DisclosureStageQueue::reasonLink('route_writer_sql'));
        self::assertSame(0, (int)$this->db->fetchOne('SELECT COUNT(*) FROM ai_text_job'));
    }

    public function testGmailStageRespectsAllLocalReportGenSignals(): void
    {
        $container = self::getContainer();
        $container->get(SettingsService::class)->save(['ai.round.writer'=>'dry-run','ai.round.reviewer'=>'dry-run']);
        $worker = $container->get(ReportRoundWorker::class);
        $markers = [
            ['contacted_at'=>'2026-11-26 09:00:00'], ['status'=>'contacted'], ['status'=>'reported'],
            ['private_notes'=>LegacySource::MARKER.'fixture]'],
        ];
        foreach ($markers as $index=>$marker) {
            $finding = $this->finding('gmail-'.$index.'.de');
            $this->contacts = [['channel'=>'email','value'=>'security@'.$finding->getDomain()->getHostname()]];
            $this->queue->enqueue($finding, 5, ['gmail_mode'=>'batch']);
            $this->stepResearch();
            $this->queue->once();
            $this->queue->once();
            $worker->once();
            $this->queue->once();
            $this->queue->once();
            $claim = $worker->claim();
            self::assertNotNull($claim);
            $worker->finish($claim, ['state'=>'done','result'=>['verdict'=>'approved','feedback'=>'Fixture passed.',
                'checks'=>array_fill_keys(ReportRoundAdapter::DISCLOSURE_CHECKS, true),'coverage'=>[true],'openPoints'=>[]]]);
            $this->queue->once();
            $this->queue->once();
            $this->state($finding, 5, 'waiting', 'gmail_ready');
            $session = new Session(new MockArraySessionStorage());
            $board = $this->workflowRequest($session, '/ai/workflow?stage=gmail');
            $fields = $this->workflowFields($board->getContent(), $finding->getId());
            self::assertSame(303, $this->workflowRequest($session, '/gmail/batch', $fields)->getStatusCode());
            $this->state($finding, 5, 'running');

            $this->db->update('finding', $marker, ['id'=>$finding->getId()]);
            $this->queue->once();
            $this->state($finding, 5, 'blocked', 'operator_contacted');
            $blocked = $this->workflowRequest($session, '/ai/workflow?stage=review&state=blocked');
            self::assertStringContainsString('Operator already contacted – no catch-up email', $blocked->getContent());
        }
        self::assertSame(0, $this->gmailCalls);
    }

    public function testSentDraftOnTheSameHostCanBeOverriddenOnlyOnTheNewCase(): void
    {
        $earlier = $this->finding('reported.example.de');
        $finding = $this->finding('reported.example.de', path:'/another?s=marker');
        $attempt = (string)Uuid::v7();
        $this->db->insert('gmail_draft_attempt', [
            'attempt_id'=>$attempt, 'finding_id'=>$earlier->getId(), 'account'=>'reports@example.org',
            'case_key'=>hash('sha256', $earlier->getId()), 'fingerprint'=>str_repeat('a', 64), 'language'=>'de',
            'content_sha256'=>str_repeat('b', 64), 'recipient'=>'security@reported.example.de', 'subject'=>'Fixture',
            'state'=>'verified', 'draft_id'=>'historic-draft', 'message_id'=>'historic-message',
            'created_at'=>date(DATE_ATOM, time()-900), 'updated_at'=>date(DATE_ATOM, time()-600),
        ]);
        $this->db->insert('gmail_draft_follow_up', ['attempt_id'=>$attempt, 'finding_id'=>$earlier->getId(), 'status'=>'sent']);
        $this->contacts = [['channel'=>'email','value'=>'security@reported.example.de']];
        $container = self::getContainer();
        $container->get(SettingsService::class)->save(['ai.round.writer'=>'dry-run','ai.round.reviewer'=>'dry-run']);
        $worker = $container->get(ReportRoundWorker::class);
        $this->queue->enqueue($finding, 5, ['gmail_mode'=>'auto']);
        $this->stepResearch();
        $this->queue->once();
        $blocked = $this->state($finding, 2, 'blocked', 'operator_contacted');
        self::assertNull($this->queue->contactOverrideRevision($earlier->getId()));
        $this->queue->overrideContact($finding->getId(), DisclosureStageQueue::revision($blocked));
        $this->queue->once(); // Contact decision
        $this->queue->once(); // Writer
        $worker->once();
        $this->queue->once();
        $this->queue->once(); // Reviewer
        $claim = $worker->claim();
        self::assertNotNull($claim);
        $worker->finish($claim, ['state'=>'done','result'=>['verdict'=>'approved','feedback'=>'Fixture passed.',
            'checks'=>array_fill_keys(ReportRoundAdapter::DISCLOSURE_CHECKS, true),'coverage'=>[true],'openPoints'=>[]]]);
        $this->queue->once();
        $this->queue->once();
        $this->state($finding, 5, 'done');
        self::assertSame(1, $this->gmailCalls);
    }

    public function testPilotReviewsMixedOperatorGroupsOnlyAfterConfirmationAndAdvance(): void
    {
        $directory = self::getContainer()->get(OperatorDirectory::class);
        $fixture = new OperatorFixture();
        $operator = $fixture->operator($directory, 'pilot-mixed', 'mixed.example.se', 'SE');
        $directory->recordHost($operator, 'operator', $fixture->evidence('mixed.example.fi', 'second website'));
        $xss = $this->finding('xss.example.de', false);
        $sql = $this->finding('sql.example.nl');
        $mixed = $this->finding('mixed.example.se');
        $member = $this->finding('mixed.example.fi');
        $protected = $this->finding('blocked.example-fi.fi');
        $contacted = $this->finding('contacted.example-at.at');
        $this->finding('claimed.example.dk');
        $this->finding('restricted.example.be');
        $this->finding('outside.example.org');
        $this->setSnapshotComponents($sql, ['sql_error_observation']);
        $this->setSnapshotComponents($member, ['sqli_suspected']);
        $this->db->update('finding', ['private_notes'=>LegacySource::MARKER.'fixture]'], ['id'=>$protected->getId()]);
        $this->db->update('finding', ['contacted_at'=>'2026-11-26 09:00:00'], ['id'=>$contacted->getId()]);
        $this->db->insert('pipeline_claim', ['resource_key'=>'host:claimed.example.dk', 'item_id'=>'fixture', 'holder'=>'fixture',
            'generation'=>1, 'fence'=>1, 'acquired_at'=>'2026-11-26T09:00:00Z', 'lease_until'=>'2026-11-26T09:01:30Z']);
        $this->db->insert('domain_work_restriction', ['hostname'=>'restricted.example.be', 'contact_blocked'=>1,
            'checks_blocked'=>0, 'changed_at'=>'2026-11-26 09:00:00']);

        $pilot = self::getContainer()->get(DisclosurePilot::class);
        self::assertSame([], $pilot->preview(25, withContact: true)['groups'], 'Without a known email contact nothing qualifies.');
        $preview = $pilot->preview(25);
        self::assertCount(3, $preview['groups']);
        self::assertEquals(['dach'=>'writer','benelux'=>'writer_sql','nordics'=>'writer_sql'], array_column($preview['groups'], 'task', 'region'));
        self::assertSame([
            'dach'=>['xss'=>1,'sql'=>0,'mixed'=>0],
            'benelux'=>['xss'=>0,'sql'=>1,'mixed'=>0],
            'nordics'=>['xss'=>0,'sql'=>0,'mixed'=>1],
        ], $preview['available']);
        self::assertEqualsCanonicalizing([$xss->getId(),$sql->getId(),$mixed->getId(),$member->getId()],
            array_merge(...array_map(static fn ($group) => array_keys($group['cases']), $preview['groups'])));
        self::assertSame(0, (int)$this->db->fetchOne('SELECT COUNT(*) FROM disclosure_stage_run'));
        $application = new \Symfony\Component\Console\Application();
        $command = new \App\Command\DisclosurePilotCommand($pilot, new \App\Service\UiTranslator('en'));
        $application->add($command);
        $tester = new \Symfony\Component\Console\Tester\CommandTester($command);
        $tester->setInputs(['']);
        self::assertSame(0, $tester->execute([]));
        foreach (['Estimated cost', 'DACH / .de', 'German', 'English', 'XSS + SQL', 'XSS writer: 1 · SQL writer: 2',
            'DACH: 1 of 10 available.', 'SQL minimum: 2 of 5 selected.'] as $line) {
            self::assertStringContainsString($line, $tester->getDisplay());
        }
        self::assertSame(0, $tester->execute([], ['interactive'=>false]));
        self::assertSame(0, (int)$this->db->fetchOne('SELECT COUNT(*) FROM disclosure_stage_run'));
        $tester->setInputs(['y']);
        self::assertSame(0, $tester->execute([]));
        self::assertStringContainsString('3 operator groups queued through review', $tester->getDisplay());
        self::assertFalse($this->queue->pending());
        self::assertSame($this->queue->current($mixed->getId())['id'], $this->queue->current($member->getId())['id']);
        foreach ([$xss, $sql, $mixed] as $finding) {
            $run = $this->state($finding, 1, 'waiting', 'pilot_ready');
            self::assertSame([4,'batch'], [$run['target'],$run['details']['gmail']]);
        }
        self::assertSame(['de','en'], [$this->queue->current($xss->getId())['details']['language'],
            $this->queue->current($sql->getId())['details']['language']]);
        self::assertSame(1, (int)$this->db->fetchOne('SELECT COUNT(*) FROM disclosure_budget'));
        $this->queue->change($xss->getId(), 'advance');
        self::assertTrue($this->queue->pending());
    }

    public function testPilotMeetsDefaultQuotasAndSqlMinimumWithRepeatableSampling(): void
    {
        $intake = new \DateTimeImmutable();
        foreach ([[['de','at','ch'],14], [['nl','be','lu'],11], [['dk','se','no'],9]] as [$tlds, $size]) {
            for ($i = 0; $i < $size; ++$i) $this->finding('xss-fixture-'.$i.'.'.$tlds[$i % count($tlds)], submitted:$intake);
        }
        foreach ([
            'error-fixture.de'=>['sql_error_observation'],
            'suspected-fixture.at'=>['sqli_suspected'],
            'error-fixture.be'=>['sql_error_observation'],
            'mixed-fixture.lu'=>['xss_confirmed','sqli_suspected'],
            'mixed-fixture.is'=>['xss_confirmed','sql_error_observation'],
        ] as $host => $codes) $this->setSnapshotComponents($this->finding($host, submitted:$intake), $codes);

        $pilot = self::getContainer()->get(DisclosurePilot::class);
        $preview = $pilot->preview();
        self::assertSame($preview, $pilot->preview(seed:DisclosurePilot::DEFAULT_SEED));
        self::assertEquals(['dach'=>10, 'benelux'=>8, 'nordics'=>7], array_count_values(array_column($preview['groups'], 'region')));
        self::assertEquals(['writer'=>20, 'writer_sql'=>5], array_count_values(array_column($preview['groups'], 'task')));
        self::assertSame([
            'dach'=>['xss'=>14,'sql'=>2,'mixed'=>0],
            'benelux'=>['xss'=>11,'sql'=>1,'mixed'=>1],
            'nordics'=>['xss'=>9,'sql'=>0,'mixed'=>1],
        ], $preview['available']);
        $other = $pilot->preview(seed:'other');
        $firstKeys = array_column($preview['groups'], 'key');
        $otherKeys = array_column($other['groups'], 'key');
        sort($firstKeys);
        sort($otherKeys);
        self::assertNotSame($firstKeys, $otherKeys);
        self::assertEquals(['dach'=>10, 'benelux'=>8, 'nordics'=>7], array_count_values(array_column($other['groups'], 'region')));
    }

    public function testMachineSqlIsAdditionalAndPilotRejectsAnyChangedSelection(): void
    {
        $now = new \DateTimeImmutable();
        $xss = $this->finding('ordinary.de', submitted:$now->modify('-1 day'));
        $older = $this->machineSql('older.dk', submitted:$now->modify('-3 days'));
        $newer = $this->machineSql('recent.nl', submitted:$now->modify('-2 days'));
        $this->machineSql('outside.org', submitted:$now);
        $this->machineSql('suspected.se', 'suspected', $now);
        $this->machineSql('child.prior-contact.de', submitted:$now);
        $this->machineSql('child.prior-rgen.nl', submitted:$now);
        $this->machineSql('claimed.dk', submitted:$now);
        $priorContact = $this->finding('prior-contact.de');
        $priorRgen = $this->finding('prior-rgen.nl');
        $this->db->update('finding', ['contacted_at'=>'2026-11-26 09:00:00'], ['id'=>$priorContact->getId()]);
        $this->db->update('finding', ['private_notes'=>LegacySource::MARKER.'fixture]'], ['id'=>$priorRgen->getId()]);
        $this->db->insert('pipeline_claim', ['resource_key'=>'host:claimed.dk','item_id'=>'fixture','holder'=>'fixture',
            'generation'=>1,'fence'=>1,'acquired_at'=>'2026-11-26T09:00:00Z','lease_until'=>'2026-11-26T09:01:30Z']);

        $pilot = self::getContainer()->get(DisclosurePilot::class);
        self::assertSame(['xss'], array_column($pilot->preview(1)['groups'], 'type'));
        $preview = $pilot->preview(1, sqlMachine:1);
        self::assertSame(['xss','sql_machine'], array_column($preview['groups'], 'type'));
        self::assertSame([[$xss->getId()], [$newer->getId()]], array_map('array_keys', array_column($preview['groups'], 'cases')));
        $application = new \Symfony\Component\Console\Application();
        $command = new \App\Command\DisclosurePilotCommand($pilot, new UiTranslator('de'));
        $application->add($command);
        $tester = new \Symfony\Component\Console\Tester\CommandTester($command);
        $tester->setInputs(['']);
        self::assertSame(0, $tester->execute(['--count'=>'1','--sql-machine'=>'1']));
        self::assertStringContainsString('SQL · Maschine bestätigt', $tester->getDisplay());
        self::assertStringNotContainsString('older.dk', $tester->getDisplay());
        self::assertSame(0, (int)$this->db->fetchOne('SELECT COUNT(*) FROM disclosure_stage_run'));

        $this->db->update('finding', ['contacted_at'=>'2026-11-26 09:00:00'], ['id'=>$newer->getId()]);
        try {
            $pilot->enqueue(1, $preview, 1000000, sqlMachine:1);
            self::fail('A changed preview was accepted.');
        } catch (\DomainException $error) {
            self::assertSame('pilot_changed', $error->getMessage());
        }
        self::assertSame(0, (int)$this->db->fetchOne('SELECT COUNT(*) FROM disclosure_budget'));
        self::assertSame(0, (int)$this->db->fetchOne('SELECT COUNT(*) FROM disclosure_stage_run'));

        $tester->setInputs(['ja']);
        self::assertSame(0, $tester->execute(['--count'=>'1','--sql-machine'=>'1']));
        self::assertEqualsCanonicalizing([$xss->getId(),$older->getId()],
            $this->db->fetchFirstColumn('SELECT finding_id FROM disclosure_stage_run'));
        self::assertTrue($this->state($older, 1, 'waiting', 'pilot_ready')['details']['pilotSql']);
        self::assertArrayNotHasKey('pilotSql', $this->state($xss, 1, 'waiting', 'pilot_ready')['details']);
    }

    public static function sqlCountercheckResults(): array
    {
        return ['evidence'=>[true], 'no evidence'=>[false]];
    }

    #[DataProvider('sqlCountercheckResults')]
    public function testPilotSqlCountercheckControlsEntryToWriterAndAppearsOnWorkflow(bool $confirmed): void
    {
        $this->installCribrumMigration();
        $this->installCribrumRoute();
        if ($confirmed) {
            $this->cribrumSuspicions = [['type'=>'database_error','evidenceRef'=>['excerpt'=>0,'startByte'=>0,'endByte'=>8],
                'confidence'=>0.95,'rationale'=>'database_diagnostic']];
        }
        $container = self::getContainer();
        $finding = $this->machineSql('sql-pilot.de');
        $writer = AiConnectionStore::profileId('zaicoding', 'glm-5.4');
        $store = $container->get(AiConnectionStore::class);
        $store->connect('zaicoding', 'fixture-key', models:['glm-5.4'], role:'writer', confirmSubscription:true);
        try {
            $container->get(SettingsService::class)->save(['ai.round.writer'=>'dry-run','ai.round.writer_sql'=>$writer,'ai.round.reviewer'=>'dry-run',
                FindingAnalysisSuggestion::SETTING=>'fixture']);
            $container->get(ContactRouteService::class)->save($finding, [
                'mode'=>'manual','revision'=>'none','channel'=>'email','destination'=>'security@sql-pilot.de',
            ]);
            $pilot = $container->get(DisclosurePilot::class);
            $preview = $pilot->preview(1, sqlMachine:1);
            self::assertSame(1, $pilot->enqueue(1, $preview, 1000000, sqlMachine:1));
            $this->queue->change($finding->getId(), 'advance');
            $this->queue->once();
            $this->state($finding, 2, 'running');
            $this->queue->once();
            $run = $confirmed ? $this->state($finding, 2, 'running')
                : $this->state($finding, 2, 'blocked', 'cribrum_sql_no_evidence');
            $check = $run['details']['sqlChecks'][$finding->getId()];
            self::assertSame('fixture-analysis', $check['model']);
            self::assertNotNull($check['observationId']);
            self::assertSame($confirmed, $check['evidence'] !== []);
            self::assertSame(0, (int)$this->db->fetchOne('SELECT COUNT(*) FROM ai_text_job'));
            self::assertSame(1, $this->cribrumHttp->getRequestsCount());
            self::assertSame(['budget_id'=>$run['details']['budgetId'], 'charged'=>125],
                $this->db->fetchAssociative('SELECT budget_id,charged FROM disclosure_spend WHERE finding_analysis=1'));

            $html = $this->workflowRequest(new Session(new MockArraySessionStorage()), '/ai/workflow?stage=decision&type=sql_injection')->getContent();
            self::assertStringContainsString('AI countercheck', $html);
            self::assertStringContainsString($confirmed ? 'SQL evidence found' : 'AI countercheck found no SQL evidence', $html);
            self::assertStringContainsString('href="/findings/'.$finding->getId().'"', $html);
            if (!$confirmed) {
                self::assertStringContainsString('href="/findings/'.$finding->getId().'" data-workflow-open', $html);
                self::assertNull($this->queue->once());
                self::assertSame(0, $this->gmailCalls);
                return;
            }

            $this->queue->once();
            $this->state($finding, 3, 'running');
            $this->queue->once();
            $details = $this->state($finding, 3, 'running')['details'];
            self::assertSame('writer_sql', $details['writerTask']);
            $worker = $container->get(ReportRoundWorker::class);
            $job = $worker->claim();
            self::assertNotNull($job);
            self::assertSame('glm-5.4', $job['config']['profile']['model']);
            self::assertSame([['label'=>'SQL injection','certainty'=>'confirmed']], $job['input']['selected_findings']);
            $worker->finish($job, ['state'=>'done','result'=>['subject'=>'Security report','opening'=>'Hello.','closing'=>'Thank you.']]);
            $this->queue->once();
            $this->state($finding, 4, 'running');
            $draft = $container->get(CaseEmailQueue::class)->draft($finding, $details['round'], $details['writer'], withReviewMembers:true);
            self::assertStringContainsString('Die automatisierte Prüfung hat den SQL-Injection-Befund bestätigt', $draft['body']);
            self::assertSame([['code'=>'sqli_confirmed','certainty'=>'confirmed']], $draft['members'][0]['components']);
            $this->queue->once();
            $review = $worker->claim();
            self::assertSame($draft['members'], $review['input']['disclosure']['members']);
            $worker->finish($review, ['state'=>'done','result'=>['verdict'=>'approved','feedback'=>'Fixture passed.',
                'checks'=>array_fill_keys(ReportRoundAdapter::DISCLOSURE_CHECKS, true),'coverage'=>[true],'openPoints'=>[]]]);
            $this->queue->once();
            $this->state($finding, 4, 'done');
            self::assertSame(0, $this->gmailCalls);
            $this->queue->change($finding->getId(), 'advance');
            $this->queue->once();
            $this->state($finding, 5, 'waiting', 'gmail_ready');
            self::assertSame(0, $this->gmailCalls);
            $this->queue->change($finding->getId(), 'gmail');
            $this->queue->once();
            $this->state($finding, 5, 'done');
            self::assertSame(1, $this->gmailCalls);
        } finally {
            $store->disconnect('zaicoding', $store->connections()['zaicoding']['generation']);
        }
    }

    public function testPilotPrefersIntakeRecencyAndFillsOnlyTheShortfallWithOlderCases(): void
    {
        foreach (['oldest'=>'2026-08-01', 'fallback'=>'2026-09-01', 'recent'=>'2026-11-15', 'newest'=>'2026-11-16'] as $host => $date) {
            $this->finding($host.'-fixture.de', submitted:new \DateTimeImmutable($date.' 12:00:00'));
        }
        $pilot = self::getContainer()->get(DisclosurePilot::class);
        $quotas = ['dach'=>3, 'benelux'=>0, 'nordics'=>0];
        $since = new \DateTimeImmutable('2026-11-01');
        $preview = $pilot->preview(quotas:$quotas, sqlMin:0, since:$since);
        self::assertSame(['newest-fixture.de', 'recent-fixture.de', 'fallback-fixture.de'], array_map(
            static fn (array $group) => reset($group['hosts']), $preview['groups']));
        self::assertSame([false, false, true], array_column($preview['groups'], 'older'));
        self::assertSame($preview, $pilot->preview(quotas:$quotas, sqlMin:0, seed:'different', since:$since));
        self::assertSame(DisclosurePilot::since(30)->format('Y-m-d'), $pilot->preview()['since']);

        $application = new \Symfony\Component\Console\Application();
        $command = new \App\Command\DisclosurePilotCommand($pilot, new UiTranslator('en'));
        $application->add($command);
        $tester = new \Symfony\Component\Console\Tester\CommandTester($command);
        $args = ['--dach'=>3, '--benelux'=>0, '--nordics'=>0, '--sql-min'=>0, '--since'=>'2026-11-01'];
        self::assertSame(0, $tester->execute($args, ['interactive'=>false]));
        self::assertStringContainsString('Recency gap since 2026-11-01. Older groups selected (1).', $tester->getDisplay());
        self::assertSame(2, $tester->execute($args + ['--max-age-days'=>30]));
        self::assertSame(2, $tester->execute(array_replace($args, ['--since'=>'2026-02-30'])));
        self::assertSame(0, $tester->execute(['--max-age-days'=>30], ['interactive'=>false]));
    }

    public function testPilotAndStageTwoShareTheOperatorAndRegistrableDomainGate(): void
    {
        $domainCase = $this->finding('current.fixture-domain.de');
        $this->finding('sibling.fixture-domain.de');
        $this->db->insert('gmail_sync_receipt', [
            'id'=>str_repeat('a', 64), 'account'=>'writer@example.invalid', 'hostname'=>'old.fixture-domain.de',
            'message_id'=>'older_sent', 'status'=>'sent', 'sent_at'=>time()-86400,
        ]);
        $operatorCase = $this->finding('current.fixture-operator.nl');
        $earlier = $this->finding('old.fixture-owner.be');
        $directory = self::getContainer()->get(OperatorDirectory::class);
        $fixture = new OperatorFixture();
        $operator = $fixture->operator($directory, 'contacted-operator', 'current.fixture-operator.nl', 'NL');
        $directory->recordHost($operator, 'operator', $fixture->evidence('old.fixture-owner.be', 'previously contacted site'));
        $this->db->insert('disclosure_activity', [
            'id'=>(string)Uuid::v7(), 'finding_id'=>$earlier->getId(), 'activity'=>'reported', 'channel'=>'web',
            'recipient'=>'fixture-owner.be', 'occurred_on'=>'2026-11-20', 'recorded_at'=>'2026-11-20 10:00:00',
        ]);
        $available = $this->finding('current.unrelated.be');
        $preview = self::getContainer()->get(DisclosurePilot::class)->preview();
        self::assertSame(2, $preview['excluded']);
        self::assertSame([$available->getId()], array_keys($preview['groups'][0]['cases']));
        self::assertCount(1, $preview['groups']);

        $this->contacts = [['channel'=>'email','value'=>'security@current.fixture-operator.nl']];
        $this->queue->enqueue($operatorCase, 2);
        $this->stepResearch();
        $this->queue->once();
        $run = $this->state($operatorCase, 2, 'blocked', 'operator_contacted');
        self::assertSame(['defer'], DisclosureStageQueue::actions($run));
        $id = $operatorCase->getId();
        $path = '/findings/'.$id;
        $session = new Session(new MockArraySessionStorage());
        $case = $this->workflowRequest($session, $path.'?tab=disclosure');
        self::assertSame(200, $case->getStatusCode());
        $document = new \DOMDocument();
        @$document->loadHTML($case->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($document);
        $form = $xpath->query('//form[@action="'.$path.'/contact-override"]');
        self::assertSame(1, $form->length);
        $fields = [];
        foreach ($xpath->query('.//input', $form->item(0)) as $node) {
            $fields[$node->getAttribute('name')] = $node->getAttribute('value');
        }
        self::assertSame(403, $this->workflowRequest($session, $path.'/contact-override', array_replace($fields, ['_token'=>'bad']))->getStatusCode());
        self::assertSame(303, $this->workflowRequest($session, $path.'/contact-override', $fields)->getStatusCode());
        $resumed = $this->state($operatorCase, 2, 'running');
        self::assertSame([$id], $resumed['details']['contactOverrides']);
        self::assertContains('contact_overridden', array_column($resumed['history'], 'reason'));
        $this->queue->once();
        $this->state($operatorCase, 2, 'done');

        $this->queue->enqueue($domainCase, 2);
        $this->stepResearch();
        $this->queue->once();
        $this->state($domainCase, 2, 'blocked', 'operator_contacted');
    }

    public function testPilotFillsRegionalShortfallAndShowsCustomQuotas(): void
    {
        $this->finding('only.example.ch');
        $this->finding('xss.example.nl');
        $this->setSnapshotComponents($this->finding('sql.example.lu'), ['sqli_suspected']);
        $this->finding('xss.example.dk');
        $this->finding('xss.example.fi');
        $pilot = self::getContainer()->get(DisclosurePilot::class);
        $application = new \Symfony\Component\Console\Application();
        $command = new \App\Command\DisclosurePilotCommand($pilot, new UiTranslator('de'));
        $application->add($command);
        $tester = new \Symfony\Component\Console\Tester\CommandTester($command);
        $tester->setInputs(['nein']);
        self::assertSame(0, $tester->execute(['--dach'=>3, '--benelux'=>1, '--nordics'=>1, '--sql-min'=>1, '--seed'=>'fixture']));
        self::assertStringContainsString('DACH: 1 von 3 verfügbar.', $tester->getDisplay());
        self::assertStringContainsString('Writer XSS: 4 · Writer SQL: 1', $tester->getDisplay());
        self::assertSame(0, (int)$this->db->fetchOne('SELECT COUNT(*) FROM disclosure_stage_run'));

        $quotas = ['dach'=>1, 'benelux'=>0, 'nordics'=>1];
        $withSql = $pilot->preview(quotas:$quotas, sqlMin:1, seed:'fixture');
        self::assertCount(2, $withSql['groups']);
        self::assertSame('host:sql.example.lu', array_column($withSql['groups'], 'key', 'task')['writer_sql']);
        $withoutSql = $pilot->preview(quotas:$quotas, sqlMin:0, seed:'fixture');
        self::assertEqualsCanonicalizing(['dach','nordics'], array_column($withoutSql['groups'], 'region'));

        $tester->setInputs(['ja']);
        self::assertSame(0, $tester->execute(['--dach'=>1, '--benelux'=>0, '--nordics'=>1, '--count'=>2, '--sql-min'=>1, '--seed'=>'fixture']));
        self::assertEqualsCanonicalizing(array_column($withSql['groups'], 'key'),
            $this->db->fetchFirstColumn("SELECT json_extract(details,'$.pilotGroup') FROM disclosure_stage_run"));
    }

    private function setSnapshotComponents(Finding $finding, array $codes, array $certainties = []): void
    {
        $revision = $this->db->fetchAssociative('SELECT * FROM finding_report_revision WHERE finding_id=? ORDER BY revision DESC LIMIT 1',
            [$finding->getId()]);
        $snapshot = json_decode($revision['snapshot_json'], true, flags: JSON_THROW_ON_ERROR);
        $snapshot['components'] = array_map(static fn (string $code): array => ['code'=>$code]
            + (isset($certainties[$code]) ? ['certainty'=>$certainties[$code]] : []), $codes);
        $snapshot['decisionRevision'] = ++$revision['revision'];
        $json = json_encode($snapshot, JSON_THROW_ON_ERROR);
        $revision['snapshot_json'] = $json;
        $revision['snapshot_sha256'] = hash('sha256', $json);
        $this->db->insert('finding_report_revision', $revision);
    }

    public function testEnqueueEndpointChecksCsrfAndReportsResultsPerCase(): void
    {
        $finding = $this->finding('example.org');
        $session = new Session(new MockArraySessionStorage());
        $kernel = self::getContainer()->get('http_kernel');
        $get = Request::create('/findings');
        $get->setSession($session);
        $html = $kernel->handle($get)->getContent();
        self::assertSame(1, preg_match('/data-batch-token="([^"]+)"/', $html, $matches));
        $post = static function (string $token, string $budget = '1.25') use ($kernel, $session, $finding) {
            $body = ['_token'=>$token,'ids'=>[$finding->getId(),(string)Uuid::v7()],'target'=>2,'budget'=>$budget];
            $request = Request::create('/stages/enqueue','POST', server:['CONTENT_TYPE'=>'application/json'], content:json_encode($body, JSON_THROW_ON_ERROR));
            $request->setSession($session);
            return $kernel->handle($request);
        };
        self::assertSame(403,$post('invalid')->getStatusCode());
        self::assertSame(400,$post($matches[1], '1000.01')->getStatusCode());
        $response = $post($matches[1]);
        self::assertSame(200,$response->getStatusCode(), $response->getContent());
        $result = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR)['results'];
        self::assertSame(['applied','failed'], array_column($result, 'status'));
        self::assertSame(2, $result[0]['target']);
        self::assertSame(1250000, (int)$this->db->fetchOne('SELECT limit_microusd FROM disclosure_budget'));
    }

    public function testWorkflowShowsEvidenceAndFencesHoldDeferContactAndAdvanceActions(): void
    {
        $finding = $this->finding('case.example.org');
        $id = $finding->getId();
        $session = new Session(new MockArraySessionStorage());
        $empty = $this->workflowRequest($session, '/ai/workflow');
        self::assertSame(200, $empty->getStatusCode());
        self::assertStringContainsString('Workflow rules can queue cases automatically', $empty->getContent());
        self::assertStringContainsString('href="/ai/gmail-follow-up"', $empty->getContent());
        foreach (['stages/enqueue', 'stages/advance', 'stages/hold', 'stages/defer', 'stages/resume', 'stages/contact', 'stages/feedback', 'gmail/batch'] as $action) {
            self::assertSame(403, $this->workflowRequest($session, '/'.$action, ['_token'=>'invalid', '_board'=>'1'])->getStatusCode(), $action);
        }

        $this->queue->enqueue($finding, 1);
        $research = $this->workflowRequest($session, '/ai/workflow?stage=research&tld=generic&state=running');
        self::assertStringContainsString('case.example.org', $research->getContent());
        self::assertStringContainsString('Cross-Site Scripting</span>', $research->getContent());
        self::assertStringNotContainsString('unclassified', $research->getContent());
        self::assertStringContainsString('data-workflow-row', $this->workflowRequest($session,
            '/ai/workflow?stage=research&type=xss_confirmed')->getContent());
        $fields = $this->workflowFields($research->getContent(), $id, 'research');
        self::assertSame(303, $this->workflowRequest($session, '/stages/hold', $fields + ['target'=>''])->getStatusCode());
        $held = $this->state($finding, 1, 'waiting', 'held');
        $this->workflowRequest($session, '/stages/advance', $fields + ['target'=>'5']);
        self::assertSame($held, $this->queue->current($id), 'An old selection cannot advance a changed run.');
        $fields['selection'] = [$id.':'.DisclosureStageQueue::revision($held)];
        $this->workflowRequest($session, '/stages/defer', $fields + ['target'=>'']);
        $deferred = $this->state($finding, 1, 'waiting', 'deferred');
        $fields['selection'] = [$id.':'.DisclosureStageQueue::revision($deferred)];
        $this->workflowRequest($session, '/stages/resume', $fields);
        $resumed = $this->state($finding, 1, 'waiting', 'held');
        $fields['selection'] = [$id.':'.DisclosureStageQueue::revision($resumed)];
        $this->workflowRequest($session, '/stages/advance', $fields + ['target'=>'1']);
        $this->state($finding, 1, 'running');
        $this->contacts = [
            ['channel'=>'email', 'value'=>'one@case.example.org'],
            ['channel'=>'email', 'value'=>'two@case.example.org'],
        ];
        $this->stepResearch();

        $decision = $this->workflowRequest($session, '/ai/workflow?stage=decision&tld=generic', locale: 'de')->getContent();
        self::assertStringContainsString('Entscheidung offen', $decision);
        self::assertStringContainsString('Zielstufe erreicht', $decision);
        self::assertStringContainsString('two@case.example.org', $decision);
        self::assertStringContainsString('https://case.example.org/.well-known/security.txt', $decision);
        self::assertStringContainsString('Cross-Site Scripting</span>', $decision);
        self::assertStringNotContainsString('>unclassified</span>', $decision);
        self::assertStringContainsString('data-workflow-row', $this->workflowRequest($session, '/ai/workflow?stage=decision&type=xss_confirmed')->getContent());
        self::assertStringNotContainsString('data-workflow-row', $this->workflowRequest($session, '/ai/workflow?stage=decision&tld=dach')->getContent());
        self::assertStringNotContainsString('data-workflow-row', $this->workflowRequest($session, '/ai/workflow?stage=decision&type=other')->getContent());
        $fields = $this->workflowFields($decision, $id, 'decision');
        $attempt = $this->queue->current($id)['details']['research']['security_txt'];
        self::assertSame(303, $this->workflowRequest($session, '/stages/contact', $fields + [
            'case'=>$id, 'revision'=>'none', 'attempt_id'=>$attempt, 'contact_index'=>'1',
        ])->getStatusCode());
        self::assertSame('two@case.example.org', self::getContainer()->get(ContactRouteService::class)->state($finding)['selected']['destination']);
        $this->state($finding, 1, 'done');
        $this->workflowRequest($session, '/stages/advance', $fields + ['target'=>'4']);
        self::assertSame(4, $this->state($finding, 2, 'running')['target']);

        $french = $this->finding('country.example.fr');
        $this->queue->enqueue($french, 1);
        self::assertStringNotContainsString('country.example.fr', $this->workflowRequest($session, '/ai/workflow?stage=research&tld=generic')->getContent());
        self::assertStringContainsString('country.example.fr', $this->workflowRequest($session, '/ai/workflow?stage=research&tld=other')->getContent());
    }

    private function workflowRequest(Session $session, string $path, ?array $fields = null, string $locale = 'en'): \Symfony\Component\HttpFoundation\Response
    {
        $request = Request::create($path, $fields === null ? 'GET' : 'POST', $fields ?? [], ['lbb_locale'=>$locale]);
        $request->setSession($session);
        return self::getContainer()->get('http_kernel')->handle($request);
    }

    private function workflowFields(string $html, string $id, string $segment = 'gmail'): array
    {
        self::assertSame(1, preg_match('/name="_token" value="([^"]+)"/', $html, $token));
        self::assertSame(1, preg_match('/value="('.preg_quote($id, '/').':[0-9a-f]{64})"/', $html, $selection));
        return ['_token'=>$token[1], '_board'=>'1', '_return'=>'/ai/workflow?stage='.$segment, 'selection'=>[$selection[1]]];
    }
}
