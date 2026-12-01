<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Finding;
use Doctrine\DBAL\Connection;
use Symfony\Component\Uid\Uuid;

final class FindingAnalysisSuggestion
{
    private const RETRY_INSTRUCTION = ' Return only valid JSON matching the requested structure, evidence spans, and allowed values.';

    public const SETTING = 'ai.round.cribrum';
    public const COST_SETTING = 'ai.cribrum.cost_microusd';
    public const ERROR_LEAD_COST_SETTING = 'ai.cribrum.error_lead_cost_microusd';
    public const DEFAULT_ERROR_LEAD_COST = 10000;
    /** Output tokens and seconds for an included-plan error lead; below the queue's 300 s dispatch lease. */
    public const ERROR_LEAD_INCLUDED_OUTPUT = 8192;
    public const ERROR_LEAD_INCLUDED_TIMEOUT = ReportRoundAdapter::SLOW_REASONING_TIMEOUT;
    /** Request bytes one error-lead review may send; larger responses are cut to windows around the diagnostics. */
    public const ERROR_LEAD_CONTEXT_SETTING = 'ai.cribrum.error_lead_context_bytes';
    public const DEFAULT_ERROR_LEAD_CONTEXT = 65536;
    public const MIN_ERROR_LEAD_CONTEXT = 4096;
    public const MAX_ERROR_LEAD_CONTEXT = 262144;
    /**
     * Documented context windows (tokens) of models whose registry profile keeps the generic report size.
     * Two bytes per token keep markup-heavy JSON below the window.
     */
    public const ROUTE_WINDOW_TOKENS = ['glm-5' => 128000];
    public const EXCERPT_SETTING = 'ai.cribrum.excerpt_bytes';
    public const DEFAULT_COST = 50000;
    public const MAX_COST = 2000000;
    public const DEFAULT_EXCERPT = 8192;
    public const MAX_EXCERPT = 65536;

    public function __construct(
        private readonly Connection $db,
        private readonly ReportRoundCatalog $catalog,
        private readonly ReportRoundAdapter $adapter,
        private readonly DisclosureBudget $budgets,
        private readonly FindingAnalysisObservation $observations,
        private readonly FindingAnalysisStore $analyses,
    ) {}

    public function selection(): string
    {
        return (string) $this->db->fetchOne('SELECT value FROM setting WHERE id = ?', [self::SETTING]);
    }

    public function settings(): array
    {
        $settings = $this->db->fetchAllKeyValue('SELECT id, value FROM setting WHERE id IN (?, ?, ?, ?)', [self::COST_SETTING, self::EXCERPT_SETTING, self::ERROR_LEAD_COST_SETTING, self::ERROR_LEAD_CONTEXT_SETTING]);
        return [
            'cost' => max(0, min(self::MAX_COST, (int)($settings[self::COST_SETTING] ?? self::DEFAULT_COST))),
            'errorLeadCost' => max(0, min(self::MAX_COST, (int)($settings[self::ERROR_LEAD_COST_SETTING] ?? self::DEFAULT_ERROR_LEAD_COST))),
            'errorLeadContext' => max(self::MIN_ERROR_LEAD_CONTEXT, min(self::MAX_ERROR_LEAD_CONTEXT, (int)($settings[self::ERROR_LEAD_CONTEXT_SETTING] ?? self::DEFAULT_ERROR_LEAD_CONTEXT))),
            'excerpt' => max(0, min(self::MAX_EXCERPT, (int)($settings[self::EXCERPT_SETTING] ?? self::DEFAULT_EXCERPT))),
        ];
    }

    public function choices(array $registry): array
    {
        return array_filter($registry['profiles'], $this->eligible(...));
    }

    public function configured(): bool
    {
        $id = $this->selection();
        if ($id === '') return false;
        try {
            return $this->profile($this->catalog->read(), $id) !== null;
        } catch (\DomainException|\RuntimeException) {
            return false;
        }
    }

