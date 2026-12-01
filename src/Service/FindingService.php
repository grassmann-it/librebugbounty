<?php

namespace App\Service;

use App\Dto\FindingCreateResult;
use App\Entity\Evidence;
use App\Entity\FindingClaim;
use App\Entity\FindingClaimRevision;
use App\Entity\HttpObservation;
use App\Entity\Finding;
use App\Entity\FindingAssessment;
use App\Entity\FindingReviewAcknowledgement;
use App\Entity\FindingAssessmentReset;
use App\Entity\FindingAssessmentCancellation;
use App\Entity\RetestRun;
use App\Entity\ScreenshotJob;
use App\Pipeline\FindingState\RetestReviewState;
use App\Repository\FindingRepository;
use App\Value\FindingSeverity;
use App\Value\FindingStatus;
use App\Value\ManualAssessment;
use App\Value\ReviewState;
use App\Value\ScreenshotJobStatus;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\EntityManagerInterface;

final class FindingService
{
    private const INTAKE_TYPES = ['unclassified', 'xss', 'reflected_xss', 'sql_injection', 'information_disclosure', 'error_disclosure', 'stack_trace', 'local_file_inclusion', 'remote_file_inclusion', 'other'];

    public function __construct(
        private readonly DomainService $domainService,
        private readonly FindingRepository $findings,
        private readonly EntityManagerInterface $entityManager,
        private readonly ValidationService $validation,
        private readonly EvidenceStorageInterface $storage,
        private readonly ?SettingsService $settings = null,
        private readonly ?ScreenshotOperationLock $screenshotOperationLock = null,
        private readonly ?ScreenshotQueueService $screenshotQueue = null,
        private readonly ?ReviewNoticeService $reviewNotices = null,
        private readonly ?RecheckPolicy $recheckPolicy = null,
        private readonly ?ReportProjectionService $reportProjection = null,
    ) {
    }

    public function createFinding(
        string $url,
        ?string $hostname = null,
        ?string $title = null,
        ?string $type = null,
        string $severity = FindingSeverity::MEDIUM,
        string $method = 'GET',
        ?array $requestParams = null,
        ?string $payload = null,
        ?string $expectedEvidence = 'OPENBUGBOUNTY',
        ?string $privateNotes = null,
        ?string $reportUrl = null,
        ?\DateTimeImmutable $reportedAt = null,
        ?\DateTimeImmutable $submittedAt = null,
        ?\DateTimeImmutable $notifiedOwnerAt = null,
        string $status = FindingStatus::NEW,
        bool $allowUnauthorizedStore = false,
    ): Finding {
        return $this->createFindingResult(
            url: $url,
            hostname: $hostname,
            title: $title,
            type: $type,
            severity: $severity,
            method: $method,
            requestParams: $requestParams,
            payload: $payload,
            expectedEvidence: $expectedEvidence,
            privateNotes: $privateNotes,
            reportUrl: $reportUrl,
            reportedAt: $reportedAt,
            submittedAt: $submittedAt,
            notifiedOwnerAt: $notifiedOwnerAt,
            status: $status,
            allowUnauthorizedStore: $allowUnauthorizedStore,
        )->finding;
    }

    public function createIntakeFinding(
        string $url,
        ?string $expectedEvidence = null,
        ?string $privateNotes = null,
        ?callable $onResult = null,
        ?string $declaredType = null,
        ?callable $aroundCreate = null,
    ): FindingCreateResult {
        return $this->createFindingResult(
            url: $url,
            expectedEvidence: $expectedEvidence,
            privateNotes: $privateNotes,
            onResult: $onResult,
            type: $declaredType,
            aroundCreate: $aroundCreate,
            intake: true,
        );
    }

    /**
     * @template T
     * @param callable(): T $store
     * @return T
     */
    public function storeFindingsAtomically(callable $store): mixed
    {
        $atomicStore = function () use ($store): mixed {
            try {
                return $this->intakeTransaction($store);
            } catch (\Throwable $error) {
                // Earlier ORM flushes may have succeeded before the transaction rolled back.
                $this->entityManager->clear();
                throw $error;
            }
        };
        return $this->screenshotOperationLock === null
            ? $atomicStore()
            : $this->screenshotOperationLock->synchronizedQueueMutation($atomicStore);
    }

