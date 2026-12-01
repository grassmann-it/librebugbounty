<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Service\DisclosureBudget;
use Doctrine\DBAL\{Connection, DriverManager};
use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Uid\Uuid;

abstract class BudgetCommandFixture extends TestCase
{
    protected Connection $db;
    protected DisclosureBudget $budgets;

    protected function setUp(): void
    {
        $this->db = DriverManager::getConnection(['driver'=>'pdo_sqlite', 'memory'=>true]);
        $this->budgets = new DisclosureBudget($this->db);
        foreach ([
            'CREATE TABLE setting (id TEXT PRIMARY KEY, value TEXT)',
            'CREATE TABLE domain (id TEXT PRIMARY KEY, hostname TEXT)',
            'CREATE TABLE finding (id TEXT PRIMARY KEY, domain_id TEXT)',
            'CREATE TABLE disclosure_stage_run (id TEXT PRIMARY KEY, finding_id TEXT, basis TEXT, stage INTEGER,
                target INTEGER, state TEXT, reason TEXT, details TEXT, history TEXT, updated_at INTEGER)',
            'CREATE TABLE disclosure_budget (id TEXT PRIMARY KEY, limit_microusd INTEGER)',
            'CREATE TABLE disclosure_spend (id TEXT PRIMARY KEY, budget_id TEXT, provider TEXT, reserved INTEGER, charged INTEGER)',
            'CREATE TABLE contact_work_item (finding_id TEXT PRIMARY KEY)',
        ] as $statement) {
            $this->db->executeStatement($statement);
        }
        foreach (['20261010000000', '20261124050000', '20261124100000', '20261127130000', '20261130010000'] as $version) {
            require_once dirname(__DIR__, 2).'/migrations/Version'.$version.'.php';
            $class = 'DoctrineMigrations\\Version'.$version;
            $migration = new $class($this->db, new NullLogger());
            $migration->up(new Schema());
            foreach ($migration->getSql() as $sql) {
                $this->db->executeStatement($sql->getStatement(), $sql->getParameters(), $sql->getTypes());
            }
        }
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    protected function runRow(string $host, array $details, string $reason, string $state = 'blocked'): array
    {
        $domain = (string)Uuid::v7();
        $finding = (string)Uuid::v7();
        $run = (string)Uuid::v7();
        $this->db->insert('domain', ['id'=>$domain, 'hostname'=>$host]);
        $this->db->insert('finding', ['id'=>$finding, 'domain_id'=>$domain]);
        $this->db->insert('contact_work_item', ['finding_id'=>$finding]);
        $this->db->insert('disclosure_stage_run', ['id'=>$run, 'finding_id'=>$finding, 'basis'=>str_repeat('a', 64),
            'stage'=>1, 'target'=>2, 'state'=>$state, 'reason'=>$reason, 'history'=>'[]',
            'details'=>json_encode($details, JSON_THROW_ON_ERROR), 'updated_at'=>time()]);
        return [$run, $finding];
    }

    protected function commandResult(CommandTester $tester): array
    {
        return json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
    }

    protected function auditCount(): int
    {
        return (int)$this->db->fetchOne('SELECT COUNT(*) FROM disclosure_budget_audit');
    }
}
