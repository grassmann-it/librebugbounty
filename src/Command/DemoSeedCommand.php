<?php

declare(strict_types=1);

namespace App\Command;

use App\Demo\DemoDatabase;
use App\Demo\DemoFixtures;
use App\Service\LocalEvidenceStorage;
use Doctrine\DBAL\DriverManager;
use Doctrine\Migrations\Configuration\Connection\ExistingConnection;
use Doctrine\Migrations\Configuration\Migration\ConfigurationArray;
use Doctrine\Migrations\DependencyFactory;
use Doctrine\Migrations\MigratorConfiguration;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Mapping\UnderscoreNamingStrategy;
use Doctrine\ORM\ORMSetup;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Filesystem\Filesystem;

#[AsCommand(name: 'app:demo:seed', description: 'Build an isolated SQLite database with synthetic demonstration cases.')]
final class DemoSeedCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->addOption('database', null, InputOption::VALUE_REQUIRED, 'SQLite path (or set LBB_DEMO_DATABASE)')
            ->addOption('force-demo', null, InputOption::VALUE_NONE, 'Replace a previously seeded demo database');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        try {
            $path = DemoDatabase::path($input->getOption('database') ?? (string) getenv('LBB_DEMO_DATABASE'));
            $this->seed($path, (bool) $input->getOption('force-demo'), $io);
        } catch (\InvalidArgumentException $error) {
            $io->error($error->getMessage());
            return Command::INVALID;
        } catch (\Throwable $error) {
            $io->error($error->getMessage());
            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }

    private function seed(string $path, bool $force, SymfonyStyle $io): void
    {
        // Serialize publishers without creating a lock file next to an untrusted target.
        $directory = fopen(dirname($path), 'r');
        if ($directory === false) {
            throw new \RuntimeException('Could not open the demo database directory.');
        }
        try {
            if (!flock($directory, LOCK_EX)) {
                throw new \RuntimeException('Could not lock the demo database directory.');
            }
            $target = DemoDatabase::target($path);
            if ($target !== null && $target['size'] > 0) {
                if (!$force) {
                    throw new \InvalidArgumentException('The database is nonempty. --force-demo is only for previously seeded demo databases.');
                }
                DemoDatabase::readMarker($path);
            }
            $this->buildAndPublish($path, $target, $io);
        } finally {
            fclose($directory);
        }
    }

    private function buildAndPublish(string $path, ?array $target, SymfonyStyle $io): void
    {
        $filesystem = new Filesystem();
        $generation = bin2hex(random_bytes(12));
        $artifacts = DemoDatabase::artifacts($path, $generation);
        $staged = $filesystem->tempnam(dirname($path), '.lbb-demo-');
        $published = false;
        $createdArtifacts = false;
        try {
            $createdArtifacts = mkdir($artifacts, 0700);
            if (!$createdArtifacts) {
                throw new \RuntimeException('Could not create the demo artifact directory.');
            }
            $root = dirname(__DIR__, 2);
            $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $staged]);
            try {
                $migrations = DependencyFactory::fromConnection(new ConfigurationArray([
                    'migrations_paths' => ['DoctrineMigrations' => $root.'/migrations'],
                ]), new ExistingConnection($db));
                $io->writeln('Running migrations on the staged demo database…');
                $migrations->getMetadataStorage()->ensureInitialized();
                $latest = $migrations->getVersionAliasResolver()->resolveVersionAlias('latest');
                $plan = $migrations->getMigrationPlanCalculator()->getPlanUntilVersion($latest);
                $migrations->getMigrator()->migrate($plan, (new MigratorConfiguration())->setAllOrNothing(true));
                $db->executeStatement('PRAGMA foreign_keys = ON');

                $orm = ORMSetup::createAttributeMetadataConfiguration([$root.'/src/Entity'], true, $artifacts.'/proxies');
                $orm->setNamingStrategy(new UnderscoreNamingStrategy());
                $fixtures = new DemoFixtures(new EntityManager($db, $orm), new LocalEvidenceStorage($artifacts));
                $marker = $fixtures->populate($generation);
                DemoDatabase::mark($db, $marker);
            } finally {
                $db->close();
            }

            if (DemoDatabase::target(DemoDatabase::path($path)) !== $target) {
                throw new \RuntimeException('The target changed while staging the demo database.');
            }
            // link() publishes a new path without ever overwriting a concurrent creator.
            $published = $target === null ? @link($staged, $path) : @rename($staged, $path);
            if (!$published) {
                throw new \RuntimeException('Could not publish the demo database.');
            }
            $io->success(sprintf('Seeded %d synthetic findings in %s', $marker['findingCount'], $path));
        } finally {
            $filesystem->remove($staged);
            if (!$published && $createdArtifacts) {
                $filesystem->remove($artifacts);
            }
        }
    }
}
