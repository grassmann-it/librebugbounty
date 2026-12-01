(() => {
    const list = document.querySelector('[data-contact-work-items], [data-board-panel]');
    if (!list) return;
    const boardPanel = list.hasAttribute('data-board-panel');
    const changed = new WeakSet();

    function updateForm(form) {
        const route = form.elements.contact_index?.selectedOptions[0];
        const portal = route?.dataset.channel === 'web';
        const writer = form.elements.profile;
        if (!writer) {
            const useDraft = form.querySelector('[value="use_draft"]');
            if (useDraft) useDraft.hidden = portal;
            return;
        }
        form.querySelector('[data-writer-fields]').hidden = portal;
        form.querySelector('[value="draft"]').hidden = portal;
        writer.disabled = portal;
        const consent = form.querySelector('[data-live-consent]');
        if (consent) {
            const live = !portal && writer.selectedOptions[0]?.dataset.live === '1';
            consent.hidden = !live;
            form.elements.live.disabled = !live;
            form.elements.live.required = live;
        }
    }
    list.querySelectorAll('[data-handoff]').forEach(updateForm);
    list.addEventListener('change', event => {
        const form = event.target.form;
        if (!form) return;
        changed.add(form);
        if (form.matches('[data-handoff]')) {
            if (event.target !== form.elements.live && form.elements.live) form.elements.live.checked = false;
            updateForm(form);
        }
    });

    function editing(row) {
        return row.contains(document.activeElement) || row.querySelector('details[open]') ||
            Array.from(row.querySelectorAll('form')).some(form => changed.has(form));
    }

    async function refresh() {
        try {
            if (document.hidden) return;
            const response = await fetch(list.dataset.refreshUrl, {cache:'no-store', redirect:'error'});
            if (!response.ok) return;
            const content = document.createElement('template');
            content.innerHTML = await response.text();
            if (document.hidden) return;
            if (boardPanel) {
                const board = list.querySelector('[data-contact-board]');
                const next = content.content.querySelector('[data-contact-board]');
                if (board && next && !board.matches('[data-edited]') && !board.contains(document.activeElement) && !board.querySelector('details[open]')) {
                    board.replaceWith(next);
                    document.dispatchEvent(new Event('contact-board:refresh'));
                }
                const activity = list.querySelector('.contact-worker-activity');
                const freshActivity = content.content.querySelector('.contact-worker-activity');
                if (activity && freshActivity && !activity.contains(document.activeElement)) activity.replaceWith(freshActivity);
                return;
            }
            content.content.querySelectorAll('[data-handoff]').forEach(updateForm);
            const rows = Array.from(list.querySelectorAll('.contact-work-row'));
            if (!rows.some(editing) && !list.contains(document.activeElement)) {
                list.replaceChildren(content.content);
            } else {
                // Retain the user's actual controls and focus. Other cases and worker activity stay live.
                for (const row of rows) {
                    const updated = content.content.getElementById(row.id);
                    if (updated && !editing(row)) row.replaceWith(updated);
                }
                const activity = list.querySelector('.contact-worker-activity');
                const updated = content.content.querySelector('.contact-worker-activity');
                if (activity && updated && !activity.contains(document.activeElement)) activity.replaceWith(updated);
            }
        } catch {
            // Keep the last readable list if the connection is interrupted.
        } finally {
            window.setTimeout(refresh, 6000);
        }
    }
    window.setTimeout(refresh, 6000);
})();
