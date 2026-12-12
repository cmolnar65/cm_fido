<?php
declare(strict_types=1);

/** One remote TCP endpoint shared by its configured KISS channels. */
final class CM_FIDO_KISS_TCP
{
    private string $host;
    private int $port;
    private array $channels;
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
    private string $frame = '';
    private bool $inFrame = false;
    private bool $escaped = false;

    public function __construct(string $host, int $port, array $channels)
    {
        $this->host = $host;
        $this->port = $port;
        $this->channels = $channels;
    }

    public function status(float $now): array
    {
        return [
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
        // phpcs:ignore Generic.PHP.ForbiddenFunctions.Found -- Run the fixed getent command without a shell so DNS cannot block other KISS ports.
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
        foreach ($this->channels as $channel => $port) {
            if (!empty($port['listen_only']) || empty($port['apply_kiss_settings'])) {
                continue;
            }
            $values = [
                1 => intdiv($port['txdelay'], 10),
                2 => $port['persist'],
                3 => intdiv($port['slottime'], 10),
                4 => intdiv($port['txtail'], 10),
                5 => $port['fulldup'],
            ];
            foreach ($values as $command => $value) {
                $this->queue($channel, $command, chr($value), $now);
            }
        }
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
        if ($bytes !== '') {
            $this->decode($bytes, $receive);
        }
        if ($this->output === '') {
            return;
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Write to the nonblocking modem socket and preserve the partial-write count.
        $written = @fwrite($this->socket, $this->output);
        if ($written === false || ($written === 0 && $now >= $this->deadline)) {
            $this->retry($now, 'TCP KISS write failed or timed out.');
            return;
        }
        $this->output = substr($this->output, $written);
        if ($written > 0) {
            $this->deadline = $now + 5;
        }
    }

    public function connected(): bool
    {
        return $this->state === 'connected';
    }

    public function sendFrame(int $channel, string $frame): bool
    {
        if (strlen($frame) < 15 || strlen($frame) > 4095) {
            return false;
        }
        // Reserve room for supervisory and control frames during a data burst.
        if ((ord($frame[14]) & 1) === 0 && strlen($this->output) > 8192) {
            return false;
        }
        return $this->queue($channel, 0, $frame, hrtime(true) / 1e9);
    }

    private function queue(int $channel, int $command, string $payload, float $now): bool
    {
        if (!$this->connected() || !isset($this->channels[$channel]) || !empty($this->channels[$channel]['listen_only'])) {
            return false;
        }
        $data = chr(($channel << 4) | $command) . $payload;
        $packet = "\xC0" . strtr($data, ["\xC0" => "\xDB\xDC", "\xDB" => "\xDB\xDD"]) . "\xC0";
        if (strlen($this->output) + strlen($packet) > 16384) {
            return false;
        }
        if ($this->output === '') {
            $this->deadline = $now + 5;
        }
        $this->output .= $packet;
        return true;
    }

    private function decode(string $bytes, callable $receive): void
    {
        $length = strlen($bytes);
        for ($i = 0; $i < $length; $i++) {
            $byte = $bytes[$i];
            if ($byte === "\xC0") {
                if ($this->inFrame && !$this->escaped && strlen($this->frame) > 1) {
                    $header = ord($this->frame[0]);
                    $channel = $header >> 4;
                    if (($header & 0x0F) === 0 && isset($this->channels[$channel])) {
                        $receive($this->channels[$channel]['portnum'], substr($this->frame, 1));
                    }
                }
                $this->inFrame = true;
                $this->escaped = false;
                $this->frame = '';
            } elseif ($this->inFrame) {
                if ($this->escaped) {
                    $this->escaped = false;
                    if ($byte === "\xDC") {
                        $this->frame .= "\xC0";
                    } elseif ($byte === "\xDD") {
                        $this->frame .= "\xDB";
                    } else {
                        $this->inFrame = false;
                    }
                } elseif ($byte === "\xDB") {
                    $this->escaped = true;
                } else {
                    $this->frame .= $byte;
                }
                if (strlen($this->frame) > 4096) {
                    $this->inFrame = false;
                    $this->frame = '';
                }
            }
        }
    }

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
        $this->inFrame = $this->escaped = false;
        $this->frame = $this->output = '';
    }

    public function close(): void
    {
        $this->closeResolver();
        $this->closeSocket();
    }
}
