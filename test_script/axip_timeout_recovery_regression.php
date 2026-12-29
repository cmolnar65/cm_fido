<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/worker/cm-fido-ax25-link-engine.php';

function cm_fido_axip_crc(string $bytes): int {
    $crc = 0xffff;
    foreach (unpack('C*', $bytes) as $byte) {
        $crc ^= $byte;
        for ($i = 0; $i < 8; ++$i) $crc = ($crc & 1) ? (($crc >> 1) ^ 0x8408) : ($crc >> 1);
    }
    return $crc;
}
function check_link(bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException("FAIL: " . $label);
    echo "PASS: " . $label . "\n";
}
$engine = new CM_FIDO_AX25_Link_Engine('KO4YAW-7', 1, '', false, false);
$frames = [];
$events = [];
$send = static function(string $peer, string $frame) use (&$frames): bool {
    $frames[] = [$peer, $frame];
    return true;
};
$log = static function(array $event) use (&$events): void { $events[] = $event; };
$incoming = static fn(int $control): array => [
    'destination' => 'KO4YAW-7', 'address_count' => 2,
    'frame' => str_repeat("\0", 14) . chr($control),
];
$engine->handle($incoming(0x2f), 'KC2NJV-8', $send, $log);
$engine->handle($incoming(0x2f), 'KE0GB-7', $send, $log);
check_link($engine->sendApplication('KC2NJV-8', 'test'), 'first peer queues application data');
$engine->tick($send, $log);
$property = new ReflectionProperty(CM_FIDO_AX25_Link_Engine::class, 'links');
if (PHP_VERSION_ID < 80100) $property->setAccessible(true);
$links = $property->getValue($engine);
check_link(!empty($links['KC2NJV-8']['pending_i_frame']), 'information frame waits for acknowledgement');
$links['KC2NJV-8']['pending_i_retries'] = 2;
$links['KC2NJV-8']['pending_i_sent_at'] = microtime(true) - 6;
$property->setValue($engine, $links);
$engine->tick($send, $log);
check_link(!$engine->isConnected('KC2NJV-8'), 'unacknowledged information fails its own link');
check_link($engine->isConnected('KE0GB-7'), 'other peer remains connected');
check_link($engine->sendApplication('KE0GB-7', 'still active'), 'other peer can queue data');
$engine->tick($send, $log);
$links = $property->getValue($engine);
check_link(!empty($links['KE0GB-7']['pending_i_frame']), 'other peer continues transmitting');
$engine->handle($incoming(0x73), 'KC2NJV-8', $send, $log);
$matching = array_values(array_filter($events, static fn(array $e): bool =>
    ($e['peer'] ?? '') === 'KC2NJV-8' && ($e['event'] ?? '') === 'ax25_link_disconnected'
    && ($e['reason'] ?? '') === 'information_timeout'));
check_link(count($matching) === 1, 'disconnect records the actual failure reason');
$engine->handle($incoming(0x2f), 'N2MH-7', $send, $log);
check_link($engine->sendApplication('N2MH-7', 'test'), 'third peer queues data');
$engine->tick($send, $log);
$links = $property->getValue($engine);
$links['N2MH-7']['pending_i_retries'] = 2;
$links['N2MH-7']['pending_i_sent_at'] = microtime(true) - 6;
$property->setValue($engine, $links);
$failSend = static fn(string $peer, string $frame): bool => $peer !== 'N2MH-7';
$engine->tick($failSend, $log);
check_link(!$engine->isConnected('N2MH-7'), 'failed disconnect send also marks link unavailable');
check_link($engine->isConnected('KE0GB-7'), 'failed send does not disconnect another peer');

$peer = 'KC2NJV-8';
$engine->tunePort1(5000, 2);
$engine->connectPeer($peer, $send, $log, true);
$engine->handle($incoming(0x73), $peer, $send, $log);
$rnr = $incoming(0x15);
$rnr['frame'][13] = "\x80"; // supervisory response
$engine->handle($rnr, $peer, $send, $log);
check_link($engine->sendApplication($peer, "BBS\r"), 'BBS can be queued while the new direct link is busy');
$directPeers = [$peer=>true];
$advanceBusyPoll = static function () use ($engine, $peer, $property, $send, $log, $directPeers): void {
    $links = $property->getValue($engine);
    $links[$peer]['remote_busy_poll_at'] -= 6;
    $property->setValue($engine, $links);
    $engine->tick($send, $log, [], [], $directPeers);
};
$advanceBusyPoll();
check_link(ord(end($frames)[1][14]) === 0x11 && $engine->unacknowledgedApplicationBytes($peer) === 4,
    'the busy link polls without sending the queued BBS');
$advanceBusyPoll();
check_link(ord(end($frames)[1][14]) === 0x11, 'readiness is polled up to the configured retry limit');
$advanceBusyPoll();
check_link($engine->isDisconnecting($peer) && end($events)['event'] === 'ax25_link_disconnect_sent',
    'an unresponsive busy link closes without sending its queued BBS');
$engine->handle($incoming(0x73), $peer, $send, $log);
check_link(end($events)['reason'] === 'remote_busy_timeout' && $engine->isConnected('KE0GB-7'),
    'readiness timeout is reported and the other peer stays connected');
echo "PASS: AX/IP independent timeout recovery checks\n";
