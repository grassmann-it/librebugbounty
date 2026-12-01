for (const form of document.querySelectorAll('[data-model-plan]')) {
    const confirmation = form.elements.namedItem('confirmSubscription');
    for (const button of form.querySelectorAll('button[name="mode"]')) {
        button.addEventListener('click', () => {
            confirmation.required = button.value === 'included';
        });
    }
}
