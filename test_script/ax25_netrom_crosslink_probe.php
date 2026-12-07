<?php
declare(strict_types=1);

/**
 * Standalone protocol check for the AX.25 command encoding used by an
 * automatically originated NET/ROM crosslink probe.
 *
 * Run from the plugin root:
 *   php test_script/ax25_netrom_crosslink_probe.php
 *
 * This does not load WordPress, connect to a peer, or modify the AX/IP spool.
 */

require_once dirname(__DIR__) . '/worker/cm-fido-ax25-link-engine.php';

/** CRC-16/X.25 used by the link engine to append the AX.25 FCS. */
function cm_fido_axip_crc(string $bytes): int
{
    $crc = 0xFFFF;
    for ($index = 0, $length = strlen($bytes); $index < $length; $index++) {
        $crc ^= ord($bytes[$index]);
        for ($bit = 0; $bit < 8; $bit++) {
            $crc = ($crc & 1) ? (($crc >> 1) ^ 0x8408) : ($crc >> 1);
        }
    }
    return $crc & 0xFFFF;
}

function decode_test_ax25_call(string $field): ?string
{
    if (strlen($field) !== 7) {
        return null;
    }
    $base = '';
    for ($index = 0; $index < 6; $index++) {
        $base .= chr(ord($field[$index]) >> 1);
    }
    $base = rtrim($base);
    $ssid = (ord($field[6]) >> 1) & 0x0F;
    return $base . ($ssid > 0 ? '-' . $ssid : '');
}

$checks = 0;
$failures = [];
$expect = static function (bool $condition, string $description) use (&$checks, &$failures): void {
    $checks++;
    if ($condition) {
        fwrite(STDOUT, "PASS: {$description}\n");
    } else {
        $failures[] = $description;
        fwrite(STDERR, "FAIL: {$description}\n");
    }
};

$frames = [];
$events = [];
$crosslinkStatusPath = sys_get_temp_dir() . '/cm-fido-crosslink-test-status-' . getmypid() . '.json';
$engine = new CM_FIDO_AX25_Link_Engine(
    'KO4YAW-7',
    1,
    $crosslinkStatusPath,
    false,
    false,
    'KO4YAW',
    240,
    false,
    5000,
    0,
    300,
    ['KO4YAW-15']
);
$send = static function (string $peer, string $frame) use (&$frames): bool {
    $frames[] = ['peer' => $peer, 'frame' => $frame];
    return true;
};
$log = static function (array $event) use (&$events): void {
    $events[] = $event;
};

// A synthetic inbound SABM is sufficient to put the engine into connected
// state; the engine does not inspect its address bytes in this unit-level call.
$engine->handle(
    ['destination' => 'KO4YAW-7', 'address_count' => 2, 'frame' => str_repeat("\0", 14) . "\x2F"],
    'KO4YAW-15',
    $send,
    $log
);

usleep(2200000);
$engine->tick($send, $log);

$probeFrames = array_values(array_filter(
    $frames,
    static function (array $entry): bool {
        return strlen($entry['frame']) > 15 && ord($entry['frame'][15]) === 0xCF;
    }
));
$probe = $probeFrames[0]['frame'] ?? '';
$probeEvent = null;
foreach ($events as $event) {
    if (($event['event'] ?? '') === 'netrom_crosslink_probe_sent') {
        $probeEvent = $event;
        break;
    }
}

