<?php
declare(strict_types=1);

// The real receiver sees a minimal database stub; this test uses no WordPress database.
require __DIR__ . '/fixtures/fbb_wp_stub.php';
require_once __DIR__ . '/../worker/class-cm-fido-fbb-child-runtime.php';
require_once __DIR__ . '/../worker/class-cm-fido-fbb-child-receiver.php';
require_once __DIR__ . '/../worker/class-cm-fido-fbb-child-supervisor.php';
require_once __DIR__ . '/../worker/class-cm-fido-fbb-frame-handoff.php';

function receiver_check(bool $ok, string $label): void
{
    if (!$ok) throw new RuntimeException('FAIL: ' . $label);
    echo 'PASS: ' . $label . "\n";
}
function receiver_throws(callable $f, string $label): void
{
    try { $f(); } catch (Throwable $e) { receiver_check(true, $label); return; }
    receiver_check(false, $label);
}
function receiver_payload(string $id, string $bytes): string
{
    return json_encode(['id'=>$id, 'bytes'=>base64_encode($bytes), 'reverse'=>null], JSON_UNESCAPED_SLASHES);
}
$base = sys_get_temp_dir() . '/fbb-child-receiver-' . bin2hex(random_bytes(8));
if (!mkdir($base, 0700, true)) throw new RuntimeException('Cannot create temporary fixture directory');
try {
    $peer = 'K1ABC-1';
    $token = str_repeat('a', 32);
    $id = '20261226010000-0000000000000001';
    if (!CM_FIDO_FBB_Recovery_DB::acquireOwner($peer)) throw new RuntimeException('Fixture owner unavailable');
    $bridge = new CM_FIDO_FBB_Child_Receiver($peer, 'KO4YAW-7', $base, static function (array $event): void {}, $token);
    $runtime = new CM_FIDO_FBB_Child_Runtime($peer, $token, [$bridge, 'receive'],
        [$bridge, 'nextTransmission'], [$bridge, 'transmissionQueued']);
    $parent = new CM_FIDO_FBB_IPC_Codec($peer, $token);
    $runtime->append($parent->encode('frame_input', receiver_payload($id, "BBS\r")));
    receiver_check($runtime->pump() === 1, 'real receiver handles staged BBS command');
    $wire = $runtime->output(8192);
    $runtime->consumeOutput(strlen($wire));
    $parent->append($wire);
    $send = $parent->next();
    $durable = $parent->next();
    receiver_check($send['type'] === 'send_application' && str_contains($send['payload'], '[BPQ-0.1.1.0-B2F]'), 'actual receiver greeting crosses child framing');
    receiver_check($durable['type'] === 'frame_durable' && json_decode($durable['payload'], true) === [$id], 'durable report follows receiver transmission');
    receiver_check($parent->next() === null && $bridge->nextTransmission() === null, 'receiver output drains once');
    receiver_throws(static fn() => $bridge->receive('K2ABC-2', 'BBS', $id, null), 'receiver bridge rejects another peer');

    $actions = [];
    $largeRuntime = new CM_FIDO_FBB_Child_Runtime($peer, $token,
        static function ($p, $bytes, $queueId) use (&$actions): array {
            $actions = array_fill(0, 3, str_repeat('x', 65536));
            return [$queueId];
        },
        static function () use (&$actions): ?string { return $actions[0] ?? null; },
        static function () use (&$actions): void { array_shift($actions); });
    $largeParent = new CM_FIDO_FBB_IPC_Codec($peer, $token);
    $largeRuntime->append($largeParent->encode('frame_input', receiver_payload($id, 'x')));
    $largeRuntime->pump();
    $first = $largeRuntime->output(CM_FIDO_FBB_Child_Runtime::MAX_OUTPUT_BYTES);
    $largeRuntime->consumeOutput(strlen($first));
    $largeParent->append($first);
    $types = [];
    while (($event = $largeParent->next()) !== null) $types[] = $event['type'];
    receiver_check($types === ['send_application', 'send_application'] && count($actions) === 1, 'output backpressure retains unsent action and durable reply');
    $largeRuntime->pump();
    $last = $largeRuntime->output(CM_FIDO_FBB_Child_Runtime::MAX_OUTPUT_BYTES);
    $largeRuntime->consumeOutput(strlen($last));
    $largeParent->append($last);
    while (($event = $largeParent->next()) !== null) $types[] = $event['type'];
    receiver_check($types === ['send_application', 'send_application', 'send_application', 'frame_durable'], 'all actions remain ordered before the durable reply');

    if (PHP_SAPI === 'cli' && function_exists('proc_open') && function_exists('proc_get_status')
        && function_exists('proc_terminate') && function_exists('proc_close')) {
        $supervisor = new CM_FIDO_FBB_Child_Supervisor(static function (string $call, string $session) use ($base): CM_FIDO_FBB_Child_Transport {
            return CM_FIDO_FBB_Native_Child::launch([PHP_BINARY, __DIR__ . '/fixtures/fbb_receiver_child.php', $base], $call, $session);
        });
        $remote = 'K2ABC-2';
        $session = $supervisor->start($remote);
        $handoff = new CM_FIDO_FBB_Frame_Handoff($remote, $session);
        $remoteId = '20261226010000-0000000000000002';
        receiver_check($supervisor->enqueue($remote, 'frame_input', receiver_payload($remoteId, "BBS\r")), 'native receiver child accepts BBS frame');
        $handoff->register($remoteId);
        $events = [];
        $deadline = microtime(true) + 10;
        try {
            while (count($events) < 2 && microtime(true) < $deadline) {
                foreach ($supervisor->tick(hrtime(true) / 1e9) as $event) {
                    if ($event['event'] === 'message') $events[] = $event;
                }
                usleep(10000);
            }
            receiver_check(count($events) === 2 && $events[0]['type'] === 'send_application'
                && str_contains($events[0]['payload'], '[BPQ-0.1.1.0-B2F]'), 'native child emits real FBB greeting first');
            receiver_check($events[1]['type'] === 'frame_durable' && $handoff->acceptDurable($events[1]) === [$remoteId], 'native child durable reply validates with parent');
            receiver_check($handoff->outstanding() === [$remoteId], 'native reply does not remove the staged ID');
        } finally {
            $supervisor->stopAll(hrtime(true) / 1e9);
            $deadline = microtime(true) + 10;
            while ($supervisor->hasPeer($remote) && microtime(true) < $deadline) {
                $supervisor->tick(hrtime(true) / 1e9);
                usleep(10000);
            }
        }
        receiver_check(!$supervisor->hasPeer($remote), 'native receiver child is reaped');
    } else {
        echo "SKIP: native receiver child requires CLI PHP and enabled proc functions\n";
    }
} finally {
    foreach ((array) glob($base . '/.fbb-sessions/*') as $file) @unlink($file);
    @rmdir($base . '/.fbb-sessions');
    @rmdir($base);
}
echo "PASS: FBB child receiver checks\n";
