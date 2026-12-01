<?php

declare(strict_types=1);

namespace App\Service;

use App\Doctrine\SqliteConnection;

use App\Entity\Finding;
use App\Repository\FindingRepository;
use App\Value\RegistrableDomain;
use Doctrine\DBAL\Connection;

final class DisclosurePilot
{
    public const DEFAULT_QUOTAS = ['dach'=>10, 'benelux'=>8, 'nordics'=>7];
    public const DEFAULT_SQL_MIN = 5;
    public const DEFAULT_SEED = '20261126';
    public const DEFAULT_MAX_AGE_DAYS = 30;
    private const REGIONS = [
        'de'=>'dach', 'at'=>'dach', 'ch'=>'dach',
        'nl'=>'benelux', 'be'=>'benelux', 'lu'=>'benelux',
        'dk'=>'nordics', 'se'=>'nordics', 'no'=>'nordics', 'fi'=>'nordics', 'is'=>'nordics',
    ];

    public function __construct(
        private readonly Connection $db,
        private readonly FindingRepository $findings,
        private readonly DisclosureStageQueue $stages,
        private readonly DisclosureStageGuard $guard,
        private readonly DisclosureBudget $budgets,
        private readonly ModelRouteOverview $routes,
        private readonly ?SettingsService $settings = null,
    ) {}

    public function preview(
        ?int $count = null,
        array $quotas = self::DEFAULT_QUOTAS,
        int $sqlMin = self::DEFAULT_SQL_MIN,
        string $seed = self::DEFAULT_SEED,
        ?\DateTimeImmutable $since = null,
        int $sqlMachine = 0,
        bool $withContact = false,
        ?string $tld = null,
    ): array {
        if (!$this->stages->available()) throw new \DomainException('unavailable');
        $since ??= self::since(self::DEFAULT_MAX_AGE_DAYS);
        $quotas += self::DEFAULT_QUOTAS;
        [$groups, $machine, $excluded] = $this->candidates($since->format('Y-m-d H:i:s'),
            $sqlMachine > 0, $withContact, isset($quotas['other']) || $tld !== null, $tld);
        if ($tld !== null) $quotas += ['other'=>0];
        $available = array_fill_keys(array_keys($quotas), ['xss'=>0, 'sql'=>0, 'mixed'=>0]);
        foreach ($groups as &$group) {
            $group['task'] = ModelRouteOverview::writerTask($group['components']);
            $group['type'] = $group['task'] === 'writer' ? 'xss'
                : (in_array('xss_confirmed', $group['components'], true) ? 'mixed' : 'sql');
            ++$available[$group['region']][$group['type']];
        }
        unset($group);

        $ranks = [];
        foreach (array_keys($groups) as $key) $ranks[$key] = hash('sha256', $seed."\0".$key);
        uksort($groups, static fn (string $a, string $b): int =>
            strcmp($groups[$b]['submittedAt'], $groups[$a]['submittedAt']) ?: strcmp($ranks[$a], $ranks[$b]));
        $selected = $this->select($groups, $count ?? array_sum($quotas), $quotas, $sqlMin);
        $seen = [];
        foreach ($selected as $group) {
            foreach ($group['hosts'] as $host) $seen[RegistrableDomain::forHost($host) ?? $host] = true;
        }
        $machineSelected = 0;
        foreach (array_diff_key($machine, $selected) as $key => $group) {
            if ($machineSelected === $sqlMachine) break;
            $domains = array_map(static fn (string $host): string => RegistrableDomain::forHost($host) ?? $host, $group['hosts']);
            if (array_intersect_key($seen, array_fill_keys($domains, true))) continue;
            $selected[$key] = $group + ['task'=>'writer_sql','type'=>'sql_machine'];
            $seen += array_fill_keys($domains, true);
            ++$machineSelected;
        }

        $config = $this->routes->configuration();
        $web = $config['webChoices'][$config['taskDefaults']['contact']] ?? null;
        $allowance = $web['reservation'] ?? OpenAiWebContactProvider::STAGE_RESERVATION_MICROUSD;
        $reviewer = $config['registry']['profiles'][$config['defaults']['reviewer']] ?? null;
        $reviewCost = $reviewer && $reviewer['connection']['protocol'] !== 'fake' ? ReportRoundCatalog::estimate($reviewer, 'review') : null;
        foreach ($selected as &$group) {
            $task = $group['task'];
            $writer = $config['registry']['profiles'][$config['taskDefaults'][$task] ?? $config['defaults'][$task]] ?? null;
            $writerCost = $writer && $writer['connection']['protocol'] !== 'fake' ? ReportRoundCatalog::estimate($writer) : null;
            // Planning estimates for unconfigured routes follow the pilot's recommended providers.
            // Each revision the full review may request costs another writer and review call.
            $rounds = 1 + ($this->settings?->reviewRevisions() ?? SettingsService::REVIEW_REVISIONS[0]);
            $group['estimate'] = $allowance + $rounds * (($writerCost ?? ($task === 'writer' ? 40000 : 0)) + ($reviewCost ?? 40000));
            $group['referenceEstimate'] = $web === null || $writerCost === null || $reviewCost === null;
            if ($group['type'] === 'sql_machine') {
                $analysis = $config['cribrumChoices'][$config['cribrumProfile']] ?? null;
                if ($analysis === null || $analysis['billing'] === 'metered') {
                    $group['estimate'] += count($group['cases']) * $config['cribrumSettings']['cost'];
                }
                $group['referenceEstimate'] = $group['referenceEstimate'] || $analysis === null;
            }
        }
        unset($group);

        return ['groups'=>array_values($selected), 'available'=>$available, 'limit'=>$this->budgets->limit('stages.budget'),
            'web'=>$allowance, 'routes'=>$config['revision'], 'since'=>$since->format('Y-m-d'), 'excluded'=>count($excluded)];
    }

