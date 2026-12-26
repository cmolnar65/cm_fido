<?php
declare(strict_types=1);

require_once __DIR__ . '/../worker/class-cm-fido-agw-tcp.php';
require_once __DIR__ . '/../worker/class-cm-fido-kiss-tcp.php';

function radio_expect(bool $condition, string $description): void
{
    if (!$condition) {
        throw new RuntimeException($description);
    }
    echo "PASS: {$description}\n";
}

function radio_now(): float
{
    return hrtime(true) / 1e9;
}

function radio_poll(callable $condition): void
{
    $deadline = radio_now() + 3;
    do {
        if ($condition()) {
            return;
        }
        usleep(1000);
    } while (radio_now() < $deadline);
    throw new RuntimeException('Timed out waiting for the local TCP fixture.');
}

function radio_listener()
{
    $server = stream_socket_server('tcp://127.0.0.1:0');
    if ($server === false) {
        throw new RuntimeException('Could not start the local TCP fixture.');
    }
    return $server;
}

function radio_connect(CM_FIDO_Radio_TCP $client, $server, callable $receive)
{
    $peer = false;
    radio_poll(static function () use ($client, $server, $receive, &$peer): bool {
        $client->tick(radio_now(), $receive);
        if ($peer === false) {
            $peer = @stream_socket_accept($server, 0);
        }
        return $peer !== false && $client->connected();
    });
    stream_set_blocking($peer, false);
    return $peer;
}

function radio_read(CM_FIDO_Radio_TCP $client, $peer, int $length, callable $receive): string
{
    $result = '';
    radio_poll(static function () use ($client, $peer, $length, $receive, &$result): bool {
        $client->tick(radio_now(), $receive);
        $result .= fread($peer, 8192);
        return strlen($result) >= $length;
    });
    return $result;
}

function agw_fixture_packet(int $channel, string $kind, string $body = ''): string
{
    // Explicit offsets serve as an independent check on the adapter's pack layout.
    return chr($channel) . "\0\0\0" . $kind . str_repeat("\0", 23)
        . pack('V', strlen($body)) . "\0\0\0\0" . $body;
}

$channels = [
    0 => ['portnum' => 3, 'listen_only' => true, 'apply_kiss_settings' => true],
    2 => ['portnum' => 4, 'listen_only' => false, 'apply_kiss_settings' => true,
        'txdelay' => 100, 'persist' => 64, 'slottime' => 100, 'txtail' => 100, 'fulldup' => 0],
];
$frame = str_repeat('A', 14) . "\x03\xF0\xC0\xDB";
$received = [];
$receive = static function (int $port, string $bytes) use (&$received): void {
    $received[] = [$port, $bytes];
};

$server = radio_listener();
$endpoint = (int) substr(strrchr(stream_socket_get_name($server, false), ':'), 1);
$agw = new CM_FIDO_AGW_TCP('127.0.0.1', $endpoint, $channels);
$peer = radio_connect($agw, $server, $receive);
$subscribe = agw_fixture_packet(0, 'k');
radio_expect(radio_read($agw, $peer, 36, $receive) === $subscribe,
    'AGW connection sends a raw receive subscription without KISS modem commands');

$packet = agw_fixture_packet(0, 'K', "\0" . $frame);
fwrite($peer, substr($packet, 0, 12));
$agw->tick(radio_now(), $receive);
radio_expect($received === [], 'AGW holds a partial header');
fwrite($peer, substr($packet, 12, 27));
$agw->tick(radio_now(), $receive);
radio_expect($received === [], 'AGW holds a partial payload');
fwrite($peer, substr($packet, 39) . agw_fixture_packet(0, 'G', 'ignored')
    . agw_fixture_packet(1, 'K', "\0" . $frame) . agw_fixture_packet(2, 'K', "\0" . $frame));
