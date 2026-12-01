<?php

declare(strict_types=1);

namespace App\Service;

use Doctrine\DBAL\{ArrayParameterType, Connection};

final class ModelRouteOverview
{
    public const PATH = '/ai/models';
    private const ROLES = ['writer', 'reviewer'];
    public const TASK_SETTINGS = ['writer'=>'ai.round.writer', 'writer_sql'=>'ai.round.writer_sql', 'reviewer'=>'ai.round.reviewer',
        'contact'=>OpenAiWebContactProvider::SETTING, 'operator_bundle'=>OperatorBundleAssessment::ROUTE,
        'contact_choice'=>ContactSelection::ROUTE, 'cribrum'=>FindingAnalysisSuggestion::SETTING];
    private const LABELS = ['writer'=>'Writer XSS', 'writer_sql'=>'Writer SQL', 'reviewer'=>'Reviewer', 'contact'=>'Websuche',
        'contact_choice'=>'contact_choice.title', 'operator_bundle'=>'operator_bundle.route_title', 'cribrum'=>'Cribrum-Auswertung'];
    public const PILOT_MODELS = [
        'writer'=>['openai','gpt-6.2-sol'],
        'writer_sql'=>['zaicoding','glm-5.4'],
        'reviewer'=>['anthropic','claude-opus-5-5'],
        'contact'=>['anthropic',AnthropicWebContactProvider::MODEL],
    ];
    private const CATALOG_PAGE_SIZE = 20;

    public function __construct(
        private readonly AiConnectionStore $store,
        private readonly ReportRoundCatalog $catalog,
        private readonly ReportRoundAdapter $adapter,
        private readonly AiPlanQuota $quota,
        private readonly OpenAiWebContactProvider $web,
        private readonly HunterContactProvider $hunter,
        private readonly Connection $db,
        private readonly FindingAnalysisSuggestion $findingAnalysisSuggestion,
        private readonly CommandCodeBudget $commandCodeBudget,
        private readonly DisclosureBudget $budgets,
        private readonly ContactSelection $contactSelection,
        private readonly OperatorBundleAssessment $bundleAssessment,
        private readonly StageMcpRoutes $mcpRoutes,
    ) {}

