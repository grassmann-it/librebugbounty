<?php

declare(strict_types=1);

namespace App\Tests\Pipeline\A3;

use App\Pipeline\Operator\ClaimConflict;
use App\Pipeline\Operator\EpcSepaList;
use App\Pipeline\Operator\OperatorClaims;
use App\Pipeline\Operator\OperatorDirectory;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class OperatorClaimsTest extends TestCase
{
    private string $path;
    private Connection $db;
    private OperatorFixture $fixture;
    private OperatorDirectory $directory;
    private OperatorClaims $claims;

    protected function setUp(): void
    {
        $this->path = APP_TEST_ROOT.'/a3-claims.sqlite';
        $this->db = OperatorFixture::connection($this->path);
        OperatorFixture::migrate($this->db);
        $this->fixture = new OperatorFixture();
        $this->directory = new OperatorDirectory($this->db);
        $this->claims = new OperatorClaims($this->db, $this->directory, $this->fixture, fn () => $this->fixture->now);
    }

    protected function tearDown(): void
    {
        $this->db->close();
        unlink($this->path);
    }

    public function testOnlyIndividuallyEligibleCasesWithProvenCommonOperatorEnterSealedBundle(): void
    {
        $a = $this->fixture->operator($this->directory, 'de:a', 'a.fixture.test');
        $b = $this->fixture->operator($this->directory, 'de:b', 'b.fixture.test');
        $agency = $this->fixture->operator($this->directory, 'de:shared-agency', 'agency.fixture.test');
        $this->directory->recordHost($agency, 'agent', $this->fixture->evidence('a.fixture.test', 'agency'));
        $this->directory->recordHost($agency, 'agent', $this->fixture->evidence('b.fixture.test', 'agency'));
        $this->directory->recordHost($a, 'operator', $this->fixture->evidence('also-a.fixture.test', 'operator'));
        $this->directory->recordHost($a, 'operator', $this->fixture->evidence('idle-a.fixture.test', 'operator'));
        $this->directory->recordHost($b, 'operator', $this->fixture->evidence('other-b.fixture.test', 'operator'));

        $initial = $this->claims->acquireProvisional('item', 1, 'researcher', 'A.FIXTURE.TEST.', 'lead');
        $this->assertConflict('bundle_required', fn () => $this->claims->assertCurrent($initial));
        $this->claims->assertCurrent($initial, requireBundle: false);
        $candidates = [
            OperatorFixture::candidate('lead', 'a.fixture.test'),
            OperatorFixture::candidate('first', 'also-a.fixture.test'),
            OperatorFixture::candidate('separate', 'b.fixture.test'),
            OperatorFixture::candidate('protected', 'a.fixture.test', guard: 'skip'),
            OperatorFixture::candidate('stale', 'also-a.fixture.test', gate: 'stale'),
            OperatorFixture::candidate('outside', 'a.fixture.test', inScope: false),
            OperatorFixture::candidate('unproven-subdomain', 'sub.a.fixture.test'),
            OperatorFixture::candidate('last', 'a.fixture.test', original: "Exact\r\noriginal"),
        ];
        $countries = EpcSepaList::load();
        $result = $this->claims->claimBundle('item', 1, 'researcher', $candidates, $countries, $initial);
        self::assertSame(['lead', 'first', 'last'], array_column($result['members'], 'finding_id'));
        self::assertSame(['operator_scope', 'protected', 'stale', 'outside_scope', 'operator_scope'], array_column($result['excluded'], 'reasonCode'));
        self::assertSame([0, 1, 2], array_column($result['members'], 'position'));
        self::assertSame(hash('sha256', "Exact\r\noriginal"), $result['members'][2]['original_hash']);
        self::assertSame($a, $this->claims->bundle('item', 1)['operator_id']);
        self::assertSame($result['memberHash'], $this->claims->bundle('item', 1)['member_hash']);
        self::assertSame(['a.fixture.test', 'also-a.fixture.test', 'idle-a.fixture.test'],
            array_keys($this->claims->bundle('item', 1)['evidenceRefs']['hosts']));
        self::assertSame(['host:a.fixture.test', 'host:also-a.fixture.test', 'host:idle-a.fixture.test'],
            $this->db->fetchFirstColumn("SELECT resource_key FROM pipeline_claim WHERE resource_key LIKE 'host:%' ORDER BY resource_key"));
        $this->assertConflict('claim_stale', fn () => $this->claims->assertCurrent($initial));

        $current = $result['claim'];
        self::assertSame($current, $this->claims->claimBundle('item', 1, 'researcher', $candidates, $countries, $current)['claim']);
        $candidates[7] = OperatorFixture::candidate('last', 'a.fixture.test', original: "Exact\noriginal");
        $this->assertConflict('bundle_changed', fn () => $this->claims->claimBundle('item', 1, 'researcher', $candidates, $countries, $current));

        $member = $result['members'][0] + ['item_id' => 'item', 'generation' => 1];
        $member['finding_id'] = 'late-insert';
        $member['position'] = 3;
        $this->expectException(DriverException::class);
        $this->expectExceptionMessage('bundle generation already sealed');
        $this->db->insert('pipeline_member', $member);
    }

    public function testForeignClaimsFromImportOrMarkersRollBackTheEntirePromotion(): void
    {
        $operator = $this->fixture->operator($this->directory, 'de:registry:a', 'a.fixture.test');
        $this->directory->recordHost($operator, 'operator', $this->fixture->evidence('alias.fixture.test', 'alias'));
        $this->fixture->foreign['finding:old'] = 'rgen:generated-marker';
        $this->assertConflict('hold_overlap', fn () => $this->claims->acquireProvisional('old', 1, 'researcher', 'a.fixture.test', 'old'),
            'rgen:generated-marker');

        $lead = OperatorFixture::candidate('new', 'a.fixture.test');
        $initial = $this->claims->acquireProvisional('new', 1, 'researcher', $lead->exactHost, $lead->findingRef);
        $this->fixture->foreign['host:alias.fixture.test'] = 'a2:legacy-claim';
        $this->assertConflict('hold_overlap', fn () => $this->claims->claimBundle('new', 1, 'researcher', [$lead], EpcSepaList::load(), $initial),
            'a2:legacy-claim');
        self::assertNull($this->claims->bundle('new', 1));
        self::assertSame(['finding:new', 'host:a.fixture.test'], $this->db->fetchFirstColumn('SELECT resource_key FROM pipeline_claim ORDER BY resource_key'));
        $this->claims->assertCurrent($initial, requireBundle: false);

        $this->fixture->foreign = ['operator-identity:de:registry:a' => 'rgen:operator-held'];
        $this->assertConflict('hold_overlap', fn () => $this->claims->claimBundle('new', 1, 'researcher', [$lead], EpcSepaList::load(), $initial),
            'rgen:operator-held');
        $this->fixture->foreign = [];
        $claim = $this->claims->claimBundle('new', 1, 'researcher', [$lead], EpcSepaList::load(), $initial)['claim'];
        $this->fixture->foreign['finding:new'] = 'rgen:late-marker';
        $this->assertConflict('hold_overlap', fn () => $this->claims->assertCurrent($claim), 'rgen:late-marker');

        $this->fixture->available = false;
        $this->expectExceptionMessage('Foreign registry unavailable.');
        $this->claims->acquireProvisional('unrelated', 1, 'researcher', 'fresh.fixture.test', 'fresh');
    }

    public function testExpiredWorkerLeaseKeepsReservationAndRequiresExplicitReconciliation(): void
    {
        $claim = $this->claims->acquireProvisional('item', 1, 'first-worker', 'case.fixture.test', 'finding');
        $this->fixture->now = $claim->leaseUntil;
        $this->assertConflict('lease_expired', fn () => $this->claims->handoff($claim, 'late-worker'));
        $this->assertConflict('lease_expired', fn () => $this->claims->release($claim, 'timeout'));
        $this->assertConflict('hold_overlap', fn () => $this->claims->acquireProvisional('second', 1, 'second-worker', 'case.fixture.test', 'other'));
        $this->assertConflict('hold_overlap', fn () => $this->claims->acquireProvisional('third', 1, 'third-worker', 'unrelated.fixture.test', 'finding'));

        $recovered = $this->claims->recover($claim, 'recovery-worker', 'receipt:reconciled');
        self::assertGreaterThan($claim->fence, $recovered->fence);
        self::assertSame(['receipt:reconciled'], $this->db->fetchFirstColumn('SELECT DISTINCT reconciliation_ref FROM pipeline_claim'));
        $this->assertConflict('claim_stale', fn () => $this->claims->release($claim, 'late response'));
        $author = $this->claims->handoff($recovered, 'author');
        $this->assertConflict('claim_stale', fn () => $this->claims->assertCurrent($recovered, requireBundle: false));
        $this->claims->assertCurrent($author, requireBundle: false);
        $this->claims->release($author, 'complete');
        $this->assertConflict('claim_stale', fn () => $this->claims->acquireProvisional('item', 1, 'author', 'case.fixture.test', 'finding'));
        $next = $this->claims->acquireProvisional('item', 2, 'author', 'case.fixture.test', 'finding');
        self::assertGreaterThan($author->fence, $next->fence);
    }

    public function testDiscoveredHostOverlapHoldsBothOperatorsUntilEvidenceIsClarified(): void
    {
        $a = $this->fixture->operator($this->directory, 'de:a', 'a.fixture.test');
        $b = $this->fixture->operator($this->directory, 'de:b', 'b.fixture.test');
        $this->directory->recordHost($b, 'operator', $this->fixture->evidence('alias.fixture.test', 'b'));
        $countries = EpcSepaList::load();
        $claimA = $this->claims->claimBundle('a', 1, 'author-a', [OperatorFixture::candidate('case-a', 'a.fixture.test')], $countries)['claim'];
        $claimB = $this->claims->claimBundle('b', 1, 'author-b', [OperatorFixture::candidate('case-b', 'b.fixture.test')], $countries)['claim'];

        $disputed = $this->directory->recordHost($a, 'responsible_provider', $this->fixture->evidence('alias.fixture.test', 'a'));
        foreach ([$claimA, $claimB] as $claim) {
            $this->assertConflict('hold_overlap', fn () => $this->claims->assertCurrent($claim), 'alias.fixture.test');
        }
        self::assertTrue($this->directory->endHostAssignment($disputed, $this->fixture->now));
        $this->claims->assertCurrent($claimA);
        $this->claims->assertCurrent($claimB);
        $this->directory->recordHost($a, 'operator', $this->fixture->evidence('new-alias.fixture.test', 'a'));
        $this->assertConflict('operator_changed', fn () => $this->claims->assertCurrent($claimA));
        $this->claims->assertCurrent($claimB);
    }

    public function testTwoProcessesWithOverlappingHostScopesHaveOnlyOneOwner(): void
    {
        $operator = $this->fixture->operator($this->directory, 'de:shared', 'one.fixture.test');
        $this->directory->recordHost($operator, 'operator', $this->fixture->evidence('two.fixture.test', 'alias'));
        $gate = $this->path.'.go';
        $processes = [];
        try {
            foreach (['one', 'two'] as $name) {
                $processes[$name] = new Process([PHP_BINARY, __DIR__.'/claim-worker.php', $this->path, $gate, $name], timeout: 12);
                $processes[$name]->start();
            }
            $deadline = microtime(true) + 5;
            while (!(is_file($gate.'.one') && is_file($gate.'.two')) && microtime(true) < $deadline) {
                usleep(10000);
            }
            self::assertFileExists($gate.'.one');
            self::assertFileExists($gate.'.two');
            touch($gate);

            $results = [];
            foreach ($processes as $process) {
                $process->wait();
                self::assertTrue($process->isSuccessful(), $process->getErrorOutput());
                $results[] = trim($process->getOutput());
            }
            sort($results);
            self::assertSame(['acquired', 'hold_overlap'], $results);
            self::assertSame(1, (int) $this->db->fetchOne('SELECT COUNT(DISTINCT item_id) FROM pipeline_claim WHERE released_at IS NULL'));
            self::assertSame(1, (int) $this->db->fetchOne('SELECT COUNT(*) FROM pipeline_bundle'));
            self::assertSame(['host:one.fixture.test', 'host:two.fixture.test'],
                $this->db->fetchFirstColumn("SELECT resource_key FROM pipeline_claim WHERE resource_key LIKE 'host:%' ORDER BY resource_key"));
        } finally {
            foreach ($processes as $process) {
                $process->stop();
            }
        }
    }

    public function testBusyCommitLeavesNoPartialReservationAndTheConnectionCanRetry(): void
    {
        $reader = OperatorFixture::connection($this->path);
        $this->db->executeStatement('PRAGMA busy_timeout = 25');
        $reader->beginTransaction();
        $reader->fetchOne('SELECT COUNT(*) FROM pipeline_claim');
        try {
            $this->claims->acquireProvisional('item', 1, 'first-worker', 'case.fixture.test', 'finding');
            self::fail('The read lock must block the claim commit.');
        } catch (DriverException $e) {
            self::assertStringContainsString('locked', $e->getMessage());
        } finally {
            $reader->rollBack();
            $reader->close();
        }

        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM pipeline_claim'));
        $retried = $this->claims->acquireProvisional('item', 1, 'first-worker', 'case.fixture.test', 'finding');
        self::assertSame(1, $retried->fence);
        $this->claims->assertCurrent($retried, requireBundle: false);
    }

    private function assertConflict(string $reason, callable $operation, ?string $reference = null): void
    {
        try {
            $operation();
            self::fail('Claim operation unexpectedly succeeded.');
        } catch (ClaimConflict $e) {
            self::assertSame($reason, $e->reasonCode);
            if ($reference !== null) {
                self::assertSame($reference, $e->reference);
            }
        }
    }
}
