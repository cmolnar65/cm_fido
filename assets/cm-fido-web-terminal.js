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
    let decoder = new TextDecoder();
    let escape = '';
    let color = '';
    let selected = false;
    let transcriptLength = 0;

    function update(label, busy) {
        status.textContent = label;
        connectButton.disabled = busy;
        disconnectButton.disabled = !busy;
        input.disabled = !ready;
        sendButton.disabled = !ready;
    }

    function appendText(value) {
        if (!value) return;
        const style = selected ? 'terminal-selection' : color;
        let span = transcript.lastElementChild;
        if (!span || span.className !== style) {
            span = document.createElement('span');
            span.className = style;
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
        const chunks = (escape + value).split(/(\x1b\[[0-9;]*[A-Za-z])/);
        escape = '';
        for (let index = 0; index < chunks.length; index++) {
            const chunk = chunks[index];
            if (index % 2 === 0) {
                const partial = index === chunks.length - 1 ? chunk.match(/\x1b(?:\[[0-9;]{0,16})?$/) : null;
                if (partial) escape = partial[0];
                const text = partial ? chunk.slice(0, -escape.length) : chunk;
                appendText(text.replace(/[\x00-\x08\x0b-\x1f\x7f]/g, ''));
            } else if (chunk === '\x1b[2J') {
                transcript.replaceChildren();
                transcriptLength = 0;
            } else if (chunk === '\x1b[2K') {
                eraseCurrentLine();
            } else if (chunk === '\x1b[36m') {
                color = 'terminal-cyan';
            } else if (chunk === '\x1b[33m') {
                color = 'terminal-yellow';
            } else if (chunk === '\x1b[7m') {
                selected = true;
            } else if (chunk === '\x1b[0m') {
                color = '';
                selected = false;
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

    function disconnect() {
        if (request) {
            request.abort();
            request = null;
        }
        const closing = socket;
        socket = null;
        ready = false;
        if (closing && closing.readyState < WebSocket.CLOSING) closing.close();
        update('Disconnected', false);
    }

    async function connect() {
        if (request || socket) return;
        const pending = new AbortController();
        request = pending;
        decoder = new TextDecoder();
        escape = color = '';
        selected = false;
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
                } else if (event.data instanceof ArrayBuffer) {
                    append(decoder.decode(event.data, { stream: true }));
                }
            });
            current.addEventListener('close', event => {
                if (socket !== current) return;
                append(decoder.decode());
                socket = null;
                ready = false;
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
        transmit('\r');
    });
    input.addEventListener('keydown', event => {
        const keys = {ArrowUp: 'A', ArrowDown: 'B', PageUp: '5~', PageDown: '6~', Escape: '27~'};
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
