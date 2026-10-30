// Landing page background: a quiet grid of dots in the brand red. Dots near the mouse (or a finger) glow, and now
// and then a soft ring spreads out like an ID card tapping a reader; clicking anywhere taps too. Stays faint behind
// the content, pauses while the tab is hidden, and is a still picture for people who turn motion off.
(() => {
    const canvas = document.querySelector('[data-landing-bg]');
    if (!canvas || !canvas.getContext) return;
    const ctx = canvas.getContext('2d');
    const reduce = window.matchMedia('(prefers-reduced-motion: reduce)');
    const darkQuery = window.matchMedia('(prefers-color-scheme: dark)');
    const dark = () => document.documentElement.dataset.theme === 'dark' || document.body.dataset.theme === 'dark' || (document.body.dataset.theme !== 'light' && darkQuery.matches);
    let width = 0, height = 0, ratio = 1, gap = 28, dots = [];
    let pointer = { x: -9999, y: -9999, tx: -9999, ty: -9999, on: false };
    let pulses = [], nextPulse = 0, frame = 0, running = false;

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
        const cx = width / 2, cy = height / 2;
        for (let y = offsetY; y <= height; y += gap) {
            for (let x = offsetX; x <= width; x += gap) {
                // Quieter under the middle, where the sign-in choices are, so the text always reads cleanly.
                const d = Math.hypot((x - cx) / Math.max(260, width * 0.28), (y - cy) / Math.max(260, height * 0.42));
                dots.push({ x, y, base: Math.min(1, 0.32 + Math.max(0, d - 0.55) * 0.9) });
            }
        }
    }

    function tap(x, y, strong = false) {
        pulses.push({ x, y, born: performance.now(), life: strong ? 2400 : 2800, reach: strong ? 260 : 200 + Math.random() * 120 });
        if (pulses.length > 6) pulses.shift();
    }
    // A random spot away from the middle, so the rings frame the content rather than sit under it.
    function randomTap() {
        for (let i = 0; i < 8; i++) {
            const x = Math.random() * width, y = Math.random() * height;
            if (Math.abs(x - width / 2) > Math.min(300, width * 0.3) || Math.abs(y - height / 2) > height * 0.36) return tap(x, y);
        }
        tap(Math.random() * width, Math.random() * height);
    }

    function draw(now) {
        const isDark = dark();
        const [r, g, b] = isDark ? [232, 136, 144] : [180, 80, 90];
        const baseAlpha = isDark ? 0.3 : 0.26;
        ctx.clearRect(0, 0, width, height);
        // Ease the glow after the pointer, so it trails smoothly.
        pointer.x += (pointer.tx - pointer.x) * 0.16;
        pointer.y += (pointer.ty - pointer.y) * 0.16;
        const live = pulses.filter((p) => now - p.born < p.life);
        pulses = live;
        for (const dot of dots) {
            let glow = 0;
            if (pointer.on) {
                const d = Math.hypot(dot.x - pointer.x, dot.y - pointer.y);
                if (d < 170) glow = Math.max(glow, (1 - d / 170) ** 2);
            }
            for (const p of live) {
                const t = (now - p.born) / p.life;
                const front = p.reach * (1 - (1 - t) ** 3); // eases out
                const d = Math.hypot(dot.x - p.x, dot.y - p.y);
                const band = Math.abs(d - front);
                if (band < 22) glow = Math.max(glow, (1 - band / 22) * (1 - t) * 0.95);
                if (d < 10 && t < 0.3) glow = Math.max(glow, 1 - t / 0.3); // the tap itself
            }
            const alpha = baseAlpha * dot.base + glow * (isDark ? 0.55 : 0.5);
            const size = 1.3 + glow * 1.9;
            ctx.fillStyle = `rgba(${r}, ${g}, ${b}, ${alpha.toFixed(3)})`;
            ctx.beginPath();
            ctx.arc(dot.x, dot.y, size, 0, Math.PI * 2);
            ctx.fill();
        }
        // A thin ring for each tap, on top of the dots.
        for (const p of live) {
            const t = (now - p.born) / p.life;
            const front = p.reach * (1 - (1 - t) ** 3);
            ctx.strokeStyle = `rgba(${r}, ${g}, ${b}, ${((1 - t) * (isDark ? 0.38 : 0.34)).toFixed(3)})`;
            ctx.lineWidth = 1.2;
            ctx.beginPath();
            ctx.arc(p.x, p.y, front, 0, Math.PI * 2);
            ctx.stroke();
        }
    }

    function loop(now) {
        if (!running) return;
        if (now > nextPulse) { randomTap(); nextPulse = now + 1800 + Math.random() * 1800; }
        draw(now);
        frame = requestAnimationFrame(loop);
    }
    function start() {
        if (running || reduce.matches || document.hidden) return;
        running = true;
        frame = requestAnimationFrame(loop);
    }
    function stop() { running = false; cancelAnimationFrame(frame); }
    function still() {
        // Motion off: one calm picture with a couple of rings, no animation.
        stop();
        pulses = [];
        const now = performance.now();
        tap(width * 0.18, height * 0.3);
        tap(width * 0.84, height * 0.72);
        pulses.forEach((p) => { p.born = now - p.life * 0.45; });
        draw(now);
    }
    function refresh() { layout(); if (reduce.matches) still(); else { draw(performance.now()); start(); } }

    window.addEventListener('pointermove', (event) => {
        pointer.tx = event.clientX; pointer.ty = event.clientY;
        if (!pointer.on) { pointer.x = pointer.tx; pointer.y = pointer.ty; pointer.on = true; }
    }, { passive: true });
    document.addEventListener('pointerleave', () => { pointer.on = false; });
    window.addEventListener('blur', () => { pointer.on = false; });
    window.addEventListener('pointerdown', (event) => { if (!reduce.matches) tap(event.clientX, event.clientY, true); }, { passive: true });
    let resizeTimer = 0;
    window.addEventListener('resize', () => { clearTimeout(resizeTimer); resizeTimer = setTimeout(refresh, 120); });
    document.addEventListener('visibilitychange', () => (document.hidden ? stop() : start()));
    reduce.addEventListener?.('change', refresh);
    darkQuery.addEventListener?.('change', () => { if (!running) draw(performance.now()); });
    refresh();
    if (!reduce.matches) setTimeout(() => tap(width * 0.22, height * 0.32), 500); // a first tap soon after opening
})();
