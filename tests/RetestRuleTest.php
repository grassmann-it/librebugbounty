<?php

namespace App\Tests;

use App\Command\EvidenceRefreshCommand;
use App\Command\ReviewOneCommand;
use App\Command\ReviewScanCommand;
use App\Dto\RetestResultData;
use App\Entity\Domain;
use App\Entity\Finding;
use App\Entity\RetestRun;
use App\Repository\DomainRepository;
use App\Service\BrowserRetestClientInterface;
use App\Service\EvidenceStorageInterface;
use App\Service\FindingService;
use App\Service\RecheckPolicy;
use App\Service\RetestService;
use App\Service\ReviewQueueService;
use App\Service\ReviewService;
use App\Service\SettingsService;
use App\Service\ValidationService;
use App\Tests\Support\ReviewBrowserTransportStub;
use App\Value\FindingStatus;
use App\Value\ManualAssessment;
use App\Value\RetestResult;
use App\Value\ReviewState;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManager;
use Psr\Log\NullLogger;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

final class RetestRuleTest extends DatabaseTestCase
{
    private Session $session;

    protected function setUp(): void
    {
        parent::setUp();
        $this->session = new Session(new MockArraySessionStorage());
        $browser = $this->createMock(BrowserRetestClientInterface::class);
        $browser->expects(self::never())->method('retest');
        self::getContainer()->set(BrowserRetestClientInterface::class, $browser);
    }

    public static function manualConfirmationReferences(): iterable
    {
        yield 'without selecting an observation' => [false];
        yield 'with an earlier vulnerable observation selected' => [true];
    }

    #[DataProvider('manualConfirmationReferences')]
    public function testManualConfirmationAfterAutomaticInconclusiveOnlyQueuesAnotherReview(bool $selectEarlier): void
    {
        $finding = $this->finding();
        $earlier = $selectEarlier ? $this->record($finding, RetestResult::STILL_VULNERABLE) : null;
        $this->record($finding, RetestResult::INCONCLUSIVE);
        $assessments = self::getContainer()->get(FindingService::class);
        $assessments->assess($finding, ManualAssessment::CONFIRMED, observationId: $earlier?->getId());
        $this->record($finding, RetestResult::STILL_VULNERABLE);
        $later = $this->record($finding, RetestResult::INCONCLUSIVE);

        self::assertSame(FindingStatus::VERIFIED, $finding->getStatus());
        self::assertSame(ManualAssessment::CONFIRMED, $finding->getManualAssessment());
        self::assertSame(ReviewState::MANUALLY_CHECKED, $finding->getReviewState());
        self::assertNull($finding->getFixedReviewDueAt());
        self::assertSame('manual_review', $later->getRawResult()['inconclusiveTransition']['decision']);
        $view = self::getContainer()->get(ReviewQueueService::class)->get(['kind' => 'changed', 'images' => 'all']);
        self::assertSame($finding->getId(), $view->detail?->finding->getId());
        self::assertSame([$later->getId()], array_column($view->triggeringObservations, 'id'));
    }

    public function testAutomaticVulnerableToInconclusivePersistsFixedStatusAndDefaultDeadline(): void
    {
        $finding = $this->finding(FindingStatus::REPORTED);
        $this->record($finding, RetestResult::STILL_VULNERABLE);
        $run = $this->record($finding, RetestResult::INCONCLUSIVE);
        $this->entityManager->clear();
        $finding = $this->entityManager->find(Finding::class, $finding->getId());

        self::assertSame(FindingStatus::FIXED, $finding->getStatus());
        self::assertNull($finding->getManualAssessment());
        self::assertNull($finding->getNextDueAt());
        $deadline = $run->getFinishedAt()->modify('+14 days')->format(DATE_ATOM);
        self::assertSame($deadline, $finding->getFixedReviewDueAt()?->format(DATE_ATOM));
        self::assertSame($deadline, $run->getRawResult()['inconclusiveTransition']['reviewDueAt']);
        self::assertSame(FindingStatus::REPORTED, $run->getRawResult()['inconclusiveTransition']['previousStatus']);
        self::assertSame(RetestResult::INCONCLUSIVE, $run->getResult());
        $view = self::getContainer()->get(ReviewQueueService::class)->get(['kind' => 'inconclusive', 'images' => 'all']);
        self::assertSame($finding->getId(), $view->detail?->finding->getId());
        self::assertSame(1, $view->total);

        $this->record($finding, RetestResult::INCONCLUSIVE);
        self::assertSame($deadline, $finding->getFixedReviewDueAt()?->format(DATE_ATOM));
    }

