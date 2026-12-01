<?php

/**
 * $status4 is the result of FindingStatusProjection::project().
 * Inventory uses signals inside the case cell and columns for matching table
 * headers. The full (default) and compact variants accept $status4DiagnosisHref.
 */
$status4Columns = ($status4Variant ?? 'full') === 'columns';
$status4Signals = ($status4Variant ?? 'full') === 'signals';
$status4Inventory = $status4Columns || $status4Signals;
$status4Compact = $status4Columns || ($status4Variant ?? 'full') === 'compact';
$status4CellTag = $status4Columns ? 'td' : 'div';
$status4ValueTag = $status4Columns ? 'div' : 'dd';
$status4Symbols = ['Erfassung' => '▣', 'Maschine' => '⚙', 'Urteil' => '⚖', 'Meldung' => '✉', 'Manueller Befund' => '?'];
$status4Icons = ['Erfassung' => 'intake', 'Maschine' => 'activity', 'Urteil' => 'review', 'Meldung' => 'send', 'Manueller Befund' => 'alert'];
$status4Glossary = [
    'Erfassung' => $t('Gespeicherter Eingang, Bildaufnahme und technische Prüfung.'),
    'Maschine' => $t('Cribrum stuft Erkenntnisse anhand gespeicherter Belege ein.'),
    'Urteil' => $t('Bewertung des Falls einschließlich gespeicherter Behebungen.'),
    'Meldung' => $t('Stand der Kontaktaufnahme, Meldung und Wiedervorlage.'),
    'Manueller Befund' => $t('Manuell gespeicherte Einordnung eines Belegs.'),
];
?>
<?php if (!$status4Columns): ?>
  <dl class="lbb-status4<?= $status4Signals ? ' lbb-status4--compact inventory-status-signals' : ($status4Compact ? ' lbb-status4--compact' : '') ?>" aria-label="<?= $escape($t('Fallstatus')) ?>">
