<?php

use App\Service\WorkInbox;

$activeWorkspace = 'inbox';
$pageTitle = $t('inbox.title').' · '.\App\AppInfo::NAME;
$inboxIcon = require __DIR__.'/partials/icon.php';
$inboxUrl = static fn (string $group, int $page = 1): string => WorkInbox::url($group, $source, $page);
ob_start();
?>
<link rel="stylesheet" href="/css/work-inbox.css?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/css/work-inbox.css'), 0, 16) ?>">
<?php
$pageHead = ob_get_clean();
ob_start();
?>
<main id="main" tabindex="-1" class="work-inbox-main">
  <div class="work-inbox-content">
    <header class="lbb-pagehead"><h1><?= $escape($t('inbox.title')) ?></h1></header>
    <nav class="work-inbox-segments" aria-label="<?= $escape($t('inbox.urgency')) ?>">
      <?php foreach (WorkInbox::GROUPS as $key): ?>
        <a class="work-inbox-metric" href="<?= $escape($inboxUrl($key)) ?>" data-urgency="<?= $escape($key) ?>"<?= $group === $key ? ' aria-current="page"' : '' ?>>
          <span class="work-inbox-status"><?= $escape($t('inbox.'.$key)) ?></span>
          <strong data-inbox-count><?= $escape($formatNumber($view['counts'][$key])) ?></strong>
        </a>
      <?php endforeach; ?>
    </nav>
    <div class="work-inbox-controls">
      <form class="work-inbox-filter" method="get" action="<?= WorkInbox::PATH ?>">
        <?php if ($group !== ''): ?><input type="hidden" name="group" value="<?= $escape($group) ?>"><?php endif; ?>
        <label for="inbox-source"><?= $escape($t('Quelle')) ?></label>
        <select id="inbox-source" name="source">
          <option value=""><?= $escape($t('Alle')) ?></option>
          <?php foreach (WorkInbox::SOURCES as $key): ?>
            <option value="<?= $escape($key) ?>"<?= $key === $source ? ' selected' : '' ?>><?= $escape($t('inbox.'.$key)) ?></option>
          <?php endforeach; ?>
        </select>
        <button class="lbb-btn" type="submit"><?= $escape($t('Anwenden')) ?></button>
      </form>
      <?php if ($group !== ''): ?>
        <a class="lbb-btn lbb-btn--ghost" href="<?= $escape($inboxUrl('')) ?>"><?= $escape($t('inbox.all_groups')) ?></a>
      <?php endif; ?>
    </div>
    <?php if ($view['rows'] === []): ?>
      <section class="lbb-empty"><h2><?= $escape($t('inbox.empty')) ?></h2></section>
    <?php else: ?>
    <div class="work-inbox-groups">
      <div class="work-inbox-columns" aria-hidden="true">
        <?php foreach (['Quelle', 'Fall', 'Fälligkeit', 'Nächster Schritt'] as $label): ?><span><?= $escape($t($label)) ?></span><?php endforeach; ?>
      </div>
    <?php foreach ($view['rows'] as $key => $rows): ?>
      <section class="work-inbox-group" aria-labelledby="inbox-<?= $escape($key) ?>">
        <h2 id="inbox-<?= $escape($key) ?>" class="work-inbox-status" data-urgency="<?= $escape($key) ?>">
          <?= $escape($t('inbox.'.$key)) ?>
        </h2>
        <ul class="work-inbox-list" role="list">
          <?php foreach ($rows as $row): ?>
            <?php
              $detailUrl = WorkInbox::detailUrl($row['finding_id'], $row['source'], $returnToInbox);
              $gmail = $row['source'] === 'gmail';
              $dueAt = $row['due_at'] === null ? null : new \DateTimeImmutable('@'.$row['due_at']);
              $nextStep = $gmail ? $t($row['status'] === 'deleted' ? 'inbox.deleted' : 'inbox.no_reply') : $row['next_step'];
            ?>
            <li class="work-inbox-row" data-inbox-row>
              <span class="work-inbox-source"><?= $inboxIcon($gmail ? 'mail' : 'clipboard-list') ?><?= $escape($t('inbox.'.$row['source'])) ?></span>
              <div class="work-inbox-case">
                <a href="<?= $escape($detailUrl) ?>"><?= $escape($row['hostname']) ?></a>
                <span><?= $escape($row['title']) ?></span>
              </div>
              <span class="work-inbox-due">
                <span class="lbb-visually-hidden"><?= $escape($t('Fälligkeit')) ?> </span>
                <?php if ($dueAt !== null): ?>
                  <time datetime="<?= $escape($dueAt->format(DATE_ATOM)) ?>"><?= $escape($formatTime($dueAt)) ?></time>
                <?php elseif ($row['due_on'] !== null): ?>
                  <time datetime="<?= $escape($row['due_on']) ?>"><?= $escape($formatDate($row['due_on'])) ?></time>
                <?php else: ?>
                  <?= $escape($t('inbox.undated')) ?>
                <?php endif; ?>
              </span>
              <span class="work-inbox-step"><span class="lbb-visually-hidden"><?= $escape($t('Nächster Schritt')) ?> </span><?= $escape($nextStep) ?></span>
              <a class="lbb-btn lbb-btn--small lbb-btn--ghost work-inbox-open" href="<?= $escape($detailUrl) ?>" aria-label="<?= $escape($t('Fall {domain} öffnen', ['domain' => $row['hostname']])) ?>">
                <?= $escape($t('Fall öffnen')) ?>
              </a>
            </li>
          <?php endforeach; ?>
        </ul>
      </section>
    <?php endforeach; ?>
    </div>
    <?php endif; ?>
    <?php if ($view['pages'] > 1): ?>
      <nav class="work-inbox-pagination" aria-label="<?= $escape($t('inbox.pagination')) ?>">
        <?php if ($view['page'] > 1): ?><a class="lbb-btn" rel="prev" href="<?= $escape($inboxUrl($group, $view['page'] - 1)) ?>"><?= $escape($t('Vorherige Seite')) ?></a><?php endif; ?>
        <span><?= $escape($t('inbox.page', ['page' => $formatNumber($view['page']), 'pages' => $formatNumber($view['pages'])])) ?></span>
        <?php if ($view['page'] < $view['pages']): ?><a class="lbb-btn" rel="next" href="<?= $escape($inboxUrl($group, $view['page'] + 1)) ?>"><?= $escape($t('Nächste Seite')) ?></a><?php endif; ?>
      </nav>
    <?php endif; ?>
  </div>
</main>
<?php
$pageContent = ob_get_clean();
require __DIR__.'/layout.php';
