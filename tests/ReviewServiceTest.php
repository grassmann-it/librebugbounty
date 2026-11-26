<?php

namespace App\Tests;

use App\Dto\BrowserRetestRequest;
use App\Dto\RetestResultData;
use App\Entity\Domain;
use App\Entity\Finding;
use App\Service\RetestService;
use App\Service\ReviewService;
use App\Service\ValidationService;
use App\Value\EvidenceKind;
use App\Value\RetestResult;
use App\Tests\Support\ReviewBrowserTransportStub;
use PHPUnit\Framework\Attributes\DataProvider;

final class ReviewServiceTest extends UnitTestCase
{
    public function testReviewScanProcessesAllNonConfirmedFindingsAndSkipsConfirmedFixed(): void
    {
        $repos = $this->createRepositories();
        $entityManager = $this->createEntityManagerMock();
        $this->wirePersistCallbacks($entityManager, $repos['domains'], $repos['evidence'], $repos['findings'], $repos['retestRuns']);

        $domain = new Domain();
        $domain->setHostname('example.com');
        $domain->setScheme('https');
        $domain->setAuthorized(true);
        $entityManager->persist($domain);

        $pendingFinding = new Finding();
        $pendingFinding->setDomain($domain);
        $pendingFinding->setTitle('Pending');
        $pendingFinding->setType(self::DEFAULT_FINDING_TYPE);
        $pendingFinding->setSeverity('medium');
        $pendingFinding->setStatus('new');
        $pendingFinding->setUrl('https://example.com/pending?q=test');
        $pendingFinding->setMethod('GET');
        $pendingFinding->setSubmittedAt(new \DateTimeImmutable('-1 day'));
        $entityManager->persist($pendingFinding);

        $confirmedFinding = new Finding();
        $confirmedFinding->setDomain($domain);
        $confirmedFinding->setTitle('Confirmed');
        $confirmedFinding->setType(self::DEFAULT_FINDING_TYPE);
        $confirmedFinding->setSeverity('medium');
        $confirmedFinding->setStatus('fixed');
        $confirmedFinding->setReviewState('confirmed_fixed');
        $confirmedFinding->setUrl('https://example.com/confirmed?q=test');
        $confirmedFinding->setMethod('GET');
        $confirmedFinding->setSubmittedAt(new \DateTimeImmutable());
        $entityManager->persist($confirmedFinding);

        $browserClient = new ReviewBrowserTransportStub([
            RetestResult::STILL_VULNERABLE,
            RetestResult::STILL_VULNERABLE,
        ]);

        $reviewService = new ReviewService(
            $repos['findings'],
            new RetestService(
                $entityManager,
                $repos['retestRuns'],
                $browserClient,
                new ValidationService($this->createValidator()),
                $this->storage,
                new \App\Service\RecheckPolicy(),
            ),
            $browserClient,
            $entityManager,
        );

        $processed = $reviewService->scan();

        self::assertSame(1, $processed);
        self::assertSame(['chromium', 'firefox'], $browserClient->browserCalls);
        self::assertSame([true, true], $browserClient->headlessCalls);
        self::assertSame([false, false], $browserClient->screenshotCalls);
        self::assertSame('verified', $pendingFinding->getStatus());
        self::assertNull($pendingFinding->getReviewState());
        self::assertCount(0, $repos['evidence']->findBy(['finding' => $pendingFinding, 'kind' => EvidenceKind::SCREENSHOT]));
        self::assertSame('fixed', $confirmedFinding->getStatus());
        self::assertSame('confirmed_fixed', $confirmedFinding->getReviewState());
    }

    public function testReviewFindingCanCaptureScreenshotsInHeadedMode(): void
    {
        $repos = $this->createRepositories();
        $entityManager = $this->createEntityManagerMock();
        $this->wirePersistCallbacks($entityManager, $repos['domains'], $repos['evidence'], $repos['findings'], $repos['retestRuns']);

        $domain = new Domain();
        $domain->setHostname('example.com');
        $domain->setScheme('https');
        $domain->setAuthorized(true);
        $entityManager->persist($domain);

        $finding = new Finding();
        $finding->setDomain($domain);
        $finding->setTitle('Screenshot capture');
        $finding->setType(self::DEFAULT_FINDING_TYPE);
        $finding->setSeverity('medium');
        $finding->setStatus('new');
        $finding->setUrl('https://example.com/screenshot?q=test');
        $finding->setMethod('GET');
        $finding->setSubmittedAt(new \DateTimeImmutable('-1 day'));
        $entityManager->persist($finding);

        $browserClient = new ReviewBrowserTransportStub([
            RetestResult::STILL_VULNERABLE,
            RetestResult::STILL_VULNERABLE,
        ]);

        $reviewService = new ReviewService(
            $repos['findings'],
            new RetestService(
                $entityManager,
                $repos['retestRuns'],
                $browserClient,
                new ValidationService($this->createValidator()),
                $this->storage,
                new \App\Service\RecheckPolicy(),
            ),
            $browserClient,
            $entityManager,
        );

        $reviewService->reviewFinding($finding, 45000, true, false);

        self::assertSame(['chromium', 'firefox'], $browserClient->browserCalls);
        self::assertSame([false, false], $browserClient->headlessCalls);
        self::assertSame([true, true], $browserClient->screenshotCalls);
    }

