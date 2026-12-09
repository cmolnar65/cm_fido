(() => {
    for (const element of document.querySelectorAll('[data-aprs-map]')) {
        if (!window.L) continue;
        const { markers, trail } = JSON.parse(element.dataset.aprsMap);
        element.querySelector('[data-aprs-map-fallback]')?.remove();
        const map = L.map(element, { scrollWheelZoom: false });
        L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
            maxZoom: 19,
            attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors',
        }).addTo(map);

        if (trail.length > 1) L.polyline(trail).addTo(map);
        for (const entry of markers) {
            const popup = document.createElement('div');
            const name = document.createElement('a');
            name.href = entry.url;
            name.textContent = entry.label;
            const heard = document.createElement('div');
            heard.textContent = entry.heard;
            const symbol = document.createElement('div');
            symbol.textContent = entry.symbol;
            popup.append(name, heard, symbol);
            L.circleMarker(entry.point, { radius: 7, fillOpacity: 0.8 }).addTo(map).bindPopup(popup);
        }
        const positions = [...trail, ...markers.map(entry => entry.point)];
        map.fitBounds(L.latLngBounds(positions), { maxZoom: 13, padding: [20, 20] });
    }
})();
