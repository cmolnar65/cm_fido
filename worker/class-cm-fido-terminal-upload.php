<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    defined('ABSPATH') || exit;
}

/** Single-file YMODEM CRC receiver for bounded REP or caller file uploads. No filesystem paths are accepted. */
final class CM_FIDO_Terminal_Upload
{
    private string $state = 'metadata';
    private string $frame = '';
    private string $out = 'C';
    private $stream = null;
    private string $filename = '';
    private int $received = 0;
    private int $maxBytes;
    private ?Closure $validateName;
    private int $length = 0;
    private int $sequence = 1;
    private int $retries = 0;
    private int $cancels = 0;
    private float $deadline;
    private float $expires;
    private ?bool $success = null;

    public function __construct(float $now, ?int $maxBytes = null, ?Closure $validateName = null)
    {
        $this->maxBytes = $maxBytes ?? CM_FIDO_QWK_Codec::MAX_BYTES;
        $this->validateName = $validateName;
        $this->deadline = $now + 10;
        $this->expires = $now + 600;
        // Spill larger uploads to a process-private temporary stream instead of RAM.
        $this->stream = fopen('php://temp/maxmemory:2097152', 'w+b');
        if (!$this->stream || $this->maxBytes < 1) {
            $this->cancel();
        }
    }

    public function result(): ?bool { return $this->success; }

    public function filename(): string { return $this->filename; }

    /** Borrow the completed stream until close(); callers never receive a filesystem path. */
    public function stream()
    {
        return $this->success === true && is_resource($this->stream) && rewind($this->stream) ? $this->stream : false;
    }

    public function archive(): string
    {
        $stream = $this->stream();
        return $stream ? (string) stream_get_contents($stream, $this->maxBytes + 1) : '';
    }

    public function output(): string
    {
        $output = $this->out;
        $this->out = '';
        return $output;
    }

    public function close(): void
    {
        if (is_resource($this->stream)) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Use the live upload stream for bounded chunks and immediate transfer acknowledgements.
            fclose($this->stream);
        }
        $this->stream = null;
        $this->frame = $this->out = '';
        $this->success ??= false;
    }

    public function cancel(): void
    {
        $this->success = false;
        if (is_resource($this->stream)) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Use the live upload stream for bounded chunks and immediate transfer acknowledgements.
            fclose($this->stream);
        }
        $this->stream = null;
        $this->frame = '';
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
                if ($this->state === 'data' && $this->received === $this->length) {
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
            $validName = $this->validateName ? ($this->validateName)($name) : preg_match('/^[A-Za-z0-9_.-]{1,64}\.rep$/iD', $name);
            if ($sequence !== 0 || !$validName
                || !preg_match('/^([1-9][0-9]{0,8})(?:[ \x00]|$)/D', $metadata, $match)
                || (int) $match[1] > $this->maxBytes) {
                $this->cancel();
                return;
            }
            $this->filename = $name;
            $this->length = (int) $match[1];
            $this->state = 'data';
            $this->out .= "\x06C";
        } elseif ($this->state === 'data') {
            if ($sequence === (($this->sequence + 255) & 255)) {
                // Re-ACK the last accepted frame without appending it twice.
                $this->out .= $sequence === 0 && $this->sequence === 1 && $this->received === 0 ? "\x06C" : "\x06";
            } elseif ($sequence !== $this->sequence || $this->received >= $this->length) {
                $this->retry($now);
                return;
            } else {
                $chunk = substr($data, 0, $this->length - $this->received);
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Use the live upload stream for bounded chunks and immediate transfer acknowledgements.
                if (!is_resource($this->stream) || fwrite($this->stream, $chunk) !== strlen($chunk)) {
                    $this->cancel();
                    return;
                }
                $this->received += strlen($chunk);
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

    public function __destruct() { $this->close(); }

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
