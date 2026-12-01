<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\EmailPreparationException;
use App\Service\EmailWritingProfileImport;
use App\Service\EmailWritingProfileService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Input\StreamableInputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:ai:import-writing-profile', description: 'Import a writing profile for this installation.')]
final class ImportEmailWritingProfileCommand extends Command
{
    public function __construct(private readonly EmailWritingProfileImport $imports,
        private readonly EmailWritingProfileService $profiles) { parent::__construct(); }

    protected function configure(): void
    {
        $this->setHelp('Pass a JSON profile or list of profiles on stdin. Each profile has name, instructions and examples [{name,text}], with optional modus, bausteine and compactContext. Repeating an import keeps existing profiles.')
            ->addOption('default', null, InputOption::VALUE_NONE, 'Make the single imported profile the installation default.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $stream = $input instanceof StreamableInputInterface ? $input->getStream() : null;
        $json = stream_get_contents($stream ?? STDIN, EmailWritingProfileImport::MAX_BYTES + 1);
        if ($json === false) {
            $output->writeln('<error>Could not read the JSON bundle from stdin.</error>');
            return Command::FAILURE;
        }

        try {
            $profiles = $this->imports->import($json);
        } catch (EmailPreparationException $error) {
            $output->writeln('<error>'.$error->getMessage().'</error>');
            return Command::FAILURE;
        }

        foreach ($profiles as $profile) $output->writeln('Writing profile available: '.$profile['id']);
        if ($input->getOption('default')) {
            if (count($profiles) !== 1) {
                $output->writeln('<error>Pass exactly one profile to make it the default.</error>');
                return Command::FAILURE;
            }
            $current = $this->profiles->get($profiles[0]['id']);
            if (!$current['isDefault']) $this->profiles->setDefault($current['id'], $current['revision'], $this->profiles->defaultSelection()['revision']);
            $output->writeln('Default writing profile: '.$current['id']);
        }


        return Command::SUCCESS;
    }
}
