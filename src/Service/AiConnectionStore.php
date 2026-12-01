<?php

declare(strict_types=1);

namespace App\Service;

/** Operator-owned local setup. Only the redacted view may enter responses or job snapshots. */
final class AiConnectionStore
{
    /** Limits of every report profile created from a connection. A full disclosure review needs more than 512 output tokens. */
    public const REPORT_CONTEXT = 26624;
    public const REPORT_OUTPUT = 10240;
    public const PRESETS = [
        'openai' => ['name'=>'OpenAI', 'kind'=>'api', 'base'=>'https://api.openai.com/v1'],
        'anthropic' => ['name'=>'Anthropic', 'kind'=>'api', 'base'=>AnthropicMessages::BASE, 'protocol'=>AnthropicMessages::PROTOCOL],
        'openrouter' => ['name'=>'OpenRouter', 'kind'=>'api', 'base'=>'https://openrouter.ai/api/v1', 'tokenField'=>'max_tokens'],
        'zai' => ['name'=>'Z.ai API', 'kind'=>'api', 'base'=>'https://api.z.ai/api/paas/v4', 'tokenField'=>'max_tokens'],
        'zaicoding' => ['name'=>'Z.ai Coding API', 'kind'=>'api', 'base'=>'https://api.z.ai/api/coding/paas/v4', 'tokenField'=>'max_tokens', 'billing'=>'subscription'],
        'stepfun' => ['name'=>'StepFun · Step Plan', 'kind'=>'api', 'base'=>'https://api.stepfun.ai/step_plan/v1', 'tokenField'=>'max_tokens', 'billing'=>'subscription',
            'reasoningEffort'=>['step-5-preview'=>'low']],
        'synthetic' => ['name'=>'Synthetic', 'kind'=>'api', 'base'=>'https://api.synthetic.new/openai/v1',
            'reasoningEffort'=>['hf:zai-org/GLM-4.7-Flash'=>'low', 'hf:zai-org/GLM-5.3'=>'low']],
        'nanogpt' => ['name'=>'NanoGPT', 'kind'=>'api', 'base'=>NanoGptAdapter::BASE, 'tokenField'=>'max_tokens'],
        'commandcode' => ['name'=>'Command Code', 'kind'=>'api', 'base'=>CommandCodeAdapter::BASE, 'tokenField'=>'max_tokens'],
        // Google AI Studio (Gemini API) through its OpenAI-compatible endpoint; the key comes from aistudio.google.com.
        'google' => ['name'=>'Google AI Studio (Gemini)', 'kind'=>'api', 'base'=>'https://generativelanguage.googleapis.com/v1beta/openai',
            'tokenField'=>'max_tokens', 'jsonObject'=>false, 'timeout'=>ReportRoundAdapter::SLOW_REASONING_TIMEOUT,
            'defaultReasoningEffort'=>['gemini-4-hydrogen'=>'low', 'gemini-3.8-flash'=>'low']],
        'kilo' => ['name'=>'Kilo Gateway', 'kind'=>'api', 'base'=>'https://ai-gateway.kilo.ai/api/v1', 'existingOnly'=>true],
        'custom' => ['name'=>'HTTP / cURL', 'kind'=>'api'],
        'codex' => ['name'=>'Codex CLI', 'kind'=>'cli'],
        'claude' => ['name'=>'Claude Code', 'kind'=>'cli'],
        'opencode' => ['name'=>'OpenCode', 'kind'=>'cli'],
        'hunter' => ['name'=>'Hunter.io', 'kind'=>'contact', 'base'=>'https://api.hunter.io/v2'],
    ];

    private string $dir;

    public function __construct(?string $directory = null)
    {
        $this->dir = $directory ?: dirname(__DIR__, 2).'/storage/ai-setup';
    }

    public function connections(): array
    {
        $state = $this->read();
        $rows = $this->redact($state['connections']);
        foreach ($rows as &$row) $row['assignmentRevision'] = self::assignmentRevision($state, $row);
        return $rows;
    }

    public static function availablePresets(array $connections): array
    {
        return array_filter(self::PRESETS, static fn (array $preset, string $id) =>
            empty($preset['existingOnly']) || isset($connections[$id]), ARRAY_FILTER_USE_BOTH);
    }

