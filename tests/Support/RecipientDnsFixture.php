<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Service\RecipientDnsResolverInterface;

final class RecipientDnsFixture implements RecipientDnsResolverInterface
{
    public array $answers = [];
    public array $queries = [];
    public ?\Closure $beforeLookup = null;
    /** @var array<string, list<?array>> one-shot MX answers consumed before $answers */
    public array $mxSequence = [];

    public function records(string $domain, int $type): ?array
    {
        if ($this->beforeLookup !== null) ($this->beforeLookup)($domain, $type);
        $this->queries[] = [$domain, $type];
        if ($type === DNS_MX && ($this->mxSequence[$domain] ?? []) !== []) return array_shift($this->mxSequence[$domain]);
        $answers = $this->answers[$domain] ?? [];
        return array_key_exists($type, $answers) ? $answers[$type] : ($type === DNS_MX ? [['target'=>'mx.example.org']] : []);
    }
}