    public static function retestEntryPoints(): iterable
    {
        foreach (['single', 'review:one', 'review:scan', 'evidence:refresh'] as $entryPoint) {
            yield "$entryPoint, E5-A after a PoC change" => [$entryPoint, true];
            yield "$entryPoint, E5-B" => [$entryPoint, false];
        }
    }

    #[DataProvider('retestEntryPoints')]
    public function testRetestEntryPointsAgreeOnE5(string $entryPoint, bool $manual): void
    {
        $finding = $this->finding();
        $assessments = self::getContainer()->get(FindingService::class);
        $this->record($finding, $manual ? RetestResult::INCONCLUSIVE : RetestResult::STILL_VULNERABLE);
        if ($manual) {
            $assessments->assess($finding, ManualAssessment::CONFIRMED);
            $finding->setPocUrl('http://fixture.localhost/revised', 1);
            $this->entityManager->flush();
        }
        $browser = new ReviewBrowserTransportStub([RetestResult::INCONCLUSIVE, RetestResult::INCONCLUSIVE]);
        $container = self::getContainer();
        $retests = new RetestService(
            $this->entityManager, $this->entityManager->getRepository(RetestRun::class), $browser,
            $container->get(ValidationService::class), $container->get(EvidenceStorageInterface::class),
            $container->get(RecheckPolicy::class),
        );
        $review = new ReviewService($this->entityManager->getRepository(Finding::class), $retests, $browser, $this->entityManager);
        match ($entryPoint) {
            'single' => $retests->retest($finding),
            'review:one' => self::assertSame(0, (new CommandTester(new ReviewOneCommand($assessments, $review)))->execute(['finding-id' => $finding->getId()])),
            'review:scan' => self::assertSame(0, (new CommandTester(new ReviewScanCommand($review)))->execute([])),
            'evidence:refresh' => self::assertSame(0, (new CommandTester(new EvidenceRefreshCommand(
                $container->get(DomainRepository::class), $this->entityManager->getRepository(Finding::class),
                $retests, $container->get(ValidationService::class), $review,
            )))->execute(['--finding-id' => $finding->getId()])),
        };
        self::assertSame($entryPoint === 'single' ? ['chromium'] : ['chromium', 'firefox'], $browser->browserCalls);
        $this->entityManager->refresh($finding);
        $transitions = $this->entityManager->getConnection()->fetchAllAssociative(
            "SELECT id, finished_at, json_extract(raw_result, '$.inconclusiveTransition.decision') AS decision
             FROM retest_run WHERE finding_id = ? AND json_extract(raw_result, '$.inconclusiveTransition.decision') IS NOT NULL",
            [$finding->getId()],
        );
        self::assertCount(1, $transitions);
        $transition = $transitions[0];
        self::assertSame($manual ? 'manual_review' : 'fixed', $transition['decision']);
        self::assertSame($manual ? FindingStatus::VERIFIED : FindingStatus::FIXED, $finding->getStatus());
        self::assertSame($manual ? ManualAssessment::CONFIRMED : null, $finding->getManualAssessment());
        self::assertSame($manual ? ReviewState::MANUALLY_CHECKED : null, $finding->getReviewState());
        $expectedDue = $manual ? null : (new \DateTimeImmutable($transition['finished_at']))->modify('+14 days')->format(DATE_ATOM);
        self::assertSame($expectedDue, $finding->getFixedReviewDueAt()?->format(DATE_ATOM));
        self::assertSame($manual ? null : $transition['id'], $finding->getFixedReviewObservationId());
        $view = $container->get(ReviewQueueService::class)->get(['images' => 'all', 'kind' => $manual ? 'changed' : 'inconclusive']);
        self::assertSame(1, $view->total);
        self::assertSame($finding->getId(), $view->detail?->finding->getId());
    }

    public function testLegacyConfirmationUsesItsKnownObservationsAfterPoCChange(): void
    {
        $finding = $this->finding();
        $this->record($finding, RetestResult::INCONCLUSIVE);
        self::getContainer()->get(FindingService::class)->assess($finding, ManualAssessment::CONFIRMED);
        $this->entityManager->getConnection()->executeStatement(
            "UPDATE finding_assessment SET known_observation_states = json_remove(known_observation_states, '$.__automatic_browser_decision') WHERE finding_id = ?",
            [$finding->getId()],
        );
        $finding->setPocUrl('http://fixture.localhost/revised', 1);
        $this->entityManager->flush();
        $this->record($finding, RetestResult::STILL_VULNERABLE);
        $run = $this->record($finding, RetestResult::INCONCLUSIVE);

        self::assertSame('manual_review', $run->getRawResult()['inconclusiveTransition']['decision']);
        self::assertSame(ManualAssessment::CONFIRMED, $finding->getManualAssessment());
        self::assertNull($finding->getFixedReviewDueAt());
    }

