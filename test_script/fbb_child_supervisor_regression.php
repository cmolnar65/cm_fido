<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/worker/class-cm-fido-fbb-child-supervisor.php';

function check_supervisor(bool $ok, string $label): void
{
    if (!$ok) throw new RuntimeException('FAIL: ' . $label);
    echo 'PASS: ' . $label . "\n";
}
function reject_supervisor(callable $operation, string $label): void
{
    try { $operation(); } catch (InvalidArgumentException | RuntimeException $error) {
        check_supervisor(true, $label);
        return;
    }
    throw new RuntimeException('FAIL: ' . $label);
}

/** Deterministic nonblocking transport for scheduling and failure tests. */
final class Fake_FBB_Child implements CM_FIDO_FBB_Child_Transport
{
    public string $incoming = '';
    public string $written = '';
    public int $writeLimit = 8192;
    public int $readLimit = 8192;
    public bool $running = true;
    public bool $throwStatus = false;
    public bool $failSignals = false;
    public bool $remoteOutputClosed = false;
    public bool $inputClosed = false;
    public bool $reaped = false;
    public array $signals = [];
    public function read(int $limit): string|false {
        $length = min($limit, $this->readLimit);
        $part = substr($this->incoming, 0, $length);
        $this->incoming = (string) substr($this->incoming, strlen($part));
        return $part;
    }
    public function write(string $bytes): int|false {
        $part = substr($bytes, 0, $this->writeLimit);
        $this->written .= $part;
        return strlen($part);
    }
    public function outputEof(): bool { return $this->remoteOutputClosed && $this->incoming === ''; }
    public function status(): array {
        if ($this->throwStatus) throw new RuntimeException('simulated status failure');
        return ['running' => $this->running, 'exit_code' => $this->running ? null : 0, 'signal' => null];
    }
    public function closeInput(): void { $this->inputClosed = true; }
    public function closeOutput(): void { $this->remoteOutputClosed = true; $this->incoming = ''; }
    public function signal(int $signal): bool {
        $this->signals[] = $signal;
        if ($this->failSignals) return false;
        if ($signal === 9) { $this->running = false; $this->remoteOutputClosed = true; $this->throwStatus = false; }
        return true;
    }
    public function reap(): void { if ($this->running) throw new RuntimeException('still running'); $this->reaped = true; }
}
$children = [];
$spawn = static function(string $peer, string $session) use (&$children): CM_FIDO_FBB_Child_Transport {
    $child = new Fake_FBB_Child();
    $children[$peer][] = $child;
    return $child;
};
$supervisor = new CM_FIDO_FBB_Child_Supervisor($spawn, static fn(): string => str_repeat('a', 24));
$sessionA = $supervisor->start('kc2njv-8');
$sessionB = $supervisor->start('KE0GB-7');
$a = $children['KC2NJV-8'][0];
$b = $children['KE0GB-7'][0];
check_supervisor(strlen($sessionA) === 32 && $sessionA !== $sessionB, 'each peer has a distinct session identity');
reject_supervisor(static fn() => $supervisor->start('KC2NJV-8'), 'a peer cannot have two live children');
$a->writeLimit = 0;
$payload = str_repeat('x', CM_FIDO_FBB_IPC_Codec::MAX_PAYLOAD_BYTES);
$accepted = 0;
while ($accepted < 10 && $supervisor->enqueue('KC2NJV-8', 'information', $payload)) ++$accepted;
check_supervisor($accepted > 0 && $accepted < 10
    && $supervisor->pendingBytes('KC2NJV-8') <= CM_FIDO_FBB_Child_Supervisor::MAX_OUTPUT_BYTES,
    'slow peer output is bounded and applies backpressure');
check_supervisor(!$supervisor->enqueue('KC2NJV-8', 'information', $payload), 'full queue rejects another event');
check_supervisor($supervisor->enqueue('KE0GB-7', 'information', 'other peer'), 'another peer can still queue');
$now = 100.0;
$supervisor->tick($now);
check_supervisor($a->written === '' && $b->written !== '', 'blocked child does not prevent another child from writing');

