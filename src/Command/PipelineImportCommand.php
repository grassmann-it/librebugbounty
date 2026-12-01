<?php

declare(strict_types=1);

namespace App\Command;

use App\Pipeline\Legacy\LegacyImport;
use App\Service\UiTranslator;
use Doctrine\DBAL\Exception as DatabaseException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:pipeline:import', description: 'Preview, import or inspect a local REPORT-GEN manifest.')]
final class PipelineImportCommand extends Command
{
    public function __construct(private readonly LegacyImport $import, private readonly UiTranslator $ui)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('source', mode: InputOption::VALUE_REQUIRED, description: 'Local REPORT-GEN directory to read.')
            ->addOption('ledger', mode: InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
                description: 'Override the ledger selection with a path relative to the source directory. Repeat for multiple ledgers.')
            ->addOption('apply', mode: InputOption::VALUE_REQUIRED, description: 'Import only if this preview snapshot ID still matches.')
            ->addOption('snapshot', mode: InputOption::VALUE_REQUIRED, description: 'Read an imported snapshot by ID without reading the source.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $source = $input->getOption('source');
        $paths = $input->getOption('ledger');
        $apply = $input->getOption('apply');
        $snapshot = $input->getOption('snapshot');
        if (($snapshot !== null && ($source !== null || $apply !== null || $paths !== []))
            || ($snapshot === null && ($source === null || $source === ''))
            || (($id = $snapshot ?? $apply) !== null && !preg_match('/\A[a-f0-9]{64}\z/', $id))) {
            $output->writeln($this->ui->trans('Gib ein REPORT-GEN-Quellverzeichnis oder eine gespeicherte Snapshot-ID an.'));

            return self::INVALID;
        }

        try {
            $report = $snapshot !== null ? $this->import->snapshot($snapshot) : $this->import->run($source, $paths, $apply);
        } catch (\DomainException) {
            $output->writeln($this->ui->trans('Der Importstand hat sich geändert. Erstelle eine neue Vorschau.'));

            return self::FAILURE;
        } catch (\InvalidArgumentException) {
            $output->writeln($this->ui->trans('Das REPORT-GEN-Quellverzeichnis oder der Ledger-Pfad ist ungültig.'));

            return self::INVALID;
        } catch (DatabaseException) {
            $output->writeln($this->ui->trans('Der Manifestimport ist fehlgeschlagen. Prüfe die lokale Datenbank und die A2-Migration.'));

            return self::FAILURE;
        }
        if ($report === null) {
            $output->writeln($this->ui->trans('Das gespeicherte REPORT-GEN-Manifest wurde nicht gefunden.'));

            return self::FAILURE;
        }

        $output->writeln(json_encode($report, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), OutputInterface::OUTPUT_RAW);

        return self::SUCCESS;
    }
}
