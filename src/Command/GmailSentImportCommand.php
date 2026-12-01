<?php

declare(strict_types=1);

namespace App\Command;

use App\Pipeline\Operator\ExactHost;
use App\Service\{ContactSelection, DisclosureStageQueue, EmailPreparationException, GmailDraftService, GmailRateLimited, GmailReceiptSync, MailboxAlreadyContacted, MailboxOpenDrafts, RecipientDomainCheck, ReportRoundCatalog};
use App\Value\RegistrableDomain;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DatabaseException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\{InputInterface, InputOption};
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:gmail:sent-import', description: 'Import prior contacts from Gmail Sent.')]
final class GmailSentImportCommand extends Command
{
    private const RESUME_MINUTES = 60;

    public function __construct(private readonly Connection $db, private readonly GmailDraftService $gmail,
        private readonly DisclosureStageQueue $stages)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('domain', null, InputOption::VALUE_REQUIRED, 'Search this recipient domain.')
            ->addOption('from-open-drafts', null, InputOption::VALUE_NONE, 'Search contacts from active runs and open drafts (default).')
            ->addOption('resume', null, InputOption::VALUE_OPTIONAL, 'Skip bulk targets completed in the last MINUTES. With no value, use 60 minutes.', false)
            ->addOption('yes', null, InputOption::VALUE_NONE, 'Save the results to the local contact history.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $domain = $input->getOption('domain');
        $apply = $input->getOption('yes');
        try {
            $resume = $input->getOption('resume');
            if ($domain !== null && ($input->getOption('from-open-drafts') || $resume !== false)) {
                throw new \InvalidArgumentException('Use one search scope.');
            }
            $domain = $domain === null ? null : ExactHost::normalize($domain);
            $cutoff = $this->resumeCutoff($resume);
            if ($apply && !MailboxAlreadyContacted::manualHistoryAvailable($this->db)) {
                throw new \DomainException('sent_import_migration_required');
            }
            if ($domain === null) {
                return $this->importOpenTargets($output, $apply, $cutoff);
            }
            $messages = $this->search('domain', $domain);
            $imported = $apply ? $this->db->transactional(fn (): int => $this->save($messages)) : 0;
            $result = ['status'=>$apply ? 'applied' : 'preview', 'targets'=>['domains'=>[$domain], 'mailboxes'=>[]],
                'imported'=>$imported, 'messages'=>$messages];
            $exit = self::SUCCESS;
        } catch (\InvalidArgumentException) {
            $result = ['status'=>'invalid_input'];
            $exit = self::INVALID;
        } catch (EmailPreparationException | \DomainException | DatabaseException | \JsonException $error) {
            $failure = $this->failure($error);
            $result = $failure['status'] === 'rate_limited' ? $failure : ['status'=>$failure['error_code']];
            $exit = self::FAILURE;
        }
        $this->write($output, $result);
        return $exit;
    }

    private function resumeCutoff(mixed $resume): ?int
    {
        if ($resume === false) return null;
        $minutes = $resume === null ? self::RESUME_MINUTES : filter_var($resume, FILTER_VALIDATE_INT,
            ['options'=>['min_range'=>1, 'max_range'=>intdiv(PHP_INT_MAX, 60)]]);
        if ($minutes === false) throw new \InvalidArgumentException('Supply a positive number of minutes.');
        return time() - 60 * $minutes;
    }

