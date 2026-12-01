<?php

declare(strict_types=1);

namespace App\Pipeline\Operator;

use App\Doctrine\SqliteConnection;
use App\Entity\Finding;
use App\Repository\FindingRepository;
use App\Service\{ContactBoardBatch, ContactDiscoveryService, ContactRouteService, ContactSourceEvidence, ContactWorklist, DisclosureGrouping,
    DisclosureStageGuard, DisclosureStageOwnership, DisclosureStageQueue, OperatorBundleDecision, PublishedContactPage, ReportRoundCatalog};
use App\Value\RegistrableDomain;
use Doctrine\DBAL\{ArrayParameterType, Connection, ParameterType};

final class BundleCandidateFinder
{
    private const OPEN_BLOCKS = ['claim_conflict','route_contact_choice','contact_choice_cost','provider_budget',
        'route_budget','budget_reached','research_uncertain','research_budget','budget_pending','route_contact'];

    private ?bool $proposalTables = null;
    private ?bool $available = null;

    public function __construct(
        private readonly Connection $db,
        private readonly DisclosureStageGuard $guard,
        private readonly FindingRepository $findings,
        private readonly DisclosureGrouping $grouping,
    ) {}

    public function available(): bool
    {
        return $this->available ??= $this->proposalTablesAvailable() && (bool) $this->db->fetchOne(
            "SELECT 1 FROM pragma_table_info('disclosure_spend') WHERE name='operator_bundle'",
        );
    }

