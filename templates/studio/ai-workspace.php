<?php
$escape = static fn ($value) => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$tr = static fn (string $de, string $en) => $locale === 'de' ? $de : $en;
$title = $tr('Kontakte & Entwürfe', 'Contacts & drafts');
$filters = [
    'open' => $tr('Offen', 'Open'), 'ready' => $tr('Zur Textauswahl', 'Ready for selection'),
    'issues' => $tr('Klärungsbedarf', 'Needs attention'), 'closed' => $tr('Beendet', 'Closed'), 'all' => $tr('Alle', 'All'),
];
$roundStates = ['open'=>$filters['open'], 'accepted'=>$tr('Text angenommen','Text accepted'), 'stopped'=>$filters['closed'],
    'contact_changed'=>$t('contact_choice.round_invalidated')];
require __DIR__.'/ai-model-status.php';
$steps = [
    'ready'    => [$tr('Vorgemerkt', 'On the board'), $tr('Kontakt recherchieren', 'Find contact')],
    'research' => [$tr('Recherche', 'Research'), $tr('Recherche öffnen', 'View research')],
    'contact'  => [$tr('Meldeweg', 'Reporting channel'), $tr('Kontakt auswählen', 'Choose contact')],
    'writing'  => [$tr('Texterstellung', 'Writing'), $tr('Auftrag ansehen', 'View job')],
    'review'   => [$tr('Textprüfung', 'Draft review'), $tr('Entwurf prüfen', 'Review draft')],
    'closed'   => [$tr('Abgeschlossen', 'Completed'), $tr('Fall öffnen', 'Open case')],
];

