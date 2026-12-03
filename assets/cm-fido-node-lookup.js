(() => {
    'use strict';

    const settings = window.cmFidoNodeLookup;
    if (!settings || !settings.ajaxUrl) {
        return;
    }

    const timers = new WeakMap();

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
            button.textContent = [entry.address, entry.system_name, entry.location]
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
                renderDetails(row.querySelector('.cm-fido-node-lookup-details'), entry);
                row.querySelector('.cm-fido-node-lookup-search').value = '';
                container.replaceChildren();
            });
            container.appendChild(button);
        });
    }

    async function search(row, query) {
        const container = row.querySelector('.cm-fido-node-lookup-results');
        if (query.length < 2) {
            setMessage(container, query.length ? settings.minimum : '');
            return;
        }
        setMessage(container, settings.searching);
        const body = new URLSearchParams({
            action: 'cm_fido_nodelist_lookup',
            nonce: settings.nonce,
            query,
        });

        try {
            const response = await fetch(settings.ajaxUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
                body,
            });
            const payload = await response.json();
            if (!response.ok || !payload.success || !payload.data) {
                setMessage(container, settings.error);
                return;
            }
            renderResults(row, payload.data.results || []);
        } catch (error) {
            setMessage(container, settings.error);
        }
    }

    document.querySelectorAll('.cm-fido-node-lookup-search').forEach((input) => {
        input.addEventListener('input', () => {
            const row = input.closest('tr');
            window.clearTimeout(timers.get(input));
            timers.set(input, window.setTimeout(() => search(row, input.value.trim()), 250));
        });
    });
})();
