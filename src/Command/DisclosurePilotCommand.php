<?php

declare(strict_types=1);

namespace App\Command;

use App\Dto\FindingReadFilter;
use App\Service\{DisclosureBudget, DisclosurePilot, UiTranslator};
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\{InputInterface, InputOption};
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ConfirmationQuestion;

#[AsCommand(name: 'app:disclosure:pilot')]
final class DisclosurePilotCommand extends Command
{
    public function __construct(private readonly DisclosurePilot $pilot, private readonly UiTranslator $i18n)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $t = $this->i18n->trans(...);
        $this->setDescription($t('stages.pilot_select'));
        foreach (DisclosurePilot::DEFAULT_QUOTAS as $region => $quota) {
            $this->addOption($region, null, InputOption::VALUE_REQUIRED,
                $t('stages.pilot_quota', ['group'=>$t('workflow.tld_'.$region)]), (string)$quota);
        }
        $this->addOption('count', null, InputOption::VALUE_REQUIRED, $t('stages.pilot_count'))
            ->addOption('sql-min', null, InputOption::VALUE_REQUIRED, $t('stages.pilot_sql_min'), (string)DisclosurePilot::DEFAULT_SQL_MIN)
            ->addOption('sql-machine', null, InputOption::VALUE_REQUIRED, $t('stages.pilot_sql_machine'), '0')
            ->addOption('seed', null, InputOption::VALUE_REQUIRED, $t('stages.pilot_seed'), DisclosurePilot::DEFAULT_SEED)
            ->addOption('since', null, InputOption::VALUE_REQUIRED, $t('stages.pilot_since'))
            ->addOption('max-age-days', null, InputOption::VALUE_REQUIRED, $t('stages.pilot_max_age', ['days'=>DisclosurePilot::DEFAULT_MAX_AGE_DAYS]))
            ->addOption('budget', null, InputOption::VALUE_REQUIRED, $t('stages.budget'))
            ->addOption('other', null, InputOption::VALUE_REQUIRED, 'Include other TLDs with this quota.')
            ->addOption('tld', null, InputOption::VALUE_REQUIRED, 'Select only this last DNS label, for example es.')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only preview the selected groups.')
            ->addOption('yes', null, InputOption::VALUE_NONE, 'Queue the selected groups.')
            ->addOption('with-contact', null, InputOption::VALUE_NONE, 'Only cases whose research or route already has an email contact.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $t = $this->i18n->trans(...);
        $quotas = [];
        foreach (array_keys(DisclosurePilot::DEFAULT_QUOTAS) as $region) {
            $quotas[$region] = (string)$input->getOption($region);
        }
        $other = $input->getOption('other');
        $tld = $input->getOption('tld');
        if ($tld !== null) {
            $tld = strtolower(preg_replace('/^\./', '', (string)$tld));
            if (!preg_match('/^(?=.{2,63}$)[a-z](?:[a-z0-9-]*[a-z0-9])$/D', $tld)) {
                $output->writeln('Invalid --tld.');
                return self::INVALID;
            }
        }
        if ($other !== null) $quotas['other'] = (string)$other;
        $sqlMin = (string)$input->getOption('sql-min');
        $sqlMachine = (string)$input->getOption('sql-machine');
        foreach ([...array_values($quotas), $sqlMin, $sqlMachine] as $value) {
            if (!ctype_digit($value) || (int)$value > 1000) {
                $output->writeln($t('stages.pilot_quota_invalid'));
                return self::INVALID;
            }
        }
        $quotas = array_map('intval', $quotas);
        $sqlMin = (int)$sqlMin;
        $sqlMachine = (int)$sqlMachine;
        $count = (string)($input->getOption('count') ?? array_sum($quotas));
        if (!ctype_digit($count) || (int)$count < 1 || (int)$count > 1000) {
            $output->writeln($t('stages.pilot_count_invalid'));
            return self::INVALID;
        }
        $count = (int)$count;
        $seed = (string)$input->getOption('seed');
        if ($seed === '') {
            $output->writeln($t('stages.pilot_seed_invalid'));
            return self::INVALID;
        }
        $since = $input->getOption('since');
        $days = $input->getOption('max-age-days');
        try {
            if ($days !== null && ($since !== null || !ctype_digit((string)$days))) {
                throw new \InvalidArgumentException();
            }
            $since = $since === null
                ? DisclosurePilot::since((int)($days ?? DisclosurePilot::DEFAULT_MAX_AGE_DAYS))
                : FindingReadFilter::date($since);
        } catch (\InvalidArgumentException) {
            $output->writeln($t('stages.pilot_age_invalid'));
            return self::INVALID;
        }

        try {
            $amount = $input->getOption('budget');
            $limit = $amount === null ? null : DisclosureBudget::parse($amount);
            $withContact = (bool)$input->getOption('with-contact');
            $preview = $this->pilot->preview($count, $quotas, $sqlMin, $seed, $since, $sqlMachine, $withContact, $tld);
        } catch (\DomainException $error) {
            $output->writeln($t('stages.'.$error->getMessage()));
            return self::INVALID;
        }
        if ($preview['groups'] === []) {
            $this->showSummary($output, $preview, $quotas, $sqlMin, $sqlMachine);
            $output->writeln($t('stages.pilot_empty'));
            return self::SUCCESS;
        }
        $limit ??= $preview['limit'];
        $costs = array_column($preview['groups'], 'estimate');
        $format = static fn (int $amount): string => number_format($amount / 1000000, 4, '.', '').' USD';
        $table = new Table($output);
        $table->setHeaders([$t('stages.pilot_hosts'), $t('workflow.tld'), $t('workflow.language'), $t('workflow.type'),
            $t('stages.pilot_count_cases'), $t('stages.pilot_route'), $t('stages.pilot_estimate')]);
        foreach ($preview['groups'] as $group) {
            $table->addRow([OutputFormatter::escape(implode(', ', $group['hosts'])),
                $t('workflow.tld_'.$group['region']).' / '.implode(', ', $group['tlds']),
                $t('stages.pilot_language_'.$group['language']), $t('stages.pilot_type_'.$group['type']), count($group['cases']),
                $t($group['task'] === 'writer' ? 'Writer XSS' : 'Writer SQL'),
                $format($group['estimate'])]);
        }
        $table->render();
        $this->showSummary($output, $preview, $quotas, $sqlMin, $sqlMachine);
        $output->writeln($t('stages.pilot_quote', ['estimate'=>$format(array_sum($costs)), 'budget'=>$format($limit)]));
        if (in_array(true, array_column($preview['groups'], 'referenceEstimate'), true)) {
            $output->writeln($t('stages.pilot_reference_estimate'));
        }
        if ($input->getOption('dry-run') || (!$input->getOption('yes') && ($other !== null || $tld !== null))) {
            return self::SUCCESS;
        }
        if (!$input->getOption('yes') && !$this->getHelper('question')->ask($input, $output, new ConfirmationQuestion($t('stages.pilot_confirm').' [y/N] ', false, '/^(?:y(?:es)?|j(?:a)?)$/iD'))) {
            return self::SUCCESS;
        }
        try {
            $queued = $this->pilot->enqueue($count, $preview, $limit, $quotas, $sqlMin, $seed, $since, $sqlMachine, $withContact, $tld);
        } catch (\DomainException $error) {
            $output->writeln($t('stages.'.$error->getMessage()));
            return self::FAILURE;
        }
        $output->writeln($t('stages.pilot_queued', ['count'=>$queued]));
        return self::SUCCESS;
    }

