<?php

namespace App\Service;

use Doctrine\DBAL\Exception\TableNotFoundException;
use Doctrine\Migrations\DependencyFactory;
use Doctrine\Migrations\Metadata\Storage\TableMetadataStorageConfiguration;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/** Read the live migration inventory and ledger without loading migration PHP into a worker. */
final class MigrationStatus
{
    public function __construct(
        #[Autowire(service: 'doctrine.migrations.dependency_factory')] private readonly DependencyFactory $migrations,
    ) {
    }

    public function pending(): int
    {
        $config = $this->migrations->getConfiguration();
        $versions = $config->getMigrationClasses();
        foreach ($config->getMigrationDirectories() as $namespace => $directory) {
            $files = glob($directory.'/Version*.php', GLOB_NOSORT | GLOB_ERR);
            if ($files === false || !is_dir($directory) || !is_readable($directory)) {
                throw new \RuntimeException('The migration directory is unavailable.');
            }
            foreach ($files as $file) {
                $versions[] = $namespace.'\\'.basename($file, '.php');
            }
        }

        $storage = $config->getMetadataStorageConfiguration() ?? new TableMetadataStorageConfiguration();
        if (!$storage instanceof TableMetadataStorageConfiguration) {
            throw new \LogicException('The migration ledger must use table metadata storage.');
        }

        $db = $this->migrations->getConnection();
        try {
            $applied = $db->fetchFirstColumn('SELECT '.$db->quoteIdentifier($storage->getVersionColumnName())
                .' FROM '.$db->quoteIdentifier($storage->getTableName()));
        } catch (TableNotFoundException) {
            $applied = [];
        }

        return count(array_diff(array_unique($versions), $applied));
    }
}
