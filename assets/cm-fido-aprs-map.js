(() => {
    const portColor = port => {
        const commonColors = ['#475569', '#1769aa', '#7950a5', '#217744', '#b04b13', '#ae2664'];
        return commonColors[port] ?? `hsl(${(port * 137.508) % 360}, 65%, 35%)`;
    };

    const dot = (port, weather = false) => {
        const element = document.createElement('span');
        element.className = 'cm-fido-aprs-map-dot';
        element.style.backgroundColor = portColor(port);
        element.textContent = weather ? 'w' : '';
        return element;
    };

    const appendText = (parent, tag, text) => {
        const child = document.createElement(tag);
        child.textContent = text;
        parent.append(child);
    };

    for (const element of document.querySelectorAll('[data-aprs-map]')) {
        if (!window.L) continue;
        const { markers, trail, weatherLegend } = JSON.parse(element.dataset.aprsMap);
        element.querySelector('[data-aprs-map-fallback]')?.remove();
        const map = L.map(element, { scrollWheelZoom: false });
        L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
            maxZoom: 19,
            attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors',
        }).addTo(map);

        if (trail.length > 1) L.polyline(trail).addTo(map);
        const ports = new Map();
        let showWeatherLegend = false;
        for (const entry of markers) {
            ports.set(entry.port, entry.portLabel);
            const popup = document.createElement('div');
            popup.className = 'cm-fido-aprs-map-popup';
            const name = document.createElement('a');
            name.href = entry.url;
            name.textContent = entry.label;
            popup.append(name);
            appendText(popup, 'div', entry.heard);
            for (const detail of entry.details) appendText(popup, 'div', detail);

            const hasWeather = entry.weatherHeard !== '';
            if (hasWeather) {
                showWeatherLegend = true;
                appendText(popup, 'strong', entry.weatherHeard);
                const readings = document.createElement('dl');
                for (const [label, value] of Object.entries(entry.weather)) {
                    appendText(readings, 'dt', label);
                    appendText(readings, 'dd', value);
                }
                popup.append(readings);
            }

            const icon = L.divIcon({
                className: 'cm-fido-aprs-map-icon',
                html: dot(entry.port, hasWeather),
                iconSize: [20, 20],
                iconAnchor: [10, 10],
                popupAnchor: [0, -10],
            });
            const title = `${entry.label} · ${entry.portLabel}`;
            L.marker(entry.point, { icon, title }).addTo(map).bindPopup(popup);
        }
        if (ports.size) {
            const legend = document.createElement('ul');
            legend.className = 'cm-fido-aprs-map-legend';
            for (const [port, label] of [...ports].sort(([left], [right]) => left - right)) {
                const item = document.createElement('li');
                item.append(dot(port), document.createTextNode(label));
                legend.append(item);
            }
            if (showWeatherLegend) appendText(legend, 'li', weatherLegend);
            element.after(legend);
        }
        const positions = [...trail, ...markers.map(entry => entry.point)];
        map.fitBounds(L.latLngBounds(positions), { maxZoom: 13, padding: [20, 20] });
    }
})();
