<?php

declare(strict_types=1);

namespace App\Service;

use Doctrine\DBAL\Connection;

final class AiModelPromptStore
{
    public const SOURCE = 'db_addendum';

    public function __construct(private readonly Connection $db, private readonly AiConnectionStore $setup) {}

    public function available(): bool
    {
        return (bool) $this->db->fetchOne("SELECT 1 FROM sqlite_master WHERE name='ai_model_prompt_revision' AND type='table'");
    }

    private function latest(): array
    {
        if (!$this->available()) return [];
        $rows = $this->db->fetchAllAssociative('SELECT scope, role, revision, prompt FROM ai_model_prompt_revision AS p
            WHERE revision = (SELECT MAX(revision) FROM ai_model_prompt_revision WHERE scope=p.scope AND role=p.role)
            ORDER BY scope, role');
        $latest = [];
        foreach ($rows as $row) {
            $latest[$row['scope']][$row['role']] = ['revision'=>(int) $row['revision'], 'prompt'=>$row['prompt']];
        }
        return $latest;
    }

    private static function modelScope(string $provider, string $endpoint, string $model): string
    {
        return hash('sha256', ReportRoundCatalog::json(['connection', $provider, $endpoint, $model]));
    }

    private static function profileScope(array $profile): string
    {
        $connection = $profile['connection'];
        if (preg_match('/^setup:([a-z]+):[a-f0-9]{16}$/D', $connection['credential'] ?? '', $match)
            && $profile['id'] === AiConnectionStore::profileId($match[1], $profile['model'])) {
            $suffix = $connection['protocol'] === AnthropicMessages::PROTOCOL ? '/messages' : '/chat/completions';
            if (str_ends_with($connection['endpoint'], $suffix)) {
                return self::modelScope($match[1], substr($connection['endpoint'], 0, -strlen($suffix)), $profile['model']);
            }
        }
        return AiConnectionStore::catalogPromptKey($profile['id'], $profile['model'], $profile['connectionId'], $connection);
    }

    public function applyProfiles(array $profiles): array
    {
        $latest = $this->latest();
        foreach ($profiles as &$profile) {
            $scope = self::profileScope($profile);
            $entries = array_intersect_key($latest[$scope] ?? [], array_fill_keys($profile['roles'], true));
            if ($entries) {
                $profile['prompts'] = array_map(static fn (array $entry): string => $entry['prompt'], $entries)
                    + ($profile['prompts'] ?? []);
                $profile['promptSources'] = self::sources($scope, $entries);
            }
        }
        return $profiles;
    }

    public function connections(?array $rows = null): array
    {
        $rows ??= $this->setup->connections();
        $latest = $this->latest();
        foreach ($rows as $provider => &$row) {
            foreach ($row['models'] as $model) {
                $scope = self::modelScope($provider, $row['endpoint'], $model);
                $entries = $latest[$scope] ?? [];
                if (!$entries) continue;
                $row['modelPrompts'] ??= AiConnectionStore::modelPrompts($row);
                $row['modelPrompts'][$model] = array_map(static fn (array $entry): string => $entry['prompt'], $entries)
                    + ($row['modelPrompts'][$model] ?? []);
                $row['promptSources'][$model] = self::sources($scope, $entries);
                foreach ($row['preferred'] as $role => $preferred) {
                    if ($preferred === $model && isset($entries[$role])) $row['prompt'][$role] = $entries[$role]['prompt'];
                }
            }
        }
        return $rows;
    }

    public static function editorRevision(string $assignment, ?array $source): string
    {
        return $source === null ? $assignment : hash('sha256', ReportRoundCatalog::json([$assignment, $source]));
    }

    public function saveModelPrompt(string $provider, string $model, string $role, string $prompt, string $revision,
        bool $onlyIfEmpty = false): void
    {
        if (!$this->available()) {
            if ($onlyIfEmpty) throw new \DomainException('storage');
            $this->setup->saveModelPrompt($provider, $model, $role, $prompt, $revision);
            return;
        }
        $this->write(function () use ($provider, $model, $role, $prompt, $revision, $onlyIfEmpty): void {
            $row = $this->setup->connections()[$provider] ?? null;
            if (!$row || !in_array($role, AiConnectionStore::modelRoles($row, AiConnectionStore::PRESETS[$provider]['kind'])[$model] ?? [], true)) {
                throw new \DomainException('changed');
            }
            $scope = self::modelScope($provider, $row['endpoint'], $model);
            $entry = $this->entry($scope, $role);
            $source = $entry === null ? null : self::sources($scope, [$role=>$entry])[$role];
            if (!hash_equals(self::editorRevision($row['assignmentRevision'], $source), $revision)) throw new \DomainException('changed');
            $fallback = AiConnectionStore::modelPrompts($row)[$model][$role] ?? '';
            $this->append($scope, $role, $prompt, $fallback, $onlyIfEmpty);
        });
    }

    public function saveCatalogPrompt(array $profile, string $role, string $prompt, string $assignment,
        bool $onlyIfEmpty = false): void
    {
        if (!in_array($role, $profile['roles'], true)) throw new \DomainException('profile');
        $scope = self::profileScope($profile);
        if (!$this->available()) {
            if ($onlyIfEmpty) throw new \DomainException('storage');
            $this->setup->saveCatalogPrompt($scope, $role, $prompt, $assignment);
            return;
        }
        $this->write(function () use ($scope, $profile, $role, $prompt, $assignment, $onlyIfEmpty): void {
            $entry = $this->entry($scope, $role);
            if (!hash_equals($this->setup->catalogPromptRevision(), $assignment)
                || ($entry['revision'] ?? null) !== ($profile['promptSources'][$role]['revision'] ?? null)) {
                throw new \DomainException('changed');
            }
            $this->append($scope, $role, $prompt, $profile['prompts'][$role] ?? '', $onlyIfEmpty);
        });
    }

    public static function wizardRevision(array $row): string
    {
        $assignment = $row['assignmentRevision'];
        return empty($row['promptSources']) ? $assignment : hash('sha256', ReportRoundCatalog::json([$assignment, $row['promptSources']]));
    }

    public function assign(string $provider, string $model, array $roles, ?string $prompt, ?array $rates, ?int $budget,
        string $generation, string $revision, ?string $billing, bool $confirmSubscription = false): void
    {
        if (!$this->available()) {
            $this->setup->assign($provider, $model, $roles, $prompt, $rates, $budget, $generation, $revision, $billing, $confirmSubscription);
            return;
        }
        $this->write(function () use ($provider, $model, $roles, $prompt, $rates, $budget, $generation, $revision, $billing, $confirmSubscription): void {
            $rows = $this->setup->connections();
            $row = $this->connections($rows)[$provider] ?? null;
            if (!$row || !hash_equals(self::wizardRevision($row), $revision)) throw new \DomainException('changed');
            if ($prompt !== null) {
                $scope = self::modelScope($provider, $row['endpoint'], $model);
                $fallbacks = AiConnectionStore::modelPrompts($rows[$provider])[$model] ?? [];
                foreach (array_intersect(['writer', 'reviewer'], $roles) as $role) {
                    $this->append($scope, $role, $prompt, $fallbacks[$role] ?? '');
                }
            }
            $this->setup->assign($provider, $model, $roles, null, $rates, $budget, $generation, $row['assignmentRevision'], $billing, $confirmSubscription);
        });
    }

    private static function styleScope(string $language): string
    {
        return hash('sha256', 'style_suggestion:'.$language);
    }

    public function styleSuggestions(string $role): array
    {
        $latest = $this->latest();
        $examples = [];
        foreach (['de', 'en'] as $language) {
            $prompt = $latest[self::styleScope($language)][$role]['prompt'] ?? '';
            if ($prompt !== '') $examples[$language] = $prompt;
        }
        return $examples;
    }

    public function seedStyleSuggestions(array $suggestions): void
    {
        $this->write(function () use ($suggestions): void {
            foreach ($suggestions as $role => $languages) {
                foreach ($languages as $language => $prompt) {
                    $this->append(self::styleScope($language), $role, $prompt, '', true);
                }
            }
        });
    }

    private function write(callable $change): void
    {
        $this->db->transactional(function () use ($change): void {
            // Serialize the check and append even if two requests read the same editor revision.
            $this->db->executeStatement('UPDATE ai_model_prompt_revision SET revision=revision WHERE 0');
            $change();
        });
    }

    private function entry(string $scope, string $role): ?array
    {
        $entry = $this->db->fetchAssociative('SELECT revision, prompt FROM ai_model_prompt_revision
            WHERE scope=? AND role=? ORDER BY revision DESC LIMIT 1', [$scope, $role]);
        return $entry ? ['revision'=>(int) $entry['revision'], 'prompt'=>$entry['prompt']] : null;
    }

    public static function validatePrompt(#[\SensitiveParameter] string $prompt): void
    {
        if (mb_strlen($prompt) > 2000 || !mb_check_encoding($prompt, 'UTF-8') || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $prompt)) {
            throw new \DomainException('prompt');
        }
    }

    private function append(string $scope, string $role, string $prompt, string $fallback, bool $onlyIfEmpty = false): void
    {
        self::validatePrompt($prompt);
        if ($this->setup->containsKey($prompt)) throw new \DomainException('secret');
        $entry = $this->entry($scope, $role);
        $current = $entry['prompt'] ?? $fallback;
        if ($prompt === $current || ($onlyIfEmpty && trim($current) !== '')) return;
        $this->db->insert('ai_model_prompt_revision', ['scope'=>$scope, 'role'=>$role,
            'revision'=>($entry['revision'] ?? 0) + 1, 'prompt'=>$prompt]);
    }

    private static function sources(string $scope, array $entries): array
    {
        return array_map(static fn (array $entry): array => [
            'source'=>self::SOURCE, 'scope'=>$scope, 'revision'=>$entry['revision'],
        ], $entries);
    }
}
