<?php

declare(strict_types=1);
namespace App\Service;

use App\Entity\Finding;
use App\Pipeline\Operator\OperatorDirectory;
use App\Pipeline\Operator\ExactHost;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Symfony\Component\Uid\Uuid;

/** Durable local receipts fence remote creates; neither draft creation nor readback marks a report sent. */
final class GmailDraftService
{
    private const ROUND_SOURCE = 'round-v1:';
    private readonly string $account;
    public function __construct(private readonly Connection $connection, private readonly EmailPreparationService $emails,
        private readonly GmailDraftGatewayInterface $gateway, string $account = '', private readonly ?CaseEmailQueue $emailQueue = null,
        private readonly ?GmailDraftTracking $tracking = null)
    {
        $this->account = strtolower(trim($account));
    }

    public function account(): string
    {
        return $this->account;
    }

    /** @return array{messages:list<array>,next_page_token:?string} */
    public function sentSearch(?string $recipient = null, ?string $recipientDomain = null, ?int $since = null,
        int $limit = 20, ?string $pageToken = null): array
    {
        if (($recipient === null) === ($recipientDomain === null) || $limit < 1 || $limit > 20
            || ($since !== null && ($since < 0 || $since > 253402300799))
            || ($pageToken !== null && ($pageToken === '' || strlen($pageToken) > 2048))) {
            throw new \InvalidArgumentException('Supply one recipient or recipient domain and valid search options.');
        }
        if ($recipient !== null) {
            $recipient = MailboxOpenDrafts::normalize($recipient);
            if (!filter_var($recipient, FILTER_VALIDATE_EMAIL)) throw new \InvalidArgumentException('Invalid recipient.');
        } else {
            $recipientDomain = ExactHost::normalize($recipientDomain);
        }
        if (!$this->configured()) throw new \DomainException('gmail_unavailable');
        $request = array_filter(['version'=>1, 'operation'=>'sent_search', 'account'=>$this->account,
            'recipient'=>$recipient, 'recipient_domain'=>$recipientDomain, 'since'=>$since, 'limit'=>$limit, 'page_token'=>$pageToken],
            static fn ($value) => $value !== null);
        $result = $this->gateway->sentSearch($request);
        if (($result['ok'] ?? null) !== true) {
            throw GmailRateLimited::fromResponse($result)
                ?? new \DomainException((string)($result['error_code'] ?? 'gmail_unavailable'));
        }
        $messages = $result['messages'] ?? null;
        $next = $result['next_page_token'] ?? null;
        if (($result['state'] ?? null) !== 'searched' || ($result['account'] ?? null) !== $this->account
            || !is_array($messages) || !array_is_list($messages) || count($messages) > $limit
            || ($next !== null && (!is_string($next) || $next === '' || strlen($next) > 2048 || $next === $pageToken))) {
            throw new \DomainException('gmail_unavailable');
        }
        foreach ($messages as $message) {
            if (!is_array($message) || !$this->validId($message['message_id'] ?? null)
                || !$this->validId($message['thread_id'] ?? null) || !is_int($message['sent_at'] ?? null)
                || $message['sent_at'] < 1 || !is_string($message['subject'] ?? null)) {
                throw new \DomainException('gmail_unavailable');
            }
            foreach (['to', 'cc', 'bcc'] as $header) {
                if (!is_array($message[$header] ?? null) || !array_is_list($message[$header])) {
                    throw new \DomainException('gmail_unavailable');
                }
                foreach ($message[$header] as $address) {
                    if (!is_string($address) || !filter_var($address, FILTER_VALIDATE_EMAIL)) {
                        throw new \DomainException('gmail_unavailable');
                    }
                }
            }
        }
        return ['messages'=>$messages, 'next_page_token'=>$next];
    }

    public function deleteConfirmed(string $draftId, string $recipient, bool $confirm, ?string $messageId = null): array
    {
        $recipient = MailboxOpenDrafts::normalize($recipient);
        if (!$this->validId($draftId) || !filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
            throw new \InvalidArgumentException('Supply a valid Gmail draft ID and expected recipient.');
        }
        if ($confirm && !$this->validId($messageId)) {
            throw new \InvalidArgumentException('Supply the Gmail message ID shown in the preview.');
        }
        if (!$this->configured()) throw new \DomainException('gmail_unavailable');
        $request = ['version'=>1, 'operation'=>$confirm ? 'delete_confirmed' : 'preview_confirmed_delete',
            'account'=>$this->account, 'draft_id'=>$draftId, 'expected_recipient'=>$recipient];
        if ($confirm) $request += ['confirm'=>true, 'expected_message_id'=>$messageId];
        $result = $this->gateway->deleteConfirmed($request);
        if (($result['ok'] ?? null) !== true && ($result['state'] ?? null) === 'uncertain'
            && ($result['draft_id'] ?? null) === $draftId && ($result['account'] ?? null) === $this->account
            && self::validDeletionBackup($result['backup_id'] ?? null)) {
            return ['state'=>'uncertain', 'draft_id'=>$draftId, 'backup_id'=>$result['backup_id']];
        }
        if (($result['ok'] ?? null) !== true) {
            if ($confirm) $this->recordRecoveredSend($result, ['account'=>$this->account, 'draft_id'=>$draftId, 'recipient'=>$recipient]);
            throw GmailRateLimited::fromResponse($result)
                ?? new \DomainException((string)($result['error_code'] ?? 'gmail_unavailable'));
        }
        $state = $result['state'] ?? null;
        if (($result['account'] ?? null) !== $this->account || ($result['draft_id'] ?? null) !== $draftId
            || ($result['recipient'] ?? null) !== $recipient || !$this->validId($result['message_id'] ?? null)
            || ($confirm && $result['message_id'] !== $messageId)) {
            throw new \DomainException('gmail_uncertain');
        }
        $binding = ['state'=>$state, 'draft_id'=>$draftId, 'message_id'=>$result['message_id'], 'recipient'=>$recipient];
        if ($state === 'preview' && !$confirm && is_string($result['subject'] ?? null)) {
            return $binding + ['subject'=>$result['subject']];
        }
        if ($state === 'deleted_internal' && self::validDeletionBackup($result['backup_id'] ?? null)
            && is_int($result['deleted_at'] ?? null) && $result['deleted_at'] > 0 && is_bool($result['reused'] ?? null)) {
            return $binding + array_intersect_key($result, array_flip(['backup_id', 'deleted_at', 'reused']));
        }
        throw new \DomainException('gmail_uncertain');
    }

    private static function validDeletionBackup(mixed $value): bool
    {
        return is_string($value) && preg_match('/^draft-[a-z0-9_]+\.eml$/D', $value) === 1;
    }

    public function state(Finding $finding, ?string $sqlRun = null, ?array $reviewedDraft = null): array
    {
        $available = $this->available();
        $configured = $available && $this->configured();
        $row = $available ? $this->latest($finding) : null;
        if ($reviewedDraft === null) {
            $source = $this->emails->initialState($finding, 'en', $sqlRun);
            $eligible = $source['eligible'] && ($source['contact']['channel'] ?? null) === 'email';
        } else {
            $eligible = $reviewedDraft['channel'] === 'email' && filter_var($reviewedDraft['recipient'], FILTER_VALIDATE_EMAIL);
        }
        $canCreate = $configured && $eligible && ($row === null || (bool)$row['safe_to_retry'])
            && !GmailDraftTracking::unsettled($this->connection, $finding->getId());
        $privateReceipt = $row !== null && !$this->emails->canReadWritingProfile($row['profile_id'] ?? EmailWritingProfileService::BUILTIN);
        return ['configured' => $configured, 'account' => $this->account, 'canCreate' => $canCreate,
            'receipt' => $row === null || $privateReceipt ? null : $this->receipt($finding, $row, false, $canCreate),
            'code' => !$available ? 'gmail_migration_required' : (!$configured ? 'gmail_not_configured' : ($privateReceipt && !$canCreate ? 'gmail_other_workspace' : null))];
    }

