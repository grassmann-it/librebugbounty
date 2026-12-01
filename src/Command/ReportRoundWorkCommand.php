<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\{ContactResearchQueue, ContactWorkflowRules, DisclosureStageQueue, ErrorLeadQueue, GmailDraftTracking, GmailReceiptSync, ReportRoundWorker, SettingsService, WorkerFailure, WorkerHeartbeatService, WorkerRuntime};
use Doctrine\DBAL\Exception\TableNotFoundException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\{InputInterface, InputOption};
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:ai-round:work', description: 'Process editorial jobs, or watch the editorial and contact queues.')]
final class ReportRoundWorkCommand extends Command
{
    public const QUEUES = ['rules', 'stages', 'reports', 'contacts', 'error-lead', 'gmail', 'gmail-receipts'];
    public const STAGE_STEPS_SETTING = 'stages.steps_per_round';
    public const LEGACY_POLL_SETTING = 'worker.report.legacy_poll';
    public const LEGACY_HEARTBEAT_SETTING = 'worker.report.legacy_heartbeat';

    public function __construct(private readonly ReportRoundWorker $worker, private readonly ContactResearchQueue $contacts,
        private readonly EntityManagerInterface $entityManager, private readonly ContactWorkflowRules $workflow,
        private readonly WorkerRuntime $runtime, private readonly WorkerFailure $failures,
        private readonly SettingsService $settings,
        private readonly ?DisclosureStageQueue $stages = null,
        private readonly ?GmailDraftTracking $gmailTracking = null,
        private readonly ?GmailReceiptSync $gmailSync = null,
        private readonly ?ErrorLeadQueue $errorLeads = null) { parent::__construct(); }

