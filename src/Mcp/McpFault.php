<?php

declare(strict_types=1);

namespace App\Mcp;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final class McpFault extends \DomainException
{
    public static function codeFor(\Throwable $error): string
    {
        if ($error instanceof self) return $error->getMessage();
        if ($error instanceof \Doctrine\DBAL\Exception\LockWaitTimeoutException) return 'database_busy';
        if ($error instanceof \InvalidArgumentException) return 'invalid_input';
        return 'unavailable';
    }
}
