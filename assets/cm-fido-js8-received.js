(() => {
    const container = document.getElementById('cm-fido-js8-map');
    const rows = document.querySelectorAll('#cm-fido-js8-stations tbody tr');
    if (!container || !window.L) return;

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
            .bindTooltip(label, { permanent: true, direction: 'top', offset: [0, -8] })
            .addTo(map);
        markers.push(station);
    }
    for (const row of rows) {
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
        markers.push(L.marker(position).bindPopup(popup).addTo(map));
    }
    if (markers.length === 0) {
        map.setView([0, 0], 2);
    } else {
        map.fitBounds(L.featureGroup(markers).getBounds(), { padding: [24, 24], maxZoom: 9 });
    }
})();
