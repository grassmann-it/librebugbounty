<?php
$hunter = $contact['hunter'];
$routeEvidence = ['provider'=>'hunter','hunter'=>$hunter];
require __DIR__.'/contact-research-origin.php';
?>
<details class="studio-detail-hint"><summary><?= $escape($t('Hunter-Angaben')) ?></summary>
  <p><?= $escape($hunter['type'] ?? 'unknown') ?> · <?= $escape($t('Anbieter-Konfidenz')) ?> <?= isset($hunter['confidence']) ? (int)$hunter['confidence'].'/100' : '—' ?> · <?= $escape($t('Zustellstatus beim Anbieter')) ?> <?= $escape($hunter['verification'] ?? 'unknown') ?></p>
</details>
