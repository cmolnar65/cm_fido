<?php
declare(strict_types=1);

require_once __DIR__ . '/../worker/class-cm-fido-fbb-ipc-codec.php';
require_once __DIR__ . '/../worker/class-cm-fido-fbb-frame-handoff.php';
require_once __DIR__ . '/../worker/class-cm-fido-fbb-child-frame-handler.php';

function child_check(bool $ok, string $label): void
{
    if (!$ok) throw new RuntimeException('FAIL: ' . $label);
    echo 'PASS: ' . $label . "\n";
}
function child_throws(callable $action, string $label): void
{
    try { $action(); } catch (Throwable $error) { child_check(true, $label); return; }
    child_check(false, $label);
}
function child_id(int $n): string { return '20261226010000-' . sprintf('%016x', $n); }
function child_event(string $peer, string $session, string $id, string $bytes, ?string $reverse = null): array
{
    return ['event'=>'message', 'peer'=>$peer, 'session'=>$session, 'type'=>'frame_input',
        'payload'=>json_encode(['id'=>$id, 'bytes'=>base64_encode($bytes), 'reverse'=>$reverse], JSON_UNESCAPED_SLASHES)];
}
$peer = 'K1ABC-1';
$session = str_repeat('a', 32);
$received = [];
$handler = new CM_FIDO_FBB_Child_Frame_Handler($peer, $session,
    static function (string $p, string $bytes, string $id, ?string $mode) use (&$received): array {
        $received[] = [$p, $bytes, $id, $mode];
        return count($received) === 1 ? [] : [$received[0][2], $id];
    });
$parent = new CM_FIDO_FBB_Frame_Handoff($peer, $session);
$pcodec = new CM_FIDO_FBB_IPC_Codec($peer, $session);
$ccodec = new CM_FIDO_FBB_IPC_Codec($peer, $session);
foreach ([child_id(1), child_id(2)] as $i => $id) {
    $event = child_event($peer, $session, $id, $i === 0 ? "\0\xffABC" : "next\r", 'FC');
    $parent->register($id);
    $ccodec->append($pcodec->encode($event['type'], $event['payload']));
    $decoded = ['event'=>'message','peer'=>$peer,'session'=>$session] + $ccodec->next();
    $handler->handle($decoded);
    if ($i === 0) child_check($handler->nextReply() === null && $handler->pending() === [$id], 'partial session retains staged ID');
}
child_check($received[0] === [$peer, "\0\xffABC", child_id(1), 'FC'], 'child receives binary bytes and mode unchanged');
child_check($handler->nextReply()['type'] === 'frame_durable', 'durable IDs produce child reply');
child_throws(static fn() => $handler->handle(child_event($peer, $session, child_id(3), 'x')), 'backpressure prevents processing the next frame');
child_check(!$handler->failed() && $handler->nextReply() !== null, 'backpressure retains reply and does not fail channel');
$reply = $handler->nextReply();
$pcodec->append($ccodec->encode($reply['type'], $reply['payload']));
$handler->replyQueued();
$parentEvent = ['event'=>'message','peer'=>$peer,'session'=>$session] + $pcodec->next();
child_check($parent->acceptDurable($parentEvent) === [child_id(1), child_id(2)], 'framed reply is accepted by parent handoff');
child_check($parent->outstanding() === [child_id(1), child_id(2)], 'parent spool IDs remain until cleanup');
$parent->cleaned(child_id(1));
child_check($parent->outstanding() === [child_id(2)], 'parent cleanup is independent for each ID');
child_throws(static fn() => $handler->handle(child_event($peer, $session, child_id(1), 'replay')), 'replayed input ID is rejected');
child_check($handler->failed(), 'invalid input fails only its child channel');

$badSession = new CM_FIDO_FBB_Child_Frame_Handler($peer, $session, static fn() => []);
child_throws(static fn() => $badSession->handle(child_event($peer, str_repeat('b',32), child_id(5), 'x')), 'stale session is rejected');
$badPeer = new CM_FIDO_FBB_Child_Frame_Handler($peer, $session, static fn() => []);
child_throws(static fn() => $badPeer->handle(child_event('K2ABC-2', $session, child_id(5), 'x')), 'wrong peer is rejected');
$badPayload = new CM_FIDO_FBB_Child_Frame_Handler($peer, $session, static fn() => []);
$event = child_event($peer, $session, child_id(5), 'x');
$event['payload'] = '{"id":"' . child_id(5) . '","id":"' . child_id(5) . '","bytes":"eA==","reverse":null}';
child_throws(static fn() => $badPayload->handle($event), 'duplicate JSON keys are rejected');
$badResult = new CM_FIDO_FBB_Child_Frame_Handler($peer, $session, static fn() => [child_id(9)]);
child_throws(static fn() => $badResult->handle(child_event($peer, $session, child_id(5), 'x')), 'unknown durable result is rejected');
child_check($badResult->nextReply() === null && $badResult->pending() === [child_id(5)], 'invalid result emits no acknowledgment');
$crashed = new CM_FIDO_FBB_Child_Frame_Handler($peer, $session, static function (): array { throw new RuntimeException('failure'); });
child_throws(static fn() => $crashed->handle(child_event($peer, $session, child_id(6), 'x')), 'receiver exception fails channel');
child_check($crashed->nextReply() === null && $crashed->pending() === [child_id(6)], 'receiver failure keeps frame unresolved');
$badBytes = new CM_FIDO_FBB_Child_Frame_Handler($peer, $session, static fn() => []);
$event = child_event($peer, $session, child_id(7), 'x');
$event['payload'] = json_encode(['id'=>child_id(7), 'bytes'=>'eA=', 'reverse'=>null]);
child_throws(static fn() => $badBytes->handle($event), 'noncanonical base64 is rejected');
$badMode = new CM_FIDO_FBB_Child_Frame_Handler($peer, $session, static fn() => []);
child_throws(static fn() => $badMode->handle(child_event($peer, $session, child_id(7), 'x', 'OTHER')), 'unknown reverse mode is rejected');
$bounded = new CM_FIDO_FBB_Child_Frame_Handler($peer, $session, static fn() => []);
for ($i = 1; $i <= CM_FIDO_FBB_Child_Frame_Handler::MAX_PENDING; ++$i) {
    $bounded->handle(child_event($peer, $session, child_id($i), 'x'));
}
child_throws(static fn() => $bounded->handle(child_event($peer, $session, child_id(257), 'x')), 'unresolved child inputs are bounded');
child_check(count($bounded->pending()) === 256, 'overflow retains earlier unresolved IDs');
$independent = new CM_FIDO_FBB_Child_Frame_Handler('K2ABC-2', $session, static fn() => []);
$independent->handle(child_event('K2ABC-2', $session, child_id(1), 'x'));
child_check(!$independent->failed(), 'a failed child does not affect a different peer');

$all = [];
$large = new CM_FIDO_FBB_Child_Frame_Handler($peer, $session, static function ($p, $b, $id) use (&$all): array {
    $all[] = $id;
    return count($all) === 201 ? $all : [];
});
for ($i = 1; $i <= 201; ++$i) $large->handle(child_event($peer, $session, child_id($i), 'x'));
$first = $large->nextReply();
child_check(count(json_decode($first['payload'], true)) === 200 && strlen($first['payload']) <= 8192, 'large durable set is split within bounds');
$large->replyQueued();
$second = $large->nextReply();
child_check(count(json_decode($second['payload'], true)) === 1, 'remaining durable ID is queued in order');
$large->replyQueued();
child_check($large->nextReply() === null && $large->pending() === [], 'queued replies drain independently');
echo "PASS: FBB child frame handler checks\n";
