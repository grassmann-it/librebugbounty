<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\ContactWorkflowRules;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\{InputArgument, InputInterface, InputOption};
use Symfony\Component\Console\Output\OutputInterface;

/** Pauses or resumes workflow rules by name/ID or all at once, with the web form's revision check. */
abstract class RuleToggleCommand extends Command
{
    use ConfirmsBulkChanges;

    public function __construct(private readonly ContactWorkflowRules $rules)
    {
        parent::__construct();
    }

    /** true resumes (enables), false pauses */
    abstract protected function enable(): bool;

    protected function configure(): void
    {
        $this->addArgument('rule', InputArgument::OPTIONAL | InputArgument::IS_ARRAY, 'Rule names or IDs (see app:rules:list).')
            ->addOption('all', null, InputOption::VALUE_NONE, 'Select every rule.');
        $this->addConfirmationOptions();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $verb = $this->enable() ? 'resume' : 'pause';
        $names = $input->getArgument('rule');
        if ((bool)$names === (bool)$input->getOption('all')) {
            $output->writeln('<error>Name one or more rules or pass --all.</error>');
            return self::INVALID;
        }
        if (!$this->rules->available()) {
            $output->writeln('<error>Workflow rules are not available in this database.</error>');
            return self::FAILURE;
        }
        $all = array_column($this->rules->rules(), null, 'id');
        $selected = $all;
        if ($names) {
            $selected = [];
            try {
                foreach ($names as $name) {
                    $id = StageSelectionOptions::rule($name, $this->rules);
                    $selected[$id] = $all[$id] ?? throw new \InvalidArgumentException(sprintf('No workflow rule has the ID %s.', $name));
                }
            } catch (\InvalidArgumentException $error) {
                $output->writeln('<error>'.OutputFormatter::escape($error->getMessage()).'</error>');
                return self::INVALID;
            }
        }
        $plan = array_filter($selected, fn (array $rule): bool => (bool)$rule['enabled'] !== $this->enable());
        foreach ($plan as $rule) $output->writeln(sprintf('  %s %s', $verb, OutputFormatter::escape(StageSelectionOptions::label($rule['name']))));
        $output->writeln(sprintf('%d rules to %s; %d already %s.', count($plan), $verb, count($selected) - count($plan),
            $this->enable() ? 'active' : 'paused'));
        if (!$plan) return self::SUCCESS;
        $exit = $this->confirmBulk($input, $output, sprintf('%s %d rules?', ucfirst($verb), count($plan)));
        if ($exit !== null) return $exit;

        $failed = 0;
        foreach ($plan as $rule) {
            try {
                $this->enable() ? $this->rules->enable($rule['id'], $rule['revision']) : $this->rules->disable($rule['id'], $rule['revision']);
            } catch (\DomainException $error) {
                ++$failed;
                $output->writeln(sprintf('<comment>%s not changed: %s</comment>', OutputFormatter::escape(StageSelectionOptions::label($rule['name'])), match ($error->getMessage()) {
                    'stale_rule' => 'the rule changed meanwhile; list the rules again',
                    'stale_catalog', 'invalid_writer' => 'the writer route changed; review and save the rule in the web UI',
                    default => $error->getMessage(),
                }));
            }
        }
        $output->writeln(sprintf('%d rules %s.', count($plan) - $failed, $this->enable() ? 'resumed' : 'paused'));
        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
