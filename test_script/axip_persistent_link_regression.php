<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/worker/cm-fido-ax25-link-engine.php';
require_once dirname(__DIR__) . '/worker/class-cm-fido-axip-persistence-policy.php';

function cm_fido_axip_crc(string $bytes): int {
    $crc = 0xffff;
    foreach (unpack('C*', $bytes) as $byte) {
        $crc ^= $byte;
        for ($i = 0; $i < 8; ++$i) $crc = ($crc & 1) ? (($crc >> 1) ^ 0x8408) : ($crc >> 1);
    }
    return $crc;
}
function check_persistent(bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException('FAIL: ' . $label);
    echo 'PASS: ' . $label . "\n";
}
$maps = ['A' => ['persistent_link' => true], 'B' => [], 'C' => ['persistent_link' => true]];
[$selected, $excluded] = CM_FIDO_AXIP_Persistence_Policy::select(true, $maps, ['C' => true], ['A' => true, 'B' => true], [], []);
check_persistent(isset($selected['A']) && !isset($selected['C']), 'only available opted-in maps use persistence');
check_persistent(!isset($excluded['A']) && isset($excluded['B'], $excluded['C']), 'persistent policy releases only its scheduled peer');
[, $excluded] = CM_FIDO_AXIP_Persistence_Policy::select(true, $maps, [], ['A' => true], ['A' => true], []);
check_persistent(isset($excluded['A']), 'FBB handoff takes precedence over persistence');
[, $excluded] = CM_FIDO_AXIP_Persistence_Policy::select(true, $maps, [], [], [], ['A' => true]);
check_persistent(isset($excluded['A']), 'terminal reservation takes precedence over persistence');
[$selected, $excluded] = CM_FIDO_AXIP_Persistence_Policy::select(false, $maps, [], ['A' => true], [], []);
check_persistent($selected === [] && isset($excluded['A']), 'global auto-connect off preserves listener-only policy');
$frames = [];
$events = [];
$send = static function(string $peer, string $frame) use (&$frames): bool { $frames[] = [$peer, $frame]; return true; };
$log = static function(array $event) use (&$events): void { $events[] = $event; };
$incoming = static function(string $peer, int $control, bool $command): array {
    $raw = str_repeat("\0", 14);
    $raw[6] = chr($command ? 0x80 : 0);
    $raw[13] = chr($command ? 0 : 0x80);
    return ['source' => $peer, 'destination' => 'KO4YAW-7', 'address_count' => 2, 'frame' => $raw . chr($control)];
};
$peer = 'KC2NJV-8';
$other = 'KE0GB-7';
$peers = [$peer, $other];
$persistent = [$peer => ['persistent_link' => true]];
$engine = new CM_FIDO_AX25_Link_Engine('KO4YAW-7', 1, '', false, false, '', 240, true, 1000, 2, 300);
$links = new ReflectionProperty(CM_FIDO_AX25_Link_Engine::class, 'links');
if (PHP_VERSION_ID < 80100) $links->setAccessible(true);
$engine->handle($incoming($peer, 0x2f, true), $peer, $send, $log);
$engine->handle($incoming($other, 0x2f, true), $other, $send, $log);
$state = $links->getValue($engine);
$state[$peer]['last_link_activity'] = microtime(true) - 61;
$state[$other]['last_link_activity'] = microtime(true) - 61;
$links->setValue($engine, $state);
$before = count($frames);
$engine->tick($send, $log, $peers, [], [], $persistent);
check_persistent(count($frames) === $before + 1 && end($frames)[0] === $peer, 'only the opted-in idle peer is polled');
$poll = end($frames)[1];
check_persistent(ord($poll[14]) === 0x11 && (ord($poll[6]) & 0x80) !== 0 && (ord($poll[13]) & 0x80) === 0,
    'idle validation sends RR(P) as an AX.25 command');
$engine->handle($incoming($peer, 0x01, false), $peer, $send, $log);
$state = $links->getValue($engine);
check_persistent($state[$peer]['idle_poll_sent_at'] !== null, 'a response without the final bit does not validate the poll');
$engine->handle($incoming($peer, 0x11, true), $peer, $send, $log);
$state = $links->getValue($engine);
check_persistent($state[$peer]['idle_poll_sent_at'] !== null, 'a peer command is not mistaken for a poll response');
$engine->handle($incoming($peer, 0x31, false), $peer, $send, $log);
$state = $links->getValue($engine);
check_persistent($state[$peer]['idle_poll_sent_at'] !== null, 'a response with the wrong sequence does not validate the link');
$engine->handle($incoming($peer, 0x11, false), $peer, $send, $log);
$state = $links->getValue($engine);
check_persistent($state[$peer]['idle_poll_sent_at'] === null, 'matching RR(F) validates the link');
check_persistent(in_array('ax25_idle_validation_acknowledged', array_column($events, 'event'), true), 'successful idle validation is logged');
$state[$peer]['last_link_activity'] = microtime(true) - 61;
$links->setValue($engine, $state);
$engine->tick($send, $log, $peers, [], [], $persistent);
$engine->handle($incoming($peer, 0x10, false), $peer, $send, $log);
$state = $links->getValue($engine);
check_persistent($state[$peer]['idle_poll_sent_at'] === null, 'an in-sequence I(F) response also validates the link');
$state[$peer]['last_link_activity'] = microtime(true) - 61;
$links->setValue($engine, $state);
$engine->tick($send, $log, $peers, [], [], $persistent);
for ($i = 0; $i < 3; ++$i) {
    $state = $links->getValue($engine);
    $state[$peer]['idle_poll_sent_at'] = microtime(true) - 2;
    $links->setValue($engine, $state);
    $engine->tick($send, $log, $peers, [], [], $persistent);
}
check_persistent($engine->isDisconnecting($peer), 'unanswered validation exhausts retries and closes only that link');
check_persistent($engine->isConnected($other), 'a second peer remains connected');
check_persistent(in_array('ax25_idle_validation_timeout', array_column($events, 'event'), true), 'idle timeout is logged');
$engine->handle($incoming($peer, 0x73, false), $peer, $send, $log);
$engine->tick($send, $log, $peers, [$peer => true], [], $persistent);
$state = $links->getValue($engine);
check_persistent($state[$peer]['persistent_next_connect_at'] !== null
    && $state[$peer]['persistent_next_connect_at'] <= microtime(true) + 31, 'persistent peer receives its own bounded reconnect timer');
