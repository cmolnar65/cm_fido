// Static BBS artwork only. Message data never becomes HTML or a live terminal input stream.
(() => {
    'use strict';
    const palette = ['#000','#a00','#0a0','#a50','#00a','#a0a','#0aa','#aaa',
        '#555','#f55','#5f5','#ff5','#55f','#f5f','#5ff','#fff'];

    function render(text) {
        if (text.length > 131072) return null;
        // Older FTN imports discard ESC. Require multiple cooperating codes before
        // interpreting bare brackets, and leave literal brackets alone in intact ANSI.
        const intact = /\x1b\[|\u009b/.test(text);
        if (!intact && !(/\[(?:[01];)?(?:[349]|10)[0-7]m/.test(text) &&
            /\[(?:0?m|\d{1,3}[CDGH]|\d{1,3};\d{1,3}[Hf])/.test(text))) return null;
        const csi = intact ? /(?:\x1b\[|\u009b)([\d;]{0,48})([A-Za-z])/g
            : /\[([\d;]{1,48})([mABCDGHfJKsu])/g;
        let x = 0, y = 0, saved = [0,0], fg = 7, bg = 0, bright = false, inverse = false, underline = false;
        let runs = 0, controls = 0, offset = 0;
        const lines = [[]];
        function write(chunk) {
            for (const ch of chunk) {
                if (ch === '\n') { ++y; x = 0; continue; }
                if (ch === '\t') { x += 8 - x % 8; continue; }
                if (ch === '\b') { x = Math.max(0,x-1); continue; }
                if (ch < ' ') continue;
                if (x >= 1024 || y >= 2048) return false;
                const line = lines[y] ??= [];
                const color = bright && fg < 8 ? fg + 8 : fg;
                line[x++] = [ch, inverse ? bg : color, inverse ? color : bg, underline];
            }
            return true;
        }
        for (const match of text.matchAll(csi)) {
            if (++controls > 8192 || !write(text.slice(offset,match.index))) return null;
            offset = match.index + match[0].length;
            const args = match[1].split(';').map(Number);
            const n = args[0] || 1;
            switch (match[2]) {
                case 'm':
                    for (const v of args) {
                        if (v === 0) { fg = 7; bg = 0; bright = inverse = underline = false; }
                        else if (v === 1 || v === 22) bright = v === 1;
                        else if (v === 4 || v === 24) underline = v === 4;
                        else if (v === 7 || v === 27) inverse = v === 7;
                        else if (v === 39) fg = 7;
                        else if (v === 49) bg = 0;
                        else if (v >= 30 && v <= 37) fg = v - 30;
                        else if (v >= 40 && v <= 47) bg = v - 40;
                        else if (v >= 90 && v <= 97) fg = v - 82;
                        else if (v >= 100 && v <= 107) bg = v - 92;
                        else if (v === 38 || v === 48) break;
                    }
                    break;
                case 'A': y = Math.max(0,y-n); break;
                case 'B': y += n; break;
                case 'C': x += n; break;
                case 'D': x = Math.max(0,x-n); break;
                case 'G': x = n-1; break;
                case 'H': case 'f': y = n-1; x = (args[1] || 1)-1; break;
                case 's': saved = [x,y]; break;
                case 'u': [x,y] = saved; break;
                case 'J': if (args[0] === 2) { lines.length = 0; x = y = 0; } break;
                case 'K':
                    if (args[0] === 2) lines[y] = [];
                    else if (lines[y] && !args[0]) lines[y].length = Math.min(lines[y].length,x);
                    break;
            }
            if (x > 1024 || y >= 2048) return null;
        }
        if (!controls || !write(text.slice(offset))) return null;
        const fragment = document.createDocumentFragment();
        let size = 0;
        for (let row = 0; row < lines.length; ++row) {
            if (row) fragment.append('\n');
            const line = lines[row] || [];
            if ((size += line.length) > 262144) return null;
            let span, style, value = '';
            for (const cell of line) {
                const [ch, front, back, under] = cell || [' ',7,0,false];
                const key = front + 16*back + (under ? 256 : 0);
                if (style !== key) {
                    if (++runs > 8192) return null;
                    if (span) span.textContent = value;
                    style = key;
                    value = '';
                    span = document.createElement('span');
                    span.style.color = palette[front];
                    span.style.backgroundColor = palette[back];
                    if (under) span.style.textDecoration = 'underline';
                    fragment.append(span);
                }
                value += ch;
            }
            if (span) span.textContent = value;
        }
        return fragment;
    }

    for (const body of document.querySelectorAll('.cm-fido-message-body, .cm-fido-mailbox-body')) {
        const raw = body.textContent;
        const art = render(raw.replace(/\r\n?/g,'\n'));
        if (!art) continue;
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'cm-fido-mail-button ansi-toggle';
        button.textContent = 'Show original text';
        body.before(button);
        body.replaceChildren(art);
        body.classList.add('ansi-art');
        button.addEventListener('click', () => {
            const enabled = body.classList.toggle('ansi-art');
            if (enabled) body.replaceChildren(art);
            else {
                art.append(...body.childNodes);
                body.textContent = raw;
            }
            button.textContent = enabled ? 'Show original text' : 'Show ANSI';
        });
    }
})();
