// The Terms / Privacy / About popup: any [data-info-open="terms|privacy|about"] link opens it on that tab.
// Opening a page with #terms, #privacy or #about in the address opens it too (the old page addresses do that).
(() => {
    if (window.campusInfoDialog) return;
    window.campusInfoDialog = true;
    const dialog = document.getElementById('info-dialog');
    if (!dialog) return;
    const tabs = [...dialog.querySelectorAll('[data-info-tab]')];
    const body = dialog.querySelector('.info-dialog-body');
    const smooth = () => (window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth');

    function show(name, section) {
        if (!tabs.some((tab) => tab.dataset.infoTab === name)) name = 'terms';
        tabs.forEach((tab) => {
            const on = tab.dataset.infoTab === name;
            tab.setAttribute('aria-selected', String(on));
            tab.tabIndex = on ? 0 : -1;
            document.getElementById(tab.getAttribute('aria-controls')).hidden = !on;
        });
        if (!dialog.open) dialog.showModal();
        const target = section ? document.getElementById(section) : null;
        if (target) target.scrollIntoView({ block: 'start', behavior: smooth() });
        else body.scrollTop = 0;
    }

    document.addEventListener('click', (event) => {
        const opener = event.target.closest('[data-info-open]');
        if (opener) {
            event.preventDefault();
            show(opener.dataset.infoOpen, opener.dataset.infoSection);
            return;
        }
        if (!dialog.contains(event.target)) return;
        const tab = event.target.closest('[data-info-tab]');
        if (tab) { show(tab.dataset.infoTab); return; }
        if (event.target.closest('[data-info-close]')) { dialog.close(); return; }
        // "On this page" links scroll inside the popup instead of changing the address.
        const jump = event.target.closest('.legal-toc a[href^="#"]');
        if (jump) {
            event.preventDefault();
            document.getElementById(jump.hash.slice(1))?.scrollIntoView({ block: 'start', behavior: smooth() });
            return;
        }
        // A click on the dimmed backdrop (outside the panel) closes it.
        if (event.target === dialog) dialog.close();
    });

    // Arrow keys move between the tabs.
    dialog.querySelector('[role="tablist"]').addEventListener('keydown', (event) => {
        const index = tabs.indexOf(document.activeElement);
        if (index < 0 || !['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) return;
        event.preventDefault();
        const next = event.key === 'Home' ? 0 : event.key === 'End' ? tabs.length - 1 : (index + (event.key === 'ArrowRight' ? 1 : -1) + tabs.length) % tabs.length;
        show(tabs[next].dataset.infoTab);
        tabs[next].focus();
    });

    const fromAddress = location.hash.slice(1);
    if (['terms', 'privacy', 'about'].includes(fromAddress)) {
        history.replaceState(history.state, '', location.pathname + location.search);
        show(fromAddress);
    } else if (dialog.dataset.openTab) {
        show(dialog.dataset.openTab);
    }
})();
