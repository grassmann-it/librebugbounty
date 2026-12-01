<?php

declare(strict_types=1);

namespace App\Demo;

use App\Cribrum\CribrumClassifier;
use App\Cribrum\ReportPolicy;
use App\Dto\ContactDiscoveryResult;
use App\Entity\ContactDiscovery;
use App\Entity\ContactResearchJob;
use App\Entity\Domain;
use App\Entity\Evidence;
use App\Entity\Finding;
use App\Entity\FindingAssessment;
use App\Entity\RetestRun;
use App\Entity\ScreenshotJob;
use App\Pipeline\FindingState\RetestReviewState;
use App\Pipeline\Operator\BundleCandidate;
use App\Pipeline\Operator\EpcSepaList;
use App\Pipeline\Operator\ForeignClaimRegistry;
use App\Pipeline\Operator\OperatorClaims;
use App\Pipeline\Operator\OperatorDirectory;
use App\Pipeline\Operator\OperatorEvidence;
use App\Service\CaseEmailQueue;
use App\Service\ContactDiscoveryService;
use App\Service\ContactRouteService;
use App\Service\CribrumClaimService;
use App\Service\CribrumObservationStore;
use App\Service\CribrumProcessingService;
use App\Service\DisclosureStageQueue;
use App\Service\EmailPreparationService;
use App\Service\EmailWritingProfileService;
use App\Service\FindingAnalysis;
use App\Service\FindingAnalysisStore;
use App\Service\GmailDraftTracking;
use App\Service\IntakeProfileResolver;
use App\Service\LegacyCohortService;
use App\Service\LocalEvidenceStorage;
use App\Service\OpenAiEmailDraftClient;
use App\Service\ReportProjectionService;
use App\Service\ReportRoundAdapter;
use App\Service\ReportRoundCatalog;
use App\Service\ReportRoundService;
use App\Service\SecurityTxtProvider;
use App\Service\SettingsService;
use App\Service\WorkerProofResolver;
use App\Value\EvidenceKind;
use App\Value\FindingStatus;
use App\Value\ManualAssessment;
use App\Value\RetestMode;
use App\Value\RetestResult;
use App\Value\ReviewState;
use App\Value\ScreenshotJobStatus;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\Uid\Uuid;

#[Exclude]
final class DemoFixtures
{
    private const SCENARIOS = [
        'review' => ['Search results preview needs a decision', 'search'],
        'machine' => ['Product filter confirmed by Cribrum', 'products'],
        'vulnerable' => ['Display name preview confirmed in review', 'profile/preview'],
        'fixed' => ['Language selector fixed on retest', 'help/language'],
        'timeout' => ['Booking preview timed out during capture', 'booking/preview'],
        'pending' => ['Catalog comparison awaiting capture', 'catalog/compare'],
        'protection' => ['Preview behind a browser protection page', 'support/preview'],
        'e5-manual' => ['Manually confirmed after an inconclusive result, then inconclusive again', 'account/lookup'],
        'e5-open' => ['Automatically marked fixed with a review window open', 'offers'],
        'e5-expired' => ['Automatically marked fixed with the review window expired', 'events'],
        'missing-image' => ['Saved image missing after capture', 'invite/preview'],
        'reported' => ['Confirmed issue already reported', 'orders/preview'],
    ];

    private readonly Connection $db;
    private readonly CribrumProcessingService $cribrum;
    private readonly EmailPreparationService $email;
    private readonly EmailWritingProfileService $profiles;
    private readonly ContactRouteService $routes;
    private readonly ReportRoundService $rounds;
    private readonly CaseEmailQueue $emails;