    public function create(Finding $finding, array $input): array
    {
        if (!$this->available()) throw new EmailPreparationException('gmail_migration_required', 'Apply the Gmail receipt migration before creating a draft.', 503);
        foreach (['attemptId', 'language', 'fingerprint', 'subject', 'body', 'expectedAccount'] as $field) {
            if (!is_string($input[$field] ?? null)) throw new EmailPreparationException('gmail_invalid_input', 'Check the draft and review confirmation.', 400);
        }
        $profileId = $input['profileId'] ?? EmailWritingProfileService::BUILTIN;
        if (!is_string($profileId)) throw new EmailPreparationException('gmail_invalid_input', 'Choose a writing profile.', 400);
        if (($input['reviewed'] ?? null) !== true || !Uuid::isValid($input['attemptId'])) throw new EmailPreparationException('gmail_review_required', 'Review the complete email and confirm it before creating a Gmail draft.', 400);
        if ($input['expectedAccount'] !== $this->account) throw new EmailPreparationException('gmail_account_changed', 'The configured Gmail account changed. Reload the page and review the account before creating a draft.', 409);
        $fingerprint = $this->receiptFingerprint($input);
        $roundSource = self::receiptRoundSource($fingerprint);
        // A replay is answered from its receipt even if the original source has since changed.
        $prior = $this->byAttempt($input['attemptId']);
        if ($prior !== null) {
            if (!$this->emails->canReadWritingProfile($prior['profile_id'] ?? EmailWritingProfileService::BUILTIN) || $prior['finding_id'] !== $finding->getId() || $prior['account'] !== $this->account
                || $prior['fingerprint'] !== $fingerprint || $prior['language'] !== $input['language']
                || ($roundSource === null ? ($prior['profile_id'] ?? EmailWritingProfileService::BUILTIN) : EmailWritingProfileService::BUILTIN) !== $profileId
                || !hash_equals($prior['content_sha256'], $this->digest($prior['recipient'], $input['subject'], $input['body']))) throw $this->conflict();
            return $this->receipt($finding, $prior, true);
        }
        $this->requireSettled($finding);
        if (!$this->configured()) throw new EmailPreparationException('gmail_not_configured', 'Configure the local Gmail connection and expected account first.', 503);
        $sqlRun = null;
        if ($roundSource !== null
            && $this->connection->fetchOne("SELECT 1 FROM sqlite_master WHERE name='ai_text_round'")) {
            $sqlRun = $this->connection->fetchOne("SELECT json_extract(basis,'$.sqlRun') FROM ai_text_round WHERE id=? AND finding_id=?",
                [$input['roundId'], $finding->getId()]);
        }
        $submission = $this->emails->gmailSubmission($finding, $input['language'], $input['fingerprint'], $input['subject'], $input['body'], $profileId,
            is_string($sqlRun) ? $sqlRun : null, $input['roundId'] ?? null);
        $this->requireRecipientMx($submission['recipient']);
        $profileColumns = (bool)$this->connection->fetchOne("SELECT 1 FROM pragma_table_info('gmail_draft_attempt') WHERE name='profile_id'");
        $revision = ReportWritingStyle::revisionIdentity($submission['profile']);
        $now = (new \DateTimeImmutable())->format(DATE_ATOM);
        $row = ['attempt_id' => $input['attemptId'], 'case_key' => $submission['caseKey'], 'finding_id' => $finding->getId(),
            'account' => $this->account, 'fingerprint' => $fingerprint, 'language' => $input['language'],
            'content_sha256' => $this->digest($submission['recipient'], $input['subject'], $input['body']),
            'recipient' => $submission['recipient'], 'subject' => $input['subject'], 'state' => 'pending',
            'draft_id' => null, 'message_id' => null, 'stale' => 0, 'safe_to_retry' => 0, 'receipt_revision' => 0, 'error_code' => null, 'created_at' => $now, 'updated_at' => $now];
        $artifacts = new StageArtifactReads();
        if ($roundSource !== null) {
            $artifacts->prepare(fn () => $this->currentRoundDraft($finding, $row, $roundSource));
        }
        try {
            $row = $this->connection->transactional(fn () => $artifacts->commit(function () use ($finding, $row, $input, $roundSource, $profileId, $profileColumns, $revision): array {
                // Acquire a write lock before the per-case check and reserve before any provider call.
                $this->connection->executeStatement('UPDATE gmail_draft_attempt SET stale=stale WHERE finding_id=? AND account=?', [$finding->getId(), $this->account]);
                $this->requireSettled($finding);
                if ($this->connection->fetchOne('SELECT 1 FROM gmail_draft_attempt WHERE finding_id=? AND account=? AND safe_to_retry=0', [$finding->getId(), $this->account])) throw $this->conflict();
                if (MailboxAlreadyContacted::conflict($this->connection, $row['recipient'], $finding->getDomain()->getHostname()) !== null) {
                    throw new EmailPreparationException('operator_contacted', 'A prior report already covers this operator.', 409);
                }
                $this->verifyStageDispatch($finding, $row, $input);
                if ($roundSource !== null) {
                    $draft = $this->currentRoundDraft($finding, $row, $roundSource);
                    if ($draft === null || $draft['profileId'] !== $profileId) throw $this->stalePreview();
                    $revision = $draft['renderedProfileRevision'];
                    $this->emailQueue->enforceFinalWriterLint($finding, $input);
                }
                if ($profileColumns) {
                    $row += self::profileReceiptFields($revision);
                } elseif ($revision['id'] !== EmailWritingProfileService::BUILTIN) {
                    throw new EmailPreparationException('profile_migration_required', 'Apply the writing profile migration before creating this Gmail draft.', 503);
                }
                $this->connection->insert('gmail_draft_attempt', $row);
                return $row;
            }));
        } catch (UniqueConstraintViolationException) {
            throw $this->conflict();
        } catch (UnpreparedStageArtifact) {
            throw $this->stalePreview();
        }
        if (!$this->basisCurrent($finding, $row)) {
            $this->update($row, ['state' => 'rejected', 'safe_to_retry' => 1, 'stale' => 1, 'error_code' => 'stale_preview']);
            return $this->receipt($finding, $this->byAttempt($row['attempt_id']));
        }
        $request = $this->request($row, 'create') + ['fingerprint' => $input['fingerprint'], 'recipient' => $row['recipient'], 'subject' => $input['subject'], 'body' => $input['body']];
        try { $result = $this->gateway->submit($request); }
        catch (\Throwable $error) {
            // A connect failure occurs before writing request bytes. Everything else is an unknown outcome.
            $safe = $error instanceof EmailPreparationException && $error->errorCode === 'gmail_unavailable';
            $result = $this->failure($row, $safe ? 'rejected' : 'uncertain', $safe ? 'gmail_unavailable' : 'gmail_uncertain', $safe);
        }
        if (($result['error_code'] ?? null) === 'recipient_mx_missing' && ($result['recipient_dns_retryable'] ?? null) === true) {
            $result['error_code'] = 'recipient_dns_unknown';
        }
        return $this->acceptResult($finding, $row, $result, false, $submission['contactRevision']);
    }

    public function reconcile(Finding $finding, string $attemptId): array
    {
        return ($this->prepareReconcile($finding, $attemptId))();
    }