$expect(count($probeFrames) === 1, 'one PID 0xCF crosslink probe is emitted after link establishment');
$expect($probe !== '' && strlen($probe) === 274, 'probe is a 256-byte NET/ROM L3RTT payload with AX.25 addresses, control, PID, and FCS');
$expect($probe !== '' && strlen(substr($probe, 16, -2)) === 256 && strlen(substr($probe, 36, 236)) === 236, 'L3 and L3RTT data fields have their exact protocol widths');
$expect($probe !== '' && substr($probe, 106, 9) === 'CMFIDO001', 'software version is truncated or padded to the nine-byte INP3 field');
$expect($probe !== '' && (ord($probe[6]) & 0x80) !== 0 && (ord($probe[13]) & 0x80) === 0, 'AX.25 address C-bits encode a command (destination=1, source=0)');
$expect($probe !== '' && (ord($probe[14]) & 0x01) === 0 && ord($probe[15]) === 0xCF, 'probe is an AX.25 I-frame carrying PID 0xCF');
$expect($probe !== '' && decode_test_ax25_call(substr($probe, 16, 7)) === 'L3RTT', 'NET/ROM destination is L3RTT');
$expect($probe !== '' && decode_test_ax25_call(substr($probe, 23, 7)) === 'KO4YAW-7', 'NET/ROM source is the configured local callsign');
$expect($probe !== '' && ord($probe[30]) === 2 && substr($probe, 31, 5) === "\0\0\0\0\x05", 'L3RTT header uses TTL 2 and the expected transport fields');
$expect($probe !== '' && substr($probe, 36, 7) === 'L3RTT: ', 'L3RTT information body is present');
$expect($probe !== '' && cm_fido_axip_crc($probe) === 0xF0B8, 'AX.25 FCS validates across the complete emitted frame');
$expect(is_array($probeEvent)
    && ($probeEvent['ax25_address_role'] ?? '') === 'command'
    && ($probeEvent['ax25_destination_c'] ?? 0) === 1
    && ($probeEvent['ax25_source_c'] ?? 1) === 0,
    'probe-sent diagnostics report the command C/R bits');

$engine->publish(
    ['KO4YAW-15' => ['callsign' => 'KO4YAW-15']],
    [10093]
);
$statusBeforeAck = json_decode((string) @file_get_contents($crosslinkStatusPath), true);
$expect(
    ($statusBeforeAck['peers']['KO4YAW-15']['link_type'] ?? '') === 'Uplink',
    'a transmitted NET/ROM probe is not classified before the AX.25 acknowledgement'
);

$probeNs = $probe !== '' ? ((ord($probe[14]) >> 1) & 0x07) : 0;
$ackNr = ($probeNs + 1) & 0x07;
$engine->handle(
    [
        'destination' => 'KO4YAW-7',
        'address_count' => 2,
        'frame' => str_repeat("\0", 14) . chr(($ackNr << 5) | 0x01),
    ],
    'KO4YAW-15',
    $send,
    $log
);
$engine->publish(
    ['KO4YAW-15' => ['callsign' => 'KO4YAW-15']],
    [10093]
);
$statusAfterAck = json_decode((string) @file_get_contents($crosslinkStatusPath), true);
$peerAfterAck = $statusAfterAck['peers']['KO4YAW-15'] ?? [];
$expect(
    ($peerAfterAck['link_type'] ?? '') === 'Node-Node'
        && !($peerAfterAck['netrom_seen'] ?? false)
        && ($peerAfterAck['netrom_outbound_acknowledged'] ?? false),
    'an acknowledged outbound PID 0xCF frame classifies the link as Node-Node even without a return PID 0xCF'
);
$expect(
    count(array_filter($events, static function (array $event): bool {
        return ($event['event'] ?? '') === 'netrom_information_acknowledged';
    })) === 1,
    'acknowledgement of an outbound PID 0xCF frame is logged'
);
@unlink($crosslinkStatusPath);

$periodicFrames = [];
$periodicEvents = [];
$periodicEngine = new CM_FIDO_AX25_Link_Engine(
    'KO4YAW-7',
    1,
    sys_get_temp_dir() . '/cm-fido-inp3-test-status.json',
    false,
    true,
    'KO4YAW',
    240,
    false,
    5000,
    0,
    300,
    []
);
$periodicSend = static function (string $peer, string $frame) use (&$periodicFrames): bool {
    $periodicFrames[] = ['peer' => $peer, 'frame' => $frame];
    return true;
};
$periodicLog = static function (array $event) use (&$periodicEvents): void {
    $periodicEvents[] = $event;
};
$periodicEngine->handle(
    ['destination' => 'KO4YAW-7', 'address_count' => 2, 'frame' => str_repeat("\0", 14) . "\x2F"],
    'KO4YAW-15',
    $periodicSend,
    $periodicLog
);
usleep(2200000);
$periodicEngine->tick($periodicSend, $periodicLog);
$periodicProbeFrames = array_values(array_filter(
    $periodicFrames,
    static function (array $entry): bool {
        return strlen($entry['frame']) > 15 && ord($entry['frame'][15]) === 0xCF;
    }
));
$periodicProbe = $periodicProbeFrames[0]['frame'] ?? '';
$periodicProbeEvent = null;
foreach ($periodicEvents as $event) {
    if (($event['event'] ?? '') === 'inp3_rtt_request_sent') {
        $periodicProbeEvent = $event;
        break;
    }
}
$expect(count($periodicProbeFrames) === 1, 'periodic INP3 RTT request is emitted when enabled');
$expect($periodicProbe !== '' && (ord($periodicProbe[6]) & 0x80) !== 0 && (ord($periodicProbe[13]) & 0x80) === 0, 'periodic INP3 RTT request also uses AX.25 command C/R bits');
$expect(is_array($periodicProbeEvent)
    && ($periodicProbeEvent['ax25_address_role'] ?? '') === 'command'
    && ($periodicProbeEvent['ax25_destination_c'] ?? 0) === 1
    && ($periodicProbeEvent['ax25_source_c'] ?? 1) === 0,
    'periodic INP3 send diagnostics report the command C/R bits');

