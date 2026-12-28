(() => {
    const all = document.querySelector('[data-fbb-bulk-all]');
    if (!all) return;
    const records = Array.from(document.querySelectorAll('[data-fbb-bulk-record]'));
    all.disabled = records.length === 0;
    all.addEventListener('change', () => {
        for (const record of records) record.checked = all.checked;
    });
    for (const record of records) record.addEventListener('change', () => {
        const checked = records.filter(item => item.checked).length;
        all.checked = checked === records.length;
        all.indeterminate = checked > 0 && checked < records.length;
    });
})();