    private static function assignmentRevision(array $state, array $row): string
    {
        return hash('sha256', ReportRoundCatalog::json([
            $row['generation'], $state['assignment'] ?? null, $state['budget'] ?? null, $row['rates'] ?? [],
        ]));
    }

    private function redact(array $connections): array
    {
        foreach ($connections as &$connection) {
            $connection['hasKey'] = $connection['key'] !== '';
            if (array_key_exists('managementToken', $connection)) $connection['hasManagementToken'] = $connection['managementToken'] !== '';
            unset($connection['key'], $connection['managementToken']);
        }
        return $connections;
    }

    public function containsKey(string $text): bool
    {
        return self::hasSecret($text, $this->read()['connections']);
    }

    private static function hasSecret(string $text, array $connections): bool
    {
        foreach ($connections as $row) {
            foreach ([$row['key'], $row['managementToken'] ?? ''] as $secret) {
                if ($secret !== '' && str_contains($text, $secret)) return true;
            }
        }
        return false;
    }

    public function credential(string $id, string $endpoint, ?string $generation = null): ?string
    {
        $connection = $this->read()['connections'][$id] ?? null;
        if (!$connection || $connection['endpoint'] !== $endpoint || $connection['key'] === ''
            || ($generation !== null && $connection['generation'] !== $generation)) return null;
        return $connection['key'];
    }

    public function nanoGptManagementToken(string $generation): ?string
    {
        $row = $this->read()['connections']['nanogpt'] ?? null;
        if (!$row || $row['generation'] !== $generation) throw new \DomainException('account');
        return ($row['managementToken'] ?? '') ?: null;
    }

