<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    defined('ABSPATH') || exit;
}
require_once __DIR__ . '/class-cm-fido-fbb-event.php';
require_once __DIR__ . '/class-cm-fido-fbb-receiver-coordinator.php';

/** One bounded receiver pool for Port 1. Only this parent touches links and spool files. */
final class CM_FIDO_AXIP_FBB_Service
{
    private CM_FIDO_FBB_Child_Supervisor $supervisor;
    private CM_FIDO_FBB_Receiver_Coordinator $coordinator;
    private array $peers = [];
    private array $reverse = [];
    private array $blocked = [];
    private array $failedFrames = [];
    private int $failures = 0;
    private int $starts = 0;
    private int $lastDurable = 0;

    public function health(): array
    {
        $active = [];
        foreach ($this->peers as $peer => $entry) {
            $active[$peer] = ['role'=>$entry['role'],'queued'=>count($entry['queue']),
                'outstanding'=>count($this->coordinator->status($peer)['outstanding'])];
        }
        return ['active'=>$active,'failures'=>$this->failures,'starts'=>$this->starts,'last_durable'=>$this->lastDurable];
    }

    public function __construct(string $root, string $server, private string $spool, private string $local,
        private Closure $send, private Closure $finish, private Closure $log, private ?Closure $reverseComplete = null,
        private ?Closure $reverseFailed = null, private ?Closure $reverseReady = null)
    {
        $this->supervisor = new CM_FIDO_FBB_Child_Supervisor(function ($peer, $token) use ($root, $server, $spool) {
            $entry = $this->peers[$peer];
            return CM_FIDO_FBB_Native_Child::launch([PHP_BINARY, __DIR__ . '/cm-fido-fbb-receiver-child.php',
                '--wp-path=' . $root, '--server-name=' . $server, '--spool=' . $spool,
                '--local-call=' . $entry['local'], '--live=' . $entry['role']], $peer, $token);
        });
        $this->coordinator = new CM_FIDO_FBB_Receiver_Coordinator($this->supervisor,
            function ($peer, $bytes): bool {
                $entry = $this->peers[$peer];
                if ($entry['current'] === null) throw new RuntimeException('Unexpected receiver output.');
                $result = ($entry['send'])($peer, $bytes, $entry['netrom']);
                if ($result === false) return false;
                if ($result !== true) throw new RuntimeException('Unknown FBB send result.');
                $this->receipt($peer, 'accepted', $entry['current']);
                return true;
            }, null, null, Closure::fromCallable([$this, 'control']));
    }

    private function receipt(string $peer, string $type, string $payload): void
    {
        if (!$this->supervisor->enqueue($peer, $type, $payload)) {
            throw new RuntimeException('Cannot confirm receiver operation.');
        }
    }

    private function control(string $peer, string $type, string $payload): void
    {
        $entry = &$this->peers[$peer];
        if ($type === 'receiver_log') {
            $event = CM_FIDO_FBB_Event::decode($payload);
            $diagnostic = CM_FIDO_FBB_Event::receiverFailure($event['event']);
            if ($diagnostic !== null) $entry['failure_diagnostic'] = $diagnostic;
            ($this->log)(['peer'=>$peer, 'role'=>$entry['role'], 'transport'=>$entry['netrom'] ? 'netrom' : 'ax25'] + $event);
            return;
        }
        if ($type === 'receiver_ready') {
            if ($payload !== 'reverse' || $entry['role'] !== 'reverse' || $entry['ready']) {
                throw new RuntimeException('Unexpected receiver readiness report.');
            }
            $entry['ready'] = true;
            return;
        }
        if ($type === 'discard_failed_frames' && !$entry['ready'] && !$entry['failed_frames_reported']) {
            $frames = json_decode($payload, true, 2, JSON_THROW_ON_ERROR);
            if (!is_array($frames) || !$frames || count($frames) > 258) throw new RuntimeException('Invalid failed FBB frame list.');
            foreach ($frames as $id => $digest) {
                if (!is_string($id) || !preg_match('/\A[0-9]{14}-[a-f0-9]{16}\z/D', $id)
                    || !is_string($digest) || !preg_match('/\A[a-f0-9]{64}\z/D', $digest)) {
                    throw new RuntimeException('Invalid failed FBB frame proof.');
                }
            }
            // The database also retains the proofs for cleanup on restart.
            $this->failedFrames += array_slice($frames, 0, 1024 - count($this->failedFrames), true);
            $entry['failed_frames_reported'] = true;
            return;
        }
        if ($entry['current'] === null) throw new RuntimeException('Unexpected receiver control.');
        if ($type === 'pickup' && $payload === 'request' && $entry['role'] === 'pickup') {
            ($entry['pickup'])();
            $this->receipt($peer, 'accepted', $entry['current']);
            return;
        }
        if ($type !== 'frame_done' || !preg_match('/\A([0-9]{14}-[a-f0-9]{16}):(active|idle|complete)\z/D', $payload, $m)
            || $m[1] !== $entry['current']) {
            throw new RuntimeException('Unexpected receiver result.');
        }
        $entry['current'] = null;
        $entry['phase'] = $m[2];
        $entry['last'] = hrtime(true) / 1e9;
        // Only a completed child checkpoint and accepted responses end the reverse turn.
        if ($m[2] === 'complete' && $entry['role'] === 'reverse' && !$entry['stopping']
            && !$entry['queue'] && $this->reverseComplete) {
            ($this->reverseComplete)($peer);
        }
        if ($m[2] === 'complete' && $entry['complete'] !== null) ($entry['complete'])();
    }

