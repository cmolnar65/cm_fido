<?php
declare(strict_types=1);

require_once __DIR__ . '/../worker/class-cm-fido-fbb-parent-dispatch.php';
require_once __DIR__ . '/../worker/class-cm-fido-fbb-child-supervisor.php';
require_once __DIR__ . '/../worker/cm-fido-ax25-link-engine.php';

function parent_check(bool $value, string $label): void
{
    if (!$value) throw new RuntimeException('FAIL: ' . $label);
    echo 'PASS: ' . $label . "\n";
}
function parent_throws(callable $action, string $label): void
{
    try { $action(); } catch (Throwable $error) { parent_check(true, $label); return; }
    parent_check(false, $label);
}
function parent_event(string $peer, string $session, int $seq, string $type, string $payload): array
{
    return ['event'=>'message','peer'=>$peer,'session'=>$session,'seq'=>$seq,'type'=>$type,'payload'=>$payload];
}
function cm_fido_axip_crc(string $bytes): int
{
    $crc = 0xffff;
    foreach (unpack('C*', $bytes) as $byte) {
        $crc ^= $byte;
        for ($i=0; $i<8; ++$i) $crc = ($crc & 1) ? (($crc >> 1) ^ 0x8408) : ($crc >> 1);
    }
    return $crc;
}
$peer = 'K1ABC-1'; $session = str_repeat('a', 32); $id = '20261226010000-0000000000000001';
$allow = false; $sent = [];
$dispatch = new CM_FIDO_FBB_Parent_Dispatch($peer, $session, static function ($call, $bytes) use (&$allow, &$sent): bool {
    if (!$allow) return false;
    $sent[] = [$call, $bytes];
    return true;
});
$dispatch->register($id);
$dispatch->accept(parent_event($peer, $session, 1, 'send_application', "hello\0\xff"));
$dispatch->accept(parent_event($peer, $session, 2, 'frame_durable', json_encode([$id])));
parent_check($dispatch->pump() === 0 && $dispatch->readyForCleanup() === [] && count($sent) === 0, 'blocked link holds send and durable reply in order');
$allow = true;
parent_check($dispatch->pump() === 2 && $sent === [[$peer, "hello\0\xff"]], 'accepted send preserves binary data');
parent_check($dispatch->readyForCleanup() === [$id] && $dispatch->outstanding() === [$id], 'accepted durable ID still requires parent cleanup');
$dispatch->cleaned($id);
parent_check($dispatch->outstanding() === [], 'successful cleanup clears only its ID');
$dispatch->pump();
parent_check(count($sent) === 1, 'accepted send is not repeated on later pumps');

$wrong = new CM_FIDO_FBB_Parent_Dispatch($peer, $session, static fn() => true);
parent_throws(static fn() => $wrong->accept(parent_event('K2ABC-2', $session, 1, 'send_application', 'x')), 'another peer is rejected');
parent_check($wrong->failed(), 'invalid child event fails the channel');
$stale = new CM_FIDO_FBB_Parent_Dispatch($peer, $session, static fn() => true);
parent_throws(static fn() => $stale->accept(parent_event($peer, str_repeat('b',32), 1, 'send_application', 'x')), 'stale child session is rejected');
$replay = new CM_FIDO_FBB_Parent_Dispatch($peer, $session, static fn() => true);
$replay->accept(parent_event($peer, $session, 1, 'send_application', 'x'));
parent_throws(static fn() => $replay->accept(parent_event($peer, $session, 1, 'send_application', 'x')), 'replayed sequence is rejected');
$unknown = new CM_FIDO_FBB_Parent_Dispatch($peer, $session, static fn() => true);
$unknown->accept(parent_event($peer, $session, 1, 'frame_durable', json_encode([$id])));
parent_throws(static fn() => $unknown->pump(), 'unregistered durable ID fails closed');
parent_check($unknown->readyForCleanup() === [], 'unknown durable ID cannot authorize cleanup');
$uncertain = new CM_FIDO_FBB_Parent_Dispatch($peer, $session, static function (): bool { throw new RuntimeException('unknown'); });
$uncertain->register($id);
$uncertain->accept(parent_event($peer, $session, 1, 'send_application', 'x'));
$uncertain->accept(parent_event($peer, $session, 2, 'frame_durable', json_encode([$id])));
parent_throws(static fn() => $uncertain->pump(), 'send exception fails the channel with unknown outcome');
parent_throws(static fn() => $uncertain->pump(), 'uncertain send is not retried');
parent_check($uncertain->readyForCleanup() === [] && $uncertain->outstanding() === [$id], 'uncertain send retains staged frame');
$full = new CM_FIDO_FBB_Parent_Dispatch($peer, $session, static fn() => false);
for ($i=1; $i<=CM_FIDO_FBB_Parent_Dispatch::MAX_EVENTS; ++$i) $full->accept(parent_event($peer, $session, $i, 'send_application', 'x'));
parent_throws(static fn() => $full->accept(parent_event($peer, $session, 65, 'send_application', 'x')), 'event count is bounded');
$byteFull = new CM_FIDO_FBB_Parent_Dispatch($peer, $session, static fn() => false);
for ($i=1; $i<=4; ++$i) $byteFull->accept(parent_event($peer, $session, $i, 'send_application', str_repeat('x', 65536)));
parent_check($byteFull->queuedBytes() === CM_FIDO_FBB_Parent_Dispatch::MAX_BYTES, 'queued child data reaches the byte limit exactly');
parent_throws(static fn() => $byteFull->accept(parent_event($peer, $session, 5, 'send_application', 'x')), 'queued child data cannot exceed the byte limit');
$boundedPump = new CM_FIDO_FBB_Parent_Dispatch($peer, $session, static fn() => true);
for ($i=1; $i<=20; ++$i) $boundedPump->accept(parent_event($peer, $session, $i, 'send_application', 'x'));
parent_check($boundedPump->pump() === 16 && $boundedPump->pump() === 4, 'parent pump limits work per peer');
$other = new CM_FIDO_FBB_Parent_Dispatch('K2ABC-2', $session, static fn() => true);
$other->accept(parent_event('K2ABC-2', $session, 1, 'send_application', 'x'));
parent_check($other->pump() === 1, 'one failed peer does not block another');

