<?php

declare(strict_types=1);

namespace App\Command;

use App\Pipeline\Operator\ExactHost;
use App\Service\{DisclosureStageQueue, GmailDraftTextEdit, GmailRateLimited};
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\{InputInterface, InputOption};
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Uid\Uuid;

#[AsCommand(name: 'app:stages:gmail-text-edit', description: 'Edit exact sentences in verified LBB Gmail drafts.')]
final class StageGmailTextEditCommand extends Command
{
    public function __construct(private readonly DisclosureStageQueue $stages)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('remove-exact', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Exact whitelisted sentence; repeat for several.')
            ->addOption('replace-exact', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Exact OLD=>NEW pair. Repeat to apply matching pairs.')
            ->addOption('replace-from-file', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'File with the exact old text, including any trailing newline.')
            ->addOption('replace-to-file', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'File with the exact new text. Paired by option order.')
            ->addOption('host', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Exact hostname; repeat for several.')
            ->addOption('case', null, InputOption::VALUE_REQUIRED, 'Finding UUID bound to the draft.')
            ->addOption('all', null, InputOption::VALUE_NONE, 'Inspect all eligible hosts in batches.')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Inspect at most this many drafts (1–50).', '30')
            ->addOption('after-attempt', null, InputOption::VALUE_REQUIRED, 'Continue after this attempt UUID.')
            ->addOption('yes', null, InputOption::VALUE_NONE, 'Apply the edits. Defaults to a dry run.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            [$edit, $hosts, $case, $limit, $after] = $this->selection($input);
        } catch (\InvalidArgumentException $error) {
            $output->writeln($error->getMessage(), OutputInterface::OUTPUT_RAW);
            return self::INVALID;
        }
        if (!$this->stages->gmailTextEditAvailable()) {
            $output->writeln('Gmail draft receipts and disclosure stages are required.');
            return self::FAILURE;
        }

        $apply = $input->getOption('yes');
        $candidates = $this->stages->gmailTextEditCandidates($hosts, $case, $limit, $after);
        $matched = $replaced = $inspected = 0;
        $failed = $deferred = false;
        if (!$apply) $output->writeln('Dry run');
        foreach ($candidates as $candidate) {
            ++$inspected;
            $label = sprintf('%s  attempt_id=%s  draft_id=%s  message_id=%s', $candidate['hostname'],
                $candidate['attempt_id'], $candidate['draft_id'] ?? '—', $candidate['message_id'] ?? '—');
            $found = 'unchecked';
            $status = 'skipped';
            $editing = false;
            try {
                $preview = $this->stages->previewGmailTextEdit($candidate, $edit);
                $count = max($preview['counts']);
                $found = $count > 0 ? 'yes' : 'no';
                if ($preview['body'] === null) {
                    $status = 'skipped ('.($preview['reason'] ?? ($count > 1 ? 'sentence_repeated' : 'sentence_missing')).')';
                } else {
                    ++$matched;
                    $status = $preview['recovering'] ? 'recovering' : 'would replace';
                    if ($apply) {
                        $editing = true;
                        $receipt = $this->stages->applyGmailTextEdit($candidate, $edit, $preview);
                        ++$replaced;
                        $status = isset($edit['replace_exact'])
                            ? ($preview['recovering'] ? 'recovered' : 'replaced').' in place  new_message_id='.$receipt['messageId']
                            : sprintf('replaced  new_draft_id=%s  new_message_id=%s', $receipt['draftId'], $receipt['messageId']);
                    }
                }
            } catch (GmailRateLimited $error) {
                $status = sprintf('skipped (%s, retry in %d s)', GmailRateLimited::CODE, $error->retryAfter);
                $deferred = $failed = true;
            } catch (\DomainException $error) {
                $status = 'skipped ('.$error->getMessage().')';
                $failed = $failed || $editing;
            } catch (\Throwable $error) {
                $status = 'skipped ('.get_debug_type($error).')';
                $failed = true;
            }
            $output->writeln("$label  found=$found  $status", OutputInterface::OUTPUT_RAW);
            if (!$apply && $found === 'yes' && $status === 'would replace') {
                foreach ($preview['diff'] as $diff) {
                    $output->writeln([
                        sprintf('  @@ line %d @@', $diff['line']),
                        ...array_map(static fn (string $line): string => '  - '.rtrim($line, "\r"), explode("\n", $diff['before'])),
                        ...array_map(static fn (string $line): string => '  + '.rtrim($line, "\r"), explode("\n", $diff['after'])),
                    ], OutputInterface::OUTPUT_RAW);
                }
            }
            if ($deferred) break;
            $after = $candidate['attempt_id'];
        }
        $output->writeln(sprintf('%d inspected, %d eligible edits, %d replaced.', $inspected, $matched, $replaced));
        if ((count($candidates) === $limit || $deferred) && $after !== '') {
            $output->writeln('Continue with --after-attempt='.$after, OutputInterface::OUTPUT_RAW);
        }
        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private function selection(InputInterface $input): array
    {
        $edit = $this->edit($input);
        $hosts = array_values(array_unique(array_map(ExactHost::normalize(...), $input->getOption('host'))));
        $case = self::uuid($input->getOption('case'));
        $after = self::uuid($input->getOption('after-attempt'));
        if ($input->getOption('all') === (bool)($hosts || $case)) {
            throw new \InvalidArgumentException('Use --host and/or --case, or use --all.');
        }
        $limit = (string)$input->getOption('limit');
        if (!ctype_digit($limit) || (int)$limit < 1 || (int)$limit > 50) {
            throw new \InvalidArgumentException('--limit must be between 1 and 50.');
        }
        return [$edit, $hosts, $case, (int)$limit, $after ?? ''];
    }

    private function edit(InputInterface $input): array
    {
        $sentences = array_values(array_unique($input->getOption('remove-exact')));
        $inline = $input->getOption('replace-exact');
        $from = $input->getOption('replace-from-file');
        $to = $input->getOption('replace-to-file');
        if (!$inline && !$from && !$to) {
            if (!$sentences || array_any($sentences, static fn (string $sentence): bool => !GmailDraftTextEdit::allowsRemoval($sentence))) {
                throw new \InvalidArgumentException('--remove-exact must contain one or more whitelisted sentences, or use an exact replacement.');
            }
            return ['remove_exact'=>$sentences];
        }
        if ($sentences || count($from) !== count($to)) {
            throw new \InvalidArgumentException('Use replacement options separately from --remove-exact. Supply one --replace-to-file per --replace-from-file.');
        }

        $pairs = array_map(static fn (string $pair): array => explode('=>', $pair, 2), $inline);
        foreach ($from as $index => $path) {
            $pairs[] = [self::readText($path), self::readText($to[$index])];
        }
        $seen = [];
        foreach ($pairs as $pair) {
            if (count($pair) !== 2) throw new \InvalidArgumentException('Use --replace-exact=OLD=>NEW.');
            [$old, $new] = $pair;
            if ($old === '' || $old === $new || isset($seen[$old])
                || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', $old) !== 0
                || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', $new) !== 0
                || max(strlen($old), strlen($new)) > GmailDraftTextEdit::MAX_BODY_BYTES) {
                throw new \InvalidArgumentException('Each replacement needs a unique, nonempty old text and different new text in UTF-8.');
            }
            $seen[$old] = true;
        }
        return ['replace_exact'=>$pairs];
    }

    private static function readText(string $path): string
    {
        $text = is_file($path) ? @file_get_contents($path, length: GmailDraftTextEdit::MAX_BODY_BYTES + 1) : false;
        if ($text === false) throw new \InvalidArgumentException('Replacement files must be readable regular files.');
        return $text;
    }

    private static function uuid(?string $value): ?string
    {
        if ($value === null) return null;
        if (!Uuid::isValid($value)) throw new \InvalidArgumentException('--case and --after-attempt require a UUID.');
        return Uuid::fromString($value)->toRfc4122();
    }
}
