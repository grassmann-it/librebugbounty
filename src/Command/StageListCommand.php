<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\{ContactWorkflowRules, DisclosureStageQueue};
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\{InputInterface, InputOption};
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:stages:list', description: 'List current disclosure stage runs with filters and counts.')]
final class StageListCommand extends Command
{
    public function __construct(private readonly DisclosureStageQueue $stages, private readonly ContactWorkflowRules $rules)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        StageSelectionOptions::configure($this);
        $this->addOption('format', null, InputOption::VALUE_REQUIRED, 'table or json.', 'table')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Table rows to show; 0 shows all. JSON always lists all.', '50');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $format = $input->getOption('format');
        $limit = $input->getOption('limit');
        if (!in_array($format, ['table', 'json'], true) || !ctype_digit((string)$limit)) {
            $output->writeln('<error>--format must be table or json and --limit a number.</error>');
            return self::INVALID;
        }
        try {
            $filters = StageSelectionOptions::filters($input, $this->rules);
        } catch (\InvalidArgumentException $error) {
            $output->writeln('<error>'.OutputFormatter::escape($error->getMessage()).'</error>');
            return self::INVALID;
        }
        if (!$this->stages->available()) {
            $output->writeln('<error>Disclosure stages are not available in this database.</error>');
            return self::FAILURE;
        }
        $runs = $this->stages->select($filters);
        $names = array_map(StageSelectionOptions::label(...), array_column($this->rules->rules(), 'name', 'id'));
        if ($format === 'json') {
            $output->writeln(json_encode(['total'=>count($runs), 'cases'=>self::cases($runs), 'runs'=>array_map(
                static fn (array $run): array => self::summary($run, $names), $runs,
            )], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
            return self::SUCCESS;
        }
        self::table($output, $runs, $names, (int)$limit);
        $output->writeln(sprintf('%d runs (%d cases including group members).', count($runs), self::cases($runs)));
        return self::SUCCESS;
    }

    public static function summary(array $run, array $names): array
    {
        $rule = $run['details']['rule'] ?? null;
        return [
            'id'=>$run['id'], 'finding'=>$run['finding_id'], 'host'=>$run['hostname'],
            'members'=>count($run['details']['members'] ?? []), 'stage'=>$run['stage'], 'target'=>$run['target'],
            'state'=>$run['state'], 'reason'=>$run['reason'], 'rule'=>$rule === null ? null : ($names[$rule] ?? $rule),
            'pilot'=>$run['pilot'], 'queuedAt'=>$run['history'][0]['at'] ?? null, 'updatedAt'=>(int)$run['updated_at'],
        ];
    }

    public static function cases(array $runs): int
    {
        return array_sum(array_map(static fn (array $run): int => 1 + count($run['details']['members'] ?? []), $runs));
    }

    public static function table(OutputInterface $output, array $runs, array $names, int $limit): void
    {
        if (!$runs) {
            $output->writeln('No matching runs.');
            return;
        }
        $table = (new Table($output))->setHeaders(['Run', 'Host', '+', 'Stage', 'State', 'Reason', 'Rule', 'Pilot', 'Queued']);
        foreach (array_slice($runs, 0, $limit ?: null) as $run) {
            $row = self::summary($run, $names);
            $table->addRow([
                substr($row['id'], 0, 13), OutputFormatter::escape($row['host']), $row['members'] ?: '',
                $row['stage'].'→'.$row['target'], $row['state'], $row['reason'] ?? '',
                OutputFormatter::escape(mb_strimwidth((string)$row['rule'], 0, 32, '…')), $row['pilot'] ? 'yes' : '',
                $row['queuedAt'] ? date('Y-m-d H:i', $row['queuedAt']) : '',
            ]);
        }
        $table->render();
        if ($limit && count($runs) > $limit) $output->writeln(sprintf('… %d more (use --limit=0 to show all).', count($runs) - $limit));
    }
}
