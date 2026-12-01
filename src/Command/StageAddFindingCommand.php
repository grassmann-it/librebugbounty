<?php

declare(strict_types=1);

namespace App\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\{InputInterface, InputOption};
use Symfony\Component\Uid\Uuid;

#[AsCommand(name: 'app:stages:add-finding', description: 'Add a verified finding on the same host to a current run.')]
final class StageAddFindingCommand extends StageRunEditCommand
{
    protected const OPERATION = 'add_finding';

    protected function configure(): void
    {
        parent::configure();
        $this->addOption('finding', null, InputOption::VALUE_REQUIRED, 'Finding UUID to add.');
    }

    protected function parameters(InputInterface $input): array
    {
        $finding = $input->getOption('finding');
        if (!is_string($finding) || !Uuid::isValid($finding)) throw new \InvalidArgumentException('A finding UUID is required.');
        return ['finding'=>Uuid::fromString($finding)->toRfc4122()];
    }
}
