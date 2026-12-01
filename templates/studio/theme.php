<?php
$themeReturnPath = is_string($languageReturnPath ?? null) ? $languageReturnPath : (($request ?? null)?->getRequestUri() ?? '/');
if (!str_starts_with($themeReturnPath, '/') || str_starts_with($themeReturnPath, '//') || str_contains($themeReturnPath, '\\')
    || preg_match('/[\x00-\x1F\x7F]/', $themeReturnPath)) {
    $themeReturnPath = '/';
}
?>
<nav class="studio-theme" data-theme-switcher aria-label="<?= $escape($t('Darstellung')) ?>">
  <a href="<?= $escape('/theme/light?'.http_build_query(['return' => $themeReturnPath], '', '&', PHP_QUERY_RFC3986)) ?>" data-theme-target="light"
     aria-label="<?= $escape($t('Zum hellen Modus wechseln')) ?>" title="<?= $escape($t('Zum hellen Modus wechseln')) ?>"><?= $icon('sun') ?></a>
  <a href="<?= $escape('/theme/dark?'.http_build_query(['return' => $themeReturnPath], '', '&', PHP_QUERY_RFC3986)) ?>" data-theme-target="dark"
     aria-label="<?= $escape($t('Zum dunklen Modus wechseln')) ?>" title="<?= $escape($t('Zum dunklen Modus wechseln')) ?>"><?= $icon('moon') ?></a>
</nav>
<?php unset($themeReturnPath); ?>
