<?php

declare(strict_types=1);

namespace App\Command;

use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'app:rules:pause', description: 'Pause contact workflow rules by name/ID or with --all.')]
final class RulePauseCommand extends RuleToggleCommand
{
    protected function enable(): bool
    {
        return false;
    }
}
