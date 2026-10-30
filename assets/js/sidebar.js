(() => {
    const shell = document.querySelector('.app-shell');
    const sidebar = document.getElementById('site-sidebar');
    const toggle = document.querySelector('.sidebar-toggle');
    if (!shell || !sidebar || !toggle) return;

    const mobile = window.matchMedia('(max-width: 800px)');
    const storageKey = 'campus-presence-sidebar-collapsed';

    const syncToggle = () => {
        const isOpen = mobile.matches
            ? shell.classList.contains('sidebar-open')
            : !shell.classList.contains('sidebar-hidden');
        toggle.setAttribute('aria-expanded', String(isOpen));
        toggle.setAttribute('aria-label', isOpen ? 'Hide navigation' : 'Show navigation');
        toggle.title = isOpen ? 'Hide navigation' : 'Show navigation';
        sidebar.setAttribute('aria-hidden', String(!isOpen));
        sidebar.inert = !isOpen;
    };

    const setViewportMode = () => {
        shell.classList.remove('sidebar-open');
        if (mobile.matches) {
            shell.classList.remove('sidebar-hidden');
        } else {
            shell.classList.toggle('sidebar-hidden', localStorage.getItem(storageKey) === 'true');
        }
        syncToggle();
    };

    let backdrop = shell.querySelector('.sidebar-backdrop');
    if (!backdrop) {
        backdrop = document.createElement('button');
        backdrop.type = 'button';
        backdrop.className = 'sidebar-backdrop';
        backdrop.setAttribute('aria-label', 'Close navigation');
        shell.appendChild(backdrop);
    }

    toggle.addEventListener('click', () => {
        if (mobile.matches) {
            shell.classList.toggle('sidebar-open');
        } else {
            shell.classList.toggle('sidebar-hidden');
            localStorage.setItem(storageKey, String(shell.classList.contains('sidebar-hidden')));
        }
        syncToggle();
    });

    backdrop.addEventListener('click', () => {
        shell.classList.remove('sidebar-open');
        syncToggle();
        toggle.focus();
    });

    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && mobile.matches && shell.classList.contains('sidebar-open')) {
            shell.classList.remove('sidebar-open');
            syncToggle();
            toggle.focus();
        }
    });

    mobile.addEventListener('change', setViewportMode);
    setViewportMode();

    // Every link loads a new page, which would put a long sidebar back at the top. Keep where it was scrolled to
    // (this tab only), and make sure the page you opened is in view.
    const scrollKey = 'campus-presence-sidebar-scroll';
    const scroller = () => [sidebar, sidebar.querySelector('.side-nav')].find((el) => el && el.scrollHeight > el.clientHeight + 1) || sidebar;
    const remember = () => { try { sessionStorage.setItem(scrollKey, String(Math.round(scroller().scrollTop))); } catch (_) { /* storage blocked */ } };
    try {
        const saved = Number(sessionStorage.getItem(scrollKey));
        if (saved > 0) scroller().scrollTop = saved;
    } catch (_) { /* storage blocked */ }
    const active = sidebar.querySelector('.side-link.is-active');
    if (active) {
        const box = scroller().getBoundingClientRect(), link = active.getBoundingClientRect();
        if (link.top < box.top || link.bottom > box.bottom) active.scrollIntoView({ block: 'nearest' });
    }
    sidebar.addEventListener('click', (event) => { if (event.target.closest('a[href]')) remember(); });
    window.addEventListener('pagehide', remember);
})();
