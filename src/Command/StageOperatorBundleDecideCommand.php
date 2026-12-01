<?php

declare(strict_types=1);

namespace App\Command;

use App\Pipeline\Operator\ExactHost;
use App\Service\{DisclosureStageQueue, OperatorBundleDecision, ReportRoundCatalog};
use Doctrine\DBAL\Exception as DatabaseException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\{InputInterface, InputOption};
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:stages:operator-bundle-decide', description: 'Rebuild, accept or reject a proposed operator bundle.')]
final class StageOperatorBundleDecideCommand extends Command
{
    public function __construct(private readonly DisclosureStageQueue $stages, private readonly OperatorBundleDecision $decisions)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('proposal', null, InputOption::VALUE_REQUIRED, 'Full proposal ID.')
            ->addOption('decision', null, InputOption::VALUE_REQUIRED, 'accept or reject.')
            ->addOption('rebuild', null, InputOption::VALUE_NONE, 'Preview a replacement without --decision. Apply with --yes and the rebuild revision. For acceptance, preview accept using the new proposal ID.')
            ->addOption('lead', null, InputOption::VALUE_REQUIRED, 'Exact hostname of a proposal member with the highest target. Use the same lead for the accept preview and apply.')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Preview the change (the default).')
            ->addOption('revision', null, InputOption::VALUE_REQUIRED, 'Revision from the preview.')
            ->addOption('yes', null, InputOption::VALUE_NONE, 'Apply the change.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $apply = $input->getOption('yes');
        $rebuild = $input->getOption('rebuild');
        $proposal = $input->getOption('proposal');
        $decision = $input->getOption('decision');
        $lead = $input->getOption('lead');
        $revision = $input->getOption('revision');
        try {
            if (!preg_match('/^[a-f0-9]{64}$/D', $proposal ?? '')
                || ($rebuild ? $decision !== null : !in_array($decision, ['accept', 'reject'], true))
                || ($lead !== null && $decision !== 'accept')
                || ($apply ? ($input->getOption('dry-run') || !preg_match('/^[a-f0-9]{64}$/D', $revision ?? '')) : $revision !== null)) {
                throw new \InvalidArgumentException();
            }
            $lead = $lead === null ? null : ExactHost::normalize($lead);
            $result = match (true) {
                $rebuild => $this->stages->rebuildOperatorBundle($proposal, $revision),
                $decision === 'accept' => $this->accept($proposal, $lead, $revision),
                default => $this->stages->operatorBundleDecision($proposal, $decision, null, $revision),
            };
        } catch (\InvalidArgumentException) {
            $output->writeln('{"status":"rejected","code":"invalid_input"}');
            return self::INVALID;
        } catch (\DomainException | DatabaseException | \JsonException $error) {
            $code = $error instanceof \DomainException ? $error->getMessage() : 'unavailable';
            $result = ['status'=>'rejected', 'code'=>$code];
            if ($code === 'selection') {
                $result['message'] = match (true) {
                    $error->getCode() === OperatorBundleDecision::SELECTION_NEEDS_MEMBERS =>
                        'A second current proposal member is required to accept this bundle.',
                    $lead !== null => sprintf('%s is ineligible as lead. Choose --lead=<host> from the proposal members with the highest target.', $lead),
                    default => 'Choose at least two different current proposal members to accept.',
                };
            }
            $output->writeln(ReportRoundCatalog::json($result), OutputInterface::OUTPUT_RAW);
            return self::FAILURE;
        }
        $status = $apply ? ($rebuild ? 'rebuilt' : 'applied') : 'preview';
        $output->writeln(ReportRoundCatalog::json(['status'=>$status] + $result), OutputInterface::OUTPUT_RAW);
        return self::SUCCESS;
    }

    private function accept(string $proposal, ?string $lead, ?string $revision): array
    {
        $version = $this->decisions->dataVersion();
        try {
            return $this->stages->operatorBundleDecision($proposal, 'accept', $lead, $revision);
        } catch (\DomainException $error) {
            if ($error->getMessage() !== 'changed' || $this->decisions->dataVersion() === $version) throw $error;
        }

        // The retry still checks the original accept revision against a newly prepared plan.
        return $this->stages->operatorBundleDecision($proposal, 'accept', $lead, $revision);
    }
}