$a->writeLimit = 8192;
for ($i = 0; $i < 100 && $supervisor->pendingBytes('KC2NJV-8') > 0; ++$i) {
    $now += 0.1;
    $supervisor->tick($now);
}
check_supervisor($supervisor->pendingBytes('KC2NJV-8') === 0, 'partial writes eventually drain the bounded queue');
check_supervisor($supervisor->enqueue('KC2NJV-8', 'information', 'after pressure'), 'peer accepts work again after drain');
for ($i = 0; $i < 10 && $supervisor->pendingBytes('KC2NJV-8') > 0; ++$i) {
    $now += 0.1;
    $supervisor->tick($now);
}
$decode = new CM_FIDO_FBB_IPC_Codec('KC2NJV-8', $sessionA);
$decode->append($a->written);
$count = 0;
while (($event = $decode->next()) !== null) {
    ++$count;
    check_supervisor($event['seq'] === $count, 'backpressure and partial writes preserve sequence ' . $count);
}
check_supervisor($count === $accepted + 1, 'all accepted events and only accepted events were written');

$remoteB = new CM_FIDO_FBB_IPC_Codec('KE0GB-7', $sessionB);
$b->incoming = $remoteB->encode('result', "\x00\xffother");
$b->readLimit = 3;
$messages = [];
for ($i = 0; $i < 200 && !$messages; ++$i) {
    $now += 0.1;
    foreach ($supervisor->tick($now) as $event) if ($event['event'] === 'message') $messages[] = $event;
}
check_supervisor(count($messages) === 1 && $messages[0]['peer'] === 'KE0GB-7'
    && $messages[0]['payload'] === "\x00\xffother", 'fragmented child output is decoded independently');
$b->running = false;
$b->remoteOutputClosed = true;
$now += 0.1;
$events = $supervisor->tick($now);
$exited = array_values(array_filter($events, static fn(array $e): bool => $e['event'] === 'child_exited' && $e['peer'] === 'KE0GB-7'));
check_supervisor(count($exited) === 1 && !$supervisor->hasPeer('KE0GB-7') && $b->reaped,
    'exited child is drained and reaped');
$restarted = $supervisor->start('KE0GB-7');
check_supervisor($restarted !== $sessionB, 'restarting a peer receives a fresh session identity');
$replacement = $children['KE0GB-7'][1];
$replacement->incoming = $remoteB->encode('result', 'stale');
$now += 0.1;
$events = $supervisor->tick($now);
$staleErrors = array_values(array_filter($events, static fn(array $e): bool =>
    $e['event'] === 'protocol_error' && $e['peer'] === 'KE0GB-7'));
check_supervisor(count($staleErrors) === 1 && $supervisor->hasPeer('KC2NJV-8'),
    'stale output from an old session is rejected without stopping another peer');

$sessionBad = $supervisor->start('N2MH-7');
$bad = $children['N2MH-7'][0];
$remoteBad = new CM_FIDO_FBB_IPC_Codec('N2MH-7', $sessionBad);
$bad->incoming = $remoteBad->encode('result', 'accepted frame') . "bad json\n";
$now += 0.1;
$events = $supervisor->tick($now);
$names = array_column($events, 'event');
check_supervisor(in_array('message', $names, true) && in_array('protocol_error', $names, true),
    'a later protocol error does not hide an earlier valid message');
check_supervisor($supervisor->hasPeer('KC2NJV-8'), 'protocol error does not stop another peer');
$bad->running = false;
$bad->remoteOutputClosed = true;
$now += 0.1;
$events = $supervisor->tick($now);
$exited = array_values(array_filter($events, static fn(array $e): bool => $e['event'] === 'child_exited' && $e['peer'] === 'N2MH-7'));
check_supervisor(count($exited) === 1 && $exited[0]['reason'] === 'protocol_error', 'failed child reports its protocol error and is reaped');

