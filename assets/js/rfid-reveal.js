// Card numbers are shown hidden ("124*******"). Press and hold the eye button (mouse, touch, or Space/Enter
// on the keyboard) to see the full number; it hides again as soon as you let go.
// window.campusRfidMasked(number) builds the same thing for lists filled in by scripts.
(() => {
    if (window.campusRfidReveal) return;
    window.campusRfidReveal = true;

    const maskText = (number) => {
        const value = String(number || '').trim();
        const keep = value.length > 6 ? 3 : 1;
        return value.slice(0, keep) + '*'.repeat(Math.max(3, value.length - keep));
    };
    window.campusRfidMasked = (number) => {
        const value = String(number || '').trim();
        if (!value) return document.createTextNode('—');
        const wrap = document.createElement('span');
        wrap.className = 'rfid-masked';
        const code = document.createElement('code');
        code.className = 'rfid-code';
        code.dataset.rfidText = '';
        code.textContent = maskText(value);
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'rfid-reveal';
        button.dataset.rfid = value;
        button.setAttribute('aria-label', 'Press and hold to show the card number');
        button.title = 'Hold to show';
        button.innerHTML = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/></svg>';
        wrap.append(code, button);
        return wrap;
    };

    let shown = null;
    const show = (button) => {
        hide();
        const code = button.parentElement.querySelector('[data-rfid-text]');
        if (!code) return;
        code.textContent = button.dataset.rfid;
        button.parentElement.classList.add('is-revealed');
        shown = button;
    };
    const hide = () => {
        if (!shown) return;
        const code = shown.parentElement.querySelector('[data-rfid-text]');
        if (code) code.textContent = maskText(shown.dataset.rfid);
        shown.parentElement.classList.remove('is-revealed');
        shown = null;
    };

    document.addEventListener('pointerdown', (event) => {
        const button = event.target.closest('.rfid-reveal');
        if (!button) return;
        event.preventDefault(); // keeps a row's own click (open / select) from firing
        show(button);
    });
    ['pointerup', 'pointercancel', 'blur'].forEach((type) => window.addEventListener(type, hide));
    document.addEventListener('pointerout', (event) => { if (shown && event.target.closest('.rfid-reveal') === shown) hide(); });
    // A tap shouldn't trigger the surrounding row or link.
    document.addEventListener('click', (event) => { if (event.target.closest('.rfid-reveal')) { event.preventDefault(); event.stopPropagation(); } }, true);
    document.addEventListener('contextmenu', (event) => { if (event.target.closest('.rfid-reveal')) event.preventDefault(); });
    document.addEventListener('keydown', (event) => {
        const button = event.target.closest?.('.rfid-reveal');
        if (button && (event.key === ' ' || event.key === 'Enter') && !event.repeat) { event.preventDefault(); show(button); }
    });
    document.addEventListener('keyup', (event) => { if (event.key === ' ' || event.key === 'Enter') hide(); });
    document.addEventListener('visibilitychange', hide);
})();
