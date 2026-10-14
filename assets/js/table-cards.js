// On phones, wide data tables (users, security reports and scans, scan history) show each row as a card.
// This labels every cell with its column heading (data-label) so the CSS can show "Department: BS IT".
// Runs again when rows change (filters, live updates), so new rows get labels too.
(() => {
    if (window.campusTableCards) return;
    const SELECTOR = 'table.users-table, table.security-table';
    const headingText = (th) => {
        const copy = th.cloneNode(true);
        copy.querySelectorAll('input, .visually-hidden').forEach((el) => el.remove());
        return copy.textContent.trim();
    };
    const label = (root) => {
        (root.matches?.(SELECTOR) ? [root] : root.querySelectorAll(SELECTOR)).forEach((table) => {
            const heads = [...table.querySelectorAll('thead th')].map(headingText);
            table.classList.add('is-cardable');
            table.querySelectorAll('tbody tr:not(.day-row)').forEach((row) => {
                let column = 0;
                let leadSet = false;
                [...row.children].forEach((cell) => {
                    const heading = heads[column] ?? '';
                    if (cell.dataset.label === undefined) cell.dataset.label = heading;
                    // The first real column (the person, report or time) is the card's title.
                    if (!leadSet && !cell.classList.contains('cell-check')) { cell.classList.add('cell-lead'); leadSet = true; }
                    if (!heading && !cell.classList.contains('cell-check')) cell.classList.add('cell-bare');
                    column += cell.colSpan || 1;
                });
            });
        });
    };
    window.campusTableCards = label;
    label(document);
    let pending = false;
    new MutationObserver(() => {
        if (pending) return;
        pending = true;
        requestAnimationFrame(() => { pending = false; label(document); });
    }).observe(document.body, { childList: true, subtree: true });
})();
