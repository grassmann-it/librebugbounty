<?php
$contactChoiceOverridden = !empty($contactChoice['overridden'])
    || ($contactChoiceRevision !== 'none' && ($contactChoice['revision'] ?? null) !== $contactChoiceRevision);
$renderContactChoice = static function (array $candidate) use ($escape, $t): void { ?>
    <strong><?= $escape($candidate['address']) ?></strong>
    <?php if (($candidate['reason'] ?? null) === 'foreign_domain_own_contact_page'): ?>
      · <?= $escape($t('contact_choice.foreign_domain_own_contact_page')) ?>
    <?php endif; ?>
    <?php foreach ($candidate['sources'] as $source): ?>
      · <a href="<?= $escape($source) ?>" target="_blank" rel="noreferrer noopener"><?= $escape($source) ?></a>
    <?php endforeach; ?>
<?php }; ?>
<details class="workflow-disclosure" data-contact-choice>
  <summary><?= $escape($t('contact_choice.title')) ?><?php if ($contactChoiceOverridden): ?> · <?= $escape($t('contact_choice.overridden')) ?><?php endif; ?></summary>
  <?php if (isset($contactChoice['issue'])): ?><p><?= $escape($t('stages.'.$contactChoice['issue'])) ?></p><?php endif; ?>
  <?php if (!empty($contactChoice['primary'])): ?>
    <p><?= $escape($t('contact_choice.primary')) ?> · <?php $renderContactChoice($contactChoice['primary']); ?></p>
    <p><?= $escape($contactChoice['primary']['rationale'] ?? $t($contactChoice['primary']['rationaleKey'])) ?></p>
  <?php endif; ?>
  <?php if (isset($contactChoice['confidence'])): ?>
    <p><?= $escape($t('contact_choice.confidence', ['percent'=>$formatNumber($contactChoice['confidence'] * 100, 0)])) ?>
      <?php if (isset($contactChoice['model'])): ?> · <code><?= $escape($contactChoice['model']) ?></code><?php endif; ?></p>
  <?php endif; ?>
  <?php foreach (['alternatives', 'cc', 'reviewCandidates'] as $group): ?>
    <?php if (empty($contactChoice[$group])) continue; ?>
    <p><?= $escape($t('contact_choice.'.$group)) ?></p>
    <ol>
      <?php foreach ($contactChoice[$group] as $candidate): ?><li><?php $renderContactChoice($candidate); ?></li><?php endforeach; ?>
    </ol>
  <?php endforeach; ?>
</details>
