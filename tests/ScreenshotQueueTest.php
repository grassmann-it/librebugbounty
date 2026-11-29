<?php

namespace App\Tests;

use App\Command\ScreenshotMissingCommand;
use App\Dto\BrowserScreenshotRequest;
use App\Dto\BrowserScreenshotResult;
use App\Entity\Domain;
use App\Entity\Evidence;
use App\Entity\Finding;
use App\Entity\HttpObservation;
use App\Entity\RetestRun;
use App\Entity\ScreenshotJob;
use App\Exception\BrowserScreenshotCaptureException;
use App\Repository\ScreenshotJobRepository;
use App\Service\BrowserRetestClientInterface;
use App\Service\BrowserInteractiveClientInterface;
use App\Service\BrowserScreenshotClientInterface;
use App\Service\EvidenceStorageInterface;
use App\Service\FindingService;
use App\Service\InteractiveCaptureService;
use App\Service\ScreenshotQueueService;
use App\Service\ResetService;
use App\Service\WorkerFailure;
use App\Value\ReviewState;
use App\Value\ScreenshotJobStatus;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Console\Tester\CommandTester;

final class ScreenshotQueueTest extends DatabaseTestCase
{
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aG1sAAAAASUVORK5CYII=';
    private Session $session;

    public function testInteractiveCaptureAfterChallengeBecomesExplicitScreenshotEvidence(): void
    {
        $finding = $this->finding('interactive-challenge');
        $stored = self::getContainer()->get(EvidenceStorageInterface::class)->storeContents($finding, base64_decode(self::PNG), 'challenge.png');
        $basis = (new Evidence())->setFinding($finding)->setKind('screenshot')
            ->setFilePath($stored->relativePath)->setSha256($stored->sha256);
        $trigger = (new ScreenshotJob())->setFinding($finding)->setUrl($finding->getUrl())
            ->setStatus(ScreenshotJobStatus::AVAILABLE)->setScreenshotPath($stored->relativePath)
            ->setCaptureMetadata(['challengeDetected' => true, 'challengeCleared' => false]);
        $this->entityManager->persist($basis);
        $this->entityManager->persist($trigger);
        $this->entityManager->flush();
        $before = $this->findingSnapshot($finding);
        $client = $this->createMock(BrowserInteractiveClientInterface::class);
        $client->expects(self::once())->method('captureInteractive')->with('fixture-session-id')->willReturn(new BrowserScreenshotResult(
            screenshotBase64: self::PNG,
            capturedAt: new \DateTimeImmutable('2026-01-05T12:00:00.000Z'),
            httpStatus: 200,
            finalUrl: $finding->getUrl(),
            captureMethod: 'interactive-desktop-page',
            metadata: [
                'interactive' => true,
                'initialChallengeDetected' => true,
                'challengeDetected' => false,
                'challengeCleared' => true,
            ],
        ));
        $client->expects(self::once())->method('closeInteractive')->with('fixture-session-id')->willReturnCallback(function (): void {
            self::assertSame(2, $this->entityManager->getRepository(Evidence::class)->count([]));
            self::assertFalse($this->entityManager->getConnection()->isTransactionActive());
        });
        self::getContainer()->set(BrowserInteractiveClientInterface::class, $client);

        $saved = self::getContainer()->get(InteractiveCaptureService::class)->save($finding, 'fixture-session-id', [
            'start_url' => $finding->getUrl(),
            'finding_id' => $finding->getId(),
            'start_url_hash' => hash('sha256', $finding->getUrl()),
            'trigger_job_id' => $trigger->getId(),
            'trigger_evidence_id' => $basis->getId(),
            'trigger_hash' => hash('sha256', json_encode([$trigger->getId(), $trigger->getUrl(), $trigger->getStatus(),
                $trigger->getScreenshotPath(), $trigger->getCaptureMetadata(), $basis->getId(), $basis->getFilePath(), $basis->getSha256()], JSON_THROW_ON_ERROR)),
            'initial_http_status' => 403,
        ]);

        self::assertSame(ScreenshotJobStatus::AVAILABLE, $saved->job->getStatus());
        self::assertSame($saved->evidence->getFilePath(), $saved->job->getScreenshotPath());
        self::assertTrue($saved->job->getCaptureMetadata()['interactive']);
        self::assertTrue($saved->job->getCaptureMetadata()['initialChallengeDetected']);
        self::assertTrue($saved->job->getCaptureMetadata()['challengeCleared']);
        self::assertSame('detected', $saved->job->getCaptureMetadata()['initialChallengeState']);
        self::assertSame('cleared', $saved->job->getCaptureMetadata()['currentChallengeState']);
        self::assertSame($trigger->getId(), $saved->job->getCaptureMetadata()['retryOf']['jobId']);
        self::assertSame($saved->evidence->getSha256(), $saved->job->getCaptureMetadata()['sha256']);
        self::assertTrue($saved->sessionClosed);
        self::assertSame($before, $this->findingSnapshot($finding));
        self::assertSame(0, $this->entityManager->getRepository(RetestRun::class)->count([]));
        self::assertTrue(self::getContainer()->get(EvidenceStorageInterface::class)->exists($saved->evidence->getFilePath()));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->session = new Session(new MockArraySessionStorage());
    }

