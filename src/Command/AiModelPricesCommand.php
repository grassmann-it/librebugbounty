<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\{AiConnectionStore, AiModelImport, ReportRoundCatalog};
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\{InputArgument, InputInterface, InputOption};
use Symfony\Component\Console\Output\{ConsoleOutputInterface, OutputInterface};

#[AsCommand(name: 'app:ai:model-prices', description: 'Read or update saved USD token prices for imported API models.')]
final class AiModelPricesCommand extends Command
{
    public function __construct(private readonly AiConnectionStore $store) { parent::__construct(); }

    protected function configure(): void
    {
        $this->addArgument('provider', InputArgument::REQUIRED, 'Configured API provider ID')
            ->addArgument('models', InputArgument::IS_ARRAY, 'Exact imported model IDs to read')
            ->addOption('set', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
                'MODEL,INPUT,CACHED,OUTPUT in USD per million tokens. Repeat to save several prices together.')
            ->addOption('source', null, InputOption::VALUE_REQUIRED, 'Price source for all updates')
            ->addOption('checked', null, InputOption::VALUE_REQUIRED, 'Date the price was verified (YYYY-MM-DD, default today UTC)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $provider = $input->getArgument('provider');
        $models = $input->getArgument('models');
        $updates = $input->getOption('set');
        $source = $input->getOption('source');
        $checked = $input->getOption('checked');
        $error = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
        try {
            if ($updates) {
                if ($models || $source === null) throw new \DomainException('usage');
                $prices = $this->parsePrices($updates, trim($source), $checked ?? gmdate('Y-m-d'));
                $models = array_map('strval', array_keys($prices));
                $this->store->saveModelPrices($provider, $prices);
            } elseif (!$models || $source !== null || $checked !== null) {
                throw new \DomainException('usage');
            }
            $rows = $this->store->modelPrices($provider, array_values(array_unique($models)));
            foreach ($rows as &$row) {
                if ($row['price'] === null) continue;
                foreach (['input','cached','output'] as $field) {
                    $row['price'][$field] = number_format($row['price'][$field] / 1000, 3, '.', '');
                }
            }
            $output->writeln(ReportRoundCatalog::json($rows), OutputInterface::OUTPUT_RAW);
        } catch (\DomainException $exception) {
            $error->writeln(match ($exception->getMessage()) {
                'usage' => 'Supply model IDs to read, or --set and --source to update prices.',
                'provider' => 'A configured API provider is required.',
                'models' => 'Each model must be imported for this provider and appear once per update.',
                'legacy_roles' => 'Adding a price for this legacy connection would assign model roles.',
                'changed' => 'AI settings changed concurrently. Read the current prices and retry.',
                'secret' => 'A model ID or price source contains a stored credential.',
                default => 'Supply valid prices, a price source and a verification date. Input and output must be positive.',
            });
            return Command::INVALID;
        } catch (\Throwable) {
            $error->writeln('Could not access saved model prices.');
            return Command::FAILURE;
        }
        return Command::SUCCESS;
    }

    /** @param list<string> $updates */
    private function parsePrices(array $updates, string $source, string $checked): array
    {
        $prices = [];
        foreach ($updates as $update) {
            $fields = explode(',', $update);
            if (count($fields) !== 4) throw new \DomainException('amount');
            [$model, $input, $cached, $output] = $fields;
            if (!AiModelImport::validId($model) || isset($prices[$model])) throw new \DomainException('models');
            $prices[$model] = [
                'source'=>$source, 'checked'=>$checked, 'currency'=>'USD',
                'input'=>ReportRoundCatalog::parseRate($input),
                'cached'=>ReportRoundCatalog::parseRate($cached),
                'output'=>ReportRoundCatalog::parseRate($output),
            ];
        }
        return $prices;
    }
}
