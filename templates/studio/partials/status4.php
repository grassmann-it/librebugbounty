<?php

/**
 * $status4 is the result of FindingStatusProjection::project().
 * $status4Variant is full (default) or compact. The full variant accepts a
 * $status4DiagnosisHref for the current capture or retest issue.
 */
$status4Compact = ($status4Variant ?? 'full') === 'compact';
$status4Symbols = ['Erfassung' => '▣', 'Maschine' => '⚙', 'Urteil' => '⚖', 'Meldung' => '✉'];
$status4Glossary = [
    'Erfassung' => $t('Gespeicherter Eingang, Bildaufnahme und technische Prüfung.'),
    'Maschine' => $t('Cribrum stuft Erkenntnisse anhand gespeicherter Belege ein.'),
    'Urteil' => $t('Bewertung des Falls einschließlich gespeicherter Behebungen.'),
    'Meldung' => $t('Stand der Kontaktaufnahme, Meldung und Wiedervorlage.'),
];
?>
<dl class="lbb-status4<?= $status4Compact ? ' lbb-status4--compact' : '' ?>" aria-label="<?= $escape($t('Fallstatus')) ?>">
  <?php foreach ($status4 as $status4Stage => $status4Cell): ?>
    <?php
    $status4Title = $t($status4Stage);
    $status4CompactTitle = $status4Stage === 'Erfassung' ? $t('Bildaufnahme') : $status4Title;
    $status4At = $status4Cell['at'];
    $status4Time = match (true) {
        $status4At instanceof \DateTimeInterface => $i18n->formatDateTime($status4At),
        is_string($status4At) => $i18n->formatDate($status4At),
        default => null,
    };
    $status4Details = implode(' · ', array_filter([
        $status4Cell['source'] === null ? null : $t($status4Cell['source']),
        $status4Time,
        $status4Cell['cause'] === null ? null : $t($status4Cell['cause']),
    ]));
    $badge = [
        'label' => $t($status4Cell['label']),
        'tone' => $status4Cell['tone'],
        'symbol' => $status4Compact ? $status4Symbols[$status4Stage] : null,
        'tooltip' => $status4Compact ? implode(' · ', array_filter([$status4CompactTitle, $t($status4Cell['label']), $status4Details])) : null,
    ];
    ?>
    <div class="lbb-status4-cell" data-status-stage="<?= $escape($status4Stage) ?>">
      <dt class="<?= $status4Compact ? 'lbb-visually-hidden' : 'lbb-status4-stage' ?>" title="<?= $escape($status4Glossary[$status4Stage]) ?>"><?= $escape($status4Title) ?></dt>
      <dd<?= $status4Compact ? ' aria-label="'.$escape($status4CompactTitle.' · '.$badge['label']).'"' : '' ?>>
        <?php require __DIR__.'/badge.php'; ?>
        <?php if ($status4Details !== ''): ?>
          <div class="<?= $status4Compact ? 'lbb-visually-hidden' : 'lbb-status4-details' ?>">
            <?= $escape($status4Details) ?>
            <?php if (!$status4Compact && $status4Stage === 'Erfassung' && $status4Cell['cause'] !== null && isset($status4DiagnosisHref)): ?>
              · <a href="<?= $escape($status4DiagnosisHref) ?>"><?= $escape($t('Diagnose')) ?></a>
            <?php endif; ?>
          </div>
        <?php endif; ?>
      </dd>
    </div>
  <?php endforeach; ?>
</dl>
