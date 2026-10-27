/*
 * Sex and "accessibility / special assistance" fields (includes/accessibility.php), on sign-up and Profile.
 * Ticking the box shows the choices; "Prefer not to say" stands alone; PWD shows a multi-select of disability types
 * (at least one needed), and "Other" a short text box. The server checks the same rules.
 */
(function () {
    'use strict';
    document.querySelectorAll('[data-a11y]').forEach((root) => {
        const toggle = root.querySelector('[data-a11y-toggle]');
        const panel = root.querySelector('[data-a11y-panel]');
        const needs = [...root.querySelectorAll('[data-a11y-need]')];
        const pwdBox = root.querySelector('[data-a11y-pwd]');
        const pwdTypes = [...root.querySelectorAll('input[name="pwd_types[]"]')];
        const multi = root.querySelector('[data-a11y-multi]');
        const summary = root.querySelector('[data-a11y-multi-summary]');
        const otherBox = root.querySelector('[data-a11y-other]');
        const checked = (value) => needs.some((input) => input.value === value && input.checked);

        function sync() {
            panel.hidden = !toggle.checked;
            const pwd = toggle.checked && checked('pwd');
            pwdBox.hidden = !pwd;
            otherBox.hidden = !(toggle.checked && checked('other'));
            const types = pwdTypes.filter((input) => input.checked).map((input) => input.nextElementSibling.textContent);
            summary.textContent = !types.length ? 'Choose the type' : types.length <= 2 ? types.join(', ') : `${types[0]} and ${types.length - 1} more`;
            // Same rules as the server, so the browser points at the problem before sending.
            needs[0].setCustomValidity(toggle.checked && !needs.some((input) => input.checked) ? 'Choose the assistance that applies to you, or "Prefer not to say".' : '');
            pwdTypes[0].setCustomValidity(pwd && !types.length ? 'Choose the type of disability (you can choose more than one).' : '');
        }
        needs.forEach((input) => input.addEventListener('change', () => {
            // "Prefer not to say" can't be combined with the others.
            if (input.checked && input.value === 'prefer_not') needs.forEach((other) => { if (other !== input) other.checked = false; });
            if (input.checked && input.value !== 'prefer_not') needs.forEach((other) => { if (other.value === 'prefer_not') other.checked = false; });
            // After this click, which would otherwise count as a click outside the list and close it again.
            if (input.checked && input.value === 'pwd') setTimeout(() => { multi.open = true; });
            sync();
        }));
        toggle.addEventListener('change', sync);
        pwdTypes.forEach((input) => input.addEventListener('change', sync));
        // The type list closes when clicking elsewhere; an invalid form opens it so the message is visible.
        document.addEventListener('click', (event) => { if (multi.open && !multi.contains(event.target)) multi.open = false; });
        pwdTypes[0].addEventListener('invalid', () => { multi.open = true; });
        sync();
    });
})();
