// Shared behaviour for the admin and user profile settings pages: unsaved-change tracking with a
// sticky save bar, a password strength meter, and tabs that show one section at a time.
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
    const current = form.querySelector('[data-password-current]');
    const currentRequired = current?.required;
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
        // Setting a new password needs the current one.
        if (current) current.required = currentRequired || password.value !== '';
        if (!confirm.value) { match.textContent = ''; match.dataset.state = ''; return; }
        const same = confirm.value === password.value;
        match.textContent = same ? 'Passwords match' : "Passwords don't match";
        match.dataset.state = same ? 'ok' : 'error';
    }
    if (password) { password.addEventListener('input', syncPassword); confirm.addEventListener('input', syncPassword); syncPassword(); }

    // ---------- profile photo: show the photo guidelines before the file picker opens ----------
    const photoGuide = document.getElementById('photo-guide');
    const photoInput = document.getElementById('profile_picture');
    if (photoGuide && photoInput) {
        document.querySelectorAll('label[for="profile_picture"]').forEach((label) => label.addEventListener('click', (event) => {
            event.preventDefault();
            photoGuide.showModal();
        }));
        photoGuide.querySelector('[data-photo-guide-cancel]').addEventListener('click', () => photoGuide.close());
        photoGuide.querySelector('[data-photo-guide-choose]').addEventListener('click', () => { photoGuide.close(); photoInput.click(); });
        photoGuide.addEventListener('click', (event) => { if (event.target === photoGuide) photoGuide.close(); });
    }

    // ---------- small dialogs (e.g. staff "Forgot your password?") ----------
    document.querySelectorAll('[data-open-dialog]').forEach((button) => button.addEventListener('click', () => document.getElementById(button.dataset.openDialog)?.showModal()));
    document.querySelectorAll('dialog [data-dialog-close]').forEach((button) => button.addEventListener('click', () => button.closest('dialog').close()));

    // ---------- tabs: one section at a time (a long page of every setting is hard to scan) ----------
    const links = [...document.querySelectorAll('[data-settings-nav] a[href^="#"]')];
    const sections = links.map((link) => document.querySelector(link.getAttribute('href'))).filter(Boolean);
    const setCurrent = (id) => links.forEach((link) => link.toggleAttribute('aria-current', link.getAttribute('href') === `#${id}`));
    if (sections.length) {
        const form = sections[0].closest('form');
        const show = (id, scroll) => {
            if (!sections.some((section) => section.id === id)) return false;
            sections.forEach((section) => section.classList.toggle('is-shown', section.id === id));
            setCurrent(id);
            const nav = document.querySelector('[data-settings-nav]');
            const tab = nav.querySelector(`a[href="#${id}"]`);
            // The underline slides from the old tab to the new one.
            let glider = nav.querySelector('.settings-nav-glider');
            if (!glider) { glider = document.createElement('span'); glider.className = 'settings-nav-glider'; glider.setAttribute('aria-hidden', 'true'); nav.append(glider); nav.classList.add('has-glider'); }
            if (tab) glider.style.cssText = `left:${tab.offsetLeft}px;width:${tab.offsetWidth}px`;
            if (tab) nav.scrollTo({ left: nav.scrollLeft + tab.getBoundingClientRect().left - nav.getBoundingClientRect().left - (nav.clientWidth - tab.offsetWidth) / 2, behavior: 'smooth' }); // only the tab row scrolls sideways
            if (scroll && nav.getBoundingClientRect().top < 0) nav.scrollIntoView({ block: 'start' });
            return true;
        };
        document.body.classList.add('settings-tabbed');
        // Keep the underline under the open tab when the window is resized.
        window.addEventListener('resize', () => { const open = sections.find((section) => section.classList.contains('is-shown')); if (open) show(open.id, false); });
        // Opens the tab from the address (#security after a password error), else one that needs attention, else the first.
        const attention = sections.find((section) => section.classList.contains('settings-card-attention'));
        if (!show(location.hash.slice(1), false) && !(attention && show(attention.id, false))) show(sections[0].id, false);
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
    }
})();
