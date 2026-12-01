<?php

declare(strict_types=1);

namespace App\Tests;

use App\Entity\Finding;
use App\Entity\HttpObservation;
use App\Entity\RetestRun;
use App\Service\CribrumClaimService;
use App\Service\CribrumObservationStore;
use App\Service\CribrumReviewSelectionService;
use App\Service\CribrumRuleReviewService;
use App\Service\EmailPreparationService;
use App\Service\FindingService;
use App\Service\ModelRouteOverview;
use App\Service\ReportProjectionService;
use App\Service\WorkerProofResolver;
use Doctrine\DBAL\Schema\Schema;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

final class ManualSqlClaimTest extends DatabaseTestCase
{
    private const EXCERPT = 'SQL syntax error';
    private Session $session;

    protected function setUp(): void
    {
        parent::setUp();
        $this->session = new Session(new MockArraySessionStorage());
        $db = $this->entityManager->getConnection();
        $db->executeStatement('ALTER TABLE finding_claim DROP COLUMN evidence_span');
        $db->executeStatement('ALTER TABLE finding_claim_revision DROP COLUMN evidence_span');
        foreach (['20261022000000', '20261127010100'] as $version) {
            require_once dirname(__DIR__).'/migrations/Version'.$version.'.php';
            $class = 'DoctrineMigrations\\Version'.$version;
            $migration = new $class($db, new NullLogger());
            $migration->up(new Schema());
            foreach ($migration->getSql() as $sql) $db->executeStatement($sql->getStatement(), $sql->getParameters(), $sql->getTypes());
        }
    }

