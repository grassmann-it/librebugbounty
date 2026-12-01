const promptEditor = document.querySelector('[data-prompt-editor]');
if (promptEditor) {
    const textarea = promptEditor.querySelector('textarea[name="prompt"]');
    const counter = promptEditor.querySelector('[data-prompt-count]');
    const original = textarea.defaultValue;
    let submitting = false;
    promptEditor.addEventListener('submit', () => { submitting = true; });
    window.addEventListener('pageshow', () => { submitting = false; update(); });
    window.addEventListener('beforeunload', (event) => {
        if (!submitting && textarea.value !== original) {
            event.preventDefault();
            event.returnValue = '';
        }
    });
    const update = () => {
        counter.textContent = counter.dataset.label.replace('{count}', textarea.value.length).replace('{max}', textarea.maxLength);
        const custom = textarea.value.replace(/^[ \t\n\r\0\v]+|[ \t\n\r\0\v]+$/g, '');
        for (const preview of document.querySelectorAll('[data-effective-prompt]')) {
            preview.textContent = preview.dataset.base + (custom ? preview.dataset.separator + custom : '');
        }
    };
    promptEditor.addEventListener('input', update);
    for (const button of promptEditor.querySelectorAll('[data-style-example]')) {
        button.addEventListener('click', () => {
            if (textarea.value !== '' && !window.confirm(promptEditor.dataset.confirmReplace)) return;
            textarea.value = button.dataset.styleExample;
            update();
            textarea.focus();
        });
    }
    update();
}
