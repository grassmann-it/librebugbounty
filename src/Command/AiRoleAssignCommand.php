<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\{AiConnectionStore, AiModelPromptStore, AiRoleAssignment};
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\{InputInterface, InputOption};
use Symfony\Component\Console\Output\{ConsoleOutputInterface, OutputInterface};

#[AsCommand(name: 'app:ai:role:assign', description: 'Assign an imported model to disclosure roles.')]
final class AiRoleAssignCommand extends AiSettingsWriteCommand
{
    public function __construct(private readonly AiRoleAssignment $assignment, private readonly AiModelPromptStore $prompts)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('provider', null, InputOption::VALUE_REQUIRED, 'Configured provider ID')
            ->addOption('model', null, InputOption::VALUE_REQUIRED, 'Exact imported model ID')
            ->addOption('role', null, InputOption::VALUE_REQUIRED, 'writer, reviewer, or both')
            ->addOption('billing', null, InputOption::VALUE_REQUIRED, 'metered or subscription for providers with selectable billing')
            ->addOption('input-rate', null, InputOption::VALUE_REQUIRED, 'Input price in USD per million tokens')
            ->addOption('output-rate', null, InputOption::VALUE_REQUIRED, 'Output price in USD per million tokens')
            ->addOption('cached-rate', null, InputOption::VALUE_REQUIRED, 'Cached input price in USD per million tokens')
            ->addOption('price-source', null, InputOption::VALUE_REQUIRED, 'Price source URL or label')
            ->addOption('round-budget', null, InputOption::VALUE_REQUIRED, 'Lifetime budget in USD for all HTTP report rounds')
            ->addOption('prompt-file', null, InputOption::VALUE_REQUIRED, 'Local file with additional prompt text')
            ->addOption('default', null, InputOption::VALUE_NONE, 'Also set the global default for the selected roles')
            ->addOption('confirm-subscription', null, InputOption::VALUE_NONE, 'Confirm subscription coverage for the model')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Validate the assignment without saving');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $error = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
        try {
            $provider = $input->getOption('provider') ?? '';
            $role = $input->getOption('role');
            $roles = match ($role) {
                'writer', 'reviewer' => [$role],
                'both' => ['writer', 'reviewer'],
                default => throw new \DomainException('roles'),
            };
            $preset = AiConnectionStore::PRESETS[$provider] ?? null;
            if (!$preset || $preset['kind'] === 'contact') throw new \DomainException('provider');
            $row = $this->prompts->connections()[$provider] ?? throw new \DomainException('provider');
            $model = $input->getOption('model') ?? '';
            $price = $this->priceFields($input, $row, $model, $preset['kind'] === 'api');
            $prompt = null;
            if (($path = $input->getOption('prompt-file')) !== null) {
                if (str_contains($path, '://') || !is_file($path) || ($prompt = @file_get_contents($path)) === false) {
                    throw new \DomainException('prompt_file');
                }
            }
            $default = $input->getOption('default');
            $dryRun = $input->getOption('dry-run');
            $this->assignment->assign($provider, $model, $roles, $row, $row['generation'], AiModelPromptStore::wizardRevision($row),
                $default, $input->getOption('confirm-subscription'), $input->getOption('billing'), $price, $prompt,
                budgetUsd:$input->getOption('round-budget'), dryRun:$dryRun);
            $output->writeln(sprintf('%s for %s%s.', $dryRun ? 'Dry run validated the assignment' : 'Model assigned',
                implode(' and ', $roles), $default ? ' with global default selection' : ''));
        } catch (\DomainException $exception) {
            $error->writeln(match ($exception->getMessage()) {
                'provider' => 'Specify a connected model provider.',
                'budget_not_editable' => '--round-budget cannot be applied: the round budget is managed by the server.',
                'roles' => 'Specify --role=writer, --role=reviewer, or --role=both.',
                'changed' => 'Specify an exact imported model ID and retry if the connection changed.',
                'billing' => 'Specify a supported billing mode for this provider.',
                'global_default' => '--default requires an API provider.',
                'subscription_confirmation' => 'Subscription assignments require --confirm-subscription.',
                'amount', 'rates' => 'Specify positive input and output rates, a price source, and a valid optional cached rate.',
                'budget' => 'The lifetime report-round budget is too low for this default.',
                'budget_amount' => 'Specify --round-budget from 0 to 100,000 USD with up to six decimal places.',
                'prompt_file' => 'Specify a readable local prompt file.',
                'prompt' => 'The role prompt must have up to 2,000 valid UTF-8 characters without control characters.',
                'secret' => 'Remove the stored credential from the assignment fields.',
                default => 'Check the model assignment settings.',
            });
            return self::FAILURE;
        } catch (\Throwable) {
            $error->writeln('Could not access the model assignment settings.');
            return self::FAILURE;
        }
        return self::SUCCESS;
    }

    private function priceFields(InputInterface $input, array $row, string $model, bool $api): array
    {
        $saved = $api ? ($row['rates'][$model] ?? $row['catalogRates'][$model] ?? []) : [];
        $price = [];
        foreach (['input', 'output', 'cached'] as $rate) {
            $price[$rate.'Rate'] = $input->getOption($rate.'-rate')
                ?? (isset($saved[$rate]) ? number_format($saved[$rate] / 1000, 3, '.', '') : '');
        }
        $price['priceSource'] = $input->getOption('price-source') ?? $saved['source'] ?? '';
        return $price;
    }
}
