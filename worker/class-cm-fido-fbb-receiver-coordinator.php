<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    defined('ABSPATH') || exit;
}
require_once __DIR__ . '/class-cm-fido-fbb-child-supervisor.php';
require_once __DIR__ . '/class-cm-fido-fbb-parent-dispatch.php';
require_once __DIR__ . '/class-cm-fido-fbb-frame-claim-store.php';

/** Coordinates isolated receiver children; does not remove spool records. */
final class CM_FIDO_FBB_Receiver_Coordinator
{
    private CM_FIDO_FBB_Child_Supervisor $supervisor;
    private $send;
    private CM_FIDO_FBB_Send_Intent_Store|CM_FIDO_FBB_Async_Send_Intent_Store|null $intents;
    private ?CM_FIDO_FBB_Async_Frame_Claim_Store $claims;
    private array $peers = [];
    /** Spool IDs may belong to only one child session in this coordinator. */
    private array $owners = [];

    public function __construct(CM_FIDO_FBB_Child_Supervisor $supervisor, callable $send,
        CM_FIDO_FBB_Send_Intent_Store|CM_FIDO_FBB_Async_Send_Intent_Store|null $intents = null,
        ?CM_FIDO_FBB_Async_Frame_Claim_Store $claims = null, private ?Closure $control = null)
    {
        if ($claims !== null && $claims !== $intents) throw new InvalidArgumentException('Claims require the same asynchronous journal service.');
        $this->supervisor = $supervisor;
        $this->send = $send;
        $this->intents = $intents;
        $this->claims = $claims;
    }

    public function start(string $peer): string
    {
        $peer = strtoupper(trim($peer));
        if (isset($this->peers[$peer])) throw new RuntimeException('FBB peer requires explicit retirement.');
        $session = $this->supervisor->start($peer);
        $this->peers[$peer] = ['session'=>$session, 'dispatch'=>new CM_FIDO_FBB_Parent_Dispatch($peer, $session, $this->send, $this->intents, $this->control),
            'state'=>'running', 'reason'=>'', 'pending_claim'=>null];
        return $session;
    }

    /** The original frame remains staged even after successful submission. */
    public function submit(string $peer, string $id, string $bytes, ?string $mode = null): bool
    {
        $peer = strtoupper(trim($peer));
        if (!isset($this->peers[$peer]) || $this->peers[$peer]['state'] !== 'running') {
            throw new RuntimeException('FBB receiver is unavailable.');
        }
        $dispatch = $this->peers[$peer]['dispatch'];
        $pending = $this->peers[$peer]['pending_claim'];
        if (isset($this->owners[$id]) && ($pending === null || $pending['id'] !== $id || $this->owners[$id] !== $peer)) {
            throw new RuntimeException('FBB frame already belongs to a child.');
        }
        if ($bytes === '' || !in_array($mode, [null, 'FA', 'FB', 'FC', 'MBL', 'MBL-IN'], true)
            || !$dispatch->canRegister($id)) throw new InvalidArgumentException('Invalid or unavailable FBB frame.');
        $payload = json_encode(['id'=>$id, 'bytes'=>base64_encode($bytes), 'reverse'=>$mode], JSON_UNESCAPED_SLASHES);
        if (!is_string($payload) || strlen($payload) > CM_FIDO_FBB_IPC_Codec::MAX_PAYLOAD_BYTES) {
            throw new InvalidArgumentException('FBB frame exceeds IPC limit.');
        }
        if ($this->claims !== null) {
            if ($pending !== null && ($pending['id'] !== $id || $pending['payload'] !== $payload)) {
                throw new RuntimeException('A different FBB frame claim is pending.');
            }
            if ($pending === null) {
                if (!$this->claims->requestClaim($peer, $this->peers[$peer]['session'], $id)) return false;
                $this->peers[$peer]['pending_claim'] = ['id'=>$id, 'payload'=>$payload, 'state'=>'waiting'];
                $this->owners[$id] = $peer;
                return false;
            }
            if ($pending['state'] !== 'ready') return false;
        }
        if (!$this->supervisor->enqueue($peer, 'frame_input', $payload)) return false;
        // These operations occur in one event-loop turn before supervisor tick.
        $dispatch->register($id);
        $this->owners[$id] = $peer;
        $this->peers[$peer]['pending_claim'] = null;
        return true;
    }

