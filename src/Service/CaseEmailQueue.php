<?php

declare(strict_types=1);

namespace App\Service;

use App\Doctrine\SqliteConnection;
use App\Entity\Finding;
use App\Service\EmailLint\{EmailBlockLint, EmailLintContext};
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Symfony\Component\Uid\Uuid;

final class CaseEmailQueue
{
    public function __construct(
        private readonly Connection $db,
        private readonly ReportRoundService $rounds,
        private readonly ReportRoundCatalog $catalog,
        private readonly ReportRoundAdapter $adapter,
        private readonly SettingsService $settings,
        private readonly EmailPreparationService $emails,
        private readonly UiTranslator $i18n = new UiTranslator(),
    ) {}

    public function recipientMx(string $recipient, bool $cache = true): array
    {
        return $this->emails->recipientMx($recipient, $cache);
    }

    public function state(Finding $finding, string $language): array
    {
        $state = ['language' => $language, 'id' => '', 'catalog' => '', 'options' => [],
            'default' => '', 'basis' => '', 'recipient' => null, 'available' => $this->rounds->available(), 'jobs' => [], 'draft' => null, 'error' => null];
        if (!$state['available']) return $state;

        // Show historical jobs even when the current contact or provider setup has changed.
        $basis = $this->currentEmailBasis($finding, $language);
        $state['recipient'] = $basis['basis']['emailContact']['destination'] ?? null;
        $state['basis'] = $basis['hash'] ?? '';
        if ($basis) {
            // Two tabs viewing the same queue share an id, including delayed retries after acceptance.
            $last = $this->db->fetchAssociative('SELECT id, state FROM ai_text_round WHERE finding_id = ? AND basis_hash = ? ORDER BY rowid DESC LIMIT 1',
                [$finding->getId(), $basis['hash']]);
            $state['id'] = ($last['state'] ?? '') === 'open' ? $last['id']
                : (string) Uuid::v5(Uuid::fromString($finding->getId()), $basis['hash'].'/'.($last['id'] ?? ''));
        }
        $rows = $this->db->fetchAllAssociative("SELECT j.id, j.round_id, j.state, j.config, json_extract(j.result,'$.subject') AS subject, r.basis, r.basis_hash,
                r.state AS round_state, r.accepted_id
            FROM ai_text_job j JOIN ai_text_round r ON r.id = j.round_id
            WHERE r.finding_id = ? AND json_type(r.basis, '$.emailContact') = 'object' AND j.kind IN ('writer', 'revision', 'edit')
            ORDER BY j.rowid DESC LIMIT 30", [$finding->getId()]);
        $reviews = $this->reviews(array_column($rows, 'id'));
        foreach ($rows as $row) {
            $jobBasis = json_decode($row['basis'], true, flags: JSON_THROW_ON_ERROR);
            $jobLanguage = $jobBasis['language'];
            $current = $this->rounds->current($finding, $row);
            $state['jobs'][] = ['id' => $row['id'], 'round' => $row['round_id'], 'language' => $jobLanguage,
                'model' => $this->model($row['config']), 'state' => $row['state'], 'current' => $current,
                'subject' => $current ? $row['subject'] : null,
                'accepted' => $row['accepted_id'] === $row['id'], 'canOpen' => $current && $this->openable($row),
                'reviews' => $current ? ($reviews[$row['id']] ?? []) : []];
        }
        return array_replace($state, $this->writerChoices());
    }

    /** Read the role and its budget once for a whole worklist page. */
    public function writerChoices(): array
    {
        $state = ['catalog'=>'', 'budget'=>null, 'options'=>[], 'reviewers'=>[], 'defaultProfile'=>null, 'billingIssues'=>['writer'=>[], 'reviewer'=>[]],
            'default'=>$this->settings->getString('ai.round.writer', ''), 'reviewerDefault'=>$this->settings->getString('ai.round.reviewer', '')];
        try { $registry = $this->catalog->read(); }
        catch (\DomainException) {
            $state['errorCode'] = 'queue_unavailable';
            return $state;
        }
        $state['budget'] = $registry['budget'];
        $state['catalog'] = hash('sha256', ReportRoundCatalog::json($registry));
        $ready = [];
        foreach ($registry['profiles'] as $profile) {
            $ready[$profile['connectionId']] ??= $this->adapter->ready($profile);
            $label = $profile['model'].' · '.$profile['connection']['host'];
            if ($profile['connection']['billing'] === 'subscription') $label .= ' · '.$this->i18n->trans('Abo');
            $choice = ['id' => $profile['id'], 'model' => $profile['model'], 'label' => $label,
                'provider' => AiConnectionStore::PRESETS[$profile['connectionId']]['name'] ?? $profile['connection']['host'],
                'live' => $profile['connection']['protocol'] !== 'fake'];
            foreach (array_unique($profile['roles']) as $role) {
                $kind = $role === 'reviewer' ? 'review' : 'writer';
                $status = ReportRoundCatalog::availability($profile, $ready[$profile['connectionId']], $registry['budget'], $kind);
                $issue = ReportRoundBillingIssue::noticeFor($status, $profile, $role);
                if ($issue) $state['billingIssues'][$role][$profile['id']] = $issue;
                $option = $choice + ['estimate' => ReportRoundCatalog::estimate($profile, $kind)];
                if ($role === 'writer') {
                    if ($profile['id'] === $state['default']) $state['defaultProfile'] = $option + ['status'=>$status];
                    if ($status === 'ready') $state['options'][] = $option;
                } elseif ($status === 'ready') {
                    $state['reviewers'][] = $option;
                }
            }
        }
        return $state;
    }

    public function enqueue(Finding $finding, string $id, string $language, string $basis, string $profile, bool $live, string $catalog,
        ?string $reviewer = null, ?array $writingStyle = null, array $members = [], bool $forForm = false,
        ?string $replacesDraft = null, ?string $retryOf = null, ?string $sqlRun = null, ?array $writerPages = null, ?string $bundleRun = null,
        ?string $fixHint = null, ?array &$writerJobs = null, bool $usesDefaultWritingProfile = false, ?array $languageOverride = null): string
    {
        return $this->rounds->start($finding, $id, $language, $basis, [$profile], $reviewer, false, $live, $catalog,
            !$forForm, $writingStyle, $members, $forForm, $replacesDraft, $retryOf, $sqlRun, $writerPages, $bundleRun, $fixHint, $writerJobs,
            $usesDefaultWritingProfile, $languageOverride);
    }

    public function prepareWriterPages(Finding $finding, ?array $style, ?array $selection = null): array
    {
        return $this->rounds->prepareWriterPages($finding, $style, $selection);
    }

    /** The explicit follow-up action approves dispatch with today's default writing setup. */
    public function enqueueReplacement(Finding $finding, string $language, string $attempt, ReportWritingStyle $styles, ?array $writerPages = null): string
    {
        if (GmailDraftTracking::unsettled($this->db, $finding->getId())) {
            throw new FindingFormException('Der Status des Gmail-Entwurfs muss zuerst geklärt werden.');
        }
        $source = $this->currentEmailBasis($finding, $language);
        $writers = $this->writerChoices();
        $writer = $writers['defaultProfile'];
        if (!$source || ($writer['status'] ?? null) !== 'ready') {
            throw new FindingFormException('Der Neuentwurf konnte mit der aktuellen Schreibkonfiguration nicht eingereiht werden.');
        }
        $reviewer = null;
        foreach ($writers['reviewers'] as $candidate) {
            if ($candidate['id'] === $writers['reviewerDefault']) $reviewer = $candidate;
        }
        if ($writers['reviewerDefault'] !== '' && $reviewer === null) {
            throw new FindingFormException('Der Neuentwurf konnte mit der aktuellen Schreibkonfiguration nicht eingereiht werden.');
        }
        try {
            return $this->enqueue($finding, Uuid::v7()->toRfc4122(), $language, $source['hash'], $writer['id'],
                $writer['live'] || ($reviewer['live'] ?? false), $writers['catalog'], $reviewer['id'] ?? null, $styles->grantDefault(),
                replacesDraft: $attempt, writerPages: $writerPages, usesDefaultWritingProfile: true);
        } catch (UnpreparedStageArtifact $error) {
            throw new \DomainException('The contact evidence changed. Refresh the case.', previous: $error);
        }
    }

    /** Project the reviewed disclosure and publication evidence from the frozen writer revision. */
    public function reviewInput(Finding $finding, string $round, string $writer, string $hash): ?array
    {
        $draft = $this->draft($finding, $round, $writer, withReviewMembers: true);
        if (!hash_equals($hash, DisclosureStageQueue::reviewHash($draft))) return null;

        $input = ['disclosure'=>array_intersect_key($draft, array_flip(['channel','recipient','subject','language','members','body']))];
        $config = json_decode((string) $this->db->fetchOne('SELECT config FROM ai_text_job WHERE id=?', [$writer]), true);
        $named = $config['contactEvidence'] ?? null;
        if (isset($draft['contactEvidence']) || is_string($named)) {
            $input['contact_evidence'] = ($draft['contactEvidence'] ?? []) + (is_string($named) ? ['company_text'=>$named] : []);
        }
        return $input;
    }

    /** Resolve only the requested, immutable writer revision against a single current case/contact snapshot. */
    public function draft(Finding $finding, string $round, string $job, ?string $contactBasis = null, bool $withReviewMembers = false,
        bool $withLintContext = false): array
    {
        if (!Uuid::isValid($round) || !Uuid::isValid($job) || !$this->rounds->available()) throw self::unavailable();
        return SqliteConnection::readTransactional($this->db, function () use ($finding, $round, $job, $contactBasis, $withReviewMembers, $withLintContext): array {
            $row = $this->db->fetchAssociative("SELECT r.*, j.id AS job_id, j.state AS job_state, j.config, j.result
                FROM ai_text_job j JOIN ai_text_round r ON r.id = j.round_id
                WHERE r.finding_id = ? AND r.id = ? AND j.id = ? AND j.kind IN ('writer', 'revision', 'edit')",
                [$finding->getId(), $round, $job]);
            if (!$row || !$this->openable(['id'=>$row['job_id'], 'state'=>$row['job_state'], 'round_state'=>$row['state']] + $row)
                || !$this->rounds->current($finding, $row)) throw self::unavailable();
            $basis = json_decode($row['basis'], true, flags: JSON_THROW_ON_ERROR);
            $language = $basis['language'];
            // Report-only rounds acquire a recipient when the user chooses the handoff in the round view.
            $forForm = isset($basis['formContact']);
            $expected = $contactBasis ?? (isset($basis['emailContact']) || $forForm ? $row['basis_hash'] : '');
            $sqlRun = $basis['sqlRun'] ?? null;
            $currentHash = $row['basis_hash'];
            $handoff = null;
            if (!isset($basis['emailContact']) && !$forForm) {
                $current = $this->rounds->basis($finding, $basis['configuredLanguage'] ?? $language, true);
                if ($current['basis']['language'] !== $language || !empty($current['basis']['contactDecision']['conflict'])) throw self::unavailable();
                $currentHash = $current['hash'];
                if (isset($basis['writerRules'])) $handoff = $current['basis'];
            }
            if (!hash_equals($currentHash, $expected)) throw self::unavailable();
            $result = ReportRoundAdapter::validate('writer', json_decode($row['result'], true, flags: JSON_THROW_ON_ERROR));
            $preview = $this->emails->preview($finding, $language, sqlRun: $sqlRun, platform: $basis['platformContact'] ?? null);
            $config = json_decode($row['config'], true, flags: JSON_THROW_ON_ERROR);
            $config['usesDefaultWritingProfile'] ??= isset($config['defaultWritingProfileRevision'])
                || (EmailWritingBlocks::compositionStyle($config) !== null
                    && $this->db->fetchOne("SELECT 1 FROM sqlite_master WHERE type='table' AND name='disclosure_stage_run'")
                    && (bool) $this->db->fetchOne("SELECT 1 FROM disclosure_stage_run WHERE finding_id=? AND json_extract(details,'$.writer')=?",
                        [$finding->getId(), $job]));
            $basis = ReportRoundService::withEditorialTechnical($basis, $row);
            if ($handoff !== null) {
                $basis += array_intersect_key($handoff, ['contactDecision'=>true, 'emailContact'=>true]);
                $guardOperators = EmailWritingBlocks::usesSingleSiteSalutationGuards($config);
                $config['blockValues'] = $this->emails->roundBlockValues($basis, EmailWritingBlocks::compositionStyle($config),
                    ContactOrigin::forFinding($this->db, $finding->getId(), selectedPublicationOnly: true, guardOperatorNames: $guardOperators,
                        pageTitle: $basis['finding_analysis']['page_title'] ?? null),
                    polish: !empty($config[EmailWritingBlocks::RECIPIENT_POLISH]), guardJunkNames: !empty($config[EmailWritingBlocks::TEMPLATE_V3]),
                    useV4: $config[EmailWritingBlocks::TEMPLATE_V4] ?? false, guardOperatorNames: $guardOperators);
            }
            $rendered = $this->rounds->draftRender($basis, $result, $config);
            if ($forForm && mb_strlen($rendered['body']) > ReportRoundService::FORM_TEXT_LIMIT) {
                throw new EmailPreparationException('form_length', 'The submission-form text exceeds the configured length.');
            }
            $draft = ['subject' => self::subject($finding, $basis, $config), 'body' => $rendered['body'],
                'channel' => $forForm ? 'web' : 'email', 'recipient' => $preview['contact']['destination'], 'language' => $language,
                // The round still uses the built-in contact preview fingerprint for submission.
                'fingerprint' => $preview['fingerprint'], 'profileId' => EmailWritingProfileService::BUILTIN,
                'roundId' => $round, 'jobId' => $job, 'contactBasis' => $currentHash, 'model' => $this->model($row['config']),
                'reviews' => $this->reviews([$job])[$job] ?? []]
                + array_intersect_key($rendered, ['slot_check'=>true, 'profile_revision'=>true, 'renderedProfileRevision'=>true]);
            if ($withReviewMembers) {
                $draft['members'] = self::reviewMembers($this->db, $finding->getId(), $basis, $config);
                $draft['selection'] = [$finding->getId(), ...array_keys($basis['bundle'] ?? [])];
                if (!$forForm) {
                    $draft['contactEvidence'] = RecipientEvidence::forDraft($this->db, $finding->getId(), $current['basis'] ?? $basis, $draft['recipient'],
                        bindBundleSource: EmailWritingBlocks::usesBundleTemplate($basis, $config));
                }
            }
            if ($withLintContext && !$forForm) {
                $draft['lintContext'] = EmailLintContext::fromRevision($this->db, $finding->getId(), $basis, $config, $rendered);
            }
            return $draft;
        });
    }

    public function enforceFinalWriterLint(Finding $finding, array $input): void
    {
        // Retired soft phrasing never reaches Gmail, independent of the editorial lint mode.
        if (is_string($input['body'] ?? null) && EmailBlockLint::retiredPhrase($input['body']) !== null) {
            throw new EmailPreparationException('review_decision', 'Replace retired soft phrasing before creating the draft.', 409);
        }
        $enforce = $this->settings->emailLintMode() === 'enforce';
        // The platform safeguards apply independently of the editorial lint mode.
        if (!$enforce && (!ReportRoundService::supportsEditorialContext($this->db)
            || !$this->db->fetchOne("SELECT 1 FROM ai_text_round WHERE id=? AND finding_id=?
                AND (json_type(editorial_context,'$.platformBundle')='object' OR json_type(basis,'$.platformBundle')='object')",
                [$input['roundId'], $finding->getId()]))) return;
        $draft = $this->draft($finding, $input['roundId'], $input['jobId'], $input['contactBasis'], withLintContext: true);
        $context = $draft['lintContext'] ?? [];
        $writerRules = isset($context['writerRules']);
        $platform = !empty($context['platformBundle']);
        if (!$platform && !$writerRules && !in_array(true, array_column($draft['slot_check']['slots'] ?? [], 'required'), true)) return;
        $final = array_intersect_key($input, ['subject'=>true, 'body'=>true, 'language'=>true]) + $draft;
        foreach ((new EmailBlockLint())->inspect($final, $context) as $hit) {
            if ($hit['severity'] === 'error' && (EmailBlockLint::isMandatoryPlatformHit($hit, $context)
                || ($enforce && ($writerRules || $hit['rule'] === 'SLOT')))) {
                throw new EmailPreparationException('review_decision', 'Review the final draft against the approved case and contact before creating it.', 409);
            }
        }
    }

    /** The audit can refer to a revision whose report basis or contact route has since changed. */
    public function frozenContentHash(Finding $finding, string $job): ?string
    {
        $row = $this->db->fetchAssociative("SELECT r.*, j.config, j.result
            FROM ai_text_job j JOIN ai_text_round r ON r.id=j.round_id
            WHERE j.id=? AND r.finding_id=? AND j.state='done' AND j.kind IN ('writer','edit','revision')", [$job, $finding->getId()]);
        if (!$row) return null;
        $basis = ReportRoundService::withEditorialTechnical(json_decode($row['basis'], true, flags: JSON_THROW_ON_ERROR), $row);
        $recipient = $basis['emailContact']['destination'] ?? $basis['formContact']['destination'] ?? null;
        if ($recipient === null) return null;
        $result = ReportRoundAdapter::validate('writer', json_decode($row['result'], true, flags: JSON_THROW_ON_ERROR));
        $config = json_decode($row['config'], true, flags: JSON_THROW_ON_ERROR);
        return DisclosureStageQueue::gmailContentHash([
            'recipient'=>$recipient, 'subject'=>self::subject($finding, $basis, $config), 'body'=>$this->rounds->draftBody($basis, $result, $config),
        ]);
    }

    private static function subject(Finding $finding, array $basis, array $config): string
    {
        if (isset($basis['formContact'])) return '';
        // The assembled subject always names the type and host.
        $host = explode(': ', explode("\n", $basis['technical'], 2)[0], 2)[1] ?? $finding->getDomain()->getHostname();
        return EmailPreparationService::roundSubject($basis, $host, $config);
    }

    public static function reviewMembers(Connection $db, string $lead, array $basis, array $config = []): array
    {
        $ids = array_values(array_diff([$lead, ...array_keys($basis['bundle'] ?? [])], isset($basis['evidenceLead']) ? [$lead] : []));
        $platform = $basis['platformContact'] ?? null;
        $bundleTemplate = EmailWritingBlocks::usesBundleTemplate($basis, $config);
        $bundleRoute = $bundleTemplate && $platform === null
            ? RecipientEvidence::selectedRoute($db, $lead, $basis, $basis['emailContact']['destination']) : null;
        if ($bundleRoute === false) throw self::unavailable();
        $bundleSource = $bundleRoute === null ? null : RecipientEvidence::bundleSource($basis);
        $bundleContact = $bundleTemplate ? RecipientEvidence::bundleRoute($basis) : null;
        $cases = $db->fetchAllAssociativeIndexed("SELECT f.id,d.hostname,p.snapshot_json,r.source,r.provenance
            FROM finding f JOIN domain d ON d.id=f.domain_id
            JOIN finding_report_current p ON p.finding_id=f.id AND p.is_current=1
            LEFT JOIN finding_contact_route r ON r.finding_id=f.id WHERE f.id IN (?)", [$ids], [ArrayParameterType::STRING]);
        $members = [];
        foreach ($ids as $id) {
            $case = $cases[$id] ?? throw self::unavailable();
            if ($platform !== null) {
                $case['source'] = $platform['source'];
                $case['provenance'] = '{"provider":"security_txt"}';
            } elseif ($case['provenance'] === null) {
                throw self::unavailable();
            }
            if ($bundleRoute !== null) {
                $case['source'] = $bundleSource;
                $case['provenance'] = $bundleRoute['provenance'];
            }
            $snapshot = json_decode($case['snapshot_json'], true, flags: JSON_THROW_ON_ERROR);
            $components = $snapshot['components'];
            if (isset($basis['sqlRun'])) {
                $details = $db->fetchOne('SELECT details FROM disclosure_stage_run WHERE id=?', [$basis['sqlRun']]);
                $check = json_decode($details, true, flags: JSON_THROW_ON_ERROR)['sqlChecks'][$id];
                $components = DisclosurePilotSql::components($components, $check['claim']);
            }
            $source = ContactSourceEvidence::host($case['source']) === null ? null : $case['source'];
            if (!$bundleTemplate && $source !== null) $source = strtok($source, '?#');
            $provenance = json_decode($case['provenance'], true, flags: JSON_THROW_ON_ERROR);
            $origin = $provenance['provider'] ?? $provenance['origin'];
            // The security.txt lookup also reads published pages such as the imprint; name what the address actually came from.
            if ($origin === 'security_txt' && $source !== null && !EmailWritingBlocks::isSecurityTxt($source)) $origin = 'published_page';
            $member = ['host'=>$case['hostname'],'contactSource'=>$source,'contactOrigin'=>$origin,
                'components'=>array_map(static fn (array $component) => array_intersect_key($component, ['code'=>true,'certainty'=>true]),
                    $components)];
            if (isset($basis['caseMembers'][$id])) {
                $routes = $basis['contactDecision']['routes'] ?? [];
                $route = $bundleContact ?? $routes[$id] ?? reset($routes);
                $caseMember = $basis['caseMembers'][$id];
                $member += ['reference'=>$id, 'parameters'=>$caseMember['parameters'],
                    'location'=>$caseMember['path'], 'contactRelation'=>$route['relation'] ?? null,
                    'contactPurpose'=>$route['purpose'] ?? null];
                if (($segment = WriterCaseLocation::pathSegment($caseMember)) !== null) $member['path_segment'] = $segment;
            }
            $members[] = $member;
        }
        return $members;
    }

    /** Group reviews by their exact parent revision, even when one round contains several writers. */
    private function reviews(array $parents): array
    {
        if (!$parents) return [];
        $rows = $this->db->fetchAllAssociative("SELECT j.parent_id, j.state, j.result, j.config
            FROM ai_text_job j JOIN ai_text_job p ON p.id=j.parent_id AND p.round_id=j.round_id
            WHERE j.kind='review' AND j.parent_id IN (?) ORDER BY j.rowid", [$parents], [ArrayParameterType::STRING]);
        $reviews = [];
        foreach ($rows as $row) {
            $result = $row['result'] !== null && in_array($row['state'], ['done','missing_context'], true)
                ? json_decode($row['result'], true, flags: JSON_THROW_ON_ERROR) : [];
            $reviews[$row['parent_id']][] = ['model'=>$this->model($row['config']), 'state'=>$row['state'],
                'verdict'=>$result['verdict'] ?? null, 'feedback'=>$result['feedback'] ?? null];
        }
        return $reviews;
    }

    private function model(string $config): string
    {
        $config = json_decode($config, true, flags: JSON_THROW_ON_ERROR);
        return $config['profile']['model'] ?? $config['manual']['model'] ?? '';
    }

    private function currentEmailBasis(Finding $finding, string $language): ?array
    {
        try { return $this->rounds->basis($finding, $language, true); }
        catch (EmailPreparationException) { return null; }
    }

    private function openable(array $row): bool
    {
        return $row['state'] === 'done' && ($row['round_state'] === 'open'
            || ($row['round_state'] === 'accepted' && $row['accepted_id'] === $row['id']));
    }

    private static function unavailable(): EmailPreparationException
    {
        return new EmailPreparationException('queue_draft_unavailable', 'This revision is unavailable for the current case and email contact. Check the round and the selected contact.', 409);
    }
}