    public function configuration(): array
    {
        $connections = $this->store->connections();
        $registry = $this->catalog->read();
        // Read persisted defaults so another tab's edits participate in the revision.
        $storedDefaults = $this->db->fetchAllKeyValue('SELECT id, value FROM setting WHERE id IN (?) ORDER BY id',
            [[...array_values(self::TASK_SETTINGS), 'ai.manual.writer', 'ai.manual.reviewer']], [ArrayParameterType::STRING]);
        foreach (self::ROLES as $role) {
            $default = $storedDefaults['ai.round.'.$role] ?? '';
            $manualDefault = $storedDefaults['ai.manual.'.$role] ?? '';
            $defaults[$role] = trim($default) === '' ? 'dry-run' : $default;
            $manualDefaults[$role] = trim($manualDefault) === '' ? '' : $manualDefault;
        }

        $taskDefaults = ['writer_sql'=>$storedDefaults[self::TASK_SETTINGS['writer_sql']] ?? '',
            'contact'=>$storedDefaults[self::TASK_SETTINGS['contact']] ?? ''];
        $cribrumProfile = $storedDefaults[self::TASK_SETTINGS['cribrum']] ?? '';
        $cribrumSettings = $this->findingAnalysisSuggestion->settings();
        $contactChoiceSettings = $this->contactSelection->settings();
        $operatorBundleSettings = $this->bundleAssessment->settings();
        $assignmentRevision = $this->store->catalogPromptRevision();
        $revision = hash('sha256', ReportRoundCatalog::json([
            $assignmentRevision, array_column($connections, 'assignmentRevision'), array_column($connections, 'models'),
            $registry, $storedDefaults, $cribrumSettings, $contactChoiceSettings, $operatorBundleSettings,
        ]));
        $models = $profiles = $assignedModels = $manual = [];
        $commandCodeRemaining = isset($connections['commandcode']) ? $this->commandCodeBudget->remaining() : null;
        foreach ($connections as $provider => $row) {
            $preset = AiConnectionStore::PRESETS[$provider];
            $kind = $preset['kind'];
            if ($kind === 'contact') continue;
            $modelRoles = AiConnectionStore::modelRoles($row, $kind);
            foreach ($row['models'] as $model) {
                $id = AiConnectionStore::profileId($provider, $model);
                $roles = $modelRoles[$model] ?? [];
                $source = ['provider'=>$provider, 'model'=>$model, 'roles'=>$roles, 'revision'=>$row['assignmentRevision']];
                foreach ($roles as $role) {
                    $assignedModels[$role][$id] = $source;
                    if ($kind === 'cli') $manual[$role][$id] = $source;
                }
                $billing = $kind === 'cli' ? 'cli' : AiConnectionStore::modelBilling($provider, $row, $model);
                $profile = $registry['profiles'][$id] ?? (AiConnectionStore::reportModel($provider, $row, $model)
                    + ['connection'=>['protocol'=>$preset['protocol'] ?? 'chat-completions', 'billing'=>$billing]]);
                $availability = ReportRoundCatalog::availability($profile, true, $registry['budget']);
                $models[$id] = $source + [
                    'id'=>$id, 'providerName'=>$preset['name'], 'billing'=>$billing, 'price'=>$profile['price'],
                    'catalogPrice'=>$row['catalogRates'][$model] ?? null,
                    'family'=>self::family($model),
                    'availability'=>match (true) {
                        $kind === 'cli' => 'ready',
                        !$row['hasKey'] => 'missing_key',
                        $provider === 'commandcode' && $availability === 'ready'
                            && ReportRoundCatalog::estimate($profile) > $commandCodeRemaining => 'provider_budget',
                        in_array($provider, ['openai','anthropic'], true) && $availability === 'ready'
                            && $this->budgets->providerBlocked($provider, ReportRoundCatalog::estimate($profile)) => 'provider_budget',
                        default => $availability,
                    },
                ];
            }
        }

        foreach ($registry['profiles'] as $id => $profile) {
            $connection = $profile['connection'];
            $profiles[$id] = $models[$id] ?? [
                'id'=>$id, 'model'=>$profile['model'], 'provider'=>null, 'providerName'=>$connection['host'],
                'billing'=>$connection['billing'], 'price'=>$profile['price'], 'catalogPrice'=>null,
                'roles'=>$profile['roles'], 'family'=>self::family($profile['model']),
                'availability'=>!$connection['enabled'] ? 'disabled' : ($this->adapter->ready($profile)
                    ? ReportRoundCatalog::availability($profile, true, $registry['budget']) : 'missing_key'),
            ];
        }
        $cribrumChoices = array_intersect_key($profiles, $this->findingAnalysisSuggestion->choices($registry));
        $contactChoices = array_intersect_key($profiles, $this->contactSelection->choices($registry));
        $operatorBundleChoices = array_intersect_key($profiles, $this->bundleAssessment->choices($registry));
        $webChoices = $this->web->choices();
        if ($this->mcpRoutes->available()) {
            foreach (array_intersect_key($models, $this->catalog->cliProfiles()) as $id=>$model) {
                $model['providerName'] .= ' · MCP worker';
                $webChoices[$id] = $model + ['reservation'=>0];
                $contactChoices[$id] = $model;
                if (in_array('reviewer', $model['roles'], true)) $cribrumChoices[$id] = $model;
            }
        }
        $budgetLimits = [];
        foreach (DisclosureBudget::DEFAULTS as $key=>$_) $budgetLimits[$key] = $this->budgets->limit($key);
        return compact('connections', 'models', 'profiles', 'registry', 'defaults', 'manualDefaults', 'storedDefaults', 'assignmentRevision', 'revision',
            'assignedModels', 'manual', 'cribrumProfile', 'cribrumChoices', 'cribrumSettings', 'taskDefaults', 'webChoices',
            'contactChoiceSettings', 'contactChoices', 'operatorBundleSettings', 'operatorBundleChoices', 'budgetLimits');
    }

