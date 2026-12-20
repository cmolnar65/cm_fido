<?php
declare(strict_types=1);

// Outside WordPress, only the standalone CLI worker/test may load this library.
if (!defined('ABSPATH')) {
    if (PHP_SAPI !== 'cli') {
        exit;
    }
}

require_once __DIR__ . '/class-cm-fido-radio-tcp.php';

/** AGWPE raw frame interface used by LinBPQ's BPQtoAGW driver. */
final class CM_FIDO_AGW_TCP extends CM_FIDO_Radio_TCP
{
    private const HEADER_LENGTH = 36;
    private const MAX_RAW_PAYLOAD = 4096;
    private const MAX_MESSAGE_PAYLOAD = 65536;

    private string $input = '';

    protected function onConnect(float $now): void
    {
        $this->queuePacket(self::packet(0, 'k', ''), $now);
    }

    protected function encodeFrame(int $channel, string $frame): string
    {
        return self::packet($channel, 'K', "\x00" . $frame);
    }

    private static function packet(int $channel, string $kind, string $payload): string
    {
        return pack('Cxxxax23Vx4', $channel, $kind, strlen($payload)) . $payload;
    }

    protected function decode(string $bytes, callable $receive): bool
    {
        $this->input .= $bytes;
        while (strlen($this->input) >= self::HEADER_LENGTH) {
            $header = unpack('Cchannel/x3/akind/x23/Vlength', $this->input);
            $raw = $header['kind'] === 'K';
            $length = $header['length'];
            if ($length < 0 || $length > ($raw ? self::MAX_RAW_PAYLOAD : self::MAX_MESSAGE_PAYLOAD)) {
                return false;
            }

            $messageLength = self::HEADER_LENGTH + $length;
            if (strlen($this->input) < $messageLength) {
                break;
            }

            $port = $this->channels[$header['channel']] ?? null;
            $frame = $raw && $length >= 16 && $port !== null
                ? substr($this->input, self::HEADER_LENGTH + 1, $length - 1)
                : null;
            $this->input = substr($this->input, $messageLength);
            if ($frame !== null) {
                $receive($port['portnum'], $frame);
            }
        }
        return true;
    }

    protected function resetDecoder(): void
    {
        $this->input = '';
    }
}