$sessionDrain = $supervisor->start('K0WL-7');
$drain = $children['K0WL-7'][0];
$remoteDrain = new CM_FIDO_FBB_IPC_Codec('K0WL-7', $sessionDrain);
for ($i = 0; $i < 40; ++$i) $drain->incoming .= $remoteDrain->encode('result', (string) $i);
$drain->running = false;
// A descendant holds stdout open: read progress must extend the drain deadline.
$drainedMessages = 0;
for ($i = 0; $i < 3; ++$i) {
    $now += 6.0;
    foreach ($supervisor->tick($now) as $event) if ($event['event'] === 'message' && $event['peer'] === 'K0WL-7') ++$drainedMessages;
}
check_supervisor($drainedMessages === 40 && $supervisor->hasPeer('K0WL-7'), 'exited child output drains in bounded turns while progress continues');
$now += 6.0;
$events = $supervisor->tick($now);
$exited = array_values(array_filter($events, static fn(array $e): bool => $e['event'] === 'child_exited' && $e['peer'] === 'K0WL-7'));
check_supervisor(count($exited) === 1 && $exited[0]['output_truncated'], 'stalled output is reported and does not hold a child slot forever');

$sessionTruncated = $supervisor->start('N5CTS-11');
$truncated = $children['N5CTS-11'][0];
$truncatedCodec = new CM_FIDO_FBB_IPC_Codec('N5CTS-11', $sessionTruncated);
$truncated->incoming = substr($truncatedCodec->encode('result', 'partial'), 0, -3);
$truncated->running = false;
$truncated->remoteOutputClosed = true;
$now += 0.1;
$events = $supervisor->tick($now);
check_supervisor(in_array('protocol_error', array_column($events, 'event'), true), 'EOF in a partial child frame reports a protocol error');
$now += 0.1;
$events = $supervisor->tick($now);
$exited = array_values(array_filter($events, static fn(array $e): bool => $e['event'] === 'child_exited' && $e['peer'] === 'N5CTS-11'));
check_supervisor(count($exited) === 1 && $exited[0]['reason'] === 'protocol_error', 'truncated child is reaped without reporting success');

$supervisor->start('N2NOV-7');
$stuck = $children['N2NOV-7'][0];
$stuck->writeLimit = 0;
check_supervisor($supervisor->enqueue('N2NOV-7', 'information', 'undelivered'), 'stuck child accepts bounded work');
$supervisor->stop('N2NOV-7', $now);
check_supervisor(!$supervisor->enqueue('N2NOV-7', 'information', 'late'), 'stopping child does not accept new work');
$supervisor->tick($now);
check_supervisor(!$stuck->inputClosed, 'graceful stop initially waits for pending output');
$now += 3.0;
$supervisor->tick($now);
$now += 3.0;
$supervisor->tick($now);
check_supervisor($stuck->signals === [15, 9], 'stuck child is terminated and then killed after the grace period');
$now += 0.1;
$events = $supervisor->tick($now);
$exited = array_values(array_filter($events, static fn(array $e): bool => $e['event'] === 'child_exited' && $e['peer'] === 'N2NOV-7'));
check_supervisor(count($exited) === 1 && $exited[0]['unsent_bytes'] > 0, 'child exit reports bytes not delivered to the process');
check_supervisor($supervisor->hasPeer('KC2NJV-8'), 'forced stop leaves another peer running');
$supervisor->start('W2AW-1');
$closedOutput = $children['W2AW-1'][0];
$closedOutput->remoteOutputClosed = true;
check_supervisor($supervisor->enqueue('W2AW-1', 'information', 'unsent'), 'work can be queued before output closure is observed');
$now += 0.1;
$supervisor->tick($now);
check_supervisor($closedOutput->written === '' && $closedOutput->inputClosed,
    'no further work is written after child output reaches EOF');
$closedOutput->running = false;
$now += 0.1;
$events = $supervisor->tick($now);
$exited = array_values(array_filter($events, static fn(array $e): bool => $e['event'] === 'child_exited' && $e['peer'] === 'W2AW-1'));
check_supervisor(count($exited) === 1 && $exited[0]['reason'] === 'output_closed' && $exited[0]['unsent_bytes'] > 0,
    'output closure reports work left in the supervisor queue');

