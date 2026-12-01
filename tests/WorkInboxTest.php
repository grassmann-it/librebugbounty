<?php

declare(strict_types=1);

namespace App\Tests;

use App\Entity\{Domain, Finding};
use App\Service\{FindingNavigation, GmailFollowUpService, WorkInbox};
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Uid\Uuid;

final class WorkInboxTest extends DatabaseTestCase
{
    private Connection $db;
    private WorkInbox $inbox;
    private Domain $domain;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db = $this->entityManager->getConnection();
        $this->db->executeStatement('CREATE TABLE gmail_draft_attempt (attempt_id TEXT PRIMARY KEY)');
        $this->inbox = new WorkInbox($this->db);
        $this->domain = (new Domain())->setHostname('inbox.example.test')->setScheme('https');
        $this->entityManager->persist($this->domain);
    }

    public function testGroupsOpenRemindersAndKeepsGmailQueueEligibility(): void
    {
        $now = strtotime('2026-11-28 23:30:00 UTC'); // 00:30 in Berlin.
        $overdue = $this->reminder('2026-11-28');
        $today = $this->reminder('2026-11-29');
        $upcoming = $this->reminder('2026-11-30');
        $undated = $this->reminder('');
        $this->reminder('2026-11-28', completed: true);

        $deleted = $this->gmail('deleted', $now - 3600);
        $sent = $this->gmail('sent', $now, ['reply_checked_at' => $now]);
        $future = $this->gmail('sent', $now + 3600);
        $noDate = $this->gmail('deleted', null);
        $this->gmail('sent', $now - 60, ['reply_checked_at' => $now - 120]);
        $this->gmail('sent', $now - 60);
        $this->gmail('sent', $now + 60, ['answered_at' => $now]);
        $this->gmail('sent', $now - 60, ['reply_checked_at' => $now, 'answered_at' => $now]);
        $this->gmail('draft', $now - 60);
        $this->gmail('deleted', $now - 60, ['resolved_at' => $now]);
        $this->gmail('sent', null);
        foreach ([$now - 60, $now + 60] as $due) {
            $finding = $this->finding();
            $this->gmail('sent', $due, ['reply_checked_at' => $now], $finding);
            $this->db->insert('disclosure_activity', [
                'id' => (string) Uuid::v7(), 'finding_id' => $finding,
                'activity' => 'response', 'occurred_on' => '2026-11-28',
                'channel' => 'email', 'recipient' => 'security@example.test', 'recorded_at' => '2026-11-28 12:00:00',
            ]);
        }

        $view = $this->inbox->page('', '', 1, $now);
        self::assertSame(['overdue' => 2, 'today' => 2, 'upcoming' => 2, 'undated' => 2], $view['counts']);
        self::assertSame($view['counts'], $this->inbox->counts($now));
        self::assertSame(WorkInbox::GROUPS, array_keys($view['rows']));
        self::assertEqualsCanonicalizing([$overdue, $deleted], array_column($view['rows']['overdue'], 'item_id'));
        self::assertEqualsCanonicalizing([$today, $sent], array_column($view['rows']['today'], 'item_id'));
        self::assertEqualsCanonicalizing([$upcoming, $future], array_column($view['rows']['upcoming'], 'item_id'));
        self::assertEqualsCanonicalizing([$undated, $noDate], array_column($view['rows']['undated'], 'item_id'));
        $reminder = $view['rows']['overdue'][0];
        self::assertSame('Check the portal', $reminder['next_step']);
        self::assertSame('inbox.example.test', $reminder['hostname']);
        self::assertSame('Follow up on the status', $reminder['title']);

        $gmail = $this->inbox->page('upcoming', 'gmail', 1, $now);
        self::assertSame(['overdue' => 1, 'today' => 1, 'upcoming' => 1, 'undated' => 1], $gmail['counts']);
        self::assertSame(['upcoming'], array_keys($gmail['rows']));
        self::assertSame([$future], array_column($gmail['rows']['upcoming'], 'item_id'));
        $queue = self::getContainer()->get(GmailFollowUpService::class)->queue(1, $now);
        self::assertEqualsCanonicalizing([$deleted, $sent, $noDate], array_column($queue['rows'], 'attempt_id'));
    }

    public function testPaginatesAtFiftyAndKeepsGroupTotals(): void
    {
        for ($i = 0; $i < 51; ++$i) {
            $this->reminder('2026-11-29');
        }
        $this->reminder('2026-11-30');
        $now = strtotime('2026-11-29 12:00:00 UTC');
        $first = $this->inbox->page('today', 'workbasket', 1, $now);
        $last = $this->inbox->page('today', 'workbasket', PHP_INT_MAX, $now);
        self::assertSame(['overdue' => 0, 'today' => 51, 'upcoming' => 1, 'undated' => 0], $first['counts']);
        self::assertSame($first['counts'], $last['counts']);
        self::assertSame(2, $first['pages']);
        self::assertSame(2, $last['page']);
        self::assertCount(50, $first['rows']['today']);
        self::assertCount(1, $last['rows']['today']);
        self::assertNotContains($last['rows']['today'][0]['item_id'], array_column($first['rows']['today'], 'item_id'));
    }

    public function testEmptyAndMissingSourceTablesAreHandledIndependently(): void
    {
        $empty = ['counts' => array_fill_keys(WorkInbox::GROUPS, 0), 'rows' => [], 'page' => 1, 'pages' => 1];
        self::assertSame($empty, $this->inbox->page('', '', 1));

        $this->reminder('');
        $this->gmail('deleted', null);
        $this->db->executeStatement('DROP TABLE disclosure_reminder');
        self::assertSame(['gmail'], array_column($this->inbox->page('', '', 1)['rows']['undated'], 'source'));
        $this->db->executeStatement('DROP TABLE gmail_draft_attempt');
        self::assertSame($empty, $this->inbox->page('', '', 1));
        $this->db->executeStatement('DROP TABLE gmail_draft_follow_up');
        $this->db->executeStatement('DROP TABLE disclosure_activity');
        self::assertSame($empty, $this->inbox->page('', '', 1));
    }

    public function testEachRenderedRowLinksItsDomainAndActionToTheSameCase(): void
    {
        $workbasket = $this->reminder('');
        $gmail = $this->finding();
        $this->gmail('deleted', null, finding: $gmail);
        $request = Request::create('/inbox?group=undated');
        $request->setSession(new Session(new MockArraySessionStorage()));
        $response = self::$kernel->handle($request);
        self::assertSame(200, $response->getStatusCode());

        $html = new \DOMDocument();
        $html->loadHTML('<?xml encoding="UTF-8">'.$response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($html);
        self::assertSame(2, $xpath->query('//*[@data-inbox-row and count(.//a)=2]')->length);
        $hrefs = array_map(static fn (\DOMAttr $href): string => $href->value,
            iterator_to_array($xpath->query('//*[@data-inbox-row]//a[contains(@class, "work-inbox-open")]/@href')));
        $domainHrefs = array_map(static fn (\DOMAttr $href): string => $href->value,
            iterator_to_array($xpath->query('//*[@data-inbox-row]//div[@class="work-inbox-case"]/a/@href')));
        self::assertSame($hrefs, $domainHrefs);
        self::assertEqualsCanonicalizing([
            '/findings/'.$workbasket.'?tab=disclosure&return_to=%2Finbox%3Fgroup%3Dundated#wiedervorlage',
            '/findings/'.$gmail.'?tab=disclosure&return_to=%2Finbox%3Fgroup%3Dundated#gmail-tracking',
        ], $hrefs);

        $navigation = self::getContainer()->get(FindingNavigation::class);
        self::assertSame('/inbox', $navigation->listReturnPath('/inbox'));
        self::assertSame('/inbox?group=today&source=gmail&page=2', $navigation->listReturnPath('/inbox?group=today&source=gmail&page=2&next=%2Fother'));
        self::assertSame('/inbox', $navigation->listReturnPath('/inbox?group[]=today&source=nope&page[]=2'));
        self::assertNull($navigation->listReturnPath('//example.test/inbox'));
    }

    public function testWorkbasketDomainIsTheOnlyLinkToItsCase(): void
    {
        $id = $this->reminder('');
        $request = Request::create('/findings?view=workbasket&reminder=open');
        $request->setSession(new Session(new MockArraySessionStorage()));
        $response = self::$kernel->handle($request);
        self::assertSame(200, $response->getStatusCode());

        $html = new \DOMDocument();
        $html->loadHTML($response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($html);
        $links = $xpath->query('//*[@data-finding-id="'.$id.'"]//a[starts-with(@href, "/findings/'.$id.'?")]');
        self::assertSame(1, $links->length);
        self::assertSame('inbox.example.test', $links->item(0)->textContent);
    }

    private function finding(): string
    {
        $id = (string) Uuid::v7();
        $finding = (new Finding())->setDomain($this->domain)->setTitle('Follow up on the status')
            ->setType('fixture')->setUrl('https://inbox.example.test/'.$id)->setMethod('GET')->setStatus('new');
        $this->entityManager->persist($finding);
        $this->entityManager->flush();

        return $finding->getId();
    }

    private function reminder(string $due, bool $completed = false): string
    {
        $finding = $this->finding();
        $this->db->insert('disclosure_reminder', [
            'finding_id' => $finding, 'due_on' => $due, 'next_step' => 'Check the portal',
            'revision' => (string) Uuid::v7(), 'changed_at' => '2026-11-28 12:00:00',
            'completed_at' => $completed ? '2026-11-28 12:00:00' : null,
        ]);

        return $finding;
    }

    private function gmail(string $status, ?int $due, array $state = [], ?string $finding = null): string
    {
        $attempt = (string) Uuid::v7();
        $this->db->insert('gmail_draft_follow_up', $state + [
            'attempt_id' => $attempt, 'finding_id' => $finding ?? $this->finding(),
            'due_at' => $due, 'status' => $status, 'sent_on' => '2026-11-27',
        ]);

        return $attempt;
    }
}
