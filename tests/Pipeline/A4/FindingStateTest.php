<?php

declare(strict_types=1);

namespace App\Tests\Pipeline\A4;

use App\Dto\FindingReadFilter;
use App\Dto\RetestResultData;
use App\Pipeline\FindingState\ClaimStateProjection;
use App\Pipeline\FindingState\RetestReviewState;
use App\Repository\FindingReadRepository;
use App\Service\CribrumClaimService;
use App\Service\FindingProblemCauseNormalizer;
use App\Service\FindingService;
use App\Service\FindingStatusProjection;
use App\Service\RetestService;
use App\Service\ReviewQueueService;
use App\Service\SettingsService;
use App\Service\StatisticsService;
use App\Tests\DatabaseTestCase;
use App\Value\FindingStatus;
use App\Value\ManualAssessment;
use App\Value\RetestResult;
use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

final class FindingStateTest extends DatabaseTestCase
{
    public function testCurrentMachineEvidenceIsCountedOnceAcrossReadSurfaces(): void
    {
        $findings = self::getContainer()->get(FindingService::class);
        $finding = $findings->createFinding('https://a4.example.test/current');
        $stale = $findings->createFinding('https://a4.example.test/stale');
        $claims = self::getContainer()->get(CribrumClaimService::class);
        foreach ([$finding, $stale] as $case) {
            $claims->apply($case, 'xss', 'observed', false, 'classifier');
        }
        $claims->apply($finding, 'error_disclosure', 'observed', false, 'classifier');

        $connection = $this->entityManager->getConnection();
        require_once dirname(__DIR__, 3).'/migrations/Version20261022000000.php';
        $migration = new \DoctrineMigrations\Version20261022000000($connection, new NullLogger());
        $migration->up(new Schema());
        foreach ($migration->getSql() as $query) {
            $connection->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
        }
        $source = $connection->fetchAssociative('SELECT * FROM report_source_contract WHERE id = 1');
        foreach ([$finding, $stale] as $case) {
            $id = $case->getId();
            $connection->insert('finding_report_context', ['finding_id' => $id, 'basis_revision' => $case === $finding ? 1 : 2]);
            $snapshot = [
                'findingId' => $id, 'decisionRevision' => 1, 'basisRevision' => 1,
                'schemaVersion' => (int) $source['schema_version'], 'policyVersion' => $source['policy_version'],
                'sourceInstanceId' => $source['source_instance_id'], 'lane' => 'fixture',
                'tags' => ['xss_confirmed', 'execution_observed'],
                'caseSummary' => ['hints' => ['xss_execution_confirmed', 'claim:error_disclosure']],
                'components' => [['code' => 'xss_confirmed', 'certainty' => 'confirmed', 'evidenceRefs' => [['kind' => 'retest_run', 'id' => 'fixture-proof']]]],
            ];
            $json = json_encode($snapshot, JSON_THROW_ON_ERROR);
            $connection->insert('finding_report_revision', [
                'finding_id' => $id, 'revision' => 1, 'basis_revision' => 1,
                'schema_version' => $source['schema_version'], 'policy_version' => $source['policy_version'],
                'source_instance_id' => $source['source_instance_id'], 'lane' => 'fixture', 'gate' => 'hold',
                'snapshot_json' => $json, 'snapshot_sha256' => hash('sha256', $json), 'created_at' => '2026-11-25T10:00:00Z',
                'case_kind' => 'unknown', 'purity' => 'unknown', 'tags_json' => '[]', 'case_summary_json' => '{}', 'coverage_json' => '{}',
            ]);
        }

        foreach (['/findings', '/findings/'.$finding->getId(), '/export'] as $path) {
            $body = $this->request($path)->getContent();
            self::assertSame(1, preg_match_all('/data-cribrum-code="xss"[^>]*>\s*<a[^>]+data-certainty="confirmed"/', $body), $path);
            self::assertStringContainsString('Fehlermeldung offengelegt · beobachtet', $body, $path);
        }
        $observed = $findings->createFinding('https://a4.example.test/observed');
        $resolved = $findings->createFinding('https://a4.example.test/resolved');
        $otherTld = $findings->createFinding('https://a4.example.invalid/observed');
        $archived = $findings->createFinding('https://a4.example.test/archived');
        $archived->setManualAssessment('discarded', null, new \DateTimeImmutable('2026-11-25'));
        $this->entityManager->flush();
        $claims->apply($observed, 'xss', 'observed', false, 'migration');
        foreach ([$otherTld, $archived] as $case) {
            $claims->apply($case, 'xss', 'observed', false, 'manual');
        }
        $claims->apply($resolved, 'xss', 'resolved', false, 'manual');

        $stats = self::getContainer()->get(StatisticsService::class)->get(['tld' => '.test']);
        $xss = array_values(array_filter($stats['claims'], static fn (array $row): bool => $row['claim'] === 'xss'));
        self::assertSame(['observed' => 1, 'confirmed' => 1, 'resolved' => 1], array_column($xss, 'count', 'state'));
        self::assertSame(['observed' => 1], array_column(array_filter($stats['claims'], static fn (array $row): bool => $row['claim'] === 'error_disclosure'), 'count', 'state'));

        $read = self::getContainer()->get(FindingReadRepository::class);
        $status = new FindingStatusProjection(new FindingProblemCauseNormalizer(), new ClaimStateProjection($connection));
        $machineLabels = ['confirmed' => 'Bestätigt', 'observed' => 'Beobachtet', 'resolved' => 'Offen'];
        foreach ($xss as $row) {
            $filter = new FindingReadFilter(tld: '.test', claim: 'xss', claimState: $row['state'], claimProjection: true);
            $cases = $read->findPage($filter);
            self::assertCount($row['count'], $cases);
            foreach ($cases as $case) {
                self::assertSame($machineLabels[$row['state']], $status->project($case)['Maschine']['label']);
            }
        }
        $activeCases = array_column($read->findPage(new FindingReadFilter(tld: '.test')), null, 'id');
        self::assertSame('Offen', $status->project($activeCases[$stale->getId()])['Maschine']['label']);

        $document = new \DOMDocument();
        @$document->loadHTML($this->request('/statistics?tld=.test')->getContent());
        $xpath = new \DOMXPath($document);
        foreach (['confirmed' => $finding, 'observed' => $observed, 'resolved' => $resolved] as $state => $case) {
            $link = $xpath->query('//a[@data-claim="xss"][@data-state="'.$state.'"][@data-count="1"]');
            self::assertSame(1, $link->length, $state);
            $inventory = $this->request($link->item(0)->getAttribute('href'))->getContent();
            preg_match_all('/data-finding-id="([^"]+)"/', $inventory, $matches);
            self::assertSame([$case->getId()], $matches[1], $state);
            self::assertStringContainsString('name="claim_projection" value="1"', $inventory);
        }
        self::assertNull($finding->getManualAssessment());

        $download = $this->request('/export/download');
        ob_start();
        try {
            $download->sendContent();
            $data = json_decode(ob_get_contents(), true, flags: JSON_THROW_ON_ERROR);
        } finally {
            ob_end_clean();
        }
        $records = array_column($data['findings'], null, 'id');
        $badges = array_column($records[$finding->getId()]['cribrum']['badges'], null, 'code');
        self::assertSame('confirmed', $badges['xss']['state']);
        self::assertContains('fixture-proof', array_column($badges['xss']['evidenceRefs'], 'id'));
        self::assertSame('observed', $badges['error_disclosure']['state']);
        self::assertSame([], $records[$stale->getId()]['cribrum']['badges']);
    }

