<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\IntakeActivityService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:intake:prune-receipts', description: 'Delete up to 250 expired intake receipts.')]
final class IntakeReceiptPruneCommand extends Command
{
    public function __construct(private readonly IntakeActivityService $activity)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $output->writeln(sprintf('Deleted %d expired intake receipt(s).', $this->activity->pruneExpiredReceipts()));

        return Command::SUCCESS;
    }
}
