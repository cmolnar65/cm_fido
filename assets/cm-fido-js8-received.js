(() => {
    const container = document.getElementById('cm-fido-js8-map');
    const results = document.getElementById('cm-fido-js8-results');
    if (!container || !results || !window.L) return;

    const map = L.map(container);
    L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
        maxZoom: 19,
        attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors',
    }).addTo(map);

    const markers = [];
    if (container.dataset.localLat !== undefined && container.dataset.localLon !== undefined) {
        const position = [Number(container.dataset.localLat), Number(container.dataset.localLon)];
        const label = document.createElement('span');
        label.textContent = container.dataset.localLabel;
        const station = L.circleMarker(position, { radius: 8, color: '#763b04', fillColor: '#f4a340', fillOpacity: 1 })
            .bindPopup(label)
            .addTo(map);
        markers.push(station);
    }
    function updateStations() {
        const heard = new Set();
        for (const row of results.querySelectorAll('tbody tr')) {
            const position = [Number(row.dataset.lat), Number(row.dataset.lon)];
            const popup = document.createElement('div');
            const title = document.createElement('strong');
            title.textContent = row.cells[0].textContent + ' — ' + row.cells[1].textContent;
            popup.append(title);
            for (const text of [row.dataset.lastHeard, row.dataset.frequency, row.dataset.snr]) {
                const detail = document.createElement('div');
                detail.textContent = text;
                popup.append(detail);
            }
            const call = row.cells[0].textContent;
            heard.add(call);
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

    const received = new Map();
    updateStations();
    markers.push(...received.values());
    if (markers.length === 0) {
        map.setView([0, 0], 2);
    } else {
        map.fitBounds(L.featureGroup(markers).getBounds(), { padding: [24, 24], maxZoom: 9 });
    }

    async function refresh() {
        try {
            const response = await fetch(window.location.href, { cache: 'no-store', signal: AbortSignal.timeout(10000) });
            if (response.ok && !response.redirected) {
                const page = new DOMParser().parseFromString(await response.text(), 'text/html');
                const next = page.getElementById(results.id);
                if (next && next.innerHTML !== results.innerHTML) {
                    results.replaceChildren(...next.childNodes);
                    updateStations();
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
