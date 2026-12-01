<?php

declare(strict_types=1);

namespace App\Service;

/** The reason is built from fixed codes and schema names, never provider text. */
final class ReportOutputException extends \DomainException
{
    public function __construct(public readonly string $reason, string $message = 'Invalid report output.')
    {
        parent::__construct($message);
    }
}
