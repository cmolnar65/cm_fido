<?php
declare(strict_types=1);

/** Verify direct FBB polling owns only its own AX/IP link handoff. */
require_once dirname(__DIR__) . '/worker/cm-fido-ax25-link-engine.php';
require_once dirname(__DIR__) . '/worker/cm-fido-ax25-fbb-forwarder.php';

define('CM_FIDO_VERSION', '0.5.7');
function get_option(string $name, $default = false) { return $default; }
function update_option(string $name, $value, $autoload = null): bool { return true; }
function wp_date(string $format, ?int $timestamp = null): string { return gmdate($format, $timestamp ?? time()); }
function cm_fido_axip_crc(string $bytes): int {
    $crc = 0xffff;
    foreach (unpack('C*', $bytes) as $byte) {
        $crc ^= $byte;
        for ($i = 0; $i < 8; ++$i) $crc = ($crc & 1) ? (($crc >> 1) ^ 0x8408) : ($crc >> 1);
    }
    return $crc;
}
function check_handoff(bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException('FAIL: ' . $label);
    echo 'PASS: ' . $label . "\n";
}
$frames = [];
$events = [];
$send = static function(string $peer, string $frame) use (&$frames): bool { $frames[] = [$peer, $frame]; return true; };
$log = static function(array $event) use (&$events): void { $events[] = $event; };
$incoming = static fn(string $peer, int $control): array => [
    'source' => $peer, 'destination' => 'KO4YAW-7', 'address_count' => 2,
    'frame' => str_repeat("\0", 14) . chr($control),
];
$peer = 'KC2NJV-8';
$other = 'KE0GB-7';
$peers = [$peer, $other];
$engine = new CM_FIDO_AX25_Link_Engine('KO4YAW-7', 1, '', false, false, '', 240, true, 5000, 2, 10);
$forwarder = new CM_FIDO_AX25_FBB_Forwarder('KO4YAW', static fn(string $call, string $bytes): bool => true, $log);
$route = ['callsign' => 'KC2NJV', 'enabled' => true, 'fbb_blocked' => true,
    'request_reverse' => true, 'connect_script' => "C 1 KC2NJV-8\r\nBBS"];
$attempt = new ReflectionProperty(CM_FIDO_AX25_FBB_Forwarder::class, 'lastAttempt');
$links = new ReflectionProperty(CM_FIDO_AX25_Link_Engine::class, 'links');
if (PHP_VERSION_ID < 80100) { $attempt->setAccessible(true); $links->setAccessible(true); }
$attempt->setValue($forwarder, [$peer => ['forward' => time(), 'reverse' => 0]]);
$engine->handle($incoming($peer, 0x2f), $peer, $send, $log);
$engine->handle($incoming($other, 0x2f), $other, $send, $log);
$forwarder->tick([$route], $engine, $peers, $send, [], static fn(string $call): bool => false);
check_handoff($engine->isDisconnecting($peer), 'poll requests a drained idle-link disconnect');
$reserved = $forwarder->autoConnectReservations();
check_handoff(isset($reserved[$peer]) && !isset($reserved[$other]), 'only the polling peer is reserved');
$engine->handle($incoming($peer, 0x73), $peer, $send, $log);
$forwarder->onLinkDisconnected($peer, 'local_forwarding_complete');
$engine->handle($incoming($other, 0x43), $other, $send, $log);
$state = $links->getValue($engine);
$state[$peer]['next_connect_at'] = microtime(true) - 1;
$state[$other]['next_connect_at'] = microtime(true) - 1;
$links->setValue($engine, $state);
$engine->tick($send, $log, $peers, $forwarder->autoConnectReservations(), [], [$peer => true]);
check_handoff(!$engine->isConnecting($peer), 'auto-connect cannot race the direct poll handoff');
check_handoff($engine->isConnecting($other), 'another peer reconnects independently');
$competingRoute = array_replace($route, ['callsign' => 'N0ABC']);
$forwarder->tick([$competingRoute, $route], $engine, $peers, $send, [], static fn(string $call): bool => false);
check_handoff($engine->isConnecting($peer) && isset($forwarder->activePeers()[$peer]), 'direct poll takes ownership and starts its own connection');
check_handoff(($forwarder->activePeers()[$peer]['partner']['callsign'] ?? '') === 'KC2NJV', 'another partner cannot steal the reserved handoff');
check_handoff(isset($forwarder->autoConnectReservations()[$peer]), 'active direct session retains the reservation');
$acquired = array_filter($events, static fn(array $event): bool =>
    ($event['event'] ?? '') === 'packet_fbb_link_reservation_acquired' && ($event['peer'] ?? '') === $peer);
