<?php
declare(strict_types=1);

if (!defined('ABSPATH') && PHP_SAPI !== 'cli') {
    exit;
}

/** Parent-side bookkeeping for staged frames handed to one FBB child session. */
final class CM_FIDO_FBB_Frame_Handoff
{
    public const MAX_PENDING = 256;
    public const MAX_SESSION_FRAMES = 4096;
    private string $peer;
    private string $session;
    /** @var array<string, bool> False until the child reports a durable outcome. */
    private array $frames = [];
    /** IDs cannot be reused within this session, including after cleanup. */
    private array $seen = [];
    private bool $closed = false;

    public function __construct(string $peer, string $session)
    {
        $peer = strtoupper(trim($peer));
        if (!preg_match('/\A[A-Z0-9]{1,6}(?:-[0-9]{1,2})?\z/D', $peer)
            || !preg_match('/\A[a-f0-9]{32}\z/D', $session)) {
            throw new InvalidArgumentException('Invalid FBB handoff identity.');
        }
        $this->peer = $peer;
        $this->session = $session;
    }

    /** Register only after the supervisor accepts the event, in the same event-loop turn. */
    public function register(string $queueId): void
    {
        if (!$this->canRegister($queueId)) {
            throw new RuntimeException('Cannot register FBB staged frame.');
        }
        $this->frames[$queueId] = false;
        $this->seen[$queueId] = true;
    }

    /**
     * Validate an entire supervisor message before accepting any IDs.
     * A child may report several earlier frames after persisting its state.
     * This records a claim only: the caller still owns spool cleanup.
     */
    public function acceptDurable(array $event): array
    {
        if ($this->closed || ($event['event'] ?? null) !== 'message'
            || ($event['peer'] ?? null) !== $this->peer || ($event['session'] ?? null) !== $this->session
            || ($event['type'] ?? null) !== 'frame_durable' || !is_string($event['payload'] ?? null)) {
            throw new RuntimeException('Invalid FBB durable frame event.');
        }
        $payload = $event['payload'];
        if (strlen($payload) > 8192) {
            throw new RuntimeException('FBB durable frame event exceeds limit.');
        }
        $ids = json_decode($payload, false, 3);
        if (!is_array($ids) || $ids === [] || count($ids) > self::MAX_PENDING) {
            throw new RuntimeException('Invalid FBB durable frame list.');
        }
        $seen = [];
        foreach ($ids as $id) {
            if (!is_string($id) || !self::validId($id) || isset($seen[$id])
                || !array_key_exists($id, $this->frames) || $this->frames[$id]) {
                throw new RuntimeException('Unknown or repeated FBB durable frame.');
            }
            $seen[$id] = true;
        }
        foreach ($ids as $id) $this->frames[$id] = true;
        return $ids;
    }

    /** Call only after the parent has successfully removed this spool record. */
    public function cleaned(string $queueId): void
    {
        if (!array_key_exists($queueId, $this->frames) || !$this->frames[$queueId]) {
            throw new RuntimeException('FBB frame is not ready for cleanup.');
        }
        unset($this->frames[$queueId]);
    }

    /** The IDs remain recoverable in the spool until parent cleanup succeeds. */
    public function outstanding(): array { return array_keys($this->frames); }
    public function readyForCleanup(): array { return array_keys(array_filter($this->frames)); }
    public function hasCapacity(): bool
    {
        return !$this->closed && count($this->frames) < self::MAX_PENDING
            && count($this->seen) < self::MAX_SESSION_FRAMES;
    }
    /** Check before enqueue; register immediately after a successful enqueue. */
    public function canRegister(string $queueId): bool
    {
        return $this->hasCapacity() && self::validId($queueId) && !isset($this->seen[$queueId]);
    }
    /** Prevent late child replies from changing the handoff after channel failure. */
    public function close(): void { $this->closed = true; }

    private static function validId(string $id): bool
    {
        return (bool) preg_match('/\A[0-9]{14}-[a-f0-9]{16}\z/D', $id);
    }
}
