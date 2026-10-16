/**
 * Floating tool windows (the occupancy and evacuation simulations): drag by the title bar, Hide folds the window
 * to its bar and Show opens it again (double-clicking the bar does the same). Resizing is the CSS corner handle.
 *   <section class="sim-window" data-sim-window hidden>
 *     <header data-sim-drag> … <button data-sim-hide><svg><path/></svg><span class="visually-hidden">Hide</span></button></header>
 *     <div class="sim-window-body">…</div>
 *   </section>
 */
(() => {
    if (window.SimWindow) return;

    function attach(win) {
        const bar = win.querySelector('[data-sim-drag]');
        const hide = win.querySelector('[data-sim-hide]');
        function fold(folded) {
            win.classList.toggle('is-folded', folded);
            if (!hide) return;
            hide.setAttribute('aria-expanded', String(!folded));
            hide.title = folded ? 'Show' : 'Hide';
            const label = hide.querySelector('.visually-hidden');
            if (label) label.textContent = folded ? 'Show' : 'Hide';
            const icon = hide.querySelector('path');
            if (icon) icon.setAttribute('d', folded ? 'M6 15l6-6 6 6' : 'M6 12h12');
        }
        if (hide) hide.addEventListener('click', () => fold(!win.classList.contains('is-folded')));
        if (bar) {
            bar.addEventListener('dblclick', (event) => { if (!event.target.closest('button')) fold(!win.classList.contains('is-folded')); });
            bar.addEventListener('pointerdown', (event) => {
                if (event.button !== 0 || event.target.closest('button')) return;
                const box = win.getBoundingClientRect(), dx = event.clientX - box.left, dy = event.clientY - box.top;
                bar.setPointerCapture(event.pointerId);
                const move = (e) => {
                    const left = Math.min(Math.max(8, e.clientX - dx), window.innerWidth - Math.min(box.width, window.innerWidth - 16) - 8);
                    const top = Math.min(Math.max(8, e.clientY - dy), window.innerHeight - 48);
                    Object.assign(win.style, { left: `${left}px`, top: `${top}px`, right: 'auto', bottom: 'auto' });
                };
                const up = () => { bar.removeEventListener('pointermove', move); bar.removeEventListener('pointerup', up); bar.removeEventListener('pointercancel', up); };
                bar.addEventListener('pointermove', move);
                bar.addEventListener('pointerup', up);
                bar.addEventListener('pointercancel', up);
            });
        }
        return { fold, open: () => { win.hidden = false; fold(false); }, close: () => { win.hidden = true; } };
    }

    window.SimWindow = { attach };
})();