    public function connect(string $id, #[\SensitiveParameter] string $key, string $endpoint = '', ?string $generation = null,
        array $models = [], ?string $role = null, #[\SensitiveParameter] ?string $managementToken = null, bool $confirmSubscription = false): void
    {
        $preset = self::PRESETS[$id] ?? throw new \DomainException('provider');
        $endpoint = $id === 'custom' ? self::customEndpoint($endpoint) : ($preset['base'] ?? '');
        if ($key !== '' && !preg_match('/^[\x21-\x7e]{10,512}$/D', $key)) throw new \DomainException('key');
        if ($id === 'nanogpt' && str_starts_with($key, 'sk-nano-mgmt-')) throw new \DomainException('key');
        if ($managementToken !== null && ($id !== 'nanogpt' || ($managementToken !== '' && !NanoGptAdapter::isManagementToken($managementToken)))) {
            throw new \DomainException('nanogpt_token_format');
        }
        $this->change(function (array &$state) use ($id, $preset, $key, $endpoint, $generation, $models, $role, $managementToken, $confirmSubscription): void {
            $existing = $state['connections'][$id] ?? null;
            if (!$existing && !empty($preset['existingOnly'])) throw new \DomainException('provider');
            if ($generation !== null && ($existing['generation'] ?? '') !== $generation) throw new \DomainException('changed');
            if ($existing && $existing['endpoint'] !== $endpoint) throw new \DomainException('endpoint_changed');
            $key = $key !== '' ? $key : ($existing['key'] ?? '');
            if (($preset['kind'] === 'cli') !== ($key === '')) throw new \DomainException('key');
            $row = $existing ?? ['models'=>[], 'preferred'=>[], 'rates'=>[], 'prompt'=>[], 'modelRoles'=>[]];
            // A changed account must invalidate frozen requests before dispatch.
            $keyChanged = !$existing || $preset['kind'] === 'cli' || !hash_equals($existing['key'], $key);
            $previousToken = $existing['managementToken'] ?? '';
            if ($id === 'nanogpt') {
                $row['managementToken'] = $managementToken ?? ($keyChanged ? '' : $previousToken);
            }
            if ($keyChanged) {
                // Subscription coverage must be confirmed for the new account; explicit exclusions stay.
                if (isset($row['planModels'])) {
                    $row['planModels'] = array_filter($row['planModels'], static fn ($included) => $included === false);
                }
                unset($row['includedModels'], $row['catalogRates']);
            }
            if ($keyChanged || !hash_equals($previousToken, $row['managementToken'] ?? '')) $row['generation'] = bin2hex(random_bytes(8));
            $row['endpoint'] = $endpoint;
            $row['key'] = $key;
            $state['connections'][$id] = $row;
            if ($models) self::mergeModels($state, $id, $models, $role, $confirmSubscription);
        });
    }

    private static function customEndpoint(string $endpoint): string
    {
        $base = rtrim(trim($endpoint), '/');
        $base = preg_replace('#/(?:chat/completions|models)$#D', '', $base);
        $url = parse_url($base);
        if (strlen($base) > 400 || !filter_var($base, FILTER_VALIDATE_URL) || !is_array($url) || ($url['scheme'] ?? '') !== 'https'
            || isset($url['query']) || isset($url['fragment']) || isset($url['user']) || isset($url['pass'])
            || !preg_match('#^https://[A-Za-z0-9.-]+(?::[0-9]+)?(?:/[A-Za-z0-9_.~/-]+)?$#D', $base)
            || !HunterContactProvider::publicHostname($url['host'] ?? '')) throw new \DomainException('endpoint');
        return $base;
    }

    public function disconnect(string $id, string $generation): void
    {
        $this->change(static function (array &$state) use ($id, $generation): void {
            if (($state['connections'][$id]['generation'] ?? null) !== $generation) throw new \DomainException('changed');
            unset($state['connections'][$id]);
        });
    }

    public function import(string $id, array $models, string $generation, ?string $role = null, ?string $revision = null,
        ?array $nanoCatalog = null, bool $confirmSubscription = false): void
    {
        $this->change(static function (array &$state) use ($id, $models, $generation, $role, $revision, $nanoCatalog, $confirmSubscription): void {
            $row = $state['connections'][$id] ?? null;
            if (!$row || $row['generation'] !== $generation || ($revision !== null && !hash_equals(self::assignmentRevision($state, $row), $revision))) throw new \DomainException('changed');
            if ($id === 'nanogpt' && $nanoCatalog !== null) {
                $updated = array_replace($row, ['includedModels'=>$nanoCatalog['included'], 'catalogRates'=>$nanoCatalog['rates']]);
                foreach ($nanoCatalog['included'] as $model => $included) {
                    $model = (string)$model;
                    self::requireSubscriptionConfirmation(
                        $included && self::modelBilling($id, $row, $model) !== 'subscription'
                            && self::modelBilling($id, $updated, $model) === 'subscription',
                        $confirmSubscription,
                    );
                }
                $state['connections'][$id] = $updated;
                $state['assignment'] = bin2hex(random_bytes(8));
            }
            self::mergeModels($state, $id, $models, $role, $confirmSubscription);
        });
    }

    private static function mergeModels(array &$state, string $id, array $models, ?string $role, bool $confirmSubscription): void
    {
        $kind = self::PRESETS[$id]['kind'];
        if ($kind === 'contact' || ($role !== null && !in_array($role, ['writer','reviewer'], true))) throw new \DomainException('roles');
        $row = &$state['connections'][$id];
        foreach ($models as $model) {
            if (!AiModelImport::validId($model) || self::hasSecret($model, $state['connections'])) throw new \DomainException('models');
        }
        $list = array_values(array_unique(array_merge($row['models'], $models)));
        if (count($list) > AiModelImport::MAX_MODELS) throw new \DomainException('models');
        if ((self::PRESETS[$id]['billing'] ?? '') === 'subscription') {
            $plans = $row['planModels'] ?? [];
            $newPlans = array_diff_key(array_fill_keys(array_diff($list, $row['models']), true), $plans);
            self::requireSubscriptionConfirmation($newPlans !== [], $confirmSubscription);
            $row['planModels'] = $plans + $newPlans;
        }
        sort($list, SORT_STRING);
        $row['models'] = $list;
        if ($role !== null) {
            foreach ($models as $model) self::addToRole($row, $id, $model, $role, $confirmSubscription);
            $state['assignment'] = bin2hex(random_bytes(8));
        }
    }

    public const PLAN_PROVIDERS = ['synthetic', 'stepfun', 'zaicoding', 'nanogpt', 'custom', 'codex', 'claude', 'opencode'];

    public static function modelBilling(string $provider, array $row, string $model): string
    {
        if (!in_array($provider, self::PLAN_PROVIDERS, true)) return 'metered';
        // Only explicitly confirmed or catalog-reported coverage counts as subscription.
        $included = $row['planModels'][$model] ?? $row['includedModels'][$model] ?? false;
        return $included ? 'subscription' : 'metered';
    }

    private static function requireSubscriptionConfirmation(bool $subscription, bool $confirmSubscription): void
    {
        if ($subscription && !$confirmSubscription) throw new \DomainException('subscription_confirmation');
    }

    public function requireDefaultSubscriptionConfirmation(array $profile, bool $confirmSubscription): void
    {
        $provider = $profile['provider'];
        $billing = $profile['billing'];
        if ($provider !== null) {
            $state = $this->read();
            $row = $state['connections'][$provider] ?? null;
            if (!$row || !hash_equals(self::assignmentRevision($state, $row), $profile['revision'])) {
                throw new \DomainException('changed');
            }
            // CLI profiles display their execution mode separately from their billing.
            $billing = self::modelBilling($provider, $row, $profile['model']);
        }
        self::requireSubscriptionConfirmation($billing === 'subscription', $confirmSubscription);
    }

    public function setModelPlan(string $provider, string $model, bool $included, string $revision, bool $confirmSubscription = false): void
    {
        $this->change(static function (array &$state) use ($provider, $model, $included, $revision, $confirmSubscription): void {
            $row = $state['connections'][$provider] ?? null;
            if (!$row || !in_array($provider, self::PLAN_PROVIDERS, true) || !in_array($model, $row['models'], true)
                || !hash_equals(self::assignmentRevision($state, $row), $revision)) throw new \DomainException('changed');
            self::requireSubscriptionConfirmation($included, $confirmSubscription);
            $state['connections'][$provider]['planModels'][$model] = $included;
            $state['assignment'] = bin2hex(random_bytes(8));
        });
    }

    public static function profileId(string $id, string $model): string
    {
        return 'ui-'.$id.'-'.substr(hash('sha256', $model), 0, 16);
    }

    /** Existing priced profiles used to be available to both report roles. */
    public static function modelRoles(array $row, string $kind): array
    {
        if (isset($row['modelRoles'])) return $row['modelRoles'];
        if ($kind === 'api') return array_fill_keys(array_keys($row['rates']), ['writer', 'reviewer']);
        $roles = [];
        foreach ($row['preferred'] as $role => $model) $roles[$model][] = $role;
        return $roles;
    }

    private static function addToRole(array &$row, string $provider, string $model, string $role, bool $confirmSubscription): void
    {
        self::requireSubscriptionConfirmation(self::modelBilling($provider, $row, $model) === 'subscription', $confirmSubscription);
        $row['modelRoles'] ??= self::modelRoles($row, self::PRESETS[$provider]['kind']);
        $roles = $row['modelRoles'][$model] ?? [];
        if (!in_array($role, $roles, true)) $row['modelRoles'][$model] = [...$roles, $role];
    }

    /** A single role edit can span several saved accounts. Validate all selections under the file lock. */
    public function addRoleModels(string $role, array $selections, bool $confirmSubscription = false): void
    {
        $this->addModelAssignments(array_map(static fn (array $selection): array => ['role'=>$role] + $selection, $selections), $confirmSubscription);
    }

    /** Apply role changes together, including a recommendation spanning two accounts. */
    public function addModelAssignments(array $selections, bool $confirmSubscription = false): void
    {
        if (!$selections) throw new \DomainException('roles');
        $this->change(static function (array &$state) use ($selections, $confirmSubscription): void {
            foreach ($selections as $selected) {
                ['provider'=>$id, 'model'=>$model, 'revision'=>$revision, 'role'=>$role] = $selected;
                $row = $state['connections'][$id] ?? null;
                $kind = self::PRESETS[$id]['kind'] ?? '';
                if (!$row || !in_array($kind, ['api', 'cli'], true) || !in_array($role, ['writer', 'reviewer'], true)
                    || !in_array($model, $row['models'], true)
                    || !hash_equals(self::assignmentRevision($state, $row), $revision)) throw new \DomainException('changed');
                self::addToRole($state['connections'][$id], $id, $model, $role, $confirmSubscription);
            }
            $state['assignment'] = bin2hex(random_bytes(8));
        });
    }

    public function removeRoleModel(string $id, string $model, string $role, string $revision): void
    {
        $this->change(static function (array &$state) use ($id, $model, $role, $revision): void {
            $row = $state['connections'][$id] ?? null;
            if (!$row || !hash_equals(self::assignmentRevision($state, $row), $revision)) throw new \DomainException('changed');
            $row['modelRoles'] ??= self::modelRoles($row, self::PRESETS[$id]['kind']);
            $roles = $row['modelRoles'][$model] ?? [];
            if (!in_array($role, $roles, true)) throw new \DomainException('changed');
            $remaining = array_values(array_diff($roles, [$role]));
            if ($remaining) $row['modelRoles'][$model] = $remaining;
            else unset($row['modelRoles'][$model]);
            if (($row['preferred'][$role] ?? null) === $model) {
                $row['modelPrompts'] ??= self::modelPrompts($row);
                unset($row['preferred'][$role], $row['prompt'][$role]);
            }
            $state['connections'][$id] = $row;
            $state['assignment'] = bin2hex(random_bytes(8));
        });
    }

    public function saveModelPrompt(string $id, string $model, string $role, string $prompt, string $revision): void
    {
        self::validatePrompt($prompt);
        $this->change(static function (array &$state) use ($id, $model, $role, $prompt, $revision): void {
            $row = $state['connections'][$id] ?? null;
            if (!$row || !hash_equals(self::assignmentRevision($state, $row), $revision)
                || !in_array($role, self::modelRoles($row, self::PRESETS[$id]['kind'])[$model] ?? [], true)) {
                throw new \DomainException('changed');
            }
            if (self::hasSecret($prompt, $state['connections'])) throw new \DomainException('secret');
            $row['modelPrompts'] ??= self::modelPrompts($row);
            if (($row['modelPrompts'][$model][$role] ?? '') === $prompt) return;
            $row['modelPrompts'][$model][$role] = $prompt;
            if (($row['preferred'][$role] ?? null) === $model) $row['prompt'][$role] = $prompt;
            $state['connections'][$id] = $row;
            $state['assignment'] = bin2hex(random_bytes(8));
        });
    }

    public static function catalogPromptKey(string $id, string $model, string $connectionId, array $connection): string
    {
        return hash('sha256', ReportRoundCatalog::json([$id, $model, $connectionId, $connection['protocol'], $connection['endpoint'] ?? '']));
    }

    public function catalogPromptRevision(): string
    {
        return $this->read()['assignment'] ?? '';
    }

    public function saveCatalogPrompt(string $key, string $role, string $prompt, string $revision): void
    {
        self::validatePrompt($prompt);
        $this->change(static function (array &$state) use ($key, $role, $prompt, $revision): void {
            if (!in_array($role, ['writer','reviewer'], true) || !hash_equals($state['assignment'] ?? '', $revision)) throw new \DomainException('changed');
            if (self::hasSecret($prompt, $state['connections'])) throw new \DomainException('secret');
            $state['catalogPrompts'][$key][$role] = $prompt;
            $state['assignment'] = bin2hex(random_bytes(8));
        });
    }

    private static function validatePrompt(string $prompt): void
    {
        if (mb_strlen($prompt) > 2000 || !mb_check_encoding($prompt, 'UTF-8') || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $prompt)) throw new \DomainException('prompt');
    }

