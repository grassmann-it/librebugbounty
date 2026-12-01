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

$workspaceSection ??= match ($workspace) {
    'intake' => 'intake',
    'review' => 'review',
    'inbox' => 'inbox',
    'finding', 'inventory' => $workbasket ? 'workbasket' : 'inventory',
    'export' => 'inventory',
    'status' => 'system',
    'errors' => 'errors',
    'statistics' => 'statistics',
    default => '',
};
$workspaceGroup = match ($workspace) {
    'intake' => 'intake',
    'review' => 'review',
    'inbox' => 'inbox',
    'inventory', 'finding', 'export' => 'cases',
    'ai' => match ($workspaceSection) {
        'workflow', 'contacts', 'rounds' => 'report',
        'gmail-follow-up' => 'drafts',
        default => 'ai',
    },
    'statistics' => 'statistics',
    'status', 'errors' => 'services',
    default => '',
};

$workspaceGroups = [
    'intake' => ['/#studio-url', $t('nav.intake'), 'plus', 'nav.intake'],
    'review' => [$reviewPath, $t('Prüfen'), 'check-circle', 'nav.review'],
    'inbox' => [\App\Service\WorkInbox::PATH, $t('inbox.title'), 'inbox'],
    'cases' => [$workbasket ? '/findings' : $inventoryPath, $t('Fälle'), 'review', 'nav.inventory'],
    'report' => [\App\Service\DisclosureStageOverview::PATH, $t('Melden'), 'send', 'nav.ai'],
    'ai' => ['/ai/models', $t('KI'), 'settings'],
    'drafts' => ['/ai/gmail-follow-up', $t('Entwürfe'), 'mail'],
    'statistics' => ['/statistics', $t('Statistik'), 'activity', 'nav.statistics'],
    'export' => [$exportPath, $t('Export'), 'download', 'nav.export'],
];
$workspaceUtilityGroups = [
    'services' => ['/status', $t('Dienste')],
];
$workspaceTabsByGroup = [
    'intake' => [
        'intake' => ['/', $t('URLs erfassen')],
        'help' => ['/intake/help', $t('Hilfe zur Erfassung')],
    ],
    'inbox' => [
        'inbox' => [\App\Service\WorkInbox::PATH, $t('Alle')],
        'workbasket' => ['/findings?view=workbasket', $t('Arbeitskorb')],
        'gmail-follow-up' => ['/ai/gmail-follow-up', $t('Wiedervorlagen')],
    ],
    'cases' => [
        'inventory' => [$workbasket ? '/findings' : $inventoryPath, $t('Bestand'), $workbasket ? null : 'nav.inventory'],
        'workbasket' => [$workbasket ? $inventoryPath : '/findings?view=workbasket', $t('Arbeitskorb'), $workbasket ? 'nav.inventory' : null],
    ],
    'report' => [
        'workflow' => [\App\Service\DisclosureStageOverview::PATH, $t('workflow.board')],
        'contacts' => ['/ai/contact-queue', $t('Kontaktboard')],
        'rounds' => ['/ai?filter=open#ai-rounds-heading', $t('Berichtsrunden')],
    ],
    'ai' => [
        'models' => ['/ai/models', $t('Modelle & Routen')],
        'costs' => [\App\Service\WorkflowCosts::PATH, $t('costs.title')],
        'workflow-rules' => ['/settings/ai/workflow-rules', $t('Ablaufregeln')],
        'usage' => ['/ai/usage', $t('Nutzung & Abos')],
        'profiles' => ['/settings/ai', $t('Schreibprofile')],
        'overview' => ['/ai', $t('KI & E-Mail')],
        'workflow' => [\App\Service\DisclosureStageOverview::PATH, $t('Workflow ansehen')],
    ],
    'drafts' => [
        'gmail-follow-up' => ['/ai/gmail-follow-up', $t('Wiedervorlagen')],
    ],
    'services' => [
        'system' => ['/status', $t('Systemstatus')],
        'errors' => ['/errors', $t('Fehler')],
    ],
];
$workspaceTabs = $workspaceTabsByGroup[$workspaceGroup] ?? [];
$workspaceLabel = $workspaceGroups[$workspaceGroup][1] ?? $workspaceUtilityGroups[$workspaceGroup][1] ?? '';
$bindings = ($request ?? null)?->attributes->get('studio_shortcuts', \App\Service\ShortcutSettings::DEFAULTS)
    ?? \App\Service\ShortcutSettings::DEFAULTS;
$navigationShortcut = static function (string $action, string $label) use ($bindings, $t, $escape): string {
    $binding = $bindings[$action] ?? '';
    return ' data-shortcut-action="'.$escape($action).'" data-shortcut-tooltip="'.$escape($label).'"'
        .' title="'.$escape($label.($binding === '' ? '' : ' · '.str_replace('Ctrl+', $t('Strg').'+', $binding))).'"'
        .($binding === '' ? '' : ' aria-keyshortcuts="'.$escape(str_replace('Ctrl+', 'Control+', $binding)).'"');
};
