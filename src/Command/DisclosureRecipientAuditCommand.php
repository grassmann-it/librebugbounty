<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\Finding;
use App\Pipeline\Operator\ExactHost;
use App\Repository\FindingRepository;
use App\Service\{CaseEmailQueue, ContactSelection, DisclosureStageQueue, EmailPreparationException, RecipientDomainCheck, ReportRoundCatalog};
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\{InputInterface, InputOption};
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:disclosure:recipient-audit', description: 'Inspect DNS and contact candidates for a staged email draft.')]
final class DisclosureRecipientAuditCommand extends Command
{
    public function __construct(
        private readonly DisclosureStageQueue $stages,
        private readonly FindingRepository $findings,
        private readonly CaseEmailQueue $emails,
        private readonly ContactSelection $contacts,
        private readonly RecipientDomainCheck $recipientDomains,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('host', null, InputOption::VALUE_REQUIRED, 'Exact lead host of the staged draft.')
            ->addOption('with-contact-evidence', null, InputOption::VALUE_NONE, 'Include contact evidence for the selected recipient.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $host = ExactHost::normalize((string) $input->getOption('host'));
        } catch (\InvalidArgumentException) {
            $output->writeln('<error>Provide an exact DNS hostname with --host.</error>');
            return self::INVALID;
        }
        $run = $this->stages->select(['hosts'=>[$host]])[0] ?? null;
        $details = $run['details'] ?? [];
        $finding = $run === null ? null : $this->findings->find($run['finding_id']);
        $draft = null;
        if ($finding instanceof Finding && isset($details['round'], $details['writer'])) {
            try {
                $draft = $this->emails->draft($finding, $details['round'], $details['writer'], withReviewMembers: true);
            } catch (EmailPreparationException) {
                // A stale or unavailable draft cannot supply the current recipient.
            }
        }
        if (($draft['channel'] ?? null) !== 'email') {
            $output->writeln('<error>No current staged email draft for this host.</error>');
            return self::FAILURE;
        }

        $recipient = $draft['recipient'];
        $sources = array_column($draft['members'], 'contactSource', 'host');
        $candidates = $this->contacts->auditCandidates($finding, $details['research'] ?? [], $recipient, $sources[$host] ?? null);
        foreach (array_keys($details['members'] ?? []) as $id) {
            $member = $this->findings->find($id);
            if (!$member instanceof Finding) continue;
            array_push($candidates, ...$this->contacts->auditCandidates($member, [], $recipient,
                $sources[$member->getDomain()->getHostname()] ?? null));
        }
        $audit = [
            'mx'=>$this->recipientDomains->check($recipient, cache: false),
            'other_candidates'=>array_values(array_unique($candidates, SORT_REGULAR)),
        ];
        if ($input->getOption('with-contact-evidence')) $audit['contact_evidence'] = $draft['contactEvidence'];
        $output->writeln(ReportRoundCatalog::json(['recipient_audit'=>$audit]), OutputInterface::OUTPUT_RAW);
        return self::SUCCESS;
    }
}
