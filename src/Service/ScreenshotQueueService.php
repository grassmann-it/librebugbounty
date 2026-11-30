<?php

namespace App\Service;

use App\Dto\BrowserScreenshotRequest;
use App\Dto\ScreenshotEnqueueResult;
use App\Entity\Evidence;
use App\Entity\Finding;
use App\Entity\ScreenshotJob;
use App\Exception\BrowserScreenshotCaptureException;
use App\Repository\ScreenshotJobRepository;
use App\Value\EvidenceKind;
use App\Value\ScreenshotJobStatus;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;

final class ScreenshotQueueService implements ScreenshotEnqueuerInterface
{
    public function __construct(
        private readonly ManagerRegistry $doctrine,
        private readonly BrowserScreenshotClientInterface $client,
        private readonly EvidenceStorageInterface $storage,
        private readonly SettingsService $settings,
        private readonly ScreenshotOperationLock $operationLock,
        private readonly ValidationService $validation,
        private readonly ?CribrumProcessingService $cribrum = null,
        private readonly ?ReportProjectionService $reportProjection = null,
        private readonly ?WorkerFailure $failures = null,
    ) {
    }

    public function enqueue(Finding $finding): ScreenshotEnqueueResult
    {
        return $this->operationLock->synchronizedQueueMutation(
            fn (): ScreenshotEnqueueResult => $this->enqueueWithLock($finding),
        );
    }

    /**
     * Restore the intake invariant for findings created before the persistent
     * queue existed, or by an interrupted older intake implementation.
     *
     * Unlike enqueue(), this does not start a new capture cycle when any job
     * (including a terminal one) is already part of the finding's history.
     */
    public function ensureExists(Finding $finding): ScreenshotEnqueueResult
    {
        return $this->operationLock->synchronizedQueueMutation(function () use ($finding): ScreenshotEnqueueResult {
            $this->assertNotDiscarded($finding);
            $existing = $this->jobs()->findOneBy(
                ['finding' => $finding],
                ['requestedAt' => 'DESC'],
            );
            if ($existing instanceof ScreenshotJob) {
                return new ScreenshotEnqueueResult($existing, false);
            }

            return $this->enqueueWithLock($finding);
        });
    }

    private function enqueueWithLock(Finding $finding): ScreenshotEnqueueResult
    {
        $connection = $this->entityManager()->getConnection();
        return $connection->transactional(function () use ($connection, $finding): ScreenshotEnqueueResult {
            // PoC updates use a DB transaction rather than this process lock.
            // Reserve the writer before reading the active URL and revision.
            $connection->executeStatement('UPDATE finding SET id = id WHERE 1 = 0');
            return $this->enqueueCurrentPocWithLock($finding);
        });
    }

    private function enqueueCurrentPocWithLock(Finding $finding): ScreenshotEnqueueResult
    {
        $this->assertNotDiscarded($finding);
        $connection = $this->entityManager()->getConnection();
        $currentPoc = $connection->fetchAssociative(
            'SELECT COALESCE(f.poc_url, f.url) AS url, f.poc_revision, d.hostname FROM finding f JOIN domain d ON d.id = f.domain_id WHERE f.id = :id',
            ['id' => $finding->getId()],
        );
        if ($currentPoc === false) {
            throw new \RuntimeException('Finding no longer exists; screenshot job was not queued.');
        }
        $this->validation->assertFindingBrowserUrl($currentPoc['url'], $currentPoc['hostname']);

        $jobs = $this->jobs();
        $active = $jobs->findActiveForFinding($finding);
        if ($active instanceof ScreenshotJob) {
            if ($this->matchesPoc($active, $currentPoc)) {
                return new ScreenshotEnqueueResult($active, false);
            }

            // A previously queued/running request belongs to its original PoC.
            // Release its slot without rewriting its immutable source URL.
            $connection->executeStatement(
                'UPDATE screenshot_job SET status = :status, active_key = NULL, finished_at = :now, updated_at = :now, error_message = :error WHERE id = :id',
                [
                    'status' => ScreenshotJobStatus::FAILED,
                    'now' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
                    'error' => 'The active PoC changed; request a screenshot for the current URL.',
                    'id' => $active->getId(),
                ],
            );
            $this->entityManager()->refresh($active);
        }

        $candidate = new ScreenshotJob();
        $now = new \DateTimeImmutable();
        $inserted = $connection->executeStatement(
            'INSERT INTO screenshot_job (id, finding_id, url, status, active_key, requested_at, attempts, created_at, updated_at, capture_metadata) '
            .'SELECT :id, id, COALESCE(poc_url, url), :status, id, :requested, 0, :created, :updated, :metadata FROM finding WHERE id = :finding '
            ."AND (manual_assessment IS NULL OR manual_assessment <> 'discarded') AND status NOT IN ('discarded', 'duplicate') "
            .'AND poc_revision = :revision AND COALESCE(poc_url, url) = :url '
            .'AND '.FindingWorkPolicy::checksAllowedSql($connection, 'finding').' '
            .'ON CONFLICT(active_key) DO NOTHING',
            [
                'id' => $candidate->getId(),
                'finding' => $finding->getId(),
                'url' => $currentPoc['url'],
                'revision' => (int) $currentPoc['poc_revision'],
                'metadata' => json_encode(['queuedPocRevision' => (int) $currentPoc['poc_revision']], JSON_THROW_ON_ERROR),
                'status' => ScreenshotJobStatus::QUEUED,
                'requested' => $now->format('Y-m-d H:i:s'),
                'created' => $now->format('Y-m-d H:i:s'),
                'updated' => $now->format('Y-m-d H:i:s'),
            ],
        );
        if ($inserted === 0) {
            $active = $this->jobs()->findOneBy(['activeKey' => $finding->getId()]);
            if ($active instanceof ScreenshotJob) {
                return new ScreenshotEnqueueResult($active, false);
            }

            if ($connection->fetchOne('SELECT 1 FROM finding WHERE id = :id', ['id' => $finding->getId()]) === false) {
                throw new \RuntimeException('Finding no longer exists; screenshot job was not queued.');
            }

            throw new \RuntimeException('Screenshot job could not be queued.');
        }

        $job = $this->jobs()->find($candidate->getId());
        if (!$job instanceof ScreenshotJob) {
            throw new \RuntimeException('Queued screenshot job could not be loaded.');
        }

        return new ScreenshotEnqueueResult($job, true);
    }