<?php endif; ?>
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
    $workflow = $status4Cell['workflow'] ?? null;
    $step = $workflow === null ? null : $t('stages.level', ['stage'=>$workflow['stage']]).' · '.$t('stages.'.$workflow['state']);
    $reason = ($workflow['reason'] ?? null) === null ? null : $t('stages.'.$workflow['reason']);
    $unchecked = $workflow !== null && $workflow['coverage'] === 'unchecked' && $workflow['reason'] !== 'claim_unchecked';
    $sameFamily = $workflow['same_family'] ?? false;
    $status4Neutral = $status4Cell['label'] === 'Offen' && $workflow === null;
    $badge = [
        'label' => $t($status4Cell['label']),
        'tone' => $status4Cell['tone'],
        'symbol' => $status4Compact && !$status4Columns ? $status4Symbols[$status4Stage] : null,
        'tooltip' => $status4Compact ? implode(' · ', array_filter([$status4CompactTitle, $t($status4Cell['label']), $status4Details])) : null,
    ];
    if ($status4Inventory) {
        $status4Tooltip = implode(' · ', array_filter([
            $status4CompactTitle, $badge['label'], $status4Details, $step, $reason,
            $unchecked ? $t('stages.claim_unchecked') : null,
            $sameFamily ? $t('stages.same_family') : null,
        ]));
        $status4Tone = match (true) {
            $status4Neutral, in_array($status4Cell['label'], ['Erfasst', 'Aufnahme abgeschlossen'], true) => 'outline',
            $status4Cell['label'] === 'Offen' && $workflow !== null => 'info',
            default => $status4Cell['tone'],
        };
        $status4Icon = match (true) {
            $status4Stage === 'Erfassung' && $status4Tone === 'info' => 'refresh',
            $status4Stage === 'Erfassung' && in_array($status4Tone, ['warn', 'err'], true) => 'alert',
            $status4Stage === 'Urteil' && $status4Tone === 'ok' => 'check-circle',
            default => $status4Icons[$status4Stage],
        };
        $status4ShortLabel = match ($status4Cell['label']) {
            'Aufnahme abgeschlossen' => $t('Abgeschlossen'),
            'Aufnahme ausstehend' => $t('Ausstehend'),
            'Aufnahme läuft' => $t('Läuft'),
            'Aufnahme fehlgeschlagen' => $t('Fehlgeschlagen'),
            'Offen' => $workflow === null ? $badge['label'] : $t('stages.level', ['stage'=>$workflow['stage']]),
            default => $badge['label'],
        };
    }
    ?>
    <<?= $status4CellTag ?> <?= $status4Columns ? 'role="cell" class="inventory-status-column"' : 'class="lbb-status4-cell'.($status4Signals && $status4Neutral ? ' lbb-visually-hidden' : '').'"' ?> data-status-stage="<?= $escape($status4Stage) ?>">
      <?php if ($status4Columns): ?>
        <span class="inventory-status-label"><?= $escape($status4Title) ?></span>
      <?php else: ?>
        <dt class="<?= $status4Compact || $status4Signals ? 'lbb-visually-hidden' : 'lbb-status4-stage' ?>" title="<?= $escape($status4Glossary[$status4Stage]) ?>"><?= $escape($status4Title) ?></dt>
      <?php endif; ?>
      <<?= $status4ValueTag ?><?= $status4Compact && !$status4Columns ? ' aria-label="'.$escape($status4CompactTitle.' · '.$badge['label']).'"' : '' ?>>
        <?php if ($status4Inventory): ?>
          <span class="inventory-status-signal" data-tone="<?= $escape($status4Tone) ?>" title="<?= $escape($status4Tooltip) ?>">
            <?php if (!$status4Neutral): ?><?= $inventoryIcon($status4Icon) ?>
            <?php elseif ($status4Columns): ?><span aria-hidden="true">—</span><?php endif; ?>
            <span class="inventory-status-text<?= $status4Signals || $status4Neutral || $status4ShortLabel !== $badge['label'] ? ' lbb-visually-hidden' : '' ?>"><?= $escape($badge['label']) ?></span>
            <?php if ($status4Columns && $status4ShortLabel !== $badge['label']): ?><span class="inventory-status-text" aria-hidden="true"><?= $escape($status4ShortLabel) ?></span><?php endif; ?>
          </span>
        <?php else: require __DIR__.'/badge.php'; endif; ?>
        <?php if ($status4Compact && !$status4Columns && $status4Stage === 'Erfassung' && $status4Cell['cause'] !== null && isset($status4DiagnosisHref)): ?>
          <span class="lbb-status4-details"><a href="<?= $escape($status4DiagnosisHref) ?>"><?= $escape($t('Diagnose')) ?></a></span>
        <?php endif; ?>
        <?php if ($workflow !== null): ?>
          <div class="<?= $status4Inventory ? 'inventory-status-workflow' : 'lbb-status4-details' ?>">
            <span<?= $status4Inventory ? ' class="lbb-visually-hidden"' : '' ?>>
            <?= $escape($step) ?><?= $reason === null ? '' : ' · '.$escape($reason) ?>
            <?php if ($unchecked): ?> · <?= $escape($t('stages.claim_unchecked')) ?><?php endif; ?>
            <?php if ($sameFamily): ?> · <?= $escape($t('stages.same_family')) ?><?php endif; ?>
            </span>
            <?php if ($workflow['link']): ?><a href="<?= $escape($workflow['link']) ?>"<?= $status4Inventory ? ' title="'.$escape($t('Modelle & Routen')).'" aria-label="'.$escape($t('Modelle & Routen')).'"' : '' ?>><?= $status4Inventory ? $inventoryIcon('settings') : $escape($t('Modelle & Routen')) ?></a><?php endif; ?>
            <?php if ($workflow['output'] === 'form_text' && $workflow['round']): ?>
              <a href="/findings/<?= rawurlencode($workflow['lead']) ?>/report-rounds?round=<?= rawurlencode($workflow['round']) ?>"<?= $status4Inventory ? ' title="'.$escape($t('stages.form_text')).'" aria-label="'.$escape($t('stages.form_text')).'"' : '' ?>><?= $status4Inventory ? $inventoryIcon('external') : $escape($t('stages.form_text')) ?></a>
            <?php endif; ?>
          </div>
        <?php endif; ?>
        <?php if ($status4Details !== ''): ?>
          <div class="<?= $status4Compact || $status4Signals ? 'lbb-visually-hidden' : 'lbb-status4-details' ?>">
            <?= $escape($status4Details) ?>
            <?php if (!$status4Compact && $status4Stage === 'Erfassung' && $status4Cell['cause'] !== null && isset($status4DiagnosisHref)): ?>
              · <a href="<?= $escape($status4DiagnosisHref) ?>"><?= $escape($t('Diagnose')) ?></a>
            <?php endif; ?>
          </div>
        <?php endif; ?>
      </<?= $status4ValueTag ?>>
    </<?= $status4CellTag ?>>
  <?php endforeach; ?>
<?php if (!$status4Columns): ?>
  </dl>
<?php endif; ?>
