// Landing page background, in the brand colours. Calm in the middle, alive at the edges:
//  - a radar around the logo: a slow sweep and rings pulsing outward, like an RFID reader;
//  - a dot grid that fades out toward the middle, glowing around the mouse (or a finger) and where rings pass;
//  - a few "presence" points drifting about, linked by fine lines when close, like people moving around campus;
//  - now and then a card "tap" ring near the edges (clicking anywhere taps too).
// Pauses while the tab is hidden, and is a still picture for people who turn motion off.
(() => {
    const canvas = document.querySelector('[data-landing-bg]');
    if (!canvas || !canvas.getContext) return;
    const ctx = canvas.getContext('2d');
    const reduce = window.matchMedia('(prefers-reduced-motion: reduce)');
    const darkQuery = window.matchMedia('(prefers-color-scheme: dark)');
    const dark = () => document.documentElement.dataset.theme === 'dark' || document.body.dataset.theme === 'dark' || (document.body.dataset.theme !== 'light' && darkQuery.matches);
    const RED = [180, 80, 90], RED_DARK = [232, 136, 144], BLUE = [74, 110, 170], BLUE_DARK = [140, 170, 220];
    let width = 0, height = 0, ratio = 1, gap = 30, dots = [], walkers = [];
    let pointer = { x: -9999, y: -9999, tx: -9999, ty: -9999, on: false };
    let pulses = [], nextPulse = 0, nextRadar = 0, frame = 0, running = false, started = 0;
    let centre = { x: 0, y: 0 };
    const rgba = ([r, g, b], a) => `rgba(${r}, ${g}, ${b}, ${Math.max(0, Math.min(1, a)).toFixed(3)})`;

    /** 0 in the middle (under the content), rising to 1 toward the edges. */
    function edge(x, y) {
        const d = Math.hypot((x - width / 2) / Math.max(300, width * 0.3), (y - height / 2) / Math.max(300, height * 0.46));
        return Math.max(0, Math.min(1, (d - 0.55) * 1.6));
    }
    function measureLogo() {
        const mark = document.querySelector('.landing-mark');
        const box = mark && mark.getBoundingClientRect();
        centre = box && box.width ? { x: box.left + box.width / 2, y: box.top + box.height / 2 } : { x: width / 2, y: height * 0.22 };
    }

    function layout() {
        ratio = Math.min(2, window.devicePixelRatio || 1);
        width = window.innerWidth;
        height = window.innerHeight;
        canvas.width = Math.round(width * ratio);
        canvas.height = Math.round(height * ratio);
        canvas.style.width = `${width}px`;
        canvas.style.height = `${height}px`;
        ctx.setTransform(ratio, 0, 0, ratio, 0, 0);
        gap = width < 600 ? 24 : 30;
        dots = [];
        const offsetX = (width % gap) / 2, offsetY = (height % gap) / 2;
        for (let y = offsetY; y <= height; y += gap) {
            for (let x = offsetX; x <= width; x += gap) { const fade = edge(x, y); if (fade > 0.02) dots.push({ x, y, fade }); }
        }
        const count = Math.round(Math.min(26, Math.max(10, width * height / 70000)));
        walkers = Array.from({ length: count }, (_, i) => {
            const angle = Math.random() * Math.PI * 2, speed = 0.1 + Math.random() * 0.16;
            return { x: Math.random() * width, y: Math.random() * height, vx: Math.cos(angle) * speed, vy: Math.sin(angle) * speed, blue: i % 3 === 0, phase: Math.random() * 6.3 };
        });
        measureLogo();
    }

    function tap(x, y, strong = false) {
        pulses.push({ x, y, born: performance.now(), life: strong ? 2200 : 2800, reach: strong ? 240 : 170 + Math.random() * 90, kind: 'tap' });
        if (pulses.length > 8) pulses.shift();
    }
    function radar(now) { pulses.push({ x: centre.x, y: centre.y, born: now, life: 4200, reach: Math.min(560, Math.max(width, height) * 0.44), kind: 'radar' }); }
    // Taps happen near the edges, framing the content rather than sitting under it.
    function randomTap() {
        for (let i = 0; i < 12; i++) {
            const x = Math.random() * width, y = Math.random() * height;
            if (edge(x, y) > 0.5) return tap(x, y);
        }
    }

    function draw(now, step = 1) {
        const isDark = dark();
        const red = isDark ? RED_DARK : RED, blue = isDark ? BLUE_DARK : BLUE;
        ctx.clearRect(0, 0, width, height);
        pointer.x += (pointer.tx - pointer.x) * 0.14;
        pointer.y += (pointer.ty - pointer.y) * 0.14;
        pulses = pulses.filter((p) => now - p.born < p.life);
        // A ring started this frame can be a moment "ahead" of the frame clock: clamp, a negative radius throws.
        const rings = pulses.map((p) => { const t = Math.min(1, Math.max(0, (now - p.born) / p.life)); return { ...p, t, front: p.reach * (1 - (1 - t) ** 3) }; });

        // Radar sweep around the logo: a faint wedge turning once every 6 seconds, brightest at its leading edge.
        const sweepR = Math.min(520, Math.max(width, height) * 0.4);
        const angle = ((now - started) / 6000) * Math.PI * 2 - Math.PI / 2;
        if (ctx.createConicGradient) {
            const sweep = ctx.createConicGradient(angle - 0.9, centre.x, centre.y);
            sweep.addColorStop(0, rgba(red, 0));
            sweep.addColorStop(0.14, rgba(red, isDark ? 0.16 : 0.13));
            sweep.addColorStop(0.145, rgba(red, 0));
            sweep.addColorStop(1, rgba(red, 0));
            const fadeOut = ctx.createRadialGradient(centre.x, centre.y, 40, centre.x, centre.y, sweepR);
            ctx.save();
            ctx.beginPath(); ctx.arc(centre.x, centre.y, sweepR, 0, Math.PI * 2); ctx.clip();
            ctx.fillStyle = sweep; ctx.fillRect(centre.x - sweepR, centre.y - sweepR, sweepR * 2, sweepR * 2);
            ctx.globalCompositeOperation = 'destination-out'; // fades the wedge toward its rim
            fadeOut.addColorStop(0, 'rgba(0,0,0,0)'); fadeOut.addColorStop(1, 'rgba(0,0,0,1)');
            ctx.fillStyle = fadeOut; ctx.fillRect(centre.x - sweepR, centre.y - sweepR, sweepR * 2, sweepR * 2);
            ctx.restore();
        }
        // Fixed guide circles of the radar, very faint.
        ctx.lineWidth = 1;
        [0.38, 0.68, 1].forEach((k) => { ctx.strokeStyle = rgba(red, isDark ? 0.1 : 0.08); ctx.beginPath(); ctx.arc(centre.x, centre.y, sweepR * k, 0, Math.PI * 2); ctx.stroke(); });

        // Dots: only toward the edges; brighter around the pointer and where a ring is passing.
        for (const dot of dots) {
            let glow = 0;
            if (pointer.on) {
                const d = Math.hypot(dot.x - pointer.x, dot.y - pointer.y);
                if (d < 170) glow = (1 - d / 170) ** 2;
            }
            for (const p of rings) {
                const off = Math.abs(Math.hypot(dot.x - p.x, dot.y - p.y) - p.front);
                if (off < 22) glow = Math.max(glow, (1 - off / 22) * (1 - p.t) * (p.kind === 'radar' ? 0.7 : 1));
            }
            ctx.fillStyle = rgba(red, (isDark ? 0.32 : 0.28) * dot.fade + glow * 0.55);
            ctx.beginPath();
            ctx.arc(dot.x, dot.y, 1.2 + glow * 1.8, 0, Math.PI * 2);
            ctx.fill();
        }
        for (const p of rings) {
            ctx.strokeStyle = rgba(red, (1 - p.t) * (p.kind === 'radar' ? (isDark ? 0.3 : 0.24) : (isDark ? 0.4 : 0.34)));
            ctx.lineWidth = p.kind === 'radar' ? 1.3 : 1.5;
            ctx.beginPath(); ctx.arc(p.x, p.y, p.front, 0, Math.PI * 2); ctx.stroke();
        }

        // Presence points: crisp dots linked by fine lines when close; they step aside for the pointer.
        for (const w of walkers) {
            w.x += w.vx * step; w.y += w.vy * step;
            if (w.x < -20) w.x = width + 20; else if (w.x > width + 20) w.x = -20;
            if (w.y < -20) w.y = height + 20; else if (w.y > height + 20) w.y = -20;
            if (pointer.on) {
                const dx = w.x - pointer.x, dy = w.y - pointer.y, d = Math.hypot(dx, dy);
                if (d < 110 && d > 0.1) { w.x += dx / d * 0.5 * step; w.y += dy / d * 0.5 * step; }
            }
        }
        const link = width < 600 ? 120 : 170;
        for (let i = 0; i < walkers.length; i++) {
            const a = walkers[i];
            for (let j = i + 1; j < walkers.length; j++) {
                const b = walkers[j], d = Math.hypot(a.x - b.x, a.y - b.y);
                if (d > link) continue;
                const fade = Math.min(edge(a.x, a.y), edge(b.x, b.y));
                if (fade <= 0) continue;
                ctx.strokeStyle = rgba(a.blue && b.blue ? blue : red, (1 - d / link) * 0.3 * fade);
                ctx.lineWidth = 0.8;
                ctx.beginPath(); ctx.moveTo(a.x, a.y); ctx.lineTo(b.x, b.y); ctx.stroke();
            }
        }
        for (const w of walkers) {
            const fade = edge(w.x, w.y);
            if (fade <= 0) continue;
            ctx.fillStyle = rgba(w.blue ? blue : red, (isDark ? 0.8 : 0.66) * (0.8 + Math.sin(now / 800 + w.phase) * 0.2) * fade);
            ctx.beginPath(); ctx.arc(w.x, w.y, 2, 0, Math.PI * 2); ctx.fill();
        }
    }

    let last = 0;
    function loop(now) {
        if (!running) return;
        const step = last ? Math.min(3, (now - last) / 16.7) : 1; // the same speed at any frame rate
        last = now;
        if (now > nextPulse) { randomTap(); nextPulse = now + 2600 + Math.random() * 2400; }
        if (now > nextRadar) { radar(now); nextRadar = now + 3000; }
        draw(now, step);
        frame = requestAnimationFrame(loop);
    }
    function start() {
        if (running || reduce.matches || document.hidden) return;
        running = true;
        last = 0;
        frame = requestAnimationFrame(loop);
    }
    function stop() { running = false; cancelAnimationFrame(frame); }
    function still() {
        // Motion off: one calm picture (the radar with two rings, the network), no animation.
        stop();
        const now = performance.now();
        pulses = [];
        radar(now); radar(now);
        pulses[0].born = now - pulses[0].life * 0.3;
        pulses[1].born = now - pulses[1].life * 0.65;
        draw(now, 0);
    }
    function refresh() { layout(); if (reduce.matches) still(); else { draw(performance.now(), 0); start(); } }

    started = performance.now();
    window.addEventListener('pointermove', (event) => {
        pointer.tx = event.clientX; pointer.ty = event.clientY;
        if (!pointer.on) { pointer.x = pointer.tx; pointer.y = pointer.ty; pointer.on = true; }
    }, { passive: true });
    document.addEventListener('pointerleave', () => { pointer.on = false; });
    window.addEventListener('blur', () => { pointer.on = false; });
    window.addEventListener('pointerdown', (event) => { if (!reduce.matches) tap(event.clientX, event.clientY, true); }, { passive: true });
    let resizeTimer = 0;
    window.addEventListener('resize', () => { clearTimeout(resizeTimer); resizeTimer = setTimeout(refresh, 120); });
    window.addEventListener('scroll', () => { if (running) measureLogo(); }, { passive: true });
    document.addEventListener('visibilitychange', () => (document.hidden ? stop() : start()));
    reduce.addEventListener?.('change', refresh);
    darkQuery.addEventListener?.('change', () => { if (!running) draw(performance.now(), 0); });
    refresh();
    setTimeout(measureLogo, 900); // the logo animates in first; measure it again once it has settled
})();