$state[$peer]['persistent_next_connect_at'] = microtime(true) - 1;
$links->setValue($engine, $state);
$engine->tick($send, $log, $peers, [$peer => true], [], $persistent);
check_persistent(!$engine->isConnecting($peer), 'an FBB reservation blocks automatic reconnect');
$engine->tick($send, $log, $peers, [], [], $persistent);
check_persistent($engine->isConnecting($peer), 'peer reconnects after its reservation is released');
check_persistent($engine->isConnected($other), 'reconnect does not alter another link');
$state = $links->getValue($engine);
$state[$peer]['connect_sent_at'] = microtime(true) - 2;
$links->setValue($engine, $state);
$engine->tick($send, $log, $peers, [], [], $persistent, [], [$peer => true]);
$state = $links->getValue($engine);
check_persistent($state[$peer]['connect_retries'] === 0, 'unavailable peer does not send a retry');
$engine->tick($send, $log, $peers, [], [], $persistent);
$state = $links->getValue($engine);
check_persistent($state[$peer]['connect_retries'] === 1, 'peer resumes retries independently when available');
$engine->handle($incoming($peer, 0x73, false), $peer, $send, $log);
$state = $links->getValue($engine);
$state[$peer]['last_link_activity'] = microtime(true) - 61;
$links->setValue($engine, $state);
$before = count($frames);
$engine->tick($send, $log, $peers, [], [$peer => true], $persistent);
check_persistent(count($frames) === $before, 'direct FBB session is not interrupted by idle validation');
$engine->tick($send, $log, $peers, [], [], $persistent, [$peer => true]);
check_persistent(count($frames) === $before, 'terminal-owned peer is not interrupted by idle validation');
$engine->tick($send, $log, $peers, [], [], $persistent);
$state = $links->getValue($engine);
check_persistent($state[$peer]['idle_poll_sent_at'] !== null, 'idle validation begins when reservations clear');
$engine->tick($send, $log, $peers, [], [$peer => true], $persistent);
$state = $links->getValue($engine);
check_persistent($state[$peer]['idle_poll_sent_at'] === null, 'direct FBB ownership cancels an outstanding idle poll');
$failedEngine = new CM_FIDO_AX25_Link_Engine('KO4YAW-7', 1, '', false, false, '', 240, true, 1000, 0, 300);
$failedEngine->handle($incoming($peer, 0x2f, true), $peer, $send, $log);
$failedEngine->handle($incoming($other, 0x2f, true), $other, $send, $log);
$state = $links->getValue($failedEngine);
$state[$peer]['last_link_activity'] = microtime(true) - 61;
$links->setValue($failedEngine, $state);
$failedSend = static fn(string $call, string $frame): bool => $call !== $peer;
$failedEngine->tick($failedSend, $log, $peers, [], [], $persistent);
$state = $links->getValue($failedEngine);
$state[$peer]['idle_poll_sent_at'] = microtime(true) - 2;
$links->setValue($failedEngine, $state);
$failedEngine->tick($failedSend, $log, $peers, [], [], $persistent);
check_persistent(!$failedEngine->isConnected($peer) && $failedEngine->isConnected($other),
    'failed validation and disconnect sends retire only that peer');

$statusPath = sys_get_temp_dir() . '/cm-fido-persistent-' . getmypid() . '.json';
$statusEngine = new CM_FIDO_AX25_Link_Engine('KO4YAW-7', 1, $statusPath);
$statusEngine->handle($incoming($peer, 0x2f, true), $peer, $send, $log);
$statusEngine->publish([$peer => ['persistent_link' => true]], [10093]);
$snapshot = json_decode((string) file_get_contents($statusPath), true);
check_persistent(!empty($snapshot['peers'][$peer]['persistent_link_configured'])
    && empty($snapshot['peers'][$peer]['idle_validation_pending']), 'link snapshot exposes configured policy and idle state');
unlink($statusPath);
echo "PASS: AX/IP persistent-link checks\n";
