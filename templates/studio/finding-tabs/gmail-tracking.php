<?php
use App\Service\{GmailDraftService, GmailFollowUpService};

$gmailFormError = $errorForForm('gmail-follow-up');
?>
<?php if ($gmailTracking): ?>
<section class="studio-inspector-section" id="gmail-tracking" aria-labelledby="gmail-tracking-title">
  <h2 id="gmail-tracking-title"><?= $escape($t('Gmail-Nachverfolgung')) ?></h2>
  <?php foreach ($gmailTracking as $entry): ?>
    <div class="studio-record">
      <p><strong><?= $escape($t(GmailFollowUpService::STATUS_LABELS[$entry['status']])) ?></strong> · <?= $escape($entry['recipient']) ?></p>
      <?php if ($entry['sent_at'] !== null): ?>
        <p><?= $escape($formatTime(new \DateTimeImmutable('@'.$entry['sent_at']))) ?>
          · <a href="<?= $escape('https://mail.google.com/mail/?authuser='.rawurlencode($entry['account']).'#all/'.rawurlencode($entry['thread_id'])) ?>"><?= $escape($t('Gmail-Thread öffnen')) ?></a>
        </p>
      <?php elseif (in_array($entry['status'], ['draft', 'replaced_internal'], true)): ?>
        <p><?= $escape($formatTime(new \DateTimeImmutable($entry['created_at']))) ?>
          <?php if (!empty($entry['draft_id'])): ?>
            · <a href="<?= $escape(GmailDraftService::draftUrl($entry['account'])) ?>"><?= $escape($t('gmail.open_draft')) ?></a>
            · <code><?= $escape($entry['draft_id']) ?></code>
          <?php endif; ?>
        </p>
      <?php endif; ?>
      <?php if ($entry['answered_at'] !== null || $entry['manual_response']): ?>
        <p><?= $escape($t('Antwort erhalten')) ?></p>
      <?php elseif ($entry['due_at'] !== null && $entry['resolved_at'] === null): ?>
        <p><?= $escape($t('Fällig am {date}', ['date' => $formatTime(new \DateTimeImmutable('@'.$entry['due_at']))])) ?></p>
        <?php if ($entry['status'] === 'deleted' || ($entry['due_at'] <= time() && $entry['reply_checked_at'] >= $entry['due_at'])): ?>
          <?php require dirname(__DIR__).'/gmail-follow-up-form.php'; ?>
        <?php endif; ?>
      <?php endif; ?>
      <?php if (isset(GmailFollowUpService::REASONS[$entry['reason']])): ?>
        <p><?= $escape($t(GmailFollowUpService::REASONS[$entry['reason']])) ?>
          <?php if ($entry['reason'] === 'wrong_contact'): ?> · <a href="<?= $escape($tabUrl('contacts')) ?>"><?= $escape($t('Kontakt neu wählen')) ?></a><?php endif; ?>
        </p>
      <?php elseif ($entry['resolved_at'] !== null): ?>
        <p><?= $escape($t('Erledigt')) ?></p>
      <?php endif; ?>
    </div>
  <?php endforeach; ?>
</section>
<?php endif; ?>