    private function importOpenTargets(OutputInterface $output, bool $apply, ?int $cutoff): int
    {
        if (!$this->db->fetchOne("SELECT 1 FROM sqlite_master WHERE type='table' AND name='gmail_sent_import_checkpoint'")) {
            throw new \DomainException('sent_import_migration_required');
        }
        $targets = $this->openTargets();
        $status = $apply ? 'applied' : 'preview';
        $checked = $skipped = $imported = 0;
        $hits = $errors = [];
        foreach (['domain'=>'domains', 'mailbox'=>'mailboxes'] as $scope => $group) {
            foreach ($targets[$group] as $target) {
                $event = ['type'=>'target', 'scope'=>$scope, 'target'=>$target];
                $key = [$this->gmail->account(), $status, $scope, $target];
                try {
                    if ($cutoff !== null && $this->db->fetchOne('SELECT 1 FROM gmail_sent_import_checkpoint
                        WHERE account=? AND mode=? AND scope=? AND target=? AND checked_at>=?', [...$key, $cutoff])) {
                        ++$skipped;
                        $this->write($output, $event + ['status'=>'skipped']);
                        continue;
                    }
                    $messages = $this->search($scope, $target);
                    $event += ['status'=>$status, 'hits'=>count($messages)];
                    if ($apply) {
                        $count = $this->db->transactional(function () use ($messages, $key): int {
                            $count = $this->save($messages);
                            $this->checkpoint($key);
                            return $count;
                        });
                        $imported += $count;
                        $this->write($output, $event + ['imported'=>$count]);
                    } else {
                        $this->write($output, $event + ['messages'=>$messages]);
                        $this->checkpoint($key);
                    }
                    ++$checked;
                    foreach ($messages as $message) $hits[$message['message_id']] = true;
                } catch (\InvalidArgumentException | EmailPreparationException | \DomainException | DatabaseException | \JsonException $error) {
                    $failure = ['scope'=>$scope, 'target'=>$target] + $this->failure($error);
                    $errors[] = $failure;
                    $this->write($output, ['type'=>'target'] + $failure);
                }
            }
        }
        $this->write($output, ['type'=>'summary', 'status'=>$errors === [] ? $status : ($checked > 0 ? 'partial_failure' : 'failed'),
            'checked'=>$checked, 'skipped'=>$skipped, 'hits'=>count($hits), 'imported'=>$imported,
            'failed'=>count($errors), 'errors'=>$errors]);
        return $errors === [] ? self::SUCCESS : self::FAILURE;
    }

    private function checkpoint(array $key): void
    {
        $this->db->executeStatement('INSERT INTO gmail_sent_import_checkpoint (account,mode,scope,target,checked_at) VALUES (?,?,?,?,?)
            ON CONFLICT(account,mode,scope,target) DO UPDATE SET checked_at=MAX(checked_at,excluded.checked_at)', [...$key, time()]);
    }

    private function failure(\Throwable $error): array
    {
        if ($error instanceof GmailRateLimited) {
            return ['status'=>'rate_limited', 'error_code'=>$error->getMessage(), 'retry_after'=>$error->retryAfter];
        }
        $code = match (true) {
            $error instanceof \InvalidArgumentException => 'invalid_input',
            $error instanceof EmailPreparationException => $error->errorCode,
            $error instanceof \DomainException => $error->getMessage(),
            default => 'sent_import_unavailable',
        };
        return ['status'=>'error', 'error_code'=>preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $code) ? $code : 'sent_import_unavailable'];
    }

    private function write(OutputInterface $output, array $result): void
    {
        $output->writeln(ReportRoundCatalog::json($result), OutputInterface::OUTPUT_RAW);
    }

    private function openTargets(): array
    {
        $domains = $mailboxes = [];
        foreach ([...$this->stages->openRecipients(), ...MailboxOpenDrafts::recipients($this->db)] as $recipient) {
            $host = RecipientDomainCheck::domain($recipient);
            if ($host === null) continue;
            $domain = RegistrableDomain::forHost($host) ?? $host;
            if (ContactSelection::freemail($host) || ContactSelection::freemail($domain)) {
                $mailboxes[$recipient] = true;
            } else {
                $domains[$host] = $domains[$domain] = true;
            }
        }
        if (GmailReceiptSync::available($this->db)) {
            foreach ($this->db->fetchFirstColumn("SELECT DISTINCT recipient_domain FROM gmail_sync_receipt WHERE status='draft'
                AND sent_at IS NULL AND recipient_domain IS NOT NULL") as $host) {
                $domain = RegistrableDomain::forHost($host);
                if ($domain !== null && !ContactSelection::freemail($host) && !ContactSelection::freemail($domain)) {
                    $domains[$host] = $domains[$domain] = true;
                }
            }
        }
        ksort($domains);
        ksort($mailboxes);
        return ['domains'=>array_keys($domains), 'mailboxes'=>array_keys($mailboxes)];
    }

    private function search(string $scope, string $target): array
    {
        $token = null;
        $seen = [];
        $messages = [];
        do {
            $page = $scope === 'domain'
                ? $this->gmail->sentSearch(recipientDomain: $target, pageToken: $token)
                : $this->gmail->sentSearch(recipient: $target, pageToken: $token);
            foreach ($page['messages'] as $message) $messages[$message['message_id']] = $message;
            $token = $page['next_page_token'];
            if (isset($seen[$token])) throw new \DomainException('sent_import_pagination_loop');
            if ($token !== null) $seen[$token] = true;
        } while ($token !== null);
        return array_values($messages);
    }

    private function save(array $messages): int
    {
        $imported = 0;
        foreach ($messages as $message) {
            $recipients = array_values(array_unique(array_map(MailboxOpenDrafts::normalize(...),
                [...$message['to'], ...$message['cc'], ...$message['bcc']])));
            $recipient = array_shift($recipients);
            $domain = $recipient === null ? null : RecipientDomainCheck::domain($recipient);
            if ($domain === null) throw new \DomainException('sent_import_invalid_recipient');
            $imported += $this->db->executeStatement('INSERT INTO manual_sent_contact
                (message_id,recipient,recipient_domain,subject,sent_at,additional_recipients) VALUES (?,?,?,?,?,?)
                ON CONFLICT(message_id) DO NOTHING', [$message['message_id'], $recipient, $domain, $message['subject'],
                $message['sent_at'], ReportRoundCatalog::json($recipients)]);
        }
        return $imported;
    }
}