    public function assign(string $id, string $model, array $roles, ?string $prompt, ?array $rates, ?int $budget,
        string $generation, ?string $revision = null, ?string $billing = null, bool $confirmSubscription = false): void
    {
        if (!$roles || count($roles) > 2 || array_filter($roles, static fn ($r) => !in_array($r, ['writer','reviewer'], true))) throw new \DomainException('roles');
        if ($prompt !== null) self::validatePrompt($prompt);
        if ($billing !== null && (!in_array($id, self::PLAN_PROVIDERS, true) || !in_array($billing, ['metered', 'subscription'], true))) {
            throw new \DomainException('billing');
        }
        $this->change(static function (array &$state) use ($id, $model, $roles, $prompt, $rates, $budget, $generation, $revision, $billing, $confirmSubscription): void {
            $row = $state['connections'][$id] ?? null;
            if (!$row || $row['generation'] !== $generation || !in_array($model, $row['models'], true)) throw new \DomainException('changed');
            if ($revision !== null && !hash_equals(self::assignmentRevision($state, $row), $revision)) throw new \DomainException('changed');
            if (self::hasSecret($prompt.' '.($rates['source'] ?? ''), $state['connections'])) throw new \DomainException('secret');
            $connection = &$state['connections'][$id];
            if ($billing !== null) $connection['planModels'][$model] = $billing === 'subscription';
            $connection['modelPrompts'] ??= self::modelPrompts($connection);
            foreach ($roles as $role) {
                self::addToRole($connection, $id, $model, $role, $confirmSubscription);
                $connection['preferred'][$role] = $model;
                $rolePrompt = $prompt ?? ($connection['modelPrompts'][$model][$role] ?? '');
                $connection['modelPrompts'][$model][$role] = $rolePrompt;
                $connection['prompt'][$role] = $rolePrompt;
            }
            if ($rates !== null) $connection['rates'][$model] = $rates;
            elseif ($id === 'commandcode') unset($connection['rates'][$model]);
            if ($budget !== null && self::modelBilling($id, $connection, $model) === 'metered') $state['budget'] = $budget;
            $state['assignment'] = bin2hex(random_bytes(8));
        });
    }

