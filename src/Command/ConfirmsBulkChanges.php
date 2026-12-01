<?php

declare(strict_types=1);

namespace App\Command;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\{InputInterface, InputOption};
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ConfirmationQuestion;

/** Bulk changes need --dry-run, an interactive yes (default no) or an explicit --yes. */
trait ConfirmsBulkChanges
{
    private function addConfirmationOptions(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only show what would change.')
            ->addOption('yes', 'y', InputOption::VALUE_NONE, 'Apply without the interactive question.');
    }

    /** @return int|null null to apply the change, otherwise the exit code */
    private function confirmBulk(InputInterface $input, OutputInterface $output, string $question): ?int
    {
        if ($input->getOption('dry-run')) {
            $output->writeln('Dry run: nothing was changed.');
            return Command::SUCCESS;
        }
        if ($input->getOption('yes')) return null;
        if (!$input->isInteractive()) {
            $output->writeln('<error>Confirm interactively, pass --yes or preview with --dry-run.</error>');
            return Command::INVALID;
        }
        $answer = $this->getHelper('question')->ask($input, $output,
            new ConfirmationQuestion($question.' [y/N] ', false, '/^(?:y(?:es)?|j(?:a)?)$/iD'));
        if (!$answer) {
            $output->writeln('Cancelled: nothing was changed.');
            return Command::SUCCESS;
        }
        return null;
    }
}
