(() => {
    const chat = document.querySelector('[data-packet-chat]');
    if (!chat) return;

    const topicForm = chat.querySelector('[data-topic-form]');
    const messageForm = chat.querySelector('[data-message-form]');
    const message = messageForm.elements.message;
    const recipient = messageForm.elements.recipient;
    const messages = chat.querySelector('[data-messages]');
    const status = chat.querySelector('[data-chat-status]');
    const users = chat.querySelector('[data-users]');
    const linkList = chat.querySelector('[data-chat-link-list]');
    const topics = chat.querySelector('datalist');
    const heading = chat.querySelector('[data-topic-heading]');
    const rejoin = chat.querySelector('[data-chat-rejoin]');
    const submitButtons = [topicForm, messageForm].map(form => form.querySelector('button'));
    const idleLimit = Number(chat.dataset.idleSeconds) * 1000;
    let lastInput = Date.now();
    let disconnected = false;
    let leavePending = false;
    let topic = chat.dataset.room === 'bbs-local' ? 'bbs-local' : 'general';
    if (topic === 'bbs-local') {
        heading.textContent = 'Local Chat';
        topicForm.elements.topic.value = topic;
    }
    let after = '0';
    let recent = true;
    let busy = false;
    let submissionError = '';

    function addText(parent, tag, value) {
        const item = document.createElement(tag);
        item.textContent = value;
        parent.append(item);
    }

    function setControls() {
        submitButtons.forEach(button => { button.disabled = busy || disconnected; });
        message.disabled = disconnected;
        recipient.disabled = disconnected || topic === 'bbs-local';
        topicForm.elements.topic.disabled = disconnected;
        rejoin.hidden = !disconnected;
        rejoin.disabled = busy || leavePending;
    }

    function recordInput(event) {
        if (!event.isTrusted || disconnected) return;
        if (Date.now() - lastInput >= idleLimit) {
            disconnectIdle();
            return;
        }
        lastInput = Date.now();
    }

    async function releasePresence() {
        if (busy || !leavePending) return;
        busy = true;
        setControls();
        try {
            const params = new URLSearchParams({
                action: 'cm_fido_packet_chat',
                _ajax_nonce: chat.dataset.nonce,
                tab: chat.dataset.tab,
                topic,
                leave: '1',
            });
            await fetch(chat.dataset.url, { method: 'POST', body: params, credentials: 'same-origin',
                signal: AbortSignal.timeout(10000) });
        } catch {
            // The server lease expires even if the leave request cannot arrive.
        } finally {
            leavePending = busy = false;
            setControls();
        }
    }

    function disconnectIdle() {
        disconnected = leavePending = true;
        status.textContent = 'Chat disconnected after 15 minutes of inactivity.';
        setControls();
        releasePresence();
    }

    async function refresh({ body, nextTopic } = {}) {
        if (disconnected) return;
        const idle = Date.now() - lastInput;
        if (idle >= idleLimit) {
            disconnectIdle();
            return;
        }
        if (busy) return;
        busy = true;
        setControls();
        const submitting = body !== undefined || nextTopic !== undefined;
        const changing = nextTopic !== undefined && nextTopic !== topic;
        if (submitting) submissionError = '';
        const requestedTopic = changing ? nextTopic : topic;
        try {
            const params = new URLSearchParams({
                action: 'cm_fido_packet_chat',
                _ajax_nonce: chat.dataset.nonce,
                tab: chat.dataset.tab,
                idle_seconds: String(Math.floor(idle / 1000)),
                topic: requestedTopic,
                after: changing ? '0' : after,
                recent: recent || changing ? '1' : '0',
            });
            if (body !== undefined) {
                params.set('send', '1');
                params.set('body', body);
                params.set('recipient', recipient.value);
            }
            const reply = await fetch(chat.dataset.url, { method: 'POST', body: params, credentials: 'same-origin',
                signal: AbortSignal.timeout(10000) });
            const result = await reply.json();
            if (disconnected) return;
            if (reply.status === 409) {
                disconnectIdle();
                return;
            }
            if (!result.success) throw new Error(result.data || 'Chat is unavailable. Reload to sign in again.');
            if (changing) {
                messages.replaceChildren();
                after = '0';
                topic = requestedTopic;
                heading.textContent = topic === 'general' ? 'General' : topic === 'bbs-local' ? 'Local Chat' : topic;
            }
            if (body !== undefined && message.value === body) message.value = '';
            const atBottom = messages.scrollHeight - messages.scrollTop <= messages.clientHeight + 32;
            for (const entry of result.data.messages) {
                addText(messages, 'li', (Number(entry.direct) ? '[Direct] ' : '') + entry.label + ': ' + entry.body);
                after = String(entry.id);
            }
            while (messages.children.length > 150) messages.firstElementChild.remove();
            if (atBottom || changing || body !== undefined) messages.scrollTop = messages.scrollHeight;
            linkList.replaceChildren();
            const links = Object.entries(result.data.links || {});
            if (!links.length) {
                addText(linkList, 'li', result.data.links === null ? 'Chat link status is unavailable.' : 'No Chat peers configured.');
            }
            for (const [peer, link] of links) {
                const last = link.last_failure ? ' (last: ' + link.last_failure + ')' : '';
                addText(linkList, 'li', peer + ' ' + link.direction + ' ' + link.transport + (link.via && link.via !== peer ? ' via ' + link.via : '') + ' - ' + link.stage + last);
            }
            users.replaceChildren();
            topics.replaceChildren();
            const activeTopics = new Set(['general']);
            const availableRecipients = new Map();
            for (const member of result.data.presence) {
                activeTopics.add(member.topic);
                if (topic !== 'bbs-local' && member.actor !== result.data.actor) availableRecipients.set(member.actor, member.label);
                if (member.topic === topic) {
                    const identity = member.remote_identity || [member.name, member.qth].filter(Boolean).join(' ');
                    addText(users, 'li', member.label + (identity ? ' (' + identity + ')' : ''));
                }
            }
            const selectedRecipient = recipient.value;
            for (const option of Array.from(recipient.options).slice(1)) option.remove();
            for (const [actor, label] of availableRecipients) recipient.add(new Option(label, actor));
            if (selectedRecipient && availableRecipients.has(selectedRecipient)) recipient.value = selectedRecipient;
            if (selectedRecipient && !availableRecipients.has(selectedRecipient)) {
                recipient.add(new Option('Recipient offline', selectedRecipient));
                recipient.value = selectedRecipient;
            }
            for (const name of activeTopics) addText(topics, 'option', name);
            recent = false;
            status.textContent = submissionError;
        } catch (error) {
            if (disconnected) return;
            const notice = error instanceof SyntaxError ? 'Chat is unavailable. Reload to sign in again.' : error.message;
            if (submitting) submissionError = notice;
            status.textContent = notice;
        } finally {
            busy = false;
            setControls();
            if (leavePending) releasePresence();
        }
    }

    chat.addEventListener('keydown', recordInput);
    chat.addEventListener('click', recordInput);
    rejoin.addEventListener('click', () => {
        if (!disconnected || busy || leavePending) return;
        disconnected = false;
        lastInput = Date.now();
        submissionError = '';
        refresh();
    });
    topicForm.addEventListener('submit', event => {
        event.preventDefault();
        refresh({ nextTopic: topicForm.elements.topic.value.trim().toLowerCase() });
    });
    messageForm.addEventListener('submit', event => {
        event.preventDefault();
        refresh({ body: message.value });
    });
    refresh();
    window.setInterval(() => refresh(), 3000);
})();
