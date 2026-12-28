<?php
declare(strict_types=1);

defined('ABSPATH') || exit;

final class CM_FIDO_VARA_Port
{
    private const QUEUE_LIMIT = 65536;
    private $control = null;
    private $data = null;
    private $listener;
    private $client = null;
    private ?CM_FIDO_Packet_Terminal_Session $session = null;
    private string $commands = '';
    private string $controlInput = '';
    private string $request = '';
    private string $toRadio = '';
    private string $toClient = '';
    private string $earlyData = '';
    private bool $pending = false;
    private string $peer = '';
    private string $phase = 'idle';
    private float $deadline = 0;
    private float $retry = 0;
    private float $busyUntil = 0;
    private bool $busy = false;
    private bool $listening = false;
    private int $buffered = 0;
    private string $error = '';
    private array $monitorEvents = [];
    private ?string $monitorGeneration = null;
    private int $monitorSequence = 0;
    private int $monitorPublished = 0;
    private ?CM_FIDO_RF_FBB $forwarding = null;
    private bool $forwardingAllowed = false;
    private float $lastRadioWrite = 0;
    private bool $forwardingDrain = false;
    private const FBB_QUEUE_LIMIT = 4194304;

    public function __construct(private array $port, private array $station, private string $path)
    {
        if (file_exists($path) && (filetype($path) !== 'socket' || !unlink($path))) { // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove the local UNIX socket owned by the worker.
            throw new RuntimeException('Could not replace VARA terminal socket.');
        }
        $this->listener = stream_socket_server('unix://' . $path);
        if ($this->listener === false) {
            throw new RuntimeException('Could not create VARA terminal socket.');
        }
        stream_set_blocking($this->listener, false);
    }

    public function enableForwarding(string $spool, callable $log): void
    {
        $this->forwarding = new CM_FIDO_RF_FBB($this->port['vara_call'], $this->station['bbs'], $spool,
            $this, static fn(string $peer, string $frame): bool => false, $log, (int) $this->port['portnum'], 'vara');
    }

    public function tickForwarding(array $routes): void
    {
        $this->forwarding?->tick($routes, [], $this->forwardingAllowed);
    }

    public function isConnected(string $peer): bool
    {
        return $peer === $this->peer && $this->phase === 'fbb_outbound';
    }

    public function isConnecting(string $peer): bool
    {
        return $peer === $this->peer && $this->phase === 'fbb_dialing';
    }

    public function isDisconnecting(string $peer): bool
    {
        return $peer === $this->peer && ($this->phase === 'closing' || $this->forwardingDrain);
    }

    public function connectPeer(string $peer, callable $send, callable $log, bool $direct = false): bool
    {
        if (!$this->forwardingAllowed || $this->phase !== 'idle' || !is_resource($this->control)
            || !is_resource($this->data) || !preg_match('/^[A-Z0-9]{1,6}(?:-(?:[0-9]|1[0-5]))?$/D', $peer)) {
            return false;
        }
        $this->forwardingAllowed = false;
        $this->peer = $peer;
        $this->commands .= "LISTEN OFF\rCONNECT " . $this->port['vara_call'] . ' ' . $peer . "\r";
        $this->listening = false;
        $this->phase = 'fbb_dialing';
        $this->deadline = microtime(true) + 50;
        return true;
    }

    public function sendApplication(string $peer, string $bytes): bool
    {
        if (!$this->isConnected($peer) || $this->forwardingDrain
            || strlen($this->toRadio) + strlen($bytes) > self::FBB_QUEUE_LIMIT) {
            return false;
        }
        if ($this->toRadio==='') $this->rfHistory('queued','data-buffered');
        $this->toRadio .= $bytes;
        return true;
    }

    public function unacknowledgedApplicationBytes(string $peer): ?int
    {
        return $this->isConnected($peer) ? strlen($this->toRadio) + $this->buffered : null;
    }

    public function disconnectPeer(string $peer, callable $send, callable $log, bool $waitForDelivery = false): bool
    {
        if ($this->isConnecting($peer)) {
            $this->abort(microtime(true));
            return true;
        }
        if (!$this->isConnected($peer)) {
            return true;
        }
        if (!$waitForDelivery) {
            $this->abort(microtime(true));
            return true;
        }
        if (!$this->forwardingDrain) {
            $this->forwardingDrain = true;
            $this->deadline = microtime(true) + 1800;
        }
        return true;
    }

    public function group(): int
    {
        return $this->port['vara_interlock'];
    }

    public function reservesRadio(): bool
    {
        return $this->listening || !in_array($this->phase, ['idle', 'request'], true);
    }