    public function matrix(array $config): array
    {
        $connections = $config['connections'];
        $rows = [];
        foreach (['writer', 'writer_sql', 'reviewer'] as $task) {
            $role = $task === 'writer_sql' ? 'writer' : $task;
            $selected = $config['taskDefaults'][$task] ?? $config['defaults'][$task];
            $model = $config['profiles'][$selected] ?? null;
            if (!in_array($role, $model['roles'] ?? [], true)) $model = null;
            $manual = $config['manual'][$role][$config['manualDefaults'][$role]] ?? null;
            if ($manual) $manual = $config['models'][$config['manualDefaults'][$role]] ?? null;

            $reasons = $warnings = [];
            $quota = $model ? $this->modelQuota($model, $connections) : [];
            if (!$model) $reasons[] = 'Kein Standardmodell konfiguriert.';
            else {
                if ($model['availability'] !== 'ready') $reasons[] = self::availabilityReason($model['availability'], $model['provider']);
                if ($model['billing'] === 'metered' && $model['price'] === null && $model['availability'] !== 'missing_price') {
                    $reasons[] = 'Preis fehlt';
                }
            }
            if (!empty($quota['inactive'])) $reasons[] = 'NanoGPT-Abo inaktiv';
            if (isset($quota['percent']) && $quota['percent'] < 15) {
                $warnings[] = $model['provider'] === 'commandcode' ? 'Weniger als 15 % Anbieter-Kontingent übrig.' : 'Weniger als 15 % Abo-Kontingent übrig.';
            }
            if ($role === 'reviewer' && $model) {
                $overlap = $this->writerOverlap($model, $rows['writer']['model'], $config['profiles']);
                $sqlOverlap = $this->writerOverlap($model, $rows['writer_sql']['model'], []);
                if ($overlap ?? $sqlOverlap) $warnings[] = $sqlOverlap ?? $overlap;
            }

            $rows[$task] = $this->row($task, $model, $reasons ? 'blocked' : ($warnings ? 'warning' : 'ready'),
                [...$reasons, ...$warnings], $quota, $manual);
        }
        $web = $config['webChoices'][$config['taskDefaults']['contact']] ?? null;
        $webBlocked = $web !== null && $web['billing'] !== 'cli' && $this->budgets->providerBlocked($web['provider'], $web['reservation']);
        $rows['contact'] = $this->row('contact', $web, $web && !$webBlocked ? 'ready' : 'blocked',
            $webBlocked ? [self::availabilityReason('provider_budget', $web['provider'])] : ($web ? [] : ['Nicht konfiguriert']));
        $selected = $config['contactChoiceSettings']['profile'];
        $choice = $config['contactChoices'][$selected] ?? null;
        $rows['contact_choice'] = $this->row('contact_choice', $choice, $choice ? 'ready' : 'blocked',
            $choice ? [] : [$selected === '' ? 'Nicht konfiguriert' : 'stages.route_contact_choice'],
            $choice ? $this->modelQuota($choice, $connections) : []);
        $selected = $config['operatorBundleSettings']['profile'];
        $bundle = $config['operatorBundleChoices'][$selected] ?? null;
        $bundleReasons = match (true) {
            $selected === '' => ['Nicht konfiguriert'],
            $bundle === null => ['operator_bundle.issue_route'],
            $bundle['availability'] !== 'ready' => [self::availabilityReason($bundle['availability'], $bundle['provider'])],
            default => [],
        };
        $rows['operator_bundle'] = $this->row('operator_bundle', $bundle, $bundleReasons ? 'blocked' : 'ready',
            $bundleReasons, $bundle ? $this->modelQuota($bundle, $connections) : []);
        $cribrum = $config['cribrumChoices'][$config['cribrumProfile']] ?? $config['profiles'][$config['cribrumProfile']] ?? null;
        $cribrumReady = isset($config['cribrumChoices'][$config['cribrumProfile']]);
        $reason = $config['cribrumProfile'] === '' ? 'Nicht konfiguriert' : 'Die Route für Cribrum-Auswertung ist nicht verfügbar.';
        $rows['cribrum'] = $this->row('cribrum', $cribrum, $cribrumReady ? 'ready' : 'blocked', $cribrumReady ? [] : [$reason],
            $cribrum ? $this->modelQuota($cribrum, $connections) : []);
        return $rows;
    }

