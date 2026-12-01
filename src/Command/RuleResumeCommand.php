<?php

declare(strict_types=1);

namespace App\Command;

use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'app:rules:resume', description: 'Resume paused contact workflow rules by name/ID or with --all.')]
final class RuleResumeCommand extends RuleToggleCommand
{
    protected function enable(): bool
    {
        return true;
    }
}
