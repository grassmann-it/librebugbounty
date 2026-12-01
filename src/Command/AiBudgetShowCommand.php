<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\DisclosureBudget;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\{ConsoleOutputInterface, OutputInterface};

#[AsCommand(name: 'app:ai:budget:show', description: 'Show the disclosure and provider budget limits in USD.')]
final class AiBudgetShowCommand extends Command
{
    public function __construct(private readonly DisclosureBudget $budgets) { parent::__construct(); }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $lines = [];
            foreach (DisclosureBudget::DEFAULTS as $key => $_) {
                $lines[] = sprintf('%s %.6F USD', $key, $this->budgets->limit($key) / 1000000);
            }
            $output->writeln($lines);
        } catch (\Throwable) {
            $error = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
            $error->writeln('Could not read the disclosure budgets.');
            return self::FAILURE;
        }
        return self::SUCCESS;
    }
}
