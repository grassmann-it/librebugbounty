<?php

namespace App\Service;

use App\Dto\RetestResultData;
use App\Entity\Finding;
use App\Entity\RetestRun;
use App\Repository\FindingRepository;
use App\Value\FindingStatus;
use App\Value\RetestResult;
use App\Value\ReviewState;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

final class ReviewService
{
    public function __construct(
        private readonly FindingRepository $findings,
        private readonly RetestService $retestService,
        private readonly BrowserRetestTransportInterface $browserRetestTransport,
        private readonly EntityManagerInterface $entityManager,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * @return list<Finding>
     */
    public function getPendingFindings(int $limit = PHP_INT_MAX): array
    {
        $targets = [];
        $ordered = $this->findings->findAllOrdered($limit);
        foreach ($ordered as $index => $finding) {
            if ($this->shouldReview($finding)) {
                $targets[] = ['finding' => $finding, 'index' => $index];
            }
        }

        usort($targets, static function (array $left, array $right): int {
            $leftPriority = self::reviewPriority($left['finding']);
            $rightPriority = self::reviewPriority($right['finding']);

            return $leftPriority <=> $rightPriority ?: $left['index'] <=> $right['index'];
        });

        return array_values(array_map(static fn (array $row): Finding => $row['finding'], $targets));
    }

    public function scan(int $limit = PHP_INT_MAX): int
    {
        $processed = 0;

        foreach ($this->getPendingFindings($limit) as $finding) {
            $this->reviewFinding($finding);
            $processed++;
        }

        return $processed;
    }

    private function shouldReview(Finding $finding): bool
    {
        if ($finding->isDiscarded() || ReviewDispositionService::isDeferred($this->entityManager->getConnection(), $finding->getId())
            || !(new FindingWorkPolicy($this->entityManager->getConnection()))->checksAllowed($finding)) {
            return false;
        }

        if ($finding->getFixedReviewDueAt() !== null
            || in_array($finding->getReviewState(), [ReviewState::MANUAL_CHECKING, ReviewState::CONFIRMED_FIXED], true)) {
            return false;
        }

        return true;
    }

    private static function reviewPriority(Finding $finding): int
    {
        return match ($finding->getStatus()) {
            FindingStatus::NEW => 0,
            FindingStatus::VERIFIED => 1,
            FindingStatus::REPORTED => 2,
            FindingStatus::FIXED => 3,
            default => 4,
        };
    }

    /** @return array<string, RetestRun> Runs keyed by browser. */
    public function reviewFinding(
        Finding $finding,
        int $timeoutMs = 45000,
        bool $captureScreenshots = false,
        bool $headless = true,
    ): array
    {
        if ($this->entityManager->contains($finding)) {
            $this->entityManager->refresh($finding);
        }
        if ($finding->isDiscarded() || ReviewDispositionService::isDeferred($this->entityManager->getConnection(), $finding->getId())) {
            return [];
        }
        (new FindingWorkPolicy($this->entityManager->getConnection()))->assertChecksAllowed($finding);

        $context = $this->retestService->captureContext($finding);
        if (($blocked = $this->retestService->rejectInvalidTarget($finding, $context)) !== null) {
            return ['chromium' => $blocked];
        }
        $chromiumRequest = new \App\Dto\BrowserRetestRequest(
            url: $context['active_poc_url'],
            expectedEvidence: $finding->getExpectedEvidence(),
            timeoutMs: $timeoutMs,
            screenshot: $captureScreenshots,
            headless: $headless,
            browser: 'chromium',
        );
        $firefoxRequest = new \App\Dto\BrowserRetestRequest(
            url: $context['active_poc_url'],
            expectedEvidence: $finding->getExpectedEvidence(),
            timeoutMs: $timeoutMs,
            screenshot: $captureScreenshots,
            headless: $headless,
            browser: 'firefox',
        );

        $chromium = $this->retestBrowser($chromiumRequest);
        $firefox = $this->retestBrowser($firefoxRequest);

        $connection = $this->entityManager->getConnection();
        $managed = $this->entityManager->contains($finding);
        $ownsTransaction = $managed && !$connection->isTransactionActive();
        $chromiumRun = $firefoxRun = null;
        if ($ownsTransaction) {
            $connection->beginTransaction();
        }
        try {
            if ($managed) {
                $connection->executeStatement('UPDATE finding SET id = id WHERE id = ?', [$finding->getId()]);
            }
            $chromiumRun = $this->retestService->recordBrowserResult($finding, $chromium, $captureScreenshots, true,
                $context['active_poc_url'], $context['poc_revision'], $context);
            $firefoxRun = $this->retestService->recordBrowserResult($finding, $firefox, $captureScreenshots, true,
                $context['active_poc_url'], $context['poc_revision'], $context);
            $this->applyResults($finding, $chromiumRun, $firefoxRun, $context);
            if ($ownsTransaction) {
                $connection->commit();
            }

            return ['chromium' => $chromiumRun, 'firefox' => $firefoxRun];
        } catch (\Throwable $error) {
            if ($ownsTransaction) {
                if ($connection->isTransactionActive()) {
                    $connection->rollBack();
                }
                $this->retestService->cleanUpRolledBackScreenshot($chromiumRun?->getScreenshotPath());
                $this->retestService->cleanUpRolledBackScreenshot($firefoxRun?->getScreenshotPath());
            }
            throw $error;
        }
    }

    private function applyResults(Finding $finding, RetestRun $chromiumRun, RetestRun $firefoxRun, array $context): void
    {
        if (($chromiumRun->getRawResult()['stalePoc'] ?? false) || ($chromiumRun->getRawResult()['staleFindingContext'] ?? false)
            || ($firefoxRun->getRawResult()['stalePoc'] ?? false) || ($firefoxRun->getRawResult()['staleFindingContext'] ?? false)
            || $this->retestService->captureContext($finding) !== $context || $finding->isDiscarded()) {
            return;
        }

        $results = [$chromiumRun->getResult(), $firefoxRun->getResult()];
        $result = match (true) {
            in_array(RetestResult::STILL_VULNERABLE, $results, true) => RetestResult::STILL_VULNERABLE,
            in_array(RetestResult::FIXED, $results, true) => RetestResult::FIXED,
            $results === [RetestResult::INCONCLUSIVE, RetestResult::INCONCLUSIVE] => RetestResult::INCONCLUSIVE,
            default => RetestResult::ERROR,
        };
        $chromiumRun->setRawResult(array_replace($chromiumRun->getRawResult(), ['reviewResult' => $result]));
        $firefoxRun->setRawResult(array_replace($firefoxRun->getRawResult(), ['reviewResult' => $result]));
        if ($result === RetestResult::INCONCLUSIVE) {
            $this->retestService->applyInconclusiveTransition($finding, $firefoxRun, [$chromiumRun->getId(), $firefoxRun->getId()]);
            $this->entityManager->flush();
            return;
        }
        if ($finding->getReviewState() === ReviewState::MANUAL_CHECKING
            || $finding->hasProtectedAssessment() || $finding->getFixedReviewDueAt() !== null) {
            $this->entityManager->flush();
            return;
        }

        $hasStillVulnerable = $result === RetestResult::STILL_VULNERABLE;
        $hasFixed = $result === RetestResult::FIXED;
        $wasFixed = $finding->getStatus() === FindingStatus::FIXED;

        if ($hasStillVulnerable) {
            $finding->setStatus(FindingStatus::VERIFIED);
        } elseif ($hasFixed) {
            $finding->setStatus(FindingStatus::FIXED);
        }

        if (($wasFixed && $hasStillVulnerable)
            || array_intersect($results, [RetestResult::FIXED, RetestResult::INCONCLUSIVE, RetestResult::ERROR]) !== []) {
            $finding->setReviewState(ReviewState::MANUAL_CHECKING);
        } else {
            $finding->setReviewState(null);
        }

        $this->entityManager->flush();
    }

    private function retestBrowser(\App\Dto\BrowserRetestRequest $request): RetestResultData
    {
        try {
            $response = $this->browserRetestTransport->request($request);

            return $this->browserRetestTransport->decode($response);
        } catch (\Throwable $error) {
            $message = (new FindingProblemCauseNormalizer())->safeMessage($error->getMessage(), 'Die technische Prüfung konnte nicht abgeschlossen werden.');
            $this->logger?->error('Review browser check failed: {reason}', ['reason' => $message, 'exceptionClass' => $error::class]);

            return new RetestResultData(
                result: RetestResult::ERROR,
                errorMessage: $message,
                raw: [
                    'browser' => $request->browser,
                    'exceptionClass' => $error::class,
                ],
            );
        }
    }
}
