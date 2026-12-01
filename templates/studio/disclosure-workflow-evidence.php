<details class="workflow-disclosure workflow-evidence">
  <summary class="workflow-disclosure-toggle"<?= $evidenceIsPrimary ? ' data-workflow-open' : '' ?>><?= $workflowIcon('chev-down') ?><?= $escape($t('workflow.research_result')) ?></summary>
  <div class="workflow-panel">
    <?php if ($details['summary'] ?? []): ?>
      <ul class="workflow-evidence-sources" role="list">
        <?php foreach ($details['summary'] as $provider => $outcome): ?>
          <li><?= $escape($t('stages.source_'.$provider)) ?> · <?= $escape($t('stages.research_count', ['count'=>$outcome['contacts']])) ?></li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
    <?php foreach ($run['cases'] as $case): if ($case === null) continue; ?>
      <section class="workflow-contact">
        <h3><a href="/findings/<?= rawurlencode($case['id']) ?>?tab=contacts"><?= $escape($case['hostname']) ?></a></h3>
        <?php if ($chosen = $case['contact']['selected']): ?>
          <p><?= $escape($t(($chosen['provenance']['source_current'] ?? true) ? 'workflow.selected_contact' : 'workflow.outdated_contact', ['value'=>$chosen['destination']])) ?></p>
        <?php endif; ?>
        <?php if (!$case['evidence']): ?><p><?= $escape($t('workflow.no_contact_evidence')) ?></p><?php endif; ?>
        <?php foreach ($case['evidence'] as $evidence): ?>
          <form class="workflow-contact-choice" method="post" action="/stages/contact">
            <?php $fields($selection); ?>
            <input type="hidden" name="case" value="<?= $escape($case['id']) ?>">
            <input type="hidden" name="revision" value="<?= $escape($case['contact']['revision']) ?>">
            <input type="hidden" name="attempt_id" value="<?= $escape($evidence['attempt']) ?>">
            <input type="hidden" name="contact_index" value="<?= $escape($evidence['index']) ?>">
            <?php $evidenceTime = new DateTimeImmutable($evidence['date'], new DateTimeZone('UTC')); ?>
            <div class="workflow-evidence-contact">
              <strong><?= $escape($evidence['value']) ?></strong>
              <time datetime="<?= $escape($evidenceTime->format(DATE_ATOM)) ?>"><?= $escape($formatTime($evidenceTime)) ?></time>
            </div>
            <?php if (!empty($evidence['foreignOwnContact'])): ?><p><?= $escape($t('contact_choice.foreign_domain_own_contact_page')) ?></p><?php endif; ?>
            <ul class="workflow-evidence-sources" role="list">
              <?php foreach ($evidence['proofs'] as $proof): ?>
                <li><a href="<?= $escape($proof['url']) ?>" target="_blank" rel="noreferrer noopener"><?= $escape($proof['url']) ?></a></li>
              <?php endforeach; ?>
            </ul>
            <?php if ($evidence['foreign']): ?>
              <label class="workflow-evidence-warning"><input type="checkbox" name="confirm_foreign_source" value="1" required>
                <?= $escape($t(\App\Service\ContactSourceEvidence::CONFIRM)) ?>
              </label>
            <?php endif; ?>
            <div class="lbb-form-actions">
              <button type="submit" class="lbb-btn lbb-btn--primary"><?= $escape($t('workflow.choose_contact')) ?></button>
            </div>
          </form>
        <?php endforeach; ?>
      </section>
    <?php endforeach; ?>
  </div>
</details>
