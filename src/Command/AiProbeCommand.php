<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\AiProbe;
use App\Service\ReportRoundCatalog;
use App\Service\UiTranslator;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:ai:probe', description: 'Check the pilot AI routes with synthetic requests.')]
final class AiProbeCommand extends Command
{
    public function __construct(private readonly AiProbe $probe, private readonly UiTranslator $ui)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setDescription($this->ui->trans('Prüft die Pilot-KI-Routen mit synthetischen Anfragen.'))
            ->addOption('target', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
                $this->ui->trans('Probe-Ziel, wiederholbar. Standardmäßig werden alle konfigurierten Ziele geprüft.').' '.implode(', ', AiProbe::targets()))
            ->addOption('max-usd', null, InputOption::VALUE_REQUIRED, $this->ui->trans('Kostenlimit für den gesamten Lauf in USD.'), '0.10')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, $this->ui->trans('Zeigt die geplanten Anfragen als JSON an, ohne sie zu senden.'));
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $tableOutput = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
        $targets = $input->getOption('target');
        if (array_diff($targets, AiProbe::targets())) {
            return $this->error($output, $tableOutput, 'unknown_target', $this->ui->trans('Unbekanntes Probe-Ziel.'), self::INVALID);
        }
        try {
            $max = ReportRoundCatalog::parseBudget($input->getOption('max-usd'));
        } catch (\DomainException) {
            return $this->error($output, $tableOutput, 'invalid_budget', $this->ui->trans('Ungültiges USD-Limit.'), self::INVALID);
        }
        try {
            $report = $this->probe->run($targets, $max, $input->getOption('dry-run'));
        } catch (\Throwable) {
            return $this->error($output, $tableOutput, 'probe_failed', $this->ui->trans('Die Probe konnte nicht abgeschlossen werden.'), self::FAILURE);
        }

        $output->writeln(ReportRoundCatalog::json($report), OutputInterface::OUTPUT_RAW);
        $this->renderTable($tableOutput, $report);
        if (!$report['results']) {
            $tableOutput->writeln($this->ui->trans('Keine Probe-Ziele konfiguriert.'));
            return self::FAILURE;
        }
        return in_array(false, array_column($report['results'], 'ok'), true) ? self::FAILURE : self::SUCCESS;
    }

    private function renderTable(OutputInterface $output, array $report): void
    {
        $output->writeln($this->ui->trans('Reserviert {reserved} USD · Limit {max} USD', [
            'reserved' => $this->ui->formatNumber($report['reservedUsd'], 6),
            'max' => $this->ui->formatNumber($report['maxUsd'], 6),
        ]));
        if ($report['budgetBlocked']) $output->writeln($this->ui->trans('Das Kostenlimit blockiert weitere Anfragen.'));
        if (!$report['results']) return;

        $table = new Table($output);
        $table->setHeaders([
            $this->ui->trans('Ziel'), $this->ui->trans('Anbieter'), $this->ui->trans('Modell'), 'HTTP',
            $this->ui->trans('Status'), 'ms', $this->ui->trans('Token ein/aus'), 'USD',
            $this->ui->trans('Auszug'), $this->ui->trans('Quellen'), $this->ui->trans('Datenschutz'),
        ]);
        $table->setColumnMaxWidth(8, 28)->setColumnMaxWidth(10, 28);
        foreach ($report['results'] as $row) {
            $status = match ($row['ok']) { true => 'OK', null => 'dry-run', false => $row['errorClass'].'/'.$row['errorCode'] };
            $table->addRow([
                $row['target'].'/'.$row['check'], $row['provider'], $row['model'], $row['httpStatus'] ?? '—',
                $status, $row['latencyMs'] ?? '—', $row['usage'] === null ? '—' : $row['usage']['input'].'/'.$row['usage']['output'],
                $row['estimatedUsd'] === null ? '—' : $this->ui->formatNumber($row['estimatedUsd'], 6),
                OutputFormatter::escape($row['excerpt'] ?? '—'), $row['sourceCount'] ?? '—',
                $row['privacy'] ? ReportRoundCatalog::json($row['privacy']) : '—',
            ]);
        }
        $table->render();
    }

    private function error(OutputInterface $output, OutputInterface $tableOutput, string $code, string $message, int $exit): int
    {
        $output->writeln(ReportRoundCatalog::json(['errorCode' => $code]), OutputInterface::OUTPUT_RAW);
        $tableOutput->writeln($message);
        return $exit;
    }
}