    public function __construct(
        private readonly EntityManagerInterface $entities,
        private readonly LocalEvidenceStorage $artifacts,
    ) {
        $this->db = $entities->getConnection();
        $observations = new CribrumObservationStore($entities, $artifacts);
        $projection = new ReportProjectionService($this->db, new ReportPolicy(), new IntakeProfileResolver(),
            new LegacyCohortService($this->db), new WorkerProofResolver($this->db), $observations);
        $this->cribrum = new CribrumProcessingService($entities,
            new CribrumClassifier(privateDirectory: '', candidateDirectory: dirname(__DIR__, 2).'/resources/cribrum/candidates', candidateMode: 'active'),
            $observations, new CribrumClaimService($entities), reportProjection: $projection);
        $this->profiles = new EmailWritingProfileService($this->db);
        $this->routes = new ContactRouteService($this->db);
        $this->email = new EmailPreparationService($this->db, $projection, $this->routes,
            new OpenAiEmailDraftClient(new MockHttpClient()), $this->profiles);
        $catalog = new ReportRoundCatalog();
        $adapter = new ReportRoundAdapter(new MockHttpClient());
        $analysis = new FindingAnalysisStore($this->db, new FindingAnalysis(), new CribrumClaimService($entities),
            $projection, new OperatorDirectory($this->db));
        $this->rounds = new ReportRoundService($this->db, $this->email, $catalog, $adapter, $analysis);
        $this->emails = new CaseEmailQueue($this->db, $this->rounds, $catalog, $adapter, new SettingsService($entities), $this->email);
    }

    public function populate(string $generation): array
    {
        $now = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->setTime(10, 0);
        $domains = [];
        foreach (['shop.example.com', 'support.example.org', 'booking.example.net', 'catalog.example.test', 'regional-customer-account-and-order-management-portal.example.com'] as $host) {
            $domain = (new Domain())->setHostname($host)->setScheme('https');
            $this->entities->persist($domain);
            $domains[] = $domain;
        }
        $images = [DemoPng::render([46, 112, 192]), DemoPng::render([36, 133, 122])];
        $cases = [];
        foreach ($domains as $index => $domain) {
            foreach (self::SCENARIOS as $scenario => [$title, $endpoint]) {
                $number = count($cases) + 1;
                $at = $now->modify('-'.(40 - $index * 5).' days')->modify('+'.$number.' minutes');
                $marker = sprintf('DEMO-%03d', $number);
                $finding = (new Finding())->setDomain($domain)
                    ->setTitle($title)->setType('reflected-xss')
                    ->setSeverity(['medium', 'high', 'low'][$number % 3])
                    ->setUrl('https://'.$domain->getHostname().'/'.$endpoint.'?preview='.$marker)
                    ->setRequestParams(['preview' => $marker])->setExpectedEvidence($marker)
                    ->setSubmittedAt($at)->setPrivateNotes('Synthetic demo case '.$marker.'.');
                $this->entities->persist($finding);
                $cases[] = [$finding, $scenario, $at, $index];
            }
        }
        $this->entities->flush();

        $bundleFindings = [];
        foreach ($cases as [$finding, $scenario, $at, $index]) {
            $olderImage = $scenario === 'vulnerable' && $index === 0 ? $images[1] : null;
            $this->seedHistory($finding, $scenario, $at, $now, $images[$index % 2], $olderImage);
            $this->db->update('finding', ['created_at' => $at->format('Y-m-d H:i:s')], ['id' => $finding->getId()]);
            if (in_array($scenario, ['review', 'machine', 'vulnerable'], true)) {
                $this->seedContact($finding, $scenario, $now, $index);
            }
            if ($scenario === 'machine' && $index < 2) {
                $bundleFindings[] = $finding;
            }
        }
        $this->seedBundle($bundleFindings, $now->modify('-1 day'));
        // Round bases include the recipient's operator territory recorded by the bundle.
        foreach ($cases as [$finding, $scenario, , $index]) {
            if (in_array($scenario, ['machine', 'vulnerable'], true)) {
                $this->seedRound($finding, $scenario, $now, $index);
            }
        }
        $this->seedStages($cases, $bundleFindings, $now);
        $this->seedInbox($cases);
        $profile = $this->profiles->save([
            'action' => 'create',
            'name' => 'Demo · neutral disclosure',
            'instructions' => 'Use a short, neutral opening and a courteous closing. Keep the technical section separate.',
            'example_names' => ['Generic opening and closing'],
            'example_texts' => ["Hello [security team],\n\nI would like to share a security finding for your review.\n\n[technical findings]\n\nThank you for looking into this.\n[reporter]"],
        ]);
        $this->profiles->setDefault($profile['id'], $profile['revision'], $this->profiles->defaultSelection()['revision']);

        return ['artifacts' => $generation, 'reviewId' => $cases[0][0]->getId(),
            'detailId' => $cases[2][0]->getId(), 'findingCount' => count($cases)];
    }

