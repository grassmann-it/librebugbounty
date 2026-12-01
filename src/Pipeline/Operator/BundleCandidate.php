<?php

declare(strict_types=1);

namespace App\Pipeline\Operator;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** A snapshot of one candidate, using its own B2 scope, protection and technical decisions. */
#[Exclude]
final readonly class BundleCandidate
{
    public string $exactHost;

    public function __construct(
        public string $findingRef,
        string $exactHost,
        public string $scopeRef,
        public bool $inScope,
        public string $guardDecision,
        public string $technicalGate,
        public ?int $decisionRevision = null,
        public ?string $snapshotHash = null,
        public ?string $originalHash = null,
    ) {
        $this->exactHost = ExactHost::normalize($exactHost);
        if (trim($findingRef) === '' || trim($scopeRef) === ''
            || !in_array($guardDecision, ['pass', 'skip', 'hold'], true)
            || !in_array($technicalGate, ['eligible', 'hold', 'no_mail', 'stale'], true)) {
            throw new \InvalidArgumentException('Invalid candidate decision.');
        }
        if ($inScope && $guardDecision === 'pass' && $technicalGate === 'eligible'
            && ($decisionRevision === null || $decisionRevision < 1
                || !preg_match('/^[a-f0-9]{64}$/D', $snapshotHash ?? '')
                || !preg_match('/^[a-f0-9]{64}$/D', $originalHash ?? ''))) {
            throw new \InvalidArgumentException('An eligible candidate requires its own revision and hashes.');
        }
    }

    public function exclusionReason(): ?string
    {
        return match (true) {
            !$this->inScope => 'outside_scope',
            $this->guardDecision !== 'pass' => $this->guardDecision === 'skip' ? 'protected' : 'protection_hold',
            $this->technicalGate !== 'eligible' => $this->technicalGate,
            default => null,
        };
    }
}