    public function run(Finding $finding, string $language, ?string $revision = null, ?string $budget = null, bool $sqlCheck = false, bool $requireSqlEvidence = false): array
    {
        try {
            $registry = $this->catalog->read();
            $profile = $this->profile($registry, $this->selection());
        } catch (\DomainException|\RuntimeException) {
            $profile = null;
        }
        if ($profile === null) throw new \DomainException('route_cribrum');

        $settings = $this->settings();
        ['analysis'=>$analysis, 'input'=>$input, 'instruction'=>$instruction, 'receipt'=>$receipt, 'skip'=>$skip]
            = $this->prepare($finding, $language, $profile, $settings['excerpt'], $revision, $sqlCheck, $requireSqlEvidence);
        if ($skip) return $receipt;

        // Reuse the tariff estimator with an upper bound for the bytes actually sent as input.
        $metered = $profile['connection']['billing'] === 'metered';
        $remaining = $settings['cost'];
        for ($attempt = 0; $attempt < 2; ++$attempt) {
            $this->analyses->requireRevision($finding, $analysis['revision']);
            $callProfile = $profile;
            $callProfile['context'] = $this->inputBytes($profile, $instruction, $input) + 128 + $profile['output'];
            $reservation = null;
            $estimate = $metered ? ReportRoundCatalog::estimate($callProfile) : 0;
            if ($estimate === null || $estimate > $remaining) throw new \DomainException('cribrum_cost');
            if ($metered) {
                $reservation = (string)Uuid::v7();
                $reason = $this->budgets->reserve($reservation, $budget, DisclosureBudget::provider($profile['connection']), $estimate, $registry['budget']);
                if ($reason !== null) throw new \DomainException($reason);
            }
            $outcome = $this->adapter->execute($callProfile, 'finding_analysis', $instruction, $input, budgetReserved: true);
            if ($reservation !== null) {
                $charge = ReportRoundAdapter::charge($profile, $outcome);
                $this->budgets->settle($reservation, $charge);
                $remaining -= $charge ?? $estimate;
            }
            if ($outcome['state'] === 'done') {
                $receipt = $this->store($finding, $language, $analysis, $outcome['result'], $receipt, $sqlCheck);
                if ($requireSqlEvidence && !$sqlCheck && !$receipt['evidence']) throw new \DomainException('cribrum_sql_unsupported');
                if (!$sqlCheck) $receipt['evidence'] = [];
                return $receipt;
            }
            if ($outcome['state'] === 'budget_blocked') throw new \DomainException('provider_budget');
            if ($outcome['state'] !== 'invalid_output') break;
            $instruction .= self::RETRY_INSTRUCTION;
        }
        throw new \DomainException('cribrum_failed');
    }

    public function prepare(Finding $finding, string $language, array $profile, int $excerpt, ?string $revision,
        bool $sqlCheck, bool $requireSqlEvidence): array
    {
        $analysis = $revision === null ? $this->analyses->view($finding) : $this->analyses->requireRevision($finding, $revision);
        if ($analysis === null || !$analysis['aiAvailable']) throw new \DomainException('route_cribrum');
        try {
            $input = $this->observations->input($finding, $analysis, $language, $excerpt);
        } catch (\RuntimeException|\JsonException) {
            throw new \DomainException('cribrum_observation');
        }
        $instruction = FindingAnalysisOutput::instruction();
        $receipt = ['observationId'=>$analysis['observationId'], 'model'=>$profile['model'], 'evidence'=>[]];
        if ($sqlCheck) {
            if (empty($input['observation']['excerpts'])) return compact('analysis', 'input', 'instruction', 'receipt') + ['skip'=>true];
            $instruction .= ' Independently recheck the existing SQL finding. Use database_error only for a visible SQL engine, query or driver error in the response body, including one already listed by Cribrum. '
                .'Do not count generic runtime errors, reflected request text, headers or the claim itself as evidence. If the body does not support the finding, omit database_error. This check concerns the diagnostic, not exploitability.';
        } elseif ($requireSqlEvidence) {
            if (empty($input['observation']['excerpts']) && empty($input['observation']['headers'])) {
                throw new \DomainException('cribrum_observation');
            }
            $instruction .= ' Check whether the recorded response contains evidence of a SQL error. Include a database_error item with its visible evidence reference only if the response supports it.';
        }
        $maxInput = $profile['context'] - $profile['output'] - 128 - strlen(self::RETRY_INSTRUCTION);
        while (($excess = $this->inputBytes($profile, $instruction, $input) - $maxInput) > 0) {
            // Preserve the evidence windows nearest existing findings, together with their metadata.
            if (!empty($input['observation']['excerpts'])) {
                $key = array_key_last($input['observation']['excerpts']);
                $text = &$input['observation']['excerpts'][$key]['text'];
                $text = mb_strcut($text, 0, max(0, strlen($text) - $excess), 'UTF-8');
                if ($text === '') array_pop($input['observation']['excerpts']);
                unset($text);
            } elseif ($input['cribrum']['findings'] !== []) {
                array_pop($input['cribrum']['findings']);
            } else {
                throw new \DomainException('cribrum_observation');
            }
        }
        if ($sqlCheck && empty($input['observation']['excerpts'])) return compact('analysis', 'input', 'instruction', 'receipt') + ['skip'=>true];

        return compact('analysis', 'input', 'instruction', 'receipt') + ['skip'=>false];
    }

