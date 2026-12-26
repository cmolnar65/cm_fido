<?php
declare(strict_types=1);

require_once __DIR__ . '/../worker/class-cm-fido-fbb-child-runtime.php';
require_once __DIR__ . '/../worker/class-cm-fido-fbb-child-supervisor.php';
require_once __DIR__ . '/../worker/class-cm-fido-fbb-frame-handoff.php';

function runtime_check(bool $value, string $label): void
{
    if (!$value) throw new RuntimeException('FAIL: ' . $label);
    echo 'PASS: ' . $label . "\n";
}
function runtime_throws(callable $callback, string $label): void
{
    try { $callback(); } catch (Throwable $e) { runtime_check(true, $label); return; }
    runtime_check(false, $label);
}
function runtime_id(int $n): string { return '20261226010000-' . sprintf('%016x', $n); }
function runtime_payload(string $id, string $bytes): string
{
    return json_encode(['id'=>$id, 'bytes'=>base64_encode($bytes), 'reverse'=>null], JSON_UNESCAPED_SLASHES);
}
$peer = 'K1ABC-1';
$session = str_repeat('a', 32);
$seen = [];
$runtime = new CM_FIDO_FBB_Child_Runtime($peer, $session, static function ($p, $bytes, $id, $mode) use (&$seen): array {
    $seen[] = $bytes;
    return [$id];
});
$sender = new CM_FIDO_FBB_IPC_Codec($peer, $session);
$wire = $sender->encode('frame_input', runtime_payload(runtime_id(1), "\0\xffmessage"));
$runtime->append(substr($wire, 0, 10));
runtime_check($runtime->pump() === 0 && $runtime->output(10) === '', 'partial input produces no reply');
$runtime->append(substr($wire, 10));
runtime_check($runtime->pump() === 1 && $seen === ["\0\xffmessage"], 'complete binary frame reaches child callback');
$reply = '';
while (($part = $runtime->output(3)) !== '') { $reply .= $part; $runtime->consumeOutput(strlen($part)); }
$sender->append($reply);
$result = $sender->next();
runtime_check($result['type'] === 'frame_durable' && json_decode($result['payload'], true) === [runtime_id(1)], 'short writes preserve durable reply');
runtime_throws(static fn() => $runtime->consumeOutput(1), 'cannot consume unwritten output');
$runtime->endInput();
$runtime->pump();
runtime_check($runtime->finished(), 'clean EOF and drained output finish');

$partial = new CM_FIDO_FBB_Child_Runtime($peer, $session, static fn() => []);
$partial->append(substr($wire, 0, -2));
$partial->endInput();
runtime_throws(static fn() => $partial->pump(), 'truncated EOF fails closed');
runtime_throws(static fn() => $partial->pump(), 'failed channel cannot resume');
$bad = new CM_FIDO_FBB_Child_Runtime($peer, $session, static fn() => []);
$bad->append((new CM_FIDO_FBB_IPC_Codec('K2ABC-2', $session))->encode('frame_input', runtime_payload(runtime_id(2), 'x')));
runtime_throws(static fn() => $bad->pump(), 'other peer frame is rejected');

$many = new CM_FIDO_FBB_Child_Runtime($peer, $session, static fn($p, $b, $id) => [$id]);
$manySender = new CM_FIDO_FBB_IPC_Codec($peer, $session);
for ($i=1; $i<=20; ++$i) $many->append($manySender->encode('frame_input', runtime_payload(runtime_id($i), 'x')));
runtime_check($many->pump() === 16 && $many->pump() === 4, 'each pump limits work to 16 frames');

$slow = new CM_FIDO_FBB_Child_Runtime($peer, $session, static fn($p, $b, $id) => [$id]);
$slowSender = new CM_FIDO_FBB_IPC_Codec($peer, $session);
$blocked = false;
for ($i=1; $i<=4096; ++$i) {
    $slow->append($slowSender->encode('frame_input', runtime_payload(runtime_id($i), 'x')));
    if ($slow->pump() === 0) { $blocked = true; break; }
}
runtime_check($blocked, 'full child output applies backpressure to input');
$buffered = $slow->output(CM_FIDO_FBB_Child_Runtime::MAX_OUTPUT_BYTES);
runtime_check(strlen($buffered) <= CM_FIDO_FBB_Child_Runtime::MAX_OUTPUT_BYTES, 'child output stays within its byte limit');
$slow->consumeOutput(strlen($buffered));
runtime_check($slow->pump() > 0 && $slow->output(8192) !== '', 'draining output resumes queued input');

if (PHP_SAPI === 'cli' && function_exists('proc_open') && function_exists('proc_get_status')
    && function_exists('proc_terminate') && function_exists('proc_close')) {
    $supervisor = new CM_FIDO_FBB_Child_Supervisor(static function (string $call, string $token): CM_FIDO_FBB_Child_Transport {
        return CM_FIDO_FBB_Native_Child::launch([PHP_BINARY, __DIR__ . '/fixtures/fbb_frame_runtime_child.php'], $call, $token);
    });
    $sessions = [];
    $handoffs = [];
    foreach (['K1ABC-1','K2ABC-2'] as $i => $call) {
        $sessions[$call] = $supervisor->start($call);
        $handoffs[$call] = new CM_FIDO_FBB_Frame_Handoff($call, $sessions[$call]);
        $id = runtime_id($i + 1);
        runtime_check($handoffs[$call]->canRegister($id) && $supervisor->enqueue($call, 'frame_input', runtime_payload($id, "\x00native\xff")), 'native child accepts frame for ' . $call);
        $handoffs[$call]->register($id);
    }
    $acks = [];
    $deadline = microtime(true) + 10;
    try {
        while (count($acks) < 2 && microtime(true) < $deadline) {
            foreach ($supervisor->tick(hrtime(true) / 1e9) as $event) {
                if ($event['event'] === 'message') $acks[$event['peer']] = $handoffs[$event['peer']]->acceptDurable($event);
            }
            usleep(10000);
        }
        runtime_check(($acks['K1ABC-1'] ?? []) === [runtime_id(1)] && ($acks['K2ABC-2'] ?? []) === [runtime_id(2)], 'two native children return validated durable IDs');
        runtime_check($handoffs['K1ABC-1']->outstanding() === [runtime_id(1)], 'native acknowledgment alone does not remove spool ID');
    } finally {
        $supervisor->stopAll(hrtime(true) / 1e9);
        $deadline = microtime(true) + 10;
        while (($supervisor->hasPeer('K1ABC-1') || $supervisor->hasPeer('K2ABC-2')) && microtime(true) < $deadline) {
            $supervisor->tick(hrtime(true) / 1e9);
            usleep(10000);
        }
    }
    runtime_check(!$supervisor->hasPeer('K1ABC-1') && !$supervisor->hasPeer('K2ABC-2'), 'native runtime children stop and are reaped');
} else {
    echo "SKIP: native subprocess checks require CLI PHP and enabled proc functions\n";
}
echo "PASS: FBB child runtime checks\n";
