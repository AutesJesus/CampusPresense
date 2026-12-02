// The on-device scan queue: gate taps saved in a SQLite database in this browser (sql.js, kept in IndexedDB)
// until the server has them. Shared by the RFID Scanner, Scan History and the Offline Scanner, and by every
// tab: each change opens the saved file, changes it and saves it again while holding a lock, so two tabs
// never overwrite each other. Tabs tell each other about changes over a BroadcastChannel.
// A tap's status: pending (yellow) → syncing → synced (green), or failed (red, retried automatically after
// 15 s, 30 s … up to 2 min; taps the server can never accept wait for a manual retry). Taps that failed only
// because there was no connection go again as soon as the server answers, without waiting for their timer.
(() => {
    if (window.CampusScanQueue) return;
    const here = document.currentScript ? document.currentScript.src : location.href;
    const SQLJS = new URL('../vendor/sqljs/', here).href;
    const SYNC_URL = new URL('../../admin/scan_sync.php', here).href;
    const IDB_NAME = 'campus-offline-scanner';
    const FILE = 'scanner.sqlite';
    const OPEN_KEY = 'campus-scan-queue-open';
    const BATCH = 50;
    const ROSTER_EVERY = 10 * 60 * 1000;
    const REPEAT_IGNORE_MS = 60000; // same as SCAN_REPEAT_COOLDOWN_SECONDS on the server
    const KEEP_SYNCED_DAYS = 7;
    const NEVER = Number.MAX_SAFE_INTEGER;

    const listeners = new Set();
    const channel = 'BroadcastChannel' in window ? new BroadcastChannel('campus-scan-queue') : null;
    // reachable: did the server answer the last request (navigator.onLine can be wrong both ways); lastSyncAt: when.
    const state = { signedOut: false, syncing: false, lastError: '', reachable: navigator.onLine, lastSyncAt: 0 };
    const CONNECTION_FAILURES = ["Couldn't reach the server", 'No connection'];
    let csrf = '';
    let sqlPromise = null;

    // ---------- storage ----------
    const idb = () => new Promise((resolve, reject) => {
        const open = indexedDB.open(IDB_NAME, 1);
        open.onupgradeneeded = () => open.result.createObjectStore('files');
        open.onsuccess = () => resolve(open.result);
        open.onerror = () => reject(open.error);
    });
    const idbGet = async () => {
        const store = (await idb()).transaction('files').objectStore('files');
        return new Promise((resolve, reject) => { const r = store.get(FILE); r.onsuccess = () => resolve(r.result); r.onerror = () => reject(r.error); });
    };
    const idbPut = async (bytes) => {
        const tx = (await idb()).transaction('files', 'readwrite');
        tx.objectStore('files').put(bytes, FILE);
        return new Promise((resolve, reject) => { tx.oncomplete = resolve; tx.onerror = () => reject(tx.error); });
    };
    const loadScript = (src) => new Promise((resolve, reject) => {
        const tag = document.createElement('script');
        tag.src = src;
        tag.onload = resolve;
        tag.onerror = () => reject(new Error('Could not load ' + src));
        document.head.appendChild(tag);
    });
    const engine = () => sqlPromise || (sqlPromise = (async () => {
        if (!window.initSqlJs) await loadScript(SQLJS + 'sql-wasm.js');
        return window.initSqlJs({ locateFile: (file) => SQLJS + file });
    })());
    const locked = (name, fn) => navigator.locks ? navigator.locks.request(name, fn) : fn();

    /** Runs fn(db) on the saved database; saves it afterwards when write is true. One at a time across tabs. */
    const withDb = (write, fn) => locked('campus-scan-db', async () => {
        const SQL = await engine();
        const saved = await idbGet();
        const raw = saved ? new SQL.Database(new Uint8Array(saved)) : new SQL.Database();
        const db = wrap(raw);
        try {
            db.exec(`CREATE TABLE IF NOT EXISTS scans (
                id TEXT PRIMARY KEY, rfid TEXT NOT NULL, mode TEXT NOT NULL, reader TEXT NOT NULL, at TEXT NOT NULL, created INTEGER NOT NULL,
                local_name TEXT, local_state TEXT, local_direction TEXT,
                status TEXT NOT NULL DEFAULT 'pending', attempts INTEGER NOT NULL DEFAULT 0, next_try INTEGER NOT NULL DEFAULT 0, message TEXT,
                result TEXT, direction TEXT, server_name TEXT, synced_at INTEGER);
                CREATE INDEX IF NOT EXISTS idx_scans_status ON scans (status, next_try);
                CREATE TABLE IF NOT EXISTS roster (h TEXT PRIMARY KEY, n TEXT, d TEXT, s TEXT, l TEXT);
                CREATE TABLE IF NOT EXISTS meta (k TEXT PRIMARY KEY, v TEXT);
                CREATE TABLE IF NOT EXISTS temporaries (
                    id TEXT PRIMARY KEY, rfid TEXT NOT NULL, full_name TEXT NOT NULL, student_id TEXT NOT NULL, course TEXT, year_level TEXT, sex TEXT,
                    created INTEGER NOT NULL, status TEXT NOT NULL DEFAULT 'pending', attempts INTEGER NOT NULL DEFAULT 0, next_try INTEGER NOT NULL DEFAULT 0,
                    message TEXT, synced_at INTEGER);`);
            // How long saving each tap on this device took (ms), for Analytics. Added to older saved files.
            if (!db.all('PRAGMA table_info(scans)').some((column) => column.name === 'save_ms')) db.exec('ALTER TABLE scans ADD COLUMN save_ms REAL');
            const result = await fn(db);
            if (write || !saved) {
                await idbPut(raw.export());
                const open = db.one("SELECT COUNT(*) AS n FROM scans WHERE status <> 'synced'").n + db.one("SELECT COUNT(*) AS n FROM temporaries WHERE status <> 'synced'").n;
                try { localStorage.setItem(OPEN_KEY, String(open)); } catch (_) {}
            }
            return result;
        } finally {
            raw.close();
        }
    });
    const wrap = (raw) => ({
        exec: (sql) => raw.exec(sql),
        run: (sql, params = []) => raw.run(sql, params),
        all: (sql, params = []) => {
            const statement = raw.prepare(sql);
            statement.bind(params);
            const rows = [];
            while (statement.step()) rows.push(statement.getAsObject());
            statement.free();
            return rows;
        },
        one(sql, params = []) { return this.all(sql, params)[0] || null; },
        meta(key, value) {
            if (value === undefined) return this.one('SELECT v FROM meta WHERE k = ?', [key])?.v ?? null;
            raw.run('INSERT INTO meta (k, v) VALUES (?, ?) ON CONFLICT(k) DO UPDATE SET v = excluded.v', [key, String(value)]);
        },
    });

    const changed = (detail = {}) => {
        for (const listener of listeners) try { listener(detail); } catch (error) { console.error(error); }
        if (channel && !detail.remote) channel.postMessage({ ...detail, state });
    };
    if (channel) channel.onmessage = (event) => { if (event.data?.state) Object.assign(state, event.data.state); changed({ ...event.data, remote: true }); };

    // ---------- helpers ----------
    const cardHash = async (rfid) => {
        const bytes = new TextEncoder().encode('campus-presense-card:' + rfid.trim().toUpperCase());
        return [...new Uint8Array(await crypto.subtle.digest('SHA-256', bytes))].map((b) => b.toString(16).padStart(2, '0')).join('');
    };
    const backoff = (attempts) => Math.min(2 * 60000, 15000 * 2 ** Math.max(0, attempts - 1));
    const newId = () => (crypto.randomUUID ? crypto.randomUUID() : 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, (c) => {
        const r = crypto.getRandomValues(new Uint8Array(1))[0] % 16;
        return (c === 'x' ? r : (r & 3) | 8).toString(16);
    }));

    /**
     * Sends temporary users added on this device. Returns false when the sync should stop here (no connection or signed
     * out), true otherwise. Each one turns synced (green), or failed (red: retried later; refused ones wait for "Retry").
     */
    const syncTemporaries = async () => {
        const due = await withDb(true, (db) => {
            const rows = db.all("SELECT id, rfid, full_name, student_id, course, year_level, sex, attempts FROM temporaries WHERE status IN ('pending', 'failed') AND next_try <= ? ORDER BY created LIMIT 50", [Date.now()]);
            if (rows.length) db.run(`UPDATE temporaries SET status = 'syncing' WHERE id IN (${rows.map(() => '?').join(',')})`, rows.map((r) => r.id));
            return rows;
        });
        if (!due.length) return true;
        changed({ type: 'syncing' });
        const ids = due.map((r) => r.id);
        const putBack = () => withDb(true, (db) => db.run(`UPDATE temporaries SET status = 'pending' WHERE id IN (${ids.map(() => '?').join(',')}) AND status = 'syncing'`, ids));
        const failAll = (message) => withDb(true, (db) => { for (const r of due) db.run("UPDATE temporaries SET status = 'failed', attempts = attempts + 1, next_try = ?, message = ? WHERE id = ?", [Date.now() + backoff(r.attempts + 1), message, r.id]); });
        const send = () => fetch(SYNC_URL, { method: 'POST', credentials: 'same-origin', cache: 'no-store',
            body: new URLSearchParams({ _csrf: csrf, temporaries: JSON.stringify(due.map(({ attempts, ...item }) => item)) }) });
        let response;
        try {
            response = await send();
            if (response.status === 419 && await api.refreshState()) response = await send();
        } catch (error) {
            state.reachable = false;
            await failAll(navigator.onLine ? CONNECTION_FAILURES[0] : CONNECTION_FAILURES[1]);
            return false;
        }
        state.reachable = true;
        const data = await response.json().catch(() => null);
        if (response.status === 401 || data?.signedOut) { state.signedOut = true; await putBack(); return false; }
        if (!response.ok || !data?.ok) { await failAll(data?.message || `Server error (${response.status})`); return true; }
        await withDb(true, (db) => {
            const answered = new Set();
            for (const item of data.results) {
                answered.add(item.id);
                const row = due.find((r) => r.id === item.id);
                if (item.status === 'synced') db.run("UPDATE temporaries SET status = 'synced', synced_at = ?, message = NULL WHERE id = ?", [Date.now(), item.id]);
                else if (item.status === 'rejected') db.run("UPDATE temporaries SET status = 'failed', attempts = attempts + 1, next_try = ?, message = ? WHERE id = ?", [NEVER, item.message, item.id]);
                else db.run("UPDATE temporaries SET status = 'failed', attempts = attempts + 1, next_try = ?, message = ? WHERE id = ?", [Date.now() + backoff((row?.attempts || 0) + 1), item.message || 'Not saved', item.id]);
            }
            for (const r of due) if (!answered.has(r.id)) db.run("UPDATE temporaries SET status = 'failed', attempts = attempts + 1, next_try = ?, message = ? WHERE id = ?", [Date.now() + backoff(r.attempts + 1), 'No answer for this one', r.id]);
        });
        changed({ type: 'synced' });
        return true;
    };

    // ---------- public ----------
    const api = {
        state,
        newId,
        onChange(listener) { listeners.add(listener); return () => listeners.delete(listener); },
        openCount() { try { return Number(localStorage.getItem(OPEN_KEY) || 0); } catch (_) { return 0; } },

        /**
         * Saves one tap. Returns what the device knows: { id, name, department, state: known|flagged|unknown, direction }
         * or { ignored: true } for the same card again within 60 seconds (the cooldown). Pass id to reuse one already sent to the server.
         */
        async record({ rfid, mode = 'auto', reader = 'Main Gate', id = null }) {
            rfid = String(rfid || '').trim();
            if (!rfid || rfid.length > 64) throw new Error('Card number is empty or too long.');
            const hash = await cardHash(rfid);
            await engine();
            const started = performance.now();
            const tap = await withDb(true, (db) => {
                const now = Date.now();
                if (id && db.one('SELECT id FROM scans WHERE id = ?', [id])) return { id, ignored: true };
                const recent = db.one('SELECT created FROM scans WHERE rfid = ? ORDER BY created DESC LIMIT 1', [rfid]);
                if (!id && recent && now - recent.created < REPEAT_IGNORE_MS) return { ignored: true };
                const person = db.one('SELECT n, d, s, l FROM roster WHERE h = ?', [hash]);
                let direction = mode === 'exit' ? 'exit' : 'entry';
                if (mode === 'auto') {
                    const last = db.one('SELECT COALESCE(direction, local_direction) AS dir FROM scans WHERE rfid = ? AND created > ? ORDER BY created DESC LIMIT 1', [rfid, now - 16 * 3600000]);
                    direction = (last?.dir || person?.l || '') === 'entry' ? 'exit' : 'entry';
                }
                const known = person ? (person.s === 'flagged' ? 'flagged' : 'known') : 'unknown';
                const tapId = id || newId();
                db.run('INSERT INTO scans (id, rfid, mode, reader, at, created, local_name, local_state, local_direction) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    [tapId, rfid, mode, reader || 'Main Gate', new Date(now).toISOString(), now, person?.n || '', known, known === 'known' ? direction : null]);
                return { id: tapId, name: person?.n || '', department: person?.d || '', state: known, direction, created: now };
            });
            if (!tap.ignored) {
                // Saved (and written to storage): that's the device save time.
                tap.saveMs = Math.round((performance.now() - started) * 100) / 100;
                await withDb(true, (db) => db.run('UPDATE scans SET save_ms = ? WHERE id = ?', [tap.saveMs, tap.id]));
            }
            if (!tap.ignored) {
                changed({ type: 'recorded', id: tap.id });
                if (navigator.onLine) api.sync();
            }
            return tap;
        },

        /** Taps, newest first. filter: all | open (not synced) | pending | failed | synced. */
        list({ filter = 'all', limit = 150, since = 0 } = {}) {
            const where = { all: '1 = 1', open: "status <> 'synced'", pending: "status IN ('pending', 'syncing')", failed: "status = 'failed'", synced: "status = 'synced'" }[filter] || '1 = 1';
            return withDb(false, (db) => db.all(`SELECT * FROM scans WHERE ${where} AND created >= ? ORDER BY created DESC LIMIT ${Number(limit) | 0}`, [since]));
        },
        counts() {
            return withDb(false, (db) => {
                const counts = { synced: 0, pending: 0, failed: 0 };
                for (const row of db.all('SELECT status, COUNT(*) AS n FROM scans GROUP BY status')) counts[row.status === 'synced' ? 'synced' : row.status === 'failed' ? 'failed' : 'pending'] += row.n;
                return counts;
            });
        },
        rosterInfo() { return withDb(false, (db) => ({ at: Number(db.meta('roster_at') || 0), count: Number(db.meta('roster_count') || 0) })); },
        getMeta(key) { return withDb(false, (db) => db.meta(key)); },
        setMeta(key, value) { return withDb(true, (db) => db.meta(key, value)); },

        async retry(id) {
            await withDb(true, (db) => db.run("UPDATE scans SET status = 'pending', next_try = 0 WHERE id = ?", [id]));
            changed({ type: 'retry' });
            return api.sync({ manual: true });
        },

        /**
         * Adds a temporary user on this device (no internet needed). It syncs before the taps, so their taps are recognized.
         * Their first entry is queued too: a refused tap of the card in the last 30 minutes becomes it, otherwise a new entry
         * is saved now. details: { rfid, full_name, student_id, course, year_level, sex }. Returns { id, firstEntry: 'from_tap'|'new' }.
         */
        async addTemporary(details) {
            const clean = (value, max) => String(value ?? '').trim().slice(0, max);
            const item = { rfid: clean(details.rfid, 64), full_name: clean(details.full_name, 200), student_id: clean(details.student_id, 30),
                course: clean(details.course, 150), year_level: clean(details.year_level, 2), sex: clean(details.sex, 12) };
            if (!item.rfid) throw new Error('Tap the card on the reader or type its number.');
            if (!item.full_name || !item.student_id || !item.course || !item.year_level || !item.sex) throw new Error('Fill in every field.');
            const hash = await cardHash(item.rfid);
            const result = await withDb(true, (db) => {
                if (db.one("SELECT id FROM temporaries WHERE rfid = ? AND status <> 'synced'", [item.rfid])) throw new Error('This card was already added on this device and is waiting to sync.');
                const known = db.one('SELECT s FROM roster WHERE h = ?', [hash]);
                if (known && known.s === 'flagged') throw new Error('This card was reported missing or flagged, so it is blocked.');
                const now = Date.now();
                const id = newId();
                db.run('INSERT INTO temporaries (id, rfid, full_name, student_id, course, year_level, sex, created) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                    [id, item.rfid, item.full_name, item.student_id, item.course, item.year_level, item.sex, now]);
                db.run('INSERT OR REPLACE INTO roster (h, n, d, s, l) VALUES (?, ?, ?, ?, ?)', [hash, item.full_name, 'Temporary user · ' + item.student_id, 'ok', 'entry']);
                const refused = db.one("SELECT id FROM scans WHERE rfid = ? AND local_state = 'unknown' AND status <> 'synced' AND created >= ? ORDER BY created DESC LIMIT 1", [item.rfid, now - 30 * 60000]);
                if (refused) {
                    db.run("UPDATE scans SET mode = 'entry', local_state = 'known', local_name = ?, local_direction = 'entry' WHERE id = ?", [item.full_name, refused.id]);
                    return { id, firstEntry: 'from_tap' };
                }
                db.run("INSERT INTO scans (id, rfid, mode, reader, at, created, local_name, local_state, local_direction) VALUES (?, ?, 'entry', ?, ?, ?, ?, 'known', 'entry')",
                    [newId(), item.rfid, db.meta('reader') || 'Main Gate', new Date(now).toISOString(), now, item.full_name]);
                return { id, firstEntry: 'new' };
            });
            changed({ type: 'temporary', id: result.id });
            if (navigator.onLine) api.sync();
            return result;
        },
        /** Temporary users added on this device, newest first. */
        listTemporaries(limit = 30) { return withDb(false, (db) => db.all(`SELECT * FROM temporaries ORDER BY created DESC LIMIT ${Number(limit) | 0}`)); },
        async retryTemporary(id) {
            await withDb(true, (db) => db.run("UPDATE temporaries SET status = 'pending', next_try = 0 WHERE id = ?", [id]));
            changed({ type: 'retry' });
            return api.sync({ manual: true });
        },

        async refreshState() {
            let response;
            try {
                response = await fetch(`${SYNC_URL}?state=1`, { credentials: 'same-origin', cache: 'no-store', signal: AbortSignal.timeout?.(8000) });
            } catch (error) {
                state.reachable = false;
                throw error;
            }
            state.reachable = true;
            const data = await response.json().catch(() => null);
            if (response.status === 401 || data?.signedOut) { state.signedOut = true; return false; }
            if (!response.ok || !data?.ok) throw new Error(data?.message || `Server answered ${response.status}`);
            state.signedOut = false;
            csrf = data.csrf;
            return true;
        },

        /** Downloads the card list (fingerprints + names) used to show names offline. */
        async refreshRoster(force = false) {
            if (!navigator.onLine || state.signedOut) return;
            const at = Number(await api.getMeta('roster_at') || 0);
            if (!force && Date.now() - at < ROSTER_EVERY) return;
            try {
                const response = await fetch(`${SYNC_URL}?roster=1`, { credentials: 'same-origin', cache: 'no-store' });
                const data = await response.json();
                if (!data?.ok) return;
                await withDb(true, (db) => {
                    db.exec('BEGIN; DELETE FROM roster;');
                    for (const p of data.people) db.run('INSERT OR REPLACE INTO roster (h, n, d, s, l) VALUES (?, ?, ?, ?, ?)', [p.h, p.n, p.d, p.s, p.l]);
                    db.meta('roster_at', Date.now());
                    db.meta('roster_count', data.people.length);
                    db.exec('COMMIT;');
                });
                changed({ type: 'roster' });
            } catch (_) { /* try again later */ }
        },

        /** Sends waiting taps. manual: also retry failed taps now. force: try even if the browser says it is offline. Only one tab syncs at a time. */
        sync({ manual = false, force = false } = {}) {
            if (!navigator.onLine && !force) { changed({ type: 'state' }); return Promise.resolve(); }
            const run = async (lock) => {
                if (navigator.locks && !lock) return; // another tab is syncing
                state.syncing = true;
                changed({ type: 'state' });
                try {
                    if (manual) await withDb(true, (db) => db.run("UPDATE scans SET next_try = 0 WHERE status = 'failed' AND next_try < ?", [NEVER]));
                    if (!csrf || state.signedOut || manual || !state.reachable) { if (!(await api.refreshState())) return; }
                    // The server answers again: taps that failed only for lack of a connection go now, not after their timer.
                    await withDb(true, (db) => db.run(`UPDATE scans SET next_try = 0 WHERE status = 'failed' AND next_try < ? AND message IN (${CONNECTION_FAILURES.map(() => '?').join(',')})`, [NEVER, ...CONNECTION_FAILURES]));
                    // Temporary users added offline go first, so the server recognizes their taps.
                    if (manual) await withDb(true, (db) => db.run("UPDATE temporaries SET next_try = 0 WHERE status = 'failed' AND next_try < ?", [NEVER]));
                    await withDb(true, (db) => db.run(`UPDATE temporaries SET next_try = 0 WHERE status = 'failed' AND next_try < ? AND message IN (${CONNECTION_FAILURES.map(() => '?').join(',')})`, [NEVER, ...CONNECTION_FAILURES]));
                    if (!(await syncTemporaries())) return;
                    api.refreshRoster();
                    for (let round = 0; round < 20; round++) {
                        const due = await withDb(true, (db) => {
                            const rows = db.all(`SELECT id, rfid, mode, reader, at, attempts, save_ms FROM scans WHERE status IN ('pending', 'failed') AND next_try <= ? ORDER BY created LIMIT ${BATCH}`, [Date.now()]);
                            if (rows.length) db.run(`UPDATE scans SET status = 'syncing' WHERE id IN (${rows.map(() => '?').join(',')})`, rows.map((r) => r.id));
                            return rows;
                        });
                        if (!due.length) break;
                        changed({ type: 'syncing' });
                        const ids = due.map((r) => r.id);
                        const putBack = () => withDb(true, (db) => db.run(`UPDATE scans SET status = 'pending' WHERE id IN (${ids.map(() => '?').join(',')}) AND status = 'syncing'`, ids));
                        const failAll = (message) => withDb(true, (db) => { for (const r of due) db.run("UPDATE scans SET status = 'failed', attempts = attempts + 1, next_try = ?, message = ? WHERE id = ?", [Date.now() + backoff(r.attempts + 1), message, r.id]); });
                        let response;
                        try {
                            const body = new URLSearchParams({ _csrf: csrf, device: navigator.userAgentData?.platform || navigator.platform || '', scans: JSON.stringify(due.map(({ id, rfid, mode, reader, at, save_ms }) => ({ id, rfid, mode, reader, at, saveMs: save_ms }))) });
                            response = await fetch(SYNC_URL, { method: 'POST', body, credentials: 'same-origin', cache: 'no-store' });
                        } catch (error) {
                            state.reachable = false;
                            await failAll(navigator.onLine ? CONNECTION_FAILURES[0] : CONNECTION_FAILURES[1]);
                            break;
                        }
                        state.reachable = true;
                        if (response.status === 419) { await putBack(); if (!(await api.refreshState())) break; continue; }
                        const data = await response.json().catch(() => null);
                        if (response.status === 401 || data?.signedOut) { state.signedOut = true; await putBack(); break; }
                        if (!response.ok || !data?.ok) { await failAll(data?.message || `Server error (${response.status})`); break; }
                        await withDb(true, (db) => {
                            const answered = new Set();
                            for (const item of data.results) {
                                answered.add(item.id);
                                const row = due.find((r) => r.id === item.id);
                                if (item.status === 'synced') db.run("UPDATE scans SET status = 'synced', synced_at = ?, result = ?, direction = ?, server_name = ?, message = NULL WHERE id = ?", [Date.now(), item.result, item.result === 'recognized' ? item.direction : null, item.name || '', item.id]);
                                else if (item.status === 'rejected') db.run("UPDATE scans SET status = 'failed', attempts = attempts + 1, next_try = ?, message = ? WHERE id = ?", [NEVER, item.message, item.id]);
                                else db.run("UPDATE scans SET status = 'failed', attempts = attempts + 1, next_try = ?, message = ? WHERE id = ?", [Date.now() + backoff((row?.attempts || 0) + 1), item.message || 'Not saved', item.id]);
                            }
                            for (const r of due) if (!answered.has(r.id)) db.run("UPDATE scans SET status = 'failed', attempts = attempts + 1, next_try = ?, message = ? WHERE id = ?", [Date.now() + backoff(r.attempts + 1), 'No answer for this tap', r.id]);
                        });
                        state.lastSyncAt = Date.now();
                        changed({ type: 'synced' });
                    }
                    if (state.reachable && !state.signedOut) state.lastSyncAt = Date.now(); // checked with the server: nothing left to send
                } catch (error) {
                    state.lastError = error.message;
                } finally {
                    await withDb(true, (db) => {
                        db.run("UPDATE scans SET status = 'pending' WHERE status = 'syncing'");
                        db.run("UPDATE temporaries SET status = 'pending' WHERE status = 'syncing'");
                        db.run("DELETE FROM scans WHERE status = 'synced' AND synced_at < ?", [Date.now() - KEEP_SYNCED_DAYS * 86400000]);
                        db.run("DELETE FROM temporaries WHERE status = 'synced' AND synced_at < ?", [Date.now() - KEEP_SYNCED_DAYS * 86400000]);
                    }).catch(() => {});
                    state.syncing = false;
                    changed({ type: 'state' });
                }
            };
            return navigator.locks ? navigator.locks.request('campus-scan-sync', { ifAvailable: true }, run) : run(true);
        },

        /**
         * Keeps syncing in the background: every 10 s, when the connection comes back, and when the page is shown again.
         * While the browser says it is offline, it still checks every 30 s (that report can be wrong), so taps go out as
         * soon as there really is internet. Safe to call more than once.
         */
        startAutoSync() {
            if (api.autoStarted) return;
            api.autoStarted = true;
            window.addEventListener('online', () => { changed({ type: 'state' }); api.sync({ force: true }); });
            window.addEventListener('offline', () => { state.reachable = false; changed({ type: 'state' }); });
            document.addEventListener('visibilitychange', () => { if (!document.hidden) api.sync({ force: true }); });
            let tick = 0;
            setInterval(() => { tick++; if (navigator.onLine || tick % 3 === 0) api.sync({ force: true }); }, 10000);
            if (navigator.storage?.persist) navigator.storage.persist().catch(() => {});
            api.sync().then(() => api.refreshRoster());
        },
    };
    window.CampusScanQueue = api;
})();
