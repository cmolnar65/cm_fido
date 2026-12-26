<?php
declare(strict_types=1);

// Outside WordPress, only the standalone CLI worker/test may load this library.
if (!defined('ABSPATH')) {
    if (PHP_SAPI !== 'cli') {
        exit;
    }
}

/** LinBPQ AX/TCP carries one FCS-bearing AX.25 frame in each escaped record. */
final class CM_FIDO_AXIP_TCP
{
    private const MAX_OUTPUT = 65536;
    private array $maps = [];
    private array $listeners = [];
    private array $connections = [];
    private array $retryAt = [];
    private array $addressIndex = [];
    private array $closed = [];
    private int $maxFrame;
    private $log;

    public function __construct(array $peers, int $maxFrame, callable $log)
    {
        $this->maxFrame = $maxFrame;
        $this->log = $log;
        foreach ($peers as $call => $peer) {
            $mode = $peer['tcp_mode'] ?? '';
            if ($mode === '') {
                continue;
            }
            $this->maps[$call] = $mode;
            if ($mode !== 'slave' || array_key_exists($peer['port'], $this->listeners)) {
                continue;
            }
            $port = (int) $peer['port'];
            $listener = @stream_socket_server('tcp://0.0.0.0:' . $port, $errno, $error);
            $this->listeners[$port] = $listener;
            if ($listener === false) {
                ($this->log)(['event' => 'axip_tcp_listener_failed', 'listener_port' => $port, 'reason' => $error]);
                continue;
            }
            stream_set_blocking($listener, false);
        }
    }

    public function listenerPorts(): array
    {
        return array_keys(array_filter($this->listeners, 'is_resource'));
    }

    public function hasPendingOutput(): bool
    {
        foreach ($this->connections as $connection) {
            if ($connection['output'] !== '') return true;
        }
        return false;
    }

    public function isReady(string $peer): bool
    {
        return isset($this->connections[$peer]) && !$this->connections[$peer]['connecting'];
    }

    public function connectDue(array $peers, float $now): void
    {
        foreach ($this->maps as $call => $mode) {
            if (!isset($peers[$call]) || $mode !== 'master' || isset($this->connections[$call]) || ($this->retryAt[$call] ?? 0) > $now) {
                continue;
            }
            $addresses = $peers[$call]['resolved'];
            if ($addresses === []) {
                $this->retryAt[$call] = $now + 10.0;
                continue;
            }
            $index = $this->addressIndex[$call] ?? 0;
            $address = $addresses[$index % count($addresses)];
            $this->addressIndex[$call] = $index + 1;
            $port = $peers[$call]['port'];
            $stream = @stream_socket_client(
                'tcp://' . $address . ':' . $port,
                $errno,
                $error,
                0,
                STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT
            );
            if ($stream === false) {
                $this->retryAt[$call] = $now + 10.0;
                ($this->log)(['event' => 'axip_tcp_connect_failed', 'peer' => $call, 'remote_address' => $address, 'remote_port' => $port]);
                continue;
            }
            $this->attach($call, $stream, $address, $port, 0, true, $now);
        }
    }

    public function addSelectStreams(array &$read, array &$write): void
    {
        foreach ($this->listeners as $listener) {
            if (is_resource($listener)) {
                $read[] = $listener;
            }
        }
        foreach ($this->connections as $connection) {
            $read[] = $connection['stream'];
            if ($connection['connecting'] || $connection['output'] !== '') {
                $write[] = $connection['stream'];
            }
        }
    }

    public function send(string $peer, string $frame): bool
    {
        if (!$this->isReady($peer) || strlen($frame) > $this->maxFrame) {
            return false;
        }
        $encoded = "\xC0" . strtr($frame, ["\xC0" => "\xDB\xDC", "\xDB" => "\xDB\xDD"]) . "\xC0";
        $connection = &$this->connections[$peer];
        if (strlen($connection['output']) + strlen($encoded) > self::MAX_OUTPUT) {
            return false;
        }
        if ($connection['output'] === '') {
            $connection['last_write'] = microtime(true);
        }
        $connection['output'] .= $encoded;
        return true;
    }

