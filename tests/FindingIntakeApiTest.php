<?php

namespace App\Tests;

use App\Entity\Finding;
use App\Entity\RetestRun;
use App\Entity\ScreenshotJob;
use App\Service\BrowserRetestClientInterface;
use App\Service\BrowserScreenshotClientInterface;
use App\Service\FindingService;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Uid\Uuid;

final class FindingIntakeApiTest extends DatabaseTestCase
{
    private Session $session;

    protected function setUp(): void
    {
        parent::setUp();
        $this->session = new Session(new MockArraySessionStorage());

        $retest = $this->createMock(BrowserRetestClientInterface::class);
        $retest->expects(self::never())->method('retest');
        self::getContainer()->set(BrowserRetestClientInterface::class, $retest);

        $screenshot = $this->createMock(BrowserScreenshotClientInterface::class);
        $screenshot->expects(self::never())->method('capture');
        $screenshot->expects(self::never())->method('waitUntilReady');
        self::getContainer()->set(BrowserScreenshotClientInterface::class, $screenshot);
    }

    public function testPostStoresImmediatelyAndReturnsAnExactDuplicateWithoutStartingBrowserWork(): void
    {
        $token = $this->intakeToken();
        $url = 'http://fast-intake.localhost/search?q=fixture';

        $storedResponse = $this->jsonRequest('/api/findings', [
            '_token' => $token,
            'url' => $url,
            'payload' => 'FIRST-MARKER',
            'annotate' => 'Keep the first note',
        ]);
        self::assertSame(Response::HTTP_CREATED, $storedResponse->getStatusCode());
        self::assertStringContainsString('application/json', (string) $storedResponse->headers->get('Content-Type'));
        self::assertStringContainsString('no-store', (string) $storedResponse->headers->get('Cache-Control'));
        $stored = $this->json($storedResponse);
        self::assertSame('stored', $stored['outcome']);
        self::assertSame($url, $stored['finding']['url']);
        self::assertSame('/findings/'.$stored['finding']['id'], $stored['finding']['detailUrl']);
        self::assertSame($stored['finding']['id'], $stored['status']['id']);
        self::assertSame('queued', $stored['status']['screenshot']['state']);
        self::assertNull($stored['status']['observation']);

        $duplicateResponse = $this->request('/api/findings', 'POST', [
            '_token' => $token,
            'url' => $url,
            'payload' => 'REPLACEMENT-MARKER',
            'annotate' => 'Do not replace the first note',
        ]);
        self::assertSame(Response::HTTP_OK, $duplicateResponse->getStatusCode());
        $duplicate = $this->json($duplicateResponse);
        self::assertSame('duplicate', $duplicate['outcome']);
        self::assertSame($stored['finding']['id'], $duplicate['finding']['id']);
        self::assertSame($stored['status']['detailUrl'], $duplicate['status']['detailUrl']);

        $finding = $this->entityManager->getRepository(Finding::class)->find($stored['finding']['id']);
        self::assertInstanceOf(Finding::class, $finding);
        self::assertSame('FIRST-MARKER', $finding->getExpectedEvidence());
        self::assertSame('Keep the first note', $finding->getPrivateNotes());
        self::assertSame(1, $this->entityManager->getRepository(Finding::class)->count([]));
        self::assertSame(1, $this->entityManager->getRepository(ScreenshotJob::class)->count([]));
        self::assertSame(0, $this->entityManager->getRepository(RetestRun::class)->count([]));
    }

