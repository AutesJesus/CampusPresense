// Drag the inner edge of a side panel (Map Manager, Occupancy) to make it wider or narrower. The width is a CSS
// variable on the layout, remembered per page in this browser. Arrow keys work on the handle; double-click resets.
// cssVar, storageKey, min and edge may be functions, for a page whose layout can change (Map Manager's two layouts).
window.panelResize = function panelResize({ handle, layout, panel, cssVar, storageKey, min = 240, max = 560, edge, onResize }) {
    if (!handle || !layout || !panel) return;
    const now = (value) => (typeof value === 'function' ? value() : value);
    const set = (width, varName = now(cssVar)) => {
        const value = Math.round(Math.min(max, Math.max(now(min), width)));
        layout.style.setProperty(varName, `${value}px`);
        handle.setAttribute('aria-valuenow', String(value));
        return value;
    };
    const save = () => { try { localStorage.setItem(now(storageKey), layout.style.getPropertyValue(now(cssVar))); } catch (_) { /* storage blocked */ } };
    // A saved width; a page with functions for cssVar / storageKey restores each of its widths with the returned restore().
    const restore = (varName, key) => { try { const saved = parseInt(localStorage.getItem(key) || '', 10); if (saved) set(saved, varName); } catch (_) { /* storage blocked */ } };
    if (typeof cssVar !== 'function') restore(cssVar, storageKey);
    handle.setAttribute('aria-valuemin', String(now(min)));
    handle.setAttribute('aria-valuemax', String(max));
    // Which edge the handle is on can change (Map Manager's two layouts), so it is asked each time.
    const sign = () => (now(edge) === 'left' ? -1 : 1);
    let frame = 0;
    const changed = () => { cancelAnimationFrame(frame); frame = requestAnimationFrame(() => onResize?.()); };

    handle.addEventListener('pointerdown', (event) => {
        if (event.button !== 0) return;
        event.preventDefault();
        const startX = event.clientX, startWidth = panel.getBoundingClientRect().width, direction = sign();
        handle.setPointerCapture(event.pointerId);
        layout.classList.add('is-resizing');
        const move = (moveEvent) => { set(startWidth + (moveEvent.clientX - startX) * direction); changed(); };
        const stop = () => {
            handle.removeEventListener('pointermove', move);
            layout.classList.remove('is-resizing');
            save();
            changed();
        };
        handle.addEventListener('pointermove', move);
        handle.addEventListener('pointerup', stop, { once: true });
        handle.addEventListener('pointercancel', stop, { once: true });
    });
    handle.addEventListener('keydown', (event) => {
        if (event.key !== 'ArrowLeft' && event.key !== 'ArrowRight') return;
        event.preventDefault();
        const step = (event.key === 'ArrowRight' ? 1 : -1) * sign() * (event.shiftKey ? 64 : 16);
        set(panel.getBoundingClientRect().width + step);
        save();
        changed();
    });
    handle.addEventListener('dblclick', () => {
        layout.style.removeProperty(now(cssVar));
        try { localStorage.removeItem(now(storageKey)); } catch (_) { /* storage blocked */ }
        changed();
    });
    return { restore };
};
