<?php

declare(strict_types=1);

namespace App\Pipeline\Operator;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class ClaimLease
{
    public function __construct(
        public string $itemRef,
        public int $generation,
        public string $holder,
        public int $fence,
        public \DateTimeImmutable $leaseUntil,
    ) {}
}
