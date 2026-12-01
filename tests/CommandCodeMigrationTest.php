<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\Tools\SchemaTool;
use DoctrineMigrations\Version20261126173500;
use Psr\Log\NullLogger;

final class CommandCodeMigrationTest extends DatabaseTestCase
{
    public function testBudgetMigrationMatchesOrm(): void
    {
        require_once dirname(__DIR__).'/migrations/Version20261126173500.php';

        $db = $this->entityManager->getConnection();
        $db->executeStatement('DROP TABLE commandcode_spend');
        $migration = new Version20261126173500($db, new NullLogger());
        $migration->up(new Schema());
        foreach ($migration->getSql() as $sql) $db->executeStatement($sql->getStatement());

        $schemaTool = new SchemaTool($this->entityManager);
        self::assertSame([], $schemaTool->getUpdateSchemaSql($this->entityManager->getMetadataFactory()->getAllMetadata()));
    }
}