    public function testCaptureCreatesEvidenceWithoutChangingAssessmentOrRetestHistory(): void
    {
        $finding = $this->finding('neutral');
        $finding->setStatus('fixed')
            ->setReviewState(ReviewState::CONFIRMED_FIXED)
            ->setPrivateNotes('Manual note stays')
            ->setContactedAt(new \DateTimeImmutable('2026-01-02'))
            ->setLastRetestedAt(new \DateTimeImmutable('2026-01-03'));
        $this->entityManager->flush();
        $before = $this->findingSnapshot($finding);

        $client = $this->createMock(BrowserScreenshotClientInterface::class);
        $client->expects(self::once())->method('capture')
            ->with(self::callback(fn (BrowserScreenshotRequest $request): bool => $request->url === $finding->getUrl()))
            ->willReturn(new BrowserScreenshotResult(
                screenshotBase64: self::PNG,
                capturedAt: new \DateTimeImmutable('2026-01-04T12:00:00+00:00'),
                httpStatus: 200,
                finalUrl: $finding->getUrl(),
                dialogSeen: false,
                captureMethod: 'desktop-page',
            ));
        self::getContainer()->set(BrowserScreenshotClientInterface::class, $client);
        $queue = self::getContainer()->get(ScreenshotQueueService::class);

        $enqueued = $queue->enqueue($finding);
        self::assertTrue($enqueued->created);
        self::assertSame(ScreenshotJobStatus::QUEUED, $enqueued->job->getStatus());
        $same = $queue->enqueue($finding);
        self::assertFalse($same->created);
        self::assertSame($enqueued->job->getId(), $same->job->getId());

        $processed = $queue->processNext();
        self::assertInstanceOf(ScreenshotJob::class, $processed);
        self::assertSame(ScreenshotJobStatus::AVAILABLE, $processed->getStatus());
        self::assertSame((new \DateTimeImmutable('2026-01-04T12:00:00+00:00'))->getTimestamp(), $processed->getCapturedAt()?->getTimestamp());
        self::assertNotNull($processed->getScreenshotPath());
        self::assertTrue(self::getContainer()->get(EvidenceStorageInterface::class)->exists($processed->getScreenshotPath()));
        self::assertCount(1, $this->entityManager->getRepository(Evidence::class)->findBy(['finding' => $finding, 'kind' => 'screenshot']));
        self::assertCount(0, $this->entityManager->getRepository(RetestRun::class)->findBy(['finding' => $finding]));
        self::assertSame($before, $this->findingSnapshot($finding));

        $jobId = $processed->getId();
        $this->entityManager->clear();
        $reloaded = $this->entityManager->find(ScreenshotJob::class, $jobId);
        self::assertSame((new \DateTimeImmutable('2026-01-04T12:00:00+00:00'))->getTimestamp(), $reloaded?->getCapturedAt()?->getTimestamp());
    }

