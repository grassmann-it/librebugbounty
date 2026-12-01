<?php

declare(strict_types=1);

namespace App\Service;

final class RecipientMxBlocked extends \DomainException
{
    public function __construct(public readonly array $mx, public readonly ?bool $replacementPending = null)
    {
        parent::__construct($mx['code']);
    }
}
