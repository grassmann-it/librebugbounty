<?php

declare(strict_types=1);

namespace App\Command;

use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'app:stages:defer', description: 'Defer disclosure stage runs (same as the board action Defer).')]
final class StageDeferCommand extends StageBulkCommand
{
    protected function operation(): string
    {
        return 'defer';
    }
}