    public static function since(int $days): \DateTimeImmutable
    {
        $today = new \DateTimeImmutable('today', new \DateTimeZone('Europe/Berlin'));
        $earliest = $today->setDate(1, 1, 1);
        return $today->sub(new \DateInterval('P'.min($days, $today->diff($earliest)->days).'D'));
    }

    private function candidates(string $cutoff, bool $withMachine, bool $withContact, bool $other, ?string $onlyTld): array
    {
        $groups = [];
        $machine = [];
        $domainGroups = [[], []];
        $excluded = [];
        $contacted = DisclosureStageGuard::contactedScopes($this->db);
        $sqlClaim = DisclosurePilotSql::claimSql();
        $gates = $withMachine ? "(p.gate='eligible' OR (p.gate='no_mail' AND machine_sql))" : "p.gate='eligible'";
        // Fetch first: an open cursor keeps an old WAL snapshot, and the per-candidate transactions below could not take the writer lock.
        $candidates = $this->db->fetchAllAssociative("SELECT f.id,d.hostname,COALESCE(f.submitted_at,f.created_at) AS intake_at,
                ($sqlClaim) IS NOT NULL AS machine_sql
            FROM finding f JOIN domain d ON d.id=f.domain_id
            JOIN finding_report_current p ON p.finding_id=f.id AND p.is_current=1
            WHERE f.status IN ('new','verified') AND $gates".($withContact ? " AND (EXISTS(SELECT 1 FROM finding_contact_route r WHERE r.finding_id=f.id AND r.channel='email')
                OR EXISTS(SELECT 1 FROM contact_discovery c, json_each(c.result, '$.contacts') e WHERE c.finding_id=f.id
                    AND json_extract(c.result, '$.status')='found' AND json_extract(e.value, '$.channel')='email'))" : '')."
            ORDER BY intake_at DESC,f.id");
        foreach ($candidates as $candidate) {
            $host = strtolower(rtrim($candidate['hostname'], '.'));
            $tld = substr(strrchr($host, '.') ?: '', 1);
            if ($onlyTld !== null && $tld !== $onlyTld) continue;
            $region = self::REGIONS[$tld] ?? ($other && $tld !== '' ? 'other' : null);
            if ($region === null) continue;
            $id = $candidate['id'];
            if ($this->stages->current($id)) continue;
            $machineSql = (bool)$candidate['machine_sql'];
            if ($machineSql && !$withMachine) continue;
            $finding = $this->findings->find($id);
            $basis = $finding instanceof Finding ? $this->stages->basis($finding, $machineSql) : null;
            if (!$basis || !ModelRouteOverview::writerTask($basis['components'])) continue;

            $operator = $this->guard->operator($host);
            if (DisclosureStageGuard::alreadyContacted($operator, $host, $contacted)) {
                $key = isset($operator['operatorRef']) ? 'operator:'.$operator['operatorRef'] : RegistrableDomain::forHost($host) ?? $host;
                $excluded[$key] = true;
                continue;
            }
            if (!ContactWorklist::openForFirstContact($this->db, $id)) continue;
            if ($this->guard->blocksPilot($operator, $host, $id) && !$this->stages->canJoinRunningDomain($finding, $basis, $machineSql)) continue;
            // Sites that publish the same mailbox on their own pages belong to one operator: one mail with all findings.
            $mailbox = isset($operator['operatorRef']) ? null : $this->publishedMailbox($id);
            $domain = RegistrableDomain::forHost($host) ?? $host;
            $key = isset($operator['operatorRef']) ? 'operator:'.$operator['operatorRef']
                : ($mailbox !== null ? 'mail:'.$mailbox : ($domainGroups[(int)$machineSql][$domain] ??= 'host:'.$host));
            if ($machineSql) $pool = &$machine;
            else $pool = &$groups;
            if (!isset($pool[$key])) {
                $pool[$key] = [
                    'key'=>$key,'term'=>$operator['evidenceHash'] ?? null,
                    'region'=>$region,'language'=>$region === 'dach' ? 'de' : 'en',
                    'hosts'=>[],'tlds'=>[],'cases'=>[],'components'=>[],
                    'submittedAt'=>$candidate['intake_at'], 'older'=>$candidate['intake_at'] < $cutoff,
                ];
            }
            if ($pool[$key]['cases'] && $candidate['intake_at'] < $cutoff) continue;
            if (count($pool[$key]['cases']) >= ContactBoardBatch::LIMIT) continue;
            $pool[$key]['cases'][$id] = $basis['hash'];
            $pool[$key]['hosts'][$host] = $host;
            $pool[$key]['tlds'][$tld] = '.'.$tld;
            $pool[$key]['components'] = array_values(array_unique([...$pool[$key]['components'], ...$basis['components']]));
        }

        return [$groups, $machine, $excluded];
    }

    /** The single email address the case's own imprint or contact page published, if any. */
    private function publishedMailbox(string $findingId): ?string
    {
        $addresses = $this->db->fetchFirstColumn("SELECT DISTINCT lower(json_extract(e.value,'$.value')) FROM contact_discovery c, json_each(c.result,'$.contacts') e
            WHERE c.finding_id=? AND c.provider='security_txt' AND json_extract(c.result,'$.status')='found'
              AND json_extract(c.result,'$.metadata.local_page') IN ('imprint','contact_page') AND json_extract(e.value,'$.channel')='email'", [$findingId]);
        return count($addresses) === 1 && is_string($addresses[0]) ? $addresses[0] : null;
    }

    private function select(array $groups, int $count, array $quotas, int $sqlMin): array
    {
        $selected = [];
        $slots = $quotas;
        foreach ($groups as $key => $group) {
            if (count($selected) === $count) break;
            $region = $group['region'];
            if ($slots[$region] > 0) {
                $selected[$key] = $group;
                --$slots[$region];
            }
        }
        $selected += array_slice(array_diff_key($groups, $selected), 0, $count - count($selected), true);
        $selected = array_intersect_key($groups, $selected);
        $needed = min($sqlMin, count($selected)) - count(array_filter($selected, static fn (array $group): bool => $group['task'] === 'writer_sql'));
        if ($needed <= 0) return $selected;

        $surplus = array_map(static fn (int $quota): int => -$quota, $quotas);
        $replaceable = array_fill_keys(array_keys($quotas), []);
        foreach ($selected as $key => $group) {
            ++$surplus[$group['region']];
            if ($group['task'] === 'writer') $replaceable[$group['region']][] = $key;
        }
        $sql = array_filter(array_diff_key($groups, $selected), static fn (array $group): bool => $group['task'] === 'writer_sql');
        // Keep the geographic allocation wherever a SQL group can replace XSS in the same region.
        foreach ($sql as $key => $group) {
            $region = $group['region'];
            if ($replaceable[$region] === []) continue;
            unset($selected[array_pop($replaceable[$region])], $sql[$key]);
            $selected[$key] = $group;
            if (--$needed === 0) return array_intersect_key($groups, $selected);
        }
        // Prefer moving a slot that was added while filling a regional shortfall.
        foreach ($sql as $key => $group) {
            $donors = array_intersect_key($surplus, array_filter($replaceable));
            if ($donors === []) break;
            $region = array_search(max($donors), $donors, true);
            unset($selected[array_pop($replaceable[$region])]);
            --$surplus[$region];
            ++$surplus[$group['region']];
            $selected[$key] = $group;
            if (--$needed === 0) break;
        }

        return array_intersect_key($groups, $selected);
    }

    public function enqueue(
        ?int $count,
        array $preview,
        int $limit,
        array $quotas = self::DEFAULT_QUOTAS,
        int $sqlMin = self::DEFAULT_SQL_MIN,
        string $seed = self::DEFAULT_SEED,
        ?\DateTimeImmutable $since = null,
        int $sqlMachine = 0,
        bool $withContact = false,
        ?string $tld = null,
    ): int {
        // Recomputing the preview takes seconds; doing it under the writer lock stalled every other writer.
        // It runs on a read snapshot, and each operator group is queued in its own short transaction.
        $current = SqliteConnection::readTransactional($this->db,
            fn (): array => $this->preview($count, $quotas, $sqlMin, $seed, $since, $sqlMachine, $withContact, $tld));
        if ($preview !== $current) throw new \DomainException('pilot_changed');
        if (!$preview['groups']) return 0;
        $budget = $this->budgets->create($limit);
        $queued = [];
        foreach ($preview['groups'] as $group) {
            $rule = ['gmail_mode'=>'batch','web_microusd'=>$preview['web'],'hunter_credits'=>0,'language'=>$group['language']];
            if ($group['type'] === 'sql_machine') $rule['pilot_sql'] = true;
            $queued += $this->db->transactional(function () use ($group, $rule, $budget): array {
                $runs = [];
                foreach ($group['cases'] as $id => $basis) {
                    $finding = $this->findings->find($id);
                    $run = $this->stages->enqueue($finding, 4, $rule, $budget, $group['key']);
                    if (($run['details']['members'][$id] ?? $run['basis']) !== $basis) {
                        throw new \DomainException('pilot_changed');
                    }
                    $runs[$run['id']] = true;
                }
                return $runs;
            });
        }
        return count($queued);
    }
}
