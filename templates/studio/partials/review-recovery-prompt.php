<details class="review-feedback review-recovery-prompt" open<?= $recoveryPrompt === null ? '' : ' data-review-recovery-prompt' ?>>
  <summary><?= $escape($t('Was hält dich bei diesem Fall auf?')) ?> <span aria-hidden="true"><?= $escape($t('Schließen')) ?></span></summary>
  <p><?= $escape($t('Du hast denselben Stand mehrfach übersprungen. Ist der Server nicht erreichbar oder kannst du den PoC gerade nicht prüfen? Du kannst den Fall mit Grund zurückstellen. Enter bleibt Überspringen.')) ?></p>
  <a class="review-button lbb-btn lbb-btn--small"<?= $recoveryPrompt === null ? '' : ' href="/findings/'.$escape($recoveryPrompt).'#review-recovery"' ?>><?= $escape($t('Übersprungenen Fall zurückstellen')) ?></a>
</details>
