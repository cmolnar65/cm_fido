<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    defined('ABSPATH') || exit;
}

require_once __DIR__ . '/cm-fido-ax25-frame.php';

/** The BPQ Chat node owns a separate circuit and route state for each peer. */
final class CM_FIDO_BPQ_Chat_Link
{
    private array $circuits = [];
    private array $routes = [];
    private array $sources = [];

    public function __construct(string $call, string $alias, array $peers, callable $send, callable $log)
    {
        foreach ($peers as $peer => $settings) {
            if (is_string($settings)) {
                $settings = ['direction' => $settings, 'source' => $peer, 'map' => $peer,
                    'digis' => [], 'script' => [], 'netrom' => false];
            }
            $this->routes[$peer] = $settings;
            $this->sources[$settings['source']] = $peer;
            $sendPath = static function (string $source, string $frame) use ($send, $settings): bool {
                if ($settings['digis'] !== []) {
                    $addresses = substr($frame, 0, 14);
                    $addresses[13] = chr(ord($addresses[13]) & 0xfe);
                    $last = count($settings['digis']) - 1;
                    foreach ($settings['digis'] as $index => $digi) {
                        $addresses .= cm_fido_ax25_encode_address($digi, $index === $last);
                    }
                    $body = $addresses . substr($frame, 14, -2);
                    $frame = $body . pack('v', cm_fido_axip_crc($body) ^ 0xffff);
                }
                return $send($settings['map'], $frame);
            };
            $this->circuits[$peer] = new CM_FIDO_BPQ_Chat_Circuit($this, $call, $alias,
                (string) $peer, $settings, $sendPath, $log);
        }
    }

    public function receivePeer(array $frame): ?string
    {
        $peer = $this->sources[$frame['source']] ?? null;
        if ($peer === null || !$this->circuits[$peer]->accepts($frame['destination'])
            || ($frame['digipeaters'] ?? []) !== array_reverse($this->routes[$peer]['digis'])) {
            return null;
        }
        return $peer;
    }

    public function receiveMap(string $peer): string
    {
        return $this->routes[$peer]['map'];
    }

    public function handle(array $frame, string $peer): void
    {
        $route = $this->routes[$peer];
        if ($route['digis'] !== []) {
            $bytes = $frame['frame'];
            for ($index = 2; $index < $frame['address_count']; $index++) {
                if ((ord($bytes[$index * 7 + 6]) & 0x80) === 0) {
                    return;
                }
            }
            $bytes[13] = chr(ord($bytes[13]) | 1);
            $frame = cm_fido_ax25_inspect_frame(substr($bytes, 0, 14) . substr($bytes, $frame['address_count'] * 7));
        }
        $this->circuits[$peer]->handle($frame, $route['source']);
    }

    public function transportClosed(string $map): void
    {
        foreach ($this->routes as $peer => $route) {
            if ($route['map'] === $map) {
                $this->circuits[$peer]->transportClosed($route['source']);
            }
        }
    }

    public function tick(array $stoppedPeers = []): void
    {
        foreach ($this->circuits as $peer => $circuit) {
            if (!isset($stoppedPeers[$this->routes[$peer]['map']])) {
                $circuit->tick();
            }
        }
    }

    /** Encode the same peer/status pairs as the BPQ Chat Map reporter. */
    public function peerStatus(): array
    {
        return array_map(static fn(CM_FIDO_BPQ_Chat_Circuit $circuit): array => $circuit->status(), $this->circuits);
    }

    public function retryOutbound(array $stoppedPeers = []): void
    {
        foreach ($this->circuits as $peer => $circuit) {
            if (!isset($stoppedPeers[$this->routes[$peer]['map']])) {
                $circuit->retryOutbound();
            }
        }
    }

    public function mapStatus(): string
    {
        $entries = [];
        foreach ($this->circuits as $peer => $circuit) {
            $entries[] = $peer . ' ' . ($circuit->isLinked() ? '2' : '0');
        }
        return implode(' ', $entries) . ($entries ? " \r" : "\r");
    }

    public function route(string $node): ?CM_FIDO_BPQ_Chat_Circuit
    {
        foreach ($this->circuits as $circuit) {
            if (isset($circuit->nodes()[$node])) {
                return $circuit;
            }
        }
        return null;
    }