    /** Prepare the receipt update outside the caller's write transaction. Explicit readback requires a known draft. */
    public function prepareReconcile(Finding $finding, string $attemptId, bool $requireReadback = false): \Closure
    {
        $row = $this->available() && Uuid::isValid($attemptId) ? $this->byAttempt($attemptId) : null;
        if ($row === null || $row['finding_id'] !== $finding->getId() || $row['account'] !== $this->account
            || !$this->emails->canReadWritingProfile($row['profile_id'] ?? EmailWritingProfileService::BUILTIN)) throw new EmailPreparationException('gmail_attempt_missing', 'No matching Gmail attempt is recorded.', 404);
        if ($requireReadback && !$this->validId($row['draft_id'])) {
            throw new EmailPreparationException('gmail_attempt_missing', 'No matching Gmail draft is recorded.', 404);
        }
        if ((bool)$row['safe_to_retry'] || (GmailDraftTracking::available($this->connection) && $this->connection->fetchOne(
            "SELECT 1 FROM gmail_draft_follow_up WHERE attempt_id=? AND status IN ('replacing','deleting','deleted_internal')", [$attemptId]))
            || !$this->configured()) {
            if ($requireReadback) throw new EmailPreparationException('gmail_readback_unavailable', 'Gmail readback is unavailable for this attempt.', 409);
            return fn (): array => $this->receipt($finding, $row, true);
        }
        try { $result = $this->gateway->reconcile($this->request($row, 'reconcile')); }
        catch (\Throwable) { $result = $this->failure($row, $row['draft_id'] !== null ? 'verification_failed' : 'uncertain', 'gmail_readback_unavailable'); }
        return fn (): array => $this->acceptResult($finding, $row, $result, true);
    }

    public function replacementSource(string $findingId, string $attemptId): ?array
    {
        $row = $this->mutationSource($findingId, $attemptId);
        return $row && $row['tracking_status'] !== 'deleting' ? $row : null;
    }

    public function deletionSource(string $findingId, string $attemptId, bool $pending, bool $replacing = false): ?array
    {
        $row = $this->mutationSource($findingId, $attemptId);
        if (!$row || ($row['tracking_status'] === 'replacing' && !$replacing) || ($row['tracking_status'] === 'deleting') !== $pending) return null;
        return $row;
    }

    private function mutationSource(string $findingId, string $attemptId): ?array
    {
        if (GmailDraftTracking::unsettled($this->connection, $findingId)) return null;
        $row = $this->deletionRecoverySource($findingId, $attemptId);
        return ($row['state'] ?? null) === 'verified' ? $row : null;
    }