    public function testInconclusiveAfterManualConfirmationOnlyRequiresReview(): void
    {
        $findings = self::getContainer()->get(FindingService::class);
        $finding = $findings->createFinding('https://a4.example.test/manual-review');
        $retest = self::getContainer()->get(RetestService::class);
        $inconclusive = new RetestResultData(RetestResult::INCONCLUSIVE);
        $retest->recordBrowserResult($finding, $inconclusive);
        $findings->assess($finding, ManualAssessment::CONFIRMED);
        $run = $retest->recordBrowserResult($finding, $inconclusive);

        self::assertSame(FindingStatus::VERIFIED, $finding->getStatus());
        self::assertSame(ManualAssessment::CONFIRMED, $finding->getManualAssessment());
        self::assertNull($finding->getFixedReviewDueAt());
        self::assertSame(RetestReviewState::MANUAL_REVIEW, $run->getRawResult()['inconclusiveTransition']['decision']);
        $view = self::getContainer()->get(ReviewQueueService::class)->get(['kind' => 'changed', 'images' => 'all']);
        self::assertSame([$run->getId()], array_column($view->triggeringObservations, 'id'));
    }

    public function testManualDecisionAfterDispatchSurvivesLateInconclusiveResult(): void
    {
        $findings = self::getContainer()->get(FindingService::class);
        $finding = $findings->createFinding('https://a4.example.test/late');
        $finding->setStatus(FindingStatus::VERIFIED);
        $this->entityManager->flush();
        $retest = self::getContainer()->get(RetestService::class);
        $dispatch = $retest->captureContext($finding);
        $findings->assess($finding, ManualAssessment::CONFIRMED);

        $run = $retest->recordBrowserResult($finding, new RetestResultData(RetestResult::INCONCLUSIVE), expectedFindingContext: $dispatch);
        self::assertTrue($run->getRawResult()['staleFindingContext']);
        self::assertArrayNotHasKey('inconclusiveTransition', $run->getRawResult());
        self::assertSame(FindingStatus::VERIFIED, $finding->getStatus());
        self::assertSame(ManualAssessment::CONFIRMED, $finding->getManualAssessment());
        self::assertNull($finding->getFixedReviewDueAt());
    }

