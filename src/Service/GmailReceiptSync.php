<?php

declare(strict_types=1);

namespace App\Service;

use App\Pipeline\Legacy\LegacySource;
use App\Pipeline\Operator\{ExactHost, OperatorDirectory};
use Doctrine\DBAL\Connection;
use Symfony\Component\Uid\Uuid;

/** Import local bridge receipts and optionally check their exact message IDs in Sent. */
final class GmailReceiptSync
{
    public const SENT_SQL = "(status='sent' OR sent_at IS NOT NULL)";

    private readonly string $account;

    public function __construct(
        private readonly Connection $db,
        private readonly GmailDraftGatewayInterface $gateway,
        private readonly SettingsService $settings,
        private readonly DisclosureRecordService $disclosures,
        string $account = '',
    ) {
        $this->account = strtolower(trim($account));
    }

    public function pending(?int $now = null): bool
    {
        return filter_var($this->account, FILTER_VALIDATE_EMAIL) && $this->gateway->configured()
            && self::available($this->db)
            && $this->due($this->read('receipts'), $now ?? time());
    }

    public static function available(Connection $db): bool
    {
        return (bool)$db->fetchOne("SELECT 1 FROM sqlite_master WHERE type='table' AND name='gmail_sync_receipt'");
    }

    /** Keep contact evidence even if the original finding is later removed. */
    public static function rememberSentDraft(Connection $db, array $attempt, string $message, string $match, int $sentAt): void
    {
        if (!self::available($db)) return;
        $host = self::host($db->fetchOne('SELECT d.hostname FROM finding f JOIN domain d ON d.id=f.domain_id WHERE f.id=?',
            [$attempt['finding_id']]));
        if ($host === null) return;
        $key = hash('sha256', 'lbb'."\0".$attempt['attempt_id']);
        $marker = $match === 'lbb_marker' ? hash('sha256', $attempt['account']."\0".$attempt['attempt_id']).'@drafts.invalid' : null;
        $recipient = self::host(substr(strrchr($attempt['recipient'], '@') ?: '', 1));
        self::storeReceipt($db, [self::receiptId($attempt['account'], $key), $attempt['account'], $attempt['finding_id'], $host,
            self::operatorAt($db, $host, $sentAt), $attempt['draft_id'], $message, $marker, $recipient, $sentAt, 'sent']);
    }

    public static function bindReplacement(Connection $db, array $attempt): void
    {
        if (!self::available($db)) return;
        $key = hash('sha256', 'lbb'."\0".$attempt['attempt_id']);
        $db->update('gmail_sync_receipt', ['draft_id'=>$attempt['draft_id'],'message_id'=>$attempt['message_id'],
            'recipient_domain'=>self::host(substr(strrchr($attempt['recipient'], '@') ?: '', 1)), 'status'=>'draft'],
            ['id'=>self::receiptId($attempt['account'], $key)]);
    }

    public static function bindDeletion(Connection $db, array $attempt, string $status = 'deleted_internal'): void
    {
        if (!self::available($db)) return;
        $key = hash('sha256', 'lbb'."\0".$attempt['attempt_id']);
        $db->update('gmail_sync_receipt', ['status'=>$status], ['id'=>self::receiptId($attempt['account'], $key)]);
    }

    private function due(array $progress, int $now): bool
    {
        return ($progress['leaseUntil'] ?? 0) <= $now
            && (!$this->settings->gmailSentSyncEnabled() || self::retryAt($this->db, $this->account) <= $now)
            && ($this->runActive($progress, $this->settings->gmailSyncMaxMessages())
                || ($progress['at'] ?? 0) <= $now - 60 * $this->settings->gmailTrackingIntervalMinutes());
    }

    private function runActive(array $progress, int $maximum): bool
    {
        if (!array_key_exists('runUsed', $progress)) return ($progress['offset'] ?? 0) > 0;
        return $progress['runUsed'] !== null && $progress['runUsed'] < $maximum;
    }

