<?php
declare(strict_types=1);

/** A leaf BPQ Chat node on one dedicated AX.25 circuit. */
final class CM_FIDO_BPQ_Chat_Link
{
    private string $call;
    private string $alias;
    private array $peers;
    private CM_FIDO_AX25_Link_Engine $link;
    private $send;
    private $log;
    private string $peer = '';
    private string $state = '';
    private string $input = '';
    private string $output = '';
    private int $deadline = 0;
    private int $nextPoll = 0;
    private int $nextSync = 0;
    private int $nextPresence = 0;
    private int $cursor = 0;
    private array $retry = [];
    private array $nodes = [];
    private array $remoteUsers = [];
    private array $localUsers = [];
    private array $duplicates = [];

    public function __construct(string $call, string $alias, array $peers, callable $send, callable $log)
    {
        $this->call = $call;
        $this->alias = $alias;
        $this->peers = $peers;
        $this->link = new CM_FIDO_AX25_Link_Engine($call, 1, '', false, false, '', 240, true);
        $this->send = $send;
        $this->log = $log;
    }

    public function accepts(string $destination, string $source): bool
    {
        return $destination === $this->call && isset($this->peers[$source]);
    }

    public function handle(array $frame, string $source): void
    {
        if ((int) $frame['address_count'] !== 2 || ($this->peer !== '' && $source !== $this->peer)) {
            return;
        }
        $sabm = ((int) $frame['control'] & 0xef) === 0x2f;
        if ($this->peer === '') {
            if (!$sabm || $this->peers[$source] !== 'IN') {
                return;
            }
            $this->begin($source, 'inbound');
        } elseif ($sabm) {
            // Repeated SABM after a lost UA or a peer restart invalidates the old chat state.
            $this->clearState();
            $this->begin($source, 'inbound');
        }
        $this->link->handle($frame, $source, $this->send, [$this, 'linkEvent'],
            function (string $peer, string $bytes): void {
                $this->receive($bytes);
            });
        if ($this->state === 'inbound' && $this->link->isConnected($source)) {
            $this->state = 'rtl';
            $this->queue("[BPQCHATSERVER-1.0.0.0]\r");
        } elseif ($this->state === 'outbound' && $this->link->isConnected($source)) {
            $this->state = 'sid';
        }
    }

    public function linkEvent(array $event): void
    {
        if (($event['event'] ?? '') === 'ax25_information_timeout') {
            $this->state = 'failed';
        }
        if (in_array($event['event'] ?? '', ['ax25_link_connected', 'ax25_link_disconnected'], true)) {
            ($this->log)([
                'event' => 'bpq_chat_' . ($event['event'] === 'ax25_link_connected' ? 'circuit_connected' : 'circuit_closed'),
                'peer' => $event['peer'] ?? $this->peer,
            ]);
        }
    }

    public function transportClosed(string $peer): void
    {
        if ($peer === $this->peer) {
            $this->drop('transport_closed');
        }
    }

    public function tick(): void
    {
        $now = time();
        if ($this->peer === '') {
            foreach ($this->peers as $call => $direction) {
                $call = (string) $call;
                if ($direction !== 'OUT' || ($this->retry[$call] ?? 0) > $now) {
                    continue;
                }
                $this->begin($call, 'outbound');
                if (!$this->link->connectPeer($call, $this->send, [$this, 'linkEvent'])) {
                    $this->drop('connect_failed');
                }
                break;
            }
            return;
        }
        $peer = $this->peer;
        $retrying = $this->state === 'outbound' && $this->link->isConnecting($peer);
        $this->link->tick($this->send, [$this, 'linkEvent'], $retrying ? [$peer] : []);
        if ($now >= $this->deadline || (!$this->link->isConnected($peer) && !$this->link->isConnecting($peer))) {
            $this->drop($now >= $this->deadline ? 'timeout' : 'circuit_closed');
            return;
        }
        if ($this->state === 'linked') {
            if ($now >= $this->nextPoll) {
                $this->nextPoll = $now + 60;
                $this->record('P', $peer);
            }
            if ($now >= $this->nextSync && strlen($this->output) < 16000) {
                $this->nextSync = $now + 2;
                $this->sync();
            }
        }
        if ($this->state === 'failed') {
            $this->drop('protocol_error');
        } elseif ($this->output !== '' && $this->link->terminalQueueReady($peer)) {
            $chunk = substr($this->output, 0, 180);
            if ($this->link->sendApplication($peer, $chunk)) {
                $this->output = substr($this->output, strlen($chunk));
            }
        }
    }

