(() => {
    const all = document.querySelector('[data-fbb-bulk-all]');
    if (!all) return;
    const scope = document.querySelector('#cm-fido-fbb-bulk [name="scope"]');
    const records = Array.from(document.querySelectorAll('[data-fbb-bulk-record]'));
    all.disabled = records.length === 0;
    scope.addEventListener('change', () => {
        if (scope.value !== 'all') return;
        all.checked = all.indeterminate = false;
        for (const record of records) record.checked = false;
    });
    all.addEventListener('change', () => {
        scope.value = 'selected';
        for (const record of records) record.checked = all.checked;
    });
    for (const record of records) record.addEventListener('change', () => {
        scope.value = 'selected';
        const checked = records.filter(item => item.checked).length;
        all.checked = checked === records.length;
        all.indeterminate = checked > 0 && checked < records.length;
    });
})();