    public function saveBudget(int $budget, string $revision): void
    {
        $this->change(static function (array &$state) use ($budget, $revision): void {
            if (!hash_equals($state['assignment'] ?? '', $revision)) throw new \DomainException('changed');
            $state['budget'] = $budget;
            $state['assignment'] = bin2hex(random_bytes(8));
        });
    }

    /** @param list<string> $models */
    public function modelPrices(string $provider, array $models): array
    {
        $state = $this->read(normalizeLegacyPlans: false);
        $row = self::pricingConnection($state, $provider, $models);
        $result = [];
        foreach ($models as $model) {
            $price = self::modelPrice($provider, $row, $model);
            if ($price !== null && !ReportRoundCatalog::validPrice($price)) throw new \DomainException('rates');
            if ($price !== null && self::hasSecret($price['source'], $state['connections'])) throw new \DomainException('secret');
            $result[] = ['model'=>$model, 'price'=>$price];
        }
        return $result;
    }

    /** @param array<string, array> $prices */
    public function saveModelPrices(string $provider, array $prices): void
    {
        if (!$prices) throw new \DomainException('rates');
        foreach ($prices as $price) {
            if (!ReportRoundCatalog::validPrice($price) || $price['input'] === 0 || $price['output'] === 0) throw new \DomainException('rates');
        }
        $models = array_map('strval', array_keys($prices));
        $snapshot = $this->read(normalizeLegacyPlans: false);
        $original = self::pricingConnection($snapshot, $provider, $models);
        $revision = self::assignmentRevision($snapshot, $original);

        $this->change(static function (array &$state) use ($provider, $models, $prices, $revision): bool {
            $row = self::pricingConnection($state, $provider, $models);
            if (!hash_equals(self::assignmentRevision($state, $row), $revision)) throw new \DomainException('changed');
            $current = $row['rates'] ?? [];
            foreach ($prices as $model => $price) {
                if (self::hasSecret($price['source'], $state['connections'])) throw new \DomainException('secret');
                // A new price on a legacy row without explicit roles would grant both roles.
                if (!isset($row['modelRoles']) && !array_key_exists($model, $current)) throw new \DomainException('legacy_roles');
            }
            $updated = array_replace($current, $prices);
            if ($updated === $current) return false;
            $state['connections'][$provider]['rates'] = $updated;
            return true;
        }, normalizeLegacyPlans: false);
    }

