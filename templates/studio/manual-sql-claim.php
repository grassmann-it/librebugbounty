<?php if (($manualSql ?? null) !== null): ?>
  <div id="manual-sql">
    <?php if ($manualSql['canAdd'] || $manualSql['upgradeId'] !== null || $manualSql['active']): ?>
      <details<?= $manualSql['active'] ? ' open' : '' ?> class="review-detail-group">
        <summary<?= $manualSqlInReview && $manualSql['canAdd'] ? ' data-review-manual-sql data-shortcut-action="review.manual_sql"' : '' ?>>
          <?= $escape($t($manualSql['canAdd'] ? 'Befund hinzufügen' : 'SQL-Injection-Verdacht')) ?>
          <?php if ($manualSqlInReview && $manualSql['canAdd']): ?><kbd data-shortcut-hint="review.manual_sql" hidden></kbd><?php endif; ?>
        </summary>
        <form action="/findings/<?= rawurlencode($finding->getId()) ?>/manual-sql" method="post" id="manual-sql-form">
          <?= $csrfField('manual_sql_'.$finding->getId()) ?>
          <?= $manualSqlReturnField ?>
          <input type="hidden" name="revision" value="<?= $escape($manualSql['revision']) ?>">
          <?php if ($manualSql['upgradeId'] !== null): ?><input type="hidden" name="promote_observation" value="<?= $escape($manualSql['upgradeId']) ?>"><?php endif; ?>
          <?php if ($manualSql['canAdd']): ?>
            <input type="hidden" name="observation_id" value="<?= $escape($manualSql['observationId']) ?>">
            <label><?= $escape($t('Textstelle aus dem gespeicherten Beleg (optional)')) ?> <textarea name="excerpt" maxlength="512" rows="2"></textarea></label>
            <button class="lbb-btn lbb-btn--small" type="submit" name="action" value="add"><?= $escape($t('SQL-Injection-Verdacht hinzufügen')) ?></button>
          <?php endif; ?>
          <?php if ($manualSql['active']): ?>
            <button class="lbb-btn lbb-btn--small" type="submit" name="action" value="remove"><?= $escape($t('SQL-Injection-Verdacht entfernen')) ?></button>
          <?php endif; ?>
        </form>
      </details>
      <?php if (!$manualSqlInReview && $manualSql['upgradeId'] !== null): ?>
        <button class="lbb-btn lbb-btn--small" form="manual-sql-form" type="submit" name="action" value="promote"><?= $escape($t('Als SQL-Verdacht übernehmen')) ?></button>
      <?php endif; ?>
    <?php else: ?>
      <button type="button" class="lbb-btn lbb-btn--small" disabled><?= $escape($t('Befund hinzufügen')) ?></button>
      <small><?= $escape($t('Für einen manuellen Befund wird eine gespeicherte HTTP-Beobachtung benötigt.')) ?></small>
    <?php endif; ?>
  </div>
<?php endif; ?>