// Exercise the real AX.25 sendApplication callback before and after SABM.
$link = new CM_FIDO_AX25_Link_Engine('KO4YAW-7', 1, '');
$live = new CM_FIDO_FBB_Parent_Dispatch($peer, $session, [$link, 'sendApplication']);
$live->register($id);
$live->accept(parent_event($peer, $session, 1, 'send_application', "FQ\r"));
$live->accept(parent_event($peer, $session, 2, 'frame_durable', json_encode([$id])));
parent_check($live->pump() === 0 && $live->readyForCleanup() === [], 'disconnected real AX.25 link blocks the durable report');
$frame = ['source'=>$peer, 'destination'=>'KO4YAW-7', 'address_count'=>2, 'frame'=>str_repeat("\0",14)."\x2f"];
$link->handle($frame, $peer, static fn() => true, static function (): void {});
parent_check($live->pump() === 2 && $live->readyForCleanup() === [$id], 'connected AX.25 link accepts action before durable report');
$reflection = new ReflectionProperty(CM_FIDO_AX25_Link_Engine::class, 'links');
if (PHP_VERSION_ID < 80100) $reflection->setAccessible(true);
$links = $reflection->getValue($link);
parent_check(($links[$peer]['application_queue'][0] ?? '') === "\xf0FQ\r", 'real AX.25 engine owns the queued application bytes');

if (PHP_SAPI === 'cli' && function_exists('proc_open') && function_exists('proc_get_status')
    && function_exists('proc_terminate') && function_exists('proc_close')) {
    $base = sys_get_temp_dir() . '/fbb-parent-dispatch-' . bin2hex(random_bytes(8));
    if (!mkdir($base, 0700, true)) throw new RuntimeException('Cannot create temporary fixture directory');
    $supervisor = new CM_FIDO_FBB_Child_Supervisor(static function ($call, $token) use ($base): CM_FIDO_FBB_Child_Transport {
        return CM_FIDO_FBB_Native_Child::launch([PHP_BINARY, __DIR__ . '/fixtures/fbb_receiver_child.php', $base], $call, $token);
    });
    $remote = 'K2ABC-2';
    try {
        $token = $supervisor->start($remote);
        $engine = new CM_FIDO_AX25_Link_Engine('KO4YAW-7', 1, '');
        $parent = new CM_FIDO_FBB_Parent_Dispatch($remote, $token, [$engine, 'sendApplication']);
        $payload = json_encode(['id'=>$id, 'bytes'=>base64_encode("BBS\r"), 'reverse'=>null], JSON_UNESCAPED_SLASHES);
        parent_check($supervisor->enqueue($remote, 'frame_input', $payload), 'native child accepts staged frame');
        $parent->register($id);
        $deadline = microtime(true) + 10;
        while ($parent->queuedEvents() < 2 && microtime(true) < $deadline) {
            foreach ($supervisor->tick(hrtime(true) / 1e9) as $event) if ($event['event'] === 'message') $parent->accept($event);
            usleep(10000);
        }
        parent_check($parent->queuedEvents() === 2 && $parent->pump() === 0 && $parent->readyForCleanup() === [], 'native child response waits for unavailable AX.25 link');
        $frame['source'] = $remote;
        $engine->handle($frame, $remote, static fn() => true, static function (): void {});
        parent_check($parent->pump() === 2 && $parent->readyForCleanup() === [$id], 'native receiver response queues through real AX.25 engine before acknowledgment');
        $links = $reflection->getValue($engine);
        parent_check(str_contains($links[$remote]['application_queue'][0] ?? '', '[BPQ-0.1.1.0-B2F]'), 'real AX.25 engine holds native receiver greeting');
    } finally {
        $supervisor->stopAll(hrtime(true) / 1e9);
        $deadline = microtime(true) + 10;
        while ($supervisor->hasPeer($remote) && microtime(true) < $deadline) { $supervisor->tick(hrtime(true) / 1e9); usleep(10000); }
        foreach ((array) glob($base . '/.fbb-sessions/*') as $file) @unlink($file);
        @rmdir($base . '/.fbb-sessions'); @rmdir($base);
    }
    parent_check(!$supervisor->hasPeer($remote), 'native receiver child is reaped');
} else {
    echo "SKIP: native parent dispatch requires CLI PHP and enabled proc functions\n";
}
echo "PASS: FBB parent dispatch checks\n";