    private function proposalTablesAvailable(): bool
    {
        return $this->proposalTables ??= (int) $this->db->fetchOne("SELECT count(*) FROM sqlite_master
            WHERE type='table' AND name IN ('disclosure_bundle_proposal','disclosure_bundle_proposal_member')") === 2;
    }

    public static function beforeWriter(array $run): bool
    {
        $details = $run['details'];
        return $run['stage'] <= 3 && in_array($run['state'], ['running','waiting','done','blocked'], true)
            && ($run['state'] !== 'blocked' || in_array($run['reason'], self::OPEN_BLOCKS, true))
            && !array_filter(array_intersect_key($details, array_flip([
                'round','writer','writerJobs','redraftOf','gmailDispatch','gmailReceipt','supersededDrafts','replaceOf',
                'replaceRequest','deleteRequest','manualBundle','platform','platformDispatch',
            ])))
            && !in_array($run['reason'], ['pilot_ready','merged_into','duplicate_finding','deferred'], true);
    }

    /** Compare public suffixes using the same registrable-domain boundary as the stage queue. */
    public static function crossTld(string $a, string $b): bool
    {
        $a = RegistrableDomain::forHost($a);
        $b = RegistrableDomain::forHost($b);
        return $a !== null && $b !== null && strstr($a, '.') !== strstr($b, '.');
    }

    /** Exact-host exclusions also apply after a retry creates a new run or merges cases on either side. */
    public function separated(array $left, array $right): bool
    {
        if (!$this->proposalTablesAvailable()) return false;
        $left = array_unique(array_map(self::normalizeHost(...), $left));
        $right = array_unique(array_map(self::normalizeHost(...), $right));
        return (bool) $this->db->fetchOne("SELECT 1 FROM disclosure_bundle_proposal_member a
            JOIN disclosure_bundle_proposal_member b ON b.proposal_id=a.proposal_id AND a.run_id<>b.run_id
            JOIN disclosure_bundle_proposal p ON p.id=a.proposal_id
            WHERE a.exact_host IN (?) AND b.exact_host IN (?) AND p.status='decided'
                AND (p.decision='separate' OR (p.decision='bundle' AND a.selected<>b.selected)) LIMIT 1",
            [$left, $right], [ArrayParameterType::STRING, ArrayParameterType::STRING]);
    }

    public function hasHold(array $hosts, string $except = ''): bool
    {
        return $this->activeHold($hosts, except: $except) !== null;
    }

    public function holdForFindings(array $findings): ?array
    {
        if (!$this->proposalTablesAvailable()) return null;
        $hosts = $this->db->fetchFirstColumn('SELECT d.hostname FROM finding f JOIN domain d ON d.id=f.domain_id WHERE f.id IN (?)',
            [$findings], [ArrayParameterType::STRING]);
        return $this->activeHold($hosts, $findings);
    }

    private function activeHold(array $hosts, array $findings = [], string $except = ''): ?array
    {
        if (!$this->proposalTablesAvailable()) return null;
        return $this->db->fetchAssociative("SELECT p.id, p.decision FROM disclosure_bundle_proposal_member m
            JOIN disclosure_bundle_proposal p ON p.id=m.proposal_id
            WHERE (m.exact_host IN (?) OR m.finding_id IN (?)) AND p.id<>? AND (p.status IN ('pending','assessed')
                OR (p.status='decided' AND p.decision='defer'))
            ORDER BY p.decision IS NOT 'defer', p.created_at DESC, p.id LIMIT 1",
            [array_unique(array_map(self::normalizeHost(...), $hosts)), $findings, $except],
            [ArrayParameterType::STRING, ArrayParameterType::STRING, ParameterType::STRING]) ?: null;
    }

    private static function normalizeHost(string $host): string
    {
        try {
            return ExactHost::normalize($host);
        } catch (\InvalidArgumentException) {
            return strtolower(rtrim($host, '.'));
        }
    }

    public function eligibleOpenProposalFindings(): array
    {
        if (!$this->proposalTablesAvailable()) return [];
        $read = fn () => array_column(array_column($this->candidateRuns(null, openProposalMembersOnly: true), 'run'), 'finding_id');
        return $this->db->isTransactionActive() ? $read() : SqliteConnection::readTransactional($this->db, $read);
    }

    private function candidateRuns(?array $deferredFindings, bool $openProposalMembersOnly = false): array
    {
        $eligibility = $deferredFindings !== null ? ' AND r.finding_id IN (?)' : ' AND r.reason IS NOT ?'.
            ($this->proposalTablesAvailable() ? " AND NOT EXISTS (SELECT 1 FROM disclosure_bundle_proposal_member m
                JOIN disclosure_bundle_proposal p ON p.id=m.proposal_id
                WHERE m.finding_id=r.finding_id AND p.status='decided' AND p.decision='defer')" : '');
        if ($openProposalMembersOnly) {
            $eligibility .= " AND EXISTS (SELECT 1 FROM disclosure_bundle_proposal_member m
                JOIN disclosure_bundle_proposal p ON p.id=m.proposal_id
                WHERE m.finding_id=r.finding_id AND p.status IN ('pending','assessed'))";
        }
        $parameters = [self::OPEN_BLOCKS, $deferredFindings ?? OperatorBundleDecision::DEFERRED];
        $types = [ArrayParameterType::STRING, $deferredFindings === null ? ParameterType::STRING : ArrayParameterType::STRING];
        $rows = $this->db->fetchAllAssociative("SELECT r.rowid AS scan_id,r.id,r.finding_id,r.stage,r.state,r.reason,r.target,r.basis,r.details,d.hostname,f.url,
                c.basis_revision AS finding_revision,
                (SELECT MAX(revision) FROM finding_report_revision rr WHERE rr.finding_id=f.id) AS report_revision
            FROM disclosure_stage_run r JOIN finding f ON f.id=r.finding_id JOIN domain d ON d.id=f.domain_id
            JOIN contact_work_item w ON w.finding_id=f.id
            LEFT JOIN finding_report_context c ON c.finding_id=f.id
            WHERE r.stage <= 3 AND r.state IN ('running','waiting','done','blocked') AND (r.state<>'blocked' OR r.reason IN (?))".$eligibility."
                AND r.rowid=(SELECT MAX(n.rowid) FROM disclosure_stage_run n WHERE n.finding_id=r.finding_id)
            ORDER BY lower(rtrim(d.hostname,'.')),r.id", $parameters, $types);
        $open = array_fill_keys(ContactWorklist::openFirstContactFindings($this->db, array_column($rows, 'finding_id')), true);
        if (!$open) return [];
        $owners = DisclosureStageOwnership::latest($this->db, array_keys($open), (int) min(array_column($rows, 'scan_id')));
        $candidates = $related = [];
        foreach ($rows as $run) {
            $finding = $run['finding_id'];
            if (!isset($open[$finding])) continue;
            $run['details'] = json_decode($run['details'], true, flags: JSON_THROW_ON_ERROR);
            if (!self::beforeWriter($run)) continue;
            $host = self::normalizeHost($run['hostname']);
            $domain = RegistrableDomain::forHost($host);
            if ($domain === null) continue;
            // Only an apparent newer owner needs the full merged/duplicate reference resolution.
            if ($owners[$finding] !== (int) $run['scan_id']
                && (DisclosureStageQueue::currentRun($this->db, $finding)['id'] ?? null) !== $run['id']) continue;
            $run['target'] = (int) $run['target'];
            $run['stage'] = (int) $run['stage'];
            $members = array_keys(($run['details']['members'] ?? []) + ($run['details']['duplicates'] ?? []));
            $related += array_fill_keys($members, true);
            $candidates[$run['id']] = compact('run', 'host', 'domain', 'members');
        }
        $hosts = $related ? $this->db->fetchAllKeyValue('SELECT f.id,d.hostname FROM finding f JOIN domain d ON d.id=f.domain_id
            WHERE f.id IN (SELECT value FROM json_each(?))', [ReportRoundCatalog::json(array_keys($related))]) : [];
        $hosts = array_map(self::normalizeHost(...), $hosts);
        foreach ($candidates as $id => $candidate) {
            foreach ($candidate['members'] as $member) {
                if (isset($hosts[$member]) && $hosts[$member] !== $candidate['host']) {
                    unset($candidates[$id]);
                    break;
                }
            }
        }
        return $candidates;
    }

    /** Build groups from local first-contact runs. Every member must match the other members directly. */
    public function forRun(string $runId, ?array $deferredFindings = null): ?array
    {
        $read = fn () => $this->readBundle($runId, $deferredFindings);
        return $this->db->isTransactionActive() ? $read() : SqliteConnection::readTransactional($this->db, $read);
    }

    private function readBundle(string $runId, ?array $deferredFindings): ?array
    {
        $candidates = $this->candidateRuns($deferredFindings);
        if (!isset($candidates[$runId]) || ($deferredFindings === null && count($candidates) < 2)) return null;
        $members = $this->loadMembers($candidates, $deferredFindings !== null);
        if ($deferredFindings !== null) {
            // An explicit deferral retains the affected runs even when a matching signal disappears.
            return $this->snapshot(array_values($members));
        }

        // Use the same stable host order for every participant, never widen an existing group transitively.
        $groups = $index = [];
        foreach ($members as $member) {
            $keys = self::matchKeys($member);
            $candidates = [];
            foreach ($keys as $key) $candidates += $index[$key] ?? [];
            ksort($candidates);
            foreach ($candidates as $groupId => $_) {
                $group = &$groups[$groupId];
                if (count($group) >= ContactBoardBatch::LIMIT) continue;
                foreach ($group as $other) {
                    if (!$this->matches($member, $other)) continue 2;
                }
                $group[] = $member;
                unset($group);
                continue 2;
            }
            unset($group);
            $groupId = count($groups);
            $groups[] = [$member];
            foreach ($keys as $key) $index[$key][$groupId] = true;
        }
        foreach ($groups as $group) {
            if (count($group) >= 2 && in_array($runId, array_column($group, 'runId'), true)) return $this->snapshot($group);
        }
        return null;
    }

    private function loadMembers(array $candidates, bool $deferred): array
    {
        $identities = $this->guard->operators(array_values(array_unique(array_column($candidates, 'host'))));
        $labels = array_count_values(array_map(static fn (array $candidate): string => strstr($candidate['domain'], '.', true), $candidates));
        $members = [];
        foreach (array_chunk($candidates, 100, true) as $batch) {
            $members += $this->loadMemberBatch($batch, $identities, $labels, $deferred);
        }
        return $members;
    }

    private function loadMemberBatch(array $candidates, array $identities, array $labels, bool $deferred): array
    {
        $ids = array_column(array_column($candidates, 'run'), 'finding_id');
        $research = $this->loadCurrentResearch(array_combine($ids, array_column($candidates, 'host')));
        $refs = $needsCase = [];
        foreach ($candidates as $id => &$candidate) {
            ['run'=>$run, 'host'=>$host, 'domain'=>$domain] = $candidate;
            $finding = $run['finding_id'];
            $identity = $identities[$host] ?? [];
            // With only a unique label and no external evidence a run cannot match any group.
            if (!$deferred && !isset($research[$finding]) && !isset($identity['operatorRef']) && $labels[strstr($domain, '.', true)] === 1) {
                unset($candidates[$id]);
                continue;
            }
            $candidate['refs'] = array_column($identity['hostEvidence'][$host] ?? [], 'evidenceRef');
            if (isset($identity['seatEvidence'])) $candidate['refs'][] = $identity['seatEvidence'];
            $refs += array_fill_keys($candidate['refs'], true);
            $candidate['research'] = $research[$finding] ?? [];
            foreach ($candidate['research'] as [$row, $result]) {
                if (ContactRouteService::suggestionCurrent($result) && !isset($result['metadata']['reused_from'])
                    && ($row['provider'] === 'ai_web' || isset($result['case_binding']) || !empty($result['contacts']))) {
                    $needsCase[] = $finding;
                    break;
                }
            }
        }
        unset($candidate);
        if (!$candidates) return [];

        $sources = $refs ? array_column($this->db->fetchAllAssociative('SELECT id,kind,source_url_or_local_ref,source_hash,
            quote_or_span_ref,fetched_at,expires_at,link_source_hash FROM disclosure_evidence
            WHERE id IN (SELECT value FROM json_each(?)) ORDER BY id', [ReportRoundCatalog::json(array_keys($refs))]), null, 'id') : [];
        $routes = $this->db->fetchAllAssociativeIndexed('SELECT finding_id,channel,destination,revision,provenance
            FROM finding_contact_route WHERE finding_id IN (SELECT value FROM json_each(?))',
            [ReportRoundCatalog::json(array_column(array_column($candidates, 'run'), 'finding_id'))]);
        $cases = [];
        if ($needsCase) {
            $query = $this->findings->createQueryBuilder('f')->addSelect('d')->join('f.domain', 'd')
                ->where('f.id IN (:ids)')->setParameter('ids', $needsCase);
            foreach ($query->getQuery()->getResult() as $case) $cases[$case->getId()] = $case;
        }

        $members = [];
        foreach ($candidates as $id => $candidate) {
            ['run'=>$run, 'host'=>$host, 'domain'=>$domain, 'refs'=>$refs, 'research'=>$rows] = $candidate;
            $finding = $run['finding_id'];
            $members[$id] = $this->member($run, $host, $domain, $identities[$host] ?? [],
                array_intersect_key($sources, array_fill_keys($refs, true)), $rows, $routes[$finding] ?? null, $cases[$finding] ?? null);
        }
        return $members;
    }

    /** Use the latest non-pending matching result per provider, including unusable results in the snapshot hash. */
    private function loadCurrentResearch(array $hosts): array
    {
        $current = [];
        // Read backwards through the case/fetched_at index, keeping only one result per provider.
        foreach ($this->db->iterateAssociative("SELECT finding_id,id,provider,result,fetched_at FROM contact_discovery
            WHERE finding_id IN (SELECT value FROM json_each(?)) AND provider IN ('security_txt','ai_web')
            ORDER BY finding_id DESC,fetched_at DESC,rowid DESC", [ReportRoundCatalog::json(array_keys($hosts))]) as $row) {
            $finding = $row['finding_id'];
            $provider = $row['provider'];
            // An empty entry still records that the finding has research history.
            $current[$finding] ??= [];
            if (isset($current[$finding][$provider])) continue;
            $result = json_decode($row['result'], true, flags: JSON_THROW_ON_ERROR);
            $host = $hosts[$finding];
            if (($result['status'] ?? null) === 'pending' || ($result['queried_domain'] ?? $host) !== $host) continue;
            $result['expires'] ??= (new \DateTimeImmutable($row['fetched_at']))->modify('+7 days')->format(DATE_ATOM);
            $current[$finding][$provider] = [$row, $result];
        }
        return $current;
    }

    private function member(array $run, string $host, string $domain, array $identity, array $sources, array $research,
        ?array $route, ?Finding $case): array
    {
        $id = $run['finding_id'];
        $runId = $run['id'];
        $label = strstr($domain, '.', true);
        $signals = $evidence = [];
        $add = static function (string $ref, string $kind, mixed $value, ?string $source) use (&$signals, &$evidence): void {
            $signals[$kind][] = $value;
            $evidence[$ref] = compact('kind', 'value', 'source');
        };
        $add('finding:'.$id.':label', 'label', $label, null);
        $pattern = self::pathPattern($run['url']);
        if ($pattern !== null) $add('finding:'.$id.':path', 'path', $pattern, null);

        $directoryEvidence = [];
        foreach ($sources as $source) {
            $directoryEvidence[$source['id']] = hash('sha256', ReportRoundCatalog::json($source));
            $value = $source['kind'] === 'seat' ? array_intersect_key($identity, array_flip(['identityKey','legalName','seat','territory'])) : $host;
            $add($source['id'], $source['kind'], $value, self::publicSource($source['source_url_or_local_ref']));
        }
        $mailbox = ($route['channel'] ?? null) === 'email' ? strtolower($route['destination']) : null;
        $publicationHost = $case === null ? null : strtolower(rtrim($case->getDomain()->getHostname(), '.'));
        $destinations = $currentAttempts = $publication = [];
        foreach ($research as [$row, $result]) {
            $currentAttempts[$row['id']] = hash('sha256', $row['fetched_at'].$row['result']);
            if (!ContactRouteService::suggestionCurrent($result) || isset($result['metadata']['reused_from'])) continue;
            if (($row['provider'] === 'ai_web' || isset($result['case_binding']))
                && ($case === null || !ContactDiscoveryService::bindingCurrent($this->db, $case, $result))) continue;
            $metadata = $result['metadata'] ?? [];
            $ref = 'discovery:'.$row['id'];
            $source = self::publicSource($result['source'] ?? null);
            $operators = $metadata['operators'] ?? [];
            if (($metadata['local_page'] ?? null) === 'imprint') $operators[] = ['name'=>$metadata['operator'] ?? null,
                'source'=>$result['source'] ?? null, 'type'=>'imprint'];
            foreach ($operators as $index => $operator) {
                $name = self::observedText($operator['name'] ?? null);
                $operatorSource = self::publicSource($operator['source'] ?? null);
                if ($name === null || ($operator['type'] ?? null) !== 'imprint'
                    || $operatorSource === null || PublishedContactPage::sitePage($operatorSource, $host) === null) continue;
                $add($ref.':operator:'.$index, 'legal_name', $name, $operatorSource);
            }
            $signature = self::observedText($metadata['application_signature'] ?? $metadata['cms_signature'] ?? null);
            if ($signature !== null && $source !== null && PublishedContactPage::sitePage($source, $host) !== null) {
                $add($ref.':application', 'application', $signature, $source);
            }
            if ($publicationHost === null || ($result['queried_domain'] ?? $publicationHost) !== $publicationHost
                || ($result['status'] ?? null) !== 'found' || array_key_exists('reused_from', (array) ($metadata ?? []))) continue;
            $publication[$row['id']] = [$row, $result];
            foreach ($result['contacts'] ?? [] as $contact) {
                if (($contact['channel'] ?? null) !== 'email' || !is_string($contact['value'] ?? null)) continue;
                $address = strtolower(preg_replace('/^mailto:/i', '', $contact['value']));
                if (filter_var($address, FILTER_VALIDATE_EMAIL)) $destinations[$address][] = $row['id'];
            }
        }
        $published = [];
        if ($route) $route['provenance'] = json_decode($route['provenance'], true, flags: JSON_THROW_ON_ERROR);
        foreach ($destinations as $destination => $attempts) {
            foreach ($attempts as $attempt) {
                [$row, $result] = $publication[$attempt];
                $proof = $this->grouping->publishedMailboxProof($destination, $route, $publicationHost, $row, $result);
                if ($proof === null) continue;
                $ref = 'discovery:'.$proof['attempt'].':contact:'.$proof['index'];
                $add($ref, 'published_mailbox', $destination, self::publicSource($proof['source']));
                $published[$destination] = $ref;
                break;
            }
        }
        ksort($currentAttempts);
        ksort($evidence);
        $signals['application'] ??= [];
        return [
            'runId'=>$runId, 'findingId'=>$id, 'host'=>$host, 'domain'=>$domain, 'target'=>$run['target'], 'basis'=>$run['basis'],
            'findingRevision'=>$run['finding_revision'], 'reportRevision'=>$run['report_revision'],
            'cases'=>$run['details']['members'] ?? [], 'duplicates'=>$run['details']['duplicates'] ?? [],
            'ready'=>($run['stage'] >= 2 || $run['state'] === 'done')
                && !isset($run['details']['contactDispatch']) && !isset($run['details']['cribrumDispatch']),
            'budget'=>$run['details']['budgetId'] ?? null, 'language'=>$run['details']['language'],
            'machineSql'=>!empty($run['details']['pilotSql']),
            'routeRevision'=>$route['revision'] ?? null, 'attempts'=>$currentAttempts, 'directoryEvidence'=>$directoryEvidence, 'signals'=>$signals, 'evidence'=>$evidence,
            'identity'=>array_intersect_key($identity, array_flip(['operatorRef','evidenceHash','scopeState'])),
            'verifiedHost'=>in_array('operator', array_column($identity['hostEvidence'][$host] ?? [], 'role'), true),
            'published'=>$published, 'selectedMailbox'=>$mailbox,
        ];
    }

    private static function matchKeys(array $member): array
    {
        $keys = ['label:'.$member['signals']['label'][0]];
        if (isset($member['identity']['operatorRef'])) $keys[] = 'operator:'.$member['identity']['operatorRef'];
        foreach (self::legalNames($member) as $name) $keys[] = 'name:'.$name;
        foreach ($member['published'] as $address=>$_) $keys[] = 'mailbox:'.$address;
        if (isset($member['signals']['path'])) {
            foreach ($member['signals']['application'] as $app) $keys[] = 'app:'.ReportRoundCatalog::json([$app, $member['signals']['path']]);
        }
        return $keys;
    }

    private function matches(array $a, array $b): bool
    {
        if (!self::crossTld($a['domain'], $b['domain']) || $a['machineSql'] !== $b['machineSql']) return false;
        return (bool) array_intersect(self::matchKeys($a), self::matchKeys($b)) && !$this->separated([$a['host']], [$b['host']]);
    }

    private static function legalNames(array $member): array
    {
        return array_map(static fn (string $name): string => mb_strtolower($name), [
            ...($member['signals']['legal_name'] ?? []), ...array_column($member['signals']['seat'] ?? [], 'legalName'),
        ]);
    }

    private function snapshot(array $group): array
    {
        $ranked = $group;
        usort($ranked, static fn (array $a, array $b): int => ($b['target'] <=> $a['target']) ?: ($a['host'] <=> $b['host']));
        $lead = $ranked[0];
        $auto = count($group) >= 2;
        $operator = $lead['identity']['evidenceHash'] ?? null;
        $sameOperator = $operator !== null;
        $mailbox = self::sharedMailbox($ranked);
        $samePublishedMailbox = $mailbox !== null;
        $ready = true;
        foreach ($group as &$member) {
            $counter = [];
            $names = self::legalNames($member);
            foreach ($group as $other) {
                $otherNames = self::legalNames($other);
                if ($member['runId'] === $other['runId']) continue;
                if ((isset($member['identity']['operatorRef'], $other['identity']['operatorRef'])
                        && $member['identity']['operatorRef'] !== $other['identity']['operatorRef'])
                    || ($names && $otherNames && array_diff($names, $otherNames))) {
                    foreach ($other['evidence'] as $ref => $source) {
                        if (in_array($source['kind'], ['legal_name','seat'], true)) $counter[] = $ref;
                    }
                    $auto = false;
                }
            }
            $member['counterEvidence'] = array_values(array_unique($counter));
            $auto = $auto && count(array_unique($names)) <= 1 && ($member['identity']['scopeState'] ?? null) !== 'hold_host_conflict';
            $sameOperator = $sameOperator && $member['verifiedHost'] && ($member['identity']['scopeState'] ?? null) === 'eligible'
                && ($member['identity']['evidenceHash'] ?? null) === $operator;
            $samePublishedMailbox = $samePublishedMailbox && $names && (bool) array_intersect(self::legalNames($lead), $names);
            $ready = $ready && $member['ready'];
            unset($member['ready']);
        }
        unset($member);
        foreach ($group as &$member) {
            $member['autoEvidenceIds'] = $sameOperator ? array_keys(array_filter($member['evidence'],
                static fn (array $entry): bool => $entry['kind'] === 'host_scope'))
                : ($samePublishedMailbox ? [$member['published'][$mailbox]] : []);
        }
        unset($member);
        $input = ['lead'=>$lead['runId'], 'language'=>$lead['language'], 'members'=>$group,
            'autoEligible'=>$auto && ($sameOperator || $samePublishedMailbox)];
        return ['hash'=>hash('sha256', ReportRoundCatalog::json($input)), 'ready'=>$ready, 'input'=>$input];
    }

    /** Every host must publish this mailbox independently. Preserve explicit contact selections. */
    public static function sharedMailbox(array $members): ?string
    {
        $common = $members[0]['published'];
        foreach ($members as $member) {
            $common = array_intersect_key($common, $member['published']);
            if ($member['selectedMailbox'] !== null) $common = array_intersect_key($common, [$member['selectedMailbox']=>true]);
        }
        return count($common) === 1 ? array_key_first($common) : null;
    }

    private static function publicSource(mixed $url): ?string
    {
        return is_string($url) && ContactSourceEvidence::host($url) !== null
            && parse_url($url, PHP_URL_USER) === null && parse_url($url, PHP_URL_PASS) === null
            ? strtok($url, '?#') ?: null : null;
    }

    private static function observedText(mixed $value): ?string
    {
        if (!is_string($value) || trim($value) === '' || !preg_match('/\A[\p{L}\p{M}\p{N} .,&()\/-]{1,160}\z/u', $value)) return null;
        return trim(preg_replace('/ +/', ' ', $value));
    }

    private static function pathPattern(string $url): ?array
    {
        $path = strtolower(parse_url($url, PHP_URL_PATH) ?: '/');
        $path = '/'.implode('/', array_map(static fn (string $part): string =>
            preg_match('/\A[a-z][a-z0-9._-]{0,47}\z/D', $part) && !preg_match('/\d{4}/', $part) ? $part : '{segment}',
            array_filter(explode('/', $path), 'strlen')));
        $params = [];
        foreach (explode('&', parse_url($url, PHP_URL_QUERY) ?: '') as $keyValue) {
            $name = strtolower(urldecode(explode('=', $keyValue, 2)[0]));
            if (preg_match('/\A[a-z_][a-z0-9_.-]{0,39}\z/D', $name)) $params[$name] = true;
        }
        $params = array_keys($params);
        sort($params);
        if ($params === [] && in_array($path, ['/', '/contact', '/impressum', '/about'], true)) return null;
        return ['path'=>substr($path, 0, 256), 'parameters'=>array_slice($params, 0, 24)];
    }
}
