// Shared behaviour for the admin and user profile settings pages: unsaved-change tracking with a
// sticky save bar, a password strength meter, and a section menu that follows the scroll position.
(() => {
    const form = document.querySelector('[data-settings-form]');
    if (!form) return;
    const bar = form.querySelector('[data-save-bar]');
    const status = form.querySelector('[data-save-status]');
    const saveButton = form.querySelector('[data-save-button]');
    const discardButton = form.querySelector('[data-discard]');
    let dirty = false, submitting = false;

    function setDirty(on) {
        dirty = on;
        bar.classList.toggle('is-dirty', on);
        bar.classList.remove('is-ok', 'is-error');
        saveButton.disabled = !on;
        discardButton.hidden = !on;
        status.textContent = on ? 'You have unsaved changes' : 'All changes saved';
    }
    form.addEventListener('input', (event) => { if (!event.target.matches('[data-no-dirty]')) setDirty(true); });
    form.addEventListener('change', (event) => {
        // Choosing a photo only counts once a crop was applied (the cropper fires its own change then).
        if (event.target.matches('[data-crop-kind]') && !event.target.files.length) return;
        if (!event.target.matches('[data-no-dirty]')) setDirty(true);
    });
    discardButton.addEventListener('click', () => { submitting = true; location.reload(); });
    form.addEventListener('submit', () => {
        if (!form.checkValidity()) return;
        submitting = true;
        status.textContent = 'Saving…';
    });
    // Replace any handler left by a previous version of this page (pages are swapped without reloads).
    if (window.campusSettingsUnload) window.removeEventListener('beforeunload', window.campusSettingsUnload);
    window.campusSettingsUnload = (event) => { if (dirty && !submitting && document.body.contains(form)) { event.preventDefault(); event.returnValue = ''; } };
    window.addEventListener('beforeunload', window.campusSettingsUnload);

    // ---------- password strength and match ----------
    const password = form.querySelector('[data-password]');
    const confirm = form.querySelector('[data-password-confirm]');
    const meter = form.querySelector('[data-password-meter]');
    const hint = form.querySelector('[data-password-hint]');
    const match = form.querySelector('[data-password-match]');
    function strength(value) {
        if (!value) return 0;
        if (value.length < 12) return 1;
        let score = 1;
        if (value.length >= 16) score++;
        if (/[a-z]/.test(value) && /[A-Z]/.test(value)) score++;
        if (/\d/.test(value) && /[^A-Za-z0-9]/.test(value)) score++;
        return Math.min(4, score);
    }
    function syncPassword() {
        if (!password) return;
        const level = strength(password.value);
        meter.dataset.level = String(level);
        hint.textContent = ['Leave blank to keep your current password.', 'Too short: use at least 12 characters.', 'Fair: add capitals, numbers or symbols.', 'Good password.', 'Strong password.'][level];
        if (!confirm.value) { match.textContent = ''; match.dataset.state = ''; return; }
        const same = confirm.value === password.value;
        match.textContent = same ? 'Passwords match' : "Passwords don't match";
        match.dataset.state = same ? 'ok' : 'error';
    }
    if (password) { password.addEventListener('input', syncPassword); confirm.addEventListener('input', syncPassword); syncPassword(); }

    // ---------- section menu ----------
    const links = [...document.querySelectorAll('[data-settings-nav] a[href^="#"]')];
    const sections = links.map((link) => document.querySelector(link.getAttribute('href'))).filter(Boolean);
    const setCurrent = (id) => links.forEach((link) => link.toggleAttribute('aria-current', link.getAttribute('href') === `#${id}`));
    if ('IntersectionObserver' in window && sections.length) {
        const visible = new Map();
        const observer = new IntersectionObserver((entries) => {
            entries.forEach((entry) => visible.set(entry.target.id, entry.isIntersecting ? entry.intersectionRatio : 0));
            const best = sections.find((section) => (visible.get(section.id) || 0) > 0);
            if (best) setCurrent(best.id);
        }, { rootMargin: '-80px 0px -55% 0px', threshold: [0, 0.01] });
        sections.forEach((section) => observer.observe(section));
    }
    // Phone app: the menu becomes tabs and only the chosen section shows (one long page is hard to use on a phone).
    if (document.body.classList.contains('is-app') && sections.length) {
        const form = sections[0].closest('form');
        const show = (id, scroll) => {
            if (!sections.some((section) => section.id === id)) return false;
            sections.forEach((section) => section.classList.toggle('is-shown', section.id === id));
            setCurrent(id);
            const nav = document.querySelector('[data-settings-nav]');
            const tab = nav.querySelector(`a[href="#${id}"]`);
            if (tab) nav.scrollTo({ left: nav.scrollLeft + tab.getBoundingClientRect().left - nav.getBoundingClientRect().left - (nav.clientWidth - tab.offsetWidth) / 2, behavior: 'smooth' }); // only the tab row scrolls sideways
            if (scroll) nav.scrollIntoView({ block: 'start' });
            return true;
        };
        document.body.classList.add('settings-tabbed');
        if (!show(location.hash.slice(1), false)) show(sections[0].id, false);
        else requestAnimationFrame(() => document.querySelector('[data-settings-nav]').scrollIntoView({ block: 'start' }));
        // Links to a section (tabs, the card chip, a tapped notification) switch tabs instead of scrolling.
        document.addEventListener('click', (event) => {
            const link = event.target.closest('a[href^="#"]');
            if (!link || !show(link.getAttribute('href').slice(1), true)) return;
            event.preventDefault();
            history.replaceState(null, '', link.getAttribute('href'));
        });
        window.addEventListener('hashchange', () => show(location.hash.slice(1), true));
        // A required field on another tab: open that tab so the browser can point at it.
        form?.addEventListener('invalid', (event) => {
            const section = event.target.closest('.settings-sections > section');
            if (section && !section.classList.contains('is-shown')) show(section.id, false);
        }, true);
        return;
    }
    links.forEach((link) => link.addEventListener('click', () => setCurrent(link.getAttribute('href').slice(1))));
})();
