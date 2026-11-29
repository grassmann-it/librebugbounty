<?php

namespace App\Tests;

use App\Entity\HttpObservation;
use App\Service\CribrumRuleReviewService;
use App\Service\FindingService;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

final class CribrumRuleReviewWebTest extends DatabaseTestCase
{
    private Session $session;

    protected function setUp(): void
    {
        parent::setUp();
        $this->session = new Session(new MockArraySessionStorage());
    }

    public function testQueueIsReadOnlyAndCompletionRequiresCsrfAndCurrentRevision(): void
    {
        $finding = self::getContainer()->get(FindingService::class)->createFinding('https://rule-review.example.test/?q=fixture');
        $observation = new HttpObservation($finding, $finding->getPocRevision(), 500, $finding->getPocUrl(), 'text/html', 0, false, 0, false);
        $this->entityManager->persist($observation);
        $this->entityManager->flush();
        $rules = self::getContainer()->get(CribrumRuleReviewService::class);
        $rules->raise($finding->getId(), 'component:sql_error_observation', 'fixture/sql-diagnostic', $observation->getId(), 'fixture-engine-1', 'fixture-pack-1');
        $row = $rules->list()['rows'][0];
        $db = $this->entityManager->getConnection();
        $before = $db->fetchAllAssociative('SELECT * FROM finding');
        $response = $this->request('/settings/cribrum/rule-review');
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('fixture/sql-diagnostic', $response->getContent());
        self::assertStringContainsString('SQL-Fehler', $response->getContent());
        self::assertSame(1, $rules->list()['total']);
        self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM cribrum_rule_review_event'));
        $document = new \DOMDocument();
        @$document->loadHTML($response->getContent());
        $token = (new \DOMXPath($document))->evaluate('string(//input[@name="_token"]/@value)');
        self::assertNotEmpty($token);
        $path = '/settings/cribrum/rule-review/'.$row['id'];
        self::assertSame(403, $this->request($path, 'POST', ['_token' => 'invalid', 'revision' => '1', 'note' => ''])->getStatusCode());
        $stale = $this->request($path, 'POST', ['_token' => $token, 'revision' => '2', 'note' => 'Ungespeicherte Notiz', 'page' => '1']);
        self::assertSame(409, $stale->getStatusCode());
        // A failed completion keeps the typed note, the list position and the personal shell settings.
        self::assertStringContainsString('>Ungespeicherte Notiz</textarea>', $stale->getContent());
        self::assertStringContainsString('name="page" value="1"', $stale->getContent());
        self::assertStringContainsString('id="studio-shortcuts-config"', $stale->getContent());
        self::assertStringNotContainsString('rule-review/'.$row['id'].'?', $stale->getContent());
        self::assertSame('pending', $rules->get($row['id'])['status']);
        $done = $this->request($path, 'POST', ['_token' => $token, 'revision' => '1', 'note' => '<script>private-note</script>', 'page' => '2']);
        self::assertSame(303, $done->getStatusCode());
        self::assertSame('/settings/cribrum/rule-review?status=pending&page=2&resolved=1#rule-review-list', $done->headers->get('Location'));
        $pending = $this->request('/settings/cribrum/rule-review?status=pending&page=2&resolved=1');
        self::assertSame(200, $pending->getStatusCode());
        self::assertStringContainsString('Regelhinweis als geprüft gespeichert.', $pending->getContent());
        self::assertSame('reviewed', $rules->get($row['id'])['status']);
        self::assertSame(2, (int) $db->fetchOne('SELECT COUNT(*) FROM cribrum_rule_review_event'));
        // Another tab resolved the hint: the 409 page has no open row, yet still returns the typed note.
        $replay = $this->request($path, 'POST', ['_token' => $token, 'revision' => '1', 'note' => "Zweiter Tab\n<b>Entwurf</b>", 'page' => '1']);
        self::assertSame(409, $replay->getStatusCode());
        self::assertStringNotContainsString('name="revision"', $replay->getContent());
        self::assertStringContainsString('data-rule-review-draft="'.$row['id'].'"', $replay->getContent());
        self::assertStringContainsString(">Zweiter Tab\n&lt;b&gt;Entwurf&lt;/b&gt;</textarea>", $replay->getContent());
        $reviewed = $this->request('/settings/cribrum/rule-review?status=reviewed')->getContent();
        self::assertStringContainsString('&lt;script&gt;private-note&lt;/script&gt;', $reviewed);
        self::assertStringNotContainsString('<script>private-note</script>', $reviewed);
        self::assertSame($before, $db->fetchAllAssociative('SELECT * FROM finding'));
        self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM finding_claim'));
    }

    public function testNoteZeroIsStoredAsTextAndBlankNoteAsNull(): void
    {
        $finding = self::getContainer()->get(FindingService::class)->createFinding('https://rule-review-zero.example.test/?q=fixture');
        $observation = new HttpObservation($finding, $finding->getPocRevision(), 500, $finding->getPocUrl(), 'text/html', 0, false, 0, false);
        $this->entityManager->persist($observation);
        $this->entityManager->flush();
        $rules = self::getContainer()->get(CribrumRuleReviewService::class);
        $rules->raise($finding->getId(), 'component:sql_error_observation', 'fixture/zero', $observation->getId(), 'fixture-engine-1', 'fixture-pack-1');
        $rules->raise($finding->getId(), 'component:sql_error_observation', 'fixture/blank', $observation->getId(), 'fixture-engine-1', 'fixture-pack-1');
        $document = new \DOMDocument();
        @$document->loadHTML($this->request('/settings/cribrum/rule-review')->getContent());
        $xpath = new \DOMXPath($document);
        $ids = [];
        foreach ($rules->list()['rows'] as $row) {
            $ids[$row['rule_id']] = $row['id'];
        }
        foreach (['fixture/zero' => '0', 'fixture/blank' => "  \n "] as $rule => $note) {
            $id = $ids[$rule];
            $token = $xpath->evaluate('string(//form[@action="/settings/cribrum/rule-review/'.$id.'"]/input[@name="_token"]/@value)');
            self::assertSame(303, $this->request('/settings/cribrum/rule-review/'.$id, 'POST', ['_token' => $token, 'revision' => '1', 'note' => $note])->getStatusCode());
        }
        $db = $this->entityManager->getConnection();
        self::assertSame('0', $rules->get($ids['fixture/zero'])['note']);
        self::assertNull($rules->get($ids['fixture/blank'])['note']);
        self::assertSame('0', $db->fetchOne("SELECT note FROM cribrum_rule_review_event WHERE hint_id = ? AND action = 'reviewed'", [$ids['fixture/zero']]));
        self::assertStringContainsString('<p class="rule-review-note">0</p>', $this->request('/settings/cribrum/rule-review?status=reviewed')->getContent());
    }

    public function testMalformedQueueFiltersAreRejected(): void
    {
        foreach (['status[]=pending', 'status=arbitrary', 'page=0', 'page[]=1', 'page=1e3'] as $query) {
            self::assertSame(400, $this->request('/settings/cribrum/rule-review?'.$query)->getStatusCode(), $query);
        }
    }

    private function request(string $path, string $method = 'GET', array $parameters = []): Response
    {
        $request = Request::create($path, $method, $parameters);
        $request->setSession($this->session);
        $response = self::$kernel->handle($request);
        self::$kernel->terminate($request, $response);
        return $response;
    }
}