    private function writerOverlap(array $reviewer, ?array $default, array $profiles): ?string
    {
        if ($default && self::shortModel($reviewer['model']) === self::shortModel($default['model'])) {
            return 'Reviewer und Standard-Writer nutzen dasselbe Modell.';
        }
        if ($default && $reviewer['family'] !== null && $reviewer['family'] === $default['family']) {
            return 'Reviewer und Standard-Writer nutzen dieselbe Modellfamilie.';
        }
        $sameFamily = false;
        foreach ($profiles as $writer) {
            if (!in_array('writer', $writer['roles'], true) || $writer['availability'] !== 'ready') continue;
            if (self::shortModel($reviewer['model']) === self::shortModel($writer['model'])) {
                return 'Der Reviewer nutzt dasselbe Modell wie ein weiterer Writer.';
            }
            $sameFamily = $sameFamily || ($reviewer['family'] !== null && $reviewer['family'] === $writer['family']);
        }
        return $sameFamily ? 'Der Reviewer nutzt dieselbe Modellfamilie wie ein weiterer Writer.' : null;
    }

    public static function unavailableMatrix(): array
    {
        $rows = [];
        foreach (self::LABELS as $role=>$label) {
            $rows[$role] = ['label'=>$label, 'model'=>null, 'manual'=>null, 'status'=>'blocked', 'quota'=>[],
                'reasons'=>[$role === 'cribrum' ? 'Nicht konfiguriert' : 'Die Modellkonfiguration konnte nicht geladen werden.']];
        }
        return $rows;
    }

    private function row(string $role, ?array $model, string $status, array $reasons, array $quota = [], ?array $manual = null): array
    {
        return ['label'=>self::LABELS[$role]] + compact('model', 'status', 'reasons', 'quota', 'manual');
    }

    public static function availabilityReason(string $reason, ?string $provider = null): string
    {
        return match ($reason) {
            'missing_price' => 'Preis fehlt',
            'over_budget' => 'Budget zu niedrig',
            'provider_budget' => $provider === 'commandcode' ? 'Command-Code-Budget ausgeschöpft' : 'Anbieterbudget ausgeschöpft',
            'disabled' => 'Verbindung deaktiviert.',
            default => 'API-Schlüssel fehlt.',
        };
    }

