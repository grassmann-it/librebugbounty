<?php

declare(strict_types=1);

namespace App\Tests;

use App\Command\DisclosureBundleMailboxesCommand;
use App\Entity\{Finding, RetestRun};
use App\Pipeline\Operator\OperatorDirectory;
use App\Service\{
    CaseEmailQueue, ContactRouteService, DisclosureGrouping, DisclosureStageQueue, EmailPreparationException, EmailPreparationService, EmailWritingBlocks, EmailWritingProfileService, FindingService, GmailDraftGatewayInterface,
    GmailDraftService, GmailDraftTracking, PublishedContactPage, RecipientEvidence, ReportProjectionService,
    ReportRoundAdapter, ReportRoundCatalog, ReportRoundService, ReportRoundWorker, SettingsService, WorkerProofResolver
};
use App\Service\EmailLint\EmailBlockLint;
use App\Tests\Pipeline\A3\OperatorFixture;
use App\Tests\Support\RecipientDnsFixture;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\NullLogger;
use Symfony\Component\Console\{Application, Tester\CommandTester};
use Symfony\Component\Console\Command\Command;
use Symfony\Component\HttpClient\{MockHttpClient, Response\MockResponse};
use Symfony\Component\Uid\Uuid;

final class ManualBundleV2Test extends DatabaseTestCase
{
    private const MAILBOX = 'security@shared.example';
    private const PLATFORM = 'support@platform.example';
    private const SOURCE = 'https://platform.example/contact';
    private const SHOPS = ['shop1.nl', 'shop2.nl', 'shop3.nl'];