$transferred = array_filter($events, static fn(array $event): bool =>
    ($event['event'] ?? '') === 'packet_fbb_link_reservation_released' && ($event['peer'] ?? '') === $peer
    && ($event['reason'] ?? '') === 'session_started');
check_handoff(count($acquired) === 1 && count($transferred) === 1, 'reservation acquisition and handoff are logged');

$state = $links->getValue($engine);
$state[$peer]['connect_sent_at'] = microtime(true) - 6;
$links->setValue($engine, $state);
$engine->tick($send, $log, $peers, $forwarder->autoConnectReservations(), [], [$peer => true]);
$state = $links->getValue($engine);
check_handoff(($state[$peer]['connect_retries'] ?? 0) === 1, 'owned FBB connection retries are not blocked');
$forwarder->onLinkDisconnected($peer, 'operator_stopped');
check_handoff(!isset($forwarder->autoConnectReservations()[$peer]), 'stopping a peer releases its reservation');

$cancelEngine = new CM_FIDO_AX25_Link_Engine('KO4YAW-7', 1, '', false, false);
$cancelForwarder = new CM_FIDO_AX25_FBB_Forwarder('KO4YAW', static fn(string $call, string $bytes): bool => true, $log);
$attempt->setValue($cancelForwarder, [$peer => ['forward' => time(), 'reverse' => 0]]);
$cancelEngine->handle($incoming($peer, 0x2f), $peer, $send, $log);
$cancelForwarder->tick([$route], $cancelEngine, $peers, $send, [], static fn(string $call): bool => false);
check_handoff(isset($cancelForwarder->autoConnectReservations()[$peer]), 'second handoff is acquired');
$cancelForwarder->tick([], $cancelEngine, $peers, $send, [], static fn(string $call): bool => false);
check_handoff(!isset($cancelForwarder->autoConnectReservations()[$peer]), 'removing the route releases a pending handoff');

// A handoff must be released if an operator or another application takes
// the peer, and when the poll ceases to be due after DISC completes.
$busyEngine = new CM_FIDO_AX25_Link_Engine('KO4YAW-7', 1, '', false, false);
$busyForwarder = new CM_FIDO_AX25_FBB_Forwarder('KO4YAW', static fn(string $call, string $bytes): bool => true, $log);
$attempt->setValue($busyForwarder, [$peer => ['forward' => time(), 'reverse' => 0]]);
$busyEngine->handle($incoming($peer, 0x2f), $peer, $send, $log);
$busyForwarder->tick([$route], $busyEngine, $peers, $send, [], static fn(string $call): bool => false);
$busyForwarder->tick([$route], $busyEngine, $peers, $send, [$peer => true], static fn(string $call): bool => false);
check_handoff(!isset($busyForwarder->autoConnectReservations()[$peer]), 'terminal or stopped-peer reservation cancels the handoff');

