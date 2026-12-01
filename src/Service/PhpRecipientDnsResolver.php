<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Component\Process\Exception\ExceptionInterface;
use Symfony\Component\Process\Process;

final class PhpRecipientDnsResolver implements RecipientDnsResolverInterface
{
    public function records(string $domain, int $type): ?array
    {
        // PHP's DNS functions have no deadline option. Bound the resolver call in a PHP CLI process.
        $process = new Process([
            PHP_SAPI === 'cli' ? PHP_BINARY : 'php',
            '-r', 'echo json_encode(@dns_get_record($argv[1], (int) $argv[2]));',
            '--', $domain.'.', (string) $type,
        ]);
        $process->setTimeout(3);
        try {
            if ($process->run() !== 0) return null;
            $records = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            return is_array($records) ? $records : null;
        } catch (ExceptionInterface|\JsonException) {
            return null;
        }
    }
}