    public function testFailureIsVisibleAndCanBeQueuedAgain(): void
    {
        $finding = $this->finding('failure');
        $client = $this->createMock(BrowserScreenshotClientInterface::class);
        $client->expects(self::once())->method('capture')->willThrowException(new \RuntimeException('Fixture capture failed'));
        self::getContainer()->set(BrowserScreenshotClientInterface::class, $client);
        $queue = self::getContainer()->get(ScreenshotQueueService::class);

        $first = $queue->enqueue($finding)->job;
        $processed = $queue->processNext();
        self::assertSame($first->getId(), $processed?->getId());
        self::assertSame(ScreenshotJobStatus::FAILED, $processed?->getStatus());
        self::assertSame('Die Aufnahme konnte nicht abgeschlossen werden.', $processed?->getErrorMessage());
        self::assertNotNull(WorkerFailure::reference($processed?->getCaptureMetadata()['workerFailure'] ?? null));
        self::assertNull($processed?->getActiveKey());
        self::assertCount(0, $this->entityManager->getRepository(Evidence::class)->findBy(['finding' => $finding]));

        $managedFinding = $this->entityManager->find(Finding::class, $finding->getId());
        $retry = $queue->enqueue($managedFinding);
        self::assertTrue($retry->created);
        self::assertNotSame($first->getId(), $retry->job->getId());
        self::assertSame(ScreenshotJobStatus::QUEUED, $retry->job->getStatus());
    }

    public function testFailedScreenshotStillStoresAndClassifiesItsResponseObservation(): void
    {
        $finding = $this->finding('failed-response');
        $finding->setUrl('http://failed-response.localhost/fixture?q=OPENBUGBOUNTY');
        $this->entityManager->flush();
        $observation = [
            'schema' => 1,
            'contentType' => 'text/html',
            'httpStatus' => 500,
            'finalUrl' => $finding->getUrl(),
            'redirectChain' => [],
            'headers' => ['content-type' => 'text/html'],
            'rawHtml' => '<p>You have an error in your SQL syntax OPENBUGBOUNTY</p>',
            'rawHtmlBytes' => 57,
            'rawHtmlTruncated' => false,
            'domText' => 'You have an error in your SQL syntax OPENBUGBOUNTY',
            'domTextBytes' => 50,
            'domTextTruncated' => false,
        ];
        $client = $this->createMock(BrowserScreenshotClientInterface::class);
        $client->expects(self::once())->method('capture')->willThrowException(
            new BrowserScreenshotCaptureException('ffmpeg fixture failed', $observation, 500, $finding->getUrl())
        );
        self::getContainer()->set(BrowserScreenshotClientInterface::class, $client);

        $job = self::getContainer()->get(ScreenshotQueueService::class)->enqueue($finding)->job;
        $processed = self::getContainer()->get(ScreenshotQueueService::class)->processNext();

        self::assertSame($job->getId(), $processed?->getId());
        self::assertSame(ScreenshotJobStatus::FAILED, $processed?->getStatus());
        self::assertSame('Die Aufnahme konnte nicht abgeschlossen werden.', $processed?->getErrorMessage());
        $stored = $this->entityManager->getRepository(HttpObservation::class)->findOneBy(['screenshotJobId' => $job->getId()]);
        self::assertNotNull($stored);
        $classification = $stored->getClassification();
        self::assertNotNull($classification);
        self::assertContains('sql_injection', array_column($classification['suggestions'], 'claim'));
    }

    public function testInterruptedJobIsRecovered(): void
    {
        $finding = $this->finding('recover');
        $job = (new ScreenshotJob())->setFinding($finding)->setUrl($finding->getUrl())
            ->setStatus(ScreenshotJobStatus::RUNNING)->setActiveKey($finding->getId())
            ->setStartedAt(new \DateTimeImmutable('2026-01-01'))->setAttempts(1);
        $this->entityManager->persist($job);
        $this->entityManager->flush();

        $repository = self::getContainer()->get(ScreenshotJobRepository::class);
        self::assertSame(1, $repository->recoverInterrupted());
        $recovered = $repository->find($job->getId());
        self::assertSame(ScreenshotJobStatus::QUEUED, $recovered->getStatus());
        self::assertNull($recovered->getStartedAt());
        self::assertStringContainsString('queued again', $recovered->getErrorMessage());
    }

