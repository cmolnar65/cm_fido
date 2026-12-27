<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    defined('ABSPATH') || exit;
}

/** Single-file receive-only ZMODEM state machine, sharing the caller upload completion gate. */
final class CM_FIDO_Terminal_Zmodem_Upload
{
    private string $state = 'initial';
    private string $header = '';
    private string $data = '';
    private string $crc = '';
    private string $end = '';
    private string $out = '';
    private string $filename = '';
    private bool $escaped = false;
    private bool $hexTail = false;
    private bool $wide = false;
    private int $length = 0;
    private int $received = 0;
    private int $retries = 0;
    private int $cancels = 0;
    private int $finishBytes = 0;
    private float $deadline;
    private float $expires;
    private ?bool $success = null;
    private $stream;

    public function __construct(float $now, private int $maxBytes, private Closure $validateName)
    {
        $this->stream = fopen('php://temp/maxmemory:2097152', 'w+b');
        $this->deadline = $now + 10;
        $this->expires = $now + 600;
        if (!$this->stream || $maxBytes < 1) { $this->cancel(); return; }
        $this->out = self::hex(1, 0x41000400); // 1024-byte receive buffer; full duplex and escape controls.
    }

    public function result(): ?bool { return $this->success; }
    public function filename(): string { return $this->filename; }
    public function stream() { return $this->success === true && is_resource($this->stream) && rewind($this->stream) ? $this->stream : false; }
    public function archive(): string { $stream = $this->stream(); return $stream ? (string) stream_get_contents($stream, $this->maxBytes + 1) : ''; }
    public function output(): string { $out = $this->out; $this->out = ''; return $out; }
    public function close(): void
    {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Write and close the active ZMODEM stream before acknowledging progress.
        if (is_resource($this->stream)) { fclose($this->stream); }
        $this->stream = null;
        $this->success ??= false;
    }
    public function __destruct() { $this->close(); }
    public function cancel(): void
    {
        if ($this->success !== null) { return; }
        $this->out .= str_repeat("\x18", 8) . str_repeat("\x08", 8);
        $this->success = false;
        $this->close();
    }

    private static function crc16(string $bytes): string
    {
        $crc = 0;
        foreach (str_split($bytes) as $byte) {
            $crc ^= ord($byte) << 8;
            for ($i = 0; $i < 8; ++$i) { $crc = (($crc << 1) ^ (($crc & 0x8000) ? 0x1021 : 0)) & 0xffff; }
        }
        return pack('n', $crc);
    }
    private static function crcBytes(string $bytes, bool $wide): string
    {
        return $wide ? strrev(hash('crc32b', $bytes, true)) : self::crc16($bytes);
    }
    private static function hex(int $kind, int $value = 0): string
    {
        $header = chr($kind) . pack('V', $value);
        return "**\x18B" . bin2hex($header . self::crc16($header)) . "\r\x8a" . (in_array($kind, [3, 8], true) ? '' : "\x11");
    }
    private static function unescape(string $byte): ?string
    {
        return match ($byte) {
            'l' => "\x7f", 'm' => "\xff",
            default => (ord($byte) & 0x60) === 0x40 ? chr(ord($byte) ^ 0x40) : null,
        };
    }
    private function resetPacket(): void
    {
        $this->data = $this->crc = $this->end = '';
        $this->escaped = false;
    }
    private function retry(float $now): void
    {
        if (++$this->retries > 10) { $this->cancel(); return; }
        $this->header = '';
        $this->hexTail = false;
        $this->resetPacket();
        if ($this->state === 'finish') {
            $this->out .= self::hex(8);
        } elseif ($this->state === 'complete') {
            $this->out .= self::hex(1, 0x41000400);
        } elseif ($this->filename !== '') {
            $this->state = 'await_data';
            $this->out .= self::hex(9, $this->received);
        } else {
            $this->state = 'initial';
            $this->out .= self::hex(1, 0x41000400);
        }
        $this->deadline = $now + 10;
    }
    public function tick(float $now): void
    {
        if ($this->success !== null) { return; }
        if ($now >= $this->expires) { $this->cancel(); }
        elseif ($now >= $this->deadline) { $this->retry($now); }
    }

    public function input(string $byte, float $now): void
    {
        if ($this->success !== null) { return; }
        $this->cancels = $byte === "\x18" ? $this->cancels + 1 : 0;
        if ($this->cancels >= 5) { $this->cancel(); return; }
        if ($this->hexTail) {
            if ($byte === "\x8a" || $byte === "\n") { $this->hexTail = false; return; }
            if ($byte === "\r") { return; }
            $this->hexTail = false;
        }
        if (in_array($byte, ["\x11","\x13","\x91","\x93"], true)) { return; }
        if ($this->state === 'finish') {
            if ($byte === 'O') {
                if (++$this->finishBytes === 2) { $this->success = true; }
                return;
            }
            $this->finishBytes = 0;
        }
        if (in_array($this->state, ['metadata','payload','attention'], true)) {
            $this->subpacket($byte, $now);
        } else {
            $this->readHeader($byte, $now);
        }
    }

