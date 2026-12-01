<?php

declare(strict_types=1);

namespace App\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\{InputInterface, InputOption};

#[AsCommand(name: 'app:stages:set-language', description: 'Set a run’s writing language with evidence and return it to the writer.')]
final class StageSetLanguageCommand extends StageRunEditCommand
{
    protected const OPERATION = 'set_language';

    protected function configure(): void
    {
        parent::configure();
        $this->addOption('lang', null, InputOption::VALUE_REQUIRED, 'Writing language (de or en).')
            ->addOption('evidence-url', null, InputOption::VALUE_REQUIRED, 'HTTP(S) URL supporting the language choice.')
            ->addOption('reason', null, InputOption::VALUE_REQUIRED, 'Evidence type (seat, imprint, or correspondence).');
    }

    protected function parameters(InputInterface $input): array
    {
        return [
            'language'=>strtolower($input->getOption('lang') ?? ''),
            'evidenceUrl'=>$input->getOption('evidence-url') ?? '',
            'reason'=>$input->getOption('reason') ?? '',
        ];
    }
}
