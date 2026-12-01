<?php

declare(strict_types=1);

namespace App\Service;

/** Trusted operator registry. Only validated, non-secret fields can enter a job receipt. */
final class ReportRoundCatalog
{
    public const SIMULATION = __DIR__.'/../../resources/examples/ai-rounds-simulation.json';
    private const HAIKU_REVIEW_OUTPUT = 6000;

    public function __construct(private readonly ?string $configPath = null, private readonly ?AiConnectionStore $setup = null,
        private readonly string $baseRegistryPath = __DIR__.'/../../config/ai-rounds.json',
        private readonly ?AiModelPromptStore $promptStore = null) {}

    public function budgetEditable(): bool { return !$this->configPath; }

    public static function parseBudget(string $usd): int
    {
        $usd = str_replace(',', '.', trim($usd));
        if (!preg_match('/^(\d{1,6})(?:\.(\d{1,6}))?$/D', $usd, $parts)) throw new \DomainException('budget_amount');
        $budget = (int)$parts[1] * 1000000 + (int)str_pad($parts[2] ?? '', 6, '0');
        if ($budget > 100000000000) throw new \DomainException('budget_amount');
        return $budget;
    }

    public static function parseRate(string $usdPerMillion): int
    {
        $number = str_replace(',', '.', trim($usdPerMillion));
        if (!preg_match('/^(\d{1,6})(?:\.(\d{1,3}))?$/D', $number, $parts)) throw new \DomainException('amount');
        $rate = (int)$parts[1] * 1000 + (int)str_pad($parts[2] ?? '', 3, '0');
        if ($rate > 10000000) throw new \DomainException('amount');
        return $rate;
    }