    private function begin(string $peer, string $state): void
    {
        $this->peer = $peer;
        $this->state = $state;
        $this->deadline = time() + 35;
    }

    private function drop(string $reason): void
    {
        $peer = $this->peer;
        $this->link->releaseTerminalPeer($peer, $this->send, [$this, 'linkEvent']);
        $this->link->forgetTemporaryPeer($peer);
        $this->retry[$peer] = time() + 60;
        $this->clearState();
        $this->peer = $this->state = '';
        ($this->log)(['event' => 'bpq_chat_link_closed', 'peer' => $peer, 'reason' => $reason]);
    }

    private function clearState(): void
    {
        foreach (array_keys($this->remoteUsers) as $actor) {
            CM_FIDO_Packet_Chat::leave($actor);
        }
        $this->input = $this->output = '';
        $this->remoteUsers = $this->localUsers = $this->nodes = $this->duplicates = [];
    }

    private function queue(string $bytes): void
    {
        if (strlen($this->output) + strlen($bytes) > 64000) {
            $this->state = 'failed';
            return;
        }
        $this->output .= $bytes;
    }

    private function record(string $type, string $fields): void
    {
        $this->queue("\x01" . $type . $this->call . ' ' . $fields . "\r");
    }

    private function receive(string $bytes): void
    {
        $this->input .= $bytes;
        while (($end = strpos($this->input, "\r")) !== false && $this->state !== 'failed') {
            $line = ltrim(substr($this->input, 0, $end), "\n");
            $this->input = substr($this->input, $end + 1);
            if ($line !== '' && strlen($line) <= 512) {
                $this->line($line);
            }
        }
        if (strlen($this->input) > 512) {
            $this->state = 'failed';
        }
    }

    private function line(string $line): void
    {
        if ($this->state === 'sid' && strpos($line, '[BPQCHATSERVER-') === 0) {
            $this->state = 'ok';
            $this->queue("*RTL\r");
            return;
        }
        if ($this->state === 'rtl' && $line === '*RTL') {
            $this->queue("OK\r");
            $this->linked();
            return;
        }
        if ($this->state === 'ok' && $line === 'OK') {
            $this->linked();
            return;
        }
        if ($this->state !== 'linked' || !preg_match('/^\x01([A-Z])([^ ]+) ([^ ]+)(?: (.*))?$/D', $line, $parts)) {
            return;
        }

        $type = $parts[1];
        $node = strtoupper($parts[2]);
        $call = strtoupper($parts[3]);
        $data = $parts[4] ?? '';
        if (!$this->validCall($node) || !$this->validCall($call) || !isset($this->nodes[$node])) {
            return;
        }
        $this->deadline = time() + 180;
        if ($type === 'K' || $type === 'P') {
            if ($node === $this->peer && $call === $this->call) {
                $this->record('R', $this->peer);
            }
            return;
        }
        if ($type === 'R') {
            return;
        }
        if ($type === 'N') {
            if ($call === $this->call) {
                $this->state = 'failed';
            } elseif (count($this->nodes) < 128) {
                $this->nodes[$call] = true;
            }
            return;
        }
        if ($type === 'Q') {
            if ($call === $this->peer) {
                $this->state = 'failed';
                return;
            }
            unset($this->nodes[$call]);
            foreach ($this->remoteUsers as $actor => $user) {
                if ($user['node'] === $call) {
                    $this->removeUser($actor);
                }
            }
            return;
        }

        $actor = hash('sha256', 'bpq-chat:' . $node . ':' . $call);
        if ($type === 'J' && !isset($this->remoteUsers[$actor]) && count($this->remoteUsers) < 350) {
            $this->remoteUsers[$actor] = ['node' => $node, 'call' => $call, 'topic' => 'general'];
            $this->touchRemote($actor);
        } elseif ($type === 'L') {
            $this->removeUser($actor);
        } elseif (isset($this->remoteUsers[$actor])) {
            $this->userRecord($actor, $type, $data);
        }
    }

    private function linked(): void
    {
        $this->state = 'linked';
        $this->nodes = [$this->peer => true];
        $this->cursor = CM_FIDO_Packet_Chat::linkCursor();
        $this->deadline = time() + 180;
        $this->nextPoll = time() + 60;
        $this->nextSync = $this->nextPresence = 0;
        $this->record('K', $this->peer . ' 1.0.0.0');
        ($this->log)(['event' => 'bpq_chat_link_ready', 'peer' => $this->peer, 'alias' => $this->alias]);
    }

    private function validCall(string $call): bool
    {
        return preg_match('/^[A-Z0-9]{1,6}(?:-(?:[1-9]|1[0-5]))?$/D', $call) === 1;
    }

