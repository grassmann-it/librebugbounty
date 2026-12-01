<?php

namespace App\Service;

use Symfony\Component\Uid\Uuid;

/** Internal list context shared by detail pages and their native forms. */
final class FindingNavigation
{
    public const CASE_TABS = [
        'overview' => 'Übersicht',
        'evidence' => 'Beleg',
        'review' => 'Prüfung',
        'analysis' => 'Analyse',
        'contacts' => 'Kontakte',
        'disclosure' => 'Meldung',
        'technical' => 'Technik',
    ];

    public function __construct(private readonly FindingListService $list, private readonly FindingProblemService $problems)
    {
    }

    public function listReturnPath(mixed $value): ?string
    {
        if (!is_string($value) || preg_match('/[\x00-\x20\x7f\\\\]/', $value)) {
            return null;
        }
        $parts = parse_url($value);
        if ($parts === false || !in_array($parts['path'] ?? null, ['/findings', '/review', '/errors', WorkInbox::PATH], true)
            || array_intersect(['scheme', 'host', 'port', 'user', 'pass', 'fragment'], array_keys($parts)) !== []
        ) {
            return null;
        }
        parse_str($parts['query'] ?? '', $query);
        if ($parts['path'] === WorkInbox::PATH) {
            return WorkInbox::url(...WorkInbox::filters($query));
        }
        if ($parts['path'] === '/errors') {
            try {
                $filter = $this->problems->parse($query);
            } catch (\InvalidArgumentException) {
                return null;
            }
            return '/errors'.($query === [] ? '' : '?'.http_build_query($filter, '', '&', PHP_QUERY_RFC3986));
        }
        if ($parts['path'] === '/review') {
            return $this->reviewReturnPath($query);
        }
        try {
            [$filter, $page, $pageSize] = $this->list->parse($query);
        } catch (\InvalidArgumentException) {
            return null;
        }
        $normalized = $this->list->filterQuery($filter);
        if (isset($query['pageSize'])) {
            $normalized['pageSize'] = $pageSize;
        }
        if (isset($query['page'])) {
            $normalized['page'] = (string) $page;
        }

        return '/findings'.($normalized === ['scope' => 'active'] && !isset($parts['query'])
            ? '' : '?'.http_build_query($normalized, '', '&', PHP_QUERY_RFC3986));
    }

    /** @param array<string, mixed> $query */
    private function reviewReturnPath(array $query): ?string
    {
        $kind = $query['kind'] ?? 'all';
        $images = $query['images'] ?? 'ready';
        $after = $query['after'] ?? '';
        $evidence = $query['evidence'] ?? '';
        $trail = $query['trail'] ?? '';
        $card = $query['card'] ?? '';
        try {
            $afterRank = ReviewQueueService::parseAfterRank($query['after_rank'] ?? null);
        } catch (\InvalidArgumentException) {
            return null;
        }
        if (!is_string($kind) || !in_array($kind, ['all', 'changed', 'inconclusive', 'error', 'unchecked'], true)
            || !is_string($images) || !in_array($images, ['ready', 'all', 'missing'], true)
            || !is_string($after) || ($after !== '' && !Uuid::isValid($after))
            || ($afterRank !== null && $after === '')
            || !is_string($evidence) || ($evidence !== '' && !Uuid::isValid($evidence))
            || !is_string($trail) || ($trail !== '' && !Uuid::isValid($trail))
            || !is_string($card) || ($card !== '' && ($trail === '' || !Uuid::isValid($card)))
        ) {
            return null;
        }
        $normalized = [];
        if ($kind !== 'all') {
            $normalized['kind'] = $kind;
        }
        if ($images !== 'ready') {
            $normalized['images'] = $images;
        }
        if ($after !== '') {
            $normalized['after'] = $after;
            if ($afterRank !== null) {
                $normalized['after_rank'] = $afterRank;
            }
        }
        if ($evidence !== '') {
            $normalized['evidence'] = $evidence;
        }
        if ($trail !== '') {
            $normalized['trail'] = $trail;
        }
        if ($card !== '') {
            $normalized['card'] = $card;
        }

        return '/review'.($normalized === [] ? '' : '?'.http_build_query($normalized, '', '&', PHP_QUERY_RFC3986));
    }

    /** @param array<string, mixed> $parameters */
    public function findingReturnPath(string $id, array $parameters, mixed $tab = null): string
    {
        $path = '/findings/'.rawurlencode($id);
        $query = array_filter([
            'tab' => is_string($tab) && isset(self::CASE_TABS[$tab]) ? $tab : null,
            'return_to' => $this->listReturnPath($parameters['return_to'] ?? null),
        ]);

        return $path.($query === [] ? '' : '?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986));
    }

    public function returnPathAfterDeletion(string $deletedId, mixed $value): ?string
    {
        $returnTo = $this->listReturnPath($value);
        if ($returnTo === null) {
            return null;
        }

        $parts = parse_url($returnTo);
        if (($parts['path'] ?? null) !== '/review') {
            return $returnTo;
        }
        parse_str($parts['query'] ?? '', $query);
        if (($query['after'] ?? null) === $deletedId) {
            unset($query['after'], $query['after_rank'], $query['evidence']);
        }
        if (($query['card'] ?? null) === $deletedId) {
            unset($query['card'], $query['evidence']);
        }

        return $this->reviewReturnPath($query);
    }
}
