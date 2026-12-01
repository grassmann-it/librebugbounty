<?php

declare(strict_types=1);

namespace App\Tests;

use App\Service\MailboxAlreadyContacted;
use Doctrine\DBAL\{Connection, DriverManager};
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class MailboxAlreadyContactedTest extends TestCase
{
    private function database(): Connection
    {
        $db = DriverManager::getConnection(['driver'=>'pdo_sqlite', 'memory'=>true]);
        $db->executeStatement('CREATE TABLE domain (id TEXT, hostname TEXT)');
        $db->executeStatement('CREATE TABLE finding (id TEXT, domain_id TEXT, reported_at TEXT, contacted_at TEXT)');
        $db->executeStatement("CREATE TABLE gmail_draft_attempt (attempt_id TEXT, finding_id TEXT, account TEXT, draft_id TEXT,
            recipient TEXT, updated_at TEXT, state TEXT NOT NULL DEFAULT 'verified', error_code TEXT)");
        $db->executeStatement('CREATE TABLE gmail_draft_follow_up (attempt_id TEXT, status TEXT, sent_at TEXT, sent_message_id TEXT)');
        return $db;
    }

    public function testSentReportBlocksMailboxRecipientDomainAndSiteDomain(): void
    {
        $db = $this->database();
        $db->insert('domain', ['id'=>'d1', 'hostname'=>'www.shop-example.test']);
        $db->insert('finding', ['id'=>'f1', 'domain_id'=>'d1']);
        $db->insert('gmail_draft_attempt', ['attempt_id'=>'a1', 'finding_id'=>'f1', 'account'=>'x', 'draft_id'=>'r1', 'recipient'=>'info@shop-example.test', 'updated_at'=>'2026-11-22']);
        $db->insert('gmail_draft_follow_up', ['attempt_id'=>'a1', 'status'=>'sent']);

        self::assertSame('mailbox', MailboxAlreadyContacted::conflict($db, 'INFO@shop-example.test', 'other.example')['match'] ?? null);
        self::assertSame('recipient_domain', MailboxAlreadyContacted::conflict($db, 'security@shop-example.test', 'other.example')['match'] ?? null);
        self::assertSame('site_domain', MailboxAlreadyContacted::conflict($db, 'webmaster@agency.example', 'karriere.shop-example.test')['match'] ?? null);
        self::assertNull(MailboxAlreadyContacted::conflict($db, 'info@unrelated.example', 'unrelated.example'));

        // Freemail: only the exact mailbox counts, not every other gmail.com address.
        $db->insert('domain', ['id'=>'d2', 'hostname'=>'bakery.example']);
        $db->insert('finding', ['id'=>'f2', 'domain_id'=>'d2']);
        $db->insert('gmail_draft_attempt', ['attempt_id'=>'a2', 'finding_id'=>'f2', 'account'=>'x', 'draft_id'=>'r2', 'recipient'=>'r2-bakery-fixture@gmail.com', 'updated_at'=>'2026-11-23']);
        $db->insert('gmail_draft_follow_up', ['attempt_id'=>'a2', 'status'=>'sent']);
        self::assertNull(MailboxAlreadyContacted::conflict($db, 'r2-florist-fixture@gmail.com', 'florist.example'));
        self::assertSame('mailbox', MailboxAlreadyContacted::conflict($db, 'r2-bakery-fixture@gmail.com', 'florist.example')['match'] ?? null);

        // An unsent draft does not count as contact.
        $db->update('gmail_draft_follow_up', ['status'=>'draft'], ['attempt_id'=>'a1']);
        self::assertNull(MailboxAlreadyContacted::conflict($db, 'info@shop-example.test', 'shop-example.test'));
    }

    #[TestWith(['reported_at'])]
    #[TestWith(['contacted_at'])]
    public function testFindingDatesOnlyAttributeRecipientsToUsableAttempts(string $dateColumn): void
    {
        $db = $this->database();
        $db->insert('domain', ['id'=>'d1', 'hostname'=>'www.reported.example.org']);
        $db->insert('finding', ['id'=>'f1', 'domain_id'=>'d1', $dateColumn=>'2026-11-29']);
        foreach ([
            'a1'=>['recipient'=>'office@internal.example', 'state'=>'deleted_internal'],
            'a2'=>['recipient'=>'office@removed.example', 'state'=>'verification_failed', 'error_code'=>'draft_removed'],
            'a3'=>['recipient'=>'office@tracked.example'],
            'a4'=>['recipient'=>'office@actual.example'],
        ] as $id => $attempt) {
            $db->insert('gmail_draft_attempt', $attempt + ['attempt_id'=>$id, 'finding_id'=>'f1', 'account'=>'x',
                'draft_id'=>'draft-'.$id, 'updated_at'=>'2026-11-29']);
        }
        $db->insert('gmail_draft_follow_up', ['attempt_id'=>'a3', 'status'=>'deleted']);
        foreach (['internal.example', 'removed.example', 'tracked.example'] as $mailHost) {
            self::assertNull(MailboxAlreadyContacted::conflict($db, 'office@'.$mailHost, 'unrelated.net'));
            self::assertNull(MailboxAlreadyContacted::conflict($db, 'security@'.$mailHost, 'unrelated.net'));
        }
        self::assertSame('mailbox', MailboxAlreadyContacted::conflict($db, 'office@actual.example', 'unrelated.net')['match']);
        self::assertSame('recipient_domain', MailboxAlreadyContacted::conflict($db, 'security@actual.example', 'unrelated.net')['match']);
        $db->delete('gmail_draft_attempt', ['attempt_id'=>'a4']);
        self::assertSame('site_domain', MailboxAlreadyContacted::conflict($db, 'office@new.example', 'support.example.org')['match']);

        $db->insert('gmail_draft_follow_up', ['attempt_id'=>'a2', 'status'=>'sent']);
        self::assertSame('mailbox', MailboxAlreadyContacted::conflict($db, 'office@removed.example', 'unrelated.net')['match']);
    }
}
