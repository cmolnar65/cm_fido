(() => {
    for (const form of document.querySelectorAll('.cm-fido-area-preferences-form')) {
        for (const controls of form.querySelectorAll('[data-area-column]')) {
            const column = controls.dataset.areaColumn;
            const boxes = form.querySelectorAll('input[name="' + column + '[]"]:enabled');
            if (boxes.length === 0) {
                continue;
            }

            controls.hidden = false;
            controls.addEventListener('click', (event) => {
                const button = event.target.closest('button[data-check]');
                if (button) {
                    for (const box of boxes) {
                        box.checked = button.dataset.check === 'all';
                    }
                }
            });
        }

        // Keep large "All" selections below PHP's form variable limit.
        form.addEventListener('formdata', (event) => {
            for (const column of ['subscriptions', 'downloads']) {
                const field = column + '[]';
                const selected = event.formData.getAll(field);
                event.formData.delete(field);
                event.formData.set(column, selected.join(','));
            }
        });
    }
})();