    protected function configure(): void
    {
        $this->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Maximum report jobs per batch (1–100).', '1')
            ->addOption('watch', null, InputOption::VALUE_NONE, 'Process editorial and contact jobs continuously.')
            ->addOption('only', null, InputOption::VALUE_REQUIRED, 'Comma-separated queues to watch: '.implode(', ', self::QUEUES).'. Default: all.')
            ->addOption('worker-id', null, InputOption::VALUE_REQUIRED, 'Name of this worker for its heartbeat.', 'ai-report-worker');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $limit = $input->getOption('limit');
        if (!is_string($limit) || !ctype_digit($limit) || (int)$limit < 1 || (int)$limit > 100) return Command::INVALID;
        $watch = (bool) $input->getOption('watch');
        $only = $input->getOption('only');
        $queues = is_string($only) && $only !== '' ? array_values(array_unique(array_map('trim', explode(',', $only)))) : self::QUEUES;
        if (array_diff($queues, self::QUEUES)) {
            $output->writeln('<error>--only accepts '.implode(', ', self::QUEUES).'.</error>');
            return Command::INVALID;
        }
        $workerId = (string) $input->getOption('worker-id');
        if (!preg_match('/^'.SettingsService::WORKER_ID_PATTERN.'$/D', $workerId)) return Command::INVALID;
        $stop = false;
        $stopping = static function () use (&$stop): bool { return $stop; };
        $legacyPoll = $legacyHeartbeat = false;
        if ($watch) {
            if (function_exists('pcntl_async_signals')) {
                pcntl_async_signals(true);
                $shutdown = static function () use (&$stop): void { $stop = true; };
                pcntl_signal(SIGINT, $shutdown);
                pcntl_signal(SIGTERM, $shutdown);
            }

            // Read startup settings through the application connection only after
            // the migration connection confirms the upgrade has committed.
            $this->runtime->start(WorkerHeartbeatService::REPORT, $workerId, false);
            while (!$this->runtime->schemaReady($output)) {
                if (!$this->runtime->idle(2_000_000, $stopping, $output)) return Command::SUCCESS;
            }
            if ($stop || $this->runtime->shouldRestart($output)) return Command::SUCCESS;
            try {
                $legacyPoll = $this->settings->getBool(self::LEGACY_POLL_SETTING);
                $legacyHeartbeat = $this->settings->getBool(self::LEGACY_HEARTBEAT_SETTING);
            } catch (TableNotFoundException) {
                // A fresh installation will wait for its schema below.
            }
        }
        $this->runtime->start(WorkerHeartbeatService::REPORT, $workerId, $watch, $legacyHeartbeat);
        if (!$watch) {
            for ($n = 0; $n < (int)$limit; ++$n) {
                if ($this->runtime->shouldRestart($output)) break;
                if (!$this->runtime->schemaReady($output)) return Command::FAILURE;
                $this->entityManager->clear();
                $result = $this->worker->once() ?? ($this->errorLeads?->pending() ? $this->errorLeads->once() : null);
                if (!$result) break;
                $output->writeln($result['job'].' '.$result['state']);
            }
            $output->writeln($n.' dispatch(es).');
            return Command::SUCCESS;
        }

        $retryAt = [];
        $idleSeconds = 2;
        do {
            $worked = false;
            $gmailWorkerIds = null;
            $schemaReady = null;
            $all = ['rules'=>$this->workflow, 'stages'=>$this->stages, 'reports'=>$this->worker, 'contacts'=>$this->contacts, 'error-lead'=>$this->errorLeads,
                'gmail'=>$this->gmailTracking, 'gmail-receipts'=>$this->gmailSync];
            foreach (array_intersect_key($all, array_flip($queues)) as $name => $queue) {
                if ($stop || $this->runtime->shouldRestart($output)) return Command::SUCCESS;
                if (!$queue || time() < ($retryAt[$name] ?? 0)) continue;
                $schemaReady ??= $this->runtime->schemaReady($output);
                if (!$schemaReady) break;
                try {
                    if ($name === 'gmail' || $name === 'gmail-receipts') {
                        $gmailWorkerIds ??= $this->settings->gmailWorkerIds();
                        if ($gmailWorkerIds && !in_array($workerId, $gmailWorkerIds, true)) continue;
                    }
                    // Stage steps are short, each in its own transaction: several per round keep runs moving.
                    $steps = $name === 'stages' ? $this->stageSteps() : 1;
                    for ($n = 0; $n < $steps && !$stop && $queue->pending(); ++$n) {
                        if ($n > 0 && $this->runtime->shouldRestart($output)) return Command::SUCCESS;
                        $this->entityManager->clear();
                        $result = $queue instanceof ContactResearchQueue ? $queue->once($workerId) : $queue->once();
                        if ($queue instanceof DisclosureStageQueue && ($phases = $queue->phaseMetrics())) {
                            $metrics = [];
                            foreach ($phases as $phase => $value) $metrics[] = $phase.'='.$value;
                            $output->writeln('stage-phases '.implode(' ', $metrics));
                        }
                        if (!$result) break;
                        $output->writeln($name.' '.$result['job'].' '.$result['state']);
                        $worked = true;
                    }
                    unset($retryAt[$name]);
                } catch (\Throwable $error) {
                    $failure = $this->failures->record('Poll '.$name.' queue', $error);
                    $output->writeln('<error>Queue unavailable: '.$name.'. '.$failure.'</error>');
                    $retryAt[$name] = time()+10;
                }
            }
            if ($worked) {
                $idleSeconds = 2;
                continue;
            }
            $delay = $idleSeconds * 1_000_000;
            if (!$legacyPoll) {
                // Sample a narrow range even at the 2 s and 10 s boundaries.
                $delay = random_int(max(2_000_000, $delay - 500_000), min(10_000_000, $delay + 500_000));
                $idleSeconds = min(10, $idleSeconds * 2);
            }
            if (!$this->runtime->idle($delay, $stopping, $output)) break;
        } while (!$stop);
        return Command::SUCCESS;
    }

    private function stageSteps(): int
    {
        $value = $this->entityManager->getConnection()->fetchOne('SELECT value FROM setting WHERE id=?', [self::STAGE_STEPS_SETTING]);
        return is_string($value) && ctype_digit($value) ? max(1, min(50, (int) $value)) : 3;
    }
}