    private function readHeader(string $byte, float $now): void
    {
        if ($this->header === '' && $byte !== '*') { return; }
        $this->header .= $byte;
        $wire = ltrim($this->header, '*');
        if ($wire === '' && strlen($this->header) < 8) { return; }
        if (strlen($this->header) > 32 || $wire === '' || $wire[0] !== "\x18") { $this->header = $byte === '*' ? '*' : ''; return; }
        if (strlen($wire) < 2) { return; }
        $format = $wire[1]; $raw = substr($wire, 2);
        if ($format === 'B') {
            if (strlen($raw) < 14 && ($raw === '' || ctype_xdigit($raw))) { return; }
            $this->header = '';
            if (strlen($raw) !== 14 || !ctype_xdigit($raw)) { $this->retry($now); return; }
            $bytes = hex2bin($raw);
            $this->hexTail = true;
        } elseif ($format === 'A' || $format === 'C') {
            $bytes = '';
            for ($i = 0; $i < strlen($raw); ++$i) {
                $char = $raw[$i];
                if ($char === "\x18") {
                    if (++$i === strlen($raw)) { return; }
                    $char = self::unescape($raw[$i]);
                    if ($char === null) { $this->retry($now); return; }
                }
                $bytes .= $char;
            }
            if (strlen($bytes) < ($format === 'C' ? 9 : 7)) { return; }
            $this->header = '';
        } else { $this->header = ''; return; }
        $payload = substr($bytes, 0, 5);
        $this->wide = $format === 'C';
        if (!hash_equals(self::crcBytes($payload, $this->wide), substr($bytes, 5))) { $this->retry($now); return; }
        $this->deadline = $now + 10;
        $kind = ord($payload[0]);
        $value = unpack('V', substr($payload, 1))[1];
        if (in_array($kind, [7, 12, 16], true)) { $this->cancel(); return; }
        if ($kind === 0 && $this->state === 'initial') { $this->out .= self::hex(1, 0x41000400); }
        elseif ($kind === 2 && $this->state === 'initial') { $this->state = 'attention'; $this->resetPacket(); }
        elseif ($kind === 4 && $this->state === 'initial') {
            // No conversion, append, overwrite of a path, or resume is permitted; receiving a fresh binary stream.
            if (!in_array(($value >> 24) & 255, [0, 1], true)) { $this->cancel(); return; }
            $this->state = 'metadata'; $this->resetPacket();
        } elseif ($kind === 10 && $this->state === 'await_data' && $value === $this->received) {
            $this->state = 'payload'; $this->resetPacket();
        } elseif ($kind === 11 && $this->state === 'await_data' && $value === $this->received && $value === $this->length) {
            $this->state = 'complete'; $this->out .= self::hex(1, 0x41000400);
        } elseif ($kind === 11 && $this->state === 'complete' && $value === $this->received) {
            $this->out .= self::hex(1, 0x41000400);
        } elseif ($kind === 8 && in_array($this->state, ['complete','finish'], true)) {
            $this->state = 'finish'; $this->out .= self::hex(8);
        } elseif ($kind === 4 && $this->state === 'complete') { $this->cancel(); }
        else { $this->retry($now); }
    }

    private function subpacket(string $byte, float $now): void
    {
        if ($this->escaped) {
            $this->escaped = false;
            if ($this->end === '' && in_array($byte, ['h','i','j','k'], true)) { $this->end = $byte; return; }
            $byte = self::unescape($byte);
            if ($byte === null) { $this->retry($now); return; }
        } elseif ($byte === "\x18") { $this->escaped = true; return; }
        if ($this->end === '') {
            $this->data .= $byte;
            if (strlen($this->data) > 8192) { $this->cancel(); }
            return;
        }
        $this->crc .= $byte;
        if (strlen($this->crc) < ($this->wide ? 4 : 2)) { return; }
        if (!hash_equals(self::crcBytes($this->data . $this->end, $this->wide), $this->crc)) { $this->retry($now); return; }
        $data = $this->data; $end = $this->end;
        $this->resetPacket();
        $this->deadline = $now + 10;
        $this->retries = 0;
        if ($this->state === 'attention') {
            if ($end !== 'k') { $this->cancel(); return; }
            // Never execute sender-provided attention strings.
            $this->state = 'initial'; $this->out .= self::hex(3, 1);
        } elseif ($this->state === 'metadata') {
            [$name,$metadata] = array_pad(explode("\0", $data, 2), 2, '');
            if ($end !== 'k' || !($this->validateName)($name) || !preg_match('/^([1-9][0-9]{0,8})(?:[ \x00]|$)/D', $metadata, $match)
                || (int) $match[1] > $this->maxBytes) { $this->cancel(); return; }
            $this->filename = $name; $this->length = (int) $match[1];
            $this->state = 'await_data'; $this->out .= self::hex(9);
        } else {
            if (strlen($data) > $this->length - $this->received || !is_resource($this->stream)
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Write and close the active ZMODEM stream before acknowledging progress.
                || fwrite($this->stream, $data) !== strlen($data)) { $this->cancel(); return; }
            $this->received += strlen($data);
            if ($end === 'j' || $end === 'k') { $this->out .= self::hex(3, $this->received); }
            if ($end === 'h' || $end === 'k') { $this->state = 'await_data'; }
        }
    }
}
