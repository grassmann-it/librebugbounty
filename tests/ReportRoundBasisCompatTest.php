<?php

declare(strict_types=1);

namespace App\Tests;

use App\Entity\Finding;
use App\Entity\RetestRun;
use App\Service\CaseEmailQueue;
use App\Service\ContactRouteService;
use App\Service\FindingService;
use App\Service\ReportProjectionService;
use App\Service\WriterRules;
use App\Service\ReportRoundCatalog;
use App\Service\ReportRoundService;
use App\Service\WorkerProofResolver;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\NullLogger;
use Symfony\Component\Uid\Uuid;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ReportRoundBasisCompatTest extends DatabaseTestCase
{
    private const LEAD_URL = 'https://basis.example.invalid/lead';
    private const MEMBER_URL = 'https://basis.example.invalid/member';
    private const CONTACT = 'security@basis.example.invalid';
    private const CURRENT_PARAGRAPH_HASH = '77d705dd751cc29b6beb90b55cf50aed08344dcb0b2b418f90f82e9a6d42e2db';
    private const LEGACY_LEAD = 'First synthetic historical paragraph.';
    private const LEGACY_MEMBER = 'Second synthetic historical paragraph.';

    private Connection $db;

    protected function setUp(): void
    {
        self::loadSyntheticAllowedHashes();
        parent::setUp();
        $this->db = $this->entityManager->getConnection();
        foreach (['20261022000000', '20261124000000', '20261124030000', '20261124040000', '20261127110000', '20261127140000'] as $version) {
            require_once dirname(__DIR__).'/migrations/Version'.$version.'.php';
            $class = 'DoctrineMigrations\\Version'.$version;
            $migration = new $class($this->db, new NullLogger());
            $migration->up(new Schema());
            foreach ($migration->getSql() as $sql) $this->db->executeStatement($sql->getStatement());
        }
    }

    public function testUnchangedCurrentRoundIsAccepted(): void
    {
        $finding = $this->finding(self::LEAD_URL);
        $rounds = self::getContainer()->get(ReportRoundService::class);
        $basis = $rounds->basis($finding, 'en', true)['basis'];

        self::assertTrue($rounds->current($finding, self::freeze($basis)));
    }

    public function testPreSlotWriterRulesRoundKeepsItsStoredBasisHash(): void
    {
        $finding = $this->finding(self::LEAD_URL);
        $rounds = self::getContainer()->get(ReportRoundService::class);
        $basis = $rounds->basis($finding, 'en', true)['basis'];
        self::assertArrayHasKey('writerRulesHash', $basis);
        $basis['writerRulesHash'] = hash('sha256', WriterRules::AFFECTED_SENTENCE.'|3');
        self::assertTrue($rounds->current($finding, self::freeze($basis)));
    }

    public function testLegacySingleHostRoundCanOpenItsFrozenDraft(): void
    {
        $finding = $this->finding(self::LEAD_URL);
        $rounds = self::getContainer()->get(ReportRoundService::class);
        $basis = $rounds->basis($finding, 'en', true)['basis'];
        $legacy = self::withLegacyParagraphs($basis, [self::LEGACY_LEAD]);
        $round = self::freeze($legacy);
        self::assertTrue($rounds->current($finding, $round));

        $roundId = Uuid::v7()->toRfc4122();
        $jobId = Uuid::v7()->toRfc4122();
        $this->db->insert('ai_text_round', $round + [
            'id'=>$roundId, 'finding_id'=>$finding->getId(), 'state'=>'open', 'created_at'=>time(),
        ]);
        $this->db->insert('ai_text_job', [
            'id'=>$jobId, 'round_id'=>$roundId, 'kind'=>'writer', 'identity'=>$jobId,
            'state'=>'done', 'config'=>'{}', 'created_at'=>time(),
            'result'=>ReportRoundCatalog::json(['subject'=>'Report', 'opening'=>'Hello.', 'closing'=>'Thank you.']),
        ]);
        $draft = self::getContainer()->get(CaseEmailQueue::class)->draft($finding, $roundId, $jobId);

        self::assertSame(self::CONTACT, $draft['recipient']);
        self::assertSame($round['basis_hash'], $draft['contactBasis']);
        self::assertStringContainsString(self::LEGACY_LEAD, $draft['body']);
        self::assertStringContainsString(self::LEAD_URL, $draft['body']);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testLegacyBundleChecksEachVariantAgainstTheMemberHash(bool $groupSites): void
    {
        $lead = $this->finding(self::LEAD_URL);
        $member = $this->finding(self::MEMBER_URL);
        $memberId = $member->getId();
        $rounds = self::getContainer()->get(ReportRoundService::class);
        $bundle = $rounds->basis($lead, 'en', true, [$memberId], groupSites: $groupSites)['basis'];
        $memberBasis = (new \ReflectionMethod(ReportRoundService::class, 'boundBasis'))->invoke(
            $rounds, $member, 'en', true, true, writerRules: true, languageBound: true,
        );
        self::assertSame($bundle['bundle'][$memberId], $memberBasis['hash']);
        $legacy = self::withLegacyParagraphs($bundle, [self::LEGACY_LEAD, self::LEGACY_MEMBER]);
        self::assertFalse($rounds->current($lead, self::freeze($legacy)), 'Legacy member text with a current member hash');

        $leadVariant = self::withLegacyParagraphs($memberBasis['basis'], [self::LEGACY_LEAD]);
        $memberHashForLeadVariant = self::freeze($leadVariant)['basis_hash'];
        $mixed = self::withLegacyParagraphs($bundle, [self::LEGACY_LEAD, null]);
        self::assertTrue($rounds->current($lead, self::freeze($mixed)));
        $mixed['bundle'][$memberId] = $memberHashForLeadVariant;
        self::assertFalse($rounds->current($lead, self::freeze($mixed)), 'Current member text with a legacy member hash');
        $legacy['bundle'][$memberId] = $memberHashForLeadVariant;
        self::assertFalse($rounds->current($lead, self::freeze($legacy)), 'Member hash for the variant used by the lead');

        $legacyMember = self::withLegacyParagraphs($memberBasis['basis'], [self::LEGACY_MEMBER]);
        $legacy['bundle'][$memberId] = self::freeze($legacyMember)['basis_hash'];
        self::assertTrue($rounds->current($lead, self::freeze($legacy)));

        $legacyMember['snapshotSha256'] = str_repeat('a', 64);
        $legacy['bundle'][$memberId] = self::freeze($legacyMember)['basis_hash'];
        self::assertFalse($rounds->current($lead, self::freeze($legacy)));
    }

    public function testLegacyRoundFailsClosedWhenOtherBytesChange(): void
    {
        $finding = $this->finding(self::LEAD_URL);
        $rounds = self::getContainer()->get(ReportRoundService::class);
        $basis = $rounds->basis($finding, 'en', true)['basis'];
        $legacy = self::withLegacyParagraphs($basis, [self::LEGACY_LEAD]);

        $changedPoc = str_replace(self::LEAD_URL, self::MEMBER_URL, $legacy['technical']);
        self::assertNotSame($legacy['technical'], $changedPoc);
        self::assertFalse($rounds->current($finding, self::freeze(['technical'=>$changedPoc] + $legacy)));
        self::assertFalse($rounds->current($finding, self::freeze(['technical'=>$legacy['technical']."\n\nExtra paragraph."] + $legacy)));
        self::assertFalse($rounds->current($finding, self::freeze(['snapshotSha256'=>str_repeat('a', 64)] + $legacy)));
        self::assertFalse($rounds->current($finding, ['basis_hash'=>str_repeat('a', 64)] + self::freeze($legacy)));

        $this->contact($finding, 'other@basis.example.invalid');
        self::assertFalse($rounds->current($finding, self::freeze($legacy)));
    }

    private static function loadSyntheticAllowedHashes(): void
    {
        // Load the production service with two extra hashes in this test process only.
        self::assertFalse(class_exists(ReportRoundService::class, false));
        $source = file_get_contents(dirname(__DIR__).'/src/Service/ReportRoundService.php');
        $key = "'".self::CURRENT_PARAGRAPH_HASH."' => [";
        $hashes = "'".hash('sha256', self::LEGACY_LEAD)."', '".hash('sha256', self::LEGACY_MEMBER)."',";
        $source = str_replace($key, $key.$hashes, $source, $count);
        self::assertSame(1, $count);
        eval(substr($source, strlen('<?php')));
    }

    private static function withLegacyParagraphs(array $basis, array $replacements): array
    {
        $parts = explode("\n\n", $basis['technical']);
        $matches = array_keys(array_filter($parts, static fn (string $part): bool => hash('sha256', $part) === self::CURRENT_PARAGRAPH_HASH));
        self::assertCount(count($replacements), $matches);
        foreach ($matches as $i => $index) $parts[$index] = $replacements[$i] ?? $parts[$index];
        $basis['technical'] = implode("\n\n", $parts);
        return $basis;
    }

    private static function freeze(array $basis): array
    {
        $json = ReportRoundCatalog::json($basis);
        return ['basis'=>$json, 'basis_hash'=>hash('sha256', $json)];
    }

    private function finding(string $url): Finding
    {
        $container = self::getContainer();
        $finding = $container->get(FindingService::class)->createFinding($url, type: 'unclassified', expectedEvidence: 'BASIS-FIXTURE');
        $run = (new RetestRun())->setFinding($finding)->setMode('browser')->setResult('still_vulnerable')
            ->setFinishedAt(new \DateTimeImmutable())->setRawResult([
                'proofContext'=>WorkerProofResolver::captureContext($finding),
                'dialogEvents'=>[['message'=>'BASIS-FIXTURE']],
            ]);
        $this->entityManager->persist($run);
        $this->entityManager->flush();
        self::assertSame('eligible', $container->get(ReportProjectionService::class)->refresh($finding)['gate']);
        $this->contact($finding, self::CONTACT);
        return $finding;
    }

    private function contact(Finding $finding, string $destination): void
    {
        $contacts = self::getContainer()->get(ContactRouteService::class);
        $contacts->save($finding, ['mode'=>'manual', 'revision'=>$contacts->state($finding)['revision'], 'channel'=>'email', 'destination'=>$destination]);
    }
}
