<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\{EmailPreparationException, EmailWritingBlocks, EmailWritingProfileService};
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\{InputInterface, InputOption};
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:writing-profile:set-slot', description: 'Set a local technical slot in a new writing profile revision.')]
final class SetEmailWritingProfileSlotCommand extends Command
{
    public function __construct(private readonly EmailWritingProfileService $profiles)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('profile-id', null, InputOption::VALUE_REQUIRED, 'ID of the custom writing profile.')
            ->addOption('slot', null, InputOption::VALUE_REQUIRED, implode(', ', array_keys(EmailWritingBlocks::TECHNICAL_SLOTS)).'.')
            ->addOption('lang', null, InputOption::VALUE_REQUIRED, 'de or en.')
            ->addOption('file', null, InputOption::VALUE_REQUIRED, 'Local UTF-8 file containing the exact slot text.')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Print the proposed profile hash without writing.')
            ->addOption('yes', null, InputOption::VALUE_NONE, 'Append the new revision.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $dryRun = $input->getOption('dry-run');
        $file = $input->getOption('file');
        if ((!$dryRun && !$input->getOption('yes')) || !is_string($file) || str_contains($file, '://')
            || !is_file($file)) {
            $output->writeln('Provide a local file and use --dry-run or --yes.');
            return self::INVALID;
        }
        $maxBytes = EmailWritingProfileService::BLOCK_LENGTH * 4;
        $text = @file_get_contents($file, length: $maxBytes + 1);
        if ($text === false || strlen($text) > $maxBytes) {
            $output->writeln('Could not read a slot file within the size limit.');
            return self::FAILURE;
        }
        try {
            $hash = $this->profiles->setTechnicalSlot((string) $input->getOption('profile-id'), (string) $input->getOption('slot'),
                (string) $input->getOption('lang'), $text, $dryRun);
        } catch (EmailPreparationException $error) {
            $output->writeln($error->getMessage());
            return self::FAILURE;
        } catch (\Doctrine\DBAL\Exception | \JsonException) {
            $output->writeln('Could not save or verify the profile revision.');
            return self::FAILURE;
        }
        $output->writeln($hash, OutputInterface::OUTPUT_RAW);
        return self::SUCCESS;
    }
}
