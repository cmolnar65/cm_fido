<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    if (PHP_SAPI !== 'cli') {
        exit;
    }
}

require_once __DIR__ . '/class-cm-fido-fbb-ipc-codec.php';

/** A nonblocking child transport. Implementations must not wait in these methods. */
interface CM_FIDO_FBB_Child_Transport
{
    public function read(int $limit): string|false;
    public function write(string $bytes): int|false;
    public function outputEof(): bool;
    /** @return array{running: bool, exit_code: ?int, signal: ?int} */
    public function status(): array;
    public function closeInput(): void;
    public function closeOutput(): void;
    public function signal(int $signal): bool;
    /** Called only after status reports that the child has exited. */
    public function reap(): void;
}

/** Native PHP subprocess transport. Commands are passed as an argv array, never a shell string. */
final class CM_FIDO_FBB_Native_Child implements CM_FIDO_FBB_Child_Transport
{
    private $process;
    private $input;
    private $output;
    private ?array $exitStatus = null;

    private function __construct($process, $input, $output)
    {
        $this->process = $process;
        $this->input = $input;
        $this->output = $output;
    }

    /** The child command receives the normalized peer and fresh session ID as its last two arguments. */
    public static function launch(array $command, string $peer, string $session): self
    {
        foreach (['proc_open', 'proc_get_status', 'proc_terminate', 'proc_close'] as $function) {
            if (!function_exists($function)) throw new RuntimeException('FBB child process support is unavailable.');
        }
        if ($command === []) throw new InvalidArgumentException('Invalid FBB child command.');
        foreach (array_values($command) as $index => $argument) {
            if (!is_string($argument) || ($index === 0 && $argument === '') || str_contains($argument, "\0")) {
                throw new InvalidArgumentException('Invalid FBB child command.');
            }
        }
        $pipes = [];
        // phpcs:ignore Generic.PHP.ForbiddenFunctions.Found -- Start the supervised receiver with an argument array and dedicated IPC pipes.
        $process = @proc_open(array_merge(array_values($command), [$peer, $session]),
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'a']],
            $pipes, null, null, ['bypass_shell' => true]);
        if (!is_resource($process) || !isset($pipes[0], $pipes[1])) {
            foreach ($pipes as $pipe) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Manage nonblocking child pipes and EOF directly to preserve parent control of the session.
                if (is_resource($pipe)) fclose($pipe);
            }
            if (is_resource($process)) {
                proc_terminate($process, 9);
                proc_close($process);
            }
            throw new RuntimeException('Could not start FBB child process.');
        }
        $inputNonblocking = @stream_set_blocking($pipes[0], false);
        $outputNonblocking = @stream_set_blocking($pipes[1], false);
        if (!$inputNonblocking || !$outputNonblocking) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Manage nonblocking child pipes and EOF directly to preserve parent control of the session.
            fclose($pipes[0]);
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Manage nonblocking child pipes and EOF directly to preserve parent control of the session.
            fclose($pipes[1]);
            proc_terminate($process, 9);
            proc_close($process);
            throw new RuntimeException('Could not make FBB child pipes nonblocking (stdin: '
                . ($inputNonblocking ? 'ok' : 'failed') . ', stdout: '
                . ($outputNonblocking ? 'ok' : 'failed') . ').');
        }
        // proc_open pipes can be raw file descriptors, for which PHP does not
        // support stream_set_write_buffer(). Nonblocking mode and readiness
        // checks below do not depend on that optional stdio operation.
        return new self($process, $pipes[0], $pipes[1]);
    }

    public function read(int $limit): string|false
    {
        if (!is_resource($this->output)) return '';
        $read = [$this->output];
        $write = [];
        $except = null;
        $ready = @stream_select($read, $write, $except, 0, 0);
        if ($ready === false) return false;
        if ($ready === 0) return '';
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Manage nonblocking child pipes and EOF directly to preserve parent control of the session.
        return @fread($this->output, $limit);
    }

    public function write(string $bytes): int|false
    {
        if (!is_resource($this->input)) return false;
        $read = [];
        $write = [$this->input];
        $except = null;
        $ready = @stream_select($read, $write, $except, 0, 0);
        if ($ready === false) return false;
        if ($ready === 0) return 0;
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Manage nonblocking child pipes and EOF directly to preserve parent control of the session.
        return @fwrite($this->input, $bytes);
    }

    public function outputEof(): bool
    {
        return !is_resource($this->output) || feof($this->output);
    }

    public function status(): array
    {
        if ($this->exitStatus !== null) return $this->exitStatus;
        $status = proc_get_status($this->process);
        if (!is_array($status)) throw new RuntimeException('Could not inspect FBB child.');
        if (!empty($status['running'])) return ['running' => true, 'exit_code' => null, 'signal' => null];
        $this->exitStatus = [
            'running' => false,
            'exit_code' => isset($status['exitcode']) && $status['exitcode'] >= 0 ? (int) $status['exitcode'] : null,
            'signal' => !empty($status['signaled']) ? (int) $status['termsig'] : null,
        ];
        return $this->exitStatus;
    }

    public function closeInput(): void
    {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Manage nonblocking child pipes and EOF directly to preserve parent control of the session.
        if (is_resource($this->input)) fclose($this->input);
        $this->input = null;
    }

    public function closeOutput(): void
    {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Manage nonblocking child pipes and EOF directly to preserve parent control of the session.
        if (is_resource($this->output)) fclose($this->output);
        $this->output = null;
    }

    public function signal(int $signal): bool
    {
        return is_resource($this->process) && @proc_terminate($this->process, $signal);
    }

    public function reap(): void
    {
        if ($this->status()['running']) throw new RuntimeException('FBB child is still running.');
        $this->closeInput();
        $this->closeOutput();
        if (is_resource($this->process)) proc_close($this->process);
        $this->process = null;
    }
}