    /** Service selected streams and return complete records with their bound MAP peer. */
    public function service(array $read, array $write, array $peers, float $now): array
    {
        foreach ($this->listeners as $port => $listener) {
            if (is_resource($listener) && in_array($listener, $read, true)) {
                $this->accept($listener, $port, $peers, $now);
            }
        }
        $frames = [];
        foreach (array_keys($this->connections) as $call) {
            $connection = &$this->connections[$call];
            $stream = $connection['stream'];
            $readable = in_array($stream, $read, true);
            $writable = in_array($stream, $write, true);
            if ($connection['connecting']) {
                if (!$readable && !$writable && $now < $connection['deadline']) {
                    unset($connection);
                    continue;
                }
                if ((!$readable && !$writable) || @stream_socket_get_name($stream, true) === false) {
                    unset($connection);
                    $this->drop($call, 'connect_failed', $now);
                    continue;
                }
                $connection['connecting'] = false;
                $this->logConnected($call, $connection);
            }
            if ($connection['output'] !== '') {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- This is a TCP socket stream; WP_Filesystem cannot manage socket I/O.
                $sent = $writable ? @fwrite($stream, $connection['output']) : 0;
                if ($sent === false || ($sent === 0 && $now - $connection['last_write'] > 30)) {
                    unset($connection);
                    $this->drop($call, 'write_failed', $now);
                    continue;
                }
                if ($sent > 0) {
                    $connection['output'] = substr($connection['output'], $sent);
                    $connection['last_write'] = $now;
                }
            }
            if ($readable) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- This is a TCP socket stream; WP_Filesystem cannot manage socket I/O.
                $bytes = @fread($stream, 8192);
                if ($bytes === false || ($bytes === '' && feof($stream))) {
                    unset($connection);
                    $this->drop($call, 'remote_closed', $now);
                    continue;
                }
                foreach ($this->decode($connection, $bytes) as $frame) {
                    $frames[] = [
                        'listener' => ['port' => $connection['listener_port']],
                        'datagram' => $frame,
                        'remote_address' => $connection['address'],
                        'remote_port' => $connection['port'],
                        'tcp_peer' => $call,
                    ];
                }
            }
            unset($connection);
        }
        return $frames;
    }

    public function takeClosed(): array
    {
        $closed = $this->closed;
        $this->closed = [];
        return $closed;
    }

    public function stopPeer(string $call, float $now): void
    {
        if (isset($this->connections[$call])) {
            $this->drop($call, 'operator_stopped', $now);
        }
    }

    public function close(): void
    {
        foreach ($this->connections as $connection) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- This is a TCP socket stream; WP_Filesystem cannot manage socket I/O.
            fclose($connection['stream']);
        }
        foreach ($this->listeners as $listener) {
            if (is_resource($listener)) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- This is a TCP socket stream; WP_Filesystem cannot manage socket I/O.
                fclose($listener);
            }
        }
    }

    private function accept($listener, int $port, array $peers, float $now): void
    {
        $stream = @stream_socket_accept($listener, 0, $endpoint);
        if ($stream === false) {
            return;
        }
        [$address, $remotePort] = cm_fido_axip_endpoint($endpoint);
        $matches = [];
        foreach ($this->maps as $call => $mode) {
            if (isset($peers[$call]) && $mode === 'slave' && $peers[$call]['port'] === $port && in_array($address, $peers[$call]['resolved'], true)) {
                $matches[] = $call;
            }
        }
        if (count($matches) !== 1 || isset($this->connections[$matches[0]])) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- This is a TCP socket stream; WP_Filesystem cannot manage socket I/O.
            fclose($stream);
            ($this->log)(['event' => 'axip_tcp_accept_rejected', 'listener_port' => $port, 'remote_address' => $address]);
            return;
        }
        $this->attach($matches[0], $stream, $address, $remotePort, $port, false, $now);
    }

    private function attach(string $call, $stream, string $address, int $port, int $listenerPort, bool $connecting, float $now): void
    {
        stream_set_blocking($stream, false);
        stream_set_read_buffer($stream, 0);
        stream_set_write_buffer($stream, 0);
        if (function_exists('socket_import_stream')) {
            $socket = @socket_import_stream($stream);
            if ($socket !== false) {
                @socket_set_option($socket, SOL_SOCKET, SO_KEEPALIVE, 1);
            }
        }
        $this->connections[$call] = [
            'stream' => $stream, 'address' => $address, 'port' => $port, 'listener_port' => $listenerPort,
            'connecting' => $connecting, 'deadline' => $now + 10.0, 'last_write' => $now,
            'input' => '', 'synchronized' => false, 'output' => '',
        ];
        if (!$connecting) {
            $this->logConnected($call, $this->connections[$call]);
        }
    }

    private function logConnected(string $call, array $connection): void
    {
        ($this->log)([
            'event' => 'axip_tcp_connected', 'peer' => $call, 'mode' => $this->maps[$call],
            'remote_address' => $connection['address'], 'remote_port' => $connection['port'],
            'listener_port' => $connection['listener_port'],
        ]);
    }

    private function drop(string $call, string $reason, float $now): void
    {
        $connected = !$this->connections[$call]['connecting'];
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- This is a TCP socket stream; WP_Filesystem cannot manage socket I/O.
        fclose($this->connections[$call]['stream']);
        unset($this->connections[$call]);
        $this->retryAt[$call] = $now + 10.0;
        if ($connected) {
            $this->closed[] = $call;
        }
        ($this->log)(['event' => $connected ? 'axip_tcp_disconnected' : 'axip_tcp_connect_failed', 'peer' => $call, 'reason' => $reason]);
    }

    private function decode(array &$connection, string $bytes): array
    {
        $parts = explode("\xC0", $connection['input'] . $bytes);
        $connection['input'] = (string) array_pop($parts);
        $frames = [];
        foreach ($parts as $record) {
            if ($connection['synchronized'] && $record !== '' && strlen($record) <= 2 * $this->maxFrame
                && !preg_match('/\xDB(?![\xDC\xDD])/', $record)) {
                $frame = strtr($record, ["\xDB\xDC" => "\xC0", "\xDB\xDD" => "\xDB"]);
                if (strlen($frame) <= $this->maxFrame) {
                    $frames[] = $frame;
                }
            }
            $connection['synchronized'] = true;
        }
        if (strlen($connection['input']) > 2 * $this->maxFrame) {
            $connection['input'] = '';
            $connection['synchronized'] = false;
        }
        return $frames;
    }
}
