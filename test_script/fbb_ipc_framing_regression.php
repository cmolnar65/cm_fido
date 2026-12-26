<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/worker/class-cm-fido-fbb-ipc-codec.php';

function check_ipc(bool $ok, string $label): void
{
    if (!$ok) {
        throw new RuntimeException('FAIL: ' . $label);
    }
    echo 'PASS: ' . $label . "\n";
}

function reject_ipc(callable $operation, string $label): void
{
    try {
        $operation();
    } catch (InvalidArgumentException | RuntimeException $error) {
        check_ipc(true, $label);
        return;
    }
    throw new RuntimeException('FAIL: ' . $label);
}

$budgetCodec = new CM_FIDO_FBB_IPC_Codec('KO4YAW-15', str_repeat('a', 32));
check_ipc($budgetCodec->tryEncode('information', 'abc', 1) === null, 'full output budget applies backpressure');
$budgetFrame = $budgetCodec->encode('information', 'abc');
$budgetReceiver = new CM_FIDO_FBB_IPC_Codec('KO4YAW-15', str_repeat('a', 32));
$budgetReceiver->append($budgetFrame);
check_ipc($budgetReceiver->bufferedBytes() === strlen($budgetFrame), 'buffered byte count tracks input headroom');
check_ipc($budgetReceiver->next()['seq'] === 1, 'backpressure does not consume a sequence');
check_ipc($budgetReceiver->bufferedBytes() === 0, 'draining releases input buffer capacity');

$session = str_repeat('a', 32);
$peer = 'KO4YAW-15';
$sender = new CM_FIDO_FBB_IPC_Codec($peer, $session);
$receiver = new CM_FIDO_FBB_IPC_Codec($peer, $session);
$bytes = "\x00\x0a\x0d\x7f\xffFBB\x00";
$first = $sender->encode('information', $bytes);
$second = $sender->encode('link_event', 'connected');
$receiver->append(substr($first, 0, 7));
check_ipc($receiver->next() === null, 'partial frame waits for remaining bytes');
$receiver->append(substr($first, 7) . $second);
$event = $receiver->next();
check_ipc($event === ['seq' => 1, 'type' => 'information', 'payload' => $bytes],
    'binary information survives fragmented framing');
$event = $receiver->next();
check_ipc($event === ['seq' => 2, 'type' => 'link_event', 'payload' => 'connected'],
    'coalesced frames are returned in order');
check_ipc($receiver->next() === null, 'drained input has no extra event');

$fullSender = new CM_FIDO_FBB_IPC_Codec($peer, $session);
$fullReceiver = new CM_FIDO_FBB_IPC_Codec($peer, $session);
$maximum = str_repeat("\x00\xff", intdiv(CM_FIDO_FBB_IPC_Codec::MAX_PAYLOAD_BYTES, 2));
$maximumFrame = $fullSender->encode('information', $maximum);
foreach (str_split($maximumFrame, 4096) as $fragment) {
    $fullReceiver->append($fragment);
}
check_ipc($fullReceiver->next()['payload'] === $maximum, 'fragmented maximum-size binary payload round trips');
reject_ipc(static fn() => $fullSender->encode('information', $maximum . 'x'), 'oversized payload is rejected');
$fullReceiver->append($fullSender->encode('information', 'after rejection'));
check_ipc($fullReceiver->next()['seq'] === 2, 'rejected outgoing payload does not consume a sequence');

reject_ipc(static fn() => new CM_FIDO_FBB_IPC_Codec('not a call', $session), 'invalid peer is rejected');
reject_ipc(static fn() => new CM_FIDO_FBB_IPC_Codec($peer, 'old'), 'invalid session ID is rejected');
$invalidSender = new CM_FIDO_FBB_IPC_Codec($peer, $session);
reject_ipc(static fn() => $invalidSender->encode('bad type', ''), 'invalid event type is rejected');
$frame = $invalidSender->encode('information', 'x');
$frameReceiver = new CM_FIDO_FBB_IPC_Codec($peer, $session);
$frameReceiver->append($frame);
check_ipc($frameReceiver->next()['seq'] === 1, 'invalid outgoing event does not consume a sequence');

$wrongPeer = new CM_FIDO_FBB_IPC_Codec('KE0GB-7', $session);
$wrongPeer->append($frame);
reject_ipc(static fn() => $wrongPeer->next(), 'another peer cannot consume this channel');
reject_ipc(static fn() => $wrongPeer->append(''), 'protocol error closes only its own codec');
$correctPeer = new CM_FIDO_FBB_IPC_Codec($peer, $session);
$correctPeer->append($frame);
check_ipc($correctPeer->next()['payload'] === 'x', 'another peer channel remains usable');

$stale = new CM_FIDO_FBB_IPC_Codec($peer, str_repeat('b', 32));
$stale->append($frame);
reject_ipc(static fn() => $stale->next(), 'a stale session frame is rejected');

