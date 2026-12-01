<?php if ($view['rows']): ?>
<details class="ai-card">
  <summary><?= $escape($t('stages.enqueue')) ?></summary>
  <form method="post" action="/stages/enqueue" data-disclosure-stages>
    <input type="hidden" name="_token" value="<?= $escape($stageToken) ?>">
    <label><?= $escape($t('stages.target')) ?>
      <select name="target"><?php for ($step = 1; $step <= 5; ++$step): ?>
        <option value="<?= $step ?>"><?= $escape($t('stages.'.$step)) ?></option>
      <?php endfor; ?></select>
    </label>
    <label><?= $escape($t('stages.budget')) ?>
      <input type="number" name="budget" min="0" max="1000" step="0.000001">
    </label>
    <ul>
      <?php foreach ($view['rows'] as $item): $stage = $stageStatuses[$item['finding_id']] ?? null; ?>
        <li>
          <label><input type="checkbox" name="ids[]" value="<?= $escape($item['finding_id']) ?>"> <?= $escape($item['hostname']) ?></label>
          <?php if ($stage): ?>
            <?php if ($stage['revision'] !== null): ?>
              <input type="hidden" name="revisions[<?= $escape($item['finding_id']) ?>]" value="<?= $escape($stage['revision']) ?>">
            <?php endif; ?>
            · <?= $escape($t('stages.level', ['stage'=>$stage['stage']]).' · '.$t('stages.'.$stage['state'])) ?>
            <?php if ($stage['reason']): ?> · <?= $escape($t('stages.'.$stage['reason'])) ?><?php endif; ?>
            <?php if ($stage['stage'] === 2 && $stage['research']): ?>
              <ul><?php foreach ($stage['research'] as $source => $outcome): ?>
                <li><?= $escape($t('stages.source_'.$source).' · '.$t('stages.research_count', ['count'=>$outcome['contacts']])) ?></li>
              <?php endforeach; ?></ul>
            <?php endif; ?>
          <?php endif; ?>
        </li>
      <?php endforeach; ?>
    </ul>
    <button class="ai-button" type="submit"><?= $escape($t('stages.enqueue')) ?></button>
    <button class="ai-button" type="submit" formaction="/stages/advance"><?= $escape($t('stages.advance')) ?></button>
    <button class="ai-button" type="submit" formaction="/stages/hold"><?= $escape($t('stages.hold')) ?></button>
    <a class="ai-text-link" href="<?= $escape($languageReturnPath) ?>"><?= $escape($t('stages.refresh_contact_board')) ?></a>
    <ul data-stage-results aria-live="polite"></ul>
  </form>
</details>
<?php endif; ?>
