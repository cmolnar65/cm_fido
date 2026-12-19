<?php
declare(strict_types=1);

defined('ABSPATH') || exit;

require_once __DIR__ . '/../includes/class-cm-fido-radio-archive.php';

/** Receive-only JS8Net WebSocket connection for the radio-port worker. */
final class CM_FIDO_JS8Net_Port
{
    private const MAX_MESSAGE = 262144;
    private CM_FIDO_Radio_Archive $archive;
    private $socket = null;
    private string $buffer = '';
    private ?string $upgradeKey = null;
    private ?string $fragment = null;
    private float $retryAt = 0;
    private float $handshakeDeadline = 0;
    private float $lastRead = 0;
    private bool $enabled = true;
    private ?string $stationCall = null;
    private bool $rigOnline = false;
    private ?string $lastDecode = null;
    private string $generation;
    private int $sequence = 0;
    private array $events = [];

    public function __construct(private array $port)
    {
        $this->archive = new CM_FIDO_Radio_Archive((int) ($port['portnum'] ?? 0), 'js8net', $port);
        $this->archive->event('EVENT', 'worker.start', time());
        $this->generation = bin2hex(random_bytes(12));
    }

    public function checkSettings(array $saved, float $now): void
    {
        $this->enabled = ($saved['driver'] ?? '') === 'js8net' && !empty($saved['enabled'])
            && ($saved['host'] ?? null) === $this->port['host'] && ($saved['tcpport'] ?? null) === $this->port['tcpport'];
        $this->archive->configure($this->enabled ? $saved : [], (int) $now, $this->stationCall ?? '');
        if (!$this->enabled && is_resource($this->socket)) {
            $this->disconnect($now);
        }
    }

    public function tick(float $now): void
    {
        if (!$this->enabled) {
            return;
        }
        if (!is_resource($this->socket)) {
            if ($now >= $this->retryAt) {
                $this->connect($now);
            }
            return;
        }

        $bytes = @fread($this->socket, 8192); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Read the WebSocket.
        if ($bytes === false || feof($this->socket)) {
            $this->disconnect($now);
            return;
        }
        if ($bytes !== '') {
            $this->lastRead = $now;
            $this->buffer .= $bytes;
        }
        if (($this->stationCall === null && $now >= $this->handshakeDeadline) || $now - $this->lastRead > 60) {
            $this->disconnect($now);
            return;
        }
        if ($this->upgradeKey !== null && !$this->upgrade($now)) {
            return;
        }
        while (is_resource($this->socket) && $this->readFrame($now)) {
            // Drain complete frames from this read.
        }
    }

    private function connect(float $now): void
    {
        $this->retryAt = $now + 5;
        $host = $this->port['host'];
        $endpoint = (str_contains($host, ':') ? '[' . $host . ']' : $host) . ':' . $this->port['tcpport'];
        $this->socket = @stream_socket_client('tcp://' . $endpoint, $errno, $error, 0.25);
        if (!is_resource($this->socket)) {
            return;
        }
        stream_set_blocking($this->socket, false);
        $this->upgradeKey = base64_encode(random_bytes(16));
        $this->lastRead = $now;
        $this->handshakeDeadline = $now + 5;
        $request = "GET /ws HTTP/1.1\r\nHost: " . $endpoint . "\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n"
            . "Sec-WebSocket-Version: 13\r\nSec-WebSocket-Key: " . $this->upgradeKey . "\r\n\r\n";
        $this->write($request, $now);
    }

    private function upgrade(float $now): bool
    {
        $end = strpos($this->buffer, "\r\n\r\n");
        if (($end === false && strlen($this->buffer) > 8192) || ($end !== false && $end > 8192)) {
            $this->disconnect($now);
            return false;
        }
        if ($end === false) {
            return false;
        }
        $lines = explode("\r\n", substr($this->buffer, 0, $end));
        $status = array_shift($lines);
        $headers = [];
        foreach ($lines as $line) {
            $parts = explode(':', $line, 2);
            if (count($parts) === 2) {
                $headers[strtolower(trim($parts[0]))] = trim($parts[1]);
            }
        }
        $expected = base64_encode(sha1($this->upgradeKey . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));
        if (!preg_match('/^HTTP\/1\.1 101(?: |$)/', $status)
            || strtolower($headers['upgrade'] ?? '') !== 'websocket'
            || !in_array('upgrade', array_map('trim', explode(',', strtolower($headers['connection'] ?? ''))), true)
            || ($headers['sec-websocket-accept'] ?? '') !== $expected) {
            $this->disconnect($now);
            return false;
        }
        $this->buffer = substr($this->buffer, $end + 4);
        $this->upgradeKey = null;
        return true;
    }