$pageTitle = $title.' · '.\App\AppInfo::NAME;
$activeWorkspace = 'ai';
$workspaceSection = ($request ?? null)?->query->has('filter') ? 'rounds' : 'overview';
$shellClass = 'ai-shell';
ob_start();
?>
<link rel="stylesheet" href="/css/ai-settings.css?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/css/ai-settings.css'), 0, 16) ?>">
<link rel="stylesheet" href="/css/ai-workspace.css?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/css/ai-workspace.css'), 0, 16) ?>">
<link rel="stylesheet" href="/css/ai-model-routes.css?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/css/ai-model-routes.css'), 0, 16) ?>">
<?php
$pageHead = ob_get_clean();
ob_start();
?>
    <main id="main" tabindex="-1" class="ai-main"><div class="ai-content ai-workspace">
        <header class="ai-heading workspace-heading">
            <h1><?= $escape($title) ?></h1>
            <a class="ai-button ai-primary" href="/ai/contact-queue"><?= $tr('Kontaktboard öffnen', 'Open contact board') ?> <span aria-hidden="true">→</span></a>
        </header>
        <div class="workspace-columns">
            <section class="workspace-cases" aria-labelledby="workspace-cases-heading">
                <header class="workspace-panel-heading">
                    <h2 id="workspace-cases-heading"><?= $tr('Zuletzt vorgemerkte Fälle', 'Recently added cases') ?></h2>
                    <?php if ($queueCases): ?><a href="/ai/contact-queue"><?= $tr('Alle ansehen', 'View all') ?> <span aria-hidden="true">→</span></a><?php endif; ?>
                </header>
                <?php if ($queueCases): ?>
                    <ul class="workspace-case-list">
                        <?php foreach ($queueCases as $case):
                            $phase = $case['phase'];
                            [$stage, $action] = $steps[$phase];
                            $caseUrl = '/findings/'.rawurlencode($case['finding_id']);
                            $href = match ($phase) {
                                'closed' => $caseUrl,
                                'writing', 'review' => $case['draft_href'] ?: $caseUrl.'/prepare-email',
                                default => $caseUrl.'/contact-research',
                            };
                            if ($phase === 'contact' && $case['channel']) $action = $tr('Entwurf vorbereiten','Prepare draft');
                            ?>
                            <li><a href="<?= $escape($href) ?>">
                                <span class="workspace-case-name"><small data-phase="<?= $escape($phase) ?>"><?= $escape($stage) ?></small>
                                    <strong><?= $escape($case['hostname']) ?></strong></span>
                                <span class="workspace-case-action"><?= $escape($action) ?> <span aria-hidden="true">→</span></span>
                            </a></li>
                        <?php endforeach; ?>
                    </ul>
                <?php else: ?>
                    <div class="workspace-empty">
                        <strong><?= $boardAvailable ? $tr('Dein Kontaktboard ist leer.', 'Your contact board is empty.') : $tr('Kontaktboard noch nicht verfügbar.', 'Contact board unavailable.') ?></strong>
                        <p><?= $boardAvailable
                            ? $tr('Merke einen bestätigten Fall im Review oder im Bestand für die Kontaktrecherche vor.', 'Add a confirmed case from review or inventory to start researching its reporting contact.')
                            : $tr('Der Kontaktbereich benötigt die lokalen Datenbankmigrationen.', 'The contact board requires the local database migrations.') ?></p>
                        <?php if ($boardAvailable): ?><a href="/findings"><?= $tr('Fall auswählen', 'Choose a case') ?> →</a><?php endif; ?>
                    </div>
                <?php endif; ?>
            </section>
            <aside class="workspace-tools" aria-labelledby="workspace-tools-heading">
                <header class="workspace-panel-heading"><h2 id="workspace-tools-heading"><?= $tr('Rollen & Quellen', 'Roles & sources') ?></h2></header>
                <dl class="workspace-role-list">
                    <?php foreach ($matrix as $id => $row): ?>
                        <div data-ai-role="<?= $id ?>">
                            <dt><a href="/ai/models#role-<?= $id ?>"><?= $escape($t($row['label'])) ?></a></dt>
                            <dd>
                                <?php if ($row['model']): ?>
                                    <code><?= $escape($row['model']['model']) ?></code>
                                    <?php if (isset($row['model']['sources'])): ?>
                                        <small><?= $escape(implode(' · ', array_map($t, array_keys(array_filter($row['model']['sources']))))) ?></small>
                                    <?php endif; ?>
                                <?php endif; ?>
                                <?php $renderRouteStatus($row); ?>
                            </dd>
                        </div>
                    <?php endforeach; ?>
                </dl>
                <a class="workspace-profile-link" href="/ai/models"><?= $escape($t('Modelle & Routen')) ?> <span aria-hidden="true">→</span></a>
                <a class="workspace-profile-link" href="/settings/ai"><?= $tr('Meine Schreibprofile', 'My writing profiles') ?> <span aria-hidden="true">→</span></a>
            </aside>
        </div>
        <section class="ai-card" aria-labelledby="ai-rounds-heading">
            <div class="ai-editor-heading">
                <h2 id="ai-rounds-heading"><?= $tr('Berichtsrunden', 'Report rounds') ?></h2>
                <a class="ai-button" href="/findings"><?= $tr('Fall im Bestand wählen', 'Choose a case from inventory') ?></a>
            </div>
            <?php if (!$available): ?>
                <p class="ai-notice"><?= $tr('Berichtsrunden benötigen die lokale Datenbankmigration Version20261124040000.',
                    'Report rounds require local migration Version20261124040000.') ?></p>
            <?php else: ?>
                <nav class="ai-view-filters" aria-label="<?= $tr('Runden filtern','Filter rounds') ?>">
                    <?php foreach ($filters as $key=>$label): ?>
                        <a href="/ai?filter=<?= $key ?>#ai-rounds-heading"<?= $filter === $key ? ' aria-current="page"' : '' ?>><?= $escape($label) ?></a>
                    <?php endforeach; ?>
                </nav>
                <?php if (!$view['rows']): ?>
                    <p class="ai-notice"><?= $filter === 'open' && $page === 1
                        ? $tr('Keine offene Runde. Wähle einen Fall und öffne dort „KI-Berichtsrunden“.','No open rounds. Choose a case and open its AI report rounds.')
                        : $tr('Keine Runden in dieser Ansicht.','No rounds in this view.') ?></p>
                <?php else: ?>
                    <ul class="ai-round-list">
                        <?php foreach ($view['rows'] as $row):
                            $stateLabel = match (true) {
                                $row['state'] !== 'open' => $roundStates[$row['state']] ?? $row['state'],
                                !$row['fresh'] => $tr('Grundlage prüfen','Review basis'),
                                (bool)$row['running'] => $tr('In Bearbeitung','Processing'),
                                (bool)$row['queued'] => $tr('In der Warteschlange','In queue'),
                                (bool)$row['issues'] => $filters['issues'],
                                (bool)$row['drafts'] => $filters['ready'],
                                default => $filters['open'],
                            };
                            ?>
                            <li><a href="<?= $escape('/findings/'.$row['finding_id'].'/report-rounds?round='.$row['id']) ?>">
                                <span class="ai-round-name"><strong><?= $escape($row['hostname']) ?></strong>
                                    <small><?= $escape($formatDate((int)$row['created_at'])) ?></small></span>
                                <span class="ai-round-state"><?= $escape($stateLabel) ?>
                                    <?php if ($row['state'] !== 'open' && !$row['fresh']): ?><small><?= $tr('Grundlage veraltet','Stale basis') ?></small><?php endif; ?></span>
                                <span class="ai-round-counts">
                                    <?php if ($row['drafts']): ?><span><?= $escape($row['drafts']) ?> <?= $tr('Texte','drafts') ?></span><?php endif; ?>
                                    <?php if ($row['queued']): ?><span><?= $escape($row['queued']) ?> <?= $tr('wartend','queued') ?></span><?php endif; ?>
                                    <?php if ($row['running']): ?><span><?= $escape($row['running']) ?> <?= $tr('laufend','running') ?></span><?php endif; ?>
                                    <?php if ($row['issues']): ?><span><?= $escape($row['issues']) ?> <?= $tr('zu prüfen','to check') ?></span><?php endif; ?>
                                </span>
                            </a></li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
                <?php if ($page > 1 || $view['next']): ?>
                    <nav class="ai-actions" aria-label="<?= $tr('Weitere Runden','More rounds') ?>">
                        <?php if ($page > 1): ?><a href="?filter=<?= $escape($filter) ?>&amp;page=<?= $page-1 ?>">← <?= $tr('Zurück','Previous') ?></a><?php endif; ?>
                        <?php if ($view['next']): ?><a href="?filter=<?= $escape($filter) ?>&amp;page=<?= $page+1 ?>"><?= $tr('Weiter','Next') ?> →</a><?php endif; ?>
                    </nav>
                <?php endif; ?>
            <?php endif; ?>
        </section>
    </div></main>
<?php
$pageContent = ob_get_clean();
require __DIR__.'/layout.php';
