(() => {
    let results = document.querySelector('[data-research-results]');
    if (!results) return;

    let editing = false;
    document.addEventListener('input', event => {
        if (results.contains(event.target)) editing = true;
    });

    async function refresh() {
        if (results.dataset.pending !== '1' || editing) return;
        if (!document.hidden && !results.contains(document.activeElement) && !results.querySelector('details[open]')) {
            try {
                const response = await fetch(results.dataset.refreshUrl, {credentials: 'same-origin', cache: 'no-store'});
                if (response.ok) {
                    const next = new DOMParser().parseFromString(await response.text(), 'text/html').querySelector('[data-research-results]');
                    if (next && !editing && !results.contains(document.activeElement)) {
                        results.replaceWith(next);
                        results = next;
                        document.dispatchEvent(new Event('contact-research:updated'));
                        const button = document.querySelector('[data-lookup-form] button');
                        if (button) button.disabled = next.dataset.pending === '1' || next.dataset.sourceReady !== '1';
                    }
                }
            } catch { /* A normal refresh link remains available. */ }
        }
        if (results.dataset.pending === '1' && !editing) setTimeout(refresh, 5000);
    }
    if (results.dataset.pending === '1') setTimeout(refresh, 5000);
})();
