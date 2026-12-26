<?php
declare(strict_types=1);

require_once __DIR__ . '/../worker/class-cm-fido-fbb-ipc-codec.php';
require_once __DIR__ . '/../worker/class-cm-fido-fbb-frame-handoff.php';

function handoff_check(bool $ok, string $label): void
{
    if (!$ok) throw new RuntimeException('FAIL: ' . $label);
    echo 'PASS: ' . $label . "\n";
}
function handoff_throws(callable $action, string $label): void
{
    try { $action(); } catch (RuntimeException | InvalidArgumentException $e) {
        handoff_check(true, $label);
        return;
    }
    handoff_check(false, $label);
}
function frame_id(int $n): string { return '20261226010000-' . sprintf('%016x', $n); }
function durable_event(string $peer, string $session, array $ids): array
{
    return ['event' => 'message', 'peer' => $peer, 'session' => $session,
        'type' => 'frame_durable', 'payload' => json_encode($ids)];
}
$session = str_repeat('a', 32);
$otherSession = str_repeat('b', 32);
$a = frame_id(1);
$b = frame_id(2);
$handoff = new CM_FIDO_FBB_Frame_Handoff('k1abc-1', $session);
handoff_check($handoff->canRegister($a), 'valid staged frame has capacity');
handoff_check(!$handoff->canRegister('invalid'), 'invalid staged ID cannot be registered');
$handoff->register($a);
$handoff->register($b);
handoff_throws(static fn() => $handoff->register($a), 'duplicate registration is rejected');
handoff_throws(static fn() => $handoff->cleaned($a), 'unacknowledged frame cannot be cleaned');
handoff_throws(static fn() => $handoff->acceptDurable(durable_event('K1ABC-1', $otherSession, [$a])), 'stale session cannot acknowledge');
handoff_throws(static fn() => $handoff->acceptDurable(durable_event('K2ABC-2', $session, [$a])), 'another peer cannot acknowledge');
handoff_throws(static fn() => $handoff->acceptDurable(durable_event('K1ABC-1', $session, [$a, frame_id(3)])), 'unknown ID rejects whole batch');
handoff_check($handoff->readyForCleanup() === [], 'invalid batch changes no frame state');
handoff_throws(static fn() => $handoff->acceptDurable(durable_event('K1ABC-1', $session, [$a, $a])), 'duplicate IDs in batch are rejected');
handoff_throws(static fn() => $handoff->acceptDurable(['event'=>'message','peer'=>'K1ABC-1','session'=>$session,'type'=>'frame_durable','payload'=>'{}']), 'object payload is rejected');
handoff_throws(static fn() => $handoff->acceptDurable(['event'=>'message','peer'=>'K1ABC-1','session'=>$session,'type'=>'frame_durable','payload'=>'[']), 'malformed payload is rejected');
handoff_throws(static fn() => $handoff->acceptDurable(['event'=>'message','peer'=>'K1ABC-1','session'=>$session,'type'=>'other','payload'=>'[]']), 'unexpected event type is rejected');

// Exercise the same decoded message shape the supervisor returns.
$childCodec = new CM_FIDO_FBB_IPC_Codec('K1ABC-1', $session);
$parentCodec = new CM_FIDO_FBB_IPC_Codec('K1ABC-1', $session);
$parentCodec->append($childCodec->encode('frame_durable', json_encode([$a, $b])));
$event = ['event'=>'message','peer'=>'K1ABC-1','session'=>$session] + $parentCodec->next();
handoff_check($handoff->acceptDurable($event) === [$a, $b], 'framed child event accepts a durable batch');
handoff_check($handoff->readyForCleanup() === [$a, $b], 'durable IDs await parent cleanup');
handoff_throws(static fn() => $handoff->acceptDurable($event), 'replayed durable event is rejected');
$handoff->cleaned($a);
handoff_check($handoff->outstanding() === [$b], 'only successful cleanup removes an ID');
handoff_throws(static fn() => $handoff->register($a), 'cleaned ID cannot be reused in the same session');
$handoff->close();
handoff_check(!$handoff->hasCapacity() && $handoff->outstanding() === [$b], 'channel close retains unresolved records');
handoff_throws(static fn() => $handoff->acceptDurable(durable_event('K1ABC-1', $session, [$b])), 'closed channel rejects late replies');
$handoff->cleaned($b);
handoff_check($handoff->outstanding() === [], 'parent can complete already approved cleanup after close');

$bounded = new CM_FIDO_FBB_Frame_Handoff('K3ABC-3', $session);
for ($i = 1; $i <= CM_FIDO_FBB_Frame_Handoff::MAX_PENDING; ++$i) $bounded->register(frame_id($i));
handoff_check(!$bounded->hasCapacity(), 'pending frames are bounded per peer');
handoff_throws(static fn() => $bounded->register(frame_id(257)), 'full handoff rejects additional work');
$other = new CM_FIDO_FBB_Frame_Handoff('K4ABC-4', $otherSession);
handoff_check($other->canRegister(frame_id(1)), 'full peer does not consume another peer capacity');

$rotation = new CM_FIDO_FBB_Frame_Handoff('K5ABC-5', $session);
for ($i = 1; $i <= CM_FIDO_FBB_Frame_Handoff::MAX_SESSION_FRAMES; ++$i) {
    $id = frame_id($i);
    $rotation->register($id);
    $rotation->acceptDurable(durable_event('K5ABC-5', $session, [$id]));
    $rotation->cleaned($id);
}
handoff_check(!$rotation->hasCapacity() && $rotation->outstanding() === [], 'session ID history is bounded and requires rotation');
echo "PASS: FBB staged-frame handoff checks\n";