$dueEngine = new CM_FIDO_AX25_Link_Engine('KO4YAW-7', 1, '', false, false);
$dueForwarder = new CM_FIDO_AX25_FBB_Forwarder('KO4YAW', static fn(string $call, string $bytes): bool => true, $log);
$attempt->setValue($dueForwarder, [$peer => ['forward' => time(), 'reverse' => 0]]);
$dueEngine->handle($incoming($peer, 0x2f), $peer, $send, $log);
$dueForwarder->tick([$route], $dueEngine, $peers, $send, [], static fn(string $call): bool => false);
$dueEngine->handle($incoming($peer, 0x73), $peer, $send, $log);
$attempt->setValue($dueForwarder, [$peer => ['forward' => time(), 'reverse' => time()]]);
$dueForwarder->tick([$route], $dueEngine, $peers, $send, [], static fn(string $call): bool => false);
check_handoff(!isset($dueForwarder->autoConnectReservations()[$peer]), 'a poll that is no longer due releases the handoff');

$sessions = new ReflectionProperty(CM_FIDO_AX25_FBB_Forwarder::class, 'sessions');
if (PHP_VERSION_ID < 80100) $sessions->setAccessible(true);
$sessions->setValue($cancelForwarder, [$peer => ['partner' => ['netrom_mailbox' => true]]]);
check_handoff(!isset($cancelForwarder->autoConnectReservations()[$peer]), 'NET/ROM session does not reserve the neighbor auto-connect');
$sessions->setValue($cancelForwarder, []);
$cleanup = new ReflectionProperty(CM_FIDO_AX25_FBB_Forwarder::class, 'disconnectWhenIdle');
if (PHP_VERSION_ID < 80100) $cleanup->setAccessible(true);
$cleanup->setValue($cancelForwarder, [$peer => true]);
check_handoff(isset($cancelForwarder->autoConnectReservations()[$peer]), 'direct cleanup retains ownership while it drains');
$netrom = new ReflectionProperty(CM_FIDO_AX25_FBB_Forwarder::class, 'netrom');
if (PHP_VERSION_ID < 80100) $netrom->setAccessible(true);
$netrom->setValue($cancelForwarder, [$peer => []]);
check_handoff(!isset($cancelForwarder->autoConnectReservations()[$peer]), 'NET/ROM cleanup does not reserve the neighbor link');

// Model the KC2NJV-8 journal: connected, BBS requested, no SID or mail yet.
// RNR(F) acknowledges BBS, but the first RR with ready status is lost.
$wire = [];
$transmit = static function (string $call, string $frame) use (&$wire): bool {
    $wire[] = [ord($frame[14]), substr($frame, 16, -2)];
    return true;
};
$signonEngine = new CM_FIDO_AX25_Link_Engine('KO4YAW-7', 1, '', false, false, '', 240, false, 100);
$signonSender = new CM_FIDO_AX25_FBB_Forwarder('KO4YAW',
    static fn(string $call, string $bytes): bool => $signonEngine->sendApplication($call, $bytes),
    $log, environment: ['/unused', 'localhost']);
$signonRoute = $route + ['allow_binary' => true, 'use_b2' => true, 'prompt_timeout' => 180];
$signonTick = static fn() => $signonSender->tick([$signonRoute], $signonEngine, [$peer], $transmit,
    hasInboundConversation: static fn(): bool => false, selection: static fn() => null);
