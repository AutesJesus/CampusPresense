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
})();
