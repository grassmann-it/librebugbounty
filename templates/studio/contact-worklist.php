<?php

$pageTitle = $tr('Kontakt-Warteschlange', 'Contact queue').' · '.\App\AppInfo::NAME;
$activeWorkspace = 'ai';
$workspaceSection = 'contacts';
$shellClass = 'ai-shell';
ob_start();
?>
<link rel="stylesheet" href="/css/ai-settings.css?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/css/ai-settings.css'), 0, 16) ?>">
    <?php if ($showBoard ?? false): ?>
        <link rel="stylesheet" href="/css/contact-board.css?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/css/contact-board.css'),0,16) ?>">
        <script defer src="/js/contact-board.js?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/js/contact-board.js'),0,16) ?>"></script>
    <?php endif; ?>
    <script defer src="/js/contact-worklist.js?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/js/contact-worklist.js'), 0, 16) ?>"></script>
    <?php if ($stageToken !== null): $i18nJson = $i18n->browserCatalogJson(); ?>
        <script defer src="/js/i18n.js?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/js/i18n.js'), 0, 16) ?>"></script>
        <script defer src="/js/disclosure-stages.js?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/js/disclosure-stages.js'), 0, 16) ?>"></script>
    <?php endif; ?>
<link rel="stylesheet" href="/css/round-writing-style.css?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/css/round-writing-style.css'), 0, 16) ?>">
<?php
$pageHead = ob_get_clean();
ob_start();
?>
<main id="main" tabindex="-1" class="ai-main"><div class="ai-content ai-workspace">
    <header class="ai-heading"><h1><?= $tr('Kontakt-Warteschlange', 'Contact queue') ?></h1>
        <a class="ai-button" href="/findings"><?= $tr('Fall im Bestand öffnen','Open inventory') ?></a></header>
    <?php if ($error): ?><p class="ai-notice" data-tone="error" role="alert"><?= $escape($error) ?></p><?php endif; ?>
    <?php if ($billingError): ?><div class="ai-notice" data-tone="error" role="alert"><?php $billingIssues = [$billingError]; require __DIR__.'/report-billing-issues.php'; ?></div><?php endif; ?>
    <?php if (!empty($batchResults)): ?>
        <section class="ai-notice" aria-label="<?= $tr('Stapelergebnis','Batch result') ?>">
            <strong><?= $tr('Stapel verarbeitet','Batch processed') ?> · <?= count(array_filter($batchResults,static fn($r)=>$r['ok'])) ?>/<?= count($batchResults) ?> <?= $tr('übernommen','processed') ?></strong>
            <ul><?php foreach ($batchResults as $key=>$result): ?><li>
                <a href="<?= $escape('/findings/'.rawurlencode($key).($result['round'] ? '/report-rounds?round='.rawurlencode($result['round']) : '#kontakte')) ?>"><?= $escape($result['hostname'] ?: substr($key,0,8)) ?></a>
                <?php if (isset($result['billingIssue'])): $billingIssues = [$result['billingIssue']]; require __DIR__.'/report-billing-issues.php'; ?>
                <?php else: ?> · <?= $escape($t($result['message'], isset($result['retryAt']) ? ['time' => $i18n->formatDateTime(new \DateTimeImmutable($result['retryAt']), true)] : [])) ?><?php endif; ?>
            </li><?php endforeach; ?></ul>
        </section>
    <?php endif; ?>
    <?php if ($stageToken !== null): require __DIR__.'/contact-stage-actions.php'; endif; ?>
    <?php if ($available): ?>
        <?php $defaultWriter = $writers['defaultProfile'];
            $writerStatus = match ($defaultWriter['status'] ?? null) {
                'ready' => $defaultWriter['live'] ? '' : $tr('Lokaler Testlauf','Local simulation'),
                'missing_price' => $t('Tarif fehlt'),
                'over_budget' => $t('Budget zu niedrig'),
                'disabled' => $tr('Verbindung inaktiv','Connection inactive'),
                default => '',
            }; ?>
        <div class="contact-default-writer">
            <span><strong><?= $tr('Standard-Writer','Default writer') ?></strong>
                <?= $defaultWriter ? $escape($defaultWriter['label'].($writerStatus === '' ? '' : ' · '.$writerStatus)) : $tr('Kein einsatzbereites Modell gewählt','No ready model selected') ?></span>
            <?php $defaultBillingIssue = $writers['billingIssues']['writer'][$defaultWriter['id'] ?? ''] ?? null; ?>
            <?php if ($defaultBillingIssue): ?>
                <a class="ai-text-link" href="<?= $escape($defaultBillingIssue['url']) ?>"><?= $escape($t($defaultBillingIssue['action'])) ?> →</a>
            <?php else: ?>
                <a class="ai-text-link" href="/ai/models#role-writer"><?= $tr('Writer-Modelle auswählen','Choose writer models') ?> →</a>
            <?php endif; ?>
        </div>
        <details class="ai-card contact-add-panel"<?= empty($view['rows']) ? ' open' : '' ?>><summary><?= $tr('Fall per ID hinzufügen','Add a case by ID') ?></summary>
        <form class="contact-work-add" method="post" action="/ai/contact-queue">
            <input type="hidden" name="_token" value="<?= $escape($token) ?>">
            <label for="contact-finding"><?= $tr('Fall-ID', 'Case ID') ?></label>
            <div><input id="contact-finding" name="finding" required maxlength="36" autocomplete="off" spellcheck="false">
            <button type="submit" class="ai-button ai-primary" name="action" value="add_research"><?= $tr('Kontaktrecherche starten','Start contact research') ?></button>
            <button type="submit" class="ai-button" name="action" value="add"><?= $tr('Nur vormerken','Add to list only') ?></button></div>
            <p class="ai-hint"><?= $tr('Der Worker liest die security.txt der Falldomain. Gefundene Meldewege erscheinen direkt in dieser Liste.', 'The worker reads the case domain’s security.txt. Its published contacts appear here.') ?></p>
        </form></details>
    <?php endif; ?>
    <nav class="contact-view-tabs" aria-label="<?= $tr('Darstellung','Display') ?>">
        <a href="/ai/contact-queue?page=<?= $page ?>" <?= ($showBoard ?? false) ? 'aria-current="page"' : '' ?>><?= $tr('Phasenboard','Workflow board') ?></a>
        <a href="/ai/contact-queue?view=list&amp;page=<?= $page ?>" <?= empty($showBoard) ? 'aria-current="page"' : '' ?>><?= $tr('Falldetails','Case details') ?></a>
    </nav>
    <?php if ($showBoard ?? false): ?>
        <div data-board-panel data-refresh-url="/ai/contact-queue?view=board-items&amp;page=<?= $page ?>">
            <?php require __DIR__.'/contact-board.php'; require __DIR__.'/contact-worker-activity.php'; ?>
        </div>
    <?php else: ?>
    <section class="ai-card" aria-label="<?= $tr('Vorgemerkte Fälle','Queued cases') ?>">
        <div class="ai-editor-heading"><h2><?= $tr('Vorgemerkte Fälle','Queued cases') ?></h2>
            <a class="ai-text-link" href="/ai/contact-queue?view=list&amp;page=<?= $page ?>"><?= $tr('Aktualisieren','Refresh') ?></a></div>
        <div data-contact-work-items data-refresh-url="/ai/contact-queue?view=items&amp;page=<?= $page ?>">
            <?php require __DIR__.'/contact-work-items.php'; ?>
        </div>
    </section>
    <?php endif; ?>
</div></main>
<?php
$pageContent = ob_get_clean();
require __DIR__.'/layout.php';