    public function topology(CM_FIDO_BPQ_Chat_Circuit $except): array
    {
        $nodes = $users = [];
        foreach ($this->circuits as $circuit) {
            if ($circuit !== $except) {
                $nodes += $circuit->nodes();
                $users += $circuit->users();
            }
        }
        return [$nodes, $users];
    }

    public function relay(CM_FIDO_BPQ_Chat_Circuit $source, string $line, ?CM_FIDO_BPQ_Chat_Circuit $destination = null): void
    {
        foreach ($this->circuits as $circuit) {
            if ($circuit !== $source && ($destination === null || $destination === $circuit)) {
                $circuit->relay($line);
            }
        }
    }
}

/** One independent AX.25 circuit and its BPQ Chat protocol state. */
final class CM_FIDO_BPQ_Chat_Circuit
{
    private CM_FIDO_BPQ_Chat_Link $network;
    private string $call;
    private string $alias;
    private string $configuredPeer;
    private string $direction;
    private array $route;
    private int $scriptIndex = 0;
    private ?CM_FIDO_NETROM_Terminal_Circuit $netrom = null;
    private array $advertisedNodes = [];
    private array $advertisedUsers = [];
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
    private int $retryAt = 0;
    private int $sendSidAt = 0;
    private string $lastFailure = '';
    private string $linkReason = '';
    private array $nodes = [];
    private array $remoteUsers = [];
    private array $localUsers = [];
    private array $duplicates = [];

    public function __construct(CM_FIDO_BPQ_Chat_Link $network, string $call, string $alias,
        string $peer, array $route, callable $send, callable $log)
    {
        $this->network = $network;
        $this->call = $call;
        $this->alias = $alias;
        $this->configuredPeer = $peer;
        $this->direction = $route['direction'];
        $this->route = $route;
        $this->link = new CM_FIDO_AX25_Link_Engine($call, 1, '', false, false, '', 240, true);
        $this->send = $send;
        $this->log = $log;
    }

    public function accepts(string $destination): bool
    {
        return $destination === $this->call;
    }

    public function status(): array
    {
        return [
            'direction' => $this->direction,
            'stage' => match ($this->state) {
                'outbound' => 'AX.25 connecting',
                'sid' => 'Waiting for SID',
                'script' => 'Running connect script',
                'netrom' => 'Opening NET/ROM circuit',
                'rtl' => 'Waiting for *RTL',
                'ok' => 'Waiting for OK',
                'linked' => 'Linked',
                default => match ($this->direction) {
                    'IN' => 'Waiting for inbound',
                    'BOTH' => 'Listening and waiting to retry',
                    default => 'Waiting to retry',
                },
            },
            'last_failure' => $this->lastFailure,
            'nodes' => $this->nodes(),
        ];
    }

    public function retryOutbound(): void
    {
        if ($this->direction !== 'IN' && $this->peer === '') {
            $this->retryAt = 0;
        }
    }

    public function isLinked(): bool
    {
        return $this->state === 'linked';
    }

    public function nodes(): array
    {
        return $this->isLinked() ? $this->nodes : [];
    }

    public function users(): array
    {
        return $this->state === 'linked' ? $this->remoteUsers : [];
    }

    public function relay(string $line): void
    {
        if ($this->state === 'linked') {
            $this->syncTopology();
            $this->queue($line . "\r");
        }
    }

    public function handle(array $frame, string $source): void
    {
        if ((int) $frame['address_count'] !== 2 || ($this->peer !== '' && $source !== $this->peer)) {
            return;
        }
        $sabm = ((int) $frame['control'] & 0xef) === 0x2f;
        if ($sabm && $this->direction === 'OUT' && ($this->route['netrom'] || $this->route['script'] !== [])) {
            return;
        }
        if ($this->peer === '') {
            if (!$sabm || $this->direction === 'OUT') {
                return;
            }
            $this->begin($source, 'inbound');
        } elseif ($sabm) {
            // Repeated SABM after a lost UA or a peer restart invalidates the old chat state.
            $this->clearState();
            // Use the same callsign ordering at both ends of a simultaneous open.
            $initiator = in_array($this->state, ['outbound', 'sid'], true) && strcmp($this->call, $source) < 0;
            $this->begin($source, $initiator ? 'outbound' : 'inbound');
            // A legacy peer may retain its outbound role after a crossed SABM.
            $this->sendSidAt = $initiator ? time() + 3 : 0;
        }
        $this->link->handle($frame, $source, $this->send, [$this, 'linkEvent'],
            function (string $peer, string $bytes): void {
                if ($this->netrom === null) {
                    $this->receive($bytes);
                }
            }, function (string $peer, string $bytes): void {
                if ($this->netrom?->matches($peer, $bytes)) {
                    $this->netrom->receive($bytes);
                }
            });
        if ($this->state === 'inbound' && $this->link->isConnected($source)) {
            $this->sendSid();
        } elseif ($this->state === 'outbound' && $this->link->isConnected($source)) {
            if ($this->route['netrom']) {
                $this->stage('netrom');
                $this->netrom = new CM_FIDO_NETROM_Terminal_Circuit($this->call, $this->configuredPeer,
                    $source, $this->call, 29, random_int(1, 255));
            } elseif ($this->route['script'] !== []) {
                $this->sendScriptStep();
            } else {
                $this->stage('sid');
            }
        }
    }

