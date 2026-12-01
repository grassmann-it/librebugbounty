<?php
$isWebRecovery = $recoveryProvider === 'ai_web';
$recoveryAction = $isWebRecovery ? 'web-recovery' : 'hunter-recovery';
if ($unsettledLookups || $lookupResolved): ?>
<div id="<?= $escape($recoveryAction) ?>">
  <?php if ($lookupResolved): ?><p role="status"><?= $escape($t(\App\Service\ContactLookupRecovery::failure($recoveryProvider))) ?></p><?php endif; ?>
  <?php foreach ($unsettledLookups as $lookup): ?>
    <?php if (\App\Service\ContactLookupRecovery::recoverable($lookup['status'])): ?>
      <form method="post" action="<?= $escape($findingPath.'/'.$recoveryAction) ?>">
        <?= $lookupRecoveryFields ?>
        <input type="hidden" name="lookup_id" value="<?= $escape($lookup['id']) ?>">
        <input type="hidden" name="hostname" value="<?= $escape($researchHostname) ?>">
        <p><?= $escape($t($lookup['status'] === 'timed_out'
            ? ($isWebRecovery ? \App\Service\ContactLookupRecovery::WEB_TIMED_OUT : \App\Service\ContactLookupRecovery::TIMED_OUT)
            : ($isWebRecovery ? 'Der Ausgang der Webrecherche ist unklar. Es erfolgt keine automatische Wiederholung.'
                : 'Der Ausgang der Hunter-Abfrage ist unklar. Es erfolgt keine automatische Wiederholung.'))) ?></p>
        <p><?= $escape($t($isWebRecovery ? 'Die reservierte Abfrage bleibt angerechnet. Diese Aktion startet keine neue Abfrage.'
            : 'Der reservierte Credit bleibt angerechnet. Diese Aktion startet keine neue Abfrage.')) ?></p>
        <button class="ai-button"><?= $escape($t($isWebRecovery ? 'Webrecherche als fehlgeschlagen markieren' : 'Hunter-Abfrage als fehlgeschlagen markieren')) ?></button>
      </form>
    <?php else: ?>
      <p><?= $escape($t($isWebRecovery ? 'Eine Webrecherche für diese Domain läuft noch.' : 'Eine Hunter-Abfrage für diese Domain läuft noch.')) ?></p>
    <?php endif; ?>
  <?php endforeach; ?>
</div>
<?php endif; ?>
