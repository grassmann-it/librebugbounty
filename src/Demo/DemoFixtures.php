<?php

declare(strict_types=1);

namespace App\Demo;

use App\Cribrum\CribrumClassifier;
use App\Cribrum\ReportPolicy;
use App\Dto\ContactDiscoveryResult;
use App\Entity\ContactDiscovery;
use App\Entity\Domain;
use App\Entity\Evidence;
use App\Entity\Finding;
use App\Entity\FindingAssessment;
use App\Entity\RetestRun;
use App\Entity\ScreenshotJob;
use App\Pipeline\FindingState\RetestReviewState;
use App\Service\ContactRouteService;
use App\Service\CribrumClaimService;
use App\Service\CribrumObservationStore;
use App\Service\CribrumProcessingService;
use App\Service\IntakeProfileResolver;
use App\Service\LegacyCohortService;
use App\Service\LocalEvidenceStorage;
use App\Service\ReportProjectionService;
use App\Service\SecurityTxtProvider;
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
    private readonly ContactRouteService $routes;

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
        $this->routes = new ContactRouteService($this->db);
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

        foreach ($cases as [$finding, $scenario, $at, $index]) {
            $olderImage = $scenario === 'vulnerable' && $index === 0 ? $images[1] : null;
            $this->seedHistory($finding, $scenario, $at, $now, $images[$index % 2], $olderImage);
            $this->db->update('finding', ['created_at' => $at->format('Y-m-d H:i:s')], ['id' => $finding->getId()]);
            if (in_array($scenario, ['review', 'machine', 'vulnerable'], true)) {
                $this->seedContact($finding, $scenario, $now);
            }
        }
        $this->seedInbox($cases);

        return ['artifacts' => $generation, 'reviewId' => $cases[0][0]->getId(),
            'detailId' => $cases[2][0]->getId(), 'findingCount' => count($cases)];
    }

    /** @param list<array{Finding, string, \DateTimeImmutable, int}> $cases */
    private function seedInbox(array $cases): void
    {
        $now = new \DateTimeImmutable('now', new \DateTimeZone('Europe/Berlin'));
        $reminders = [
            'review:2' => ['-2 days', 'Rückmeldung im Meldeportal prüfen'],
            'reported:3' => ['today', 'Status der gemeldeten Korrektur erfragen'],
            'machine:3' => ['+4 days', 'Kontakt für den nächsten Bericht prüfen'],
            'timeout:3' => [null, 'Neuen Prüftermin vereinbaren'],
        ];
        foreach ($cases as [$finding, $scenario, , $index]) {
            $key = $scenario.':'.$index;
            if (!isset($reminders[$key])) {
                continue;
            }

            [$when, $step] = $reminders[$key];
            $this->db->insert('disclosure_reminder', [
                'finding_id' => $finding->getId(),
                'due_on' => $when === null ? '' : $now->modify($when)->format('Y-m-d'),
                'next_step' => $step,
                'revision' => (string) Uuid::v7(),
                'changed_at' => $now->format('Y-m-d H:i:s'),
            ]);
        }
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

    private function seedContact(Finding $finding, string $scenario, \DateTimeImmutable $now): void
    {
        $host = $finding->getDomain()->getHostname();
        $address = 'security@'.$host;
        $source = 'https://'.$host.'/.well-known/security.txt';
        $body = "Contact: mailto:$address\nPreferred-Languages: en, de\nExpires: ".$now->modify('+180 days')->format(DATE_ATOM);
        $result = $scenario === 'review' ? new ContactDiscoveryResult('not_found', $source)
            : (new SecurityTxtProvider(new MockHttpClient()))->parse($body, $source, $now);

        $discovery = new ContactDiscovery();
        $discovery->id = Uuid::v7()->toRfc4122();
        $discovery->finding = $finding;
        $discovery->provider = 'security_txt';
        $discovery->fetchedAt = $now->modify('-1 day');
        $discovery->result = $result->toArray();
        $this->entities->persist($discovery);
        $this->entities->flush();

        if ($scenario === 'vulnerable') {
            $this->routes->save($finding, ['mode' => 'suggestion', 'revision' => 'none', 'attempt_id' => $discovery->id, 'contact_index' => '0']);
        }
    }
}
