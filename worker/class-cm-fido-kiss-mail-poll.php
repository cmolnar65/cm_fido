<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    defined('ABSPATH') || exit;
}

require_once __DIR__ . '/class-cm-fido-mail-for.php';
require_once __DIR__ . '/cm-fido-ax25-fbb-forwarder.php';
require_once __DIR__ . '/cm-fido-ax25-fbb-receiver.php';

/** Mail For-triggered pickup on one transmit-capable KISS port. */
final class CM_FIDO_KISS_Mail_Poll
{
    private CM_FIDO_AX25_FBB_Forwarder $forwarder;
    private CM_FIDO_AX25_FBB_Receiver $receiver;
    private array $pending = [];
    private array $cooldown = [];
    private Closure $send;
    private Closure $log;

    public function __construct(private string $local, private string $bbs, private string $spool,
        private CM_FIDO_AX25_Link_Engine $link, callable $send, callable $log)
    {
        $this->send = Closure::fromCallable($send);
        $this->log = Closure::fromCallable($log);
        $sendText = [$link, 'sendApplication'];
        $this->receiver = new CM_FIDO_AX25_FBB_Receiver($local, $spool, $sendText, $log, 'kiss-pickup:');
        $this->forwarder = new CM_FIDO_AX25_FBB_Forwarder(explode('-', $bbs ?: $local, 2)[0], $sendText, $log,
            [$this->receiver, 'beginFbbConversation'], [$this->receiver, 'onLinkConnected'], $local);
    }

    private static function partner(string $peer, array $routes): ?array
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
                if ($script !== null && (!empty($route['request_reverse']) || strpos($script['types'], 'R') !== false)) {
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
            || isset($this->forwarder->activePeers()[$peer])) {
            return;
        }
        $route = self::partner($peer, $routes);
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

    public function tick(array $routes, array $terminalPeers): void
    {
        foreach (array_keys($this->activePeers()) as $peer) {
            $peer = (string) $peer;
            if (!$this->link->isConnected($peer) && !$this->link->isConnecting($peer)) {
                $this->forwarder->onLinkDisconnected($peer, 'kiss_link_closed');
                $this->receiver->onLinkConnected($peer);
            }
        }
        $this->forwarder->tick([], $this->link, [], $this->send, $terminalPeers);
        $now = time();
        $this->cooldown = array_filter($this->cooldown, static fn(int $until): bool => $until > $now);
        foreach ($this->pending as $peer => $request) {
            $peer = (string) $peer;
            if ($request['expires'] <= $now) {
                unset($this->pending[$peer]);
                continue;
            }
            if ($request['due'] > $now || $terminalPeers || $this->activePeers()) {
                continue;
            }
            $route = self::partner($peer, $routes);
            if ($route === null || $this->forwarder->beginRfPickup($peer, $route, $this->link, $this->send)) {
                unset($this->pending[$peer]);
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
                $this->close($call, 'kiss_receive_spool_error');
                ($this->log)(['event' => 'packet_mail_for_spool_error', 'peer' => $call, 'reason' => $error->getMessage()]);
            }
        });
        if ($this->link->isConnected($peer) && !$connected && isset($this->activePeers()[$peer])) {
            $this->receiver->onLinkConnected($peer);
            $this->forwarder->onLinkConnected($peer);
        } elseif ($connected && !$this->link->isConnected($peer)) {
            $this->forwarder->onLinkDisconnected($peer, 'link_disconnected');
            $this->receiver->onLinkConnected($peer);
        }
    }

    public function reset(): void
    {
        foreach (array_keys($this->activePeers()) as $peer) {
            $this->forwarder->onLinkDisconnected((string) $peer, 'kiss_transport_closed');
            $this->receiver->onLinkConnected((string) $peer);
        }
    }

    private function close(string $peer, string $reason): void
    {
        $this->forwarder->onLinkDisconnected($peer, $reason);
        $this->receiver->onLinkConnected($peer);
        $this->link->releaseTerminalPeer($peer, $this->send, $this->log);
    }

    private function store(string $peer, string $bytes): string
    {
        $files = glob($this->spool . '/*.json') ?: [];
        if (count($files) >= 10000) {
            throw new RuntimeException('KISS mail spool is full.');
        }
        $id = gmdate('YmdHis') . '-' . bin2hex(random_bytes(8));
        $path = $this->spool . '/' . $id . '.json';
        $data = json_encode(['peer_callsign' => $peer, 'received_at' => gmdate('c'),
            'information_base64' => base64_encode($bytes)], JSON_THROW_ON_ERROR);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Keep the worker's local spool cleanup and atomic publication semantics.
        if (@file_put_contents($path . '.tmp', $data, LOCK_EX) !== strlen($data) || !@rename($path . '.tmp', $path)) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Keep the worker's local spool cleanup and atomic publication semantics.
            @unlink($path . '.tmp');
            throw new RuntimeException('Could not stage KISS mail.');
        }
        return $id;
    }
}