    public function testReviewFindingConvertsBrowserTransportErrorsIntoErrorRuns(): void
    {
        $repos = $this->createRepositories();
        $entityManager = $this->createEntityManagerMock();
        $this->wirePersistCallbacks($entityManager, $repos['domains'], $repos['evidence'], $repos['findings'], $repos['retestRuns']);

        $domain = new Domain();
        $domain->setHostname('example.com');
        $domain->setScheme('https');
        $domain->setAuthorized(true);
        $entityManager->persist($domain);

        $finding = new Finding();
        $finding->setDomain($domain);
        $finding->setTitle('Timeout fallback');
        $finding->setType(self::DEFAULT_FINDING_TYPE);
        $finding->setSeverity('medium');
        $finding->setStatus('new');
        $finding->setUrl('https://example.com/timeout?q=test');
        $finding->setMethod('GET');
        $finding->setSubmittedAt(new \DateTimeImmutable('-1 day'));
        $entityManager->persist($finding);

        $browserClient = new ReviewBrowserTransportStub(
            [RetestResult::STILL_VULNERABLE],
            [new \RuntimeException('Idle timeout reached for "http://playwright:3000/retest".')],
        );

        $reviewService = new ReviewService(
            $repos['findings'],
            new RetestService(
                $entityManager,
                $repos['retestRuns'],
                $browserClient,
                new ValidationService($this->createValidator()),
                $this->storage,
                new \App\Service\RecheckPolicy(),
            ),
            $browserClient,
            $entityManager,
        );

        $reviewService->reviewFinding($finding, 45000);

        self::assertSame(['chromium', 'firefox'], $browserClient->browserCalls);
        self::assertSame('verified', $finding->getStatus());
        self::assertSame('manual_checking', $finding->getReviewState());
        self::assertCount(2, $repos['retestRuns']->findAll());

        $results = array_map(static fn ($run): string => $run->getResult(), $repos['retestRuns']->findAll());
        self::assertContains(RetestResult::ERROR, $results);
        self::assertContains(RetestResult::STILL_VULNERABLE, $results);
    }

    public static function mixedResults(): iterable
    {
        yield 'decisive fix plus inconclusive' => [RetestResult::FIXED, 'fixed'];
        yield 'error plus inconclusive' => [RetestResult::ERROR, 'verified'];
    }

    #[DataProvider('mixedResults')]
    public function testReviewScanMarksMixedResultsForManualChecking(string $chromium, string $expectedStatus): void
    {
        $repos = $this->createRepositories();
        $entityManager = $this->createEntityManagerMock();
        $this->wirePersistCallbacks($entityManager, $repos['domains'], $repos['evidence'], $repos['findings'], $repos['retestRuns']);

        $domain = new Domain();
        $domain->setHostname('example.com');
        $domain->setScheme('https');
        $domain->setAuthorized(true);
        $entityManager->persist($domain);

        $finding = new Finding();
        $finding->setDomain($domain);
        $finding->setTitle('Manual check');
        $finding->setType(self::DEFAULT_FINDING_TYPE);
        $finding->setSeverity('medium');
        $finding->setStatus('verified');
        $finding->setUrl('https://example.com/manual?q=test');
        $finding->setMethod('GET');
        $finding->setSubmittedAt(new \DateTimeImmutable('-1 day'));
        $entityManager->persist($finding);

        $browserClient = new ReviewBrowserTransportStub([
            $chromium,
            RetestResult::INCONCLUSIVE,
        ]);

        $reviewService = new ReviewService(
            $repos['findings'],
            new RetestService(
                $entityManager,
                $repos['retestRuns'],
                $browserClient,
                new ValidationService($this->createValidator()),
                $this->storage,
                new \App\Service\RecheckPolicy(),
            ),
            $browserClient,
            $entityManager,
        );

        $processed = $reviewService->scan();

        self::assertSame(1, $processed);
        self::assertSame([true, true], $browserClient->headlessCalls);
        self::assertSame($expectedStatus, $finding->getStatus());
        self::assertSame('manual_checking', $finding->getReviewState());
        self::assertNull($finding->getFixedReviewDueAt());
        self::assertCount(0, $repos['evidence']->findBy(['finding' => $finding, 'kind' => EvidenceKind::SCREENSHOT]));
    }

