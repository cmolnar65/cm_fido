<?php
declare(strict_types=1);

// Outside WordPress, only the standalone CLI worker/test may load this library.
if (!defined('ABSPATH')) {
    if (PHP_SAPI !== 'cli') {
        exit;
    }
}

/** Nonblocking WebSocket transport for the Port 2 terminal multiplexer. */
final class CM_FIDO_Web_Terminal_Connection
{
    private const MAX_MESSAGE = 4096;
    private const MAX_OUTPUT = 65536;

    private array $station;
    private string $input = '';
    private string $output = '';
    private ?string $fragment = null;
    private string $cookie = '';
    private int $user = 0;
    private bool $upgraded = false;
    private bool $closing = false;
    private int $deadline;
    private int $lastWrite;
    private int $nextPing = 0;
    private int $pongDeadline = 0;
    private int $nextAuth = 0;
    private bool $gameLaunch = false;
    private string $inputMode = '';
    private ?CM_FIDO_Packet_Terminal_Session $session = null;

    public function __construct(array $station, int $now)
    {
        $this->station = $station;
        $this->deadline = $now + 10;
        $this->lastWrite = $now;
    }

    public function session(): ?CM_FIDO_Packet_Terminal_Session
    {
        return $this->closing ? null : $this->session;
    }

    public function wantsRead(): bool
    {
        return !$this->closing;
    }

    public function wantsWrite(): bool
    {
        return $this->output !== '';
    }

    public function finished(int $now): bool
    {
        return $this->closing && ($this->output === '' || $now >= $this->deadline);
    }

    public function end(): void
    {
        if ($this->session !== null) {
            $this->session->end();
            $this->session = null;
        }
        $this->cookie = '';
    }

    public function tick(int $now): void
    {
        if ($this->closing) {
            return;
        }
        if ($this->output !== '' && $now - $this->lastWrite >= 30) {
            $this->output = '';
            $this->close(1001, 'Connection stalled', $now);
            $this->output = '';
            return;
        }
        if ($this->session === null) {
            if ($now >= $this->deadline) {
                $this->close(1008, 'Session authorization timed out', $now);
            }
            return;
        }
        if ($now >= $this->nextAuth) {
            if (CM_FIDO_Web_Terminal::sessionUser($this->cookie) !== $this->user) {
                $this->close(1008, 'Sign in again', $now);
                return;
            }
            $this->nextAuth = $now + 30;
        }
        if ($this->session->idleExpired($now, CM_FIDO_TELNET_IDLE_SECONDS)
            || ($this->pongDeadline !== 0 && $now >= $this->pongDeadline)) {
            $this->close(1001, 'Connection timed out', $now);
            return;
        }
        if ($now >= $this->nextPing && $this->pongDeadline === 0) {
            $this->queue(0x9, 'cm-fido', $now);
            $this->pongDeadline = $now + 30;
            $this->nextPing = $now + 20;
        }
        $this->session->tick();
        // A dedicated game connection ends with the door, before any Node prompt is sent.
        if ($this->gameLaunch && !$this->session->browserDoorActive()) {
            $this->queue(0x1, 'door-off', $now);
            $this->close(1000, 'Game ended', $now);
            return;
        }
        $inputMode = $this->session->secretInput() ? 'secret' : ($this->session->browserDoorMode() ?: $this->session->browserReaderMode());
        if ($inputMode !== $this->inputMode) {
            $signal = match ($inputMode) {
                'secret' => 'secret-on',
                'door' => 'door-on',
                'door-general' => 'door-general-on',
                'list' => 'reader-list',
                'detail' => 'reader-detail',
                default => $this->inputMode==='secret' ? 'secret-off' : (str_starts_with($this->inputMode, 'door') ? 'door-off' : 'reader-off'),
            };
            $this->inputMode = $inputMode;
            $this->queue(0x1, $signal, $now);
            if ($this->closing) {
                return;
            }
        }
        if ($this->session->output !== '') {
            $bytes = $this->session->output;
            $this->session->output = '';
            foreach (str_split($bytes, 4096) as $chunk) {
                $this->queue(0x2, $chunk, $now);
                if ($this->closing) {
                    return;
                }
            }
        }
        if ($this->session->closing) {
            $this->close(1000, 'Session ended', $now);
        }
    }