    public function canUpdateIntakeConfiguration(Finding $finding): bool
    {
        if ($finding->hasProtectedAssessment() || $finding->getAssessedAt() !== null || $finding->isDiscarded()
            || in_array($finding->getStatus(), [FindingStatus::FIXED, FindingStatus::REPORTED], true)
            || $finding->getReportedAt() !== null || $finding->getReportUrl() !== null || $finding->getNotifiedOwnerAt() !== null) {
            return false;
        }

        $connection = $this->entityManager->getConnection();
        return !DisclosureRecordService::available($connection)
            || $connection->fetchOne("SELECT 1 FROM disclosure_activity WHERE finding_id = ? AND activity = 'reported' LIMIT 1", [$finding->getId()]) === false;
    }

    public function intakeConfiguration(Finding $finding): array
    {
        return [
            'notes' => $finding->getPrivateNotes() ?? '',
            'payload' => $finding->getExpectedEvidence() ?? '',
            'declaredType' => $finding->getType() === 'xss' ? 'reflected_xss' : $finding->getType(),
        ];
    }

    /** True if saved, false if blocked by case state, null if concurrently removed. */
    public function updateIntakeConfiguration(Finding $finding, array $changes, array $expectedPrevious): ?bool
    {
        if (isset($changes['declaredType']) && !in_array($changes['declaredType'], self::INTAKE_TYPES, true)) {
            throw new FindingFormException('Unbekannte Fundart.');
        }

        // Re-read under the writer lock so a concurrent verdict or report can
        // never slip between the eligibility check and the flush.
        return $this->intakeTransaction(function () use ($finding, $changes, $expectedPrevious): ?bool {
            if ($this->entityManager->getConnection()->fetchOne('SELECT id FROM finding WHERE id = ?', [$finding->getId()]) === false) return null;
            $this->entityManager->refresh($finding);
            if (!$this->canUpdateIntakeConfiguration($finding)) return false;

            $current = $this->intakeConfiguration($finding);
            foreach (array_keys($changes) as $field) {
                if (($expectedPrevious[$field] ?? null) !== $current[$field === 'annotate' ? 'notes' : $field]) {
                    throw new \UnexpectedValueException('Die Angaben wurden inzwischen geändert. Öffne den Fall, um den aktuellen Stand zu prüfen.');
                }
            }
            if (isset($changes['declaredType'])) $finding->setType($changes['declaredType']);
            if (isset($changes['annotate'])) $finding->setPrivateNotes($changes['annotate'] !== '' ? $changes['annotate'] : null);
            if (isset($changes['payload'])) {
                $marker = trim($changes['payload']);
                $finding->changeExpectedEvidence($marker !== '' ? $marker : null);
            }
            $this->entityManager->flush();
            if ($this->reportProjection?->available()) {
                $profileChanges = [];
                if (isset($changes['declaredType']) && $changes['declaredType'] !== $current['declaredType']) {
                    $profileChanges = self::declaredIntakeProfile($changes['declaredType']);
                }
                if (isset($changes['payload']) && ($finding->getExpectedEvidence() ?? '') !== $current['payload']) {
                    $profileChanges['markerSource'] = $finding->getExpectedEvidence() === null ? null : 'finding.expected_evidence:legacy_adapter';
                }
                if ($profileChanges !== []) {
                    $this->reportProjection->setIntakeProfile($finding, $profileChanges, merge: true);
                }
            }

            return true;
        });
    }

    private static function declaredIntakeProfile(string $type): array
    {
        $declared = $type === 'xss' ? 'reflected_xss' : $type;

        return [
            'declaredClaims' => in_array($declared, ['unclassified', 'other'], true) ? [] : [$declared],
            'payloadKind' => match ($declared) {
                'reflected_xss' => 'xss',
                'sql_injection' => 'sql',
                default => 'unknown',
            },
        ];
    }

    private function intakeTransaction(callable $store): mixed
    {
        $connection = $this->entityManager->getConnection();
        $outer = !$connection->isTransactionActive();
        return $connection->transactional(static function (Connection $connection) use ($store, $outer): mixed {
            if ($outer && $connection->getDatabasePlatform() instanceof SQLitePlatform) {
                // Also reserve the writer with SQLite connections without the app middleware.
                $connection->executeStatement('UPDATE finding SET id = id WHERE 1 = 0');
            }
            return $store();
        });
    }

