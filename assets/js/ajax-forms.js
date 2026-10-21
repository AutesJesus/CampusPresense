// Forms with data-confirm ask first (before any other handler sends them). Forms with data-send-once lock their
// button after the first press ("Sending…"), so a slow connection can't send the same thing twice.
(() => {
    if (window.campusFormGuards) return;
    window.campusFormGuards = true;
    document.addEventListener('submit', (event) => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement)) return;
        if (form.dataset.confirm && !window.confirm(form.dataset.confirm)) { event.preventDefault(); event.stopImmediatePropagation(); return; }
        if (!form.hasAttribute('data-send-once')) return;
        if (form.dataset.sending === '1') { event.preventDefault(); event.stopImmediatePropagation(); return; }
        form.dataset.sending = '1';
        // A moment later, so the pressed button's own name and value are still sent with the form.
        setTimeout(() => form.querySelectorAll('button[type="submit"], button:not([type])').forEach((button) => {
            button.dataset.label = button.innerHTML;
            button.disabled = true;
            if (button.textContent.trim()) button.textContent = 'Sending…';
        }), 0);
        // If the page doesn't change (no connection), let them try again after a while.
        setTimeout(() => {
            form.dataset.sending = '';
            form.querySelectorAll('button[data-label]').forEach((button) => { button.disabled = false; button.innerHTML = button.dataset.label; });
        }, 20000);
    }, true);
})();