    public function testAddAndRemoveRequireCsrfCurrentRevisionAndOwnedEvidence(): void
    {
        $finding = $this->finding('recorded');
        $observation = $this->observation($finding);
        $foreign = $this->observation($this->finding('other'));
        $path = '/findings/'.$finding->getId().'/manual-sql';
        $inventory = $this->xpath($this->request('/findings')->getContent());
        self::assertSame(1, $inventory->query('//button[@data-inventory-action="manual-sql"]')->length);
        $options = json_decode($this->request($path)->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame([true, false, $observation->getId(), 0], [$options['canAdd'], $options['active'], $options['observationId'], $options['revision']]);

        $case = $this->xpath($this->request('/findings/'.$finding->getId().'?tab=review')->getContent());
        self::assertSame(1, $case->query('//*[@data-case-panel="review"]//form[@id="manual-sql-form"]')->length);
        $add = ['_token' => $options['token'], 'action' => 'add', 'revision' => '0',
            'observation_id' => $observation->getId(), 'excerpt' => self::EXCERPT, 'surface' => 'inventory', 'return_to' => '/findings'];
        self::assertSame(403, $this->request($path, ['_token' => 'bad'] + $add)->getStatusCode());
        self::assertSame(409, $this->request($path, ['observation_id' => $foreign->getId()] + $add)->getStatusCode());
        self::assertSame(400, $this->request($path, ['excerpt' => 'text from elsewhere'] + $add)->getStatusCode());
        $db = $this->entityManager->getConnection();
        self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM finding_claim'));

        $added = $this->request($path, $add);
        self::assertSame(303, $added->getStatusCode());
        self::assertSame('/findings', $added->headers->get('Location'));
        self::assertSame(409, $this->request($path, $add)->getStatusCode());
        $stored = $db->fetchAssociative('SELECT * FROM finding_claim WHERE finding_id=?', [$finding->getId()]);
        self::assertSame(['sqli_suspected', 'manual', 'suspected', 1, $observation->getId()],
            [$stored['claim'], $stored['source'], $stored['state'], $stored['revision'], $stored['observation_id']]);
        $span = ['representation'=>'dom', 'startByte'=>strlen('Fehler ä: '), 'endByte'=>strlen('Fehler ä: '.self::EXCERPT)];
        self::assertSame($span, json_decode($stored['evidence_span'], true, flags: JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString(self::EXCERPT, $stored['evidence_span']);
        $snapshot = self::getContainer()->get(ReportProjectionService::class)->current($finding);
        self::assertSame($span, $snapshot['components'][0]['evidenceRefs'][0]['span']);
        self::assertNull($finding->getManualAssessment());
        $statistics = $this->xpath($this->request('/statistics')->getContent());
        $count = $statistics->query('//*[@data-claim="sqli_suspected" and @data-claim-source="manual" and @data-state="suspected"]')->item(0);
        self::assertInstanceOf(\DOMElement::class, $count);
        self::assertSame('1', $count->getAttribute('data-count'));
        $filtered = $this->xpath($this->request($count->getAttribute('href'))->getContent());
        self::assertSame(1, $filtered->query('//*[@data-inventory-row]')->length);
        self::assertSame(1, $filtered->query('//*[@data-status-stage="Manueller Befund"]')->length);
        self::assertStringContainsString('Offen', $filtered->evaluate('string(//*[@data-status-stage="Maschine"]/dd)'));

        $db->executeStatement('UPDATE http_observation SET artifact_sha256=NULL WHERE id=?', [$observation->getId()]);
        self::assertFalse(self::getContainer()->get(ReportProjectionService::class)->isCurrent($finding));
        $remove = ['action' => 'remove', 'revision' => '1', '_token' => $options['token']];
        self::assertSame(403, $this->request($path, ['_token' => 'bad'] + $remove)->getStatusCode());
        self::assertSame(409, $this->request($path, ['revision' => '0'] + $remove)->getStatusCode());
        self::assertSame(303, $this->request($path, $remove)->getStatusCode());
        self::assertSame(409, $this->request($path, $remove)->getStatusCode());
        self::assertSame(['suspected', 'rejected'], $db->fetchFirstColumn('SELECT state FROM finding_claim_revision ORDER BY revision'));
        self::assertSame([$stored['evidence_span'], $stored['evidence_span']], $db->fetchFirstColumn('SELECT evidence_span FROM finding_claim_revision ORDER BY revision'));
        self::assertSame([], self::getContainer()->get(ReportProjectionService::class)->current($finding)['components']);
    }

    public function testReviewPromotionKeepsXssProofAndQueuesSqlRuleFeedback(): void
    {
        $finding = $this->finding('mixed');
        $observation = $this->observation($finding);
        $container = self::getContainer();
        $container->get(CribrumClaimService::class)->attachClassification($observation, [
            'classifierVersion' => 'cribrum-1.0.0', 'packs' => ['builtin' => 'fixture-pack'],
            'suggestions' => [[
                'claim' => 'error_disclosure', 'state' => 'observed', 'score' => 60,
                'ruleIds' => ['builtin/generic-error'], 'reasons' => ['General error response'],
            ]],
        ]);
        $this->entityManager->persist((new RetestRun())->setFinding($finding)->setMode('browser')->setResult('inconclusive')
            ->setFinishedAt(new \DateTimeImmutable())->setRawResult(['proofContext' => WorkerProofResolver::captureContext($finding),
                'dialogEvents' => [['message' => 'FIXTURE']]]));
        $this->entityManager->flush();
        $reports = $container->get(ReportProjectionService::class);
        self::assertSame('xss', $reports->refresh($finding)['lane']);

        $review = $this->xpath($this->request('/review?images=all')->getContent());
        self::assertSame(1, $review->query('//*[@data-review-claims]//summary[@data-shortcut-action="review.manual_sql"]')->length);
        $bindings = json_decode($review->evaluate('string(//*[@id="studio-shortcuts-config"])'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('S', $bindings['review.manual_sql']);
        self::assertSame(1, $review->query('//*[@data-review-claim="error_disclosure"]/following-sibling::button[@value="promote"]')->length);
        $fields = [];
        foreach ($review->query('//form[@id="manual-sql-form"]/input') as $field) {
            $fields[$field->getAttribute('name')] = $field->getAttribute('value');
        }
        $path = '/findings/'.$finding->getId().'/manual-sql';
        $result = $this->request($path, ['action' => 'promote'] + $fields);
        self::assertSame(303, $result->getStatusCode());
        self::assertStringStartsWith('/review?', $result->headers->get('Location'));
        $review = $this->xpath($this->request($result->headers->get('Location'))->getContent());
        self::assertSame(1, $review->query('//*[@data-review-claim="sqli_suspected"]/input[@checked]')->length);
        self::assertSame(1, $review->query('//*[@data-status-stage="Manueller Befund"]')->length);
        self::assertStringContainsString('Bestätigt', $review->evaluate('string(//*[@data-status-stage="Maschine"]/dd)'));

        $snapshot = $reports->current($finding);
        self::assertSame('xss_with_sqli_suspected', $snapshot['lane']);
        self::assertSame('writer_sql', ModelRouteOverview::writerTask(array_column($snapshot['components'], 'code')));
        $mail = $container->get(EmailPreparationService::class)->roundBasis($finding, 'de');
        self::assertSame(['suspected', 'confirmed'], array_column($mail['selected_findings'], 'certainty'));
        self::assertStringContainsString('Verdacht auf SQL-Injection', $mail['technical']);
        self::assertStringContainsString('Der folgende Proof of Concept führt im Kontext von', $mail['technical']);
        self::assertStringNotContainsString('Die Schwachstelle ist bestätigt.', $mail['technical']);
        self::assertStringNotContainsString(self::EXCERPT, $mail['technical']);
        self::assertNull($finding->getManualAssessment());

        $rule = $container->get(CribrumRuleReviewService::class)->list()['rows'][0];
        self::assertSame(['sqli_suspected', CribrumReviewSelectionService::MISSED_SQL_RULE, $observation->getId(), 'fixture-pack'],
            [$rule['claim'], $rule['rule_id'], $rule['observation_id'], $rule['pack_version']]);
        self::assertSame(409, $this->request($path, ['action' => 'promote'] + $fields)->getStatusCode());
        self::assertSame(1, $container->get(CribrumRuleReviewService::class)->list()['total']);
        self::assertStringContainsString('SQL-Fehler möglicherweise übersehen', $this->request('/settings/cribrum/rule-review')->getContent());
    }

    private function finding(string $name): Finding
    {
        return self::getContainer()->get(FindingService::class)->createFinding('https://'.$name.'.example.test/', type: 'unclassified', expectedEvidence: 'FIXTURE');
    }

    private function observation(Finding $finding): HttpObservation
    {
        $dom = 'Fehler ä: '.self::EXCERPT;
        $raw = '<p>'.$dom.'</p>';
        return self::getContainer()->get(CribrumObservationStore::class)->store($finding, [
            'schema' => 1, 'contentType' => 'text/html', 'httpStatus' => 500, 'finalUrl' => $finding->getPocUrl(),
            'redirectChain' => [], 'headers' => [], 'rawHtml' => $raw, 'rawHtmlBytes' => strlen($raw), 'rawHtmlTruncated' => false,
            'domText' => $dom, 'domTextBytes' => strlen($dom), 'domTextTruncated' => false,
        ], requestContextSha256: WorkerProofResolver::requestContextSha256($finding));
    }

    private function request(string $path, ?array $form = null): Response
    {
        $request = Request::create($path, $form === null ? 'GET' : 'POST', $form ?? []);
        $request->setSession($this->session);
        $response = self::$kernel->handle($request);
        self::$kernel->terminate($request, $response);
        return $response;
    }

    private function xpath(string $html): \DOMXPath
    {
        $document = new \DOMDocument();
        @$document->loadHTML('<?xml encoding="UTF-8">'.$html);
        return new \DOMXPath($document);
    }
}
