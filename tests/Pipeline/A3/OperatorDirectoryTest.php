<?php

declare(strict_types=1);

namespace App\Tests\Pipeline\A3;

use App\Pipeline\Operator\EpcSepaList;
use App\Pipeline\Operator\OperatorDirectory;
use App\Pipeline\Operator\OperatorEvidence;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;

final class OperatorDirectoryTest extends TestCase
{
    private Connection $db;
    private OperatorDirectory $directory;
    private OperatorFixture $fixture;

    protected function setUp(): void
    {
        $this->db = OperatorFixture::connection(APP_TEST_ROOT.'/a3-directory.sqlite');
        OperatorFixture::migrate($this->db);
        $this->directory = new OperatorDirectory($this->db);
        $this->fixture = new OperatorFixture();
    }

    protected function tearDown(): void
    {
        $this->db->close();
        unlink(APP_TEST_ROOT.'/a3-directory.sqlite');
    }

    public function testOnlyPublicExactHostOrExplicitlyLinkedLegalPageCanEstablishSeat(): void
    {
        $countries = EpcSepaList::load();
        $now = $this->fixture->now;
        $host = 'portal.fixture.de';
        self::assertSame('hold_identity', $this->directory->resolve($host, $countries, $now)['scopeState']);
        $foreign = 'https://legal.fixture.test/imprint';

        try {
            new OperatorEvidence($host, $foreign, 'registered seat', hash('sha256', 'legal page'), $now);
            self::fail('Unlinked source accepted.');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('exact-host link', $e->getMessage());
        }
        try {
            new OperatorEvidence($host, $foreign, 'registered seat', hash('sha256', 'legal page'), $now,
                linkSourceUrl: 'https://fixture.de/legal', linkSpanRef: 'imprint anchor', linkSourceHash: hash('sha256', 'parent host'));
            self::fail('Parent host link accepted.');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('exact-host link', $e->getMessage());
        }

        $proof = new OperatorEvidence('PORTAL.FIXTURE.DE.', $foreign, 'registered seat', hash('sha256', 'legal page'), $now,
            linkSourceUrl: 'https://portal.fixture.de/legal', linkSpanRef: 'imprint anchor', linkSourceHash: hash('sha256', 'host page'));
        $seat = $this->directory->recordSeat('gb:register:123', 'Company Ltd', 'Fixture Road 11, Jersey', 'je', $proof);
        self::assertSame($seat, $this->directory->recordSeat('gb:register:123', 'Company Ltd', 'Fixture Road 11, Jersey', 'JE', $proof));
        self::assertSame('hold_identity', $this->directory->resolve($host, $countries, $now)['scopeState']);
        $scopeProof = $this->fixture->evidence($host, 'legal responsibility');
        $assignment = $this->directory->recordHost($seat['operatorRef'], 'operator', $scopeProof);
        self::assertSame($assignment, $this->directory->recordHost($seat['operatorRef'], 'operator', $scopeProof));
        $resolved = $this->directory->resolve($host, $countries, $now);
        self::assertSame('eligible', $resolved['scopeState']);
        self::assertSame('JE', $resolved['territory']);
        self::assertSame('epc409-09-v8.0', $resolved['countryListRef']);
        self::assertSame([$host], array_keys($resolved['hostEvidence']));
        self::assertSame($foreign, $this->db->fetchOne('SELECT source_url_or_local_ref FROM disclosure_evidence WHERE id = ?', [$resolved['seatEvidence']]));

        $updated = $this->directory->recordSeat('gb:register:123', 'Company Renamed Ltd', 'Fixture Road 11, Jersey', 'JE', $proof);
        self::assertSame(['operatorRef' => $seat['operatorRef'], 'revision' => 2], $updated);
        self::assertSame($seat, $this->directory->recordSeat('gb:register:123', 'Company Ltd', 'Fixture Road 11, Jersey', 'JE', $proof));
        self::assertSame(['Company Ltd', 'Company Renamed Ltd'], $this->db->fetchFirstColumn('SELECT legal_name FROM disclosure_operator_revision ORDER BY revision'));
        self::assertNotSame($resolved['evidenceHash'], $this->directory->resolve($host, $countries, $now)['evidenceHash']);
        self::assertTrue($this->directory->withdrawEvidence($resolved['seatEvidence'], $now));
        self::assertSame('hold_seat', $this->directory->resolve($host, $countries, $now)['scopeState']);
    }

