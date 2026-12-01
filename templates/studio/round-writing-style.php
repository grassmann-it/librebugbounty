<?php if (!empty($styleChoices)): ?>
<details class="ai-writing-style">
    <summary><?= $tr('Persönlichen Schreibstil mitgeben', 'Include a personal writing style') ?></summary>
    <label><?= $tr('Schreibprofil für diesen Auftrag', 'Writing profile for this request') ?>
        <select name="writingStyle">
            <option value=""><?= $tr('Ohne persönlichen Stil', 'Without a personal style') ?></option>
            <?php foreach ($styleChoices as $styleChoice): ?>
                <option value="<?= $escape($styleChoice['id']) ?>"><?= $escape($styleChoice['name']) ?></option>
            <?php endforeach; ?>
        </select>
    </label>
    <p><?= $tr('Beim Start erhalten die gewählten Modelle die Stilvorgaben und passende Auszüge aus dem gewählten Profil.', 'When you start, the selected models receive writing guidance and relevant excerpts from the selected profile.') ?></p>
</details>
<?php endif; ?>
