(() => {
    if (window.campusRfidKeyboardReady) return;
    window.campusRfidKeyboardReady = true;

    const state = { buffer: '', lastKeyAt: 0, fast: true, target: null, initialValue: '', pendingCards: [] };
    const clear = () => {
        window.clearTimeout(state.resetTimer);
        state.buffer = '';
        state.lastKeyAt = 0;
        state.fast = true;
        state.target = null;
        state.initialValue = '';
    };
    const isEditable = (element) => element instanceof HTMLElement && (element.isContentEditable || /^(INPUT|TEXTAREA|SELECT)$/.test(element.tagName));
    const submitCard = (station, cardNumber) => {
        const form = station.input.form;
        if (form.hasAttribute('aria-busy')) {
            state.pendingCards.push(cardNumber);
            return;
        }
        station.input.value = cardNumber;
        form.requestSubmit();
    };

    document.addEventListener('campus:ajax-form-complete', (event) => {
        const form = event.detail?.form;
        if (!form || !new URL(form.getAttribute('action') || location.href, location.href).pathname.endsWith('/scanner.php')) return;
        const cardNumber = state.pendingCards.shift();
        const station = (window.campusRfidKeyboardStations || [])[0];
        if (cardNumber && station) window.setTimeout(() => submitCard(station, cardNumber), 0);
    });

    document.addEventListener('keydown', (event) => {
        const stations = window.campusRfidKeyboardStations || [];
        if (!stations.length) return;

        if (event.key === 'Enter') {
            const candidate = state.buffer;
            const prefixedStation = stations
                .map((station) => ({ ...station, prefix: station.prefixInput.value.trim() }))
                .filter((station) => station.prefix && candidate.startsWith(station.prefix))
                .sort((a, b) => b.prefix.length - a.prefix.length)[0];
            const focusedScannerField = stations.some((station) => station.input === event.target);
            const unprefixedCard = !prefixedStation && state.fast && candidate.trim().length >= 4 && (!isEditable(event.target) || focusedScannerField);
            const station = prefixedStation || (unprefixedCard ? stations[0] : null);

            if (station) {
                event.preventDefault();
                event.stopImmediatePropagation();
                let cardNumber = candidate.trim();
                if (prefixedStation) cardNumber = candidate.slice(prefixedStation.prefix.length).trim();
                if (cardNumber) {
                    if (state.target && state.target !== station.input && state.initialValue !== undefined && state.target.value?.startsWith(state.initialValue + candidate)) {
                        state.target.value = state.initialValue;
                        state.target.dispatchEvent(new Event('input', { bubbles: true }));
                    }
                    submitCard(station, cardNumber);
                }
            }
            clear();
            return;
        }

        if (event.key.length !== 1 || event.ctrlKey || event.altKey || event.metaKey || event.isComposing) return;
        const now = event.timeStamp || performance.now();
        if (!state.buffer) {
            state.target = event.target instanceof HTMLInputElement || event.target instanceof HTMLTextAreaElement ? event.target : null;
            state.initialValue = state.target?.value || '';
            state.fast = true;
        } else if (now - state.lastKeyAt > 80) {
            state.fast = false;
        }
        state.lastKeyAt = now;
        state.buffer += event.key;
        if (state.buffer.length > 80) clear();
        window.clearTimeout(state.resetTimer);
        state.resetTimer = window.setTimeout(clear, 600);
    }, true);
})();