    private function modelQuota(array $model, array $connections): array
    {
        $provider = $model['provider'];
        if (($model['billing'] !== 'subscription' && $provider !== 'commandcode') || !isset(AiPlanQuota::ENDPOINTS[$provider], $connections[$provider])) return [];
        $row = $connections[$provider];
        if ($provider === 'nanogpt' && empty($row['hasManagementToken'])) return ['missingToken'=>true];
        try {
            $snapshot = $this->quota->snapshot($provider, $row['generation']);
        } catch (\JsonException|\TypeError) {
            return [];
        }
        $result = ['time'=>$snapshot['time'] ?? null, 'inactive'=>($snapshot['state'] ?? '') === 'inactive',
            'available'=>$provider === 'commandcode'];
        foreach ($snapshot['windows'] ?? [] as $window) {
            if (($window['unit'] ?? '') === 'images' || !empty($window['unknown'])) continue;
            if (isset($window['model']) && $window['model'] !== $model['model']) continue;
            $percent = $window['percent'] ?? null;
            $left = $window['left'] ?? null;
            if ($left === null && is_numeric($window['max'] ?? null) && is_numeric($window['used'] ?? null)) {
                $left = max(0, $window['max'] - $window['used']);
            }
            if ($percent === null && is_numeric($left) && isset($window['max'])) {
                $percent = $window['max'] > 0 ? 100 * $left / $window['max'] : 0;
            }
            if (is_numeric($percent) && (!isset($result['percent']) || $percent < $result['percent'])) {
                $result['percent'] = max(0, min(100, (float)$percent));
                $result['window'] = $window['window'];
            } elseif ($left !== null && !isset($result['left'])) {
                $result['left'] = $left;
                $result['unit'] = $window['unit'] ?? null;
            }
        }
        return $result;
    }

    public static function writerTask(array $components): ?string
    {
        if (array_intersect($components, ['sql_error_observation','sqli_suspected','sqli_confirmed','sql_error_confirmed'])) return 'writer_sql';
        return in_array('xss_confirmed', $components, true) ? 'writer' : null;
    }

    public function pilotRecommendation(array $config): array
    {
        $proposal = [];
        foreach (self::PILOT_MODELS as $task=>[$provider,$model]) {
            $id = AiConnectionStore::profileId($provider, $model);
            $choice = $task === 'contact' ? ($config['webChoices'][$provider.':'.$model] ?? null) : ($config['models'][$id] ?? null);
            $proposal[$task] = $choice && ($choice['availability'] ?? 'ready') === 'ready' ? $choice : null;
        }
        return $proposal;
    }

    public function recommendation(array $config): array
    {
        $writerOptions = array_filter($config['models'] + $config['profiles'], static fn (array $model): bool =>
            $model['billing'] !== 'cli' && $model['billing'] !== 'simulation' && self::shortModel($model['model']) === 'gpt-6.2-sol'
            && ($model['provider'] !== null || in_array('writer', $model['roles'], true)));
        $reviewOptions = array_filter($config['models'], static fn (array $model): bool =>
            $model['provider'] === 'nanogpt' && $model['family'] === 'GLM' && $model['billing'] === 'subscription');
        $writer = $this->preferredRecommendation($writerOptions, $config['defaults']['writer']);
        $reviewer = $this->preferredRecommendation($reviewOptions, $config['defaults']['reviewer']);
        $reasons = [];
        foreach (['writer'=>$writer, 'reviewer'=>$reviewer] as $role=>$model) {
            if (!$model) {
                $reasons[] = ['message'=>$role === 'writer' ? 'gpt-6.2-sol ist noch nicht importiert.' : 'Importiere ein GLM-Modell aus dem NanoGPT-Abo.', 'params'=>[]];
            } elseif ($model['availability'] !== 'ready') {
                $reasons[] = ['message'=>'{model} bei {provider} · {reason}', 'params'=>[
                    'model'=>$model['model'], 'provider'=>$model['providerName'], 'reason'=>self::availabilityReason($model['availability']),
                ]];
            }
        }
        if ($reviewer && !empty($this->modelQuota($reviewer, $config['connections'])['inactive'])) {
            $reasons[] = ['message'=>'NanoGPT-Abo inaktiv', 'params'=>[]];
        }
        return compact('writer', 'reviewer', 'reasons');
    }

    private function preferredRecommendation(array $options, string $default): ?array
    {
        uasort($options, static fn (array $a, array $b): int =>
            [$a['availability'] !== 'ready', $a['id'] !== $default, $a['model'], $a['providerName']]
            <=> [$b['availability'] !== 'ready', $b['id'] !== $default, $b['model'], $b['providerName']]);
        return reset($options) ?: null;
    }

