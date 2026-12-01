<?php

/**
 * $button contains label, optional href, variant, small, shortcut, type and attributes.
 * Links and attribute names come from the calling template.
 */
$buttonVariant = $button['variant'] ?? '';
$buttonClass = 'lbb-btn'
    .($buttonVariant !== '' ? ' lbb-btn--'.$buttonVariant : '')
    .(!empty($button['small']) ? ' lbb-btn--small' : '');
$buttonTag = isset($button['href']) ? 'a' : 'button';
$buttonAttributes = ['class' => $buttonClass] + ($buttonTag === 'a'
    ? ['href' => $button['href']]
    : ['type' => $button['type'] ?? 'button']);
?>
<<?= $buttonTag ?><?php
foreach ($buttonAttributes + ($button['attributes'] ?? []) as $buttonAttribute => $buttonValue) {
    if ($buttonValue !== false && $buttonValue !== null) {
        echo ' '.$escape($buttonAttribute).($buttonValue === true ? '' : '="'.$escape($buttonValue).'"');
    }
}
?>><?= $escape($button['label']) ?><?php if (isset($button['shortcut'])): ?> <kbd<?= isset($button['attributes']['aria-keyshortcuts']) ? ' aria-hidden="true"' : '' ?>><?= $escape($button['shortcut']) ?></kbd><?php endif; ?></<?= $buttonTag ?>>