    public function prefetchObservation(Finding $finding): void
    {
        $analysis = $this->analyses->view($finding);
        try {
            $this->observations->loadArtifact($analysis['observationId'] ?? null);
        } catch (\RuntimeException|\JsonException) {
            // The stage applies the normal observation failure at dispatch.
        }
    }

    public function store(Finding $finding, string $language, array $analysis, array $result, array $receipt, bool $sqlCheck): array
    {
        $this->analyses->saveProposals($finding, $analysis['revision'], $result, $language);
        $receipt['evidence'] = array_values(array_filter($result['additionalSuspicions'], static fn (array $item): bool =>
            $item['type'] === 'database_error' && (!$sqlCheck || in_array($item['evidenceRef']['representation'], ['html','dom'], true))));
        return $receipt;
    }

    /** The selected route charges nothing per request (plan or free), so a lost dispatch may be repeated. */
    public function includedRoute(): bool
    {
        try {
            $profile = $this->profile($this->catalog->read(), $this->selection());
        } catch (\DomainException|\RuntimeException) {
            return false;
        }
        return $profile !== null && $profile['connection']['billing'] !== 'metered';
    }

    /** Prepare one complete response with the same route and tariff accounting as the excerpt analysis. */
    public function errorLeadRoute(array $input, ?int $maxBytes = null, ?int $costCap = null): array
    {
        try {
            $registry = $this->catalog->read();
            $profile = $this->profile($registry, $this->selection());
        } catch (\DomainException|\RuntimeException) {
            $profile = null;
        }
        if ($profile === null) throw new \DomainException('route_cribrum');
        $settings = $this->settings();
        $limit = min($settings['errorLeadContext'], self::routeInputBytes($profile), $maxBytes ?? PHP_INT_MAX);
        if ($profile['connection']['billing'] !== 'metered' && $profile['output'] < self::ERROR_LEAD_INCLUDED_OUTPUT) {
            // Reasoning models on included plans can spend the whole report allowance before answering.
            // The extra allowance and wait cost nothing there.
            $profile['output'] = self::ERROR_LEAD_INCLUDED_OUTPUT;
            $profile['timeout'] = self::ERROR_LEAD_INCLUDED_TIMEOUT;
        }
        $fitted = ErrorLeadEvidence::fit($input, $limit, fn(array $candidate): int => $this->inputBytes($profile, ErrorLeadEvidence::instruction(), $candidate));
        if ($fitted === null) throw new \DomainException('missing_context');
        $profile['context'] = $this->inputBytes($profile, ErrorLeadEvidence::instruction(), $fitted) + 128 + $profile['output'];
        $estimate = $profile['connection']['billing'] === 'metered' ? ReportRoundCatalog::estimate($profile) : 0;
        if ($estimate === null || $estimate > ($costCap ?? $settings['errorLeadCost'])) throw new \DomainException('cribrum_cost');
        return ['profile'=>$profile, 'estimate'=>$estimate, 'budget'=>$registry['budget'], 'input'=>$fitted];
    }

    /** Request bytes the route itself can take: a documented model window, else the registry profile's report size. */
    public static function routeInputBytes(array $profile): int
    {
        foreach (self::ROUTE_WINDOW_TOKENS as $prefix => $tokens) {
            if (preg_match('~(?:^|/)'.preg_quote($prefix, '~').'(?:[.:-]|$)~i', $profile['model'])) return 2 * ($tokens - $profile['output'] - 1024);
        }
        return $profile['context'] - $profile['output'] - 128;
    }

    private function inputBytes(array $profile, string $instruction, array $input): int
    {
        $body = ReportRoundAdapter::requestBody($profile, $instruction, $input, 'finding_analysis');
        return strlen(ReportRoundCatalog::json($body['messages'])) + strlen($body['system'] ?? '');
    }

    private function profile(array $registry, string $id): ?array
    {
        $profile = $registry['profiles'][$id] ?? null;
        return $profile !== null && $this->eligible($profile) ? $profile : null;
    }

    private function eligible(array $profile): bool
    {
        return ($profile['connection']['billing'] !== 'metered' || $profile['price'] !== null) && $this->adapter->ready($profile);
    }
}