    public function createFindingResult(
        string $url,
        ?string $hostname = null,
        ?string $title = null,
        ?string $type = null,
        string $severity = FindingSeverity::MEDIUM,
        string $method = 'GET',
        ?array $requestParams = null,
        ?string $payload = null,
        ?string $expectedEvidence = 'OPENBUGBOUNTY',
        ?string $privateNotes = null,
        ?string $reportUrl = null,
        ?\DateTimeImmutable $reportedAt = null,
        ?\DateTimeImmutable $submittedAt = null,
        ?\DateTimeImmutable $notifiedOwnerAt = null,
        string $status = FindingStatus::NEW,
        bool $allowUnauthorizedStore = false,
        ?callable $onResult = null,
        ?callable $aroundCreate = null,
        bool $intake = false,
    ): FindingCreateResult {
        $url = trim($url, ' ');
        $this->validation->assertSeverity($severity);
        $this->validation->assertStatus($status);
        $this->validation->assertUrl($url);
        $this->validation->assertHttpMethod($method);

        ['scheme' => $scheme, 'hostname' => $resolvedHostname] = $this->validation->parseHttpUrl($url);
        if ($hostname !== null && $hostname !== '' && $this->validation->normalizeHostname($hostname) !== $resolvedHostname) {
            throw new FindingFormException('Die URL oder ihre Domain ist ungültig.');
        }

        $createOrFind = function () use (
            $resolvedHostname,
            $scheme,
            $url,
            $title,
            $type,
            $severity,
            $status,
            $method,
            $requestParams,
            $payload,
            $expectedEvidence,
            $privateNotes,
            $reportUrl,
            $reportedAt,
            $submittedAt,
            $notifiedOwnerAt,
        ): FindingCreateResult {
            // Reject an invalid new entry before the ORM flushes any domain changes.
            // Existing findings still deduplicate independently of the declared type.
            $type ??= 'unclassified';
            if (!in_array($type, self::INTAKE_TYPES, true)) {
                $domain = $this->domainService->getDomainOrNull($resolvedHostname);
                if ($domain === null || !$this->findings->findOneByDomainAndUrl($domain, $url)) {
                    throw new FindingFormException('Unbekannte Fundart.');
                }
            }
            $domainResult = $this->domainService->upsertDomain($resolvedHostname, $scheme, true);
            $domain = $domainResult->domain;
            $existing = $this->findings->findOneByDomainAndUrl($domain, $url);
            if ($existing instanceof Finding) {
                return new FindingCreateResult($existing, false);
            }

            // Intake intent is not proof. Classifier/worker evidence supplies
            // the report kind; no new row joins the fixed historical XSS cohort.
            $title ??= $type;
            $submittedAt ??= new \DateTimeImmutable();
            $expectedEvidence = $expectedEvidence !== null && trim($expectedEvidence) !== ''
                ? $expectedEvidence
                : $this->settings?->getDefaultPayload() ?? 'OPENBUGBOUNTY';

            $finding = new Finding();
            $finding->setDomain($domain);
            $finding->setTitle($title);
            $finding->setType($type);
            $finding->setSeverity($severity);
            $finding->setStatus($status);
            $finding->setUrl($url);
            $finding->setMethod($method);
            $finding->setRequestParams($requestParams);
            $finding->setPayload($payload);
            $finding->setExpectedEvidence($expectedEvidence);
            $finding->setPrivateNotes($privateNotes);
            $finding->setReportUrl($reportUrl);
            $finding->setReportedAt($reportedAt);
            $finding->setSubmittedAt($submittedAt);
            $finding->setNotifiedOwnerAt($notifiedOwnerAt);
            $finding->setReviewState(null);
            $this->recheckPolicy?->ensureNextDue($finding, $submittedAt);

            $initialScreenshotJob = (new ScreenshotJob())
                ->setFinding($finding)
                ->setUrl($finding->getUrl())
                ->setStatus(ScreenshotJobStatus::QUEUED)
                ->setActiveKey($finding->getId());

            // Doctrine commits both inserts in the same flush transaction. A
            // queue insert failure or process stop can therefore never leave a
            // newly committed finding without its durable screenshot work item.
            $this->entityManager->persist($finding);
            $this->entityManager->persist($initialScreenshotJob);
            $this->entityManager->flush();
            if ($this->reportProjection?->available()) {
                $this->reportProjection->setIntakeProfile($finding, [
                    'schemaVersion' => 1,
                    'sourceKind' => 'manual',
                    ...self::declaredIntakeProfile($type),
                ]);
            }

            return new FindingCreateResult($finding, true, domainCreated: $domainResult->created);
        };

        // Browser intake may append its confirmed contribution in the same
        // transaction. Commit before releasing the queue lock, otherwise a
        // concurrent intake could hold that lock while waiting for this writer.
        $atomicCreate = !$intake ? $createOrFind : function () use ($createOrFind, $onResult, $aroundCreate): FindingCreateResult {
            return $this->intakeTransaction(static function () use ($createOrFind, $onResult, $aroundCreate): FindingCreateResult {
                $create = static function () use ($createOrFind, $onResult): FindingCreateResult {
                    $result = $createOrFind();
                    if ($onResult !== null) {
                        $onResult($result);
                    }
                    return $result;
                };
                return $aroundCreate === null ? $create() : $aroundCreate($create);
            });
        };
        $result = $this->screenshotOperationLock === null
            ? $atomicCreate()
            : $this->screenshotOperationLock->synchronizedQueueMutation($atomicCreate);

        // Older data and an interrupted pre-queue intake may not have a job.
        // Re-submitting the same URL repairs that invariant without creating a
        // second finding or replacing any of its fields. Within a batch the
        // shared queue lock and outer transaction still cover the repair.
        if (!$result->created && !$result->replayed && !$result->finding->isDiscarded() && (new FindingWorkPolicy($this->entityManager->getConnection()))->checksAllowed($result->finding)) {
            $this->screenshotQueue?->ensureExists($result->finding);
            if ($result->finding->getNextDueAt() === null) {
                $this->recheckPolicy?->ensureNextDue($result->finding, new \DateTimeImmutable());
                $this->entityManager->flush();
            }
        }

        return $result;
    }

