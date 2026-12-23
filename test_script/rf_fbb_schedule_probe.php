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

// Failure cooldown and diagnostics: synthetic links and injected session clock,
// no modem, remote sockets, actual WordPress or database required.
$events = [];
$logFailure = static function (array $event) use (&$events): void { $events[] = $event; };
$frames = [];
$route = array_replace($base, ['interval' => 60, 'reverse_interval' => 60,
    'allow_binary' => true, 'use_b1' => true, 'use_b2' => false]);
$retry = new CM_FIDO_AX25_FBB_Forwarder('KO4YAW', static fn(string $p, string $t): bool => true,
    $logFailure, null, null, 'KO4YAW-7', false, 4, 'kiss');
$retryLink = new CM_FIDO_AX25_Link_Engine('KO4YAW-7', 4, '', false, false, '', 240, false,
    1000, 3, 300, [], ['frack' => 1000, 'retries' => 3, 'maxframe' => 4, 'paclen' => 200, 'resptime' => 100]);
$retry->tick([$route], $retryLink, [$peer], $send);
check_rf(count($frames) === 1, 'empty scheduled poll starts without queued mail');
$sessions = $retry->activePeers();
$sessions[$peer]['started_at'] = microtime(true) - 121;
set_rf($retry, 'sessions', $sessions);
$retry->tick([], $retryLink, [], $send);
$last = end($events);
check_rf($last['reason'] === 'session_timeout' && $last['phase'] === 'connecting'
    && $last['transport'] === 'kiss' && $last['port'] === 4
    && $last['timeout_seconds'] === 120 && $last['elapsed_seconds'] >= 121
    && !$last['remote_sid_received'] && !$last['payload_sent'], 'timeout records phase, duration, transport and protocol progress');
check_rf($retry->automaticRetryAfter($peer) >= time() + 299, 'five-minute connection cooldown applies even without queued mail or legacy queued backoff');
$retryLink->transportClosed($peer, $logFailure);
set_rf($retry, 'lastAttempt', []);
$retry->tick([$route], $retryLink, [$peer], $send);
check_rf(count($frames) === 1 && !$retry->activePeers(), 'due forward and reverse poll cannot bypass cooldown');
check_rf(!$retry->beginRfPickup($peer, $route, $retryLink, $send) && count($frames) === 1,
    'Mail For RF pickup cannot bypass cooldown');
check_rf(get_rf($retry, 'disconnectWhenIdle') === [], 'failed disconnected RF link releases deferred disconnect reservation');
set_rf($retry, 'connectionRetry', [$peer => time() - 1]);
$retry->tick([$route], $retryLink, [$peer], $send);
check_rf(count($frames) === 2 && isset($retry->activePeers()[$peer]), 'normal scheduling resumes after cooldown expiry');
$retry->onLinkConnected($peer);
$retry->handleInformation($peer, "[TEST-1.0-HM\$]\rPROMPT>\r");
$last = end($events);
check_rf($last['reason'] === 'incompatible_fbb_sid' && $last['sid_reason'] === 'remote_fbb_capability_missing'
    && $last['remote_sid'] === 'TEST-1.0-HM$' && $last['allow_binary'] && $last['use_b1'] && !$last['use_b2'],
    'SID rejection includes bounded remote SID and local capability choices');
$method = new ReflectionMethod(CM_FIDO_AX25_FBB_Forwarder::class, 'negotiateMode');
$method->setAccessible(true);
foreach ([['TEST-1.0-B2F$', ['use_b1' => false, 'use_b2' => false], 'no_common_binary_mode'],
    ['TEST-1.0-F$', [], 'remote_binary_capability_missing'],
    ['TEST-1.0-B1F$', ['allow_binary' => false], 'local_binary_disabled'],
    ['invalid', [], 'invalid_capability_field']] as [$sid, $overrides, $expected]) {
    $reason = null;
    $args = [array_replace($route, $overrides), $sid, &$reason];
    check_rf($method->invokeArgs(null, $args) === null && $reason === $expected, 'SID diagnostic: ' . $expected);
}
$reason = null;
$args = [$route, 'TEST-1.0-B2FWIHJM$', &$reason];
check_rf($method->invokeArgs(null, $args) === 'FA' && $reason === null, 'existing B1 negotiation with B2-capable peer is unchanged');

// The Port 1 operator's explicit one-shot request may bypass cooldown. Use a
// synthetic KISS frame sink to avoid even opening an AX/IP socket in this fixture.
$manualRoute = array_replace($route, ['connect_script' => "C 1 K0ABC-2\nBBS"]);
$manual = new CM_FIDO_AX25_FBB_Forwarder('KO4YAW', static fn(string $p, string $t): bool => true, $logFailure);
$manualLink = new CM_FIDO_AX25_Link_Engine('KO4YAW-7', 1, '', false, false, '', 240, false,
    1000, 3, 300, [], ['frack' => 1000, 'retries' => 3, 'maxframe' => 4, 'paclen' => 200, 'resptime' => 100]);
set_rf($manual, 'connectionRetry', [$peer => time() + 300]);
$frames = [];
$manual->tick([$manualRoute], $manualLink, [$peer], $send);
check_rf($frames === [], 'Port 1 automatic poll respects common cooldown');
$manual->requestPoll('K0ABC', [$manualRoute], [$peer], []);
$manual->tick([$manualRoute], $manualLink, [$peer], $send, [$peer => true]);
check_rf($frames === [], 'manual cooldown override still respects terminal reservation');
$manual->tick([$manualRoute], $manualLink, [$peer], $send);
check_rf(count($frames) === 1 && get_rf($manual, 'manualPolls') === [], 'explicit Port 1 poll bypasses cooldown once');

// A Port 1 Mail For request and the older queued-message timer share the same
// automatic admission gate; a different partner is not cooled down.
$beacon = new CM_FIDO_AX25_FBB_Forwarder('KO4YAW', static fn(string $p, string $t): bool => true, $logFailure);
set_rf($beacon, 'connectionRetry', [$peer => time() + 300]);
$beaconLink = new CM_FIDO_AX25_Link_Engine('KO4YAW-7', 1, '', false, false, '', 240, false,
    1000, 3, 300, [], ['frack' => 1000, 'retries' => 3, 'maxframe' => 4, 'paclen' => 200, 'resptime' => 100]);
$frames = [];
check_rf($beacon->requestBeaconPoll($peer, [$manualRoute], [$peer], static fn(string $p): bool => true, static fn(): bool => true),
    'verified Port 1 Mail For records pending request');
$beacon->tick([$manualRoute], $beaconLink, [$peer], $send);
check_rf($frames === [], 'Port 1 Mail For request cannot bypass connection cooldown');
set_rf($beacon, 'connectionRetry', []);
set_rf($beacon, 'queuedRetry', [$peer => ['delay' => 300, 'until' => time() + 300]]);
$beacon->tick([$manualRoute], $beaconLink, [$peer], $send);
check_rf($frames === [], 'scheduled and Mail For requests also respect existing queued retry delay');
$other = 'K0XYZ-2';
$otherRoute = array_replace($manualRoute, ['callsign' => 'K0XYZ', 'connect_script' => "C 1 K0XYZ-2\nBBS"]);
$beacon->tick([$manualRoute, $otherRoute], $beaconLink, [$peer, $other], $send);
check_rf(count($frames) === 1 && $frames[0][0] === $other, 'cooldown is isolated to the affected peer');
