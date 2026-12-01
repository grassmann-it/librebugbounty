<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\{DisclosureBudget, ModelRouteSettings};
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\{InputInterface, InputOption};
use Symfony\Component\Console\Output\{ConsoleOutputInterface, OutputInterface};

#[AsCommand(name: 'app:ai:budget:set', description: 'Set one disclosure or provider budget limit in USD.')]
final class AiBudgetSetCommand extends AiSettingsWriteCommand
{
    public function __construct(private readonly ModelRouteSettings $settings) { parent::__construct(); }

    protected function configure(): void
    {
        $this->addOption('key', null, InputOption::VALUE_REQUIRED, implode(', ', array_keys(DisclosureBudget::DEFAULTS)))
            ->addOption('usd', null, InputOption::VALUE_REQUIRED, 'Amount in USD (0 to 1,000, up to six decimal places)')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Validate and show the change without saving');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $error = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
        try {
            $key = $input->getOption('key') ?? '';
            $dryRun = $input->getOption('dry-run');
            $change = $this->settings->updateDisclosureBudgets([$key => $input->getOption('usd') ?? ''], $dryRun)[$key];
            $output->writeln(sprintf('%s %.6F USD → %.6F USD%s', $key, $change['old'] / 1000000,
                $change['new'] / 1000000, $dryRun ? ' (dry run)' : ''));
        } catch (\DomainException $exception) {
            $error->writeln($exception->getMessage() === 'budget_key'
                ? 'Specify a budget key listed in --help.'
                : 'Specify an amount from 0 to 1,000 USD with up to six decimal places.');
            return self::FAILURE;
        } catch (\Throwable) {
            $error->writeln('Could not access the disclosure budget setting.');
            return self::FAILURE;
        }
        return self::SUCCESS;
    }
}
