// Opening a notification (Notifications page or Home's Updates) shows the whole message in a popup
// (user_notice_dialog() in includes/notification_center.php) and marks it as read, instead of leaving the page.
// A notification is any element with data-notice: data-id, data-category, data-when, optional data-link, the
// title in [data-notice-title] (or data-title), the message in [data-notice-body] (or data-body), and its icon in
// .notice-glyph or .bell-icon.
(() => {
    const dialog = document.getElementById('notice-dialog');
    if (!dialog) return;
    const $ = (selector) => dialog.querySelector(selector);
    const markRead = (row) => {
        const holder = row.closest('.is-unread') || (row.classList.contains('is-unread') ? row : null);
        if (!holder) return;
        holder.classList.remove('is-unread');
        holder.querySelector('.notice-new')?.remove();
        const body = new FormData();
        body.append('_csrf', document.querySelector('meta[name="csrf-token"]').content);
        body.append('action', 'mark_read');
        body.append('id', row.dataset.id);
        fetch('notification_action.php', { method: 'POST', body, headers: { Accept: 'application/json' }, credentials: 'same-origin' })
            .then(() => window.campusCheckNow && window.campusCheckNow()).catch(() => {});
    };
    const textOf = (row, attr, selector) => row.dataset[attr] ?? row.querySelector(selector)?.textContent ?? '';
    const open = (row) => {
        $('[data-dialog-icon]').innerHTML = (row.querySelector('.notice-glyph, .bell-icon') || {}).innerHTML || '';
        const tone = [...row.classList, ...(row.closest('li')?.classList || [])].filter((name) => name.startsWith('tone-'));
        dialog.className = 'notice-dialog ' + tone.join(' ');
        $('[data-dialog-category]').textContent = row.dataset.category || 'Notification';
        $('[data-dialog-when]').textContent = row.dataset.when || '';
        $('[data-dialog-title]').textContent = textOf(row, 'title', '[data-notice-title]');
        const message = textOf(row, 'body', '[data-notice-body]').trim();
        $('[data-dialog-body]').textContent = message;
        $('[data-dialog-body]').hidden = !message;
        dialog.querySelectorAll('[data-dialog-id]').forEach((input) => { input.value = row.dataset.id; });
        const link = $('[data-dialog-link]');
        link.hidden = !row.dataset.link;
        if (row.dataset.link) link.href = row.dataset.link;
        // One main button: View details when the message points somewhere, otherwise Done.
        $('[data-dialog-done]').hidden = Boolean(row.dataset.link);
        dialog.showModal();
        markRead(row);
        if (row.id) history.replaceState(null, '', '#' + row.id);
    };
    document.querySelectorAll('[data-notice]').forEach((row) => row.addEventListener('click', (event) => {
        if (event.target.closest('form') || (event.target.closest('a') && event.target.closest('a') !== row)) return;
        event.preventDefault();
        open(row);
    }));
    dialog.querySelectorAll('[data-dialog-close]').forEach((button) => button.addEventListener('click', () => dialog.close()));
    dialog.addEventListener('click', (event) => { if (event.target === dialog) dialog.close(); });
    dialog.addEventListener('close', () => history.replaceState(null, '', location.pathname + location.search));
    // Arriving from the bell or a push notification (#notification-123) opens that message.
    const target = location.hash.startsWith('#notification-') && document.querySelector(location.hash + '[data-notice]');
    if (target) open(target);
})();
