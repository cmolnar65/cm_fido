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
    let color = '';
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
        if (!span || span.className !== style || span.dataset.ansiColor !== color) {
            span = document.createElement('span');
            span.className = style;
            span.dataset.ansiColor = color;
            if (ansiColors[color]) {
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

    function append(value) {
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
                        color = '';
                        selected = underlined = false;
                    } else if (value === '39') {
                        color = '';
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
        inputMode = mode;
        input.value = '';
        input.placeholder = mode === 'door' ? 'Press a game key' : (mode ? 'Press a reader key' : commandPlaceholder);
        sendButton.disabled = !ready || mode !== '';
        if (ready) input.focus();
    }

    function sendDoorKeys(value) {
        if (inputMode !== 'door' || !ready || !socket || socket.readyState !== WebSocket.OPEN) return;
        if (socket.bufferedAmount > 16384) {
            status.textContent = 'Terminal is busy. Wait and try again.';
            return;
        }
        const keys = value.replace(/[^1-9mqyn]/gi, '').slice(0, 32);
        if (keys) socket.send(keys);
    }

    function disconnect() {
        if (request) {
            request.abort();
            request = null;
        }
        const closing = socket;
        socket = null;
        ready = false;
        setInputMode('');
        if (closing && closing.readyState < WebSocket.CLOSING) closing.close();
        update('Disconnected', false);
    }

    async function connect() {
        if (request || socket) return;
        const pending = new AbortController();
        request = pending;
        decoder = new TextDecoder();
        escape = color = '';
        selected = underlined = false;
        update('Connecting…', true);
        try {
            const response = await fetch(terminal.dataset.endpoint, {
                method: 'POST',
                body: new URLSearchParams({
                    action: 'cm_fido_web_terminal_ticket',
                    _ajax_nonce: terminal.dataset.nonce,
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
                } else if (event.data === 'door-on') {
                    setInputMode('door');
                } else if (event.data === 'reader-list' || event.data === 'reader-detail') {
                    setInputMode(event.data === 'reader-list' ? 'list' : 'detail');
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
        appendText(line + '\n');
        input.value = '';
        status.textContent = 'Connected';
    }

    form.addEventListener('submit', event => {
        event.preventDefault();
        if (!inputMode) transmit('\r');
        else if (inputMode !== 'door') sendReaderKey('Enter');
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
        if (inputMode === 'door') {
            sendDoorKeys(input.value);
        } else if (inputMode) {
            if (input.value.length === 1) sendReaderKey(input.value);
        } else {
            return;
        }
        input.value = '';
    });
    input.addEventListener('keydown', event => {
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
    disconnectButton.addEventListener('click', disconnect);
    const resizeObserver = new ResizeObserver(sendSize);
    resizeObserver.observe(transcript);
    window.addEventListener('pagehide', disconnect);
    connect();
})();
