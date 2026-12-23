<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    defined('ABSPATH') || exit;
}

require_once __DIR__ . '/class-cm-fido-mail-for.php';
require_once __DIR__ . '/cm-fido-ax25-fbb-forwarder.php';
require_once __DIR__ . '/cm-fido-ax25-fbb-receiver.php';

/** Scheduled FBB and Mail For pickup on a single connected RF transport. */
class CM_FIDO_RF_FBB
{
    private CM_FIDO_AX25_FBB_Forwarder $forwarder;
    private CM_FIDO_AX25_FBB_Receiver $receiver;
    private array $pending = [];
    private array $cooldown = [];
    private Closure $send;
    private Closure $log;
    private array $owned = [];
    private int $nextSchedule = 0;
    private int $nextStatus = 0;
    private array $history = [];

    public function __construct(private string $local, private string $bbs, private string $spool,
        private CM_FIDO_AX25_Link_Engine|CM_FIDO_VARA_Port $link, callable $send, callable $log,
        private int $port = 0, private string $transport = 'kiss')
    {
        $this->send = Closure::fromCallable($send);
        $this->log = function (array $event) use ($log): void {
            $log($event);
            $peer = (string) ($event['peer'] ?? '');
            if ($peer !== '' && ($event['event'] === 'packet_fbb_inbound_message_committed'
                || ($event['event'] === 'packet_fbb_outbound_message_finished' && ($event['result'] ?? '') === 'forwarded'))) {
                $this->history[$peer]['transferred_at'] = time();
                $this->history[$peer]['direction'] = $event['event'] === 'packet_fbb_inbound_message_committed' ? 'received' : 'sent';
            }
        };
        if ($port > 1) {
            $this->history = (array) (get_option('cm_fido_packet_forwarding_status_port_' . $port, [])['history'] ?? []);
        }
        $sendText = [$link, 'sendApplication'];
        $this->receiver = new CM_FIDO_AX25_FBB_Receiver($local, $spool, $sendText, $this->log, $transport . '-pickup:');
        $this->forwarder = new CM_FIDO_AX25_FBB_Forwarder(explode('-', $bbs ?: $local, 2)[0], $sendText, $this->log,
            [$this->receiver, 'beginFbbConversation'], [$this->receiver, 'onLinkConnected'], $local, true, $port ?: 1, $transport);
    }

    private function partner(string $peer, array $routes): ?array
    {
        $base = explode('-', $peer, 2)[0];
        $matches = [];
        foreach ($routes as $route) {
            if (empty($route['enabled']) || empty($route['fbb_blocked'])) {
                continue;
            }
            $addresses = preg_split('/\s+/', strtoupper(trim((string) ($route['at_callsign'] ?? ''))), -1, PREG_SPLIT_NO_EMPTY);
            if (in_array($peer, array_merge([$route['callsign']], $addresses), true) || $route['callsign'] === $base) {
                $script = CM_FIDO_AX25_FBB_Forwarder::connectSteps((string) ($route['connect_script'] ?? ''));
                if ($script !== null && ($script['port'] <= 1 || ($script['port'] === $this->port && $script['peer'] === $peer)) && (!empty($route['request_reverse']) || strpos($script['types'], 'R') !== false)) {
                    $matches[] = $route;
                }
            }
        }
        return count($matches) === 1 ? $matches[0] : null;
    }

    public function hear(string $peer, array $calls, array $routes): void
    {
        $now = time();
        if ($peer === $this->local || $peer === $this->bbs || ($this->cooldown[$peer] ?? 0) > $now
            || $this->forwarder->automaticRetryAfter($peer) > $now
            || isset($this->forwarder->activePeers()[$peer])) {
            return;
        }
        $route = $this->partner($peer, $routes);
        if ($route === null || !CM_FIDO_Mail_For::forStation($calls, $this->local, $this->bbs)) {
            return;
        }
        $this->cooldown[$peer] = $now + 300;
        $this->pending[$peer] = ['expires' => $now + 300, 'due' => $now];
        ($this->log)(['event' => 'packet_mail_for_poll_requested', 'peer' => $peer, 'transport' => 'kiss']);
    }

    public function activePeers(): array
    {
        return $this->forwarder->activePeers();
    }

    public function ownedPeers(): array
    {
        return $this->activePeers() + $this->owned;
    }

    public function connected(string $peer): void
    {
        $this->history[$peer]['connected_at'] = time();
        $this->receiver->onLinkConnected($peer);
        $this->forwarder->onLinkConnected($peer);
    }

    public function disconnected(string $peer, string $reason): void
    {
        $this->forwarder->onLinkDisconnected($peer, $reason);
        $this->receiver->onLinkConnected($peer);
        unset($this->owned[$peer]);
    }

