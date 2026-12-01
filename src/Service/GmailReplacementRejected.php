<?php

declare(strict_types=1);

namespace App\Service;

final class GmailReplacementRejected extends \DomainException
{
    public function __construct(string $code, public readonly bool $journalClear)
    {
        parent::__construct($code);
    }
}