    public function defaultChoices(array $config, string $task, string $query = ''): array
    {
        $role = $task === 'writer_sql' ? 'writer' : $task;
        return array_filter($config['models'] + $config['profiles'], static fn (array $model): bool =>
            ($task !== 'writer_sql' || $model['billing'] !== 'cli')
            && (self::canSelectDefault($model, $task) || in_array($role, $model['roles'], true))
            && self::matchesSearch($model, $query));
    }

    public static function canSelectDefault(array $model, string $task): bool
    {
        $role = $task === 'writer_sql' ? 'writer' : $task;
        $allowed = $task === 'writer_sql' ? ['ready', 'provider_budget'] : ['ready'];
        return in_array($model['availability'], $allowed, true)
            && ($task !== 'writer_sql' || $model['billing'] !== 'cli')
            && ($model['provider'] !== null || in_array($role, $model['roles'], true));
    }

    private static function matchesSearch(array $model, string $query): bool
    {
        return $query === '' || mb_stripos($model['model'].' '.$model['family'].' '.$model['providerName'], $query) !== false;
    }

    public function catalogPage(array $config, string $query, bool $subscriptionOnly, string $provider, int $page): array
    {
        $groups = [];
        foreach ($config['models'] + $config['profiles'] as $model) {
            if ($provider !== '' && $model['provider'] !== $provider) continue;
            if ($subscriptionOnly && $model['billing'] !== 'subscription') continue;
            if (!self::matchesSearch($model, $query)) continue;
            $groups[$model['provider'] ?? 'server'][] = $model;
        }

        uksort($groups, static fn (string $a, string $b): int =>
            [empty($config['connections'][$a]['hasKey']), $a === 'server', $a] <=> [empty($config['connections'][$b]['hasKey']), $b === 'server', $b]);
        foreach ($groups as $id=>&$models) {
            $count = count($models);
            $last = (int)ceil($count / self::CATALOG_PAGE_SIZE);
            $current = $provider === $id ? min($last, $page) : 1;
            $models = ['count'=>$count, 'page'=>$current, 'last'=>$last,
                'models'=>array_slice($models, ($current - 1) * self::CATALOG_PAGE_SIZE, self::CATALOG_PAGE_SIZE)];
        }
        return $groups;
    }

    public function providers(array $connections): array
    {
        $groups = [];
        foreach (AiConnectionStore::availablePresets($connections) as $id=>$preset) {
            $row = $connections[$id] ?? null;
            $ready = match ($id) {
                'hunter' => $this->hunter->configured(),
                'openai' => $this->web->openAiConfigured(),
                default => $preset['kind'] === 'cli' ? $row !== null : !empty($row['hasKey']),
            };
            $step = !$row || $preset['kind'] === 'contact' ? 'connect' : (empty($row['models']) ? 'models' : 'assign');
            $groups[$preset['kind']][$id] = ['name'=>$preset['name'], 'ready'=>$ready, 'step'=>$step];
        }
        return $groups;
    }

    private static function shortModel(string $model): string
    {
        return strtolower(substr(strrchr('/'.$model, '/'), 1));
    }

    public static function family(string $model): ?string
    {
        $families = [
            'gpt'=>'GPT', 'glm'=>'GLM', 'kimi'=>'Kimi', 'claude'=>'Claude', 'gemini'=>'Gemini', 'qwen'=>'Qwen',
            'deepseek'=>'DeepSeek', 'llama'=>'Llama', 'mistral'=>'Mistral', 'mixtral'=>'Mixtral', 'minimax'=>'MiniMax',
            'step'=>'StepFun', 'grok'=>'Grok', 'mimo'=>'MiMo', 'o[134]'=>'OpenAI o',
        ];
        $pattern = '/^('.implode('|', array_keys($families)).')(?=[-_.:\\d]|$)/';
        if (!preg_match($pattern, self::shortModel($model), $match)) return null;
        return $families[$match[1]] ?? $families['o[134]'];
    }
}