    private function assertNotDiscarded(Finding $finding): void
    {
        (new FindingWorkPolicy($this->entityManager()->getConnection()))->assertChecksAllowed($finding);
        $state = $this->entityManager()->getConnection()->fetchAssociative(
            'SELECT manual_assessment, status FROM finding WHERE id = ?', [$finding->getId()],
        );
        if ($state !== false && ($state['manual_assessment'] === 'discarded' || in_array($state['status'], ['discarded', 'duplicate'], true))) {
            throw new \LogicException('Discarded findings are ignored; screenshot job was not queued.');
        }
    }

    public function processNext(?callable $mayClaim = null): ?ScreenshotJob
    {
        $jobs = $this->jobs();
        if ($jobs->countByStatus(ScreenshotJobStatus::QUEUED) === 0) {
            return null;
        }

        // A sidecar that is still starting must leave persisted work queued.
        // Once a job is claimed, capture failures are terminal and visible.
        $this->client->waitUntilReady();
        // Keep only the short queue mutation under the global lock. The actual
        // browser capture may run for a long time and is handled by parallel
        // workers, each with its own headed Playwright/Xvfb sidecar.
        $job = $this->operationLock->synchronizedQueueMutation(
            fn (): ?ScreenshotJob => $mayClaim !== null && !$mayClaim() ? null : $jobs->claimNext(),
        );
        if (!$job instanceof ScreenshotJob) {
            return null;
        }

        $storedPath = null;
        try {
            $this->assertNotDiscarded($job->getFinding());
            $this->assertCurrentPoc($job);
            $this->assertCurrentReviewDisposition($job);
            $capturedFinding = $job->getFinding();
            $capturedUrl = $job->getUrl();
            // Pin source and marker from the database before dispatch, not the potentially
            // stale ORM object or the finding state when the response comes back.
            $source = $this->entityManager()->getConnection()->fetchAssociative(
                'SELECT COALESCE(f.poc_url, f.url) AS url, f.poc_revision, f.expected_evidence, f.method, f.request_params, f.payload, d.hostname '
                .'FROM finding f JOIN domain d ON d.id = f.domain_id WHERE f.id = ?',
                [$capturedFinding->getId()],
            );
            if ($source === false || !$this->matchesPoc($job, $source)) {
                throw new FindingFormException('The active PoC changed; request a screenshot for the current URL.');
            }
            $proofContext = [
                'findingId' => $capturedFinding->getId(), 'pocUrl' => $source['url'],
                'pocRevision' => (int) $source['poc_revision'], 'pocSha256' => hash('sha256', $source['url']),
                'expectedMarker' => $source['expected_evidence'],
                'requestContextSha256' => WorkerProofResolver::requestContextHashFromValues($source['method'], $source['request_params'] === null ? null : json_decode($source['request_params'], true, 512, JSON_THROW_ON_ERROR), $source['payload'], $source['expected_evidence']),
            ];
            $capturedPayload = $source['payload'];
            $capturedEvidence = $proofContext['expectedMarker'];
            $this->validation->assertFindingBrowserUrl($job->getUrl(), $source['hostname']);
            $result = $this->client->capture(new BrowserScreenshotRequest(
                url: $job->getUrl(),
                timeoutMs: $this->settings->getReviewScanTimeoutMs(),
            ));
            $binary = base64_decode($result->screenshotBase64, true);
            if ($binary === false || @getimagesizefromstring($binary) === false) {
                throw new \RuntimeException('Browser worker returned an invalid screenshot image.');
            }

            $this->assertCurrentPoc($job);
            $this->assertCurrentReviewDisposition($job);

            $stored = $this->storage->storeContents($job->getFinding(), $binary, 'capture-'.$job->getId().'.png');
            $storedPath = $stored->relativePath;
            $this->operationLock->synchronizedQueueMutation(function () use ($job, $stored, $result, $proofContext): void {
                // A browser request can outlive a manual PoC update. Validate
                // inside a writer transaction, so a concurrent PoC update
                // cannot commit between this check and the evidence commit.
                $entityManager = $this->entityManager();
                $entityManager->getConnection()->transactional(function () use ($entityManager, $job, $stored, $result, $proofContext): void {
                    $entityManager->getConnection()->executeStatement('UPDATE finding SET id = id WHERE 1 = 0');
                    $this->assertNotDiscarded($job->getFinding());
                    $this->assertCurrentPoc($job);
                    $this->assertCurrentReviewDisposition($job);
                    $evidence = (new Evidence())
                        ->setFinding($job->getFinding())
                        ->setKind(EvidenceKind::SCREENSHOT)
                        ->setFilePath($stored->relativePath)
                        ->setSha256($stored->sha256);
                    $capturedAt = $result->capturedAt->setTimezone(new \DateTimeZone(date_default_timezone_get()));
                    $job
                        ->setStatus(ScreenshotJobStatus::AVAILABLE)
                        ->setActiveKey(null)
                        ->setCapturedAt($capturedAt)
                        ->setFinishedAt(new \DateTimeImmutable())
                        ->setErrorMessage(null)
                        ->setScreenshotPath($stored->relativePath)
                        ->setCaptureMetadata(array_merge($job->getCaptureMetadata() ?? [], BrowserDiagnostics::captureMetadata($result->metadata), [
                            'proofContext' => $proofContext,
                            'queuedPocRevision' => $this->jobPocRevision($job),
                            'captureDispositionRevision' => (int) ($job->getCaptureMetadata()['captureDispositionRevision'] ?? 0),
                            'requestedUrl' => $job->getUrl(),
                            'sourceUrl' => $result->finalUrl,
                            'httpStatus' => $result->httpStatus,
                            'finalUrl' => $result->finalUrl,
                            'dialogSeen' => $result->dialogSeen,
                            'dialogType' => $result->dialogType,
                            'dialogText' => $result->dialogText,
                            'captureMethod' => $result->captureMethod,
                        ]));

                    $entityManager->persist($evidence);
                    $entityManager->flush();
                });
            });
            $this->cribrum?->process(
                $job->getFinding(),
                $result->observation,
                $job->getId(),
                null,
                $this->jobPocRevision($job),
                $capturedUrl,
                $capturedPayload,
                $capturedEvidence,
                $result->dialogSeen,
                $result->dialogText,
                $proofContext['requestContextSha256'] ?? null,
            );
        } catch (\Throwable $error) {
            $failure = $error instanceof FindingFormException ? null : $this->failures?->record('Capture screenshot', $error);
            if ($error instanceof BrowserScreenshotCaptureException && $error->observation !== null) {
                try {
                    $this->assertCurrentPoc($job);
                    $this->assertCurrentReviewDisposition($job);
                    $this->cribrum?->process(
                        $job->getFinding(),
                        $error->observation,
                        $job->getId(),
                        null,
                        $this->jobPocRevision($job),
                        $capturedUrl,
                        $capturedPayload,
                        $capturedEvidence,
                        $error->dialogSeen,
                        $error->dialogText,
                        $proofContext['requestContextSha256'] ?? null,
                    );
                } catch (\Throwable $observationError) {
                    // Screenshot failure remains the primary result. A stale or
                    // unusable observation is never attributed to the current PoC.
                    if (!$observationError instanceof FindingFormException) {
                        $this->failures?->record('Record failed screenshot observation', $observationError, WorkerFailure::reference($failure));
                    }
                }
            }
            if ($error instanceof FindingFormException) {
                $failureMessage = $error->getMessage();
            } else {
                $failureMessage = (new FindingProblemCauseNormalizer())->safeMessage($error->getMessage(), 'Die Aufnahme konnte nicht abgeschlossen werden.');
            }
            if ($storedPath !== null) {
                try {
                    $this->storage->deleteFile($storedPath);
                } catch (\Throwable $cleanupError) {
                    $failure = $this->failures?->record('Clean up failed screenshot', $cleanupError, WorkerFailure::reference($failure)) ?? $failure;
                    $failureMessage = 'Screenshot metadata could not be saved; an unreferenced file may remain. Run app:artifacts:audit.';
                }
            }
            $job = $this->recordFailure($job->getId(), $failureMessage, $failure);
        }

        // The source has been committed. Refresh even if no HttpObservation was
        // available: native dialog evidence is an independent proof source.
        if ($job->getStatus() === ScreenshotJobStatus::AVAILABLE) {
            if ($this->entityManager()->contains($job->getFinding())) {
                $this->entityManager()->refresh($job->getFinding());
            }
            $this->reportProjection?->refresh($job->getFinding());
        }
        return $job;
    }

