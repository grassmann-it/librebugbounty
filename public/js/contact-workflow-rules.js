const ruleEditor = document.querySelector('[data-workflow-rule]');
if (ruleEditor) {
    const writer = ruleEditor.querySelector('[data-rule-writer]');
    const consent = ruleEditor.querySelector('[data-rule-consent]');
    const preview = ruleEditor.querySelector('[data-rule-preview]');
    const fields = ruleEditor.elements;

    // Staged rules have no action field and no writer/consent block; only the
    // legacy action editor toggles those controls.
    function update() {
        if (!fields.action || !writer) return;
        const draft = ['draft', 'prepare'].includes(fields.action.value);
        writer.hidden = !draft;
        fields.profile.disabled = !draft;
        fields.language.disabled = !draft;
        fields.profile.required = draft;
        if (!consent) return;
        const live = draft && fields.profile.selectedOptions[0]?.dataset.live === '1';
        consent.hidden = !live;
        fields.live.disabled = !live;
        fields.live.required = live;
    }

    ruleEditor.addEventListener('input', event => {
        if (fields.live && event.target !== fields.live) fields.live.checked = false;
        // A preview describes the filters it was computed for; hide it once they change.
        if (preview && ['component', 'tld', 'trigger'].includes(event.target.name)) preview.hidden = true;
        update();
    });
    update();
}
