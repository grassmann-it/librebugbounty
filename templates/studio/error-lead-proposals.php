<?php use App\Service\ErrorLeadEvidence; ?>
<details class="review-detail-group" data-error-lead-review>
  <summary><?= $escape($t('Error-Lead-Prüfung').' ('.count($errorLeadProposals).')') ?></summary>
  <?php foreach ($errorLeadProposals as $lead):
      [$label, , $reason] = ErrorLeadEvidence::CATEGORIES[$lead['category']];
      $span = $lead['evidence_span']; ?>
    <p><strong><?= $escape($t($label)) ?></strong> · <?= $escape($t('KI-Vorschlag')) ?></p>
    <p><?= $escape($t($reason)) ?></p>
    <p class="studio-detail-hint"><?= $escape($t('Beobachtung').' · '.$lead['created_at']) ?></p>
    <p><mark><?= $escape($span['quote']) ?></mark></p>
    <p class="studio-detail-hint"><?= $escape($t('cribrum_ai.evidence_ref', ['representation'=>$span['field'],
        'start'=>$span['startByte'], 'end'=>$span['endByte'], 'confidence'=>$formatNumber(100*$lead['confidence'], 0)])) ?></p>
    <?php if (!$lead['can_accept']): ?>
      <p class="studio-detail-hint"><?= $escape($t('Zur Bestätigung wird ein Beleg für die aktuelle Anfrage benötigt.')) ?></p>
    <?php endif; ?>
    <form method="post" action="/findings/<?= $escape($finding->getId()) ?>/analysis">
      <?= $csrfField('finding_analysis_'.$finding->getId()) ?>
      <?= $analysisReturn ?>
      <input type="hidden" name="revision" value="<?= $escape($lead['revision']) ?>">
      <input type="hidden" name="proposal" value="<?= $escape($lead['id']) ?>">
      <button class="lbb-btn" type="submit" name="action" value="accept-error-lead"<?= $lead['can_accept'] ? '' : ' disabled' ?>><?= $escape($t('Bestätigen')) ?></button>
      <button class="lbb-btn" type="submit" name="action" value="reject-error-lead"><?= $escape($t('Verwerfen')) ?></button>
    </form>
  <?php endforeach; ?>
</details>
