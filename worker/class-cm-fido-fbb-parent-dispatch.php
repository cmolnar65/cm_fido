<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    defined('ABSPATH') || exit;
}
require_once __DIR__ . '/class-cm-fido-fbb-frame-handoff.php';
require_once __DIR__ . '/class-cm-fido-fbb-send-intent-store.php';
require_once __DIR__ . '/class-cm-fido-fbb-event.php';

/** Ordered, bounded child-event dispatch for a single peer/session. */
final class CM_FIDO_FBB_Parent_Dispatch
{
    public const MAX_EVENTS = 64;
    public const MAX_BYTES = 262144;
    public const EVENTS_PER_PUMP = 16;
    private string $peer;
    private string $session;
    private CM_FIDO_FBB_Frame_Handoff $handoff;
    private $send;
    private CM_FIDO_FBB_Send_Intent_Store|CM_FIDO_FBB_Async_Send_Intent_Store|null $intents;
    private array $events = [];
    private int $eventBytes = 0;
    private int $nextSequence = 1;
    private bool $sequenceExhausted = false;
    private bool $failed = false;
    private bool $closed = false;

    /**
     * $send(peer, bytes) returns true only after accepting ALL bytes, or false
     * without accepting any. An exception means the outcome is unknown.
     */
    public function __construct(string $peer, string $session, callable $send,
        CM_FIDO_FBB_Send_Intent_Store|CM_FIDO_FBB_Async_Send_Intent_Store|null $intents = null, private ?Closure $control = null)
    {
        $this->peer = strtoupper(trim($peer));
        $this->session = $session;
        $this->handoff = new CM_FIDO_FBB_Frame_Handoff($this->peer, $session);
        $this->send = $send;
        $this->intents = $intents;
    }

    public function canRegister(string $id): bool { return !$this->failed && !$this->closed && $this->handoff->canRegister($id); }
    public function register(string $id): void
    {
        if (!$this->canRegister($id)) throw new RuntimeException('Cannot register FBB parent frame.');
        $this->handoff->register($id);
    }

    /** Validate each supervisor message in sequence before dispatch. */
    public function accept(array $event): void
    {
        if ($this->failed || $this->closed) throw new RuntimeException('FBB parent channel is closed.');
        $payload = $event['payload'] ?? null;
        $type = $event['type'] ?? null;
        if (($event['event'] ?? null) !== 'message' || ($event['peer'] ?? null) !== $this->peer
            || ($event['session'] ?? null) !== $this->session || !is_int($event['seq'] ?? null)
            || $this->sequenceExhausted || $event['seq'] !== $this->nextSequence
            || (!in_array($type, ['send_application', 'frame_durable'], true)
                && ($this->control === null || !in_array($type, ['frame_done', 'pickup', 'receiver_log', 'receiver_ready', 'discard_failed_frames'], true)))
            || !is_string($payload) || $payload === '' || strlen($payload) > 65536
            || ($type === 'frame_durable' && strlen($payload) > 8192)
            || count($this->events) >= self::MAX_EVENTS || $this->eventBytes + strlen($payload) > self::MAX_BYTES) {
            $this->failed = true;
            throw new RuntimeException('Invalid or excessive FBB child event.');
        }
        if ($this->nextSequence === 2147483647) $this->sequenceExhausted = true;
        else ++$this->nextSequence;
        // Recovery diagnostics may arrive in the same batch as child exit.
        // Report them without pumping queued sends or durable frame reports.
        if ($type === 'receiver_log' && CM_FIDO_FBB_Event::receiverFailure($payload) !== null) {
            ($this->control)($this->peer, $type, $payload);
            return;
        }
        // Do not trust caller-supplied private bookkeeping fields.
        $this->events[] = ['event'=>'message', 'peer'=>$this->peer, 'session'=>$this->session,
            'seq'=>$event['seq'], 'type'=>$type, 'payload'=>$payload];
        $this->eventBytes += strlen($payload);
    }

    /** Retry a blocked send only when false guarantees no bytes were accepted. */
    public function pump(): int
    {
        if ($this->failed || $this->closed) throw new RuntimeException('FBB parent channel is closed.');
        $processed = 0;
        try {
            while ($processed < self::EVENTS_PER_PUMP && $this->events !== []) {
                $event = $this->events[0];
                if ($event['type'] === 'send_application') {
                    if ($this->intents !== null && empty($event['_intent_recorded'])) {
                        if ($this->intents instanceof CM_FIDO_FBB_Async_Send_Intent_Store) {
                            if (empty($event['_intent_requested'])) {
                                if (!$this->intents->request($this->peer, $this->session, $event['seq'], $this->handoff->outstanding())) break;
                                $this->events[0]['_intent_requested'] = true;
                            }
                            $prepared = $this->intents->result($this->peer, $this->session, $event['seq']);
                            if ($prepared === null) break;
                            if (!$prepared) throw new RuntimeException('FBB asynchronous intent failed.');
                        } else {
                            $this->intents->begin($this->peer, $this->session, $event['seq'], $this->handoff->outstanding());
                        }
                        $this->events[0]['_intent_recorded'] = true;
                    }
                    $accepted = ($this->send)($this->peer, $event['payload']);
                    if (!is_bool($accepted)) throw new RuntimeException('Invalid FBB send outcome.');
                    if (!$accepted) break;
                } elseif ($event['type'] === 'frame_durable') {
                    $this->handoff->acceptDurable($event);
                } else {
                    ($this->control)($this->peer, $event['type'], $event['payload']);
                }
                $this->eventBytes -= strlen($event['payload']);
                array_shift($this->events);
                ++$processed;
            }
        } catch (Throwable $error) {
            $this->failed = true;
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal protocol exception, not HTML. Preserve the original failure for the CLI supervisor.
            throw new RuntimeException('FBB parent dispatch failed; send outcome may be unknown.', 0, $error);
        }
        return $processed;
    }

    public function readyForCleanup(): array { return $this->handoff->readyForCleanup(); }
    public function outstanding(): array { return $this->handoff->outstanding(); }
    public function cleaned(string $id): void { $this->handoff->cleaned($id); }
    public function queuedEvents(): int { return count($this->events); }
    public function queuedBytes(): int { return $this->eventBytes; }
    public function failed(): bool { return $this->failed; }
    /** Never retry a queued send after closing: its outcome may be unknown. */
    public function close(): void { $this->closed = true; $this->handoff->close(); }
}


