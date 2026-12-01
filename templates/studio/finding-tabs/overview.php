<?php
$status4DiagnosisHref = $tabUrl('technical').'#diagnose';
require dirname(__DIR__).'/partials/status4.php';

$verdict = $status4['Urteil']['label'] ?? 'Offen';
$reported = $finding->getNotifiedOwnerAt() !== null || $finding->getStatus() === 'reported'
    || in_array('reported', array_column($disclosureRecord['activities'], 'activity'), true);
$steps = [
    ['Fall prüfen', ($verdict === 'Verwundbar' || $reported) && !$state->needsConfirmation, $tabUrl('review'), 'Prüfung öffnen'],
    ['Meldeweg belegen', $contactRoute['selected'] !== null || $reported, $tabUrl('contacts'), 'Kontaktakte öffnen'],
    ['Meldung vorbereiten und dokumentieren', $reported, $tabUrl('disclosure'), 'Meldung öffnen'],
    ['Wiedervorlage planen', $disclosureRecord['reminder'] !== null, $tabUrl('disclosure').'#wiedervorlage', 'Wiedervorlage planen'],
];
$nextIndex = array_search(false, array_column($steps, 1), true);
$blocked = match (true) {
    $workState['case']['pursuit'] === 'closed' => 'Nicht weiterverfolgen',
    $nextIndex === 0 && $workState['checksBlocked'] => 'Prüfungen gesperrt',
    !$reported && !$state->needsConfirmation && in_array($verdict, ['Behoben', 'Verworfen'], true) => $verdict,
    !$reported && $nextIndex > 0 && $workState['contactBlocked'] => 'Kontakt gesperrt',
    default => null,
};
?>
<section class="studio-case-section" aria-labelledby="case-disclosure-path">
  <h2 id="case-disclosure-path"><?= $escape($t('Weg zur Meldung')) ?></h2>
  <ol class="lbb-stepper" data-disclosure-stepper>
    <?php foreach ($steps as $index => [$stepLabel, $done, $nextHref, $actionLabel]): ?>
      <?php $current = $index === $nextIndex; ?>
      <li class="<?= $done ? 'lbb-stepper--done' : ($current ? ($blocked === null ? 'lbb-stepper--now' : 'lbb-stepper--blocked') : '') ?>"<?= $current ? ' aria-current="step"' : '' ?>>
        <span class="lbb-stepper-marker" aria-hidden="true"><?= $done ? '✓' : $index + 1 ?></span>
        <?php if ($done || ($current && $blocked !== null)): ?><span class="lbb-visually-hidden"><?= $escape($t($done ? 'Erledigt' : 'Blockiert')) ?> </span><?php endif; ?>
        <strong><?= $escape($t($stepLabel)) ?></strong>
        <?php if ($current): ?>
          <?php if ($blocked !== null): ?>
            <p><?= $escape($t($blocked)) ?> · <a href="<?= $escape($tabUrl('disclosure').'#nachverfolgung') ?>"><?= $escape($t('Nachverfolgung ansehen')) ?></a></p>
          <?php else: ?>
            <div><a class="lbb-btn lbb-btn--small lbb-btn--primary" href="<?= $escape($nextHref) ?>"><?= $escape($t($actionLabel)) ?></a></div>
          <?php endif; ?>
        <?php endif; ?>
      </li>
    <?php endforeach; ?>
  </ol>
  <?php if ($nextIndex === false): ?>
    <a class="lbb-btn lbb-btn--small" href="<?= $escape($tabUrl('disclosure')) ?>"><?= $escape($t('Abgeschlossene Meldung ansehen')) ?></a>
  <?php endif; ?>
</section>
<?php require __DIR__.'/notes.php'; ?>
