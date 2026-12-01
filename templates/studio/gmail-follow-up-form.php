<?php
use App\Service\GmailFollowUpService;

$attempt = $entry['attempt_id'];
$formPath = '/findings/'.rawurlencode($entry['finding_id']).'/gmail-follow-up/'.rawurlencode($attempt);
$followUpError = $attempt === ($request ?? null)?->attributes->get('attempt') ? ($gmailFormError ?? null) : null;
$draft = $followUpError['draft'] ?? [];
$feedbackInvalid = ($followUpError['field'] ?? null) === 'feedback';
$feedbackErrorId = 'gmail-feedback-error-'.$attempt;
?>
<form method="post" action="<?= $escape($formPath) ?>" class="gmail-follow-up-form">
  <?= $csrfField('gmail_follow_up_'.$entry['finding_id'].'_'.$attempt) ?>
  <?php if ($inGmailQueue ?? false): ?>
    <input type="hidden" name="from_queue" value="1">
    <input type="hidden" name="queue_page" value="<?= $escape($page) ?>">
  <?php endif; ?>
  <?php if ($followUpError !== null && !$feedbackInvalid): ?>
    <p class="gmail-follow-up-error" role="alert" tabindex="-1" autofocus><?= $escape($followUpError['message']) ?></p>
  <?php endif; ?>
  <?php if ($entry['status'] === 'deleted'): ?>
    <label><?= $escape($t('Grund')) ?>
      <select name="reason" required>
        <option value=""><?= $escape($t('Grund wählen')) ?></option>
        <?php foreach (GmailFollowUpService::REASONS as $reason => $label): ?>
          <option value="<?= $escape($reason) ?>"<?= ($draft['reason'] ?? null) === $reason ? ' selected' : '' ?>><?= $escape($t($label)) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <label><?= $escape($t('Feedback zum Entwurf')) ?>
      <textarea name="feedback" rows="2" maxlength="4000" placeholder="<?= $escape($t('Pflichtfeld bei „Text schlecht“')) ?>"
        aria-describedby="<?= $escape($feedbackErrorId) ?>"<?= $feedbackInvalid ? ' aria-invalid="true" autofocus' : '' ?>><?= $escape($draft['feedback'] ?? '') ?></textarea>
    </label>
    <p id="<?= $escape($feedbackErrorId) ?>" class="gmail-follow-up-error" role="alert"
       data-feedback-required="<?= $escape($t('Bitte gib Feedback zum Entwurf ein.')) ?>"<?= $feedbackInvalid ? '' : ' hidden' ?>><?= $feedbackInvalid ? $escape($followUpError['message']) : '' ?></p>
    <label><span><input type="checkbox" name="redraft" value="1"<?= ($draft['redraft'] ?? null) === '1' ? ' checked' : '' ?>> <?= $escape($t('Bei „Text schlecht“ Neuentwurf mit dem aktuellen Schreibmodell einreihen')) ?></span></label>
    <div class="lbb-form-actions">
      <button class="lbb-btn lbb-btn--primary" type="submit"><?= $escape($t('Grund speichern')) ?></button>
    </div>
  <?php else: ?>
    <input type="hidden" name="reason" value="done">
    <div class="lbb-form-actions">
      <button class="lbb-btn lbb-btn--primary" type="submit"><?= $escape($t('Wiedervorlage erledigen')) ?></button>
    </div>
  <?php endif; ?>
</form>
