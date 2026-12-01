<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\{ContactWorkflowRules, UiTranslator};
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\{InputInterface, InputOption};
use Symfony\Component\Uid\Uuid;

/** Shared filters of the stage commands; DisclosureStageQueue::select() runs the query. */
final class StageSelectionOptions
{
    public const STATES = ['running', 'waiting', 'blocked', 'done'];

    public static function configure(Command $command): void
    {
        $command->addOption('stage', null, InputOption::VALUE_REQUIRED, 'Current stage: 1 research, 2 decision, 3 draft, 4 review, 5 Gmail.')
            ->addOption('state', null, InputOption::VALUE_REQUIRED, 'State: '.implode(', ', self::STATES).'.')
            ->addOption('reason', null, InputOption::VALUE_REQUIRED, 'Reason code, e.g. held, deferred, pilot_ready, route_writer; "none" for no reason.')
            ->addOption('rule', null, InputOption::VALUE_REQUIRED, 'Workflow rule name or ID that queued the run.')
            ->addOption('tld', null, InputOption::VALUE_REQUIRED, 'Host suffix of the lead case, e.g. de or co.uk.')
            ->addOption('pilot', null, InputOption::VALUE_NEGATABLE, 'Only pilot runs; --no-pilot excludes them.')
            ->addOption('since', null, InputOption::VALUE_REQUIRED, 'Queued at or after, e.g. "-2 hours" or "2026-11-27 08:00".')
            ->addOption('host', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Exact host of the lead case; repeat for several.');
    }

    /** @throws \InvalidArgumentException with a message for the operator */
    public static function filters(InputInterface $input, ContactWorkflowRules $rules): array
    {
        $filters = [];
        $stage = $input->getOption('stage');
        if ($stage !== null) {
            if (!in_array($stage, ['1', '2', '3', '4', '5'], true)) throw new \InvalidArgumentException('--stage must be 1 to 5.');
            $filters['stage'] = (int)$stage;
        }
        $state = $input->getOption('state');
        if ($state !== null) {
            if (!in_array($state, self::STATES, true)) throw new \InvalidArgumentException('--state must be one of: '.implode(', ', self::STATES).'.');
            $filters['state'] = $state;
        }
        $reason = $input->getOption('reason');
        if ($reason !== null) {
            if (!preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $reason)) throw new \InvalidArgumentException('--reason must be a reason code such as held.');
            $filters['reason'] = $reason;
        }
        $rule = $input->getOption('rule');
        if ($rule !== null) $filters['rule'] = self::rule($rule, $rules);
        $tld = $input->getOption('tld');
        if ($tld !== null) {
            $tld = ltrim(strtolower(trim($tld)), '.');
            if (!preg_match('/^[a-z0-9-]{1,63}(?:\.[a-z0-9-]{1,63})*$/D', $tld)) throw new \InvalidArgumentException('--tld must be a host suffix such as de.');
            $filters['tld'] = $tld;
        }
        $hosts = $input->hasOption('host') ? $input->getOption('host') : [];
        if ($hosts) {
            foreach ($hosts as $host) {
                if (!preg_match('/^[a-z0-9.-]{1,253}$/D', strtolower($host))) throw new \InvalidArgumentException('--host must be a host name.');
            }
            $filters['hosts'] = array_map('strtolower', $hosts);
        }
        $pilot = $input->getOption('pilot');
        if ($pilot !== null) $filters['pilot'] = (bool)$pilot;
        $since = $input->getOption('since');
        if ($since !== null) {
            $time = trim($since) === '' ? false : strtotime($since);
            if ($time === false) throw new \InvalidArgumentException('--since must be a date or relative time such as "-2 hours".');
            $filters['since'] = $time;
        }
        return $filters;
    }

    /** Seeded rules store a catalog key as their name; show it like the rules page does. */
    public static function label(string $name, string $locale = 'en'): string
    {
        return str_starts_with($name, 'stages.seed.') ? (new UiTranslator($locale))->trans($name) : $name;
    }

    /** Resolves a rule name (case-insensitive, also the shown German or English label) or ID. Unknown UUIDs still match runs of deleted rules. */
    public static function rule(string $value, ContactWorkflowRules $rules): string
    {
        $value = trim($value);
        $all = $rules->rules();
        foreach ($all as $rule) {
            if ($rule['id'] === $value) return $rule['id'];
        }
        $wanted = mb_strtolower($value);
        $named = array_values(array_filter($all, static fn (array $rule): bool => in_array($wanted, array_map('mb_strtolower',
            [$rule['name'], self::label($rule['name']), self::label($rule['name'], 'de')]), true)));
        if (count($named) === 1) return $named[0]['id'];
        if (count($named) > 1) throw new \InvalidArgumentException(sprintf('Several rules are named "%s". Use the rule ID.', $value));
        if (Uuid::isValid($value)) return $value;
        throw new \InvalidArgumentException(sprintf('No workflow rule is named "%s". See app:rules:list.', $value));
    }
}
