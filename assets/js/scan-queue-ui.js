// Offline scanning on the regular portal pages (RFID Scanner, Scan History's background capture).
// - Every scan form ([data-scan-queue-form]) gets a fresh tap ID before it's sent, so a tap is never saved twice.
// - With no connection, or when the server can't be reached, the tap goes into the on-device queue
//   (scan-queue.js) instead, and syncs later.
// - Scan lists show a dot for each scan: green = in the database, yellow = waiting on this device,
//   red = failed (retrying). Taps still on this device are listed on top of the server's list.
(() => {
    if (window.campusScanQueueUi) return;
    window.campusScanQueueUi = true;
    const queue = window.CampusScanQueue;
    if (!queue) return;
    const pending = new Map();
    const esc = (text) => String(text ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const masked = (rfid) => rfid.length <= 3 ? '•••' : rfid.slice(0, 3) + '•'.repeat(Math.min(7, rfid.length - 3));
    const clock = (ms) => new Date(ms).toLocaleTimeString([], { hour: 'numeric', minute: '2-digit', second: '2-digit' });
    const dotClass = (status) => status === 'synced' ? 'synced' : status === 'failed' ? 'failed' : 'pending';
    const dotTitle = (row) => row.status === 'synced' ? 'Synced to the database'
        : row.status === 'failed' ? `Failed: ${row.message || 'not saved'}. Trying again.` : navigator.onLine ? 'Waiting to sync' : 'Waiting for internet';
    const kindOf = (row) => {
        const direction = row.direction || row.local_direction;
        if ((row.result || row.local_state) === 'flagged') return ['Flagged', 'scan-badge-error'];
        if ((row.result || row.local_state) === 'unknown' || row.result === 'unrecognized' || !direction) return ['Unknown', 'scan-badge-warn'];
        return [direction === 'entry' ? 'Entry' : 'Exit', 'scan-badge-' + direction];
    };

    // ---------- sending a tap ----------
    document.addEventListener('submit', (event) => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement) || !form.matches('[data-scan-queue-form]')) return;
        const rfid = (form.elements.rfid_number?.value || '').trim();
        if (!rfid) return;
        let idInput = form.querySelector('input[name="client_uuid"]');
        if (!idInput) {
            idInput = Object.assign(document.createElement('input'), { type: 'hidden', name: 'client_uuid' });
            form.appendChild(idInput);
        }
        idInput.value = queue.newId();
        const directionMode = form.elements.direction_mode?.value || 'auto';
        const tap = { id: idInput.value, rfid, mode: directionMode === 'auto' ? 'auto' : (form.elements.direction?.value === 'exit' ? 'exit' : 'entry'), reader: form.elements.reader_location?.value || 'Main Gate' };
        if (!navigator.onLine) {
            event.preventDefault();
            event.stopImmediatePropagation();
            saveOnDevice(form, tap);
            return;
        }
        pending.set(form, tap);
    }, true);

    document.addEventListener('campus:ajax-form-complete', (event) => {
        const form = event.detail?.form;
        const tap = form && pending.get(form);
        if (!tap) return;
        pending.delete(form);
        if (event.detail.succeeded) { render(); return; }
        // The server couldn't take it right now: keep the tap on this device (same ID, so never saved twice).
        form.querySelector('[data-ajax-error]')?.remove();
        saveOnDevice(form, tap);
    });

    const saveOnDevice = async (form, tap) => {
        const input = form.elements.rfid_number;
        if (input) input.value = '';
        let saved;
        try {
            saved = await queue.record(tap);
        } catch (error) {
            return note(form, 'failed', 'Not recorded', error.message);
        }
        if (saved.ignored && !saved.id) return note(form, 'pending', 'Already recorded', 'The same card was tapped a moment ago.');
        const who = saved.state === 'known' ? `${saved.direction === 'entry' ? 'Entry' : 'Exit'} · ${saved.name}` : saved.state === 'flagged' ? `Flagged · ${saved.name || 'reported missing'}` : `Unknown card ${tap.rfid}`;
        note(form, 'pending', `Saved on this device: ${who}`, navigator.onLine ? "The server didn't answer. It will sync by itself." : "You're offline. It will sync when the connection is back.");
        if (input) input.focus({ preventScroll: true });
        // The scanner page shows "Recording…" while it waits for the server: that wait is over.
        const stationStatus = form.closest('[data-station]')?.querySelector('[data-station-status]');
        if (stationStatus) { stationStatus.dataset.state = 'ready'; stationStatus.innerHTML = '<i></i>Ready to scan'; }
        render();
    };

    const note = (form, status, title, text) => {
        let box = form.parentElement.querySelector(':scope > [data-scan-offline-note]');
        if (!box) {
            box = document.createElement('div');
            box.className = 'scan-offline-note';
            box.setAttribute('data-scan-offline-note', '');
            box.setAttribute('role', 'status');
            form.insertAdjacentElement('afterend', box);
        }
        box.innerHTML = `<span class="sync-dot is-${status}" aria-hidden="true"></span><div><strong>${esc(title)}</strong><small>${esc(text)}</small></div>`;
        box.classList.remove('is-new');
        void box.offsetWidth;
        box.classList.add('is-new');
    };

    // ---------- lists ----------
    let rendering = false;
    const render = async () => {
        const lists = document.querySelectorAll('[data-scan-queue-list], [data-scan-queue-table]');
        const chips = document.querySelectorAll('[data-scan-queue-status]');
        if ((!lists.length && !chips.length) || rendering) return;
        rendering = true;
        try {
            const rows = (await queue.list({ limit: 25, since: Date.now() - 86400000 }))
                .filter((row) => !document.querySelector(`[data-client-uuid="${CSS.escape(row.id)}"]:not(.is-on-device)`));
            for (const list of lists) {
                list.querySelectorAll(':scope > .is-on-device').forEach((element) => element.remove());
                const html = rows.map((row) => list.matches('[data-scan-queue-table]') ? tableRow(row) : listItem(row)).join('');
                list.insertAdjacentHTML('afterbegin', html);
                list.closest('[data-scan-queue-wrap]')?.classList.toggle('has-device-scans', rows.length > 0);
            }
            if (chips.length) {
                const counts = await queue.counts();
                const open = counts.pending + counts.failed;
                for (const chip of chips) {
                    chip.dataset.state = counts.failed ? 'failed' : counts.pending ? 'pending' : 'synced';
                    chip.querySelector('[data-scan-queue-text]').textContent = counts.failed ? `${counts.failed} failed · ${counts.pending} waiting`
                        : counts.pending ? `${counts.pending} waiting to sync` : 'All scans synced';
                    chip.title = open ? 'Scans saved on this device that are not in the database yet' : 'Every scan from this device is in the database';
                }
            }
        } catch (error) {
            console.error(error);
        } finally {
            rendering = false;
        }
    };
    const dot = (row) => `<span class="sync-dot is-${dotClass(row.status)}${row.status === 'syncing' ? ' is-sending' : ''}" title="${esc(dotTitle(row))}"></span>`;
    const listItem = (row) => {
        const [label, badge] = kindOf(row);
        const name = row.server_name || row.local_name || 'Unknown card';
        return `<li class="is-on-device" data-client-uuid="${esc(row.id)}">
            <span class="user-avatar user-avatar-unknown" aria-hidden="true">${esc(name.slice(0, 1).toUpperCase() || '?')}</span>
            <div class="scan-recent-who"><strong>${esc(name)}</strong><small>${label === 'Unknown' ? `<strong class="scan-card-plain">${esc(row.rfid)}</strong>` : esc(masked(row.rfid))} · ${esc(row.reader)} · on this device</small></div>
            <span class="scan-badge ${badge}">${esc(label)}</span>
            <time>${dot(row)}${esc(clock(row.created))}</time>
        </li>`;
    };
    const tableRow = (row) => {
        const [label, badge] = kindOf(row);
        const name = row.server_name || row.local_name || 'Unknown card';
        return `<tr class="scan-row is-on-device" data-client-uuid="${esc(row.id)}">
            <td class="cell-nowrap">${dot(row)}<strong>${esc(clock(row.created))}</strong></td>
            <td><div class="user-identity user-identity-sm"><span class="user-avatar user-avatar-unknown" aria-hidden="true">${esc(name.slice(0, 1).toUpperCase() || '?')}</span><div><strong>${esc(name)}</strong><small>${esc(row.status === 'synced' ? 'Synced from this device' : 'Saved on this device')}</small></div></div></td>
            <td><span class="scan-badge ${badge}">${esc(label)}</span></td>
            <td class="settings-mono">${label === 'Unknown' ? `<strong class="scan-card-plain">${esc(row.rfid)}</strong>` : esc(masked(row.rfid))}</td>
            <td>${esc(row.reader)}</td>
            <td><small>${esc(dotTitle(row))}</small></td>
        </tr>`;
    };

    queue.onChange(() => render());
    document.addEventListener('campus:ajax-updated', () => render());
    window.addEventListener('online', () => render());
    window.addEventListener('offline', () => render());
    document.addEventListener('click', (event) => {
        if (event.target.closest('[data-scan-queue-sync]')) queue.sync({ manual: true });
    });
    const start = () => {
        const onPage = document.querySelector('[data-scan-queue-form], [data-scan-queue-list], [data-scan-queue-table], [data-scan-queue-status]');
        if (!onPage && queue.openCount() === 0) return;
        queue.startAutoSync();
        render();
        setInterval(render, 5000);
    };
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start); else start();
})();
