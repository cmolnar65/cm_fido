(() => {
    const container = document.getElementById('cm-fido-js8-map');
    const results = document.getElementById('cm-fido-js8-results');
    if (!container || !results) return;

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
    });
    updateTimes(results);

    function updateLookupField(select) {
        const field = select.form.querySelector('.cm-fido-js8-heard-call');
        if (!field) return;
        const input = field.querySelector('input');
        const lookup = select.value === 'QUERY CALL';
        field.hidden = !lookup;
        input.disabled = !lookup;
        input.required = lookup;
    }

    function updateQueryForms() {
        results.querySelectorAll('.cm-fido-js8-query select[name="command"]').forEach(updateLookupField);
    }

    results.addEventListener('change', event => {
        if (event.target.matches('.cm-fido-js8-query select[name="command"]')) {
            updateLookupField(event.target);
        }
    });
    updateQueryForms();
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
    let activeCall = '';
    let activityRow = null;
    let activityToggle = null;
    let activityScroll = null;
    let savedResults = results.innerHTML;

    function closeActivity() {
        activityRow?.remove();
        activityToggle?.setAttribute('aria-expanded', 'false');
        const query = activityToggle?.closest('tr')?.querySelector('.cm-fido-js8-query[open]');
        if (query) query.open = false;
        activeCall = '';
        activityRow = activityToggle = activityScroll = null;
    }

    function openActivity(row) {
        closeActivity();
        activityToggle = row.querySelector('.cm-fido-js8-activity-toggle');
        activeCall = activityToggle.textContent;
        activityToggle.setAttribute('aria-expanded', 'true');

        activityRow = document.createElement('tr');
        const cell = document.createElement('td');
        cell.colSpan = row.cells.length;
        activityScroll = document.createElement('div');
        activityScroll.tabIndex = 0;
        activityScroll.setAttribute('aria-label', activeCall);
        activityScroll.style.maxHeight = '16rem';
        activityScroll.style.overflow = 'auto';
        activityScroll.style.overscrollBehavior = 'contain';
        const reports = JSON.parse(row.dataset.activity || '[]');
        if (reports.length) {
            const list = document.createElement('ol');
            for (const [time, text] of reports) {
                const item = document.createElement('li');
                const timestamp = document.createElement('time');
                timestamp.className = 'cm-fido-js8-time';
                timestamp.dataset.utcText = time;
                timestamp.textContent = formatTime(time);
                item.append(timestamp, ' — ' + text);
                list.append(item);
            }
            activityScroll.append(list);
        } else {
            activityScroll.textContent = container.dataset.activityEmpty;
        }
        cell.append(activityScroll);
        activityRow.append(cell);
        row.after(activityRow);
    }

    document.addEventListener('click', event => {
        const row = event.target.closest('#cm-fido-js8-stations tr[data-lat]');
        if (row && results.contains(row)) {
            const query = event.target.closest('.cm-fido-js8-query');
            const sameStation = row.querySelector('.cm-fido-js8-activity-toggle').textContent === activeCall;
            if (query) {
                // Keep form interactions within the selected station.
                if (event.target.closest('summary') && !query.open && !sameStation) {
                    openActivity(row);
                }
                return;
            }
            if (sameStation) {
                closeActivity();
            } else {
                openActivity(row);
            }
        } else if (activityRow && !activityRow.contains(event.target)) {
            closeActivity();
        }
    });
    results.addEventListener('keydown', event => {
        if (event.key === 'Escape' && activityRow) {
            const toggle = activityToggle;
            closeActivity();
            toggle.focus();
        }
    });

    function updateStations() {
        const heard = new Set();
        for (const row of results.querySelectorAll('tbody tr[data-lat]')) {
            const position = [Number(row.dataset.lat), Number(row.dataset.lon)];
            const popup = document.createElement('div');
            const title = document.createElement('strong');
            title.textContent = row.cells[0].textContent + ' — ' + row.cells[1].textContent;
            popup.append(title);
            for (const text of [row.dataset.lastHeard, row.dataset.frequency, row.dataset.snr, row.dataset.remoteSnr,
                row.dataset.hearing, row.dataset.hearingTime].filter(Boolean)) {
                const detail = document.createElement('div');
                detail.className = 'cm-fido-js8-time';
                detail.dataset.utcText = text;
                detail.textContent = formatTime(text);
                popup.append(detail);
            }
            const call = row.cells[0].textContent;
            heard.add(call);
            const query = row.querySelector('.cm-fido-js8-query');
            if (query) {
                const button = document.createElement('button');
                const summary = query.querySelector('summary');
                button.type = 'button';
                button.textContent = summary.textContent;
                button.addEventListener('click', event => {
                    event.stopPropagation();
                    map.closePopup();
                    if (activeCall !== call) openActivity(row);
                    query.open = true;
                    summary.focus();
                    summary.scrollIntoView({ block: 'nearest' });
                });
                popup.append(button);
            }

            const marker = received.get(call);
            if (marker) {
                marker.setLatLng(position).setPopupContent(popup);
            } else {
                received.set(call, L.marker(position).bindPopup(popup).addTo(map));
            }
        }
        for (const [call, marker] of received) {
            if (!heard.has(call)) {
                marker.remove();
                received.delete(call);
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
        for (const pin of pins) {
            const popup = document.createElement('div');
            const title = document.createElement('strong');
            title.textContent = pin.title;
            const detail = document.createElement('div');
            detail.className = 'cm-fido-js8-time';
            detail.dataset.utcText = pin.detail;
            detail.textContent = formatTime(pin.detail);
            popup.append(title, detail);
            L.circleMarker(pin.position, { radius: 13, weight: 2, color: '#a9470a', fillColor: '#f7902b', fillOpacity: 0.55 })
                .bindPopup(popup).addTo(pskLayer);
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
            const response = await fetch(window.location.href, { cache: 'no-store', signal: AbortSignal.timeout(10000) });
            if (response.ok && !response.redirected) {
                const page = new DOMParser().parseFromString(await response.text(), 'text/html');
                const next = page.getElementById(results.id);
                if (next && next.innerHTML !== savedResults && !results.querySelector('.cm-fido-js8-query[open]')) {
                    const whoOpen = results.querySelector('.cm-fido-js8-who-heard')?.open;
                    const previousCall = activeCall;
                    const previousScroll = activityScroll?.scrollTop || 0;
                    const focused = activityScroll === document.activeElement;
                    closeActivity();
                    savedResults = next.innerHTML;
                    results.replaceChildren(...next.childNodes);
                    updateTimes(results);
                    const who = results.querySelector('.cm-fido-js8-who-heard');
                    if (who && whoOpen) who.open = true;
                    updateQueryForms();
                    updateStations();
                    updatePskPins();
                    const row = Array.from(results.querySelectorAll('tbody tr[data-lat]'))
                        .find(candidate => candidate.cells[0].textContent === previousCall);
                    if (row) {
                        openActivity(row);
                        if (focused) activityScroll.focus({ preventScroll: true });
                        activityScroll.scrollTop = previousScroll;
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
