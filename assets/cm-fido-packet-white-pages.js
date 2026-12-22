document.querySelectorAll('[data-packet-white-pages]').forEach((lookup) => {
    const form = lookup.closest('form');
    const recipient = form.elements.namedItem('to_callsign');
    const route = form.elements.namedItem('at_route');
    const query = lookup.querySelector('[data-wp-callsign]');
    const search = lookup.querySelector('[data-wp-search]');
    const status = lookup.querySelector('[data-wp-status]');
    const results = lookup.querySelector('[data-wp-results]');

    const pickup = form.elements.namedItem('js8_pickup');
    if (pickup) {
        const submit = form.querySelector('[data-js8-label]');
        const packetLabel = submit.textContent;
        const suffix = /@JS8$/i;
        const delivery = form.elements.namedItem('js8_delivery');
        const subject = form.elements.namedItem('subject');
        delivery?.addEventListener('change', syncPickup);
        function syncPickup() {
            const address = recipient.value.trim();
            if (suffix.test(address) && !/^SMTP:/i.test(address)) {
                pickup.checked = true;
            }
            const rf = delivery && delivery.value !== 'normal';
            route.disabled = pickup.checked || rf;
            lookup.hidden = route.disabled;
            if (delivery) {
                const conflict = rf && pickup.checked;
                delivery.setCustomValidity(conflict ? 'Clear local pickup or choose Normal delivery.' : '');
                subject.disabled = rf;
                for (const [name, active] of [['js8_port', rf], ['via', delivery.value === 'relay'], ['mailbox', delivery.value === 'remote']]) {
                    const field = form.elements.namedItem(name);
                    if (!field) continue;
                    field.disabled = !active;
                    field.required = active;
                }
            }
            submit.textContent = rf ? 'Queue public JS8 transmission' : pickup.checked ? submit.dataset.js8Label : packetLabel;
        }
        pickup.addEventListener('change', () => {
            const address = recipient.value.trim();
            if (!pickup.checked) {
                recipient.value = address.replace(suffix, '');
            } else if (address && !address.includes('@') && !/^SMTP:/i.test(address)) {
                recipient.value = address + '@JS8';
            }
            syncPickup();
        });
        recipient.addEventListener('input', syncPickup);
        recipient.addEventListener('change', syncPickup);
        window.addEventListener('pageshow', syncPickup);
        syncPickup();
    }

    async function findHomeBbs() {
        if (search.disabled) {
            return;
        }
        const callsign = (query.value.trim() || recipient.value.trim()).toUpperCase();
        query.value = callsign;
        status.textContent = '';
        results.replaceChildren();
        results.hidden = true;
        if (!/^[A-Z0-9]{1,6}$/.test(callsign)) {
            status.textContent = lookup.dataset.error;
            return;
        }

        search.disabled = true;
        try {
            const response = await fetch(lookup.dataset.url, {
                method: 'POST',
                credentials: 'same-origin',
                body: new URLSearchParams({
                    action: 'cm_fido_packet_white_pages',
                    _ajax_nonce: lookup.dataset.nonce,
                    callsign,
                }),
            });
            const payload = await response.json();
            if (!response.ok || !payload.success || !Array.isArray(payload.data)) {
                throw new Error('White Pages lookup failed');
            }
            for (const entry of payload.data) {
                const item = document.createElement('li');
                const choice = document.createElement('button');
                choice.type = 'button';
                choice.textContent = entry.callsign + ' @ ' + entry.home_bbs;
                choice.addEventListener('click', () => {
                    route.value = entry.home_bbs;
                    route.focus();
                    status.textContent = lookup.dataset.selected;
                });
                item.append(choice);
                results.append(item);
            }
            results.hidden = payload.data.length === 0;
            status.textContent = results.hidden ? lookup.dataset.empty : '';
        } catch (error) {
            status.textContent = lookup.dataset.error;
        } finally {
            search.disabled = false;
        }
    }

    search.addEventListener('click', findHomeBbs);
    query.addEventListener('keydown', (event) => {
        if (event.key === 'Enter') {
            event.preventDefault();
            findHomeBbs();
        }
    });
});