    public function once(?int $now = null): ?array
    {
        $now ??= time();
        if (!$this->pending($now)) return null;
        $progress = $this->db->transactional(function () use ($now): ?array {
            $this->db->executeStatement('UPDATE setting SET value=value WHERE 0');
            $progress = $this->read('receipts');
            if (!$this->due($progress, $now)) return null;
            $this->save('receipts', array_replace($progress, ['leaseUntil'=>$now + 120]));
            return $progress;
        });
        if ($progress === null) return null;
        $offset = $progress['offset'] ?? 0;
        $scanSent = $this->settings->gmailSentSyncEnabled();
        $maximum = $this->settings->gmailSyncMaxMessages();
        $used = $this->runActive($progress, $maximum) ? ($progress['runUsed'] ?? 0) : 0;
        $remaining = $maximum - $used;
        $limit = min(12, $remaining);
        $request = ['version'=>1, 'operation'=>'sync', 'account'=>$this->account, 'offset'=>$offset, 'scan_sent'=>$scanSent,
            'limit'=>$limit, 'message_budget'=>$remaining, 'fresh_run'=>$used === 0];
        $requestStarted = time();
        try {
            $response = $this->gateway->sync($request);
        } catch (\Throwable) {
            $response = [];
        }

        $messages = $response['messages_checked'] ?? null;
        $next = $response['next_offset'] ?? null;
        $rateLimit = GmailRateLimited::fromResponse($response);
        $receivedAt = $now + max(0, time() - $requestStarted);
        $valid = ($response['ok'] ?? false) === true && ($response['state'] ?? null) === 'synced'
            && ($response['account'] ?? null) === $this->account && isset($response['receipts']) && is_array($response['receipts'])
            && array_is_list($response['receipts']) && count($response['receipts']) <= $limit
            && ($response['checked'] ?? null) === count($response['receipts'])
            && is_int($messages) && $messages >= 0 && $messages <= $remaining
            && is_int($response['errors'] ?? null) && $response['errors'] >= 0 && $response['errors'] <= $limit
            && array_key_exists('next_offset', $response)
            && ($next === null || (is_int($next) && $next >= $offset + $response['checked'] && $next <= $offset + $limit
                && ($next > $offset || $messages === $remaining)));
        $state = $this->db->transactional(function () use ($now, $receivedAt, $progress, $offset, $used, $maximum, $messages, $next, $response, $valid, $rateLimit): string {
            $this->db->executeStatement('UPDATE setting SET value=value WHERE 0');
            if (($this->read('receipts')['leaseUntil'] ?? null) !== $now + 120) return 'unavailable';
            $version = self::bridgeVersion($response) ?? ($progress['version'] ?? null);
            $counts = $used > 0 && isset($progress['counts']) ? $progress['counts'] : ['checked'=>0, 'sent'=>0, 'deleted'=>0, 'errors'=>0];
            if ($rateLimit !== null) {
                self::defer($this->db, $this->account, $receivedAt, $rateLimit->retryAfter);
                if (is_int($messages) && $messages >= 0) $used += min($messages, $maximum - $used);
                $this->save('receipts', ['at'=>$now, 'counts'=>$counts, 'offset'=>$offset,
                    'runUsed'=>$used < $maximum ? $used : null, 'version'=>$version]);
                return 'busy';
            }
            $counts['errors'] += $valid ? $response['errors'] : 1;
            if ($valid) {
                $counts['checked'] += $response['checked'];
                $used += max($messages, $response['checked']);
                foreach ($response['receipts'] as $receipt) {
                    $state = $this->import($receipt, $now);
                    if ($state === null) ++$counts['errors'];
                    if (in_array($state, ['sent', 'deleted'], true)) ++$counts[$state];
                }
            }
            $this->save('receipts', ['at'=>$now, 'counts'=>$counts, 'offset'=>$valid ? ($next ?? 0) : $offset,
                'runUsed'=>$valid && $next !== null && $used < $maximum ? $used : null, 'version'=>$version]);

            return $counts['errors'] ? 'unavailable' : 'synced';
        });
        return ['job'=>'receipts', 'state'=>$state];
    }

