<?php
declare(strict_types=1);

// Outside WordPress, only the standalone CLI worker/test may load this library.
if (!defined('ABSPATH')) {
    if (PHP_SAPI !== 'cli') {
        exit;
    }
}

/** Nonblocking TCP connection shared by the radio channels on one modem listener. */
abstract class CM_FIDO_Radio_TCP
{
    private string $host;
    private int $port;
    protected array $channels;
    private string $state = 'waiting';
    private ?string $address = null;
    private ?string $error = null;
    private array $candidates = [];
    private $resolver = null;
    private $resolverOutput = null;
    private string $answers = '';
    private $socket = null;
    private float $deadline = 0;
    private float $nextAttempt = 0;
    private int $retryDelay = 1;
    private string $output = '';
    private int $queuedBytes = 0;
    private int $writtenBytes = 0;
    private int $discardedBytes = 0;
    private int $refusals = 0;
    private array $receipts = [];

    /** Channel revocation must also stop bytes already waiting in the stream buffer.
     * Never splice a partially written modem packet. Reset the shared stream instead. */
    public function restrictChannels(array $channels, float $now, bool $invalidate = false): bool
    {
        if ($channels === $this->channels && !$invalidate) return false;
        $this->channels = $channels;
        if (!$channels || $this->output !== '' || $invalidate) {
            $this->retry($now,'Radio policy changed');
            return true;
        }
        return false;
    }


    public function __construct(string $host, int $port, array $channels)
    {
        $this->host = $host;
        $this->port = $port;
        $this->channels = $channels;
    }

    public function status(float $now): array
    {
        return [
            'modem_pending_bytes'=>strlen($this->output),'modem_queued_bytes'=>$this->queuedBytes,
            'modem_written_bytes'=>$this->writtenBytes,'modem_discarded_bytes'=>$this->discardedBytes,
            'modem_refusals'=>$this->refusals,
            'host' => $this->host,
            'tcpport' => $this->port,
            'resolved_address' => $this->address,
            'connection_state' => $this->state,
            'last_error' => $this->error,
            'retry_in_seconds' => $this->state === 'waiting' ? (int) ceil(max(0, $this->nextAttempt - $now)) : null,
        ];
    }

    public function tick(float $now, callable $receive): void
    {
        switch ($this->state) {
            case 'waiting':
                if ($now >= $this->nextAttempt) {
                    $this->resolve($now);
                }
                return;
            case 'resolving':
                $this->receiveAddresses($now);
                return;
            case 'connecting':
                $this->checkConnection($now);
                return;
            case 'connected':
                $this->readAndWrite($now, $receive);
        }
    }

    private function resolve(float $now): void
    {
        $this->candidates = [];
        if (filter_var($this->host, FILTER_VALIDATE_IP) !== false) {
            $this->candidates = [$this->host];
            $this->connect($now);
            return;
        }
        // Use the system resolver out of process so a slow lookup does not block other ports.
        if (!function_exists('proc_open') || !is_executable('/usr/bin/getent')) {
            $this->retry($now, 'Hostname resolution requires PHP proc_open and /usr/bin/getent.');
            return;
        }
        $pipes = [];
        // phpcs:ignore Generic.PHP.ForbiddenFunctions.Found -- Run the fixed getent command without a shell so DNS cannot block other radio ports.
        $this->resolver = @proc_open(['/usr/bin/getent', '--', 'ahosts', $this->host], [
            0 => ['file', '/dev/null', 'r'],
            1 => ['pipe', 'w'],
            2 => ['file', '/dev/null', 'w'],
        ], $pipes);
        if (!is_resource($this->resolver)) {
            $this->retry($now, 'Could not start the system DNS resolver.');
            return;
        }
        $this->resolverOutput = $pipes[1];
        stream_set_blocking($this->resolverOutput, false);
        $this->answers = '';
        $this->deadline = $now + 5;
        $this->state = 'resolving';
    }

    private function receiveAddresses(float $now): void
    {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Read the nonblocking resolver pipe; WP_Filesystem cannot read process pipes.
        $bytes = fread($this->resolverOutput, 8192);
        if ($bytes === false || strlen($this->answers . $bytes) > 32768 || $now >= $this->deadline) {
            $this->retry($now, 'DNS lookup failed or timed out.');
            return;
        }
        $this->answers .= $bytes;
        if (!feof($this->resolverOutput) || proc_get_status($this->resolver)['running']) {
            return;
        }
        foreach (preg_split('/\r?\n/', $this->answers) as $line) {
            $parts = preg_split('/\s+/', trim($line));
            if (($parts[1] ?? '') === 'STREAM' && filter_var($parts[0], FILTER_VALIDATE_IP) !== false) {
                $this->candidates[$parts[0]] = $parts[0];
            }
        }
        $this->closeResolver();
        $this->connect($now, 'DNS lookup returned no usable addresses.');
    }

    private function connect(float $now, string $failure = 'TCP connection failed.'): void
    {
        $this->closeSocket();
        while ($this->candidates !== []) {
            $this->address = array_shift($this->candidates);
            $ip = strpos($this->address, ':') !== false ? '[' . $this->address . ']' : $this->address;
            $this->socket = @stream_socket_client('tcp://' . $ip . ':' . $this->port, $code, $message, 0,
                STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT);
            if (is_resource($this->socket)) {
                stream_set_blocking($this->socket, false);
                $this->state = 'connecting';
                $this->deadline = $now + 5;
                return;
            }
            $failure = 'TCP connection failed: ' . $message;
        }
        $this->retry($now, $failure);
    }