    private static function pricingConnection(array $state, string $provider, array $models): array
    {
        $row = $state['connections'][$provider] ?? null;
        if (!$row || (self::PRESETS[$provider]['kind'] ?? null) !== 'api') throw new \DomainException('provider');
        foreach ($models as $model) {
            if (!in_array($model, $row['models'], true)) throw new \DomainException('models');
            if (self::hasSecret($model, $state['connections'])) throw new \DomainException('secret');
        }
        return $row;
    }

    /** Only assigned API models enter report forms. Metered models need a tariff to dispatch. */
    public function extendCatalog(array $base, bool $externalBudget): array
    {
        $state = $this->read();
        if (!$externalBudget && isset($state['budget'])) $base['budgetMicroUsd'] = $state['budget'];
        foreach ($base['profiles'] as $id => &$profile) {
            if (!is_string($profile['connection'] ?? null) || !is_string($profile['model'] ?? null) || !is_array($profile['roles'] ?? null)) continue;
            $connectionId = $profile['connection'];
            $connection = $base['connections'][$connectionId] ?? null;
            if (!is_array($connection) || !isset($connection['protocol'])) continue;
            $key = self::catalogPromptKey((string)$id, $profile['model'], $connectionId, $connection);
            foreach ($state['catalogPrompts'][$key] ?? [] as $role => $text) {
                if (in_array($role, $profile['roles'] ?? [], true)) $profile['prompts'][$role] = $text;
            }
        }
        unset($profile);
        foreach ($this->redact($state['connections']) as $id => $row) {
            if (self::PRESETS[$id]['kind'] !== 'api') continue;
            $modelRoles = self::modelRoles($row, 'api');
            if (!$modelRoles) continue;
            $ref = 'ui-'.$id;
            if (isset($base['connections'][$ref])) throw new \DomainException('Duplicate connection identifier.');
            $base['connections'][$ref] = ['protocol'=>self::PRESETS[$id]['protocol'] ?? 'chat-completions', 'enabled'=>true, 'endpoint'=>self::completionEndpoint($id, $row['endpoint']),
                'credential'=>'setup:'.$id.':'.$row['generation'], 'billing'=>'metered', 'host'=>parse_url($row['endpoint'], PHP_URL_HOST), 'region'=>'unknown', 'parallel'=>1];
            if (isset(self::PRESETS[$id]['tokenField'])) $base['connections'][$ref]['tokenField'] = self::PRESETS[$id]['tokenField'];
            $billingConnections = ['metered'=>$ref];
            $savedPrompts = self::modelPrompts($row);
            foreach ($modelRoles as $model => $roles) {
                $model = (string)$model;
                $profileId = self::profileId($id, $model);
                if (isset($base['profiles'][$profileId])) throw new \DomainException('Duplicate profile identifier.');
                $prompts = array_filter($savedPrompts[$model] ?? [], static fn ($text) => $text !== '');
                $billing = self::modelBilling($id, $row, $model);
                if (!isset($billingConnections[$billing])) {
                    $planRef = $ref.'-plan';
                    if (isset($base['connections'][$planRef])) throw new \DomainException('Duplicate connection identifier.');
                    $base['connections'][$planRef] = array_replace($base['connections'][$ref], ['billing'=>$billing]);
                    $billingConnections[$billing] = $planRef;
                }
                $base['profiles'][$profileId] = ['connection'=>$billingConnections[$billing], 'origin'=>'unknown', 'roles'=>$roles, 'prompts'=>$prompts]
                    + self::reportModel($id, $row, $model);
            }
        }
        return $base;
    }

