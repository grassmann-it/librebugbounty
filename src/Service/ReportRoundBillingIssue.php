<?php

declare(strict_types=1);

namespace App\Service;

final class ReportRoundBillingIssue extends \DomainException
{
    public const BUDGET_URL = '/ai/models#round-budget';

    public function __construct(private readonly string $reason, private readonly ?array $profile = null, private readonly string $role = 'writer')
    {
        parent::__construct(match ($reason) {
            'missing_price' => 'Missing tariff.',
            'combined_budget' => 'Text und Gegenlesen überschreiten zusammen das konfigurierte Budget.',
            default => 'Insufficient configured budget.',
        });
    }

    public function notice(): array
    {
        return self::noticeFor($this->reason, $this->profile, $this->role);
    }

    public static function noticeFor(string $reason, ?array $profile = null, string $role = 'writer'): ?array
    {
        if ($reason === 'missing_price') {
            $id = $profile['id'];
            $parts = explode(':', $profile['connection']['credential'] ?? '');
            $provider = $parts[1] ?? '';
            $url = isset(AiConnectionStore::PRESETS[$provider]) && $id === AiConnectionStore::profileId($provider, $profile['model'])
                ? '/ai/connections/'.$provider.'?'.http_build_query(['step'=>'assign', 'forRole'=>$role, 'role'=>$role, 'model'=>$profile['model']], '', '&', PHP_QUERY_RFC3986).'#model-billing'
                : '/ai/models?profile='.rawurlencode($id).'#profile-'.rawurlencode($id);
            return ['message'=>'Tarif fehlt', 'model'=>$profile['model'], 'action'=>'Tarif ergänzen', 'url'=>$url];
        }
        $message = match ($reason) {
            'over_budget' => 'Budget zu niedrig',
            'budget_blocked' => 'Budget ausgeschöpft',
            'combined_budget' => 'Text und Gegenlesen überschreiten zusammen das konfigurierte Budget.',
            default => null,
        };
        return $message === null ? null : ['message'=>$message, 'model'=>$profile['model'] ?? null, 'action'=>'Budget einstellen', 'url'=>self::BUDGET_URL];
    }
}