    public function getFindingOrFail(string $id): Finding
    {
        $finding = $this->findings->find($id);
        if (!$finding instanceof Finding) {
            throw new \RuntimeException(sprintf('Finding "%s" does not exist.', $id));
        }

        return $finding;
    }

    public function updateNotes(Finding $finding, string $notes): void
    {
        $finding->setPrivateNotes($notes === '' ? null : $notes);
        $this->entityManager->flush();
    }

    public function deleteFinding(Finding $finding): void
    {
        $delete = function () use ($finding): void {
            $this->entityManager->getConnection()->transactional(function (Connection $connection) use ($finding): void {
                // SQLite foreign-key enforcement is not guaranteed for every
                // existing Doctrine connection. Remove every dependent record
                // explicitly so deleting a finding cannot create new orphans.
                $relatedClasses = [FindingClaimRevision::class, FindingClaim::class, HttpObservation::class, FindingAssessment::class, ScreenshotJob::class, Evidence::class, RetestRun::class];
                if ($connection->fetchOne("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'finding_poc_revision'")) {
                    array_unshift($relatedClasses, \App\Entity\FindingPocRevision::class);
                }
                if (ReviewDispositionService::available($connection)) {
                    array_unshift($relatedClasses, \App\Entity\ReviewDisposition::class, \App\Entity\ReviewSkip::class);
                }
                if (FindingWorkPolicy::available($connection)) {
                    array_unshift($relatedClasses, \App\Entity\FindingFollowUp::class, \App\Entity\ContactDiscovery::class);
                }
                if ($connection->fetchOne("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'contact_research_job'")) {
                    array_unshift($relatedClasses, \App\Entity\ContactResearchJob::class);
                }
                if (\App\Service\ContactRouteService::available($connection)) { array_unshift($relatedClasses, \App\Entity\FindingContactRoute::class); }
                if (\App\Service\DisclosureRecordService::available($connection)) { array_unshift($relatedClasses, \App\Entity\DisclosureActivity::class, \App\Entity\DisclosureReminder::class); }
                if ($this->reviewNotices?->available()) { array_unshift($relatedClasses, FindingReviewAcknowledgement::class); }
                if (AssessmentHistoryProjection::available($connection)) {
                    foreach ($this->entityManager->getRepository(FindingAssessmentReset::class)->findBy(['finding' => $finding]) as $reset) {
                        foreach ($this->entityManager->getRepository(FindingAssessmentCancellation::class)->findBy(['reset' => $reset]) as $cancellation) {
                            $this->entityManager->remove($cancellation);
                        }
                        $this->entityManager->remove($reset);
                    }
                }
                $tables = array_fill_keys($connection->fetchFirstColumn("SELECT name FROM sqlite_master WHERE type = 'table'"), true);
                $id = $finding->getId();
                foreach ([
                    ['cribrum_rule_review_event', 'hint_id', 'cribrum_rule_review_hint'],
                    ['cribrum_review_selection_event', 'selection_id', 'cribrum_review_selection'],
                ] as [$child, $foreignKey, $parent]) {
                    if (isset($tables[$child], $tables[$parent])) {
                        $connection->executeStatement("DELETE FROM $child WHERE $foreignKey IN (SELECT id FROM $parent WHERE finding_id = ?)", [$id]);
                    }
                }
                foreach ([
                    'cribrum_rule_review_hint', 'cribrum_review_selection', 'finding_report_revision',
                    'finding_behavior_fact', 'finding_report_context', 'source_review_lease', 'source_review',
                    'finding_review_batch_deferral',
                    'contact_workflow_receipt', 'disclosure_stage_run', 'gmail_draft_follow_up',
                ] as $table) {
                    if (isset($tables[$table])) {
                        $connection->delete($table, ['finding_id' => $id]);
                    }
                }
                foreach ($relatedClasses as $entityClass) {
                    foreach ($this->entityManager->getRepository($entityClass)->findBy(['finding' => $finding]) as $related) {
                        $this->entityManager->remove($related);
                    }
                }
                $this->entityManager->remove($finding);
                $this->entityManager->flush();
            });
            try {
                $this->storage->deleteForFinding($finding);
            } catch (\Throwable $exception) {
                throw new FindingArtifactCleanupException($finding->getId(), $exception);
            }
        };
        if ($this->screenshotOperationLock === null) {
            $delete();
            return;
        }

        $this->screenshotOperationLock->synchronizedMaintenance($delete);
    }