    public function status(): array
    {
        return array_intersect_key($this->port, array_flip(['host', 'tcpport', 'channel', 'id', 'driver', 'vara_bandwidth']))
            + ['port' => $this->port['portnum'], 'listen_only' => !empty($this->port['listen_only']),
                'connection_state' => is_resource($this->control) ? 'connected' : 'waiting',
                'busy' => $this->busy || microtime(true) < $this->busyUntil,
                'session_state' => $this->phase, 'peer' => $this->peer, 'tx_buffer' => $this->buffered,
                'fbb'=>$this->forwarding?->diagnostics(),
                'links' => in_array($this->phase, ['inbound', 'outbound', 'fbb_outbound'], true) ? [$this->peer] : [],
                'last_error' => $this->error];
    }

    private function connectModem(float $now): void
    {
        $host = $this->port['host'];
        $host = strpos($host, ':') === false ? $host : '[' . $host . ']';
        foreach (['control' => $this->port['tcpport'], 'data' => $this->port['tcpport'] + 1] as $kind => $number) {
            $socket = @stream_socket_client("tcp://{$host}:{$number}", $errno, $error, 0.25);
            if ($socket === false) {
                throw new RuntimeException($kind === 'control'
                    ? 'VARA control socket unavailable.'
                    : 'VARA data socket unavailable.');
            }
            stream_set_blocking($socket, false);
            $this->$kind = $socket;
        }
        $this->error = '';
        $this->recordMonitorEvent('TCP connected', $now);
        $this->commands = "LISTEN OFF\rMYCALL " . $this->port['vara_call']
            . "\rBW" . $this->port['vara_bandwidth'] . "\r";
        $this->busyUntil = $now + 1;
    }

    private static function read($socket): string
    {
        $bytes = @fread($socket, 8192); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Use direct stream I/O on the worker socket.
        if ($bytes === false || feof($socket)) {
            throw new RuntimeException('VARA stream closed.');
        }
        return $bytes;
    }

    private static function write($socket, string &$buffer): void
    {
        if ($buffer === '') {
            return;
        }
        $count = @fwrite($socket, $buffer); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Use direct stream I/O on the worker socket.
        if ($count === false) {
            throw new RuntimeException('VARA stream write failed.');
        }
        $buffer = substr($buffer, $count);
    }

    private function finish(): void
    {
        if ($this->toRadio!=='' || $this->buffered>0) $this->rfHistory('uncertain','link-closed-with-pending-data');
        if ($this->peer !== '' && in_array($this->phase, ['fbb_dialing', 'fbb_outbound', 'closing'], true)) {
            $this->forwarding?->disconnected($this->peer, 'link_disconnected');
        }
        $this->forwardingAllowed = $this->forwardingDrain = false;
        $this->lastRadioWrite = 0;
        if (is_resource($this->client)) {
            fclose($this->client); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Use direct stream I/O on the worker socket.
        }
        $this->session?->end();
        $this->session = $this->client = null;
        $this->request = $this->toClient = $this->toRadio = $this->peer = $this->earlyData = '';
        $this->pending = false;
        $this->phase = 'idle';
        $this->buffered = 0;
    }

    private function reset(): void
    {
        $this->finish();
        foreach (['data', 'control'] as $kind) {
            if (is_resource($this->$kind)) {
                fclose($this->$kind); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Use direct stream I/O on the worker socket.
            }
            $this->$kind = null;
        }
        $this->commands = $this->controlInput = '';
        $this->listening = $this->busy = false;
    }

    public function close(): void
    {
        if (is_resource($this->control)) {
            @fwrite($this->control, "LISTEN OFF\rABORT\r"); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Use direct stream I/O on the worker socket.
        }
        $this->reset();
        fclose($this->listener); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Use direct stream I/O on the worker socket.
        unlink($this->path); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove the local UNIX socket owned by the worker.
    }

    private function abort(float $now): void
    {
        $this->finish();
        $this->commands .= "ABORT\r";
        $this->phase = 'closing';
        $this->deadline = $now + 10;
    }

    private function recordMonitorEvent(string $message, float $now): void
    {
        $message = substr((string) preg_replace('/[^\x20-\x7E]/', '', $message), 0, 160);
        $last = end($this->monitorEvents);
        if (($last['vara'] ?? null) === $message) {
            return;
        }
        $this->monitorGeneration ??= bin2hex(random_bytes(8));
        $this->monitorEvents[] = ['seq' => ++$this->monitorSequence, 'time' => (int) $now, 'vara' => $message];
        if (count($this->monitorEvents) > 64) {
            array_shift($this->monitorEvents);
        }
    }

