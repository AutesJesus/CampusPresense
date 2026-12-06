// Date fields with a calendar that marks the days that have scans (Scan History's From and To).
// The browser's own date picker cannot mark days, so each <input type="date" data-activity-picker> becomes a button
// that opens this calendar; the input stays in the form (as a hidden field) and is what gets submitted.
// The days come from the form's data-activity-days: {"2026-11-17": [scans, entries, exits]}.
(() => {
    const MONTHS = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
    const DAYS = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
    const pad = (n) => String(n).padStart(2, '0');
    const iso = (y, m, d) => `${y}-${pad(m + 1)}-${pad(d)}`;
    const parse = (value) => /^\d{4}-\d{2}-\d{2}$/.test(value || '') ? { y: +value.slice(0, 4), m: +value.slice(5, 7) - 1, d: +value.slice(8, 10) } : null;
    const shown = (value) => { const p = parse(value); return p ? `${pad(p.m + 1)} / ${pad(p.d)} / ${p.y}` : 'mm / dd / yyyy'; };
    const plural = (n, word) => `${n.toLocaleString()} ${word}${n === 1 ? '' : 's'}`;
    const now = new Date();
    const today = iso(now.getFullYear(), now.getMonth(), now.getDate());
    const calendarIcon = '<svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3.5" y="5" width="17" height="15.5" rx="2.5"/><path d="M3.5 10h17M8 3v4M16 3v4"/></svg>';

    let open = null; // { input, trigger, box, y, m }

    function close(refocus) {
        if (!open) return;
        const { trigger, box } = open;
        box.remove();
        trigger.setAttribute('aria-expanded', 'false');
        open = null;
        document.removeEventListener('pointerdown', outside, true);
        window.removeEventListener('resize', place);
        window.removeEventListener('scroll', place, true);
        if (refocus) trigger.focus();
    }
    function outside(event) {
        if (open && !open.box.contains(event.target) && !open.trigger.contains(event.target)) close(false);
    }
    function place() {
        if (!open) return;
        const rect = open.trigger.closest('label').getBoundingClientRect();
        const box = open.box, width = box.offsetWidth, height = box.offsetHeight;
        const left = Math.max(8, Math.min(rect.left, window.innerWidth - width - 8));
        const below = rect.bottom + 6;
        box.style.left = `${left}px`;
        box.style.top = `${below + height > window.innerHeight - 8 && rect.top - height - 6 > 8 ? rect.top - height - 6 : below}px`;
    }

    // Months the month list offers: from the first month with scans (or the one shown) to the latest (or this month).
    function monthRange(days, y, m) {
        const keys = Object.keys(days).sort();
        const first = keys.length ? parse(keys[0]) : { y, m };
        const last = keys.length ? parse(keys[keys.length - 1]) : { y, m };
        let start = Math.min(first.y * 12 + first.m, y * 12 + m, now.getFullYear() * 12 + now.getMonth());
        const end = Math.max(last.y * 12 + last.m, y * 12 + m, now.getFullYear() * 12 + now.getMonth());
        start = Math.max(start, end - 120); // at most ten years back
        const list = [];
        for (let k = end; k >= start; k -= 1) list.push({ y: Math.floor(k / 12), m: k % 12 });
        return list;
    }
    function monthScans(days, y, m) {
        const prefix = `${y}-${pad(m + 1)}-`;
        return Object.keys(days).reduce((sum, key) => sum + (key.startsWith(prefix) ? days[key][0] : 0), 0);
    }

    function render(focusDay) {
        const { input, box, days, y, m } = open;
        const value = input.value;
        const firstDay = new Date(y, m, 1).getDay();
        const inMonth = new Date(y, m + 1, 0).getDate();
        const before = new Date(y, m, 0).getDate();
        const cells = [];
        for (let i = 0; i < 42; i += 1) {
            const offset = i - firstDay + 1;
            let cy = y, cm = m, cd = offset, outsideMonth = false;
            if (offset < 1) { cm = m - 1; cd = before + offset; outsideMonth = true; }
            else if (offset > inMonth) { cm = m + 1; cd = offset - inMonth; outsideMonth = true; }
            if (cm < 0) { cm = 11; cy -= 1; } else if (cm > 11) { cm = 0; cy += 1; }
            const key = iso(cy, cm, cd);
            const activity = days[key];
            const classes = ['da-day', outsideMonth ? 'is-outside' : '', activity ? 'has-activity' : '', key === value ? 'is-selected' : '', key === today ? 'is-today' : '', i % 7 === 0 || i % 7 === 6 ? 'is-weekend' : ''].filter(Boolean).join(' ');
            const tip = activity ? `${plural(activity[0], 'scan')} · ${plural(activity[1], 'entry').replace('entrys', 'entries')} · ${plural(activity[2], 'exit')}` : 'No scans';
            const label = `${MONTHS[cm]} ${cd}, ${cy}: ${tip}`;
            cells.push(`<button type="button" class="${classes}" data-day="${key}" title="${tip}" aria-label="${label}"${key === value ? ' aria-pressed="true"' : ''} tabindex="-1">${cd}${activity ? '<i aria-hidden="true"></i>' : ''}</button>`);
        }
        const options = monthRange(days, y, m).map((item) => {
            const count = monthScans(days, item.y, item.m);
            return `<option value="${item.y}-${item.m}"${item.y === y && item.m === m ? ' selected' : ''}>${MONTHS[item.m]} ${item.y}${count ? ` (${count.toLocaleString()})` : ''}</option>`;
        }).join('');
        const monthTotal = monthScans(days, y, m);
        box.innerHTML = `<div class="da-head">
                <button type="button" class="da-nav" data-step="-1" aria-label="Previous month"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m15 5-7 7 7 7"/></svg></button>
                <select class="da-month" aria-label="Month">${options}</select>
                <button type="button" class="da-nav" data-step="1" aria-label="Next month"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m9 5 7 7-7 7"/></svg></button>
            </div>
            <div class="da-week" aria-hidden="true">${DAYS.map((d, i) => `<span${i === 0 || i === 6 ? ' class="is-weekend"' : ''}>${d}</span>`).join('')}</div>
            <div class="da-grid" role="group" aria-label="${MONTHS[m]} ${y}">${cells.join('')}</div>
            <div class="da-foot">
                <span class="da-legend"><i aria-hidden="true"></i>${monthTotal ? `${plural(monthTotal, 'scan')} this month` : 'No scans this month'}</span>
                <span class="da-actions"><button type="button" data-pick="${today}">Today</button><button type="button" data-pick="">Clear</button></span>
            </div>`;
        const target = box.querySelector(`[data-day="${focusDay}"]`) || box.querySelector('.da-day.is-selected:not(.is-outside)')
            || box.querySelector(`[data-day="${today}"]:not(.is-outside)`) || box.querySelector('.da-day:not(.is-outside)');
        target.tabIndex = 0;
        if (focusDay) target.focus();
        place();
    }

    function show(month, focusDay) {
        open.y = month.y; open.m = month.m;
        render(focusDay);
    }

    function pick(value) {
        const { input, trigger } = open;
        input.value = value;
        trigger.querySelector('span').textContent = shown(value);
        trigger.classList.toggle('is-empty', !value);
        input.dispatchEvent(new Event('change', { bubbles: true }));
        close(true);
    }

    function openFor(input, trigger, days) {
        if (open && open.input === input) { close(true); return; }
        close(false);
        const start = parse(input.value) || (() => {
            // Nothing chosen: start at this month, or at the latest month with scans if this month has none.
            const keys = Object.keys(days).sort();
            const latest = keys.length ? parse(keys[keys.length - 1]) : null;
            return monthScans(days, now.getFullYear(), now.getMonth()) || !latest ? { y: now.getFullYear(), m: now.getMonth() } : latest;
        })();
        const box = document.createElement('div');
        box.className = 'da-pop';
        box.setAttribute('role', 'dialog');
        box.setAttribute('aria-label', `Choose a date: days with scans are marked`);
        document.body.appendChild(box);
        open = { input, trigger, box, days, y: start.y, m: start.m };
        trigger.setAttribute('aria-expanded', 'true');
        render(input.value && parse(input.value) ? input.value : null);
        if (!input.value) (box.querySelector('.da-day[tabindex="0"]') || box).focus();
        document.addEventListener('pointerdown', outside, true);
        window.addEventListener('resize', place);
        window.addEventListener('scroll', place, true);

        box.addEventListener('click', (event) => {
            const step = event.target.closest('[data-step]');
            if (step) { const k = open.y * 12 + open.m + Number(step.dataset.step); show({ y: Math.floor(k / 12), m: k % 12 }); return; }
            const day = event.target.closest('[data-day]');
            if (day) { pick(day.dataset.day); return; }
            const action = event.target.closest('[data-pick]');
            if (action) pick(action.dataset.pick);
        });
        box.addEventListener('change', (event) => {
            if (!event.target.matches('.da-month')) return;
            const [yy, mm] = event.target.value.split('-').map(Number);
            show({ y: yy, m: mm });
        });
        box.addEventListener('keydown', (event) => {
            if (event.key === 'Escape') { event.preventDefault(); close(true); return; }
            const day = event.target.closest('[data-day]');
            const moves = { ArrowLeft: -1, ArrowRight: 1, ArrowUp: -7, ArrowDown: 7 };
            if (!day || !(event.key in moves)) return;
            event.preventDefault();
            const p = parse(day.dataset.day);
            const next = new Date(p.y, p.m, p.d + moves[event.key]);
            const key = iso(next.getFullYear(), next.getMonth(), next.getDate());
            if (next.getFullYear() !== open.y || next.getMonth() !== open.m) show({ y: next.getFullYear(), m: next.getMonth() }, key);
            else { box.querySelectorAll('.da-day').forEach((b) => { b.tabIndex = b.dataset.day === key ? 0 : -1; }); box.querySelector(`[data-day="${key}"]`).focus(); }
        });
    }

    document.querySelectorAll('input[type="date"][data-activity-picker]').forEach((input) => {
        const holder = input.closest('[data-activity-days]');
        let days = {};
        try { days = JSON.parse(holder ? holder.dataset.activityDays : '{}') || {}; } catch (_) { days = {}; }
        const trigger = document.createElement('button');
        trigger.type = 'button';
        trigger.className = `da-trigger${input.value ? '' : ' is-empty'}`;
        trigger.setAttribute('aria-haspopup', 'dialog');
        trigger.setAttribute('aria-expanded', 'false');
        trigger.innerHTML = `<span>${shown(input.value)}</span>${calendarIcon}`;
        input.type = 'hidden'; // still submitted with the form; the calendar sets it
        input.after(trigger);
        trigger.addEventListener('click', (event) => { event.preventDefault(); openFor(input, trigger, days); });
    });
})();
