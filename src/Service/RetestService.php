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
        private readonly ?WorkerFailure $failures = null,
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
        bool $recordWorkerFailure = false,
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

        if ($dryRun) {
            $run = $this->newRun($finding);
            $run->setFinishedAt(new \DateTimeImmutable());
            $run->setResult(RetestResult::INCONCLUSIVE);
            return $run;
        }

        $capturedPayload = $finding->getPayload();
        $capturedEvidence = $finding->getExpectedEvidence();
        $context = $this->captureContext($finding);
        if (($blocked = $this->rejectInvalidTarget($finding, $context)) !== null) {
            return $blocked;
        }
        $run = $this->newRun($finding);
        try {
            $result = $this->browserRetestClient->retest(new BrowserRetestRequest(
                url: $context['active_poc_url'],
                expectedEvidence: $context['expected_evidence'],
                timeoutMs: $timeoutMs,
                screenshot: $screenshot,
                headless: $headless,
                browser: $browser,
            ));
        } catch (\Throwable $error) {
            if (!$recordWorkerFailure || $this->failures === null) {
                throw $error;
            }
            $result = new RetestResultData(RetestResult::ERROR, errorMessage: $this->failures->record('Run browser recheck', $error));
        }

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
        $run = $this->newRun($finding);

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

    private function newRun(Finding $finding): RetestRun
    {
        return (new RetestRun())
            ->setFinding($finding)
            ->setMode(RetestMode::BROWSER)
            ->setResult(RetestResult::PENDING)
            ->setStartedAt(new \DateTimeImmutable());
    }

    /** Stop an invalid legacy target with a durable diagnostic, without treating it as a browser observation. */
    public function rejectInvalidTarget(Finding $finding, array $context): ?RetestRun
    {
        try {
            $this->validation->assertFindingBrowserUrl($context['active_poc_url'], $context['domain_hostname']);
        } catch (FindingFormException $error) {
            $run = $this->newRun($finding);
            $this->applyResult($run, $finding, new RetestResultData(RetestResult::ERROR, errorMessage: $error->getMessage()),
                false, true, $context['active_poc_url'], $context['poc_revision'], $context, invalidTarget: true);
            return $run;
        }

        return null;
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
            'fixed_review_observation_id' => $finding->getFixedReviewObservationId(),
            'expected_evidence' => $finding->getExpectedEvidence(),
            'expected_marker_revision' => $finding->getExpectedMarkerRevision(),
            'active_poc_url' => $finding->getPocUrl(),
            'domain_hostname' => $finding->getDomain()->getHostname(),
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
        bool $invalidTarget = false,
    ): void {
        $markerRevision = $expectedFindingContext['expected_marker_revision'] ?? $finding->getExpectedMarkerRevision();
        $connection = $this->entityManager->getConnection();
        $managed = $this->entityManager->contains($finding);
        $ownsTransaction = $managed && !$connection->isTransactionActive();
        $storedPath = null;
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
                $expectedPocUrl, $expectedPocRevision, $markerRevision, $expectedFindingContext, $recovery, $invalidTarget, $storedPath);
            if ($ownsTransaction) {
                $connection->commit();
            }
        } catch (\Throwable $error) {
            try {
                if ($ownsTransaction && $connection->isTransactionActive()) {
                    $connection->rollBack();
                }
            } catch (\Throwable $rollbackError) {
                $this->failures?->record('Roll back failed retest', $rollbackError);
            }
            $this->cleanUpRolledBackScreenshot($storedPath);
            throw $error;
        }
    }

    /** Call after the transaction that owns the retest has rolled back. */
    public function cleanUpRolledBackScreenshot(?string $path): void
    {
        if ($path === null) return;
        try {
            $db = $this->entityManager->getConnection();
            // A failed commit may already have persisted the screenshot.
            if ($db->fetchOne('SELECT 1 FROM retest_run WHERE screenshot_path = ? LIMIT 1', [$path]) === false
                && $db->fetchOne('SELECT 1 FROM evidence WHERE file_path = ? LIMIT 1', [$path]) === false) {
                $this->storage->deleteFile($path);
            }
        } catch (\Throwable $error) {
            $this->failures?->record('Clean up failed retest screenshot', $error);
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
        int $markerRevision,
        ?array $expectedFindingContext,
        bool $recovery,
        bool $invalidTarget,
        ?string &$storedPath,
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
        $normalizer = new FindingProblemCauseNormalizer();
        $fallback = 'Die technische Prüfung konnte nicht abgeschlossen werden.';
        $run->setErrorMessage($invalidTarget || $result->errorMessage === null || WorkerFailure::reference($result->errorMessage) !== null ? $result->errorMessage
            : $normalizer->safeMessage($result->errorMessage, $fallback, $result->httpStatus));
        $stalePoc = $finding->getPocUrl() !== $expectedPocUrl || $finding->getPocRevision() !== $expectedPocRevision;
        $staleContext = $finding->getExpectedMarkerRevision() !== $markerRevision
            || ($expectedFindingContext !== null && $this->captureContext($finding) !== $expectedFindingContext);
        $connection = $this->entityManager->getConnection();
        $deferred = !$recovery && ReviewDispositionService::isDeferred($connection, $finding->getId());
        $blocked = !$recovery && !(new FindingWorkPolicy($connection))->checksAllowed($finding);
        // Browser logs and page/response excerpts can contain secrets. Keep
        // proof events and structured capture details without the raw logs.
        // Server-owned transition/review markers are never taken from the worker.
        $raw = BrowserDiagnostics::details($result->raw) + array_intersect_key($result->raw, ['dialogEvents' => true, 'hookedDialogEvents' => true]);
        unset($raw['inconclusiveTransition'], $raw['reviewResult']);
        if ($invalidTarget) {
            $raw['invalidTarget'] = true;
        }
        $run->setRawResult(array_merge($raw, [
            // Only a context pinned before dispatch is trusted; a worker cannot supply it.
            'proofContext' => is_array($expectedFindingContext['proofContext'] ?? null) ? $expectedFindingContext['proofContext'] : null,
            'screenshotRequested' => $screenshot,
            'pocUrl' => $expectedPocUrl,
            'pocRevision' => $expectedPocRevision,
            'expectedMarkerRevision' => $markerRevision,
            'stalePoc' => $stalePoc,
            'staleFindingContext' => $staleContext || $deferred || $blocked,
            'recovery' => $recovery,
        ]));
        $finishedAt = new \DateTimeImmutable();
        $run->setFinishedAt($finishedAt);

        $stale = $stalePoc || $staleContext || $deferred || $blocked;
        if ($invalidTarget && !$stale) {
            $finding->setNextDueAt(null);
        }
        if ($stale || $invalidTarget) {
            // Keep the diagnostic without updating the last browser verification.
            $this->entityManager->persist($run);
            $this->entityManager->flush();
            return;
        }

        if ($result->screenshotBase64 !== null && $result->screenshotBase64 !== '') {
            $this->storeScreenshot($finding, $run, $result->screenshotBase64, $storedPath);
            $run->setScreenshotPath($storedPath);
        }

        if ($result->dialogText !== null && $result->dialogText !== '') {
            $this->storeAlertTextEvidence($finding, $result->dialogText);
        }

        if (!$recovery) {
            $finding->setLastRetestedAt($finishedAt);
        }

        if (!$noStatusUpdate && !$recovery && !$finding->isDiscarded()) {
            if ($result->result === RetestResult::INCONCLUSIVE) {
                $this->applyInconclusiveTransition($finding, $run);
            } elseif (!$finding->hasProtectedAssessment() && $finding->getFixedReviewDueAt() === null) {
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

    /** Apply once to the effective inconclusive result, under the observation's write lock. */
    public function applyInconclusiveTransition(Finding $finding, RetestRun $run, array $batchIds = []): void
    {
        if ($finding->getFixedReviewDueAt() !== null || $finding->getManualAssessment() === ManualAssessment::FIXED
            || $finding->getReviewState() === ReviewState::CONFIRMED_FIXED) {
            return;
        }

        $status = $finding->getStatus();
        $manualConfirmation = $finding->getManualAssessment() === ManualAssessment::CONFIRMED;
        if ($manualConfirmation && $this->browserResultAtConfirmation($finding) === RetestResult::INCONCLUSIVE) {
            // The existing review notice queues the new observation against the retained judgment.
            $run->setRawResult(array_replace($run->getRawResult(), ['inconclusiveTransition' => ['previousStatus' => $status, 'decision' => RetestReviewState::MANUAL_REVIEW]]));
            return;
        }
        if ($status !== FindingStatus::FIXED && ($manualConfirmation || $status === FindingStatus::VERIFIED
            || (PocObservation::latestBrowserDecision($this->entityManager->getConnection(), $finding, $batchIds)['result'] ?? null) === RetestResult::STILL_VULNERABLE)) {
            $dueAt = $this->recheckPolicy->fixedReviewDueAt($run->getFinishedAt());
            $run->setRawResult(array_replace($run->getRawResult(), ['inconclusiveTransition' => [
                'decision' => RetestReviewState::FIXED,
                'previousStatus' => $status,
                'previousReviewState' => $finding->getReviewState(),
                'previousManualAssessment' => $finding->getManualAssessment(),
                'previousAssessedAt' => $finding->getAssessedAt()?->format(DATE_ATOM),
                'reviewDueAt' => $dueAt->format(DATE_ATOM),
            ]]));
            $finding->markFixedAfterInconclusiveRetest($dueAt, $run->getId());
            $finding->setNextDueAt(null);
            return;
        }

        if (!$finding->hasProtectedAssessment()) {
            $finding->setReviewState(ReviewState::MANUAL_CHECKING);
        }
    }

    private function browserResultAtConfirmation(Finding $finding): ?string
    {
        $connection = $this->entityManager->getConnection();
        $decision = $connection->fetchAssociative(
            "SELECT a.* FROM finding_assessment a
             WHERE a.finding_id = ? AND a.source = 'manual' AND a.assessment = 'confirmed' AND a.assessed_at = ?
               AND ".AssessmentHistoryProjection::activeSql($connection).' ORDER BY a.rowid DESC LIMIT 1',
            [$finding->getId(), $finding->getAssessedAt()?->format('Y-m-d H:i:s')],
        );
        $states = json_decode($decision['known_observation_states'] ?? '{}', true, flags: JSON_THROW_ON_ERROR);
        if (isset($states[PocObservation::AUTOMATIC_DECISION_KEY])) {
            return json_decode($states[PocObservation::AUTOMATIC_DECISION_KEY], true, flags: JSON_THROW_ON_ERROR)['result'] ?? null;
        }

        // Older decisions kept only the IDs known at confirmation. Those IDs
        // remain the boundary even after the active PoC has changed.
        $browserResult = PocObservation::browserResultSql();
        $assessedAt = $finding->getAssessedAt()?->format('Y-m-d H:i:s');
        $boundary = $decision === false ? 'latest.finished_at < ?' : '(latest.id = ? OR latest.id IN (SELECT value FROM json_each(?)))';
        $parameters = $decision === false ? [$assessedAt] : [$decision['observation_id'], $decision['known_observation_ids']];
        if ($connection->fetchOne("SELECT 1 FROM sqlite_master WHERE name = 'finding_poc_revision'")) {
            // Known observations break same-second ties. Revisions saved
            // strictly before the judgment rule out runs from older PoCs.
            $boundary .= " AND COALESCE(json_extract(CASE WHEN json_valid(latest.raw_result) THEN latest.raw_result ELSE '{}' END, '$.pocRevision'), 0)
                >= COALESCE((SELECT MAX(p.revision) FROM finding_poc_revision p WHERE p.finding_id = latest.finding_id AND p.changed_at < ?), 0)";
            $parameters[] = $assessedAt;
        }
        $result = $connection->fetchOne(
            "SELECT $browserResult FROM retest_run latest
             WHERE latest.finding_id = ? AND latest.mode = 'browser' AND latest.finished_at IS NOT NULL
               AND $browserResult IN ('still_vulnerable', 'fixed', 'inconclusive') AND ".PocObservation::validSql()
            .' AND '.$boundary.' ORDER BY latest.finished_at DESC, latest.rowid DESC LIMIT 1',
            [$finding->getId(), ...$parameters],
        );

        return is_string($result) ? $result : null;
    }

    private function storeScreenshot(Finding $finding, RetestRun $run, string $base64, ?string &$storedPath): void
    {
        $binary = base64_decode($base64, true);
        if ($binary === false) {
            throw new \RuntimeException('Browser worker returned an invalid screenshot payload.');
        }

        $stored = $this->storage->storeContents($finding, $binary, 'retest-'.$run->getId().'.png');
        $storedPath = $stored->relativePath;

        $evidence = new Evidence();
        $evidence->setFinding($finding);
        $evidence->setKind(EvidenceKind::SCREENSHOT);
        $evidence->setFilePath($storedPath);
        $evidence->setSha256($stored->sha256);
        $this->entityManager->persist($evidence);
    }

    private function storeAlertTextEvidence(Finding $finding, string $text): void
    {
        $evidence = new Evidence();
        $evidence->setFinding($finding);
        $evidence->setKind(EvidenceKind::ALERT_TEXT);
        $evidence->setValue($text);
        $this->entityManager->persist($evidence);
    }
}
