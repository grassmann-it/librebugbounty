<?php
/** Provenance from a stored contact suggestion or a previously selected route. */
$originText = static fn (string $de, string $en): string => $locale === 'de' ? $de : $en;
$hunter = $routeEvidence['hunter'] ?? [];
$web = $routeEvidence['ai_web'] ?? [];
$provider = $routeEvidence['provider'] ?? '';
$proofs = \App\Service\ContactSourceEvidence::proofs($routeEvidence);
$webReason = [
    'imprint'=>$originText('Im offiziellen Impressum belegt.','Listed in the official legal notice.'),
    'contact_page'=>$originText('Auf der offiziellen Kontaktseite belegt.','Listed on the official contact page.'),
    'disclosure'=>$originText('Auf der offiziellen Security- oder Disclosure-Seite belegt.','Listed on the official security or disclosure page.'),
    'operator_page'=>$originText('Auf einer offiziellen Betreiberseite belegt.','Listed on an official operator page.'),
];
$hunterReason = [
    'found'=>$originText('Hunter.io führt diesen Kontakt als veröffentlicht.','Hunter.io lists this contact as published.'),
    'inferred'=>$originText('Hunter.io hat die Adresse abgeleitet. Eine veröffentlichte Adresse ist damit nicht belegt.','Hunter.io inferred this address. Its publication has not been established.'),
    'previously_found'=>$originText('Hunter.io hat diesen Kontakt früher öffentlich gefunden.','Hunter.io previously found this contact in a public source.'),
];
$reason = match ($provider) {
    'security_txt'=>$originText('Die Domain nennt diesen Meldeweg in ihrer security.txt.','The domain publishes this reporting route in its security.txt.'),
    'hunter'=>$hunterReason[$hunter['provenance'] ?? ''] ?? $originText('Hunter.io führt diesen Kontakt ohne nähere Herkunftsangabe.','Hunter.io lists this contact without specifying its origin.'),
    'ai_web'=>$webReason[$web['source_type'] ?? 'operator_page'] ?? $webReason['operator_page'],
    ''=>$originText('Der Meldeweg wurde im Fall von Hand hinterlegt.','This reporting route was entered manually in the case.'),
    default=>sprintf($originText('Kontaktvorschlag von %s.','Contact suggested by %s.'),$provider),
};
$attributes = [
    $originText('Betreiber','Operator')=>$web['operator'] ?? null,
    $originText('Kontaktperson','Contact person')=>$hunter['person'] ?? $web['person'] ?? null,
    $originText('Position','Job title')=>$hunter['position'] ?? $web['role'] ?? null,
    $originText('Abteilung','Department')=>$hunter['department'] ?? null,
];
?>
<div class="research-origin" data-contact-origin="<?= $escape($provider ?: 'manual') ?>">
<p><?= $escape($reason) ?></p>
<?php if (array_filter($attributes)): ?><dl><?php foreach (array_filter($attributes) as $name=>$value): ?>
<div><dt><?= $escape($name) ?></dt><dd><?= $escape($value) ?></dd></div>
<?php endforeach; ?></dl><?php endif; ?>
<?php if (in_array($provider,['hunter','ai_web'],true) && empty($hunter['position']) && empty($hunter['department']) && empty($web['role'])): ?>
<small><?= $originText('Zuständigkeit nicht angegeben.','Responsibility not specified.') ?></small><?php endif; ?>
<?php if ($proofs): ?><ul class="research-evidence">
<?php foreach ($proofs as $proof): $url = $proof['url']; $parts = parse_url($url); ?>
<li><a class="ai-text-link" href="<?= $escape($url) ?>" target="_blank" rel="noopener noreferrer"><?= $escape(($parts['host'] ?? '').($parts['path'] ?? '/')) ?> ↗</a>
<?php if (\App\Service\ContactSourceEvidence::isForeign($url, $researchHostname)): ?> · <strong><?= $escape($t('Fremdquelle')) ?></strong><?php endif; ?>
<?php if (!empty($proof['last_seen_on'])): ?> · <?= $escape($proof['last_seen_on']) ?><?php endif; ?></li>
<?php endforeach; ?></ul>
<?php elseif ($provider === 'hunter'): ?><p><?= $originText('Hunter.io nennt keine öffentliche Belegseite.','Hunter.io supplies no public source page.') ?></p><?php endif; ?>
</div>
