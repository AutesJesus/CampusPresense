// Printing for the staff portal: the top bar's Print button and Ctrl+P give the same clean page (the print
// stylesheet adds the Campus Presense header and footer, and turns maps and wide tables to landscape).
// Pages with a map listen for "campus:print" to fit it to the paper, and "campus:print-done" to put it back.
// Also runs the top bar's clock and its "/" (or Ctrl+K) search shortcut.
(() => {
    const body = document.body;
    let printing = false;
    const stamp = () => {
        const text = new Date().toLocaleString([], { month: 'short', day: 'numeric', year: 'numeric', hour: 'numeric', minute: '2-digit' });
        document.querySelectorAll('[data-print-time]').forEach((time) => { time.textContent = text; });
    };
    function prepare() {
        if (printing) return;
        printing = true;
        stamp();
        body.classList.add('is-printing');
        document.dispatchEvent(new CustomEvent('campus:print'));
    }
    function finish() {
        if (!printing) return;
        printing = false;
        body.classList.remove('is-printing');
        document.dispatchEvent(new CustomEvent('campus:print-done'));
    }
    /** Print from a button: lay the page out for paper first and give map tiles a moment to load. */
    window.campusPrint = () => {
        if (printing) return; // already on its way to the print window
        prepare();
        setTimeout(() => window.print(), document.querySelector('.leaflet-container') ? 900 : 60);
    };
    window.addEventListener('beforeprint', prepare); // Ctrl+P or the browser menu
    window.addEventListener('afterprint', finish);
    document.addEventListener('click', (event) => {
        if (event.target.closest('[data-print-page]')) window.campusPrint();
    });

    // Top bar clock, to the minute.
    const clock = document.querySelector('[data-topbar-clock]');
    if (clock) {
        const tick = () => { clock.textContent = new Date().toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' }); };
        tick();
        setTimeout(() => { tick(); setInterval(tick, 60000); }, (60 - new Date().getSeconds()) * 1000);
    }
    // "/" or Ctrl+K jumps to the top bar search (not while typing, and not where the page uses "/" itself).
    const search = document.querySelector('[data-topbar-search]');
    if (search) document.addEventListener('keydown', (event) => {
        const slash = event.key === '/' && !event.ctrlKey && !event.metaKey && !event.altKey;
        const ctrlK = (event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'k';
        if (!slash && !ctrlK) return;
        if (event.target.closest?.('input, textarea, select, [contenteditable]') || document.querySelector('dialog[open]')) return;
        if (slash && document.querySelector('[data-key="/"]')) return; // e.g. Map Manager's own place search
        event.preventDefault();
        search.focus();
        search.select();
    });
})();
