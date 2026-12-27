<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    defined('ABSPATH') || exit;
}

/** Child-side validation and durable-ID replies for one FBB frame stream. */
final class CM_FIDO_FBB_Child_Frame_Handler
{
    public const MAX_PENDING = 256;
    public const MAX_SESSION_FRAMES = 4096;
    /** A batch of 200 IDs always fits the parent handoff's 8192-byte limit. */
    public const MAX_ACK_IDS = 200;
    private string $peer;
    private string $session;
    private $receive;
    private array $pending = [];
    private array $seen = [];
    private array $outbox = [];
    private bool $failed = false;

    /**
     * $receive gets (peer, bytes, queue ID, reverse mode) and returns the IDs
     * whose state it has durably saved. An exception fails this channel.
     */
    public function __construct(string $peer, string $session, callable $receive)
    {
        $peer = strtoupper(trim($peer));
        if (!preg_match('/\A[A-Z0-9]{1,6}(?:-[0-9]{1,2})?\z/D', $peer)
            || !preg_match('/\A[a-f0-9]{32}\z/D', $session)) {
            throw new InvalidArgumentException('Invalid FBB child frame identity.');
        }
        $this->peer = $peer;
        $this->session = $session;
        $this->receive = $receive;
    }

    /**
     * Accept one identity-checked decoded supervisor event. Returned messages
     * stay in the outbox until replyQueued() confirms each successful enqueue.
     */
    public function handle(array $event): array
    {
        if ($this->failed) throw new RuntimeException('FBB child frame channel failed.');
        if ($this->outbox !== []) throw new LogicException('FBB child replies are backpressured.');
        try {
            return $this->process($event);
        } catch (Throwable $error) {
            $this->failed = true;
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal protocol exception, not HTML. Preserve the original failure for the CLI supervisor.
            throw new RuntimeException('FBB child frame processing failed.', 0, $error);
        }
    }

    private function process(array $event): array
    {
        if (($event['event'] ?? null) !== 'message' || ($event['peer'] ?? null) !== $this->peer
            || ($event['session'] ?? null) !== $this->session || ($event['type'] ?? null) !== 'frame_input'
            || !is_string($event['payload'] ?? null) || strlen($event['payload']) > 65536) {
            throw new RuntimeException('Invalid frame input event.');
        }
        $data = json_decode($event['payload'], true, 3);
        if (!is_array($data) || count($data) !== 3 || !array_key_exists('id', $data)
            || !array_key_exists('bytes', $data) || !array_key_exists('reverse', $data)
            || !is_string($data['id']) || !preg_match('/\A[0-9]{14}-[a-f0-9]{16}\z/D', $data['id'])
            || !is_string($data['bytes']) || !in_array($data['reverse'], [null, 'FA', 'FB', 'FC', 'MBL', 'MBL-IN'], true)) {
            throw new RuntimeException('Invalid frame input payload.');
        }
        if (json_encode($data, JSON_UNESCAPED_SLASHES) !== $event['payload']) {
            throw new RuntimeException('Noncanonical frame input payload.');
        }
        $id = $data['id'];
        $bytes = base64_decode($data['bytes'], true);
        if (!is_string($bytes) || $bytes === '' || base64_encode($bytes) !== $data['bytes']
            || isset($this->seen[$id]) || count($this->pending) >= self::MAX_PENDING
            || count($this->seen) >= self::MAX_SESSION_FRAMES) {
            throw new RuntimeException('Invalid or excess staged frame.');
        }
        $this->seen[$id] = true;
        $this->pending[$id] = true;
        $safe = ($this->receive)($this->peer, $bytes, $id, $data['reverse']);
        if (!is_array($safe) || count($safe) > self::MAX_PENDING) {
            throw new RuntimeException('Invalid durable frame result.');
        }
        $seen = [];
        foreach ($safe as $safeId) {
            if (!is_string($safeId) || !isset($this->pending[$safeId]) || isset($seen[$safeId])) {
                throw new RuntimeException('Unknown or repeated durable frame.');
            }
            $seen[$safeId] = true;
        }
        $messages = [];
        foreach (array_chunk(array_values($safe), self::MAX_ACK_IDS) as $batch) {
            $payload = json_encode($batch, JSON_UNESCAPED_SLASHES);
            if (!is_string($payload) || strlen($payload) > 8192) {
                throw new RuntimeException('Cannot encode durable frame result.');
            }
            $messages[] = ['type' => 'frame_durable', 'payload' => $payload];
        }
        foreach ($safe as $safeId) unset($this->pending[$safeId]);
        $this->outbox = $messages;
        return $messages;
    }

    /** IDs remain in the parent's spool until its cleanup succeeds. */
    public function pending(): array { return array_keys($this->pending); }
    public function failed(): bool { return $this->failed; }
    public function nextReply(): ?array { return $this->outbox[0] ?? null; }
    /** Call only after the IPC output queue accepts nextReply(). */
    public function replyQueued(): void
    {
        if ($this->outbox === []) throw new LogicException('No FBB child reply is pending.');
        array_shift($this->outbox);
    }
}