    public function writeTo($socket, int $now): void
    {
        if ($this->output === '') {
            return;
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Preserve partial writes to the nonblocking WebSocket stream.
        $sent = @fwrite($socket, substr($this->output, 0, 8192));
        if ($sent === false) {
            $this->abort($now);
        } elseif ($sent > 0) {
            $this->lastWrite = $now;
            $this->output = substr($this->output, $sent);
        }
    }

    public function abort(int $now): void
    {
        $this->close(1001, '', $now);
        $this->output = '';
    }

    public function receive(string $bytes, int $now): void
    {
        $this->input .= $bytes;
        if (!$this->upgraded) {
            $end = strpos($this->input, "\r\n\r\n");
            if (($end === false && strlen($this->input) >= 16384) || ($end !== false && $end >= 16384)) {
                $this->reject($now);
                return;
            }
            if ($end === false) {
                return;
            }
            $request = substr($this->input, 0, $end);
            $this->input = substr($this->input, $end + 4);
            if (!$this->upgrade($request, $now)) {
                $this->reject($now);
                return;
            }
        }
        while (!$this->closing && $this->readFrame($now)) {
            // A single TCP read can contain several WebSocket frames.
        }
    }

    private function upgrade(string $request, int $now): bool
    {
        $lines = explode("\r\n", $request);
        $path = (string) wp_parse_url(CM_FIDO_Web_Terminal::socketUrl(), PHP_URL_PATH);
        if ($path === '' || array_shift($lines) !== 'GET ' . $path . ' HTTP/1.1') {
            return false;
        }
        $headers = [];
        foreach ($lines as $line) {
            if (!preg_match('/^([a-z0-9-]+):[ \t]*([^\r\n]*)$/iD', $line, $match)) {
                return false;
            }
            $name = strtolower($match[1]);
            if (isset($headers[$name]) && $name !== 'cookie') {
                return false;
            }
            $headers[$name] = isset($headers[$name]) ? $headers[$name] . '; ' . trim($match[2]) : trim($match[2]);
        }
        $origin = CM_FIDO_Web_Terminal::origin();
        $key = $headers['sec-websocket-key'] ?? '';
        $decoded = base64_decode($key, true);
        if ($origin === '' || !hash_equals($origin, $headers['origin'] ?? '')
            || strcasecmp($headers['upgrade'] ?? '', 'websocket') !== 0
            || !in_array('upgrade', array_map('trim', explode(',', strtolower($headers['connection'] ?? ''))), true)
            || ($headers['sec-websocket-version'] ?? '') !== '13'
            || $decoded === false || strlen($decoded) !== 16 || base64_encode($decoded) !== $key) {
            return false;
        }
        foreach (explode(';', $headers['cookie'] ?? '') as $item) {
            [$name, $value] = array_pad(explode('=', trim($item), 2), 2, '');
            if ($name === LOGGED_IN_COOKIE) {
                if ($this->cookie !== '') {
                    return false;
                }
                $this->cookie = rawurldecode($value);
            }
        }
        if ($this->cookie === '' || strlen($this->cookie) > 1024) {
            return false;
        }
        $accept = base64_encode(sha1($key . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));
        $this->upgraded = true;
        $this->lastWrite = $now;
        $this->deadline = $now + 10;
        $this->output = "HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Accept: $accept\r\n\r\n";
        return true;
    }

    private function reject(int $now): void
    {
        $this->close(1008, '', $now);
        $this->lastWrite = $now;
        $this->output = "HTTP/1.1 403 Forbidden\r\nConnection: close\r\nContent-Length: 0\r\n\r\n";
    }

    private function readFrame(int $now): bool
    {
        if (strlen($this->input) < 2) {
            return false;
        }
        $first = ord($this->input[0]);
        $second = ord($this->input[1]);
        $opcode = $first & 15;
        $final = ($first & 128) !== 0;
        $length = $second & 127;
        $offset = 2;
        if (($first & 0x70) !== 0 || ($second & 128) === 0
            || !in_array($opcode, [0, 1, 8, 9, 10], true)
            || ($opcode >= 8 && (!$final || $length > 125))) {
            $this->close(1002, 'Invalid frame', $now);
            return false;
        }
        if ($length === 127) {
            $this->close(1009, 'Input too large', $now);
            return false;
        }
        if ($length === 126) {
            if (strlen($this->input) < 4) {
                return false;
            }
            $length = unpack('n', substr($this->input, 2, 2))[1];
            $offset = 4;
            if ($length < 126 || $length > self::MAX_MESSAGE) {
                $this->close($length < 126 ? 1002 : 1009, 'Invalid input length', $now);
                return false;
            }
        }
        $size = $offset + 4 + $length;
        if (strlen($this->input) < $size) {
            return false;
        }
        $mask = substr($this->input, $offset, 4);
        $payload = substr($this->input, $offset + 4, $length) ^ str_repeat($mask, (int) ceil($length / 4));
        $this->input = substr($this->input, $size);
        if ($opcode === 8) {
            $this->close($length === 1 ? 1002 : 1000, '', $now);
        } elseif ($opcode === 9) {
            $this->queue(0xA, $payload, $now);
        } elseif ($opcode === 10) {
            if ($payload === 'cm-fido') {
                $this->pongDeadline = 0;
            }
        } else {
            $this->text($opcode, $final, $payload, $now);
        }
        return true;
    }

    private function text(int $opcode, bool $final, string $payload, int $now): void
    {
        if (($opcode === 0) !== ($this->fragment !== null)) {
            $this->close(1002, 'Invalid continuation', $now);
            return;
        }
        $message = ($this->fragment ?? '') . $payload;
        if (strlen($message) > self::MAX_MESSAGE) {
            $this->close(1009, 'Input too large', $now);
            return;
        }
        if (!$final) {
            $this->fragment = $message;
            return;
        }
        $this->fragment = null;
        if (!preg_match('//u', $message)) {
            $this->close(1007, 'Invalid input', $now);
            return;
        }
        if ($this->session === null) {
            $this->user = CM_FIDO_Web_Terminal::useTicket($message, $this->cookie, $door);
            if ($this->user === 0) {
                $this->close(1008, 'Web terminal sign-in expired or refused', $now);
                return;
            }
            $this->session = new CM_FIDO_Packet_Terminal_Session($this->station, false, '', false, false, '', $this->user, 'web');
            if ($door !== '') {
                $this->session->startBrowserDoor($door);
                $this->gameLaunch = $this->session->browserDoorActive();
            }
            $this->queue(0x1, 'ready', $now);
            $this->nextAuth = $now + 30;
            $this->nextPing = $now + 20;
            return;
        }
        if (!$this->session->closing) {
            $this->session->receive($message);
        }
    }

    private function queue(int $opcode, string $bytes, int $now): void
    {
        $length = strlen($bytes);
        if (strlen($this->output) + $length + 4 > self::MAX_OUTPUT) {
            $this->end();
            $this->closing = true;
            $this->deadline = $now;
            $this->output = '';
            return;
        }
        if ($this->output === '') {
            $this->lastWrite = $now;
        }
        $this->output .= chr(0x80 | $opcode) . ($length < 126 ? chr($length) : "\x7e" . pack('n', $length)) . $bytes;
    }

    private function close(int $code, string $reason, int $now): void
    {
        if ($this->closing) {
            return;
        }
        $this->end();
        $this->closing = true;
        $this->deadline = $now + 3;
        if ($this->upgraded) {
            $this->queue(0x8, pack('n', $code) . $reason, $now);
        }
    }
}