    private function readFrame(float $now): bool
    {
        if (strlen($this->buffer) < 2) {
            return false;
        }
        $first = ord($this->buffer[0]);
        $second = ord($this->buffer[1]);
        $opcode = $first & 15;
        $final = (bool) ($first & 128);
        $length = $second & 127;
        if (($first & 112) || ($second & 128) || !in_array($opcode, [0, 1, 8, 9, 10], true)
            || ($opcode >= 8 && (!$final || $length > 125))) {
            $this->disconnect($now);
            return false;
        }
        $header = match ($length) {126 => 4, 127 => 10, default => 2};
        if (strlen($this->buffer) < $header) {
            return false;
        }
        if ($header === 4) {
            $length = unpack('n', substr($this->buffer, 2, 2))[1];
        } elseif ($header === 10) {
            $length = substr($this->buffer, 2, 4) === "\0\0\0\0"
                ? unpack('N', substr($this->buffer, 6, 4))[1] : self::MAX_MESSAGE + 1;
        }
        if ($length > self::MAX_MESSAGE || ($opcode === 0 && strlen($this->fragment ?? '') + $length > self::MAX_MESSAGE)) {
            $this->disconnect($now);
            return false;
        }
        if (strlen($this->buffer) < $header + $length) {
            return false;
        }
        $payload = substr($this->buffer, $header, $length);
        $this->buffer = substr($this->buffer, $header + $length);
        if ($opcode === 8 || ($opcode === 0 && $this->fragment === null) || ($opcode === 1 && $this->fragment !== null)) {
            $this->disconnect($now);
            return false;
        }
        if ($opcode === 9) {
            $mask = random_bytes(4);
            $this->write("\x8a" . chr(128 | $length) . $mask . ($payload ^ str_repeat($mask, (int) ceil($length / 4))), $now);
        } elseif ($opcode < 8) {
            $message = ($this->fragment ?? '') . $payload;
            $this->fragment = $final ? null : $message;
            if ($final) {
                $this->receive($message, $now);
            }
        }
        return true;
    }

    private function receive(string $message, float $now): void
    {
        $event = json_decode($message, true, 16);
        if (!is_array($event)) {
            return;
        }
        $type = $event['type'] ?? '';
        if ($type === 'hello' && $this->stationCall === null && is_string($event['callsign'] ?? null)) {
            $this->stationCall = preg_match('/^[A-Z0-9\/-]{1,24}$/iD', $event['callsign']) ? strtoupper($event['callsign']) : '';
            $this->rigOnline = ($event['rig']['online'] ?? false) === true;
            $this->archive->event('EVENT', 'api.connected', (int) $now, ['local' => $this->stationCall]);
        } elseif ($this->stationCall !== null && $type === 'rig_state') {
            $online = ($event['online'] ?? false) === true;
            if ($online !== $this->rigOnline) {
                $this->archive->event('EVENT', 'rig.state', (int) $now, ['local' => $this->stationCall, 'status' => $online ? 'online' : 'offline']);
            }
            $this->rigOnline = $online;
        } elseif ($this->stationCall !== null && $type === 'decoded') {
            // The currently supported JS8Net API exposes only a frame observation to this integration.
            $this->archive->event('RX', 'decoded', (int) $now, ['local' => $this->stationCall, 'mode' => 'JS8',
                'status' => 'api_frame_observed'], true);
            $this->lastDecode = gmdate('c', (int) $now);
            $this->events[] = ['seq' => ++$this->sequence, 'time' => (int) $now, 'js8' => 'Frame received'];
            if (count($this->events) > 100) {
                array_shift($this->events);
            }
        }
    }

    private function write(string $bytes, float $now): void
    {
        if (@fwrite($this->socket, $bytes) !== strlen($bytes)) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Write to the WebSocket.
            $this->disconnect($now);
        }
    }

    private function disconnect(float $now): void
    {
        $this->archive->event('EVENT', 'api.disconnected', (int) $now, ['local' => $this->stationCall ?? '']);
        fclose($this->socket); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the WebSocket.
        $this->socket = null;
        $this->buffer = '';
        $this->upgradeKey = $this->fragment = $this->stationCall = null;
        $this->rigOnline = false;
        $this->retryAt = $now + 5;
    }

    public function archiveStop(int $now): void
    {
        $this->archive->event('EVENT', 'worker.stop', $now, ['local' => $this->stationCall ?? '']);
    }

    public function status(): array
    {
        return [
            'port' => $this->port['portnum'], 'driver' => 'js8net', 'host' => $this->port['host'],
            'tcpport' => $this->port['tcpport'], 'channel' => $this->port['channel'], 'listen_only' => true,
            'connection_state' => $this->stationCall !== null ? 'connected' : (is_resource($this->socket) ? 'connecting' : 'waiting'),
            'station_call' => $this->stationCall, 'rig_online' => $this->rigOnline, 'last_decode' => $this->lastDecode, 'radio_archive' => $this->archive->status(),
        ];
    }

    public function monitor(): array
    {
        return ['generation' => $this->generation, 'latest' => $this->sequence, 'events' => $this->events];
    }
}
