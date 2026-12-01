for (const form of document.querySelectorAll('[data-round-estimate]')) {
    const de = document.documentElement.lang === 'de';
    const update = () => {
        const writers = Array.from(form.querySelectorAll('[name="writers[]"]:checked:not(:disabled)'));
        const reviewer = form.elements.reviewer.selectedOptions[0];
        const revision = form.elements.revise;
        revision.disabled = !reviewer.value;
        if (revision.disabled) revision.checked = false;
        form.querySelector('button[type="submit"], button:not([type])').disabled = writers.length === 0;
        if (!writers.length) {
            form.querySelector('output').textContent = de ? 'Wähle mindestens einen einsatzbereiten Writer.' : 'Select at least one available writer.';
            return;
        }
        const writing = writers.reduce((total, input) => total + Number(input.dataset.cost), 0);
        const total = writing * (revision.checked ? 2 : 1) + writers.length * Number(reviewer.dataset.cost || 0);
        form.querySelector('output').textContent = (de ? 'Erstversuche zusammen' : 'Combined initial attempts') + ' · ' + (total / 1000000).toFixed(6) + ' USD';
    };
    form.addEventListener('change', update);
    update();
}
for (const consent of document.querySelectorAll('.report-rounds input[name="live"]')) {
    const form = consent.form;
    const updateConsent = () => {
        const required = Boolean(form.querySelector('[data-live="1"]:checked:not(:disabled)'));
        if (!required) consent.checked = false;
        consent.required = required;
    };
    form.addEventListener('change', (event) => {
        if (event.target === consent) return;
        consent.checked = false;
        updateConsent();
    });
    window.addEventListener('pageshow', updateConsent);
    updateConsent();
}