    public function testRepeatedlyInterruptedJobFailsSoLaterWorkCanContinue(): void
    {
        $stuckFinding = $this->finding('stuck');
        $laterFinding = $this->finding('later');
        $stuck = (new ScreenshotJob())->setFinding($stuckFinding)->setUrl($stuckFinding->getUrl())
            ->setStatus(ScreenshotJobStatus::RUNNING)->setActiveKey($stuckFinding->getId())
            ->setStartedAt(new \DateTimeImmutable('2026-01-01'))->setAttempts(3);
        $later = (new ScreenshotJob())->setFinding($laterFinding)->setUrl($laterFinding->getUrl())
            ->setStatus(ScreenshotJobStatus::QUEUED)->setActiveKey($laterFinding->getId());
        $this->entityManager->persist($stuck);
        $this->entityManager->persist($later);
        $this->entityManager->flush();

        $repository = self::getContainer()->get(ScreenshotJobRepository::class);
        self::assertSame(1, $repository->failRepeatedlyInterrupted());
        self::assertSame(0, $repository->recoverInterrupted());
        self::assertSame(ScreenshotJobStatus::FAILED, $repository->find($stuck->getId())?->getStatus());
        self::assertNull($repository->find($stuck->getId())?->getActiveKey());
        self::assertSame($later->getId(), $repository->claimNext()?->getId());
    }

    public function testClaimsJobsInInsertionOrderWhenRequestedTimestampsAreEqual(): void
    {
        $findings = [
            $this->finding('fifo-first'),
            $this->finding('fifo-second'),
            $this->finding('fifo-third'),
        ];
        // Deliberately reverse lexical UUID order: an ID tie-breaker would claim the
        // third job first instead of preserving the order in which they were queued.
        $jobIds = [
            'ffffffff-ffff-4fff-8fff-ffffffffffff',
            '88888888-8888-4888-8888-888888888888',
            '00000000-0000-4000-8000-000000000000',
        ];
        $timestamp = '2026-01-01 12:00:00';
        $connection = $this->entityManager->getConnection();

        foreach ($findings as $index => $finding) {
            $connection->executeStatement(
                'INSERT INTO screenshot_job (id, finding_id, url, status, active_key, requested_at, attempts, created_at, updated_at) VALUES (:id, :finding, :url, :status, :active, :requested, 0, :created, :updated)',
                [
                    'id' => $jobIds[$index],
                    'finding' => $finding->getId(),
                    'url' => $finding->getUrl(),
                    'status' => ScreenshotJobStatus::QUEUED,
                    'active' => $finding->getId(),
                    'requested' => $timestamp,
                    'created' => $timestamp,
                    'updated' => $timestamp,
                ],
            );
        }

        $repository = self::getContainer()->get(ScreenshotJobRepository::class);

        self::assertSame($jobIds[0], $repository->claimNext()?->getId());
        self::assertSame($jobIds[1], $repository->claimNext()?->getId());
        self::assertSame($jobIds[2], $repository->claimNext()?->getId());
    }

    public function testUnavailableWorkerLeavesJobQueuedAndUnattempted(): void
    {
        $finding = $this->finding('not-ready');
        $client = $this->createMock(BrowserScreenshotClientInterface::class);
        $client->expects(self::once())->method('waitUntilReady')
            ->willThrowException(new \RuntimeException('Sidecar is starting'));
        $client->expects(self::never())->method('capture');
        self::getContainer()->set(BrowserScreenshotClientInterface::class, $client);
        $queue = self::getContainer()->get(ScreenshotQueueService::class);
        $job = $queue->enqueue($finding)->job;

        try {
            $queue->processNext();
            self::fail('Expected readiness failure.');
        } catch (\RuntimeException $error) {
            self::assertSame('Sidecar is starting', $error->getMessage());
        }

        $this->entityManager->refresh($job);
        self::assertSame(ScreenshotJobStatus::QUEUED, $job->getStatus());
        self::assertSame(0, $job->getAttempts());
    }

    public function testWorkerChecksMigrationsAgainAfterWaitingForTheBrowser(): void
    {
        $this->recordMigrationsApplied();
        $db = $this->entityManager->getConnection();
        $client = $this->createMock(BrowserScreenshotClientInterface::class);
        $client->expects(self::once())->method('waitUntilReady')->willReturnCallback(static function () use ($db): void {
            $db->executeStatement('DELETE FROM doctrine_migration_versions WHERE version = (SELECT MAX(version) FROM doctrine_migration_versions)');
        });
        $client->expects(self::never())->method('capture');
        self::getContainer()->set(BrowserScreenshotClientInterface::class, $client);
        $job = self::getContainer()->get(ScreenshotQueueService::class)->enqueue($this->finding('pending-worker-migration'))->job;

        $tester = new CommandTester((new Application(self::$kernel))->find('app:screenshot:worker'));
        self::assertSame(Command::FAILURE, $tester->execute(['--once' => true, '--worker-id' => 'test-'.getmypid()]));
        self::assertStringContainsString('Waiting for 1 pending database migration(s).', $tester->getDisplay());
        $this->entityManager->refresh($job);
        self::assertSame(ScreenshotJobStatus::QUEUED, $job->getStatus());
        self::assertSame(0, $job->getAttempts());
    }