    /** Poll each child and dispatcher once; events contain no message payloads. */
    public function tick(float $now): array
    {
        $notices = [];
        if ($this->intents instanceof CM_FIDO_FBB_Async_Send_Intent_Store) $this->intents->tick($now);
        if ($this->claims !== null) {
            foreach (array_keys($this->peers) as $peer) {
                $entry = &$this->peers[$peer];
                if ($entry['state'] !== 'running' || ($entry['pending_claim']['state'] ?? '') !== 'waiting') { unset($entry); continue; }
                try {
                    $result = $this->claims->claimResult($peer, $entry['session'], $entry['pending_claim']['id']);
                    if ($result === true) $entry['pending_claim']['state'] = 'ready';
                    elseif ($result === false) {
                        unset($entry);
                        $this->fail($peer, 'claim_failed', $now, true);
                        $notices[] = ['event'=>'receiver_channel_failed','peer'=>$peer,'reason'=>'claim_failed'];
                        continue;
                    }
                } catch (Throwable $error) {
                    unset($entry);
                    $this->fail($peer, 'claim_failed', $now, true);
                    $notices[] = ['event'=>'receiver_channel_failed','peer'=>$peer,'reason'=>'claim_failed'];
                    continue;
                }
                unset($entry);
            }
        }
        foreach ($this->supervisor->tick($now) as $event) {
            $peer = (string) ($event['peer'] ?? '');
            if (!isset($this->peers[$peer]) || ($event['session'] ?? '') !== $this->peers[$peer]['session']) continue;
            $kind = (string) ($event['event'] ?? '');
            if ($kind === 'child_exited') {
                if ($this->peers[$peer]['state'] === 'running') $this->fail($peer, 'child_exited', $now, false);
                $notices[] = ['event'=>'receiver_child_exited', 'peer'=>$peer, 'reason'=>(string) ($event['reason'] ?? '')];
            } elseif ($kind === 'message' && $this->peers[$peer]['state'] === 'running') {
                try { $this->peers[$peer]['dispatch']->accept($event); }
                catch (Throwable $error) {
                    $this->fail($peer, 'dispatch_input_failed', $now, true);
                    $notices[] = ['event'=>'receiver_channel_failed', 'peer'=>$peer, 'reason'=>'dispatch_input_failed'];
                }
            } elseif (in_array($kind, ['protocol_error','transport_error','input_backpressure_error','read_error','write_error'], true)) {
                $this->fail($peer, $kind, $now, true);
                $notices[] = ['event'=>'receiver_channel_failed', 'peer'=>$peer, 'reason'=>$kind];
            }
        }
        foreach (array_keys($this->peers) as $peer) {
            if ($this->peers[$peer]['state'] !== 'running') continue;
            try { $this->peers[$peer]['dispatch']->pump(); }
            catch (Throwable $error) {
                $this->fail($peer, 'dispatch_failed', $now, true);
                $notices[] = ['event'=>'receiver_channel_failed', 'peer'=>$peer, 'reason'=>'dispatch_failed'];
            }
        }
        return $notices;
    }

    /** Stop sending new work and retain staged frames for later reconciliation. */
    public function stop(string $peer, float $now): void
    {
        $peer = strtoupper(trim($peer));
        if (!isset($this->peers[$peer])) return;
        $this->fail($peer, 'stopped', $now, true);
    }

    private function fail(string $peer, string $reason, float $now, bool $stop): void
    {
        if ($this->peers[$peer]['state'] !== 'running') return;
        if ($stop) $this->supervisor->stop($peer, $now);
        if ($this->intents instanceof CM_FIDO_FBB_Async_Send_Intent_Store) $this->intents->stopPeer($peer, $now);
        $this->peers[$peer]['state'] = 'stopping';
        $this->peers[$peer]['reason'] = $reason;
        $this->peers[$peer]['dispatch']->close();
    }

    /** Child reports are candidates only; they do not authorize spool deletion. */
    public function status(string $peer): array
    {
        $peer = strtoupper(trim($peer));
        if (!isset($this->peers[$peer])) throw new InvalidArgumentException('Unknown FBB receiver peer.');
        $entry = $this->peers[$peer];
        $outstanding = $entry['dispatch']->outstanding();
        if ($entry['pending_claim'] !== null) $outstanding[] = $entry['pending_claim']['id'];
        return ['peer'=>$peer, 'session'=>$entry['session'], 'state'=>$entry['state'], 'reason'=>$entry['reason'],
            'child_running'=>$this->supervisor->hasPeer($peer), 'outstanding'=>$outstanding,
            'reported_durable'=>$entry['dispatch']->readyForCleanup(), 'queued_events'=>$entry['dispatch']->queuedEvents()];
    }

    /** Acknowledge only IDs validated by the dispatcher's durable handoff. */
    public function cleaned(string $peer, string $id): void
    {
        $this->peers[$peer]['dispatch']->cleaned($id);
        unset($this->owners[$id]);
    }

    /** Release in-memory reservations only after the child is reaped; no files are removed. */
    public function retire(string $peer): array
    {
        $peer = strtoupper(trim($peer));
        if (!isset($this->peers[$peer]) || $this->peers[$peer]['state'] === 'running' || $this->supervisor->hasPeer($peer)) {
            throw new RuntimeException('FBB child must stop before retirement.');
        }
        $result = $this->status($peer);
        foreach ($result['outstanding'] as $id) unset($this->owners[$id]);
        unset($this->peers[$peer]);
        return $result;
    }
}