    public function testManualCheckingFindingsKeepTheirStatusAndStayInManualReview(): void
    {
        $repos = $this->createRepositories();
        $entityManager = $this->createEntityManagerMock();
        $this->wirePersistCallbacks($entityManager, $repos['domains'], $repos['evidence'], $repos['findings'], $repos['retestRuns']);

        $domain = new Domain();
        $domain->setHostname('example.com');
        $domain->setScheme('https');
        $domain->setAuthorized(true);
        $entityManager->persist($domain);

        $finding = new Finding();
        $finding->setDomain($domain);
        $finding->setTitle('Manual review');
        $finding->setType(self::DEFAULT_FINDING_TYPE);
        $finding->setSeverity('medium');
        $finding->setStatus('verified');
        $finding->setReviewState('manual_checking');
        $finding->setUrl('https://example.com/manual-review?q=test');
        $finding->setMethod('GET');
        $finding->setSubmittedAt(new \DateTimeImmutable('-1 day'));
        $entityManager->persist($finding);

        $browserClient = new ReviewBrowserTransportStub([
            RetestResult::FIXED,
            RetestResult::FIXED,
        ]);

        $reviewService = new ReviewService(
            $repos['findings'],
            new RetestService(
                $entityManager,
                $repos['retestRuns'],
                $browserClient,
                new ValidationService($this->createValidator()),
                $this->storage,
                new \App\Service\RecheckPolicy(),
            ),
            $browserClient,
            $entityManager,
        );

        $processed = $reviewService->scan();

        self::assertSame(0, $processed);
        self::assertSame([], $browserClient->browserCalls);
        self::assertSame([], $browserClient->headlessCalls);
        self::assertSame('verified', $finding->getStatus());
        self::assertSame('manual_checking', $finding->getReviewState());
    }

    public function testPendingFindingsPreferNewOverOtherOpenStatuses(): void
    {
        $repos = $this->createRepositories();
        $entityManager = $this->createEntityManagerMock();
        $this->wirePersistCallbacks($entityManager, $repos['domains'], $repos['evidence'], $repos['findings'], $repos['retestRuns']);

        $domain = new Domain();
        $domain->setHostname('example.com');
        $domain->setScheme('https');
        $domain->setAuthorized(true);
        $entityManager->persist($domain);

        $verified = new Finding();
        $verified->setDomain($domain);
        $verified->setTitle('Verified');
        $verified->setType(self::DEFAULT_FINDING_TYPE);
        $verified->setSeverity('medium');
        $verified->setStatus('verified');
        $verified->setUrl('https://example.com/verified?q=test');
        $verified->setMethod('GET');
        $verified->setSubmittedAt(new \DateTimeImmutable('-1 day'));
        $entityManager->persist($verified);

        $new = new Finding();
        $new->setDomain($domain);
        $new->setTitle('New');
        $new->setType(self::DEFAULT_FINDING_TYPE);
        $new->setSeverity('medium');
        $new->setStatus('new');
        $new->setUrl('https://example.com/new?q=test');
        $new->setMethod('GET');
        $new->setSubmittedAt(new \DateTimeImmutable('-2 days'));
        $entityManager->persist($new);

        $reviewService = new ReviewService(
            $repos['findings'],
            new RetestService(
                $entityManager,
                $repos['retestRuns'],
                new ReviewBrowserTransportStub([
                    RetestResult::STILL_VULNERABLE,
                    RetestResult::STILL_VULNERABLE,
                ]),
                new ValidationService($this->createValidator()),
                $this->storage,
                new \App\Service\RecheckPolicy(),
            ),
            new ReviewBrowserTransportStub([
                RetestResult::STILL_VULNERABLE,
                RetestResult::STILL_VULNERABLE,
            ]),
            $entityManager,
        );

        $targets = $reviewService->getPendingFindings();

        self::assertSame('new', $targets[0]->getStatus());
        self::assertSame('verified', $targets[1]->getStatus());
    }
}