    private function seedHistory(Finding $finding, string $scenario, \DateTimeImmutable $at, \DateTimeImmutable $now, string $image, ?string $olderImage): void
    {
        $confirmed = in_array($scenario, ['machine', 'vulnerable', 'reported'], true);
        $assessment = in_array($scenario, ['vulnerable', 'reported', 'e5-manual'], true) ? ManualAssessment::CONFIRMED : null;
        $firstResult = match (true) {
            $confirmed, in_array($scenario, ['fixed', 'e5-open', 'e5-expired'], true) => RetestResult::STILL_VULNERABLE,
            $scenario === 'timeout' => RetestResult::ERROR,
            $scenario === 'pending' => RetestResult::PENDING,
            default => RetestResult::INCONCLUSIVE,
        };
        if ($olderImage !== null) {
            $this->capture($finding, $scenario, $at->modify('+1 minute'), $olderImage);
        }
        $first = $this->retest($finding, $at->modify('+2 minutes'), $firstResult, $confirmed, $scenario === 'protection');
        $job = $this->capture($finding, $scenario, $at->modify('+3 minutes'), $image);
        if ($scenario !== 'missing-image') {
            $first->setScreenshotPath($job->getScreenshotPath());
        }
        if ($confirmed || $assessment !== null) {
            $finding->setStatus($scenario === 'reported' ? FindingStatus::REPORTED : FindingStatus::VERIFIED);
        }
        if ($scenario === 'reported') {
            $finding->setContactedAt($at->modify('+2 days'))->setNotifiedOwnerAt($at->modify('+2 days'));
        }
        if ($assessment !== null) {
            $this->assess($finding, $assessment, $at->modify('+12 minutes'), $first);
        }

        $latest = $first;
        if ($scenario === 'fixed') {
            $latest = $this->retest($finding, $at->modify('+3 days'), RetestResult::FIXED);
            $finding->setStatus(FindingStatus::FIXED);
            $this->assess($finding, ManualAssessment::FIXED, $at->modify('+4 days'), $latest);
        } elseif (str_starts_with($scenario, 'e5-')) {
            $latest = $this->retest($finding, $now->modify($scenario === 'e5-expired' ? '-16 days' : '-2 days'), RetestResult::INCONCLUSIVE);
            $transition = ['previousStatus' => FindingStatus::VERIFIED, 'decision' => RetestReviewState::MANUAL_REVIEW];
            if ($scenario !== 'e5-manual') {
                $dueAt = $latest->getFinishedAt()->modify('+14 days');
                $transition = array_replace($transition, ['decision' => RetestReviewState::FIXED,
                    'previousReviewState' => null, 'previousManualAssessment' => null, 'previousAssessedAt' => null,
                    'reviewDueAt' => $dueAt->format(DATE_ATOM)]);
                $finding->markFixedAfterInconclusiveRetest($dueAt, $latest->getId());
            }
            $latest->setRawResult($latest->getRawResult() + ['inconclusiveTransition' => $transition]);
        } elseif ($firstResult === RetestResult::INCONCLUSIVE) {
            $finding->setReviewState(ReviewState::MANUAL_CHECKING);
        }
        $finding->setLastRetestedAt($latest->getFinishedAt());
        if (in_array($scenario, ['machine', 'vulnerable', 'timeout', 'reported'], true)) {
            $finding->setNextDueAt($now->modify($scenario === 'timeout' ? '-1 day' : '+5 days'));
        }
        $this->entities->flush();
        $runs = $first === $latest ? [$first] : [$first, $latest];
        foreach ($runs as $run) {
            $this->db->update('retest_run', [
                'created_at' => $run->getStartedAt()->format('Y-m-d H:i:s'),
                'updated_at' => ($run->getFinishedAt() ?? $run->getStartedAt())->format('Y-m-d H:i:s'),
            ], ['id' => $run->getId()]);
        }

        if ($firstResult !== RetestResult::PENDING) {
            $text = match ($scenario) {
                'protection' => 'Just a moment. Verify you are human. Cloudflare',
                'fixed' => 'Preview available without guest input.',
                default => 'Fictional account preview. Reference '.$finding->getExpectedEvidence().'.',
            };
            if ($scenario === 'timeout') {
                $text = null;
            }
            $status = $latest->getHttpStatus();
            $raw = $text === null ? null : '<html><body><p>'.$text.'</p></body></html>';
            $observation = $this->cribrum->process($finding, [
                'schema' => 1, 'contentType' => $raw === null ? null : 'text/html', 'httpStatus' => $status,
                'finalUrl' => $latest->getFinalUrl(), 'redirectChain' => [], 'headers' => [],
                'rawHtml' => $raw, 'rawHtmlBytes' => $raw === null ? null : strlen($raw), 'rawHtmlTruncated' => false,
                'domText' => $text, 'domTextBytes' => $text === null ? null : strlen($text), 'domTextTruncated' => false,
                ...($scenario === 'timeout' ? ['error' => 'Navigation timed out'] : []),
            ], retestRunId: $latest->getId(), dialogSeen: $confirmed, dialogText: $confirmed ? $finding->getExpectedEvidence() : null,
                requestContextSha256: WorkerProofResolver::requestContextSha256($finding));
            if ($observation?->getClassification() === null) {
                throw new \RuntimeException('Could not classify synthetic observation for '.$scenario.'.');
            }
        }
    }

