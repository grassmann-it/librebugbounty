<?php
// Included in the form for one selected case and email route.
$de = $locale === 'de';
$writers = $draftChoices['options'] ?? [];
$reviewers = $draftChoices['reviewers'] ?? [];
$priceLabel = static fn (int $estimate): string => $estimate === 0 ? '0 USD' : number_format($estimate / 1000000, 6, $de ? ',' : '.', '').' USD';
?>
<?php if ($draftSnapshot && $writers): ?>
    <fieldset class="contact-draft-options" data-contact-draft-options data-budget="<?= (int)$draftChoices['budget'] ?>">
        <legend><?= $tr('E-Mail vorbereiten', 'Prepare email') ?></legend>
        <input type="hidden" name="snapshot" value="<?= $escape($draftSnapshot) ?>">
        <input type="hidden" name="catalog" value="<?= $escape($draftChoices['catalog']) ?>">
        <label><?= $tr('Sprache der E-Mail', 'Email language') ?>
            <select name="language"><option value="de"<?= $de ? ' selected' : '' ?>>Deutsch</option><option value="en"<?= $de ? '' : ' selected' ?>>English</option></select>
        </label>
        <label><?= $tr('Writer', 'Writer') ?>
            <select name="profile" required>
                <?php foreach ($writers as $choice): ?><option value="<?= $escape($choice['id']) ?>" data-estimate="<?= (int)$choice['estimate'] ?>" data-live="<?= (int)$choice['live'] ?>"<?= $choice['id'] === $draftChoices['default'] ? ' selected' : '' ?>><?= $escape($choice['label'].' · '.$priceLabel($choice['estimate'])) ?></option><?php endforeach; ?>
            </select>
        </label>
        <?php if ($reviewers): ?>
            <label><?= $tr('Gegenlesen', 'Editorial review') ?>
                <select name="reviewer"><option value="" data-estimate="0" data-live="0"><?= $tr('Selbst prüfen', 'Review it myself') ?></option>
                    <?php foreach ($reviewers as $choice): ?><option value="<?= $escape($choice['id']) ?>" data-estimate="<?= (int)$choice['estimate'] ?>" data-live="<?= (int)$choice['live'] ?>"<?= $choice['id'] === $draftChoices['reviewerDefault'] ? ' selected' : '' ?>><?= $escape($choice['label'].' · '.$priceLabel($choice['estimate'])) ?></option><?php endforeach; ?>
                </select>
            </label>
        <?php endif; ?>
        <?php if (!empty($styleChoices)) require __DIR__.'/round-writing-style.php'; ?>
        <?php if (array_filter([...$writers, ...$reviewers], static fn ($p) => $p['live'])): ?>
            <label data-draft-live-consent><input type="checkbox" name="live" value="1"> <?= $tr('Ich gebe für diesen Fall die Übermittlung der Textaufträge an die gewählten Anbieter zu den angezeigten Schätzkosten frei.', 'I approve sharing these writing tasks for this case with the selected providers at the estimated costs shown.') ?></label>
        <?php endif; ?>
        <output data-draft-total hidden></output>
        <p class="ai-hint" data-draft-budget-warning hidden><?= $t('Text und Gegenlesen überschreiten zusammen das konfigurierte Budget.') ?>
            <a href="<?= \App\Service\ReportRoundBillingIssue::BUDGET_URL ?>"><?= $t('Budget einstellen') ?></a></p>
        <?php $billingIssues = ($draftChoices['billingIssues']['writer'] ?? []) + ($draftChoices['billingIssues']['reviewer'] ?? []); require __DIR__.'/report-billing-issues.php'; ?>
        <button type="submit" class="ai-button ai-primary" name="action" value="guided_draft"><?= $tr('Meldeweg übernehmen und Entwurf einreihen', 'Use contact and queue draft') ?></button>
    </fieldset>
<?php elseif ($draftSnapshot): ?>
    <p><?= $t('Kein einsatzbereites Writer-Modell verfügbar.') ?> <a href="/ai/models#role-writer"><?= $t('Writer-Modelle einrichten') ?></a></p>
    <?php $billingIssues = $draftChoices['billingIssues']['writer'] ?? []; require __DIR__.'/report-billing-issues.php'; ?>
<?php endif; ?>