$supervisor->start('W1AW-1');
$statusError = $children['W1AW-1'][0];
$statusError->throwStatus = true;
$now += 0.1;
$events = $supervisor->tick($now);
check_supervisor(in_array('transport_error', array_column($events, 'event'), true), 'transport failure is reported for its peer');
$now += 3.0;
$supervisor->tick($now);
$now += 3.0;
$supervisor->tick($now);
check_supervisor($statusError->signals === [15, 9], 'status failures still allow termination escalation');
$now += 0.1;
$events = $supervisor->tick($now);
$exited = array_values(array_filter($events, static fn(array $e): bool => $e['event'] === 'child_exited' && $e['peer'] === 'W1AW-1'));
check_supervisor(count($exited) === 1 && $exited[0]['reason'] === 'transport_error', 'transport-failed child is reaped after it exits');
check_supervisor($supervisor->hasPeer('KC2NJV-8'), 'a transport exception does not stop another peer');

$supervisor->start('W3AW-1');
$signalFailure = $children['W3AW-1'][0];
$signalFailure->failSignals = true;
$supervisor->stop('W3AW-1', $now);
$now += 3.0;
$events = $supervisor->tick($now);
$signalEvents = array_values(array_filter($events, static fn(array $e): bool =>
    $e['event'] === 'signal_failed' && $e['peer'] === 'W3AW-1' && $e['signal'] === 15));
check_supervisor(count($signalEvents) === 1 && $supervisor->hasPeer('KC2NJV-8'),
    'failed termination is reported without stopping another peer');
$signalFailure->running = false;
$signalFailure->remoteOutputClosed = true;
$now += 0.1;
$supervisor->tick($now);

$spawnIsolation = new CM_FIDO_FBB_Child_Supervisor(
    static function(string $call, string $session): CM_FIDO_FBB_Child_Transport {
        if ($call === 'N0BAD') throw new RuntimeException('simulated spawn failure');
        return new Fake_FBB_Child();
    },
    static fn(): string => str_repeat('c', 24)
);
$spawnIsolation->start('N0GOOD');
reject_supervisor(static fn() => $spawnIsolation->start('N0BAD'), 'child startup failure is reported');
check_supervisor($spawnIsolation->hasPeer('N0GOOD') && !$spawnIsolation->hasPeer('N0BAD'),
    'startup failure does not occupy a peer or disturb another child');

$many = new CM_FIDO_FBB_Child_Supervisor(static fn(string $peer, string $session): CM_FIDO_FBB_Child_Transport => new Fake_FBB_Child(), static fn(): string => str_repeat('b', 24));
for ($i = 0; $i < CM_FIDO_FBB_Child_Supervisor::MAX_CHILDREN; ++$i) $many->start(sprintf('P%05d', $i));
reject_supervisor(static fn() => $many->start('P99999'), 'concurrent children are bounded');
$many->stopAll(1.0);
check_supervisor(!$many->enqueue('P00000', 'information', 'late') && !$many->enqueue('P00001', 'information', 'late'),
    'stopAll stops new work for every peer');

reject_supervisor(static fn() => $supervisor->tick(NAN), 'invalid clock value is rejected');
reject_supervisor(static fn() => $supervisor->tick($now - 1), 'backwards clock is rejected');