    private function retest(Finding $finding, \DateTimeImmutable $at, string $result, bool $confirmed = false, bool $protection = false): RetestRun
    {
        $raw = ['pocRevision' => $finding->getPocRevision(), 'pocUrl' => $finding->getPocUrl()];
        if ($confirmed) {
            $raw += ['proofContext' => WorkerProofResolver::captureContext($finding),
                'dialogEvents' => [['message' => $finding->getExpectedEvidence()]]];
        }
        if ($protection) {
            $raw += ['challengeDetected' => true, 'challengeCleared' => false];
        }
        $run = (new RetestRun())->setFinding($finding)->setMode(RetestMode::BROWSER)->setResult($result)->setStartedAt($at)->setRawResult($raw);
        if ($result !== RetestResult::PENDING) {
            $run->setFinishedAt($at->modify('+4 seconds'));
            if ($result === RetestResult::ERROR) {
                $run->setErrorMessage('Navigation timed out');
            } else {
                $run->setFinalUrl($finding->getPocUrl())->setHttpStatus($protection ? 403 : 200);
            }
        }
        $this->entities->persist($run);

        return $run;
    }

    private function assess(Finding $finding, string $assessment, \DateTimeImmutable $at, RetestRun $reference): void
    {
        $finding->setManualAssessment($assessment, null, $at)
            ->setReviewState($assessment === ManualAssessment::FIXED ? ReviewState::CONFIRMED_FIXED : ReviewState::MANUALLY_CHECKED);
        $this->entities->persist(new FindingAssessment($finding, $assessment, null, $at, $reference->getId(),
            knownObservationIds: [$reference->getId()]));
    }

