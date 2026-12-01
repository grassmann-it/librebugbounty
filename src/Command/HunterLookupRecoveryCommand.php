<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\{HunterContactProvider, ContactLookupRecovery, UiTranslator};
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\{InputArgument, InputInterface};
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Uid\Uuid;

#[AsCommand(name: 'app:hunter:recover', description: 'List unresolved Hunter lookups for a domain or mark one as failed locally.')]
final class HunterLookupRecoveryCommand extends Command
{
    public function __construct(private readonly ContactLookupRecovery $recovery, private readonly UiTranslator $i18n)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('domain', InputArgument::REQUIRED, 'Domain recorded in the Hunter lookup ledger.')
            ->addArgument('lookup-id', InputArgument::OPTIONAL, 'ID to mark as failed. The reserved credit is retained.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $domain = strtolower(rtrim($input->getArgument('domain'), '.'));
        $id = $input->getArgument('lookup-id');
        if (!HunterContactProvider::publicHostname($domain) || ($id !== null && !Uuid::isValid($id))) {
            $output->writeln($this->i18n->trans('Gib eine gültige Domain und gegebenenfalls eine gültige Abfrage-ID an.'));
            return Command::INVALID;
        }
        if ($id === null) {
            foreach ($this->recovery->unsettled($domain) as $lookup) {
                $output->writeln($lookup['id'].' '.$this->recovery->status($lookup).' '.$lookup['fetched_at'], OutputInterface::OUTPUT_RAW);
            }
            return Command::SUCCESS;
        }
        $resolved = $this->recovery->resolve($domain, $id);
        $output->writeln($this->i18n->trans($resolved ? ContactLookupRecovery::FAILED : 'Diese Hunter-Abfrage kann nicht mehr aufgelöst werden.'));
        return $resolved ? Command::SUCCESS : Command::FAILURE;
    }
}