$skippingSender = new CM_FIDO_FBB_IPC_Codec($peer, $session);
$skippingSender->encode('information', 'first');
$skippedFrame = $skippingSender->encode('information', 'second');
$skippedReceiver = new CM_FIDO_FBB_IPC_Codec($peer, $session);
$skippedReceiver->append($skippedFrame);
reject_ipc(static fn() => $skippedReceiver->next(), 'out-of-order sequence is rejected');

$duplicateReceiver = new CM_FIDO_FBB_IPC_Codec($peer, $session);
$duplicateReceiver->append($frame . $frame);
check_ipc($duplicateReceiver->next()['seq'] === 1, 'first frame is available before a later error');
reject_ipc(static fn() => $duplicateReceiver->next(), 'duplicate sequence is rejected');

$badPayload = str_replace('"payload":"eA=="', '"payload":"%%%"', $frame);
$badReceiver = new CM_FIDO_FBB_IPC_Codec($peer, $session);
$badReceiver->append($badPayload);
reject_ipc(static fn() => $badReceiver->next(), 'invalid base64 payload is rejected');

$extraField = str_replace('"v":1,', '"v":1,"unexpected":1,', $frame);
$badReceiver = new CM_FIDO_FBB_IPC_Codec($peer, $session);
$badReceiver->append($extraField);
reject_ipc(static fn() => $badReceiver->next(), 'unexpected envelope field is rejected');

$wrongVersion = str_replace('"v":1,', '"v":2,', $frame);
$badReceiver = new CM_FIDO_FBB_IPC_Codec($peer, $session);
$badReceiver->append($wrongVersion);
reject_ipc(static fn() => $badReceiver->next(), 'unsupported protocol version is rejected');

$duplicateKey = str_replace('"seq":1,', '"seq":1,"seq":1,', $frame);
$badReceiver = new CM_FIDO_FBB_IPC_Codec($peer, $session);
$badReceiver->append($duplicateKey);
reject_ipc(static fn() => $badReceiver->next(), 'duplicate JSON key is rejected');

$badReceiver = new CM_FIDO_FBB_IPC_Codec($peer, $session);
$badReceiver->append("\xff\n");
reject_ipc(static fn() => $badReceiver->next(), 'invalid JSON is rejected');

$longReceiver = new CM_FIDO_FBB_IPC_Codec($peer, $session);
$longReceiver->append(str_repeat('x', CM_FIDO_FBB_IPC_Codec::MAX_LINE_BYTES + 1));
reject_ipc(static fn() => $longReceiver->next(), 'unterminated oversized frame is rejected');

$fullReceiver = new CM_FIDO_FBB_IPC_Codec($peer, $session);
reject_ipc(static fn() => $fullReceiver->append(str_repeat('x', CM_FIDO_FBB_IPC_Codec::MAX_BUFFER_BYTES + 1)),
    'buffer overflow is rejected before retaining bytes');

$sequenceSender = new CM_FIDO_FBB_IPC_Codec($peer, $session);
$sequenceReceiver = new CM_FIDO_FBB_IPC_Codec($peer, $session);
$sendSequence = new ReflectionProperty(CM_FIDO_FBB_IPC_Codec::class, 'sendSequence');
$receiveSequence = new ReflectionProperty(CM_FIDO_FBB_IPC_Codec::class, 'receiveSequence');
if (PHP_VERSION_ID < 80100) { $sendSequence->setAccessible(true); $receiveSequence->setAccessible(true); }
$sendSequence->setValue($sequenceSender, 2147483647);
$receiveSequence->setValue($sequenceReceiver, 2147483647);
$lastFrame = $sequenceSender->encode('result', 'last');
$sequenceReceiver->append($lastFrame);
check_ipc($sequenceReceiver->next()['seq'] === 2147483647, 'last sequence is delivered without wrapping');
reject_ipc(static fn() => $sequenceSender->encode('result', 'extra'), 'send sequence cannot wrap');
$sequenceReceiver->append($lastFrame);
reject_ipc(static fn() => $sequenceReceiver->next(), 'receive sequence cannot wrap');

$truncated = new CM_FIDO_FBB_IPC_Codec($peer, $session);
$truncated->append(substr($frame, 0, -3));
reject_ipc(static fn() => $truncated->finishInput(), 'EOF with a partial frame is rejected');
$ended = new CM_FIDO_FBB_IPC_Codec($peer, $session);
$ended->append($frame);
$ended->next();
$ended->finishInput();
check_ipc($ended->next() === null, 'EOF after a drained frame is accepted');
reject_ipc(static fn() => $ended->append('later'), 'input cannot resume after EOF');
check_ipc($ended->encode('result', 'ok') !== '', 'closing input does not close output');

echo "PASS: FBB IPC framing checks\n";
