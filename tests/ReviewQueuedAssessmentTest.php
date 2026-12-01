<?php

namespace App\Tests;

use App\Controller\ReviewController;
use App\Dto\RetestResultData;
use App\Entity\Domain;
use App\Entity\Evidence;
use App\Entity\Finding;
use App\Entity\RetestRun;
use App\Service\BrowserRetestClientInterface;
use App\Service\BrowserScreenshotClientInterface;
use App\Service\CribrumClaimService;
use App\Service\EvidenceStorageInterface;
use App\Service\RetestService;
use App\Service\ReviewQueueService;
use App\Service\ReviewTrail;
use App\Value\RetestResult;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Symfony\Bridge\PhpUnit\ClockMock;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Uid\Uuid;

final class ReviewQueuedAssessmentTest extends DatabaseTestCase
{
    private Session $session;
    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->session = new Session(new MockArraySessionStorage());
        $retest = $this->createMock(BrowserRetestClientInterface::class);
        $retest->expects(self::never())->method('retest');
        self::getContainer()->set(BrowserRetestClientInterface::class, $retest);
        $screenshots = $this->createMock(BrowserScreenshotClientInterface::class);
        $screenshots->expects(self::never())->method('capture');
        $screenshots->expects(self::never())->method('waitUntilReady');
        self::getContainer()->set(BrowserScreenshotClientInterface::class, $screenshots);
    }

    public function testPreviewIsReadOnlyAndReturnsFiveExactCardsWithoutMovingTheCurrentTrail(): void
    {
        $findings = [];
        for ($i = 0; $i < 7; ++$i) $findings[] = $this->finding('preview-'.$i);
        $html = $this->request('/review')->getContent();
        [, $form] = $this->fields($html);
        $trail = $this->session->get('studio_review_trails');
        $snapshot = $this->snapshot();
        $this->entityManager->getConnection()->executeStatement('PRAGMA query_only = ON');
        $response = $this->request('/review/preview?trail='.$form['trail_id'].'&after='.$findings[0]->getId().'&limit=5');
        $this->entityManager->getConnection()->executeStatement('PRAGMA query_only = OFF');
        self::assertSame(200, $response->getStatusCode());
        $preview = $this->json($response);
        self::assertSame(array_map(static fn (Finding $finding): string => $finding->getId(), array_slice($findings, 1, 5)), array_column($preview['cards'], 'id'));
        self::assertFalse($preview['exhausted']);
        self::assertSame($snapshot, $this->snapshot());
        self::assertSame($trail, $this->session->get('studio_review_trails'));
        foreach ($preview['cards'] as $index => $card) {
            [, $fields] = $this->fields($card['html']);
            self::assertSame($findings[$index]->getId(), $fields['after']);
            self::assertNotEmpty($fields['queued_token']);
            self::assertSame($form['trail_version'], $fields['trail_version']);
            self::assertStringNotContainsString('return=%2Freview%2Fpreview', $card['html'], 'Language switches must return to the displayed card, not the JSON endpoint.');
        }
        // The native form shown before prefetch remains valid.
        self::assertSame(303, $this->request('/review/'.$findings[0]->getId().'/assessment', 'POST', $form + ['assessment' => 'fixed'])->getStatusCode());
    }

    public function testContactBoardHandoffIsLocalOptionalAndAtomicWithTheHumanReview(): void
    {
        $db = $this->entityManager->getConnection();
        foreach (['20261022000000', '20261124000000', '20261124030000', '20261124040000', '20261124060000', '20261124070000'] as $version) {
            require_once dirname(__DIR__).'/migrations/Version'.$version.'.php';
            $class = 'DoctrineMigrations\\Version'.$version;
            $migration = new $class($db, new \Psr\Log\NullLogger());
            $migration->up(new \Doctrine\DBAL\Schema\Schema());
            foreach ($migration->getSql() as $sql) $db->executeStatement($sql->getStatement());
        }
        $a = $this->finding('default-off');
        $b = $this->finding('single-opt-in');
        $c = $this->finding('opt-out');
        $d = $this->finding('fixed');
        $e = $this->finding('default-on');
        $reviewed = \App\Service\AssessmentHistoryProjection::confirmedManuallySql($db);
        $isConfirmed = static fn(Finding $case): bool => (bool)$db->fetchOne('SELECT 1 FROM finding f WHERE f.id=? AND '.$reviewed, [$case->getId()]);

        $assertContactSwitch = static function (string $html, bool $checked): void {
            $document = new \DOMDocument();
            @$document->loadHTML($html);
            $xpath = new \DOMXPath($document);
            $switch = $xpath->query('//input[@role="switch" and @type="checkbox" and @form="review-assessment-form" and @name="contact_board" and @value="1"]')->item(0);
            self::assertInstanceOf(\DOMElement::class, $switch);
            self::assertSame($checked, $switch->hasAttribute('checked'));
        };
        $page = $this->request('/review');
        $assertContactSwitch($page->getContent(), false);
        [$path, $first] = $this->fields($page->getContent());
        $next = $this->request($path, 'POST', $first + ['assessment'=>'confirmed']);
        self::assertSame(303, $next->getStatusCode());
        self::assertTrue($isConfirmed($a));
        self::assertCount(0, $this->rows('contact_work_item'));

        [, $second] = $this->fields($this->request($next->headers->get('Location'))->getContent());
        $second += ['contact_board'=>'1', 'assessment'=>'confirmed', 'operation_id'=>Uuid::v7()->toRfc4122()];
        $db->executeStatement("CREATE TRIGGER refuse_board_test_receipt BEFORE INSERT ON review_queued_assessment_receipt BEGIN SELECT RAISE(ABORT,'fixture'); END");
        self::assertSame(500, $this->queued($b, $second)->getStatusCode());
        self::assertFalse($isConfirmed($b));
        self::assertCount(0, $this->rows('contact_work_item'));
        $db->executeStatement('DROP TRIGGER refuse_board_test_receipt');
        self::assertSame(200, $this->queued($b, $second)->getStatusCode());
        self::assertTrue($isConfirmed($b));
        self::assertSame([$b->getId()], array_column($this->rows('contact_work_item'), 'finding_id'));
        $db->delete('contact_work_item', ['finding_id'=>$b->getId()]);
        self::assertSame(200, $this->queued($b, $second)->getStatusCode());
        self::assertCount(0, $this->rows('contact_work_item'));

        self::getContainer()->get(\App\Service\SettingsService::class)->save(['review.contact_board'=>'1']);
        foreach ([[$c,'confirmed','0'], [$d,'fixed','1'], [$e,'confirmed','1']] as [$case, $verdict, $stage]) {
            $html = $this->request('/review')->getContent();
            $assertContactSwitch($html, true);
            [$path, $fields] = $this->fields($html);
            self::assertSame('/review/'.$case->getId().'/assessment', $path);
            $next = $this->request($path, 'POST', ['assessment'=>$verdict, 'contact_board'=>$stage] + $fields);
            self::assertSame(303, $next->getStatusCode());
        }
        self::assertTrue($isConfirmed($c));
        self::assertFalse($isConfirmed($d));
        self::assertTrue($isConfirmed($e));
        self::assertSame([$e->getId()], array_column($this->rows('contact_work_item'), 'finding_id'));
        self::assertStringContainsString('/ai/contact-queue?page=1#case-'.$e->getId(), $this->request($next->headers->get('Location'))->getContent());
        self::assertTrue(self::getContainer()->get(\App\Service\ReportProjectionService::class)->isCurrent($e));
        $detail = $this->finding('detail-verdict');
        [$detailPath, $fields] = $this->fields($this->request('/findings/'.$detail->getId())->getContent(), 'assessment-form');
        $confirmed = $this->request($detailPath, 'POST', ['assessment'=>'confirmed','contact_board'=>'1'] + $fields);
        self::assertSame(302, $confirmed->getStatusCode());
        self::assertStringContainsString('message=', $confirmed->headers->get('Location'));
        self::assertTrue($isConfirmed($detail));
        self::assertTrue(self::getContainer()->get(\App\Service\ContactWorklist::class)->contains($detail->getId()));
        self::assertTrue(self::getContainer()->get(\App\Service\ReportProjectionService::class)->isCurrent($detail));
        $db->update('finding_assessment', ['source'=>'import'], ['finding_id'=>$e->getId()]);
        self::assertFalse($isConfirmed($e));
        foreach (['contact_research_job','ai_text_job','gmail_draft_attempt'] as $table) self::assertCount(0, $this->rows($table));
    }

    public function testQueuedCardsSaveWithOriginalVersionAndReplayCannotDuplicateOrUndoBack(): void
    {
        $a = $this->finding('a'); $b = $this->finding('b'); $c = $this->finding('c');
        [, $first] = $this->fields($this->request('/review')->getContent());
        $preview = $this->json($this->request('/review/preview?trail='.$first['trail_id'].'&after='.$a->getId()));
        [, $second] = $this->fields($preview['cards'][0]['html']);
        $first += ['assessment' => 'confirmed', 'operation_id' => Uuid::v7()->toRfc4122()];
        $second += ['assessment' => 'fixed', 'operation_id' => Uuid::v7()->toRfc4122()];
        self::assertSame(200, $this->queued($a, $first)->getStatusCode());
        self::assertSame(200, $this->queued($b, $second)->getStatusCode());
        self::assertSame('confirmed', $this->assessment($a));
        self::assertSame('fixed', $this->assessment($b));
        $replay = $this->json($this->queued($a, $first));
        self::assertTrue($replay['replayed']);
        self::assertCount(2, $this->rows('finding_assessment'));
        self::assertCount(2, $this->rows('review_queued_assessment_receipt'));
        $trail = $this->session->get('studio_review_trails')[$first['trail_id']];
        self::assertSame([$a->getId(), $b->getId()], array_column($trail['entries'], 'id'));
        self::assertSame(2, $trail['version']);

        $current = $this->request($preview['cards'][1]['url'])->getContent();
        [$backPath, $backFields] = $this->fields($current, 'review-back-form');
        $back = $this->request($backPath, 'POST', $backFields);
        self::assertSame(303, $back->getStatusCode());
        self::assertSame('fixed', $this->assessment($b));
        self::assertCount(0, $this->rows('finding_assessment_cancellation'));
        $previous = $this->request($back->headers->get('Location'))->getContent();
        [$resetPath, $resetFields] = $this->fields($previous, 'review-reset-form');
        self::assertSame(303, $this->request($resetPath, 'POST', $resetFields + ['confirm_reset' => '1'])->getStatusCode());
        self::assertNull($this->assessment($b));
        self::assertNull($this->assessment($c));
        $trailAfterReset = $this->session->get('studio_review_trails');
        self::assertTrue($this->json($this->queued($b, $second))['replayed']);
        self::assertSame($trailAfterReset, $this->session->get('studio_review_trails'));
        self::assertNull($this->assessment($b));
        self::assertCount(2, $this->rows('finding_assessment'));
        self::assertCount(1, $this->rows('finding_assessment_cancellation'));
        self::assertSame(409, $this->queued($b, array_replace($second, ['assessment' => 'confirmed']))->getStatusCode());
    }

    public function testExpiredFormsCannotHandOffAndIndependentClassificationCanBeReviewed(): void
    {
        $db = $this->entityManager->getConnection();
        foreach (['20261124060000', '20261124070000'] as $version) {
            require_once dirname(__DIR__).'/migrations/Version'.$version.'.php';
            $class = 'DoctrineMigrations\\Version'.$version;
            $migration = new $class($db, new \Psr\Log\NullLogger());
            $migration->up(new \Doctrine\DBAL\Schema\Schema());
            foreach ($migration->getSql() as $sql) {
                $db->executeStatement($sql->getStatement());
            }
        }
        self::assertTrue(self::getContainer()->get(\App\Service\ContactWorklist::class)->available());
        $finding = $this->finding('expiring')->setStatus('verified');
        $this->entityManager->flush();
        $id = $finding->getId();
        $run = self::getContainer()->get(RetestService::class)->recordBrowserResult($finding, new RetestResultData(RetestResult::INCONCLUSIVE));
        [, $queueFields] = $this->fields($this->request('/review?kind=inconclusive&images=all')->getContent());
        [$caseAction, $caseFields] = $this->fields($this->request('/findings/'.$id)->getContent(), 'assessment-form');

        $db->update('finding', ['fixed_review_due_at' => (new \DateTimeImmutable('-1 second'))->format('Y-m-d H:i:s')], ['id' => $id]);
        $decision = ['assessment' => 'confirmed', 'contact_board' => '1'];
        $queued = $this->queued($finding, $decision + ['operation_id' => Uuid::v7()->toRfc4122()] + $queueFields);
        self::assertSame(409, $queued->getStatusCode());
        self::assertStringContainsString('Die Prüffrist ist abgelaufen.', $this->json($queued)['message']);
        self::assertSame(409, $this->request($caseAction, 'POST', $decision + $caseFields)->getStatusCode());
        foreach (['finding_assessment', 'contact_work_item', 'contact_research_job', 'review_queued_assessment_receipt'] as $table) {
            self::assertSame([], $this->rows($table));
        }
        self::assertSame(0, self::getContainer()->get(ReviewQueueService::class)->get(['images' => 'all'])->total);

        $db->executeStatement('CREATE TABLE finding_report_revision (finding_id TEXT, revision INTEGER, snapshot_json TEXT)');
        $db->executeStatement('CREATE VIEW finding_report_current AS SELECT r.*, 1 AS is_current FROM finding_report_revision r WHERE revision = (SELECT MAX(revision) FROM finding_report_revision WHERE finding_id = r.finding_id)');
        $accepted = [
            'decisionRevision' => 1, 'legacyBasis' => ['verified' => true], 'gate' => 'eligible',
            'tags' => ['internal_information_exposed'], 'components' => [], 'reasonCodes' => [],
        ];
        $change = array_replace($accepted, [
            'decisionRevision' => 2, 'tags' => ['coverage_limited'], 'gate' => 'no_mail',
            'decidedAt' => (new \DateTimeImmutable())->format(DATE_ATOM), 'interpretationOnly' => true,
        ]);
        foreach ([$accepted, $change] as $snapshot) {
            $db->insert('finding_report_revision', ['finding_id' => $id, 'revision' => $snapshot['decisionRevision'], 'snapshot_json' => json_encode($snapshot, JSON_THROW_ON_ERROR)]);
        }
        $queue = self::getContainer()->get(ReviewQueueService::class);
        self::assertSame(1, $queue->get(['kind' => 'changed', 'images' => 'all'])->total);
        self::assertSame(0, $queue->get(['kind' => 'inconclusive', 'images' => 'all'])->total);
        $expiredAt = $db->fetchOne('SELECT fixed_review_due_at FROM finding WHERE id = ?', [$id]);
        $db->update('finding', ['fixed_review_due_at' => (new \DateTimeImmutable('+1 day'))->format('Y-m-d H:i:s')], ['id' => $id]);
        self::assertSame(1, $queue->get(['kind' => 'changed', 'images' => 'all'])->total);
        self::assertSame(1, $queue->get(['kind' => 'inconclusive', 'images' => 'all'])->total);
        self::assertSame(1, $queue->get(['images' => 'all'])->total);
        $db->update('finding', ['fixed_review_due_at' => $expiredAt], ['id' => $id]);
        $trails = self::getContainer()->get(ReviewTrail::class);
        $trail = $trails->displayed($this->session, $trails->open($this->session, null), [
            'id' => $id, 'kind' => 'changed', 'images' => 'all', 'after' => null,
            'evidence' => null, 'fingerprint' => $queue->fingerprint($id), 'explicit' => true,
        ]);
        $card = $this->request('/review?kind=changed&images=all&trail='.$trail['id'].'&card='.$id);
        self::assertSame(200, $card->getStatusCode());
        self::assertStringContainsString('value="acknowledge_change">', $card->getContent());
        [$action, $fields] = $this->fields($card->getContent());
        self::assertSame(303, $this->request($action, 'POST', ['assessment' => 'acknowledge_change'] + $fields)->getStatusCode());
        self::assertSame(0, $queue->get(['kind' => 'changed', 'images' => 'all'])->total);
        self::assertSame('fixed', $db->fetchOne('SELECT status FROM finding WHERE id = ?', [$id]));
        self::assertSame($run->getId(), $db->fetchOne('SELECT fixed_review_observation_id FROM finding WHERE id = ?', [$id]));
        self::assertNull($this->assessment($finding));
        self::assertSame([], $this->rows('contact_work_item'));
    }

    public function testStaleFailureRemainsEligibleAndDoesNotPreventNextQueuedSave(): void
    {
        $a = $this->finding('changed'); $b = $this->finding('unchanged');
        [, $first] = $this->fields($this->request('/review')->getContent());
        $preview = $this->json($this->request('/review/preview?trail='.$first['trail_id'].'&after='.$a->getId()));
        [, $second] = $this->fields($preview['cards'][0]['html']);
        $this->entityManager->getConnection()->executeStatement('UPDATE finding SET private_notes = ? WHERE id = ?', ['concurrent edit', $a->getId()]);
        $failed = $this->queued($a, $first + ['assessment' => 'confirmed', 'operation_id' => Uuid::v7()->toRfc4122()]);
        self::assertSame(409, $failed->getStatusCode());
        self::assertSame('failed', $this->json($failed)['outcome']);
        self::assertNull($this->assessment($a));
        self::assertSame(200, $this->queued($b, $second + ['assessment' => 'fixed', 'operation_id' => Uuid::v7()->toRfc4122()])->getStatusCode());
        self::assertSame($a->getId(), self::getContainer()->get(ReviewQueueService::class)->get([])->detail->finding->getId());
        self::assertCount(1, $this->rows('review_queued_assessment_receipt'));
        $trail = $this->session->get('studio_review_trails')[$first['trail_id']];
        self::assertSame([$b->getId()], array_column($trail['entries'], 'id'));
    }

    public function testReceiptWriteFailureRollsBackAssessmentAndDoesNotLeakStorageError(): void
    {
        $finding = $this->finding('atomic');
        [, $fields] = $this->fields($this->request('/review')->getContent());
        $snapshot = $this->snapshot();
        $this->entityManager->getConnection()->executeStatement("CREATE TRIGGER queued_receipt_fixture_failure BEFORE INSERT ON review_queued_assessment_receipt BEGIN SELECT RAISE(ABORT, 'private fixture storage error'); END");
        try {
            $response = $this->queued($finding, $fields + ['assessment' => 'confirmed', 'operation_id' => Uuid::v7()->toRfc4122()]);
            self::assertSame(500, $response->getStatusCode());
            self::assertStringNotContainsString('private fixture', $response->getContent());
            self::assertSame($snapshot, $this->snapshot());
            self::assertNull($this->assessment($finding));
        } finally {
            $this->entityManager->getConnection()->executeStatement('DROP TRIGGER queued_receipt_fixture_failure');
        }
    }

    public function testSignedContextForeignEvidenceAndNativeNavigationBoundaries(): void
    {
        $a = $this->finding('a'); $b = $this->finding('b');
        [, $fields] = $this->fields($this->request('/review')->getContent());
        $base = $fields + ['assessment' => 'fixed', 'operation_id' => Uuid::v7()->toRfc4122()];
        self::assertSame(403, $this->queued($a, array_replace($base, ['queued_card' => $fields['queued_card'].'a']))->getStatusCode());
        $foreign = $this->entityManager->getConnection()->fetchOne('SELECT id FROM evidence WHERE finding_id = ?', [$b->getId()]);
        self::assertSame(400, $this->queued($a, array_replace($base, ['displayed_evidence_id' => $foreign]))->getStatusCode());
        $preview = $this->json($this->request('/review/preview?trail='.$fields['trail_id'].'&after='.$a->getId()));
        [, $second] = $this->fields($preview['cards'][0]['html']);
        self::assertSame(303, $this->request('/review/'.$a->getId().'/assessment', 'POST', $base)->getStatusCode());
        self::assertSame(409, $this->queued($b, $second + ['assessment' => 'fixed', 'operation_id' => Uuid::v7()->toRfc4122()])->getStatusCode());
        self::assertNull($this->assessment($b));
        self::assertCount(0, $this->rows('review_queued_assessment_receipt'));
    }

    public function testDurableDeferralRollsBackWithItsReceiptAndReplaysAfterReload(): void
    {
        $finding = $this->finding('offline deferral');
        $page = $this->request('/review')->getContent();
        [, $card] = $this->fields($page);
        [$defer, $fields] = $this->fields($page, 'review-quick-defer-form');
        $form = ['note' => 'Offline fixture', 'outbox' => '1', 'operation_id' => Uuid::v7()->toRfc4122()]
            + $fields + $card;
        $path = str_replace('/defer', '/queued-defer', $defer);
        $reloaded = $this->request('/review?trail='.$card['trail_id'])->getContent();
        $stale = $this->request($path, 'POST', $form);
        self::assertSame(409, $stale->getStatusCode());
        self::assertStringContainsString('Review-Durchlauf wurde inzwischen fortgesetzt', $this->json($stale)['message']);
        self::assertSame([], $this->rows('finding_review_disposition'));
        self::assertSame([], $this->rows('review_queued_assessment_receipt'));
        [, $card] = $this->fields($reloaded);
        [, $fields] = $this->fields($reloaded, 'review-quick-defer-form');
        $form = $fields + $card + $form;
        $db = $this->entityManager->getConnection();
        $db->update('finding', ['private_notes' => 'concurrent edit'], ['id' => $finding->getId()]);
        self::assertSame(409, $this->request($path, 'POST', $form)->getStatusCode());
        self::assertSame([], $this->rows('finding_review_disposition'));
        self::assertSame([], $this->rows('review_queued_assessment_receipt'));
        $db->update('finding', ['private_notes' => null], ['id' => $finding->getId()]);

        $db->executeStatement("CREATE TRIGGER fail_defer_receipt BEFORE INSERT ON review_queued_assessment_receipt BEGIN SELECT RAISE(ABORT, 'fixture'); END");
        self::assertSame(500, $this->request($path, 'POST', $form)->getStatusCode());
        self::assertSame([], $this->rows('finding_review_disposition'));
        $db->executeStatement('DROP TRIGGER fail_defer_receipt');
        $saved = $this->request($path, 'POST', $form);
        self::assertSame(200, $saved->getStatusCode());
        $this->request('/review?trail='.$card['trail_id']);
        $replay = $this->request($path, 'POST', $form);
        self::assertSame(200, $replay->getStatusCode());
        self::assertTrue($this->json($replay)['replayed']);
        self::assertSame(409, $this->request($path, 'POST', array_replace($form, ['note' => 'different intent']))->getStatusCode());
        self::assertCount(1, $this->rows('review_queued_assessment_receipt'));
        $disposition = $this->rows('finding_review_disposition')[0];
        self::assertSame(1, (int) $disposition['revision']);
        self::assertSame('Offline fixture', $disposition['note']);
    }

    public function testMissingReceiptMigrationKeepsNativeFormsAvailable(): void
    {
        $finding = $this->finding('native fallback');
        $this->entityManager->getConnection()->executeStatement('DROP TABLE review_queued_assessment_receipt');
        [, $fields] = $this->fields($this->request('/review')->getContent());
        self::assertArrayNotHasKey('queued_card', $fields);
        self::assertSame(503, $this->request('/review/preview?trail='.$fields['trail_id'])->getStatusCode());
        self::assertSame(303, $this->request('/review/'.$finding->getId().'/assessment', 'POST', $fields + ['assessment' => 'fixed'])->getStatusCode());
    }

    public function testReloadInvalidatesPrefetchedCardsEvenWhenTrailVersionHasNotAdvanced(): void
    {
        $a = $this->finding('same version a'); $b = $this->finding('same version b');
        [, $initial] = $this->fields($this->request('/review')->getContent());
        $preview = $this->json($this->request('/review/preview?trail='.$initial['trail_id'].'&after='.$a->getId()));
        [, $cached] = $this->fields($preview['cards'][0]['html']);
        [, $reloaded] = $this->fields($this->request('/review?trail='.$initial['trail_id'])->getContent());
        self::assertSame($initial['trail_version'], $reloaded['trail_version']);
        self::assertSame(409, $this->queued($b, $cached + ['assessment' => 'fixed', 'outbox' => '1', 'operation_id' => Uuid::v7()->toRfc4122()])->getStatusCode());
        self::assertNull($this->assessment($b));
        self::assertSame(200, $this->queued($a, $reloaded + ['assessment' => 'fixed', 'operation_id' => Uuid::v7()->toRfc4122()])->getStatusCode());
    }

    #[RunInSeparateProcess]
    public function testOnlyMatchingReceiptsReplayAnExpiredOutboxCard(): void
    {
        ClockMock::register(ReviewController::class);
        ClockMock::withClockMock(time());
        try {
            $saved = $this->finding('receipt before expiry');
            $pending = $this->finding('first write after expiry');
            [, $first] = $this->fields($this->request('/review')->getContent());
            $preview = $this->json($this->request('/review/preview?trail='.$first['trail_id'].'&after='.$saved->getId()));
            [, $second] = $this->fields($preview['cards'][0]['html']);
            $first += ['assessment' => 'confirmed', 'outbox' => '1', 'operation_id' => Uuid::v7()->toRfc4122()];
            $second += ['assessment' => 'fixed', 'outbox' => '1', 'operation_id' => Uuid::v7()->toRfc4122()];
            self::assertSame(200, $this->queued($saved, $first)->getStatusCode());

            ClockMock::sleep(3601);
            $expired = $this->queued($pending, $second);
            self::assertSame(409, $expired->getStatusCode());
            self::assertStringContainsString('abgelaufen', $this->json($expired)['message']);
            self::assertNull($this->assessment($pending));
            $replay = $this->queued($saved, $first);
            self::assertSame(200, $replay->getStatusCode());
            self::assertTrue($this->json($replay)['replayed']);
            self::assertSame(409, $this->queued($saved, array_replace($first, ['assessment' => 'fixed']))->getStatusCode());
            self::assertCount(1, $this->rows('finding_assessment'));
            self::assertCount(1, $this->rows('review_queued_assessment_receipt'));
        } finally {
            ClockMock::withClockMock(false);
        }
    }

    public function testMarkerPatchInvalidatesTheOldCardAndObservationUntilRetested(): void
    {
        $finding = $this->finding('marker change');
        $finding->setExpectedEvidence('MARKER-OLD');
        $oldRun = (new RetestRun())->setFinding($finding)->setMode('browser')->setResult(RetestResult::INCONCLUSIVE)
            ->setFinishedAt(new \DateTimeImmutable());
        $this->entityManager->persist($oldRun);
        $this->entityManager->flush();
        $original = $this->request('/review')->getContent();
        self::assertStringContainsString('class="review-observation-value" data-result="inconclusive"', $original);
        self::assertStringContainsString('<option value="'.$oldRun->getId().'"', $original);
        [, $oldCard] = $this->fields($original);
        $assessment = ['assessment' => 'confirmed', 'outbox' => '1', 'operation_id' => Uuid::v7()->toRfc4122(), 'observation_id' => $oldRun->getId()];
        $path = '/api/findings/'.$finding->getId().'/intake-configuration';
        self::assertSame(1, preg_match('/data-intake-configuration-token="([^"]+)"/', $this->request('/')->getContent(), $matches));
        $markerPatch = ['_token' => $matches[1], 'payload' => 'MARKER-NEW', 'expectedPrevious' => ['payload' => 'MARKER-OLD']];
        self::assertSame(200, $this->request($path, 'PATCH', $markerPatch)->getStatusCode());
        self::assertSame(409, $this->queued($finding, $assessment + $oldCard)->getStatusCode());

        $freshPage = $this->request('/review?trail='.$oldCard['trail_id'])->getContent();
        self::assertStringContainsString('class="review-observation-value" data-result="unchecked"', $freshPage);
        self::assertStringNotContainsString('<option value="'.$oldRun->getId().'"', $freshPage);
        [, $freshCard] = $this->fields($freshPage);
        $staleObservation = $this->queued($finding, $assessment + $freshCard);
        self::assertSame(409, $staleObservation->getStatusCode());
        self::assertStringContainsString('früheren Kennzeichen', $this->json($staleObservation)['message']);
        self::assertNull($this->assessment($finding));
        self::assertSame([], $this->rows('review_queued_assessment_receipt'));

        self::assertSame(200, $this->request($path, 'PATCH', array_replace($markerPatch, [
            'payload' => 'MARKER-OLD', 'expectedPrevious' => ['payload' => 'MARKER-NEW'],
        ]))->getStatusCode());
        $returned = $this->request('/review?trail='.$oldCard['trail_id'])->getContent();
        self::assertStringContainsString('class="review-observation-value" data-result="unchecked"', $returned);
        $currentFinding = $this->entityManager->find(Finding::class, $finding->getId());
        $freshRun = self::getContainer()->get(RetestService::class)->recordBrowserResult(
            $currentFinding, new RetestResultData(RetestResult::INCONCLUSIVE), noStatusUpdate: true,
        );
        $retested = $this->request('/review?trail='.$oldCard['trail_id'])->getContent();
        self::assertStringContainsString('class="review-observation-value" data-result="inconclusive"', $retested);
        self::assertStringContainsString('<option value="'.$freshRun->getId().'"', $retested);
        [, $retestedCard] = $this->fields($retested);
        self::assertSame(200, $this->queued($finding, ['observation_id' => $freshRun->getId()] + $assessment + $retestedCard)->getStatusCode());
        self::assertSame($freshRun->getId(), $this->rows('finding_assessment')[0]['observation_id']);
    }

    public function testObservationFromPocRevisionZeroCannotBeUsedOnARevisionOneCard(): void
    {
        $finding = $this->finding('PoC change');
        self::assertSame(0, $finding->getPocRevision());
        $oldRun = self::getContainer()->get(RetestService::class)->recordBrowserResult(
            $finding, new RetestResultData(RetestResult::INCONCLUSIVE), noStatusUpdate: true,
        );
        $original = $this->request('/review')->getContent();
        self::assertStringContainsString('<option value="'.$oldRun->getId().'"', $original);
        [, $oldCard] = $this->fields($original);

        $finding->setPocUrl($finding->getUrl().'?revision=1', 1);
        $this->entityManager->flush();
        $url = '/review?trail='.$oldCard['trail_id'];
        $updated = $this->request($url)->getContent();
        self::assertStringContainsString('class="review-observation-value" data-result="unchecked"', $updated);
        self::assertStringNotContainsString('<option value="'.$oldRun->getId().'"', $updated);
        [, $freshCard] = $this->fields($updated);
        $assessment = ['assessment' => 'confirmed', 'outbox' => '1', 'operation_id' => Uuid::v7()->toRfc4122()];
        $rejected = $this->queued($finding, ['observation_id' => $oldRun->getId()] + $assessment + $freshCard);
        self::assertSame(409, $rejected->getStatusCode());
        self::assertStringContainsString('früheren PoC-Revision', $this->json($rejected)['message']);
        self::assertNull($this->assessment($finding));
        self::assertSame([], $this->rows('review_queued_assessment_receipt'));

        $currentFinding = $this->entityManager->find(Finding::class, $finding->getId());
        $newRun = self::getContainer()->get(RetestService::class)->recordBrowserResult(
            $currentFinding, new RetestResultData(RetestResult::INCONCLUSIVE), noStatusUpdate: true,
        );
        $retested = $this->request($url)->getContent();
        self::assertStringContainsString('<option value="'.$newRun->getId().'"', $retested);
        self::assertStringNotContainsString('<option value="'.$oldRun->getId().'"', $retested);
        [, $retestedCard] = $this->fields($retested);
        self::assertSame(200, $this->queued($finding, ['observation_id' => $newRun->getId()] + $assessment + $retestedCard)->getStatusCode());
        self::assertSame($newRun->getId(), $this->rows('finding_assessment')[0]['observation_id']);
    }

    public function testQueuedClaimSelectionPreservesCertaintyAndImmutableHistoryOnReceiptReplay(): void
    {
        $finding = $this->finding('queued selected claims');
        $claims = self::getContainer()->get(CribrumClaimService::class);
        $deselected = $claims->apply($finding, 'local_file_inclusion', 'suspected', true, 'manual', ['fixture/manual']);
        $selected = $claims->apply($finding, 'information_disclosure', 'observed', false, 'manual');
        $unselected = $claims->apply($finding, 'error_disclosure', 'observed', false, 'manual');
        $classifier = $claims->apply($finding, 'sql_injection', 'suspected', false, 'classifier');
        $html = $this->request('/review')->getContent();
        self::assertMatchesRegularExpression('/data-review-claims>.*data-review-poc>/s', $html);
        [, $fields] = $this->fields($html);
        $beforeRevisions = $this->rows('finding_claim_revision');
        $beforeClaims = array_column($this->rows('finding_claim'), null, 'claim');
        $fields += ['assessment' => 'confirmed', 'operation_id' => Uuid::v7()->toRfc4122(), 'claim_selection' => [
            'local_file_inclusion' => ['revision' => (string) $deselected->revision],
            'information_disclosure' => ['revision' => (string) $selected->revision, 'selected' => '1'],
            'error_disclosure' => ['revision' => (string) $unselected->revision],
            'sql_injection' => ['revision' => (string) $classifier->revision],
        ]];
        $response = $this->queued($finding, $fields);
        self::assertSame(200, $response->getStatusCode(), $response->getContent());
        $savedClaims = array_column($this->rows('finding_claim'), null, 'claim');
        self::assertSame('confirmed', $this->assessment($finding));
        self::assertSame('rejected', $savedClaims['local_file_inclusion']['state']);
        self::assertSame(0, $savedClaims['local_file_inclusion']['report_selected']);
        self::assertSame(2, $savedClaims['local_file_inclusion']['revision']);
        self::assertSame('observed', $savedClaims['information_disclosure']['state'], 'Selecting a claim must not silently promote its certainty.');
        self::assertSame(1, $savedClaims['information_disclosure']['report_selected']);
        self::assertSame('manual', $savedClaims['information_disclosure']['source']);
        self::assertSame($beforeClaims['error_disclosure'], $savedClaims['error_disclosure']);
        self::assertSame($beforeClaims['sql_injection'], $savedClaims['sql_injection'], 'A case verdict must not adopt an unchanged classifier claim.');
        $savedRevisions = $this->rows('finding_claim_revision');
        self::assertCount(count($beforeRevisions) + 2, $savedRevisions);
        self::assertSame($beforeRevisions, array_slice($savedRevisions, 0, count($beforeRevisions)), 'Earlier decision revisions must remain byte-for-byte unchanged.');
        $snapshot = $this->snapshot();
        self::assertTrue($this->json($this->queued($finding, $fields))['replayed']);
        self::assertSame($snapshot, $this->snapshot(), 'Receipt replay must not append another claim revision or assessment.');
        self::assertSame($savedRevisions, $this->rows('finding_claim_revision'));
        self::assertCount(1, $this->rows('review_queued_assessment_receipt'));
    }

    public function testQueuedStaleClaimRevisionRejectsAssessmentAndReceiptAtomically(): void
    {
        $finding = $this->finding('queued stale revision');
        $claims = self::getContainer()->get(CribrumClaimService::class);
        $claim = $claims->apply($finding, 'information_disclosure', 'observed', false, 'manual');
        [, $fields] = $this->fields($this->request('/review')->getContent());
        $before = $this->snapshot();
        $trail = $this->session->get('studio_review_trails');
        $fields += ['assessment' => 'confirmed', 'operation_id' => Uuid::v7()->toRfc4122(), 'claim_selection' => [
            'information_disclosure' => ['revision' => (string) ($claim->revision + 1), 'selected' => '1'],
        ]];
        // The case fingerprint is still current: this reaches the independent
        // claim-revision validation rather than failing only its outer fence.
        $response = $this->queued($finding, $fields);
        self::assertSame(409, $response->getStatusCode());
        self::assertStringContainsString('Schwachstellen-Revision', $this->json($response)['message']);
        self::assertSame('failed', $this->json($response)['outcome']);
        self::assertSame($before, $this->snapshot());
        self::assertSame($trail, $this->session->get('studio_review_trails'));
        self::assertNull($this->assessment($finding));
        self::assertCount(0, $this->rows('review_queued_assessment_receipt'));
        // A rejected operation has no receipt and may be corrected explicitly.
        $fields['claim_selection']['information_disclosure']['revision'] = (string) $claim->revision;
        self::assertSame(200, $this->queued($finding, $fields)->getStatusCode());
        self::assertCount(1, $this->rows('review_queued_assessment_receipt'));
        self::assertCount(2, $this->rows('finding_claim_revision'));
    }

    private function finding(string $label): Finding
    {
        $domain = $this->entityManager->getRepository(Domain::class)->findOneBy(['hostname' => 'localhost']);
        if (!$domain instanceof Domain) {
            $domain = (new Domain())->setHostname('localhost')->setScheme('http');
            $this->entityManager->persist($domain);
        }
        $finding = (new Finding())->setDomain($domain)->setTitle($label)->setType('other')->setSeverity('medium')
            ->setUrl('http://localhost/fixture/'.rawurlencode($label))->setMethod('GET')->setStatus('new');
        $this->entityManager->persist($finding);
        $this->entityManager->flush();
        $created = sprintf('2026-01-%02d 12:00:00', ++$this->sequence);
        $this->entityManager->getConnection()->executeStatement('UPDATE finding SET created_at = ? WHERE id = ?', [$created, $finding->getId()]);
        $this->entityManager->refresh($finding);
        $stored = self::getContainer()->get(EvidenceStorageInterface::class)->storeContents($finding, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aG1sAAAAASUVORK5CYII=', true), 'fixture.png');
        $image = (new Evidence())->setFinding($finding)->setKind('screenshot')->setFilePath($stored->relativePath);
        $this->entityManager->persist($image);
        $this->entityManager->flush();
        return $finding;
    }

    private function request(string $path, string $method = 'GET', array $parameters = []): Response
    {
        $request = Request::create($path, $method, $parameters);
        $request->setSession($this->session);
        $response = self::$kernel->handle($request);
        self::$kernel->terminate($request, $response);
        return $response;
    }

    private function fields(string $html, string $id = 'review-assessment-form'): array
    {
        $document = new \DOMDocument(); @$document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($document);
        $form = $xpath->query('//form[@id="'.$id.'"]')->item(0);
        self::assertNotNull($form);
        $fields = [];
        foreach ($xpath->query('.//input[@type="hidden"]', $form) as $field) $fields[$field->getAttribute('name')] = $field->getAttribute('value');
        return [$form->getAttribute('action'), $fields];
    }

    private function queued(Finding $finding, array $fields): Response { return $this->request('/review/'.$finding->getId().'/queued-assessment', 'POST', $fields); }
    private function json(Response $response): array { return json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR); }
    private function assessment(Finding $finding): mixed { return $this->entityManager->getConnection()->fetchOne('SELECT manual_assessment FROM finding WHERE id = ?', [$finding->getId()]); }
    private function rows(string $table): array { return $this->entityManager->getConnection()->fetchAllAssociative('SELECT * FROM '.$table.' ORDER BY rowid'); }
    private function snapshot(): array
    {
        $snapshot = [];
        foreach (['finding', 'finding_assessment', 'finding_claim', 'finding_claim_revision', 'cribrum_review_selection', 'cribrum_review_selection_event', 'cribrum_rule_review_hint', 'evidence', 'retest_run', 'screenshot_job', 'review_queued_assessment_receipt'] as $table) $snapshot[$table] = $this->rows($table);
        return $snapshot;
    }
}
