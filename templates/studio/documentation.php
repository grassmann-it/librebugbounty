<?php
/** @var array{slug: string, title: string, html: string} $page */
/** @var list<array{slug: string, title: string}> $pages */
/** @var callable $escape */

$pageTitle = $t($page['title']).' · '.\App\AppInfo::NAME.' '.\App\AppInfo::RELEASE_NAME;
$activeWorkspace = 'settings';
$bodyAttributes = ['data-documentation' => true];
ob_start();
?>
<link rel="stylesheet" href="/css/studio-documentation.css?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/css/studio-documentation.css'), 0, 16) ?>">
<script src="/js/i18n.js?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/js/i18n.js'), 0, 16) ?>" defer></script>
<?php
$pageHead = ob_get_clean();
ob_start();
?>
    <main tabindex="-1" class="studio-doc-main" id="main-content">
      <div class="studio-doc-layout">
        <aside class="studio-doc-sidebar">
          <a class="studio-doc-back" href="/about">← <?= $escape($t('Zurück zu Über')) ?></a>
          <h1><?= $escape($t('Dokumentation')) ?></h1>
          <p class="studio-doc-language"><?= $escape($t('Englische Dokumentation')) ?></p>
          <nav aria-label="<?= $escape($t('Dokumentation')) ?>">
            <?php foreach ($pages as $item): ?>
              <a href="<?= $escape('/docs/'.$item['slug']) ?>"<?= $page['slug'] === $item['slug'] ? ' aria-current="page"' : '' ?>><?= $escape($t($item['title'])) ?></a>
            <?php endforeach; ?>
          </nav>
        </aside>
        <div class="studio-doc-content">
          <nav class="studio-doc-breadcrumb" aria-label="<?= $escape($t('Pfad')) ?>">
            <a href="/about"><?= $escape($t('Über {name}', ['name' => \App\AppInfo::NAME])) ?></a><span aria-hidden="true">›</span><span><?= $escape($t($page['title'])) ?></span>
          </nav>
          <p class="studio-doc-article-note" lang="<?= $escape($locale) ?>"><?= $escape($t('Dieser Artikel ist auf Englisch.')) ?></p>
          <article class="studio-doc-prose" lang="en" data-documentation-page="<?= $escape($page['slug']) ?>">
            <?= $page['html'] ?>
          </article>
        </div>
      </div>
    </main>
<?php
$pageContent = ob_get_clean();
$mainId = 'main-content';
require __DIR__.'/layout.php';