    public static function googleModelId(string $model): string
    {
        return str_starts_with($model, 'models/') ? substr($model, 7) : $model;
    }

    public static function googleChatPreset(array $connection): ?array
    {
        $preset = self::PRESETS['google'];
        return ($connection['endpoint'] ?? null) === $preset['base'].'/chat/completions' ? $preset : null;
    }

    private static function modelPrice(string $provider, array $row, string $model): mixed
    {
        $price = $row['rates'][$model] ?? null;
        if ($price !== null || $provider !== 'google') return $price;
        $bare = self::googleModelId($model);
        return $row['rates'][$bare === $model ? 'models/'.$bare : $bare] ?? null;
    }

    public static function reportModel(string $provider, array $row, string $model): array
    {
        $profile = ['model'=>$model, 'context'=>self::REPORT_CONTEXT, 'output'=>self::REPORT_OUTPUT, 'price'=>self::modelPrice($provider, $row, $model)];
        if (isset(self::PRESETS[$provider]['reasoningEffort'][$model])) $profile['reasoningEffort'] = self::PRESETS[$provider]['reasoningEffort'][$model];
        return $profile;
    }

    public function benchmarkProfile(string $provider, string $model): ?array
    {
        $preset = self::PRESETS[$provider] ?? [];
        if (($preset['kind'] ?? '') !== 'api' || !isset($preset['base']) || !AiModelImport::validId($model)) return null;
        $state = $this->read();
        $row = $state['connections'][$provider] ?? [];
        $imported = in_array($model, $row['models'] ?? [], true);
        if (!$imported && $provider === 'google') {
            $imported = in_array(self::googleModelId($model), array_map(self::googleModelId(...), $row['models'] ?? []), true);
        }
        if (($row['endpoint'] ?? null) !== $preset['base'] || empty($row['key']) || !$imported
            || self::hasSecret($model, $state['connections'])) return null;
        $profile = self::reportModel($provider, $row, $model);
        if ($profile['price'] !== null && !ReportRoundCatalog::validPrice($profile['price'])) return null;
        return $profile + ['id'=>self::profileId($provider, $model), 'connection'=>[
            'enabled'=>true, 'endpoint'=>self::completionEndpoint($provider, $row['endpoint']),
            'protocol'=>$preset['protocol'] ?? 'chat-completions', 'credential'=>'setup:'.$provider.':'.$row['generation'],
            'billing'=>self::modelBilling($provider, $row, $model), 'tokenField'=>$preset['tokenField'] ?? 'max_completion_tokens',
        ]];
    }

