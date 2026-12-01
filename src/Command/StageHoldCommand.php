<?php

declare(strict_types=1);

namespace App\Command;

use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'app:stages:hold', description: 'Hold running disclosure stage runs (same as the board action Hold).')]
final class StageHoldCommand extends StageBulkCommand
{
    protected function operation(): string
    {
        return 'hold';
    }
}
