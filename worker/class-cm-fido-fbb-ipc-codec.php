<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    if (PHP_SAPI !== 'cli') {
        exit;
    }
}

/** An incoming framing violation; the channel must be replaced. */
final class CM_FIDO_FBB_IPC_Protocol_Error extends RuntimeException
{
}

/**
 * Bounded, ordered framing for one proposed parent/child FBB session.
 *
 * This codec does not open a socket, start a process, acknowledge a message,
 * or modify the FBB spool. A separate instance belongs to each side of one
 * peer/session channel. The caller must assign a fresh session ID on restart.
 */
final class CM_FIDO_FBB_IPC_Codec
{
    public const MAX_PAYLOAD_BYTES = 65536;
    public const MAX_LINE_BYTES = 90000;
    public const MAX_BUFFER_BYTES = 262144;
    private const MAX_SEQUENCE = 2147483647;

    private string $peer;
    private string $session;
    private string $buffer = '';
    private int $sendSequence = 1;
    private int $receiveSequence = 1;
    private bool $sendExhausted = false;
    private bool $receiveExhausted = false;
    private bool $inputEnded = false;
    private bool $failed = false;

    public function __construct(string $peer, string $session)
    {
        $peer = strtoupper(trim($peer));
        if (!preg_match('/\A[A-Z0-9]{1,6}(?:-[0-9]{1,2})?\z/D', $peer)
            || !preg_match('/\A[a-f0-9]{32}\z/D', $session)) {
            throw new InvalidArgumentException('Invalid FBB IPC channel identity.');
        }
        $this->peer = $peer;
        $this->session = $session;
    }

    /** Encode one event. The caller handles short writes and backpressure. */
    public function encode(string $type, string $payload): string
    {
        $frame = $this->tryEncode($type, $payload, self::MAX_LINE_BYTES + 1);
        if ($frame === null) {
            throw new RuntimeException('Could not encode FBB IPC event.');
        }
        return $frame;
    }

    /**
     * Return null without consuming a sequence when the output budget is full.
     */
    public function tryEncode(string $type, string $payload, int $budget): ?string
    {
        $this->assertHealthy();
        if ($this->sendExhausted) {
            throw new RuntimeException('FBB IPC send sequence exhausted.');
        }
        if (!self::validType($type) || strlen($payload) > self::MAX_PAYLOAD_BYTES) {
            throw new InvalidArgumentException('Invalid FBB IPC event.');
        }
        $frame = json_encode([
            'v' => 1,
            'peer' => $this->peer,
            'session' => $this->session,
            'seq' => $this->sendSequence,
            'type' => $type,
            'payload' => base64_encode($payload),
        ], JSON_UNESCAPED_SLASHES);
        if (!is_string($frame) || strlen($frame) > self::MAX_LINE_BYTES) {
            throw new RuntimeException('Could not encode FBB IPC event.');
        }
        if ($budget < strlen($frame) + 1) {
            return null;
        }
        if ($this->sendSequence === self::MAX_SEQUENCE) {
            $this->sendExhausted = true;
        } else {
            ++$this->sendSequence;
        }
        return $frame . "\n";
    }

    /**
     * Add bytes read from the local stream. Limit retained bytes even if
     * the producer does not send a delimiter or the consumer stops reading.
     */
    public function append(string $bytes): void
    {
        $this->assertHealthy();
        if ($this->inputEnded) {
            throw new RuntimeException('FBB IPC input is already closed.');
        }
        if (strlen($bytes) > self::MAX_BUFFER_BYTES - strlen($this->buffer)) {
            $this->fail('FBB IPC input buffer limit exceeded.');
        }
        $this->buffer .= $bytes;
    }

    /** Bytes retained in the bounded input buffer, for read-side backpressure. */
    public function bufferedBytes(): int
    {
        return strlen($this->buffer);
    }

    /**
     * Return one validated event, or null when a complete frame has not arrived.
     * Consume events one at a time so a later corrupt frame cannot hide earlier
     * events from the caller. A protocol error permanently closes this codec.
     *
     * @return array{seq: int, type: string, payload: string}|null
     */
    public function next(): ?array
    {
        $this->assertHealthy();
        $end = strpos($this->buffer, "\n");
        if ($end === false) {
            if (strlen($this->buffer) > self::MAX_LINE_BYTES) {
                $this->fail('FBB IPC frame limit exceeded.');
            }
            return null;
        }
        if ($end === 0 || $end > self::MAX_LINE_BYTES || $this->receiveExhausted) {
            $this->fail('Invalid FBB IPC frame length or sequence.');
        }
        $line = substr($this->buffer, 0, $end);
        $event = json_decode($line, true, 16);
        if (!is_array($event) || json_last_error() !== JSON_ERROR_NONE) {
            $this->fail('Invalid FBB IPC JSON.');
        }
        // Reject duplicate keys and alternate JSON representations so both
        // ends interpret exactly the same canonical envelope.
        if (json_encode($event, JSON_UNESCAPED_SLASHES) !== $line) {
            $this->fail('Noncanonical FBB IPC JSON.');
        }
        $keys = array_keys($event);
        sort($keys);
        if ($keys !== ['payload', 'peer', 'seq', 'session', 'type', 'v']
            || ($event['v'] ?? null) !== 1
            || ($event['peer'] ?? null) !== $this->peer
            || ($event['session'] ?? null) !== $this->session
            || !is_int($event['seq'] ?? null) || $event['seq'] !== $this->receiveSequence
            || !is_string($event['type'] ?? null) || !self::validType($event['type'])
            || !is_string($event['payload'] ?? null)) {
            $this->fail('Invalid FBB IPC envelope.');
        }
        $payload = base64_decode($event['payload'], true);
        if (!is_string($payload) || strlen($payload) > self::MAX_PAYLOAD_BYTES
            || base64_encode($payload) !== $event['payload']) {
            $this->fail('Invalid FBB IPC payload.');
        }
        $this->buffer = (string) substr($this->buffer, $end + 1);
        if ($this->receiveSequence === self::MAX_SEQUENCE) {
            $this->receiveExhausted = true;
        } else {
            ++$this->receiveSequence;
        }
        return ['seq' => $event['seq'], 'type' => $event['type'], 'payload' => $payload];
    }

    /**
     * Mark end of input only after next() has drained all complete events.
     * A truncated frame is a protocol error; outgoing events remain possible.
     */
    public function finishInput(): void
    {
        $this->assertHealthy();
        if ($this->buffer !== '') {
            $this->fail('FBB IPC input ended with unconsumed bytes.');
        }
        $this->inputEnded = true;
    }

    private static function validType(string $type): bool
    {
        return (bool) preg_match('/\A[a-z][a-z0-9_]{0,47}\z/D', $type);
    }

    private function assertHealthy(): void
    {
        if ($this->failed) {
            throw new CM_FIDO_FBB_IPC_Protocol_Error('FBB IPC codec is closed after a protocol error.');
        }
    }

    private function fail(string $message): void
    {
        $this->failed = true;
        $this->buffer = '';
        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal protocol exception, not HTML. Preserve the original failure for the CLI supervisor.
        throw new CM_FIDO_FBB_IPC_Protocol_Error($message);
    }
}