    public function deletionRecoverySource(string $findingId, string $attemptId, bool $allowMissing = false): ?array
    {
        if (!$this->available() || !GmailDraftTracking::available($this->connection)) return null;
        $row = $this->byAttempt($attemptId);
        if ($row === null || $row['finding_id'] !== $findingId || $row['account'] !== $this->account
            || !(in_array($row['state'], ['verified','pending','uncertain','verification_failed','deleted_internal'], true)
                || ($allowMissing && $row['state'] === 'missing_external'))
            || $row['error_code'] === 'draft_sent'
            || !$this->validId($row['draft_id']) || !$this->validId($row['message_id'])) return null;
        $tracking = $this->connection->fetchAssociative('SELECT status,sent_at,sent_message_id
            FROM gmail_draft_follow_up WHERE attempt_id=?', [$attemptId]);
        if ($tracking && ($tracking['status'] === 'sent' || $tracking['sent_at'] !== null || $tracking['sent_message_id'] !== null)) return null;
        if (GmailReceiptSync::available($this->connection) && $this->connection->fetchOne(
            "SELECT 1 FROM gmail_sync_receipt WHERE (status='sent' OR sent_at IS NOT NULL)
            AND (finding_id=? OR (account=? AND (draft_id=? OR message_id=?)))", [$findingId, $row['account'], $row['draft_id'], $row['message_id']])) return null;
        return $row + ['tracking_status'=>$tracking ? $tracking['status'] : null];
    }

    public function readForTextEdit(array $row, array $edit): array
    {
        if (!$this->configured()) throw new \DomainException('gmail_not_configured');
        $this->checkMutationBackoff();
        try {
            $draft = $this->gateway->readDraft($this->request($row, 'read_draft') + [
                'draft_id'=>$row['draft_id'], 'message_id'=>$row['message_id'],
            ] + $edit);
        } catch (EmailPreparationException $error) {
            throw new \DomainException($error->errorCode);
        }
        if ($rateLimit = GmailRateLimited::fromResponse($draft)) throw $rateLimit;
        if (($draft['ok'] ?? null) !== true || ($draft['state'] ?? null) !== 'verified') {
            throw new \DomainException(self::bridgeError($draft));
        }
        foreach (['attempt_id', 'account', 'draft_id', 'message_id', 'content_sha256'] as $key) {
            if (($draft[$key] ?? null) !== $row[$key]) throw new \DomainException('gmail_'.$key.'_mismatch');
        }
        if (($draft['status'] ?? null) === 'SENT') throw new \DomainException('already_sent');
        if (($draft['status'] ?? null) !== 'DRAFT' || !is_string($draft['body'] ?? null)
            || !is_string($draft['raw_sha256'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $draft['raw_sha256'])
            || !hash_equals($row['content_sha256'], $this->digest($row['recipient'], $row['subject'], $draft['body']))) {
            throw new \DomainException('gmail_invalid_readback');
        }
        return $draft;
    }

    public function prepareTextEdit(array $row, array $draft, string $body, array $edit): array
    {
        $fence = isset($edit['replace_exact']) ? ['in_place_only'=>true, 'expected_message_id'=>$row['message_id']] : [];
        return [
            'request'=>['version'=>1,'operation'=>'replace','account'=>$row['account'],'case_key'=>$row['case_key'],
                'draft_id'=>$row['draft_id'],'expected_content_sha256'=>$row['content_sha256'],
                'recipient'=>$row['recipient'],'subject'=>$row['subject'],'body'=>$body,
                'text_edit'=>['attempt_id'=>$row['attempt_id'],'message_id'=>$row['message_id'],
                    'raw_sha256'=>$draft['raw_sha256']] + $edit] + $fence,
            'changes'=>['content_sha256'=>$this->digest($row['recipient'], $row['subject'], $body),'error_code'=>null],
            'contactRevision'=>$this->connection->fetchOne('SELECT contact_revision FROM gmail_draft_follow_up WHERE attempt_id=?',
                [$row['attempt_id']]) ?: null,
            'recoveringTextEdit'=>($draft['reused'] ?? null) === true,
            'oldBodySha256'=>hash('sha256', $draft['body']),
            'bodySha256'=>hash('sha256', $body),
        ];
    }

    public function markDeleting(array $row): void
    {
        if (!$this->configured()) throw new \DomainException('gmail_not_configured');
        GmailDraftTracking::register($this->connection, $row);
        $this->connection->update('gmail_draft_follow_up', ['status'=>'deleting'], ['attempt_id'=>$row['attempt_id']]);
        $this->update($row, []);
    }

    public function restoreAfterDeleteRejection(array $row, string $status, bool $deferred = false): void
    {
        $changes = ['status'=>$status];
        if (!$deferred) $changes['checked_at'] = null;
        if ($status === 'unresolved') $changes['due_at'] = null;
        $this->connection->update('gmail_draft_follow_up', $changes, ['attempt_id'=>$row['attempt_id'],'status'=>'deleting']);
    }

    /** The remote call runs outside the database write transaction. */
    public function delete(array $row, string $origin = 'auto'): array
    {
        $this->checkMutationBackoff();
        try {
            $result = $this->gateway->delete($this->request($row, 'delete') + ['draft_id'=>$row['draft_id'], 'origin'=>$origin]);
        } catch (EmailPreparationException $error) {
            throw new \DomainException($error->errorCode);
        } catch (\Throwable) {
            throw new \DomainException('gmail_uncertain');
        }
        if ($rateLimit = $this->noteBackoff($result)) throw $rateLimit;
        if (($result['ok'] ?? null) !== true || ($result['state'] ?? null) !== 'deleted_internal') {
            $code = $result['error_code'] ?? null;
            throw new \DomainException(is_string($code) && preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $code) ? $code : 'gmail_uncertain');
        }
        return $this->deletionReceipt($row, $result);
    }

    /** Read the bound ledger entry. Explicit verification can also settle a confirmed deletion intent. */
    public function deletionStatus(array $row, bool $verifyDraft = false, ?string $confirmDeleted = null): array
    {
        $options = ['deletion_draft_id'=>$row['draft_id'], 'verify_draft'=>$verifyDraft];
        if ($confirmDeleted !== null) $options['confirm_deleted'] = $confirmDeleted;
        try {
            $result = $this->gateway->reconcile($this->request($row, 'reconcile') + $options);
        } catch (EmailPreparationException $error) {
            throw new \DomainException($error->errorCode);
        }
        if ($rateLimit = GmailRateLimited::fromResponse($result)) throw $rateLimit;
        $state = $result['state'] ?? null;
        if (($result['ok'] ?? null) !== true || !in_array($state, ['deleted_internal', 'verified', 'delete_readback_pending'], true)) {
            if ($verifyDraft) $this->recordRecoveredSend($result, array_intersect_key($row,
                array_flip(['attempt_id', 'account', 'content_sha256', 'draft_id'])));
            throw new \DomainException(self::bridgeError($result));
        }
        if ($state === 'deleted_internal') {
            return ['state'=>$state, 'receipt'=>$this->deletionReceipt($row, $result)];
        }
        if ($verifyDraft && $state === 'delete_readback_pending') throw new \DomainException($state);
        foreach (['attempt_id', 'account', 'content_sha256', 'draft_id', 'message_id'] as $key) {
            if (($result[$key] ?? null) !== $row[$key]) throw new \DomainException('gmail_attempt_changed');
        }
        return ['state'=>$state];
    }

    public function reconcileMissingDraft(array $row, string $operator, ?\Closure $commitLocal = null): array
    {
        if (!$this->configured()) throw new \DomainException('gmail_readback_unavailable');
        $startedAt = time();
        $evidence = null;
        $accept = $commitLocal === null ? null : function (array $preview) use ($row, $operator, $startedAt, $commitLocal, &$evidence): void {
            $evidence = $this->missingDraftEvidence($row, $preview, 'preview', $operator, $startedAt);
            $commitLocal($evidence);
        };
        try {
            $result = $this->gateway->reconcile($this->request($row, 'reconcile') + [
                'confirm_missing'=>$row['draft_id'], 'expected_message_id'=>$row['message_id'],
                'commit_missing'=>$commitLocal !== null, 'operator'=>$operator,
            ], $accept);
        } catch (EmailPreparationException $error) {
            throw new \DomainException($error->errorCode);
        }
        $receipt = $this->missingDraftEvidence($row, $result, $commitLocal === null ? 'preview' : 'missing_external', $operator, $startedAt);
        if ($commitLocal !== null && $receipt !== $evidence) throw new \DomainException('gmail_invalid_receipt');
        return $receipt;
    }

    private function missingDraftEvidence(array $row, array $result, string $state, string $operator, int $startedAt): array
    {
        if (($result['ok'] ?? null) !== true) {
            $code = self::bridgeError($result);
            if (!in_array($result['state'] ?? null, ['busy', 'rejected'], true)
                || in_array($code, ['preview', 'verified', 'unchanged', 'deleted_internal', 'missing_external'], true)) {
                throw new \DomainException('gmail_invalid_receipt');
            }
            throw GmailRateLimited::fromResponse($result) ?? new \DomainException($code);
        }
        foreach (['attempt_id', 'account', 'content_sha256', 'draft_id', 'message_id'] as $key) {
            if (($result[$key] ?? null) !== $row[$key]) throw new \DomainException('gmail_attempt_changed');
        }
        $evidence = $result['readback'] ?? null;
        if (!is_array($evidence)) throw new \DomainException('gmail_invalid_receipt');
        $checkedAt = $evidence['checked_at'] ?? null;
        $marker = hash('sha256', $row['account']."\0".$row['attempt_id']).'@drafts.invalid';
        // Drafts from before tracking markers have no marker: the bridge then proves no Sent mail to the same
        // recipient and none with the same subject since creation (incl. Trash/Spam) instead.
        $legacy = ($evidence['legacy_unmarked'] ?? null) === true;
        $markerProof = $legacy
            ? array_key_exists('sent_rfc822_message_id', $evidence) && $evidence['sent_rfc822_message_id'] === null
                && ($evidence['sent_recipient_matches'] ?? null) === 0 && ($evidence['sent_subject_matches'] ?? null) === 0
            : ($evidence['sent_rfc822_message_id'] ?? null) === $marker;
        if (($result['state'] ?? null) !== $state || isset($result['error_code'])
            || ($result['operator'] ?? null) !== $operator || !is_int($checkedAt) || $checkedAt < $startedAt || $checkedAt > time() + 60
            || ($evidence['draft_absent'] ?? null) !== true || ($evidence['message_absent'] ?? null) !== true
            || ($evidence['sent_matches'] ?? null) !== 0 || !$markerProof
            || ($evidence['sent_recipient_subject_matches'] ?? null) !== 0) {
            throw new \DomainException('gmail_invalid_receipt');
        }
        return array_intersect_key($evidence, array_flip(['checked_at', 'draft_absent', 'message_absent', 'sent_matches',
            'sent_rfc822_message_id', 'sent_recipient_subject_matches', 'legacy_unmarked', 'sent_recipient_matches', 'sent_subject_matches']));
    }

    private function recordRecoveredSend(array $result, array $binding): void
    {
        $evidence = $result['tracking'] ?? null;
        if (($result['error_code'] ?? null) !== 'draft_sent' || !is_array($evidence)) return;
        foreach ($binding as $key => $value) {
            if (($evidence[$key] ?? null) !== $value) throw new \DomainException('gmail_tracking_conflict');
        }
        if ($this->tracking?->recordRecoveredSend($evidence) !== 'sent') throw new \DomainException('gmail_tracking_conflict');
    }

    public function bindRestoredDraft(array $row): void
    {
        $this->update($row, ['state'=>'verified','safe_to_retry'=>0,'error_code'=>null]);
        GmailDraftTracking::register($this->connection, $row);
        $this->connection->update('gmail_draft_follow_up', ['status'=>'draft','checked_at'=>null,'due_at'=>null], ['attempt_id'=>$row['attempt_id']]);
        GmailReceiptSync::bindReplacement($this->connection, $row);
    }

    private function deletionReceipt(array $row, array $result): array
    {
        foreach (['attempt_id', 'account', 'content_sha256', 'draft_id'] as $key) {
            if (($result[$key] ?? null) !== $row[$key]) throw new \DomainException('gmail_invalid_receipt');
        }
        $createdAt = strtotime($row['created_at']);
        if (!$this->validId($result['message_id'] ?? null) || !is_int($result['deleted_at'] ?? null) || $createdAt === false
            || $result['deleted_at'] < $createdAt || $result['deleted_at'] > time() + 60) {
            throw new \DomainException('gmail_invalid_receipt');
        }
        return ['attemptId'=>$row['attempt_id'],'draftId'=>$row['draft_id'],'messageId'=>$result['message_id'],'at'=>$result['deleted_at']];
    }

    /** Commit the deletion and its provenance in the same transaction as the run. */
    public function bindDeletion(array $row, array $receipt): void
    {
        $this->bindRemoval($row, 'deleted_internal', $receipt['at'], $receipt['messageId']);
    }

    public function bindMissingDraft(array $row, int $checkedAt): void
    {
        $this->bindRemoval($row, 'missing_external', $checkedAt, $row['message_id']);
    }

    private function bindRemoval(array $row, string $state, int $checkedAt, string $messageId): void
    {
        $this->update($row, ['state'=>$state,'message_id'=>$messageId,'safe_to_retry'=>1,'error_code'=>null]);
        $changes = ['status'=>$state,'reason'=>$state,'resolved_at'=>$checkedAt,'due_at'=>null];
        if ($state === 'deleted_internal') $changes += ['feedback'=>null,'retest_requested_at'=>null];
        $this->connection->update('gmail_draft_follow_up', $changes, ['attempt_id'=>$row['attempt_id']]);
        GmailReceiptSync::bindDeletion($this->connection, $row, $state);
    }

    /** Called under the stage write transaction, before a new writing round can start. */
    public function markReplacing(array $row): void
    {
        GmailDraftTracking::register($this->connection, $row);
        $this->connection->update('gmail_draft_follow_up', ['status'=>'replacing','due_at'=>null], ['attempt_id'=>$row['attempt_id']]);
        $this->update($row, []);
    }

    public function replacementContentHash(array $draft): string
    {
        return $this->digest($draft['recipient'], $draft['subject'], $draft['body']);
    }

    public function prepareReplacement(Finding $finding, array $row, array $draft, ?string $sqlRun = null, bool $checkMx = true): array
    {
        $digest = $this->replacementContentHash($draft);
        if (hash_equals($row['content_sha256'], $digest)) throw new \DomainException('replacement_unchanged');
        if (!$this->configured()) throw new \DomainException('gmail_not_configured');
        try {
            $fingerprint = $this->receiptFingerprint($draft);
            $submission = $this->emails->gmailSubmission($finding, $draft['language'], $draft['fingerprint'], $draft['subject'],
                $draft['body'], $draft['profileId'], $sqlRun, $draft['roundId'] ?? null);
        } catch (EmailPreparationException $error) {
            throw new \DomainException($error->errorCode);
        }
        if ($submission['caseKey'] !== $row['case_key'] || $submission['recipient'] !== $draft['recipient']) {
            throw new \DomainException('stale');
        }
        if ($checkMx) {
            $mx = $this->recipientMx($draft['recipient']);
            if ($mx['code'] !== null) throw new RecipientMxBlocked($mx);
        }
        $changes = ['content_sha256'=>$digest,'recipient'=>$draft['recipient'],'subject'=>$draft['subject'],
            'language'=>$draft['language'],'fingerprint'=>$fingerprint,'stale'=>0,'error_code'=>null];
        $revision = $draft['renderedProfileRevision'] ?? ReportWritingStyle::revisionIdentity($submission['profile']);
        if (array_key_exists('profile_id', $row)) {
            $changes += self::profileReceiptFields($revision);
        } elseif ($revision['id'] !== EmailWritingProfileService::BUILTIN) {
            throw new \DomainException('profile_migration_required');
        }
        return ['request'=>['version'=>1,'operation'=>'replace','account'=>$row['account'],'case_key'=>$row['case_key'],
            'draft_id'=>$row['draft_id'],'expected_message_id'=>$row['message_id'],'in_place_only'=>true,
            'expected_content_sha256'=>$row['content_sha256'],'fingerprint'=>hash('sha256', $fingerprint),
            'recipient'=>$draft['recipient'],'subject'=>$draft['subject'],'body'=>$draft['body']],
            'changes'=>$changes,'contactRevision'=>$submission['contactRevision']];
    }

    /** The caller owns the local receipt fence. */
    public function replace(array $row, array $prepared, string $origin = 'auto'): array
    {
        $this->checkMutationBackoff();
        $recipient = $prepared['request']['recipient'];
        if (empty($prepared['recoveringTextEdit'])) {
            $mx = $this->recipientMx($recipient);
            if ($mx['code'] !== null) throw new RecipientMxBlocked($mx);
        }
        try {
            $result = $this->gateway->replace(['origin'=>$origin] + $prepared['request']);
        } catch (EmailPreparationException $error) {
            if ($error->errorCode === 'gmail_unavailable' && !isset($prepared['request']['text_edit'])) {
                // The socket connection failed before dispatch. An earlier bridge journal may still be open.
                throw new GmailReplacementRejected($error->errorCode, journalClear: false);
            }
            throw new \DomainException($error->errorCode);
        }
        if ($rateLimit = $this->noteBackoff($result)) throw $rateLimit;
        if (($result['ok'] ?? null) !== true || ($result['state'] ?? null) !== 'verified') {
            $code = $result['error_code'] ?? null;
            if ($code === 'recipient_mx_missing' && ($result['state'] ?? null) === 'rejected' && ($result['safe_to_retry'] ?? null) === true) {
                $pending = $result['replacement_pending'] ?? null;
                throw new RecipientMxBlocked(self::bridgeMxRejection($recipient, $result), is_bool($pending) ? $pending : null);
            }
            $error = self::bridgeError($result);
            $pending = $result['replacement_pending'] ?? null;
            $state = $result['state'] ?? null;
            $journalClear = $pending === false && ($state === 'rejected' || ($state === 'busy' && $error === 'busy'));
            $legacyRejection = $pending === null && $state === 'rejected' && in_array($error, ['invalid_request', 'update_unsupported'], true);
            if (!isset($prepared['request']['text_edit']) && ($journalClear || $legacyRejection)) {
                throw new GmailReplacementRejected($error, $journalClear);
            }
            throw new \DomainException($error);
        }
        if (($result['attempt_id'] ?? null) !== $row['attempt_id'] || ($result['account'] ?? null) !== $row['account']
            || ($result['content_sha256'] ?? null) !== $prepared['changes']['content_sha256'] || !$this->validId($result['draft_id'] ?? null)
            || !$this->validId($result['message_id'] ?? null)) throw new \DomainException('gmail_invalid_receipt');
        $inPlaceOnly = !empty($prepared['request']['in_place_only']);
        if ($inPlaceOnly && $result['draft_id'] !== $row['draft_id']) {
            throw new \DomainException('gmail_invalid_receipt');
        }
        if (isset($prepared['request']['text_edit']) && ((!$inPlaceOnly && $result['draft_id'] === $row['draft_id'])
            || $result['message_id'] === $row['message_id']
            || ($result['old_body_sha256'] ?? null) !== $prepared['oldBodySha256'] || ($result['body_sha256'] ?? null) !== $prepared['bodySha256'])) {
            throw new \DomainException('gmail_invalid_receipt');
        }
        return ['changes'=>['draft_id'=>$result['draft_id'],'message_id'=>$result['message_id']] + $prepared['changes'],
            'contactRevision'=>$prepared['contactRevision']];
    }

    public function readReplacement(array $row, array $prepared): array
    {
        $this->checkMutationBackoff();
        $expected = $prepared['changes']['content_sha256'];
        try {
            $receipt = $this->gateway->reconcile($this->request(['content_sha256'=>$expected] + $row, 'reconcile')
                + ['replacement_draft_id'=>$row['draft_id']]
                + array_intersect_key($prepared['request'], array_flip(['expected_message_id','expected_content_sha256','fingerprint','recipient','subject','body'])));
        } catch (EmailPreparationException $error) {
            throw new \DomainException($error->errorCode);
        }
        if ($rateLimit = $this->noteBackoff($receipt)) throw $rateLimit;
        if (($receipt['ok'] ?? null) !== true || ($receipt['state'] ?? null) !== 'verified') {
            throw new \DomainException(self::bridgeError($receipt));
        }
        if (($receipt['unchanged'] ?? null) === true) {
            foreach (['attempt_id', 'account', 'draft_id', 'message_id', 'content_sha256'] as $key) {
                if (($receipt[$key] ?? null) !== $row[$key]) throw new \DomainException('gmail_invalid_readback');
            }
            return ['unchanged'=>true];
        }
        if (($receipt['attempt_id'] ?? null) !== $row['attempt_id'] || ($receipt['account'] ?? null) !== $row['account']
            || !$this->validId($receipt['draft_id'] ?? null) || ($receipt['content_sha256'] ?? null) !== $expected
            || !$this->validId($receipt['message_id'] ?? null) || $receipt['message_id'] === $row['message_id']) {
            throw new \DomainException('gmail_invalid_readback');
        }
        return ['changes'=>['draft_id'=>$receipt['draft_id'], 'message_id'=>$receipt['message_id']] + $prepared['changes'],
            'contactRevision'=>$prepared['contactRevision']];
    }

    private static function bridgeError(array $result): string
    {
        $code = $result['error_code'] ?? null;
        return is_string($code) && preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $code) ? $code : 'gmail_uncertain';
    }

    public function recipientMx(string $recipient, bool $cache = true): array
    {
        return $this->emails->recipientMx($recipient, $cache);
    }

    private static function bridgeMxRejection(string $recipient, array $result): array
    {
        $unknown = ($result['recipient_dns_retryable'] ?? null) === true;
        return ['domain'=>RecipientDomainCheck::domain($recipient), 'status'=>$unknown ? 'unknown' : 'mx_missing',
            'code'=>$unknown ? 'recipient_dns_unknown' : 'recipient_mx_missing'];
    }

    private function requireRecipientMx(string $recipient): void
    {
        $mx = $this->recipientMx($recipient);
        if ($mx['code'] !== null) {
            throw new EmailPreparationException($mx['code'], 'The recipient domain has no confirmed mail exchanger.', 409,
                outputReason: $mx['status']);
        }
    }

    /** Commit the new receipt and its provenance in the same transaction as the run. */
    public function bindReplacement(array $row, array $replacement, bool $preserveEvaluation = false): void
    {
        $changes = $replacement['changes'];
        $this->update($row, $changes);
        GmailDraftTracking::register($this->connection, $changes + $row, $replacement['contactRevision'],
            replacement: true, preserveEvaluation: $preserveEvaluation);
        GmailReceiptSync::bindReplacement($this->connection, $changes + $row);
    }

    private function validId(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $value) === 1;
    }

    private function checkMutationBackoff(): void
    {
        $remaining = GmailReceiptSync::retryAt($this->connection, $this->account) - time();
        if ($remaining > 0) throw new GmailRateLimited($remaining, true, beforeDispatch: true);
    }

    private function noteBackoff(array $result): ?GmailRateLimited
    {
        $rateLimit = GmailRateLimited::fromResponse($result);
        if ($rateLimit !== null) GmailReceiptSync::defer($this->connection, $this->account, time(), $rateLimit->retryAfter);
        return $rateLimit;
    }

    private function acceptResult(Finding $finding, array $row, array $result, bool $reconcile, ?string $contactRevision = null): array
    {
        $matched = ($result['attempt_id'] ?? null) === $row['attempt_id'] && ($result['account'] ?? null) === $row['account']
            && ($result['content_sha256'] ?? null) === $row['content_sha256'];
        $state = $result['state'] ?? '';
        if ($reconcile && $matched && ($result['text_edit_recovery'] ?? null) === true
            && ($result['ok'] ?? null) === false && $state === 'rejected'
            && ($result['draft_id'] ?? null) === $row['draft_id'] && ($result['message_id'] ?? null) === $row['message_id']) {
            // Textedit binds the changed digest together with the stage audit.
            return array_replace($this->receipt($finding, $this->byAttempt($row['attempt_id']), true),
                ['code'=>self::bridgeError($result), 'error'=>is_string($result['error'] ?? null) ? $result['error'] : null]);
        }
        $validId = $this->validId(...);
        if (!$matched || !in_array($state, ['verified', 'pending', 'uncertain', 'verification_failed', 'rejected', 'busy'], true)
            || ($state === 'verified' && (($result['ok'] ?? null) !== true || isset($result['error_code'])
                || !$validId($result['draft_id'] ?? null) || !$validId($result['message_id'] ?? null)))
            || (isset($result['draft_id']) && !$validId($result['draft_id'])) || (isset($result['message_id']) && !$validId($result['message_id']))) {
            $result = $this->failure($row, $row['draft_id'] !== null ? 'verification_failed' : 'uncertain', 'gmail_invalid_receipt');
            $state = $result['state'];
        }
        if ($reconcile && $row['draft_id'] !== null && isset($result['draft_id']) && $row['draft_id'] !== $result['draft_id']) {
            $result = $this->failure($row, 'verification_failed', 'gmail_invalid_receipt');
            $state = 'verification_failed';
        }
        $rateLimit = $this->noteBackoff($result);
        $deferred = $rateLimit === null ? [] : ['retryAfter'=>$rateLimit->retryAfter, 'code'=>GmailRateLimited::CODE,
            'error'=>'Gmail temporarily limited requests. Try again later.'];
        if ($reconcile && $rateLimit !== null) {
            return array_replace($this->receipt($finding, $row, true), $deferred);
        }
        $safe = !$reconcile && in_array($state, ['rejected', 'busy'], true) && ($result['safe_to_retry'] ?? false) === true
            && !isset($result['draft_id']) && !isset($result['message_id']) && $row['draft_id'] === null;
        if ($reconcile && in_array($state, ['rejected', 'busy', 'pending'], true)) $state = $row['draft_id'] !== null ? 'verification_failed' : 'uncertain';
        if ($state === 'busy') $state = $safe ? 'rejected' : 'uncertain';
        $error = $state === 'verified' ? null : ($result['error_code'] ?? 'gmail_uncertain');
        if ($error !== null && (!is_string($error) || !preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $error))) $error = 'gmail_uncertain';
        $changes = ['state' => $state, 'safe_to_retry' => (int)$safe, 'error_code' => $error,
            'draft_id' => $result['draft_id'] ?? $row['draft_id'], 'message_id' => $result['message_id'] ?? $row['message_id'],
            'stale' => (int)((bool)$row['stale'] || !$this->basisCurrent($finding, $row))];
        // Merge against the locked current receipt: late readbacks cannot erase newer proof or unlock a create.
        $this->connection->transactional(function () use ($row, $changes, $contactRevision): void {
            $this->connection->executeStatement('UPDATE gmail_draft_attempt SET receipt_revision=receipt_revision WHERE attempt_id=?', [$row['attempt_id']]);
            $current = $this->byAttempt($row['attempt_id']);
            if ($current === null || in_array($current['state'], ['deleted_internal','missing_external'], true)) return;
            $newId = ($current['draft_id'] === null && $changes['draft_id'] !== null) || ($current['message_id'] === null && $changes['message_id'] !== null);
            $provenNoCreate = (bool)$changes['safe_to_retry'] && $current['draft_id'] === null && $current['message_id'] === null && $current['state'] !== 'verified';
            if ((int)$current['receipt_revision'] !== (int)$row['receipt_revision'] && !$newId && !$provenNoCreate) return;
            if ($current['draft_id'] !== null && $changes['draft_id'] !== null && $current['draft_id'] !== $changes['draft_id']) {
                $changes['state'] = 'verification_failed'; $changes['error_code'] = 'gmail_invalid_receipt';
                $changes['message_id'] = $current['message_id'];
            }
            $changes['draft_id'] = $current['draft_id'] ?? $changes['draft_id'];
            if ($changes['state'] !== 'verified') $changes['message_id'] = $current['message_id'] ?? $changes['message_id'];
            if ($current['state'] === 'verified' && in_array($changes['error_code'], ['draft_removed','draft_sent'], true)) {
                $changes['state'] = 'verified';
            }
            if ($changes['draft_id'] !== null || $changes['message_id'] !== null) $changes['safe_to_retry'] = 0;
            $changes['stale'] = (int)((bool)$current['stale'] || (bool)$changes['stale']);
            $this->update($current, $changes);
            if ($changes['state'] === 'verified' && GmailDraftTracking::available($this->connection)) {
                GmailDraftTracking::register($this->connection, $current, $contactRevision);
            }
        });
        return array_replace($this->receipt($finding, $this->byAttempt($row['attempt_id']), (bool)($result['reused'] ?? false)), $deferred);
    }

