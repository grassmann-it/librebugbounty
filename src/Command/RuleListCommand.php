<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\ContactWorkflowRules;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\{InputInterface, InputOption};
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:rules:list', description: 'List contact workflow rules and whether they are active or paused.')]
final class RuleListCommand extends Command
{
    public function __construct(private readonly ContactWorkflowRules $rules)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('format', null, InputOption::VALUE_REQUIRED, 'table or json.', 'table');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $format = $input->getOption('format');
        if (!in_array($format, ['table', 'json'], true)) {
            $output->writeln('<error>--format must be table or json.</error>');
            return self::INVALID;
        }
        if (!$this->rules->available()) {
            $output->writeln('<error>Workflow rules are not available in this database.</error>');
            return self::FAILURE;
        }
        $rules = array_map(static fn (array $rule): array => [
            'id'=>$rule['id'], 'name'=>StageSelectionOptions::label($rule['name']), 'enabled'=>(bool)$rule['enabled'], 'priority'=>(int)$rule['priority'],
            'trigger'=>$rule['trigger'], 'action'=>$rule['action'], 'targetStage'=>isset($rule['target_stage']) ? (int)$rule['target_stage'] : null,
            'tld'=>$rule['tld'], 'component'=>$rule['component'],
        ], $this->rules->rules());
        if ($format === 'json') {
            $output->writeln(json_encode(['total'=>count($rules), 'active'=>count(array_filter(array_column($rules, 'enabled'))), 'rules'=>$rules],
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
            return self::SUCCESS;
        }
        if (!$rules) {
            $output->writeln('No workflow rules.');
            return self::SUCCESS;
        }
        $table = (new Table($output))->setHeaders(['ID', 'Name', 'Status', 'Prio', 'Trigger', 'Target', 'TLD', 'Component']);
        foreach ($rules as $rule) {
            $table->addRow([$rule['id'], OutputFormatter::escape($rule['name']), $rule['enabled'] ? 'active' : 'paused', $rule['priority'],
                $rule['trigger'], $rule['targetStage'] ?? $rule['action'], $rule['tld'], $rule['component']]);
        }
        $table->render();
        $output->writeln(sprintf('%d rules, %d active.', count($rules), count(array_filter(array_column($rules, 'enabled')))));
        return self::SUCCESS;
    }
}
