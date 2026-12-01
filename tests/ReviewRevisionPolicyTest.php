<?php

declare(strict_types=1);

namespace App\Tests;

use App\Command\{DisclosureRetryCommand, StageGmailApproveExactCommand, StageGmailAuditSnapshotCommand, StageGmailCommand};
use App\Entity\{Finding, RetestRun};
use App\Service\{
    CaseEmailQueue, ContactRouteService, ContactWorkflowRules, DisclosureStageQueue, EmailPreparationService, FindingService,
    GmailDraftGatewayInterface, GmailDraftService, RecipientDomainCheck, ReportProjectionService, ReportRoundAdapter,
    ReportRoundService, ReportRoundWorker, ReviewRevisionPolicy, SettingsService, UiTranslator, WorkerProofResolver
};
use App\Tests\Support\RecipientDnsFixture;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\{LoggerInterface, NullLogger};
use Symfony\Component\Console\{
    Application, Command\Command, EventListener\ErrorListener, Input\ArgvInput, Output\BufferedOutput, Tester\CommandTester
};
use Symfony\Bundle\FrameworkBundle\Console\Application as FrameworkApplication;
use Symfony\Component\EventDispatcher\EventDispatcher;

final class ReviewRevisionPolicyTest extends DatabaseTestCase
{
    private Connection $db;
    private DisclosureStageQueue $queue;
    private ReportRoundWorker $worker;
    private const HOST = 'review-policy.example.test';
    private const TEXT = [
        'subject'=>'Notice', 'opening'=>'The introduction is imprecise. This sentence stays.', 'closing'=>'Thank you for your time.',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->db = $this->entityManager->getConnection();
        $this->dropClaims();
        $this->db->executeStatement('DROP TABLE disclosure_stage_run');
        foreach (['20261022000000','20261124000000','20261124030000','20261124040000','20261124060000',
            '20261124070000','20261124080000','20261126020000','20261126030000','20261126160000','20261126160200','20261127120000'] as $version) {
            require_once dirname(__DIR__).'/migrations/Version'.$version.'.php';
            $class = 'DoctrineMigrations\\Version'.$version;
            $migration = new $class($this->db, new NullLogger());
            $migration->up(new Schema());
            foreach ($migration->getSql() as $sql) $this->db->executeStatement($sql->getStatement(), $sql->getParameters(), $sql->getTypes());
        }
        $container = self::getContainer();
        $container->set(RecipientDomainCheck::class, new RecipientDomainCheck(new RecipientDnsFixture()));
        $gateway = $this->createMock(GmailDraftGatewayInterface::class);
        $gateway->method('configured')->willReturn(false);
        $container->set(GmailDraftGatewayInterface::class, $gateway);
        $container->set(GmailDraftService::class, new GmailDraftService($this->db, $container->get(EmailPreparationService::class),
            $gateway, 'reports@example.invalid', $container->get(CaseEmailQueue::class)));
        $container->get(SettingsService::class)->save([
            'ai.round.writer'=>'dry-run', 'ai.round.reviewer'=>'dry-run', 'stages.review_revisions'=>'2',
        ]);
        $this->queue = $container->get(DisclosureStageQueue::class);
        $this->worker = $container->get(ReportRoundWorker::class);
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) $this->dropClaims();
        parent::tearDown();
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testExternalFixRequiresANewerExactApproval(bool $legacyHistory): void
    {
        $finding = $this->atFirstReview();
        $this->finishReview();
        $this->queue->once();
        $this->queue->once();
        $ready = $this->currentRun($finding);
        self::assertSame('gmail_ready', $ready['reason']);
        $audit = $this->queue->gmailAuditSnapshot(self::HOST, $ready['id']);

        $retry = $this->tester(new DisclosureRetryCommand($this->queue, new UiTranslator('en')));
        $retry->setInputs(['yes']);
        $hint = "Use the confirmed location. See https://docs.example.test/reference?field=private-note "
            .'reference.txt#private-note ?field=private-note';
        $path = $this->hintFile($hint);
        try {
            self::assertSame(Command::SUCCESS, $retry->execute([
                '--reason'=>'redraft', '--host'=>[self::HOST], '--fix-hint-file'=>$path, '--audit-version'=>'7',
            ]), $retry->getDisplay());
        } finally {
            unlink($path);
        }
        self::assertStringNotContainsString('private-note', $retry->getDisplay());
        $fix = $this->currentRun($finding)['details']['externalFix'];
        self::assertSame(['Use the confirmed location. See <URL> <URL> <URL>', 7, $audit['content_sha256']],
            [$fix['hint'], $fix['auditVersion'], $fix['contentSha256']]);

        $this->queue->once();
        $writerId = $this->currentRun($finding)['details']['writer'];
        $config = json_decode($this->db->fetchOne('SELECT config FROM ai_text_job WHERE id=?', [$writerId]), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($fix['hint'], $config['externalReview']['feedback']);
        $writer = $this->claim('writer');
        self::assertSame(['verdict'=>'changes_requested', 'feedback'=>$fix['hint']], $writer['input']['review']);
        self::assertStringNotContainsString('private-note', json_encode($writer['input'], flags: JSON_THROW_ON_ERROR));
        $this->worker->finish($writer, ['state'=>'done', 'result'=>['subject'=>'Unused subject'] + self::TEXT]);
        $this->queue->once();
        $retryRun = $this->currentRun($finding);
        self::assertSame([3, 'running', null], [$retryRun['stage'], $retryRun['state'], $retryRun['reason']]);
        $fix += ['redraftRetried'=>true];
        self::assertSame($fix, $retryRun['details']['externalFix']);
        $this->queue->once();
        $writer = $this->claim('writer');
        self::assertSame($fix['hint'], $writer['input']['review']['feedback']);
        $this->worker->finish($writer, ['state'=>'done', 'result'=>self::TEXT]);
        $this->queue->once();
        $held = $this->currentRun($finding);
        self::assertSame([3, 'blocked', 'rejected_content', 1], [$held['stage'], $held['state'], $held['reason'], $held['details']['reviews']]);
        self::assertSame($fix, $held['details']['externalFix']);
        self::assertNull($this->worker->claim());

        $path = $this->hintFile('Use the confirmed location.');
        try {
            foreach ([[], ['--audit-version'=>'3']] as $version) {
                self::assertSame(Command::FAILURE, $retry->execute($version + [
                    '--reason'=>'redraft', '--host'=>[self::HOST], '--fix-hint-file'=>$path, '--dry-run'=>true,
                ]));
                self::assertSame("fix_hint_audit_version_too_old\n", $retry->getDisplay());
                self::assertSame($held, $this->currentRun($finding));
            }
        } finally {
            unlink($path);
        }

        $exact = $this->tester(new StageGmailApproveExactCommand($this->queue));
        self::assertSame(Command::FAILURE, $exact->execute([
            '--host'=>self::HOST, '--run-id'=>$held['id'], '--revision'=>DisclosureStageQueue::revision($held),
            '--content-sha256'=>$audit['content_sha256'], '--route-evidence-sha256'=>$audit['route_evidence_sha256'],
            '--audit-version'=>'7', '--yes'=>true,
        ]));
        self::assertSame('external_fix_open', json_decode($exact->getDisplay(), true, flags: JSON_THROW_ON_ERROR)['code']);
        $gmail = $this->tester(new StageGmailCommand($this->queue, self::getContainer()->get(ContactWorkflowRules::class), new UiTranslator('en')));
        self::assertSame(Command::FAILURE, $gmail->execute(['--host'=>[self::HOST], '--yes'=>true]));
        self::assertStringContainsString('external_fix_open', $gmail->getDisplay());

        // An unrelated change allows review of the new text while the external objection stays open.
        $retry->setInputs(['yes']);
        self::assertSame(Command::SUCCESS, $retry->execute(['--reason'=>'redraft', '--host'=>[self::HOST]]));
        $this->queue->once();
        $writer = $this->claim('writer');
        self::assertSame($fix['hint'], $writer['input']['review']['feedback']);
        $this->worker->finish($writer, ['state'=>'done', 'result'=>['closing'=>'Thank you for reading.'] + self::TEXT]);
        $this->queue->once();
        $this->queue->once();
        $review = $this->claim('review');
        self::assertSame($fix['hint'], $review['input']['external_review']['feedback']);
        self::assertStringContainsString(self::TEXT['opening'], $review['input']['disclosure']['body']);
        $objection = 'Use a specific sentence in the introduction.';
        $this->worker->finish($review, ['state'=>'done', 'result'=>self::verdict('claims_supported', $objection)]);
        $this->queue->once();
        $this->worker->finish($this->claim('revision'), ['state'=>'done', 'result'=>['closing'=>'Thank you for your consideration.'] + self::TEXT]);
        $this->queue->once();
        $review = $this->claim('review');
        self::assertSame($objection, $review['input']['review']['feedback']);
        self::assertSame($fix['hint'], $review['input']['external_review']['feedback']);
        $this->worker->finish($review, ['state'=>'done', 'result'=>self::verdict()]);
        $this->queue->once();
        $this->queue->once();
        $ready = $this->currentRun($finding);
        self::assertSame([5, 'waiting', 'external_fix_open', 3, 1],
            [$ready['stage'], $ready['state'], $ready['reason'], $ready['details']['reviews'], $ready['details']['revisions']]);
        self::assertSame($fix, $ready['details']['externalFix']);
        if ($legacyHistory) {
            $older = ['auditVersion'=>9, 'id'=>'older-objection', 'supersededAt'=>time()] + $fix;
            $this->db->executeStatement("UPDATE disclosure_stage_run SET reason='gmail_ready',
                details=json_set(json_remove(details,'$.externalFix'), '$.externalFixHistory', json(?)) WHERE id=?",
                [json_encode([$older, $fix + ['resolvedAt'=>time(), 'resolvedBy'=>$ready['details']['writer']]], JSON_THROW_ON_ERROR), $ready['id']]);
            $ready = $this->currentRun($finding);
        }
        self::assertSame(Command::FAILURE, $gmail->execute(['--host'=>[self::HOST], '--yes'=>true]));
        self::assertStringContainsString('external_fix_open', $gmail->getDisplay());

        $snapshot = $this->tester(new StageGmailAuditSnapshotCommand($this->queue));
        $scope = ['--host'=>self::HOST, '--run-id'=>$ready['id']];
        self::assertSame(Command::SUCCESS, $snapshot->execute($scope));
        $revised = json_decode($snapshot->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('external_fix_open', $revised['status']);
        self::assertNotSame($audit['content_sha256'], $revised['content_sha256']);
        $approvalVersion = $legacyHistory ? 10 : 8;
        $approval = $scope + [
            '--revision'=>$revised['revision'], '--content-sha256'=>$revised['content_sha256'],
            '--route-evidence-sha256'=>$revised['route_evidence_sha256'], '--audit-version'=>(string)$approvalVersion, '--yes'=>true,
        ];
        foreach ([
            ['external_fix_open', ['--audit-version'=>'6']],
            ['external_fix_open', ['--audit-version'=>(string)($approvalVersion - 1)]],
            ['gmail_content_changed', ['--content-sha256'=>$audit['content_sha256']]],
            ['contact_evidence_changed', ['--route-evidence-sha256'=>str_repeat('0', 64)]],
        ] as [$code, $override]) {
            self::assertSame(Command::FAILURE, $exact->execute($override + $approval));
            self::assertSame($code, json_decode($exact->getDisplay(), true, flags: JSON_THROW_ON_ERROR)['code']);
            self::assertSame($ready, $this->currentRun($finding));
        }
        self::assertSame(Command::SUCCESS, $exact->execute($approval), $exact->getDisplay());
        $pending = $this->currentRun($finding);
        self::assertSame(['running', null], [$pending['state'], $pending['reason']]);
        self::assertArrayNotHasKey('externalFix', $pending['details']);
        $settled = end($pending['details']['externalFixHistory']);
        self::assertSame([7, $approvalVersion, $revised['content_sha256']],
            [$settled['auditVersion'], $settled['approvalAuditVersion'], $settled['approvalContentSha256']]);
        self::assertSame(Command::SUCCESS, $snapshot->execute($scope));
        self::assertSame('pending', json_decode($snapshot->getDisplay(), true, flags: JSON_THROW_ON_ERROR)['status']);
    }

    #[TestWith([7])]
    #[TestWith([8])]
    public function testDisclosureRetryCanReplaceAnOpenHintAtTheSameOrHigherAuditVersion(int $version): void
    {
        $finding = $this->atGmailReady();
        $this->redraftWithHint(self::HOST, 7, 'Use the confirmed location.');
        $fix = $this->currentRun($finding)['details']['externalFix'];
        for ($attempt = 0; $attempt < 2; ++$attempt) {
            $this->queue->once();
            $this->worker->finish($this->claim('writer'), ['state'=>'done', 'result'=>self::TEXT]);
            $this->queue->once();
        }

        $this->redraftWithHint(self::HOST, $version, 'Clarify the confirmed location.');
        $details = $this->currentRun($finding)['details'];
        self::assertSame($version, $details['externalFix']['auditVersion']);
        self::assertSame('Clarify the confirmed location.', $details['externalFix']['hint']);
        self::assertSame($fix['id'], $details['externalFixHistory'][0]['id']);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testBundleTransfersAnOpenExternalFixToTheLead(bool $leadHasFix): void
    {
        $lead = $this->atGmailReady();
        $leadRun = $this->currentRun($lead);
        $memberHost = 'review-policy-member.example2.test';
        $member = $this->atGmailReady($memberHost);
        $hint = 'Use the confirmed location for the second site.';
        $this->redraftWithHint($memberHost, 7, $hint);
        $memberRun = $this->currentRun($member);
        $expectedFix = $memberRun['details']['externalFix'];
        if ($leadHasFix) {
            $leadHint = 'Keep the first site in scope.';
            $this->redraftWithHint(self::HOST, 9, $leadHint);
            $expectedFix = $this->currentRun($lead)['details']['externalFix'];
            $expectedFix['hint'] = $leadHint."\n".$hint;
        }

        $routes = self::getContainer()->get(ContactRouteService::class);
        $routes->save($member, ['mode'=>'manual', 'revision'=>$routes->state($member)['revision'], 'channel'=>'email',
            'destination'=>'security@'.self::HOST]);
        $preview = $this->queue->bundleMailboxesPreview();
        self::assertSame([$memberRun['id']], array_keys($preview['groups'][$leadRun['id']]['sources'] ?? []));
        self::assertSame(1, $this->queue->bundleMailboxes($preview));
        $merged = $this->currentRun($lead);
        self::assertSame($leadRun['id'], $this->currentRun($member)['id']);
        self::assertSame($expectedFix, $merged['details']['externalFix']);
        if ($leadHasFix) {
            self::assertSame($memberRun['details']['externalFix']['id'], $merged['details']['externalFixHistory'][0]['id']);
        }

        $this->queue->once();
        $writer = $this->claim('writer');
        self::assertSame($expectedFix['hint'], $writer['input']['review']['feedback']);
        $this->worker->finish($writer, ['state'=>'done', 'result'=>self::TEXT]);
        $this->queue->once();
        $this->queue->once();
        $review = $this->claim('review');
        self::assertSame($expectedFix['hint'], $review['input']['external_review']['feedback']);
        $this->worker->finish($review, ['state'=>'done', 'result'=>['coverage'=>[true, true]] + self::verdict()]);
        $this->queue->once();
        $this->queue->once();

        $snapshot = $this->queue->gmailAuditSnapshot(self::HOST, $leadRun['id']);
        self::assertSame('external_fix_open', $snapshot['status']);
        $approval = $this->tester(new StageGmailApproveExactCommand($this->queue));
        $options = ['--host'=>self::HOST, '--run-id'=>$leadRun['id'], '--revision'=>$snapshot['revision'],
            '--content-sha256'=>$snapshot['content_sha256'], '--route-evidence-sha256'=>$snapshot['route_evidence_sha256'], '--yes'=>true];
        self::assertSame(Command::FAILURE, $approval->execute($options + ['--audit-version'=>(string)$expectedFix['auditVersion']]));
        self::assertSame('external_fix_open', json_decode($approval->getDisplay(), true, flags: JSON_THROW_ON_ERROR)['code']);
        self::assertSame(Command::SUCCESS, $approval->execute($options + ['--audit-version'=>(string)($expectedFix['auditVersion'] + 1)]),
            $approval->getDisplay());
    }

    public function testMergedBundleKeepsOperatorBlockersFromBothOpenFixes(): void
    {
        $container = self::getContainer();
        $container->get(SettingsService::class)->save(['stages.review_revisions'=>'0']);
        $leadHint = 'B3: Clarify the scope.';
        $memberHint = 'B2: Confirm the operator.';
        $memberHost = 'review-policy-member.example2.test';
        $lead = $this->atAuditCheckpoint(self::HOST);
        $member = $this->atAuditCheckpoint($memberHost);
        foreach ([
            [$lead, self::HOST, 9, $leadHint, ['B3', 'B8']],
            [$member, $memberHost, 7, $memberHint, ['B2', 'B8']],
        ] as [$finding, $host, $version, $hint, $blockers]) {
            $run = $this->currentRun($finding);
            $audit = $this->queue->gmailAuditSnapshot($host, $run['id']);
            $this->queue->decideExternalAudit($host, $run['id'], $audit['content_sha256'], $version,
                $audit['revision'], $audit['route_evidence_sha256'], $hint, true, $blockers);
        }
        $routes = $container->get(ContactRouteService::class);
        $routes->save($member, ['mode'=>'manual', 'revision'=>$routes->state($member)['revision'], 'channel'=>'email',
            'destination'=>'security@'.self::HOST]);

        self::assertSame(1, $this->queue->bundleMailboxes($this->queue->bundleMailboxesPreview()));
        $merged = $this->currentRun($lead);
        self::assertSame($merged['id'], $this->currentRun($member)['id']);
        $fix = $merged['details']['externalFix'];
        self::assertSame([9, $leadHint."\n".$memberHint, ['B3', 'B8', 'B2']], [$fix['auditVersion'], $fix['hint'], $fix['blockers']]);

        $this->queue->once();
        $writer = $this->claim('writer');
        $this->worker->finish($writer, ['state'=>'done', 'result'=>self::TEXT]);
        $run = $this->currentRun($lead);
        $draft = $container->get(CaseEmailQueue::class)->draft($lead, $run['details']['round'], $writer['id']);
        // Mark the rendered bundle content as previously rejected so this writer result exercises the retry decision.
        $this->db->executeStatement("UPDATE disclosure_stage_run SET details=json_insert(details,
            '$.externalFixHistory[#]', json_object('contentSha256', ?)) WHERE id=?",
            [DisclosureStageQueue::gmailContentHash($draft), $run['id']]);
        $this->queue->once();

        $parked = $this->currentRun($lead);
        self::assertSame([3, 'waiting', 'external_fix_open'], [$parked['stage'], $parked['state'], $parked['reason']]);
        self::assertSame($fix, $parked['details']['externalFix']);
        self::assertFalse($this->queue->pending());
        self::assertNull($this->worker->claim());
    }

    public function testDisclosureRetryRejectsFixHintFilesInReplacementRuns(): void
    {
        $finding = $this->atGmailReady();
        $run = $this->currentRun($finding);
        $this->db->executeStatement("UPDATE disclosure_stage_run SET stage=4,target=4,reason='replace_ready',
            details=json_set(details,'$.replaceOf',json_object('attemptId',?)) WHERE id=?", [$run['id'], $run['id']]);
        $replacing = $this->currentRun($finding);
        $retry = $this->tester(new DisclosureRetryCommand($this->queue, new UiTranslator('en')));
        $path = $this->hintFile('Use the confirmed location.');
        try {
            foreach ([false, true] as $dryRun) {
                $retry->setInputs(['yes']);
                self::assertSame(Command::FAILURE, $retry->execute([
                    '--reason'=>'redraft', '--host'=>[self::HOST], '--fix-hint-file'=>$path, '--audit-version'=>'7', '--dry-run'=>$dryRun,
                ]));
                self::assertSame("fix_hint_replacement_unsupported\n", $retry->getDisplay());
                self::assertSame($replacing, $this->currentRun($finding));
            }
        } finally {
            unlink($path);
        }
    }

    public function testDisclosureRetryRequiresOneHostAndPositiveAuditVersion(): void
    {
        $retry = $this->tester(new DisclosureRetryCommand($this->queue, new UiTranslator('en')));
        $path = $this->hintFile('Audit feedback.');
        try {
            foreach ([
                [],
                ['--host'=>[self::HOST, self::HOST]],
                ['--host'=>[self::HOST], '--audit-version'=>'0'],
                ['--host'=>[self::HOST], '--reason'=>'stale'],
                ['--host'=>[self::HOST], '--fix-hint-file'=>$path.'.missing'],
            ] as $options) {
                self::assertSame(Command::INVALID, $retry->execute($options + ['--reason'=>'redraft', '--fix-hint-file'=>$path]));
            }
        } finally {
            unlink($path);
        }
    }

    public function testRetryFailureLogsTheFilePathWithoutTheHint(): void
    {
        $hint = 'Private audit wording. ?field=private-note';
        $path = $this->hintFile($hint);
        try {
            $logger = $this->createMock(LoggerInterface::class);
            $logger->expects(self::once())->method('debug')->with(self::anything(),
                self::callback(static function (array $context) use ($path): bool {
                    self::assertStringContainsString('--fix-hint-file', $context['command']);
                    self::assertStringContainsString($path, $context['command']);
                    self::assertStringNotContainsString('Private audit wording', $context['command']);
                    self::assertStringNotContainsString('private-note', $context['command']);
                    return true;
                }));
            $dispatcher = new EventDispatcher();
            $dispatcher->addSubscriber(new ErrorListener($logger));
            $application = new Application();
            $application->setAutoExit(false);
            $application->setDispatcher($dispatcher);
            $command = new DisclosureRetryCommand($this->queue, new UiTranslator('en'));
            $application->add($command);
            self::assertFalse($command->getDefinition()->hasOption('fix-hint'));
            $output = new BufferedOutput();
            self::assertSame(Command::FAILURE, $application->run(new ArgvInput([
                'console', 'app:disclosure:retry', '--reason=redraft', '--host='.self::HOST, '--fix-hint-file='.$path, '--no-interaction',
            ]), $output));
            self::assertStringNotContainsString('private-note', $output->fetch());
        } finally {
            unlink($path);
        }
    }

    #[TestWith([['--fix-hint=Private audit wording']])]
    #[TestWith([['--fix-hint', 'Private audit wording']])]
    #[TestWith([['--fix-hint']])]
    public function testLegacyFixHintIsRejectedBeforeConsoleLogging(array $option): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('critical');
        $logger->expects(self::never())->method('debug');
        self::getContainer()->get('event_dispatcher')->addSubscriber(new ErrorListener($logger));
        $application = new FrameworkApplication(self::$kernel);
        $application->setAutoExit(false);
        $output = new BufferedOutput();
        self::assertSame(Command::INVALID, $application->run(new ArgvInput([
            'console', 'app:disclosure:retry', '--reason=redraft', ...$option, '--no-interaction',
        ]), $output));
        self::assertSame("use --fix-hint-file\n", $output->fetch());
    }

    public function testFixHintMasksQueryAndFragmentReferencesBeforeTruncation(): void
    {
        foreach ([
            'https://docs.example.test/reference?field=private-note#section',
            '//docs.example.test/reference#section',
            'docs.example.test?field=private-note',
            './reference.txt?field=private-note',
            'reference.txt?field=private-note',
            'reference?field=private-note',
            '?field=private-note',
            '#section',
            'reference.txt#section',
            'mailto:info@example.test?subject=private-note',
            '../docs/reference?field=private\'note',
        ] as $reference) {
            self::assertSame('See <URL> for details.', ReviewRevisionPolicy::fixHint('See '.$reference.' for details.'));
        }
        self::assertSame('See docs.example.test/reference', ReviewRevisionPolicy::fixHint('See docs.example.test/reference'));
        $oversized = str_repeat('ü', 2100);
        self::assertSame(str_repeat('ü', 2000), ReviewRevisionPolicy::fixHint($oversized));
        self::assertSame('<URL> details', ReviewRevisionPolicy::fixHint($oversized.'?field=private-note details'));
    }

    #[TestWith(['style_matches_examples', 'Please shorten the closing.'])]
    #[TestWith(['language_and_tone', 'Die Formulierung nennt eine andere Firma als zuständig.'])]
    #[TestWith(['contact_and_scope', 'Please shorten the opening.'])]
    #[TestWith(['style_matches_examples', 'Please shorten the unsupported claim.'])]
    #[TestWith(['style_matches_examples', 'Please reconsider the opening.'])]
    public function testChangesRequestedAlwaysEntersTheRevisionPolicy(string $check, string $note): void
    {
        $finding = $this->atFirstReview();
        $this->finishReview($check, $note);
        $this->queue->once();
        $run = $this->currentRun($finding);
        self::assertSame([1, 1], [$run['details']['reviews'], $run['details']['revisions']]);
        self::assertSame($run['details']['writer'], $this->claim('revision')['id']);
    }

    #[TestWith([['opening'=>'The introduction is precise. This sentence stays.']])]
    #[TestWith([['closing'=>'Thank you for reading.']])]
    public function testRevisionReviewReceivesTheFullBodyAndPriorObjection(array $edit): void
    {
        $finding = $this->atFirstReview();
        $objection = 'opening: “The introduction is imprecise.” — State the concern clearly.';
        $this->worker->finish($this->claim('review'), ['state'=>'done', 'result'=>[
            'openPoints'=>['The opening needs to identify the confirmed location.'],
        ] + self::verdict('claims_supported', $objection)]);
        $this->queue->once();
        $revision = $this->claim('revision');
        $this->worker->finish($revision, ['state'=>'done', 'result'=>$edit + self::TEXT]);
        $this->queue->once();
        $review = $this->claim('review');
        self::assertArrayNotHasKey('revision_diff', $review['input']);
        self::assertStringContainsString(($edit + self::TEXT)['opening'], $review['input']['disclosure']['body']);
        self::assertStringContainsString(($edit + self::TEXT)['closing'], $review['input']['disclosure']['body']);
        self::assertSame($objection, $review['input']['review']['feedback']);
        self::assertSame(['The opening needs to identify the confirmed location.'], $review['input']['review']['openPoints']);
        $this->worker->finish($review, ['state'=>'done', 'result'=>self::verdict()]);
        $this->queue->once();
        $this->queue->once();
        $run = $this->currentRun($finding);
        self::assertSame('gmail_ready', $run['reason']);
        self::assertSame([2, 1], [$run['details']['reviews'], $run['details']['revisions']]);
    }

    public function testSecondReviewerKeepsItsProfileAndRequestsStyleRevisions(): void
    {
        self::getContainer()->get(SettingsService::class)->save([DisclosureStageQueue::SECOND_REVIEW_SETTING=>'dry-run-alternative']);
        $finding = $this->atFirstReview(['opening'=>'The issue affects this section. This sentence stays.'] + self::TEXT);
        $this->finishReview();
        $this->queue->once();
        $second = $this->claim('review');
        self::assertSame('dry-run-alternative', $second['config']['profile']['id']);
        $this->worker->finish($second, ['state'=>'done',
            'result'=>self::verdict('claims_supported', 'opening: “The issue affects this section.” — Narrow the scope.')]);
        $this->queue->once();
        $revision = $this->claim('revision');
        $this->worker->finish($revision, ['state'=>'done',
            'result'=>['opening'=>'The issue affects one section. This sentence stays.'] + self::TEXT]);
        $this->queue->once();
        $primary = $this->claim('review');
        self::assertSame('dry-run', $primary['config']['profile']['id']);
        self::assertStringContainsString('The issue affects one section.', $primary['input']['disclosure']['body']);
        self::assertSame(['opening: “The issue affects this section.” — Narrow the scope.'], $primary['input']['review']['openPoints']);
        $this->worker->finish($primary, ['state'=>'done', 'result'=>self::verdict()]);
        $this->queue->once();
        $second = $this->claim('review');
        self::assertSame('dry-run-alternative', $second['config']['profile']['id']);
        self::assertSame($primary['input']['disclosure'], $second['input']['disclosure']);
        self::assertSame($primary['input']['review'], $second['input']['review']);
        self::assertArrayNotHasKey('revision_diff', $second['input']);
        $this->worker->finish($second, ['state'=>'done', 'result'=>self::verdict('style_matches_examples', 'Please shorten the closing.')]);
        $this->queue->once();
        $run = $this->currentRun($finding);
        self::assertSame(['running', 4, 2], [$run['state'], $run['details']['reviews'], $run['details']['revisions']]);
        self::assertSame($run['details']['writer'], $this->claim('revision')['id']);
    }

    public function testFirstSecondReviewReceivesTheUnchangedGreetingAfterAClosingRevision(): void
    {
        self::getContainer()->get(SettingsService::class)->save([DisclosureStageQueue::SECOND_REVIEW_SETTING=>'dry-run-alternative']);
        $opening = "Dear Alex Example,\n\nI am writing about the affected section.";
        $finding = $this->atFirstReview(['opening'=>$opening] + self::TEXT);
        $objection = 'closing: “Thank you for your time.” — Use a shorter closing.';
        $this->finishReview('style_matches_examples', $objection);
        $this->queue->once();
        $this->worker->finish($this->claim('revision'), ['state'=>'done', 'result'=>[
            'opening'=>$opening, 'closing'=>'Thank you.',
        ] + self::TEXT]);
        $this->queue->once();
        $this->finishReview();
        $this->queue->once();
        $second = $this->claim('review');
        self::assertSame('dry-run-alternative', $second['config']['profile']['id']);
        self::assertSame(['person'], $this->currentRun($finding)['details']['secondReview']['triggers']);
        self::assertStringContainsString($opening, $second['input']['disclosure']['body']);
        self::assertStringContainsString('Thank you.', $second['input']['disclosure']['body']);
        self::assertSame([$objection], $second['input']['review']['openPoints']);
        self::assertArrayNotHasKey('revision_diff', $second['input']);
    }

    public function testDisablingSecondReviewerKeepsItsObjectionUntilTheDraftChanges(): void
    {
        $settings = self::getContainer()->get(SettingsService::class);
        $settings->save([DisclosureStageQueue::SECOND_REVIEW_SETTING=>'dry-run-alternative', 'stages.review_revisions'=>'0']);
        $finding = $this->atFirstReview(['opening'=>'The issue affects this section.'] + self::TEXT);
        $this->finishReview();
        $this->queue->once();
        $this->finishReview('claims_supported', 'Clarify the introduction.');
        $this->queue->once();
        $held = $this->currentRun($finding);
        self::assertSame('review_unresolved', $held['reason']);
        $settings->save([DisclosureStageQueue::SECOND_REVIEW_SETTING=>'']);
        $this->queue->change($finding->getId(), 'advance', revision: DisclosureStageQueue::revision($held));
        $this->queue->once();
        $heldAgain = $this->currentRun($finding);
        self::assertSame('review_unresolved', $heldAgain['reason']);
        self::assertSame($held['details']['secondReview'], $heldAgain['details']['secondReview']);
        self::assertNull($this->worker->claim());

        self::getContainer()->get(ReportRoundService::class)->act($finding, $held['details']['round'], 'edit', '',
            $held['details']['writer'], null, ['opening'=>'A visible edit.'] + self::TEXT, false, '');
        $this->queue->change($finding->getId(), 'advance', revision: DisclosureStageQueue::revision($heldAgain));
        $this->queue->once();
        $review = $this->claim('review');
        self::assertSame(['Clarify the introduction.'], $review['input']['review']['openPoints']);
        $this->worker->finish($review, ['state'=>'done', 'result'=>self::verdict()]);
        $this->queue->once();
        $this->queue->once();
        self::assertSame('gmail_ready', $this->currentRun($finding)['reason']);
    }

    #[TestWith([[]])]
    #[TestWith([['subject'=>'Unused subject']])]
    #[TestWith([['opening'=>'A visible edit.']])]
    public function testManualEditReviewsOnlyChangedVisibleText(array $edit): void
    {
        self::getContainer()->get(SettingsService::class)->save(['stages.review_revisions'=>'0']);
        $finding = $this->atFirstReview();
        $this->finishReview('claims_supported', 'Clarify the introduction.');
        $this->queue->once();
        $run = $this->currentRun($finding);
        self::assertSame('review_decision', $run['reason']);
        self::getContainer()->get(ReportRoundService::class)->act($finding, $run['details']['round'], 'edit', '',
            $run['details']['writer'], null, $edit + self::TEXT, false, '');
        $this->queue->change($finding->getId(), 'advance');
        $this->queue->once();
        if (isset($edit['opening'])) {
            $review = $this->claim('review');
            self::assertStringContainsString($edit['opening'], $review['input']['disclosure']['body']);
            self::assertSame('Clarify the introduction.', $review['input']['review']['feedback']);
            self::assertSame(2, $this->currentRun($finding)['details']['reviews']);
            return;
        }
        $this->queue->change($finding->getId(), 'advance');
        $this->queue->once();
        $run = $this->currentRun($finding);
        self::assertSame(['review_decision', 'revision_unchanged', 1, 0],
            [$run['reason'], $run['details']['reviewNote'], $run['details']['reviews'], $run['details']['revisions']]);
        self::assertNull($this->worker->claim());
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testUnchangedRevisionNeverStartsAnotherReviewEvenAfterAdvance(bool $changeUnusedSubject): void
    {
        $finding = $this->atFirstReview();
        $this->finishReview('claims_supported', 'Remove the unsupported assertion.');
        $this->queue->once();
        $revision = $this->claim('revision');
        $this->worker->finish($revision, ['state'=>'done', 'result'=>($changeUnusedSubject ? ['subject'=>'Unused subject'] : []) + self::TEXT]);
        $this->queue->once();
        $this->queue->change($finding->getId(), 'advance');
        $this->queue->once();
        $run = $this->currentRun($finding);
        self::assertSame(['review_decision', 'revision_unchanged', 1, 1],
            [$run['reason'], $run['details']['reviewNote'], $run['details']['reviews'], $run['details']['revisions']]);
        self::assertNull($this->worker->claim());
    }

    private function atGmailReady(string $host = self::HOST): Finding
    {
        $finding = $this->atFirstReview(host: $host);
        $this->finishReview();
        $this->queue->once();
        $this->queue->once();
        self::assertSame('gmail_ready', $this->currentRun($finding)['reason']);
        return $finding;
    }

    private function atAuditCheckpoint(string $host): Finding
    {
        $finding = $this->atFirstReview(host: $host);
        $this->finishReview('claims_supported', 'Clarify the scope.');
        $this->queue->once();
        return $finding;
    }

    private function redraftWithHint(string $host, int $version, string $hint): void
    {
        $retry = $this->tester(new DisclosureRetryCommand($this->queue, new UiTranslator('en')));
        $retry->setInputs(['yes']);
        $path = $this->hintFile($hint);
        try {
            self::assertSame(Command::SUCCESS, $retry->execute([
                '--reason'=>'redraft', '--host'=>[$host], '--fix-hint-file'=>$path, '--audit-version'=>(string)$version,
            ]), $retry->getDisplay());
        } finally {
            unlink($path);
        }
    }

    private function atFirstReview(array $text = self::TEXT, string $host = self::HOST): Finding
    {
        $container = self::getContainer();
        $service = $container->get(FindingService::class);
        $finding = $service->createFinding('https://'.$host.'/fixture', type:'unclassified', expectedEvidence:'FIXTURE');
        $proof = (new RetestRun())->setFinding($finding)->setMode('browser')->setResult('still_vulnerable')
            ->setFinishedAt(new \DateTimeImmutable())->setRawResult(['proofContext'=>WorkerProofResolver::captureContext($finding),
                'dialogEvents'=>[['message'=>'FIXTURE']]]);
        $this->entityManager->persist($proof);
        $this->entityManager->flush();
        $service->assess($finding, 'confirmed');
        self::assertSame('eligible', $container->get(ReportProjectionService::class)->refresh($finding)['gate']);
        $container->get(ContactRouteService::class)->save($finding, [
            'mode'=>'manual', 'revision'=>'none', 'channel'=>'email', 'destination'=>'security@'.$host,
        ]);
        $this->queue->enqueue($finding, 5, ['gmail_mode'=>'batch']);
        for ($step = 0; $step < 3; ++$step) $this->queue->once();
        $this->worker->finish($this->claim('writer'), ['state'=>'done', 'result'=>$text]);
        $this->queue->once();
        $this->queue->once();
        return $finding;
    }

    private function finishReview(?string $failed = null, string $feedback = ''): void
    {
        $review = $this->claim('review');
        self::assertArrayHasKey('body', $review['input']['disclosure']);
        $this->worker->finish($review, ['state'=>'done', 'result'=>self::verdict($failed, $feedback)]);
    }

    private static function verdict(?string $failed = null, string $feedback = ''): array
    {
        $checks = array_fill_keys(ReportRoundAdapter::DISCLOSURE_CHECKS, true);
        if ($failed !== null) $checks[$failed] = false;
        return ['verdict'=>$failed === null ? 'approved' : 'changes_requested', 'feedback'=>$feedback,
            'checks'=>$checks, 'coverage'=>[true], 'openPoints'=>$failed === null ? [] : explode("\n", $feedback)];
    }

    private function claim(string $kind): array
    {
        $claim = $this->worker->claim();
        self::assertNotNull($claim);
        self::assertSame($kind, $claim['kind']);
        return $claim;
    }

    private function currentRun(Finding $finding): array
    {
        return $this->queue->current($finding->getId());
    }

    private function tester(Command $command): CommandTester
    {
        (new Application())->add($command);
        return new CommandTester($command);
    }

    private function hintFile(string $hint): string
    {
        $path = tempnam(sys_get_temp_dir(), 'review-hint-');
        self::assertNotFalse($path);
        self::assertSame(strlen($hint), file_put_contents($path, $hint));
        return $path;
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
}
