<?php

declare(strict_types=1);

namespace App\Command;

use App\Pipeline\Operator\ExactHost;
use App\Service\{DisclosureStageQueue, GmailRateLimited};
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\{InputInterface, InputOption};
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:stages:gmail-replace', description: 'Replace existing Gmail drafts with newly reviewed text.')]
final class StageGmailReplaceCommand extends Command
{
    use ConfirmsBulkChanges;

    public function __construct(private readonly DisclosureStageQueue $stages)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('host', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Exact lead host; repeat for several.')
            ->addOption('max', null, InputOption::VALUE_REQUIRED, 'Replace at most this many drafts.');
        $this->addConfirmationOptions();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $hosts = array_map(ExactHost::normalize(...), $input->getOption('host'));
        } catch (\InvalidArgumentException $error) {
            $output->writeln('<error>'.OutputFormatter::escape($error->getMessage()).'</error>');
            return self::INVALID;
        }
        if (!$hosts) {
            $output->writeln('<error>At least one --host is required.</error>');
            return self::INVALID;
        }
        $max = $input->getOption('max');
        if ($max !== null && (!ctype_digit((string)$max) || (int)$max < 1)) {
            $output->writeln('<error>--max must be a positive number.</error>');
            return self::INVALID;
        }
        if (!$this->stages->available()) {
            $output->writeln('<error>Disclosure stages are not available in this database.</error>');
            return self::FAILURE;
        }

        $plan = [];
        foreach ($this->stages->gmailReplacementPreview($hosts) as $candidate) {
            $selected = $candidate['eligible'] && $candidate['different'] === true && ($max === null || count($plan) < (int)$max);
            if ($selected) $plan[] = $candidate;
            $pause = $candidate['pauseReason'] === null ? '' : ' ('.$candidate['pauseReason'].')';
            $output->writeln(sprintf('%s  old draft %s  approved %s  differs %s%s%s',
                OutputFormatter::escape($candidate['host']), OutputFormatter::escape($candidate['draftId'] ?? '—'),
                $candidate['approved'] ? 'yes' : 'no', match ($candidate['different']) {true => 'yes', false => 'no', null => '—'},
                $selected ? '  selected' : '', $pause));
        }
        if (!$plan) {
            $output->writeln('No changed, approved drafts to replace.');
            return self::SUCCESS;
        }
        $exit = $this->confirmBulk($input, $output, sprintf('Replace %d Gmail drafts?', count($plan)));
        if ($exit !== null) return $exit;

        $replaced = 0;
        foreach ($plan as $candidate) {
            $host = OutputFormatter::escape($candidate['host']);
            try {
                $receipt = $this->stages->replaceGmailDraft($candidate['id'], $candidate['revision'], origin: 'manual');
                ++$replaced;
                $output->writeln(sprintf('%s  verified draft %s', $host, OutputFormatter::escape($receipt['draftId'])));
            } catch (GmailRateLimited $error) {
                $output->writeln(sprintf('<comment>%s  %s. Retry in %d s.</comment>', $host, GmailRateLimited::CODE, $error->retryAfter));
                break;
            } catch (\DomainException $error) {
                $output->writeln(sprintf('<error>%s  %s</error>', $host, OutputFormatter::escape($error->getMessage())));
            }
        }
        $output->writeln(sprintf('%d Gmail drafts replaced.', $replaced));
        return $replaced === count($plan) ? self::SUCCESS : self::FAILURE;
    }
}
