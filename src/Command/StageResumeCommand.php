<?php

declare(strict_types=1);

namespace App\Command;

use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'app:stages:resume', description: 'Resume held or deferred disclosure stage runs.')]
final class StageResumeCommand extends StageBulkCommand
{
    protected function operation(): string
    {
        return 'resume';
    }
}