/**
 * Nonblocking, bounded per-peer supervision. It does not use or retire the
 * FBB spool and never automatically replays work after a child failure.
 */
final class CM_FIDO_FBB_Child_Supervisor
{
    public const MAX_OUTPUT_BYTES = 262144;
    public const IO_QUANTUM = 8192;
    public const EVENTS_PER_PEER_TICK = 16;
    public const MAX_CHILDREN = 32;
    private const TERM_AFTER = 3.0;
    private const KILL_AFTER = 6.0;
    private const DRAIN_AFTER_EXIT = 5.0;

    private array $children = [];
    private $spawn;
    private string $sessionPrefix;
    private int $generation = 1;
    private bool $generationExhausted = false;
    private ?float $lastTick = null;

    /**
     * The spawn callback receives peer and session and returns a transport.
     * Pass a monotonic timestamp to tick() and stop().
     */
    public function __construct(callable $spawn, ?callable $prefixFactory = null)
    {
        $this->spawn = $spawn;
        $prefix = $prefixFactory !== null ? $prefixFactory() : bin2hex(random_bytes(12));
        if (!is_string($prefix) || !preg_match('/^[a-f0-9]{24}$/D', $prefix)) {
            throw new InvalidArgumentException('Invalid FBB supervisor session prefix.');
        }
        $this->sessionPrefix = $prefix;
    }

    /** Start one child for a peer. A peer with an unreaped child cannot be restarted. */
    public function start(string $peer): string
    {
        $peer = strtoupper(trim($peer));
        if (isset($this->children[$peer])) throw new RuntimeException('FBB peer already has a child.');
        if (count($this->children) >= self::MAX_CHILDREN) throw new RuntimeException('FBB child limit reached.');
        if ($this->generationExhausted) throw new RuntimeException('FBB supervisor session IDs exhausted.');
        $session = $this->sessionPrefix . sprintf('%08x', $this->generation);
        $codec = new CM_FIDO_FBB_IPC_Codec($peer, $session);
        if ($this->generation === 2147483647) {
            $this->generationExhausted = true;
        } else {
            ++$this->generation;
        }
        $child = ($this->spawn)($peer, $session);
        if (!$child instanceof CM_FIDO_FBB_Child_Transport) {
            throw new RuntimeException('Invalid FBB child transport.');
        }
        $this->children[$peer] = [
            'session' => $session, 'codec' => $codec, 'child' => $child, 'output' => '',
            'stopping_at' => null, 'input_closed' => false, 'term_sent' => false, 'kill_sent' => false,
            'output_eof' => false, 'input_finished' => false, 'protocol_failed' => false,
            'exit' => null, 'exit_seen_at' => null, 'reason' => 'exited', 'output_truncated' => false,
        ];
        return $session;
    }

