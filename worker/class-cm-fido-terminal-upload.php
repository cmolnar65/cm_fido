<?php
declare(strict_types=1);

if (!defined('ABSPATH') && PHP_SAPI !== 'cli') {
    exit;
}

/** Single-file YMODEM CRC receiver for bounded REP uploads. No filesystem paths are accepted. */
final class CM_FIDO_Terminal_Upload
{
    private string $state = 'metadata';
    private string $frame = '';
    private string $out = 'C';
    private string $archive = '';
    private int $length = 0;
    private int $sequence = 1;
    private int $retries = 0;
    private int $cancels = 0;
    private float $deadline;
    private float $expires;
    private ?bool $success = null;

    public function __construct(float $now)
    {
        $this->deadline = $now + 10;
        $this->expires = $now + 600;
    }

    public function result(): ?bool { return $this->success; }

    public function archive(): string { return $this->success === true ? $this->archive : ''; }

    public function output(): string
    {
        $output = $this->out;
        $this->out = '';
        return $output;
    }

    public function close(): void
    {
        $this->archive = $this->frame = $this->out = '';
        $this->success ??= false;
    }

    public function cancel(): void
    {
        $this->success = false;
        $this->archive = $this->frame = '';
        $this->out .= "\x18\x18";
    }

    private function retry(float $now): void
    {
        $this->frame = '';
        if (++$this->retries > 10) {
            $this->cancel();
            return;
        }
        $this->deadline = $now + 10;
        $this->out .= in_array($this->state, ['metadata', 'trailer'], true) ? 'C' : "\x15";
    }

    public function tick(float $now): void
    {
        if ($this->success !== null) {
            return;
        }
        if ($now >= $this->expires) {
            $this->cancel();
        } elseif ($now >= $this->deadline) {
            $this->retry($now);
        }
    }

    public function input(string $byte, float $now): void
    {
        if ($this->success !== null) {
            return;
        }
        if ($this->frame === '') {
            if ($byte === "\x18") {
                if (++$this->cancels >= 2) {
                    $this->cancel();
                }
                return;
            }
            $this->cancels = 0;
            if ($byte === "\x04") {
                if ($this->state === 'data' && strlen($this->archive) === $this->length) {
                    $this->state = 'end';
                    $this->out .= "\x15";
                } elseif ($this->state === 'end' || $this->state === 'trailer') {
                    $this->state = 'trailer';
                    $this->out .= "\x06C";
                } else {
                    $this->cancel();
                }
                $this->deadline = $now + 10;
                $this->retries = 0;
                return;
            }
            if (!in_array($byte, ["\x01", "\x02"], true)) {
                return;
            }
        }
        $this->frame .= $byte;
        $size = $this->frame[0] === "\x01" ? 128 : 1024;
        if (strlen($this->frame) < $size + 5) {
            return;
        }
        $frame = $this->frame;
        $this->frame = '';
        $sequence = ord($frame[1]);
        $data = substr($frame, 3, $size);
        if (($sequence ^ ord($frame[2])) !== 255 || !hash_equals(self::crc16($data), substr($frame, -2))) {
            $this->retry($now);
            return;
        }
        $this->deadline = $now + 10;
        if ($this->state === 'metadata') {
            [$name, $metadata] = array_pad(explode("\0", $data, 2), 2, '');
            if ($sequence !== 0 || !preg_match('/^[A-Za-z0-9_.-]{1,64}\.rep$/iD', $name)
                || !preg_match('/^([1-9][0-9]{0,6})(?:[ \x00]|$)/D', $metadata, $match)
                || (int) $match[1] > CM_FIDO_QWK_Codec::MAX_BYTES) {
                $this->cancel();
                return;
            }
            $this->length = (int) $match[1];
            $this->state = 'data';
            $this->out .= "\x06C";
        } elseif ($this->state === 'data') {
            if ($sequence === (($this->sequence + 255) & 255)) {
                // Re-ACK the last accepted frame without appending it twice.
                $this->out .= $sequence === 0 && $this->sequence === 1 && $this->archive === '' ? "\x06C" : "\x06";
            } elseif ($sequence !== $this->sequence || strlen($this->archive) >= $this->length) {
                $this->retry($now);
                return;
            } else {
                $this->archive .= substr($data, 0, $this->length - strlen($this->archive));
                $this->sequence = ($this->sequence + 1) & 255;
                $this->out .= "\x06";
            }
        } elseif ($this->state === 'trailer' && $sequence === 0 && $data[0] === "\0") {
            $this->out .= "\x06";
            $this->success = true;
        } else {
            // Reject additional files and incomplete batches.
            $this->cancel();
            return;
        }
        $this->retries = 0;
    }

    private static function crc16(string $bytes): string
    {
        $crc = 0;
        foreach (str_split($bytes) as $byte) {
            $crc ^= ord($byte) << 8;
            for ($bit = 0; $bit < 8; $bit++) {
                $crc = (($crc << 1) ^ (($crc & 0x8000) ? 0x1021 : 0)) & 0xffff;
            }
        }
        return pack('n', $crc);
    }
}
