<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\{ContactWorkflowRules, DisclosureStageQueue, RecipientDomainCheck, UiTranslator};
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\{InputInterface, InputOption};
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Applies the web board's hold/resume/defer action to every matching run. Each run is changed with
 * its preview revision, exactly like a board selection, so runs that moved in between are reported.
 */
abstract class StageBulkCommand extends Command
{
    use ConfirmsBulkChanges;

    private const MAX_CONFIRMED_HOSTS = 50;
    private const CASE_REQUIRED = 'case_required (several current runs: name one with --run-id)';
    private const VERBS = ['hold'=>['hold', 'held'], 'resume'=>['resume', 'resumed'], 'defer'=>['defer', 'deferred'], 'gmail'=>['approve for Gmail', 'approved']];

    public function __construct(
        private readonly DisclosureStageQueue $stages,
        private readonly ContactWorkflowRules $rules,
        private readonly UiTranslator $i18n,
    ) {
        parent::__construct();
    }

    abstract protected function operation(): string;

    protected function configure(): void
    {
        StageSelectionOptions::configure($this);
        $this->addConfirmationOptions();
        $this->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Preview rows to show; 0 shows all.', '20');
        $this->addOption('max', null, InputOption::VALUE_REQUIRED, 'Change at most this many runs, in list order (stage, host), e.g. one tranche.');
        if ($this->operation() === 'resume') {
            $this->addOption('web-microusd', null, InputOption::VALUE_REQUIRED, 'Give resumed runs before their contact decision this web research budget (micro-USD).');
            $this->addOption('confirm-route-chosen', null, InputOption::VALUE_NONE, sprintf(
                'With --reason=contact_decision and 1 to %d --host/--run-id values: continue exactly these runs with their chosen route, like Advance on the board.',
                self::MAX_CONFIRMED_HOSTS));
            $this->addOption('run-id', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
                'With --confirm-route-chosen: a current run by ID, for a host with several current runs.');
        }
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        [$verb, $done] = self::VERBS[$this->operation()];
        $limit = $input->getOption('limit');
        if (!ctype_digit((string)$limit)) {
            $output->writeln('<error>--limit must be a number.</error>');
            return self::INVALID;
        }
        try {
            $filters = StageSelectionOptions::filters($input, $this->rules);
        } catch (\InvalidArgumentException $error) {
            $output->writeln('<error>'.OutputFormatter::escape($error->getMessage()).'</error>');
            return self::INVALID;
        }
        $confirmed = $this->operation() === 'resume' && $input->getOption('confirm-route-chosen');
        $runIds = $this->operation() === 'resume' ? array_values(array_unique(array_map('strtolower', $input->getOption('run-id')))) : [];
        $targets = count($filters['hosts'] ?? []) + count($runIds);
        if (($runIds && !$confirmed) || array_filter($runIds, static fn (string $id): bool => !preg_match('/^[0-9a-f-]{36}$/D', $id))
            || ($confirmed && (($filters['reason'] ?? null) !== 'contact_decision' || $targets < 1 || $targets > self::MAX_CONFIRMED_HOSTS))) {
            $output->writeln(sprintf('<error>--confirm-route-chosen needs --reason=contact_decision and 1 to %d --host/--run-id values; --run-id only with it.</error>',
                self::MAX_CONFIRMED_HOSTS));
            return self::INVALID;
        }
        if ($confirmed && (array_diff(array_keys($filters), ['reason', 'hosts']) || $input->getOption('max') !== null
            || $input->getOption('web-microusd') !== null || $input->hasParameterOption('--limit', true))) {
            $output->writeln('<error>--confirm-route-chosen allows only --reason=contact_decision, --host and --run-id (no other filters, --max, --limit or --web-microusd).</error>');
            return self::INVALID;
        }
        if (!$this->stages->available()) {
            $output->writeln('<error>Disclosure stages are not available in this database.</error>');
            return self::FAILURE;
        }
        $plan = [];
        $perHost = [];
        $skipped = ['unchanged'=>0, 'not_applicable'=>0];
        $externalFixOpen = 0;
        if ($confirmed) {
            // Exactly one current run per named target; a host with several current runs needs --run-id (like choose-contact).
            $requested = [];
            foreach ($filters['hosts'] ?? [] as $host) {
                $runs = $this->stages->select(['hosts'=>[$host]]);
                $requested[$host] = count($runs) === 1 ? [$runs[0] + ['confirmHost'=>$host], null] : [null, $runs ? self::CASE_REQUIRED : 'no_current_run'];
            }
            if ($runIds) {
                $current = array_column($this->stages->select([]), null, 'id');
                foreach ($runIds as $id) $requested[$id] = isset($current[$id]) ? [$current[$id], null] : [null, 'no_current_run'];
            }
            $taken = [];
            foreach ($requested as $label => [$run, $why]) {
                if ($run !== null && isset($taken[$run['id']])) {
                    $why = 'duplicate_target';
                } elseif ($run !== null) {
                    [$contactRevision, $why] = $this->stages->contactAdvance($run, true);
                    if ($contactRevision !== null && !in_array('advance', DisclosureStageQueue::actions($run), true)) {
                        [$contactRevision, $why] = [null, 'run_changed'];
                    }
                    if ($contactRevision !== null) {
                        $taken[$run['id']] = true;
                        $plan[] = $run + ['action'=>'advance', 'revision'=>DisclosureStageQueue::revision($run),
                            'contactRevision'=>$contactRevision];
                        $why = 'advance';
                    }
                }
                $perHost[$label] = $why;
                if ($why !== 'advance') ++$skipped['not_applicable'];
            }
        }
        foreach ($confirmed ? [] : $this->stages->select($filters) as $run) {
            [$action, $skip] = DisclosureStageQueue::bulkAction($run, $this->operation());
            // Naming one of these reasons explicitly continues those runs, like Advance on the board.
            $named = $filters['reason'] ?? null;
            if ($action === null && $this->operation() === 'resume' && is_string($named) && $run['reason'] === $named
                && (in_array($named, ['pilot_ready', 'step_unavailable', 'research_budget', 'budget_pending', 'platform_contact_missing'], true)
                    || str_starts_with($named, 'route_'))
                && in_array('advance', DisclosureStageQueue::actions($run), true)) {
                $action = 'advance';
            }
            // contact_decision continues only with a chosen, unblocked route (board: choose contact, then Advance),
            // bound to the previewed route revision. Named hosts with --confirm-route-chosen stand for a deliberate Advance.
            $contactRevision = null;
            if ($action === null && $this->operation() === 'resume' && $named === 'contact_decision' && $run['reason'] === $named) {
                $contactRevision = in_array('advance', DisclosureStageQueue::actions($run), true)
                    ? $this->stages->contactAdvance($run)[0] : null;
                if ($contactRevision !== null) $action = 'advance';
            }
            if ($action === null) {
                if ($skip === 'external_fix_open') ++$externalFixOpen;
                else ++$skipped[$skip];
                continue;
            }
            $plan[] = $run + ['action'=>$action, 'revision'=>DisclosureStageQueue::revision($run), 'contactRevision'=>$contactRevision];
        }
        $max = $input->getOption('max');
        if ($max !== null) {
            if (!ctype_digit((string)$max) || (int)$max < 1) {
                $output->writeln('<error>--max must be a positive number.</error>');
                return self::INVALID;
            }
            $plan = array_slice($plan, 0, (int)$max);
        }
        $names = array_map(StageSelectionOptions::label(...), array_column($this->rules->rules(), 'name', 'id'));
        StageListCommand::table($output, $plan, $names, (int)$limit);
        $output->writeln(sprintf('%d runs (%d cases) to %s; skipped: %d already %s, %d not applicable.',
            count($plan), StageListCommand::cases($plan), $verb, $skipped['unchanged'], $done, $skipped['not_applicable']));
        if ($externalFixOpen) $output->writeln(sprintf('%d not changed: external_fix_open', $externalFixOpen));
        foreach ($perHost as $label => $why) {
            $output->writeln(sprintf('%s · %s', OutputFormatter::escape((string)$label), OutputFormatter::escape((string)$why)));
        }
        if (!$plan) return $externalFixOpen ? self::FAILURE : self::SUCCESS;
        if (!$input->getOption('yes') && !$input->getOption('dry-run') && array_filter($plan,
            static fn (array $run): bool => ($run['action'] === 'defer' && $run['reason'] === 'replace_ready')
                || ($run['action'] === 'advance' && $run['stage'] === 1 && $run['state'] === 'done'))) {
            $output->writeln('Dry run: pass --yes to apply.');
            return self::SUCCESS;
        }
        if (!$filters) $output->writeln('<comment>No filter given: this affects every matching run.</comment>');
        $exit = $this->confirmBulk($input, $output, sprintf('%s %d runs?', ucfirst($verb), count($plan)));
        if ($exit !== null) return $exit;

        $applied = 0;
        $heldForReview = 0;
        $heldForPlatform = 0;
        $heldForMixedPlatform = 0;
        $failed = [];
        foreach ($plan as $run) {
            try {
                $revision = $run['revision'];
                if ($run['contactRevision'] !== null) {
                    $changed = $this->stages->advanceChosenContact($run['finding_id'], $revision, $run['contactRevision'], $confirmed,
                        $run['confirmHost'] ?? null);
                } else {
                    $web = $this->operation() === 'resume' ? $input->getOption('web-microusd') : null;
                    if (is_string($web) && ctype_digit($web)) $revision = $this->stages->raiseWebBudget($run['id'], (int) $web) ?? $revision;
                    $changed = $this->stages->change($run['finding_id'], $run['action'], revision: $revision);
                }
                if ($changed['reason'] === 'platform_mixed_group') {
                    ++$heldForMixedPlatform;
                } elseif ($changed['reason'] === 'platform_suspected') {
                    ++$heldForPlatform;
                } elseif ($run['action'] === 'gmail' && $changed['reason'] === 'review_decision') {
                    ++$heldForReview;
                } else {
                    ++$applied;
                }
            } catch (\DomainException $error) {
                $failed[$error->getMessage()][] = $run['hostname'];
            }
        }
        $output->writeln(sprintf('%d runs %s.', $applied, $done));
        if ($heldForReview) $output->writeln(sprintf('%d runs held for review.', $heldForReview));
        if ($heldForPlatform) $output->writeln(sprintf('%d held for platform confirmation.', $heldForPlatform));
        if ($heldForMixedPlatform) $output->writeln(sprintf('%d held as mixed platform groups.', $heldForMixedPlatform));
        foreach ($failed as $reason => $hosts) {
            $recipientBlocked = in_array($reason, RecipientDomainCheck::BLOCK_CODES, true);
            $message = $reason === 'case_required' ? self::CASE_REQUIRED : $this->i18n->trans('stages.'.$reason);
            if ($recipientBlocked) $message = $reason.' · '.$message;
            $output->writeln(sprintf('<comment>%d %s: %s (%s)</comment>', count($hosts),
                $recipientBlocked ? 'rejected at recipient check' : 'not changed', OutputFormatter::escape($message),
                OutputFormatter::escape(implode(', ', array_slice($hosts, 0, 5)).(count($hosts) > 5 ? ', …' : ''))));
        }
        return $failed || $externalFixOpen ? self::FAILURE : self::SUCCESS;
    }
}
