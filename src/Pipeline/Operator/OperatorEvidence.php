<?php

declare(strict_types=1);

namespace App\Pipeline\Operator;

use App\Service\ContactSourceEvidence;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** A verified observation from a stored public page, with the original source hash and span. */
#[Exclude]
final readonly class OperatorEvidence
{
    public string $exactHost;

    public function __construct(
        string $exactHost,
        public string $sourceUrl,
        public string $spanRef,
        public string $sourceHash,
        public \DateTimeImmutable $fetchedAt,
        public ?\DateTimeImmutable $expiresAt = null,
        public ?string $linkSourceUrl = null,
        public ?string $linkSpanRef = null,
        public ?string $linkSourceHash = null,
    ) {
        $this->exactHost = ExactHost::normalize($exactHost);
        $sourceHost = ContactSourceEvidence::host($sourceUrl);
        if ($sourceHost === null || trim($spanRef) === '' || !preg_match('/^[a-f0-9]{64}$/D', $sourceHash)
            || ($expiresAt !== null && $expiresAt <= $fetchedAt)) {
            throw new \InvalidArgumentException('Incomplete public evidence.');
        }

        // For a legal page on a different host, the upstream verifier must
        // supply the observed explicit link to that very page from the case host.
        if ($sourceHost !== $this->exactHost || $linkSourceUrl !== null || $linkSpanRef !== null || $linkSourceHash !== null) {
            if (ContactSourceEvidence::host($linkSourceUrl) !== $this->exactHost || trim($linkSpanRef ?? '') === ''
                || !preg_match('/^[a-f0-9]{64}$/D', $linkSourceHash ?? '')) {
                throw new \InvalidArgumentException('An explicit exact-host link to the legal page is required.');
            }
        }
    }
}