    private Connection $db;
    private DisclosureStageQueue $queue;
    private RecipientDnsFixture $dns;
    private GmailDraftGatewayInterface&MockObject $gateway;
    private CommandTester $command;
    private array $pages = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->db = $this->entityManager->getConnection();
        $this->db->executeStatement('DROP VIEW IF EXISTS lbb_disclosure_guard_v1');
        foreach (['disclosure_stage_run', 'pipeline_claim', 'pipeline_member', 'pipeline_bundle', 'operator_host',
            'disclosure_operator_revision', 'disclosure_operator', 'disclosure_evidence', 'disclosure_protection',
            'legacy_import_membership', 'legacy_import_entry', 'legacy_import_head', 'legacy_import_batch'] as $table) {
            $this->db->executeStatement('DROP TABLE IF EXISTS '.$table);
        }
        foreach (['20261022000000', '20261124000000', '20261124010000', '20261124030000', '20261124040000', '20261124060000', '20261124070000',
            '20261124080000', '20261124090000', '20261124110000', '20261125120808', '20261126020000', '20261126030000', '20261126160000', '20261126160200', '20261127110000',
            '20261127120000', '20261127140000'] as $version) {
            require_once dirname(__DIR__).'/migrations/Version'.$version.'.php';
            $class = 'DoctrineMigrations\\Version'.$version;
            $migration = new $class($this->db, new NullLogger());
            $migration->up(new Schema());
            foreach ($migration->getSql() as $sql) $this->db->executeStatement($sql->getStatement(), $sql->getParameters(), $sql->getTypes());
        }
        $container = self::getContainer();
        $container->set(PublishedContactPage::class, new PublishedContactPage(new MockHttpClient(function (string $method, string $url): MockResponse {
            self::assertSame('GET', $method);
            self::assertFalse($this->db->isTransactionActive());
            return new MockResponse($this->pages[$url] ?? '', [
                'http_code'=>isset($this->pages[$url]) ? 200 : 404, 'response_headers'=>['content-type: text/html'],
            ]);
        })));
        $this->gateway = $this->createMock(GmailDraftGatewayInterface::class);
        $this->gateway->method('configured')->willReturn(true);
        foreach (['replace', 'delete', 'reconcile', 'sync'] as $method) $this->gateway->expects(self::never())->method($method);
        $container->set(GmailDraftService::class, new GmailDraftService($this->db, $container->get(EmailPreparationService::class),
            $this->gateway, 'reports@example.org', $container->get(CaseEmailQueue::class)));
        $container->get(SettingsService::class)->save(['gmail.auto_mutations'=>'0', 'ai.round.writer'=>'dry-run', 'ai.round.reviewer'=>'dry-run']);
        $this->dns = $container->get(RecipientDnsFixture::class);
        $this->dns->beforeLookup = fn () => self::assertFalse($this->db->isTransactionActive());
        $this->queue = $container->get(DisclosureStageQueue::class);
        $command = new DisclosureBundleMailboxesCommand($this->queue);
        (new Application())->add($command);
        $this->command = new CommandTester($command);
    }

    public function testDifferentLabelsUseThePublishedMailboxAndPreserveBothDrafts(): void
    {
        $this->gateway->expects(self::never())->method('submit');
        [$lead, $member] = $this->cases(['a-shop.example', 'b-tyres.test'], target: 5);
        foreach ([$lead, $member] as $case) {
            $this->publishMailbox($case, contactPage: true);
            $this->recordDraft($case);
        }
        $options = ['--lead'=>'a-shop.example', '--member'=>['b-tyres.test'], '--reason'=>'Gemeinsames veröffentlichtes Postfach'];
        $before = $this->snapshot();
        self::assertSame(0, $this->command->execute($options + ['--dry-run'=>true]));
        foreach (['Ziel-Empfänger '.self::MAILBOX, 'https://a-shop.example/contact', 'https://b-tyres.test/contact',
            'Gmail-Entwurf a-shop.example draft-a-shop-example', 'Gmail-Entwurf b-tyres.test draft-b-tyres-test', 'Läufe vorher 2 / nachher 1'] as $expected) {
            self::assertStringContainsString($expected, $this->command->getDisplay());
        }
        self::assertSame($before, $this->snapshot());
        $this->command->setInputs(['j']);
        self::assertSame(0, $this->command->execute($options), $this->command->getDisplay());
        $run = $this->queue->current($lead->getId());
        self::assertSame($run['id'], $this->queue->current($member->getId())['id']);
        self::assertSame([$member->getId()], array_keys($run['details']['members']));
        self::assertSame(self::MAILBOX, $run['details']['manualBundle']['recipient']);
        self::assertSame($before['gmail'], $this->snapshot()['gmail']);
        $deletion = $this->queue->gmailDeletionPreview(['b-tyres.test'])[0];
        $this->expectExceptionMessage('bundle_draft_pending');
        $this->queue->deleteGmailDraft($deletion['id'], $deletion['revision'], 'review_decision', $deletion['runId'], origin: 'manual');
    }

    public function testDifferentLabelsCanUseCurrentOperatorHostEvidence(): void
    {
        $this->cases(['operator-one.dk', 'operator-two.be']);
        $operator = $this->recordCommonOperator(['operator-one.dk', 'operator-two.be']);
        $options = ['--lead'=>'operator-one.dk', '--member'=>['operator-two.be'], '--reason'=>'Betreiberzuordnung'];
        self::assertSame(0, $this->command->execute($options + ['--dry-run'=>true]));
        self::assertStringContainsString('Betreiber '.$operator, $this->command->getDisplay());
        self::assertSame([], $this->dns->queries);
        $this->command->setInputs(['j']);
        self::assertSame(0, $this->command->execute($options));
    }

    public function testAdministrativeHoldSelectsExactLeadsAndRollsBackTheWholeSelection(): void
    {
        $this->gateway->expects(self::never())->method('submit');
        [$lead] = $this->cases(['lead.hold-first.test'], target: 4);
        $this->publishMailbox($lead);
        for ($step = 0; $step < 3; ++$step) $this->queue->once();
        $first = $this->queue->current($lead->getId());
        self::assertSame(3, $first['stage']);
        $writer = $first['details']['writer'];
        $member = $this->separateMailboxMember('member.hold-first.test', $first);
        $this->publishMailbox($member);
        $source = $this->queue->current($member->getId());
        [$other] = $this->cases(['lead.hold-second.test'], target: 4);
        $second = $this->queue->current($other->getId());
        $otherMember = $this->separateMailboxMember('member.hold-second.test', $second);
        $otherSource = $this->queue->current($otherMember->getId());

        $selection = [$first['id'], $second['id']];
        $options = ['--hold'=>true, '--group'=>$selection];
        $before = $this->snapshot();
        self::assertSame(Command::INVALID, $this->command->execute(['--group'=>$selection]));
        self::assertSame(Command::INVALID, $this->command->execute(['--hold'=>true, '--yes'=>true]));
        self::assertSame(Command::FAILURE, $this->command->execute(['--hold'=>true, '--dry-run'=>true, '--group'=>[$source['id']]]));
        self::assertSame(Command::SUCCESS, $this->command->execute($options + ['--dry-run'=>true]), $this->command->getDisplay());
        self::assertStringContainsString('2 Sammelläufe zum Übernehmen und Anhalten. 0 geschützt.', $this->command->getDisplay());
        self::assertSame($before, $this->snapshot());
        self::assertSame('queued', $this->db->fetchOne('SELECT state FROM ai_text_job WHERE id=?', [$writer]));

        $preview = $this->queue->bundleMailboxesPreview(hold: true, groups: $selection);
        self::assertSame($selection, array_keys($preview['groups']));
        $this->db->executeStatement("CREATE TEMP TRIGGER fixture_hold_rollback AFTER UPDATE ON disclosure_stage_run
            WHEN NEW.id=".$this->db->quote($first['id'])." AND NEW.reason='held' BEGIN
                UPDATE disclosure_stage_run SET updated_at=updated_at+1 WHERE id=".$this->db->quote($second['id'])."; END");
        try {
            $this->queue->bundleMailboxes($preview, hold: true, groups: $selection);
            self::fail('The second group changed during the transaction.');
        } catch (\DomainException $error) {
            self::assertSame('bundle_preview_changed', $error->getMessage());
        } finally {
            $this->db->executeStatement('DROP TRIGGER fixture_hold_rollback');
        }
        self::assertSame($before, $this->snapshot());
        self::assertSame('queued', $this->db->fetchOne('SELECT state FROM ai_text_job WHERE id=?', [$writer]));

        $this->command->setInputs(['j']);
        self::assertSame(Command::SUCCESS, $this->command->execute(['--hold'=>true, '--group'=>[$first['id']]]), $this->command->getDisplay());
        self::assertStringNotContainsString($second['id'], $this->command->getDisplay());
        $held = $this->queue->current($lead->getId());
        self::assertSame([3, 4, 'waiting', 'held'], [$held['stage'], $held['target'], $held['state'], $held['reason']]);
        self::assertSame($first['id'], $held['id']);
        self::assertArrayHasKey($member->getId(), $held['details']['members']);
        self::assertSame('merged_into', $this->db->fetchOne('SELECT reason FROM disclosure_stage_run WHERE id=?', [$source['id']]));
        self::assertSame($second, $this->queue->current($other->getId()));
        self::assertSame($otherSource, $this->queue->current($otherMember->getId()));
        self::assertSame('cancelled', $this->db->fetchOne('SELECT state FROM ai_text_job WHERE id=?', [$writer]));
        self::assertSame('superseded', $this->db->fetchOne('SELECT state FROM ai_text_round WHERE id=?', [$first['details']['round']]));
        self::assertSame(Command::SUCCESS, $this->command->execute(['--hold'=>true, '--group'=>[$second['id']], '--yes'=>true], ['interactive'=>false]));
        $this->queue->once();
        self::assertSame($held, $this->queue->current($lead->getId()));
        self::assertNull(self::getContainer()->get(ReportRoundWorker::class)->claim());
        $this->queue->change($lead->getId(), 'advance', revision: DisclosureStageQueue::revision($held));
        for ($step = 0; $step < 3; ++$step) $this->queue->once();
        $resumed = $this->queue->current($lead->getId());
        self::assertArrayHasKey('writer', $resumed['details'], json_encode($resumed['history']));
        self::assertNotSame($writer, $resumed['details']['writer']);
        self::assertSame('queued', $this->db->fetchOne('SELECT state FROM ai_text_job WHERE id=?', [$resumed['details']['writer']]));
        self::assertSame($before['gmail'], $this->snapshot()['gmail']);
    }

    public function testAdministrativeHoldRejectsTheWholeSelectionWhenOneGroupHasADraft(): void
    {
        $this->gateway->expects(self::never())->method('submit');
        [$protected, $open] = $this->cases(['lead.hold-protected.test', 'lead.hold-open.test'], target: 5);
        $protectedRun = $this->queue->current($protected->getId());
        $openRun = $this->queue->current($open->getId());
        $this->separateMailboxMember('member.hold-protected.test', $protectedRun);
        $this->separateMailboxMember('member.hold-open.test', $openRun);
        $this->publishMailbox($protected);
        $selection = [$protectedRun['id'], $openRun['id']];
        $preview = $this->queue->bundleMailboxesPreview(hold: true, groups: $selection);
        $this->recordDraft($protected);
        $before = $this->snapshot();
        try {
            $this->queue->bundleMailboxes($preview, hold: true, groups: $selection);
            self::fail('A draft appeared after preview.');
        } catch (\DomainException $error) {
            self::assertSame('bundle_preview_changed', $error->getMessage());
        }
        $options = ['--hold'=>true, '--group'=>$selection];
        self::assertSame(Command::SUCCESS, $this->command->execute($options + ['--dry-run'=>true]), $this->command->getDisplay());
        self::assertStringContainsString('Geschützt lead.hold-protected.test ('.$protectedRun['id'].')', $this->command->getDisplay());
        self::assertSame(Command::FAILURE, $this->command->execute($options + ['--yes'=>true], ['interactive'=>false]));
        self::assertSame($before, $this->snapshot());
    }

    public function testAdministrativeHoldRejectsANewSentMatchOutsideTheSelection(): void
    {
        $this->gateway->expects(self::never())->method('submit');
        [$lead, $previous] = $this->cases(['lead.hold-contact.test', 'previous.other.test'], target: 5);
        $this->publishMailbox($lead);
        $leadRun = $this->queue->current($lead->getId());
        $this->separateMailboxMember('member.hold-contact.test', $leadRun);
        $selection = [$leadRun['id']];
        $preview = $this->queue->bundleMailboxesPreview(hold: true, groups: $selection);
        $this->publishMailbox($previous);
        $this->recordDraft($previous, sent: true);
        $before = $this->snapshot();
        try {
            $this->queue->bundleMailboxes($preview, hold: true, groups: $selection);
            self::fail('The mailbox was contacted after preview.');
        } catch (\DomainException $error) {
            self::assertSame('bundle_preview_changed', $error->getMessage());
        }
        self::assertSame($before, $this->snapshot());
    }

    public function testAdministrativeHoldKeepsManualMailboxVerification(): void
    {
        $this->gateway->expects(self::never())->method('submit');
        [$lead, $member] = $this->cases(['a-shop.example', 'b-tyres.test'], target: 3);
        $this->publishMailbox($lead);
        $this->publishMailbox($member, select: false);
        $options = ['--hold'=>true, '--lead'=>'a-shop.example', '--member'=>['b-tyres.test'], '--reason'=>'Gemeinsames Postfach'];
        $this->command->setInputs(['j']);
        self::assertSame(Command::SUCCESS, $this->command->execute($options), $this->command->getDisplay());
        $run = $this->queue->current($lead->getId());
        self::assertSame('held', $run['reason']);
        self::assertSame($run['id'], $this->queue->current($member->getId())['id']);
        self::assertSame(self::MAILBOX, $run['details']['manualBundle']['recipient']);
        self::assertCount(2, array_keys($this->dns->queries, ['shared.example', DNS_MX], true));
    }

    #[TestWith(['mailbox', 'mx_missing'])]
    #[TestWith(['mailbox', 'a_fallback'])]
    #[TestWith(['mailbox', 'mx_null'])]
    #[TestWith(['operator', 'mx_missing'])]
    #[TestWith(['operator', 'a_fallback'])]
    #[TestWith(['operator', 'mx_null'])]
    public function testFixedRecipientRequiresFreshMxForPreviewAndApply(string $basis, string $status): void
    {
        $hosts = ['a-shop.example', 'b-tyres.test'];
        [$lead, $member] = $this->cases($hosts);
        $this->publishMailbox($lead);
        if ($basis === 'mailbox') {
            $this->publishMailbox($member);
        } else {
            $this->recordCommonOperator($hosts);
        }
        $manual = ['lead'=>$hosts[0], 'members'=>[$hosts[1]], 'reason'=>'Belegte Zuordnung'];
        $emails = self::getContainer()->get(EmailPreparationService::class);
        self::assertSame('ok', $emails->recipientMx(self::MAILBOX)['status']);
        $preview = $this->queue->bundleMailboxesPreview(manual: $manual);
        self::assertSame($basis, $preview['manual']['evidence'][$hosts[1]]['type']);
        self::assertSame(self::MAILBOX, $preview['manual']['recipient']);
        $this->dns->answers['shared.example'] = match ($status) {
            'mx_null' => [DNS_MX=>[['target'=>'.']]],
            'a_fallback' => [DNS_MX=>[], (DNS_A | DNS_AAAA)=>[['ip'=>'192.0.2.1']]],
            'mx_missing' => [DNS_MX=>[]],
        };
        $code = $status === 'mx_null' ? 'recipient_mx_null' : 'recipient_mx_missing';
        $before = $this->snapshot();
        try {
            $this->queue->bundleMailboxesPreview(manual: $manual);
            self::fail('Preview accepted a mailbox without MX.');
        } catch (\DomainException $error) {
            self::assertSame($code, $error->getMessage());
        }
        try {
            $this->queue->bundleMailboxes($preview, manual: $manual);
            self::fail('Apply accepted a mailbox without MX.');
        } catch (\DomainException $error) {
            self::assertSame('bundle_preview_changed', $error->getMessage());
            self::assertSame($code, $error->getPrevious()?->getMessage());
        }
        self::assertSame('ok', $emails->recipientMx(self::MAILBOX)['status']);
        self::assertCount(4, array_keys($this->dns->queries, ['shared.example', DNS_MX], true));
        self::assertSame($before, $this->snapshot());
    }

    public function testApplyRejectsRecipientChangedDuringMxCheck(): void
    {
        $hosts = ['a-shop.example', 'b-tyres.test'];
        [$lead, $member] = $this->cases($hosts);
        $this->recordCommonOperator($hosts);
        $this->publishMailbox($lead);
        $manual = ['lead'=>$hosts[0], 'members'=>[$hosts[1]], 'reason'=>'Betreiberzuordnung'];
        $preview = $this->queue->bundleMailboxesPreview(manual: $manual);
        $contacts = self::getContainer()->get(ContactRouteService::class);
        $newAddress = 'security@new.example';
        $this->dns->beforeLookup = function (string $domain, int $type) use ($contacts, $lead, $newAddress): void {
            self::assertFalse($this->db->isTransactionActive());
            self::assertSame(['shared.example', DNS_MX], [$domain, $type]);
            $contacts->save($lead, ['mode'=>'manual', 'revision'=>$contacts->state($lead)['revision'],
                'channel'=>'email', 'destination'=>$newAddress]);
        };
        try {
            $this->queue->bundleMailboxes($preview, manual: $manual);
            self::fail('Apply accepted a recipient changed during the MX lookup.');
        } catch (\DomainException $error) {
            self::assertSame('bundle_preview_changed', $error->getMessage());
        }
        self::assertSame($newAddress, $contacts->state($lead)['selected']['destination']);
        self::assertNotSame($this->queue->current($lead->getId())['id'], $this->queue->current($member->getId())['id']);
    }

    public function testManualBundleRejectsFormBasisWithoutEmailDestination(): void
    {
        $hosts = ['a-shop.example', 'b-tyres.test'];
        [$lead, $member] = $this->cases($hosts);
        $this->recordCommonOperator($hosts);
        $manual = ['lead'=>$hosts[0], 'members'=>[$hosts[1]], 'reason'=>'Betreiberzuordnung'];
        self::assertSame(1, $this->queue->bundleMailboxes($this->queue->bundleMailboxesPreview(manual: $manual), manual: $manual));
        self::getContainer()->get(ContactRouteService::class)->save($lead, ['mode'=>'manual', 'revision'=>'none',
            'channel'=>'web', 'destination'=>'https://a-shop.example/contact']);

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('Invalid disclosure bundle member.');
        self::getContainer()->get(ReportRoundService::class)->basis($lead, 'en', members: [$member->getId()], forForm: true,
            bundleRun: $this->queue->current($lead->getId())['id']);
    }

    public function testDifferentLabelsKeepTheExactPublishedMailboxEvidenceThroughWriterDispatch(): void
    {
        [$lead, $member] = $this->cases(['a-shop.example', 'b-tyres.test'], target: 3);
        $this->publishMailbox($lead);
        $attempt = $this->publishMailbox($member, select: false);
        $this->command->setInputs(['j']);
        self::assertSame(0, $this->command->execute(['--lead'=>'a-shop.example', '--member'=>['b-tyres.test'], '--reason'=>'Gemeinsames Postfach']));
        $contact = self::getContainer()->get(ContactRouteService::class)->state($member)['selected'];
        self::assertSame($attempt, $contact['provenance']['attempt_id']);
        for ($step = 0; $step < 5; ++$step) $this->queue->once();
        $run = $this->queue->current($lead->getId());
        self::assertArrayHasKey('writer', $run['details'], json_encode($run['history']));

        $this->db->delete('contact_discovery', ['id'=>$attempt]);
        self::assertNull(self::getContainer()->get(ReportRoundWorker::class)->claim());
        self::assertSame('stale', $this->db->fetchOne('SELECT state FROM ai_text_job WHERE id=?', [$run['details']['writer']]));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testOperatorBundleReviewAndAuditUseTheChosenMailboxImprint(bool $memberPublishesSecurityTxt): void
    {
        $this->gateway->expects(self::never())->method('submit');
        $container = self::getContainer();
        $container->get(SettingsService::class)->save(['stages.email_lint'=>'enforce']);
        $profiles = $container->get(EmailWritingProfileService::class);
        $advice = 'I recommend publishing a security.txt.';
        $profile = $profiles->save(['action'=>'create', 'name'=>'Security contact advice', 'mode'=>EmailWritingProfileService::STRUCTURE_ONLY,
            'blocks'=>[['name'=>'securitytxt_en', 'position'=>'closing', 'text'=>$advice."\n\n".EmailWritingBlocks::INTERNATIONAL_SECURITY_TXT]]]);
        $profiles->setDefault($profile['id'], $profile['revision'], $profiles->defaultSelection()['revision']);
        $hosts = ['shared.example', 'hotel-two.example', 'hotel-three.example'];
        [$lead, $second, $third] = $this->cases($hosts, target: 5);
        $source = 'https://shared.example/index.php?id=7';
        $attempt = $this->publishMailbox($lead, select: false, contactPage: true);
        $quote = 'Shared Hotels GmbH, Kontakt: '.self::MAILBOX;
        $this->db->update('contact_discovery', ['result'=>ReportRoundCatalog::json([
            'status'=>'found', 'source'=>$source, 'metadata'=>['local_page'=>'imprint', 'operator'=>'Shared Hotels GmbH'],
            'contacts'=>[['channel'=>'email', 'value'=>self::MAILBOX, 'literal_quote'=>$quote]],
        ])], ['id'=>$attempt]);
        $contacts = $container->get(ContactRouteService::class);
        $contacts->save($lead, ['mode'=>'suggestion', 'revision'=>'none', 'attempt_id'=>$attempt, 'contact_index'=>'0']);
        $this->publishMailbox($second, contactPage: !$memberPublishesSecurityTxt);
        $this->publishMailbox($third, contactPage: true);

        $this->command->setInputs(['j']);
        self::assertSame(0, $this->command->execute(['--lead'=>$hosts[0], '--member'=>array_slice($hosts, 1),
            '--reason'=>'Gemeinsames Postfach']), $this->command->getDisplay());
        $memberSource = 'https://hotel-two.example'.($memberPublishesSecurityTxt ? '/.well-known/security.txt' : '/contact');
        self::assertSame($source, $contacts->state($lead)['selected']['source']);
        self::assertSame($memberSource, $contacts->state($second)['selected']['source']);
        for ($step = 0; $step < 5; ++$step) $this->queue->once();
        $run = $this->queue->current($lead->getId());
        self::assertArrayHasKey('writer', $run['details'], json_encode($run['history']));
        $worker = $container->get(ReportRoundWorker::class);
        self::assertSame('done', $worker->once()['state']);
        $emails = $container->get(CaseEmailQueue::class);
        $draft = $emails->draft($lead, $run['details']['round'], $run['details']['writer'], withLintContext: true);
        self::assertSame($memberPublishesSecurityTxt, $draft['lintContext']['publishedSecurityTxt']);
        self::assertSame(!$memberPublishesSecurityTxt, str_contains($draft['body'],
            $advice.' This text file tells researchers where to report vulnerabilities'));
        $emails->enforceFinalWriterLint($lead, $draft);
        $this->queue->once();
        $this->queue->once();
        $review = $worker->claim();
        self::assertSame('review', $review['kind'] ?? null);
        self::assertSame(array_fill(0, 3, $source), array_column($review['input']['disclosure']['members'], 'contactSource'));
        self::assertSame($source, $review['input']['contact_evidence']['url']);
        self::assertSame($quote, $review['input']['contact_evidence']['quote']);
        self::assertStringContainsString($source, $review['input']['disclosure']['body']);
        self::assertStringNotContainsString($memberSource, $review['input']['disclosure']['body']);

        $worker->finish($review, ['state'=>'done', 'result'=>['verdict'=>'approved', 'feedback'=>'Fixture passed.',
            'checks'=>array_fill_keys(ReportRoundAdapter::DISCLOSURE_CHECKS, true),
            'coverage'=>array_fill(0, count($hosts), true), 'openPoints'=>[]],
            'usage'=>['input'=>100, 'output'=>20, 'cached'=>null]]);
        $this->queue->once();
        $audit = $this->queue->gmailAuditSnapshot($hosts[0], $run['id'], withContactEvidence: true);
        self::assertSame('review_decision', $audit['status']);
        self::assertTrue($audit['route_evidence_present']);
        self::assertSame($source, $audit['contact_evidence']['url']);
        self::assertSame($quote, $audit['contact_evidence']['quote']);
    }

    #[TestWith(['en', ['first.example', 'second.example', 'third.example']])]
    #[TestWith(['de', ['first.de', 'second.de', 'third.de']])]
    public function testOperatorBundleSequenceReachesTheDraftAndLint(string $language, array $hosts): void
    {
        $this->gateway->expects(self::never())->method('submit');
        $container = self::getContainer();
        $container->get(SettingsService::class)->save(['stages.email_lint'=>'enforce']);
        $cases = $this->cases($hosts, target: 4);
        foreach ($cases as $case) $this->publishMailbox($case, contactPage: true);

        foreach ([1=>[$hosts[0], [$hosts[1]]], 2=>[$hosts[2], []]] as $part => [$host, $members]) {
            $label = $language === 'de' ? "Teil $part von 2 (insgesamt 3 Websites)" : "Part $part of 2 (3 websites in total)";
            $options = ['--lead'=>$host, '--member'=>$members, '--reason'=>'Gemeinsame Software und gemeinsames Postfach',
                '--bundle-sequence'=>"$part/2/3"];
            self::assertSame(0, $this->command->execute($options + ['--dry-run'=>true]), $this->command->getDisplay());
            self::assertStringContainsString("Teil $part von 2 (insgesamt 3 Websites)", $this->command->getDisplay());
            self::assertSame(0, $this->command->execute($options + ['--yes'=>true]), $this->command->getDisplay());

            $lead = $cases[$part === 1 ? 0 : 2];
            for ($step = 0; $step < 5; ++$step) $this->queue->once();
            $run = $this->queue->current($lead->getId());
            self::assertArrayHasKey('writer', $run['details'], json_encode($run['history']));
            $worker = $container->get(ReportRoundWorker::class);
            self::assertSame('done', $worker->once()['state']);
            $emails = $container->get(CaseEmailQueue::class);
            $draft = $emails->draft($lead, $run['details']['round'], $run['details']['writer'], withLintContext: true);
            self::assertSame(self::MAILBOX, $draft['recipient']);
            self::assertSame($language, $draft['language']);
            self::assertStringEndsWith($label, $draft['subject']);
            self::assertStringContainsString("\n\n$label.\n\n", $draft['body']);
            self::assertStringContainsString($language === 'de' ? 'Alle 3 in den Teilen dieser Meldung aufgeführten Websites'
                : 'All 3 websites covered across the parts of this report', $draft['body']);
            self::assertSame(DisclosureStageQueue::gmailContentHash($draft), $emails->frozenContentHash($lead, $run['details']['writer']));
            self::assertSame([], (new EmailBlockLint())->inspect($draft, $draft['lintContext']), $label);
            $emails->enforceFinalWriterLint($lead, $draft);
        }
    }

    public function testOwnDomainPlatformBundleReachesWriterWithAllSitesAndBoundContact(): void
    {
        [$lead, $second, $third] = $this->cases(self::SHOPS, target: 3);
        $this->recordDraft($third);
        $options = $this->platformOptions();
        $before = $this->snapshot();
        self::assertSame(0, $this->command->execute($options + ['--dry-run'=>true]));
        foreach ([self::PLATFORM, self::SOURCE, 'Gmail-Entwurf shop3.nl', 'Läufe vorher 3 / nachher 1'] as $text) {
            self::assertStringContainsString($text, $this->command->getDisplay());
        }
        foreach (self::SHOPS as $host) self::assertStringContainsString('https://'.$host.'/colofon', $this->command->getDisplay());
        self::assertSame($before, $this->snapshot());
        $this->command->setInputs(['j']);
        self::assertSame(0, $this->command->execute($options));
        $run = $this->queue->current($lead->getId());
        self::assertSame($run['id'], $this->queue->current($second->getId())['id']);
        self::assertSame($run['id'], $this->queue->current($third->getId())['id']);
        self::assertSame(self::SHOPS, array_keys($run['details']['manualBundle']['evidence']));
        self::assertSame('Platform support: '.self::PLATFORM, $run['details']['platformResearch']['contacts'][0]['literal_quote']);
        self::assertSame('platform.example', $run['details']['platform']);
        $this->dns->queries = [];
        for ($step = 0; $step < 5; ++$step) $this->queue->once();
        $run = $this->queue->current($lead->getId());
        self::assertArrayHasKey('writer', $run['details'], json_encode($run['history']));
        self::assertGreaterThanOrEqual(2, count(array_keys($this->dns->queries, ['platform.example', DNS_MX], true)));
        self::assertFalse(DisclosureStageQueue::dispatchPaused($this->db, $run['details']['writer'], 'writer'));
        $basis = json_decode($this->db->fetchOne('SELECT basis FROM ai_text_round WHERE id=?', [$run['details']['round']]), true);
        $claim = self::getContainer()->get(ReportRoundWorker::class)->claim();
        self::assertSame($run['details']['writer'], $claim['id'] ?? null);
        self::assertSame(self::SHOPS, $basis['bundleSites']);
        self::assertSame(self::SHOPS, $claim['input']['affected_sites']);
        self::assertSame(self::PLATFORM, $basis['platformContact']['destination']);
        self::assertSame(self::SOURCE, $basis['platformContact']['source']);
        self::assertSame('Platform support: '.self::PLATFORM, RecipientEvidence::forDraft($this->db, $lead->getId(), $basis, self::PLATFORM)['quote']);
        self::assertSame($before['gmail'], $this->snapshot()['gmail']);
    }

    #[TestWith(['<p>E-Mail: info@example.org</p>', 'E-Mail: info@example.org', false])]
    #[TestWith(['', 'E-Mail: info∂example.org', true])]
    public function testPlatformContactPagePrefersLiteralMailboxAndVerifiesMaskedFallback(string $literal, string $quote, bool $masked): void
    {
        $this->gateway->expects(self::never())->method('submit');
        [$lead] = $this->cases(self::SHOPS);
        $options = $this->platformOptions();
        $source = 'https://example.org/contact';
        $recipient = 'info@example.org';
        $options['--platform-source'] = $source;
        $options['--platform-recipient'] = $recipient;
        $this->pages[$source] = '<p>E-Mail: info∂example.org</p>'.$literal;
        foreach (self::SHOPS as $host) {
            $url = 'https://'.$host.'/colofon';
            $this->pages[$url] = str_replace('platform.example', 'example.org', $this->pages[$url]);
        }

        $this->command->setInputs(['j']);
        self::assertSame(0, $this->command->execute($options), $this->command->getDisplay());
        $details = $this->queue->current($lead->getId())['details'];
        $contact = $details['platformResearch']['contacts'][0];
        self::assertSame($quote, $contact['literal_quote']);
        self::assertSame($masked, $contact['masked_quote_verified'] ?? false);
        self::assertNull(DisclosureGrouping::boundPlatformStatus($this->db, self::SHOPS, $details)['hold']);
        self::assertSame($quote, RecipientEvidence::platform($details, $recipient, $source)['quote']);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testMatchingOperatorImprintIsStoredAlongsideExistingAttribution(bool $useImprintForMailbox): void
    {
        $this->gateway->expects(self::never())->method('submit');
        [$lead] = $this->cases(self::SHOPS, target: 3);
        $options = $this->platformOptions();
        $domain = $useImprintForMailbox ? 'example.org' : 'platform.example';
        $imprint = 'https://'.$domain.'/impressum';
        $this->pages[$imprint] = '<h1>Impressum</h1><p>WMM Hotel Betriebs GmbH<br>&amp; Co. KG<br>Adolf-Scholz-Allee 8</p>';
        if ($useImprintForMailbox) {
            $options['--platform-source'] = $imprint;
            $options['--platform-recipient'] = 'support@'.$domain;
            $maskedQuote = 'E-Mail: support∂'.$domain.' www.'.$domain;
            $this->pages[$imprint] .= '<p>'.$maskedQuote.'</p>';
            $this->pages['https://shop1.nl/colofon'] = str_replace('platform.example', $domain, $this->pages['https://shop1.nl/colofon']);
        } else {
            $this->pages[self::SOURCE] .= '<a href="/impressum">Impressum</a>';
        }
        $this->pages['https://shop2.nl/colofon'] = '<h2>Betriebsanschrift</h2><address>WMM Hotel Betriebs GmbH &amp; Co. KG, Adolf-Scholz-Allee 8</address>';
        $this->pages['https://shop3.nl/colofon'] = '<p><strong>Operated by</strong><br>wmm&nbsp; Hotel Betriebs G. m. b. H.<br>&amp; Co. KG · info@shop3.nl<br>Adolf-Scholz-Allee 8</p>';

        $this->command->setInputs(['j']);
        self::assertSame(0, $this->command->execute($options), $this->command->getDisplay());
        $run = $this->queue->current($lead->getId());
        $proofs = $run['details']['manualBundle']['evidence'];
        self::assertSame('Betriebsanschrift WMM Hotel Betriebs GmbH & Co. KG, Adolf-Scholz-Allee 8', $proofs['shop2.nl']['quote']);
        self::assertSame($imprint, $proofs['shop2.nl']['operatorImprint']['source']);
        self::assertSame('WMM Hotel Betriebs GmbH & Co. KG', $proofs['shop3.nl']['name']);
        self::assertSame('wmm Hotel Betriebs G. m. b. H. & Co. KG', $proofs['shop3.nl']['operatorImprint']['memberName']);
        foreach ($proofs as $proof) self::assertSame($proof, DisclosureGrouping::platformBundleProof([$proof], $domain));
        self::assertSame(['type'=>'platform', 'source'=>'https://shop1.nl/colofon', 'quote'=>'Shop powered by Example Platform',
            'excerpt'=>'Shop powered by Example Platform', 'linkedHost'=>$domain, 'name'=>'Example Platform',
            'operatorLinkVerified'=>true], $proofs['shop1.nl']);
        $legacy = ['type'=>'platform', 'source'=>'https://shop2.nl/colofon', 'quote'=>$proofs['shop2.nl']['quote']];
        self::assertNull(DisclosureGrouping::platformBundleProof([$legacy], $domain));
        for ($step = 0; $step < 5; ++$step) $this->queue->once();
        $run = $this->queue->current($lead->getId());
        self::assertArrayHasKey('writer', $run['details'], json_encode($run['history']));
        if ($useImprintForMailbox) {
            $details = $run['details'];
            self::assertSame($maskedQuote, RecipientEvidence::platform($details, $options['--platform-recipient'], $imprint)['quote']);
            unset($details['platformResearch']['contacts'][0]['masked_quote_verified']);
            self::assertSame('platform_contact_missing', DisclosureGrouping::boundPlatformStatus($this->db, self::SHOPS, $details)['hold']);
        }
    }

    #[TestWith(['<h2>Betriebsanschrift</h2><p>WMM Hotel Verwaltung GmbH, Adolf-Scholz-Allee 8</p>'])]
    #[TestWith(['<h2>Betriebsanschrift</h2><p>Adolf-Scholz-Allee 8</p>'])]
    #[TestWith(['<h2>Betriebsanschrift</h2><p>Adolf-Scholz-Allee 8</p><p>WMM Hotel Betriebs GmbH</p>'])]
    #[TestWith(['<section><h2>Betriebsanschrift</h2></section><section><p>WMM Hotel Betriebs GmbH</p></section>'])]
    #[TestWith(['<h2>Betriebsanschrift</h2><p>Neue WMM Hotel Betriebs GmbH, Adolf-Scholz-Allee 8</p>'])]
    #[TestWith(['<h2>Betriebsanschrift</h2><p>WMM Hotel Betriebs GmbH &amp; Co. KG, Adolf-Scholz-Allee 8</p>'])]
    #[TestWith(['<h2>Betriebsanschrift</h2><p>WMM Hotel Betriebs GmbH<br>&amp; Co. KG<br>Adolf-Scholz-Allee 8</p>'])]
    #[TestWith(['<p>Betreiber: WMM Hotel Betriebs GmbH<br>&amp; Co.<br>KG<br>Adolf-Scholz-Allee 8</p>'])]
    #[TestWith(['<p>Betreiber: WMM Hotel Betriebs GmbH<br>&amp; Co. KG · info@shop2.nl</p>'])]
    #[TestWith(['<h2>Betriebsanschrift</h2><p>WMM Hotel Betriebs GmbH</p><p>&amp; Co. KG</p><p>Adolf-Scholz-Allee 8</p>'])]
    #[TestWith(['<h2>Webdesign</h2><p>WMM Hotel Betriebs GmbH</p>'])]
    public function testUnmatchedOperatorImprintCannotProveMembership(string $memberImprint): void
    {
        $this->gateway->expects(self::never())->method('submit');
        $this->cases(self::SHOPS);
        $options = $this->platformOptions();
        $imprint = 'https://platform.example/impressum';
        $options['--platform-source'] = $imprint;
        $this->pages[$imprint] = '<h1>Impressum</h1><p>WMM Hotel Betriebs GmbH</p><p>E-Mail: '.self::PLATFORM.'</p>';
        $this->pages['https://shop2.nl/colofon'] = $memberImprint;
        self::assertSame(Command::FAILURE, $this->command->execute($options + ['--dry-run'=>true]));
        self::assertStringContainsString('Auf https://shop2.nl/colofon fehlt ein sichtbarer Plattformbeleg', $this->command->getDisplay());
    }

    public function testPlatformVendorTextUsesStoredFooterAndFaqInTheDraft(): void
    {
        $this->gateway->expects(self::never())->method('submit');
        $hosts = ['estate-one.example', 'estate-two.example'];
        [$lead] = $this->cases($hosts, target: 4, pocHosts: [$hosts[1]=>'ESTATE-TWO.EXAMPLE']);
        $source = 'https://platform.example/faq';
        $excerpt = 'Hemsidan tillhandahålls av Platform.example';
        $quote = 'Information om cookies | Sitemap | RSS '.$excerpt;
        $this->pages[$source] = '<html lang="en"><title>FAQ</title><meta property="og:site_name" content="Example Platform">'
            .'<p>Platform operator: '.self::PLATFORM.'</p></html>';
        $this->pages['https://'.$hosts[0].'/'] = '<footer><p>'.$quote.'</p></footer>';
        $this->pages['https://'.$hosts[1].'/'] = '<footer><p>Cookie consent<br><span>Website provided by platform.example</span></p></footer>';
        $this->command->setInputs(['j']);
        self::assertSame(0, $this->command->execute(['--lead'=>$hosts[0], '--member'=>[$hosts[1]], '--reason'=>'Gemeinsame Plattform',
            '--platform-recipient'=>self::PLATFORM, '--platform-source'=>$source,
            '--member-evidence'=>array_map(static fn (string $host): string => "$host=https://$host/", $hosts),
        ]), $this->command->getDisplay());

        $container = self::getContainer();
        $container->get(SettingsService::class)->save(['stages.email_lint'=>'enforce']);
        for ($step = 0; $step < 5; ++$step) $this->queue->once();
        $run = $this->queue->current($lead->getId());
        self::assertArrayHasKey('writer', $run['details'], json_encode($run['history']));
        $worker = $container->get(ReportRoundWorker::class);
        self::assertSame('done', $worker->once()['state']);
        $emails = $container->get(CaseEmailQueue::class);
        $draft = $emails->draft($lead, $run['details']['round'], $run['details']['writer'], withLintContext: true);
        self::assertSame('Security report: XSS on 2 websites using Platform', $draft['subject']);
        self::assertStringStartsWith("Dear platform.example team,\n\n".'I would like to report security findings on the websites listed below to you confidentially. '
            .EmailWritingBlocks::managedForwarding(false, 'en'), $draft['body']);
        self::assertStringNotContainsString($excerpt, $draft['body']);
        self::assertStringContainsString('The page at '.$source.' lists this address.', $draft['body']);
        $location = 'The issues affect the URL parameter “view” under “/catalog” on the websites listed below.';
        self::assertStringContainsString($location, $draft['body']);
        self::assertStringContainsString("Affected installations:\n- estate-one.example — https://estate-one.example/catalog?view=fixture\n"
            .'- estate-two.example — https://ESTATE-TWO.EXAMPLE/catalog?view=fixture', $draft['body']);
        self::assertSame([], (new EmailBlockLint())->inspect($draft, $draft['lintContext']));
        $emails->enforceFinalWriterLint($lead, $draft);
        $fileEdit = ['body'=>$draft['body']."\n\nBitte prüfen Sie die Dateien search.ts und composer.lock."] + $draft;
        $emails->enforceFinalWriterLint($lead, $fileEdit);

        $this->queue->once();
        $this->queue->once();
        $review = $worker->claim();
        self::assertSame('review', $review['kind'] ?? null);
        self::assertSame($quote, $review['input']['platform_attribution']['evidence'][$hosts[0]]['quote']);
        self::assertSame($draft['body'], $review['input']['disclosure']['body']);
        self::assertSame([$source, $source], array_column($review['input']['disclosure']['members'], 'contactSource'));
        self::assertSame($source, $review['input']['contact_evidence']['url']);
        self::assertSame([[], []], $this->snapshot()['gmail']);

        foreach (['dry_run', 'off'] as $mode) {
            $container->get(SettingsService::class)->save(['stages.email_lint'=>$mode]);
            $emails->enforceFinalWriterLint($lead, $draft);
            $emails->enforceFinalWriterLint($lead, $fileEdit);
            foreach ([
                $draft['body']."\n\n- outsider.example — https://outsider.example/",
                $draft['body']."\n\nWeitere betroffene Installation: outsider.com",
                str_replace($location, 'The issues affect a different parameter.', $draft['body']),
            ] as $body) {
                self::assertNotSame($draft['body'], $body);
                try {
                    $emails->enforceFinalWriterLint($lead, ['body'=>$body] + $draft);
                    self::fail('The final platform safeguards accepted a changed draft in '.$mode);
                } catch (EmailPreparationException $error) {
                    self::assertSame(['review_decision', 409], [$error->errorCode, $error->httpStatus]);
                }
            }
        }
    }

    public function testPlatformBundleBlocksAPocBoundToAnotherMembersHost(): void
    {
        [$lead] = $this->cases(self::SHOPS, target: 4, pocHosts: [self::SHOPS[1]=>self::SHOPS[0]]);
        $this->command->setInputs(['j']);
        self::assertSame(0, $this->command->execute($this->platformOptions()), $this->command->getDisplay());
        for ($step = 0; $step < 5; ++$step) $this->queue->once();
        $run = $this->queue->current($lead->getId());
        self::assertSame(['blocked', 'platform_poc_host_mismatch'], [$run['state'], $run['reason']], json_encode($run['history']));
        self::assertArrayNotHasKey('writer', $run['details']);
        self::assertSame(0, (int)$this->db->fetchOne('SELECT COUNT(*) FROM ai_text_job'));
    }

    #[TestWith(['technical', 'Platform support'])]
    #[TestWith(['mixed', 'Platform support'])]
    #[TestWith(['provider', 'Platform support'])]
    #[TestWith(['provider', 'Platform technical contact'])]
    #[TestWith(['provider', 'Platform security contact'])]
    #[TestWith(['provider', 'Platform support', true])]
    #[TestWith(['provider', 'Contact'])]
    public function testPlatformMailboxesUseNeutralWordingRegardlessOfPublishedLabel(string $shopRole, string $mailboxLabel,
        bool $alsoListsOperator = false): void
    {
        [$lead] = $this->cases(self::SHOPS, target: 4);
        $options = $this->platformOptions();
        $address = $mailboxLabel === 'Contact' ? self::PLATFORM : 'support@vendor.example';
        $options['--platform-recipient'] = $address;
        $this->pages[self::SOURCE] = '<html lang="en">'.($alsoListsOperator
            ? '<p>Platform operator: '.$address.'</p><h2>'.$mailboxLabel.'</h2><p>Email: '.$address.'</p>'
            : '<p>'.$mailboxLabel.': '.$address.'</p>').'</html>';
        $quote = match ($shopRole) {
            'mixed' => 'Shop powered by Example Platform',
            'technical' => 'Technical support for this website provided by platform.example',
            default => 'Shop powered by platform.example',
        };
        if ($shopRole === 'mixed') {
            $url = 'https://'.self::SHOPS[0].'/colofon';
            $this->pages[$url] = '<footer>'.$this->pages[$url].'</footer>';
        } else {
            foreach (self::SHOPS as $host) $this->pages['https://'.$host.'/colofon'] = '<p>'.$quote.'</p>';
        }
        $this->command->setInputs(['j']);
        self::assertSame(0, $this->command->execute($options), $this->command->getDisplay());
        for ($step = 0; $step < 5; ++$step) $this->queue->once();
        $run = $this->queue->current($lead->getId());
        self::assertArrayHasKey('writer', $run['details'], json_encode($run['history']));
        $container = self::getContainer();
        self::assertSame('done', $container->get(ReportRoundWorker::class)->once()['state']);
        $draft = $container->get(CaseEmailQueue::class)->draft($lead, $run['details']['round'], $run['details']['writer'], withLintContext: true);
        self::assertSame($address, $draft['recipient']);
        $name = $shopRole === 'mixed' ? 'Example Platform' : 'platform';
        self::assertSame('Security report: XSS on 3 websites using '.$name, $draft['subject']);
        self::assertStringStartsWith("Dear platform.example team,\n\n"
            .'I would like to report security findings on the websites listed below to you confidentially. '
            .EmailWritingBlocks::managedForwarding(false, 'en')."\n\n"
            .'The contact page at '.self::SOURCE.' lists this address.', $draft['body']);
        self::assertStringNotContainsString($quote, $draft['body']);
        self::assertSame([], (new EmailBlockLint())->inspect($draft, $draft['lintContext']));
    }

    public function testPlatformMxIsRecheckedBeforeWriterEntry(): void
    {
        [$lead] = $this->cases(self::SHOPS, target: 3);
        $this->command->setInputs(['j']);
        self::assertSame(0, $this->command->execute($this->platformOptions()));
        $this->queue->once();
        $this->queue->once();
        self::assertSame(3, $this->queue->current($lead->getId())['stage']);
        $this->dns->answers['platform.example'] = [DNS_MX=>[]];
        $this->queue->once();
        $run = $this->queue->current($lead->getId());
        self::assertSame('recipient_mx_missing', $run['details']['contactChoice']['issue']);
        self::assertArrayNotHasKey('writer', $run['details']);
        self::assertSame(0, (int)$this->db->fetchOne('SELECT COUNT(*) FROM ai_text_job'));
    }

    public function testExplicitPlatformSupportCanPublishAnExternalMailbox(): void
    {
        $this->cases(self::SHOPS);
        $options = $this->platformOptions();
        $address = 'support@vendor.example';
        $this->pages[self::SOURCE] = '<h2>Platform support</h2><p>Email: '.$address.'</p>'
            .'<h2>Consumer arbitration</h2><p>Contact: board@vendor.example</p>';
        $options['--platform-recipient'] = $address;
        self::assertSame(0, $this->command->execute($options + ['--dry-run'=>true]), $this->command->getDisplay());
        self::assertStringContainsString('Platform support Email: '.$address, $this->command->getDisplay());
    }

    #[TestWith(['https://platform.example/vanliga-fragor', '', 'faq'])]
    #[TestWith(['https://www.platform.example/villkor', '', 'terms'])]
    #[TestWith(['https://platform.example/help/page-42', 'Vanliga frågor | Platform', 'faq'])]
    #[TestWith(['https://platform.example/help/page-43', 'Terms and conditions', 'terms'])]
    public function testManualPlatformBundleStoresFaqOrTermsWithLiteralMailbox(string $source, string $title, string $type): void
    {
        $this->gateway->expects(self::never())->method('submit');
        [$lead] = $this->cases(self::SHOPS);
        $options = $this->platformOptions();
        $options['--platform-source'] = $source;
        $quote = 'Du når oss på '.self::PLATFORM.'.';
        $this->pages[$source] = '<title>'.$title.'</title><p>'.$quote.'</p>';

        $this->command->setInputs(['j']);
        self::assertSame(0, $this->command->execute($options), $this->command->getDisplay());

        $research = $this->queue->current($lead->getId())['details']['platformResearch'];
        self::assertSame($type, $research['source_type']);
        self::assertSame($source, $research['source']);
        self::assertSame(self::PLATFORM, $research['contacts'][0]['value']);
        self::assertSame($quote, $research['contacts'][0]['literal_quote']);
    }

    #[TestWith(['https://platform.example/faq', self::PLATFORM, '<p>Kontakta oss via formuläret.</p>', 'fehlt ein sichtbarer Kontaktbeleg'])]
    #[TestWith(['https://platform.example/faq', self::PLATFORM, '<a href="mailto:%s">E-Mail</a><p hidden>%s</p>', 'fehlt ein sichtbarer Kontaktbeleg'])]
    #[TestWith(['https://platform.example/faq', self::PLATFORM, '<p>Kontakta %s.vendor.example.</p>', 'fehlt ein sichtbarer Kontaktbeleg'])]
    #[TestWith(['https://vendor.example/faq', self::PLATFORM, '<p>Kontakta %s.</p>', 'erfordern eine Adresse der Plattform-Domain', Command::INVALID])]
    #[TestWith(['https://platform.example/terms', 'support@vendor.example', '<p>Kontakta %s.</p>', 'erfordern eine Adresse der Plattform-Domain', Command::INVALID])]
    #[TestWith(['https://platform.example/news', self::PLATFORM, '<title>Conservation</title><p>Kontakta %s.</p>', 'Nenne eine gültige Plattform-Mailbox', Command::INVALID])]
    public function testManualPlatformBundleRejectsIneligibleFaqOrTerms(
        string $source, string $recipient, string $body, string $message,
        int $status = Command::FAILURE,
    ): void {
        $this->gateway->expects(self::never())->method('submit');
        $this->cases(self::SHOPS);
        $options = $this->platformOptions();
        $options['--platform-source'] = $source;
        $options['--platform-recipient'] = $recipient;
        $this->pages[$source] = sprintf($body, $recipient, $recipient);
        $before = $this->snapshot();

        self::assertSame($status, $this->command->execute($options + ['--dry-run'=>true]), $this->command->getDisplay());
        self::assertStringContainsString($message, $this->command->getDisplay());
        self::assertSame($before, $this->snapshot());
    }

    public function testPlatformContactPageAcceptsLinkedTechnicalSupportLine(): void
    {
        $this->gateway->expects(self::never())->method('submit');
        $this->cases(self::SHOPS);
        $options = $this->platformOptions();
        $this->pages[self::SOURCE] = '<h1>Contact</h1><h2>Consumer arbitration</h2><p>Email: board@platform.example</p>'
            .'<h2>Technical support</h2><p>For technical support, email '
            .'<a href="mailto:'.self::PLATFORM.'">'.self::PLATFORM.'</a>.</p>';

        self::assertSame(0, $this->command->execute($options + ['--dry-run'=>true]), $this->command->getDisplay());
        self::assertStringContainsString('For technical support, email '.self::PLATFORM, $this->command->getDisplay());
    }

    public function testPlatformContactPageAcceptsLinkedTechnicalSupportInsideDiv(): void
    {
        $this->gateway->expects(self::never())->method('submit');
        $this->cases(self::SHOPS);
        $options = $this->platformOptions();
        $this->pages[self::SOURCE] = '<h1>Contact</h1><h2>Consumer arbitration</h2><div>Email: board@platform.example</div>'
            .'<h2>Technical support</h2><div>For technical support, email '
            .'<a href="mailto:'.self::PLATFORM.'">'.self::PLATFORM.'</a>.</div>';

        self::assertSame(0, $this->command->execute($options + ['--dry-run'=>true]), $this->command->getDisplay());
        self::assertStringContainsString('For technical support, email '.self::PLATFORM, $this->command->getDisplay());
    }

    public function testPlatformBundleCreatesFirstGmailDraftAfterExternalApproval(): void
    {
        [$lead] = $this->cases(self::SHOPS, target: 5);
        $this->command->setInputs(['j']);
        self::assertSame(0, $this->command->execute($this->platformOptions()), $this->command->getDisplay());
        $host = self::SHOPS[0];
        $id = $this->queue->current($lead->getId())['id'];
        for ($step = 0; $step < 5; ++$step) $this->queue->once();
        $worker = self::getContainer()->get(ReportRoundWorker::class);
        self::assertSame('done', $worker->once()['state']);
        $this->queue->once(); // Accept the writer result.
        $this->queue->once(); // Queue the review.
        $review = $worker->claim();
        self::assertSame('review', $review['kind'] ?? null);
        $worker->finish($review, ['state'=>'done', 'result'=>['verdict'=>'approved', 'feedback'=>'Fixture passed.',
            'checks'=>array_fill_keys(ReportRoundAdapter::DISCLOSURE_CHECKS, true),
            'coverage'=>array_fill(0, count(self::SHOPS), true), 'openPoints'=>[]],
            'usage'=>['input'=>100, 'output'=>20, 'cached'=>null]]);
        $this->queue->once();

        $audit = $this->queue->gmailAuditSnapshot($host, $id, withContactEvidence: true);
        self::assertSame('review_decision', $audit['status']);
        self::assertTrue($audit['route_evidence_present']);
        self::assertSame(self::PLATFORM, $audit['contact_evidence']['address']);
        self::assertSame([], $this->snapshot()['gmail'][0]);
        // External audit and Gmail approval already perform their own checks inside a transaction.
        $this->dns->beforeLookup = null;
        $decision = $this->queue->decideExternalAudit($host, $id, $audit['content_sha256'], 1, $audit['revision'],
            $audit['route_evidence_sha256'], fixHint: null, confirmed: true);
        self::assertSame('gmail_ready', $decision['reason']);
        $ready = $this->queue->gmailAuditSnapshot($host, $id);
        $approval = $this->queue->approveGmailExact($host, $id, $ready['content_sha256'], 1, $ready['revision'],
            $ready['route_evidence_sha256']);
        self::assertSame($audit['content_sha256'], $approval['content_sha256']);
        self::assertSame([], $this->snapshot()['gmail'][0]);

        $this->gateway->expects(self::once())->method('submit')->willReturnCallback(function (array $request) use ($id): array {
            self::assertFalse($this->db->isTransactionActive());
            self::assertSame('create', $request['operation']);
            self::assertSame($id, $request['attempt_id']);
            self::assertSame(self::PLATFORM, $request['recipient']);
            return ['ok'=>true, 'state'=>'verified', 'draft_id'=>'draft-platform', 'message_id'=>'message-platform']
                + array_intersect_key($request, array_flip(['attempt_id', 'account', 'content_sha256']));
        });
        $this->queue->once();
        $run = $this->queue->current($lead->getId());
        self::assertSame([5, 'done', null], [$run['stage'], $run['state'], $run['reason']], json_encode($run['history']));
        $draft = $this->queue->gmailAuditSnapshot($host, $id);
        self::assertSame('gmail_draft', $draft['status']);
        self::assertSame('draft-platform', $draft['draft_id']);
        self::assertSame($audit['content_sha256'], $draft['content_sha256']);
    }

    #[TestWith(['mailbox'])]
    #[TestWith(['missing_evidence'])]
    #[TestWith(['unproven_platform'])]
    #[TestWith(['review_widget'])]
    #[TestWith(['analytics_widget'])]
    #[TestWith(['widget_attribution_line'])]
    #[TestWith(['payment_attribution_line', '·'], 'payment attribution with middle dot')]
    #[TestWith(['payment_attribution_line', '•'], 'payment attribution with bullet')]
    #[TestWith(['foreign_mailbox'])]
    #[TestWith(['support_line_wrong_mailto'])]
    #[TestWith(['arbitration_mailbox'])]
    #[TestWith(['arbitration_contact_heading'])]
    #[TestWith(['credited_mailbox'])]
    #[TestWith(['missing_mx'])]
    #[TestWith(['sent'])]
    public function testPreviewFailsClosed(string $failure, string $separator = ''): void
    {
        if ($failure === 'mailbox') {
            [$lead] = $this->cases(['a-shop.example', 'b-tyres.test']);
            $this->publishMailbox($lead);
            $options = ['--lead'=>'a-shop.example', '--member'=>['b-tyres.test'], '--reason'=>'Gemeinsames Postfach'];
            $message = 'b-tyres.test fehlt';
        } else {
            [, , $third] = $this->cases(self::SHOPS);
            $options = $this->platformOptions();
            $message = match ($failure) {
                'missing_evidence' => 'Für shop3.nl fehlt --member-evidence',
                'unproven_platform', 'review_widget', 'analytics_widget', 'widget_attribution_line',
                'payment_attribution_line' => 'fehlt ein sichtbarer Plattformbeleg für shop3.nl',
                'foreign_mailbox', 'support_line_wrong_mailto', 'arbitration_mailbox', 'arbitration_contact_heading',
                'credited_mailbox' => 'fehlt ein sichtbarer Kontaktbeleg',
                'missing_mx' => 'recipient_mx_missing',
                'sent' => 'shop3.nl braucht genau einen aktuellen offenen Lauf',
            };
            match ($failure) {
                'missing_evidence' => array_pop($options['--member-evidence']),
                'unproven_platform' => $this->pages['https://shop3.nl/colofon'] = '<p>We are independent of platform.example.</p>',
                'review_widget' => $this->pages['https://shop3.nl/colofon'] =
                    '<section><h2>Customer reviews</h2><p>Powered by <a href="https://platform.example/">Ratings</a></p></section>',
                'analytics_widget' => $this->pages['https://shop3.nl/colofon'] =
                    '<p>Analytics widget. Platform provided by platform.example</p>',
                'widget_attribution_line' => $this->pages['https://shop3.nl/colofon'] =
                    '<p>Platform: <a href="https://platform.example/">Customer Reviews Widget</a></p>',
                'payment_attribution_line' => $this->pages['https://shop3.nl/colofon'] =
                    '<footer><p>Zahlungsabwicklung '.$separator.' <span>Plattform: platform.example</span></p></footer>',
                'foreign_mailbox' => $this->pages[self::SOURCE] .= '<h2>External services</h2><p>Contact: agency@vendor.example</p>',
                'support_line_wrong_mailto' => $this->pages[self::SOURCE] = '<p>For technical support, email '
                    .'<a href="mailto:other@platform.example">'.self::PLATFORM.'</a>.</p>'
                    .'<p><a href="mailto:'.self::PLATFORM.'">Another link</a></p>',
                'arbitration_mailbox' => $this->pages[self::SOURCE] .=
                    '<h2>Consumer arbitration</h2><p>Contact: board@platform.example</p>',
                'arbitration_contact_heading' => $this->pages[self::SOURCE] .=
                    '<div><h2>Consumer arbitration</h2></div><div><h3>Contact</h3><p>Email: board@platform.example</p></div>',
                'credited_mailbox' => $this->pages[self::SOURCE] .= '<h2>Web design credits</h2><p>Platform support: studio@vendor.example</p>',
                'missing_mx' => $this->dns->answers['platform.example'] = [DNS_MX=>[]],
                'sent' => $this->recordDraft($third, sent: true),
            };
            $options['--platform-recipient'] = match ($failure) {
                'foreign_mailbox' => 'agency@vendor.example',
                'arbitration_mailbox', 'arbitration_contact_heading' => 'board@platform.example',
                'credited_mailbox' => 'studio@vendor.example',
                default => self::PLATFORM,
            };
        }
        $before = $this->snapshot();
        self::assertSame(1, $this->command->execute($options + ['--dry-run'=>true]));
        self::assertStringContainsString($message, $this->command->getDisplay());
        self::assertSame($before, $this->snapshot());
    }

    #[TestWith(['sent'])]
    #[TestWith(['citation'])]
    #[TestWith(['mx'])]
    public function testApplyRejectsLateChanges(string $failure): void
    {
        [, , $third] = $this->cases(self::SHOPS);
        $options = $this->platformOptions();
        $manual = ['lead'=>$options['--lead'], 'members'=>$options['--member'], 'reason'=>$options['--reason'],
            'platformRecipient'=>self::PLATFORM, 'platformSource'=>self::SOURCE, 'memberEvidence'=>$options['--member-evidence']];
        $preview = $this->queue->bundleMailboxesPreview(manual: $manual);
        if ($failure === 'citation') $this->pages['https://shop3.nl/colofon'] = '<p>Other platform</p>';
        if ($failure === 'mx') $this->dns->answers['platform.example'] = [DNS_MX=>[]];
        $apply = fn () => $this->queue->bundleMailboxes($preview, manual: $manual);
        if ($failure === 'sent') {
            [, $platform, $mx] = (new \ReflectionMethod(DisclosureStageQueue::class, 'prepareManualMailboxPreview'))->invoke($this->queue, $manual);
            $this->recordDraft($third, sent: true);
            // The update arrives after Apply's evidence fetch and before it acquires its writer lock.
            $commit = new \ReflectionMethod(DisclosureStageQueue::class, 'commitManualMailboxGroup');
            $apply = fn () => (new \ReflectionMethod(DisclosureStageQueue::class, 'write'))->invoke($this->queue,
                fn () => $commit->invoke($this->queue, $preview, $manual, $platform, $mx));
        }
        $before = $this->snapshot();
        try {
            $apply();
            self::fail('Apply accepted a changed platform selection.');
        } catch (\DomainException $error) {
            self::assertSame('bundle_preview_changed', $error->getMessage());
        }
        self::assertSame($before, $this->snapshot());
    }

    private function cases(array $hosts, int $target = 1, array $pocHosts = []): array
    {
        $service = self::getContainer()->get(FindingService::class);
        $cases = [];
        foreach ($hosts as $host) {
            $case = $service->createFinding('https://'.($pocHosts[$host] ?? $host).'/catalog?view=fixture',
                hostname: isset($pocHosts[$host]) ? $host : null, type: 'unclassified', expectedEvidence: 'FIXTURE');
            $observation = (new RetestRun())->setFinding($case)->setMode('browser')->setResult('still_vulnerable')
                ->setFinishedAt(new \DateTimeImmutable())->setRawResult(['proofContext'=>WorkerProofResolver::captureContext($case),
                    'dialogEvents'=>[['message'=>'FIXTURE']]]);
            $this->entityManager->persist($observation);
            $this->entityManager->flush();
            $service->assess($case, 'confirmed');
            self::assertSame('eligible', self::getContainer()->get(ReportProjectionService::class)->refresh($case)['gate']);
            $this->queue->enqueue($case, $target);
            $cases[] = $case;
        }
        return $cases;
    }

    private function recordCommonOperator(array $hosts): string
    {
        $fixture = new OperatorFixture();
        $directory = self::getContainer()->get(OperatorDirectory::class);
        $operator = $fixture->operator($directory, 'common-operator', $hosts[0]);
        $directory->recordHost($operator, 'operator', $fixture->evidence($hosts[1], 'operator'));
        return $operator;
    }

    private function separateMailboxMember(string $host, array $lead): Finding
    {
        // Simulate a preexisting separate run on a sibling host.
        $this->db->update('disclosure_stage_run', ['reason'=>'claim_conflict'], ['id'=>$lead['id']]);
        [$member] = $this->cases([$host], target: $lead['target']);
        $this->db->update('disclosure_stage_run', ['reason'=>$lead['reason']], ['id'=>$lead['id']]);
        self::assertNotSame($lead['id'], $this->queue->current($member->getId())['id']);
        return $member;
    }

    private function publishMailbox(Finding $case, bool $select = true, bool $contactPage = false): string
    {
        $attempt = (string)Uuid::v7();
        $host = $case->getDomain()->getHostname();
        $this->db->insert('contact_discovery', ['id'=>$attempt, 'finding_id'=>$case->getId(), 'provider'=>'security_txt',
            'fetched_at'=>date('Y-m-d H:i:s'), 'result'=>ReportRoundCatalog::json([
                'status'=>'found', 'source'=>'https://'.$host.($contactPage ? '/contact' : '/.well-known/security.txt'),
                'contacts'=>[['channel'=>'email', 'value'=>self::MAILBOX]],
            ] + ($contactPage ? ['metadata'=>['local_page'=>'contact_page']] : []))]);
        if ($select) {
            self::getContainer()->get(ContactRouteService::class)->save($case, ['mode'=>'suggestion', 'revision'=>'none',
                'attempt_id'=>$attempt, 'contact_index'=>'0']);
        }
        return $attempt;
    }

    private function recordDraft(Finding $case, bool $sent = false): void
    {
        $run = $this->queue->current($case->getId());
        $host = $case->getDomain()->getHostname();
        $draftRef = str_replace('.', '-', $host);
        $row = ['attempt_id'=>$run['id'], 'finding_id'=>$case->getId(), 'case_key'=>hash('sha256', $case->getId()),
            'account'=>'reports@example.org', 'recipient'=>self::MAILBOX, 'content_sha256'=>str_repeat('0', 64),
            'subject'=>'Prior draft', 'fingerprint'=>'fixture', 'language'=>'en', 'state'=>'verified',
            'created_at'=>date(DATE_ATOM), 'updated_at'=>date(DATE_ATOM), 'draft_id'=>'draft-'.$draftRef, 'message_id'=>'message-'.$draftRef];
        $this->db->insert('gmail_draft_attempt', $row);
        GmailDraftTracking::register($this->db, $row);
        if ($sent) $this->db->update('gmail_draft_follow_up', ['status'=>'sent', 'sent_at'=>time()], ['attempt_id'=>$run['id']]);
        $this->db->update('disclosure_stage_run', ['stage'=>5, 'state'=>'done', 'details'=>ReportRoundCatalog::json($run['details'] + [
            'gmailDispatch'=>time(), 'output'=>'email', 'contactRevision'=>self::getContainer()->get(ContactRouteService::class)->state($case)['revision'],
        ])], ['id'=>$run['id']]);
    }

    private function platformOptions(): array
    {
        $this->pages[self::SOURCE] = '<html lang="en"><p>Platform support: '.self::PLATFORM.'</p></html>';
        $evidence = [];
        foreach (self::SHOPS as $host) {
            $url = 'https://'.$host.'/colofon';
            $this->pages[$url] = match ($host) {
                'shop1.nl' => '<p>Shop powered by <a href="https://platform.example/">Example Platform</a></p>',
                'shop2.nl' => '<p>CMS: platform.example</p>',
                'shop3.nl' => '<p>Technical support for this website by platform.example</p>',
            };
            $evidence[] = "$host=$url";
        }
        return ['--lead'=>self::SHOPS[0], '--member'=>array_slice(self::SHOPS, 1), '--reason'=>'Gemeinsame Plattform',
            '--platform-recipient'=>self::PLATFORM, '--platform-source'=>self::SOURCE, '--member-evidence'=>$evidence];
    }

    private function snapshot(): array
    {
        return ['runs'=>$this->db->fetchAllAssociative('SELECT * FROM disclosure_stage_run ORDER BY id'),
            'gmail'=>[$this->db->fetchAllAssociative('SELECT * FROM gmail_draft_attempt ORDER BY attempt_id'),
                $this->db->fetchAllAssociative('SELECT * FROM gmail_draft_follow_up ORDER BY attempt_id')]];
    }
}
