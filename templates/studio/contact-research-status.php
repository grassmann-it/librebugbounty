<?php if ($researchCase['research_error']): ?>
    <p><?= $escape(\App\Service\ContactResearchError::translate($t, $researchCase['research_error'])) ?></p>
    <?php if ($researchCase['can_research'] && in_array($researchCase['provider'], ['security_txt','hunter','ai_web'], true)
        && ($researchCase['provider'] !== 'hunter' || !$researchCase['hunter_blocked'])): ?>
        <a class="ai-text-link" href="<?= $escape($researchCasePath.'/contact-research?source='.$researchCase['provider'].'#source-options') ?>"><?= $escape($t('Recherche erneut versuchen')) ?></a>
    <?php endif; ?>
    <?php if (!$researchCase['channel']): ?><a class="ai-text-link" href="<?= $escape($researchCasePath) ?>#route-destination"><?= $escape($t('Meldeweg manuell eintragen')) ?></a><?php endif; ?>
<?php endif; ?>
<?php if (\App\Service\ContactLookupRecovery::recoverable($researchCase['hunter_status'] ?? '')): ?>
    <a class="ai-text-link" href="<?= $escape($researchCasePath) ?>/contact-research?source=hunter#hunter-recovery"><?= $escape($t($researchCase['hunter_status'] === 'timed_out'
        ? 'Hunter-Abfrage mit Zeitüberschreitung auflösen' : 'Hunter-Abfrage mit unklarem Ausgang auflösen')) ?></a>
<?php elseif ($researchCase['hunter_blocked']): ?>
    <p><?= $escape($t('Eine Hunter-Abfrage für diese Domain läuft noch.')) ?></p>
<?php endif; ?>