    public function publishMonitor(string $path): void
    {
        if ($this->monitorPublished === $this->monitorSequence) {
            return;
        }
        $snapshot = json_encode([
            'generation' => $this->monitorGeneration,
            'latest' => $this->monitorSequence,
            'events' => $this->monitorEvents,
        ]);
        $temporary = $path . '.tmp';
        if (is_string($snapshot) && @file_put_contents($temporary, $snapshot) === strlen($snapshot)
            && @rename($temporary, $path)) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Publish a complete worker state snapshot with an atomic local rename.
            $this->monitorPublished = $this->monitorSequence;
        }
    }

    private function event(string $line, float $now): void
    {
        if (preg_match('/^(?:BUSY (?:ON|OFF)|PTT (?:ON|OFF)|PENDING|CANCELPENDING|CONNECTED .+|DISCONNECTED|BUFFER \d+|SN .+|FAULT(?: .*)?)$/D', $line)) {
            $this->recordMonitorEvent($line, $now);
        }
        if ($line==='PTT ON') $this->rfHistory('transmitting','modem-ptt-on');
        elseif ($line==='PTT OFF') $this->rfHistory('completed','modem-ptt-off');
        if ($line === 'BUSY ON' || $line === 'BUSY OFF') {
            $this->busy = $line === 'BUSY ON';
            $this->busyUntil = $now + 1;
        } elseif ($line === 'PENDING') {
            $this->pending = true;
        } elseif ($line === 'CANCELPENDING') {
            $this->pending = false;
            $this->earlyData = '';
        } elseif (preg_match('/^BUFFER (\d+)$/D', $line, $match)) {
            $this->buffered = (int) $match[1];
        } elseif ($line === 'DISCONNECTED') {
            $this->finish();
        } elseif (str_starts_with($line, 'FAULT')) {
            $this->rfHistory('failed','modem-fault');
            throw new RuntimeException('VARA reported a modem fault.');
        } elseif (preg_match('/^CONNECTED ([A-Z0-9-]+) ([A-Z0-9-]+)(?: |$)/D', $line, $match)) {
            $local = $this->port['vara_call'];
            if ($this->phase === 'dialing' && $match[1] === $local && $match[2] === $this->peer) {
                $this->pending = false;
                $this->phase = 'outbound';
                $this->toClient = "OK\n";
            } elseif ($this->phase === 'fbb_dialing' && $match[1] === $local && $match[2] === $this->peer) {
                $this->pending = false;
                $this->phase = 'fbb_outbound';
                $this->forwarding?->connected($this->peer);
            } elseif ($this->phase === 'idle' && $this->listening && $match[2] === $local) {
                $this->peer = $match[1];
                $this->pending = false;
                $this->phase = 'inbound';
                $this->session = new CM_FIDO_Packet_Terminal_Session(
                    ['mail_access_port' => (int)$this->port['portnum']] + $this->station, false, $this->peer, true);
            } else {
                $this->abort($now);
            }
        }
    }

    private function accept(float $now, bool $interlocked): void
    {
        $socket = @stream_socket_accept($this->listener, 0);
        if ($socket === false) {
            return;
        }
        if ($this->phase !== 'idle' || $interlocked || $this->busy || $this->pending || $now < $this->busyUntil
            || !empty($this->port['listen_only'])) {
            @fwrite($socket, "VARA radio busy or unavailable.\n"); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Use direct stream I/O on the worker socket.
            fclose($socket); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Use direct stream I/O on the worker socket.
            return;
        }
        stream_set_blocking($socket, false);
        $this->client = $socket;
        $this->phase = 'request';
        $this->deadline = $now + 5;
    }

    public function tick(float $now, bool $interlocked): void
    {
        $this->forwardingAllowed = false;
        if ($now < $this->retry) {
            return;
        }
        try {
            if (!is_resource($this->control)) {
                $this->connectModem($now);
            }
            self::write($this->control, $this->commands);
            $this->controlInput .= self::read($this->control);
            while (($end = strpos($this->controlInput, "\r")) !== false) {
                $line = trim(substr($this->controlInput, 0, $end));
                $this->controlInput = substr($this->controlInput, $end + 1);
                $this->event($line, $now);
            }

            $listen = !$interlocked && empty($this->port['listen_only']) && !empty($this->port['vara_inbound'])
                && $this->phase === 'idle';
            if ($listen !== $this->listening) {
                $this->listening = $listen;
                $this->commands .= $listen ? "LISTEN ON\r" : "LISTEN OFF\r";
            }
            $this->accept($now, $interlocked);
            $payload = self::read($this->data);
            if (in_array($this->phase, ['dialing', 'fbb_dialing'], true) || ($this->listening && $this->phase === 'idle')) {
                $this->earlyData .= $payload;
            }
            if ($this->phase === 'request') {
                $this->request .= self::read($this->client);
                if (($end = strpos($this->request, "\n")) !== false) {
                    $request = substr($this->request, 0, $end);
                    if ($interlocked || $this->busy || $this->pending
                        || !preg_match('/^([A-Z0-9]{1,6}(?:-(?:[0-9]|1[0-5]))?) [A-Z0-9-]{1,9}$/D', $request, $match)) {
                        @fwrite($this->client, "Invalid VARA request or radio busy.\n"); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Use direct stream I/O on the worker socket.
                        $this->finish();
                    } else {
                        $this->peer = $match[1];
                        $this->commands .= "LISTEN OFF\rCONNECT " . $this->port['vara_call'] . ' ' . $this->peer . "\r";
                        $this->listening = false;
                        $this->phase = 'dialing';
                        $this->deadline = $now + 50;
                    }
                } elseif ($now >= $this->deadline || strlen($this->request) > 64) {
                    $this->finish();
                }
            } elseif ($this->phase === 'dialing') {
                self::read($this->client);
                if ($now >= $this->deadline) {
                    @fwrite($this->client, "VARA connection timed out.\n"); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Use direct stream I/O on the worker socket.
                    $this->abort($now);
                }
            } elseif ($this->phase === 'fbb_dialing') {
                if ($now >= $this->deadline) {
                    $this->abort($now);
                }
            } elseif ($this->phase === 'fbb_outbound') {
                $incoming = $this->earlyData . $payload;
                $this->earlyData = '';
                if ($incoming !== '') {
                    $this->forwarding?->receiveBytes($this->peer, $incoming);
                }
                if ($this->forwardingDrain && $this->toRadio === '' && $this->buffered === 0
                    && $now - $this->lastRadioWrite >= 1) {
                    $this->commands .= "DISCONNECT\r";
                    $this->phase = 'closing';
                    $this->deadline = $now + 15;
                } elseif ($this->forwardingDrain && $now >= $this->deadline) {
                    $this->abort($now);
                }
            } elseif ($this->phase === 'outbound') {
                $this->toRadio .= self::read($this->client);
                $this->toClient .= $this->earlyData . $payload;
                $this->earlyData = '';
                self::write($this->client, $this->toClient);
            } elseif ($this->phase === 'inbound') {
                $this->session->receive($this->earlyData . $payload);
                $this->earlyData = '';
                $this->session->tick();
                if (time() - $this->session->lastInput >= 900) {
                    $this->session->closing = true;
                }
                $this->toRadio .= $this->session->output;
                $this->session->output = '';
                if ($this->session->closing && $this->toRadio === '' && $this->buffered === 0) {
                    $this->commands .= "DISCONNECT\r";
                    $this->phase = 'closing';
                    $this->deadline = $now + 15;
                }
            } elseif ($this->phase === 'closing' && $now >= $this->deadline) {
                throw new RuntimeException('VARA disconnect timed out.');
            }
            if ($this->buffered < self::QUEUE_LIMIT) {
                $before = strlen($this->toRadio);
                if ($this->phase === 'fbb_outbound') {
                    $chunk = substr($this->toRadio, 0, min(8192, self::QUEUE_LIMIT - $this->buffered));
                    $offered = strlen($chunk);
                    self::write($this->data, $chunk);
                    $this->toRadio = substr($this->toRadio, $offered - strlen($chunk));
                } else {
                    self::write($this->data, $this->toRadio);
                }
                if (strlen($this->toRadio) < $before) {
                    if ($this->toRadio==='') $this->rfHistory('submitted','modem-data-written');
                    $this->lastRadioWrite = $now;
                }
            }
            if (max(strlen($this->controlInput), strlen($this->commands),
                strlen($this->toClient), strlen($this->earlyData)) > self::QUEUE_LIMIT
                || strlen($this->toRadio) > ($this->phase === 'fbb_outbound' ? self::FBB_QUEUE_LIMIT : self::QUEUE_LIMIT)) {
                throw new RuntimeException('VARA queue exceeded its limit.');
            }
            $this->forwardingAllowed = $this->phase === 'idle' && !$interlocked && !$this->busy && !$this->pending
                && $now >= $this->busyUntil && empty($this->port['listen_only']);
        } catch (RuntimeException $error) {
            if (is_resource($this->control)) {
                @fwrite($this->control, "LISTEN OFF\rABORT\r"); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Use direct stream I/O on the worker socket.
            }
            $this->reset();
            $this->error = $error->getMessage();
            $this->recordMonitorEvent($this->error, $now);
            $this->retry = $now + 5;
        }
    }

    private function rfHistory(string $state,string $event): void
    {
        if (class_exists('CM_FIDO_RF_History')) {
            CM_FIDO_RF_History::record('vara',(int)$this->port['portnum'],'vara',$state,$event);
        }
    }
}
