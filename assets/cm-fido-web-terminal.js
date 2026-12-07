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

    function update(label, busy) {
        status.textContent = label;
        connectButton.disabled = busy;
        disconnectButton.disabled = !busy;
        input.disabled = !ready;
        sendButton.disabled = !ready;
    }

    function append(value) {
        const follow = transcript.scrollHeight - transcript.scrollTop - transcript.clientHeight < 32;
        transcript.textContent = (transcript.textContent + value).slice(-200000);
        if (follow) transcript.scrollTop = transcript.scrollHeight;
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
        append(line + '\n');
        input.value = '';
        status.textContent = 'Connected';
    }

    form.addEventListener('submit', event => {
        event.preventDefault();
        transmit('\r');
    });
    input.addEventListener('keydown', event => {
        if (event.ctrlKey && event.key.toLowerCase() === 'z') {
            event.preventDefault();
            transmit('\x1a');
        }
    });
    connectButton.addEventListener('click', connect);
    disconnectButton.addEventListener('click', disconnect);
    window.addEventListener('pagehide', disconnect);
    connect();
})();
