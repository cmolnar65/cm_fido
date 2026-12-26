<?php
declare(strict_types=1);
require_once __DIR__ . '/../worker/class-cm-fido-fbb-receiver-coordinator.php';

function coordinator_check(bool $ok, string $label): void
{
    if (!$ok) throw new RuntimeException('FAIL: ' . $label);
    echo 'PASS: ' . $label . "\n";
}
function coordinator_throws(callable $f, string $label): void
{
    try { $f(); } catch (Throwable $e) { coordinator_check(true, $label); return; }
    coordinator_check(false, $label);
}
function coordinator_id(int $n): string { return '20261226010000-' . sprintf('%016x', $n); }
final class CoordinatorFakeChild implements CM_FIDO_FBB_Child_Transport
{
    public string $input = '';
    public string $written = '';
    public bool $running = true;
    public bool $eof = false;
    public bool $stalled = false;
    public function read(int $limit): string|false { $bytes = substr($this->input, 0, $limit); $this->input = substr($this->input, strlen($bytes)); return $bytes; }
    public function write(string $bytes): int|false { if ($this->stalled) return 0; $this->written .= $bytes; return strlen($bytes); }
    public function outputEof(): bool { return $this->eof && $this->input === ''; }
    public function status(): array { return ['running'=>$this->running, 'exit_code'=>$this->running ? null : 0, 'signal'=>null]; }
    public function closeInput(): void {}
    public function closeOutput(): void { $this->eof = true; $this->input = ''; }
    public function signal(int $signal): bool { if ($signal === 9) { $this->running = false; $this->eof = true; } return true; }
    public function reap(): void {}
}
$children = [];
$supervisor = new CM_FIDO_FBB_Child_Supervisor(static function ($peer, $session) use (&$children): CM_FIDO_FBB_Child_Transport {
    $child = new CoordinatorFakeChild(); $children[$peer] = $child; return $child;
}, static fn() => str_repeat('a', 24));
$blocked = true; $sends = [];
$coordinator = new CM_FIDO_FBB_Receiver_Coordinator($supervisor, static function ($peer, $bytes) use (&$blocked, &$sends): bool {
    if ($peer === 'K1ABC-1' && $blocked) return false;
    $sends[] = [$peer, $bytes]; return true;
});
$a = $coordinator->start('K1ABC-1');
$b = $coordinator->start('K2ABC-2');
coordinator_check($a !== $b, 'each peer gets a distinct supervised session');
coordinator_check($coordinator->submit('K1ABC-1', coordinator_id(1), "\0first")
    && $coordinator->submit('K2ABC-2', coordinator_id(2), 'second'), 'staged frames are submitted independently');
coordinator_throws(static fn() => $coordinator->submit('K2ABC-2', coordinator_id(1), 'duplicate'), 'one spool ID cannot belong to two peers');
$codecA = new CM_FIDO_FBB_IPC_Codec('K1ABC-1', $a);
$codecB = new CM_FIDO_FBB_IPC_Codec('K2ABC-2', $b);
$children['K1ABC-1']->input = $codecA->encode('send_application', 'first reply')
    . $codecA->encode('frame_durable', json_encode([coordinator_id(1)]));
$children['K2ABC-2']->input = $codecB->encode('send_application', 'second reply')
    . $codecB->encode('frame_durable', json_encode([coordinator_id(2)]));
$coordinator->tick(1.0);
coordinator_check($coordinator->status('K1ABC-1')['reported_durable'] === []
    && $coordinator->status('K2ABC-2')['reported_durable'] === [coordinator_id(2)], 'blocked peer does not prevent another peer progressing');
$blocked = false;
$coordinator->tick(2.0);
coordinator_check($coordinator->status('K1ABC-1')['reported_durable'] === [coordinator_id(1)]
    && $sends === [['K2ABC-2','second reply'], ['K1ABC-1','first reply']], 'unblocked action precedes its durable report');
coordinator_check($coordinator->status('K1ABC-1')['outstanding'] === [coordinator_id(1)], 'reported frame remains staged');
coordinator_throws(static fn() => $coordinator->retire('K1ABC-1'), 'running child cannot be retired');

$c = $coordinator->start('K3ABC-3');
$children['K3ABC-3']->stalled = true;
$count = 0;
for ($i=10; $i<20; ++$i) {
    if (!$coordinator->submit('K3ABC-3', coordinator_id($i), str_repeat('x', 47000))) break;
    ++$count;
}
coordinator_check($count > 0 && $count < 10 && count($coordinator->status('K3ABC-3')['outstanding']) === $count, 'rejected backpressure does not register a frame');
$coordinator->tick(3.0);
$children['K3ABC-3']->running = false; $children['K3ABC-3']->eof = true;
$coordinator->tick(4.0);
$retired = $coordinator->retire('K3ABC-3');
coordinator_check($retired['reason'] === 'child_exited' && count($retired['outstanding']) === $count, 'child exit retains unresolved frames for recovery');
coordinator_check($coordinator->status('K2ABC-2')['state'] === 'running', 'child exit does not stop another peer');

$d = $coordinator->start('K5ABC-5');
$coordinator->submit('K5ABC-5', coordinator_id(30), 'data');
$badCodec = new CM_FIDO_FBB_IPC_Codec('K5ABC-5', $d);
$children['K5ABC-5']->input = $badCodec->encode('unexpected', 'bad');
$notices = $coordinator->tick(4.5);
coordinator_check($coordinator->status('K5ABC-5')['reason'] === 'dispatch_input_failed'
    && $coordinator->status('K5ABC-5')['outstanding'] === [coordinator_id(30)]
    && in_array('receiver_channel_failed', array_column($notices, 'event'), true), 'invalid child event stops only its channel and retains staged frame');