    private function recordFailure(string $jobId, string $message, ?string $failure): ScreenshotJob
    {
        $entityManager = $this->resetClosedEntityManager();
        $entityManager->clear();
        $job = $entityManager->find(ScreenshotJob::class, $jobId);
        if (!$job instanceof ScreenshotJob) {
            throw new \RuntimeException('Screenshot job disappeared while recording its failure. '.$failure);
        }

        $job
            ->setStatus(ScreenshotJobStatus::FAILED)
            ->setActiveKey(null)
            ->setFinishedAt(new \DateTimeImmutable())
            ->setErrorMessage($message);
        if ($failure !== null) {
            $job->setCaptureMetadata(['workerFailure' => $failure] + ($job->getCaptureMetadata() ?? []));
        }
        try {
            $entityManager->flush();
        } catch (\Throwable $recordingError) {
            $failure = $this->failures?->record('Save screenshot failure', $recordingError, WorkerFailure::reference($failure)) ?? $failure;
            throw new \RuntimeException('Screenshot failure state could not be saved. '.$failure);
        }

        return $job;
    }

    /** @param array<string, mixed> $currentPoc */
    private function matchesPoc(ScreenshotJob $job, array $currentPoc): bool
    {
        return $job->getUrl() === $currentPoc['url']
            && $this->jobPocRevision($job) === (int) $currentPoc['poc_revision'];
    }

