<?php

namespace App\Command;

use App\Service\CribrumReclassifyService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:cribrum:reclassify', description: 'Re-run current Cribrum rule packs against stored observations. Local only; manual claim decisions are preserved.')]
final class CribrumReclassifyCommand extends Command
{
    public function __construct(private readonly CribrumReclassifyService $reclassify)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('finding', null, InputOption::VALUE_REQUIRED, 'Restrict reclassification to one finding ID.')
            ->addOption('since', null, InputOption::VALUE_REQUIRED, 'Only findings created since this PHP datetime expression, for example "24 hours ago".')
            ->addOption('claim', null, InputOption::VALUE_REQUIRED, 'Only findings with the given current claim, for example error_disclosure.')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Classify without writing claim suggestions.')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Allow writes without confirmation.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $finding = $input->getOption('finding');
        if ($finding !== null && (!is_string($finding) || trim($finding) === '')) {
            $io->error('--finding must be a non-empty finding ID.');

            return Command::INVALID;
        }
        $dryRun = (bool) $input->getOption('dry-run');
        $claim = $input->getOption('claim');
        $since = null;
        $sinceValue = $input->getOption('since');
        if ($sinceValue !== null) {
            if (!is_string($sinceValue) || trim($sinceValue) === '') {
                $io->error('--since must be a non-empty PHP datetime expression.');

                return Command::INVALID;
            }
            try {
                $since = new \DateTimeImmutable(trim($sinceValue));
            } catch (\Exception) {
                $io->error('--since must be a valid PHP datetime expression.');

                return Command::INVALID;
            }
        }
        if (!$dryRun && !$input->getOption('force')
            && !$io->confirm('Writing can increment basis_revision and make disclosure stage runs stale. Continue?', false)) {
            $io->note('Reclassification cancelled. Use --force to allow writes without confirmation.');

            return Command::SUCCESS;
        }
        try {
            $summary = $this->reclassify->reclassify(
                $finding === null ? null : trim($finding),
                $dryRun,
                $since,
                $claim,
                static function (int $done, int $total) use ($io): void {
                    if ($total === 0) return;
                    if ($done === 0) {
                        $io->progressStart($total);
                    } elseif ($done === $total) {
                        $io->progressFinish();
                    } else {
                        $io->progressAdvance();
                    }
                },
            );
        } catch (\InvalidArgumentException $error) {
            $io->error($error->getMessage());

            return Command::INVALID;
        }
        $io->text(($dryRun ? 'Dry run: nothing was written. ' : '').sprintf(
            'Reclassified %d observations (%d suggestions, %d skipped without artifact or current-PoC capture).',
            $summary['processed'],
            $summary['suggestions'],
            $summary['skipped'],
        ));
        if ($dryRun) {
            $io->text(sprintf('Observations with a database error review hint: %d.', $summary['databaseReviewHints']));
            $io->text(sprintf('Observations with a reflected SQL query review hint: %d.', $summary['reflectedSqlReviewHints']));
            $io->text(sprintf('Findings with a new SQL injection suspicion: %d.', $summary['newSqlSuspicions']));
        }
        if ($summary['errors'] !== []) {
            $io->warning(array_merge(['Some observations could not be reclassified:'], $summary['errors']));

            return Command::FAILURE;
        }
        $io->success('Reclassification finished.');

        return Command::SUCCESS;
    }
}
