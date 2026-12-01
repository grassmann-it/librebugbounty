<?php

declare(strict_types=1);

namespace App\Service;

use App\Doctrine\SqliteConnection;
use App\Dto\ContactDiscoveryResult;
use App\Entity\Finding;
use App\Repository\FindingRepository;
use App\Value\RegistrableDomain;
use Doctrine\DBAL\{ArrayParameterType, Connection, ParameterType};
use Symfony\Component\Uid\Uuid;

final class DisclosureStageAdmin
{
    private const REPRODUCTION_FAILURES = ['cribrum_failed', 'reproduction_failed'];

    public function __construct(
        private readonly Connection $db,
        private readonly DisclosureStageQueue $queue,
        private readonly DisclosureStageGuard $guard,
        private readonly FindingRepository $findings,
        private readonly ContactRouteService $contacts,
        private readonly GmailBridgeLedger $ledger,
        private readonly PublishedContactPage $pages,
    ) {}

    public function closeDuplicate(string $host, string $runId, bool $apply, ?string $expected = null): array
    {
        $read = function () use ($host, $runId): array {
            $obsolete = $this->readRun($runId);
            $current = $this->queue->current($obsolete['finding_id']);
            if ($obsolete['hostname'] !== $host || $current === null || $current['id'] === $runId
                || $current['finding_id'] !== $obsolete['finding_id'] || $current['stage'] !== 1
                || $current['state'] !== 'blocked' || $current['reason'] !== 'duplicate'
                || $obsolete['stage'] >= 5 || $obsolete['state'] !== 'done' || $obsolete['reason'] !== null
                || !empty($obsolete['details']['members']) || !empty($obsolete['details']['duplicates'])
                || isset($obsolete['details']['evidenceLead']) || isset($current['details']['round'])) {
                throw new \DomainException('duplicate_not_closable');
            }
            $round = $obsolete['details']['round'] ?? null;
            if ($round === null || !$this->db->fetchOne("SELECT 1 FROM ai_text_round WHERE id=? AND finding_id=? AND state='open'",
                [$round, $obsolete['finding_id']]) || $this->db->fetchOne("SELECT 1 FROM ai_text_job
                WHERE round_id=? AND state IN ('queued','running','unknown','timeout_unknown','timeout')", [$round])) {
                throw new \DomainException('round_not_settled');
            }
            $this->queue->assertUndispatched($obsolete);
            $this->queue->assertUndispatched($current);
            $this->queue->assertFirstContactEditable($obsolete['finding_id'], $round);
            if (!$this->guard->canReserve($current, $host)) throw new \DomainException('duplicate_still_blocked');
            return [$obsolete, $this->lead($current['id'])];
        };
        [$obsolete, $current] = $this->preview($read);
        $revision = DisclosureStageQueue::revision($obsolete).':'.DisclosureStageQueue::revision($current);
        if ($apply) {
            if ($expected === null || !hash_equals($revision, $expected)) throw new \DomainException('run_changed');
            $this->write(function () use ($read, $obsolete, $current): void {
                [$old, $next] = $read();
                $this->assertRevision($obsolete, $old);
                $this->assertRevision($current, $next);
                $details = $this->queue->discardBundleText($old, $old['details']);
                $this->queue->assertFirstContactEditable($old['finding_id'], null);
                $this->guard->release($old['id'], 'stale');
                $this->record($old, ['state'=>'blocked', 'reason'=>'stale'], $details,
                    'close_duplicate', 'stale', ['resumedRun'=>$next['id']]);
                $this->record($next, ['state'=>'running', 'reason'=>null], null,
                    'close_duplicate', 'duplicate_released', ['closedRun'=>$old['id']]);
            });
        }
        return ['run_id'=>$runId, 'resumed_run_id'=>$current['id'], 'revision'=>$revision];
    }

    public function closeNoContact(string $host, ?string $runId, bool $apply, ?string $expected = null, array $rejections = []): array
    {
        $close = function () use ($host, $runId, $apply, $expected, $rejections): array {
            $run = $this->closureLead($host, $runId);
            $runId = $run['id'];
            $details = $run['details'];
            $checkpoint = $run['state'] === 'waiting' && $run['reason'] === 'deferred' ? ($details['deferred'] ?? []) : $run;
            if ($run['stage'] !== 2 || ($checkpoint['reason'] ?? null) !== 'contact_decision'
                || !in_array($checkpoint['state'] ?? null, ['waiting', 'blocked'], true)) {
                throw new \DomainException('no_contact_not_closable');
            }
            if (($details['contactChoice']['issue'] ?? null) === 'security_txt_invalid') {
                throw new \DomainException('security_txt_invalid');
            }
            if (!empty($details['members']) || !empty($details['duplicates'])) {
                throw new \DomainException('bundle_not_closable');
            }
            if (isset($details['platform']) || ($details['output'] ?? null) === 'form_text'
                || DisclosureGrouping::platformStatus($this->db, [$host])['platform'] !== null) {
                throw new \DomainException('contact_route_present');
            }
            $id = $run['finding_id'];
            if ($this->db->fetchOne('SELECT 1 FROM finding_contact_route WHERE finding_id=?', [$id])) {
                throw new \DomainException('contact_route_present');
            }
            $this->assertClosureUndrafted($run);
            if ($this->db->fetchOne("SELECT 1 FROM contact_research_job WHERE finding_id=? AND state IN ('queued','running') LIMIT 1",
                [$id])) throw new \DomainException('contact_research_pending');

            $finding = $this->findings->find($id) ?? throw new \DomainException('run_changed');
            if ($rejections === [] && $this->contacts->stageEvidence($run, $finding, allCompleted: true) !== []) {
                throw new \DomainException('contact_candidate_present');
            }
            $lookups = $this->db->fetchAllAssociative("SELECT id,result FROM contact_discovery WHERE finding_id=?
                AND json_extract(result,'$.status') IS NOT 'pending' ORDER BY fetched_at DESC,rowid DESC", [$id]);
            $rejected = $rejections ? $this->rejectedContactCandidates($lookups, $rejections) : [];
            $acceptedLookups = array_column($rejected, 'attempt');
            $web = $this->closureWebLookup($run, $finding, $acceptedLookups);
            $this->assertCompletedContactResearch($id, $details['research'], $acceptedLookups);

            $changes = ['state'=>'blocked', 'reason'=>'no_contact'];
            $lookupRevisions = array_map(static fn (array $lookup): array => [$lookup['id'], hash('sha256', $lookup['result'])], $lookups);
            $revision = hash('sha256', ReportRoundCatalog::json([DisclosureStageQueue::revision($run), $host, $run['basis'], $web, $lookupRevisions,
                ...($rejected ? [$rejected] : [])]));
            $audit = $rejected ? ['candidateRejections'=>array_values($rejected)] : [];
            if ($apply) {
                if ($expected === null || !hash_equals($revision, $expected)) throw new \DomainException('run_changed');
                $this->guard->release($runId, 'no_contact');
                $this->record($run, $changes, null, 'close_no_contact', 'no_contact', ['webLookup'=>$web['id'] ?? null] + $audit);
            }
            return ['run_id'=>$runId] + $changes + ($apply ? [] : ['revision'=>$revision] + $audit);
        };

        if (!$apply) return $this->preview($close);
        if (!$this->queue->available()) throw new \DomainException('stages_unavailable');
        return $this->write($close);
    }

    public function addContactCandidate(string $host, string $runId, string $email, string $sourceUrl, string $quote, ?string $expected): array
    {
        $sourceHost = ContactSourceEvidence::host($sourceUrl);
        $url = $sourceHost === null ? null : PublishedContactPage::sitePage($sourceUrl, $sourceHost);
        if ($url === null || !HunterContactProvider::publicHostname($sourceHost) || !filter_var($email, FILTER_VALIDATE_EMAIL)
            || PublishedContactPage::literalQuoteMatch($quote, $email) === null) {
            throw new \InvalidArgumentException('Provide an HTTPS source and a quote containing a valid email address.');
        }
        $read = function () use ($host, $runId, $sourceHost): array {
            $run = $this->closureLead($host, $runId);
            if (!DisclosureStageQueue::awaitsContact($run)) throw new \DomainException('run_changed');
            $this->assertCandidateSourceDomain($run, $host, $sourceHost);
            $lookup = $this->db->fetchAssociative("SELECT id,result FROM contact_discovery WHERE finding_id=? AND provider=?
                AND json_extract(result,'$.metadata.run_id')=? ORDER BY fetched_at DESC,rowid DESC LIMIT 1",
                [$run['finding_id'], ContactRouteService::OPERATOR_MANUAL, $runId]);
            return [$run, $lookup];
        };

        $binding = $this->preview($read);
        // Fetch before taking the SQLite writer lock, then recheck the run, domain and lookup inside it.
        $page = $this->pages->read($url, followRedirects: false);
        $match = PublishedContactPage::literalQuoteMatch($quote, $email, $page['text'] ?? '');
        if ($match === null) throw new \DomainException('quote_not_found');
        [$publishedQuote, $publishedEmail] = $match;
        $value = ContactRouteService::normalizeMailboxDomain($email);
        $candidate = ['channel'=>'email', 'value'=>$value, 'source'=>$url, 'source_type'=>'published_page',
            'quote'=>$publishedQuote, 'literal_quote'=>$publishedQuote];
        if (ContactSourceEvidence::credited($candidate, $value, $host)) throw new \DomainException('contact_unavailable');

        $plan = static function (array $binding) use ($host, $runId, $candidate, $publishedEmail, $expected): array {
            [$run, $lookup] = $binding;
            $revision = hash('sha256', ReportRoundCatalog::json(['add_contact_candidate',
                DisclosureStageQueue::revision($run), $run['basis'], $host, $lookup, $candidate]));
            if ($expected !== null && !hash_equals($revision, $expected)) throw new \DomainException('run_changed');
            $result = $lookup ? json_decode($lookup['result'], true, flags: JSON_THROW_ON_ERROR)
                : (new ContactDiscoveryResult('found', $candidate['source'], metadata: ['run_id'=>$runId]))->toArray();
            if (in_array($candidate, $result['contacts'], true)
                || in_array(array_replace($candidate, ['value'=>$publishedEmail]), $result['contacts'], true)) {
                throw new \DomainException('contact_candidate_present');
            }
            return ['run'=>$run, 'lookupId'=>$lookup['id'] ?? null, 'result'=>$result, 'revision'=>$revision];
        };

        ['run'=>$run, 'revision'=>$revision] = $plan($binding);
        if ($expected === null) return ['run_id'=>$runId, 'case'=>$run['finding_id'], 'revision'=>$revision];

        return $this->write(function () use ($read, $plan, $candidate, $runId): array {
            ['run'=>$run, 'lookupId'=>$lookupId, 'result'=>$result] = $plan($read());
            $index = count($result['contacts']);
            $result['contacts'][] = $candidate;
            $attempt = $lookupId ?? (string)Uuid::v7();
            $changes = ['result'=>ReportRoundCatalog::json($result), 'fetched_at'=>date('Y-m-d H:i:s')];
            if ($lookupId !== null) {
                $this->db->update('contact_discovery', $changes, ['id'=>$attempt]);
            } else {
                $this->db->insert('contact_discovery', $changes + ['id'=>$attempt, 'finding_id'=>$run['finding_id'],
                    'provider'=>ContactRouteService::OPERATOR_MANUAL]);
            }
            $this->record($run, [], null, 'add_contact_candidate', 'published_page', ['attempt'=>$attempt, 'index'=>$index]);
            return ['run_id'=>$runId, 'case'=>$run['finding_id'], 'attempt'=>$attempt, 'index'=>$index];
        });
    }

    private function assertCandidateSourceDomain(array $run, string $host, string $sourceHost): void
    {
        $domain = RegistrableDomain::forHost($sourceHost);
        if ($domain !== null && $domain === RegistrableDomain::forHost($host)) return;

        $details = $run['details'];
        $operator = $this->guard->operator($host);
        if ($domain !== null && isset($details['operatorBasis']) && $details['operatorBasis'] === ($operator['evidenceHash'] ?? null)) {
            foreach (array_keys($operator['hostEvidence']) as $operatorHost) {
                if ($domain === RegistrableDomain::forHost($operatorHost)) return;
            }
        }
        throw new \DomainException('source_domain_mismatch');
    }

    private function rejectedContactCandidates(array $lookups, array $rejections): array
    {
        $candidates = [];
        foreach ($lookups as $row) {
            $result = json_decode($row['result'], true, flags: JSON_THROW_ON_ERROR);
            foreach ($result['contacts'] ?? [] as $index => $contact) {
                if (($contact['channel'] ?? null) === 'web'
                    && (isset($contact['ai_web'], $contact['value']) || isset($result['metadata']['local_page']) || !empty($contact['form']))) {
                    throw new \DomainException('contact_route_present');
                }
                $key = $row['id'].':'.$index;
                if (!isset($rejections[$key])) throw new \DomainException('contact_candidate_present');
                $candidates[$key] = ['attempt'=>$row['id'], 'index'=>$index, 'reason'=>$rejections[$key],
                    'evidenceSha256'=>hash('sha256', $row['result'])];
            }
        }
        if (array_diff_key($rejections, $candidates)) throw new \DomainException('contact_candidate_changed');
        ksort($candidates);
        return $candidates;
    }

    private function assertCompletedContactResearch(string $findingId, array $research, array $rejectedLookups): void
    {
        // A retry can supersede older failures, but both the latest jobs and the pinned evidence matter.
        if (!isset($research['security_txt']) || $this->db->fetchOne("SELECT 1 FROM contact_research_job
            WHERE state<>'completed' AND rowid IN (
                SELECT MAX(rowid) FROM contact_research_job WHERE finding_id=? GROUP BY provider
            ) LIMIT 1", [$findingId])) {
            throw new \DomainException('contact_research_incomplete');
        }
        foreach ($research as $provider => $lookup) {
            $status = $this->db->fetchOne("SELECT json_extract(d.result,'$.status') FROM contact_research_job j
                JOIN contact_discovery d USING (id, finding_id, provider)
                WHERE j.finding_id=? AND j.provider=? AND j.id=? AND j.state='completed'", [$findingId, $provider, $lookup]);
            if ($status !== 'not_found' && !($status === 'found' && in_array($lookup, $rejectedLookups, true))) {
                throw new \DomainException('contact_research_incomplete');
            }
        }
    }

    private function closureWebLookup(array $run, Finding $finding, array $rejectedLookups): ?array
    {
        $refresh = null;
        foreach (array_reverse($run['history']) as $event) {
            if (($event['reason'] ?? null) !== 'refresh_web') continue;
            $refresh = $event;
            break;
        }
        $previous = $refresh['lookup'] ?? null;
        $pinned = $run['details']['research']['ai_web'] ?? null;
        // A positive candidate decision can close a case that never used paid web research.
        if ($rejectedLookups && $refresh === null && $pinned === null) return null;
        $web = $this->db->fetchAssociative("SELECT id,result,fetched_at FROM contact_discovery
            WHERE finding_id=? AND provider='ai_web' AND id=?", [$run['finding_id'], $pinned]);
        if (!$web || (!$rejectedLookups && $previous === null)
            || ($refresh !== null && ($previous === null || $web['id'] === $previous
                || strtotime($web['fetched_at']) < ($refresh['at'] ?? PHP_INT_MAX)))) {
            throw new \DomainException('web_refresh_required');
        }
        $result = json_decode($web['result'], true, flags: JSON_THROW_ON_ERROR);
        $lookup = $result['metadata']['lookup_id'] ?? null;
        $cacheThrough = $run['details']['pilotRetries']['research_again']['webCacheThrough'] ?? null;
        if ($lookup !== null && in_array($lookup, [$refresh['domainLookup'] ?? null, $cacheThrough], true)) {
            throw new \DomainException('web_refresh_required');
        }
        $expiry = $result['expires'] ?? null;
        $miss = ($result['status'] ?? null) === 'not_found' && ($result['contacts'] ?? null) === [];
        $rejected = ($result['status'] ?? null) === 'found' && in_array($pinned, $rejectedLookups, true);
        if ((!$miss && !$rejected) || !empty($result['warnings'])
            || ($expiry !== null && (!is_string($expiry) || strtotime($expiry) <= time()))
            || !ContactDiscoveryService::bindingCurrent($this->db, $finding, $result)) {
            throw new \DomainException('web_refresh_required');
        }
        return $web;
    }

    public function closeNotReproducible(string $host, ?string $runId, bool $apply, ?string $expected, bool $reopen): array
    {
        $change = function () use ($host, $runId, $apply, $expected, $reopen): array {
            $run = $this->closureLead($host, $runId);
            $details = $run['details'];
            if ($run['stage'] >= 5 || !empty($details['members']) || !empty($details['duplicates'])) {
                throw new \DomainException('not_reproducible_not_closable');
            }
            $this->assertClosureUndrafted($run);
            $previous = ['state'=>$run['state'], 'reason'=>$run['reason']];
            $operation = $reopen ? 'reopen_not_reproducible' : 'close_not_reproducible';
            if ($reopen) {
                $last = end($run['history']);
                if ($previous !== ['state'=>'blocked', 'reason'=>'not_reproducible'] || ($last['operation'] ?? null) !== 'close_not_reproducible'
                    || !isset($last['previousCheckpoint'])) {
                    throw new \DomainException('not_reproducible_not_closed');
                }
                $changes = $last['previousCheckpoint'];
            } else {
                $checkpoint = $run['state'] === 'waiting' && $run['reason'] === 'deferred' ? ($details['deferred'] ?? []) : $previous;
                if (!in_array($checkpoint['state'] ?? null, ['blocked', 'waiting'], true)
                    || !in_array($checkpoint['reason'] ?? null, self::REPRODUCTION_FAILURES, true)) {
                    throw new \DomainException('not_reproducible_not_closable');
                }
                $failures = 0;
                $attempt = true;
                foreach ($run['history'] as $event) {
                    if (($event['stage'] ?? null) !== $run['stage']) continue;
                    if (($event['state'] ?? null) === 'running') $attempt = true;
                    if ($attempt && ($event['state'] ?? null) === 'blocked' && in_array($event['reason'] ?? null, self::REPRODUCTION_FAILURES, true)) {
                        ++$failures;
                        $attempt = false;
                    }
                }
                if ($failures < 2) throw new \DomainException('reproduction_failures_required');
                $changes = ['state'=>'blocked', 'reason'=>'not_reproducible'];
            }
            $revision = hash('sha256', ReportRoundCatalog::json([$operation, DisclosureStageQueue::revision($run), $run['basis'], $host]));
            if ($apply) {
                if ($expected === null || !hash_equals($revision, $expected)) throw new \DomainException('run_changed');
                if (!$reopen) $this->guard->release($run['id'], 'not_reproducible');
                $this->record($run, $changes, null, $operation, 'not_reproducible',
                    $reopen ? [] : ['previousCheckpoint'=>$previous, 'reproductionFailures'=>$failures]);
            }
            return ['run_id'=>$run['id']] + $changes + ($reopen ? [] : ['end_state'=>'c', 'failures'=>$failures])
                + ($apply ? [] : ['revision'=>$revision]);
        };
        if (!$apply) return $this->preview($change);
        if (!$this->queue->available()) throw new \DomainException('stages_unavailable');
        return $this->write($change);
    }

    private function closureLead(string $host, ?string $runId): array
    {
        if ($runId === null) {
            $runs = $this->queue->select(['hosts'=>[$host]]);
            if (count($runs) > 1) throw new \DomainException('run_id_required');
            $runId = $runs[0]['id'] ?? throw new \DomainException('run_changed');
        }
        $run = $this->lead($runId);
        if ($run['hostname'] !== $host) throw new \DomainException('run_changed');
        return $run;
    }

    private function assertClosureUndrafted(array $run): void
    {
        $this->queue->assertUndispatched($run);
        $details = $run['details'];
        $id = $run['finding_id'];
        if (isset($details['round']) || isset($details['writer']) || isset($details['gmailAttemptId'])
            || isset($details['replaceCompleted']) || isset($details['draftCheckAt']) || !empty($details['gmailApproved'])
            || $this->db->fetchOne('SELECT 1 FROM gmail_draft_attempt WHERE finding_id=? LIMIT 1', [$id])
            || (GmailDraftTracking::available($this->db) && $this->db->fetchOne(
                'SELECT 1 FROM gmail_draft_follow_up WHERE finding_id=? LIMIT 1', [$id]))
            || (GmailReceiptSync::available($this->db) && $this->db->fetchOne(
                "SELECT 1 FROM gmail_sync_receipt WHERE finding_id=? AND status='draft' LIMIT 1", [$id]))) {
            throw new \DomainException('draft_bound');
        }
    }

    public function closeSentReplacement(string $host, string $runId, bool $apply, bool $confirmSent = false, array $expected = []): array
    {
        $close = function () use ($host, $runId, $apply, $confirmSent, $expected): array {
            $run = $this->lead($runId);
            $details = $run['details'];
            $binding = $details['replaceOf'] ?? [];
            $dispatch = array_intersect_key($details, ['replaceRequest'=>true, 'gmailDispatch'=>true]);
            if (isset($details['replaceRequest']) && !$confirmSent) throw new \DomainException('replacement_in_flight');
            if (isset($details['replaceCompleted'])) throw new \DomainException('replacement_pending');
            if ($run['hostname'] !== $host || $run['stage'] !== 4 || $run['state'] !== 'waiting'
                || !DisclosureStageQueue::replacementReady($run) || isset($details['deleteRequest'])
                || (!$confirmSent && isset($details['gmailDispatch']))) {
                throw new \DomainException('replacement_not_ready');
            }
            $attempt = $this->db->fetchAssociative("SELECT attempt_id,finding_id,account,case_key,draft_id,message_id,
                    content_sha256,fingerprint,receipt_revision,recipient,subject,created_at
                FROM gmail_draft_attempt WHERE attempt_id=? AND finding_id=?
                    AND state IN ('verified','verification_failed') AND safe_to_retry=0",
                [$binding['attemptId'] ?? null, $run['finding_id']]);
            if (!$attempt || !is_string($attempt['draft_id']) || $attempt['draft_id'] === ''
                || !is_string($attempt['message_id']) || $attempt['message_id'] === ''
                || $attempt['draft_id'] !== ($binding['draftId'] ?? null)
                || $attempt['message_id'] !== ($binding['messageId'] ?? null)
                || $attempt['content_sha256'] !== ($binding['contentSha256'] ?? null)) {
                throw new \DomainException('sent_evidence_missing');
            }
            $tracking = GmailDraftTracking::available($this->db) ? $this->db->fetchAssociative(
                'SELECT status,sent_message_id,sent_at,sent_match,content_verified=1 AS content_verified
                FROM gmail_draft_follow_up WHERE attempt_id=? AND finding_id=?',
                [$attempt['attempt_id'], $run['finding_id']],
            ) : false;
            $pending = $dispatch !== [] || ($tracking['status'] ?? null) === 'replacing';
            if ($pending && !$confirmSent) throw new \DomainException('replacement_in_flight');
            $evidence = $this->replacementSendEvidence($runId, $attempt, $tracking, $confirmSent, $pending);
            if ($evidence === null) {
                throw new \DomainException($confirmSent ? 'sent_evidence_ambiguous' : 'send_evidence_ambiguous');
            }
            if (!$this->sentAttemptCoversBundle($run, $attempt['fingerprint'])) {
                throw new \DomainException('bundle_changed');
            }
            $cases = [$run['finding_id'], ...array_keys($details['members'] ?? [])];
            if ($confirmSent) {
                $this->assertSentReplacementDispatch($run, $attempt, $cases);
            }
            $operatorConfirmed = $confirmSent && !in_array($evidence['source'], ['verified_tracking', 'bridge_ledger'], true);
            $reason = $evidence['source'] === 'manual_sent_contact' ? 'operator_contacted' : 'draft_sent';
            $changes = ['stage'=>5, 'target'=>5, 'state'=>'done', 'reason'=>$reason];
            $revision = hash('sha256', ReportRoundCatalog::json([
                DisclosureStageQueue::revision($run), $attempt['receipt_revision'], $evidence,
            ]));
            $preview = ['revision'=>$revision, 'draft_id'=>$attempt['draft_id'], 'message_id'=>$attempt['message_id'],
                'sent_message_id'=>$evidence['messageId']];
            if ($apply) {
                if (($expected['revision'] ?? null) !== $preview['revision']) throw new \DomainException('run_changed');
                if (($expected['draft_id'] ?? null) !== $preview['draft_id'] || ($expected['message_id'] ?? null) !== $preview['message_id']
                    || ($expected['sent_message_id'] ?? null) !== $preview['sent_message_id']) {
                    throw new \DomainException('gmail_attempt_changed');
                }

                $details = $this->queue->discardBundleText($run, $details);
                $details['replaceHistory'][] = $binding;
                $details['gmailAttemptId'] = $attempt['attempt_id'];
                if ($operatorConfirmed && $reason === 'draft_sent') $details['operatorConfirmedSent'] = true;
                unset($details['replaceOf'], $details['replaceRequest'], $details['gmailDispatch'], $details['gmailReceipt'],
                    $details['draftCheckAt'], $details['redraftOf']);
                if ($reason === 'operator_contacted') {
                    $details['reportedClosure'] = ['at'=>time(), 'source'=>'manual_sent_contact'];
                    $this->markReported($cases, date('Y-m-d H:i:s', $evidence['sentAt']));
                }
                if (($tracking['status'] ?? null) === 'replacing') {
                    $this->settleSendTracking($attempt, $evidence);
                }
                $this->guard->release($runId, $reason);
                $this->record($run, $changes, $details, 'close_sent_replacement', $reason,
                    ['replaceOf'=>$binding, 'operatorConfirmed'=>$operatorConfirmed, 'confirmSent'=>$confirmSent,
                        'sendEvidence'=>$evidence, 'clearedDispatch'=>$dispatch]);
            }
            return ['run_id'=>$runId, 'operator_confirmed'=>$operatorConfirmed] + $changes + ($apply ? [] : $preview);
        };

        return $this->queue->withGmailReplacementLock(function () use ($apply, $close): array {
            if (!$apply) return $this->preview($close);
            if (!$this->queue->available()) throw new \DomainException('stages_unavailable');
            return $this->write($close);
        }, 'replacement_in_flight');
    }

    private function replacementSendEvidence(string $runId, array $attempt, array|false $tracking, bool $confirmSent, bool $pending): ?array
    {
        $sentId = $tracking['sent_message_id'] ?? '';
        $match = $tracking['sent_match'] ?? null;
        $recipientSubjectId = $match === 'recipient_subject' ? $sentId : null;
        $trackedSend = ($tracking['status'] ?? null) === 'sent' && preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $sentId);
        if ($trackedSend && $recipientSubjectId === null) {
            $sameMessage = $sentId === $attempt['message_id'];
            $verified = $sameMessage && (int)$tracking['content_verified'] === 1;
            if ($verified || ($confirmSent && ($sameMessage || $match === 'lbb_marker'))) {
                return ['source'=>$verified ? 'verified_tracking' : 'tracking', 'messageId'=>$sentId, 'sentAt'=>$tracking['sent_at']];
            }
        }
        if ($confirmSent && GmailReceiptSync::available($this->db)) {
            // Sync can copy a recipient/subject match into a receipt keyed by this draft.
            $rows = $this->db->fetchAllAssociative("SELECT message_id,MAX(sent_at) AS sent_at FROM gmail_sync_receipt
                WHERE account=? AND draft_id=? AND (finding_id IS NULL OR finding_id='' OR finding_id=?)
                    AND status='sent' AND sent_at IS NOT NULL AND message_id IS NOT NULL AND message_id IS NOT ?
                GROUP BY message_id LIMIT 2", [$attempt['account'], $attempt['draft_id'], $attempt['finding_id'], $recipientSubjectId]);
            if (count($rows) > 1) throw new \DomainException('sent_evidence_ambiguous');
            if ($rows && preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $rows[0]['message_id'])) {
                return ['source'=>'sync_tracking', 'messageId'=>$rows[0]['message_id'], 'sentAt'=>(int)$rows[0]['sent_at']];
            }
        }
        if (!$pending && $this->ledger->matchesSentDraft($attempt)) {
            return ['source'=>'bridge_ledger', 'messageId'=>$attempt['message_id']];
        }
        if ($confirmSent && $trackedSend && $recipientSubjectId !== null) {
            MailboxAlreadyContacted::assertUnambiguousSentMatch($this->db, $attempt, $runId, $sentId,
                [MailboxOpenDrafts::normalize($attempt['recipient'])]);
            return ['source'=>'tracking', 'messageId'=>$sentId, 'sentAt'=>$tracking['sent_at']];
        }
        return $confirmSent ? MailboxAlreadyContacted::manualSentMatch($this->db, $attempt, $runId) : null;
    }

    private function assertSentReplacementDispatch(array $run, array $attempt, array $cases): void
    {
        $details = $run['details'];
        if (($details['gmailAttemptId'] ?? $attempt['attempt_id']) !== $attempt['attempt_id']
            || array_diff_assoc(array_intersect_key($details['gmailReceipt'] ?? [], $details['replaceOf']), $details['replaceOf'])) {
            throw new \DomainException('gmail_attempt_changed');
        }
        foreach (array_slice($cases, 1) as $member) {
            if (($this->queue->current($member)['id'] ?? null) !== $run['id']) throw new \DomainException('run_changed');
        }
        if (isset($details['contactDispatch']) || isset($details['cribrumDispatch']) || isset($details['platformDispatch'])
            || !empty($details['supersededDrafts'])
            || (GmailDraftTracking::available($this->db) && $this->db->fetchOne("SELECT 1 FROM gmail_draft_follow_up
                WHERE finding_id IN (?) AND (status='deleting' OR (status='replacing' AND attempt_id<>?)) LIMIT 1",
                [$cases, $attempt['attempt_id']], [ArrayParameterType::STRING, ParameterType::STRING]))) {
            throw new \DomainException('dispatch_open');
        }
    }

    private function settleSendTracking(array $attempt, array $evidence): void
    {
        $day = (new \DateTimeImmutable('@'.$evidence['sentAt']))->setTimezone(new \DateTimeZone('Europe/Berlin'))->format('Y-m-d');
        $manual = $evidence['source'] === 'manual_sent_contact';
        $this->db->update('gmail_draft_follow_up', ['status'=>'sent', 'sent_message_id'=>$evidence['messageId'],
            'sent_at'=>$evidence['sentAt'], 'sent_on'=>$day,
            'sent_match'=>!$manual && $evidence['messageId'] === $attempt['message_id'] ? 'draft_message_id' : 'recipient_subject',
            'contact_evidence'=>$manual ? 'manual_sent_contact' : 'recipient_after_draft',
            'content_verified'=>0], ['attempt_id'=>$attempt['attempt_id']]);
    }

    public function closeReported(string $host, string $runId, bool $apply, ?string $expected = null): array
    {
        $read = function () use ($host, $runId, $expected): array {
            $run = $this->lead($runId);
            if ($run['hostname'] !== $host || ($expected !== null && !hash_equals(DisclosureStageQueue::revision($run), $expected))) {
                throw new \DomainException('run_changed');
            }
            $details = $run['details'];
            foreach (['deleteRequest', 'replaceRequest', 'replaceCompleted', 'contactDispatch', 'cribrumDispatch', 'platformDispatch'] as $field) {
                if (isset($details[$field])) throw new \DomainException('dispatch_open');
            }
            if (($run['stage'] === 5 && $run['state'] === 'running')
                || (isset($details['round']) && $this->db->fetchOne("SELECT 1 FROM ai_text_job
                    WHERE round_id=? AND state IN ('running','unknown','timeout_unknown','timeout')", [$details['round']]))) {
                throw new \DomainException('dispatch_open');
            }
            $cases = [$run['finding_id'], ...array_keys($details['members'] ?? [])];
            foreach (array_slice($cases, 1) as $member) {
                if (($this->queue->current($member)['id'] ?? null) !== $runId) throw new \DomainException('run_changed');
            }
            if (GmailDraftTracking::available($this->db) && $this->db->fetchOne("SELECT 1 FROM gmail_draft_follow_up
                WHERE finding_id IN (?) AND status IN ('deleting','replacing') LIMIT 1", [$cases], [ArrayParameterType::STRING])) {
                throw new \DomainException('dispatch_open');
            }
            return [$run, $cases];
        };
        [$run, $cases] = $this->preview($read);
        $changes = ['stage'=>5, 'target'=>5, 'state'=>'done', 'reason'=>'operator_contacted'];
        if ($apply) {
            if ($expected === null) throw new \DomainException('run_changed');
            $this->write(function () use ($read, $run, $changes): void {
                [$current, $cases] = $read();
                $this->assertRevision($run, $current);
                $details = $current['details'];
                if (isset($details['reportedClosure'])) return;
                if (isset($details['round'])) {
                    $this->db->executeStatement("UPDATE ai_text_job SET state='cancelled' WHERE round_id=? AND state='queued'",
                        [$details['round']]);
                }
                if (isset($details['replaceOf'])) $details['replaceHistory'][] = $details['replaceOf'];
                unset($details['replaceOf'], $details['draftCheckAt'], $details['gmailApproved'], $details['deferred'], $details['deferredFor']);
                $details['reportedClosure'] = ['at'=>time(), 'source'=>'operator'];
                $this->markReported($cases, date('Y-m-d H:i:s'));
                $this->guard->release($current['id'], 'operator_contacted');
                $this->record($current, $changes, $details, 'close_reported', 'operator_contacted',
                    ['endState'=>'c', 'source'=>'operator', 'caseCount'=>count($cases)]);
            });
        }
        return ['run_id'=>$runId, 'end_state'=>'c', 'case_count'=>count($cases)] + $changes
            + ($apply ? [] : ['revision'=>DisclosureStageQueue::revision($run)]);
    }

    private function markReported(array $cases, string $reportedAt): void
    {
        $this->db->executeStatement('UPDATE finding SET reported_at=COALESCE(contacted_at,notified_owner_at,?), updated_at=?
            WHERE id IN (?) AND reported_at IS NULL', [$reportedAt, date('Y-m-d H:i:s'), $cases],
            [ParameterType::STRING, ParameterType::STRING, ArrayParameterType::STRING]);
    }

    private function sentAttemptCoversBundle(array $run, string $fingerprint): bool
    {
        $members = $run['details']['members'] ?? [];
        $source = GmailDraftService::receiptRoundSource($fingerprint);
        if ($source === null) {
            // Legacy preview receipts identify a single finding.
            return !$members && !isset($run['details']['evidenceLead']) && preg_match('/^[a-f0-9]{64}$/D', $fingerprint) === 1;
        }

        [$round, $job, $contactBasis] = $source;
        // The replacement can already have a fresh round. Read the original revision from the receipt.
        $row = $this->db->fetchAssociative("SELECT r.basis,r.basis_hash FROM ai_text_round r
            JOIN ai_text_job j ON j.round_id=r.id WHERE r.id=? AND j.id=? AND r.finding_id=?
                AND j.kind IN ('writer','revision','edit')", [$round, $job, $run['finding_id']]);
        if (!$row || !hash_equals($row['basis_hash'], hash('sha256', $row['basis']))) return false;
        $basis = json_decode($row['basis'], true);
        if (!is_array($basis) || !is_array($basis['bundle'] ?? [])
            || (isset($basis['emailContact']) && $contactBasis !== $row['basis_hash'])) return false;

        // An evidence lead represents the administrative lead when their findings are duplicates.
        $current = [($run['details']['evidenceLead'] ?? $run['finding_id'])=>true] + $members;
        $covered = [($basis['evidenceLead'] ?? $run['finding_id'])=>true] + ($basis['bundle'] ?? []);
        return !array_diff_key($current, $covered);
    }

    public function unbundle(string $leadId, string $memberHost, string $reason, bool $apply): array
    {
        $read = fn (): array => $this->unbundlePlan($leadId, $memberHost);
        $plan = $this->preview($read);
        $member = $plan['member']['id'] ?? null;
        if ($apply) {
            $member = $this->write(function () use ($read, $plan, $memberHost, $reason): string {
                $current = $read();
                $this->assertRevision($plan['lead'], $current['lead']);
                $this->assertRevision($plan['member'], $current['member']);
                if ($plan['case'] !== $current['case'] || $plan['finding'] !== $current['finding']) {
                    throw new \DomainException('run_changed');
                }

                ['lead'=>$lead, 'finding'=>$finding, 'case'=>$case, 'discardText'=>$discardText, 'changes'=>$changes] = $current;
                $details = $lead['details'];
                unset($details['members'][$finding], $details['sharedContact'][$finding], $details['preChoiceMembers'][$finding]);
                $details['duplicates'] = array_diff_key($details['duplicates'] ?? [], $case['duplicates'] + [$finding=>true]);
                if (($details['evidenceLead'] ?? null) === $finding) unset($details['evidenceLead']);

                if ($discardText) {
                    $details = $this->queue->discardBundleText($lead, $details);
                    unset($details['reviewNote'], $details['lintReviewHash'], $details['sameFamily']);
                    if ($lead['reason'] === 'deferred') $details['deferred'] = ['state'=>'running', 'reason'=>null];
                }
                $this->guard->releaseRemovedMembers($lead, $details, $lead['hostname']);
                if (ContactRouteService::available($this->db)) $this->contacts->clearInheritedBundleContact($finding);
                $restored = $this->queue->restoreAtContactChoice($finding, $case, $lead, $reason);
                $this->record($lead, $changes, $details, 'unbundle', $reason, ['memberRunId'=>$restored]);
                $member = $this->lead($restored);
                $reservation = $this->guard->reservationCandidates($member, $memberHost);
                // Shared resources stay with the lead even when the guard would reclaim its inactive claims.
                if (in_array($lead['id'], $reservation['inactive'], true)) throw new \DomainException('claim_conflict');
                $claim = $this->guard->reserve($member, $memberHost, $reservation);
                if ($claim['reason'] !== null) throw new \DomainException($claim['reason']);
                return $restored;
            });
        }
        return ['lead_run_id'=>$leadId, 'member_run_id'=>$member, 'lead_stage'=>$plan['changes']['stage'] ?? $plan['lead']['stage'],
            'lead_state'=>$plan['lead']['state'], 'member_stage'=>2, 'member_state'=>'waiting', 'member_reason'=>'deferred'];
    }

    private function unbundlePlan(string $leadId, string $memberHost): array
    {
        $lead = $this->lead($leadId);
        $details = $lead['details'];
        if (isset($details['gmailDispatch']) || isset($details['replaceOf']) || isset($details['deleteRequest'])
            || $this->hasLeadDraft($lead['finding_id'])) {
            throw new \DomainException('lead_draft_bound');
        }
        $members = $this->db->fetchFirstColumn("SELECT f.id FROM json_each(?, '$.members') m
            JOIN finding f ON f.id=m.key JOIN domain d ON d.id=f.domain_id
            WHERE lower(rtrim(d.hostname,'.'))=?", [ReportRoundCatalog::json($details), $memberHost]);
        if (count($members) !== 1) throw new \DomainException($members ? 'member_ambiguous' : 'member_not_found');
        $finding = $members[0];
        if (($this->queue->current($finding)['id'] ?? null) !== $leadId) throw new \DomainException('run_changed');

        $row = $this->db->fetchAssociative('SELECT * FROM disclosure_stage_run WHERE finding_id=? ORDER BY rowid DESC LIMIT 1', [$finding]);
        $member = $row ? DisclosureStageQueue::decode($row) : null;
        $basis = $details['members'][$finding];
        if ($member && ($member['basis'] !== $basis || $member['state'] !== 'blocked' || $member['reason'] !== 'merged_into')) {
            throw new \DomainException('member_not_merged');
        }
        if (isset($details['supersededDrafts'][$finding]) || isset($member['details']['gmailDispatch'])
            || isset($member['details']['replaceOf'])) {
            throw new \DomainException('member_draft_bound');
        }
        if ($member !== null) {
            $snapshot = $member['details']['snapshot'] ?? null;
        } else {
            $entity = $this->findings->find($finding);
            $current = $entity === null ? null : $this->queue->basis($entity, !empty($details['pilotSql']));
            if (($current['hash'] ?? null) !== $basis) throw new \DomainException('member_basis_changed');
            $snapshot = $current['snapshot'];
        }

        $duplicates = [];
        foreach ($details['duplicates'] ?? [] as $id => $duplicate) {
            if (($duplicate['findingId'] ?? null) === $finding) $duplicates[$id] = $duplicate['basis'];
        }
        $case = compact('basis', 'snapshot', 'duplicates');
        $discardText = $lead['stage'] >= 3 || isset($details['round']) || isset($details['writer']);
        $changes = [];
        if ($discardText && $lead['stage'] >= 3) {
            // Advance on a completed run starts the following stage.
            $changes['stage'] = $lead['state'] === 'done' ? 2 : 3;
            if ($lead['reason'] === 'gmail_ready') $changes['reason'] = 'held';
        }
        return compact('lead', 'member', 'finding', 'case', 'discardText', 'changes');
    }

    private function hasLeadDraft(string $finding): bool
    {
        $tracking = GmailDraftTracking::available($this->db);
        if ($tracking && $this->db->fetchOne("SELECT 1 FROM gmail_draft_follow_up
            WHERE finding_id=? AND status NOT IN ('deleted','deleted_internal') LIMIT 1", [$finding])) return true;
        if (!GmailDraftTracking::receiptsAvailable($this->db)) return false;

        $deleted = $tracking ? " AND NOT EXISTS (SELECT 1 FROM gmail_draft_follow_up t
            WHERE t.attempt_id=a.attempt_id AND t.finding_id=a.finding_id AND t.status IN ('deleted','deleted_internal'))" : '';
        return (bool)$this->db->fetchOne("SELECT 1 FROM gmail_draft_attempt a
            WHERE a.finding_id=? AND a.state<>'deleted_internal'".$deleted.' LIMIT 1', [$finding]);
    }

    public function retarget(int $target, array $filters, ?int $max, bool $apply): array
    {
        $runs = $this->preview(function () use ($target, $filters, $max): array {
            $runs = [];
            $eligible = $matched = false;
            foreach ($this->queue->select($filters) as $run) {
                $matched = true;
                if (!$this->canRetarget($run, $target)) continue;
                $eligible = true;
                if ($run['target'] === $target) continue;
                $runs[] = $run;
                if (count($runs) === $max) break;
            }
            if ($matched && !$eligible) throw new \DomainException('no_eligible_runs');
            return $runs;
        });

        if ($apply && $runs) {
            $this->write(function () use ($runs, $target): void {
                foreach ($runs as $run) {
                    $current = $this->lead($run['id']);
                    $this->assertRevision($run, $current);
                    $this->record($current, ['target'=>$target], null, 'retarget', 'target_changed');
                }
            });
        }
        return ['count'=>count($runs), 'target'=>$target, 'runs'=>array_map(static fn (array $run): array =>
            ['run_id'=>$run['id'], 'stage'=>$run['stage'], 'previous_target'=>$run['target']], $runs)];
    }

    private function canRetarget(array $run, int $target): bool
    {
        // The replacement approval workflow requires its fixed review target.
        return $target >= $run['stage'] && !isset($run['details']['gmailDispatch']) && !isset($run['details']['replaceOf'])
            && !in_array($run['reason'], ['merged_into', 'duplicate_finding', 'not_reproducible'], true)
            && ($this->queue->current($run['finding_id'])['id'] ?? null) === $run['id'];
    }

    private function readRun(string $id): array
    {
        $row = $this->db->fetchAssociative("SELECT r.*,lower(rtrim(d.hostname,'.')) AS hostname FROM disclosure_stage_run r
            JOIN finding f ON f.id=r.finding_id JOIN domain d ON d.id=f.domain_id WHERE r.id=?", [$id]);
        if (!$row) throw new \DomainException('run_changed');
        return DisclosureStageQueue::decode($row);
    }

    private function lead(string $id): array
    {
        $run = $this->readRun($id);
        $owner = $this->queue->current($run['finding_id']);
        if (($owner['id'] ?? null) !== $id || $owner['reason'] !== $run['reason']
            || in_array($run['reason'], ['merged_into', 'duplicate_finding'], true)) throw new \DomainException('run_changed');
        return $run;
    }

    private function assertRevision(?array $expected, ?array $current): void
    {
        if ($expected === null && $current === null) return;
        if ($expected === null || $current === null || $expected['basis'] !== $current['basis']
            || (isset($expected['hostname']) && strtolower(rtrim($expected['hostname'], '.')) !== $current['hostname'])
            || !hash_equals(DisclosureStageQueue::revision($expected), DisclosureStageQueue::revision($current))) {
            throw new \DomainException('run_changed');
        }
    }

    private function record(array $run, array $changes, ?array $details, string $operation, string $reason, array $audit = []): void
    {
        $now = time();
        $history = $run['history'];
        $history[] = array_intersect_key($changes + $run, array_flip(['stage', 'target', 'state', 'reason']))
            + ['at'=>$now, 'operation'=>$operation, 'adminReason'=>$reason] + $audit;
        if ($details !== null) $changes['details'] = ReportRoundCatalog::json($details);
        $this->db->update('disclosure_stage_run', $changes + ['updated_at'=>$now, 'history'=>ReportRoundCatalog::json($history)],
            ['id'=>$run['id']]);
    }

    private function preview(\Closure $operation): array
    {
        if (!$this->queue->available()) throw new \DomainException('stages_unavailable');
        return SqliteConnection::readTransactional($this->db, $operation);
    }

    private function write(callable $operation): mixed
    {
        return $this->db->transactional(function () use ($operation): mixed {
            $this->db->executeStatement('UPDATE disclosure_stage_run SET stage=stage WHERE 0');
            return $operation();
        });
    }
}
