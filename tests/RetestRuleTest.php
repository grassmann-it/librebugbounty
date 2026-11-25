<?php

namespace App\Tests;

use App\Dto\RetestResultData;
use App\Entity\Domain;
use App\Entity\Finding;
use App\Entity\RetestRun;
use App\Service\BrowserRetestClientInterface;
use App\Service\FindingService;
use App\Service\RetestService;
use App\Service\ReviewQueueService;
use App\Service\SettingsService;
use App\Value\FindingStatus;
use App\Value\ManualAssessment;
use App\Value\RetestResult;
use App\Value\ReviewState;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManager;
use Psr\Log\NullLogger;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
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

    public function testExpiredWindowDropsOutOfQueueAndRetainsHistoryAndFixedStatus(): void
    {
        $finding = $this->finding(FindingStatus::VERIFIED);
        $run = $this->record($finding, RetestResult::INCONCLUSIVE);
        $path = '/review?kind=inconclusive&images=all';
        $form = $this->reviewForm($this->request($path));
        $this->entityManager->getConnection()->executeStatement(
            'UPDATE finding SET fixed_review_due_at = ? WHERE id = ?',
            [(new \DateTimeImmutable('-1 second'))->format('Y-m-d H:i:s'), $finding->getId()],
        );

        // Use a token for the current database state so only expiry, rather
        // than a stale fingerprint, can reject the original queue submission.
        $queue = self::getContainer()->get(ReviewQueueService::class);
        $stack = self::getContainer()->get(RequestStack::class);
        $request = Request::create($path);
        $request->setSession($this->session);
        $stack->push($request);
        try {
            $form['context_token'] = $queue->contextToken($finding->getId(), $queue->fingerprint($finding->getId()));
        } finally {
            $stack->pop();
        }
        $post = $this->request('/review/'.$finding->getId().'/assessment', 'POST', $form + ['assessment' => 'confirmed']);
        self::assertSame(Response::HTTP_CONFLICT, $post->getStatusCode());
        self::assertStringContainsString('Die Prüffrist ist abgelaufen.', $post->getContent());
        self::assertSame(0, $queue->get(['images' => 'all'])->total);
        $fingerprint = $queue->fingerprint($finding->getId());
        self::assertSame($fingerprint, $queue->resetForReview($finding->getId(), $fingerprint, null));
        $detail = $this->request('/findings/'.$finding->getId());
        self::assertSame(Response::HTTP_OK, $detail->getStatusCode());
        self::assertStringContainsString('Der Fall bleibt behoben.', $detail->getContent());
        self::assertStringContainsString('Nach uneindeutigem Retest automatisch als behoben eingestuft.', $detail->getContent());
        $loaded = $this->entityManager->find(Finding::class, $finding->getId());
        self::assertSame(FindingStatus::FIXED, $loaded->getStatus());
        $recorded = $this->entityManager->find(RetestRun::class, $run->getId());
        self::assertSame('fixed', $recorded->getRawResult()['inconclusiveTransition']['decision']);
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
        $this->record($finding, RetestResult::INCONCLUSIVE);
        self::assertNotNull($connection->fetchOne('SELECT fixed_review_due_at FROM finding WHERE id = ?', [$finding->getId()]));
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
        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        $document = new \DOMDocument();
        $document->loadHTML($response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $fields = [];
        foreach ((new \DOMXPath($document))->query('//form[@id="review-assessment-form"]//input[@type="hidden"]') as $input) {
            $fields[$input->getAttribute('name')] = $input->getAttribute('value');
        }
        self::assertNotEmpty($fields['context_token'] ?? null);

        return $fields;
    }
}
