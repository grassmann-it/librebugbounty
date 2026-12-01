<?php if ($gmailFeedbackStats['reasons']): ?>
<section class="stat-card stat-aging-card" aria-labelledby="statistics-gmail-feedback-title">
  <div class="stat-card-heading"><div>
    <h2 id="statistics-gmail-feedback-title"><?= $escape($t('Feedback zu gelöschten Entwürfen')) ?></h2>
    <p><?= $escape($t('Alle Gmail-Entwürfe mit Löschgrund oder offener Wiedervorlage.')) ?></p>
  </div></div>
  <ul class="stat-aging-list">
    <?php foreach ($gmailFeedbackStats['reasons'] as $entry): ?>
      <li><span class="stat-row-label"><?= $escape($t(\App\Service\GmailFollowUpService::REASONS[$entry['reason']] ?? 'Grund ausstehend')) ?></span>
        <strong class="stat-row-count"><?= $escape($formatNumber($entry['count'])) ?></strong></li>
    <?php endforeach; ?>
  </ul>
  <?php if ($gmailFeedbackStats['text']): ?>
    <h3><?= $escape($t('Text schlecht nach Schreibprofil und Modell')) ?></h3>
    <ul class="stat-aging-list">
      <?php foreach ($gmailFeedbackStats['text'] as $entry): ?>
        <li><a href="/settings/ai?profile=<?= $escape(rawurlencode($entry['style_id'])) ?>#gmail-profile-feedback">
          <span class="stat-row-label"><?= $escape($entry['profile_name'] ?? $t('Schreibprofil')) ?> · <?= $escape($entry['writer_model'] ?: $t('Modell nicht erfasst')) ?></span>
          <strong class="stat-row-count"><?= $escape($formatNumber($entry['count'])) ?></strong>
        </a></li>
      <?php endforeach; ?>
    </ul>
  <?php endif; ?>
</section>
<?php endif; ?>
