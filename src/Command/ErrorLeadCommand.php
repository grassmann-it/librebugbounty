<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\{ErrorLeadEvidence, ErrorLeadQueue, FindingAnalysisSuggestion, ReportRoundCatalog, SqliteBusyRetry};
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\{InputInterface, InputOption};
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:cribrum:error-lead', description: 'Gespeicherte Cribrum-Fehlerbeobachtungen auf zusätzliche Belege prüfen.')]
final class ErrorLeadCommand extends Command
{
    private SqliteBusyRetry $busy;

    public function __construct(private readonly ErrorLeadQueue $queue, private readonly FindingAnalysisSuggestion $route,
        private readonly EntityManagerInterface $entities)
    {
        parent::__construct();
        $this->busy = new SqliteBusyRetry();
    }

    /** Tests replace the 5/15/45 s backoff. */
    public function withBusyRetry(SqliteBusyRetry $busy): self
    {
        $this->busy = $busy;
        return $this;
    }

    protected function configure(): void
    {
        $this->addOption('since', null, InputOption::VALUE_REQUIRED, 'Klassifiziert ab Datum oder relativer Zeit, z. B. „-2 hours“')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Höchstens so viele Beobachtungen prüfen')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Nur Umfang und Kostenobergrenze anzeigen')
            ->addOption('retry-unknown', null, InputOption::VALUE_NONE, 'Verlorene Läufe (dispatching/unknown) erneut prüfen; nur bei Routen ohne Kosten pro Anfrage')
            ->addOption('retry-invalid', null, InputOption::VALUE_NONE, 'Läufe mit ungültiger Modellantwort (invalid_output) erneut prüfen; nur bei Routen ohne Kosten pro Anfrage')
            ->addOption('allow-paid-retry', null, InputOption::VALUE_NONE, 'Mit --retry-invalid auch auf einer kostenpflichtigen Route; verlangt --max-usd')
            ->addOption('max-usd', null, InputOption::VALUE_REQUIRED, 'Kostenobergrenze dieses Laufs in USD (Pflicht bei --allow-paid-retry)')
            ->addOption('cost-per-observation', null, InputOption::VALUE_REQUIRED, 'Kostenobergrenze pro Beobachtung in USD, nur für diesen Lauf');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $since = $input->getOption('since');
        $limit = $input->getOption('limit');
        $time = $since === null ? null : strtotime($since);
        if ($time === false
            || ($limit !== null && !filter_var($limit, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]))) {
            $io->error('Erwartet werden ein gültiges Datum und ein positives Limit.');
            return Command::INVALID;
        }
        $paid = (bool)$input->getOption('allow-paid-retry');
        $maxUsd = $costCap = null;
        try {
            if ($input->getOption('max-usd') !== null) $maxUsd = ReportRoundCatalog::parseBudget($input->getOption('max-usd'));
            if ($input->getOption('cost-per-observation') !== null) $costCap = ReportRoundCatalog::parseBudget($input->getOption('cost-per-observation'));
        } catch (\DomainException) {
            $io->error('--max-usd und --cost-per-observation erwarten einen USD-Betrag.');
            return Command::INVALID;
        }
        if ($costCap !== null && $costCap > FindingAnalysisSuggestion::MAX_COST) {
            $io->error(sprintf('--cost-per-observation darf höchstens %.2f USD betragen.', FindingAnalysisSuggestion::MAX_COST / 1000000));
            return Command::INVALID;
        }
        if ($paid && (!$input->getOption('retry-invalid') || !$maxUsd)) {
            $io->error('--allow-paid-retry verlangt --retry-invalid und eine positive --max-usd.');
            return Command::INVALID;
        }
        $included = $this->route->includedRoute();
        $retryUnknown = $retryInvalid = false;
        foreach (['retry-unknown', 'retry-invalid'] as $option) {
            if (!$input->getOption($option)) continue;
            // A repeated paid request is charged again: only an explicit, capped invalid_output retry may do that.
            if ($option === 'retry-invalid' && $paid && !$included) {
                $retryInvalid = true;
                continue;
            }
            if (!$included) {
                $io->warning("--$option gilt nur für Routen ohne Kosten pro Anfrage; diese Läufe bleiben unverändert.");
                continue;
            }
            if ($option === 'retry-unknown') $retryUnknown = true; else $retryInvalid = true;
        }
        $rows = $this->queue->candidates($time === null ? null : date('Y-m-d H:i:s', $time), $limit === null ? -1 : (int)$limit, $retryUnknown, $retryInvalid);
        $perObservation = $costCap ?? $this->route->settings()['errorLeadCost'];
        $ceiling = $included ? 0 : count($rows) * $perObservation;
        if ($maxUsd !== null) $ceiling = min($ceiling, $maxUsd);
        $io->writeln(sprintf('Fälle: %d · Beobachtungen: %d · Kostenobergrenze: %.6f USD.',
            count(array_unique(array_column($rows, 'finding_id'))), count($rows), ($maxUsd === null ? count($rows) * $perObservation : $ceiling) / 1000000));
        if (!$rows || $input->getOption('dry-run') || !$io->confirm('Bestandslauf starten?', false)) return Command::SUCCESS;

        $states = $categories = $diagnostics = [];
        $io->progressStart(count($rows));
        $spent = 0;
        foreach ($rows as $row) {
            // The next observation may cost up to its cap; stop before the run could pass --max-usd.
            if ($maxUsd !== null && !$included && $spent + $perObservation > $maxUsd) {
                $states['run_budget'] = ($states['run_budget'] ?? 0) + 1;
                $io->progressAdvance();
                continue;
            }
            // Another writer can hold the database longer than the busy timeout. Retry this observation, then skip it.
            [$completed, $receipt] = $this->busy->run(function () use ($row, $retryUnknown, $retryInvalid, $costCap): array {
                $this->entities->clear();
                $this->queue->enqueue($row, $retryUnknown, $retryInvalid);
                $receipt = $this->queue->once($row, $costCap);
                return $receipt['state'] === 'claimed' ? $this->queue->awaitResult($row) : $receipt;
            }, function () use ($row, $included): void {
                if ($included) $this->queue->release($row);
            });
            if (!$completed) $receipt = ['state'=>'busy', 'categories'=>[]];
            if (!$included) $spent += $this->queue->spent($row);
            $state = $receipt['state'];
            $states[$state] = 1 + ($states[$state] ?? 0);
            if (isset($receipt['diagnostic'])) $diagnostics[$receipt['diagnostic']] = 1 + ($diagnostics[$receipt['diagnostic']] ?? 0);
            foreach ($receipt['categories'] as $category) $categories[$category] = 1 + ($categories[$category] ?? 0);
            $io->progressAdvance();
        }
        $io->progressFinish();
        foreach ($states as $state=>$count) $io->writeln($state.'  '.$count);
        if (!$included) $io->writeln(sprintf('Kosten dieses Laufs: %.6f USD', $spent / 1000000));
        // A completed review whose cited evidence failed every check.
        foreach ($diagnostics as $diagnostic=>$count) $io->writeln('  davon '.$diagnostic.'  '.$count);
        $table = [];
        foreach (ErrorLeadEvidence::CATEGORIES as $key=>$category) $table[] = [$category[0], $categories[$key] ?? 0];
        $io->table(['Befundkategorie', 'Vorschläge'], $table);
        return array_diff(array_keys($states), ['done','claimed']) ? Command::FAILURE : Command::SUCCESS;
    }
}
