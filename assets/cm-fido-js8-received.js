(() => {
    const container = document.getElementById('cm-fido-js8-map');
    const results = document.getElementById('cm-fido-js8-results');
    if (!container || !results) return;
    // Keep pristine server cards separate from live form values and local time formatting.
    const cards = new Map();
    function cacheCards(root) {
        const keys = new Set();
        root.querySelectorAll('.cm-fido-js8-station[data-version]').forEach(card => {
            const { key, version } = card.dataset;
            keys.add(key);
            if (cards.get(key)?.version !== version) cards.set(key, { version, node: card.cloneNode(true) });
        });
        for (const key of cards.keys()) if (!keys.has(key)) cards.delete(key);
    }
    cacheCards(results);
    const txStatus = document.getElementById('cm-fido-js8-tx-status');
    let savedTxStatus = txStatus?.innerHTML;

    function rememberCheckbox(id) {
        const checkbox = document.getElementById(id);
        if (!checkbox) return null;

        const key = 'anything-goes-bbs:' + window.location.pathname + ':' + id;
        try {
            const saved = window.localStorage.getItem(key);
            if (saved === '1' || saved === '0') checkbox.checked = saved === '1';
        } catch {
            // The control still works when browser storage is unavailable.
        }
        checkbox.addEventListener('change', () => {
            try {
                window.localStorage.setItem(key, checkbox.checked ? '1' : '0');
            } catch {
                // Keep the current selection for this page.
            }
        });
        return checkbox;
    }

    const localTime = rememberCheckbox('cm-fido-js8-local-time');
    const formatter = new Intl.DateTimeFormat(document.documentElement.lang || undefined, {
        year: 'numeric', month: 'short', day: 'numeric',
        hour: '2-digit', minute: '2-digit', second: '2-digit', timeZoneName: 'short',
    });

    function formatTime(text) {
        if (!localTime?.checked) return text;
        return text.replace(/\b(\d{4}-\d{2}-\d{2}) (\d{2}:\d{2}:\d{2}) UTC\b/g, (original, day, clock) => {
            const date = new Date(day + 'T' + clock + 'Z');
            return Number.isNaN(date.getTime()) ? original : formatter.format(date);
        });
    }

    function updateTimes(root) {
        root.querySelectorAll('.cm-fido-js8-time').forEach(element => {
            element.dataset.utcText ??= element.textContent;
            element.textContent = formatTime(element.dataset.utcText);
        });
    }

    localTime?.addEventListener('change', () => {
        updateTimes(results);
        updateTimes(container);
        if (txStatus) updateTimes(txStatus);
    });
    updateTimes(results);
    if (txStatus) updateTimes(txStatus);

    function updateLookupField(select) {
        const field = select.form.querySelector('.cm-fido-js8-heard-call');
        if (!field) return;
        const input = field.querySelector('input');
        const lookup = select.value === 'QUERY CALL';
        field.hidden = !lookup;
        input.disabled = !lookup;
        input.required = lookup;
    }

    function updateDelivery(form) {
        const via = form.elements.namedItem('via');
        if (via) {
            via.disabled = form.elements.namedItem('js8_delivery').value !== 'relay';
            via.required = !via.disabled;
        }
        const recipient = form.elements.namedItem('recipient');
        if (recipient) {
            recipient.disabled = form.elements.namedItem('message_mode').value !== 'msg_to';
            recipient.required = !recipient.disabled;
        }
    }
    function updateQueryForms() {
        results.querySelectorAll('.cm-fido-js8-query form').forEach(updateDelivery);
        results.querySelectorAll('.cm-fido-js8-query select[name="command"]').forEach(updateLookupField);
    }

    results.addEventListener('change', event => {
        if (event.target.matches('.cm-fido-js8-query select')) updateDelivery(event.target.form);
        if (event.target.matches('.cm-fido-js8-query select[name="command"]')) {
            updateLookupField(event.target);
        }
    });
    updateQueryForms();
    const bandChecks = Array.from(document.querySelectorAll('.cm-fido-js8-band'));
    const currentOnly = rememberCheckbox('cm-fido-js8-current-only');
    const bandColors = new Map(bandChecks.map(box => [box.value, box.dataset.color]));
    const bandKey = 'anything-goes-bbs:' + window.location.pathname + ':js8-bands';
    try {
        const saved = JSON.parse(window.localStorage.getItem(bandKey));
        if (Array.isArray(saved)) bandChecks.forEach(box => { box.checked = saved.includes(box.value); });
    } catch { /* Storage is optional. */ }
    const timeWindow = document.getElementById('cm-fido-js8-window');
    const windowKey = bandKey + ':window';
    const groupsKey = bandKey + ':groups';
    const groupsPanel = results.querySelector('.cm-fido-js8-groups');
    const clockOffset = Number(timeWindow?.dataset.now || 0) * 1000 - Date.now();
    let cutoff = 0;
    try {
        const saved = window.localStorage.getItem(windowKey);
        if (timeWindow && Array.from(timeWindow.options).some(option => option.value === saved)) timeWindow.value = saved;
        if (groupsPanel && window.localStorage.getItem(groupsKey) === 'closed') groupsPanel.open = false;
    } catch { /* Storage is optional. */ }
    results.addEventListener('toggle', event => {
        if (!event.target.matches('.cm-fido-js8-groups')) return;
        try { window.localStorage.setItem(groupsKey, event.target.open ? 'open' : 'closed'); }
        catch { /* Storage is optional. */ }
    }, true);
    timeWindow?.addEventListener('change', () => {
        try { window.localStorage.setItem(windowKey, timeWindow.value); }
        catch { /* Storage is optional. */ }
        updateVisibility();
        refreshPins();
    });
    let currentBands = {};
    function updateCurrent(root = results) {
        const data = root.querySelector('.cm-fido-js8-current-data');
        currentBands = JSON.parse(data?.dataset.bands || '{}');
        const label = document.getElementById('cm-fido-js8-current-label');
        const radios = JSON.parse(data?.dataset.radios || '{}');
        if (label) label.textContent = Object.entries(radios).map(([port, radio]) => port + ': ' + radio.band + ' — ' + (radio.dial / 1000000).toFixed(6) + ' MHz').join(' · ')
            || data?.dataset.unavailable || '';
    }
    function bandVisible(band) {
        return currentOnly?.checked ? Object.values(currentBands).includes(band)
            : bandChecks.length === 0 || bandChecks.some(box => box.value === band && box.checked);
    }
    function updateWarnings() {
        results.querySelectorAll('.cm-fido-js8-station').forEach(row => {
            const warning = row.querySelector('.cm-fido-js8-band-warning');
            if (warning) warning.hidden = !Array.from(row.querySelectorAll('select[name="port"]'))
                .some(select => row.dataset.band === 'unknown' || currentBands[select.value] !== row.dataset.band);
        });
    }
    function updateVisibility() {
        cutoff = timeWindow ? Math.floor((Date.now() + clockOffset) / 1000) - Number(timeWindow.value) : 0;
        bandChecks.forEach(box => { box.disabled = !!currentOnly?.checked; });
        results.querySelectorAll('.cm-fido-js8-station, .cm-fido-js8-who-heard li[data-band], .cm-fido-js8-activity li[data-band], .cm-fido-js8-group-row').forEach(row => {
            row.hidden = !bandVisible(row.dataset.band) || Number(row.dataset.heard) < cutoff;
        });
        const groupEmpty = results.querySelector('.cm-fido-js8-groups-filter-empty');
        if (groupEmpty) groupEmpty.hidden = Array.from(results.querySelectorAll('.cm-fido-js8-group-row')).some(row => !row.hidden);
        updateWarnings();
    }
    function saveBands() {
        try { window.localStorage.setItem(bandKey, JSON.stringify(bandChecks.filter(box => box.checked).map(box => box.value))); }
        catch { /* Storage is optional. */ }
    }
    let refreshPins = () => {};
    function filterChanged() { saveBands(); updateVisibility(); refreshPins(); }
    bandChecks.forEach(box => box.addEventListener('change', filterChanged));
    currentOnly?.addEventListener('change', filterChanged);
    for (const [id, checked] of [['cm-fido-js8-all-bands', true], ['cm-fido-js8-no-bands', false]]) {
        document.getElementById(id)?.addEventListener('click', () => {
            if (currentOnly) {
                currentOnly.checked = false;
                currentOnly.dispatchEvent(new Event('change'));
            }
            bandChecks.forEach(box => { box.checked = checked; });
            filterChanged();
        });
    }
    results.addEventListener('change', event => {
        if (event.target.matches('select[name="port"]')) updateWarnings();
    });
    results.addEventListener('submit', event => {
        const row = event.target.closest('.cm-fido-js8-station');
        const port = event.target.querySelector('select[name="port"]');
        if (row && port && (row.dataset.band === 'unknown' || currentBands[port.value] !== row.dataset.band)) {
            const warning = row.querySelector('.cm-fido-js8-band-warning');
            if (warning && !window.confirm(warning.textContent)) event.preventDefault();
        }
    });
    updateCurrent();
    updateVisibility();
    if (!window.L) return;

    const map = L.map(container);
    map.on('popupopen', event => {
        const element = event.popup.getElement();
        if (element) updateTimes(element);
    });
    L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
        maxZoom: 19,
        attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors',
    }).addTo(map);

    const markers = [];
    const pskToggle = rememberCheckbox('cm-fido-js8-psk-pins');
    const pskLayer = L.layerGroup();
    if (container.dataset.localLat !== undefined && container.dataset.localLon !== undefined) {
        const position = [Number(container.dataset.localLat), Number(container.dataset.localLon)];
        const label = document.createElement('span');
        label.textContent = container.dataset.localLabel;
        const station = L.circleMarker(position, { radius: 8, color: '#4b2675', fillColor: '#a674dc', fillOpacity: 1 })
            .bindPopup(label)
            .addTo(map);
        markers.push(station);
    }
    let savedResults = results.innerHTML;
    let savedDelta = null;

    results.addEventListener('keydown', event => {
        if (event.key !== 'Escape') return;
        const card = event.target.closest('.cm-fido-js8-station[open]');
        if (card) {
            card.open = false;
            card.querySelector('.cm-fido-js8-station-summary').focus();
        }
    });

    const paths = L.layerGroup().addTo(map);
    function updateStations() {
        paths.clearLayers();
        const locations = new Map();
        const groups = new Map();
        for (const row of results.querySelectorAll('.cm-fido-js8-station')) {
            if (row.hidden || !row.dataset.grid || !row.dataset.lat || !row.dataset.lon) continue;
            const position = [Number(row.dataset.lat), Number(row.dataset.lon)];
            if (!position.every(Number.isFinite)) continue;
            locations.set(row.dataset.band + '/' + row.dataset.call, position);
            const popup = document.createElement('div');
            const title = document.createElement('strong');
            title.textContent = row.dataset.call + ' — ' + row.dataset.grid + ' — ' + row.dataset.band;
            popup.append(title);
            for (const text of [row.dataset.lastHeard, row.dataset.frequency, row.dataset.distance, row.dataset.snr, row.dataset.remoteSnr,
                row.dataset.hearing, row.dataset.hearingTime].filter(Boolean)) {
                const detail = document.createElement('div');
                detail.className = 'cm-fido-js8-time';
                detail.dataset.utcText = text;
                detail.textContent = formatTime(text);
                popup.append(detail);
            }
            const call = row.dataset.call;
            const key = call + ':' + row.dataset.grid;
            const actions = document.createElement('div');
            actions.className = 'cm-fido-js8-popup-actions';
            const query = row.querySelector('.cm-fido-js8-query');
            function addAction(label, target, openQuery) {
                const button = document.createElement('button');
                button.type = 'button';
                button.textContent = label;
                button.addEventListener('click', () => {
                    map.closePopup();
                    row.open = true;
                    if (openQuery) query.open = true;
                    target.focus({ preventScroll: true });
                    target.scrollIntoView({ block: 'nearest' });
                });
                actions.append(button);
            }
            addAction(container.dataset.viewStation, row.querySelector('.cm-fido-js8-station-summary'), false);
            if (query) {
                const summary = query.querySelector('summary');
                addAction(summary.textContent, summary, true);
            }
            popup.append(actions);

            if (!groups.has(key)) groups.set(key, { position, color: bandColors.get(row.dataset.band) || '#777777', content: document.createElement('div') });
            groups.get(key).content.append(popup);
        }
        if (container.dataset.localLat !== undefined && container.dataset.localLon !== undefined) {
            const origin = [Number(container.dataset.localLat), Number(container.dataset.localLon)];
            const seen = new Set();
            for (const item of results.querySelectorAll('[data-js8-path]')) {
                const { js8Path, band, color } = item.dataset;
                const key = band + '/' + js8Path;
                if (seen.has(key)) continue;
                seen.add(key);
                const points = js8Path.split(' ').slice(1).map(call => locations.get(band + '/' + call));
                if (points.every(Boolean)) {
                    L.polyline([origin, ...points], { color, weight: 3, opacity: 0.75, interactive: false,
                        dashArray: color === 'orange' ? '6 6' : null }).addTo(paths);
                }
            }
        }
        for (const [key, group] of groups) {
            const marker = received.get(key);
            const style = { radius: 8, color: group.color, fillColor: group.color, fillOpacity: 0.85 };
            if (marker) marker.setLatLng(group.position).setStyle(style).setPopupContent(group.content);
            else received.set(key, L.circleMarker(group.position, style).bindPopup(group.content).addTo(map));
        }
        for (const [key, marker] of received) {
            if (!groups.has(key)) {
                marker.remove();
                received.delete(key);
            }
        }
    }

    function updatePskPins() {
        pskLayer.clearLayers();
        if (!pskToggle?.checked) {
            pskLayer.remove();
            return;
        }
        const pins = JSON.parse(results.querySelector('.cm-fido-js8-psk-data')?.dataset.pins || '[]');
        const groups = new Map();
        for (const pin of pins) {
            if (pin.time < cutoff || !bandVisible(pin.band || 'unknown')) continue;
            const popup = document.createElement('div');
            const title = document.createElement('strong');
            title.textContent = pin.title;
            const detail = document.createElement('div');
            detail.className = 'cm-fido-js8-time';
            detail.dataset.utcText = pin.detail;
            detail.textContent = formatTime(pin.detail);
            popup.append(title, detail);
            if (pin.distance) {
                const distance = document.createElement('div');
                distance.textContent = pin.distance;
                popup.append(distance);
            }
            const key = (pin.call || pin.title) + ':' + pin.position.join(',');
            if (!groups.has(key)) groups.set(key, { position: pin.position, content: document.createElement('div') });
            groups.get(key).content.append(popup);
        }
        for (const group of groups.values()) {
            L.circleMarker(group.position, { radius: 13, weight: 2, color: '#a9470a', fillColor: '#f7902b', fillOpacity: 0.55 })
                .bindPopup(group.content).addTo(pskLayer);
        }
        pskLayer.addTo(map);
    }

    pskToggle?.addEventListener('change', () => {
        updatePskPins();
        if (pskToggle.checked && pskLayer.getLayers().length) {
            map.fitBounds(L.featureGroup([...markers, ...received.values(), ...pskLayer.getLayers()]).getBounds(), { maxZoom: 9, padding: [24, 24] });
        }
    });

    const received = new Map();
    refreshPins = () => { updateStations(); updatePskPins(); };
    updateStations();
    updatePskPins();
    const initialLayers = [...markers, ...received.values(), ...pskLayer.getLayers()];
    if (initialLayers.length === 0) {
        map.setView([0, 0], 2);
    } else {
        map.fitBounds(L.featureGroup(initialLayers).getBounds(), { padding: [24, 24], maxZoom: 9 });
    }

    async function refresh() {
        try {
            if (document.hidden) return;
            const versions = Object.fromEntries(Array.from(cards, ([key, card]) => [key, card.version]));
            const response = await fetch(window.location.href, {
                method: 'POST', cache: 'no-store', signal: AbortSignal.timeout(10000),
                headers: { 'X-JS8-Refresh': '1', 'Content-Type': 'application/json' },
                body: JSON.stringify(versions)
            });
            if (response.ok && !response.redirected) {
                const page = new DOMParser().parseFromString(await response.text(), 'text/html');
                const nextStatus = txStatus && page.getElementById(txStatus.id);
                if (nextStatus && nextStatus.innerHTML !== savedTxStatus) {
                    savedTxStatus = nextStatus.innerHTML;
                    txStatus.replaceChildren(...nextStatus.childNodes);
                    updateTimes(txStatus);
                }
                const next = page.getElementById(results.id);
                if (!next) return;
                updateCurrent(next);
                updateVisibility();
                refreshPins();
                if (results.querySelector('.cm-fido-js8-station[open] .cm-fido-js8-query[open]')) return;

                // Compare the compact reply before expanding hundreds of unchanged cards.
                const delta = next.innerHTML;
                if (delta === savedDelta) return;
                for (const slot of next.querySelectorAll('template[data-js8-card]')) {
                    const cached = cards.get(slot.dataset.js8Card);
                    if (!cached) { cards.clear(); savedDelta = null; return; }
                    slot.replaceWith(cached.node.cloneNode(true));
                }
                cacheCards(next);
                savedDelta = delta;
                const expanded = next.innerHTML;
                if (expanded !== savedResults) {
                    const groupsOpen = results.querySelector('.cm-fido-js8-groups')?.open;
                    const whoOpen = results.querySelector('.cm-fido-js8-who-heard')?.open;
                    const openGroups = new Set(Array.from(results.querySelectorAll('.cm-fido-js8-group-senders[open]')).map(row => row.dataset.key));
                    const previous = results.querySelector('.cm-fido-js8-station[open]');
                    const previousScroll = previous?.querySelector('.cm-fido-js8-activity');
                    const scrollTop = previousScroll?.scrollTop ?? 0;
                    const focused = previous?.contains(document.activeElement) ? document.activeElement : null;
                    savedResults = expanded;
                    results.replaceChildren(...next.childNodes);
                    updateTimes(results);
                    const who = results.querySelector('.cm-fido-js8-who-heard');
                    const groups = results.querySelector('.cm-fido-js8-groups');
                    if (groups && groupsOpen !== undefined) groups.open = groupsOpen;
                    if (who && whoOpen) who.open = true;
                    results.querySelectorAll('.cm-fido-js8-group-senders').forEach(row => { row.open = openGroups.has(row.dataset.key); });
                    updateQueryForms();
                    updateVisibility();
                    updateStations();
                    updatePskPins();
                    const card = Array.from(results.querySelectorAll('.cm-fido-js8-station'))
                        .find(candidate => candidate.dataset.key === previous?.dataset.key && !candidate.hidden);
                    if (card) {
                        card.open = true;
                        const activity = card.querySelector('.cm-fido-js8-activity');
                        activity.scrollTop = scrollTop;
                        if (focused) {
                            (focused === previousScroll ? activity : card.querySelector('.cm-fido-js8-station-summary'))
                                .focus({ preventScroll: true });
                        }
                    }
                }
            }
        } catch {
            // Keep the current display through a temporary network failure.
        } finally {
            window.setTimeout(refresh, 30000);
        }
    }
    window.setTimeout(refresh, 30000);
})();
