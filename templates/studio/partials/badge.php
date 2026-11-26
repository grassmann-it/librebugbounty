<?php
/** $badge contains label and optional tone, symbol, tooltip and accessible prefix. */
$badgeClass = 'lbb-badge'.(isset($badge['tone']) ? ' lbb-badge--'.$badge['tone'] : '');
?>
<span class="<?= $escape($badgeClass) ?>"<?php if (isset($badge['tooltip'])): ?> title="<?= $escape($badge['tooltip']) ?>"<?php endif; ?>><?php if (isset($badge['prefix'])): ?><span class="lbb-visually-hidden"><?= $escape($badge['prefix']) ?> </span><?php endif; ?><?php if (isset($badge['symbol'])): ?><span aria-hidden="true"><?= $escape($badge['symbol']) ?></span> <?php endif; ?><?= $escape($badge['label']) ?></span>