    private function import(mixed $receipt, int $now): ?string
    {
        if (!is_array($receipt) || !is_string($receipt['id'] ?? null) || !preg_match('/^[0-9a-f]{64}$/D', $receipt['id'])) return null;
        $status = $receipt['status'] ?? null;
        if (!in_array($status, ['draft', 'sent', 'deleted'], true)) return null;
        $draft = self::safeId($receipt['draft_id'] ?? null);
        $message = self::safeId($receipt['message_id'] ?? null);
        $marker = $receipt['marker'] ?? null;
        if (!is_string($marker) || strlen($marker) > 255 || !preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._+=-]{0,126}@[a-zA-Z0-9.-]+$/D', $marker)) $marker = null;
        if ($draft === null && $message === null && $marker === null) return null;
        $sentAt = $receipt['sent_at'] ?? null;
        $recipient = self::host($receipt['recipient_domain'] ?? null);
        $host = self::host($receipt['hostname'] ?? null);
        [$cases, $attempt] = $this->caseScope($receipt, $host);
        if (($attempt['state'] ?? null) === 'missing_external' && $status !== 'sent') return 'unchanged';
        if ($attempt && GmailDraftTracking::available($this->db)) {
            $proof = $this->db->fetchAssociative('SELECT status,reason,sent_at,sent_message_id FROM gmail_draft_follow_up
                WHERE attempt_id=?', [$attempt['attempt_id']]);
            if (in_array($proof['status'] ?? null, ['deleting','deleted_internal'], true)) return 'unchanged';
            if (($proof['status'] ?? null) === 'replacing' && $status !== 'sent') return 'unchanged';
            if (($proof['reason'] ?? null) === 'replaced_internal' && $status !== 'sent') {
                $replacement = $this->db->fetchOne("SELECT json_extract(details,'$.gmailReceipt.messageId')
                    FROM disclosure_stage_run WHERE COALESCE(json_extract(details,'$.gmailAttemptId'),id)=?", [$attempt['attempt_id']]);
                $replacement = $replacement ?: $attempt['message_id'];
                if (!is_string($replacement) || $draft !== $attempt['draft_id']
                    || ($receipt['replacement_message_id'] ?? null) !== $replacement) return 'unchanged';
            }
            if (($proof['status'] ?? null) === 'sent' && $proof['sent_at'] !== null && $proof['sent_message_id'] !== null) {
                // This also backfills cases bundled into a report whose reply already ended polling.
                $status = 'sent';
                $sentAt = (int)$proof['sent_at'];
                $message = self::safeId($proof['sent_message_id']);
            }
        }
        // A sync response fetched around a text edit can still refer to the other draft revision.
        if ($status !== 'sent' && ($attempt['draft_id'] ?? null) !== null && $draft !== $attempt['draft_id']) return 'unchanged';
        if ($status === 'sent' && (!$message || !$recipient || !is_int($sentAt) || $sentAt < 1 || $sentAt > $now + 60)) return null;
        $host ??= $cases ? self::host(reset($cases)) : null;
        $id = self::receiptId($this->account, $receipt['id']);
        $previous = $this->db->fetchAssociative('SELECT status,message_id,sent_at,hostname,operator_ref FROM gmail_sync_receipt WHERE id=?', [$id]);
        if (($previous['status'] ?? null) === 'missing_external' && $status !== 'sent') return 'unchanged';
        if (($previous['status'] ?? null) === 'sent') {
            if ($status !== 'sent') return 'unchanged';
            if ($previous['message_id'] !== $message || (int)$previous['sent_at'] !== $sentAt) return 'unchanged';
        }
        if (($previous['status'] ?? null) === 'deleted' && $status === 'draft' && ($receipt['draft_seen'] ?? false) !== true) {
            return 'unchanged';
        }

        $host = $previous['hostname'] ?? $host;
        $operator = $previous['operator_ref'] ?? ($status === 'sent' && $host !== null ? self::operatorAt($this->db, $host, $sentAt) : null);
        self::storeReceipt($this->db, [$id, $this->account, $cases ? array_key_first($cases) : null, $host, $operator,
            $draft, $message, $marker, $recipient, $status === 'sent' ? $sentAt : null, $status]);

        if ($status === 'sent') {
            if (($attempt['state'] ?? null) === 'missing_external') {
                // A late Sent receipt overrides an operator-confirmed vanished draft: never offer a retry for a sent attempt.
                $this->db->executeStatement("UPDATE gmail_draft_attempt SET state='verified', safe_to_retry=0, updated_at=?
                    WHERE attempt_id=? AND state='missing_external' AND NOT EXISTS (SELECT 1 FROM gmail_draft_attempt o
                        WHERE o.account=gmail_draft_attempt.account AND o.case_key=gmail_draft_attempt.case_key
                        AND o.safe_to_retry=0 AND o.attempt_id<>gmail_draft_attempt.attempt_id)",
                    [(new \DateTimeImmutable())->format(DATE_ATOM), $attempt['attempt_id']]);
                // If a newer attempt already holds the active slot, the Sent receipt below still records the contact.

            }
            foreach (array_keys($cases) as $finding) {
                $entry = $attempt['attempt_id'] ?? (string)Uuid::v5(Uuid::fromString(Uuid::NAMESPACE_OID), $this->account."\0".$message."\0".$finding);
                $this->disclosures->recordGmailSent($finding, $entry, $attempt['recipient'] ?? $recipient, $sentAt);
            }
        }
        return $status === ($previous['status'] ?? null) ? 'unchanged' : $status;
    }

    private static function receiptId(string $account, string $key): string
    {
        return hash('sha256', $account."\0".$key);
    }

    private static function storeReceipt(Connection $db, array $values): void
    {
        $db->executeStatement('INSERT INTO gmail_sync_receipt (id,account,finding_id,hostname,operator_ref,draft_id,message_id,marker,recipient_domain,sent_at,status)
            VALUES (?,?,?,?,?,?,?,?,?,?,?) ON CONFLICT(id) DO UPDATE SET
                finding_id=COALESCE(excluded.finding_id,gmail_sync_receipt.finding_id),
                hostname=COALESCE(excluded.hostname,gmail_sync_receipt.hostname),
                operator_ref=COALESCE(excluded.operator_ref,gmail_sync_receipt.operator_ref),
                draft_id=COALESCE(excluded.draft_id,gmail_sync_receipt.draft_id),
                message_id=COALESCE(excluded.message_id,gmail_sync_receipt.message_id),
                marker=COALESCE(excluded.marker,gmail_sync_receipt.marker),
                recipient_domain=COALESCE(excluded.recipient_domain,gmail_sync_receipt.recipient_domain),
                sent_at=excluded.sent_at,status=excluded.status WHERE gmail_sync_receipt.account=excluded.account', $values);
    }

    private static function operatorAt(Connection $db, string $host, int $at): ?string
    {
        if (!$db->fetchOne("SELECT 1 FROM sqlite_master WHERE name='operator_host'")) return null;
        return (new OperatorDirectory($db))->resolve($host, null, new \DateTimeImmutable('@'.$at))['operatorRef'] ?? null;
    }

    private function caseScope(array $receipt, ?string $hostname): array
    {
        $instance = $this->db->fetchOne("SELECT 1 FROM sqlite_master WHERE name='report_source_contract'")
            ? $this->db->fetchOne('SELECT source_instance_id FROM report_source_contract WHERE id=1') : null;
        $caseKey = $receipt['case_key'] ?? null;
        if (is_string($caseKey) && preg_match('/^[0-9a-f]{64}$/D', $caseKey)) {
            $attempt = GmailDraftTracking::receiptsAvailable($this->db) ? $this->db->fetchAssociative(
                'SELECT a.attempt_id,a.state,a.recipient,a.finding_id,a.draft_id,a.message_id,d.hostname FROM gmail_draft_attempt a
                JOIN finding f ON f.id=a.finding_id JOIN domain d ON d.id=f.domain_id
                WHERE a.account=? AND a.case_key=? AND a.attempt_id=?',
                [$this->account, $caseKey, self::safeId($receipt['attempt_id'] ?? null)]
            ) : false;
            if ($attempt) return [[$attempt['finding_id']=>$attempt['hostname']], $attempt];
            // The ledger can outlive the application receipt after a restore. Its case key is bound to this installation.
            if ($instance) {
                foreach ($this->db->iterateKeyValue('SELECT f.id,d.hostname FROM finding f JOIN domain d ON d.id=f.domain_id') as $id => $host) {
                    if (hash_equals(hash('sha256', $instance."\0".$id), $caseKey)) {
                        return [[$id=>$host], null];
                    }
                }
            }
            return [[], null];
        }

        $legacyCase = self::safeId($receipt['legacy_case'] ?? null);
        $revision = $receipt['legacy_version'] ?? null;
        $findingId = $receipt['finding_id'] ?? null;
        $source = $receipt['source_instance_id'] ?? null;
        if (is_string($findingId) && Uuid::isValid($findingId) && ($source === null || $instance === $source)) {
            $host = $this->db->fetchOne('SELECT d.hostname FROM finding f JOIN domain d ON d.id=f.domain_id WHERE f.id=?', [$findingId]);
            if ($host && ($hostname === null || self::host($host) === $hostname)) return [[$findingId=>$host], null];
        }
        if ($legacyCase !== null && is_int($revision) && $revision > 0) {
            $cases = $this->db->fetchAllKeyValue('SELECT f.id,d.hostname FROM finding f JOIN domain d ON d.id=f.domain_id WHERE instr(f.private_notes,?)>0',
                [LegacySource::MARKER.'case='.$legacyCase.' version='.$revision.' ]']);
            return [$hostname === null ? $cases : array_filter($cases, static fn (string $host): bool => self::host($host) === $hostname), null];
        }

        return [[], null];
    }

    public function status(): array
    {
        $receipts = $this->read('receipts');
        $draft = $this->read('draft');
        [$latest, $earlier] = ($draft['at'] ?? 0) > ($receipts['at'] ?? 0) ? [$draft, $receipts] : [$receipts, $draft];
        return ['receipts'=>$receipts, 'draft'=>$draft, 'version'=>$latest['version'] ?? $earlier['version'] ?? null];
    }

    public static function noteDraftCheck(Connection $db, string $account, int $now, ?string $old, string $state, array $response = []): void
    {
        $db->transactional(static function () use ($db, $account, $now, $old, $state, $response): void {
            $db->executeStatement('UPDATE setting SET value=value WHERE 0');
            $key = self::key($account, 'draft');
            $previous = self::state($db, $key);
            if (($previous['at'] ?? 0) > $now) return;
            self::store($db, $key, [
                'at'=>$now, 'version'=>self::bridgeVersion($response) ?? ($previous['version'] ?? null),
                'counts'=>['checked'=>1, 'sent'=>(int)($state === 'sent' && $old !== 'sent'),
                    'deleted'=>(int)($state === 'deleted' && $old !== 'deleted'), 'errors'=>(int)($state === 'unavailable')],
            ]);
        });
    }

    public static function retryAt(Connection $db, string $account): int
    {
        return (int) $db->fetchOne('SELECT value FROM setting WHERE id=?', [self::key($account, 'backoff')]);
    }

    public static function defer(Connection $db, string $account, int $now, int $retryAfter): void
    {
        $db->executeStatement('INSERT INTO setting (id,value,updated_at) VALUES (?,?,?)
            ON CONFLICT(id) DO UPDATE SET value=excluded.value,updated_at=excluded.updated_at
            WHERE CAST(setting.value AS INTEGER)<CAST(excluded.value AS INTEGER)',
            [self::key($account, 'backoff'), (string) ($now + $retryAfter), date('Y-m-d H:i:s')]);
    }

    private function read(string $type): array
    {
        return self::state($this->db, self::key($this->account, $type));
    }

    private function save(string $type, array $data): void
    {
        self::store($this->db, self::key($this->account, $type), $data);
    }

    private static function key(string $account, string $type): string
    {
        return 'gmail.sync.'.$type.'.'.hash('sha256', $account);
    }

    private static function state(Connection $db, string $key): array
    {
        $data = json_decode($db->fetchOne('SELECT value FROM setting WHERE id=?', [$key]) ?: '[]', true);
        return is_array($data) ? $data : [];
    }

    private static function store(Connection $db, string $key, array $data): void
    {
        $db->executeStatement('INSERT INTO setting (id,value,updated_at) VALUES (?,?,?)
            ON CONFLICT(id) DO UPDATE SET value=excluded.value,updated_at=excluded.updated_at',
            [$key, json_encode($data, JSON_THROW_ON_ERROR), date('Y-m-d H:i:s')]);
    }

    private static function bridgeVersion(array $response): ?string
    {
        $value = $response['bridge_version'] ?? null;
        return is_string($value) && preg_match('/^\d{1,3}\.\d{1,3}\.\d{1,3}$/D', $value) ? $value : null;
    }

    private static function safeId(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^[a-zA-Z0-9_-]{1,128}$/D', $value) ? $value : null;
    }

    private static function host(mixed $value): ?string
    {
        if (!is_string($value)) return null;
        try {
            return ExactHost::normalize($value);
        } catch (\InvalidArgumentException) {
            return null;
        }
    }
}
