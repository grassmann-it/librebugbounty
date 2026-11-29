<?php

declare(strict_types=1);

namespace App\Service;

use App\Doctrine\SqliteConnection;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

final class WorkInbox
{
    public const PATH = '/inbox';
    public const GROUPS = ['overdue', 'today', 'upcoming', 'undated'];
    public const SOURCES = ['workbasket'];

    private const PAGE_SIZE = 50;

    public function __construct(private readonly Connection $db) {}

    /** @return array{group: string, source: string, page: int} */
    public static function filters(array $query): array
    {
        return [
            'group' => in_array($query['group'] ?? null, self::GROUPS, true) ? $query['group'] : '',
            'source' => in_array($query['source'] ?? null, self::SOURCES, true) ? $query['source'] : '',
            'page' => is_scalar($query['page'] ?? null) ? max(1, (int) $query['page']) : 1,
        ];
    }

    public static function url(string $group = '', string $source = '', int $page = 1): string
    {
        $query = array_filter(['group' => $group, 'source' => $source, 'page' => $page > 1 ? $page : null]);
        return self::PATH.($query === [] ? '' : '?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986));
    }

    public function page(string $group, string $source, int $page, ?int $now = null): array
    {
        return SqliteConnection::readTransactional($this->db, fn (): array => $this->readPage($group, $source, $page, $now));
    }

    private function readPage(string $group, string $source, int $page, ?int $now): array
    {
        $zone = new \DateTimeZone('Europe/Berlin');
        $today = $now === null ? DisclosureRecordService::today()
            : (new \DateTimeImmutable('@'.$now))->setTimezone($zone)->format('Y-m-d');

        $queries = $parameters = $types = [];
        if (($source === '' || $source === 'workbasket') && DisclosureRecordService::available($this->db)) {
            $queries[] = <<<'SQL'
                SELECT 'workbasket' AS source, r.finding_id, r.finding_id AS item_id,
                       d.hostname, f.title, NULLIF(r.due_on, '') AS due_on, NULL AS due_at,
                       r.next_step, NULL AS status, CAST(strftime('%s', r.due_on) AS INTEGER) AS due_order,
                       CASE WHEN NULLIF(r.due_on, '') IS NULL THEN 3
                            WHEN r.due_on < :today THEN 0 WHEN r.due_on = :today THEN 1 ELSE 2 END AS urgency
                FROM disclosure_reminder r JOIN finding f ON f.id=r.finding_id JOIN domain d ON d.id=f.domain_id
                WHERE r.completed_at IS NULL
                SQL;
            $parameters['today'] = $today;
        }
        $counts = array_fill_keys(self::GROUPS, 0);
        $rows = [];
        if ($queries === []) {
            return ['counts' => $counts, 'rows' => $rows, 'page' => 1, 'pages' => 1];
        }

        $inbox = 'WITH inbox AS ('.implode(' UNION ALL ', $queries).') ';
        foreach ($this->db->fetchAllKeyValue($inbox.'SELECT urgency, COUNT(*) FROM inbox GROUP BY urgency', $parameters, $types) as $index => $count) {
            $counts[self::GROUPS[$index]] = (int) $count;
        }
        $total = $group === '' ? array_sum($counts) : $counts[$group];
        $pages = max(1, (int) ceil($total / self::PAGE_SIZE));
        $page = min(max(1, $page), $pages);
        if ($total > 0) {
            $where = '';
            if ($group !== '') {
                $where = 'WHERE urgency = :urgency ';
                $parameters['urgency'] = array_search($group, self::GROUPS, true);
                $types['urgency'] = ParameterType::INTEGER;
            }
            $parameters['offset'] = ($page - 1) * self::PAGE_SIZE;
            $types['offset'] = ParameterType::INTEGER;
            $entries = $this->db->fetchAllAssociative($inbox.'SELECT * FROM inbox '.$where
                .'ORDER BY urgency, due_order, source, item_id LIMIT '.self::PAGE_SIZE.' OFFSET :offset', $parameters, $types);
            foreach ($entries as $entry) {
                $rows[self::GROUPS[$entry['urgency']]][] = $entry;
            }
        }
        return ['counts' => $counts, 'rows' => $rows, 'page' => $page, 'pages' => $pages];
    }

    public static function detailUrl(string $findingId, string $source, string $returnPath): string
    {
        return '/findings/'.rawurlencode($findingId).'?'.http_build_query(
            ['tab' => 'disclosure', 'return_to' => $returnPath], '', '&', PHP_QUERY_RFC3986,
        ).match ($source) {
            'workbasket' => '#wiedervorlage',
        };
    }
}