    private function sendScriptStep(): void
    {
        $step = $this->route['script'][$this->scriptIndex++] ?? null;
        $this->stage($step === null ? 'sid' : 'script');
        if ($step !== null) {
            $this->queue($step . "\r");
        }
    }

    public function linkEvent(array $event): void
    {
        if (($event['event'] ?? '') === 'ax25_information_timeout') {
            $this->linkReason = 'ax25_information_timeout';
            $this->state = 'failed';
        }
        if (($event['event'] ?? '') === 'ax25_link_disconnected') {
            $this->linkReason = (string) ($event['reason'] ?? 'circuit_closed');
        }
        if (in_array($event['event'] ?? '', ['ax25_link_connected', 'ax25_link_disconnected'], true)) {
            ($this->log)([
                'reason' => $event['reason'] ?? null,
                'event' => 'bpq_chat_' . ($event['event'] === 'ax25_link_connected' ? 'circuit_connected' : 'circuit_closed'),
                'peer' => $this->configuredPeer,
                'via' => $event['peer'] ?? $this->peer,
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
            if ($this->direction !== 'IN' && $this->retryAt <= $now
                && $this->network->route($this->configuredPeer) === null) {
                $this->begin($this->route['source'], 'outbound');
                if (!$this->link->connectPeer($this->peer, $this->send, [$this, 'linkEvent'])) {
                    $this->drop('connect_failed');
                }
            }
            return;
        }
        $peer = $this->peer;
        $retrying = $this->state === 'outbound' && $this->link->isConnecting($peer);
        $this->link->tick($this->send, [$this, 'linkEvent'], $retrying ? [$peer] : []);
        if ($now >= $this->deadline || (!$this->link->isConnected($peer) && !$this->link->isConnecting($peer))) {
            $this->drop($now >= $this->deadline ? 'timeout' : ($this->linkReason ?: 'circuit_closed'));
            return;
        }
        if ($this->netrom !== null) {
            $this->netrom->tick($this->link);
            if ($this->netrom->closed) {
                $this->drop($this->netrom->error ?: 'remote_netrom_disconnect');
                return;
            }
            $bytes = $this->netrom->output;
            $this->netrom->output = '';
            if ($this->state === 'netrom' && $this->netrom->connected) {
                $this->stage('sid');
                // The shared terminal circuit prepends a local connection notice.
                $bytes = str_starts_with($bytes, "OK\n") ? substr($bytes, 3) : $bytes;
            }
            $this->receive($bytes);
            if ($this->peer === '') {
                return;
            }
        }
        if ($this->state === 'sid' && $this->sendSidAt !== 0 && $now >= $this->sendSidAt) {
            $this->sendSid();
        }
        if ($this->state === 'linked') {
            if ($now >= $this->nextPoll) {
                $this->nextPoll = $now + 60;
                $this->record('P', $this->configuredPeer);
            }
            if ($now >= $this->nextSync && strlen($this->output) < 16000) {
                $this->nextSync = $now + 2;
                $this->sync();
            }
        }
        if ($this->state === 'failed') {
            $this->drop($this->linkReason ?: 'protocol_error');
        } elseif ($this->output !== '') {
            // The NET/ROM header occupies 20 bytes of the 179-byte L3 packet.
            $chunk = substr($this->output, 0, $this->netrom === null ? 180 : 159);
            if ($this->netrom !== null && $this->netrom->ready()) {
                $this->netrom->write($chunk);
                $this->output = substr($this->output, strlen($chunk));
            } elseif ($this->netrom === null && $this->link->terminalQueueReady($peer)
                && $this->link->sendApplication($peer, $chunk)) {
                $this->output = substr($this->output, strlen($chunk));
            }
        }
    }

    private function begin(string $peer, string $state): void
    {
        $this->peer = $peer;
        $this->linkReason = '';
        $this->stage($state);
    }

    private function sendSid(): void
    {
        $this->stage('rtl');
        $this->queue("[BPQCHATSERVER-1.0.0.0]\r");
    }

    private function stage(string $state): void
    {
        $this->state = $state;
        $this->deadline = time() + ($state === 'linked' ? 180 : 35);
        ($this->log)(['event' => 'bpq_chat_stage', 'peer' => $this->configuredPeer, 'via' => $this->peer, 'stage' => $state]);
    }

    private function drop(string $reason): void
    {
        $peer = $this->peer;
        $stage = $this->state;
        $this->lastFailure = $stage . ': ' . $reason;
        $this->netrom?->disconnect($this->link);
        $this->link->releaseTerminalPeer($peer, $this->send, [$this, 'linkEvent']);
        $this->link->forgetTemporaryPeer($peer);
        $this->retryAt = time() + 60;
        $this->clearState();
        $this->peer = $this->state = '';
        ($this->log)(['event' => 'bpq_chat_link_closed', 'peer' => $this->configuredPeer, 'via' => $peer, 'stage' => $stage, 'reason' => $reason]);
    }

    private function clearState(): void
    {
        foreach (array_keys($this->remoteUsers) as $actor) {
            CM_FIDO_Packet_Chat::leave($actor);
        }
        $this->input = $this->output = '';
        $this->sendSidAt = 0;
        $this->scriptIndex = 0;
        $this->netrom = null;
        $this->remoteUsers = $this->localUsers = $this->nodes = $this->duplicates = [];
        $this->advertisedNodes = $this->advertisedUsers = [];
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
            $line = ltrim(substr($this->input, 0, $end), "\n\0");
            $this->input = substr($this->input, $end + 1);
            if ($line !== '' && strlen($line) <= 512) {
                $this->line($line);
            }
        }
        $this->input = ltrim($this->input, "\n\0");
        if (strlen($this->input) > 512) {
            $this->state = 'failed';
        }
    }

    private function line(string $line): void
    {
        if ($this->state === 'script') {
            if (preg_match('/invalid call|busy|failure|refus|timed out|retried|not available|disconnected/i', $line)) {
                $this->drop('connect_script_failed');
                return;
            }
            if (preg_match('/\bconnected to\b|^\*\*\* connected\b|virtual circuit established|link made/i', $line)) {
                $this->sendScriptStep();
                return;
            }
        }
        if (in_array($this->state, ['sid', 'script'], true) && preg_match('/^\[BPQCHATSERVER-[^\]\x00-\x20]+\]$/iD', $line)) {
            if ($this->scriptIndex < count($this->route['script'])) {
                $this->drop('unexpected_sid_before_script_end');
                return;
            }
            $this->stage('ok');
            $this->queue("*RTL\r");
            return;
        }
        if ($this->state === 'rtl' && strncmp($line, '*RTL', 4) === 0) {
            $this->queue("OK\r");
            $this->linked();
            return;
        }
        if ($this->state === 'ok' && strncasecmp($line, 'OK', 2) === 0) {
            $this->linked();
            return;
        }
        if (in_array($this->state, ['sid', 'rtl', 'ok'], true)) {
            if (preg_match('/refus|not defined|invalid call|busy|disconnect|login|enter your name/i', $line)) {
                $this->drop('remote_refusal');
            } elseif ($this->state === 'ok' || ($this->state === 'sid' && $line[0] === '[')) {
                $this->drop('unexpected_handshake_line');
            }
            return;
        }
        if ($this->state !== 'linked') {
            return;
        }

        // Older BPQ installations can send CP1252. Preserve valid UTF-8.
        $line = str_replace(["\t", "\x07"], [' ', ''], $line);
        if (!preg_match('//u', $line) && function_exists('iconv')) {
            $line = iconv('Windows-1252', 'UTF-8//IGNORE', $line) ?: '';
        }
        if (!preg_match('//u', $line) || !preg_match('/^\x01([A-Z])([^ ]+) ([^ ]+)(?: (.*))?$/D', $line, $parts)) {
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
            if ($node === $this->configuredPeer && $call === $this->call) {
                $this->record('R', $this->configuredPeer);
            }
            return;
        }
        if ($type === 'R') {
            return;
        }
        if ($type === 'N') {
            // LinBPQ also advertises the receiving node during its initial snapshot.
            if ($call !== $this->call && $this->network->route($call) === null && count($this->nodes) < 128) {
                $alias = explode(' ', $data, 2)[0];
                $this->nodes[$call] = preg_match('/^[A-Za-z0-9_-]{1,12}$/D', $alias) ? $alias : $call;
            }
            return;
        }
        if ($type === 'Q') {
            if ($call === $this->configuredPeer) {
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
            $identity = strlen($data) <= 180 && strpos($data, ' ') !== false && !preg_match('/\p{C}/u', $data)
                ? $data : $call . ' -';
            $this->remoteUsers[$actor] = [
                'node' => $node, 'call' => $call, 'topic' => 'general', 'identity' => $identity,
            ];
            $this->touchRemote($actor);
        } elseif ($type === 'L') {
            $this->removeUser($actor);
        } elseif (isset($this->remoteUsers[$actor])) {
            $this->userRecord($actor, $type, $data, $line);
        }
    }

    private function linked(): void
    {
        if ($this->network->route($this->configuredPeer) !== null) {
            $this->state = 'failed';
            return;
        }
        $this->stage('linked');
        $this->nodes = [$this->configuredPeer => $this->configuredPeer];
        $this->cursor = CM_FIDO_Packet_Chat::linkCursor();
        $this->nextPoll = time() + 60;
        $this->nextSync = $this->nextPresence = 0;
        $this->record('K', $this->configuredPeer . ' 1.0.0.0');
        ($this->log)(['event' => 'bpq_chat_link_ready', 'peer' => $this->configuredPeer, 'via' => $this->peer, 'alias' => $this->alias]);
    }

    private function validCall(string $call): bool
    {
        return preg_match('/^[A-Z0-9]{1,6}(?:-(?:[1-9]|1[0-5]))?$/D', $call) === 1;
    }

    private function touchRemote(string $actor): void
    {
        $user = $this->remoteUsers[$actor];
        CM_FIDO_Packet_Chat::touch($actor, $actor, $user['call'], $user['topic'], $user['node'], $user['identity']);
    }

    private function removeUser(string $actor): void
    {
        if (isset($this->remoteUsers[$actor])) {
            unset($this->remoteUsers[$actor]);
            CM_FIDO_Packet_Chat::leave($actor);
        }
    }

    private function userRecord(string $actor, string $type, string $data, string $line): void
    {
        if ($type === 'I' && strlen($data) <= 180 && strpos($data, ' ') !== false && !preg_match('/\p{C}/u', $data)) {
            $this->remoteUsers[$actor]['identity'] = $data;
            $this->touchRemote($actor);
            return;
        }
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
        $destination = null;
        if ($type === 'S') {
            [$target, $data] = array_pad(explode(' ', $data, 2), 2, '');
            $target = strtoupper($target);
            $matches = array_filter($this->localUsers, static function (array $user) use ($target): bool {
                return $user['call'] === $target;
            });
            if (count($matches) === 1) {
                $recipient = (string) array_key_first($matches);
            } elseif (!$matches) {
                [, $users] = $this->network->topology($this);
                $matches = array_filter($users, static function (array $user) use ($target): bool {
                    return $user['call'] === $target;
                });
                if (count($matches) === 1) {
                    $destination = $this->network->route(reset($matches)['node']);
                }
            }
            if ($recipient === '' && $destination === null) {
                return;
            }
        }
        $data = trim($data);
        if ($data === '' || strlen($data) > 400 || !preg_match('//u', $data) || preg_match('/\p{Cc}/u', $data)) {
            return;
        }
        $key = hash('sha256', $actor . "\0" . $type . "\0" . ($target ?? '') . "\0" . $data);
        $now = time();
        if (($this->duplicates[$key] ?? 0) > $now) {
            return;
        }
        if (count($this->duplicates) >= 512) {
            array_shift($this->duplicates);
        }
        $this->duplicates[$key] = $now + 5;
        $user = $this->remoteUsers[$actor];
        $bridgeConfig = function_exists('get_option') ? (array) get_option(CM_FIDO_Packet_Mail_Settings::OPTION_NAME, []) : [];
        if (!empty($bridgeConfig['convers_enabled']) && !empty($bridgeConfig['convers_bridge_bpq'])
            && CM_FIDO_Packet_Chat::bridgeSeen($user['call'], $user['topic'], $data, $target ?? '')) {
            return;
        }
        if ($destination !== null) {
            $this->network->relay($this, $line, $destination);
        } else {
            if ($type === 'D') {
                $this->network->relay($this, $line);
            }
            if ($user['topic'] === 'bbs-local') return;
            CM_FIDO_Packet_Chat::send($actor, $user['call'], $user['topic'], $data, $recipient);
        }
    }

    private function syncTopology(): void
    {
        [$nodes, $users] = $this->network->topology($this);
        foreach (array_diff_key($this->advertisedUsers, $users) as $user) {
            $this->queue("\x01L" . $user['node'] . ' ' . $user['call'] . ' ' . $user['identity'] . "\r");
        }
        foreach (array_diff_key($this->advertisedNodes, $nodes) as $node => $alias) {
            $this->record('Q', $node . ' ' . $alias);
        }
        foreach (array_diff_key($nodes, $this->advertisedNodes) as $node => $alias) {
            $this->record('N', $node . ' ' . $alias);
        }
        foreach ($users as $actor => $user) {
            $previous = $this->advertisedUsers[$actor] ?? null;
            $origin = $user['node'] . ' ' . $user['call'];
            if ($previous === null) {
                $this->queue("\x01J" . $origin . ' ' . $user['identity'] . "\r");
            }
            if ($previous !== null && $previous['identity'] !== $user['identity']) {
                $this->queue("\x01I" . $origin . ' ' . $user['identity'] . "\r");
            }
            if (($previous['topic'] ?? null) !== $user['topic']) {
                $this->queue("\x01T" . $origin . ' ' . $this->wireTopic($user['topic']) . "\r");
            }
        }
        $this->advertisedNodes = $nodes;
        $this->advertisedUsers = $users;
    }

    private function sync(): void
    {
        $this->syncTopology();
        $current = [];
        $calls = [];
        $bridgeConfig = function_exists('get_option') ? (array) get_option(CM_FIDO_Packet_Mail_Settings::OPTION_NAME, []) : [];
        $bridge = !empty($bridgeConfig['convers_enabled']) && !empty($bridgeConfig['convers_bridge_bpq']);
        foreach (CM_FIDO_Packet_Chat::presence(!$bridge) as $member) {
            if ($member['topic'] === 'bbs-local') continue;
            if ((($member['remote_node'] ?? '') !== '' && !str_starts_with($member['actor'], 'c:'))
                || !$this->validCall($member['label'])) {
                continue;
            }
            $call = explode('-', $member['label'], 2)[0];
            $actor = $member['actor'];
            if (isset($calls[$call]) && $calls[$call] !== $actor) {
                continue;
            }
            if (!isset($current[$actor]) || ($this->localUsers[$actor]['topic'] ?? '') === $member['topic']) {
                $current[$actor] = ['call' => $call, 'topic' => $member['topic'],
                    'identity' => CM_FIDO_Packet_Chat::wireIdentity($member, $call)];
                $calls[$call] = $actor;
            }
        }
        foreach ($this->localUsers as $actor => $previous) {
            if (!isset($current[$actor]) || $current[$actor]['call'] !== $previous['call']) {
                $this->record('L', $previous['call'] . ' ' . $previous['identity']);
            }
        }
        foreach ($current as $actor => $member) {
            $previous = $this->localUsers[$actor] ?? [];
            if (($previous['call'] ?? '') !== $member['call']) {
                $this->record('J', $member['call'] . ' ' . $member['identity']);
            } elseif ($previous['identity'] !== $member['identity']) {
                $this->record('I', $member['call'] . ' ' . $member['identity']);
            }
            if (($previous['topic'] ?? null) !== $member['topic'] || ($previous['call'] ?? null) !== $member['call']) {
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
                if ($bridge && str_starts_with($message['sender'], 'c:')) {
                    CM_FIDO_Packet_Chat::bridgeMark($sender['call'], $message['topic'], $message['body']);
                }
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
                    if ($bridge && str_starts_with($message['sender'], 'c:')) {
                        CM_FIDO_Packet_Chat::bridgeMark($sender['call'], $message['topic'], $message['body'], $target);
                    }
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
