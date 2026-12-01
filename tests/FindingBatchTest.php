<?php

namespace App\Tests;

use App\Controller\FindingBatchController;
use App\Entity\Domain;
use App\Entity\Finding;
use App\Service\CribrumObservationStore;
use App\Service\EvidenceStorageInterface;
use App\Service\SettingsService;
use App\Service\ShortcutSettings;
use App\Service\UiTranslator;
use App\Service\WorkerProofResolver;
use App\Value\ReviewState;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Uid\Uuid;

final class FindingBatchTest extends DatabaseTestCase
{
    private Session $session;

    protected function setUp(): void
    {
        parent::setUp();
        $this->session = new Session(new MockArraySessionStorage());
    }

    protected function usesGermanCopy(): bool
    {
        return false;
    }

    public function testChecksCsrfAndRequestShapeBeforeWriting(): void
    {
        $id = $this->finding('ordinary')->getId();
        $valid = ['action' => 'defer', 'ids' => [$id]];
        $response = $this->post($valid + ['_token' => $this->token('review_defer_'.$id)]);
        self::assertSame(403, $response->getStatusCode());
        self::assertSame('csrf', $this->body($response)['error']['reason']);

        foreach ([
            ['action' => 'unknown'], ['ids' => []], ['ids' => $id], ['ids' => ['first' => $id]],
            ['ids' => [$id, ['nested']]], ['reason' => 'unknown'], ['reason' => null],
        ] as $invalid) {
            $response = $this->post($invalid + $valid);
            self::assertSame(400, $response->getStatusCode());
            self::assertSame('invalid_request', $this->body($response)['error']['reason']);
        }
        $response = $this->handle(Request::create('/findings/batch', 'POST', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
        ], '{broken'));
        self::assertSame(400, $response->getStatusCode());
        self::assertSame(0, (int) $this->db()->fetchOne('SELECT COUNT(*) FROM finding_review_disposition'));
        self::assertSame(0, (int) $this->db()->fetchOne('SELECT COUNT(*) FROM finding_review_batch_deferral'));
    }

    public function testBatchLimitDefaultsTo200AndIsAppliedBeforeDeduplication(): void
    {
        $id = $this->finding('limit')->getId();
        $response = $this->post(['action' => 'defer', 'ids' => array_fill(0, 201, $id)]);
        self::assertSame(422, $response->getStatusCode());
        self::assertSame(200, $this->body($response)['limit']);
        self::assertSame(0, (int) $this->db()->fetchOne('SELECT COUNT(*) FROM finding_review_disposition'));

        $settings = self::getContainer()->get(SettingsService::class);
        $settings->save(['inventory.batch_limit' => '1']);
        $response = $this->post(['action' => 'defer', 'ids' => [$id, $id]]);
        self::assertSame(422, $response->getStatusCode());
        self::assertSame([
            'error' => ['reason' => 'limit_exceeded', 'message' => 'Die maximale Anzahl pro Sammelaktion ist 1.'],
            'limit' => 1,
        ], $this->body($response));
        self::assertSame(['deferred'], $this->reasons($this->post(['action' => 'defer', 'ids' => [$id]])));

        $settings->save(['inventory.batch_limit' => '1000']);
        $ids = array_map(static fn (): string => Uuid::v4()->toRfc4122(), range(1, 999));
        $response = $this->post(['action' => 'export', 'ids' => [$id, ...$ids]], json: true);
        $body = $this->body($response);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(1000, $body['limit']);
        self::assertCount(1000, $body['results']);
        self::assertSame([$id], array_column($body['export']['findings'], 'id'));
        $settings->save(['inventory.batch_limit' => '1001']);
        self::assertSame(200, $settings->getInventoryBatchLimit());
    }

    public function testBatchLimitCanBeSavedWithOtherPreferences(): void
    {
        $settings = self::getContainer()->get(SettingsService::class);
        self::assertSame('25', $settings->getInventoryPageSize());
        $fields = [
            '_token' => $this->token('settings_preferences'),
            'default_payload' => 'synthetic',
            'review_timeout_ms' => '45000',
            'shortcut_bindings' => ShortcutSettings::DEFAULTS,
        ];
        $save = fn (string $value, string $pageSize): Response => $this->handle(Request::create('/settings', 'POST', [
            'inventory_batch_limit' => $value,
            'inventory_page_size' => $pageSize,
        ] + $fields));

        self::assertSame(302, $save('35', '50')->getStatusCode());
        self::assertSame(35, $settings->getInventoryBatchLimit());
        self::assertSame('50', $settings->getInventoryPageSize());
        $invalid = $save('0', '100');
        self::assertSame(422, $invalid->getStatusCode());
        self::assertStringContainsString('Die Sammelgrenze muss eine ganze Zahl zwischen 1 und 1000 sein.', $invalid->getContent());
        self::assertSame(35, $settings->getInventoryBatchLimit());
        self::assertSame('50', $settings->getInventoryPageSize());

        $inventory = $this->handle(Request::create('/findings'));
        self::assertSame(200, $inventory->getStatusCode());
        self::assertStringContainsString('data-batch-limit="35"', $inventory->getContent());
    }

    public function testBoardMembershipIsLocalAndRespectsFirstContactEligibility(): void
    {
        $this->prepareBoard();
        $open = $this->finding('eligible');
        $confirmed = $this->finding('confirmed')->setManualAssessment('confirmed', null, new \DateTimeImmutable());
        $deferred = $this->finding('deferred');
        $blocked = $this->finding('blocked');
        $this->restrict($blocked, contact: true);
        $this->post(['action' => 'defer', 'ids' => [$deferred->getId()]]);
        $contacted = $this->finding('already-contacted')->setContactedAt(new \DateTimeImmutable());
        $this->entityManager->flush();
        $ids = [$open->getId(), $deferred->getId(), $confirmed->getId(), $blocked->getId(), $contacted->getId(), strtoupper($open->getId())];

        self::assertSame(
            ['board_added', 'already_deferred', 'board_added', 'contact_unavailable', 'contact_unavailable', 'duplicate_id'],
            $this->reasons($this->post(['action' => 'board_add', 'ids' => $ids])),
        );
        self::assertSame(['already_on_board'], $this->reasons($this->post(['action' => 'board_add', 'ids' => [$open->getId()]])));
        self::assertEqualsCanonicalizing([$open->getId(), $confirmed->getId()], $this->db()->fetchFirstColumn('SELECT finding_id FROM contact_work_item'));
        foreach (['contact_research_job', 'ai_text_job', 'gmail_draft_attempt'] as $table) {
            self::assertSame(0, (int) $this->db()->fetchOne('SELECT COUNT(*) FROM '.$table));
        }
    }

    public function testDeferralUsesBatchCsrfAndCreatesOneAuditEntry(): void
    {
        $finding = $this->finding('defer')->setNextDueAt(new \DateTimeImmutable('tomorrow'));
        $this->entityManager->flush();
        $id = $finding->getId();
        $response = $this->post(['action' => 'defer', 'ids' => [$id, 'bad-id', Uuid::v4()->toRfc4122()], 'reason' => 'evidence']);

        self::assertSame(['deferred', 'invalid_id', 'not_found'], $this->reasons($response));
        self::assertSame(['applied', 'skipped', 'skipped'], array_column($this->body($response)['results'], 'status'));
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        self::assertSame(['deferred', 'evidence', null, null], $this->db()->fetchNumeric(
            'SELECT state, reason, due_at, retry_state FROM finding_review_disposition WHERE finding_id = ?', [$id],
        ));
        self::assertNull($this->db()->fetchOne('SELECT next_due_at FROM finding WHERE id = ?', [$id]));

        self::assertSame(['already_deferred'], $this->reasons($this->post(['action' => 'defer', 'ids' => [$id]])));
        $event = $this->db()->fetchAssociative('SELECT * FROM finding_review_batch_deferral');
        self::assertSame($id, $event['finding_id']);
        self::assertSame(1, (int) $event['revision']);
        self::assertSame('evidence', $event['reason']);
        self::assertSame($this->db()->fetchOne('SELECT changed_at FROM finding_review_disposition'), $event['changed_at']);
        $this->db()->update('finding_review_disposition', ['state' => 'active', 'revision' => 2], ['finding_id' => $id]);
        self::assertSame(['deferred'], $this->reasons($this->post(['action' => 'defer', 'ids' => [$id]])));
        self::assertSame(['evidence', 'other'], $this->db()->fetchFirstColumn('SELECT reason FROM finding_review_batch_deferral ORDER BY revision'));
    }

    public function testDeferralRespectsArchivedAndProtectedReviewCases(): void
    {
        $archived = $this->finding('archived')->setStatus('duplicate');
        $checksBlocked = $this->finding('checks-blocked');
        $this->restrict($checksBlocked, checks: true);
        $assessment = $this->finding('assessment')->setReviewState(ReviewState::MANUALLY_CHECKED);
        $manual = $this->finding('manual')->setReviewState(ReviewState::MANUAL_CHECKING);
        $pending = $this->finding('e5-pending');
        $pending->markFixedAfterInconclusiveRetest(new \DateTimeImmutable('tomorrow'), Uuid::v4()->toRfc4122());
        $expired = $this->finding('e5-expired');
        $expired->markFixedAfterInconclusiveRetest(new \DateTimeImmutable('yesterday'), Uuid::v4()->toRfc4122());
        $this->entityManager->flush();
        $ids = array_map(static fn (Finding $finding): string => $finding->getId(), [$archived, $checksBlocked, $assessment, $manual, $pending, $expired]);

        $expected = ['archived', 'checks_blocked', 'review_protected', 'review_protected', 'review_protected', 'review_protected'];
        foreach (['defer', 'cribrum_reclassify'] as $action) {
            self::assertSame($expected, $this->reasons($this->post(['action' => $action, 'ids' => $ids])));
        }
        self::assertSame(0, (int) $this->db()->fetchOne('SELECT COUNT(*) FROM finding_review_disposition'));
        self::assertSame(0, (int) $this->db()->fetchOne('SELECT COUNT(*) FROM finding_review_batch_deferral'));
    }

    public function testFailedDeferralAuditRollsBackOnlyThatFinding(): void
    {
        $failed = $this->finding('failed')->setNextDueAt(new \DateTimeImmutable('tomorrow'));
        $good = $this->finding('good');
        $this->entityManager->flush();
        $id = $failed->getId();
        $this->db()->executeStatement('CREATE TRIGGER reject_batch_event BEFORE INSERT ON finding_review_batch_deferral
            WHEN NEW.finding_id = '.$this->db()->quote($id)." BEGIN SELECT RAISE(ABORT, 'synthetic failure'); END");
        $response = $this->post(['action' => 'defer', 'ids' => [$id, $good->getId()]]);

        self::assertSame(['operation_failed', 'deferred'], $this->reasons($response));
        self::assertSame(['failed', 'applied'], array_column($this->body($response)['results'], 'status'));
        self::assertStringNotContainsString('synthetic failure', $response->getContent());
        self::assertSame([$good->getId()], $this->db()->fetchFirstColumn('SELECT finding_id FROM finding_review_disposition'));
        self::assertSame([$good->getId()], $this->db()->fetchFirstColumn('SELECT finding_id FROM finding_review_batch_deferral'));
        self::assertSame($failed->getNextDueAt()->format('Y-m-d H:i:s'), $this->db()->fetchOne('SELECT next_due_at FROM finding WHERE id = ?', [$id]));
    }

    public function testCribrumReplaysStoredObservationsAndContinuesAfterUnreadableEvidence(): void
    {
        $missing = $this->finding('missing');
        $broken = $this->finding('broken');
        $good = $this->finding('good');
        $store = self::getContainer()->get(CribrumObservationStore::class);
        $html = '<p>Stored fixture</p>';
        $text = 'Stored fixture';
        $transport = [
            'schema' => 1, 'contentType' => 'text/html', 'httpStatus' => 200, 'finalUrl' => $good->getUrl(),
            'redirectChain' => [], 'headers' => [], 'rawHtml' => $html, 'domText' => $text,
            'rawHtmlBytes' => strlen($html), 'rawHtmlTruncated' => false, 'domTextBytes' => strlen($text), 'domTextTruncated' => false,
        ];
        $badObservation = $store->store($broken, $transport);
        self::getContainer()->get(EvidenceStorageInterface::class)->deleteFile($badObservation->getArtifactPath());
        $observation = $store->store($good, $transport, requestContextSha256: WorkerProofResolver::requestContextSha256($good));

        $response = $this->post(['action' => 'cribrum_reclassify', 'ids' => [$missing->getId(), $broken->getId(), $good->getId()]], json: true);
        self::assertSame(['no_observation', 'operation_failed', 'reclassified'], $this->reasons($response));
        self::assertSame(2, (int) $this->db()->fetchOne('SELECT COUNT(*) FROM http_observation WHERE finding_id = ?', [$good->getId()]));
        self::assertNull($this->db()->fetchOne('SELECT classification FROM http_observation WHERE id = ?', [$observation->getId()]));
        self::assertSame(0, (int) $this->db()->fetchOne('SELECT COUNT(*) FROM retest_run'));
        self::assertSame(0, (int) $this->db()->fetchOne('SELECT COUNT(*) FROM screenshot_job'));
    }

    public function testExportContainsExactlyTheSelectedStoredCasesInCurrentStateFormat(): void
    {
        $open = $this->finding('open')->setPrivateNotes('private fixture note');
        $archived = $this->finding('archived')->setStatus('duplicate');
        $this->finding('excluded');
        $this->entityManager->flush();
        $unknown = Uuid::v4()->toRfc4122();
        $ids = [$archived->getId(), $unknown, $open->getId(), $open->getId()];
        $response = $this->post(['action' => 'export', 'ids' => $ids], json: true);
        $body = $this->body($response);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame($ids, array_column($body['results'], 'id'));
        self::assertSame(['exported', 'not_found', 'exported', 'duplicate_id'], array_column($body['results'], 'reason'));
        self::assertSame('Im Export enthalten.', $body['results'][0]['message']);
        self::assertSame(1, $body['export']['schemaVersion']);
        self::assertSame(2, $body['export']['findingCount']);
        self::assertSame(2, $body['export']['domainCount']);
        self::assertFalse($body['export']['includePrivateNotes']);
        self::assertStringNotContainsString('private fixture note', json_encode($body, JSON_THROW_ON_ERROR));
        self::assertEqualsCanonicalizing([$open->getId(), $archived->getId()], array_column($body['export']['findings'], 'id'));
        self::assertEqualsCanonicalizing([$open->getId(), $archived->getId()], $body['export']['filters']['ids']);

        $empty = $this->body($this->post(['action' => 'export', 'ids' => [$unknown, 'bad-id']]));
        self::assertSame(0, $empty['export']['findingCount']);
        self::assertSame([], $empty['export']['findings']);
        self::assertSame([], $empty['export']['filters']['ids']);
    }

    #[DataProvider('unavailableActions')]
    public function testExternalBatchActionLeavesAllWorkerStateUntouched(string $action): void
    {
        $finding = $this->finding('untouched')->setNextDueAt(new \DateTimeImmutable('tomorrow'));
        $this->entityManager->flush();
        $id = $finding->getId();
        $response = $this->post(['action' => $action, 'ids' => [$id, Uuid::v4()->toRfc4122()]]);

        self::assertSame(['action_unavailable', 'not_found'], $this->reasons($response));
        self::assertSame($finding->getNextDueAt()->format('Y-m-d H:i:s'), $this->db()->fetchOne('SELECT next_due_at FROM finding WHERE id = ?', [$id]));
        self::assertSame(0, (int) $this->db()->fetchOne('SELECT COUNT(*) FROM screenshot_job'));
        self::assertSame(0, (int) $this->db()->fetchOne('SELECT COUNT(*) FROM retest_run'));
    }

    public static function unavailableActions(): iterable
    {
        yield 'screenshot' => ['screenshot'];
        yield 'recheck due' => ['recheck_due'];
    }

    private function finding(string $name): Finding
    {
        $domain = (new Domain())->setHostname($name.'.batch.invalid');
        $finding = (new Finding())->setDomain($domain)->setTitle($name)->setType('other')->setUrl('https://'.$domain->getHostname().'/case');
        $this->entityManager->persist($domain);
        $this->entityManager->persist($finding);
        $this->entityManager->flush();

        return $finding;
    }

    private function restrict(Finding $finding, bool $contact = false, bool $checks = false): void
    {
        $this->db()->insert('domain_work_restriction', [
            'hostname' => $finding->getDomain()->getHostname(), 'contact_blocked' => (int) $contact,
            'checks_blocked' => (int) $checks, 'changed_at' => '2026-11-26 09:00:00',
        ]);
    }

    private function prepareBoard(): void
    {
        foreach (['20261022000000', '20261124000000', '20261124020000', '20261124030000', '20261124040000', '20261124060000', '20261124070000', '20261124100000'] as $version) {
            require_once dirname(__DIR__).'/migrations/Version'.$version.'.php';
            $class = 'DoctrineMigrations\\Version'.$version;
            $migration = new $class($this->db(), new NullLogger());
            $migration->up(new Schema());
            foreach ($migration->getSql() as $sql) {
                $this->db()->executeStatement($sql->getStatement());
            }
        }
    }

    private function post(array $body, bool $json = false): Response
    {
        $body += ['_token' => $this->token(FindingBatchController::CSRF_TOKEN_ID)];
        $request = $json
            ? Request::create('/findings/batch', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($body, JSON_THROW_ON_ERROR))
            : Request::create('/findings/batch', 'POST', $body);

        return $this->handle($request);
    }

    private function token(string $id): string
    {
        $request = Request::create('/findings');
        $request->setSession($this->session);
        $stack = self::getContainer()->get(RequestStack::class);
        $stack->push($request);
        try {
            return self::getContainer()->get(CsrfTokenManagerInterface::class)->getToken($id)->getValue();
        } finally {
            $stack->pop();
        }
    }

    private function handle(Request $request): Response
    {
        $request->cookies->set(UiTranslator::COOKIE_NAME, 'de');
        $request->setSession($this->session);
        $response = self::$kernel->handle($request);
        self::$kernel->terminate($request, $response);

        return $response;
    }

    private function reasons(Response $response): array
    {
        self::assertSame(200, $response->getStatusCode(), $response->getContent() ?: '');

        return array_column($this->body($response)['results'], 'reason');
    }

    private function body(Response $response): array
    {
        if ($response instanceof StreamedResponse) {
            ob_start();
            try {
                $response->sendContent();
                $content = ob_get_contents();
            } finally {
                ob_end_clean();
            }
        } else {
            $content = $response->getContent();
        }

        return json_decode($content, true, flags: JSON_THROW_ON_ERROR);
    }

    private function db(): Connection
    {
        return $this->entityManager->getConnection();
    }
}
