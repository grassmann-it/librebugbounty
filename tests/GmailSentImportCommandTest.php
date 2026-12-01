<?php

declare(strict_types=1);

namespace App\Tests;

use App\Entity\{Domain, Finding};
use App\Service\{EmailPreparationService, GmailDraftGatewayInterface, GmailDraftService, MailboxAlreadyContacted};
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Uid\Uuid;

final class GmailSentImportCommandTest extends DatabaseTestCase
{
    private const ACCOUNT = 'reports@example.invalid';
    private Connection $db;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db = $this->entityManager->getConnection();
        $this->db->executeStatement('DROP TABLE IF EXISTS manual_sent_contact');
        $this->db->executeStatement('DROP TABLE IF EXISTS gmail_sent_import_checkpoint');
        foreach (['20261124000000', '20261129160000', '20261129203000'] as $version) {
            require_once dirname(__DIR__).'/migrations/Version'.$version.'.php';
            $class = 'DoctrineMigrations\\Version'.$version;
            $migration = new $class($this->db, new NullLogger());
            $migration->up(new Schema());
            foreach ($migration->getSql() as $sql) $this->db->executeStatement($sql->getStatement());
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            $this->db->executeStatement('DROP TABLE IF EXISTS manual_sent_contact');
            $this->db->executeStatement('DROP TABLE IF EXISTS gmail_sent_import_checkpoint');
            $this->db->executeStatement('DROP TABLE IF EXISTS contact_work_item');
            $this->db->executeStatement('DROP TABLE IF EXISTS contact_workflow_rule');
        }
        parent::tearDown();
    }

    public function testSentImportPreviewsPagesAndStoresEachMessageOnceForAllRecipients(): void
    {
        $requests = [];
        $command = $this->command(function (array $request) use (&$requests): array {
            $requests[] = $request;
            self::assertFalse($this->db->isTransactionActive());
            self::assertSame('agency.example', $request['recipient_domain']);
            $firstPage = !isset($request['page_token']);
            return ['messages'=>[$this->message($firstPage ? 'message-1' : 'message-2')], 'next_page_token'=>$firstPage ? 'next-page' : null];
        });

        self::assertSame(0, $command->execute(['--domain'=>'AGENCY.EXAMPLE']));
        $preview = json_decode($command->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('preview', $preview['status']);
        self::assertSame(['message-1', 'message-2'], array_column($preview['messages'], 'message_id'));
        self::assertSame('next-page', $requests[1]['page_token']);
        self::assertSame(0, (int)$this->db->fetchOne('SELECT count(*) FROM manual_sent_contact'));

        foreach ([2, 0] as $expected) {
            self::assertSame(0, $command->execute(['--domain'=>'agency.example', '--yes'=>true]));
            self::assertSame($expected, json_decode($command->getDisplay(), true, flags: JSON_THROW_ON_ERROR)['imported']);
            self::assertSame(2, (int)$this->db->fetchOne('SELECT count(*) FROM manual_sent_contact'));
        }

        self::assertSame('mailbox', MailboxAlreadyContacted::conflict($this->db, 'R2-SENT-SECURITY-FIXTURE@gmail.com', 'unrelated.example')['match']);
        self::assertSame('mailbox', MailboxAlreadyContacted::conflict($this->db, 'r2-sent-gmx-fixture@gmx.com', 'unrelated.example')['match']);
        self::assertNull(MailboxAlreadyContacted::conflict($this->db, 'r2-other-gmx-fixture@gmx.com', 'unrelated.example'));
        self::assertSame('recipient_domain', MailboxAlreadyContacted::conflict($this->db, 'other@eu.agency.example', 'unrelated.example')['match']);
        self::assertSame('site_domain', MailboxAlreadyContacted::conflict($this->db, 'office@new.example', 'portal.shop.example.org')['match']);
        self::assertNull(MailboxAlreadyContacted::conflict($this->db, 'r2-other-gmail-fixture@gmail.com', 'shop.example.org.decoy.test'));
        self::assertNull(MailboxAlreadyContacted::conflict($this->db, 'r2-other-gmail-fixture@gmail.com', 'xexample.org'));
        self::assertNull(MailboxAlreadyContacted::conflict($this->db, 'r2-other-gmail-fixture@gmail.com', 'other.example'));
    }

    #[TestWith([2, 'waiting', 'contact_decision'])]
    #[TestWith([5, 'done', null])]
    public function testSentImportFromOpenDraftsSearchesOrganisationDomainsAndExactFreemailMailbox(int $stage, string $state, ?string $reason): void
    {
        $this->draft('ops@eu.agency.example');
        $this->draft('r2-sent-security-fixture@gmail.com');
        $this->draft('old@closed.example', 'deleted_internal');
        $this->db->executeStatement('CREATE TABLE contact_work_item (allow_hunter INTEGER)');
        $this->db->executeStatement('CREATE TABLE contact_workflow_rule (target_stage INTEGER)');
        $finding = $this->db->fetchOne("SELECT finding_id FROM gmail_draft_attempt WHERE recipient='old@closed.example'");
        $this->db->insert('disclosure_stage_run', ['id'=>(string)Uuid::v7(), 'finding_id'=>$finding,
            'basis'=>hash('sha256', $finding), 'stage'=>$stage, 'target'=>5, 'state'=>$state, 'reason'=>$reason,
            'details'=>'{}', 'history'=>'[]', 'updated_at'=>time()]);
        $this->db->insert('finding_contact_route', ['finding_id'=>$finding, 'channel'=>'email',
            'destination'=>'contact@active.example', 'provenance'=>'{}', 'revision'=>(string)Uuid::v7(), 'changed_at'=>'2026-11-29']);
        $scopes = [];
        $command = $this->command(function (array $request) use (&$scopes): array {
            $scopes[] = $request['recipient_domain'] ?? $request['recipient'];
            return ['messages'=>[], 'next_page_token'=>null];
        });
        self::assertSame(0, $command->execute(['--from-open-drafts'=>true]));
        self::assertSame(['active.example', 'agency.example', 'eu.agency.example', 'r2-sent-security-fixture@gmail.com'], $scopes);
        self::assertSame(2, $command->execute(['--domain'=>'agency.example', '--from-open-drafts'=>true]));
    }

    public function testSentImportStreamsBulkPreviewAndResumesOnlyFailedTargets(): void
    {
        $this->draft('ops@alpha.example');
        $this->draft('ops@bravo.example');
        $this->draft('r2-sent-security-fixture@gmail.com');
        $requests = [];
        $failRateLimit = true;
        $command = $this->command(function (array $request) use (&$requests, &$command, &$failRateLimit): array {
            $target = $request['recipient_domain'] ?? $request['recipient'];
            $requests[] = $target;
            if ($target === 'bravo.example' && $failRateLimit) {
                $failRateLimit = false;
                self::assertStringContainsString('"message_id":"message-alpha"', $command->getDisplay());
                return ['ok'=>false, 'state'=>'busy', 'error_code'=>'gmail_rate_limited', 'retry_after'=>45];
            }
            return ['messages'=>[$this->message($target === 'alpha.example' ? 'message-alpha' : 'message-other')]];
        });

        self::assertSame(1, $command->execute(['--from-open-drafts'=>true]));
        self::assertSame(['alpha.example', 'bravo.example', 'r2-sent-security-fixture@gmail.com'], $requests);
        [$alpha, $bravo, $mailbox, $summary] = $this->events($command);
        self::assertSame(['message-alpha'], array_column($alpha['messages'], 'message_id'));
        self::assertSame('rate_limited', $bravo['status']);
        self::assertSame(45, $bravo['retry_after']);
        self::assertSame('mailbox', $mailbox['scope']);
        self::assertSame([2, 2, 1, 0], [$summary['checked'], $summary['hits'], $summary['failed'], $summary['imported']]);
        self::assertSame('bravo.example', $summary['errors'][0]['target']);
        self::assertSame(0, (int)$this->db->fetchOne('SELECT count(*) FROM manual_sent_contact'));

        $requests = [];
        self::assertSame(0, $command->execute(['--resume'=>null]));
        self::assertSame(['bravo.example'], $requests);
        self::assertSame(['skipped', 'preview', 'skipped', 'preview'], array_column($this->events($command), 'status'));
        self::assertSame(2, $this->events($command)[3]['skipped']);

        $requests = [];
        self::assertSame(0, $command->execute(['--yes'=>true, '--resume'=>null]));
        self::assertSame(['alpha.example', 'bravo.example', 'r2-sent-security-fixture@gmail.com'], $requests);
        self::assertSame(2, $this->events($command)[3]['hits']);
        self::assertSame(2, $this->events($command)[3]['imported']);
    }

    public function testSentImportCommitsEachBulkTargetAndRetriesExpiredOrIncompleteTargets(): void
    {
        $this->draft('ops@alpha.example');
        $this->draft('ops@bravo.example');
        $this->draft('r2-sent-security-fixture@gmail.com');
        $requests = [];
        $firstRun = true;
        $command = $this->command(function (array $request) use (&$requests, &$firstRun): array {
            self::assertFalse($this->db->isTransactionActive());
            $target = $request['recipient_domain'] ?? $request['recipient'];
            $page = $request['page_token'] ?? null;
            $requests[] = [$target, $page];
            if ($target === 'bravo.example') {
                self::assertSame(['message-shared'], $this->db->fetchFirstColumn('SELECT message_id FROM manual_sent_contact'));
                if ($firstRun && $page !== null) return ['ok'=>false, 'state'=>'rejected', 'error_code'=>'gmail_auth_failed'];
                return ['messages'=>[$this->message('message-bravo')], 'next_page_token'=>$firstRun ? 'page-2' : null];
            }
            return ['messages'=>[$this->message('message-shared')]];
        });

        self::assertSame(1, $command->execute(['--yes'=>true, '--from-open-drafts'=>true]));
        self::assertSame([['alpha.example', null], ['bravo.example', null], ['bravo.example', 'page-2'], ['r2-sent-security-fixture@gmail.com', null]], $requests);
        $summary = $this->events($command)[3];
        self::assertSame([2, 1, 1, 1], [$summary['checked'], $summary['hits'], $summary['failed'], $summary['imported']]);
        self::assertSame('gmail_auth_failed', $summary['errors'][0]['error_code']);
        self::assertSame(['message-shared'], $this->db->fetchFirstColumn('SELECT message_id FROM manual_sent_contact'));

        $this->db->executeStatement("UPDATE gmail_sent_import_checkpoint SET checked_at=? WHERE target='alpha.example'", [time() - 360]);
        $this->db->insert('gmail_sent_import_checkpoint', ['account'=>'other@example.invalid', 'mode'=>'applied',
            'scope'=>'domain', 'target'=>'bravo.example', 'checked_at'=>time()]);
        $requests = [];
        $firstRun = false;
        self::assertSame(0, $command->execute(['--yes'=>true, '--resume'=>'5']));
        self::assertSame([['alpha.example', null], ['bravo.example', null]], $requests);
        self::assertSame(1, $this->events($command)[3]['imported']);
        self::assertSame(1, $this->events($command)[3]['skipped']);
        self::assertSame(['message-bravo', 'message-shared'], $this->db->fetchFirstColumn('SELECT message_id FROM manual_sent_contact ORDER BY message_id'));
        self::assertSame(2, $command->execute(['--resume'=>'0']));
        self::assertSame(2, $command->execute(['--resume'=>null, '--domain'=>'alpha.example']));
    }

    private function events(CommandTester $command): array
    {
        return array_map(static fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR),
            explode("\n", trim($command->getDisplay())));
    }

    private function draft(string $recipient, string $state = 'verified'): void
    {
        $domain = (new Domain())->setHostname('site-'.str_replace(['@', '.'], '-', $recipient).'.example');
        $finding = (new Finding())->setDomain($domain)->setUrl('https://'.$domain->getHostname())->setTitle('Fixture')->setType('unclassified');
        $this->entityManager->persist($domain);
        $this->entityManager->persist($finding);
        $this->entityManager->flush();
        $this->db->insert('gmail_draft_attempt', ['attempt_id'=>(string)Uuid::v7(), 'case_key'=>hash('sha256', $recipient),
            'finding_id'=>$finding->getId(), 'account'=>self::ACCOUNT, 'fingerprint'=>'fixture', 'language'=>'en',
            'content_sha256'=>hash('sha256', $recipient), 'recipient'=>$recipient, 'subject'=>'Fixture', 'state'=>$state,
            'draft_id'=>'draft-fixture', 'created_at'=>'2026-11-22', 'updated_at'=>'2026-11-22']);
    }

    private function command(\Closure $search): CommandTester
    {
        $container = self::getContainer();
        $gateway = $this->createMock(GmailDraftGatewayInterface::class);
        $gateway->method('configured')->willReturn(true);
        $gateway->method('sentSearch')->willReturnCallback(static fn (array $request): array =>
            $search($request) + ['ok'=>true, 'state'=>'searched', 'account'=>self::ACCOUNT]);
        foreach (array_diff(get_class_methods(GmailDraftGatewayInterface::class), ['configured', 'sentSearch']) as $method) {
            $gateway->expects(self::never())->method($method);
        }
        $container->set(GmailDraftService::class, new GmailDraftService($this->db,
            $container->get(EmailPreparationService::class), $gateway, self::ACCOUNT));
        return new CommandTester((new Application(self::$kernel))->find('app:gmail:sent-import'));
    }

    private function message(string $id): array
    {
        return ['message_id'=>$id, 'thread_id'=>'thread-1', 'sent_at'=>1795300000000,
            'subject'=>'Security report: shop.example.org', 'to'=>['ops@agency.example'],
            'cc'=>['r2-sent-gmx-fixture@gmx.com'], 'bcc'=>['r2-sent-security-fixture@gmail.com']];
    }
}