    private function receipt(Finding $finding, array $row, bool $reused = false, ?bool $canCreate = null): array
    {
        $stale = (bool)$row['stale'] || !$this->basisCurrent($finding, $row);
        $error = $row['error_code'];
        if ($canCreate === null) {
            $source = $this->emails->initialState($finding, $row['language']);
            $canCreate = (bool)$row['safe_to_retry'] && $this->configured() && $source['eligible']
                && ($source['contact']['channel'] ?? null) === 'email'
                && !GmailDraftTracking::unsettled($this->connection, $finding->getId())
                && !$this->connection->fetchOne('SELECT 1 FROM gmail_draft_attempt WHERE finding_id=? AND account=? AND safe_to_retry=0', [$finding->getId(), $this->account]);
        }
        return ['state' => $row['state'], 'attemptId' => $row['attempt_id'], 'draftId' => $row['draft_id'], 'messageId' => $row['message_id'],
            'gmailUrl' => $row['draft_id'] === null || in_array($row['state'], ['deleted_internal','missing_external'], true)
                ? null : self::draftUrl($row['account']),
            'account' => $row['account'], 'contentSha256'=>$row['content_sha256'], 'writerSource'=>self::receiptRoundSource($row['fingerprint']),
            'textEdit'=>$this->receiptTextEdit($row),
            'profileId' => $row['profile_id'] ?? EmailWritingProfileService::BUILTIN, 'profileRevision' => (int)($row['profile_revision'] ?? 1), 'profileHash' => $row['profile_sha256'] ?? '',
            'stale' => $stale, 'reused' => $reused, 'canCreate' => $canCreate,
            'safeToRetry' => (bool)$row['safe_to_retry'], 'code' => $error,
            'error' => $error === null ? null : ($row['safe_to_retry'] ? 'No Gmail draft was created by this attempt. Fix the connection or refresh the case, then explicitly try again.'
                : ($row['draft_id'] !== null ? 'A Gmail draft was created, but its current contents could not be verified. Check this attempt; do not create another draft.' : 'The Gmail result is uncertain. Check this attempt; do not create another draft.'))];
    }