    private function touchRemote(string $actor): void
    {
        $user = $this->remoteUsers[$actor];
        CM_FIDO_Packet_Chat::touch($actor, $actor, $user['call'], $user['topic'], $user['node']);
    }

    private function removeUser(string $actor): void
    {
        if (isset($this->remoteUsers[$actor])) {
            unset($this->remoteUsers[$actor]);
            CM_FIDO_Packet_Chat::leave($actor);
        }
    }

    private function userRecord(string $actor, string $type, string $data): void
    {
        if ($type === 'T') {
            $topic = CM_FIDO_Packet_Chat::topic($data);
            if ($topic !== null) {
                $this->remoteUsers[$actor]['topic'] = $topic;
                $this->touchRemote($actor);
            }
            return;
        }
        if ($type !== 'D' && $type !== 'S') {
            return;
        }
        $recipient = '';
        if ($type === 'S') {
            [$target, $data] = array_pad(explode(' ', $data, 2), 2, '');
            $matches = array_keys(array_filter($this->localUsers, static function (array $user) use ($target): bool {
                return strcasecmp($user['call'], $target) === 0;
            }));
            if (count($matches) !== 1) {
                return;
            }
            $recipient = $matches[0];
        }
        $key = hash('sha256', $actor . "\0" . $recipient . "\0" . $data);
        $now = time();
        if (($this->duplicates[$key] ?? 0) > $now) {
            return;
        }
        if (count($this->duplicates) >= 512) {
            array_shift($this->duplicates);
        }
        $this->duplicates[$key] = $now + 5;
        $user = $this->remoteUsers[$actor];
        CM_FIDO_Packet_Chat::send($actor, $user['call'], $user['topic'], $data, $recipient);
    }

    private function sync(): void
    {
        $current = [];
        $calls = [];
        foreach (CM_FIDO_Packet_Chat::presence(true) as $member) {
            if (!$this->validCall($member['label'])) {
                continue;
            }
            $call = explode('-', $member['label'], 2)[0];
            $actor = $member['actor'];
            if (isset($calls[$call]) && $calls[$call] !== $actor) {
                continue;
            }
            if (!isset($current[$actor]) || ($this->localUsers[$actor]['topic'] ?? '') === $member['topic']) {
                $current[$actor] = ['call' => $call, 'topic' => $member['topic']];
                $calls[$call] = $actor;
            }
        }
        foreach ($this->localUsers as $actor => $previous) {
            if (!isset($current[$actor]) || $current[$actor]['call'] !== $previous['call']) {
                $this->record('L', $previous['call'] . ' ' . $previous['call'] . ' -');
            }
        }
        foreach ($current as $actor => $member) {
            $previous = $this->localUsers[$actor] ?? [];
            if (($previous['call'] ?? '') !== $member['call']) {
                $this->record('J', $member['call'] . ' ' . $member['call'] . ' -');
            }
            if ($previous !== $member) {
                $this->record('T', $member['call'] . ' ' . $this->wireTopic($member['topic']));
            }
        }
        $this->localUsers = $current;
        if (time() >= $this->nextPresence) {
            foreach (array_keys($this->remoteUsers) as $actor) {
                $this->touchRemote($actor);
            }
            $this->nextPresence = time() + 15;
        }
        foreach (CM_FIDO_Packet_Chat::linkMessages($this->cursor) as $message) {
            if ($this->state !== 'linked' || strlen($this->output) > 32000) {
                break;
            }
            $this->cursor = (int) $message['id'];
            $sender = $current[$message['sender']] ?? null;
            if ($sender === null) {
                continue;
            }
            if ($message['recipient'] === '') {
                if ($message['topic'] !== $sender['topic']) {
                    $this->record('T', $sender['call'] . ' ' . $this->wireTopic($message['topic']));
                }
                $this->record('D', $sender['call'] . ' ' . $message['body']);
                if ($message['topic'] !== $sender['topic']) {
                    $this->record('T', $sender['call'] . ' ' . $this->wireTopic($sender['topic']));
                }
            } elseif (isset($this->remoteUsers[$message['recipient']])) {
                $target = $this->remoteUsers[$message['recipient']]['call'];
                $matches = array_filter($this->remoteUsers, static function (array $user) use ($target): bool {
                    return $user['call'] === $target;
                });
                if (count($matches) === 1 && !isset($calls[$target])) {
                    $this->record('S', $sender['call'] . ' ' . $target . ' ' . $message['body']);
                }
            }
        }
    }

    private function wireTopic(string $topic): string
    {
        return $topic === 'general' ? 'General' : $topic;
    }
}
