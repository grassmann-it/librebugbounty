<?php

declare(strict_types=1);

namespace App\Command;

use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'app:stages:reopen-contact', description: 'Discard the current text and return a run to the contact decision.')]
final class StageReopenContactCommand extends StageRunEditCommand
{
    protected const OPERATION = 'reopen_contact';
}