    public static function draftUrl(string $account): string
    {
        return 'https://mail.google.com/mail/?authuser='.rawurlencode($account).'#drafts';
    }

    private function receiptTextEdit(array $row): ?array
    {
        if ($row['state'] !== 'verified' || !$this->connection->fetchOne("SELECT 1 FROM sqlite_master WHERE name='disclosure_stage_run'")) return null;
        $body = $this->connection->fetchOne("SELECT json_extract(details,'$.gmailTextEdit.body') FROM disclosure_stage_run
            WHERE finding_id=? AND json_extract(details,'$.gmailReceipt.attemptId')=?
                AND json_extract(details,'$.gmailTextEdit.contentSha256')=? ORDER BY rowid DESC LIMIT 1",
            [$row['finding_id'], $row['attempt_id'], $row['content_sha256']]);
        if (!is_string($body) || !hash_equals($row['content_sha256'], self::contentHash($row['account'], $row['recipient'], $row['subject'], $body))) return null;
        return ['recipient'=>$row['recipient'], 'subject'=>$row['subject'], 'body'=>$body];
    }

    /** Legacy receipts store just the preview hash. Round receipts also identify the locally reviewed revision. */
    private function receiptFingerprint(array $input): string
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $input['fingerprint'])) {
            throw new EmailPreparationException('stale_preview', 'Review the current draft before creating a Gmail draft.', 409);
        }
        if (!array_key_exists('roundId', $input) && !array_key_exists('jobId', $input) && !array_key_exists('contactBasis', $input)) {
            return $input['fingerprint'];
        }
        if (!is_string($input['roundId'] ?? null) || !Uuid::isValid($input['roundId'])
            || !is_string($input['jobId'] ?? null) || !Uuid::isValid($input['jobId'])
            || !is_string($input['contactBasis'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $input['contactBasis'])) {
            throw new EmailPreparationException('gmail_invalid_input', 'Reopen the selected email revision in the case.', 400);
        }
        return self::ROUND_SOURCE.implode(':', [$input['roundId'], $input['jobId'], $input['contactBasis'], $input['fingerprint']]);
    }

    private function basisCurrent(Finding $finding, array $row): bool
    {
        $profile = $row['profile_id'] ?? EmailWritingProfileService::BUILTIN;
        if (!str_starts_with($row['fingerprint'], self::ROUND_SOURCE)) {
            return $this->emails->draftBasisCurrent($finding, $row['language'], $row['fingerprint'], $profile);
        }
        $source = self::receiptRoundSource($row['fingerprint']);
        $draft = $source === null ? null : $this->currentRoundDraft($finding, $row, $source);
        if ($draft === null) return false;
        // Older round receipts recorded the built-in preview profile.
        $revision = $draft['renderedProfileRevision'];
        return $profile === $draft['profileId'] || ($profile === $revision['id']
            && (int) $row['profile_revision'] === $revision['revision']
            && hash_equals($revision['hash'], $row['profile_sha256']));
    }

    private static function profileReceiptFields(array $revision): array
    {
        return ['profile_id'=>$revision['id'], 'profile_revision'=>$revision['revision'], 'profile_sha256'=>$revision['hash']];
    }

    private function currentRoundDraft(Finding $finding, array $row, array $source): ?array
    {
        if ($this->emailQueue === null) return null;
        [$roundId, $jobId, $contactBasis, $fingerprint] = $source;
        try {
            $draft = $this->emailQueue->draft($finding, $roundId, $jobId, $contactBasis);
            return $draft['roundId'] === $roundId && $draft['jobId'] === $jobId && $draft['contactBasis'] === $contactBasis
                && $draft['language'] === $row['language'] && $draft['recipient'] === $row['recipient']
                && hash_equals($draft['fingerprint'], $fingerprint) ? $draft : null;
        } catch (\Throwable) {
            return null;
        }
    }

    public static function receiptRoundSource(string $fingerprint): ?array
    {
        if (!str_starts_with($fingerprint, self::ROUND_SOURCE)) return null;
        $source = explode(':', substr($fingerprint, strlen(self::ROUND_SOURCE)));
        return count($source) === 4 ? $source : null;
    }

    private function verifyStageDispatch(Finding $finding, array $row, array $input): void
    {
        $approval = $input['stageGmailApproval'] ?? null;
        if (!$this->connection->fetchOne("SELECT 1 FROM sqlite_master WHERE name='lbb_disclosure_guard_v1'")) {
            if ($approval !== null) throw $this->stalePreview();
            return;
        }
        $reviewHash = $input['stageReviewHash'] ?? null;
        if ($approval !== null && !is_string($reviewHash)) throw $this->stalePreview();
        $hostname = strtolower(rtrim($finding->getDomain()->getHostname(), '.'));
        $stage = $reviewHash === null ? null : $this->connection->fetchAssociative("SELECT id,details,history,reason FROM disclosure_stage_run
            WHERE COALESCE(json_extract(details,'$.gmailAttemptId'),id)=? AND finding_id=? AND stage=5 AND state='running'
                AND json_type(details,'$.gmailDispatch')='integer'", [$row['attempt_id'], $finding->getId()]);
        if ($stage === false) throw $this->conflict();
        $unsent = $reviewHash === null ? '' : DisclosureStageGuard::unsentAttemptCondition($this->connection);
        if ($this->connection->fetchOne("SELECT 1 FROM lbb_disclosure_guard_v1 g WHERE resource_key IN (?,?) AND g.state<>'missing_external'
            AND (? IS NULL OR item_ref IS NOT ?)".$unsent.' LIMIT 1', ['finding:'.$finding->getId(),'host:'.$hostname,$reviewHash,$stage['id'] ?? null])) {
            throw $this->conflict();
        }
        if ($reviewHash === null) return;
        $hosts = $this->connection->fetchFirstColumn("SELECT substr(resource_key,6) FROM pipeline_claim
            WHERE item_id=? AND released_at IS NULL AND resource_key LIKE 'host:%'", [$stage['id']]);
        if (!in_array($hostname, $hosts, true)) throw $this->conflict();
        $details = json_decode($stage['details'], true, flags: JSON_THROW_ON_ERROR);
        $storedApproval = $details['gmailApproved'] ?? null;
        if (($storedApproval !== null || ($details['gmail'] ?? null) === 'batch')
            && DisclosureStageQueue::gmailApprovalAccount($storedApproval) !== $row['account']) {
            throw new EmailPreparationException('gmail_account_changed', 'The configured Gmail account changed. Review the batch account again.', 409);
        }
        if ($approval !== null || is_array($storedApproval)) {
            $lead = DisclosureStageQueue::currentRun($this->connection, $finding->getId());
            if (!is_array($approval) || $approval !== $storedApproval || ($lead['id'] ?? null) !== $stage['id']
                || $lead['finding_id'] !== $finding->getId() || $lead['state'] !== 'running') {
                throw $this->stalePreview();
            }
        }
        $caseHosts = DisclosureGrouping::caseHosts($this->connection, [$finding->getId(), ...array_keys($details['members'] ?? [])]);
        $platform = DisclosureGrouping::boundPlatformStatus($this->connection, $caseHosts, $details);
        $hold = $platform['hold'] ?? ($platform['platform'] !== ($details['platform'] ?? null) ? 'platform_contact_changed' : null);
        if ($hold !== null) throw new EmailPreparationException($hold, 'The disclosure platform binding has changed.', 409);
        $guard = new DisclosureStageGuard($this->connection, new OperatorDirectory($this->connection));
        if ($guard->needsContactOverride(['finding_id'=>$finding->getId(), 'details'=>$details])) {
            throw new EmailPreparationException('operator_contacted', 'A prior report already covers this operator.', 409);
        }
        $hash = $details['reviewHash'] ?? null;
        $draft = $this->emailQueue?->draft($finding, $input['roundId'], $input['jobId'], $input['contactBasis'], withReviewMembers: true);
        if (!is_string($hash) || !is_string($reviewHash) || !$draft
            || !DisclosureStageQueue::matchesWriterSelection($details, $finding->getId(), $draft['selection'])
            || !hash_equals($hash, DisclosureStageQueue::reviewHash($draft))
            || !hash_equals($hash, $reviewHash) || !hash_equals($row['content_sha256'], $this->digest($draft['recipient'], $draft['subject'], $draft['body']))) {
            throw new EmailPreparationException('stale_preview', 'The reviewed draft changed. Reopen the case before creating a draft.', 409);
        }
        if ($approval !== null && !DisclosureStageQueue::gmailApprovalMatches($approval, $stage['id'], $hostname, $reviewHash, $draft)) {
            throw $this->stalePreview();
        }
        $stage['details'] = $details;
        $stage['history'] = json_decode($stage['history'], true, flags: JSON_THROW_ON_ERROR);
        try {
            DisclosureStageQueue::assertAuditedDraft($this->connection, $stage, $draft);
        } catch (\DomainException $error) {
            throw new EmailPreparationException($error->getMessage(), 'The disclosure needs a new external audit.', 409);
        }
    }

    private function request(array $row, string $operation): array
    {
        return ['version' => 1, 'operation' => $operation, 'account' => $row['account'], 'attempt_id' => $row['attempt_id'], 'case_key' => $row['case_key'], 'content_sha256' => $row['content_sha256']];
    }
    private function failure(array $row, string $state, string $code, bool $safe = false): array
    {
        return ['ok' => false, 'state' => $state, 'attempt_id' => $row['attempt_id'], 'account' => $row['account'], 'content_sha256' => $row['content_sha256'], 'error_code' => $code, 'safe_to_retry' => $safe];
    }
    private function update(array $row, array $changes): void
    {
        $this->connection->update('gmail_draft_attempt', $changes + ['receipt_revision' => (int)$row['receipt_revision'] + 1, 'updated_at' => (new \DateTimeImmutable())->format(DATE_ATOM)], ['attempt_id' => $row['attempt_id']]);
    }
    private function latest(Finding $finding): ?array
    {
        return $this->connection->fetchAssociative('SELECT * FROM gmail_draft_attempt WHERE finding_id=? AND account=? ORDER BY safe_to_retry ASC, rowid DESC LIMIT 1', [$finding->getId(), $this->account]) ?: null;
    }
    private function byAttempt(string $id): ?array { return $this->connection->fetchAssociative('SELECT * FROM gmail_draft_attempt WHERE attempt_id=?', [$id]) ?: null; }
    private function available(): bool { return (bool)$this->connection->fetchOne("SELECT 1 FROM sqlite_master WHERE type='table' AND name='gmail_draft_attempt'"); }
    private function configured(): bool { return filter_var($this->account, FILTER_VALIDATE_EMAIL) !== false && $this->gateway->configured(); }
    private function requireSettled(Finding $finding): void
    {
        if (GmailDraftTracking::unsettled($this->connection, $finding->getId())) {
            throw new EmailPreparationException('gmail_status_unresolved', 'Check the missing Gmail draft before creating another draft.', 409);
        }
    }
    private function digest(string $recipient, string $subject, string $body): string
    {
        return self::contentHash($this->account, $recipient, $subject, $body);
    }

    public static function contentHash(string $account, string $recipient, string $subject, string $body): string
    {
        return hash('sha256', $account."\0".$recipient."\0".$subject."\0".$body);
    }
    private function stalePreview(): EmailPreparationException
    {
        return new EmailPreparationException('stale_preview', 'The selected email revision or contact has changed. Reopen the draft in the case.', 409);
    }

    private function conflict(): EmailPreparationException { return new EmailPreparationException('gmail_attempt_exists', 'A Gmail attempt is already recorded for this case. Check that attempt instead of creating another draft.', 409); }
}
