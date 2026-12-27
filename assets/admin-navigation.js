(() => {
    'use strict';
    const finder = document.querySelector('.bbs-admin .bbs-find');
    if (!finder) return;
    const input = finder.querySelector('input');
    const sections = [...finder.querySelectorAll('section')].map(section => ({
        section,
        items: [...section.querySelectorAll('li')].map(item => ({
            item,
            text: [section.querySelector('h2').textContent, item.dataset.original,
                item.querySelector('a').textContent, item.querySelector('span').textContent].join(' ').toLowerCase()
        }))
    }));
    input.addEventListener('input', () => {
        const terms = input.value.trim().toLowerCase().split(/\s+/);
        let count = 0;
        for (const {section, items} of sections) {
            const start = count;
            for (const {item, text} of items) {
                item.hidden = !terms.every(term => text.includes(term));
                if (!item.hidden) count++;
            }
            section.hidden = count === start;
        }
        finder.querySelector('[role=status]').textContent = count ? count + ' matching tasks' : 'No matching tasks. Try a service name.';
    });
    finder.addEventListener('toggle', () => { if (finder.open) input.focus(); });
    const reveal = target => {
        for (let el = target; el; el = el.parentElement) {
            if (el.tagName === 'DETAILS') el.open = true;
        }
    };
    const jump = () => {
        const target = document.getElementById(location.hash.slice(1));
        if (!target || !/^(bbs-|cm-fido-|axip-spool)/.test(target.id)) return;
        reveal(target);
        target.scrollIntoView({block: 'start'});
    };
    window.addEventListener('hashchange', jump);
    document.addEventListener('invalid', event => reveal(event.target), true);
    jump();
})();