    private function capture(Finding $finding, string $scenario, \DateTimeImmutable $at, string $image): ScreenshotJob
    {
        $job = (new ScreenshotJob())->setFinding($finding)->setUrl($finding->getPocUrl())->setRequestedAt($at)
            ->setCaptureMetadata(['pocRevision' => $finding->getPocRevision(), 'synthetic' => true]);
        if ($scenario === 'pending') {
            $job->setStatus(ScreenshotJobStatus::QUEUED)->setActiveKey($finding->getId());
        } elseif ($scenario === 'timeout') {
            $job->setStatus(ScreenshotJobStatus::FAILED)->setErrorMessage('Navigation timed out')->setAttempts(2)
                ->setStartedAt($at)->setFinishedAt($at->modify('+8 seconds'));
        } else {
            $stored = $this->artifacts->storeContents($finding, $image, 'synthetic-placeholder.png');
            $job->setStatus(ScreenshotJobStatus::AVAILABLE)->setAttempts(1)->setStartedAt($at)
                ->setCapturedAt($at->modify('+3 seconds'))->setFinishedAt($at->modify('+4 seconds'))->setScreenshotPath($stored->relativePath);
            $this->entities->persist((new Evidence())->setFinding($finding)->setKind(EvidenceKind::SCREENSHOT)
                ->setFilePath($stored->relativePath)->setSha256($stored->sha256));
            if ($scenario === 'missing-image') {
                $this->artifacts->deleteFile($stored->relativePath);
            }
        }
        $this->entities->persist($job);

        return $job;
    }

    private function seedContact(Finding $finding, string $scenario, \DateTimeImmutable $now, int $index): void
    {
        $host = $finding->getDomain()->getHostname();
        $address = 'security@'.$host;
        $source = 'https://'.$host.'/.well-known/security.txt';
        $at = $now->modify('-1 day');
        $this->db->insert('contact_work_item', ['finding_id' => $finding->getId(), 'added_at' => $at->getTimestamp() + $index]);
        if ($scenario === 'review' && $index === 0) {
            return; // A board entry awaiting any research or route.
        }

        $job = new ContactResearchJob();
        $job->id = Uuid::v7()->toRfc4122();
        $job->finding = $finding;
        $job->provider = 'security_txt';
        $job->hostname = $host;
        $job->caseBinding = ContactDiscoveryService::bindingFor($this->db, $finding)['fingerprint'];
        $job->consent = false;
        $job->worklistOnly = true;
        $job->state = $scenario === 'review' && $index === 1 ? 'queued' : 'completed';
        $job->createdAt = $at;
        $job->leaseUntil = null;
        $job->error = null;
        $this->entities->persist($job);
        if ($job->state === 'completed') {
            $discovery = new ContactDiscovery();
            $discovery->id = $job->id;
            $discovery->finding = $finding;
            $discovery->provider = $job->provider;
            $discovery->fetchedAt = $at;
            $body = "Contact: mailto:$address\nPreferred-Languages: en, de\nExpires: ".$now->modify('+180 days')->format(DATE_ATOM);
            $result = $scenario === 'review' ? new ContactDiscoveryResult('not_found', $source)
                : (new SecurityTxtProvider(new MockHttpClient()))->parse($body, $source, $now);
            $discovery->result = $result->toArray();
            $this->entities->persist($discovery);
        }
        $this->entities->flush();
        if ($scenario === 'vulnerable') {
            $this->routes->save($finding, ['mode' => 'suggestion', 'revision' => 'none', 'attempt_id' => $job->id, 'contact_index' => '0']);
        }
    }

