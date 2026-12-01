<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\{DisclosureStageQueue, ReportRoundCatalog, ReviewRevisionPolicy};
use Doctrine\DBAL\Exception as DbalException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\{InputInterface, InputOption};
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Uid\Uuid;

#[AsCommand(name: 'app:stages:audit-decision', description: 'Resolve a review checkpoint for the exact content of an external audit.')]
final class StageAuditDecisionCommand extends Command
{
    public function __construct(private readonly DisclosureStageQueue $stages)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('host', null, InputOption::VALUE_REQUIRED, 'Host of the audited run.')
            ->addOption('run-id', null, InputOption::VALUE_REQUIRED, 'UUID of the audited run.')
            ->addOption('content-sha256', null, InputOption::VALUE_REQUIRED, 'Content digest from the audit snapshot.')
            ->addOption('audit-version', null, InputOption::VALUE_REQUIRED, 'Positive integer version of the external audit.')
            ->addOption('revision', null, InputOption::VALUE_REQUIRED, 'Exact stage revision from the audit snapshot.')
            ->addOption('route-evidence-sha256', null, InputOption::VALUE_REQUIRED, 'Route evidence digest from the audit snapshot.')
            ->addOption('verdict', null, InputOption::VALUE_REQUIRED, 'Audit verdict (ok or fix).')
            ->addOption('blocker', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Audit blocker B1–B8. Repeat for multiple blockers.')
            ->addOption('fix-hint-file', null, InputOption::VALUE_REQUIRED, 'Local UTF-8 file with the objection required for a fix verdict.')
            ->addOption('yes', null, InputOption::VALUE_NONE, 'Apply the decision instead of previewing it.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $host = strtolower(rtrim((string) $input->getOption('host'), '.'));
        $runId = (string) $input->getOption('run-id');
        $digest = (string) $input->getOption('content-sha256');
        $version = filter_var($input->getOption('audit-version'), FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
        $revision = (string) $input->getOption('revision');
        $routeEvidence = (string) $input->getOption('route-evidence-sha256');
        $verdict = $input->getOption('verdict');
        $hintFile = $input->getOption('fix-hint-file');
        $blockers = array_values(array_unique(array_map('strtoupper', $input->getOption('blocker'))));
        $confirmed = (bool) $input->getOption('yes');

        if (!preg_match('/^[a-z0-9.-]{1,253}$/D', $host) || !Uuid::isValid($runId)
            || !preg_match('/^[a-f0-9]{64}$/D', $digest) || $version === false
            || !preg_match('/^[a-f0-9]{64}$/D', $revision) || !preg_match('/^[a-f0-9]{64}$/D', $routeEvidence)
            || array_diff($blockers, ['B1','B2','B3','B4','B5','B6','B7','B8']) || ($blockers && $verdict !== 'fix')
            || !in_array($verdict, ['ok', 'fix'], true) || ($verdict === 'fix') !== ($hintFile !== null)) {
            return $this->reject($output, 'invalid_input', self::INVALID);
        }

        $hint = null;
        if ($hintFile !== null) {
            $contents = !str_contains($hintFile, '://') && is_file($hintFile) ? @file_get_contents($hintFile) : false;
            if ($contents === false) return $this->reject($output, 'fix_hint_file_unreadable', self::INVALID);
            try {
                $hint = ReviewRevisionPolicy::fixHint($contents);
            } catch (\InvalidArgumentException) {
                return $this->reject($output, 'fix_hint_invalid', self::INVALID);
            }
        }

        try {
            $decision = $this->stages->decideExternalAudit($host, $runId, $digest, $version, $revision, $routeEvidence, $hint, $confirmed, $blockers);
        } catch (\DomainException $error) {
            $code = $error->getMessage();
            return $this->reject($output, preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $code) ? $code : 'audit_decision_rejected', self::FAILURE);
        } catch (DbalException|\JsonException) {
            return $this->reject($output, 'audit_decision_rejected', self::FAILURE);
        }

        $output->writeln(ReportRoundCatalog::json(['status'=>$confirmed ? 'applied' : 'preview'] + $decision), OutputInterface::OUTPUT_RAW);
        return self::SUCCESS;
    }

    private function reject(OutputInterface $output, string $code, int $exit): int
    {
        $output->writeln(ReportRoundCatalog::json(['status'=>'rejected', 'code'=>$code]), OutputInterface::OUTPUT_RAW);
        return $exit;
    }
}