    public function testPostRejectsMissingOrForgedCsrfAndInvalidInputWithoutWritingAnything(): void
    {
        $token = $this->intakeToken();
        foreach ([
            ['parameters' => ['url' => 'http://csrf.localhost/fixture'], 'status' => Response::HTTP_FORBIDDEN],
            ['parameters' => ['_token' => 'forged', 'url' => 'http://csrf.localhost/fixture'], 'status' => Response::HTTP_FORBIDDEN],
            ['parameters' => ['_token' => $token, 'url' => 'not a URL'], 'status' => Response::HTTP_UNPROCESSABLE_ENTITY],
            ['parameters' => ['_token' => $token, 'url' => ['http://nested.localhost/fixture']], 'status' => Response::HTTP_UNPROCESSABLE_ENTITY],
        ] as $case) {
            $response = $this->request('/api/findings', 'POST', $case['parameters']);
            self::assertSame($case['status'], $response->getStatusCode());
            self::assertIsString($this->json($response)['error']);
            self::assertSame(0, $this->entityManager->getRepository(Finding::class)->count([]));
            self::assertSame(0, $this->entityManager->getRepository(ScreenshotJob::class)->count([]));
        }

        $invalidDomain = $this->request('/api/findings', 'POST', [
            '_token' => $token,
            'url' => 'https://localhost/fixture',
        ]);
        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $invalidDomain->getStatusCode());
        self::assertSame('Die URL oder ihre Domain ist ungültig.', $this->json($invalidDomain)['error']);
    }

    public function testSavedIntakeConfigurationIsCsrfProtectedAndUpdatesOnlyEditableFields(): void
    {
        $db = $this->entityManager->getConnection();
        require_once dirname(__DIR__).'/migrations/Version20261022000000.php';
        $migration = new \DoctrineMigrations\Version20261022000000($db, new \Psr\Log\NullLogger());
        $migration->up(new \Doctrine\DBAL\Schema\Schema());
        foreach ($migration->getSql() as $statement) {
            $db->executeStatement($statement->getStatement());
        }
        $url = 'https://config-intake.localhost/saved';
        $created = $this->json($this->jsonRequest('/api/findings', [
            '_token' => $this->intakeToken(), 'url' => $url, 'annotate' => 'Initial', 'payload' => 'INITIAL',
        ]));
        $id = $created['finding']['id'];
        $path = '/api/findings/'.$id.'/intake-configuration';
        self::assertSame(1, preg_match('/data-intake-configuration-token="([^"]+)"/', $this->request('/')->getContent(), $matches));
        $token = $matches[1];
        $changes = ['annotate' => 'Updated note', 'declaredType' => 'information_disclosure', 'payload' => 'UPDATED', 'url' => 'https://ignored.localhost/', 'status' => 'reported',
            'expectedPrevious' => ['annotate' => 'Initial', 'declaredType' => 'unclassified', 'payload' => 'INITIAL']];
        $original = $db->fetchAssociative('SELECT * FROM finding WHERE id = ?', [$id]);

        self::assertSame('Initial', $this->json($this->request($path))['notes']);
        self::assertSame(403, $this->request($path, 'PATCH', $changes + ['_token' => $this->intakeToken()])->getStatusCode());
        self::assertSame(422, $this->request($path, 'PATCH', array_replace($changes, ['declaredType' => 'unknown-type', '_token' => $token]))->getStatusCode());
        self::assertSame($original, $db->fetchAssociative('SELECT * FROM finding WHERE id = ?', [$id]));

        $saved = $this->request($path, 'PATCH', $changes + ['_token' => $token]);
        self::assertSame(200, $saved->getStatusCode());
        self::assertSame([
            'id' => $id, 'url' => $url, 'detailUrl' => '/findings/'.$id, 'notes' => 'Updated note',
            'payload' => 'UPDATED', 'declaredType' => 'information_disclosure',
        ], $this->json($saved));
        $updated = $db->fetchAssociative('SELECT * FROM finding WHERE id = ?', [$id]);
        unset($original['updated_at'], $updated['updated_at']);
        self::assertSame(array_replace($original, [
            'private_notes' => 'Updated note', 'expected_evidence' => 'UPDATED', 'expected_marker_revision' => 1, 'type' => 'information_disclosure',
        ]), $updated);
        $projection = json_decode($db->fetchOne('SELECT intake_json FROM finding_report_context WHERE finding_id = ?', [$id]), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['information_disclosure'], $projection['declaredClaims']);
        self::assertNotNull($projection['markerSource']);
        self::assertSame(1, (int) $db->fetchOne('SELECT is_current FROM finding_report_current WHERE finding_id = ?', [$id]));
        self::assertSame(1, $this->entityManager->getRepository(ScreenshotJob::class)->count([]));

        foreach (['manual_assessment' => 'fixed', 'review_state' => 'manually_checked', 'notified_owner_at' => '2026-01-01 09:00:00', 'status' => 'reported'] as $field => $value) {
            $db->update('finding', [$field => $value], ['id' => $id]);
            $this->entityManager->clear();
            $before = $db->fetchAssociative('SELECT * FROM finding WHERE id = ?', [$id]);
            $blocked = $this->request($path, 'PATCH', ['annotate' => 'Must not save', 'expectedPrevious' => ['annotate' => 'Updated note'], '_token' => $token]);
            self::assertSame(409, $blocked->getStatusCode(), $field);
            self::assertSame('/findings/'.$id, $this->json($blocked)['detailUrl']);
            self::assertSame(409, $this->request($path)->getStatusCode());
            self::assertSame($before, $db->fetchAssociative('SELECT * FROM finding WHERE id = ?', [$id]));
            $db->update('finding', [$field => $original[$field]], ['id' => $id]);
            $this->entityManager->clear();
        }
        $finding = $this->entityManager->find(Finding::class, $id);
        self::getContainer()->get(\App\Service\DisclosureRecordService::class)->addActivity($finding, [
            'entry_id' => Uuid::v7()->toRfc4122(), 'activity' => 'reported', 'occurred_on' => '2026-01-01',
            'channel' => 'web', 'recipient' => 'Fixture',
        ]);
        self::assertSame(409, $this->request($path, 'PATCH', ['annotate' => 'Must not save', 'expectedPrevious' => ['annotate' => 'Updated note'], '_token' => $token])->getStatusCode());
        self::assertSame('Updated note', $db->fetchOne('SELECT private_notes FROM finding WHERE id = ?', [$id]));
    }

    public function testConfigurationPatchRejectsStaleFieldsAtomicallyAndAllowsDisjointEdits(): void
    {
        $created = $this->json($this->jsonRequest('/api/findings', [
            '_token' => $this->intakeToken(), 'url' => 'https://config-intake.localhost/concurrent', 'payload' => 'INITIAL',
        ]));
        $path = '/api/findings/'.$created['finding']['id'].'/intake-configuration';
        self::assertSame(1, preg_match('/data-intake-configuration-token="([^"]+)"/', $this->request('/')->getContent(), $matches));
        $token = ['_token' => $matches[1]];
        $first = $this->json($this->request($path));
        $second = $this->json($this->request($path));
        self::assertSame(422, $this->request($path, 'PATCH', $token + ['annotate' => 'Missing precondition'])->getStatusCode());
        self::assertSame(200, $this->request($path, 'PATCH', $token + [
            'annotate' => 'First saved note', 'expectedPrevious' => ['annotate' => $first['notes']],
        ])->getStatusCode());
        $stale = $this->request($path, 'PATCH', $token + [
            'annotate' => 'Stale note', 'payload' => 'NEW', 'declaredType' => 'other',
            'expectedPrevious' => ['annotate' => $second['notes'], 'payload' => $second['payload'], 'declaredType' => $second['declaredType']],
        ]);
        self::assertSame(409, $stale->getStatusCode());
        self::assertSame($second['detailUrl'], $this->json($stale)['detailUrl']);
        self::assertSame(array_replace($first, ['notes' => 'First saved note']), $this->json($this->request($path)));

        $disjoint = $this->request($path, 'PATCH', $token + [
            'payload' => 'NEW', 'declaredType' => 'other',
            'expectedPrevious' => ['payload' => $second['payload'], 'declaredType' => $second['declaredType']],
        ]);
        self::assertSame(200, $disjoint->getStatusCode());
        self::assertSame(array_replace($first, ['notes' => 'First saved note', 'payload' => 'NEW', 'declaredType' => 'other']), $this->json($disjoint));
        foreach (['payload', 'declaredType'] as $field) {
            self::assertSame(409, $this->request($path, 'PATCH', $token + [
                $field => $first[$field], 'expectedPrevious' => [$field => $first[$field]],
            ])->getStatusCode());
        }
    }

    public function testIntakeRejectsAmbiguousUrlsInSingleAndBatchRequests(): void
    {
        $token = $this->intakeToken();
        $invalid = [
            $this->batchEntry('https://192.0.2.999/fixture'),
            $this->batchEntry('https://192.0.42/fixture'),
            $this->batchEntry('https://192.0.2.42.1/fixture'),
            $this->batchEntry('http://internal:3000\@allowed.example'),
            $this->batchEntry('https://@allowed.example/fixture'),
            $this->batchEntry('https://allowed.example:0/fixture'),
            $this->batchEntry('https://allowed.example:80foo/fixture'),
            $this->batchEntry('https://allowed.example:/fixture'),
            $this->batchEntry('https://allowed.example/a b'),
            $this->batchEntry("https://allowed.example/fixture\0"),
            $this->batchEntry('//allowed.example/fixture'),
            $this->batchEntry('https://0x7f.0.0.0x01/fixture'),
            $this->batchEntry('https://faß.example/fixture'),
        ];
        foreach ($invalid as $entry) {
            $response = $this->jsonRequest('/api/findings', ['_token' => $token, 'url' => $entry['url']]);
            self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode(), $entry['url']);
            self::assertSame('Die URL oder ihre Domain ist ungültig.', $this->json($response)['errorKey']);
        }
        self::assertSame(0, $this->entityManager->getRepository(Finding::class)->count([]));

        $valid = $this->batchEntry('https://192.0.2.255/fixture');
        $response = $this->jsonRequest('/api/findings/batch', ['_token' => $token, 'entries' => [...$invalid, $valid]]);
        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        $results = $this->json($response)['results'];
        self::assertSame([...array_fill(0, count($invalid), 'invalid'), 'created'], array_column($results, 'outcome'));
        foreach (array_slice($results, 0, count($invalid)) as $result) {
            self::assertSame('Die URL oder ihre Domain ist ungültig.', $result['errorKey']);
        }
        self::assertSame($valid['url'], $results[count($invalid)]['finding']['url']);
        self::assertSame(1, $this->entityManager->getRepository(Finding::class)->count([]));
    }

    public function testClientIdReplaysTheOriginalReceiptWithoutAnotherSessionContribution(): void
    {
        $key = Uuid::v4()->toRfc4122();
        $payload = [
            '_token' => $this->intakeToken(),
            'url' => 'http://idempotent-intake.localhost/original',
            'payload' => 'ORIGINAL',
            'browserIntake' => true,
        ];
        $first = $this->jsonRequest('/api/findings', $payload, $key);
        self::assertSame(Response::HTTP_CREATED, $first->getStatusCode());
        $receipt = $this->json($first);
        self::assertSame(1, $receipt['intakeSessionGeneration']);

        $changed = array_replace($payload, ['url' => 'http://idempotent-intake.localhost/different']);
        $replay = $this->jsonRequest('/api/findings', $payload, strtoupper($key));
        self::assertSame(Response::HTTP_CREATED, $replay->getStatusCode());
        self::assertSame($receipt, $this->json($replay));
        self::assertSame(Response::HTTP_CONFLICT, $this->jsonRequest('/api/findings', $changed, $key)->getStatusCode());
        $batch = $this->jsonRequest('/api/findings/batch', [
            '_token' => $payload['_token'],
            'entries' => [$changed + ['idempotencyKey' => $key], $payload + ['idempotencyKey' => $key]],
        ]);
        self::assertSame(Response::HTTP_OK, $batch->getStatusCode());
        [$conflict, $replayed] = $this->json($batch)['results'];
        self::assertSame(Response::HTTP_CONFLICT, $conflict['status']);
        self::assertSame($receipt['finding'], $replayed['finding']);

        $connection = $this->entityManager->getConnection();
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM finding'));
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM screenshot_job'));
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM intake_session_entry'));
        self::assertSame(1, (int) $connection->fetchOne('SELECT generation FROM intake_browser'));

        $invalid = $this->jsonRequest('/api/findings', $changed, 'invalid');
        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $invalid->getStatusCode());
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM intake_request_receipt'));
        $connection->update('intake_request_receipt', ['recorded_at' => time() - 8 * 86400], ['id' => $key]);
        $duplicate = $this->jsonRequest('/api/findings', $payload, $key);
        self::assertSame(Response::HTTP_OK, $duplicate->getStatusCode());
        self::assertSame('duplicate', $this->json($duplicate)['outcome']);
        self::assertSame($receipt['finding']['id'], $this->json($duplicate)['finding']['id']);
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM screenshot_job'));

        $connection->update('intake_request_receipt', ['recorded_at' => time() - 8 * 86400], ['id' => $key]);
        $expired = $this->jsonRequest('/api/findings', $changed, $key);
        self::assertSame(Response::HTTP_CREATED, $expired->getStatusCode());
        self::assertSame($changed['url'], $this->json($expired)['finding']['url']);
        self::assertSame(2, (int) $connection->fetchOne('SELECT COUNT(*) FROM intake_session_entry'));
    }

    public function testDeletedReceiptReturnsGoneInSingleAndBatchIntake(): void
    {
        $token = $this->intakeToken();
        $entry = $this->batchEntry('https://deleted-intake.example.test/original');
        $post = fn (array $entry): Response => $this->jsonRequest('/api/findings', ['_token' => $token] + $entry, $entry['idempotencyKey']);
        $stored = $post($entry);
        self::assertSame(Response::HTTP_CREATED, $stored->getStatusCode());
        $findings = self::getContainer()->get(FindingService::class);
        $findings->deleteFinding($findings->getFindingOrFail($this->json($stored)['finding']['id']));
        self::assertSame(Response::HTTP_GONE, $post($entry)->getStatusCode());

        $peer = $this->batchEntry('https://deleted-intake.example.test/peer');
        $batch = $this->jsonRequest('/api/findings/batch', ['_token' => $token, 'entries' => [$entry, $peer]]);
        self::assertSame(Response::HTTP_OK, $batch->getStatusCode());
        [$deleted, $created] = $this->json($batch)['results'];
        self::assertSame('invalid', $deleted['outcome']);
        self::assertSame(Response::HTTP_GONE, $deleted['status']);
        self::assertSame('created', $created['outcome']);
        $db = $this->entityManager->getConnection();
        self::assertSame([$peer['url']], $db->fetchFirstColumn('SELECT url FROM finding'));
        self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM screenshot_job'));
    }

    public function testClientIdCanBeRetriedAfterTheWriteRollsBack(): void
    {
        $key = Uuid::v4()->toRfc4122();
        $payload = ['_token' => $this->intakeToken(), 'url' => 'http://receipt-rollback.localhost/fixture'];
        $connection = $this->entityManager->getConnection();
        $connection->executeStatement(
            "CREATE TRIGGER fixture_reject_receipt BEFORE INSERT ON intake_request_receipt "
            ."BEGIN SELECT RAISE(ABORT, 'receipt insert failed'); END",
        );
        $failed = $this->jsonRequest('/api/findings', $payload, $key);
        self::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $failed->getStatusCode());
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM finding'));
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM screenshot_job'));
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM intake_request_receipt'));

        $connection->executeStatement('DROP TRIGGER fixture_reject_receipt');
        $retried = $this->jsonRequest('/api/findings', $payload, $key);
        self::assertSame(Response::HTTP_CREATED, $retried->getStatusCode());
        self::assertSame($this->json($retried), $this->json($this->jsonRequest('/api/findings', $payload, $key)));
    }

    public function testQueueInsertFailureRollsBackTheFindingAndReturnsOnlyAGenericServerError(): void
    {
        $token = $this->intakeToken();
        $connection = $this->entityManager->getConnection();
        $connection->executeStatement(
            "CREATE TRIGGER fixture_reject_screenshot BEFORE INSERT ON screenshot_job "
            ."BEGIN SELECT RAISE(ABORT, 'private fixture queue failure'); END",
        );

        $response = $this->request('/api/findings', 'POST', [
            '_token' => $token,
            'url' => 'http://atomic-intake.localhost/fixture',
        ]);

        self::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $response->getStatusCode());
        $body = $this->json($response);
        self::assertSame(
            'Die Speicherung konnte nicht bestätigt werden. Bitte prüfe den Bestand, bevor du die Eingabe erneut sendest.',
            $body['error'],
        );
        self::assertStringNotContainsString('private fixture queue failure', $response->getContent());
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM finding'));
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM screenshot_job'));
    }

    public function testStatusReadsSeveralDeduplicatedIdsInRequestOrderAndReportsMissingIds(): void
    {
        $service = self::getContainer()->get(FindingService::class);
        $first = $service->createFinding('http://status-first.localhost/fixture');
        $second = $service->createFinding('http://status-second.localhost/fixture');
        $missing = Uuid::v4()->toRfc4122();
        $before = $this->snapshot();

        $query = http_build_query(['ids' => [strtoupper($second->getId()), $missing, $first->getId(), $second->getId()]]);
        $response = $this->request('/api/findings/status?'.$query);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $body = $this->json($response);
        self::assertSame([$second->getId(), $first->getId()], array_column($body['findings'], 'id'));
        self::assertSame([$missing], $body['missingIds']);
        self::assertSame('/findings/'.$second->getId(), $body['findings'][0]['detailUrl']);
        self::assertSame('queued', $body['findings'][0]['screenshot']['state']);
        self::assertSame($before, $this->snapshot());
    }

    public function testStatusValidatesIdsAndLimitsTheUniqueBatchToFifty(): void
    {
        foreach ([[], ['not-a-uuid']] as $ids) {
            $response = $this->request('/api/findings/status?'.http_build_query(['ids' => $ids]));
            self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode());
            self::assertIsString($this->json($response)['error']);
        }

        $fifty = array_map(static fn (): string => Uuid::v4()->toRfc4122(), range(1, 50));
        $accepted = $this->request('/api/findings/status?'.http_build_query(['ids' => [...$fifty, $fifty[0]]]));
        self::assertSame(Response::HTTP_OK, $accepted->getStatusCode());
        self::assertSame([], $this->json($accepted)['findings']);
        self::assertSame($fifty, $this->json($accepted)['missingIds']);

        $tooMany = $this->request('/api/findings/status?'.http_build_query([
            'ids' => [...$fifty, Uuid::v4()->toRfc4122()],
        ]));
        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $tooMany->getStatusCode());
        $error = $this->json($tooMany);
        self::assertSame('Höchstens 50 Finding-IDs können gleichzeitig gelesen werden.', $error['error']);
        self::assertSame('Höchstens {count} Finding-IDs können gleichzeitig gelesen werden.', $error['errorKey']);
        self::assertSame(['count' => 50], $error['errorParameters']);
    }

    public function testBatchReturnsMixedResultsInOrderAndEveryValidEntryReplaysAsDuplicate(): void
    {
        $token = $this->intakeToken();
        $first = $this->batchEntry('https://batch.example.test/first');
        $second = $this->batchEntry('https://batch.example.test/second');
        $existing = $this->batchEntry($first['url']);
        $invalid = $this->batchEntry('https://invalid-batch.example.test/invalid') + ['declaredType' => 'invalid'];
        $entries = [$first, $invalid, $second, $existing, ['url' => $first['url']]];
        $response = $this->jsonRequest('/api/findings/batch', ['_token' => $token, 'entries' => $entries]);
        self::assertSame(200, $response->getStatusCode());
        $results = $this->json($response)['results'];
        self::assertSame(['created', 'invalid', 'created', 'duplicate', 'invalid'], array_column($results, 'outcome'));
        self::assertSame($results[0]['finding'], $results[3]['finding']);
        self::assertSame($results[0]['intakeSessionId'], $results[2]['intakeSessionId']);
        self::assertIsString($results[1]['error']);
        self::assertIsString($results[4]['error']);

        $response = $this->jsonRequest('/api/findings/batch', ['_token' => $token, 'entries' => [$first, $second, $existing]]);
        self::assertSame(['duplicate', 'duplicate', 'duplicate'], array_column($this->json($response)['results'], 'outcome'));
        $db = $this->entityManager->getConnection();
        self::assertSame(2, (int) $db->fetchOne('SELECT COUNT(*) FROM finding'));
        self::assertSame(2, (int) $db->fetchOne('SELECT COUNT(*) FROM screenshot_job'));
        self::assertSame(2, (int) $db->fetchOne('SELECT COUNT(*) FROM intake_session_entry'));
        self::assertSame(3, (int) $db->fetchOne('SELECT COUNT(*) FROM intake_request_receipt'));
        self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM domain'));
    }

    public function testBatchUsesTheSameCsrfAndRejectsMoreThanTwentyFiveEntries(): void
    {
        $entry = $this->batchEntry('https://batch-limit.example.test/');
        self::assertSame(403, $this->jsonRequest('/api/findings/batch', ['entries' => [$entry]])->getStatusCode());
        $response = $this->jsonRequest('/api/findings/batch', ['_token' => $this->intakeToken(), 'entries' => array_fill(0, 26, $entry)]);
        self::assertSame(422, $response->getStatusCode());
        self::assertSame(0, $this->entityManager->getRepository(Finding::class)->count([]));
    }

    #[TestWith([false, false])]
    #[TestWith([false, true])]
    #[TestWith([true, true])]
    public function testBusyReturns503AndRetrySavesWithTheSameKeys(bool $batch, bool $keyed): void
    {
        $token = $this->intakeToken();
        $first = $this->batchEntry('https://busy-intake.example.test/first');
        $second = $this->batchEntry('https://busy-intake.example.test/second');
        $submit = fn (): Response => $batch
            ? $this->jsonRequest('/api/findings/batch', ['_token' => $token, 'entries' => [$first, $second]])
            : $this->jsonRequest('/api/findings', ['_token' => $token] + $first, $keyed ? $first['idempotencyKey'] : null);
        $db = $this->entityManager->getConnection();
        $db->executeStatement('PRAGMA busy_timeout=1');
        $writer = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => APP_TEST_ROOT.'/database.sqlite']);
        $writer->executeStatement('BEGIN IMMEDIATE');
        try {
            $response = $submit();
            self::assertSame(503, $response->getStatusCode(), $response->getContent());
            self::assertSame('5', $response->headers->get('Retry-After'));
            self::assertSame(0, (int) $writer->fetchOne('SELECT COUNT(*) FROM intake_request_receipt'));
        } finally {
            $writer->executeStatement('ROLLBACK');
            $writer->close();
        }
        self::assertSame($batch ? 200 : 201, $submit()->getStatusCode());
        self::assertSame($batch ? 2 : (int) $keyed, (int) $db->fetchOne('SELECT COUNT(*) FROM intake_request_receipt'));
    }

    public function testBatchStorageFailureRollsBackEarlierEntries(): void
    {
        $token = $this->intakeToken();
        $db = $this->entityManager->getConnection();
        $db->executeStatement("CREATE TRIGGER fixture_reject_second_receipt BEFORE INSERT ON intake_request_receipt
            WHEN (SELECT COUNT(*) FROM intake_request_receipt) = 1 BEGIN SELECT RAISE(ABORT, 'database is locked'); END");
        $response = $this->jsonRequest('/api/findings/batch', ['_token' => $token, 'entries' => [
            $this->batchEntry('https://rollback-batch.example.test/first'),
            $this->batchEntry('https://rollback-batch.example.test/second'),
        ]]);
        self::assertSame(500, $response->getStatusCode());
        self::assertFalse($response->headers->has('Retry-After'));
        foreach (['domain', 'finding', 'screenshot_job', 'intake_request_receipt', 'intake_session_entry'] as $table) {
            self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM '.$table), $table);
        }
    }

    public function testReceiptPruningIsBoundedAndIntakeDoesNotPruneOtherReceipts(): void
    {
        $token = $this->intakeToken();
        $db = $this->entityManager->getConnection();
        $db->executeStatement("WITH RECURSIVE seq(i) AS (VALUES(1) UNION ALL SELECT i+1 FROM seq WHERE i<251)
            INSERT INTO intake_request_receipt (id, finding_id, stored, recorded_at)
            SELECT i, 'old-finding', 1, 1 FROM seq");
        $entry = $this->batchEntry('https://prune-receipts.example.test/');
        self::assertSame(201, $this->jsonRequest('/api/findings', ['_token' => $token] + $entry, $entry['idempotencyKey'])->getStatusCode());
        self::assertSame(252, (int) $db->fetchOne('SELECT COUNT(*) FROM intake_request_receipt'));
        $activity = self::getContainer()->get(\App\Service\IntakeActivityService::class);
        self::assertSame(250, $activity->pruneExpiredReceipts());
        self::assertSame(1, $activity->pruneExpiredReceipts());
        self::assertSame(0, $activity->pruneExpiredReceipts());
        self::assertSame([$entry['idempotencyKey']], $db->fetchFirstColumn('SELECT id FROM intake_request_receipt'));
    }

    public function testStatusReadFailureAfterCommitStillReturnsSuccessfulReceipt(): void
    {
        $token = $this->intakeToken();
        $db = $this->entityManager->getConnection();
        $db->executeStatement('DROP TABLE retest_run');
        $entry = $this->batchEntry('https://status-failure.example.test/');
        $request = fn (): Response => $this->jsonRequest('/api/findings', ['_token' => $token] + $entry, $entry['idempotencyKey']);
        $response = $request();
        self::assertSame(201, $response->getStatusCode(), $response->getContent());
        $body = $this->json($response);
        self::assertSame('stored', $body['outcome']);
        self::assertArrayNotHasKey('status', $body);
        self::assertSame($body, $this->json($request()));
        self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM screenshot_job'));
        self::assertSame($body['finding']['id'], $db->fetchOne('SELECT finding_id FROM intake_request_receipt'));
    }

    private function batchEntry(string $url): array
    {
        return ['url' => $url, 'browserIntake' => true, 'idempotencyKey' => Uuid::v4()->toRfc4122()];
    }

    private function intakeToken(): string
    {
        $response = $this->request('/');
        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(1, preg_match(
            '#<form[^>]+action="/findings"[^>]*>(.*?)</form>#s',
            $response->getContent(),
            $form,
        ));
        self::assertSame(1, preg_match('/name="_token" value="([^"]+)"/', $form[1], $token));

        return html_entity_decode($token[1], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private function request(string $path, string $method = 'GET', array $parameters = []): Response
    {
        $request = Request::create($path, $method, $parameters);
        $request->setSession($this->session);
        $response = self::$kernel->handle($request);
        self::$kernel->terminate($request, $response);

        return $response;
    }

    private function jsonRequest(string $path, array $payload, ?string $clientId = null): Response
    {
        $request = Request::create(
            $path,
            'POST',
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json']
                + ($clientId === null ? [] : ['HTTP_IDEMPOTENCY_KEY' => $clientId]),
            content: json_encode($payload, JSON_THROW_ON_ERROR),
        );
        $request->setSession($this->session);
        $response = self::$kernel->handle($request);
        self::$kernel->terminate($request, $response);

        return $response;
    }

    /** @return array<string, mixed> */
    private function json(Response $response): array
    {
        return json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }

    private function snapshot(): array
    {
        $snapshot = [];
        foreach (['domain', 'finding', 'finding_assessment', 'retest_run', 'screenshot_job', 'evidence'] as $table) {
            $snapshot[$table] = $this->entityManager->getConnection()->fetchAllAssociative('SELECT * FROM '.$table.' ORDER BY id');
        }

        return $snapshot;
    }
}