    private function showSummary(OutputInterface $output, array $preview, array $quotas, int $sqlMin, int $sqlMachine): void
    {
        $t = $this->i18n->trans(...);
        $selected = [];
        $older = [];
        $machine = 0;
        foreach ($preview['groups'] as $group) {
            if ($group['type'] === 'sql_machine') {
                ++$machine;
                continue;
            }
            $region = $group['region'];
            $task = $group['task'];
            $selected[$region][$task] = ($selected[$region][$task] ?? 0) + 1;
            if ($group['older']) $older[$region] = ($older[$region] ?? 0) + 1;
        }
        $routes = array_count_values(array_column($preview['groups'], 'task'));
        $table = new Table($output);
        $table->setHeaders([$t('workflow.tld'), $t('stages.pilot_target'), $t('stages.pilot_selected'), $t('Writer XSS'), $t('Writer SQL'),
            $t('stages.pilot_available'), $t('stages.pilot_type_xss'), $t('stages.pilot_type_sql'), $t('stages.pilot_type_mixed')]);
        $gaps = [];
        foreach ($preview['available'] as $region => $types) {
            $label = $t('workflow.tld_'.$region);
            $available = array_sum($types);
            $xss = $selected[$region]['writer'] ?? 0;
            $sql = $selected[$region]['writer_sql'] ?? 0;
            $count = $xss + $sql;
            $quota = $quotas[$region] ?? 0;
            $table->addRow([$label, $quota, $count, $xss, $sql, $available, $types['xss'], $types['sql'], $types['mixed']]);
            if ($available < $quota) {
                $gaps[] = $t('stages.pilot_gap', ['group'=>$label, 'available'=>$available, 'target'=>$quota]);
            } elseif ($count < $quota) {
                $gaps[] = $t('stages.pilot_selection_gap', ['group'=>$label, 'selected'=>$count, 'target'=>$quota]);
            }
            if (isset($older[$region])) {
                $gaps[] = $t('stages.pilot_age_gap', ['group'=>$label, 'count'=>$older[$region], 'since'=>$preview['since']]);
            }
        }
        $output->writeln($t('stages.pilot_availability'));
        $table->render();
        $output->writeln($gaps);
        $output->writeln($t('stages.pilot_excluded', ['count'=>$preview['excluded'], 'reason'=>$t('stages.operator_contacted')]));
        $sql = $routes['writer_sql'] ?? 0;
        $output->writeln($t('stages.pilot_routes_total', [
            'xssRoute'=>$t('Writer XSS'), 'xss'=>$routes['writer'] ?? 0, 'sqlRoute'=>$t('Writer SQL'), 'sql'=>$sql,
        ]));
        if ($sql - $machine < $sqlMin) {
            $output->writeln($t('stages.pilot_sql_gap', ['selected'=>$sql - $machine, 'target'=>$sqlMin]));
        }
        if ($sqlMachine > 0) {
            $output->writeln($t('stages.pilot_sql_machine_total', ['selected'=>$machine, 'target'=>$sqlMachine]));
        }
    }
}
