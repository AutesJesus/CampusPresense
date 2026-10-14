// Notification bell for the admin and user portals. The page renders only the badge; the list is
// fetched when the bell opens, actions update in place, and the badge refreshes once a minute.
(() => {
    const root = document.querySelector('[data-bell]');
    if (!root || root.dataset.ready) return;
    root.dataset.ready = '1';

    const isAdmin = root.dataset.portal === 'admin';
    const panelUrl = root.dataset.panelUrl;
    const actionUrl = root.dataset.actionUrl;
    const trigger = root.querySelector('[data-bell-trigger]');
    const panel = root.querySelector('[data-bell-panel]');
    const list = root.querySelector('[data-bell-list]');
    const badge = root.querySelector('[data-bell-badge]');
    const chip = root.querySelector('[data-bell-chip]');
    const clearButton = root.querySelector('[data-bell-clear]');
    const readAllButton = root.querySelector('[data-bell-read-all]'); // user portal only
    const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
    let loadedAt = 0;
    let filter = 'all';
    let count = Number(badge.textContent.replace('+', '')) || 0;
    let loading = null;

    function setCount(next, counts) {
        count = Math.max(0, Number(next) || 0);
        const label = count > 99 ? '99+' : String(count);
        badge.textContent = label;
        badge.hidden = count === 0;
        chip.textContent = isAdmin ? label : `${label} new`;
        chip.hidden = count === 0;
        if (isAdmin) clearButton.hidden = count === 0;
        if (readAllButton) readAllButton.hidden = count === 0;
        trigger.setAttribute('aria-label', count ? `Notifications, ${count} ${isAdmin ? 'need attention' : 'unread'}` : 'Notifications');
        if (counts) {
            const filterCounts = { all: counts.total, reports: counts.reports, scans: counts.scans, roles: counts.roles };
            root.querySelectorAll('[data-bell-filter-count]').forEach((node) => {
                const value = filterCounts[node.dataset.bellFilterCount] || 0;
                node.textContent = value ? String(value) : '';
            });
        }
    }

    // User portal: "Clear all" shows whenever the list has notifications, read or not.
    function syncClear() {
        if (!isAdmin) clearButton.hidden = !list.querySelector('[data-bell-item]');
    }
    // Drop "New" / "Earlier" headings that no longer have notifications under them.
    function tidySections() {
        list.querySelectorAll('.bell-section').forEach((heading) => {
            const next = heading.nextElementSibling;
            if (!next || !next.matches('[data-bell-item]')) heading.remove();
        });
    }

    function applyFilter() {
        let visible = 0;
        list.querySelectorAll('[data-bell-item]').forEach((item) => {
            const show = filter === 'all' || item.dataset.group === filter;
            item.hidden = !show;
            if (show) visible++;
        });
        let note = list.querySelector('.bell-filter-empty');
        if (!visible && list.querySelector('[data-bell-item]')) {
            if (!note) {
                note = document.createElement('p');
                note.className = 'bell-filter-empty';
                list.appendChild(note);
            }
            note.textContent = 'Nothing in this category right now.';
        } else if (note) note.remove();
    }

    async function load(force = false) {
        if (!force && loadedAt && Date.now() - loadedAt < 20000) return;
        if (loading) return loading;
        list.setAttribute('aria-busy', 'true');
        loading = (async () => {
            try {
                const response = await fetch(panelUrl, { credentials: 'same-origin', headers: { Accept: 'application/json' }, cache: 'no-store' });
                if (!response.ok) throw new Error(String(response.status));
                const data = await response.json();
                list.innerHTML = data.html;
                setCount(data.count, data.counts);
                applyFilter();
                syncClear();
                loadedAt = Date.now();
            } catch (_) {
                list.innerHTML = '<p class="bell-error">Couldn\'t load notifications. <button type="button" data-bell-retry>Try again</button></p>';
            } finally {
                list.setAttribute('aria-busy', 'false');
                loading = null;
            }
        })();
        return loading;
    }

    async function post(fields) {
        const body = new FormData();
        body.set('_csrf', csrf);
        Object.entries(fields).forEach(([key, value]) => body.set(key, value));
        const response = await fetch(actionUrl, { method: 'POST', body, credentials: 'same-origin', headers: { Accept: 'application/json' } });
        if (!response.ok) throw new Error(String(response.status));
        return response.json();
    }

    function setOpen(open) {
        panel.hidden = !open;
        trigger.setAttribute('aria-expanded', String(open));
        root.classList.toggle('is-open', open);
        if (open) load();
    }
    trigger.addEventListener('click', () => setOpen(panel.hidden));
    root.querySelector('[data-bell-close]').addEventListener('click', () => { setOpen(false); trigger.focus(); });
    document.addEventListener('click', (event) => { if (!panel.hidden && !root.contains(event.target)) setOpen(false); });
    document.addEventListener('keydown', (event) => { if (event.key === 'Escape' && !panel.hidden) { setOpen(false); trigger.focus(); } });

    root.querySelectorAll('[data-bell-filter]').forEach((button) => button.addEventListener('click', () => {
        filter = button.dataset.bellFilter;
        root.querySelectorAll('[data-bell-filter]').forEach((other) => {
            other.classList.toggle('is-active', other === button);
            other.setAttribute('aria-pressed', String(other === button));
        });
        applyFilter();
    }));

    list.addEventListener('click', async (event) => {
        if (event.target.closest('[data-bell-retry]')) { load(true); return; }
        const action = event.target.closest('[data-bell-dismiss], [data-bell-read], [data-bell-delete]');
        if (!action) return;
        event.preventDefault();
        const item = action.closest('[data-bell-item]');
        // Admin "dismiss" and user "remove" both take the item out of the list.
        const removing = action.hasAttribute('data-bell-dismiss') || action.hasAttribute('data-bell-delete');
        item.classList.add(removing ? 'is-leaving' : 'is-reading');
        try {
            const result = action.hasAttribute('data-bell-dismiss')
                ? await post({ action: 'dismiss', notification_type: item.dataset.type, entity_id: item.dataset.id })
                : await post({ action: action.hasAttribute('data-bell-delete') ? 'delete' : 'mark_read', id: item.dataset.id });
            if (removing) {
                const finish = () => {
                    if (!item.isConnected) return;
                    item.remove();
                    tidySections();
                    if (!list.querySelector('[data-bell-item]')) load(true); else { applyFilter(); syncClear(); }
                };
                item.addEventListener('transitionend', finish, { once: true });
                setTimeout(finish, 400);
            } else {
                item.classList.remove('is-unread', 'is-reading');
                action.remove();
            }
            setCount(result.count, result.counts);
            if (result.counts) loadedAt = 0;
        } catch (_) {
            item.classList.remove('is-leaving', 'is-reading');
        }
    });

    // Users delete their notifications with "Clear all", so it asks for a second click first.
    let clearTimer = null;
    const resetClear = () => { clearTimeout(clearTimer); clearButton.textContent = 'Clear all'; delete clearButton.dataset.armed; };
    clearButton.addEventListener('click', async () => {
        if (!isAdmin && !clearButton.dataset.armed) {
            clearButton.dataset.armed = '1';
            clearButton.textContent = 'Clear all?';
            clearTimer = setTimeout(resetClear, 3500);
            return;
        }
        resetClear();
        clearButton.disabled = true;
        try {
            const result = await post({ action: 'clear_all' });
            setCount(result.count, result.counts);
            await load(true);
        } finally {
            clearButton.disabled = false;
        }
    });
    if (readAllButton) readAllButton.addEventListener('click', async () => {
        readAllButton.disabled = true;
        try {
            const result = await post({ action: 'mark_all_read' });
            setCount(result.count);
            await load(true);
        } finally {
            readAllButton.disabled = false;
        }
    });

    // Counts pushed by other scripts: a swapped-in page (ajax-forms.js) or the user live updates.
    document.addEventListener('campus:bell-count', (event) => {
        const next = Number(event.detail?.count) || 0;
        const grew = next > count;
        setCount(next);
        loadedAt = 0; // the list is out of date; fetch it fresh next time the bell opens
        if (grew && !panel.hidden) load(true);
    });

    // Keep the badge current without reloading the page. User pages get this from live-updates.js.
    if (isAdmin) setInterval(async () => {
        if (document.hidden) return;
        try {
            const response = await fetch(`${panelUrl}?count_only=1`, { credentials: 'same-origin', headers: { Accept: 'application/json' }, cache: 'no-store' });
            if (!response.ok) return;
            const data = await response.json();
            const grew = data.count > count;
            setCount(data.count, data.counts);
            if (grew) { loadedAt = 0; if (!panel.hidden) load(true); }
        } catch (_) { /* Try again next minute. */ }
    }, 60000);
})();