if (PHP_SAPI === 'cli' && function_exists('proc_open') && function_exists('proc_get_status')
    && function_exists('proc_terminate') && function_exists('proc_close')) {
    // proc_open's raw pipe streams may not implement stdio write-buffer tuning.
    // Probe that capability independently; it must not gate child startup.
    $probePipes = [];
    $probe = proc_open([PHP_BINARY, '-r', 'usleep(2000000);'],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'a']], $probePipes);
    if (!is_resource($probe) || !isset($probePipes[0], $probePipes[1])) {
        throw new RuntimeException('FAIL: could not start native pipe capability probe');
    }
    try {
        $probeInput = @stream_set_blocking($probePipes[0], false);
        $probeOutput = @stream_set_blocking($probePipes[1], false);
        $optionalWriteBuffer = @stream_set_write_buffer($probePipes[0], 0);
    } finally {
        foreach ($probePipes as $pipe) if (is_resource($pipe)) fclose($pipe);
        proc_terminate($probe, 9);
        proc_close($probe);
    }
    check_supervisor($probeInput && $probeOutput, 'native child pipes support nonblocking mode');
    echo 'INFO: optional pipe write-buffer tuning returned ' . $optionalWriteBuffer . "\n";
    $native = new CM_FIDO_FBB_Child_Supervisor(
        static function(string $call, string $session): CM_FIDO_FBB_Child_Transport {
            $command = [PHP_BINARY, __DIR__ . '/fixtures/fbb_ipc_echo_child.php'];
            if ($call === 'K3ABC-3') $command[] = 'stall';
            return CM_FIDO_FBB_Native_Child::launch($command, $call, $session);
        }
    );
    $native->start('K1ABC-1');
    $native->start('K2ABC-2');
    if ($optionalWriteBuffer !== 0) {
        check_supervisor($native->hasPeer('K1ABC-1') && $native->hasPeer('K2ABC-2'),
            'native children start when optional write-buffer tuning is unsupported');
    }
    check_supervisor($native->enqueue('K1ABC-1', 'information', "\x00first")
        && $native->enqueue('K2ABC-2', 'information', "\xffsecond"), 'native children accept independent work');
    $received = [];
    $deadline = microtime(true) + 10;
    while (count($received) < 2 && microtime(true) < $deadline) {
        foreach ($native->tick(hrtime(true) / 1e9) as $event) {
            if ($event['event'] === 'message') $received[$event['peer']] = $event['payload'];
        }
        usleep(10000);
    }
    check_supervisor(($received['K1ABC-1'] ?? '') === "\x00first" && ($received['K2ABC-2'] ?? '') === "\xffsecond",
        'two native subprocesses exchange binary-safe frames');
    $native->start('K3ABC-3');
    $large = str_repeat('z', CM_FIDO_FBB_IPC_Codec::MAX_PAYLOAD_BYTES);
    $queued = 0;
    while ($queued < 10 && $native->enqueue('K3ABC-3', 'information', $large)) ++$queued;
    check_supervisor($queued > 0 && $queued < 10, 'native slow child reaches bounded backpressure');
    check_supervisor($native->enqueue('K1ABC-1', 'information', 'fast while other child is stalled'),
        'another native child accepts work during backpressure');
    $fast = false;
    $deadline = microtime(true) + 5;
    while (!$fast && microtime(true) < $deadline) {
        foreach ($native->tick(hrtime(true) / 1e9) as $event) {
            if ($event['event'] === 'message' && $event['peer'] === 'K1ABC-1'
                && $event['payload'] === 'fast while other child is stalled') $fast = true;
        }
        usleep(10000);
    }
    check_supervisor($fast && $native->pendingBytes('K3ABC-3') > 0,
        'native stalled child does not block a different peer');

    $native->stopAll(hrtime(true) / 1e9);
    $nativeExits = [];
    $deadline = microtime(true) + 10;
    while (($native->hasPeer('K1ABC-1') || $native->hasPeer('K2ABC-2') || $native->hasPeer('K3ABC-3'))
        && microtime(true) < $deadline) {
        foreach ($native->tick(hrtime(true) / 1e9) as $event) {
            if ($event['event'] === 'child_exited') $nativeExits[$event['peer']] = $event;
        }
        usleep(10000);
    }
    check_supervisor(!$native->hasPeer('K1ABC-1') && !$native->hasPeer('K2ABC-2') && !$native->hasPeer('K3ABC-3'),
        'native subprocesses stop and are reaped');
    check_supervisor(($nativeExits['K3ABC-3']['unsent_bytes'] ?? 0) > 0,
        'native stalled child reports queued bytes that were not written');
} else {
    echo "SKIP: native child-process checks require CLI PHP and enabled proc functions\n";
}
echo "PASS: FBB child supervisor checks\n";