    private function open(string $peer, string $role, string $local, bool $netrom, Closure $send,
        ?Closure $pickup = null, ?Closure $complete = null, ?Closure $failed = null): void
    {
        if (isset($this->peers[$peer])) throw new RuntimeException('FBB receiver busy.');
        $this->peers[$peer] = compact('role','local','netrom','send','pickup','complete','failed')
            + ['queue'=>[], 'current'=>null, 'phase'=>'active', 'last'=>hrtime(true)/1e9, 'stopping'=>false, 'prefix'=>[],
                'ready'=>false, 'failed_frames_reported'=>false, 'preparing_reverse'=>false, 'idle_timeout'=>120];
        try {
            $this->coordinator->start($peer);
            ++$this->starts;
        } catch (Throwable $error) {
            ++$this->failures;
            unset($this->peers[$peer]);
            throw $error;
        }
    }

    public function mailbox(string $peer, string $destination, Closure $send, ?Closure $pickup,
        Closure $complete, Closure $failed): void
    {
        $this->open($peer, $pickup ? 'pickup' : 'mailbox', $destination, false, $send, $pickup, $complete, $failed);
    }

    public function submitMailbox(string $peer, string $bytes, string $id, string $mode, array $prefix): void
    {
        if (!isset($this->peers[$peer]['complete'])) throw new RuntimeException('Mailbox unavailable.');
        if ($prefix) $this->peers[$peer]['prefix'][$id] = $prefix;
        $this->queue($peer, $bytes, $id, $mode);
    }

    public function beginFbbConversation(string $peer): void
    {
        // NET/ROM can open a new circuit on an existing AX.25 link. The new
        // child must still pass the durable recovery guard for this peer.
        unset($this->blocked[$peer]);
        $this->reverse[$peer] = true;
    }

    /** Start the owner asynchronously. The parent sends the turn only after readiness. */
    public function prepareReverse(string $peer, bool $netrom, int $idleTimeout = 120): void
    {
        if ($this->reverseReady === null) throw new RuntimeException('Reverse readiness callback is unavailable.');
        $this->open($peer, 'reverse', $this->local, $netrom, $this->send);
        unset($this->blocked[$peer]);
        $this->peers[$peer]['preparing_reverse'] = true;
        $this->peers[$peer]['idle_timeout'] = $idleTimeout;
    }

    public function ownsMailbox(string $peer): bool
    {
        return isset($this->peers[$peer]['complete']);
    }

    public function onLinkConnected(string $peer): void
    {
        unset($this->blocked[$peer], $this->reverse[$peer]);
        // A node-link SABM does not close an existing mailbox or NET/ROM circuit.
        if (!$this->ownsMailbox($peer) && empty($this->peers[$peer]['netrom'])) {
            $this->stop($peer);
        }
    }

    public function handleInformation(string $peer, string $bytes, string $id, ?string $mode, bool $netrom = false): array
    {
        if (isset($this->blocked[$peer]) || isset($this->peers[$peer]['complete'])) {
            throw new RuntimeException('FBB receiver unavailable for this link.');
        }
        if (!isset($this->peers[$peer])) {
            $role = isset($this->reverse[$peer]) || $mode !== null ? 'reverse' : 'direct';
            try {
                $this->open($peer, $role, $this->local, $netrom, $this->send);
            } catch (Throwable $error) {
                $this->blocked[$peer] = true;
                throw $error;
            }
        }
        if ($this->peers[$peer]['netrom'] !== $netrom) {
            $this->fail($peer, 'transport_changed');
            throw new RuntimeException('FBB transport changed.');
        }
        $this->queue($peer, $bytes, $id, $mode);
        return []; // Cleanup is driven exclusively by the asynchronous durable report.
    }

    private function queue(string $peer, string $bytes, string $id, ?string $mode): void
    {
        $entry = &$this->peers[$peer];
        if ($entry['stopping'] || $id === '' || $bytes === '' || strlen($bytes) > 4096
            || count($entry['queue']) + count($this->coordinator->status($peer)['outstanding']) >= 256) {
            $this->fail($peer, 'input_limit');
            throw new RuntimeException('FBB input refused; frame retained.');
        }
        $entry['queue'][] = [$id, $bytes, $mode];
    }

    public function hasActiveConversation(string $peer): bool
    {
        return isset($this->peers[$peer]);
    }

