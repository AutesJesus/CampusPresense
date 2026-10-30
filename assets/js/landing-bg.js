// Landing page background, in the brand colours:
//  - a dot grid with slow diagonal bands of light sweeping across it, glowing around the mouse (or a finger);
//  - "presence" points drifting about and linking up when close, like people moving around campus;
//  - radar rings pulsing out of the logo, and now and then a card "tap" ring somewhere (clicking anywhere taps too).
// Quieter under the middle so the text always reads cleanly. Pauses while the tab is hidden, and is a still
// picture for people who turn motion off.
(() => {
    const canvas = document.querySelector('[data-landing-bg]');
    if (!canvas || !canvas.getContext) return;
    const ctx = canvas.getContext('2d');
    const reduce = window.matchMedia('(prefers-reduced-motion: reduce)');
    const darkQuery = window.matchMedia('(prefers-color-scheme: dark)');
    const dark = () => document.documentElement.dataset.theme === 'dark' || document.body.dataset.theme === 'dark' || (document.body.dataset.theme !== 'light' && darkQuery.matches);
    const RED = [180, 80, 90], RED_DARK = [232, 136, 144], BLUE = [74, 110, 170], BLUE_DARK = [140, 170, 220];
    let width = 0, height = 0, ratio = 1, gap = 28, dots = [], walkers = [];
    let pointer = { x: -9999, y: -9999, tx: -9999, ty: -9999, on: false };
    let pulses = [], nextPulse = 0, nextRadar = 0, frame = 0, running = false;
    let centre = { x: 0, y: 0 };
    const rgba = ([r, g, b], a) => `rgba(${r}, ${g}, ${b}, ${Math.max(0, Math.min(1, a)).toFixed(3)})`;

    /** How much to quiet things near the middle (0 under the content, 1 at the edges). */
    function edge(x, y) {
        const d = Math.hypot((x - width / 2) / Math.max(250, width * 0.24), (y - height / 2) / Math.max(250, height * 0.4));
        return Math.max(0.18, Math.min(1, (d - 0.45) * 1.1));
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
        gap = width < 600 ? 24 : 28;
        dots = [];
        const offsetX = (width % gap) / 2, offsetY = (height % gap) / 2;
        for (let y = offsetY; y <= height; y += gap) {
            for (let x = offsetX; x <= width; x += gap) dots.push({ x, y, base: edge(x, y) });
        }
        // Drifting "people": more on big screens, a few on phones.
        const count = Math.round(Math.min(46, Math.max(14, width * height / 42000)));
        walkers = Array.from({ length: count }, (_, i) => {
            const angle = Math.random() * Math.PI * 2, speed = 0.12 + Math.random() * 0.22;
            return { x: Math.random() * width, y: Math.random() * height, vx: Math.cos(angle) * speed, vy: Math.sin(angle) * speed, blue: i % 3 === 0, r: 1.6 + Math.random() * 1.4, phase: Math.random() * 6.3 };
        });
        const mark = document.querySelector('.landing-mark');
        const box = mark ? mark.getBoundingClientRect() : null;
        centre = box && box.width ? { x: box.left + box.width / 2, y: box.top + box.height / 2 } : { x: width / 2, y: height * 0.22 };
    }

    function tap(x, y, strong = false) {
        pulses.push({ x, y, born: performance.now(), life: strong ? 2400 : 3000, reach: strong ? 280 : 220 + Math.random() * 140, kind: 'tap' });
        if (pulses.length > 9) pulses.shift();
    }
    function radar(now) { pulses.push({ x: centre.x, y: centre.y, born: now, life: 3600, reach: Math.min(520, Math.max(width, height) * 0.42), kind: 'radar' }); }
    // A random spot away from the middle, so the rings frame the content rather than sit under it.
    function randomTap() {
        for (let i = 0; i < 8; i++) {
            const x = Math.random() * width, y = Math.random() * height;
            if (Math.abs(x - width / 2) > Math.min(320, width * 0.3) || Math.abs(y - height / 2) > height * 0.36) return tap(x, y);
        }
        tap(Math.random() * width, Math.random() * height);
    }

    function draw(now, step = 1) {
        const isDark = dark();
        const red = isDark ? RED_DARK : RED, blue = isDark ? BLUE_DARK : BLUE;
        ctx.clearRect(0, 0, width, height);
        pointer.x += (pointer.tx - pointer.x) * 0.16;
        pointer.y += (pointer.ty - pointer.y) * 0.16;
        pulses = pulses.filter((p) => now - p.born < p.life);
        // A ring started this frame can be a moment "ahead" of the frame clock: clamp, a negative radius throws.
        const rings = pulses.map((p) => { const t = Math.min(1, Math.max(0, (now - p.born) / p.life)); return { ...p, t, front: p.reach * (1 - (1 - t) ** 3) }; });

        // Dots: a base, slow diagonal bands of light, the pointer glow and the ring fronts.
        const baseAlpha = isDark ? 0.22 : 0.2;
        for (const dot of dots) {
            const band = Math.max(0, Math.sin((dot.x * 0.8 + dot.y) / 170 - now / 1400)) ** 8;
            let glow = band * 0.55;
            if (pointer.on) {
                const d = Math.hypot(dot.x - pointer.x, dot.y - pointer.y);
                if (d < 180) glow = Math.max(glow, (1 - d / 180) ** 2);
            }
            for (const p of rings) {
                const d = Math.hypot(dot.x - p.x, dot.y - p.y);
                const off = Math.abs(d - p.front);
                if (off < 24) glow = Math.max(glow, (1 - off / 24) * (1 - p.t) * (p.kind === 'radar' ? 0.75 : 1));
            }
            ctx.fillStyle = rgba(red, (baseAlpha + glow * 0.55) * (glow > band * 0.55 ? Math.max(dot.base, 0.55) : dot.base));
            ctx.beginPath();
            ctx.arc(dot.x, dot.y, 1.25 + glow * 2, 0, Math.PI * 2);
            ctx.fill();
        }

        // Ring lines on top: radar rings from the logo, tap rings elsewhere.
        for (const p of rings) {
            const strength = p.kind === 'radar' ? (isDark ? 0.34 : 0.3) : (isDark ? 0.42 : 0.38);
            ctx.strokeStyle = rgba(red, (1 - p.t) * strength);
            ctx.lineWidth = p.kind === 'radar' ? 1.4 : 1.6;
            ctx.beginPath();
            ctx.arc(p.x, p.y, p.front, 0, Math.PI * 2);
            ctx.stroke();
        }

        // Presence network: points drift, bounce off the edges, and link up when close (stronger near the pointer).
        for (const w of walkers) {
            w.x += w.vx * step; w.y += w.vy * step;
            if (w.x < -20) w.x = width + 20; else if (w.x > width + 20) w.x = -20;
            if (w.y < -20) w.y = height + 20; else if (w.y > height + 20) w.y = -20;
            if (pointer.on) {
                const dx = w.x - pointer.x, dy = w.y - pointer.y, d = Math.hypot(dx, dy);
                if (d < 120 && d > 0.1) { w.x += dx / d * 0.6 * step; w.y += dy / d * 0.6 * step; } // step aside for the pointer
            }
        }
        const link = width < 600 ? 110 : 150;
        ctx.lineWidth = 1;
        for (let i = 0; i < walkers.length; i++) {
            const a = walkers[i];
            for (let j = i + 1; j < walkers.length; j++) {
                const b = walkers[j], d = Math.hypot(a.x - b.x, a.y - b.y);
                if (d > link) continue;
                const near = pointer.on ? Math.max(0, 1 - Math.hypot((a.x + b.x) / 2 - pointer.x, (a.y + b.y) / 2 - pointer.y) / 260) : 0;
                ctx.strokeStyle = rgba(a.blue && b.blue ? blue : red, (1 - d / link) * (0.2 + near * 0.3) * Math.min(edge(a.x, a.y), edge(b.x, b.y)) * 1.4);
                ctx.beginPath(); ctx.moveTo(a.x, a.y); ctx.lineTo(b.x, b.y); ctx.stroke();
            }
        }
        for (const w of walkers) {
            const twinkle = 0.75 + Math.sin(now / 700 + w.phase) * 0.25;
            const fade = edge(w.x, w.y);
            ctx.fillStyle = rgba(w.blue ? blue : red, (isDark ? 0.75 : 0.62) * twinkle * fade);
            ctx.beginPath(); ctx.arc(w.x, w.y, w.r, 0, Math.PI * 2); ctx.fill();
            ctx.fillStyle = rgba(w.blue ? blue : red, 0.1 * twinkle * fade); // a soft halo
            ctx.beginPath(); ctx.arc(w.x, w.y, w.r * 4.5, 0, Math.PI * 2); ctx.fill();
        }
    }

    let last = 0;
    function loop(now) {
        if (!running) return;
        const step = last ? Math.min(3, (now - last) / 16.7) : 1; // the same speed at any frame rate
        last = now;
        if (now > nextPulse) { randomTap(); nextPulse = now + 1500 + Math.random() * 1500; }
        if (now > nextRadar) { radar(now); nextRadar = now + 2600; }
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
        // Motion off: one calm picture (two rings from the logo, a tap ring and the network), no animation.
        stop();
        const now = performance.now();
        pulses = [];
        radar(now); radar(now);
        pulses[0].born = now - pulses[0].life * 0.35;
        pulses[1].born = now - pulses[1].life * 0.7;
        tap(width * 0.16, height * 0.7);
        pulses[2].born = now - pulses[2].life * 0.45;
        draw(now, 0);
    }
    function refresh() { layout(); if (reduce.matches) still(); else { draw(performance.now(), 0); start(); } }

    window.addEventListener('pointermove', (event) => {
        pointer.tx = event.clientX; pointer.ty = event.clientY;
        if (!pointer.on) { pointer.x = pointer.tx; pointer.y = pointer.ty; pointer.on = true; }
    }, { passive: true });
    document.addEventListener('pointerleave', () => { pointer.on = false; });
    window.addEventListener('blur', () => { pointer.on = false; });
    window.addEventListener('pointerdown', (event) => { if (!reduce.matches) tap(event.clientX, event.clientY, true); }, { passive: true });
    let resizeTimer = 0;
    window.addEventListener('resize', () => { clearTimeout(resizeTimer); resizeTimer = setTimeout(refresh, 120); });
    window.addEventListener('scroll', () => { if (!running) return; const mark = document.querySelector('.landing-mark'); const box = mark && mark.getBoundingClientRect(); if (box && box.width) centre = { x: box.left + box.width / 2, y: box.top + box.height / 2 }; }, { passive: true });
    document.addEventListener('visibilitychange', () => (document.hidden ? stop() : start()));
    reduce.addEventListener?.('change', refresh);
    darkQuery.addEventListener?.('change', () => { if (!running) draw(performance.now(), 0); });
    refresh();
    // The logo animates in first; measure it again once it has settled.
    setTimeout(() => { const mark = document.querySelector('.landing-mark'); const box = mark && mark.getBoundingClientRect(); if (box && box.width) centre = { x: box.left + box.width / 2, y: box.top + box.height / 2 }; }, 900);
})();
