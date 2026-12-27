<?php
declare(strict_types=1);

// Outside WordPress, only the standalone CLI worker/test may load this library.
if (!defined('ABSPATH')) {
    if (PHP_SAPI !== 'cli') {
        exit;
    }
}

/** Nonblocking, single-file sender. The caller owns transport, authorization and the completion action. */
final class CM_FIDO_Terminal_Download
{
    private const ACK = "\x06";
    private const NAK = "\x15";
    private const CRC_REQUEST = 'C';
    private const CAN = "\x18";
    private const ZRQINIT = 0;
    private const ZRINIT = 1;
    private const ZACK = 3;
    private const ZFILE = 4;
    private const ZSKIP = 5;
    private const ZNAK = 6;
    private const ZABORT = 7;
    private const ZFIN = 8;
    private const ZRPOS = 9;
    private const ZDATA = 10;
    private const ZEOF = 11;
    private const ZFERR = 12;
    private const ZCRC = 13;
    private const ZCAN = 16;
    private const ZCRCW = 'k';

    private string $state;
    private string $out = '';
    private string $last = '';
    private string $header = '';
    private int $offset = 0;
    private int $next = 0;
    private int $furthest = 0;
    private int $sequence = 1;
    private int $blockSize = 1024;
    private int $cancelBytes = 0;
    private int $retries = 0;
    private int $recoveries = 0;
    private float $deadline;
    private ?bool $result = null;
    private bool $batchNextReady = false;

    /**
     * Takes ownership of an authorized, seekable file stream at offset zero.
     * Length is the exact number of bytes offered to the client.
     *
     * @param resource $stream
     */
    public function __construct(
        private string $protocol,
        private string $filename,
        private $stream,
        private int $length,
        float $now,
        private ?Closure $nextFile = null,
        private ?Closure $fileConfirmed = null
    ) {
        if (!in_array($protocol, ['ymodem', 'zmodem'], true)
            || !preg_match('/^[a-z0-9][a-z0-9_.-]{0,95}$/iD', $filename)
            || $length < 0 || $length > 0x7fffffff
            || !is_resource($stream) || empty(stream_get_meta_data($stream)['seekable'])) {
            throw new InvalidArgumentException('Invalid terminal download source.');
        }
        $this->deadline = $now + 60;
        $this->state = $protocol === 'ymodem' ? 'y_start' : 'z_start';
        if ($protocol === 'zmodem') {
            $this->out = $this->last = self::zHex(self::ZRQINIT);
        }
    }

    /** Consume a byte after transport decoding. */
    public function input(string $byte, float $now): void
    {
        if ($this->result !== null) {
            return;
        }
        $this->cancelBytes = $byte === self::CAN ? $this->cancelBytes + 1 : 0;
        if ($this->cancelBytes >= ($this->protocol === 'ymodem' ? 2 : 5)) {
            $this->cancel();
            return;
        }
        if ($this->protocol === 'ymodem') {
            $this->ymodem($byte, $now);
        } else {
            $this->zmodem($byte, $now);
        }
    }

    public function tick(float $now): void
    {
        if ($this->result === null && $now >= $this->deadline) {
            $this->retry($now);
        }
    }

    public function output(): string
    {
        $bytes = $this->out;
        $this->out = '';
        return $bytes;
    }

    /** Null while active, true only after protocol completion. */
    public function result(): ?bool
    {
        return $this->result;
    }

    public function cancel(): void
    {
        if ($this->result === null) {
            $this->out = str_repeat(self::CAN, 8) . str_repeat("\x08", 8);
            $this->finish(false);
        }
    }

    private function finish(bool $success): void
    {
        $this->result = $success;
        $this->close();
    }

    public function close(): void
    {
        if (is_resource($this->stream)) {
            fclose($this->stream); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Use PHP stream operations for the binary terminal transfer.
        }
        $this->stream = null;
    }

    public function __destruct()
    {
        $this->close();
    }

    private function send(string $state, string $bytes, float $now): void
    {
        $this->state = $state;
        $this->last = $bytes;
        $this->out .= $bytes;
        $this->deadline = $now + 10;
        $this->retries = 0;
    }

    private function retry(float $now): void
    {
        if ($this->last === '' || ++$this->retries > 8) {
            $this->cancel();
            return;
        }
        if ($this->out === '') {
            $this->out = $this->last;
        }
        $this->deadline = $now + 10;
    }

    private function chunk(int $length): ?string
    {
        if (fseek($this->stream, $this->offset) !== 0) {
            $this->cancel();
            return null;
        }
        $bytes = fread($this->stream, $length); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Use PHP stream operations for the binary terminal transfer.
        if ($bytes === false || strlen($bytes) !== $length) {
            $this->cancel();
            return null;
        }
        return $bytes;
    }

    private function metadata(): string
    {
        return $this->filename . "\0" . $this->length . "\0";
    }

