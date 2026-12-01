<?php
$pageTitle = $t('Wiedervorlagen').' · '.\App\AppInfo::NAME;
$activeWorkspace = 'ai';
$workspaceSection = 'gmail-follow-up';
$shellClass = 'ai-shell';
$inGmailQueue = true;
ob_start();
?>
<link rel="stylesheet" href="/css/ai-settings.css?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/css/ai-settings.css'), 0, 16) ?>">
<link rel="stylesheet" href="/css/studio-follow-up.css?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/css/studio-follow-up.css'), 0, 16) ?>">
<script defer src="/js/gmail-follow-up.js?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/js/gmail-follow-up.js'), 0, 16) ?>"></script>
<?php
$pageHead = ob_get_clean();
ob_start();
?>
<main id="main" tabindex="-1" class="ai-main"><div class="ai-content ai-workspace">
  <header class="lbb-pagehead">
    <h1><?= $escape($t('Wiedervorlagen')) ?></h1>
    <a class="lbb-btn lbb-btn--ghost" href="/inbox"><?= $escape($t('inbox.view_all')) ?></a>
  </header>
  <?php foreach (['deleted' => 'Gelöschte Entwürfe', 'sent' => 'Fällige Meldungen ohne Antwort'] as $status => $label): ?>
    <section class="ai-card gmail-follow-up-card" aria-labelledby="gmail-queue-<?= $escape($status) ?>">
      <h2 id="gmail-queue-<?= $escape($status) ?>"><?= $escape($t($label)) ?></h2>
      <?php $entries = array_filter($queue['rows'], static fn (array $row): bool => $row['status'] === $status); ?>
      <?php if (!$entries): ?><p><?= $escape($t('Keine Einträge auf dieser Seite.')) ?></p><?php endif; ?>
      <?php foreach ($entries as $entry): ?>
        <details class="gmail-follow-up-item"<?= $gmailFormError !== null && $entry['attempt_id'] === $request->attributes->get('attempt') ? ' open' : '' ?>>
          <summary><?= $escape($entry['hostname']) ?> · <?= $escape($t('Fällig am {date}', ['date' => $formatTime(new \DateTimeImmutable('@'.$entry['due_at']))])) ?></summary>
          <p><a href="/findings/<?= $escape($entry['finding_id']) ?>?tab=disclosure#gmail-tracking"><?= $escape($t('Meldung öffnen')) ?></a></p>
          <?php require __DIR__.'/gmail-follow-up-form.php'; ?>
        </details>
      <?php endforeach; ?>
    </section>
  <?php endforeach; ?>
  <?php if ($page > 1 || $queue['next']): ?>
    <nav aria-label="<?= $escape($t('Wiedervorlagen')) ?>" class="lbb-pagehead-actions">
      <?php if ($page > 1): ?><a class="lbb-btn" rel="prev" href="/ai/gmail-follow-up?page=<?= $page - 1 ?>"><?= $escape($t('Vorherige Seite')) ?></a><?php endif; ?>
      <?php if ($queue['next']): ?><a class="lbb-btn" rel="next" href="/ai/gmail-follow-up?page=<?= $page + 1 ?>"><?= $escape($t('Nächste Seite')) ?></a><?php endif; ?>
    </nav>
  <?php endif; ?>
</div></main>
<?php
$pageContent = ob_get_clean();
require __DIR__.'/layout.php';
