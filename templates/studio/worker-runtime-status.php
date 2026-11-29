<span class="studio-health-worker-seen"><?= $escape($worker['startedAt'] === null ? $t('Startzeit unbekannt')
    : $t($worker['state'] === 'ok' ? 'Läuft seit {date}' : 'Zuletzt gestartet: {date}', ['date' => $formatTime($worker['startedAt'], true)])) ?></span>
<span class="studio-health-worker-seen" data-worker-code-state="<?= $escape($worker['codeState']) ?>"><?= $escape($t([
    'current' => 'Code-Stand aktuell', 'outdated' => 'Code-Stand veraltet', 'unknown' => 'Code-Stand unbekannt',
][$worker['codeState']])) ?></span>
