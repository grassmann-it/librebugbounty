(() => {
    'use strict';

    const connectConfirmation = document.querySelector('[data-connect-subscription]');
    if (connectConfirmation) {
        const modelIds = connectConfirmation.form.elements.namedItem('modelIds');
        const updateConnectConfirmation = () => { connectConfirmation.required = modelIds.value.trim() !== ''; };
        modelIds.addEventListener('input', updateConnectConfirmation);
        updateConnectConfirmation();
    }

    const billing = document.querySelector('[data-model-billing]');
    const budget = document.querySelector('[data-metered-fields]');
    if (billing && budget) {
        const form = billing.form;
        const meteredText = form.querySelectorAll('[data-billing-metered]');
        const subscriptionText = form.querySelectorAll('[data-billing-subscription]');
        const required = form.querySelectorAll('[data-metered-required]');
        const updateBilling = () => {
            const subscription = billing.value === 'subscription';
            budget.hidden = budget.disabled = subscription;
            meteredText.forEach(element => { element.hidden = subscription; });
            subscriptionText.forEach(element => { element.hidden = !subscription; });
            required.forEach(field => { field.required = !subscription; });
        };
        billing.addEventListener('change', updateBilling);
        updateBilling();
    }

    const filter = document.querySelector('[data-ai-model-filter]');
    if (!filter) return;

    const search = filter.querySelector('input');
    const status = filter.querySelector('[data-ai-model-count]');
    const select = document.getElementById('ai-model');
    const [placeholder, ...models] = select.options;

    const update = () => {
        const query = search.value.trim().toLowerCase();
        const matches = models.filter(option => option.value.toLowerCase().includes(query));
        const previous = select.value;
        select.replaceChildren(placeholder, ...matches);
        select.value = matches.some(option => option.value === previous) ? previous : '';
        status.textContent = query ? status.dataset.aiModelCount + ' · ' + matches.length : '';
    };

    search.addEventListener('input', update);
    filter.hidden = false;
    update();
})();