    public function testDatabaseFailureRemovesFileRecordsFailureAndKeepsQueueUsable(): void
    {
        $finding = $this->finding('database-failure');
        $client = $this->createMock(BrowserScreenshotClientInterface::class);
        $client->expects(self::exactly(2))->method('capture')->willReturn(new BrowserScreenshotResult(
            screenshotBase64: self::PNG,
            capturedAt: new \DateTimeImmutable('2026-01-04T12:00:00+00:00'),
            finalUrl: $finding->getUrl(),
            captureMethod: 'desktop-page',
        ));
        self::getContainer()->set(BrowserScreenshotClientInterface::class, $client);
        $queue = self::getContainer()->get(ScreenshotQueueService::class);
        $first = $queue->enqueue($finding)->job;
        $this->entityManager->getConnection()->executeStatement(
            "CREATE TRIGGER reject_screenshot_evidence BEFORE INSERT ON evidence WHEN NEW.kind = 'screenshot' BEGIN SELECT RAISE(ABORT, 'forced evidence failure'); END"
        );

        $failed = $queue->processNext();
        self::assertSame($first->getId(), $failed?->getId());
        self::assertSame(ScreenshotJobStatus::FAILED, $failed?->getStatus());
        self::assertSame('Die Aufnahme konnte nicht abgeschlossen werden.', $failed?->getErrorMessage());
        self::assertSame([], self::getContainer()->get(EvidenceStorageInterface::class)->listPaths());

        $manager = self::getContainer()->get(ManagerRegistry::class)->getManagerForClass(ScreenshotJob::class);
        self::assertInstanceOf(EntityManagerInterface::class, $manager);
        self::assertTrue($manager->isOpen());
        $manager->getConnection()->executeStatement('DROP TRIGGER reject_screenshot_evidence');

        $secondFinding = (new Finding())
            ->setDomain($manager->find(Domain::class, $finding->getDomain()->getId()))
            ->setTitle('after failure')->setType('other')->setUrl('http://database-failure.localhost/after')
            ->setMethod('GET')->setStatus('new');
        $manager->persist($secondFinding);
        $manager->flush();
        $second = $queue->enqueue($secondFinding)->job;
        self::assertSame(ScreenshotJobStatus::AVAILABLE, $queue->processNext()?->getStatus());
        self::assertSame(ScreenshotJobStatus::AVAILABLE, $manager->find(ScreenshotJob::class, $second->getId())?->getStatus());
    }

    public function testRepeatedIntakeCreatesOneFindingAndOneQueuedScreenshot(): void
    {
        $retest = $this->createMock(BrowserRetestClientInterface::class);
        $retest->expects(self::never())->method('retest');
        self::getContainer()->set(BrowserRetestClientInterface::class, $retest);
        $screenshots = $this->createMock(BrowserScreenshotClientInterface::class);
        $screenshots->expects(self::never())->method('capture');
        self::getContainer()->set(BrowserScreenshotClientInterface::class, $screenshots);

        $url = 'http://queue.localhost/fixture';
        $first = $this->post('/findings', ['url' => $url, 'annotate' => 'Original note']);
        self::assertSame(302, $first->getStatusCode());
        $second = $this->post('/findings', ['url' => $url, 'annotate' => 'Must not replace']);
        self::assertSame(302, $second->getStatusCode());
        parse_str((string) parse_url($second->headers->get('Location'), PHP_URL_QUERY), $secondQuery);
        self::assertStringContainsString('bereits', $secondQuery['message'] ?? '');

        $findings = $this->entityManager->getRepository(Finding::class)->findBy(['url' => $url]);
        self::assertCount(1, $findings);
        self::assertSame('Original note', $findings[0]->getPrivateNotes());
        self::assertCount(1, $this->entityManager->getRepository(ScreenshotJob::class)->findBy(['finding' => $findings[0]]));
    }