    public static function reviewWindows(): iterable
    {
        yield 'default' => [null, 14];
        yield 'minimum' => ['1', 1];
        yield 'maximum' => ['90', 90];
    }

    #[DataProvider('reviewWindows')]
    public function testAutomaticFixUsesFrozenReviewWindow(?string $configured, int $days): void
    {
        $finding = self::getContainer()->get(FindingService::class)->createFinding('https://a4.example.test/window');
        $finding->setStatus(FindingStatus::VERIFIED);
        $this->entityManager->flush();
        if ($configured !== null) {
            self::getContainer()->get(SettingsService::class)->save(['recheck.fixed_review_days' => $configured]);
        }

        $run = self::getContainer()->get(RetestService::class)->recordBrowserResult($finding, new RetestResultData(RetestResult::INCONCLUSIVE));
        $deadline = $finding->getFixedReviewDueAt();
        self::assertSame(FindingStatus::FIXED, $finding->getStatus());
        self::assertSame(RetestReviewState::FIXED, $run->getRawResult()['inconclusiveTransition']['decision']);
        self::assertSame($run->getFinishedAt()->modify('+'.$days.' days')->format(DATE_ATOM), $deadline?->format(DATE_ATOM));
        self::assertFalse(RetestReviewState::deadlineExpired($deadline, $deadline->modify('-1 second')));
        self::assertTrue(RetestReviewState::deadlineExpired($deadline, $deadline));
        self::assertSame($finding->getId(), self::getContainer()->get(ReviewQueueService::class)->get(['kind' => 'inconclusive', 'images' => 'all'])->detail?->finding->getId());
    }

    private function request(string $path): Response
    {
        $request = Request::create($path);
        $request->setSession(new Session(new MockArraySessionStorage()));
        $response = self::$kernel->handle($request);
        self::$kernel->terminate($request, $response);
        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), $path);

        return $response;
    }
}