    private function seedRound(Finding $finding, string $scenario, \DateTimeImmutable $now, int $index): void
    {
        $language = $index % 2 === 0 ? 'en' : 'de';
        $staged = $scenario === 'vulnerable' && in_array($index, [1, 4], true);
        $basis = ReportRoundCatalog::json($staged ? $this->rounds->basis($finding, $language, true)['basis']
            : $this->email->roundBasis($finding, $language, $scenario === 'vulnerable'));
        $round = Uuid::v7()->toRfc4122();
        $draft = Uuid::v7()->toRfc4122();
        $state = ['open', 'accepted', 'stopped'][$index % 3];
        $review = $state === 'accepted' ? Uuid::v7()->toRfc4122() : null;
        $created = $now->modify('-1 day')->getTimestamp() + $index;
        $this->db->insert('ai_text_round', ['id' => $round, 'finding_id' => $finding->getId(), 'basis' => $basis,
            'basis_hash' => hash('sha256', $basis), 'state' => $state, 'accepted_id' => $review !== null ? $draft : null,
            'accepted_review' => $review, 'created_at' => $created]);
        $this->db->insert('ai_text_job', ['id' => $draft, 'round_id' => $round, 'kind' => 'writer', 'identity' => hash('sha256', $draft),
            'config' => ReportRoundCatalog::json(['manual' => ['program' => 'manual', 'model' => 'Demo writer']]),
            'state' => 'done', 'created_at' => $created, 'result' => ReportRoundCatalog::json($language === 'de' ? [
                'subject' => 'Sicherheitsmeldung zur Prüfung', 'opening' => 'Guten Tag, ich möchte Ihnen einen Hinweis zur Prüfung geben.',
                'closing' => 'Vielen Dank für Ihre Zeit.',
            ] : [
                'subject' => 'Security report for review', 'opening' => 'Hello security team, I am sharing a report for your review.',
                'closing' => 'Thank you for your time.',
            ])]);
        if ($review !== null) {
            $result = ['verdict' => 'approved', 'feedback' => 'The introduction and closing are neutral.'];
            if ($staged) {
                $result += ['checks' => array_fill_keys(ReportRoundAdapter::DISCLOSURE_CHECKS, true),
                    'coverage' => [true], 'openPoints' => []];
            }
            $this->db->insert('ai_text_job', ['id' => $review, 'round_id' => $round, 'kind' => 'review',
                'parent_id' => $draft, 'identity' => hash('sha256', $review), 'state' => 'done', 'created_at' => $created + 10,
                'config' => ReportRoundCatalog::json(['manual' => ['program' => 'manual', 'model' => 'Demo reviewer']]),
                'result' => ReportRoundCatalog::json($result)]);
        }
    }

