<?php
declare(strict_types=1);

// Outside WordPress, only the standalone CLI worker/test may load this library.
if (!defined('ABSPATH')) {
    if (PHP_SAPI !== 'cli') {
        exit;
    }
}

require_once __DIR__ . '/class-cm-fido-radio-tcp.php';

/** KISS framing and modem commands for a TCP radio listener. */
final class CM_FIDO_KISS_TCP extends CM_FIDO_Radio_TCP
{
    private string $frame = '';
    private bool $inFrame = false;
    private bool $escaped = false;

    protected function onConnect(float $now): void
    {
        foreach ($this->channels as $channel => $port) {
            if (!empty($port['listen_only']) || empty($port['apply_kiss_settings'])) {
                continue;
            }
            $values = [
                1 => intdiv($port['txdelay'], 10),
                2 => $port['persist'],
                3 => intdiv($port['slottime'], 10),
                4 => intdiv($port['txtail'], 10),
                5 => $port['fulldup'],
            ];
            foreach ($values as $command => $value) {
                $this->queuePacket(self::packet($channel, $command, chr($value)), $now);
            }
        }
    }

    protected function encodeFrame(int $channel, string $frame): string
    {
        return self::packet($channel, 0, $frame);
    }

    private static function packet(int $channel, int $command, string $payload): string
    {
        $data = chr(($channel << 4) | $command) . $payload;
        return "\xC0" . strtr($data, ["\xC0" => "\xDB\xDC", "\xDB" => "\xDB\xDD"]) . "\xC0";
    }

    protected function decode(string $bytes, callable $receive): bool
    {
        $length = strlen($bytes);
        for ($i = 0; $i < $length; $i++) {
            $byte = $bytes[$i];
            if ($byte === "\xC0") {
                if ($this->inFrame && !$this->escaped && strlen($this->frame) > 1) {
                    $header = ord($this->frame[0]);
                    $channel = $header >> 4;
                    if (($header & 0x0F) === 0 && isset($this->channels[$channel])) {
                        $receive($this->channels[$channel]['portnum'], substr($this->frame, 1));
                    }
                }
                $this->inFrame = true;
                $this->escaped = false;
                $this->frame = '';
            } elseif ($this->inFrame) {
                if ($this->escaped) {
                    $this->escaped = false;
                    if ($byte === "\xDC") {
                        $this->frame .= "\xC0";
                    } elseif ($byte === "\xDD") {
                        $this->frame .= "\xDB";
                    } else {
                        $this->inFrame = false;
                    }
                } elseif ($byte === "\xDB") {
                    $this->escaped = true;
                } else {
                    $this->frame .= $byte;
                }
                if (strlen($this->frame) > 4096) {
                    $this->inFrame = false;
                    $this->frame = '';
                }
            }
        }
        return true;
    }

    protected function resetDecoder(): void
    {
        $this->inFrame = $this->escaped = false;
        $this->frame = '';
    }
}