    public function testExpiredWindowDropsOutOfQueueAndRetainsHistoryAndFixedStatus(): void
    {
        $finding = $this->finding(FindingStatus::VERIFIED);
        $run = $this->record($finding, RetestResult::INCONCLUSIVE);
        $path = '/review?kind=inconclusive&images=all';
        $form = $this->reviewForm($this->request($path));
        $casePath = '/findings/'.$finding->getId();
        $caseForm = $this->formFields($this->request($casePath), 'assessment-form');
        $this->entityManager->getConnection()->executeStatement(
            'UPDATE finding SET fixed_review_due_at = ? WHERE id = ?',
            [(new \DateTimeImmutable('-1 second'))->format('Y-m-d H:i:s'), $finding->getId()],
        );

        $queue = self::getContainer()->get(ReviewQueueService::class);
        $post = $this->request('/review/'.$finding->getId().'/assessment', 'POST', $form + ['assessment' => 'confirmed']);
        self::assertSame(Response::HTTP_CONFLICT, $post->getStatusCode());
        self::assertStringContainsString('Die Prüffrist ist abgelaufen.', $post->getContent());
        $post = $this->request($casePath.'/assessment', 'POST', $caseForm + ['assessment' => 'confirmed', 'contact_board' => '1']);
        self::assertSame(Response::HTTP_CONFLICT, $post->getStatusCode());
        self::assertStringContainsString('Die Prüffrist ist abgelaufen.', $post->getContent());
        self::assertSame(0, $queue->get(['images' => 'all'])->total);
        $fingerprint = $queue->fingerprint($finding->getId());
        self::assertSame($fingerprint, $queue->resetForReview($finding->getId(), $fingerprint, null));
        $detail = $this->request($casePath);
        self::assertSame(Response::HTTP_OK, $detail->getStatusCode());
        self::assertStringContainsString('Der Fall bleibt behoben.', $detail->getContent());
        self::assertStringContainsString('Nach uneindeutigem Retest automatisch als behoben eingestuft.', $detail->getContent());
        self::assertStringNotContainsString('name="assessment" value="confirmed"', $detail->getContent());
        $loaded = $this->entityManager->find(Finding::class, $finding->getId());
        self::assertSame(FindingStatus::FIXED, $loaded->getStatus());
        $recorded = $this->entityManager->find(RetestRun::class, $run->getId());
        self::assertSame('fixed', $recorded->getRawResult()['inconclusiveTransition']['decision']);
        $this->record($loaded, RetestResult::STILL_VULNERABLE);
        self::assertSame(FindingStatus::FIXED, $loaded->getStatus());
        self::assertSame($run->getId(), $loaded->getFixedReviewObservationId());

        $correction = $this->formFields($detail, 'expired-fix-correction');
        self::assertSame(400, $this->request($casePath.'/correct-expired-fix', 'POST', $correction)->getStatusCode());
        self::assertSame(403, $this->request($casePath.'/correct-expired-fix', 'POST', $caseForm + ['confirm_correction' => '1'])->getStatusCode());
        self::assertSame(302, $this->request($casePath.'/correct-expired-fix', 'POST', $correction + ['confirm_correction' => '1'])->getStatusCode());
        self::assertSame(409, $this->request($casePath.'/assessment', 'POST', $caseForm + ['assessment' => 'confirmed'])->getStatusCode());
        $loaded = $this->entityManager->find(Finding::class, $finding->getId());
        self::assertSame(FindingStatus::VERIFIED, $loaded->getStatus());
        self::assertNull($loaded->getFixedReviewDueAt());
        self::assertStringContainsString('data-expired-fix-correction', $this->request($casePath)->getContent());
    }

    public function testManualJudgmentWithinConfiguredWindowTakesPrecedence(): void
    {
        $finding = $this->finding(FindingStatus::VERIFIED);
        self::getContainer()->get(SettingsService::class)->save(['recheck.fixed_review_days' => '3']);
        $run = $this->record($finding, RetestResult::INCONCLUSIVE);
        self::assertSame($run->getFinishedAt()->modify('+3 days')->format(DATE_ATOM), $finding->getFixedReviewDueAt()?->format(DATE_ATOM));
        self::getContainer()->get(SettingsService::class)->save(['recheck.fixed_review_days' => '1']);
        self::assertSame($run->getFinishedAt()->modify('+3 days')->format(DATE_ATOM), $finding->getFixedReviewDueAt()?->format(DATE_ATOM));
        $get = $this->request('/review?kind=inconclusive&images=all');
        self::assertStringContainsString('Manuelle Prüfung bis', $get->getContent());
        $form = $this->reviewForm($get);
        $post = $this->request('/review/'.$finding->getId().'/assessment', 'POST', $form + ['assessment' => 'confirmed']);
        self::assertSame(Response::HTTP_SEE_OTHER, $post->getStatusCode(), $post->getContent());

        $loaded = $this->entityManager->find(Finding::class, $finding->getId());
        self::assertSame(FindingStatus::VERIFIED, $loaded->getStatus());
        self::assertSame(ManualAssessment::CONFIRMED, $loaded->getManualAssessment());
        self::assertNull($loaded->getFixedReviewDueAt());
        self::assertSame(0, self::getContainer()->get(ReviewQueueService::class)->get(['images' => 'all'])->total);
    }

