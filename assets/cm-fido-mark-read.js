document.addEventListener('click', function (event) {
    const open = event.target.closest('[data-cm-fido-mark-read-open]');
    if (open && open.nextElementSibling && open.nextElementSibling.tagName === 'DIALOG') {
        open.nextElementSibling.showModal();
        return;
    }
    const close = event.target.closest('[data-cm-fido-mark-read-close]');
    if (close) {
        const dialog = close.closest('dialog');
        if (dialog) dialog.close();
    }
});
