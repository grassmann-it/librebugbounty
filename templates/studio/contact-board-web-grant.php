<input type="hidden" name="web_revision" value="<?= $escape($webSettings['revision']) ?>">
<p><?= $tr('Wenn die lokale Recherche keinen Kontakt findet, erhält der gewählte Websuchanbieter die ausgewählte Domain.', 'If the local lookup finds no contact, the selected web search provider receives the selected domain.') ?>
    <strong><?= $escape($webSettings['providerName'].' · '.$webSettings['model']) ?></strong> · <?= $tr('Je Fall maximal', 'Per case, up to') ?> <?= (int)$webSettings['max_tool_calls'] ?> <?= $tr('Websuche', 'web search') ?>
    <span data-web-search-total data-calls-per-case="<?= (int)$webSettings['max_tool_calls'] ?>"></span></p>
<label><input type="checkbox" name="web_consent" value="1" required> <?= $tr('Ich gebe die ausgewählten Domains und die möglichen Websuchkosten frei.', 'I approve sharing the selected domains and the possible web search charges.') ?></label>