    /**
     * Return false if stopping or if the bounded output queue lacks space.
     * A rejected event does not consume an IPC sequence number.
     */
    public function enqueue(string $peer, string $type, string $payload): bool
    {
        $peer = strtoupper(trim($peer));
        if (!isset($this->children[$peer])) throw new InvalidArgumentException('FBB peer has no child.');
        $state = &$this->children[$peer];
        if ($state['stopping_at'] !== null || $state['exit'] !== null || $state['protocol_failed']) return false;
        $frame = $state['codec']->tryEncode($type, $payload, self::MAX_OUTPUT_BYTES - strlen($state['output']));
        if ($frame === null) return false;
        $state['output'] .= $frame;
        return true;
    }

    public function pendingBytes(string $peer): int
    {
        $peer = strtoupper(trim($peer));
        return isset($this->children[$peer]) ? strlen($this->children[$peer]['output']) : 0;
    }

    public function hasPeer(string $peer): bool
    {
        return isset($this->children[strtoupper(trim($peer))]);
    }

    /** Stop accepting new work, attempt to drain pending output, then escalate. */
    public function stop(string $peer, float $now): void
    {
        $this->checkTime($now);
        $peer = strtoupper(trim($peer));
        if (!isset($this->children[$peer])) return;
        if ($this->children[$peer]['stopping_at'] === null) {
            $this->children[$peer]['stopping_at'] = $now;
            $this->children[$peer]['reason'] = 'stopped';
        }
    }

    /** Request shutdown for all peers; call tick() until they are reaped. */
    public function stopAll(float $now): void
    {
        $this->checkTime($now);
        foreach (array_keys($this->children) as $peer) $this->stop((string) $peer, $now);
    }

    /** @return array<int, array<string, mixed>> Ordered message and lifecycle events. */
    public function tick(float $now): array
    {
        $this->checkTime($now);
        $events = [];
        foreach (array_keys($this->children) as $peer) {
            try {
                $this->pump($peer, $now, $events);
            } catch (CM_FIDO_FBB_IPC_Protocol_Error $error) {
                $this->failPeer($peer, $now, 'protocol_error', $events);
                $this->escalateAfterError($peer, $now, $events);
            } catch (Throwable $error) {
                // Never expose a peer's payload or exception text in lifecycle events.
                $this->failPeer($peer, $now, 'transport_error', $events);
                $this->escalateAfterError($peer, $now, $events);
            }
        }
        return $events;
    }

    private function checkTime(float $now): void
    {
        if (!is_finite($now) || ($this->lastTick !== null && $now < $this->lastTick)) {
            throw new InvalidArgumentException('FBB supervisor time must be monotonic.');
        }
        $this->lastTick = $now;
    }