    public function markAsOpen(Finding $finding): void
    {
        if ($finding->hasProtectedAssessment() || $finding->isDiscarded()) {
            return;
        }
        $finding->setStatus(FindingStatus::NEW);
        $this->entityManager->flush();
    }

    public function markVulnerable(Finding $finding): void
    {
        $this->assess($finding, ManualAssessment::CONFIRMED);
    }

    public function markContacted(Finding $finding): void
    {
        if ($finding->getContactedAt() !== null) {
            return;
        }
        $finding->setContactedAt(new \DateTimeImmutable());
        $this->entityManager->flush();
    }

    /** Record an already sent owner report, independently from the contact marker. */
    public function markSent(Finding $finding): void
    {
        $now = new \DateTimeImmutable();
        // Conditional update preserves the first timestamp even for concurrent
        // requests or a stale managed entity. No browser or mail work is started.
        $this->entityManager->getConnection()->executeStatement(
            'UPDATE finding SET notified_owner_at = :sent_at, updated_at = :sent_at WHERE id = :id AND notified_owner_at IS NULL',
            ['sent_at' => $now->format('Y-m-d H:i:s'), 'id' => $finding->getId()],
        );
        $this->entityManager->refresh($finding);
    }

    public function confirmFixed(Finding $finding): void
    {
        $this->assess($finding, ManualAssessment::FIXED);
    }

    public function discardFinding(Finding $finding, ?string $discardReason = null): void
    {
        $this->assess($finding, ManualAssessment::DISCARDED, $discardReason);
    }

    public function assess(
        Finding $finding,
        string $assessment,
        ?string $discardReason = null,
        ?string $observationId = null,
        ?string $evidenceId = null,
        ?string $expectedFixWindow = null,
    ): void {
        $this->saveAssessment($finding, $assessment, $discardReason, $observationId, $evidenceId, $expectedFixWindow);
    }

