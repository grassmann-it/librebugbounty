<?php

$workspace = $activeWorkspace ?? '';
$reviewPath = is_string($returnPath ?? null) && preg_match('~^/review(?:\?|$)~', $returnPath)
    ? $returnPath : ($workspace === 'review' ? $view->currentPath : '/review');
$inventoryPath = is_string($returnPath ?? null) && preg_match('~^/findings(?:\?|$)~', $returnPath)
    ? $returnPath : '/findings';
parse_str(parse_url($inventoryPath, PHP_URL_QUERY) ?? '', $inventoryQuery);
$workbasket = ($inventoryQuery['view'] ?? '') === 'workbasket';
$exportPath = $workspace === 'inventory' && isset($view->filterQuery)
    ? '/export?'.http_build_query($view->filterQuery, '', '&', PHP_QUERY_RFC3986) : '/export';

$workspaceGroup = match ($workspace) {
    'intake' => 'intake',
    'review', 'inventory', 'finding', 'export' => 'review',
    'status', 'statistics', 'errors' => 'status',
    default => '',
};
$workspaceSection ??= match ($workspace) {
    'intake' => 'intake',
    'review' => 'review',
    'finding', 'inventory' => $workbasket ? 'workbasket' : 'inventory',
    'export' => 'inventory',
    'status', 'errors' => 'system',
    'statistics' => 'statistics',
    default => '',
};

$workspaceGroups = [
    'intake' => ['/', $t('Erfassen')],
    'review' => [$reviewPath, $t('Prüfen')],
    'status' => ['/status', $t('Status')],
];
$workspaceTabsByGroup = [
    'intake' => [
        'intake' => ['/', $t('Eingang')],
        'help' => ['/intake/help', $t('Hilfe zur Erfassung')],
    ],
    'review' => [
        'review' => [$reviewPath, $t('Review')],
        'inventory' => [$workbasket ? '/findings' : $inventoryPath, $t('Bestand'), $workbasket ? null : 'nav.inventory'],
        'workbasket' => [$workbasket ? $inventoryPath : '/findings?view=workbasket', $t('Arbeitskorb'), $workbasket ? 'nav.inventory' : null],
    ],
    'status' => [
        'system' => ['/status', $t('Systemstatus')],
        'statistics' => ['/statistics', $t('Statistik'), 'nav.statistics'],
    ],
];
$workspaceTabs = $workspaceTabsByGroup[$workspaceGroup] ?? [];