    public function testDuplicateIntakeRepairsAHistoricallyMissingScreenshotJob(): void
    {
        $domain = (new Domain())->setHostname('repair.localhost')->setScheme('http');
        $finding = (new Finding())
            ->setDomain($domain)
            ->setTitle('existing')
            ->setType('other')
            ->setUrl('http://repair.localhost/fixture')
            ->setMethod('GET')
            ->setStatus('fixed')
            ->setReviewState(ReviewState::CONFIRMED_FIXED)
            ->setPrivateNotes('Keep the original note');
        $this->entityManager->persist($domain);
        $this->entityManager->persist($finding);
        $this->entityManager->flush();
        self::assertCount(0, $this->entityManager->getRepository(ScreenshotJob::class)->findAll());

        $retest = $this->createMock(BrowserRetestClientInterface::class);
        $retest->expects(self::never())->method('retest');
        self::getContainer()->set(BrowserRetestClientInterface::class, $retest);

        $response = $this->post('/findings', [
            'url' => $finding->getUrl(),
            'annotate' => 'Must not replace the original note',
        ]);

        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/findings/'.$finding->getId(), parse_url($response->headers->get('Location'), PHP_URL_PATH));
        parse_str((string) parse_url($response->headers->get('Location'), PHP_URL_QUERY), $query);
        self::assertStringContainsString('bereits', $query['message'] ?? '');
        self::assertCount(1, $this->entityManager->getRepository(Finding::class)->findBy(['url' => $finding->getUrl()]));
        $jobs = $this->entityManager->getRepository(ScreenshotJob::class)->findBy(['finding' => $finding]);
        self::assertCount(1, $jobs);
        self::assertSame(ScreenshotJobStatus::QUEUED, $jobs[0]->getStatus());
        self::assertSame('Keep the original note', $finding->getPrivateNotes());
        self::assertSame('fixed', $finding->getStatus());
        self::assertSame(ReviewState::CONFIRMED_FIXED, $finding->getReviewState());
    }

    public function testInitialFindingAndScreenshotJobAreCommittedAtomically(): void
    {
        $connection = $this->entityManager->getConnection();
        $connection->executeStatement(<<<'SQL'
CREATE TRIGGER reject_initial_screenshot_job
BEFORE INSERT ON screenshot_job
BEGIN
    SELECT RAISE(ABORT, 'simulated screenshot queue insert failure');
END
SQL);

        $retest = $this->createMock(BrowserRetestClientInterface::class);
        $retest->expects(self::never())->method('retest');
        self::getContainer()->set(BrowserRetestClientInterface::class, $retest);

        $url = 'http://atomic.localhost/fixture';
        $response = $this->post('/findings', ['url' => $url]);

        self::assertSame(302, $response->getStatusCode());
        self::assertStringContainsString('Die%20Speicherung%20konnte%20nicht%20best%C3%A4tigt%20werden', $response->headers->get('Location'));
        self::assertStringNotContainsString('simulated%20screenshot%20queue%20insert%20failure', $response->headers->get('Location'));
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM finding WHERE url = :url', ['url' => $url]));
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM screenshot_job'));
    }

    public function testIntakeDoesNotStartHeadlessVerification(): void
    {
        $retest = $this->createMock(BrowserRetestClientInterface::class);
        $retest->expects(self::never())->method('retest');
        self::getContainer()->set(BrowserRetestClientInterface::class, $retest);

        $url = 'http://fast-intake.localhost/fixture';
        $response = $this->post('/findings', [
            'url' => $url,
            'annotate' => 'Keep without browser wait',
        ]);

        self::assertSame(302, $response->getStatusCode());
        parse_str((string) parse_url($response->headers->get('Location'), PHP_URL_QUERY), $query);
        self::assertStringContainsString('fast-intake.localhost', $query['message'] ?? '');
        self::assertStringContainsString('Screenshot', $query['message'] ?? '');
        self::assertArrayNotHasKey('error', $query);

        $finding = $this->entityManager->getRepository(Finding::class)->findOneBy(['url' => $url]);
        self::assertInstanceOf(Finding::class, $finding);
        self::assertSame('Keep without browser wait', $finding->getPrivateNotes());
        self::assertCount(1, $this->entityManager->getRepository(ScreenshotJob::class)->findBy(['finding' => $finding]));
        self::assertCount(0, $this->entityManager->getRepository(RetestRun::class)->findBy(['finding' => $finding]));
    }

