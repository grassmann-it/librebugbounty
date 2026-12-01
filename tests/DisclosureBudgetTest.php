<?php

declare(strict_types=1);

namespace App\Tests;

use App\Service\DisclosureBudget;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\Tools\SchemaTool;
use DoctrineMigrations\Version20261126173700;
use Psr\Log\NullLogger;
use Symfony\Component\Uid\Uuid;

final class DisclosureBudgetTest extends DatabaseTestCase
{
    public function testMigrationMatchesOrm(): void
    {
        require_once dirname(__DIR__).'/migrations/Version20261126173700.php';
        $db = $this->entityManager->getConnection();
        $db->executeStatement('DROP TABLE disclosure_spend');
        $db->executeStatement('DROP TABLE disclosure_budget');
        require_once dirname(__DIR__).'/migrations/Version20261124030000.php';
        $rounds = new \DoctrineMigrations\Version20261124030000($db, new NullLogger());
        $rounds->up(new Schema());
        foreach ($rounds->getSql() as $sql) $db->executeStatement($sql->getStatement());
        $migration = new Version20261126173700($db, new NullLogger());
        $migration->up(new Schema());
        foreach ($migration->getSql() as $sql) $db->executeStatement($sql->getStatement());
        foreach (['20261124060000', '20261124080000', '20261126160000', '20261126173800', '20261127010000'] as $version) {
            require_once dirname(__DIR__).'/migrations/Version'.$version.'.php';
            $class = 'DoctrineMigrations\\Version'.$version;
            $migration = new $class($db, new NullLogger());
            $migration->up(new Schema());
            foreach ($migration->getSql() as $sql) $db->executeStatement($sql->getStatement());
        }
        $schemaTool = new SchemaTool($this->entityManager);
        $metadata = array_map($this->entityManager->getClassMetadata(...), [\App\Entity\DisclosureBudget::class, \App\Entity\DisclosureSpend::class]);
        $schema = $schemaTool->getSchemaFromMetadata($metadata);
        $manager = $db->createSchemaManager();
        foreach (['disclosure_budget','disclosure_spend'] as $table) {
            $diff = $manager->createComparator()->compareTables($manager->introspectTable($table), $schema->getTable($table));
            self::assertSame([], $db->getDatabasePlatform()->getAlterTableSQL($diff));
        }
    }

    public function testBudgetAcceptsTheFullRangeOfUsdAmounts(): void
    {
        self::assertSame(0, DisclosureBudget::parse(0.0));
        self::assertSame(1, DisclosureBudget::parse(0.000001));
        self::assertSame(1234567, DisclosureBudget::parse('1,234567'));
        self::assertSame(1000000000, DisclosureBudget::parse(1000));
        $this->expectExceptionMessage('budget_invalid');
        DisclosureBudget::parse(1.0000001);
    }

    public function testQueueAndProviderReservationsCountUnknownReceiptsAcrossCalls(): void
    {
        $db = $this->entityManager->getConnection();
        $budget = new DisclosureBudget($db);
        self::assertSame(50000000, $budget->limit('ai.budget.openai'));
        self::assertSame(20000000, $budget->limit('ai.budget.anthropic'));
        self::assertSame(25000000, $budget->limit('ai.budget.commandcode'));
        $run = $budget->create(10000);
        $first = (string)Uuid::v7();
        self::assertNull($budget->reserve($first, $run, 'anthropic', 9000));
        self::assertSame('budget_reached', $budget->reserve((string)Uuid::v7(), $run, 'openai', 1001));
        $budget->settle($first, 8000);
        self::assertNull($budget->reserve((string)Uuid::v7(), $run, 'openai', 2000));
        self::assertTrue($budget->queueBlocked($run));
        self::assertSame('provider_budget', $budget->reserve((string)Uuid::v7(), null, 'anthropic', 20000000));
        self::assertSame('provider_budget', $budget->reserve((string)Uuid::v7(), null, 'openai', 50000000));
    }

    public function testGoogleGeminiHasItsOwnProviderCap(): void
    {
        $budget = new DisclosureBudget($this->entityManager->getConnection());
        self::assertSame('google', DisclosureBudget::provider(['endpoint'=>'https://generativelanguage.googleapis.com/v1beta/openai/chat/completions']));
        self::assertSame(40000000, $budget->limit('ai.budget.google'));
        self::assertNull($budget->reserve((string)Uuid::v7(), null, 'google', 39000000));
        self::assertSame('provider_budget', $budget->reserve((string)Uuid::v7(), null, 'google', 2000000));
    }
}
