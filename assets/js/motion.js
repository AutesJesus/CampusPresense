// Motion for the whole app: page entrances, sliding tab highlights and counting numbers.
// The rest (dialogs, dropdowns, page-to-page transitions) is CSS; see "Motion" in style.css.
// Everything is skipped when the person has asked their device to reduce motion.
(() => {
    if (window.campusMotion) return;
    window.campusMotion = true;
    const reduced = window.matchMedia('(prefers-reduced-motion: reduce)');

    // ---------- page entrance ----------
    // Layouts render <body class="page-enter">, so content rises in on the first paint without a flash.
    // The class is removed afterwards, so content swapped in later (live updates) doesn't re-animate.
    const endEntrance = () => document.body.classList.remove('page-enter');
    if (reduced.matches) endEntrance(); else setTimeout(endEntrance, 900);

    // ---------- numbers count up to their value ----------
    function countUp(root) {
        if (reduced.matches) return;
        root.querySelectorAll('.history-stat strong, .dash-kpi strong, [data-live-metric]').forEach((el) => {
            const text = el.textContent.trim();
            if (!/^\d{1,3}(,\d{3})*$|^\d+$/.test(text) || el.children.length) return;
            const target = Number(text.replace(/,/g, ''));
            if (target < 2) return;
            const format = (n) => text.includes(',') || target >= 1000 ? n.toLocaleString() : String(n);
            const duration = Math.min(900, 350 + target * 4);
            const start = performance.now();
            let written = format(0);
            el.textContent = written;
            const step = (now) => {
                // Something else (a live update) changed the number: leave it alone.
                if (el.textContent !== written) return;
                const t = Math.min(1, (now - start) / duration);
                written = format(Math.round(target * (1 - Math.pow(1 - t, 3))));
                el.textContent = written;
                if (t < 1) requestAnimationFrame(step);
            };
            requestAnimationFrame(step);
        });
    }

    // ---------- sliding highlight for tabs ----------
    // A "glider" sits behind the selected tab and slides to the next one instead of jumping.
    function placeGlider(list) {
        const glider = list.querySelector(':scope > .tab-glider');
        const selected = list.querySelector('[role="tab"][aria-selected="true"]');
        if (!glider || !selected || !selected.offsetWidth) return;
        glider.style.width = `${selected.offsetWidth}px`;
        glider.style.height = `${selected.offsetHeight}px`;
        glider.style.transform = `translate(${selected.offsetLeft}px, ${selected.offsetTop}px)`;
    }
    function initTabs(root) {
        root.querySelectorAll('[role="tablist"]').forEach((list) => {
            if (list.querySelector(':scope > .tab-glider')) return;
            const glider = document.createElement('span');
            glider.className = 'tab-glider';
            glider.setAttribute('aria-hidden', 'true');
            list.prepend(glider);
            list.classList.add('has-glider');
            placeGlider(list);
            // Turn the slide on only after the first placement, so it doesn't fly in from the corner.
            requestAnimationFrame(() => requestAnimationFrame(() => list.classList.add('glider-ready')));
            new MutationObserver(() => placeGlider(list)).observe(list, { subtree: true, attributes: true, attributeFilter: ['aria-selected'] });
            // Tabs inside a closed dialog have no size yet; place the glider once they do.
            if (window.ResizeObserver) new ResizeObserver(() => placeGlider(list)).observe(list);
        });
    }

    function enter(root) {
        initTabs(root);
        countUp(root);
    }
    enter(document);
    // Content swapped in by a form (filters, saves): set up its tabs; numbers count only on real page changes.
    document.addEventListener('campus:ajax-updated', (event) => {
        initTabs(event.target);
        if (!event.detail || !event.detail.quiet) countUp(event.target);
    });
})();
