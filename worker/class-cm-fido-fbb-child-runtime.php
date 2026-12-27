<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    defined('ABSPATH') || exit;
}

require_once __DIR__ . '/class-cm-fido-fbb-ipc-codec.php';
require_once __DIR__ . '/class-cm-fido-fbb-child-frame-handler.php';

/** Bounded stream adapter for one child; the caller owns actual pipe I/O. */
final class CM_FIDO_FBB_Child_Runtime
{
    public const MAX_OUTPUT_BYTES = 262144;
    public const EVENTS_PER_PUMP = 16;
    private CM_FIDO_FBB_IPC_Codec $codec;
    private CM_FIDO_FBB_Child_Frame_Handler $handler;
    private string $peer;
    private string $session;
    private string $output = '';
    private bool $inputEnded = false;
    private bool $inputFinished = false;
    private bool $failed = false;
    private $nextTransmission;
    private $transmissionQueued;

    public function __construct(string $peer, string $session, callable $receive,
        ?callable $nextTransmission = null, ?callable $transmissionQueued = null)
    {
        if (($nextTransmission === null) !== ($transmissionQueued === null)) {
            throw new InvalidArgumentException('Both FBB transmission callbacks are required.');
        }
        $this->peer = strtoupper(trim($peer));
        $this->session = $session;
        $this->codec = new CM_FIDO_FBB_IPC_Codec($this->peer, $session);
        $this->handler = new CM_FIDO_FBB_Child_Frame_Handler($this->peer, $session, $receive);
        $this->nextTransmission = $nextTransmission;
        $this->transmissionQueued = $transmissionQueued;
    }

    /** Caller must honor availableInput() before reading from its pipe. */
    public function append(string $bytes): void
    {
        $this->healthy();
        if ($this->inputEnded || strlen($bytes) > $this->availableInput()) {
            $this->failed = true;
            throw new RuntimeException('Invalid FBB child input.');
        }
        try { $this->codec->append($bytes); }
        catch (Throwable $error) { $this->failed = true; throw $error; }
    }

    public function availableInput(): int
    {
        if ($this->failed || $this->inputEnded) return 0;
        return CM_FIDO_FBB_IPC_Codec::MAX_BUFFER_BYTES - $this->codec->bufferedBytes();
    }

    /** Call at EOF, then pump until finished; truncated input fails closed. */
    public function endInput(): void
    {
        $this->healthy();
        $this->inputEnded = true;
    }

    /** Process at most 16 messages; never wait for pipe I/O. */
    public function pump(): int
    {
        $this->healthy();
        try {
            for ($i = 0; $i < self::EVENTS_PER_PUMP; ++$i) {
                if (!$this->drainReplies()) return $i;
                $message = $this->codec->next();
                if ($message === null) {
                    if ($this->inputEnded && !$this->inputFinished) {
                        $this->codec->finishInput();
                        $this->inputFinished = true;
                    }
                    return $i;
                }
                $this->handler->handle(['event' => 'message', 'peer' => $this->peer, 'session' => $this->session] + $message);
            }
            $this->drainReplies();
            return self::EVENTS_PER_PUMP;
        } catch (Throwable $error) {
            $this->failed = true;
            throw $error;
        }
    }

    private function drainReplies(): bool
    {
        if ($this->nextTransmission !== null) {
            while (($bytes = ($this->nextTransmission)()) !== null) {
                if (!is_string($bytes) || $bytes === '' || strlen($bytes) > CM_FIDO_FBB_IPC_Codec::MAX_PAYLOAD_BYTES) {
                    throw new RuntimeException('Invalid FBB receiver transmission.');
                }
                $frame = $this->codec->tryEncode('send_application', $bytes, self::MAX_OUTPUT_BYTES - strlen($this->output));
                if ($frame === null) return false;
                $this->output .= $frame;
                ($this->transmissionQueued)();
            }
        }
        while (($reply = $this->handler->nextReply()) !== null) {
            $frame = $this->codec->tryEncode($reply['type'], $reply['payload'], self::MAX_OUTPUT_BYTES - strlen($this->output));
            if ($frame === null) return false;
            $this->output .= $frame;
            $this->handler->replyQueued();
        }
        return true;
    }

    /** Short writes must consume only the number of bytes actually written. */
    public function output(int $limit): string
    {
        if ($limit < 1) throw new InvalidArgumentException('Invalid FBB child output limit.');
        return substr($this->output, 0, $limit);
    }
    public function consumeOutput(int $bytes): void
    {
        if ($bytes < 0 || $bytes > strlen($this->output)) throw new InvalidArgumentException('Invalid FBB child write length.');
        $this->output = (string) substr($this->output, $bytes);
    }
    public function finished(): bool
    {
        return !$this->failed && $this->inputFinished && $this->output === '' && $this->handler->nextReply() === null
            && ($this->nextTransmission === null || ($this->nextTransmission)() === null);
    }
    public function pending(): array { return $this->handler->pending(); }
    private function healthy(): void
    {
        if ($this->failed) throw new RuntimeException('FBB child runtime failed.');
    }
}

