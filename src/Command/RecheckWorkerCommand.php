<?php

namespace App\Command;

use App\Entity\Finding;
use App\Service\RecheckService;
use App\Service\WorkerHeartbeatService;
use App\Service\WorkerRuntime;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Stock recheck worker process. Several instances run in parallel; each one
 * claims the oldest due finding atomically, runs a headless browser retest
 * without a screenshot, and commits each run on its own. Every completed run
 * moves nextDueAt forward and a claim expires after 24 hours, so a stop or
 * crash resumes seamlessly.
 */
#[AsCommand(name: 'app:recheck:worker', description: 'Recheck stock findings older than the cadence, one at a time.')]
final class RecheckWorkerCommand extends Command
{
    private bool $stop = false;

    public function __construct(
        private readonly RecheckService $recheckService,
        private readonly ManagerRegistry $doctrine,
        private readonly WorkerRuntime $runtime,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('once', null, InputOption::VALUE_NONE, 'Process at most one due finding and exit.')
            ->addOption('until-empty', null, InputOption::VALUE_NONE, 'Exit as soon as no due finding is claimable instead of idling. Used by app:recheck:catch-up fleets.')
            ->addOption('sleep', null, InputOption::VALUE_REQUIRED, 'Idle polling interval in seconds.', '300')
            ->addOption('max-jobs', null, InputOption::VALUE_REQUIRED, 'Exit after this many rechecks; zero means unlimited.', '0')
            ->addOption('timeout', null, InputOption::VALUE_REQUIRED, 'Per-finding browser timeout in milliseconds.', '120000');
        $this->addOption('worker-id', null, InputOption::VALUE_REQUIRED, 'Stable identity for the health panel; ad-hoc processes use their PID.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->stop = false;
        $workerId = (string) ($input->getOption('worker-id') ?? 'process-'.getmypid());
        // No global lock: several worker processes claim findings atomically
        // in the database (see RecheckService).
        if (function_exists('pcntl_async_signals')) {
            pcntl_async_signals(true);
            pcntl_signal(SIGTERM, fn () => $this->stop = true);
            pcntl_signal(SIGINT, fn () => $this->stop = true);
        }

        $once = (bool) $input->getOption('once');
        $untilEmpty = (bool) $input->getOption('until-empty');
        $sleepMicros = max(1000000, (int) round((float) $input->getOption('sleep') * 1000000));
        $maxJobs = max(0, (int) $input->getOption('max-jobs'));
        $timeout = max(1000, (int) $input->getOption('timeout'));
        $processed = 0;

        $this->runtime->start(WorkerHeartbeatService::RECHECK, $workerId, !$once);
        $stopping = fn (): bool => $this->stop;
        while (!$this->stop && !$this->runtime->shouldRestart($output)) {
            if (!$this->runtime->schemaReady($output)) {
                if ($once) return Command::FAILURE;
                if (!$this->runtime->idle(2_000_000, $stopping, $output)) break;
                continue;
            }
            $outcome = $this->recheckService->processNext($timeout);
            if ($outcome !== null) {
                $processed++;
                $output->writeln(sprintf('%s %s', (new \DateTimeImmutable())->format('H:i:s'), $outcome));
                $manager = $this->doctrine->getManagerForClass(Finding::class);
                if ($manager instanceof EntityManagerInterface) {
                    $manager->clear();
                }
                if ($once || ($maxJobs > 0 && $processed >= $maxJobs)) {
                    break;
                }
                continue;
            }

            if ($once || $untilEmpty) {
                break;
            }
            if (!$this->runtime->idle($sleepMicros, $stopping, $output)) break;
        }

        return Command::SUCCESS;
    }
}
