<?php

declare(strict_types=1);

namespace App\Command;

use App\Pipeline\Operator\ExactHost;
use App\Service\{DisclosureStageQueue, ReportRoundCatalog};
use Doctrine\DBAL\Exception as DatabaseException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\{InputInterface, InputOption};
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Uid\Uuid;

#[AsCommand(name: 'app:stages:gmail-reconcile', description: 'Reconcile a Gmail draft, replacement or deletion.')]
final class StageGmailReconcileCommand extends Command
{
    public function __construct(private readonly DisclosureStageQueue $stages)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('host', null, InputOption::VALUE_REQUIRED, 'Exact lead host.')
            ->addOption('run-id', null, InputOption::VALUE_REQUIRED, 'UUID of the run to reconcile.')
            ->addOption('deletion', null, InputOption::VALUE_NONE, 'Adopt the bound deletion receipt from the bridge ledger.')
            ->addOption('confirm-deleted', null, InputOption::VALUE_REQUIRED, 'Confirm that this exact Gmail draft ID was deleted.')
            ->addOption('confirm-missing', null, InputOption::VALUE_REQUIRED, 'Check this exact Gmail draft ID for external removal. Use --yes to record it.')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Show the proposed result without changing the run.')
            ->addOption('yes', null, InputOption::VALUE_NONE, 'Perform readback if needed and record the result.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $runId = (string)$input->getOption('run-id');
        $runId = Uuid::isValid($runId) ? Uuid::fromString($runId)->toRfc4122() : null;
        try {
            $host = ExactHost::normalize((string)$input->getOption('host'));
        } catch (\InvalidArgumentException) {
            $host = null;
        }

        $result = ['status'=>'invalid_input', 'host'=>$host, 'run_id'=>$runId, 'attempt_state'=>null, 'stage_state'=>null];
        $exit = self::INVALID;
        $confirmDeleted = $input->getOption('confirm-deleted');
        $confirmMissing = $input->getOption('confirm-missing');
        $deletion = $input->getOption('deletion') || $confirmDeleted !== null;
        if ($host !== null && $runId !== null
            && ($confirmDeleted === null || preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $confirmDeleted))
            && ($confirmMissing === null || (!$deletion && preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $confirmMissing)))) {
            try {
                $confirmed = ($input->getOption('yes') || $confirmDeleted !== null) && !$input->getOption('dry-run');
                $reconciled = match (true) {
                    $confirmMissing !== null => $this->stages->reconcileMissingGmailDraft($host, $runId, $confirmMissing, $confirmed, self::operator()),
                    $deletion => $this->stages->reconcileGmailDeletion($host, $runId, $confirmed, $confirmDeleted),
                    default => $this->stages->reconcileGmailDraft($host, $runId, $confirmed),
                };
                $result = array_replace($result, $reconciled);
            } catch (\DomainException $error) {
                $code = $error->getMessage();
                $result['status'] = preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $code) ? $code : 'reconcile_unavailable';
            } catch (DatabaseException | \JsonException) {
                $result['status'] = 'reconcile_unavailable';
            }
            $exit = in_array($result['status'], ['preview', 'verified', 'unchanged', 'deleted_internal', 'missing_external'], true)
                ? self::SUCCESS : self::FAILURE;
        }

        $output->writeln(ReportRoundCatalog::json($result), OutputInterface::OUTPUT_RAW);
        return $exit;
    }

    private static function operator(): string
    {
        if (function_exists('posix_geteuid') && function_exists('posix_getpwuid')) {
            $uid = posix_geteuid();
            return posix_getpwuid($uid)['name'] ?? 'uid:'.$uid;
        }
        return getenv('USER') ?: 'cli';
    }
}
