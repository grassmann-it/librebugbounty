<?php

declare(strict_types=1);

namespace App\Command;

use App\Pipeline\Operator\ExactHost;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\{InputInterface, InputOption};

#[AsCommand(name: 'app:stages:retarget', description: 'Change the target stage of current runs without moving their workflow state.')]
final class StageRetargetCommand extends StageAdminCommand
{
    protected function configure(): void
    {
        parent::configure();
        $this->addOption('target', null, InputOption::VALUE_REQUIRED, 'New target stage (1 to 5).')
            ->addOption('stage', null, InputOption::VALUE_REQUIRED, 'Current stage (1 to 5).')
            ->addOption('state', null, InputOption::VALUE_REQUIRED, 'Current state.')
            ->addOption('reason', null, InputOption::VALUE_REQUIRED, 'Current reason code, or "none".')
            ->addOption('host', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Exact lead host. Repeat to select several hosts.')
            ->addOption('max', null, InputOption::VALUE_REQUIRED, 'Maximum number of changes, ordered by stage and host.')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Preview the changes (also the default).');
    }

    protected function runAdmin(InputInterface $input, bool $apply): array
    {
        if ($apply && $input->getOption('dry-run')) throw new \InvalidArgumentException('Choose one mode.');
        $target = self::stage($input->getOption('target'));
        $filters = [];
        $stage = $input->getOption('stage');
        if ($stage !== null) $filters['stage'] = self::stage($stage);
        $state = $input->getOption('state');
        if ($state !== null) {
            if (!in_array($state, StageSelectionOptions::STATES, true)) throw new \InvalidArgumentException('Invalid state.');
            $filters['state'] = $state;
        }
        $reason = $input->getOption('reason');
        if ($reason !== null) {
            if (!preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $reason)) throw new \InvalidArgumentException('Invalid reason.');
            $filters['reason'] = $reason;
        }
        $filters['hosts'] = array_map(ExactHost::normalize(...), $input->getOption('host'));

        $max = $input->getOption('max');
        if ($max !== null) {
            $max = filter_var($max, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
            if ($max === false) throw new \InvalidArgumentException('Invalid maximum.');
        }
        return $this->admin->retarget($target, $filters, $max, $apply);
    }

    private static function stage(mixed $value): int
    {
        if (!in_array((string)$value, ['1','2','3','4','5'], true)) throw new \InvalidArgumentException('Invalid stage.');
        return (int)$value;
    }
}
