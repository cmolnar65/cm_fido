(() => {
    'use strict';

    const settings = window.cmFidoNodeLookup;
    if (!settings || !settings.ajaxUrl) {
        return;
    }

    const timers = new WeakMap();
    const pending = new WeakMap();

    function directory(root) {
        return root.querySelector('.cm-fido-nodelist-directory')?.value || '0';
    }

    function setMessage(container, message) {
        container.replaceChildren();
        if (!message) {
            return;
        }
        const note = document.createElement('p');
        note.className = 'description';
        note.textContent = message;
        container.appendChild(note);
    }

    function renderDetails(container, entry) {
        container.replaceChildren();
        const lines = [];
        const identity = [entry.system_name, entry.location].filter(Boolean).join(' · ');
        if (identity) {
            lines.push(identity);
        }
        if (entry.sysop) {
            lines.push(`${settings.sysopLabel}: ${entry.sysop}`);
        }
        if (entry.binkp && entry.host) {
            lines.push(`${settings.binkp}: ${entry.host}:${entry.port}`);
        } else if (entry.binkp) {
            lines.push(settings.hostMissing);
        } else {
            lines.push(settings.notAdvertised);
        }
        if (entry.status) {
            lines.push(`${settings.statusLabel}: ${entry.status}`);
        }
        if (entry.routing && entry.routing.next_hop_address) {
            lines.push(`${settings.routingLabel}: ${entry.routing.label} — ${settings.viaLabel} ${entry.routing.next_hop_address}`);
            if (entry.routing.message_address) {
                lines.push(`${settings.messageAddressLabel}: ${entry.routing.message_address}`);
            }
        } else if (entry.route_candidates && entry.route_candidates.length) {
            const candidates = entry.route_candidates.map((candidate) => {
                const type = candidate.type === 'hub' ? settings.hubLabel : settings.hostLabel;
                const peerStatus = candidate.configured ? settings.enabledPeer : settings.peerNotConfigured;
                return `${type} ${candidate.address} (${peerStatus})`;
            });
            lines.push(`${settings.candidateLabel}: ${candidates.join(' · ')}`);
        } else {
            lines.push(`${settings.routingLabel}: ${settings.noRoute}`);
        }

        const note = document.createElement('p');
        note.className = 'description';
        note.textContent = lines.join(' · ');
        container.appendChild(note);
    }

    function renderResults(row, entries) {
        const container = row.querySelector('.cm-fido-node-lookup-results');
        container.replaceChildren();
        if (!entries.length) {
            setMessage(container, settings.noResults);
            return;
        }

        entries.forEach((entry) => {
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'button button-small';
            button.style.margin = '2px 4px 2px 0';
            const summary = entry.routing && entry.routing.next_hop_address
                ? `${settings.viaLabel} ${entry.routing.next_hop_address}`
                : '';
            button.textContent = [entry.address, entry.system_name, entry.location, summary]
                .filter(Boolean)
                .join(' — ');
            button.addEventListener('click', () => {
                const address = row.querySelector('.cm-fido-peer-address');
                address.value = entry.address;
                address.dispatchEvent(new Event('change', { bubbles: true }));
                if (entry.binkp && entry.host) {
                    const host = row.querySelector('.cm-fido-peer-host');
                    const port = row.querySelector('.cm-fido-peer-port');
                    if (host) host.value = entry.host;
                    if (port && entry.port) port.value = entry.port;
                }
                const zmh = row.querySelector('.cm-fido-peer-zmh');
                if (zmh) {
                    if (!zmh.disabled) {
                        zmh.dataset.manual = zmh.checked ? '1' : '0';
                    }
                    zmh.disabled = Boolean(entry.zmh_only);
                    zmh.checked = zmh.disabled || zmh.dataset.manual === '1';
                }
                renderDetails(row.querySelector('.cm-fido-node-lookup-details'), entry);
                row.querySelector('.cm-fido-node-lookup-search').value = '';
                container.replaceChildren();
            });
            container.appendChild(button);
        });
    }

    async function search(row, query) {
        const container = row.querySelector('.cm-fido-node-lookup-results');
        const request = Symbol();
        pending.set(container, request);
        if (query.length < 2) {
            setMessage(container, query.length ? settings.minimum : '');
            return;
        }
        setMessage(container, settings.searching);
        const body = new URLSearchParams({
            action: 'cm_fido_nodelist_lookup',
            nonce: settings.nonce,
            query,
            directory_zone: directory(row),
        });

        try {
            const response = await fetch(settings.ajaxUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
                body,
            });
            const payload = await response.json();
            if (pending.get(container) !== request) return;
            if (!response.ok || !payload.success || !payload.data) {
                setMessage(container, settings.error);
                return;
            }
            renderResults(row, payload.data.results || []);
        } catch (error) {
            if (pending.get(container) === request) setMessage(container, settings.error);
        }
    }

    function routeSummary(entry) {
        if (entry.routing && entry.routing.next_hop_address) {
            let summary = `${entry.routing.label} — ${settings.viaLabel} ${entry.routing.next_hop_address}`;
            if (entry.routing.message_address) {
                summary += ` (${settings.messageAddressLabel}: ${entry.routing.message_address})`;
            }
            return summary;
        }
        if (entry.route_candidates && entry.route_candidates.length) {
            return `${settings.candidateLabel}: ` + entry.route_candidates.map((candidate) => {
                const type = candidate.type === 'hub' ? settings.hubLabel : settings.hostLabel;
                const peerStatus = candidate.configured ? settings.enabledPeer : settings.peerNotConfigured;
                return `${type} ${candidate.address} (${peerStatus})`;
            }).join(' · ');
        }
        return settings.noRoute;
    }

    function renderDirectoryResults(container, entries) {
        container.replaceChildren();
        if (!entries.length) {
            setMessage(container, settings.noResults);
            return;
        }

        const table = document.createElement('table');
        table.className = 'widefat striped';
        const head = document.createElement('thead');
        const headerRow = document.createElement('tr');
        [settings.addressLabel, settings.typeLabel, settings.systemLabel, settings.locationLabel, settings.routeLabel]
            .forEach((label) => {
                const cell = document.createElement('th');
                cell.scope = 'col';
                cell.textContent = label;
                headerRow.appendChild(cell);
            });
        head.appendChild(headerRow);
        table.appendChild(head);

        const body = document.createElement('tbody');
        entries.forEach((entry) => {
            const row = document.createElement('tr');
            [
                entry.address,
                [entry.entry_type, entry.status].filter(Boolean).join(' '),
                entry.system_name,
                entry.location,
                routeSummary(entry),
            ].forEach((value) => {
                const cell = document.createElement('td');
                cell.textContent = value || '';
                row.appendChild(cell);
            });
            body.appendChild(row);
        });
        table.appendChild(body);
        container.appendChild(table);
        if (entries.length === 25) {
            const note = document.createElement('p');
            note.className = 'description';
            note.textContent = settings.limitNote;
            container.appendChild(note);
        }
    }

    async function searchDirectory(input, button, container) {
        const query = input.value.trim();
        const root = input.closest('.cm-fido-directory-search');
        const request = Symbol();
        pending.set(container, request);
        if (query.length < 2) {
            setMessage(container, settings.minimum);
            return;
        }
        button.disabled = true;
        setMessage(container, settings.searching);
        const body = new URLSearchParams({
            action: 'cm_fido_nodelist_lookup',
            nonce: settings.nonce,
            query,
            directory_zone: directory(root),
        });
        try {
            const response = await fetch(settings.ajaxUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
                body,
            });
            const payload = await response.json();
            if (pending.get(container) !== request) return;
            if (!response.ok || !payload.success || !payload.data) {
                setMessage(container, settings.searchFailed);
                return;
            }
            renderDirectoryResults(container, payload.data.results || []);
        } catch (error) {
            if (pending.get(container) === request) setMessage(container, settings.searchFailed);
        } finally {
            if (pending.get(container) === request) button.disabled = false;
        }
    }

    document.querySelectorAll('.cm-fido-node-lookup-search').forEach((input) => {
        const row = input.closest('tr');
        input.addEventListener('input', () => {
            window.clearTimeout(timers.get(input));
            timers.set(input, window.setTimeout(() => search(row, input.value.trim()), 250));
        });
        input.addEventListener('keydown', (event) => {
            if (event.key === 'Enter') {
                event.preventDefault();
                window.clearTimeout(timers.get(input));
                search(row, input.value.trim());
            }
        });
        const button = row.querySelector('.cm-fido-node-lookup-submit');
        row.querySelector('.cm-fido-nodelist-directory')?.addEventListener('change', () => {
            window.clearTimeout(timers.get(input));
            search(row, input.value.trim());
        });
        if (button) {
            button.addEventListener('click', () => {
                window.clearTimeout(timers.get(input));
                search(row, input.value.trim());
            });
        }
    });

    const directorySearch = document.querySelector('.cm-fido-directory-search');
    if (directorySearch) {
        const input = directorySearch.querySelector('.cm-fido-directory-search-input');
        const button = directorySearch.querySelector('.cm-fido-directory-search-submit');
        const results = directorySearch.querySelector('.cm-fido-directory-search-results');
        if (input && button && results) {
            directorySearch.querySelector('.cm-fido-nodelist-directory')?.addEventListener('change', () => {
                pending.delete(results);
                button.disabled = false;
                setMessage(results, '');
                if (input.value.trim().length >= 2) searchDirectory(input, button, results);
            });
            button.addEventListener('click', () => searchDirectory(input, button, results));
            input.addEventListener('keydown', (event) => {
                if (event.key === 'Enter') {
                    event.preventDefault();
                    searchDirectory(input, button, results);
                }
            });
        }
    }
})();
