<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261129150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Record the booking time and purpose of new disclosure spend reservations.';
    }

    public function up(Schema $schema): void
    {
        $columns = $this->connection->fetchFirstColumn("SELECT name FROM pragma_table_info('disclosure_spend')");
        if (!in_array('created_at', $columns, true)) {
            $this->addSql('ALTER TABLE disclosure_spend ADD COLUMN created_at INTEGER DEFAULT NULL');
        }
        if (!in_array('purpose', $columns, true)) {
            $this->addSql('ALTER TABLE disclosure_spend ADD COLUMN purpose TEXT DEFAULT NULL');
        }
    }

    public function down(Schema $schema): void
    {
        // Older code can use the table with these nullable columns. Keep recorded booking metadata.
    }
}
