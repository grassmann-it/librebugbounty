(() => {
    const mounted = new WeakSet();

    function mount(board) {
        const form = board.querySelector('[data-board-form]');
        if (!form || mounted.has(board)) return;
        mounted.add(board);

        const action = form.elements.action;
        const mode = form.elements.mode;
        const profile = form.elements.profile;
        const all = form.querySelector('[data-select-page]');
        const cards = Array.from(form.querySelectorAll('input[name="ids[]"]'));
        const hunter = form.elements.hunter_consent;
        const web = form.elements.web_consent;
        const live = form.elements.live;
        const selectedList = form.querySelector('[data-selected-cases]');
        const startButton = form.querySelector('[data-start-batch]');
        const costFormat = new Intl.NumberFormat(board.lang, {minimumFractionDigits: 6, maximumFractionDigits: 6});
        const limit = 25;

        function eligible(card) {
            switch (action.value) {
                case 'batch_research': return (mode.value === 'hunter' ? card.dataset.hunter : card.dataset.research) === '1';
                case 'batch_drafts': return card.dataset.draft === '1' && Boolean(profile);
                case 'batch_prepare': return Boolean(profile);
                case 'batch_rules': return true;
                default: return false;
            }
        }

        function setFields(fields, enabled) {
            fields.disabled = !enabled;
            fields.hidden = !enabled;
        }

        function renderSelection(selected) {
            const entries = document.createDocumentFragment();
            for (const card of selected) {
                const item = document.createElement('li');
                const link = document.createElement('a');
                link.href = '#case-' + card.value;
                link.textContent = card.dataset.host;
                item.append(link);

                const context = document.createElement('small');
                context.textContent = '#' + card.value.slice(-8);
                if (action.value === 'batch_prepare') {
                    context.textContent += ' · ' + (card.dataset.research === '1' ? selectedList.dataset.withLookup : selectedList.dataset.skipLookup);
                }
                if (action.value === 'batch_drafts' || action.value === 'batch_prepare') {
                    context.textContent += ' · ' + (card.dataset.recipient || selectedList.dataset.noRecipient);
                }
                item.append(context);
                entries.append(item);
            }
            selectedList.replaceChildren(entries);
        }

        function sync() {
            const preparing = action.value === 'batch_prepare';
            const research = action.value === 'batch_research' || preparing;
            const drafting = action.value === 'batch_drafts' || preparing;
            const rules = action.value === 'batch_rules';
            const writer = profile?.selectedOptions[0];
            for (const researchOnly of mode.querySelectorAll('option[value="hunter"],option[value="web_fallback"]')) {
                if (preparing && mode.value === researchOnly.value) mode.value = 'security';
                researchOnly.disabled = preparing;
                researchOnly.hidden = preparing;
            }
            const useHunter = research && ['hunter','fallback'].includes(mode.value);
            const useWeb = research && mode.value === 'web_fallback';
            const useLive = drafting && writer?.dataset.live === '1';
            const available = cards.filter(eligible);
            for (const card of cards) {
                if (!eligible(card)) card.checked = false;
            }
            const selected = available.filter(card => card.checked);
            const atLimit = selected.length >= limit;
            const hasSelection = selected.length > 0;
            for (const card of cards) {
                const canSelect = eligible(card);
                card.disabled = !canSelect || (atLimit && !card.checked);
                card.closest('label').hidden = !canSelect;
                card.closest('.contact-board-card').querySelector('[data-case-fields]').disabled = !card.checked;
            }

            board.toggleAttribute('data-edited', Boolean(action.value));
            form.querySelectorAll('[data-mode-fields]').forEach(fields => {
                setFields(fields, fields.dataset.modeFields.split(' ').includes(action.value));
            });
            form.querySelector('[data-select-tools]').hidden = !action.value;
            form.querySelector('[data-eligible-count]').textContent = available.length;
            form.querySelectorAll('[data-selection-count]').forEach(count => { count.textContent = selected.length; });
            all.disabled = !available.length;
            all.checked = hasSelection && selected.length === Math.min(available.length, limit);
            all.indeterminate = hasSelection && !all.checked;
            form.querySelector('[data-selection-link]').hidden = !hasSelection;
            form.querySelector('.contact-batch-review').hidden = !hasSelection;
            form.querySelector('[data-security-note]').hidden = !research || useHunter || useWeb || preparing;
            form.querySelector('[data-prepare-note]').hidden = !preparing;
            form.querySelector('[data-rules-note]').hidden = !rules;
            form.querySelector('[data-fallback-note]').hidden = mode.value !== 'fallback';
            form.querySelector('[data-hunter-note]').hidden = mode.value !== 'hunter';
            setFields(form.querySelector('[data-approval="hunter"]'), hasSelection && useHunter);
            if (web) {
                setFields(form.querySelector('[data-approval="web"]'), hasSelection && useWeb);
                const total = form.querySelector('[data-web-search-total]');
                total.textContent = ' · ' + (board.lang === 'de' ? 'Stapel maximal ' : 'Batch maximum ') + (selected.length * Number(total.dataset.callsPerCase));
            }
            setFields(form.querySelector('[data-approval="writer"]'), hasSelection && useLive);
            form.querySelector('[data-total-cost]').textContent = useLive
                ? costFormat.format(Number(writer.dataset.estimate) * selected.length / 1000000) + ' USD' : '';
            if (action.value) startButton.textContent = action.selectedOptions[0].dataset.submit;
            startButton.disabled = !hasSelection || (useHunter && !hunter.checked)
                || (useWeb && !web?.checked)
                || (drafting && (!writer?.value || writer.disabled)) || (useLive && !live.checked);
            renderSelection(selected);
        }

        function clearApprovals() {
            hunter.checked = false;
            if (web) web.checked = false;
            live.checked = false;
        }

        form.addEventListener('change', event => {
            if (event.target !== hunter && event.target !== web && event.target !== live) clearApprovals();
            if (event.target === all) {
                cards.filter(eligible).forEach((card, index) => { card.checked = all.checked && index < limit; });
            }
            if (event.target === action) {
                cards.forEach(card => { card.checked = false; });
            }
            sync();
        });
        form.addEventListener('submit', event => {
            sync();
            if (startButton.disabled) event.preventDefault();
        });

        clearApprovals();
        sync();
        form.querySelector('[data-board-tools]').hidden = false;
    }

    function mountBoards() {
        document.querySelectorAll('[data-contact-board]').forEach(mount);
    }
    mountBoards();
    document.addEventListener('contact-board:refresh', mountBoards);
})();
