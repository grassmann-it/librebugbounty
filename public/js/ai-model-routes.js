const catalogFilter = document.querySelector('[data-catalog-filter]');
const catalogResults = document.querySelector('[data-catalog-results]');
const catalogLoading = document.querySelector('[data-catalog-loading]');
const catalogError = document.querySelector('[data-catalog-error]');
if (catalogFilter && catalogResults && catalogLoading && catalogError) {
    const search = catalogFilter.querySelector('[name="q"]');
    const subscription = catalogFilter.querySelector('[name="subscription"]');
    let timer;
    let pending;

    function setLoading(loading) {
        catalogResults.setAttribute('aria-busy', String(loading));
        catalogLoading.hidden = !loading;
        catalogLoading.textContent = loading ? catalogLoading.dataset.catalogLoading : '';
    }

    function updateCatalog() {
        clearTimeout(timer);
        pending?.abort();
        pending = null;
        catalogError.hidden = true;
        setLoading(true);
        timer = setTimeout(async () => {
            const request = new AbortController();
            pending = request;
            const url = new URL(catalogFilter.action, window.location.href);
            const params = new URLSearchParams(window.location.search);
            const query = search.value.trim();
            if (query) params.set('q', query);
            else params.delete('q');
            if (subscription.checked) params.set('subscription', subscription.value);
            else params.delete('subscription');
            params.delete('page');
            url.search = params.toString();

            try {
                const response = await fetch(url, {signal: request.signal});
                if (!response.ok) throw new Error('Catalog request failed');
                const page = new DOMParser().parseFromString(await response.text(), 'text/html');
                const updated = page.querySelector('[data-catalog-results]');
                if (!updated) throw new Error('Catalog results missing');
                if (!request.signal.aborted) {
                    catalogResults.replaceChildren(...updated.childNodes);
                    history.replaceState(history.state, '', url);
                }
            } catch {
                if (!request.signal.aborted) catalogError.hidden = false;
            } finally {
                if (pending === request) {
                    pending = null;
                    setLoading(false);
                }
            }
        }, 250);
    }

    search.addEventListener('input', updateCatalog);
    subscription.addEventListener('change', updateCatalog);
}
