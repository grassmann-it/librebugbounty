<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\{EmailPreparationException, GmailDraftService, ReportRoundCatalog};
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\{InputInterface, InputOption};
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:stages:gmail-delete-confirmed', description: 'Back up and delete an explicitly confirmed disclosure draft.')]
final class StageGmailDeleteConfirmedCommand extends Command
{
    public function __construct(private readonly GmailDraftService $gmail)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('draft-id', null, InputOption::VALUE_REQUIRED, 'Exact Gmail draft ID.')
            ->addOption('recipient', null, InputOption::VALUE_REQUIRED, 'Expected recipient mailbox.')
            ->addOption('message-id', null, InputOption::VALUE_REQUIRED, 'Message ID from the preview, required with --yes.')
            ->addOption('yes', null, InputOption::VALUE_NONE, 'Authorize deletion after the Gmail checks and backup.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $receipt = $this->gmail->deleteConfirmed((string)$input->getOption('draft-id'),
                (string)$input->getOption('recipient'), $input->getOption('yes'), $input->getOption('message-id'));
            $result = ['status'=>$receipt['state']] + $receipt;
            $exit = $receipt['state'] === 'uncertain' ? self::FAILURE : self::SUCCESS;
        } catch (\InvalidArgumentException) {
            $result = ['status'=>'invalid_input'];
            $exit = self::INVALID;
        } catch (EmailPreparationException | \DomainException $error) {
            $code = $error instanceof EmailPreparationException ? $error->errorCode : $error->getMessage();
            $result = ['status'=>preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $code) ? $code : 'gmail_unavailable'];
            $exit = self::FAILURE;
        }
        $output->writeln(ReportRoundCatalog::json($result), OutputInterface::OUTPUT_RAW);
        return $exit;
    }
}