    private function pump(string $peer, float $now, array &$events): void
    {
        $eventsBefore = count($events);
        $readProgress = false;
        $state = &$this->children[$peer];
        $child = $state['child'];
        if ($state['exit'] === null) {
            $status = $child->status();
            if (empty($status['running'])) {
                $state['exit'] = $status;
                $state['exit_seen_at'] = $now;
                if (!$state['input_closed']) {
                    $child->closeInput();
                    $state['input_closed'] = true;
                }
            }
        }
        $remaining = self::EVENTS_PER_PEER_TICK;
        $drained = false;
        if (!$state['protocol_failed']) {
            $drained = $this->drain($peer, $state, $events, $remaining);
        }
        if (!$state['output_eof'] && ($state['protocol_failed'] || $remaining > 0)) {
            $limit = $state['protocol_failed'] ? self::IO_QUANTUM
                : min(self::IO_QUANTUM, CM_FIDO_FBB_IPC_Codec::MAX_BUFFER_BYTES - $state['codec']->bufferedBytes());
            if ($limit <= 0) {
                $this->failPeer($peer, $now, 'input_backpressure_error', $events);
            } else {
                $bytes = $child->read($limit);
                $readProgress = is_string($bytes) && $bytes !== '';
                if ($bytes === false || strlen($bytes) > $limit) {
                    $this->failPeer($peer, $now, 'read_error', $events);
                } elseif (!$state['protocol_failed'] && $bytes !== '') {
                    $state['codec']->append($bytes);
                    $drained = $this->drain($peer, $state, $events, $remaining);
                }
                if ($child->outputEof()) $state['output_eof'] = true;
            }
        }
        if ($state['output_eof'] && !$state['input_finished'] && !$state['protocol_failed'] && $drained) {
            $state['codec']->finishInput();
            $state['input_finished'] = true;
        }
        if ($state['output_eof'] && $state['exit'] === null && $state['stopping_at'] === null) {
            $state['stopping_at'] = $now;
            $state['reason'] = 'output_closed';
        }
        // Do not write more work to a child that can no longer reply.
        if ($state['exit'] === null && $state['output'] !== '' && !$state['protocol_failed'] && !$state['output_eof']) {
            $chunk = substr($state['output'], 0, self::IO_QUANTUM);
            $written = $child->write($chunk);
            if ($written === false || $written < 0 || $written > strlen($chunk)) {
                $this->failPeer($peer, $now, 'write_error', $events);
            } elseif ($written > 0) {
                $state['output'] = (string) substr($state['output'], $written);
            }
        }
        if ($state['stopping_at'] !== null && !$state['input_closed']
            && ($state['output'] === '' || $state['protocol_failed'] || $state['output_eof'])) {
            $child->closeInput();
            $state['input_closed'] = true;
        }
        if ($state['exit'] === null && $state['stopping_at'] !== null) {
            $age = $now - $state['stopping_at'];
            if ($age >= self::TERM_AFTER && !$state['term_sent']) {
                $state['term_sent'] = true;
                if (!$child->signal(15)) $events[] = $this->event($peer, $state, 'signal_failed') + ['signal' => 15];
            }
            if ($age >= self::KILL_AFTER && !$state['kill_sent']) {
                $state['kill_sent'] = true;
                if (!$child->signal(9)) $events[] = $this->event($peer, $state, 'signal_failed') + ['signal' => 9];
            }
        }
        // Allow arbitrarily many bounded drain turns while output progresses.
        // The deadline applies only when an exited child's output is stalled.
        if ($state['exit'] !== null && ($readProgress || count($events) > $eventsBefore)) {
            $state['exit_seen_at'] = $now;
        }
        if ($state['exit'] !== null && !$state['output_eof']
            && $now - $state['exit_seen_at'] >= self::DRAIN_AFTER_EXIT) {
            $child->closeOutput();
            $state['output_eof'] = true;
            $state['output_truncated'] = true;
        }
        if ($state['exit'] !== null && $state['output_eof']
            && ($state['protocol_failed'] || $state['input_finished'] || $state['output_truncated'])) {
            $event = $this->event($peer, $state, 'child_exited') + [
                'reason' => $state['reason'], 'exit_code' => $state['exit']['exit_code'] ?? null,
                'signal' => $state['exit']['signal'] ?? null, 'unsent_bytes' => strlen($state['output']),
                'output_truncated' => $state['output_truncated'],
            ];
            $child->reap();
            unset($state, $this->children[$peer]);
            $events[] = $event;
        }
    }

    /** Return true only when no complete event remains buffered. */
    private function drain(string $peer, array &$state, array &$events, int &$remaining): bool
    {
        while ($remaining > 0) {
            $message = $state['codec']->next();
            if ($message === null) return true;
            --$remaining;
            $events[] = $this->event($peer, $state, 'message') + $message;
        }
        return false;
    }

    private function event(string $peer, array $state, string $name): array
    {
        return ['event' => $name, 'peer' => $peer, 'session' => $state['session']];
    }

    /** Escalation still runs when a transport's status or I/O method throws. */
    private function escalateAfterError(string $peer, float $now, array &$events): void
    {
        if (!isset($this->children[$peer])) return;
        $state = &$this->children[$peer];
        if (!$state['input_closed']) {
            try { $state['child']->closeInput(); $state['input_closed'] = true; } catch (Throwable $ignored) {}
        }
        $age = $now - (float) $state['stopping_at'];
        foreach ([[self::TERM_AFTER, 'term_sent', 15], [self::KILL_AFTER, 'kill_sent', 9]] as [$after, $flag, $signal]) {
            if ($age < $after || $state[$flag]) continue;
            $state[$flag] = true;
            try { $sent = $state['child']->signal($signal); } catch (Throwable $ignored) { $sent = false; }
            if (!$sent) $events[] = $this->event($peer, $state, 'signal_failed') + ['signal' => $signal];
        }
    }

    private function failPeer(string $peer, float $now, string $reason, array &$events): void
    {
        if (!isset($this->children[$peer]) || $this->children[$peer]['protocol_failed']) return;
        $state = &$this->children[$peer];
        $state['protocol_failed'] = true;
        $state['reason'] = $reason;
        if ($state['stopping_at'] === null) $state['stopping_at'] = $now;
        $events[] = $this->event($peer, $state, $reason);
    }
}
