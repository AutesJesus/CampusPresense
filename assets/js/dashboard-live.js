(() => {
    if (window.campusDashboardLiveReady) return;
    window.campusDashboardLiveReady = true;
    let stream = null;
    let inFlight = false;

    const updateDashboard = async () => {
        const root = document.querySelector('[data-live-dashboard]');
        if (!root || document.hidden || inFlight) return;
        inFlight = true;
        try {
            const url = new URL('dashboard_live.php', location.href);
            url.searchParams.set('start_date', root.dataset.startDate || '');
            url.searchParams.set('end_date', root.dataset.endDate || '');
            const response = await fetch(url, { credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' } });
            if (!response.ok) return;
            const data = await response.json();
            for (const [name, value] of Object.entries(data.metrics || {})) {
                document.querySelectorAll(`[data-live-metric="${name}"]`).forEach((node) => { node.textContent = Number(value).toLocaleString(); });
            }

            const body = document.querySelector('[data-live-recent-scans]');
            if (body && body.tagName === 'UL') {
                // The dashboard's live activity feed.
                const labels = { entry: 'In', exit: 'Out', flagged: 'Flagged', unknown: 'Unknown' };
                const items = (data.recent_scans || []).map((scan) => {
                    const item = document.createElement('li');
                    item.className = `dash-feed-item is-${scan.kind}`;
                    const avatar = document.createElement('span');
                    avatar.className = 'dash-feed-avatar';
                    if (scan.picture) {
                        const img = document.createElement('img');
                        img.src = scan.picture;
                        img.alt = '';
                        avatar.appendChild(img);
                    } else if (scan.kind === 'flagged' || scan.kind === 'unknown' || !scan.initials) {
                        avatar.classList.add('dash-feed-avatar-alert');
                        avatar.innerHTML = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 4 21 20H3L12 4Zm0 6v4.5m0 2.5v.5"/></svg>';
                    } else {
                        avatar.textContent = scan.initials;
                    }
                    const copy = document.createElement('span');
                    copy.className = 'dash-feed-copy';
                    const name = document.createElement('strong');
                    name.textContent = scan.user_name;
                    const where = document.createElement('small');
                    where.textContent = scan.reader_location + (scan.scanned_by && scan.scanned_by !== '—' ? ` · by ${scan.scanned_by}` : '');
                    copy.append(name, where);
                    const kind = document.createElement('span');
                    kind.className = 'dash-feed-kind';
                    kind.textContent = labels[scan.kind] || '';
                    if (scan.count > 1) {
                        const repeats = document.createElement('b');
                        repeats.title = `Tapped ${scan.count} times in a row`;
                        repeats.textContent = `×${scan.count}`;
                        kind.appendChild(repeats);
                    }
                    const time = document.createElement('time');
                    time.dateTime = scan.scanned_iso || '';
                    time.title = scan.scanned_label || '';
                    time.textContent = scan.ago || scan.scanned_label || '';
                    item.append(avatar, copy, kind, time);
                    return item;
                });
                if (!items.length) {
                    const empty = document.createElement('li');
                    empty.className = 'dash-empty';
                    empty.textContent = 'No card scans recorded yet.';
                    items.push(empty);
                }
                body.replaceChildren(...items);
            } else if (body) {
                const rows = (data.recent_scans || []).map((scan) => {
                    const row = document.createElement('tr');
                    [scan.scanned_label || scan.scanned_at, scan.reader_location, scan.scanned_by, scan.user_name, scan.rfid_number].forEach((value, index) => {
                        const cell = document.createElement('td');
                        if (index === 0) cell.className = 'cell-nowrap';
                        // Card numbers stay hidden until someone holds the eye button.
                        if (index === 4 && value && window.campusRfidMasked) cell.appendChild(window.campusRfidMasked(value));
                        else cell.textContent = value || '—';
                        row.appendChild(cell);
                    });
                    const resultCell = document.createElement('td');
                    const badge = document.createElement('span');
                    const recognized = scan.result === 'recognized';
                    badge.className = `scan-badge ${!recognized ? 'scan-badge-error' : (scan.direction === 'exit' ? 'scan-badge-exit' : 'scan-badge-entry')}`;
                    badge.textContent = scan.result === 'flagged' ? 'Flagged · Missing ID' : (recognized ? (scan.direction === 'exit' ? 'Exit' : 'Entry') : 'Unrecognized');
                    resultCell.appendChild(badge);
                    row.appendChild(resultCell);
                    return row;
                });
                if (!rows.length) {
                    const row = document.createElement('tr');
                    const cell = document.createElement('td');
                    cell.colSpan = 6;
                    cell.className = 'muted';
                    cell.textContent = 'No RFID scans recorded yet.';
                    row.appendChild(cell);
                    rows.push(row);
                }
                body.replaceChildren(...rows);
            }

            const updated = document.querySelector('[data-live-updated]');
            if (updated) updated.textContent = `Updated ${data.updated_at || ''}`;
        } catch (_) {
            // Retry on the next poll without interrupting the dashboard.
        } finally {
            inFlight = false;
        }
    };

    const startRealtimeUpdates = () => {
        if (stream) stream.close();
        stream = null;
        const root = document.querySelector('[data-live-dashboard]');
        if (!root || document.hidden) return;
        updateDashboard();
        stream = new EventSource('scan_events.php?after_id=0');
        stream.addEventListener('scan', updateDashboard);
    };

    startRealtimeUpdates();
    document.addEventListener('campus:ajax-updated', startRealtimeUpdates);
    document.addEventListener('visibilitychange', () => {
        if (document.hidden) {
            if (stream) stream.close();
            stream = null;
        } else {
            startRealtimeUpdates();
        }
    });
})();
