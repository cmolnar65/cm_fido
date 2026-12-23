<?php
declare(strict_types=1);

// Offline only: synthetic AX.25 frames and a local socket pair, never a modem.
define('ABSPATH', __DIR__ . '/');
define('CM_FIDO_VERSION', '0.5.5');
function get_option(string $name, $default = false) { return $default; }
function update_option(string $name, $value, $autoload = null): bool { return true; }
function wp_date(string $format, ?int $timestamp = null): string { return gmdate($format, $timestamp ?? time()); }

require_once dirname(__DIR__) . '/worker/cm-fido-ax25-link-engine.php';
require_once dirname(__DIR__) . '/worker/cm-fido-ax25-fbb-forwarder.php';
require_once dirname(__DIR__) . '/worker/class-cm-fido-vara-port.php';

function check_rf(bool $ok, string $label): void {
    if (!$ok) {
        throw new RuntimeException('FAIL: ' . $label);
    }
    echo 'PASS: ' . $label . PHP_EOL;
}
function set_rf(object $object, string $name, $value): void {
    $property = new ReflectionProperty($object, $name);
    $property->setAccessible(true);
    $property->setValue($object, $value);
}
function get_rf(object $object, string $name) {
    $property = new ReflectionProperty($object, $name);
    $property->setAccessible(true);
    return $property->getValue($object);
}

$peer = 'K0ABC-2';
$base = [
    'callsign' => 'K0ABC', 'enabled' => true, 'fbb_blocked' => true,
    'request_reverse' => true, 'times' => '0000-2359',
    'connect_script' => "C 4 K0ABC-2|BBS\nMSGTYPE R",
];
$steps = CM_FIDO_AX25_FBB_Forwarder::connectSteps($base['connect_script']);
check_rf($steps['port'] === 4 && $steps['peer'] === $peer && $steps['commands'] === [['send', 'BBS']],
    'numbered physical port and BPQ inline BBS command are parsed');
check_rf(CM_FIDO_AX25_FBB_Forwarder::connectSteps('C 2 K0ABC-2') === null, 'reserved Port 2 rejected');
check_rf(CM_FIDO_AX25_FBB_Forwarder::connectSteps('C 256 K0ABC-2') === null, 'invalid port rejected');
check_rf(CM_FIDO_AX25_FBB_Forwarder::connectSteps("TIMES 0000-2359\nC 5 K0ABC-2")['port'] === 5,
    'active TIMES band selects its port');
check_rf(CM_FIDO_AX25_FBB_Forwarder::rfPeers([$base], 4) === [$peer]
    && CM_FIDO_AX25_FBB_Forwarder::rfPeers([$base], 5) === [], 'only the explicitly selected RF port gets a peer');
check_rf(CM_FIDO_AX25_FBB_Forwarder::rfPeers([array_replace($base, ['netrom_mailbox' => true])], 4) === [],
    'RF NET/ROM mailbox selection rejected');

$frames = [];
$send = static function (string $call, string $frame) use (&$frames): bool {
    $frames[] = [$call, $frame];
    return true;
};
$log = static function (array $event): void {};
// KISS supplies its own FCS; use physical-port link parameters, not the AX/IP defaults.
$link = new CM_FIDO_AX25_Link_Engine('KO4YAW-7', 4, '', false, false, '', 240, false,
    1000, 3, 300, [], ['frack' => 1000, 'retries' => 3, 'maxframe' => 4, 'paclen' => 200, 'resptime' => 100]);
$forwarder = new CM_FIDO_AX25_FBB_Forwarder('KO4YAW', [$link, 'sendApplication'], $log, null, null, 'KO4YAW-7', true, 4, 'kiss');
$forwarder->tick([array_replace($base, ['times' => 'invalid'])], $link, [$peer], $send);
check_rf(!$frames && !$forwarder->activePeers(), 'outside allowed times no connection');
$forwarder->tick([$base], $link, [$peer], $send, [$peer => true]);
check_rf(!$frames && !$forwarder->activePeers(), 'terminal reservation blocks RF dial');
$axip = new CM_FIDO_AX25_FBB_Forwarder('KO4YAW', [$link, 'sendApplication'], $log);
$axip->tick([$base], $link, [$peer], $send);
check_rf(!$frames && !$axip->activePeers(), 'Port 1 never falls back to a selected RF route');
$forwarder->tick([$base], $link, [$peer], $send);
check_rf(isset($forwarder->activePeers()[$peer]) && count($frames) === 1 && $frames[0][0] === $peer
    && strlen($frames[0][1]) === 15 && ord($frames[0][1][14]) === 0x3f,
    'due schedule starts direct KISS connection with an unchecksummed SABM');

$reflection = new ReflectionClass(CM_FIDO_VARA_Port::class);
$vara = $reflection->newInstanceWithoutConstructor();
$sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
if ($sockets === false) {
    throw new RuntimeException('Local socket pair unavailable.');
}
try {
    set_rf($vara, 'port', ['vara_call' => 'KO4YAW', 'portnum' => 5]);
    set_rf($vara, 'control', $sockets[0]);
    set_rf($vara, 'data', $sockets[1]);
    $varaRoute = array_replace($base, ['connect_script' => "C 5 K0ABC-2\nBBS\nMSGTYPE R"]);
    $varaFbb = new CM_FIDO_AX25_FBB_Forwarder('KO4YAW', [$vara, 'sendApplication'], $log, null, null, 'KO4YAW', true, 5, 'vara');
    $varaFbb->tick([$varaRoute], $vara, [$peer], $send);
    check_rf(!$varaFbb->activePeers(), 'unavailable VARA refuses connection');
    set_rf($vara, 'forwardingAllowed', true);
    $varaFbb->tick([$varaRoute], $vara, [$peer], $send);
    check_rf($vara->isConnecting($peer) && get_rf($vara, 'commands') === "LISTEN OFF\rCONNECT KO4YAW K0ABC-2\r",
        'selected VARA port queues a modem CONNECT command without a live modem');
    $event = $reflection->getMethod('event');
    $event->setAccessible(true);
    $event->invoke($vara, 'CONNECTED KO4YAW K0ABC-2', microtime(true));
    $varaFbb->onLinkConnected($peer);
    check_rf($vara->isConnected($peer) && get_rf($vara, 'toRadio') === "BBS\r", 'connected VARA stream runs existing FBB connect script');
    check_rf($vara->disconnectPeer($peer, $send, $log, true) && $vara->isDisconnecting($peer)
        && !str_contains(get_rf($vara, 'commands'), 'DISCONNECT'), 'graceful VARA disconnect waits for queued data');
} finally {
    fclose($sockets[0]);
    fclose($sockets[1]);
}