    public function correctExpiredFix(Finding $finding, string $expectedFixWindow): void
    {
        $this->saveAssessment($finding, ManualAssessment::CONFIRMED, null, null, null, $expectedFixWindow, true);
    }

    private function saveAssessment(
        Finding $finding,
        string $assessment,
        ?string $discardReason,
        ?string $observationId,
        ?string $evidenceId,
        ?string $expectedFixWindow,
        bool $correctExpiredFix = false,
    ): void {
        ManualAssessment::validate($assessment, $discardReason);
        $withObservationStates = $this->reviewNotices?->available() === true;
        $connection = $this->entityManager->getConnection();
        $managed = $this->entityManager->contains($finding);
        $locked = $withObservationStates || $managed;
        if ($locked) {
            $connection->beginTransaction();
        }
        try {
        if ($locked) {
            if ($connection->executeStatement('UPDATE finding SET id = id WHERE id = ?', [$finding->getId()]) !== 1) {
                throw new \UnexpectedValueException('Der Fall ist nicht mehr vorhanden.');
            }
            // A retest can open a review window after this case was loaded.
            $stored = $connection->fetchAssociative('SELECT fixed_review_due_at, fixed_review_observation_id, COALESCE(poc_url, url) AS effective_poc_url, poc_revision, expected_marker_revision, next_due_at FROM finding WHERE id = ?', [$finding->getId()]);
            if ($managed && ($stored['fixed_review_due_at'] !== $finding->getFixedReviewDueAt()?->format('Y-m-d H:i:s')
                || $stored['fixed_review_observation_id'] !== $finding->getFixedReviewObservationId()
                || $stored['effective_poc_url'] !== $finding->getPocUrl()
                || (int) $stored['poc_revision'] !== $finding->getPocRevision()
                || (int) $stored['expected_marker_revision'] !== $finding->getExpectedMarkerRevision())) {
                $this->entityManager->refresh($finding);
            }
        }
        $assessedAt = new \DateTimeImmutable();
        $expired = RetestReviewState::deadlineExpired($finding->getFixedReviewDueAt(), $assessedAt);
        if ($expired && !$correctExpiredFix) {
            throw new \UnexpectedValueException(RetestReviewState::EXPIRED_MESSAGE);
        }
        if (($correctExpiredFix && !$expired) || ($expectedFixWindow !== null
            && $expectedFixWindow !== RetestReviewState::windowKey($finding))) {
            throw new \UnexpectedValueException('Die Prüffrist hat sich geändert. Bitte den Fall neu laden.');
        }
        $snapshot = [];
        if ($correctExpiredFix) {
            $snapshot['expiredFixCorrection'] = [
                'observationId' => $finding->getFixedReviewObservationId(),
                'dueAt' => $finding->getFixedReviewDueAt()->format(DATE_ATOM),
            ];
        }
        if ($observationId !== null) {
            $observation = $this->entityManager->find(RetestRun::class, $observationId);
            if (!$observation instanceof RetestRun || $observation->getFinding()->getId() !== $finding->getId()) {
                throw new FindingFormException('Die gewählte Beobachtung gehört nicht zu diesem Fall.');
            }
            PocObservation::assertBasisContext($observation->getRawResult() ?? [], $finding);
            $snapshot['observation'] = [
                'id' => $observation->getId(),
                'mode' => $observation->getMode(),
                'result' => $observation->getResult(),
                'startedAt' => $observation->getStartedAt()->format(DATE_ATOM),
                'finishedAt' => $observation->getFinishedAt()?->format(DATE_ATOM),
                'screenshotPath' => $observation->getScreenshotPath(),
            ];
        }
        if ($evidenceId !== null) {
            $evidence = $this->entityManager->find(Evidence::class, $evidenceId);
            if (!$evidence instanceof Evidence || $evidence->getFinding()->getId() !== $finding->getId()) {
                throw new FindingFormException('Der gewählte Beleg gehört nicht zu diesem Fall.');
            }
            $snapshot['evidence'] = [
                'id' => $evidence->getId(),
                'kind' => $evidence->getKind(),
                'storedAt' => $evidence->getCreatedAt()->format(DATE_ATOM),
                'filePath' => $evidence->getFilePath(),
                'sha256' => $evidence->getSha256(),
            ];
        }

        // Record which observations existed at this action. This is a neutral
        // arrival boundary, not a claim that any of them was assessed. IDs stay
        // reliable when technical records are reset and SQLite reuses rowids.
        $knownObservationIds = $this->entityManager->getConnection()->fetchFirstColumn(
            'SELECT id FROM retest_run WHERE finding_id = ? ORDER BY rowid ASC',
            [$finding->getId()],
        );
        $knownObservationStates = $withObservationStates ? $this->reviewNotices->states($finding->getId()) : null;
        if ($withObservationStates && $assessment === ManualAssessment::CONFIRMED) {
            $knownObservationStates[PocObservation::AUTOMATIC_DECISION_KEY] = json_encode(PocObservation::latestBrowserDecision($connection, $finding), JSON_THROW_ON_ERROR);
        }
        $history = new FindingAssessment(
            $finding, $assessment, $discardReason, $assessedAt,
            $observationId, $evidenceId, $snapshot !== [] ? $snapshot : null,
            $knownObservationIds,
            $knownObservationStates,
        );
        $finding->setManualAssessment($assessment, $discardReason, $assessedAt);
        // Keep existing list/CLI fields compatible; only this explicit manual
        // action may replace a protected decision.
        $finding->setStatus(match ($assessment) {
            ManualAssessment::CONFIRMED => FindingStatus::VERIFIED,
            ManualAssessment::FIXED => FindingStatus::FIXED,
            ManualAssessment::DISCARDED => FindingStatus::DISCARDED,
        });
        $finding->setReviewState(match ($assessment) {
            ManualAssessment::CONFIRMED => ReviewState::MANUALLY_CHECKED,
            ManualAssessment::FIXED => ReviewState::CONFIRMED_FIXED,
            ManualAssessment::DISCARDED => null,
        });
        $closedDisposition = $locked && ReviewDispositionService::markReviewed($connection, $finding->getId(), $assessedAt);
        if ($closedDisposition && $assessment !== ManualAssessment::CONFIRMED) {
            $finding->setNextDueAt(null);
            // The managed entity may predate a scheduling update by a worker.
            $connection->executeStatement('UPDATE finding SET next_due_at = NULL WHERE id = ?', [$finding->getId()]);
        } else {
            if ($closedDisposition && $stored['next_due_at'] !== $finding->getNextDueAt()?->format('Y-m-d H:i:s')) {
                $finding->setNextDueAt($stored['next_due_at'] === null ? null : new \DateTimeImmutable($stored['next_due_at']));
            }
            $this->recheckPolicy?->ensureNextDue($finding, $assessedAt);
        }
        $this->entityManager->persist($history);
        // Doctrine's flush transaction writes current assessment and history
        // together; a failure cannot commit either half on its own.
        $this->entityManager->flush();
        if ($withObservationStates) {
            $connection->executeStatement('UPDATE finding_assessment SET known_observation_states = ? WHERE id = ?', [json_encode($knownObservationStates, JSON_THROW_ON_ERROR), $history->getId()]);
        }
        if ($locked) {
            $connection->commit();
        }
        } catch (\Throwable $exception) {
            if ($locked && $connection->isTransactionActive()) { $connection->rollBack(); }
            throw $exception;
        }
    }

    public function markManualChecking(Finding $finding): void
    {
        if ($finding->hasProtectedAssessment() || $finding->isDiscarded()) {
            return;
        }
        $finding->setReviewState(ReviewState::MANUAL_CHECKING);
        $this->entityManager->flush();
    }

    public function resetVerificationState(Finding $finding): void
    {
        if (!$finding->hasProtectedAssessment() && !$finding->isDiscarded()) {
            $finding->setStatus(FindingStatus::NEW);
            $finding->setReviewState(null);
        }
        $finding->setLastRetestedAt(null);
        $this->entityManager->flush();
    }

    public function resetFreshStartState(Finding $finding): void
    {
        if (!$finding->hasProtectedAssessment() && !$finding->isDiscarded()) {
            $finding->setStatus(FindingStatus::NEW);
            $finding->setReviewState(null);
        }
        $finding->setPrivateNotes(null);
        $finding->setReportedAt(null);
        $finding->setNotifiedOwnerAt(null);
        $finding->setContactedAt(null);
        $finding->setLastRetestedAt(null);
        $this->entityManager->flush();
    }
}
