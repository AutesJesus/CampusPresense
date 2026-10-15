/**
 * "You are here" on a Leaflet map: a blue dot with a soft accuracy circle and, when the phone knows which way
 * it faces, a beam pointing that way (compass while standing, direction of travel while walking).
 * Positions are watched live, so the dot settles as GPS locks on instead of staying on the first rough guess.
 * Everything stays on this device.
 */
(() => {
    if (window.UserLocation) return;

    const BLUE = '#1a73e8';
    const ICON_HTML = '<svg class="you-beam" viewBox="0 0 80 80" aria-hidden="true"><defs><radialGradient id="you-beam-fill" cx="40" cy="40" r="38" gradientUnits="userSpaceOnUse">'
        + `<stop offset=".15" stop-color="${BLUE}" stop-opacity=".8"/><stop offset=".7" stop-color="${BLUE}" stop-opacity=".45"/><stop offset="1" stop-color="${BLUE}" stop-opacity=".08"/></radialGradient></defs>`
        + '<path d="M40 40 20 7.4A38 38 0 0 1 60 7.4Z" fill="url(#you-beam-fill)"/></svg><span class="you-dot"></span>';

    // Shortest turn between two compass angles, so 359° → 1° turns 2° and not 358°.
    const turn = (from, to) => ((to - from + 540) % 360) - 180;

    function create(map) {
        const icon = L.divIcon({ className: 'you-here', html: ICON_HTML, iconSize: [96, 96], iconAnchor: [48, 48] });
        let marker = null, ring = null, watchId = null, fix = null;
        let compass = null, travel = null, shown = null, frame = 0;
        const listeners = new Set();

        function drawHeading() {
            frame = 0;
            const element = marker?.getElement();
            if (!element) return;
            // Walking direction beats the compass (the phone may be held at an angle); the compass covers standing still.
            const target = travel ?? compass;
            element.classList.toggle('has-heading', target !== null);
            if (target === null) return;
            shown = shown === null ? target : shown + turn(shown, target) * 0.35; // eases out compass jitter
            element.querySelector('.you-beam').style.transform = `rotate(${shown}deg)`;
            if (Math.abs(turn(shown, target)) > 0.5) frame = requestAnimationFrame(drawHeading);
        }
        const queueHeading = () => { if (!frame) frame = requestAnimationFrame(drawHeading); };

        function onOrientation(event) {
            let degrees = null;
            if (typeof event.webkitCompassHeading === 'number') degrees = event.webkitCompassHeading; // iPhone
            else if ((event.absolute || event.type === 'deviceorientationabsolute') && typeof event.alpha === 'number') degrees = 360 - event.alpha;
            if (degrees === null) return;
            const screenAngle = screen.orientation?.angle ?? window.orientation ?? 0;
            compass = (degrees + screenAngle + 360) % 360;
            queueHeading();
        }
        const orientationEvent = 'ondeviceorientationabsolute' in window ? 'deviceorientationabsolute' : 'deviceorientation';
        let compassOn = false;
        async function startCompass() {
            if (compassOn) return;
            try {
                // iPhone asks first (needs this click); Android just starts sending.
                if (typeof DeviceOrientationEvent !== 'undefined' && typeof DeviceOrientationEvent.requestPermission === 'function'
                    && await DeviceOrientationEvent.requestPermission() !== 'granted') return;
            } catch (_) { return; }
            window.addEventListener(orientationEvent, onOrientation);
            compassOn = true;
        }

        function show(position) {
            const { latitude, longitude, accuracy, heading, speed } = position.coords;
            const here = L.latLng(latitude, longitude);
            // Ignore a much rougher reading right after a good one (a brief fall-back to Wi-Fi or cell location).
            if (fix && accuracy > fix.accuracy * 3 && accuracy > 60 && position.timestamp - fix.time < 15000) return;
            fix = { latlng: here, accuracy, time: position.timestamp };
            travel = typeof heading === 'number' && !Number.isNaN(heading) && (speed ?? 0) > 0.7 ? heading : null;
            if (!marker) {
                ring = L.circle(here, { radius: accuracy, interactive: false, color: BLUE, weight: 1, opacity: 0.4, fillColor: BLUE, fillOpacity: 0.12 }).addTo(map);
                marker = L.marker(here, { icon, interactive: false, keyboard: false, zIndexOffset: 900 }).addTo(map);
            } else {
                marker.setLatLng(here);
                ring.setLatLng(here).setRadius(accuracy);
            }
            queueHeading();
            listeners.forEach((listener) => listener(fix));
        }

        /** Starts watching (once). onError gets the GeolocationPositionError. Call from a click so iPhone can ask for the compass. */
        function start(onError) {
            startCompass();
            if (watchId !== null) return;
            watchId = navigator.geolocation.watchPosition(show, (error) => {
                if (error.code === error.PERMISSION_DENIED) stop();
                if (onError) onError(error);
            }, { enableHighAccuracy: true, maximumAge: 0, timeout: 20000 });
        }

        function stop() {
            if (watchId !== null) navigator.geolocation.clearWatch(watchId);
            watchId = null;
            if (compassOn) window.removeEventListener(orientationEvent, onOrientation);
            compassOn = false;
            if (frame) cancelAnimationFrame(frame);
            frame = 0;
            marker?.remove(); ring?.remove();
            marker = ring = fix = compass = travel = shown = null;
        }

        /**
         * Resolves with the best fix: as soon as one is within `good` metres, else the best seen after `wait` ms.
         * progress(fix) reports each reading while waiting. Rejects if location is refused or nothing arrives.
         */
        function locate({ good = 25, wait = 8000, giveUp = 20000, progress } = {}) {
            return new Promise((resolve, reject) => {
                let best = fix && Date.now() - fix.time < 5000 ? fix : null;
                if (best && best.accuracy <= good) { start(); resolve(best); return; }
                let settled = false;
                const finish = (result, error) => {
                    if (settled) return;
                    settled = true;
                    listeners.delete(onFix);
                    clearTimeout(waitTimer); clearTimeout(giveUpTimer);
                    if (result) resolve(result); else reject(error);
                };
                const onFix = (next) => {
                    if (!best || next.accuracy <= best.accuracy) best = next;
                    if (progress) progress(next);
                    if (next.accuracy <= good) finish(best);
                };
                listeners.add(onFix);
                const waitTimer = setTimeout(() => { if (best) finish(best); }, wait);
                const giveUpTimer = setTimeout(() => finish(best, best ? null : new Error('timeout')), giveUp);
                start((error) => { if (error.code === error.PERMISSION_DENIED) finish(null, error); });
            });
        }

        return {
            start, stop, locate,
            watching: () => watchId !== null,
            last: () => fix,
            onFix: (listener) => { listeners.add(listener); return () => listeners.delete(listener); },
        };
    }

    window.UserLocation = { create };
})();
