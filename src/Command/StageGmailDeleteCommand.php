<?php

declare(strict_types=1);

namespace App\Command;

use App\Pipeline\Operator\ExactHost;
use App\Service\{DisclosureStageQueue, GmailRateLimited};
use Doctrine\DBAL\Exception as DatabaseException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\{InputInterface, InputOption};
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:stages:gmail-delete', description: 'Delete verified Gmail drafts and return their runs to a decision.')]
final class StageGmailDeleteCommand extends Command
{
    use ConfirmsBulkChanges;

    public function __construct(private readonly DisclosureStageQueue $stages)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('host', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Exact lead host. Repeat for several.')
            ->addOption('to', null, InputOption::VALUE_REQUIRED, 'Decision to return to, contact_decision or review_decision.', 'contact_decision');
        $this->addConfirmationOptions();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $hosts = array_unique(array_map(ExactHost::normalize(...), $input->getOption('host')));
        } catch (\InvalidArgumentException $error) {
            $output->writeln('<error>'.OutputFormatter::escape($error->getMessage()).'</error>');
            return self::INVALID;
        }
        $to = $input->getOption('to');
        if (!$hosts || !in_array($to, ['contact_decision','review_decision'], true)) {
            $output->writeln('<error>Specify at least one --host and a valid --to decision.</error>');
            return self::INVALID;
        }
        if (!$this->stages->available()) {
            $output->writeln('<error>Disclosure stages are not available in this database.</error>');
            return self::FAILURE;
        }

        $plan = $seen = [];
        foreach ($this->stages->gmailDeletionPreview($hosts) as $candidate) {
            $seen[] = $candidate['host'];
            $status = match (true) {
                $candidate['issue'] !== null => $candidate['issue'],
                $candidate['unsettled'] => 'gmail_status_unresolved',
                $candidate['draftId'] === null => 'not_verified',
                $candidate['pendingTarget'] !== null && $candidate['pendingTarget'] !== $to => 'delete_pending ('.$candidate['pendingTarget'].')',
                default => null,
            };
            if ($status === null) $plan[] = $candidate;
            $pause = $candidate['pauseReason'] === null ? '' : ' ('.$candidate['pauseReason'].')';
            $output->writeln(OutputFormatter::escape($candidate['host'].'  '.($status ?? $candidate['draftId'].'  →  '.$to.$pause)));
        }
        foreach (array_diff($hosts, $seen) as $host) {
            $output->writeln(OutputFormatter::escape($host).'  no_current_run');
        }
        if (!$plan) {
            $output->writeln('No eligible Gmail drafts to delete.');
            return self::SUCCESS;
        }
        $exit = $this->confirmBulk($input, $output, sprintf('Delete %d Gmail drafts?', count($plan)));
        if ($exit !== null) return $exit;

        $deleted = 0;
        $rateLimited = false;
        foreach ($plan as $candidate) {
            $host = OutputFormatter::escape($candidate['host']);
            if ($rateLimited) {
                $output->writeln($host.'  skipped_rate_limited');
                continue;
            }
            try {
                $receipt = $this->stages->deleteGmailDraft($candidate['id'], $candidate['revision'], $to, $candidate['runId'], origin: 'manual');
                ++$deleted;
                $output->writeln(sprintf('%s  deleted_internal  %s', $host, OutputFormatter::escape($receipt['draftId'])));
            } catch (GmailRateLimited $error) {
                $output->writeln(sprintf('<comment>%s  %s. Retry in %d s.</comment>', $host, GmailRateLimited::CODE, $error->retryAfter));
                $rateLimited = true;
            } catch (\DomainException $error) {
                $output->writeln(sprintf('<error>%s  %s</error>', $host, OutputFormatter::escape($error->getMessage())));
            } catch (DatabaseException) {
                $output->writeln(sprintf('<error>%s  delete_unavailable (check gmail-reconcile --deletion --run-id=%s)</error>',
                    $host, OutputFormatter::escape($candidate['runId'])));
            }
        }
        $output->writeln(sprintf('%d Gmail drafts deleted.', $deleted));
        return $deleted === count($plan) ? self::SUCCESS : self::FAILURE;
    }
}