    public function testIntakeRejectsMissingOrForgedCsrfWithoutStoringAnything(): void
    {
        $url = 'http://csrf-intake.localhost/fixture';
        foreach ([[], ['_token' => 'forged']] as $parameters) {
            $response = $this->request('/findings', 'POST', ['url' => $url] + $parameters);
            self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        }

        self::assertCount(0, $this->entityManager->getRepository(Finding::class)->findAll());
        self::assertCount(0, $this->entityManager->getRepository(ScreenshotJob::class)->findAll());
    }

    public function testScreenshotCliOnlyQueuesAndPreservesFindingState(): void
    {
        $finding = $this->finding('cli-queue');
        $finding->setStatus('fixed')
            ->setReviewState(ReviewState::CONFIRMED_FIXED)
            ->setPrivateNotes('keep cli note')
            ->setLastRetestedAt(new \DateTimeImmutable('2026-02-03T12:00:00+00:00'));
        $this->entityManager->flush();
        $before = $this->findingSnapshot($finding);

        $tester = new CommandTester(self::getContainer()->get(ScreenshotMissingCommand::class));
        self::assertSame(0, $tester->execute(['--limit' => 1]));
        self::assertStringContainsString('Queued 1 screenshot', $tester->getDisplay());
        self::assertCount(1, $this->entityManager->getRepository(ScreenshotJob::class)->findBy(['finding' => $finding]));
        self::assertCount(0, $this->entityManager->getRepository(RetestRun::class)->findBy(['finding' => $finding]));
        self::assertSame($before, $this->findingSnapshot($finding));
    }

    public function testScreenshotMissingAlsoQueuesFindingsWhoseStoredFileWasLost(): void
    {
        $finding = $this->finding('missing-file');
        $evidence = (new Evidence())
            ->setFinding($finding)
            ->setKind('screenshot')
            ->setFilePath('storage/artifacts/does-not-exist.png');
        $this->entityManager->persist($evidence);
        $this->entityManager->flush();

        $tester = new CommandTester(self::getContainer()->get(ScreenshotMissingCommand::class));
        self::assertSame(0, $tester->execute(['--limit' => 10]));
        self::assertStringContainsString('Queued 1 screenshot', $tester->getDisplay());
        self::assertCount(1, $this->entityManager->getRepository(ScreenshotJob::class)->findBy(['finding' => $finding]));
    }

    public function testScreenshotMissingKeepsOneActiveJobWhileManualCheckingIsOpen(): void
    {
        $finding = $this->finding('manual-checking');
        $finding->setReviewState(ReviewState::MANUAL_CHECKING);
        $this->entityManager->flush();

        $tester = new CommandTester(self::getContainer()->get(ScreenshotMissingCommand::class));
        self::assertSame(0, $tester->execute(['--limit' => 10]));
        self::assertCount(1, $this->entityManager->getRepository(ScreenshotJob::class)->findBy(['finding' => $finding]));
        self::assertSame('queued', $this->entityManager->getRepository(ScreenshotJob::class)->findOneBy(['finding' => $finding])?->getStatus());
        self::assertStringContainsString('Queued 1 screenshot', $tester->getDisplay());

        $tester = new CommandTester(self::getContainer()->get(ScreenshotMissingCommand::class));
        self::assertSame(0, $tester->execute(['--limit' => 10]));
        self::assertCount(1, $this->entityManager->getRepository(ScreenshotJob::class)->findBy(['finding' => $finding]));
        self::assertStringContainsString('1 finding(s) already had an active job', $tester->getDisplay());
    }

    public function testVerificationResetRemovesScreenshotJobsBeforeClearingArtifacts(): void
    {
        $finding = $this->finding('reset-queue');
        self::getContainer()->get(ScreenshotQueueService::class)->enqueue($finding);
        $reset = self::getContainer()->get(ResetService::class);
        self::assertSame(1, $reset->preview()['Screenshot jobs deleted']);

        $result = $reset->resetVerificationState();
        self::assertSame(1, $result->screenshotJobsDeleted);
        self::assertCount(0, $this->entityManager->getRepository(ScreenshotJob::class)->findAll());
    }

