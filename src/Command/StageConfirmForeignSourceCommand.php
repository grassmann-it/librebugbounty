<?php

declare(strict_types=1);

namespace App\Command;

use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'app:stages:confirm-foreign-source', description: 'Confirm the evidence for an already selected foreign contact route.')]
final class StageConfirmForeignSourceCommand extends StageRunEditCommand
{
    protected const OPERATION = 'confirm_foreign_source';
}
