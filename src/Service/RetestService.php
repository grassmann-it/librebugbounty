<?php

namespace App\Service;

use App\Dto\BrowserRetestRequest;
use App\Dto\RetestResultData;
use App\Entity\Evidence;
use App\Entity\Finding;
use App\Entity\RetestRun;
use App\Pipeline\FindingState\RetestReviewState;
use App\Repository\RetestRunRepository;
use App\Value\EvidenceKind;
use App\Value\FindingStatus;
use App\Value\ManualAssessment;
use App\Value\RetestMode;
use App\Value\RetestResult;
use App\Value\ReviewState;
use Doctrine\ORM\EntityManagerInterface;

final class RetestService
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly RetestRunRepository $retestRuns,
        private readonly BrowserRetestClientInterface $browserRetestClient,
        private readonly ValidationService $validation,
        private readonly EvidenceStorageInterface $storage,
        private readonly RecheckPolicy $recheckPolicy,
        private readonly ?CribrumProcessingService $cribrum = null,
        private readonly ?ReportProjectionService $reportProjection = null,
    ) {
    }

    public function retest(
        Finding $finding,
        bool $screenshot = false,
        int $timeoutMs = 120000,
        bool $dryRun = false,
        bool $noStatusUpdate = false,
        bool $headless = true,
        string $browser = 'chromium',
    ): RetestRun {
        if ($this->entityManager->contains($finding)) {
            $this->entityManager->refresh($finding);
        }
        if ($finding->isDiscarded()) {
            throw new \LogicException('Discarded findings are ignored.');
        }
        (new FindingWorkPolicy($this->entityManager->getConnection()))->assertChecksAllowed($finding);
        if (ReviewDispositionService::isDeferred($this->entityManager->getConnection(), $finding->getId())) {
            throw new FindingFormException('Zurückgestellte Fälle werden nur zum gewählten Termin erneut geprüft.');
        }

        $this->validation->assertRetestMode(RetestMode::BROWSER);

        $run = new RetestRun();
        $run->setFinding($finding);
        $run->setMode(RetestMode::BROWSER);
        $run->setResult(RetestResult::PENDING);
        $run->setStartedAt(new \DateTimeImmutable());

        if ($dryRun) {
            $run->setFinishedAt(new \DateTimeImmutable());
            $run->setResult(RetestResult::INCONCLUSIVE);
            return $run;
        }

        $capturedPayload = $finding->getPayload();
        $capturedEvidence = $finding->getExpectedEvidence();
        $context = $this->captureContext($finding);
        $result = $this->browserRetestClient->retest(new BrowserRetestRequest(
            url: $context['active_poc_url'],
            expectedEvidence: $context['expected_evidence'],
            timeoutMs: $timeoutMs,
            screenshot: $screenshot,
            headless: $headless,
            browser: $browser,
        ));

        $this->applyResult($run, $finding, $result, $screenshot, $noStatusUpdate, $context['active_poc_url'], $context['poc_revision'], $context);
        $this->processCribrum($finding, $result, $run, $context['active_poc_url'], $context['poc_revision'], $capturedPayload, $capturedEvidence);
        $this->reportProjection?->refresh($finding);

        return $run;
    }

    public function recordBrowserResult(
        Finding $finding,
        RetestResultData $result,
        bool $screenshot = false,
        bool $noStatusUpdate = false,
        ?string $expectedPocUrl = null,
        ?int $expectedPocRevision = null,
        ?array $expectedFindingContext = null,
        bool $recovery = false,
    ): RetestRun {
        $run = new RetestRun();
        $run->setFinding($finding);
        $run->setMode(RetestMode::BROWSER);
        $run->setResult(RetestResult::PENDING);
        $run->setStartedAt(new \DateTimeImmutable());

        $this->applyResult($run, $finding, $result, $screenshot, $noStatusUpdate,
            $expectedPocUrl ?? $finding->getPocUrl(), $expectedPocRevision ?? $finding->getPocRevision(),
            $expectedFindingContext, $recovery);
        $this->processCribrum(
            $finding,
            $result,
            $run,
            $expectedPocUrl ?? $finding->getPocUrl(),
            $expectedPocRevision ?? $finding->getPocRevision(),
            $finding->getPayload(),
            $finding->getExpectedEvidence(),
        );
        $this->reportProjection?->refresh($finding);

        return $run;
    }


    private function processCribrum(Finding $finding, RetestResultData $result, RetestRun $run, string $expectedPocUrl, int $expectedPocRevision, ?string $payload = null, ?string $expectedEvidence = null): void
    {
        $raw = $run->getRawResult();
        if (($raw['stalePoc'] ?? true) || ($raw['staleFindingContext'] ?? true)) {
            return;
        }
        $this->cribrum?->process(
            $finding,
            $result->observation,
            null,
            $run->getId(),
            $expectedPocRevision,
            $expectedPocUrl,
            $payload,
            $expectedEvidence,
            $result->dialogText !== null && $result->dialogText !== '',
            $result->dialogText,
            $raw['proofContext']['requestContextSha256'] ?? null,
        );
    }

    /** The browser result is valid only for this exact URL, marker and assessment. */
    public function captureContext(Finding $finding): array
    {
        $connection = $this->entityManager->getConnection();
        $disposition = ReviewDispositionService::available($connection)
            ? $connection->fetchAssociative('SELECT revision, state FROM finding_review_disposition WHERE finding_id = ?', [$finding->getId()])
            : false;

        return [
            'id' => $finding->getId(),
            'proofContext' => WorkerProofResolver::captureContext($finding),
            'status' => $finding->getStatus(),
            'review_state' => $finding->getReviewState(),
            'manual_assessment' => $finding->getManualAssessment(),
            'assessed_at' => $finding->getAssessedAt()?->format(DATE_ATOM),
            'assessment_history_id' => $this->entityManager->getConnection()->fetchOne('SELECT id FROM finding_assessment WHERE finding_id = ? ORDER BY rowid DESC LIMIT 1', [$finding->getId()]),
            'fixed_review_due_at' => $finding->getFixedReviewDueAt()?->format(DATE_ATOM),
            'expected_evidence' => $finding->getExpectedEvidence(),
            'active_poc_url' => $finding->getPocUrl(),
            'poc_revision' => $finding->getPocRevision(),
            // The revision detects defer → resume even when the case returns
            // to the same visible state while this browser request is running.
            'review_disposition' => $disposition === false ? null : [
                'revision' => (int) $disposition['revision'], 'state' => $disposition['state'],
            ],
        ];
    }

    private function applyResult(
        RetestRun $run,
        Finding $finding,
        RetestResultData $result,
        bool $screenshot,
        bool $noStatusUpdate,
        string $expectedPocUrl,
        int $expectedPocRevision,
        ?array $expectedFindingContext = null,
        bool $recovery = false,
    ): void {
        $connection = $this->entityManager->getConnection();
        $managed = $this->entityManager->contains($finding);
        $ownsTransaction = $managed && !$connection->isTransactionActive();
        if ($ownsTransaction) {
            $connection->beginTransaction();
        }
        try {
            // Acquire the writer before reading the binding. A PoC update cannot
            // interleave between the refresh and committing this observation.
            if ($managed) {
                $connection->executeStatement('UPDATE finding SET id = id WHERE id = ?', [$finding->getId()]);
            }
            $this->applyLockedResult($run, $finding, $result, $screenshot, $noStatusUpdate,
                $expectedPocUrl, $expectedPocRevision, $expectedFindingContext, $recovery);
            if ($ownsTransaction) {
                $connection->commit();
            }
        } catch (\Throwable $error) {
            if ($ownsTransaction && $connection->isTransactionActive()) {
                $connection->rollBack();
            }
            throw $error;
        }
    }

    private function applyLockedResult(
        RetestRun $run,
        Finding $finding,
        RetestResultData $result,
        bool $screenshot,
        bool $noStatusUpdate,
        string $expectedPocUrl,
        int $expectedPocRevision,
        ?array $expectedFindingContext,
        bool $recovery,
    ): void {
        // Browser work may finish after another request has assessed this case.
        // Reload its current assessment before applying the received observation.
        if ($this->entityManager->contains($finding)) {
            $this->entityManager->refresh($finding);
        }

        $run->setResult($result->result);
        $run->setHttpStatus($result->httpStatus);
        $run->setFinalUrl($result->finalUrl);
        $run->setObservedEvidence($result->observedEvidence ?? $result->dialogText);
        $run->setErrorMessage($result->errorMessage);
        $stalePoc = $finding->getPocUrl() !== $expectedPocUrl || $finding->getPocRevision() !== $expectedPocRevision;
        $staleContext = $expectedFindingContext !== null && $this->captureContext($finding) !== $expectedFindingContext;
        $connection = $this->entityManager->getConnection();
        $deferred = !$recovery && ReviewDispositionService::isDeferred($connection, $finding->getId());
        $blocked = !$recovery && !(new FindingWorkPolicy($connection))->checksAllowed($finding);
        $raw = $result->raw;
        unset($raw['inconclusiveTransition']);
        $run->setRawResult(array_merge($raw, [
            // Only a context pinned before dispatch is trusted; a worker cannot supply it.
            'proofContext' => is_array($expectedFindingContext['proofContext'] ?? null) ? $expectedFindingContext['proofContext'] : null,
            'screenshotRequested' => $screenshot,
            'pocUrl' => $expectedPocUrl,
            'pocRevision' => $expectedPocRevision,
            'stalePoc' => $stalePoc,
            'staleFindingContext' => $staleContext || $deferred || $blocked,
            'recovery' => $recovery,
        ]));
        $finishedAt = new \DateTimeImmutable();
        $run->setFinishedAt($finishedAt);

        if ($stalePoc || $staleContext || $deferred || $blocked) {
            // Keep an auditable historical result without presenting its proof
            // or scheduling information as a check of the current PoC.
            $this->entityManager->persist($run);
            $this->entityManager->flush();
            return;
        }

        if ($result->screenshotBase64 !== null && $result->screenshotBase64 !== '') {
            $screenshotPath = $this->storeScreenshot($finding, $run, $result->screenshotBase64);
            $run->setScreenshotPath($screenshotPath);
        }

        if ($result->dialogText !== null && $result->dialogText !== '') {
            $this->storeAlertTextEvidence($finding, $result->dialogText);
        }

        if (!$recovery) {
            $finding->setLastRetestedAt($finishedAt);
        }

        if (!$noStatusUpdate && !$recovery && !$finding->isDiscarded()) {
            if ($result->result === RetestResult::INCONCLUSIVE) {
                $this->applyInconclusiveTransition($finding, $run, $finishedAt);
            } elseif (!$finding->hasProtectedAssessment()) {
                if ($result->result === RetestResult::FIXED) {
                    $finding->setStatus(FindingStatus::FIXED);
                } elseif ($result->result === RetestResult::STILL_VULNERABLE
                    && in_array($finding->getStatus(), [FindingStatus::NEW, FindingStatus::FIXED], true)) {
                    $finding->setStatus(FindingStatus::VERIFIED);
                }
            }
        }

        if (!$recovery) {
            $finding->setNextDueAt($this->recheckPolicy->nextDueAfter($finding, $result->result, $finishedAt));
        }

        $this->entityManager->persist($run);
        $this->entityManager->flush();
    }

    private function applyInconclusiveTransition(Finding $finding, RetestRun $run, \DateTimeImmutable $finishedAt): void
    {
        if ($finding->getFixedReviewDueAt() !== null || $finding->getManualAssessment() === ManualAssessment::FIXED
            || $finding->getReviewState() === ReviewState::CONFIRMED_FIXED) {
            return;
        }

        $status = $finding->getStatus();
        $manualConfirmation = $finding->getManualAssessment() === ManualAssessment::CONFIRMED;
        if ($manualConfirmation && $this->precedingBrowserResult($finding, beforeConfirmation: true) === RetestResult::INCONCLUSIVE) {
            // The existing review notice queues the new observation against the retained judgment.
            $run->setRawResult(array_replace($run->getRawResult(), ['inconclusiveTransition' => ['previousStatus' => $status, 'decision' => RetestReviewState::MANUAL_REVIEW]]));
            return;
        }
        if ($status !== FindingStatus::FIXED && ($manualConfirmation || $status === FindingStatus::VERIFIED
            || $this->precedingBrowserResult($finding) === RetestResult::STILL_VULNERABLE)) {
            $dueAt = $this->recheckPolicy->fixedReviewDueAt($finishedAt);
            $run->setRawResult(array_replace($run->getRawResult(), ['inconclusiveTransition' => [
                'decision' => RetestReviewState::FIXED,
                'previousStatus' => $status,
                'previousReviewState' => $finding->getReviewState(),
                'previousManualAssessment' => $finding->getManualAssessment(),
                'previousAssessedAt' => $finding->getAssessedAt()?->format(DATE_ATOM),
                'reviewDueAt' => $dueAt->format(DATE_ATOM),
            ]]));
            $finding->markFixedAfterInconclusiveRetest($dueAt);
            return;
        }

        if (!$finding->hasProtectedAssessment()) {
            $finding->setReviewState(ReviewState::MANUAL_CHECKING);
        }
    }

    private function precedingBrowserResult(Finding $finding, bool $beforeConfirmation = false): ?string
    {
        $connection = $this->entityManager->getConnection();
        $join = '';
        $boundary = '';
        if ($beforeConfirmation) {
            // Known IDs capture the observations that preceded the judgment,
            // even when SQLite stores both actions in the same second.
            $join = " LEFT JOIN finding_assessment a ON a.id = (
                SELECT decision.id FROM finding_assessment decision
                WHERE decision.finding_id = f.id AND decision.source = 'manual'
                  AND decision.assessment = f.manual_assessment AND decision.assessed_at = f.assessed_at
                  AND ".AssessmentHistoryProjection::activeSql($connection, 'decision')."
                ORDER BY decision.rowid DESC LIMIT 1
            )";
            $boundary = " AND (
                latest.id = a.observation_id
                OR latest.id IN (SELECT value FROM json_each(a.known_observation_ids))
                OR (a.id IS NULL AND latest.finished_at < f.assessed_at)
            )";
        }
        $result = $connection->fetchOne(
            "SELECT latest.result FROM retest_run latest INNER JOIN finding f ON f.id = latest.finding_id".$join
            ." WHERE f.id = ? AND latest.mode = 'browser' AND latest.finished_at IS NOT NULL
                AND latest.result IN ('still_vulnerable', 'fixed', 'inconclusive') AND "
            .PocObservation::currentSql($connection).$boundary.' ORDER BY latest.finished_at DESC, latest.rowid DESC LIMIT 1',
            [$finding->getId()],
        );

        return is_string($result) ? $result : null;
    }

    private function storeScreenshot(Finding $finding, RetestRun $run, string $base64): string
    {
        $binary = base64_decode($base64, true);
        if ($binary === false) {
            throw new \RuntimeException('Browser worker returned an invalid screenshot payload.');
        }

        $stored = $this->storage->storeContents($finding, $binary, 'retest-'.$run->getId().'.png');
        $path = $stored->relativePath;

        $evidence = new Evidence();
        $evidence->setFinding($finding);
        $evidence->setKind(EvidenceKind::SCREENSHOT);
        $evidence->setFilePath($path);
        $evidence->setSha256($stored->sha256);
        $this->entityManager->persist($evidence);
        $this->entityManager->flush();

        return $path;
    }

    private function storeAlertTextEvidence(Finding $finding, string $text): void
    {
        $evidence = new Evidence();
        $evidence->setFinding($finding);
        $evidence->setKind(EvidenceKind::ALERT_TEXT);
        $evidence->setValue($text);
        $this->entityManager->persist($evidence);
        $this->entityManager->flush();
    }
}
