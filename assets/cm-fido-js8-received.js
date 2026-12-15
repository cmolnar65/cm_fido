(() => {
    const container = document.getElementById('cm-fido-js8-map');
    const rows = document.querySelectorAll('#cm-fido-js8-stations tbody tr');
    if (!container || !window.L || !rows.length) return;

    const map = L.map(container);
    L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
        maxZoom: 19,
        attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors',
    }).addTo(map);

    const markers = [];
    for (const row of rows) {
        const position = [Number(row.dataset.lat), Number(row.dataset.lon)];
        const label = document.createElement('span');
        label.textContent = row.cells[0].textContent + ' — ' + row.cells[1].textContent;
        markers.push(L.marker(position).bindPopup(label).addTo(map));
    }
    map.fitBounds(L.featureGroup(markers).getBounds(), { padding: [24, 24], maxZoom: 9 });
})();
