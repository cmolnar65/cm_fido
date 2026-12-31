// The server renders all three views. Keep selection local to each message.
(() => {
    'use strict';
    for (const message of document.querySelectorAll('.cm-fido-ansi')) {
        const controls = message.querySelector('.ansi-controls');
        const buttons = controls.querySelectorAll('[data-view]');
        const panels = message.querySelectorAll('[data-panel]');
        for (const button of buttons) {
            button.addEventListener('click', () => {
                for (const option of buttons) option.setAttribute('aria-pressed', String(option === button));
                for (const panel of panels) panel.hidden = panel.dataset.panel !== button.dataset.view;
            });
        }
        controls.hidden = false;
    }
})();