    private function seedStages(array $cases, array $bundle, \DateTimeImmutable $now): void
    {
        $basis = function (Finding $finding): array {
            $snapshot = $this->db->fetchOne('SELECT snapshot_sha256 FROM finding_report_current WHERE finding_id=? AND is_current=1', [$finding->getId()]);
            $binding = ContactDiscoveryService::bindingFor($this->db, $finding);
            return ['snapshot'=>$snapshot, 'hash'=>hash('sha256', $snapshot.$binding['fingerprint'])];
        };
        $fixtures = [
            'machine:0' => [2, 4, 'waiting', 'contact_decision'],
            'machine:2' => [1, 1, 'running', null],
            'machine:3' => [1, 1, 'blocked', 'research_budget'],
            'vulnerable:0' => [3, 3, 'done', null],
            'vulnerable:1' => [5, 5, 'waiting', 'gmail_ready'],
            'vulnerable:2' => [5, 5, 'waiting', 'draft_removed'],
            'vulnerable:3' => [4, 4, 'waiting', 'review_decision'],
            'vulnerable:4' => [5, 5, 'waiting', 'gmail_ready'],
        ];
        foreach ($cases as [$finding, $scenario, , $index]) {
            if (!isset($fixtures[$scenario.':'.$index])) continue;
            [$stage, $target, $state, $reason] = $fixtures[$scenario.':'.$index];
            $findingId = $finding->getId();
            $id = Uuid::v7()->toRfc4122();
            $at = $now->modify('-2 days')->getTimestamp() + $index;
            $details = ['coverage'=>'checked', 'language'=>$index % 2 === 0 ? 'en' : 'de', 'gmail'=>'batch',
                'web'=>0, 'hunter'=>0, 'profile'=>null, 'ruleCatalog'=>null, 'snapshot'=>$basis($finding)['snapshot']];
            if ($reason === 'contact_decision') {
                $attempt = $this->db->fetchOne('SELECT id FROM contact_discovery WHERE finding_id=?', [$findingId]);
                $operator = (new OperatorDirectory($this->db))->resolve($finding->getDomain()->getHostname(), null, $now);
                $member = $bundle[1];
                $details += ['research'=>['security_txt'=>$attempt], 'summary'=>['security_txt'=>['state'=>'found', 'contacts'=>1]],
                    'operator'=>$operator['operatorRef'], 'operatorBasis'=>$operator['evidenceHash'],
                    'members'=>[$member->getId()=>$basis($member)['hash']]];
            }
            if ($stage >= 3) {
                $round = $this->db->fetchAssociative('SELECT id,accepted_review FROM ai_text_round WHERE finding_id=?', [$findingId]);
                $writer = $this->db->fetchOne("SELECT id FROM ai_text_job WHERE round_id=? AND kind='writer'", [$round['id']]);
                $details += ['round'=>$round['id'], 'writer'=>$writer, 'output'=>'email',
                    'contactRevision'=>$this->routes->state($finding)['revision']];
                if ($reason === 'gmail_ready') {
                    $draft = $this->emails->draft($finding, $round['id'], $writer, withReviewMembers: true);
                    $details += ['review'=>$round['accepted_review'], 'reviewHash'=>DisclosureStageQueue::reviewHash($draft)];
                }
                if ($stage === 3) {
                    $this->db->insert('ai_text_attempt', ['id'=>(string) Uuid::v7(), 'job_id'=>$writer, 'attempt_no'=>1,
                        'pool'=>'demo', 'state'=>'done', 'started'=>$at, 'expires'=>$at + 60, 'finished'=>$at + 1,
                        'reserved'=>20000, 'calculated'=>15000, 'simulated'=>0]);
                }
            }
            if ($reason === 'draft_removed') {
                $details['gmailDispatch'] = $at;
                $receipt = ['attempt_id'=>$id, 'finding_id'=>$findingId, 'case_key'=>'demo/'.$findingId,
                    'account'=>'reports@example.org', 'recipient'=>'security@'.$finding->getDomain()->getHostname(),
                    'subject'=>'Synthetic security report', 'language'=>$details['language'],
                    'fingerprint'=>hash('sha256', $id), 'content_sha256'=>hash('sha256', $id.'demo'),
                    'state'=>'verified', 'draft_id'=>'demo-draft', 'message_id'=>'demo-message',
                    'created_at'=>date(DATE_ATOM, $at), 'updated_at'=>date(DATE_ATOM, $at)];
                $this->db->insert('gmail_draft_attempt', $receipt);
                GmailDraftTracking::register($this->db, $receipt, $details['contactRevision']);
                $this->db->update('gmail_draft_follow_up', ['status'=>'deleted', 'due_at'=>$at + 86400], ['attempt_id'=>$id]);
            }
            $initial = ['stage'=>1, 'target'=>$target, 'state'=>'running', 'reason'=>null, 'at'=>$at];
            $event = ['stage'=>$stage, 'target'=>$target, 'state'=>$state, 'reason'=>$reason, 'at'=>$at + 60];
            $this->db->insert('disclosure_stage_run', array_diff_key($event, ['at'=>true]) + ['id'=>$id, 'finding_id'=>$findingId, 'basis'=>$basis($finding)['hash'],
                'updated_at'=>$event['at'], 'details'=>ReportRoundCatalog::json($details),
                'history'=>ReportRoundCatalog::json($stage === 1 && $state === 'running' ? [$initial] : [$initial, $event])]);
        }
    }

