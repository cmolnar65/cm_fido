<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    defined('ABSPATH') || exit;
}

require_once __DIR__ . '/class-cm-fido-mail-for.php';
require_once __DIR__ . '/class-cm-fido-kiss-spool.php';
require_once __DIR__ . '/class-cm-fido-axip-application.php';
require_once __DIR__ . '/cm-fido-ax25-fbb-forwarder.php';
if (!class_exists('CM_FIDO_AX25_FBB_Receiver', false)) {
    require_once __DIR__ . '/class-cm-fido-ax25-fbb-receiver.php';
}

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
    private CM_FIDO_KISS_Spool $frames;
    private ?CM_FIDO_AXIP_Application $child = null;
    private string $childPeer = '';
    private int $nextCleanup = 0;
    private string $lastError = '';
    private array $lastTransfer = [];
    private string $published = '';
    private int $refreshAt = 0;

    public function __construct(private string $local, private string $bbs, private string $spool,
        private CM_FIDO_AX25_Link_Engine|CM_FIDO_VARA_Port $link, callable $send, callable $log,
        private int $port = 0, private string $transport = 'kiss', private ?array $environment = null)
    {
        $this->frames = new CM_FIDO_KISS_Spool($spool,$port);
        $this->send = Closure::fromCallable($send);
        $this->log = function (array $event) use ($log): void {
            $log($event);
            $peer = (string) ($event['peer'] ?? '');
            if ($peer !== '' && ($event['event'] === 'packet_fbb_inbound_message_committed'
                || ($event['event'] === 'packet_fbb_outbound_message_finished' && ($event['result'] ?? '') === 'forwarded'))) {
                $this->lastTransfer[$event['event']==='packet_fbb_inbound_message_committed' ? 'received' : 'sent'] = time();
                $this->history[$peer]['transferred_at'] = time();
                $this->history[$peer]['direction'] = $event['event'] === 'packet_fbb_inbound_message_committed' ? 'received' : 'sent';
            }
        };
        if ($port > 1) {
            $saved = get_option('cm_fido_packet_forwarding_status_port_' . $port, []);
            $this->history = (array) ($saved['history'] ?? []);
            $this->lastTransfer = (array) ($saved['last_transfer'] ?? []);
            foreach ($this->history as $transfer) {
                $direction = $transfer['direction'] ?? '';
                if (in_array($direction,['sent','received'],true)) {
                    $this->lastTransfer[$direction] = max($this->lastTransfer[$direction] ?? 0,(int)($transfer['transferred_at'] ?? 0));
                }
            }
        }
        $sendText = [$link, 'sendApplication'];
        $this->receiver = new CM_FIDO_AX25_FBB_Receiver($local, $spool, $sendText, $this->log, $transport . '-pickup:', mailPort:$port);
        if ($environment && $transport === 'kiss') $this->frames->startup($this->receiver);
        $this->forwarder = new CM_FIDO_AX25_FBB_Forwarder(explode('-', $bbs ?: $local, 2)[0], $sendText, $this->log,
            $environment ? null : [$this->receiver, 'beginFbbConversation'],
            $environment ? null : [$this->receiver, 'onLinkConnected'], $local, true, $port ?: 1, $transport,
            (bool)$environment, $environment, function(string $id): void {
                foreach ($this->ownedPeers() as $peer=>$_) $this->frames->retire((string)$peer,$id);
            });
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
        $this->frames->begin($peer);
        if (!$this->environment) $this->receiver->onLinkConnected($peer);
        $this->forwarder->onLinkConnected($peer);
    }

    public function disconnected(string $peer, string $reason): void
    {
        $this->forwarder->onLinkDisconnected($peer, $reason);
        if (!$this->environment) $this->receiver->onLinkConnected($peer);
        if ($this->childPeer === $peer) {
            $this->child?->close();
            $this->child = null;
            $this->childPeer = '';
        }
        $this->frames->end($peer);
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
        if ($this->environment) {
            $this->forwarder->pumpApplications($this->link, function(string $peer,string $bytes,string $id): void {
                $this->dispatch($peer,$bytes,$id,$this->forwarder->reverseMode($peer));
            });
            if ($this->child) {
                try {
                    $peer = $this->childPeer;
                    $result = $this->child->poll(fn(string $bytes)=>$this->link->sendApplication($peer,$bytes));
                    if ($result !== null) {
                        foreach ($result['events'] as $event) ($this->log)($event);
                        foreach ($result['safe'] as $id) $this->frames->retire($peer,$id);
                    }
                    // FQ must not cause DISC while a durable receipt is outstanding.
                    if (!$this->child->idle()) return;
                } catch (Throwable $error) {
                    $this->failure($peer,$error);
                    return;
                }
            }
        }
        $this->forwarder->tick([], $this->link, [], $this->send, $terminalPeers);
        $now = time();
        if ($available && $this->port > 1 && $now >= $this->nextSchedule && !$terminalPeers && !$this->ownedPeers() && !$this->pending) {
            $this->nextSchedule = $now + 5;
            $peers = CM_FIDO_AX25_FBB_Forwarder::rfPeers($routes, $this->port);
            $this->forwarder->tick($routes, $this->link, $peers, $this->send, batchQueueLookup:$this->transport==='kiss');
            $this->owned += $this->activePeers();
        }
        if ($this->port > 1 && $now >= $this->nextStatus) {
            $this->nextStatus = $now + 10;
            $peers = CM_FIDO_AX25_FBB_Forwarder::rfPeers($routes, $this->port);
            $status = ['transport'=>$this->transport,
                'partners'=>$this->forwarder->partnerStatus($routes, $peers, $this->link, $this->receiver, $now),
                'history'=>$this->history,'last_transfer'=>$this->lastTransfer];
            $signature = hash('sha256',serialize($status));
            if ($this->transport !== 'kiss' || $this->published !== $signature || $now >= $this->refreshAt) {
                if (update_option('cm_fido_packet_forwarding_status_port_' . $this->port, ['published_at'=>$now]+$status, false)) {
                    $this->published = $signature;
                    $this->refreshAt = $now+30;
                }
            }
        }
        if ($now >= $this->nextCleanup) {
            $this->nextCleanup = $now+30;
            $this->cooldown = array_filter($this->cooldown, static fn(int $until): bool => $until > $now);
        }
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
        try {
            $mode = $this->forwarder->reverseMode($call);
            if ($this->transport !== 'kiss') {
                if (!$this->forwarder->handleInformation($call,$bytes) && $mode !== null) {
                    $this->dispatch($call,$bytes,$this->frames->stage($call,$bytes,'reverse_receive'),$mode);
                }
                return;
            }
            $session = $this->activePeers()[$call] ?? [];
            $id = $this->frames->stage($call,$bytes,$session['phase'] ?? 'unknown');
            $handled = [];
            $consumed = $this->forwarder->handleInformation($call,$bytes,$id,$handled);
            foreach ($handled as $safe) $this->frames->retire($call,$safe);
            if ($consumed) {
                if (isset($this->activePeers()[$call]) && !$this->forwarder->applicationActive($call) && !isset($this->activePeers()[$call]['signon_queue_ids'])) {
                    $this->frames->retire($call,$id);
                }
                return;
            }
            $tail = $this->forwarder->takeHandoff($call);
            $mode ??= $this->forwarder->reverseMode($call);
            if ($mode !== null) $this->dispatch($call,$tail ?? $bytes,$id,$mode);
        } catch (Throwable $error) {
            $this->failure($call,$error);
        }
    }

    private function dispatch(string $peer, string $bytes, string $id, string $mode): void
    {
        if ($this->environment) {
            if (!$this->child) {
                $this->childPeer = $peer;
                $this->child = new CM_FIDO_AXIP_Application($this->environment,
                    ['role'=>'kiss-receiver','port'=>$this->port,'spool'=>$this->spool,'peer'=>$peer,'local'=>$this->local]);
            }
            if ($peer !== $this->childPeer) throw new RuntimeException('RF ownership mismatch');
            $this->child->submit(['op'=>'input','data'=>base64_encode($bytes),'mode'=>$mode,'id'=>$id],$id);
            return;
        }
        foreach ($this->receiver->handleInformation($peer,$bytes,$id,$mode) as $safe) {
            $this->frames->retire($peer,$safe);
        }
    }

    private function failure(string $peer, Throwable $error): void
    {
        $this->lastError = $error->getMessage();
        $this->close($peer,'rf_receive_spool_error');
        ($this->log)(['event'=>'packet_mail_for_spool_error','peer'=>$peer,'reason'=>$this->lastError]);
    }

    public function diagnostics(): array
    {
        $active = [];
        foreach ($this->activePeers() as $peer=>$session) $active[$peer]=$session['phase'];
        return ['spool'=>$this->frames->status(),'sessions'=>$active,'error'=>$this->lastError,
            'last_transfer'=>$this->lastTransfer,'receiver'=>$this->childPeer];
    }

    public function recover(string $action,string $peer,array $routes): string
    {
        if ($this->ownedPeers()) return 'Busy. Retry after the current transfer.';
        if ($action==='scan') {
            $this->frames->scan();
            return 'Spool reconciled.';
        }
        if (!preg_match('/^[A-Z0-9]{1,6}(?:-(?:[1-9]|1[0-5]))?$/D',$peer)) return 'Invalid peer.';
        if ($action==='retry') {
            if ($peer===$this->local || $peer===$this->bbs || ($this->cooldown[$peer] ?? 0)>time() || !$this->partner($peer,$routes) || $this->forwarder->automaticRetryAfter($peer)>time()) return 'Check route and cooldown.';
            $this->cooldown[$peer]=time()+300;
            $this->pending[$peer]=['due'=>time(),'expires'=>time()+300];
            return 'Fresh reverse poll requested, subject to schedule.';
        }
        if (!in_array($action,['archive','restore'],true)) return 'Invalid recovery action.';
        return $this->frames->move($peer,$action==='restore').' inactive records moved.';
    }

    public function reset(): void
    {
        $this->pending = [];
        foreach (array_keys($this->ownedPeers()) as $peer) {
            $this->disconnected((string) $peer, 'rf_transport_closed');
        }
    }

    private function close(string $peer, string $reason): void
    {
        $this->disconnected($peer,$reason);
        if ($this->link instanceof CM_FIDO_AX25_Link_Engine) {
            $this->link->releaseTerminalPeer($peer, $this->send, $this->log);
        } else {
            $this->link->disconnectPeer($peer, $this->send, $this->log, false);
        }
    }


}

/** Preserve the existing KISS pickup entry point. */
final class CM_FIDO_KISS_Mail_Poll extends CM_FIDO_RF_FBB {}
