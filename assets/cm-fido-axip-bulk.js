(() => {
    'use strict';
    const form = document.getElementById('cm-fido-axip-bulk');
    if (!form) return;
    const fields = form.querySelector('fieldset');
    const status = form.querySelector('[role=status]');
    const summary = form.querySelector('[data-summary]');
    const holds = form.querySelector('[data-holds]');
    const apply = form.querySelector('[data-apply]');
    const stop = form.querySelector('[data-stop]');
    const refresh = form.querySelector('[data-refresh]');
    const all = document.querySelector('[data-spool-all]');
    const boxes = Array.from(document.querySelectorAll('[data-spool-frame]'));
    const scope = form.elements.scope;
    const verb = form.dataset.operation === 'restore' ? 'Restore' : 'Archive';
    let tickets = [], total = 0, stopping = false;
    form.hidden = false;

    function reset() {
        tickets = [];
        total = 0;
        apply.hidden = true;
        status.textContent = summary.textContent = holds.textContent = '';
    }
    function busy(active) {
        fields.disabled = active;
        stop.hidden = !active;
        stop.disabled = false;
        stopping = false;
        all.disabled = active || !boxes.length;
        boxes.forEach(box => { box.disabled = active; });
    }
    function selection() {
        const count = boxes.filter(box => box.checked).length;
        all.checked = count > 0 && count === boxes.length;
        all.indeterminate = count > 0 && !all.checked;
        scope.value = 'selected';
        reset();
    }
    all.addEventListener('change', () => {
        boxes.forEach(box => { box.checked = all.checked; });
        selection();
    });
    boxes.forEach(box => box.addEventListener('change', selection));
    fields.addEventListener('input', reset);
    fields.addEventListener('change', reset);
    stop.addEventListener('click', () => {
        stopping = true;
        stop.disabled = true;
    });
    busy(false);

    async function request(body) {
        body.set('action', 'cm_fido_axip_bulk');
        body.set('_ajax_nonce', form.elements._ajax_nonce.value);
        const response = await fetch(window.ajaxurl, { method: 'POST', body });
        const result = await response.json();
        if (!response.ok || !result.success) {
            throw new Error(typeof result.data === 'string' ? result.data : 'Request failed. Refresh the page.');
        }
        return result.data;
    }

    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (fields.disabled) return;
        reset();
        const body = new FormData(form);
        body.set('step', 'preview');
        body.set('operation', form.dataset.operation);
        if (scope.value === 'selected') {
            boxes.filter(box => box.checked).forEach(box => body.append('selected[]', box.value));
        }
        busy(true);
        const counts = new Map(), reasons = new Map();
        let scanned = 0, protectedCount = 0, review = 0, excluded = 0, cursor = '';
        try {
            do {
                status.textContent = 'Scanning spool… ' + scanned + ' checked.';
                body.set('cursor', cursor);
                const page = await request(body);
                scanned += page.scanned;
                protectedCount += page.protected;
                review += page.review;
                excluded += page.excluded;
                for (const [kind, count] of Object.entries(page.counts)) {
                    counts.set(kind, (counts.get(kind) || 0) + count);
                    total += count;
                }
                for (const [reason, count] of Object.entries(page.holds)) {
                    reasons.set(reason, (reasons.get(reason) || 0) + count);
                }
                tickets.push(...page.tickets);
                cursor = page.next;
            } while (cursor && !stopping);
            if (stopping) {
                reset();
                status.textContent = 'Preview stopped. No files moved.';
                return;
            }
            status.textContent = scanned + ' scanned · ' + total + ' matched · ' + protectedCount +
                ' protected or unavailable · ' + review + ' for individual review · ' + excluded + ' outside filters.';
            summary.textContent = Array.from(counts, ([kind, count]) => kind + ' (' + count + ')').join(' · ');
            if (reasons.size) {
                holds.textContent = 'Left in place — ' +
                    Array.from(reasons, ([reason, count]) => reason + ' (' + count + ')').join(' · ');
            }
            apply.textContent = verb + ' ' + total + (total === 1 ? ' matching file' : ' matching files');
            apply.hidden = !total;
        } catch (error) {
            reset();
            status.textContent = error.message;
        } finally {
            busy(false);
        }
    });

    apply.addEventListener('click', async () => {
        if (fields.disabled || !tickets.length || !window.confirm(verb + ' ' + total +
            ' previewed files? Confirm the AX/IP worker is stopped and you have a backup.')) return;
        busy(true);
        apply.hidden = true;
        let moved = 0, skipped = 0;
        const progress = () => moved + ' moved · ' + skipped + ' skipped · ' + (total - moved - skipped) + ' remaining.';
        try {
            for (const ticket of tickets) {
                status.textContent = progress();
                const batch = await request(new URLSearchParams({ step: 'apply', ticket }));
                moved += batch.moved;
                skipped += batch.skipped;
                if (stopping) break;
            }
            status.textContent = (stopping ? 'Stopped. ' : 'Finished. ') + progress() +
                (skipped ? ' Skipped files changed, are protected or could not be moved.' : '');
        } catch (error) {
            status.textContent = error.message + ' Confirmed moves from completed batches: ' + moved +
                '. The last batch may be partial. Refresh before continuing.';
        } finally {
            tickets = [];
            refresh.hidden = false;
            stop.hidden = true;
            summary.textContent = 'Refresh the list to check the result before restarting the AX/IP worker.';
        }
    });
})();
