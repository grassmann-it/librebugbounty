<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\{AiConnectionStore, ModelRouteOverview, UiTranslator};
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\{ConsoleOutputInterface, OutputInterface};

#[AsCommand(name: 'app:ai:routes:show', description: 'Show disclosure model defaults and their status as JSON.')]
final class AiRoutesShowCommand extends Command
{
    public function __construct(private readonly ModelRouteOverview $overview, private readonly AiConnectionStore $accounts,
        private readonly UiTranslator $i18n) { parent::__construct(); }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $matrix = $this->overview->matrix($this->overview->configuration());
            $routes = [];
            foreach (['writer', 'writer_sql', 'reviewer', 'contact_choice'] as $role) {
                $row = $matrix[$role];
                $routes[$role] = [
                    'label'=>$this->i18n->trans($row['label']),
                    'default'=>self::model($row['model']),
                    'manual_default'=>self::model($row['manual']),
                    'status'=>$row['status'],
                    'reasons'=>array_map($this->i18n->trans(...), $row['reasons']),
                    'quota'=>array_filter($row['quota'], 'is_scalar') ?: null,
                ];
            }
            array_walk_recursive($routes, function (mixed &$value): void {
                if (is_string($value) && $this->accounts->containsKey($value)) $value = '[redacted]';
            });
            $output->writeln(json_encode($routes, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE
                | JSON_UNESCAPED_SLASHES), OutputInterface::OUTPUT_RAW);
        } catch (\Throwable) {
            $error = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
            $error->writeln('Could not read the model routes.');
            return self::FAILURE;
        }
        return self::SUCCESS;
    }

    private static function model(?array $model): ?array
    {
        return $model === null ? null : [
            'provider'=>$model['provider'] ?? $model['providerName'],
            'model'=>$model['model'],
            'billing'=>$model['billing'],
        ];
    }
}