    private function jobPocRevision(ScreenshotJob $job): int
    {
        // Pre-2.1.1 jobs belong to the unchanged original PoC (revision zero).
        return (int) ($job->getCaptureMetadata()['queuedPocRevision'] ?? 0);
    }

    private function assertCurrentPoc(ScreenshotJob $job): void
    {
        $currentPoc = $this->entityManager()->getConnection()->fetchAssociative(
            'SELECT COALESCE(poc_url, url) AS url, poc_revision FROM finding WHERE id = :id',
            ['id' => $job->getFinding()->getId()],
        );
        if ($currentPoc === false || !$this->matchesPoc($job, $currentPoc)) {
            throw new FindingFormException('The active PoC changed; request a screenshot for the current URL.');
        }
    }

    private function assertCurrentReviewDisposition(ScreenshotJob $job): void
    {
        $connection = $this->entityManager()->getConnection();
        $disposition = ReviewDispositionService::available($connection)
            ? $connection->fetchAssociative('SELECT revision, state FROM finding_review_disposition WHERE finding_id = ?', [$job->getFinding()->getId()])
            : false;
        $revision = $disposition === false ? 0 : (int) $disposition['revision'];
        if (($disposition['state'] ?? null) === 'deferred'
            || $revision !== (int) ($job->getCaptureMetadata()['captureDispositionRevision'] ?? 0)) {
            throw new FindingFormException('The review disposition changed during capture; request a new screenshot after resuming the finding.');
        }
    }

    private function jobs(): ScreenshotJobRepository
    {
        $repository = $this->doctrine->getRepository(ScreenshotJob::class);
        if (!$repository instanceof ScreenshotJobRepository) {
            throw new \LogicException('Screenshot job repository is not available.');
        }

        return $repository;
    }

    private function entityManager(): EntityManagerInterface
    {
        $manager = $this->doctrine->getManagerForClass(ScreenshotJob::class);
        if (!$manager instanceof EntityManagerInterface) {
            throw new \LogicException('Screenshot jobs require a Doctrine ORM entity manager.');
        }

        return $manager;
    }

    private function resetClosedEntityManager(): EntityManagerInterface
    {
        $manager = $this->entityManager();
        if ($manager->isOpen()) {
            return $manager;
        }

        $manager = $this->doctrine->resetManager();
        if (!$manager instanceof EntityManagerInterface) {
            throw new \LogicException('Screenshot jobs require a Doctrine ORM entity manager.');
        }

        return $manager;
    }
}