    public function testTerritoriesArePinnedAndAnExpiredOrNonSepaSeatCannotPass(): void
    {
        $countries = EpcSepaList::load('epc409-09-v8.0');
        self::assertSame('2025-12-24', $countries->issuedOn);
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $countries->sha256);
        self::assertStringContainsString('europeanpaymentscouncil.eu', $countries->source);
        foreach (['AX', 'GI', 'GF', 'YT', 'BL', 'JE', 'RS', 'MD', 'AL', 'CH', 'VA'] as $code) {
            self::assertTrue($countries->contains($code), $code);
        }
        foreach (['PF', 'NC', 'FO', 'GL', 'US', 'XK'] as $code) {
            self::assertFalse($countries->contains($code), $code);
        }

        $host = 'shop.fixture.de';
        $this->fixture->operator($this->directory, 'us:fixture', $host, 'US');
        self::assertSame('outside_sepa', $this->directory->resolve($host, $countries, $this->fixture->now)['scopeState']);
        self::assertSame('eligible', $this->directory->resolve($host, null, $this->fixture->now)['scopeState']);

        $until = $this->fixture->now->modify('+1 minute');
        $ref = $this->directory->recordSeat('de:fixture', 'Company GmbH', 'Fixture Road 1', 'DE',
            $this->fixture->evidence('expiry.fixture.test', expiresAt: $until))['operatorRef'];
        $this->directory->recordHost($ref, 'operator', $this->fixture->evidence('expiry.fixture.test', 'host'));
        self::assertSame('eligible', $this->directory->resolve('expiry.fixture.test', $countries, $this->fixture->now)['scopeState']);
        self::assertSame('hold_seat', $this->directory->resolve('expiry.fixture.test', $countries, $until)['scopeState']);
    }

    public function testBatchedConflictsUseTheFirstConflictingHostInEachRequestedScope(): void
    {
        $main = $this->fixture->operator($this->directory, 'de:main', 'main.fixture.de');
        $other = $this->fixture->operator($this->directory, 'de:other', 'other.fixture.de');
        $third = $this->fixture->operator($this->directory, 'de:third', 'third.fixture.de');
        $this->directory->recordHost($main, 'operator', $this->fixture->evidence('z-shared.fixture.de'));
        $this->directory->recordHost($other, 'responsible_provider', $this->fixture->evidence('z-shared.fixture.de'));
        $this->directory->recordHost($other, 'operator', $this->fixture->evidence('a-shared.fixture.de'));
        $this->directory->recordHost($third, 'operator', $this->fixture->evidence('a-shared.fixture.de'));

        $identities = $this->directory->resolveHosts(
            ['main.fixture.de', 'z-shared.fixture.de', 'missing.fixture.de'], null, $this->fixture->now,
        );
        self::assertSame([
            'main.fixture.de' => ['scopeState' => 'hold_host_conflict', 'exactHost' => 'main.fixture.de', 'conflictingHost' => 'z-shared.fixture.de'],
            'z-shared.fixture.de' => ['scopeState' => 'hold_host_conflict', 'exactHost' => 'z-shared.fixture.de', 'conflictingHost' => 'a-shared.fixture.de'],
            'missing.fixture.de' => ['scopeState' => 'hold_identity', 'exactHost' => 'missing.fixture.de'],
        ], $identities);
    }

    public function testEmptyMigrationCanBeReversed(): void
    {
        OperatorFixture::migrate($this->db, down: true);
        self::assertFalse($this->db->fetchOne("SELECT 1 FROM sqlite_master WHERE name = 'pipeline_claim'"));
    }
}