    public function testFindingDeleteExplicitlyRemovesAllDependentRows(): void
    {
        $finding = $this->finding('delete-queue');
        self::getContainer()->get(ScreenshotQueueService::class)->enqueue($finding);
        $terminal = (new ScreenshotJob())
            ->setFinding($finding)
            ->setUrl($finding->getUrl())
            ->setStatus(ScreenshotJobStatus::FAILED)
            ->setActiveKey(null)
            ->setFinishedAt(new \DateTimeImmutable());
        $evidence = (new Evidence())
            ->setFinding($finding)
            ->setKind('text')
            ->setValue('dependent evidence');
        $retestRun = (new RetestRun())
            ->setFinding($finding)
            ->setMode('browser')
            ->setResult('inconclusive');
        $this->entityManager->persist($terminal);
        $this->entityManager->persist($evidence);
        $this->entityManager->persist($retestRun);
        $this->entityManager->flush();
        self::assertSame(2, (int) $this->entityManager->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM screenshot_job WHERE finding_id = :finding',
            ['finding' => $finding->getId()],
        ));
        self::assertSame(1, (int) $this->entityManager->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM evidence WHERE finding_id = :finding',
            ['finding' => $finding->getId()],
        ));
        self::assertSame(1, (int) $this->entityManager->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM retest_run WHERE finding_id = :finding',
            ['finding' => $finding->getId()],
        ));

        self::getContainer()->get(FindingService::class)->deleteFinding($finding);

        self::assertNull($this->entityManager->find(Finding::class, $finding->getId()));
        self::assertSame(0, (int) $this->entityManager->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM screenshot_job WHERE finding_id = :finding',
            ['finding' => $finding->getId()],
        ));
        self::assertSame(0, (int) $this->entityManager->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM evidence WHERE finding_id = :finding',
            ['finding' => $finding->getId()],
        ));
        self::assertSame(0, (int) $this->entityManager->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM retest_run WHERE finding_id = :finding',
            ['finding' => $finding->getId()],
        ));
    }

    public function testDeletedFindingCannotBeQueuedThroughAStaleEntityReference(): void
    {
        $finding = $this->finding('deleted-before-queue');
        $findingId = $finding->getId();
        self::getContainer()->get(FindingService::class)->deleteFinding($finding);

        try {
            self::getContainer()->get(ScreenshotQueueService::class)->enqueue($finding);
            self::fail('Expected the stale finding to be rejected.');
        } catch (\RuntimeException $error) {
            self::assertSame('Finding no longer exists; screenshot job was not queued.', $error->getMessage());
        }

        self::assertSame(0, (int) $this->entityManager->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM screenshot_job WHERE finding_id = :finding',
            ['finding' => $findingId],
        ));
    }

    private function finding(string $label): Finding
    {
        $domain = new Domain();
        $domain->setHostname($label.'.localhost')->setScheme('http');
        $finding = new Finding();
        $finding->setDomain($domain)->setTitle($label)->setType('other')
            ->setUrl('http://'.$label.'.localhost/fixture')->setMethod('GET')->setStatus('new');
        $this->entityManager->persist($domain);
        $this->entityManager->persist($finding);
        $this->entityManager->flush();

        return $finding;
    }

    private function findingSnapshot(Finding $finding): array
    {
        return [
            'status' => $finding->getStatus(),
            'reviewState' => $finding->getReviewState(),
            'lastRetestedAt' => $finding->getLastRetestedAt()?->format(DATE_ATOM),
            'notes' => $finding->getPrivateNotes(),
            'contactedAt' => $finding->getContactedAt()?->format(DATE_ATOM),
        ];
    }

    private function post(string $url, array $parameters): \Symfony\Component\HttpFoundation\Response
    {
        if ($url === '/findings') {
            $parameters['_token'] ??= $this->intakeToken();
        }

        return $this->request($url, 'POST', $parameters);
    }

    private function request(string $url, string $method = 'GET', array $parameters = []): \Symfony\Component\HttpFoundation\Response
    {
        $request = Request::create($url, $method, $parameters);
        $request->setSession($this->session);
        $response = self::$kernel->handle($request);
        self::$kernel->terminate($request, $response);

        return $response;
    }

    private function intakeToken(): string
    {
        $html = $this->request('/')->getContent();
        self::assertSame(1, preg_match('#<form[^>]+action="/findings"[^>]*>(.*?)</form>#s', $html, $form));
        self::assertSame(1, preg_match('/name="_token" value="([^"]+)"/', $form[1], $matches));

        return html_entity_decode($matches[1], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