(() => {
    if (window.campusAjaxFormsReady) return;
    window.campusAjaxFormsReady = true;

    const setBusy = (form, busy) => {
        form.toggleAttribute('aria-busy', busy);
        form.querySelectorAll('button[type="submit"], input[type="submit"]').forEach((button) => {
            if (busy) {
                button.dataset.ajaxWasDisabled = button.disabled ? '1' : '0';
                button.disabled = true;
            } else {
                button.disabled = button.dataset.ajaxWasDisabled === '1';
                delete button.dataset.ajaxWasDisabled;
            }
        });
    };

    const showError = (form, message) => {
        let alert = form.querySelector('[data-ajax-error]');
        if (!alert) {
            alert = document.createElement('div');
            alert.className = 'alert alert-error';
            alert.dataset.ajaxError = '';
            alert.setAttribute('role', 'alert');
            form.prepend(alert);
        }
        alert.textContent = message;
    };

    const runPageScripts = async (container) => {
        const scripts = [...container.querySelectorAll('script')];
        for (const oldScript of scripts) {
            const script = document.createElement('script');
            for (const attribute of oldScript.attributes) script.setAttribute(attribute.name, attribute.value);
            if (oldScript.src) {
                script.async = false;
                await new Promise((resolve) => {
                    script.addEventListener('load', resolve, { once: true });
                    script.addEventListener('error', resolve, { once: true });
                    oldScript.replaceWith(script);
                });
            } else {
                script.textContent = `(function () {\n${oldScript.textContent}\n}).call(window);`;
                oldScript.replaceWith(script);
            }
        }
    };

    // Read form settings from attributes: a field named "action", "method" or "target"
    // shadows form.action / form.method / form.target with the <input> element itself.
    const formAttribute = (form, name, fallback = '') => {
        const value = HTMLFormElement.prototype.getAttribute.call(form, name);
        return value === null || value.trim() === '' ? fallback : value.trim();
    };

    const addCsrfTokens = (container) => {
        const token = document.querySelector('meta[name="csrf-token"]')?.content;
        if (!token) return;
        container.querySelectorAll('form').forEach((form) => {
            if (formAttribute(form, 'method', 'get').toLowerCase() !== 'post' || form.querySelector('input[name="_csrf"]')) return;
            const input = document.createElement('input');
            input.type = 'hidden';
            input.name = '_csrf';
            input.value = token;
            form.appendChild(input);
        });
    };

    // Only the main content is swapped, so bring the sidebar (counts, name, photo) and the bell
    // badge up to date from the new page as well; otherwise they would stay stale until a reload.
    const syncChrome = (nextDocument) => {
        ['.side-nav', '.sidebar-account'].forEach((selector) => {
            const current = document.querySelector(selector), next = nextDocument.querySelector(selector);
            if (!current || !next) return;
            current.replaceChildren(...next.childNodes);
            addCsrfTokens(current);
        });
        const badge = nextDocument.querySelector('[data-bell-badge]');
        if (badge) {
            const count = badge.hidden ? 0 : Number(badge.textContent.replace('+', '')) || 0;
            document.dispatchEvent(new CustomEvent('campus:bell-count', { detail: { count } }));
        }
    };

    const updatePage = async (response, form, { quiet = false } = {}) => {
        const responseUrl = new URL(response.url, location.href);
        if (!response.ok) throw new Error(`The server returned error ${response.status} (${responseUrl.pathname}). Your changes may not have been saved. Reload the page and check before trying again.`);
        if (responseUrl.origin !== location.origin) throw new Error('The server redirected to a different site.');
        const markup = await response.text();
        const nextDocument = new DOMParser().parseFromString(markup, 'text/html');
        const currentMain = document.querySelector('main.app-content');
        const nextMain = nextDocument.querySelector('main.app-content');

        if (!currentMain || !nextMain || responseUrl.pathname !== location.pathname) {
            // A quiet refresh never navigates away (for example after the session expired).
            if (!quiet) location.assign(responseUrl.href);
            return;
        }

        document.title = nextDocument.title;
        document.body.dataset.theme = nextDocument.body.dataset.theme || document.body.dataset.theme;
        addCsrfTokens(nextMain);
        const scrollY = window.scrollY;
        const swap = () => {
            currentMain.replaceChildren(...nextMain.childNodes);
            syncChrome(nextDocument);
        };
        // A visible update crossfades (see "Motion" in style.css); quiet refreshes just swap.
        if (!quiet && document.startViewTransition && !window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
            await document.startViewTransition(swap).updateCallbackDone;
        } else {
            swap();
        }
        if (quiet) history.replaceState(history.state, '', responseUrl.href); else history.pushState({}, '', responseUrl.href);
        await runPageScripts(currentMain);
        if (quiet) {
            window.scrollTo(0, scrollY);
        } else {
            // The page is swapped without a reload, so bring any result message into view.
            const notice = currentMain.querySelector('.alert');
            if (notice) {
                const box = notice.getBoundingClientRect();
                if (box.top < 70 || box.bottom > window.innerHeight) notice.scrollIntoView({ behavior: 'smooth', block: 'center' });
            }
        }
        currentMain.dispatchEvent(new CustomEvent('campus:ajax-updated', { bubbles: true, detail: { form, quiet } }));
    };

    // Page header: the page's own icon (copied from its side-menu link) on a tile beside the description, so the
    // header reads as a header now that the repeated title is hidden. Runs again after in-place updates.
    const decoratePageHead = () => {
        const head = document.querySelector('main.app-content .dashboard-head:not(.admin-dash-head), main.app-content .an-head');
        const intro = head?.firstElementChild;
        if (!intro || intro.querySelector('.page-head-icon')) return;
        const icon = document.querySelector('.side-link.is-active svg.nav-icon');
        if (!icon) return;
        const tile = document.createElement('span');
        tile.className = 'page-head-icon';
        tile.setAttribute('aria-hidden', 'true');
        tile.append(icon.cloneNode(true));
        intro.classList.add('page-head-intro');
        intro.prepend(tile);
    };
    decoratePageHead();
    document.addEventListener('campus:ajax-updated', decoratePageHead);

    /** Re-fetches the current page and swaps in its content without moving the reader (used by live updates). */
    window.campusRefreshPage = async () => {
        const response = await fetch(location.href, { credentials: 'same-origin', cache: 'no-store', headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'text/html' } });
        await updatePage(response, null, { quiet: true });
    };

    document.addEventListener('submit', async (event) => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement) || event.defaultPrevented || form.hasAttribute('data-native')) return;
        const submitter = event.submitter;
        const target = submitter?.getAttribute('formtarget') || formAttribute(form, 'target');
        if (target && target !== '_self') return;
        const method = (submitter?.getAttribute('formmethod') || formAttribute(form, 'method', 'get')).toUpperCase();
        if (!['GET', 'POST'].includes(method)) return;

        const action = new URL(submitter?.getAttribute('formaction') || formAttribute(form, 'action', location.href), location.href);
        if (action.origin !== location.origin) return;

        event.preventDefault();
        form.querySelector('[data-ajax-error]')?.remove();
        setBusy(form, true);
        const busyMain = method === 'GET' ? document.querySelector('main.app-content') : null;
        busyMain?.setAttribute('aria-busy', 'true');
        let succeeded = false;
        try {
            const data = new FormData(form);
            if (event.submitter?.name) data.append(event.submitter.name, event.submitter.value);
            let url = action;
            const options = { method, credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'text/html' } };
            if (method === 'GET') {
                for (const [key, value] of data.entries()) if (typeof value === 'string') url.searchParams.append(key, value);
            } else {
                options.body = data;
            }
            const response = await fetch(url, options);
            await updatePage(response, form);
            succeeded = true;
        } catch (error) {
            showError(form, !navigator.onLine || error instanceof TypeError
                ? "You're offline, so this wasn't saved. Try again when the connection is back."
                : (error instanceof Error ? error.message : 'The request failed. Check your connection and try again.'));
        } finally {
            busyMain?.removeAttribute('aria-busy');
            setBusy(form, false);
            document.dispatchEvent(new CustomEvent('campus:ajax-form-complete', { detail: { form, succeeded } }));
        }
    });

    // Links marked data-ajax-link (filter tabs, page buttons) swap the main content like forms do, instead of
    // reloading the whole page. A tab inside [data-ajax-tabs] lights up at once, and [data-ajax-region] dims while loading.
    document.addEventListener('click', async (event) => {
        const link = event.target.closest('a[data-ajax-link]');
        if (!link || event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        const url = new URL(link.href, location.href);
        if (url.origin !== location.origin) return;
        event.preventDefault();
        link.closest('[data-ajax-tabs]')?.querySelectorAll('a').forEach((tab) => {
            tab.classList.toggle('is-active', tab === link);
            if (tab === link) tab.setAttribute('aria-current', 'true'); else tab.removeAttribute('aria-current');
        });
        const main = document.querySelector('main.app-content');
        main?.setAttribute('aria-busy', 'true');
        try {
            const response = await fetch(url, { credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'text/html' } });
            await updatePage(response, null);
        } catch (error) {
            location.assign(url.href);
        } finally {
            main?.removeAttribute('aria-busy');
        }
    });

    window.addEventListener('popstate', () => location.reload());
})();