    public static function validPrice(mixed $price): bool
    {
        if (!is_array($price) || array_diff(array_keys($price), ['source','checked','currency','input','cached','output'])
            || !self::label($price['source'] ?? null, 400) || ($price['currency'] ?? null) !== 'USD'
            || !is_string($price['checked'] ?? null) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $price['checked'])
            || !checkdate((int)substr($price['checked'],5,2), (int)substr($price['checked'],8,2), (int)substr($price['checked'],0,4))) return false;
        foreach (['input','cached','output'] as $rate) if (!self::integer($price[$rate] ?? null, 0, 10000000)) return false;
        return true;
    }

    public function read(): array
    {
        $path = $this->configPath ?: $this->baseRegistryPath;
        if (!str_starts_with($path, '/') || !is_file($path)) self::invalid();
        $raw = @file_get_contents($path, false, null, 0, 65537);
        $data = is_string($raw) && strlen($raw) <= 65536 ? json_decode($raw, true, 12) : null;
        if (!is_array($data) || !self::integer($data['parallel'] ?? null, 1, 8)
            || !self::integer($data['budgetMicroUsd'] ?? null, 0, 100000000000)
            || !is_array($data['connections'] ?? null) || !is_array($data['profiles'] ?? null)) self::invalid();
        if ($this->setup) $data = $this->setup->extendCatalog($data, !$this->budgetEditable());
        $profiles = [];
        $liveLimit = $data['parallel'];
        foreach ($data['connections'] as $id => $c) {
            if (!self::id($id) || !is_array($c) || array_diff(array_keys($c), ['protocol','enabled','endpoint','credential','billing','host','region','parallel','usageCostUsd','tokenField'])
                || (isset($c['tokenField']) && (($c['protocol'] ?? null) !== 'chat-completions' || !in_array($c['tokenField'], ['max_tokens','max_completion_tokens'], true)))
                || (isset($c['usageCostUsd']) && !is_bool($c['usageCostUsd']))
                || !is_bool($c['enabled'] ?? null) || !self::integer($c['parallel'] ?? null, 1, 8)
                || !self::label($c['host'] ?? null) || !self::label($c['region'] ?? null)) self::invalid();
            if (($c['protocol'] ?? null) === 'fake') {
                if (($c['billing'] ?? null) !== 'simulation' || isset($c['endpoint']) || isset($c['credential'])) self::invalid();
            } elseif (in_array($c['protocol'] ?? null, ['chat-completions', AnthropicMessages::PROTOCOL], true)) {
                if (!in_array($c['billing'] ?? '', ['metered','free','subscription'], true)
                    || (!in_array($c['credential'] ?? null, [null, 'AI_ROUND_API_KEY'], true)
                        && !(is_string($c['credential']) && preg_match('/^setup:[a-z]+:[a-f0-9]{16}$/D', $c['credential'])))
                    || !self::endpoint($c['endpoint'] ?? null)) self::invalid();
            } else self::invalid();
        }
        foreach ($data['profiles'] as $id => $p) {
            if (!self::id($id) || !is_array($p) || !is_string($p['connection'] ?? null)
                || !isset($data['connections'][$p['connection']]) || !self::label($p['model'] ?? null)
                || !self::label($p['origin'] ?? null) || !is_array($p['roles'] ?? null) || !$p['roles']
                || array_filter($p['roles'], static fn ($role) => !in_array($role, ['writer','reviewer'], true))
                || !self::integer($p['context'] ?? null, 256, 1000000) || !self::integer($p['output'] ?? null, 32, 16384)
                || $p['output'] >= $p['context']) self::invalid();
            $prompts = $p['prompts'] ?? [];
            if (!is_array($prompts) || array_diff(array_keys($prompts), ['writer','reviewer'])) self::invalid();
            foreach ($prompts as $prompt) if (!is_string($prompt) || mb_strlen($prompt) > 2000) self::invalid();
            $c = $data['connections'][$p['connection']];
            $effort = $p['reasoningEffort'] ?? null;
            if ($effort !== null && ($c['protocol'] !== 'chat-completions' || !in_array($effort, ['low','medium','high'], true))) self::invalid();
            $price = $p['price'] ?? null;
            if ($price !== null && !self::validPrice($price)) self::invalid();
            if ($c['billing'] === 'free' && $price !== null && max($price['input'], $price['cached'], $price['output']) !== 0) self::invalid();
            if (($price !== null || $c['billing'] === 'subscription') && $c['enabled'] && $c['protocol'] !== 'fake') $liveLimit = min($liveLimit, $c['parallel']);
            $profiles[$id] = [
                'id' => $id, 'model' => $p['model'], 'origin' => $p['origin'], 'roles' => array_values($p['roles']),
                'context' => $p['context'], 'output' => $p['output'], 'price' => $price,
                'connectionId' => $p['connection'], 'connection' => $c,
            ];
            if ($prompts) $profiles[$id]['prompts'] = $prompts;
            if ($effort !== null) $profiles[$id]['reasoningEffort'] = $effort;
        }
        if ($this->promptStore !== null) $profiles = $this->promptStore->applyProfiles($profiles);
        return ['profiles' => $profiles, 'parallel' => $data['parallel'], 'liveParallel' => $liveLimit, 'budget' => $data['budgetMicroUsd']];
    }

    /** CLI assignments are report-only routes. Keep them out of the API catalog. */
    public function withCli(array $registry): array
    {
        $registry['profiles'] += $this->cliProfiles();
        return $registry;
    }

    public function cliProfiles(): array
    {
        $profiles = [];
        $connections = $this->promptStore?->connections() ?? $this->setup?->connections() ?? [];
        foreach ($connections as $program => $connection) {
            $preset = AiConnectionStore::PRESETS[$program] ?? [];
            if (($preset['kind'] ?? null) !== 'cli') continue;
            $assignments = AiConnectionStore::modelRoles($connection, 'cli');
            foreach ($connection['models'] as $model) {
                $roles = $assignments[$model] ?? [];
                if (!$roles) continue;
                $id = AiConnectionStore::profileId($program, $model);
                $profile = ['id'=>$id, 'origin'=>$program, 'roles'=>$roles, 'connectionId'=>$program,
                    'connection'=>['protocol'=>'cli', 'host'=>$preset['name'], 'enabled'=>true, 'billing'=>'subscription'],
                    'cliGeneration'=>$connection['generation']] + AiConnectionStore::reportModel($program, $connection, $model);
                foreach ($roles as $role) {
                    $profile['cliPreferred'][$role] = $connection['preferred'][$role] ?? null;
                    $profile['prompts'][$role] = ReportRoundManualHandoff::rolePrompt($connection, $model, $role);
                    if (isset($connection['promptSources'][$model][$role])) {
                        $profile['promptSources'][$role] = $connection['promptSources'][$model][$role];
                    }
                }
                $profiles[$id] = $profile;
            }
        }
        return $profiles;
    }

    /** Allow a local simulation already queued before the demo models moved out of the default catalog to finish. */
    public function queuedProfile(array $registry, array $frozen): ?array
    {
        $profile = $registry['profiles'][$frozen['id']] ?? null;
        if ($profile || $this->configPath || $frozen['connection']['protocol'] !== 'fake'
            || !in_array($frozen['id'], ['dry-run','dry-run-alternative'], true)) return $profile;
        return (new self(self::SIMULATION))->read()['profiles'][$frozen['id']] ?? null;
    }

    public static function outputLimit(array $profile, string $kind): int
    {
        if ($kind === 'review' && $profile['connection']['protocol'] === AnthropicMessages::PROTOCOL
            && $profile['model'] === 'claude-haiku-5-5') {
            return $profile['reviewOutput'] ?? max($profile['output'], self::HAIKU_REVIEW_OUTPUT);
        }
        return $profile['output'];
    }

    public static function availability(array $profile, bool $connectionReady, int $budget, string $kind = 'writer'): string
    {
        if (!$connectionReady) return 'disabled';
        $estimate = self::estimate($profile, $kind);
        if ($estimate === null) return 'missing_price';
        return $estimate > $budget ? 'over_budget' : 'ready';
    }

    /** Conservative allowance in millionths of USD. Paid routes with unknown tariffs cannot reserve. */
    public static function estimate(array $p, string $kind = 'writer'): ?int
    {
        if ($p['connection']['protocol'] === 'fake' || ($p['connection']['billing'] ?? null) === 'subscription') return 0;
        $price = $p['price'];
        if ($price === null) return null;
        $input = $p['context'] - $p['output'];
        $output = self::outputLimit($p, $kind);
        return intdiv($input * max($price['input'], $price['cached']) + $output * $price['output'] + 999, 1000);
    }

    public static function calculated(array $profile, ?array $usage): ?int
    {
        $price = $profile['price'];
        if ($usage === null || $price === null) return null;
        $inputRate = $price['input'];
        if ($usage['cached'] === null && $price['cached'] !== $inputRate) {
            if (DisclosureBudget::provider($profile['connection'] ?? []) !== 'google') return null;
            // Without a cache breakdown, charge the higher prompt rate for all input tokens.
            $inputRate = max($inputRate, $price['cached']);
        }
        $cached = $usage['cached'] ?? 0;
        // completion includes reasoning and prompt includes cache hits for this protocol.
        return intdiv(($usage['input'] - $cached) * $inputRate + $cached * $price['cached'] + $usage['output'] * $price['output'] + 999, 1000);
    }

    public static function json(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private static function endpoint(mixed $value): bool
    {
        if (!self::label($value, 512) || !filter_var($value, FILTER_VALIDATE_URL)) return false;
        $url = parse_url($value);
        return isset($url['host']) && !isset($url['user']) && !isset($url['pass']) && !isset($url['query']) && !isset($url['fragment'])
            && ($url['scheme'] === 'https' || ($url['scheme'] === 'http' && in_array($url['host'], ['127.0.0.1','[::1]','localhost'], true)));
    }

    private static function integer(mixed $value, int $min, int $max): bool { return is_int($value) && $value >= $min && $value <= $max; }
    private static function label(mixed $value, int $max = 160): bool { return is_string($value) && trim($value) !== '' && strlen($value) <= $max && !preg_match('/[\x00-\x1f\x7f]/', $value); }
    private static function id(mixed $value): bool { return is_string($value) && (bool)preg_match('/^[a-z][a-z0-9_-]{0,63}$/D', $value); }
    private static function invalid(): never { throw new \DomainException('Invalid report-round registry. Check the server configuration.'); }
}
