<?php

declare(strict_types=1);

namespace App\Command;

use Symfony\Component\Console\Attribute\AsCommand;

/** Approves reviewed runs at the Gmail checkpoint for a draft (same as the board action); it never sends. */
#[AsCommand(name: 'app:stages:gmail', description: 'Approve runs waiting at the Gmail checkpoint for a Gmail draft (never sends).')]
final class StageGmailCommand extends StageBulkCommand
{
    protected function operation(): string
    {
        return 'gmail';
    }
}
