<?php

declare(strict_types=1);

namespace App\Service;

use Doctrine\DBAL\Connection;

final class AiRoleAssignment
{
    public function __construct(
        private readonly AiConnectionStore $setup,
        private readonly AiModelPromptStore $prompts,
        private readonly ReportRoundCatalog $catalog,
        private readonly ModelRouteSettings $settings,
        private readonly Connection $db,
    ) {}

    /** @param array{inputRate: string, outputRate: string, cachedRate: string, priceSource: string} $price */
    public function assign(
        string $provider,
        string $model,
        array $roles,
        array $row,
        string $generation,
        string $revision,
        bool $setGlobalDefault,
        bool $confirmSubscription,
        ?string $billing,
        #[\SensitiveParameter] array $price,
        #[\SensitiveParameter] ?string $prompt,
        ?string $budgetUsd = null,
        bool $dryRun = false,
    ): void {
        $preset = AiConnectionStore::PRESETS[$provider];
        $api = $preset['kind'] === 'api';
        if ($setGlobalDefault && !$api) throw new \DomainException('global_default');
        if (!hash_equals($row['generation'], $generation) || !hash_equals(AiModelPromptStore::wizardRevision($row), $revision)
            || !in_array($model, $row['models'], true)) throw new \DomainException('changed');
        if (!$roles || count($roles) > 2 || array_filter($roles, static fn ($role) => !in_array($role, ['writer', 'reviewer'], true))) {
            throw new \DomainException('roles');
        }
        if ($billing !== null && (!in_array($provider, AiConnectionStore::PLAN_PROVIDERS, true)
            || !in_array($billing, ['metered', 'subscription'], true))) throw new \DomainException('billing');

        $savedBilling = AiConnectionStore::modelBilling($provider, $row, $model);
        if ($provider === 'nanogpt') $billing ??= $savedBilling;
        $effectiveBilling = $billing ?? $savedBilling;
        $metered = $api && $effectiveBilling === 'metered';
        $hasRates = $api && array_filter(array_map('trim', $price), 'strlen');
        $rates = $budget = null;
        if (($metered && $provider !== 'commandcode') || $hasRates) {
            $input = ReportRoundCatalog::parseRate($price['inputRate']);
            $output = ReportRoundCatalog::parseRate($price['outputRate']);
            $cached = $price['cachedRate'] === '' ? $input : ReportRoundCatalog::parseRate($price['cachedRate']);
            $source = trim($price['priceSource']);
            if ($input === 0 || $output === 0 || $source === '' || strlen($source) > 400 || preg_match('/[\x00-\x1f\x7f]/', $source)) {
                throw new \DomainException('rates');
            }
            $rates = ['source'=>$source, 'checked'=>gmdate('Y-m-d'), 'currency'=>'USD', 'input'=>$input, 'cached'=>$cached, 'output'=>$output];
            $oldRates = $row['rates'][$model] ?? null;
            if ($oldRates && array_replace($rates, ['checked'=>$oldRates['checked']]) === $oldRates) $rates = $oldRates;
        }
        if ($metered) {
            if ($budgetUsd !== null) {
                // An explicit budget that cannot be applied must not report success.
                if (!$this->catalog->budgetEditable()) throw new \DomainException('budget_not_editable');
                $budget = ReportRoundCatalog::parseBudget($budgetUsd);
            }
            $estimate = ReportRoundCatalog::estimate(['connection'=>['protocol'=>$preset['protocol'] ?? 'chat-completions'],
                'price'=>$rates, 'context'=>8192, 'output'=>512]);
            // Read the catalog like the UI does, so a default is never saved against an unreadable catalog.
            $catalogBudget = $this->catalog->read()['budget'];
            if ($setGlobalDefault && $estimate !== null && $estimate > ($budget ?? $catalogBudget)) {
                throw new \DomainException('budget');
            }
        }
        if ($effectiveBilling === 'subscription' && !$confirmSubscription) throw new \DomainException('subscription_confirmation');
        $prompt = $prompt === null ? null : trim($prompt);
        if ($prompt !== null) AiModelPromptStore::validatePrompt($prompt);
        if ($this->setup->containsKey($prompt.' '.($rates['source'] ?? ''))) throw new \DomainException('secret');
        if ($dryRun) return;

        $assign = fn () => $this->prompts->assign($provider, $model, $roles, $prompt, $rates, $budget, $generation,
            $revision, $billing, $confirmSubscription);
        if (!$setGlobalDefault) {
            $assign();
            return;
        }
        // A rejected vault or prompt update rolls back the default settings.
        $this->db->transactional(function () use ($provider, $model, $roles, $assign): void {
            $profile = AiConnectionStore::profileId($provider, $model);
            foreach ($roles as $role) $this->settings->saveRoleDefault(ModelRouteOverview::TASK_SETTINGS[$role], $profile);
            $assign();
        });
    }
}
