<?php foreach ($billingIssues as $billingIssue): ?>
    <p class="ai-hint"><?= $escape(($billingIssue['model'] !== null ? $billingIssue['model'].' · ' : '').$t($billingIssue['message'])) ?>
        <a class="ai-text-link" href="<?= $escape($billingIssue['url']) ?>"><?= $escape($t($billingIssue['action'])) ?></a></p>
<?php endforeach; ?>