    public function testMigrationAddsDeadlineWithoutChangingExistingFinding(): void
    {
        $finding = $this->finding(FindingStatus::VERIFIED);
        $connection = $this->entityManager->getConnection();
        $connection->executeStatement('ALTER TABLE finding DROP COLUMN fixed_review_due_at');

        require_once dirname(__DIR__).'/migrations/Version20261125232005.php';
        $migration = new \DoctrineMigrations\Version20261125232005($connection, new NullLogger());
        $migration->up(new Schema());
        foreach ($migration->getSql() as $query) {
            $connection->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
        }

        self::assertSame(
            ['status' => FindingStatus::VERIFIED, 'fixed_review_due_at' => null],
            $connection->fetchAssociative('SELECT status, fixed_review_due_at FROM finding WHERE id = ?', [$finding->getId()]),
        );
        $trigger = $this->record($finding, RetestResult::INCONCLUSIVE);
        self::assertNotNull($connection->fetchOne('SELECT fixed_review_due_at FROM finding WHERE id = ?', [$finding->getId()]));
        $this->record($finding, RetestResult::INCONCLUSIVE);
        $connection->executeStatement('ALTER TABLE finding DROP COLUMN fixed_review_observation_id');

        require_once dirname(__DIR__).'/migrations/Version20261126155104.php';
        $binding = new \DoctrineMigrations\Version20261126155104($connection, new NullLogger());
        $binding->up(new Schema());
        foreach ($binding->getSql() as $query) {
            $connection->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
        }
        self::assertSame($trigger->getId(), $connection->fetchOne('SELECT fixed_review_observation_id FROM finding WHERE id = ?', [$finding->getId()]));
    }

    public function testAssessmentFromAlreadyLoadedCaseClearsTheNewReviewWindow(): void
    {
        $finding = $this->finding(FindingStatus::VERIFIED);
        $second = new EntityManager($this->entityManager->getConnection(), $this->entityManager->getConfiguration());
        try {
            $current = $second->find(Finding::class, $finding->getId());
            $current->markFixedAfterInconclusiveRetest(new \DateTimeImmutable('+14 days'));
            $second->flush();
            self::assertSame(FindingStatus::VERIFIED, $finding->getStatus());

            self::getContainer()->get(FindingService::class)->assess($finding, ManualAssessment::CONFIRMED);
            $second->refresh($current);
            self::assertSame(FindingStatus::VERIFIED, $current->getStatus());
            self::assertSame(ManualAssessment::CONFIRMED, $current->getManualAssessment());
            self::assertNull($current->getFixedReviewDueAt());
        } finally {
            $second->close();
        }
    }

    private function finding(string $status = FindingStatus::NEW): Finding
    {
        $domain = (new Domain())->setHostname('fixture.localhost')->setScheme('http');
        $finding = (new Finding())->setDomain($domain)->setTitle('Local fixture')->setType('other')
            ->setUrl('http://fixture.localhost/case')->setStatus($status);
        $this->entityManager->persist($domain);
        $this->entityManager->persist($finding);
        $this->entityManager->flush();

        return $finding;
    }

    private function record(Finding $finding, string $result): RetestRun
    {
        return self::getContainer()->get(RetestService::class)->recordBrowserResult($finding, new RetestResultData($result));
    }

    private function request(string $path, string $method = 'GET', array $fields = []): Response
    {
        $request = Request::create($path, $method, $fields);
        $request->setSession($this->session);
        $response = self::$kernel->handle($request);
        self::$kernel->terminate($request, $response);

        return $response;
    }

    private function reviewForm(Response $response): array
    {
        $fields = $this->formFields($response, 'review-assessment-form');
        self::assertNotEmpty($fields['context_token'] ?? null);

        return $fields;
    }

    private function formFields(Response $response, string $form): array
    {
        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        $document = new \DOMDocument();
        $document->loadHTML($response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $fields = [];
        foreach ((new \DOMXPath($document))->query('//form[@id="'.$form.'"]//input[@type="hidden"]') as $input) {
            $fields[$input->getAttribute('name')] = $input->getAttribute('value');
        }
        self::assertNotEmpty($fields['_token'] ?? null);

        return $fields;
    }
}