    private function seedInbox(array $cases): void
    {
        $now = new \DateTimeImmutable('now', new \DateTimeZone('Europe/Berlin'));
        $reminders = [
            'review:2' => ['-2 days', 'Rückmeldung im Meldeportal prüfen'],
            'reported:3' => ['today', 'Status der gemeldeten Korrektur erfragen'],
            'machine:3' => ['+4 days', 'Kontakt für den nächsten Bericht prüfen'],
            'timeout:3' => [null, 'Neuen Prüftermin vereinbaren'],
        ];
        $followUps = [
            'reported:2' => $now->setTime(0, 0),
            'vulnerable:3' => $now->modify('+8 days'),
        ];
        foreach ($cases as [$finding, $scenario, , $index]) {
            $key = $scenario.':'.$index;
            $findingId = $finding->getId();
            if (isset($reminders[$key])) {
                [$when, $step] = $reminders[$key];
                $this->db->insert('disclosure_reminder', [
                    'finding_id' => $findingId,
                    'due_on' => $when === null ? '' : $now->modify($when)->format('Y-m-d'),
                    'next_step' => $step,
                    'revision' => (string) Uuid::v7(),
                    'changed_at' => $now->format('Y-m-d H:i:s'),
                ]);
            }
            if (!isset($followUps[$key])) continue;

            $due = $followUps[$key];
            $sent = $due->modify('-14 days');
            $id = (string) Uuid::v7();
            $receipt = [
                'attempt_id' => $id, 'finding_id' => $findingId, 'case_key' => 'demo/'.$findingId,
                'account' => 'reports@example.test', 'recipient' => 'security@'.$finding->getDomain()->getHostname(),
                'subject' => 'Synthetic report follow-up', 'language' => 'de',
                'fingerprint' => hash('sha256', $id), 'content_sha256' => hash('sha256', $id.'demo'),
                'state' => 'verified', 'draft_id' => 'demo-draft-'.$id, 'message_id' => 'demo-message-'.$id,
                'created_at' => $sent->format(DATE_ATOM), 'updated_at' => $now->format(DATE_ATOM),
            ];
            $this->db->insert('gmail_draft_attempt', $receipt);
            GmailDraftTracking::register($this->db, $receipt);
            $this->db->update('gmail_draft_follow_up', [
                'status' => 'sent', 'due_at' => $due->getTimestamp(),
                'sent_at' => $sent->getTimestamp(), 'sent_on' => $sent->format('Y-m-d'),
                'reply_checked_at' => $now->getTimestamp(),
            ], ['attempt_id' => $id]);
        }
    }

    /** @param list<Finding> $findings */
    private function seedBundle(array $findings, \DateTimeImmutable $at): void
    {
        $operators = new OperatorDirectory($this->db);
        $evidence = static function (Finding $finding, string $path, string $quote) use ($at): OperatorEvidence {
            $host = $finding->getDomain()->getHostname();
            return new OperatorEvidence($host, 'https://'.$host.$path, $quote, hash('sha256', $quote), $at);
        };
        $operator = $operators->recordSeat('de:synthetic-demo:paper-lantern', 'Paper Lantern Demo Cooperative',
            '1 Fictional Square, Example City', 'DE', $evidence($findings[0], '/legal', 'Fictional operator seat in Germany.'));
        $candidates = [];
        foreach ($findings as $finding) {
            $host = $finding->getDomain()->getHostname();
            $scope = $operators->recordHost($operator['operatorRef'], 'operator', $evidence($finding, '/legal', 'Synthetic scope for '.$host));
            $snapshot = $this->db->fetchAssociative('SELECT revision, snapshot_sha256 FROM finding_report_current WHERE finding_id=?', [$finding->getId()]);
            $candidates[] = new BundleCandidate($finding->getId(), $host, $scope, true, 'pass', 'eligible',
                (int) $snapshot['revision'], $snapshot['snapshot_sha256'], hash('sha256', $finding->getUrl()));
        }
        // The demo has no foreign registry, because no external processes share this database.
        $foreign = new class implements ForeignClaimRegistry {
            public function synchronized(callable $operation): mixed { return $operation(); }
            public function conflict(array $resourceKeys): ?string { return null; }
        };
        $claims = new OperatorClaims($this->db, $operators, $foreign);
        $bundle = $claims->claimBundle('synthetic-demo-bundle', 1, 'demo-fixtures', $candidates, EpcSepaList::load());
        $claims->release($bundle['claim'], 'Synthetic example complete');
    }
}