$linkTick = static fn() => $signonEngine->tick($transmit, $log, [$peer], [], $signonSender->activePeers());
$receive = static function (int $control, string $text = '', bool $command = false) use ($peer, $incoming, $signonEngine, $signonSender, $transmit, $log): void {
    $frame = $incoming($peer, $control);
    $frame['frame'][6] = $command ? "\xe0" : "\x60";
    $frame['frame'][13] = $command ? "\x61" : "\xe1";
    if ($text !== '') $frame['frame'] .= "\xf0" . $text;
    $signonEngine->handle($frame, $peer, $transmit, $log, [$signonSender, 'handleInformation']);
};
$requestBbs = static function () use ($peer, $signonSender, $sessions, $signonTick, $linkTick): void {
    $signonSender->onLinkConnected($peer);
    $state = $sessions->getValue($signonSender);
    $state[$peer]['bbs_deadline'] = 0.0;
    $sessions->setValue($signonSender, $state);
    $signonTick();
    $linkTick();
};
$armPoll = static function () use ($peer, $links, $signonEngine, $linkTick): void {
    $all = $links->getValue($signonEngine);
    if (isset($all[$peer]['remote_busy_poll_at'])) $all[$peer]['remote_busy_poll_at'] -= 1;
    $links->setValue($signonEngine, $all);
    $linkTick();
};
$attempt->setValue($signonSender, [$peer => ['forward'=>time(), 'reverse'=>0]]);
$signonTick();
$receive(0x73);
$requestBbs();
check_handoff($wire === [[0x3f, ''], [0x10, "BBS\r"]], 'the scheduled reverse poll sends one BBS command');
$receive(0x35);
check_handoff($signonEngine->unacknowledgedApplicationBytes($peer) === 0
    && $signonEngine->diagnostics($peer)['remote_busy'], 'RNR(F) can acknowledge BBS while the peer remains busy');
check_handoff(array_slice(array_column($events, 'event'), -2) === [
    'packet_fbb_outbound_bbs_link_sent', 'packet_fbb_outbound_bbs_link_acknowledged',
], 'the journal distinguishes transmitting BBS from its link acknowledgment');
$armPoll();
if (end($wire)[0] !== 0x11) {
    $state = $sessions->getValue($signonSender);
    $state[$peer]['started_at'] -= 181;
    $sessions->setValue($signonSender, $state);
    $signonTick();
    $failure = end($events);
    throw new RuntimeException('No readiness poll after RNR(F): ' . json_encode($failure));
}
$linkTick();
check_handoff(array_column($wire, 0) === [0x3f, 0x10, 0x11], 'the readiness poll is paced by FRACK');
$receive(0x35);
$armPoll();
check_handoff(array_column($wire, 0) === [0x3f, 0x10, 0x11, 0x11] && $signonEngine->diagnostics($peer)['remote_busy'],
    'repeated RNR polls for readiness at the link interval without repeating BBS');
$receive(0x31);
$receive(0x30, "[BPQ-6.0.26.1-B2FWIHJM$]\rde KC2NJV>\r", true);
$linkTick();
check_handoff($signonSender->reverseMode($peer) === 'FC' && str_contains(end($wire)[1], '[ANYGO-'),
    'RR(F) releases the link and the BPQ SID reaches B2 negotiation');
$receive(0x51);
$linkTick();
check_handoff(end($wire)[1] === "FF\r", 'the recovered link requests the reverse turn');
$receive(0x72, "FQ\r", true);
check_handoff($signonSender->activePeers() === [], 'the recovered reverse poll completes');

foreach (['FA', 'FC'] as $mode) {
    $turnWrites = [];
    $turnForwarder = new CM_FIDO_AX25_FBB_Forwarder('KO4YAW',
        static function (string $call, string $bytes) use (&$turnWrites): bool {
            $turnWrites[] = $bytes;
            return true;
        }, $log);
    $waiting = ['phase'=>'waiting_reverse_receiver', 'mode'=>$mode, 'reverse_peer_started'=>false];
    $sessions->setValue($turnForwarder, [$peer=>$waiting]);
    $turnForwarder->handleInformation($peer, "\r\n\t ");
    $turnForwarder->reverseReceiverReady($peer);
    check_handoff($turnWrites === ["FF\r"], "$mode padding during receiver startup allows FF");

    $turnWrites = [];
    $sessions->setValue($turnForwarder, [$peer=>$waiting]);
    $turnForwarder->handleInformation($peer, 'F');
    $turnForwarder->handleInformation($peer, ' ');
    $turnForwarder->reverseReceiverReady($peer);
    check_handoff($turnWrites === [], "$mode fragment during receiver startup suppresses a redundant FF");
}
echo "PASS: AX/IP FBB handoff reservation checks\n";