    public static function modelPrompts(array $row): array
    {
        if (isset($row['modelPrompts'])) return $row['modelPrompts'];
        $result = [];
        foreach ($row['preferred'] as $role => $model) $result[$model][$role] = $row['prompt'][$role] ?? '';
        return $result;
    }

    /** A secret reference binds the specific configured account and its immutable destination. */
    public function roundKey(string $reference, string $endpoint): ?string
    {
        $parts = explode(':', $reference);
        if (count($parts) !== 3 || $parts[0] !== 'setup') return null;
        $row = $this->read()['connections'][$parts[1]] ?? null;
        return $row && self::PRESETS[$parts[1]]['kind'] === 'api' && $row['generation'] === $parts[2]
            && self::completionEndpoint($parts[1], $row['endpoint']) === $endpoint ? $row['key'] : null;
    }

    private static function completionEndpoint(string $id, string $base): string
    {
        return $base.((self::PRESETS[$id]['protocol'] ?? '') === AnthropicMessages::PROTOCOL ? '/messages' : '/chat/completions');
    }

    private function read(bool $normalizeLegacyPlans = true): array
    {
        $path = $this->dir.'/connections.json';
        if (!is_file($path)) return ['connections'=>[]];
        if (is_link($this->dir) || is_link($path) || (fileperms($this->dir) & 0077) !== 0 || (fileperms($path) & 0077) !== 0) {
            throw new \RuntimeException('AI setup must be private.');
        }
        $data = json_decode((string)file_get_contents($path), true, 12, JSON_THROW_ON_ERROR);
        if (!is_array($data['connections'] ?? null)) throw new \RuntimeException('Cannot read AI setup.');
        if (!$normalizeLegacyPlans) return $data;
        // Existing models without an explicit plan entry were metered before
        // these presets got a subscription default. Persist on the next edit.
        foreach (['stepfun', 'zaicoding'] as $id) {
            if (!isset($data['connections'][$id])) continue;
            $row = &$data['connections'][$id];
            $row['planModels'] = ($row['planModels'] ?? []) + array_fill_keys($row['models'], false);
            unset($row);
        }
        return $data;
    }

    private function change(callable $operation, bool $normalizeLegacyPlans = true): void
    {
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0700, true) && !is_dir($this->dir)) throw new \RuntimeException('Cannot create AI setup directory.');
        if (is_link($this->dir) || (fileperms($this->dir) & 0077) !== 0) throw new \RuntimeException('AI setup directory must be private.');
        $lock = fopen($this->dir.'/lock', 'c');
        if (!$lock) throw new \RuntimeException('Cannot lock AI setup.');
        try {
            if (!flock($lock, LOCK_EX)) throw new \RuntimeException('Cannot lock AI setup.');
            $state = $this->read($normalizeLegacyPlans);
            if ($operation($state) === false) return;
            $path = $this->dir.'/connections.json';
            $pending = tempnam($this->dir, '.connections-');
            if ($pending === false) throw new \RuntimeException('Cannot stage AI setup.');
            try {
                $bytes = ReportRoundCatalog::json($state);
                if (dirname($pending) !== realpath($this->dir) || !chmod($pending, 0600)
                    || file_put_contents($pending, $bytes) !== strlen($bytes) || !rename($pending, $path)) {
                    throw new \RuntimeException('Cannot persist AI setup.');
                }
            } finally { if (is_file($pending)) unlink($pending); }
        } finally { fclose($lock); }
    }
}
