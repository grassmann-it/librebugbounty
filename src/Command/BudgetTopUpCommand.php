<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\{ContactDiscoveryService, DisclosureBudget, DisclosureStageQueue, OpenAiWebContactProvider, ReportRoundCatalog, SettingsService};
use Doctrine\DBAL\{ArrayParameterType, Connection};
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\{InputInterface, InputOption};

#[AsCommand(name: 'app:budget:top-up', description: 'Restore one web research reservation of headroom in disclosure budgets.')]
final class BudgetTopUpCommand extends BudgetMaintenanceCommand
{
    public function __construct(
        Connection $db,
        private readonly DisclosureBudget $budgets,
        private readonly OpenAiWebContactProvider $web,
    ) {
        parent::__construct($db);
    }

    protected function configure(): void
    {
        parent::configure();
        $this->addOption('budget-id', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Disclosure budget ID. Repeat to select several.')
            ->addOption('run-id', null, InputOption::VALUE_REQUIRED, 'Select the budget of this disclosure run.')
            ->addOption('reason', null, InputOption::VALUE_REQUIRED, 'Select budgets of current runs blocked by budget_pending.')
            ->addOption('usd-per-budget', null, InputOption::VALUE_REQUIRED, 'Maximum increase per budget, including associated case limits.')
            ->addOption('max-total-usd', null, InputOption::VALUE_REQUIRED, 'Maximum sum of increases in USD.');
    }

    protected function parameters(InputInterface $input): array
    {
        $budgets = array_values(array_unique(array_map(self::id(...), $input->getOption('budget-id'))));
        sort($budgets);
        $run = $input->getOption('run-id');
        $reason = $input->getOption('reason');
        if (((int)($budgets !== []) + (int)($run !== null) + (int)($reason !== null)) !== 1
            || ($reason !== null && $reason !== 'budget_pending')) {
            throw new \InvalidArgumentException('invalid_scope');
        }
        try {
            $perBudget = DisclosureBudget::parse($input->getOption('usd-per-budget'));
            $total = ReportRoundCatalog::parseBudget($input->getOption('max-total-usd') ?? '');
        } catch (\DomainException) {
            throw new \InvalidArgumentException('invalid_amount');
        }
        return ['budgets'=>$budgets, 'run'=>$run === null ? null : self::id($run), 'reason'=>$reason,
            'per_budget_microusd'=>$perBudget, 'max_total_microusd'=>$total];
    }

    protected function plan(array $parameters): array
    {
        $ids = $parameters['budgets'];
        $selectedRevision = null;
        if ($parameters['run'] !== null) {
            $row = $this->db->fetchAssociative('SELECT * FROM disclosure_stage_run WHERE id=?', [$parameters['run']]);
            if (!$row || !$this->isCurrent($row)) throw new \DomainException('run_not_current');
            $selected = DisclosureStageQueue::decode($row);
            $budget = $selected['details']['budgetId'] ?? throw new \DomainException('budget_missing');
            $ids = [$budget];
            $selectedRevision = $this->runRevision($selected);
        }

        $scope = $ids ? " AND json_extract(r.details,'$.budgetId') IN (?)" : '';
        $pending = [];
        foreach ($this->db->iterateAssociative("SELECT r.* FROM disclosure_stage_run r
            WHERE r.state='blocked' AND r.reason='budget_pending'$scope ORDER BY r.id",
            $ids ? [$ids] : [], $ids ? [ArrayParameterType::STRING] : [],
        ) as $row) {
            if (!$this->isCurrent($row)) continue;
            $run = DisclosureStageQueue::decode($row);
            $budget = $run['details']['budgetId'] ?? throw new \DomainException('budget_missing');
            $pending[$budget][] = $run;
        }
        $ids = $ids ?: array_keys($pending);
        sort($ids);
        $plan = ['items'=>[], 'total_increase_microusd'=>0, 'selected_run_revision'=>$selectedRevision];
        if (!$ids) return $plan;

        $route = $this->web->selection() === '' ? [] : $this->web->publicSettings();
        if (!$route || !isset($route['reservation']) || $route['reservation'] <= 0
            || !ContactDiscoveryService::explicitLookupAvailable($this->db, 'ai_web')) {
            throw new \DomainException('web_route_unavailable');
        }
        $estimate = $route['reservation'];
        $provider = $route['provider'];
        $providerLimit = $this->budgets->limit('ai.budget.'.$provider);
        $providerSpent = $this->budgets->providerSpent($provider);
        $queueCap = $this->budgets->limit('stages.budget');
        $plan += ['provider'=>$provider, 'model'=>$route['model'], 'reservation_microusd'=>$estimate,
            'provider_limit_microusd'=>$providerLimit, 'provider_spent_microusd'=>$providerSpent,
            'queue_cap_microusd'=>$queueCap, 'route_fingerprint'=>hash('sha256', $route['revision'])];
        foreach ($ids as $id) {
            $limit = $this->db->fetchOne('SELECT limit_microusd FROM disclosure_budget WHERE id=?', [$id]);
            if ($limit === false) throw new \DomainException('budget_missing');
            $spent = $this->budgets->queueSpent($id);
            $required = $spent + $estimate;
            $newLimit = max((int)$limit, $required);
            if ($newLimit > $limit && $newLimit > $queueCap) throw new \DomainException('queue_cap');
            $increase = $newLimit - $limit;
            $runs = array_map(fn (array $run): array => $this->planRun($run, $estimate, $route['revision']), $pending[$id] ?? []);
            // One shared budget restores one dispatch opportunity. Prefer the explicitly named run,
            // then the smallest case allowance. Leave sibling holds in place for a later approval.
            usort($runs, static fn (array $a, array $b): int => [
                $a['run_id'] !== $parameters['run'], $a['web_increase_microusd'], $a['run_id'],
            ] <=> [
                $b['run_id'] !== $parameters['run'], $b['web_increase_microusd'], $b['run_id'],
            ]);
            $runs = array_slice($runs, 0, 1);
            $increase += $runs[0]['web_increase_microusd'] ?? 0;
            if ($increase > $parameters['per_budget_microusd']) throw new \DomainException('per_budget_cap');
            if ($increase === 0 && !$runs) continue;
            $plan['total_increase_microusd'] += $increase;
            $plan['items'][] = ['budget_id'=>$id, 'queue_before_microusd'=>(int)$limit, 'queue_after_microusd'=>$newLimit,
                'queue_spent_microusd'=>$spent, 'increase_microusd'=>$increase, 'runs'=>$runs];
        }
        if ($plan['total_increase_microusd'] > $parameters['max_total_microusd']) throw new \DomainException('total_cap');
        if ($plan['items'] && count($plan['items']) * $estimate > $providerLimit - $providerSpent) {
            throw new \DomainException('provider_cap');
        }
        return $plan;
    }

    private function planRun(array $run, int $estimate, string $routeRevision): array
    {
        $details = $run['details'];
        if ($run['stage'] !== 1 || empty($details['web'])
            || isset($details['platform']) || isset($details['platformDispatch']) || isset($details['deleteRequest']) || isset($details['replaceRequest'])) {
            throw new \DomainException('run_not_resumable');
        }
        $job = $details['research']['ai_web'] ?? null;
        if ($job !== null) {
            $row = $this->db->fetchAssociative('SELECT state,web_revision FROM contact_research_job
                WHERE id=? AND finding_id=? AND provider=?', [$job, $run['finding_id'], 'ai_web']);
            if (!$row || $row['state'] !== 'queued' || !hash_equals($routeRevision, $row['web_revision'] ?? '')) {
                throw new \DomainException('web_job_changed');
            }
        }
        $webLimit = (int)$details['web'];
        $spent = $this->budgets->caseWebSpent($run['finding_id']);
        $required = max($webLimit, $spent + $estimate);
        if ($required > $webLimit && $required > SettingsService::STAGE_COSTS['web_microusd'][2]) {
            throw new \DomainException('case_web_cap');
        }
        return ['run_id'=>$run['id'], 'run_revision'=>$this->runRevision($run), 'web_job'=>$job,
            'web_before_microusd'=>$webLimit, 'web_after_microusd'=>$required, 'web_spent_microusd'=>$spent,
            'web_increase_microusd'=>$required - $webLimit];
    }

    protected function apply(array $plan, int $now): void
    {
        foreach ($plan['items'] as $item) {
            if ($item['queue_after_microusd'] > $item['queue_before_microusd']) {
                $this->budgets->reset($item['budget_id'], $item['queue_after_microusd']);
            }
            foreach ($item['runs'] as $change) {
                $row = $this->db->fetchAssociative('SELECT * FROM disclosure_stage_run WHERE id=?', [$change['run_id']]);
                $run = DisclosureStageQueue::decode($row);
                $run['details']['web'] = $change['web_after_microusd'];
                $run['history'][] = ['stage'=>$run['stage'], 'state'=>'running', 'target'=>$run['target'], 'reason'=>null,
                    'at'=>$now, 'budgetAction'=>'top_up', 'budgetId'=>$item['budget_id'],
                    'queueBefore'=>$item['queue_before_microusd'], 'queueAfter'=>$item['queue_after_microusd'],
                    'webBefore'=>$change['web_before_microusd'], 'webAfter'=>$change['web_after_microusd']];
                $this->db->update('disclosure_stage_run', ['state'=>'running', 'reason'=>null, 'updated_at'=>$now,
                    'details'=>ReportRoundCatalog::json($run['details']), 'history'=>ReportRoundCatalog::json($run['history'])],
                    ['id'=>$run['id']]);
            }
        }
    }

    private function isCurrent(array $row): bool
    {
        $current = DisclosureStageQueue::currentRun($this->db, $row['finding_id']);
        return ($current['id'] ?? null) === $row['id'] && $current['reason'] === $row['reason'];
    }

    private function runRevision(array $run): string
    {
        return hash('sha256', ReportRoundCatalog::json([
            DisclosureStageQueue::revision($run), $run['basis'], $run['updated_at'],
        ]));
    }
}
