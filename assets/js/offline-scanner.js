// Offline scanner page (admin/offline_scanner.php). Taps go into the on-device queue (scan-queue.js) and sync
// from there; this file is only the page: recording, the result card, the colour-coded list and filters.
//   green  = synced (saved on the server)
//   yellow = waiting (no connection yet, or being sent)
//   red    = failed: retried automatically; taps the server can never accept wait for "Retry".
(() => {
    const root = document.querySelector('[data-osc]');
    const queue = window.CampusScanQueue;
    if (!root || !queue) return;
    const $ = (selector) => root.querySelector(selector) || document.querySelector(selector);
    const NEVER = Number.MAX_SAFE_INTEGER;
    let filter = 'all';
    let mode = 'auto';
    let lastTapId = null;
    let ready = false;

    const masked = (rfid) => rfid.length <= 3 ? '•••' : rfid.slice(0, 3) + '•'.repeat(Math.min(7, rfid.length - 3));
    const clock = (ms) => new Date(ms).toLocaleTimeString([], { hour: 'numeric', minute: '2-digit', second: '2-digit' });
    const day = (ms) => new Date(ms).toDateString() === new Date().toDateString() ? clock(ms) : new Date(ms).toLocaleDateString([], { month: 'short', day: 'numeric' }) + ' · ' + clock(ms);
    const ago = (ms) => { const seconds = Math.max(0, Math.round((Date.now() - ms) / 1000)); return seconds < 5 ? 'just now' : seconds < 60 ? `${seconds}s ago` : `${Math.round(seconds / 60)} min ago`; };
    const wait = (ms) => ms < 60000 ? `${Math.max(1, Math.round(ms / 1000))}s` : `${Math.round(ms / 60000)}m`;
    const esc = (text) => String(text ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const dotClass = (status) => status === 'synced' ? 'synced' : status === 'failed' ? 'failed' : 'pending';

    const addUnknown = document.querySelector('[data-osc-add-unknown]');
    const resultBox = $('[data-osc-result]');
    const showResult = (state, title, detail, dot) => {
        resultBox.dataset.state = state;
        $('[data-osc-result-title]').textContent = title;
        $('[data-osc-result-detail]').textContent = detail;
        const dotEl = $('[data-osc-result-dot]');
        dotEl.hidden = !dot;
        if (dot) dotEl.className = `osc-dot is-${dot}`;
        resultBox.classList.remove('is-new');
        void resultBox.offsetWidth;
        resultBox.classList.add('is-new');
    };

    const record = async (value) => {
        const reader = $('[data-osc-reader]').value.trim() || 'Main Gate';
        let tap;
        try {
            tap = await queue.record({ rfid: value, mode, reader });
        } catch (error) {
            return showResult('error', 'Not recorded', error.message);
        }
        if (tap.ignored) return showResult('repeat', 'Already recorded', 'The same card was tapped a moment ago.');
        lastTapId = tap.id;
        // An unknown card: offer to add its holder as a temporary user right here (works offline too).
        if (addUnknown) { addUnknown.hidden = tap.state !== 'unknown'; addUnknown.dataset.card = String(value).trim(); }
        const arrow = tap.direction === 'entry' ? 'Entry' : 'Exit';
        if (tap.state === 'flagged') showResult('flagged', `Flagged: ${tap.name || 'reported missing'}`, 'This card was reported missing. Recorded for security review.', 'pending');
        else if (tap.state === 'known') showResult(tap.direction, `${arrow} · ${tap.name}`, `${tap.department ? tap.department + ' · ' : ''}${clock(tap.created)} · saved on this device`, 'pending');
        else showResult('unknown', String(value).trim(), 'Card not on the saved list · saved; the server will check it when it syncs', 'pending');
    };

    const statusText = (row) => {
        if (row.status === 'synced') return `Synced ${day(row.synced_at)}`;
        if (row.status === 'syncing') return 'Sending…';
        if (row.status === 'pending') return navigator.onLine && queue.state.reachable !== false ? (queue.state.signedOut ? 'Waiting · sign in to sync' : 'Sending soon') : 'Waiting for internet';
        if (row.next_try >= NEVER) return `Not accepted: ${row.message}`;
        return `${row.message || 'Failed'} · ${row.next_try <= Date.now() ? 'trying again now' : `trying again in ${wait(row.next_try - Date.now())}`}`;
    };

    let rendering = false;
    const render = async () => {
        if (!ready || rendering) return;
        rendering = true;
        try {
            const [counts, rows, roster] = await Promise.all([queue.counts(), queue.list({ filter }), queue.rosterInfo()]);
            for (const [key, value] of Object.entries(counts)) $(`[data-count="${key}"]`).textContent = value;
            $('[data-osc-summary]').title = `${counts.synced} synced · ${counts.pending} waiting · ${counts.failed} failed`;
            $('[data-osc-empty]').hidden = rows.length > 0;
            $('[data-osc-list]').innerHTML = rows.map((row) => {
                const unknown = row.result === 'unrecognized' || row.local_state === 'unknown';
                const name = row.server_name || row.local_name || (unknown ? 'Unknown card' : 'Card');
                const direction = row.direction || row.local_direction;
                const kind = (row.result || row.local_state) === 'flagged' ? 'Flagged' : direction ? (direction === 'entry' ? 'Entry' : 'Exit') : 'Unrecognized';
                const status = dotClass(row.status);
                const action = row.status === 'failed' ? `<button type="button" class="btn-outline btn-sm" data-osc-retry="${esc(row.id)}">Retry</button>` : '';
                const card = unknown ? `<strong class="scan-card-plain">${esc(row.rfid)}</strong>` : esc(masked(row.rfid));
                return `<li class="osc-row is-${status}${row.status === 'syncing' ? ' is-sending' : ''}">
                    <span class="osc-dot is-${status}" title="${esc(status)}"></span>
                    <span class="osc-row-main"><strong>${esc(name)}</strong><small>${esc(kind)} · ${card} · ${esc(row.reader)}</small></span>
                    <span class="osc-row-side"><time>${esc(day(row.created))}</time><small>${esc(statusText(row))}</small></span>${action}
                </li>`;
            }).join('');

            const last = lastTapId && rows.find((row) => row.id === lastTapId);
            const resultDot = $('[data-osc-result-dot]');
            if (last && !resultDot.hidden) {
                resultDot.className = `osc-dot is-${dotClass(last.status)}`;
                resultDot.title = last.status === 'synced' ? 'Synced' : last.status === 'failed' ? 'Failed, trying again' : 'Waiting to sync';
                const detail = $('[data-osc-result-detail]');
                detail.textContent = detail.textContent.replace(/saved on this device$|synced$/, last.status === 'synced' ? 'synced' : 'saved on this device');
            }

            // Online means the server answered, not only that the browser has a network.
            const online = navigator.onLine && queue.state.reachable !== false;
            const net = $('[data-osc-net]');
            net.dataset.state = !online ? 'offline' : queue.state.signedOut ? 'signedout' : queue.state.syncing ? 'syncing' : 'online';
            net.querySelector('span').textContent = !online ? 'Offline' : queue.state.signedOut ? 'Signed out' : queue.state.syncing ? 'Syncing…' : 'Online';
            const syncButton = $('[data-osc-sync]');
            syncButton.disabled = queue.state.syncing;
            syncButton.classList.toggle('is-busy', queue.state.syncing);
            const waiting = counts.pending + counts.failed;
            const lastSync = queue.state.lastSyncAt ? `Last checked with the server ${ago(queue.state.lastSyncAt)}.` : '';
            const autosync = $('[data-osc-autosync]');
            autosync.dataset.state = !online ? 'offline' : waiting ? 'waiting' : 'ok';
            $('[data-osc-autosync-text]').textContent = !online
                ? `No internet. ${waiting ? `${waiting} tap${waiting === 1 ? ' is' : 's are'} saved here and will` : 'New taps are saved here and'} sync automatically when it's back.`
                : queue.state.signedOut ? 'Signed out: taps are safe here and sync after you sign in again.'
                : waiting ? `Sending ${waiting} tap${waiting === 1 ? '' : 's'} automatically… ${lastSync}`
                : `Everything is synced. Auto-sync is on. ${lastSync}`;
            $('[data-osc-signin]').hidden = !queue.state.signedOut;
            await renderTemporaries();
            $('[data-osc-roster]').textContent = roster.at
                ? `Card list: ${roster.count} cards, updated ${day(roster.at)}. Names show even without internet.`
                : 'Card list not downloaded yet: names will show after the first sync. Taps still save.';
        } finally {
            rendering = false;
        }
    };

    // ---------- temporary users added on this device (offline too) ----------
    const temps = document.querySelector('[data-osc-temps]');
    const tempDialog = document.querySelector('[data-osc-temp-dialog]');
    const tempStatus = (row) => {
        if (row.status === 'synced') return `Synced ${day(row.synced_at)}`;
        if (row.status === 'syncing') return 'Sending…';
        if (row.status === 'pending') return navigator.onLine && queue.state.reachable !== false ? 'Sending soon' : 'Waiting for internet';
        if (row.next_try >= NEVER) return `Not accepted: ${row.message}`;
        return `${row.message || 'Failed'} · trying again soon`;
    };
    const renderTemporaries = async () => {
        if (!temps) return;
        const rows = await queue.listTemporaries();
        temps.hidden = rows.length === 0;
        document.querySelector('[data-osc-temp-list]').innerHTML = rows.map((row) => {
            const status = dotClass(row.status);
            const action = row.status === 'failed' ? `<button type="button" class="btn-outline btn-sm" data-osc-temp-retry="${esc(row.id)}">Retry</button>` : '';
            return `<li class="osc-row is-${status}${row.status === 'syncing' ? ' is-sending' : ''}">
                <span class="osc-dot is-${status}" title="${esc(status)}"></span>
                <span class="osc-row-main"><strong>${esc(row.full_name)}</strong><small>Temporary user · ${esc(row.student_id)} · ${esc(masked(row.rfid))}</small></span>
                <span class="osc-row-side"><time>${esc(day(row.created))}</time><small>${esc(tempStatus(row))}</small></span>${action}
            </li>`;
        }).join('');
    };
    const openTemp = (cardNumber = '') => {
        const form = tempDialog.querySelector('[data-osc-temp-form]');
        form.reset();
        form.elements.rfid.value = cardNumber;
        tempDialog.querySelector('[data-osc-temp-error]').hidden = true;
        tempDialog.showModal();
        (cardNumber ? form.elements.full_name : form.elements.rfid).focus();
    };
    if (tempDialog) {
        const form = tempDialog.querySelector('[data-osc-temp-form]');
        document.querySelector('[data-osc-temp-open]')?.addEventListener('click', () => openTemp());
        addUnknown?.addEventListener('click', () => { openTemp(addUnknown.dataset.card || ''); addUnknown.hidden = true; });
        tempDialog.querySelector('[data-osc-temp-close]').addEventListener('click', () => tempDialog.close());
        // Card readers type the number and press Enter: go on to the name instead of sending the form.
        form.elements.rfid.addEventListener('keydown', (event) => { if (event.key === 'Enter') { event.preventDefault(); form.elements.full_name.focus(); } });
        form.addEventListener('submit', async (event) => {
            event.preventDefault();
            const values = Object.fromEntries(new FormData(form));
            try {
                const added = await queue.addTemporary(values);
                tempDialog.close();
                showResult('entry', `Entry · ${values.full_name.trim()}`, `Temporary user added${added.firstEntry === 'from_tap' ? ' (their last tap counts as the entry)' : ''} · saved on this device`, 'pending');
                card.focus();
            } catch (error) {
                const box = tempDialog.querySelector('[data-osc-temp-error]');
                box.textContent = error.message;
                box.hidden = false;
            }
        });
        document.querySelector('[data-osc-temp-list]').addEventListener('click', (event) => {
            const button = event.target.closest('[data-osc-temp-retry]');
            if (button) queue.retryTemporary(button.dataset.oscTempRetry);
        });
    }

    // ---------- controls ----------
    const card = $('[data-osc-card]');
    $('[data-osc-form]').addEventListener('submit', (event) => {
        event.preventDefault();
        const value = card.value;
        card.value = '';
        if (value.trim()) record(value);
        card.focus();
    });
    document.addEventListener('click', (event) => { if (!event.target.closest('input, button, select, textarea, a')) card.focus(); });
    root.querySelectorAll('[data-osc-mode]').forEach((button) => button.addEventListener('click', () => {
        mode = button.dataset.oscMode;
        root.querySelectorAll('[data-osc-mode]').forEach((other) => other.setAttribute('aria-checked', String(other === button)));
        queue.setMeta('mode', mode);
        card.focus();
    }));
    $('[data-osc-reader]').addEventListener('change', (event) => queue.setMeta('reader', event.target.value.trim() || 'Main Gate'));
    root.querySelectorAll('[data-osc-filter]').forEach((tab) => tab.addEventListener('click', () => {
        filter = tab.dataset.oscFilter;
        root.querySelectorAll('[data-osc-filter]').forEach((other) => other.setAttribute('aria-selected', String(other === tab)));
        render();
    }));
    $('[data-osc-list]').addEventListener('click', (event) => {
        const button = event.target.closest('[data-osc-retry]');
        if (button) queue.retry(button.dataset.oscRetry);
    });
    $('[data-osc-sync]').addEventListener('click', () => queue.sync({ manual: true }).then(() => queue.refreshRoster(true)));
    queue.onChange(render);

    // ---------- start ----------
    (async () => {
        try {
            mode = (await queue.getMeta('mode')) || 'auto';
            root.querySelectorAll('[data-osc-mode]').forEach((button) => button.setAttribute('aria-checked', String(button.dataset.oscMode === mode)));
            $('[data-osc-reader]').value = (await queue.getMeta('reader')) || 'Main Gate';
            ready = true;
            await render();
            queue.startAutoSync();
            setInterval(render, 5000); // keeps "trying again in …" and "last checked" current
        } catch (error) {
            console.error(error);
            showResult('error', "The offline scanner couldn't start", 'Reload the page. If it keeps happening, use the regular RFID Scanner.');
        }
    })();
})();
