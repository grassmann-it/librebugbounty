<?php

namespace App\Command;

use App\Entity\ScreenshotJob;
use App\Repository\ScreenshotJobRepository;
use App\Service\ScreenshotOperationLock;
use App\Service\ScreenshotQueueService;
use App\Service\WorkerHeartbeatService;
use App\Service\WorkerRuntime;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:screenshot:worker', description: 'Process persistent screenshot jobs one at a time.')]
final class ScreenshotWorkerCommand extends Command
{
    private bool $stop = false;

    public function __construct(
        private readonly ScreenshotQueueService $queue,
        private readonly ManagerRegistry $doctrine,
        private readonly ScreenshotOperationLock $operationLock,
        private readonly WorkerRuntime $runtime,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('once', null, InputOption::VALUE_NONE, 'Process at most one queued job and exit.')
            ->addOption('sleep', null, InputOption::VALUE_REQUIRED, 'Idle polling interval in seconds.', '2')
            ->addOption('max-jobs', null, InputOption::VALUE_REQUIRED, 'Exit after this many jobs; zero means unlimited.', '0')
            ->addOption('worker-id', null, InputOption::VALUE_REQUIRED, 'Unique lock suffix when several workers use separate browser sidecars.', 'default');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $workerId = preg_replace('/[^A-Za-z0-9_-]+/', '-', (string) $input->getOption('worker-id'));
        $workerId = trim($workerId === null ? '' : $workerId, '-');
        $workerId = $workerId === '' ? 'default' : $workerId;
        $this->stop = false;
        $lock = fopen(sys_get_temp_dir().'/librebugbounty-screenshot-worker-'.$workerId.'.lock', 'c+');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            $output->writeln('<error>Another screenshot worker already owns the queue.</error>');
            return Command::FAILURE;
        }

        if (function_exists('pcntl_async_signals')) {
            pcntl_async_signals(true);
            pcntl_signal(SIGTERM, fn () => $this->stop = true);
            pcntl_signal(SIGINT, fn () => $this->stop = true);
        }

        $once = (bool) $input->getOption('once');
        $sleepMicros = max(100000, (int) round((float) $input->getOption('sleep') * 1000000));
        $maxJobs = max(0, (int) $input->getOption('max-jobs'));
        $processed = 0;
        $maintained = false;
        $stopping = fn (): bool => $this->stop;

        try {
            $this->runtime->start(WorkerHeartbeatService::SCREENSHOT, $workerId, !$once);
            while (!$this->stop && !$this->runtime->shouldRestart($output)) {
                if (!$this->runtime->schemaReady($output)) {
                    if ($once) return Command::FAILURE;
                    if (!$this->runtime->idle(2_000_000, $stopping, $output)) break;
                    continue;
                }
                if (!$maintained) {
                    $this->recoverInterrupted($output);
                    $maintained = true;
                    continue;
                }
                $ready = true;
                $job = $this->queue->processNext(function () use ($output, &$ready): bool {
                    return $ready = !$this->stop && !$this->runtime->shouldRestart($output) && $this->runtime->schemaReady($output);
                });
                if (!$ready) continue;
                if ($job !== null) {
                    $processed++;
                    $output->writeln(sprintf('%s %s', substr($job->getId(), 0, 8), $job->getStatus()));
                    $manager = $this->doctrine->getManagerForClass(ScreenshotJob::class);
                    if ($manager instanceof EntityManagerInterface) {
                        $manager->clear();
                    }
                    if ($once || ($maxJobs > 0 && $processed >= $maxJobs)) {
                        break;
                    }
                    continue;
                }

                if ($once) {
                    break;
                }
                if (!$this->runtime->idle($sleepMicros, $stopping, $output)) break;
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }

        return Command::SUCCESS;
    }

    private function screenshotJobs(): ScreenshotJobRepository
    {
        $repository = $this->doctrine->getRepository(ScreenshotJob::class);
        if (!$repository instanceof ScreenshotJobRepository) {
            throw new \LogicException('Screenshot job repository is not available.');
        }

        return $repository;
    }

    private function recoverInterrupted(OutputInterface $output): void
    {
        [$failed, $recovered] = $this->operationLock->synchronizedMaintenance(function (): array {
            $jobs = $this->screenshotJobs();

            return [$jobs->failRepeatedlyInterrupted(), $jobs->recoverInterrupted()];
        });
        if ($failed > 0) {
            $output->writeln(sprintf('Marked %d repeatedly interrupted screenshot job(s) as failed.', $failed));
        }
        if ($recovered > 0) {
            $output->writeln(sprintf('Requeued %d interrupted screenshot job(s).', $recovered));
        }
    }
}
