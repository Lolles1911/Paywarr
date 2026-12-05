(() => {
    const grid = document.querySelector('[data-stats-widgets]');
    if (!grid) return;

    const toolbar = grid.previousElementSibling;
    const toggle = toolbar.querySelector('[data-edit-widgets]');
    const reset = toolbar.querySelector('[data-reset-widgets]');
    const storageKey = 'paywarr:stats-widgets:v1:' + grid.dataset.statsWidgets;
    const cards = new Map(Array.from(grid.children, card => [card.dataset.widget, card]));
    let dragging = null;

    function applySize(card, value) {
        const size = ['small', 'wide', 'full'].includes(value) ? value : 'small';
        card.dataset.widgetSize = size;
        card.querySelector('select').value = size;
    }

    function save() {
        const layout = Array.from(grid.children, card => [card.dataset.widget, card.dataset.widgetSize]);
        try {
            localStorage.setItem(storageKey, JSON.stringify(layout));
        } catch {
            // Moving and sizing still work for the current page.
        }
    }

    function setEditing(editing) {
        toggle.setAttribute('aria-pressed', String(editing));
        reset.hidden = !editing;
        for (const card of cards.values()) {
            card.querySelector('[data-widget-controls]').hidden = !editing;
        }
    }

    try {
        const saved = JSON.parse(localStorage.getItem(storageKey) || 'null');
        if (Array.isArray(saved)) {
            for (const entry of saved) {
                if (!Array.isArray(entry) || !cards.has(entry[0])) continue;
                const card = cards.get(entry[0]);
                applySize(card, entry[1]);
                grid.append(card);
            }
        }
    } catch {
        // Ignore invalid or unavailable storage.
    }

    toolbar.hidden = false;
    toggle.addEventListener('click', () => setEditing(toggle.getAttribute('aria-pressed') !== 'true'));
    reset.addEventListener('click', () => {
        for (const card of cards.values()) {
            applySize(card, 'small');
            grid.append(card);
        }
        save();
    });

    grid.addEventListener('change', event => {
        const card = event.target.closest('[data-widget]');
        if (card && event.target.matches('select')) {
            applySize(card, event.target.value);
            save();
        }
    });
    grid.addEventListener('click', event => {
        const button = event.target.closest('[data-move-widget]');
        if (!button) return;
        const card = button.closest('[data-widget]');
        if (button.dataset.moveWidget === 'earlier' && card.previousElementSibling) {
            card.previousElementSibling.before(card);
        } else if (button.dataset.moveWidget === 'later' && card.nextElementSibling) {
            card.nextElementSibling.after(card);
        }
        button.focus();
        save();
    });

    grid.addEventListener('dragstart', event => {
        if (!event.target.matches('[data-drag-widget]')) return;
        dragging = event.target.closest('[data-widget]');
        event.dataTransfer.setData('text/plain', dragging.dataset.widget);
        event.dataTransfer.effectAllowed = 'move';
    });
    grid.addEventListener('dragover', event => {
        if (dragging && event.target.closest('[data-widget]')) event.preventDefault();
    });
    grid.addEventListener('drop', event => {
        const target = event.target.closest('[data-widget]');
        if (!target || !dragging || target === dragging) return;
        event.preventDefault();
        if (dragging.compareDocumentPosition(target) & Node.DOCUMENT_POSITION_FOLLOWING) {
            target.after(dragging);
        } else {
            target.before(dragging);
        }
        save();
    });
    grid.addEventListener('dragend', () => { dragging = null; });
})();
