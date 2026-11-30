<?php

declare(strict_types=1);

namespace App\Tests;

use App\Entity\{Domain, Finding};
use App\Service\{FindingNavigation, WorkInbox};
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
        $this->inbox = new WorkInbox($this->db);
        $this->domain = (new Domain())->setHostname('inbox.example.test')->setScheme('https');
        $this->entityManager->persist($this->domain);
    }

    public function testGroupsOpenWorkbasketRemindersByBerlinDate(): void
    {
        $now = strtotime('2026-11-28 23:30:00 UTC'); // 00:30 in Berlin.
        $overdue = $this->reminder('2026-11-28');
        $today = $this->reminder('2026-11-29');
        $upcoming = $this->reminder('2026-11-30');
        $undated = $this->reminder('');
        $this->reminder('2026-11-28', completed: true);

        $view = $this->inbox->page('', '', 1, $now);
        self::assertSame(['overdue' => 1, 'today' => 1, 'upcoming' => 1, 'undated' => 1], $view['counts']);
        self::assertSame(WorkInbox::GROUPS, array_keys($view['rows']));
        self::assertSame([$overdue], array_column($view['rows']['overdue'], 'item_id'));
        self::assertSame([$today], array_column($view['rows']['today'], 'item_id'));
        self::assertSame([$upcoming], array_column($view['rows']['upcoming'], 'item_id'));
        self::assertSame([$undated], array_column($view['rows']['undated'], 'item_id'));
        $reminder = $view['rows']['overdue'][0];
        self::assertSame('Check the portal', $reminder['next_step']);
        self::assertSame('inbox.example.test', $reminder['hostname']);
        self::assertSame('Follow up on the status', $reminder['title']);

        $filtered = $this->inbox->page('upcoming', 'workbasket', 1, $now);
        self::assertSame($view['counts'], $filtered['counts']);
        self::assertSame(['upcoming'], array_keys($filtered['rows']));
        self::assertSame(['workbasket'], array_column($filtered['rows']['upcoming'], 'source'));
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

    public function testEmptyOrUnavailableWorkbasketReturnsAnEmptyInbox(): void
    {
        $empty = ['counts' => array_fill_keys(WorkInbox::GROUPS, 0), 'rows' => [], 'page' => 1, 'pages' => 1];
        self::assertSame($empty, $this->inbox->page('', '', 1));
        $request = Request::create('/inbox', cookies: ['lbb_locale' => 'de']);
        $request->setSession(new Session(new MockArraySessionStorage()));
        $response = self::$kernel->handle($request);
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('<h2>Keine offenen manuellen Wiedervorlagen</h2>', $response->getContent());

        $this->reminder('');
        $this->db->executeStatement('DROP TABLE disclosure_reminder');
        self::assertSame($empty, $this->inbox->page('', '', 1));
    }

    public function testEachRenderedRowLinksItsDomainAndActionToTheSameCase(): void
    {
        $workbasket = $this->reminder('');
        $session = new Session(new MockArraySessionStorage());
        $request = Request::create('/inbox?group=undated', cookies: ['lbb_locale' => 'de']);
        $request->setSession($session);
        $response = self::$kernel->handle($request);
        self::assertSame(200, $response->getStatusCode());

        $html = new \DOMDocument();
        $html->loadHTML('<?xml encoding="UTF-8">'.$response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($html);
        self::assertStringStartsWith('Wiedervorlagen · ', $xpath->evaluate('string(//title)'));
        self::assertSame('Wiedervorlagen', $xpath->evaluate('string(//main//h1)'));
        self::assertSame(1, $xpath->query('//*[@data-inbox-row and count(.//a)=2]')->length);
        self::assertSame(1, $xpath->query('//nav[@class="studio-workspace-nav"]/a[@href="/inbox" and @aria-current="true"]')->length);
        self::assertSame('Wiedervorlagen', $xpath->evaluate('normalize-space(//nav[@class="studio-workspace-nav"]/a[@href="/inbox"])'));
        $href = $xpath->evaluate('string(//*[@data-inbox-row]//a[contains(@class, "work-inbox-open")]/@href)');
        self::assertSame('/findings/'.$workbasket.'?tab=disclosure&return_to=%2Finbox%3Fgroup%3Dundated#wiedervorlage', $href);
        self::assertSame($href, $xpath->evaluate('string(//*[@data-inbox-row]//div[@class="work-inbox-case"]/a/@href)'));

        $detail = Request::create(strtok($href, '#'), cookies: ['lbb_locale' => 'de']);
        $detail->setSession($session);
        $response = self::$kernel->handle($detail);
        self::assertSame(200, $response->getStatusCode());
        $html->loadHTML('<?xml encoding="UTF-8">'.$response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($html);
        self::assertSame('/inbox?group=undated', $xpath->evaluate('string(//a[@class="studio-detail-back"]/@href)'));
        self::assertSame('← Zu den Wiedervorlagen', $xpath->evaluate('normalize-space(//a[@class="studio-detail-back"])'));
        self::assertSame(1, $xpath->query('//*[@id="wiedervorlage"]')->length);

        $navigation = self::getContainer()->get(FindingNavigation::class);
        self::assertSame('/inbox', $navigation->listReturnPath('/inbox'));
        self::assertSame('/inbox?group=today&source=workbasket&page=2', $navigation->listReturnPath('/inbox?group=today&source=workbasket&page=2&next=%2Fother'));
        self::assertSame('/inbox', $navigation->listReturnPath('/inbox?group[]=today&source=nope&page[]=2'));
        self::assertSame('/inbox', $navigation->listReturnPath('/inbox?source=other'));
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
}
