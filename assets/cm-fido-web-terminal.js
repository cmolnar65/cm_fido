(() => {
    const terminal = document.querySelector('[data-web-terminal]');
    if (!terminal) return;

    const transcript = terminal.querySelector('[data-terminal-log]');
    const status = terminal.querySelector('[data-terminal-status]');
    const connectButton = terminal.querySelector('[data-terminal-connect]');
    const disconnectButton = terminal.querySelector('[data-terminal-disconnect]');
    const form = terminal.querySelector('[data-terminal-form]');
    const input = form.querySelector('input');
    const sendButton = form.querySelector('button');
    let socket = null;
    let request = null;
    let ready = false;
    let inputMode = '';
    const commandPlaceholder = input.placeholder;
    let decoder = new TextDecoder();
    let escape = '';
    let color = '', background = '';
    let selected = false;
    let underlined = false;
    let transcriptLength = 0;

    function update(label, busy) {
        status.textContent = label;
        connectButton.disabled = busy;
        disconnectButton.disabled = !busy;
        input.disabled = !ready;
        sendButton.disabled = !ready;
    }

    const ansiColors = {
        30: ['#171717', '#aaa'], 31: ['#a22525', '#ff7878'],
        32: ['#176426', '#83dd89'], 33: ['#765400', '#ffdf80'],
        34: ['#274ca4', '#91aaff'], 35: ['#8b287e', '#eaa3eb'],
        36: ['#006c77', '#5ee6ee'], 37: ['#535353', '#ddd'],
        90: ['#545454', '#999'], 91: ['#a63838', '#ff9b9b'],
        92: ['#2a682f', '#adfbb2'], 93: ['#6e5900', '#fff3ad'],
        94: ['#3c4c96', '#b8c5ff'], 95: ['#843783', '#ffc1ff'],
        96: ['#006774', '#a8f8ff'], 97: ['#444', '#fff'],
    };

    function appendText(value) {
        if (!value) return;
        const style = selected ? 'terminal-selection' : (underlined ? 'terminal-text terminal-underline' : 'terminal-text');
        let span = transcript.lastElementChild;
        if (!span || span.className !== style || span.dataset.ansiColor !== color || span.dataset.ansiBackground !== background) {
            span = document.createElement('span');
            span.className = style;
            span.dataset.ansiColor = color;
            span.dataset.ansiBackground = background;
            if (background !== '') {
                // The mail renderer supplies explicit DOS foreground/background pairs.
                span.style.backgroundColor = doorPalette[background];
                span.style.color = color ? doorPalette[Number(color) - (Number(color) >= 90 ? 82 : 30)] : doorPalette[7];
            } else if (ansiColors[color]) {
                span.style.setProperty('--terminal-ansi-color', `light-dark(${ansiColors[color].join(', ')})`);
                span.style.setProperty('--terminal-ansi-contrast', 'light-dark(white, #151515)');
            }
            transcript.append(span);
        }
        span.append(value);
        transcriptLength += value.length;
        while (transcriptLength > 200000 && transcript.firstElementChild) {
            const first = transcript.firstElementChild;
            const length = first.textContent.length;
            if (length <= transcriptLength - 200000) {
                first.remove();
                transcriptLength -= length;
            } else {
                first.textContent = first.textContent.slice(transcriptLength - 200000);
                transcriptLength = 200000;
            }
        }
    }

    function eraseCurrentLine() {
        while (transcript.lastElementChild) {
            const span = transcript.lastElementChild;
            const text = span.textContent;
            const lineBreak = text.lastIndexOf('\n');
            if (lineBreak >= 0) {
                span.textContent = text.slice(0, lineBreak + 1);
                transcriptLength -= text.length - lineBreak - 1;
                return;
            }
            transcriptLength -= text.length;
            span.remove();
        }
    }

    // Native browser doors use their own bounded 80x25 ANSI grid. Keep the
    // existing Tic-Tac-Toe transcript and input contract unchanged.
    let doorGrid = [], doorRow = 0, doorCol = 0, doorStyle = [7, 0, false], doorSaved = [0, 0], doorEscape = '';
    const doorPalette = ['#000000','#aa0000','#00aa00','#aa5500','#0000aa','#aa00aa','#00aaaa','#aaaaaa',
        '#555555','#ff5555','#55ff55','#ffff55','#5555ff','#ff55ff','#55ffff','#ffffff'];
    const doorBlank = () => [' ', doorStyle[0], doorStyle[1], doorStyle[2]];
    const doorLine = () => Array.from({length:80}, doorBlank);
    function resetDoorGrid() {
        doorStyle = [7, 0, false]; doorGrid = Array.from({length:25}, doorLine);
        doorRow = doorCol = 0; doorSaved = [0,0]; doorEscape = '';
    }
    function renderDoorGrid() {
        const pre = document.createElement('span');
        pre.style.cssText = 'display:block;width:max-content;background:#000;color:#aaa;white-space:pre;line-height:inherit';
        for (const row of doorGrid) {
            let last = '', span;
            for (const [ch, f, b, under] of row) {
                const style = 'color:' + doorPalette[f] + ';background:' + doorPalette[b] + ';text-decoration:' + (under ? 'underline' : 'none');
                if (style !== last || !span) { span = document.createElement('span'); span.style.cssText = style; pre.append(span); last = style; }
                span.append(ch);
            }
            pre.append('\n');
        }
        transcript.replaceChildren(pre);
    }
    function appendDoor(value) {
        const chunks = (doorEscape + value).split(/(\x1b\[[?0-9;]*[A-Za-z]|\x1b\][^\x07\x1b]*(?:\x07|\x1b\\))/);
        doorEscape = '';
        const nextRow = () => {
            if (++doorRow >= 25) { doorGrid.shift(); doorGrid.push(doorLine()); doorRow = 24; }
        };
        for (let i=0;i<chunks.length;i++) {
            let part = chunks[i];
            if (i % 2) {
                const m = part.match(/^\x1b\[([0-9;]*)([A-Za-z])$/);
                if (!m) continue; // Never process OSC or private-mode commands.
                const p=m[1].split(';').map(Number),n=p[0]||1,op=m[2];
                if(op==='m') for(const k of p) {
                    if(k===0)doorStyle=[7,0,false]; else if(k===1)doorStyle[0]|=8;
                    else if(k===22)doorStyle[0]&=7;else if(k===4)doorStyle[2]=true;else if(k===24)doorStyle[2]=false;
                    else if(k>=30&&k<=37)doorStyle[0]=(doorStyle[0]&8)+k-30;
                    else if(k>=40&&k<=47)doorStyle[1]=k-40;else if(k>=90&&k<=97)doorStyle[0]=k-90+8;
                    else if(k>=100&&k<=107)doorStyle[1]=k-100+8;else if(k===39)doorStyle[0]=7;else if(k===49)doorStyle[1]=0;
                    else if(k===7)[doorStyle[0],doorStyle[1]]=[doorStyle[1],doorStyle[0]];
                }
                else if(op==='H'||op==='f'){doorRow=n-1;doorCol=(p[1]||1)-1;}
                else if(op==='A')doorRow-=n;else if(op==='B')doorRow+=n;else if(op==='C')doorCol+=n;else if(op==='D')doorCol-=n;
                else if(op==='E'){doorRow+=n;doorCol=0;}else if(op==='F'){doorRow-=n;doorCol=0;}
                else if(op==='G')doorCol=n-1;else if(op==='d')doorRow=n-1;
                else if(op==='s')doorSaved=[doorRow,doorCol];else if(op==='u')[doorRow,doorCol]=doorSaved;
                else if(op==='J'||op==='K')for(let r=0;r<25;r++)for(let c=0;c<80;c++) {
                    if(op==='K'&&r!==doorRow)continue;
                    if(p[0]===2||(p[0]===0&&r*80+c>=doorRow*80+doorCol)||(p[0]===1&&r*80+c<=doorRow*80+doorCol))doorGrid[r][c]=doorBlank();
                }
                doorRow=Math.max(0,Math.min(24,doorRow));doorCol=Math.max(0,Math.min(79,doorCol));
                continue;
            }
            const partial=i===chunks.length-1?part.match(/\x1b(?:\[[?0-9;]{0,48})?$/):null;
            if(partial){doorEscape=partial[0];part=part.slice(0,-doorEscape.length);}
            for(const ch of part) {
                if(ch==='\r')doorCol=0;
                else if(ch==='\n'){nextRow();doorCol=0;}
                else if(ch==='\b')doorCol=Math.max(0,doorCol-1);
                else if(ch==='\t')doorCol=Math.min(79,doorCol+8-doorCol%8);
                else if(ch==='\x0c')resetDoorGrid();
                else if(ch>=' '&&ch!=='\x7f'){
                    if(doorCol>=80){doorCol=0;nextRow();}
                    doorGrid[doorRow][doorCol++]=[ch,...doorStyle];
                }
            }
        }
        renderDoorGrid();
    }

    function append(value) {
        if (inputMode === 'door-general') { appendDoor(value); return; }
        const follow = transcript.scrollHeight - transcript.scrollTop - transcript.clientHeight < 32;
        const chunks = (escape + value).split(/(\x0c|\x1b\[[?0-9;]*[A-Za-z])/);
        escape = '';
        for (let index = 0; index < chunks.length; index++) {
            const chunk = chunks[index];
            if (index % 2 === 0) {
                const partial = index === chunks.length - 1 ? chunk.match(/\x1b(?:\[[?0-9;]{0,16})?$/) : null;
                if (partial) escape = partial[0];
                const text = partial ? chunk.slice(0, -escape.length) : chunk;
                appendText(text.replace(/[\x00-\x08\x0b-\x1f\x7f]/g, ''));
            } else if (chunk === '\x1b[2J' || chunk === '\x0c') {
                transcript.replaceChildren();
                transcriptLength = 0;
            } else if (chunk === '\x1b[2K') {
                eraseCurrentLine();
            } else if (/^\x1b\[[0-9;]*m$/.test(chunk)) {
                for (const value of chunk.slice(2, -1).split(';')) {
                    if (value === '0' || value === '') {
                        color = background = '';
                        selected = underlined = false;
                    } else if (value === '39') {
                        color = '';
                    } else if (value === '49') {
                        background = '';
                    } else if (/^(4[0-7]|10[0-7])$/.test(value)) {
                        background = String(Number(value) - (Number(value) >= 100 ? 92 : 40));
                    } else if (ansiColors[value]) {
                        color = value;
                    } else if (value === '4') {
                        underlined = true;
                    } else if (value === '7') {
                        selected = true;
                    }
                }
            }
        }
        if (follow) transcript.scrollTop = transcript.scrollHeight;
    }

    function sendSize() {
        if (!ready || !socket || socket.readyState !== WebSocket.OPEN || socket.bufferedAmount > 16384) return;
        const style = getComputedStyle(transcript);
        const canvas = document.createElement('canvas').getContext('2d');
        canvas.font = `${style.fontSize} ${style.fontFamily}`;
        const width = transcript.clientWidth - parseFloat(style.paddingLeft) - parseFloat(style.paddingRight);
        const height = transcript.clientHeight - parseFloat(style.paddingTop) - parseFloat(style.paddingBottom);
        const columns = Math.max(20, Math.min(240, Math.floor(width / canvas.measureText('M').width)));
        const rows = Math.max(8, Math.min(100, Math.floor(height / parseFloat(style.lineHeight))));
        socket.send(`\x1b[8;${rows};${columns}t`);
    }

    function setInputMode(mode) {
        if (inputMode === mode) return;
        if (inputMode === 'door-general' || mode === 'door-general') {
            transcript.replaceChildren(); transcriptLength = 0; escape = ''; color = background = ''; selected = underlined = false;
        }
        inputMode = mode;
        if (mode === 'door-general') resetDoorGrid();
        input.value = '';
        input.placeholder = mode.startsWith('door') ? 'Press a game key' : (mode ? 'Press a reader key' : commandPlaceholder);
        sendButton.disabled = !ready || mode !== '';
        if (ready) input.focus();
    }

    function sendDoorKeys(value) {
        if (!inputMode.startsWith('door') || !ready || !socket || socket.readyState !== WebSocket.OPEN) return;
        if (socket.bufferedAmount > 16384) {
            status.textContent = 'Terminal is busy. Wait and try again.';
            return;
        }
        const keys = inputMode === 'door-general' ? value.slice(0, 128) : value.replace(/[^1-9mqyn]/gi, '').slice(0, 32);
        if (keys) socket.send(keys);
    }

    function disconnect() {
        if (request) {
            request.abort();
            request = null;
        }
        const closing = socket;
        socket = null;
        input.value = '';
        input.type = 'text';
        ready = false;
        setInputMode('');
        if (closing && closing.readyState < WebSocket.CLOSING) closing.close();
        update('Disconnected', false);
    }

    const gamesLink = terminal.dataset.gameDoor ? document.querySelector('[data-games-return]') : null;
    function exitGame() {
        disconnect();
        if (gamesLink) window.location.replace(gamesLink.href);
    }

    async function connect() {
        if (request || socket) return;
        const pending = new AbortController();
        request = pending;
        decoder = new TextDecoder();
        escape = color = background = '';
        selected = underlined = false;
        update('Connecting…', true);
        try {
            const response = await fetch(terminal.dataset.endpoint, {
                method: 'POST',
                body: new URLSearchParams({
                    action: 'cm_fido_web_terminal_ticket',
                    _ajax_nonce: terminal.dataset.nonce,
                    game_door: terminal.dataset.gameDoor || '',
                }),
                credentials: 'same-origin',
                signal: pending.signal,
                cache: 'no-store',
            });
            const result = await response.json();
            if (request !== pending) return;
            if (!response.ok || !result.success || !result.data?.ticket) {
                throw new Error(typeof result.data === 'string' ? result.data : 'Sign in again to open the terminal.');
            }
            const current = new WebSocket(terminal.dataset.socket);
            socket = current;
            current.binaryType = 'arraybuffer';
            current.addEventListener('open', () => {
                if (socket === current) current.send(result.data.ticket);
            });
            current.addEventListener('message', event => {
                if (socket !== current) return;
                if (event.data === 'ready') {
                    ready = true;
                    update('Connected', true);
                    input.focus();
                    sendSize();
                } else if (event.data === 'secret-on' || event.data === 'secret-off') {
                    input.value = '';
                    input.type = event.data === 'secret-on' ? 'password' : 'text';
                    input.autocomplete = 'off';
                    setInputMode('');
                } else if (event.data === 'door-general-on') {
                    setInputMode('door-general');
                } else if (event.data === 'door-on') {
                    setInputMode('door');
                } else if (event.data === 'reader-list' || event.data === 'reader-detail') {
                    setInputMode(event.data === 'reader-list' ? 'list' : 'detail');
                } else if (event.data === 'door-off' && gamesLink) {
                    exitGame();
                } else if (event.data === 'door-off' || event.data === 'reader-off') {
                    setInputMode('');
                } else if (event.data instanceof ArrayBuffer) {
                    append(decoder.decode(event.data, { stream: true }));
                }
            });
            current.addEventListener('close', event => {
                if (socket !== current) return;
                append(decoder.decode());
                socket = null;
                input.value = '';
                input.type = 'text';
                ready = false;
                setInputMode('');
                update(event.reason || (event.wasClean ? 'Disconnected' : 'Connection failed. Check the web terminal service.'), false);
            });
        } catch (error) {
            if (request === pending) update(error instanceof SyntaxError ? 'Sign in again to open the terminal.' : error.message, false);
        } finally {
            if (request === pending) request = null;
        }
    }

    function transmit(end) {
        if (!ready || !socket || socket.readyState !== WebSocket.OPEN) return;
        if (socket.bufferedAmount > 16384) {
            status.textContent = 'Terminal is busy. Wait and try again.';
            return;
        }
        const line = input.value;
        const message = line + end;
        if (new TextEncoder().encode(message).length > 513) {
            status.textContent = 'The line exceeds the 512-byte terminal limit.';
            return;
        }
        socket.send(message);
        appendText((input.type === 'password' && line ? '********' : line) + '\n');
        input.value = '';
        status.textContent = 'Connected';
    }

    form.addEventListener('submit', event => {
        event.preventDefault();
        if (!inputMode) transmit('\r');
        else if (!inputMode.startsWith('door')) sendReaderKey('Enter');
    });
    function readerKey(key) {
        const keys = {
            ArrowUp: '\x1b[A', ArrowDown: '\x1b[B', ArrowRight: '\x1b[C', ArrowLeft: '\x1b[D',
            PageUp: '\x1b[5~', PageDown: '\x1b[6~', Escape: '\x1b[27~', Enter: '\r', ' ': ' ',
        };
        if (Object.hasOwn(keys, key)) return keys[key];
        const letter = key.toUpperCase();
        if (letter === 'L') return '\x1b[28~';
        return (inputMode === 'list' ? /^U$/ : /^[NPHR]$/).test(letter) ? letter : '';
    }

    function sendReaderKey(key) {
        if (!ready || socket?.readyState !== WebSocket.OPEN || socket.bufferedAmount > 16384) return;
        const bytes = readerKey(key);
        if (bytes) socket.send(bytes);
    }

    input.addEventListener('input', () => {
        if (inputMode.startsWith('door')) {
            sendDoorKeys(input.value);
        } else if (inputMode) {
            if (input.value.length === 1) sendReaderKey(input.value);
        } else {
            return;
        }
        input.value = '';
    });
    input.addEventListener('keydown', event => {
        if (inputMode === 'door-general') {
            if (event.ctrlKey || event.altKey || event.metaKey) return;
            const keys = {Enter:'\r',Backspace:'\x7f',Tab:'\t',Escape:'\x1b',ArrowUp:'\x1b[A',ArrowDown:'\x1b[B',
                ArrowRight:'\x1b[C',ArrowLeft:'\x1b[D',Home:'\x1b[H',End:'\x1b[F',Delete:'\x1b[3~',PageUp:'\x1b[5~',PageDown:'\x1b[6~'};
            if(Object.hasOwn(keys,event.key)){event.preventDefault();sendDoorKeys(keys[event.key]);}
            else if(event.key.length===1){event.preventDefault();sendDoorKeys(event.key);}
            return;
        }
        if (inputMode === 'door') {
            if (!event.ctrlKey && !event.altKey && !event.metaKey && /^[1-9mqyn]$/i.test(event.key)) {
                event.preventDefault();
                if (!event.repeat) sendDoorKeys(event.key);
            }
            return;
        }
        if (inputMode) {
            if (!event.ctrlKey && !event.altKey && !event.metaKey && readerKey(event.key)) {
                event.preventDefault();
                sendReaderKey(event.key);
            }
            return;
        }
        const keys = {ArrowUp: 'A', ArrowDown: 'B', ArrowRight: 'C', ArrowLeft: 'D', PageUp: '5~', PageDown: '6~', Escape: '27~'};
        if (ready && !input.value && Object.hasOwn(keys, event.key) && socket?.readyState === WebSocket.OPEN) {
            event.preventDefault();
            if (socket.bufferedAmount <= 16384) socket.send(`\x1b[${keys[event.key]}`);
        } else if (event.ctrlKey && event.key.toLowerCase() === 'z') {
            event.preventDefault();
            transmit('\x1a');
        }
    });
    connectButton.addEventListener('click', connect);
    disconnectButton.addEventListener('click', exitGame);
    const resizeObserver = new ResizeObserver(sendSize);
    resizeObserver.observe(transcript);
    window.addEventListener('pagehide', disconnect);
    connect();
})();
