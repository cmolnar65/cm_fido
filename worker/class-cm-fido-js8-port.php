<?php
declare(strict_types=1);

defined('ABSPATH') || exit;

/** Passive reader for JS8Call's newline-delimited TCP event stream. */
final class CM_FIDO_JS8_Port
{
    private const LINE_LIMIT = 16384;
    private $socket = null;
    private string $buffer = '';
    private float $retryAt = 0;
    private string $generation;
    private int $sequence = 0;
    private array $events = [];
    private ?string $lastDecode = null;

    public function __construct(private array $port, private array $receivedStations = [])
    {
        $this->generation = bin2hex(random_bytes(12));
    }

    public function tick(float $now): void
    {
        if (!is_resource($this->socket)) {
            if ($now < $this->retryAt) {
                return;
            }
            $host = $this->port['host'];
            if (str_contains($host, ':')) {
                $host = '[' . $host . ']';
            }
            $this->socket = @stream_socket_client('tcp://' . $host . ':' . $this->port['tcpport'], $errno, $error, 0.25);
            $this->retryAt = microtime(true) + 5;
            if (!is_resource($this->socket)) {
                return;
            }
            stream_set_blocking($this->socket, false);
        }

        $bytes = @fread($this->socket, 8192); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Read the live TCP stream.
        if ($bytes === false) {
            $this->disconnect($now);
            return;
        }
        $this->buffer .= $bytes;
        while (($end = strpos($this->buffer, "\n")) !== false) {
            if ($end > self::LINE_LIMIT) {
                $this->disconnect($now);
                return;
            }
            $line = substr($this->buffer, 0, $end);
            $this->buffer = substr($this->buffer, $end + 1);
            $this->receive($line, (int) $now);
        }
        if (strlen($this->buffer) > self::LINE_LIMIT || feof($this->socket)) {
            $this->disconnect($now);
        }
    }

    private function disconnect(float $now): void
    {
        fclose($this->socket); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the TCP stream.
        $this->socket = null;
        $this->buffer = '';
        $this->retryAt = $now + 5;
    }

    private function receive(string $line, int $now): void
    {
        $message = json_decode($line, true, 16);
        if (!is_array($message)) {
            return;
        }
        $spot = CM_FIDO_JS8_Received::spot($message, $now);
        if ($spot !== null) {
            unset($this->receivedStations[$spot['call']]);
            $this->receivedStations[$spot['call']] = $spot;
            if (count($this->receivedStations) > CM_FIDO_JS8_Received::MAX_STATIONS) {
                array_shift($this->receivedStations);
            }
        }
        if (($message['type'] ?? '') !== 'RX.ACTIVITY' || !is_string($message['value'] ?? null)) {
            return;
        }

        // Only printable ASCII reaches the terminal, including when callers use an ANSI monitor.
        $value = trim((string) preg_replace('/[^\x20-\x7e]/', ' ', $message['value']));
        $params = is_array($message['params'] ?? null) ? $message['params'] : [];
        $details = [];
        foreach (['SNR' => 'SNR', 'DIAL' => 'dial', 'OFFSET' => 'offset', 'SPEED' => 'speed'] as $key => $label) {
            if (is_int($params[$key] ?? null) || is_float($params[$key] ?? null)) {
                $details[] = $label . '=' . $params[$key];
            }
        }
        $description = 'RX.ACTIVITY ' . substr($value, 0, 300);
        if ($details !== []) {
            $description .= ' [' . implode(' ', $details) . ']';
        }
        $this->lastDecode = gmdate('c', $now);
        $this->events[] = ['seq' => ++$this->sequence, 'time' => $now, 'js8' => $description];
        if (count($this->events) > 64) {
            array_shift($this->events);
        }
    }

    public function status(): array
    {
        return [
            'port' => $this->port['portnum'], 'driver' => 'js8', 'host' => $this->port['host'],
            'tcpport' => $this->port['tcpport'], 'channel' => $this->port['channel'], 'listen_only' => true,
            'connection_state' => is_resource($this->socket) ? 'connected' : 'waiting',
            'last_decode' => $this->lastDecode,
        ];
    }

    public function stations(): array
    {
        return $this->receivedStations;
    }

    public function monitor(): array
    {
        return ['generation' => $this->generation, 'latest' => $this->sequence, 'events' => $this->events];
    }
}
