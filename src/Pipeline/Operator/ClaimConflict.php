<?php

declare(strict_types=1);

namespace App\Pipeline\Operator;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final class ClaimConflict extends \DomainException
{
    public function __construct(public readonly string $reasonCode, public readonly ?string $reference = null)
    {
        parent::__construct($reasonCode);
    }
}
