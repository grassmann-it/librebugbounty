<?php
$pageUrl = static fn (int $number, ?string $filter = null): string => '/settings/cribrum/rule-review?'.http_build_query(['status' => $filter ?? $status, 'page' => $number]);

$pageTitle = $t('Regelprüfliste').' · '.\App\AppInfo::NAME;
$activeWorkspace = 'settings';
$shellClass = 'rule-review-shell';
$bodyAttributes = ['data-rule-review' => true];
ob_start();
?>
<link rel="stylesheet" href="/css/studio-rule-review.css?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/css/studio-rule-review.css'), 0, 16) ?>">
<?php
$pageHead = ob_get_clean();
ob_start();
?>
    <main id="main" tabindex="-1" class="rule-review-main">
      <header class="rule-review-heading">
        <div><p class="studio-eyebrow">Cribrum</p><h1><?= $escape($t('Regelprüfliste')) ?></h1></div>
        <a href="/review"><?= $escape($t('Zurück zum Review')) ?> →</a>
      </header>
      <p class="rule-review-intro"><?= $escape($t('Hier stehen abgewählte Vorschläge und Hinweise auf übersehene SQL-Fehler. Öffne den gespeicherten Beleg, um die Einordnung zu prüfen.')) ?></p>
      <p class="rule-review-intro"><?= $escape($t('Der Regelhinweis ist noch ungeprüft. Regeln bleiben aktiv; eine erledigte Prüfung ändert weder Regeln noch Fallbewertungen.')) ?></p>
      <?php if ($error !== null): ?><p role="alert" class="rule-review-error"><?= $escape($error) ?></p><?php endif; ?>
      <?php
      // A failed submission always hands the typed note back. When its hint is no
      // longer an open row (resolved in another tab), show it on its own so it survives.
      $draftInRow = $draft !== null && $status === 'pending' && in_array($draft['id'], array_column($result['rows'] ?? [], 'id'), true);
      if ($error !== null && $draft !== null && $draft['note'] !== '' && !$draftInRow): ?>
      <div class="rule-review-draft" data-rule-review-draft="<?= $escape($draft['id']) ?>">
        <label for="rule-note-draft"><?= $escape($t('Nicht gespeicherte Prüfnotiz')) ?></label>
        <p class="rule-review-intro"><?= $escape($t('Deine Prüfnotiz wurde nicht gespeichert. Kopiere sie, bevor du die Seite neu lädst.')) ?></p>
        <textarea id="rule-note-draft" rows="3" readonly autofocus><?= $escape($draft['note']) ?></textarea>
      </div>
      <?php endif; ?>
      <?php if ($resolved && $error === null): ?><p role="status" class="lbb-note rule-review-notice"><?= $escape($t('Regelhinweis als geprüft gespeichert.')) ?></p><?php endif; ?>
      <?php if (!$available): ?><p role="alert"><?= $escape($t('Die Regelprüfliste benötigt das aktuelle Datenbankschema. Bitte das lokale Upgrade abschließen.')) ?></p><?php else: ?>
      <nav class="rule-review-tabs" aria-label="<?= $escape($t('Prüfstatus')) ?>">
        <?php foreach (['pending' => 'Zur Prüfung', 'reviewed' => 'Geprüft'] as $value => $label): ?>
        <a href="<?= $escape($pageUrl(1, $value)) ?>"<?= $status === $value ? ' aria-current="page"' : '' ?>><?= $escape($t($label)) ?></a>
        <?php endforeach; ?>
      </nav>
      <p class="rule-review-count"><?= $escape($t('{count} Regelhinweise', ['count' => $result['total']])) ?></p>
      <?php if ($result['rows'] === []): ?><p class="rule-review-empty"><?= $escape($t('Keine Regelhinweise in dieser Auswahl.')) ?></p><?php endif; ?>
      <div class="rule-review-list" id="rule-review-list">
      <?php foreach ($result['rows'] as $row):
        $casePath = '/findings/'.rawurlencode($row['finding_id']).'?'.http_build_query(['return_to' => $pageUrl($page)]);
        $claimCode = preg_replace('/^(?:claim|component|observation):/', '', $row['claim']);
        $missedSql = $row['rule_id'] === \App\Service\CribrumReviewSelectionService::MISSED_SQL_RULE;
        $claimLabel = $missedSql ? $t('SQL-Injection-Verdacht') : \App\Value\CribrumBadgeCatalog::entry($claimCode, $locale)['label'];
        $ruleTitle = $missedSql ? $t('SQL-Fehler möglicherweise übersehen') : ($row['rule_id'] ?: $t('Regelzuordnung offen'));
        $evidencePath = $missedSql ? '/findings/'.rawurlencode($row['finding_id']).'/diagnostics?observation='.rawurlencode($row['observation_id']) : $casePath;
      ?>
        <article class="rule-review-card" data-rule-review-id="<?= $escape($row['id']) ?>">
          <header><div><span class="rule-review-claim"><?= $escape($claimLabel) ?></span><h2><?= $escape($ruleTitle) ?></h2></div><span class="rule-review-status"><?= $escape($t($status === 'pending' ? 'Ungeprüfter Hinweis' : 'Geprüft')) ?></span></header>
          <a class="rule-review-case" href="<?= $escape($casePath) ?>"><?= $escape($row['poc_url'] ?: $row['url']) ?></a>
          <dl>
            <div><dt><?= $escape($t('Klassifikator')) ?></dt><dd><?= $escape($row['classifier_version']) ?></dd></div>
            <div><dt><?= $escape($t('Regelpaket')) ?></dt><dd><?= $escape($row['pack_version']) ?></dd></div>
            <div><dt><?= $escape($t('Beobachtung')) ?></dt><dd><?= $escape($row['observation_id']) ?></dd></div>
            <div><dt><?= $escape($t('Vorgemerkt')) ?></dt><dd><?= $escape($row['created_at']) ?></dd></div>
          </dl>
          <a class="rule-review-evidence" href="<?= $escape($evidencePath) ?>"><?= $escape($missedSql ? $t('Gespeicherte Beobachtung öffnen') : $t('Fall und gespeicherte Belege öffnen')) ?> →</a>
          <?php if ($status === 'pending'): ?>
          <form method="post" action="/settings/cribrum/rule-review/<?= $escape($row['id']) ?>">
            <input type="hidden" name="_token" value="<?= $escape($ruleToken($row['id'])) ?>">
            <input type="hidden" name="revision" value="<?= $escape($row['revision']) ?>">
            <input type="hidden" name="page" value="<?= (int) $page ?>">
            <label for="rule-note-<?= $escape($row['id']) ?>"><?= $escape($t('Prüfnotiz (optional)')) ?></label>
            <?php $draftNote = ($draft['id'] ?? null) === $row['id'] ? $draft['note'] : ''; ?>
            <textarea id="rule-note-<?= $escape($row['id']) ?>" name="note" rows="2" maxlength="2000"<?= $draftNote !== '' ? ' autofocus' : '' ?>><?= $escape($draftNote) ?></textarea>
            <button type="submit"><?= $escape($t('Prüfung als erledigt markieren')) ?></button>
          </form>
          <?php elseif (is_string($row['note'] ?? null) && $row['note'] !== ''): ?><p class="rule-review-note"><?= nl2br($escape($row['note'])) ?></p><?php endif; ?>
        </article>
      <?php endforeach; ?>
      </div>
      <nav class="rule-review-pagination" aria-label="<?= $escape($t('Seitennavigation')) ?>">
        <?php if ($page > 1): ?><a href="<?= $escape($pageUrl($page - 1)) ?>">← <?= $escape($t('Zurück')) ?></a><?php endif; ?>
        <span><?= $escape($t('Seite {page}', ['page' => $page])) ?></span>
        <?php if ($page * 25 < $result['total']): ?><a href="<?= $escape($pageUrl($page + 1)) ?>"><?= $escape($t('Weiter')) ?> →</a><?php endif; ?>
      </nav>
      <?php endif; ?>
    </main>
<?php
$pageContent = ob_get_clean();
require __DIR__.'/layout.php';