coordinator_check($coordinator->status('K2ABC-2')['state'] === 'running', 'invalid child event does not affect another peer');

$coordinator->stop('K1ABC-1', 5.0);
$children['K1ABC-1']->running = false; $children['K1ABC-1']->eof = true;
$coordinator->tick(6.0);
$saved = $coordinator->retire('K1ABC-1');
coordinator_check($saved['outstanding'] === [coordinator_id(1)] && $saved['reported_durable'] === [coordinator_id(1)], 'retirement reports work without deleting spool records');
$fresh = $coordinator->start('K1ABC-1');
coordinator_check($fresh !== $a, 'explicit restart uses a fresh session');

$errors = [];
$failureSupervisor = new CM_FIDO_FBB_Child_Supervisor(static function ($peer, $session) use (&$errors): CM_FIDO_FBB_Child_Transport {
    $errors[$peer] = new CoordinatorFakeChild(); return $errors[$peer];
}, static fn() => str_repeat('b', 24));
$failureCoordinator = new CM_FIDO_FBB_Receiver_Coordinator($failureSupervisor, static function (): bool { throw new RuntimeException('unknown send'); });
$failureSession = $failureCoordinator->start('K6ABC-6');
$failureCoordinator->submit('K6ABC-6', coordinator_id(31), 'frame');
$failureCodec = new CM_FIDO_FBB_IPC_Codec('K6ABC-6', $failureSession);
$errors['K6ABC-6']->input = $failureCodec->encode('send_application', 'reply')
    . $failureCodec->encode('frame_durable', json_encode([coordinator_id(31)]));
$failureCoordinator->tick(1.0);
$failureStatus = $failureCoordinator->status('K6ABC-6');
coordinator_check($failureStatus['reason'] === 'dispatch_failed' && $failureStatus['reported_durable'] === []
    && $failureStatus['outstanding'] === [coordinator_id(31)], 'unknown send outcome stops peer and keeps its frame staged');

if (PHP_SAPI === 'cli' && function_exists('proc_open') && function_exists('proc_get_status')
    && function_exists('proc_terminate') && function_exists('proc_close')) {
    $base = sys_get_temp_dir() . '/fbb-coordinator-' . bin2hex(random_bytes(8));
    $root = $base . '/wp'; $spool = $base . '/spool';
    if (!mkdir($root, 0700, true) || !mkdir($spool, 0700, true)) throw new RuntimeException('Cannot create native fixture directories');
    $wpStub = <<<'PHP'
<?php
define('ABSPATH', __DIR__ . '/');
class wpdb { public function prepare($query, ...$args) { return $query; } public function get_col($query): array { return []; } }
class CM_FIDO_Packet_Bulletins { public static function incoming_table(): string { return 'fixture_incoming'; } }
function get_option($name, $default = false) { return $default; }
$wpdb = new wpdb();
PHP;
    if (file_put_contents($root . '/wp-load.php', $wpStub) === false) throw new RuntimeException('Cannot create native WordPress fixture');
    $nativeSupervisor = new CM_FIDO_FBB_Child_Supervisor(static function ($call, $session) use ($root, $spool): CM_FIDO_FBB_Child_Transport {
        return CM_FIDO_FBB_Native_Child::launch([PHP_BINARY, __DIR__ . '/../worker/cm-fido-fbb-receiver-child.php',
            '--wp-path=' . $root, '--spool=' . $spool, '--local-call=KO4YAW-7'], $call, $session);
    });
    $nativeSends = [];
    $native = new CM_FIDO_FBB_Receiver_Coordinator($nativeSupervisor, static function ($peer, $bytes) use (&$nativeSends): bool {
        $nativeSends[] = [$peer, $bytes]; return true;
    });
    $peer = 'K4ABC-4';
    try {
        $native->start($peer);
        coordinator_check($native->submit($peer, coordinator_id(50), "BBS\r"), 'native coordinator submits frame to WordPress receiver child');
        $deadline = microtime(true) + 10;
        while ($native->status($peer)['reported_durable'] === [] && microtime(true) < $deadline) {
            $native->tick(hrtime(true) / 1e9); usleep(10000);
        }
        coordinator_check(count($nativeSends) === 1 && str_contains($nativeSends[0][1], '[BPQ-0.1.1.0-B2F]')
            && $native->status($peer)['reported_durable'] === [coordinator_id(50)], 'native coordinator dispatches actual receiver greeting and durable report');
        coordinator_check($native->status($peer)['outstanding'] === [coordinator_id(50)], 'native coordinator leaves frame staged');
    } finally {
        $native->stop($peer, hrtime(true) / 1e9);
        $deadline = microtime(true) + 10;
        while ($native->status($peer)['child_running'] && microtime(true) < $deadline) { $native->tick(hrtime(true) / 1e9); usleep(10000); }
        foreach ((array) glob($spool . '/.fbb-sessions/*') as $file) @unlink($file);
        @rmdir($spool . '/.fbb-sessions'); @unlink($root . '/wp-load.php'); @rmdir($root); @rmdir($spool); @rmdir($base);
    }
    coordinator_check(!$native->status($peer)['child_running'], 'native receiver child is reaped');
    $native->retire($peer);
} else {
    echo "SKIP: native coordinator requires CLI PHP and enabled proc functions\n";
}
echo "PASS: FBB receiver coordinator checks\n";