radio_poll(static function () use ($agw, $receive, &$received): bool {
    $agw->tick(radio_now(), $receive);
    return count($received) >= 2;
});
radio_expect($received === [[3, $frame], [4, $frame]],
    'AGW dispatches multiple messages by channel, including receive on listen-only, and ignores other messages');

radio_expect(!$agw->sendFrame(0, $frame), 'AGW rejects transmission on the listen-only channel');
radio_expect($agw->sendFrame(2, $frame), 'AGW queues raw transmission on the enabled channel');
$expected = agw_fixture_packet(2, 'K', "\0" . $frame);
radio_expect(radio_read($agw, $peer, strlen($expected), $receive) === $expected,
    'AGW emits only the enabled channel frame with the correct header and control byte');

$invalid = substr_replace($packet, pack('V', 4097), 28, 4);
fwrite($peer, substr($invalid, 0, 36));
radio_poll(static function () use ($agw, $receive): bool {
    $agw->tick(radio_now(), $receive);
    return !$agw->connected();
});
radio_expect($agw->status(radio_now())['last_error'] === 'Invalid modem message length.',
    'AGW closes the stream on an invalid payload length');
fclose($peer);
$peer = radio_connect($agw, $server, $receive);
radio_expect(radio_read($agw, $peer, 36, $receive) === $subscribe, 'AGW resubscribes after reconnect');
fwrite($peer, $packet);
radio_poll(static function () use ($agw, $receive, &$received): bool {
    $agw->tick(radio_now(), $receive);
    return count($received) >= 3;
});
radio_expect($received[2] === [3, $frame], 'AGW receives frames after reconnect with an empty decoder');
$agw->close();
fclose($peer);

$kiss = new CM_FIDO_KISS_TCP('127.0.0.1', $endpoint, $channels);
$peer = radio_connect($kiss, $server, $receive);
$commands = "\xC0\x21\x0A\xC0\xC0\x22\x40\xC0\xC0\x23\x0A\xC0"
    . "\xC0\x24\x0A\xC0\xC0\x25\x00\xC0";
radio_expect(radio_read($kiss, $peer, strlen($commands), $receive) === $commands,
    'KISS still sends modem commands only for the transmit-enabled channel');
$wire = "\xC0\x20" . substr($frame, 0, -2) . "\xDB\xDC\xDB\xDD\xC0";
radio_expect(!$kiss->sendFrame(0, $frame) && $kiss->sendFrame(2, $frame), 'KISS preserves listen-only transmit checks');
radio_expect(radio_read($kiss, $peer, strlen($wire), $receive) === $wire, 'KISS preserves data framing and escaping');
fwrite($peer, $wire);
radio_poll(static function () use ($kiss, $receive, &$received): bool {
    $kiss->tick(radio_now(), $receive);
    return count($received) >= 4;
});
radio_expect($received[3] === [4, $frame], 'KISS preserves receive dispatch and unescaping');
$receipts = 0;
$written = static function () use (&$receipts): void { ++$receipts; };
$data = str_repeat('A',14)."\x00\xf0".str_repeat('x',4000);
for ($i=0;$i<3;++$i) radio_expect($kiss->sendFrame(2,$data,$written),'queue large modem frame');
radio_expect(!$kiss->sendFrame(2,$data,$written) && $kiss->sendFrame(2,str_repeat('A',14)."\x01",$written),
    'reserve modem space for control frames under pressure');
radio_expect(!$receipts,'queue admission does not trigger a write receipt');
radio_poll(static function () use ($kiss,$receive,&$receipts): bool {
    $kiss->tick(radio_now(),$receive);
    return $receipts===4;
});
radio_expect($kiss->sendFrame(2,$frame,$written) && $kiss->restrictChannels([],radio_now()) &&
    $receipts===4 && $kiss->status(radio_now())['modem_discarded_bytes']>0,'policy reset discards queued bytes without a receipt');
$kiss->close();
fclose($peer);
fclose($server);
