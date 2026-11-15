<?php
// Assign card popup (Scan History and User Management › Temporary Users): link an unknown card, or a temporary
// user's card, to a registered student or employee. Opened by [data-assign-scan] (a tap) or [data-assign-profile]
// (a temporary user, whose taps then move to the person). data-assign-prefill starts the search (their school ID).
?>
<dialog class="report-sheet assign-card-dialog" id="assign-card-dialog" aria-labelledby="assign-card-title">
    <form method="post" action="scan_history.php" data-native data-assign-form>
        <input type="hidden" name="action" value="assign_card">
        <input type="hidden" name="scan_id" value="" data-assign-scan-id>
        <input type="hidden" name="profile_id" value="" data-assign-profile-id>
        <input type="hidden" name="user_id" value="" data-assign-user-id>
        <input type="hidden" name="return_query" value="<?php echo e($assignReturnQuery ?? ''); ?>">
        <input type="hidden" name="return_to" value="<?php echo e($assignReturnTo ?? ''); ?>">
        <header class="report-sheet-head">
            <span class="occ-dialog-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><rect x="3" y="6" width="18" height="12" rx="2"/><path d="M7 12h4M15 10v4"/></svg></span>
            <div class="report-sheet-title"><h2 id="assign-card-title">Assign card <span class="assign-card-number" data-assign-card-label></span></h2><p data-assign-intro>Link it to a student or employee. Their next tap is recognized.</p></div>
            <button type="button" class="user-manage-close" data-assign-close aria-label="Close"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg></button>
        </header>
        <div class="report-sheet-body">
            <label class="user-filter-search assign-search"><span class="visually-hidden">Find a person</span><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="10.8" cy="10.8" r="6.8"/><path d="m16 16 5 5"/></svg><input type="search" placeholder="Name, student number or username" autocomplete="off" data-assign-q></label>
            <ul class="assign-results" data-assign-results></ul>
            <p class="assign-warning" data-assign-warning hidden>This person already has a card linked. Assigning replaces it with this one.</p>
        </div>
        <footer class="report-sheet-foot"><span></span><div class="report-sheet-actions"><button type="button" class="btn-outline" data-assign-close>Cancel</button><button type="submit" data-assign-submit disabled>Assign card</button></div></footer>
    </form>
</dialog>
<script>
    (() => {
        // Assign a card: search a person, choose them, confirm. (Pages that reload parts of themselves run this again.)
        window.campusAssignDialogController?.abort();
        const controller = new AbortController();
        window.campusAssignDialogController = controller;
        const dialog = document.getElementById('assign-card-dialog');
        const q = dialog.querySelector('[data-assign-q]'), list = dialog.querySelector('[data-assign-results]'), submit = dialog.querySelector('[data-assign-submit]');
        const userId = dialog.querySelector('[data-assign-user-id]'), warning = dialog.querySelector('[data-assign-warning]');
        const intro = dialog.querySelector('[data-assign-intro]');
        const esc = (text) => String(text ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
        let timer = 0, request = 0;
        const reset = () => { userId.value = ''; submit.disabled = true; warning.hidden = true; list.innerHTML = '<li class="assign-hint">Type at least 2 letters to search.</li>'; };
        document.addEventListener('click', (event) => {
            const button = event.target.closest('[data-assign-scan], [data-assign-profile]');
            if (!button) return;
            dialog.querySelector('[data-assign-scan-id]').value = button.dataset.assignScan || '';
            dialog.querySelector('[data-assign-profile-id]').value = button.dataset.assignProfile || '';
            dialog.querySelector('[data-assign-card-label]').textContent = button.dataset.assignCard;
            intro.textContent = button.dataset.assignProfile
                ? `Link ${button.dataset.assignName || 'this temporary user'}'s card to their registered account. Their taps move to that account's history.`
                : 'Link it to a student or employee. Their next tap is recognized.';
            q.value = button.dataset.assignPrefill || '';
            reset();
            dialog.showModal();
            q.focus();
            if (q.value.trim().length >= 2) q.dispatchEvent(new Event('input'));
        }, { signal: controller.signal });
        dialog.querySelectorAll('[data-assign-close]').forEach((button) => button.addEventListener('click', () => dialog.close()));
        q.addEventListener('input', () => {
            clearTimeout(timer);
            const text = q.value.trim();
            userId.value = ''; submit.disabled = true; warning.hidden = true;
            if (text.length < 2) { reset(); return; }
            timer = setTimeout(async () => {
                const mine = ++request;
                try {
                    const response = await fetch(`scan_history.php?assign_search=1&q=${encodeURIComponent(text)}`, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
                    const data = await response.json();
                    if (mine !== request) return;
                    list.innerHTML = data.users.length ? data.users.map((u) => `<li><button type="button" class="assign-person" data-id="${u.id}" data-has-card="${u.hasCard ? 1 : 0}">
                        <span class="user-avatar">${u.photo ? `<img src="${esc(u.photo)}" alt="">` : esc(u.initials)}</span>
                        <span class="assign-person-copy"><strong>${esc(u.name)}</strong><small>${esc([u.idNumber, u.role, u.department].filter(Boolean).join(' · '))}${u.hasCard ? ' · has a card' : ''}</small></span></button></li>`).join('')
                        : '<li class="assign-hint">Nobody matches. Try another name or number.</li>';
                } catch (_) { list.innerHTML = '<li class="assign-hint">Could not search right now. Try again.</li>'; }
            }, 220);
        });
        list.addEventListener('click', (event) => {
            const person = event.target.closest('.assign-person');
            if (!person) return;
            list.querySelectorAll('.assign-person').forEach((other) => other.classList.toggle('is-chosen', other === person));
            userId.value = person.dataset.id;
            warning.hidden = person.dataset.hasCard !== '1';
            submit.disabled = false;
        });
    })();
</script>
