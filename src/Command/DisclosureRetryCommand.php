<?php

declare(strict_types=1);

namespace App\Command;

use App\Pipeline\Operator\ExactHost;
use App\Service\{DisclosureStageQueue, EmailPreparationException, ReportRoundCatalog, ReviewRevisionPolicy, UiTranslator};
use Doctrine\DBAL\Exception as DatabaseException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\{InputInterface, InputOption};
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ConfirmationQuestion;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Uid\Uuid;

#[AsCommand(name: 'app:disclosure:retry')]
final class DisclosureRetryCommand extends Command
{
    private const LEGACY_FIX_HINT = '--fix-hint';

    public function __construct(private readonly DisclosureStageQueue $stages, private readonly UiTranslator $i18n)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $t = $this->i18n->trans(...);
        $this->setDescription($t('stages.pilot_retry'))
            ->addOption('reason', null, InputOption::VALUE_REQUIRED, $t('stages.pilot_retry_reason'))
            ->addOption('yes', null, InputOption::VALUE_NONE, 'Apply the previewed retry.')
            ->addOption('revision', null, InputOption::VALUE_REQUIRED, 'Preview revision for --reason=review_decision.')
            ->addOption('run-id', null, InputOption::VALUE_REQUIRED, 'Exact run for --reason=review_decision when the host has several.')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, $t('stages.pilot_retry_dry_run'))
            ->addOption('list-stale', null, InputOption::VALUE_NONE, 'List waiting review and Gmail checkpoints eligible for a stale retry.')
            ->addOption('host', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, $t('stages.pilot_retry_host'))
            ->addOption('writer-route', null, InputOption::VALUE_REQUIRED, $t('stages.writer_route_override'))
            ->addOption('fix-hint-file', null, InputOption::VALUE_REQUIRED, 'Local UTF-8 file with an external audit objection for a redraft of exactly one host.')
            ->addOption('audit-version', null, InputOption::VALUE_REQUIRED, 'Positive integer audit version for --fix-hint-file.')
            ->addOption('allow-repeat', null, InputOption::VALUE_NONE, $t('stages.pilot_retry_allow_repeat'))
            ->addOption('refresh-web', null, InputOption::VALUE_NONE, $t('stages.pilot_retry_refresh_web'))
            ->addOption('web-microusd', null, InputOption::VALUE_REQUIRED, 'Give the retried runs before their contact decision this web research budget (micro-USD).');
    }

    public function run(InputInterface $input, OutputInterface $output): int
    {
        // Intercept the hidden legacy option before Symfony validates the public definition.
        if ($input->hasParameterOption(self::LEGACY_FIX_HINT, true)) {
            $output->writeln('<error>use --fix-hint-file</error>');
            return self::INVALID;
        }
        return parent::run($input, $output);
    }

    #[AsEventListener(event: ConsoleEvents::TERMINATE, priority: -127)]
    public function suppressLegacyFixHintLog(ConsoleTerminateEvent $event): void
    {
        // Symfony's ErrorListener logs the raw arguments for unsuccessful commands.
        if ($event->getCommand()?->getName() === $this->getName()
            && $event->getInput()->hasParameterOption(self::LEGACY_FIX_HINT, true)) {
            $event->stopPropagation();
        }
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $t = $this->i18n->trans(...);
        $allowRepeat = $input->getOption('allow-repeat');
        if ($allowRepeat && !$input->getOption('host')) {
            $output->writeln('<error>'.$t('stages.pilot_retry_repeat_host_required').'</error>');
            return self::INVALID;
        }
        $reason = $input->getOption('reason');
        $listStale = $input->getOption('list-stale');
        if ($listStale && $reason !== null && $reason !== 'stale') {
            $output->writeln('<error>--list-stale only supports --reason=stale.</error>');
            return self::INVALID;
        }
        if ($listStale) $reason = 'stale';
        $refreshWeb = $input->getOption('refresh-web');
        if ($refreshWeb && ($reason !== 'research_again' || !$input->getOption('host'))) {
            $output->writeln('<error>'.$t('stages.pilot_retry_refresh_web_scope').'</error>');
            return self::INVALID;
        }
        try {
            $hosts = array_map(ExactHost::normalize(...), $input->getOption('host'));
        } catch (\InvalidArgumentException $error) {
            $output->writeln('<error>'.OutputFormatter::escape($error->getMessage()).'</error>');
            return self::INVALID;
        }
        if ($reason === 'review_decision') return $this->retryWaitingReview($input, $output, $hosts);
        if (!in_array($reason, DisclosureStageQueue::PILOT_RETRY_REASONS, true)
            || $input->getOption('revision') !== null || $input->getOption('run-id') !== null) {
            $output->writeln($t('stages.pilot_retry_reason'));
            return self::INVALID;
        }
        $writerRoute = $input->getOption('writer-route');
        if ($writerRoute !== null && (!in_array($reason, ['redraft', 'replace_draft'], true) || count($hosts) !== 1)) {
            $output->writeln('<error>'.$t('stages.writer_route_override_scope').'</error>');
            return self::INVALID;
        }
        $fixHintFile = $input->getOption('fix-hint-file');
        $auditVersion = $input->getOption('audit-version');
        if ($fixHintFile !== null && ($reason !== 'redraft' || count($hosts) !== 1)) {
            $output->writeln('<error>--fix-hint-file requires --reason=redraft and exactly one --host.</error>');
            return self::INVALID;
        }
        if ($auditVersion !== null && ($fixHintFile === null
            || ($auditVersion = filter_var($auditVersion, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]])) === false)) {
            $output->writeln('<error>--audit-version requires --fix-hint-file and a positive integer.</error>');
            return self::INVALID;
        }
        $fixHint = null;
        if ($fixHintFile !== null) {
            $contents = !str_contains($fixHintFile, '://') && is_file($fixHintFile) ? @file_get_contents($fixHintFile) : false;
            if ($contents === false) {
                $output->writeln('<error>--fix-hint-file must name a readable local file.</error>');
                return self::INVALID;
            }
            try {
                $fixHint = ReviewRevisionPolicy::fixHint($contents);
            } catch (\InvalidArgumentException) {
                $output->writeln('<error>--fix-hint-file must contain non-empty UTF-8 text.</error>');
                return self::INVALID;
            }
        }
        if (!$this->stages->available()) {
            $output->writeln($t('stages.unavailable'));
            return self::FAILURE;
        }
        $interrupted = in_array($reason, DisclosureStageQueue::INTERRUPTED_RETRY_REASONS, true);
        $research = $reason === 'research_uncertain';
        if ($interrupted && !$hosts) {
            $output->writeln('<error>This retry needs an exact --host.</error>');
            return self::INVALID;
        }
        if ($reason === 'replace_draft' && !$hosts) {
            $output->writeln('<error>'.$t('stages.replace_host_required').'</error>');
            return self::INVALID;
        }
        $withExternalFix = $fixHint !== null;
        $showStaleRefusals = $reason === 'stale' && !$listStale;
        try {
            $preview = $this->stages->pilotRetryPreview($reason, $hosts, $allowRepeat, $withExternalFix, $auditVersion, $refreshWeb,
                includeSkipped: $research || $showStaleRefusals, waitingStaleOnly: $listStale);
        } catch (\DomainException $error) {
            $output->writeln('<error>'.OutputFormatter::escape($error->getMessage()).'</error>');
            return self::FAILURE;
        }
        try {
            if ($writerRoute !== null) $this->stages->validateWriterRouteOverride($writerRoute, array_key_first($preview));
        } catch (\DomainException) {
            $output->writeln('<error>'.$t('stages.writer_route_override_profile').'</error>');
            return self::INVALID;
        }
        if ($withExternalFix && count($preview) !== 1) {
            $output->writeln('<error>'.$t('stages.external_fix_target').'</error>');
            return self::FAILURE;
        }
        if ($writerRoute !== null && count($preview) !== 1) {
            $output->writeln('<error>'.$t('stages.writer_route_override_target').'</error>');
            return self::FAILURE;
        }
        if ($reason === 'claim_conflict') {
            $counts = array_fill_keys(['duplicate_finding','member','redraft','unchanged','resumed','follow_up_contact'], 0);
            foreach ($preview as $id => $candidate) {
                ++$counts[$candidate['action']];
                $output->writeln(OutputFormatter::escape(sprintf('%s %s %s %s',
                    $candidate['host'], $id, $candidate['action'], $candidate['lead'] ?? '')));
            }
            $output->writeln(sprintf('Duplikate %d | Mitglied vor Stufe 3 %d | Mitglied mit Redraft %d | Unverändert %d | Fortgesetzt %d | Folgefälle %d',
                ...array_values($counts)));
        }
        $refused = false;
        if ($research || $showStaleRefusals) {
            foreach ($preview as $id => $candidate) {
                if (!isset($candidate['skip'])) continue;
                $message = match ($candidate['skip']) {
                    'basis_current' => 'basis_current (the stored review basis is current)',
                    'gmail_attempt_in_flight' => 'gmail_attempt_in_flight (a Gmail draft attempt is in flight or unresolved)',
                    'gmail_draft_created' => 'gmail_draft_created (a Gmail draft already exists)',
                    default => $candidate['skip'],
                };
                $output->writeln(OutputFormatter::escape($candidate['host'].' · '.$message));
                unset($preview[$id]);
                $refused = true;
            }
        }
        if (!$preview) {
            $output->writeln($t('stages.pilot_retry_empty'));
            return $showStaleRefusals && $hosts && $refused ? self::FAILURE : self::SUCCESS;
        }
        foreach ($preview as $id => $candidate) {
            if ($reason === 'claim_conflict') break;
            if (isset($candidate['source']['checkpoint'])) {
                $output->writeln(OutputFormatter::escape(sprintf('%s %s %s %s', $candidate['host'], $id,
                    $candidate['source']['checkpoint'], $candidate['source']['cause'])));
                continue;
            }
            $output->writeln($t('stages.pilot_retry_candidate', [
                'host'=>OutputFormatter::escape($candidate['host']), 'budget'=>$candidate['budget'] ?? '—',
            ]));
        }
        $yes = $input->getOption('yes');
        $replacementPreview = $reason === 'replace_draft' && (!$input->isInteractive() || in_array(true, array_column($preview, 'requiresYes'), true));
        if ($listStale || $input->getOption('dry-run') || (!$yes && ($interrupted || $research || $replacementPreview))) return self::SUCCESS;
        $web = $input->getOption('web-microusd');
        if ($web !== null && (!is_string($web) || !ctype_digit($web))) return self::INVALID;
        if (!$yes && !$input->isInteractive()) {
            $output->writeln($t('stages.pilot_retry_interactive'));
            return self::INVALID;
        }
        $question = new ConfirmationQuestion($t('stages.pilot_retry_confirm', ['count'=>count($preview)]).' [y/N] ',
            false, '/^(?:y(?:es)?|j(?:a)?)$/iD');
        if (!$yes && !$this->getHelper('question')->ask($input, $output, $question)) return self::SUCCESS;
        try {
            if (is_string($web) && $writerRoute !== null) {
                // Redrafts are past web research. Keep the exact preview the operator approved.
                DisclosureStageQueue::checkWebBudget((int) $web);
            } elseif (is_string($web) && !$refreshWeb && !$research) {
                foreach (array_keys($preview) as $runId) $this->stages->raiseWebBudget($runId, (int) $web);
                $preview = $this->stages->pilotRetryPreview($reason, $hosts, $allowRepeat, $withExternalFix, $auditVersion, $refreshWeb);
            }
            $queued = $this->stages->retryPilot($reason, $preview, $hosts, $allowRepeat, $fixHint, $auditVersion, $refreshWeb,
                ($refreshWeb || $research) && is_string($web) ? (int) $web : null, $writerRoute);
        } catch (\DomainException $error) {
            $output->writeln($t('stages.'.$error->getMessage()));
            return self::FAILURE;
        }
        if ((($withExternalFix || $writerRoute !== null) && $queued !== 1)
            || (($interrupted || $research || in_array($reason, ['stale', 'replace_draft'], true)) && $queued !== count($preview))) {
            $output->writeln($t('stages.pilot_retry_changed'));
            return self::FAILURE;
        }
        $output->writeln($t('stages.pilot_retry_queued', ['count'=>$queued]));
        return self::SUCCESS;
    }

    private function retryWaitingReview(InputInterface $input, OutputInterface $output, array $hosts): int
    {
        $revision = $input->getOption('revision');
        $apply = $input->getOption('yes');
        $runId = $input->getOption('run-id');
        if (count($hosts) !== 1 || ($runId !== null && !Uuid::isValid($runId))
            || ($apply ? !is_string($revision) || !preg_match('/^[a-f0-9]{64}$/D', $revision) || $input->getOption('dry-run') : $revision !== null)
            || $input->getOption('writer-route') !== null || $input->getOption('fix-hint-file') !== null
            || $input->getOption('audit-version') !== null || $input->getOption('web-microusd') !== null) {
            $output->writeln('invalid_input: Preview with one --host, then apply with --yes and the preview --revision.');
            return self::INVALID;
        }
        try {
            $result = $this->stages->retryWaitingReview($hosts[0], $runId === null ? null : Uuid::fromString($runId)->toRfc4122(), $revision);
        } catch (\DomainException $error) {
            $code = $error->getMessage();
            $output->writeln(preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $code) ? $code : 'review_retry_unavailable');
            return self::FAILURE;
        } catch (DatabaseException|EmailPreparationException|\JsonException) {
            $output->writeln('review_retry_unavailable');
            return self::FAILURE;
        }
        $output->writeln(ReportRoundCatalog::json(['status'=>$apply ? 'applied' : 'preview'] + $result), OutputInterface::OUTPUT_RAW);
        return self::SUCCESS;
    }
}