    public function hasWork(): bool
    {
        foreach ($this->peers as $entry) {
            if ($entry['current'] !== null || $entry['queue'] || $entry['stopping']) return true;
        }
        return false;
    }

    public function busy(): bool
    {
        return $this->peers !== [];
    }

    private function fail(string $peer, string $reason): void
    {
        if ($this->peers[$peer]['stopping']) return;
        ++$this->failures;
        ($this->log)(['event'=>'packet_fbb_child_failed', 'peer'=>$peer, 'reason'=>$reason]);
        $this->blocked[$peer] = true;
        $this->stop($peer);
        if ($this->peers[$peer]['failed'] !== null) ($this->peers[$peer]['failed'])();
        if ($this->peers[$peer]['role'] === 'reverse' && $this->reverseFailed !== null) {
            ($this->reverseFailed)($peer, $this->peers[$peer]['failure_diagnostic'] ?? $reason);
        }
    }

    public function recycleIdle(string $peer): bool
    {
        $entry = $this->peers[$peer] ?? null;
        if (!$entry || $entry['stopping'] || $entry['complete'] || $entry['netrom']
            || $entry['current'] !== null || $entry['queue'] || $entry['phase'] === 'active'
            || $this->coordinator->status($peer)['outstanding']) return false;
        $this->stop($peer);
        return true;
    }

    public function stop(string $peer): void
    {
        unset($this->reverse[$peer]);
        if (!isset($this->peers[$peer]) || $this->peers[$peer]['stopping']) return;
        $this->peers[$peer]['stopping'] = true;
        $this->coordinator->stop($peer, hrtime(true)/1e9);
    }

    public function tick(): void
    {
        $now = hrtime(true)/1e9;
        $this->coordinator->tick($now);
        foreach (array_slice($this->failedFrames, 0, 8, true) as $id => $digest) {
            unset($this->failedFrames[$id]);
            if (!CM_FIDO_FBB_Recovery_DB::discardFailedFrame($this->spool, $id, $digest, $this->finish)) {
                ($this->log)(['event'=>'packet_fbb_failed_frame_cleanup_pending', 'queue_id'=>$id]);
            }
        }
        foreach (array_keys($this->peers) as $peer) {
            $entry = &$this->peers[$peer];
            $status = $this->coordinator->status($peer);
            if ($status['state'] !== 'running') {
                if (!$entry['stopping']) $this->fail($peer, $status['reason']);
                if (!$status['child_running']) {
                    $this->coordinator->retire($peer);
                    unset($this->peers[$peer]);
                }
                continue;
            }
            try {
                if ($entry['stopping']) continue;
                if ($entry['preparing_reverse']) {
                    if (!$entry['ready']) {
                        if ($now - $entry['last'] > 30) $this->fail($peer, 'receiver_start_timeout');
                        continue;
                    }
                    $entry['preparing_reverse'] = false;
                    $entry['last'] = $now;
                    if ($this->reverseReady !== null) ($this->reverseReady)($peer);
                    if ($entry['stopping']) continue;
                }
                $ready = $status['reported_durable'];
                if ($ready) {
                    $this->lastDurable = time();
                    foreach ($ready as $id) {
                        foreach ($entry['prefix'][$id] ?? [] as $fragment) {
                            if (!(($this->finish)($fragment))) throw new RuntimeException('SID cleanup failed.');
                        }
                        if (!(($this->finish)($id))) throw new RuntimeException('Frame cleanup failed.');
                        unset($entry['prefix'][$id]);
                        $this->receipt($peer, 'cleaned', $id);
                        $this->coordinator->cleaned($peer, $id);
                    }
                }
                if ($entry['current'] === null && $entry['queue']) {
                    [$id, $bytes, $mode] = $entry['queue'][0];
                    if ($this->coordinator->submit($peer, $id, $bytes, $mode)) {
                        array_shift($entry['queue']);
                        $entry['current'] = $id;
                        $entry['last'] = $now;
                    }
                } elseif ($entry['current'] !== null && $now - $entry['last'] > 30) {
                    $this->fail($peer, 'receiver_timeout');
                } elseif ($entry['current'] === null && !$entry['queue']
                    && (($entry['phase'] !== 'active' && !$status['outstanding']) || $now - $entry['last'] > $entry['idle_timeout'])) {
                    if ($entry['role'] === 'reverse' && $entry['phase'] !== 'complete') {
                        $this->fail($peer, $entry['phase'] === 'idle' ? 'receiver_ended_before_completion' : 'receiver_idle_timeout');
                    } else {
                        $this->stop($peer);
                    }
                }
            } catch (Throwable $error) {
                $this->fail($peer, $status['reported_durable'] ? 'cleanup_failed' : 'handoff_failed');
            }
        }
    }

    public function shutdown(): void
    {
        foreach (array_keys($this->peers) as $peer) $this->stop($peer);
        $until = microtime(true) + 12;
        while ($this->busy() && microtime(true) < $until) {
            $this->tick();
            usleep(10000);
        }
    }
}