    private static function crc16(string $bytes): string
    {
        // CRC-16/XMODEM, initial value zero.
        $crc = 0;
        foreach (str_split($bytes) as $byte) {
            $crc ^= ord($byte) << 8;
            for ($bit = 0; $bit < 8; $bit++) {
                $crc = (($crc << 1) ^ (($crc & 0x8000) ? 0x1021 : 0)) & 0xffff;
            }
        }
        return pack('n', $crc);
    }

    private static function yBlock(int $sequence, string $data, int $size): string
    {
        $data = str_pad($data, $size, "\0");
        return ($size === 128 ? "\x01" : "\x02") . chr($sequence) . chr($sequence ^ 255)
            . $data . self::crc16($data);
    }

    private function yData(float $now): void
    {
        if ($this->offset === $this->length) {
            $this->send('y_eot', "\x04", $now);
            return;
        }
        $remaining = $this->length - $this->offset;
        $size = $remaining <= 128 ? 128 : 1024;
        $data = $this->chunk(min($size, $remaining));
        if ($data !== null) {
            $this->next = $this->offset + strlen($data);
            $this->send('y_data', self::yBlock($this->sequence, $data, $size), $now);
        }
    }

    /** Per-file acknowledgment in a batch; never advance on skips, errors or cancellation. */
    private function advanceBatch(): ?bool
    {
        if ($this->nextFile === null) {
            return null;
        }
        $this->close();
        if ($this->fileConfirmed === null || !($this->fileConfirmed)()) {
            $this->cancel();
            return false;
        }
        $file = ($this->nextFile)();
        if ($file === null) {
            return null;
        }
        if (!is_array($file) || !is_resource($file['stream'] ?? null)
            || !is_string($file['filename'] ?? null) || !preg_match('/^[a-z0-9][a-z0-9_.-]{0,95}$/iD', $file['filename'])
            || !is_int($file['length'] ?? null) || $file['length'] < 0 || $file['length'] > 0x7fffffff
            || empty(stream_get_meta_data($file['stream'])['seekable'])) {
            if (is_array($file) && is_resource($file['stream'] ?? null)) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Release the active terminal transfer stream on completion or cancellation.
                fclose($file['stream']);
            }
            $this->cancel();
            return false;
        }
        $this->stream = $file['stream'];
        $this->filename = $file['filename'];
        $this->length = $file['length'];
        $this->offset = $this->next = $this->furthest = $this->recoveries = 0;
        $this->sequence = 1;
        return true;
    }

    private function ymodem(string $byte, float $now): void
    {
        if ($this->state === 'y_start' && $byte === self::CRC_REQUEST) {
            $this->send('y_meta', self::yBlock(0, $this->metadata(), 128), $now);
        } elseif ($this->state === 'y_meta' && $byte === self::ACK) {
            // Keep block zero available in case the receiver repeats its handshake.
            $this->state = 'y_begin';
            $this->deadline = $now + 10;
        } elseif ($this->state === 'y_begin' && $byte === self::CRC_REQUEST) {
            $this->yData($now);
        } elseif ($this->state === 'y_data' && $byte === self::ACK) {
            $this->offset = $this->next;
            $this->sequence = ($this->sequence + 1) & 255;
            $this->yData($now);
        } elseif ($this->state === 'y_eot' && $byte === self::ACK) {
            $next = $this->advanceBatch();
            if ($next === false) {
                return;
            }
            $this->batchNextReady = $next === true;
            $this->state = 'y_end';
            $this->deadline = $now + 10;
        } elseif ($this->state === 'y_end' && $byte === self::CRC_REQUEST) {
            if ($this->batchNextReady) {
                $this->batchNextReady = false;
                $this->send('y_meta', self::yBlock(0, $this->metadata(), 128), $now);
            } else {
                $this->send('y_final', self::yBlock(0, '', 128), $now);
            }
        } elseif ($this->state === 'y_final' && $byte === self::ACK) {
            $this->finish(true);
        } elseif ($byte === self::NAK && $this->state !== 'y_start') {
            $this->retry($now);
        }
    }

    private static function zHex(int $type, int $value = 0): string
    {
        $header = chr($type) . pack('V', $value);
        return "**\x18B" . bin2hex($header . self::crc16($header)) . "\r\x8a"
            . (in_array($type, [self::ZFIN, self::ZACK], true) ? '' : "\x11");
    }

    private static function zEscape(string $bytes): string
    {
        $result = '';
        foreach (str_split($bytes) as $byte) {
            $value = ord($byte);
            $result .= match ($value) {
                0x7f => "\x18l",
                0xff => "\x18m",
                default => ($value & 0x60) === 0 ? self::CAN . chr($value ^ 0x40) : $byte,
            };
        }
        return $result;
    }

    private static function zBinary(int $type, int $value): string
    {
        $header = chr($type) . pack('V', $value);
        return "*\x18A" . self::zEscape($header . self::crc16($header));
    }

    private static function zSubpacket(string $data): string
    {
        return self::zEscape($data) . self::CAN . self::ZCRCW
            . self::zEscape(self::crc16($data . self::ZCRCW)) . "\x11";
    }

    /**
     * Receivers usually send hex headers. Also accept CRC-16 and CRC-32 binary headers.
     * Only the small header under construction is buffered.
     */
    private function zHeader(string $byte): ?string
    {
        if ($byte === "\x11" || $byte === "\x13" || $byte === "\x91" || $byte === "\x93") {
            return null;
        }
        if ($this->header === '' && $byte !== '*') {
            return null;
        }
        $this->header .= $byte;
        $wire = ltrim($this->header, '*');
        if ($wire === '' && strlen($this->header) < 8) {
            return null;
        }
        if (strlen($this->header) > 32 || ($wire !== '' && $wire[0] !== self::CAN)) {
            $this->header = $byte === '*' ? '*' : '';
            return null;
        }
        if (strlen($wire) < 2) {
            return null;
        }
        $format = $wire[1];
        $raw = substr($wire, 2);
        if ($format === 'B') {
            if (strlen($raw) < 14 && ($raw === '' || ctype_xdigit($raw))) {
                return null;
            }
            $this->header = '';
            if (strlen($raw) !== 14 || !ctype_xdigit($raw)) {
                return null;
            }
            $bytes = hex2bin($raw);
        } elseif ($format === 'A' || $format === 'C') {
            $bytes = '';
            for ($i = 0, $n = strlen($raw); $i < $n; $i++) {
                $char = $raw[$i];
                if ($char === self::CAN) {
                    if (++$i === $n) {
                        return null;
                    }
                    $char = match ($raw[$i]) {
                        'l' => "\x7f",
                        'm' => "\xff",
                        default => chr(ord($raw[$i]) ^ 0x40),
                    };
                }
                $bytes .= $char;
            }
            if (strlen($bytes) < ($format === 'C' ? 9 : 7)) {
                return null;
            }
            $this->header = '';
        } else {
            $this->header = $byte === '*' ? '*' : '';
            return null;
        }
        $payload = substr($bytes, 0, 5);
        $crc = $format === 'C' ? strrev(hash('crc32b', $payload, true)) : self::crc16($payload);
        return substr($bytes, 5) === $crc ? $payload : null;
    }

    private function zData(float $now): void
    {
        if ($this->offset === $this->length) {
            $this->send('z_eof', self::zBinary(self::ZEOF, $this->length), $now);
            return;
        }
        $data = $this->chunk(min($this->blockSize, $this->length - $this->offset));
        if ($data !== null) {
            $this->next = $this->offset + strlen($data);
            $this->furthest = max($this->furthest, $this->next);
            $this->send('z_data', self::zBinary(self::ZDATA, $this->offset) . self::zSubpacket($data), $now);
        }
    }

    private function zmodem(string $byte, float $now): void
    {
        $frame = $this->zHeader($byte);
        if ($frame === null) {
            return;
        }
        $type = ord($frame[0]);
        $value = unpack('V', substr($frame, 1))[1];
        if (in_array($type, [self::ZSKIP, self::ZABORT, self::ZFERR, self::ZCAN], true)) {
            $this->cancel();
        } elseif ($this->state === 'z_start' && $type === self::ZRINIT) {
            $buffer = $value & 0xffff;
            $this->blockSize = $buffer > 0 ? min(1024, $buffer) : 1024;
            // ZCBIN in ZF0 and ZMCLOB in ZF1. A new transfer starts at byte zero.
            $this->send('z_file', self::zBinary(self::ZFILE, 0x01040000) . self::zSubpacket($this->metadata()), $now);
        } elseif ($this->state === 'z_file' && $type === self::ZCRC) {
            // An existing destination file is not evidence of a completed transfer.
            $this->cancel();
        } elseif (in_array($this->state, ['z_file', 'z_data', 'z_eof'], true) && $type === self::ZRPOS) {
            if ($value > $this->furthest || ++$this->recoveries > 16) {
                $this->cancel();
            } else {
                $this->offset = $value;
                $this->zData($now);
            }
        } elseif ($this->state === 'z_data' && $type === self::ZACK && $value === $this->next) {
            $this->offset = $this->next;
            $this->zData($now);
        } elseif ($this->state === 'z_eof' && $type === self::ZRINIT) {
            $next = $this->advanceBatch();
            if ($next === false) {
                return;
            }
            if ($next === true) {
                $buffer = $value & 0xffff;
                $this->blockSize = $buffer > 0 ? min(1024, $buffer) : 1024;
                $this->send('z_file', self::zBinary(self::ZFILE, 0x01040000) . self::zSubpacket($this->metadata()), $now);
            } else {
                $this->send('z_finish', self::zHex(self::ZFIN), $now);
            }
        } elseif ($this->state === 'z_finish' && $type === self::ZFIN) {
            $this->out .= 'OO';
            $this->finish(true);
        } elseif ($type === self::ZNAK) {
            $this->retry($now);
        }
    }
}