    public function tick(array $routes, array $terminalPeers, bool $available = true): void
    {
        foreach (array_keys($this->ownedPeers()) as $peer) {
            $peer = (string) $peer;
            if (!$this->link->isConnected($peer) && !$this->link->isConnecting($peer) && !$this->link->isDisconnecting($peer)) {
                $this->disconnected($peer, 'link_disconnected');
            }
        }
        $this->forwarder->tick([], $this->link, [], $this->send, $terminalPeers);
        $now = time();
        if ($available && $this->port > 1 && $now >= $this->nextSchedule && !$terminalPeers && !$this->ownedPeers() && !$this->pending) {
            $this->nextSchedule = $now + 5;
            $peers = CM_FIDO_AX25_FBB_Forwarder::rfPeers($routes, $this->port);
            $this->forwarder->tick($routes, $this->link, $peers, $this->send);
            $this->owned += $this->activePeers();
        }
        if ($this->port > 1 && $now >= $this->nextStatus) {
            $this->nextStatus = $now + 10;
            $peers = CM_FIDO_AX25_FBB_Forwarder::rfPeers($routes, $this->port);
            update_option('cm_fido_packet_forwarding_status_port_' . $this->port, [
                'published_at' => $now, 'transport' => $this->transport,
                'partners' => $this->forwarder->partnerStatus($routes, $peers, $this->link, $this->receiver, $now),
                'history' => $this->history,
            ], false);
        }
        $this->cooldown = array_filter($this->cooldown, static fn(int $until): bool => $until > $now);
        foreach ($this->pending as $peer => $request) {
            $peer = (string) $peer;
            if ($request['expires'] <= $now) {
                unset($this->pending[$peer]);
                continue;
            }
            if ($request['due'] > $now || $terminalPeers || $this->ownedPeers()) {
                continue;
            }
            $route = $this->partner($peer, $routes);
            if ($route === null || $this->forwarder->beginRfPickup($peer, $route, $this->link, $this->send)) {
                unset($this->pending[$peer]);
                $this->owned += $this->activePeers();
            } else {
                $this->pending[$peer]['due'] = $now + 5;
            }
        }
    }

    public function handle(array $frame, string $peer): void
    {
        $connected = $this->link->isConnected($peer);
        if ($connected && ($frame['control'] & 0xef) === 0x2f) {
            $this->close($peer, 'remote_link_reset');
            return;
        }
        $this->link->handle($frame, $peer, $this->send, $this->log, function (string $call, string $bytes): void {
            $this->receiveBytes($call, $bytes);
        });
        if ($this->link->isConnected($peer) && !$connected && isset($this->activePeers()[$peer])) {
            $this->connected($peer);
        } elseif ($connected && !$this->link->isConnected($peer)) {
            $this->disconnected($peer, 'link_disconnected');
        }
    }

    public function receiveBytes(string $call, string $bytes): void
    {
        $mode = $this->forwarder->reverseMode($call);
        if ($this->forwarder->handleInformation($call, $bytes) || $mode === null) {
            return;
        }
        try {
            $id = $this->store($call, $bytes);
            foreach ($this->receiver->handleInformation($call, $bytes, $id, $mode) as $handled) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Keep the worker's local spool cleanup and atomic publication semantics.
                @unlink($this->spool . '/' . $handled . '.json');
            }
        } catch (Throwable $error) {
            $this->close($call, 'rf_receive_spool_error');
            ($this->log)(['event' => 'packet_mail_for_spool_error', 'peer' => $call, 'reason' => $error->getMessage()]);
        }
    }

    public function reset(): void
    {
        foreach (array_keys($this->ownedPeers()) as $peer) {
            $this->disconnected((string) $peer, 'rf_transport_closed');
        }
    }

    private function close(string $peer, string $reason): void
    {
        $this->forwarder->onLinkDisconnected($peer, $reason);
        $this->receiver->onLinkConnected($peer);
        if ($this->link instanceof CM_FIDO_AX25_Link_Engine) {
            $this->link->releaseTerminalPeer($peer, $this->send, $this->log);
        } else {
            $this->link->disconnectPeer($peer, $this->send, $this->log, false);
        }
    }

    private function store(string $peer, string $bytes): string
    {
        $files = glob($this->spool . '/*.json') ?: [];
        if (count($files) >= 10000) {
            throw new RuntimeException('RF mail spool is full.');
        }
        $id = gmdate('YmdHis') . '-' . bin2hex(random_bytes(8));
        $path = $this->spool . '/' . $id . '.json';
        $data = json_encode(['peer_callsign' => $peer, 'received_at' => gmdate('c'),
            'information_base64' => base64_encode($bytes)], JSON_THROW_ON_ERROR);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Keep the worker's local spool cleanup and atomic publication semantics.
        if (@file_put_contents($path . '.tmp', $data, LOCK_EX) !== strlen($data) || !@rename($path . '.tmp', $path)) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Keep the worker's local spool cleanup and atomic publication semantics.
            @unlink($path . '.tmp');
            throw new RuntimeException('Could not stage RF mail.');
        }
        return $id;
    }
}

/** Preserve the existing KISS pickup entry point. */
final class CM_FIDO_KISS_Mail_Poll extends CM_FIDO_RF_FBB {}