    private function checkConnection(float $now): void
    {
        $read = [];
        $write = $except = [$this->socket];
        $ready = @stream_select($read, $write, $except, 0, 0);
        if ($ready === 0 && $now < $this->deadline) {
            return;
        }
        if ($ready === false || !$write || !@stream_socket_get_name($this->socket, true)) {
            $this->connect($now, $ready === 0 ? 'TCP connection timed out.' : 'TCP connection was refused or closed.');
            return;
        }

        if (function_exists('socket_import_stream')) {
            $socket = @socket_import_stream($this->socket);
            if ($socket !== false) {
                @socket_set_option($socket, SOL_SOCKET, SO_KEEPALIVE, 1);
                if (defined('TCP_NODELAY')) {
                    @socket_set_option($socket, SOL_TCP, TCP_NODELAY, 1);
                }
                foreach (['TCP_KEEPIDLE' => 30, 'TCP_KEEPINTVL' => 10, 'TCP_KEEPCNT' => 3] as $key => $seconds) {
                    if (defined($key)) {
                        @socket_set_option($socket, SOL_TCP, constant($key), $seconds);
                    }
                }
            }
        }
        $this->state = 'connected';
        $this->error = null;
        $this->retryDelay = 1;
        $this->onConnect($now);
        $this->deadline = $now + 5;
    }

    private function readAndWrite(float $now, callable $receive): void
    {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Read directly from the nonblocking modem socket.
        $bytes = @fread($this->socket, 8192);
        if ($bytes === false || ($bytes === '' && feof($this->socket))) {
            $this->retry($now, 'TCP receive failed or the modem disconnected.');
            return;
        }
        if ($bytes !== '' && !$this->decode($bytes, $receive)) {
            $this->retry($now, 'Invalid modem message length.');
            return;
        }
        if ($this->output === '') {
            return;
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Write to the nonblocking modem socket and preserve the partial-write count.
        $written = @fwrite($this->socket, $this->output);
        if ($written === false || ($written === 0 && $now >= $this->deadline)) {
            $this->retry($now, 'TCP modem write failed or timed out.');
            return;
        }
        $this->output = substr($this->output, $written);
        if ($written > 0) {
            $this->writtenBytes += $written;
            while ($this->receipts && $this->receipts[0][0] <= $this->writtenBytes + $this->discardedBytes) {
                [, $receipt] = array_shift($this->receipts);
                $receipt();
            }
            $this->deadline = $now + 5;
        }
    }

    /** Hand a freshly connected stream to a protocol with its own I/O loop. */
    protected function detachConnectedStream()
    {
        if (!$this->connected() || $this->output !== '') { return null; }
        $stream = $this->socket;
        $this->socket = null;
        $this->state = 'waiting';
        return $stream;
    }

    public function connected(): bool
    {
        return $this->state === 'connected';
    }

    public function sendFrame(int $channel, string $frame, ?Closure $written = null, ?Closure $lost = null): bool
    {
        if (strlen($frame) < 15 || strlen($frame) > 4095) {
            return false;
        }
        // The control octet follows the final address, including any digipeaters.
        $control = 14;
        while ($control < strlen($frame) && !(ord($frame[$control-1]) & 1)) $control += 7;
        $data = $control >= strlen($frame) || (ord($frame[$control]) & 1) === 0
            || (ord($frame[$control]) & 0xef) === 3;
        if (!$this->connected() || !isset($this->channels[$channel]) || !empty($this->channels[$channel]['listen_only'])) {
            ++$this->refusals;
            return false;
        }
        $packet = $this->encodeFrame($channel, $frame);
        if (($data && strlen($this->output)+strlen($packet)>12288)
            || !$this->queuePacket($packet, hrtime(true) / 1e9)) {
            ++$this->refusals;
            return false;
        }
        if ($written) $this->receipts[] = [$this->queuedBytes,$written,$lost];
        return true;
    }

    protected function queuePacket(string $packet, float $now): bool
    {
        if (strlen($this->output) + strlen($packet) > 16384) {
            return false;
        }
        if ($this->output === '') {
            $this->deadline = $now + 5;
        }
        $this->queuedBytes += strlen($packet);
        $this->output .= $packet;
        return true;
    }

    abstract protected function encodeFrame(int $channel, string $frame): string;

    abstract protected function onConnect(float $now): void;

    abstract protected function decode(string $bytes, callable $receive): bool;

    abstract protected function resetDecoder(): void;

    private function retry(float $now, string $error): void
    {
        $this->close();
        $this->state = 'waiting';
        $this->error = $error;
        $this->nextAttempt = $now + $this->retryDelay;
        $this->retryDelay = min(60, $this->retryDelay * 2);
    }

    private function closeResolver(): void
    {
        if (is_resource($this->resolverOutput)) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the resolver process pipe.
            fclose($this->resolverOutput);
        }
        if (is_resource($this->resolver)) {
            if (proc_get_status($this->resolver)['running']) {
                proc_terminate($this->resolver, 9);
            }
            proc_close($this->resolver);
        }
        $this->resolverOutput = $this->resolver = null;
        $this->answers = '';
    }

    private function closeSocket(): void
    {
        if (is_resource($this->socket)) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the modem socket.
            fclose($this->socket);
        }
        $this->socket = null;
        $this->discardedBytes += strlen($this->output);
        foreach ($this->receipts as [,, $lost]) {
            if ($lost) $lost();
        }
        $this->receipts = [];
        $this->output = '';
        $this->resetDecoder();
    }

    public function close(): void
    {
        $this->closeResolver();
        $this->closeSocket();
    }
}
