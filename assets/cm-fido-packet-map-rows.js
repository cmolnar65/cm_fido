document.addEventListener('click', function (event) {
    const add = event.target.closest('[data-add-row]');
    if (add) {
        const body = document.getElementById(add.dataset.addRow);
        const template = document.getElementById(add.dataset.template);
        if (body && template) {
            let index = parseInt(body.dataset.nextIndex || '0', 10);
            while (body.querySelector('[name*="[' + index + ']"]')) index++;
            body.dataset.nextIndex = String(index + 1);
            body.insertAdjacentHTML('beforeend', template.innerHTML.split('__INDEX__').join(String(index)));
        }
        return;
    }
    const remove = event.target.closest('[data-remove-row]');
    if (remove) {
        const row = remove.closest('tr');
        if (row) row.remove();
    }
});