// Age pending frames without waiting for the real retry timer.
$peer = 'N2NOV-7';
$engine = new CM_FIDO_AX25_Link_Engine('KO4YAW-7', 1, $crosslinkStatusPath);
$frames = [];
$events = [];
$timeouts = [];
$onTimeout = static function (string $call) use (&$timeouts): void {
    $timeouts[] = $call;
};
$engine->connectPeer($peer, $send, $log);
$ua = ['destination' => 'KO4YAW-7', 'address_count' => 2, 'frame' => str_repeat("\0", 14) . "\x73"];
$engine->handle($ua, $peer, $send, $log);
$engine->queueTerminalNetrom($peer, 'first');
$engine->queueTerminalNetrom($peer, 'old-queue');
$engine->tick($send, $log);
$first = end($frames)['frame'];
$linksProperty = new ReflectionProperty(CM_FIDO_AX25_Link_Engine::class, 'links');
$linksProperty->setAccessible(true);
for ($attempt = 0; $attempt < 3; $attempt++) {
    $links = $linksProperty->getValue($engine);
    $links[$peer]['pending_i_sent_at'] = microtime(true) - 6;
    $linksProperty->setValue($engine, $links);
    $engine->tick($send, $log, [], [], $onTimeout);
}
$expect($frames[1]['frame'] === $first && $frames[2]['frame'] === $first && $frames[3]['frame'] === $first,
    'unacknowledged information retries keep the original frame and sequence');
$expect(count($frames) === 5 && ord(end($frames)['frame'][14]) === 0x53
    && !$engine->isConnected($peer) && $timeouts === [$peer],
    'retry exhaustion disconnects and prevents sending a newer sequence on the old link');
$expect(!$engine->queueTerminalNetrom($peer, 'while-disconnected'),
    'disconnected link rejects application traffic');
$engine->connectPeer($peer, $send, $log);
$expect(ord(end($frames)['frame'][14]) === 0x3F && !$engine->isConnected($peer),
    'the next attempt starts with SABM and waits for UA');
$engine->handle($ua, $peer, $send, $log);
$engine->queueTerminalNetrom($peer, 'fresh');
$engine->tick($send, $log);
$fresh = end($frames)['frame'];
$expect(ord($fresh[14]) === 0 && substr($fresh, 16, -2) === 'fresh',
    'fresh link starts at N(S)=0 and does not replay old queued data');
$rr = ['destination' => 'KO4YAW-7', 'address_count' => 2, 'frame' => str_repeat("\0", 14) . "\x21"];
$engine->handle($rr, $peer, $send, $log);
$engine->queueTerminalNetrom($peer, 'next');
$engine->tick($send, $log);
$expect(ord(end($frames)['frame'][14]) === 0x02 && $engine->isConnected($peer),
    'acknowledged traffic on the recovered link advances to N(S)=1');

if ($failures !== []) {
    fwrite(STDERR, sprintf("%d of %d checks failed.\n", count($failures), $checks));
    exit(1);
}

fwrite(STDOUT, sprintf("All %d NET/ROM crosslink probe checks passed.\n", $checks));
