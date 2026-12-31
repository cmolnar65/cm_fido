<?php
declare(strict_types=1);

/**
 * Offline direct FBB wire regression. The captured failure sent PID CF
 * before the BBS line. The expected I(P) uses LinBPQ L2Code.c's command
 * address bits and end-of-window Poll bit for a one-frame send window.
 */
require_once dirname(__DIR__) . '/worker/cm-fido-ax25-link-engine.php';
require_once dirname(__DIR__) . '/worker/cm-fido-ax25-fbb-forwarder.php';

define('CM_FIDO_VERSION', '0.2.0');

function get_option(string $name, $default = false) { return $default; }
function update_option(string $name, $value, $autoload = null): bool { return true; }
function wp_date(string $format, ?int $timestamp = null): string { return gmdate($format, $timestamp ?? time()); }

function cm_fido_axip_crc(string $bytes): int
{
    $crc = 0xffff;
    foreach (unpack('C*', $bytes) as $byte) {
        $crc ^= $byte;
        for ($bit = 0; $bit < 8; $bit++) {
            $crc = ($crc & 1) ? (($crc >> 1) ^ 0x8408) : ($crc >> 1);
        }
    }
    return $crc;
}

function expect(bool $ok, string $description): void
{
    if (!$ok) {
        fwrite(STDERR, "FAIL: {$description}\n");
        exit(1);
    }
    fwrite(STDOUT, "PASS: {$description}\n");
}

$peer = 'KO4YAW-15';
$engine = new CM_FIDO_AX25_Link_Engine('KO4YAW-7', 1, '', false, true, 'YAWNOD', 240, false, 5000, 2, 300, [$peer]);
$frames = [];
$events = [];
$writes = [];
$send = static function (string $call, string $frame) use (&$frames): bool {
    $frames[] = [$call, $frame];
    return true;
};
$log = static function (array $event) use (&$events): void { $events[] = $event; };
$sendText = static function (string $call, string $bytes) use ($engine, &$writes): bool {
    $writes[] = $bytes;
    return $engine->sendApplication($call, $bytes);
};
$forwarder = new CM_FIDO_AX25_FBB_Forwarder('KO4YAW', $sendText, $log);
$route = [
    'callsign' => 'KO4YAW',
    'enabled' => true,
    'request_reverse' => true,
    'fbb_blocked' => true,
    'allow_binary' => true,
    'use_b1' => true,
    'use_b2' => false,
    'connect_script' => "C 1 KO4YAW-15\r\nBBS",
];

// Interleave two direct forwarding sessions without opening a transport.
$concurrentWrites = [];
$concurrent = new CM_FIDO_AX25_FBB_Forwarder('KO4YAW',
    static function (string $call, string $bytes) use (&$concurrentWrites): bool {
        $concurrentWrites[$call][] = $bytes;
        return true;
    }, static function (array $event): void {});
$other = 'N2NOV-7';
$otherRoute = array_replace($route, ['callsign'=>'N2NOV', 'connect_script'=>"C 1 N2NOV-7\r\nBBS"]);
$concurrentEngine = new CM_FIDO_AX25_Link_Engine('KO4YAW-7', 1, '');
$concurrent->tick([$route, $otherRoute], $concurrentEngine, [$peer, $other], static fn(): bool => true);
$concurrent->onLinkConnected($peer);
$concurrent->onLinkConnected($other);
$concurrent->handleInformation($peer, ";FW: KO4YAW-15\r[BPQ-6.0-B1F$]\r");
$concurrent->handleInformation($other, ";FW: N2NOV\r[BPQ-6.0-B1F$]\rde N2NOV>\r");
expect($concurrentWrites[$peer] === ["BBS\r"] && end($concurrentWrites[$other]) === "FF\r",
    'a peer waiting for a prompt does not block a concurrent reverse poll');
$concurrent->handleInformation($peer, "de KO4YAW-15>\r");
expect(end($concurrentWrites[$peer]) === "FF\r" && $concurrent->reverseMode($peer) === 'FA'
    && $concurrent->reverseMode($other) === 'FA', 'explicit SSID 15 and bare station claims negotiate independent reverse turns');

$pollEngine = new CM_FIDO_AX25_Link_Engine('KO4YAW-7', 1, '', false, false);
$pollForwarder = new CM_FIDO_AX25_FBB_Forwarder('KO4YAW', $sendText, $log);
$lastAttempt = new ReflectionProperty(CM_FIDO_AX25_FBB_Forwarder::class, 'lastAttempt');
if (PHP_VERSION_ID < 80100) {
    $lastAttempt->setAccessible(true);
}
$lastAttempt->setValue($pollForwarder, [$peer => ['forward' => time(), 'reverse' => time()]]);
$pollForwarder->tick([$route], $pollEngine, [$peer], $send);
expect($pollForwarder->activePeers() === [], 'recent polls suppress ordinary forwarding');
expect(str_contains($pollForwarder->requestPoll('KO4YAW', [$route], [$peer], [$peer => true]), 'unavailable'),
    'manual request rejects a stopped transport');
expect(str_contains($pollForwarder->requestPoll('KO4YAW', [$route + ['times' => 'invalid']], [$peer], []), 'Outside'),
    'manual request honors the forwarding window');
expect(str_contains($pollForwarder->requestPoll('KO4YAW', [$route], [$peer], []), 'scheduled'),
    'sysop can request an immediate forwarding cycle');
$pollForwarder->tick([$route], $pollEngine, [$peer], $send, [$peer => true]);
expect($pollForwarder->activePeers() === [], 'a reserved peer defers the manual forwarding cycle');
$pollForwarder->tick([$route], $pollEngine, [$peer], $send);
expect(!empty($pollForwarder->activePeers()[$peer]['reverse_due'])
    && !empty(end($events)['manual_poll']), 'manual poll bypasses elapsed timers and includes configured reverse poll');
expect(str_contains($pollForwarder->requestPoll('KO4YAW', [$route], [$peer], []), 'already active'),
    'manual request cannot start a parallel session on the same transport');
$frames = [];
$events = [];

require_once dirname(__DIR__) . '/worker/class-cm-fido-mail-for.php';
$mailFrames = CM_FIDO_Mail_For::frames('KO4YAW-7', ['KO4YAW-1', 'K0ABC', 'K0DEF'], 24);
$decoded = array_map(static fn(string $frame): array => CM_FIDO_Mail_For::recipients(cm_fido_ax25_inspect_frame($frame)), $mailFrames);
expect(count($mailFrames) > 1 && array_merge(...$decoded) === ['KO4YAW-1', 'K0ABC', 'K0DEF'],
    'MAIL UI beacons split at the packet limit and preserve callsigns');
require_once dirname(__DIR__) . '/worker/class-cm-fido-kiss-tcp.php';
$kiss = new CM_FIDO_KISS_TCP('localhost', 8001, [0 => ['listen_only' => 1], 1 => ['listen_only' => 0]]);
expect(!$kiss->sendFrame(1, $mailFrames[0]), 'a disconnected KISS modem cannot queue a Mail For frame');
$kissState = new ReflectionProperty(CM_FIDO_Radio_TCP::class, 'state');
if (PHP_VERSION_ID < 80100) {
    $kissState->setAccessible(true);
}
$kissState->setValue($kiss, 'connected');
expect(!$kiss->sendFrame(0, $mailFrames[0]) && !$kiss->sendFrame(2, $mailFrames[0])
    && $kiss->sendFrame(1, $mailFrames[0]), 'only a configured writable KISS channel can queue a beacon');
$linFrame = substr($mailFrames[0], 0, 16) . 'Mail For:KO4YAW-1 K0ABC';
expect(CM_FIDO_Mail_For::recipients(cm_fido_ax25_inspect_frame($linFrame)) === ['KO4YAW-1', 'K0ABC']
    && CM_FIDO_Mail_For::recipients(cm_fido_ax25_inspect_frame(substr($linFrame, 0, 16) . 'Mail For:None')) === [],
    'LinBPQ beacons without a space after the colon parse and None is ignored');
expect(CM_FIDO_Mail_For::forStation(['KO4YAW-1'], 'KO4YAW-7', 'KO4YAW-1'),
    'beacon matches the local BBS application callsign');
define('ABSPATH', dirname(__DIR__) . '/');
require_once dirname(__DIR__) . '/includes/class-cm-fido-packet-white-pages.php';
$wpdb = new class {
    public string $prefix = 'wp_';
    public array $homes = ['KO4YAW-1.#CO.USA.NOAM'];
    public function prepare(string $query, array $args): array { return [$query, $args]; }
    public function get_col(array $prepared): array
    {
        [$sql, $args] = $prepared;
        return substr_count($sql, '%i') === 3 && count($args) === 5
            && $args[1] === 'K0ABC' && $args[3] === 'K0ABC' ? $this->homes : [];
    }
};
expect(CM_FIDO_Mail_For::forStation(['K0ABC-2'], 'KO4YAW-7', 'KO4YAW-1'),
    'a user announcement matches the local hierarchical Home BBS');
$wpdb->homes = ['KO4YAW-15.#CO.USA.NOAM'];
expect(!CM_FIDO_Mail_For::forStation(['K0ABC-2'], 'KO4YAW-7', 'KO4YAW-1'),
    'a sibling station SSID is not treated as the local Home BBS');
unset($wpdb);
$beaconEngine = new CM_FIDO_AX25_Link_Engine('KO4YAW-7', 1, '');
$beaconForwarder = new CM_FIDO_AX25_FBB_Forwarder('KO4YAW', $sendText, $log);
$lastAttempt->setValue($beaconForwarder, [$peer => ['forward' => time(), 'reverse' => time()]]);
$rightStation = static fn(): bool => true;
$verifiedMap = static fn(string $call): bool => $call === 'KO4YAW-15';
expect(!$beaconForwarder->requestBeaconPoll($peer, [$route], [$peer], static fn(): bool => false, $rightStation),
    'unverified beacon sources cannot trigger a poll');
expect(!$beaconForwarder->requestBeaconPoll($peer, [$route], [$peer], $verifiedMap, static fn(): bool => false),
    'mail announced for an unrelated station does not trigger a poll');
expect($beaconForwarder->requestBeaconPoll('KO4YAW', [$route], [$peer], $verifiedMap, $rightStation)
    && !$beaconForwarder->requestBeaconPoll('KO4YAW', [$route], [$peer], $verifiedMap, $rightStation),
    'matching Mail For requests one immediate reverse poll and suppresses repeats');
$beaconForwarder->tick([$route], $beaconEngine, [$peer], static fn(): bool => true);
$beaconEvent = end($events);
expect(!empty($beaconEvent['reverse_poll']) && !empty($beaconEvent['mail_for_poll']) && empty($beaconEvent['forward_poll']),
    'beacon bypasses the reverse interval without forcing the forward timer');
$events = [];

$scriptRoute = array_replace($route, ['connect_script' => "C 1 KO4YAW-15\r\nC W1BBS\r\nEXPECT login:\r\nMyCall\r\nBBS"]);
$scriptWrites = [];
$scriptSender = new CM_FIDO_AX25_FBB_Forwarder('KO4YAW',
    static function (string $call, string $bytes) use (&$scriptWrites): bool {
        $scriptWrites[] = $bytes;
        return true;
    }, $log);
$scriptEngine = new CM_FIDO_AX25_Link_Engine('KO4YAW-7', 1, '');
$scriptSender->tick([$scriptRoute], $scriptEngine, [$peer], static fn(): bool => true);
$scriptSender->onLinkConnected($peer);
expect($scriptWrites === ["C W1BBS\r"], 'script sends the remote connect command after AX.25 connects');
$scriptSender->handleInformation($peer, 'login:');
expect($scriptWrites === ["C W1BBS\r", "MyCall\r"], 'script matches a fragmented or unterminated login prompt without uppercasing commands');
$scriptSender->handleInformation($peer, "OK\r");
expect(end($scriptWrites) === "BBS\r", 'script advances after the remote OK');
expect(CM_FIDO_AX25_FBB_Forwarder::connectSteps("C 1 KO4YAW-15\nATTACH 7") === null,
    'unsupported local radio commands are rejected rather than passed to the peer');

$mblWrites = [];
$mblSender = new CM_FIDO_AX25_FBB_Forwarder('KO4YAW',
    static function (string $call, string $bytes) use (&$mblWrites): bool {
        $mblWrites[] = $bytes;
        return true;
    }, $log);
$mblEngine = new CM_FIDO_AX25_Link_Engine('KO4YAW-7', 1, '');
$mblRoute = array_replace($route, ['connect_script' => "C 1 KO4YAW-15\nTEXTFORWARDING"]);
$mblSender->tick([$mblRoute], $mblEngine, [$peer], static fn(): bool => true);
$mblSender->onLinkConnected($peer);
$mblSender->handleInformation($peer, "[BPQ-6.0.26.1-HM$]\rde KO4YAW>\r");
$mblSender->handleInformation($peer, ">\r");
expect($mblWrites === ["[ANYGO-0.2.0-HM$]\r", "F>\r"] && $mblSender->reverseMode($peer) === 'MBL',
    'a text-only script negotiates MBL and requests the reverse turn');

$forwarder->tick([$route], $engine, ['KO4YAW-4', $peer], $send);
expect($frames[0][0] === $peer && ord($frames[0][1][14]) === 0x3f,
    'configured C 1 selects the exact admitted MAP peer and sends SABM(P)');

$inbound = static function (int $control): array {
    return ['source' => 'KO4YAW-15', 'destination' => 'KO4YAW-7', 'address_count' => 2,
        'frame' => hex2bin('969e68b282ae6e969e68b282aeff') . chr($control)];
};
$engine->handle($inbound(0x73), $peer, $send, $log);
$forwarder->onLinkConnected($peer);
$engine->tick($send, $log, [], [], $forwarder->activePeers());
expect($writes === ["BBS\r"], 'the configured BBS step is sent once at connection');
expect(count($frames) === 2 && bin2hex($frames[1][1]) === '969e68b282aefe969e68b282ae6f10f04242530de99a',
    'first information frame is the exact AX.25 BBS I(P) command including the FCS');

$links = new ReflectionProperty(CM_FIDO_AX25_Link_Engine::class, 'links');
$links->setAccessible(true);
$snapshot = $links->getValue($engine);
$snapshot[$peer]['pending_i_sent_at'] = microtime(true) - 6.0;
$links->setValue($engine, $snapshot);
$engine->tick($send, $log, [], [], $forwarder->activePeers());
expect(count($frames) === 3 && ord($frames[2][1][14]) === 0x11
    && (ord($frames[2][1][6]) & 0x80) !== 0 && (ord($frames[2][1][13]) & 0x80) === 0,
    'a missing I-frame ACK triggers RR(P) command before retransmission');
$engine->handle($inbound(0x11), $peer, $send, $log);
expect(count($frames) === 4 && $frames[3] === $frames[1],
    'RR(F) requesting the old sequence retransmits the original I(P) and FCS');
$engine->handle($inbound(0x31), $peer, $send, $log);
$snapshot = $links->getValue($engine);
$snapshot[$peer]['next_crosslink_probe'] = 0;
$snapshot[$peer]['next_inp3_probe'] = 0;
$links->setValue($engine, $snapshot);
$engine->tick($send, $log, [], [], $forwarder->activePeers());
expect(count($frames) === 4, 'RR(F) is not answered and due PID CF probes do not enter the direct connection');

$signonHandled = [];
$signonId = '20261209000000-0000000000000001';
$promptId = '20261209000000-0000000000000002';
$forwarder->handleInformation($peer, "[BPQ-6.0.25.40-B12FWIHJM$]\rConnected to", $signonId, $signonHandled);
expect($signonHandled === [], 'a partial sign-on stays staged before the mailbox prompt');
$forwarder->handleInformation($peer, " BBS\rde KO4YAW-1>\r", $promptId, $signonHandled);
expect($signonHandled === [$signonId, $promptId], 'completing the mailbox prompt retires both sign-on fragments');
expect($writes === ["BBS\r", ";FW: KO4YAW\r[ANYGO-0.2.0-B1FHIM$]\r", "FF\r"],
    'B12 offer with B1-only card yields B1 SID followed by FF');
expect($forwarder->reverseMode($peer) === 'FA', 'the negotiated B1 mode governs the reverse receive turn');
expect(CM_FIDO_FBB_Calling_Station::matches(';FW: KO4YAW-15', 'KO4YAW-15'), 'six-character calling station accepts explicit SSID 15');
expect(CM_FIDO_FBB_Calling_Station::matches(';FW: KO4YAW', 'KO4YAW-15'), 'bare station also matches the verified SSID 15 link');
expect(!CM_FIDO_FBB_Calling_Station::matches(';FW: KO4YAW-15', 'KO4YAW-7'), 'SSID 15 cannot impersonate a sibling link');
expect(!CM_FIDO_FBB_Calling_Station::matches(';FW: KO4YAW-16', 'KO4YAW-16'), 'invalid AX.25 SSID is rejected');
expect(CM_FIDO_FBB_Calling_Station::matches(';FW: N2NOV', 'N2NOV-7'), 'a bare claim matches the verified station');
expect(!CM_FIDO_FBB_Calling_Station::matches(';FW: N2NOV-1', 'N2NOV-7'), 'a different claimed SSID cannot substitute for the transport SSID');
expect(!CM_FIDO_FBB_Calling_Station::matches(';FW: N2NOV OTHER', 'N2NOV-7'), 'additional polling identities are not accepted');
$negotiate = new ReflectionMethod(CM_FIDO_AX25_FBB_Forwarder::class, 'negotiateMode');
$negotiate->setAccessible(true);
$both = array_replace($route, ['use_b2' => true]);
expect($negotiate->invoke(null, $both, 'BPQ-6.0.25.40-B12FWIHJM$') === 'FC', 'B12 selects B2 when the card permits it');
expect($negotiate->invoke(null, $both, 'JNOS-2.0r-rc2-B1FHIM$') === 'FA', 'a B1-only offer stays B1 when both are enabled');
expect($negotiate->invoke(null, $route, 'BPQ-6.0.25.40-B2FWIHJM$') === 'FA', 'B1-only card uses the LinBPQ B2-to-B1 fallback');
expect($negotiate->invoke(null, $route, 'BPQ-6.0.25.40-F$') === null, 'uncompressed-only peers do not start a binary exchange');
$proposalWrites = [];
$proposalForwarder = new CM_FIDO_AX25_FBB_Forwarder('KO4YAW', static function (string $peer, string $bytes) use (&$proposalWrites): bool {
    $proposalWrites[] = $bytes;
    return true;
}, static function (array $event): void {});
$sendProposal = new ReflectionMethod(CM_FIDO_AX25_FBB_Forwarder::class, 'sendProposal');
$sendProposal->setAccessible(true);
$body = "R:261213/1200Z @:EA4RKC\r\n\r\nA relayed bulletin.\r\n";
$bulletin = (object) [
    'subject' => 'Relayed bulletin',
    'raw_message' => "MID: 2711_EA4RKC\r\nFROM: EA2NN@EA4RKC.EACC.ESP.EU\r\n\r\n" . $body,
    'bid_key' => '2711_EA4RKC',
    'message_type' => 'B',
    'from_callsign' => 'EA2NN@EA4RKC.EACC.ESP.EU',
    'from_user_id' => 0,
    'area_tag' => 'TECH',
    'route_target' => 'WW',
];
$proposalState = ['mode' => 'FA', 'message' => $bulletin];
$sendProposal->invokeArgs($proposalForwarder, ['N2NOV-7', &$proposalState]);
expect(count($proposalWrites) === 1 && str_starts_with($proposalWrites[0],
    'FA B EA2NN WW TECH 2711_EA4RKC ' . strlen($body) . "\rF> "),
    'B1 relay proposes the author callsign with the original distribution, area, BID and routing body length');
expect($proposalState['phase'] === 'proposal_sent' && $bulletin->from_callsign === 'EA2NN@EA4RKC.EACC.ESP.EU',
    'B1 proposal keeps the stored hierarchical sender');
$reverseHandled = [];
expect(!$forwarder->handleInformation($peer, "FA P TEST", '20261209000000-0000000000000003', $reverseHandled)
    && $reverseHandled === [], 'partial reverse mail stays with the receiver');
$forwarder->handleInformation($peer, "\rFQ\r");
expect($forwarder->reverseMode($peer) === null
    && in_array('packet_fbb_reverse_fq_received', array_column($events, 'event'), true),
    'FQ ends the forwarder reverse turn and is recorded separately from a transport close');

// Drive the forwarder's actual post-FQ cleanup. Port 1 must not discard
// queued application data, and another idle peer must not wait for it.
$otherPeer = 'KE0GB-7';
$otherSabm = $inbound(0x2f);
$otherSabm['source'] = $otherPeer;
$engine->handle($otherSabm, $otherPeer, $send, $log);
$disconnectWhenIdle = new ReflectionProperty(CM_FIDO_AX25_FBB_Forwarder::class, 'disconnectWhenIdle');
if (PHP_VERSION_ID < 80100) {
    $disconnectWhenIdle->setAccessible(true);
}
$disconnectWhenIdle->setValue($forwarder, [$peer => true, $otherPeer => true]);
$forwarder->tick([], $engine, [$peer, $otherPeer], $send);
expect($engine->isConnected($peer), 'Port 1 FBB cleanup waits for its unacknowledged application data');
expect($engine->isDisconnecting($otherPeer), 'a different idle peer can close while the first peer drains');

expect(!$engine->disconnectPeer($peer, $send, $log, true),
    'normal disconnect waits for queued SID and FF data');
$engine->disconnectPeer($peer, $send, $log);
expect(ord(end($frames)[1][14]) === 0x53 && !$engine->connectPeer($peer, $send, $log),
    'DISC(P) must finish before a new SABM(P)');
$engine->handle($inbound(0x73), $peer, $send, $log);
expect($engine->connectPeer($peer, $send, $log) && ord(end($frames)[1][14]) === 0x3f,
    'UA(F) completes disconnect and allows a fresh connect');

function cm_fido_axip_encode_address(string $call, bool $last): string
{
    [$base, $ssid] = array_pad(explode('-', $call, 2), 2, '0');
    $bytes = '';
    foreach (str_split(str_pad($base, 6)) as $letter) {
        $bytes .= chr(ord($letter) << 1);
    }
    return $bytes . chr(0x60 | ((int) $ssid << 1) | (int) $last);
}

function cm_fido_axip_decode_address(string $bytes): string
{
    $call = '';
    for ($i = 0; $i < 6; $i++) {
        $call .= chr(ord($bytes[$i]) >> 1);
    }
    $ssid = (ord($bytes[6]) >> 1) & 15;
    return rtrim($call) . ($ssid ? '-' . $ssid : '');
}

// Model the remote L4 ACK and disconnect observed in the N2NOV capture.
$circuit = new CM_FIDO_NETROM_Terminal_Circuit('KO4YAW-7', 'N2NOV-7', 'N2NOV-7', 'KO4YAW', 26, 1);
$header = cm_fido_axip_encode_address('N2NOV-7', false)
    . cm_fido_axip_encode_address('KO4YAW-7', false) . "\x0f\x1a\x01";
$connectAck = $header . "\x07\x02\x02\x01\x0a";
expect($circuit->matches('N2NOV-7', $connectAck), 'NET/ROM connect ACK matches local endpoint and circuit numbers');
$circuit->receive($connectAck);
expect($circuit->connected && $circuit->ready(), 'NET/ROM connect ACK opens the transport circuit');
$circuit->output = '';
$circuit->write("FF\r");
$circuit->receive($header . "\x00\x01\x06");
expect($circuit->ready() && $circuit->output === '', 'NET/ROM data ACK clears FF but supplies no FBB response');
$circuit->receive($header . "\x00\x00\x03");
expect($circuit->closed && $circuit->remoteDisconnect && $circuit->output === '',
    'a NET/ROM disconnect stays distinct from an FBB FQ');


// Stand-in for the WordPress storage API. The production receiver still
// parses proposals, decodes blocks, and executes its normal toss path.
function verifyBulletinToss(callable $log): void
{
    class wpdb
    {
        public int $insert_id = 0;
        public string $last_error = '';
        public $dbh = null;
        public array $rows = [];
        public bool $failBidInsert = false;
        public bool $failBidLookup = false;
        public ?string $competingBidState = null;
        public bool $conflictLookupFails = false;
        public int $bidInsertAttempts = 0;
        public int $visibleInsertErrors = 0;
        public bool $errorsSuppressed = false;

        public function suppress_errors(bool $suppress = true): bool
        {
            $previous = $this->errorsSuppressed;
            $this->errorsSuppressed = $suppress;
            return $previous;
        }

        private function insertError(string $error): bool
        {
            $this->last_error = $error;
            if (!$this->errorsSuppressed) {
                $this->visibleInsertErrors++;
            }
            return false;
        }

        public function prepare(string $sql, ...$args): array
        {
            while (str_contains($sql, '%i')) {
                $table = array_shift($args);
                $sql = preg_replace_callback('/%i/', static fn(): string => $table, $sql, 1);
            }
            return [$sql, $args];
        }
        public function get_col(array|string $sql): array { return []; }
        public function strip_invalid_text_for_column(string $table, string $column, string $text): string { return $text; }

        public function insert(string $table, array $row): int|false
        {
            $this->last_error = '';
            if (in_array($table, ['bids', 'events'], true) && strlen($row['message_type']) > 1) {
                return false;
            }
            if ($table === 'bids') {
                $this->bidInsertAttempts++;
                if ($this->failBidInsert) {
                    return $this->insertError('Simulated database write failure');
                }
                if ($this->competingBidState !== null) {
                    // Another worker claims the key after our preflight lookup.
                    $this->insert_id++;
                    $this->rows[$table][$this->insert_id] = ['id' => $this->insert_id, 'state' => $this->competingBidState] + $row;
                    $this->competingBidState = null;
                    if ($this->conflictLookupFails) {
                        $this->failBidLookup = true;
                    }
                }
                if ($this->index('bids', ['bid_key' => $row['bid_key']]) !== null) {
                    return $this->insertError("Duplicate entry '" . $row['bid_key'] . "' for key 'PRIMARY'");
                }
            }
            $this->insert_id++;
            $this->rows[$table][$this->insert_id] = ['id' => $this->insert_id] + $row;
            return 1;
        }

        private function index(string $table, array $where): ?int
        {
            foreach ($this->rows[$table] ?? [] as $id => $row) {
                if ($where === array_intersect_key($row, $where)) {
                    return $id;
                }
            }
            return null;
        }

        public function update(string $table, array $data, array $where): int
        {
            $id = $this->index($table, $where);
            if ($id === null) {
                return 0;
            }
            $this->rows[$table][$id] = array_replace($this->rows[$table][$id], $data);
            return 1;
        }

        public function delete(string $table, array $where): int
        {
            $id = $this->index($table, $where);
            if ($id === null) {
                return 0;
            }
            unset($this->rows[$table][$id]);
            return 1;
        }

        public function query($prepared): int
        {
            if (is_string($prepared)) {
                if (!in_array($prepared, ['START TRANSACTION', 'COMMIT', 'ROLLBACK'], true)) {
                    throw new RuntimeException('Unexpected query: ' . $prepared);
                }
                return 1;
            }
            [$sql, $args] = $prepared;
            if (strpos($sql, 'INSERT IGNORE INTO areas ') === 0) {
                if ($this->index('areas', ['area_tag' => $args[0]]) !== null) {
                    return 0;
                }
                return $this->insert('areas', ['area_tag' => $args[0], 'next_message_number' => 1]);
            }
            throw new RuntimeException('Unexpected query: ' . $sql);
        }

        public function get_row(array $prepared, $output): ?array
        {
            [$sql, $args] = $prepared;
            if (!preg_match('/FROM (\w+) WHERE (\w+) = %[ds]/', $sql, $match)) {
                throw new RuntimeException('Unexpected query: ' . $sql);
            }
            $this->last_error = '';
            if ($match[1] === 'bids' && $this->failBidLookup) {
                $this->last_error = 'Simulated ledger read failure';
                return null;
            }
            $id = $this->index($match[1], [$match[2] => $args[0]]);
            return $id === null ? null : $this->rows[$match[1]][$id];
        }
    }

    class CM_FIDO_Packet_Mail_Settings
    {
        public static function configured_outgoing_routes(): array { return []; }
    }

    class CM_FIDO_Packet_Bulletins
    {
        public static array $relays = [];
        public static function queue_received_bulletin(array $message, string $local, array $routes): bool
        {
            self::$relays[] = $message;
            return true;
        }
        public static function bids_table(): string { return 'bids'; }
        public static function incoming_table(): string { return 'incoming'; }
        public static function areas_table(): string { return 'areas'; }
        public static function bulletins_table(): string { return 'bulletins'; }
        public static function events_table(): string { return 'events'; }
        public static function bulletin_date_fields(...$args): array { return []; }
    }

    function current_time(string $format, bool $utc): string { return gmdate('Y-m-d H:i:s'); }
    function wp_json_encode($value): string { return json_encode($value); }
    function wp_check_invalid_utf8(string $value, bool $strip): string { return $value; }

    require_once dirname(__DIR__) . '/worker/cm-fido-ax25-fbb-receiver.php';
    define('ARRAY_A', 'ARRAY_A');
    global $wpdb;
    $wpdb = new wpdb();
    $tmp = sys_get_temp_dir() . '/cm-fido-fbb-fixture-' . bin2hex(random_bytes(6));
    mkdir($tmp, 0700);
    $replies = [];
    $reservationEvents = [];
    $receiver = new CM_FIDO_AX25_FBB_Receiver('KO4YAW-7', $tmp,
        static function (string $peer, string $bytes) use (&$replies): bool {
            $replies[] = $bytes;
            return true;
        }, static function (array $event) use ($log, &$reservationEvents): void {
            $reservationEvents[] = $event;
            $log($event);
        });
    $reservationErrors = static function () use (&$reservationEvents): array {
        return array_values(array_filter($reservationEvents, static fn(array $e): bool => $e['event'] === 'packet_fbb_bid_reservation_error'));
    };
    $peer = 'KO4YAW-15';
    $encoder = new CM_FIDO_FBB_Encoder();
    $queue = 0;
    $sendToReceiver = static function (string $bytes, string $mode) use ($receiver, $peer, &$queue): void {
        $receiver->handleInformation($peer, $bytes, sprintf('20261207190000-%016x', ++$queue), $mode);
    };
    $body = "Synthetic forwarding fixture.\r\n";
    try {
        foreach (['FA' => 'FIXTURE1', 'FC' => 'FIXTURE2'] as $mode => $bid) {
            $receiver->beginFbbConversation($peer);
            $message = $mode === 'FA' ? $body : "MID: {$bid}\r\nDate: 2026/12/07 19:00\r\nType: Bulletin\r\nFrom: KO4YAW\r\nTo: TEST@WW\r\nSubject: Wire fixture\r\nBody: " . strlen($body) . "\r\n\r\n" . $body;
            $payload = $encoder->encode($message, true, true);
            $proposal = $mode === 'FA'
                ? "FA B KO4YAW WW TEST {$bid} " . strlen($message) . "\r"
                : "FC EM {$bid} " . strlen($message) . ' ' . strlen($payload) . " 0\r";
            $block = $proposal . sprintf('F> %02X', -array_sum(unpack('C*', $proposal)) & 0xff) . "\r";
            $before = $wpdb->bidInsertAttempts;
            $wpdb->failBidLookup = true;
            $sendToReceiver($block, $mode);
            $errors = $reservationErrors();
            expect(end($replies) === "FS =\r" && $wpdb->bidInsertAttempts === $before
                && end($errors)['stage'] === 'lookup', "{$mode} defers and diagnoses ledger read failure without inserting");
            $wpdb->failBidLookup = false;

            $wpdb->failBidInsert = true;
            $sendToReceiver($block, $mode);
            $errors = $reservationErrors();
            expect(end($replies) === "FS =\r" && end($errors)['stage'] === 'insert'
                && end($errors)['database_error'] && !$wpdb->errorsSuppressed,
                "{$mode} defers and diagnoses genuine BID write failure, restoring error settings");
            $wpdb->failBidInsert = false;

            $wpdb->insert('bids', ['bid_key' => $bid, 'message_type' => '', 'state' => 'receiving']);
            $before = $wpdb->bidInsertAttempts;
            $sendToReceiver($block, $mode);
            expect(end($replies) === "FS =\r" && $wpdb->bidInsertAttempts === $before,
                "{$mode} defers an existing reservation without inserting");
            $wpdb->delete('bids', ['bid_key' => $bid]);

            $before = count($reservationErrors());
            $wpdb->competingBidState = 'receiving';
            $sendToReceiver($block, $mode);
            expect(end($replies) === "FS =\r" && count($reservationErrors()) === $before
                && !$wpdb->errorsSuppressed && $wpdb->visibleInsertErrors === 0,
                "{$mode} quietly defers a competing in-progress reservation");
            $wpdb->delete('bids', ['bid_key' => $bid]);

            $wpdb->competingBidState = 'stored';
            $wpdb->suppress_errors(true);
            $sendToReceiver($block, $mode);
            expect(end($replies) === "FS -\r" && count($reservationErrors()) === $before
                && $wpdb->errorsSuppressed && $wpdb->visibleInsertErrors === 0,
                "{$mode} quietly rejects a competing committed BID and preserves prior error settings");
            $wpdb->suppress_errors(false);
            $wpdb->delete('bids', ['bid_key' => $bid]);

            $wpdb->competingBidState = 'stored';
            $wpdb->conflictLookupFails = true;
            $sendToReceiver($block, $mode);
            $errors = $reservationErrors();
            expect(end($replies) === "FS =\r" && end($errors)['stage'] === 'conflict_lookup'
                && !$wpdb->errorsSuppressed, "{$mode} defers a collision when confirmation fails");
            $wpdb->failBidLookup = $wpdb->conflictLookupFails = false;
            $wpdb->delete('bids', ['bid_key' => $bid]);
            $sendToReceiver($block, $mode);
            expect(end($replies) === "FS +\r", "{$mode} proposal is accepted in the matching reverse mode");
            $secondPeer = 'K2BBB-8';
            $receiver->beginFbbConversation($secondPeer);
            $receiver->handleInformation($secondPeer, $block, sprintf('20261207190000-%016x', ++$queue), $mode);
            expect(end($replies) === "FS =\r", "{$mode} defers a second direction during the first transfer");
            $header = "Wire fixture\0" . "000000\0";
            $wire = "\x01" . chr(strlen($header)) . $header;
            foreach (str_split($payload, 250) as $chunk) {
                $wire .= "\x02" . chr(strlen($chunk)) . $chunk;
            }
            $wire .= "\x04" . chr(-array_sum(unpack('C*', $payload)) & 0xff);
            foreach (str_split($wire, 27) as $chunk) {
                $sendToReceiver($chunk, $mode);
            }
            $bulletins = $wpdb->rows['bulletins'] ?? [];
            $stored = end($bulletins);
            expect(($stored['bid_key'] ?? '') === $bid && ($stored['body'] ?? '') === $body
                && end($replies) === "FF\r", "{$mode} compressed body and BID reach the bulletin store before FF");
            $relay = end(CM_FIDO_Packet_Bulletins::$relays);
            expect($relay['bid'] === $bid && $relay['body'] === $body && $relay['source_peer'] === $peer,
                "{$mode} receive toss passes the original body, BID and ingress identity to the relay queue");
            $before = $wpdb->bidInsertAttempts;
            $storedRows = $wpdb->rows['bulletins'];
            $relayRows = CM_FIDO_Packet_Bulletins::$relays;
            $sendToReceiver($block, $mode);
            expect(end($replies) === "FS -\r" && $wpdb->bidInsertAttempts === $before
                && $wpdb->rows['bulletins'] === $storedRows && CM_FIDO_Packet_Bulletins::$relays === $relayRows,
                "{$mode} rejects a stored BID without INSERT or duplicate storage/relay");
            $receiver->handleInformation($secondPeer, $block, sprintf('20261207190000-%016x', ++$queue), $mode);
            expect(end($replies) === "FS -\r" && $wpdb->bidInsertAttempts === $before
                && $wpdb->rows['bulletins'] === $storedRows && CM_FIDO_Packet_Bulletins::$relays === $relayRows,
                "{$mode} rejects the same BID from another peer without storage or another relay");
            $receiver->handleInformation($secondPeer, "FQ\r", sprintf('20261207190000-%016x', ++$queue), $mode);
            $duplicateEvent = end($wpdb->rows['events']);
            expect(($duplicateEvent['event_type'] ?? '') === 'duplicate_rejected'
                && ($duplicateEvent['bid_key'] ?? '') === $bid, "{$mode} records the verified duplicate");
            $sendToReceiver("FQ\r", $mode);
        }
        $receiver->beginFbbConversation($peer);
        $mixed = "FA B KO4YAW WW TEST FIXTURE1 30\rFA B KO4YAW WW TEST MIXEDNEW 30\r";
        $before = $wpdb->bidInsertAttempts;
        $sendToReceiver($mixed . sprintf('F> %02X', -array_sum(unpack('C*', $mixed)) & 0xff) . "\r", 'FA');
        expect(end($replies) === "FS -+\r" && $wpdb->bidInsertAttempts === $before + 1,
            'Mixed proposal block rejects known duplicate and reserves only the new BID');
        $receiver->onLinkConnected($peer);

        foreach (['/ex' => 'MBLFIX1', "\x1a" => 'MBLFIX2'] as $ending => $bid) {
            $receiver->beginFbbConversation($peer);
            $offer = "SB TEST @ WW < KO4YAW \$$bid\r";
            $wpdb->failBidInsert = true;
            $sendToReceiver($offer, 'MBL');
            expect(end($replies) === "NO - TRY LATER\rF>\r", 'MBL defers an offer when the BID write fails');
            $wpdb->failBidInsert = false;
            $sendToReceiver($offer, 'MBL');
            expect(end($replies) === "OK\r", 'MBL accepts a valid text offer with a new BID');
            $sendToReceiver("MBL fixture\rSynthetic body\r", 'MBL');
            $sendToReceiver($ending . "\r", 'MBL');
            $bulletins = $wpdb->rows['bulletins'] ?? [];
            $stored = end($bulletins);
            expect(($stored['bid_key'] ?? '') === $bid && ($stored['subject'] ?? '') === 'MBL fixture'
                && str_contains($stored['body'] ?? '', 'Synthetic body') && end($replies) === "F>\r",
                'MBL stores the bulletin before acknowledging the completed text');
            $before = $wpdb->bidInsertAttempts;
            $sendToReceiver($offer, 'MBL');
            expect(end($replies) === "NO - BID\rF>\r" && $wpdb->bidInsertAttempts === $before
                && $wpdb->visibleInsertErrors === 0, 'MBL rejects a duplicate BID without INSERT');
            $sendToReceiver("*** DONE\r", 'MBL');
        }
        require_once dirname(__DIR__) . '/worker/class-cm-fido-kiss-mail-poll.php';
        $rfFrames = [];
        $rfSend = static function (string $call, string $frame) use (&$rfFrames): bool {
            $rfFrames[] = [$call, $frame];
            return true;
        };
        $rfLink = new CM_FIDO_AX25_Link_Engine('KO4YAW-7', 4, '', false, false, '', 240, false,
            1000, 3, 300, [], ['frack' => 1000, 'retries' => 3, 'maxframe' => 4, 'paclen' => 200, 'resptime' => 100]);
        $rf = new CM_FIDO_KISS_Mail_Poll('KO4YAW-7', 'KO4YAW-1', $tmp, $rfLink, $rfSend, $log);
        $radio = 'K0ABC-2';
        $rfRoutes = [['callsign' => 'K0ABC', 'enabled' => true, 'fbb_blocked' => true, 'request_reverse' => true, 'allow_binary' => true, 'use_b1' => true]];
        $rf->hear($radio, ['KO4YAW-1'], []);
        $rf->tick([], []);
        expect($rfFrames === [], 'an unconfigured RF beacon never starts a poll');
        $rf->hear($radio, ['KO4YAW-1'], $rfRoutes);
        $rf->tick($rfRoutes, ['N0BUSY' => true]);
        expect($rfFrames === [], 'an active KISS terminal defers a beacon poll');
        $rf->tick($rfRoutes, []);
        expect($rfFrames && $rfFrames[0][0] === $radio && ord($rfFrames[0][1][14]) === 0x3f,
            'a matching beacon starts a direct connection to the RF source on the hearing KISS port without a MAP');
        $remote = static function (int $control, string $text = '') use ($radio): array {
            $raw = cm_fido_ax25_encode_address('KO4YAW-7', false) . cm_fido_ax25_encode_address($radio, true, true)
                . chr($control) . ($text === '' ? '' : "\xF0" . $text);
            return cm_fido_ax25_inspect_frame($raw);
        };
        $rf->handle($remote(0x73), $radio);
        $rf->handle($remote(0x00, "[BPQ-6.0.26.1-B1FHM$]\rde K0ABC>\r"), $radio);
        $rfLink->tick($rfSend, $log);
        expect(str_contains(end($rfFrames)[1], "FF\r"), 'the RF circuit negotiates FBB and requests reverse mail');
        $rfBody = "RF body over KISS.\r\n";
        $rfOffer = 'FA B K0ABC WW TEST RFFIXTURE ' . strlen($rfBody) . "\r";
        $rf->handle($remote(0x22, $rfOffer . sprintf('F> %02X', -array_sum(unpack('C*', $rfOffer)) & 0xff) . "\r"), $radio);
        $rfLink->tick($rfSend, $log);
        expect(str_contains(end($rfFrames)[1], "FS +\r"), 'the receiver accepts a B1 offer during RF pickup');
        $rfPayload = $encoder->encode($rfBody, true, true);
        $rfTitle = "RF fixture\0" . "000000\0";
        $rfWire = "\x01" . chr(strlen($rfTitle)) . $rfTitle . "\x02" . chr(strlen($rfPayload)) . $rfPayload
            . "\x04" . chr(-array_sum(unpack('C*', $rfPayload)) & 0xff);
        $rf->handle($remote(0x44, $rfWire), $radio);
        $rfLink->tick($rfSend, $log);
        $rfBulletins = $wpdb->rows['bulletins'];
        $storedRf = end($rfBulletins);
        expect(($storedRf['bid_key'] ?? '') === 'RFFIXTURE' && ($storedRf['body'] ?? '') === $rfBody
            && str_contains(end($rfFrames)[1], "FF\r") && glob($tmp . '/*.json') === [],
            'RF pickup stores the B1 bulletin, acknowledges it, and removes completed spool records');
        $rf->handle($remote(0x66, "FQ\r"), $radio);
        expect($rf->activePeers() === [], 'the RF forwarding turn closes on FQ');
    } finally {
        foreach (array_merge(glob($tmp . '/.fbb-sessions/*') ?: [], glob($tmp . '/*.json') ?: []) as $path) {
            unlink($path);
        }
        rmdir($tmp . '/.fbb-sessions');
        rmdir($tmp);
    }
}

verifyBulletinToss($log);

function verifyInboundNetrom(callable $log): void
{
    require_once dirname(__DIR__) . '/worker/class-cm-fido-netrom-inbound-fbb.php';
    global $wpdb;

    $peer = 'KO4YAW-15';
    $node = 'KO4YAW-7';
    $bbs = 'KO4YAW-1';
    $links = new CM_FIDO_AX25_Link_Engine($node, 1, '');
    $mailboxes = new CM_FIDO_NETROM_Inbound_FBB($node, $bbs);
    $frames = [];
    $send = static function (string $peer, string $frame) use (&$frames): bool {
        $frames[] = $frame;
        return true;
    };
    $linkState = new ReflectionProperty(CM_FIDO_AX25_Link_Engine::class, 'links');
    if (PHP_VERSION_ID < 80100) {
        $linkState->setAccessible(true);
    }
    $outer = cm_fido_axip_encode_address($node, false) . cm_fido_axip_encode_address($peer, true);
    $frame = static fn(int $control, string $data = ''): array => [
        'source' => $peer, 'destination' => $node, 'address_count' => 2,
        'frame' => $outer . chr($control) . $data,
    ];
    $links->handle($frame(0x3f), $peer, $send, $log);
    $tmp = sys_get_temp_dir() . '/cm-fido-netrom-fixture-' . bin2hex(random_bytes(6));
    mkdir($tmp, 0700);
    $opens = 0;
    $finished = [];
    $open = static function (string $destination, string $source) use ($peer, $tmp, $log, &$opens, &$finished): CM_FIDO_AXIP_Inbound_FBB {
        ++$opens;
        return new CM_FIDO_AXIP_Inbound_FBB(
            $peer, $destination, ['allow_binary' => true, 'use_b1' => true], $tmp,
            static fn(array $frame): string => $frame['queue_id'],
            static function (string $id) use (&$finished): void { $finished[] = $id; },
            $log, $source, 'inbound-netrom:'
        );
    };
    $queue = 0;
    $inject = static function (string $packet, string $verifiedSource) use (
        $frame, $links, $linkState, $peer, $send, $log, $mailboxes, $open, &$queue
    ): ?bool {
        $state = $linkState->getValue($links)[$peer];
        $result = null;
        $links->handle($frame(($state['vs'] << 5) | ($state['vr'] << 1) | 0x10, "\xCF" . $packet),
            $peer, $send, $log, null,
            static function (string $peer, string $bytes) use ($mailboxes, $links, $verifiedSource, $open, &$queue, &$result): void {
                $result = $mailboxes->receive($links, $peer, $verifiedSource, $bytes, sprintf('20261208190000-%016x', ++$queue), $open);
            });
        return $result;
    };
    $drain = static function () use ($frame, $links, $linkState, $peer, $send, $log, $mailboxes, &$frames): array {
        $start = count($frames);
        for ($i = 0; $i < 3; ++$i) {
            $mailboxes->tick($links);
            $links->tick($send, $log);
            $state = $linkState->getValue($links)[$peer];
            $links->handle($frame(($state['vs'] << 5) | 1), $peer, $send, $log);
        }
        return array_values(array_map(
            static fn(string $wire): string => substr($wire, 16, -2),
            array_filter(array_slice($frames, $start), static fn(string $wire): bool => ($wire[15] ?? '') === "\xCF")
        ));
    };
    $network = cm_fido_axip_encode_address($peer, false) . cm_fido_axip_encode_address($bbs, false) . "\x0f";
    $request = $network . "\x07\x02\0\0\x01\x04" . cm_fido_axip_encode_address('KO4YAW', false)
        . cm_fido_axip_encode_address($peer, false) . pack('v', 15);
    try {
        expect($inject($request, '') === true && $opens === 0, 'unverified MAP endpoint cannot open an inbound NET/ROM mailbox');
        $spoofed = substr_replace($request, cm_fido_axip_encode_address('N2NOV-7', false), 28, 7);
        expect($inject($spoofed, $peer) === true && $opens === 0, 'a routed caller cannot borrow the MAP neighbour identity');
        $transit = substr_replace($request, cm_fido_axip_encode_address('N2NOV-7', false), 7, 7);
        expect($inject($transit, $peer) === null && $opens === 0, 'a different NET/ROM destination remains available to transit');
        expect($inject($request, $peer) === true && $opens === 1, 'in-sequence AX.25 PID CF connect opens the inbound FBB mailbox');
        $packets = $drain();
        expect(cm_fido_axip_decode_address(substr($packets[0], 0, 7)) === $bbs
            && substr($packets[0], 15) === "\x07\x02\x1b\x01\x02\x01"
            && substr($packets[1], 19) === "\x05[ANYGO-0.2.0-B1FHIM$]\rde KO4YAW>\r",
            'NET/ROM CONNECT ACK echoes remote identifiers and precedes the B1 FBB greeting');
        $inject($request, $peer);
        expect($opens === 1 && $drain() === [$packets[0]], 'duplicate NET/ROM connect repeats the ACK without reopening the mailbox');
        $incoming = $network . "\x1b\x01";
        expect($inject($network . "\x1b\x02\0\x01\x05FF\r", $peer) === null, 'wrong circuit ID cannot reach FBB');
        expect($inject($incoming . "\0\x01\x05[BPQ-6.0-B1FHIM$]\r", $peer) === false,
            'inbound SID reaches the FBB parser with its staged frame ID');
        $drain();
        $body = "NET/ROM bulletin fixture.\r\n";
        $proposal = 'FA B KO4YAW WW TEST NETROM1 ' . strlen($body) . "\r";
        $proposal .= sprintf("F> %02X\r", -array_sum(unpack('C*', $proposal)) & 0xff);
        $inject($incoming . "\x01\x01\x05" . $proposal, $peer);
        $packets = $drain();
        expect(str_ends_with(end($packets), "FS +\r"), 'remote NET/ROM B1 proposal is accepted');
        $payload = (new CM_FIDO_FBB_Encoder())->encode($body, true, true);
        $header = "NET/ROM fixture\0" . "000000\0";
        $message = "\x01" . chr(strlen($header)) . $header . "\x02" . chr(strlen($payload)) . $payload
            . "\x04" . chr(-array_sum(unpack('C*', $payload)) & 0xff);
        $durableBefore = count($finished);
        $inject($incoming . "\x02\x02\x05" . substr($message, 0, 27), $peer);
        expect(count($finished) === $durableBefore, 'partial NET/ROM FBB data retains its staged frame');
        $inject($incoming . "\x02\x02\x05" . substr($message, 0, 27), $peer);
        expect(count($finished) === $durableBefore, 'duplicate L4 data is acknowledged without replaying partial FBB bytes');
        $inject($incoming . "\x03\x02\x05" . substr($message, 27), $peer);
        $packets = $drain();
        $bulletins = $wpdb->rows['bulletins'] ?? [];
        $stored = end($bulletins);
        expect(($stored['bid_key'] ?? '') === 'NETROM1' && ($stored['body'] ?? '') === $body
            && str_ends_with(end($packets), "FF\r") && count($finished) > $durableBefore,
            'fragmented NET/ROM B1 data is committed before FBB confirms completion and releases staged frames');
        $inject($incoming . "\x04\x03\x05FF\r", $peer);
        $packets = $drain();
        expect(str_ends_with(end($packets), "FQ\r") && isset($mailboxes->peers()[$peer]),
            'FBB quit drains before the local circuit closes');
        $inject($incoming . "\0\x04\x06", $peer);
        $packets = $drain();
        expect(substr(end($packets), 15) === "\x07\x02\0\0\x03"
            && $mailboxes->peers() === [] && $links->isConnected($peer),
            'closing inbound NET/ROM releases only the circuit and leaves AX.25 connected');
        $nodeRequest = substr_replace($request, cm_fido_axip_encode_address($node, false), 7, 7);
        expect($inject($nodeRequest, $peer) === true && $opens === 2, 'a fresh authorized NODECALL circuit can open on the same AX.25 link');
        $packets = $drain();
        expect(cm_fido_axip_decode_address(substr($packets[0], 0, 7)) === $node
            && substr($packets[0], 17, 2) === "\x1b\x02", 'a new circuit has a fresh ID and answers from the requested NODECALL');
        $nodeNetwork = substr_replace($network, cm_fido_axip_encode_address($node, false), 7, 7);
        $inject($nodeNetwork . "\x1b\x02\0\0\x03", $peer);
        $packets = $drain();
        expect(substr(end($packets), 15) === "\x07\x02\0\0\x04"
            && $mailboxes->peers() === [] && $links->isConnected($peer),
            'remote NET/ROM disconnect is acknowledged and leaves AX.25 connected');
    } finally {
        $mailboxes->reset($peer);
        foreach (glob($tmp . '/.fbb-sessions/*') ?: [] as $path) {
            unlink($path);
        }
        rmdir($tmp . '/.fbb-sessions');
        rmdir($tmp);
    }
}

verifyInboundNetrom($log);

require_once dirname(__DIR__) . '/worker/cm-fido-ax25-fbb-receiver.php';
$spoolRoot = sys_get_temp_dir() . '/cm-fido-empty-session-' . bin2hex(random_bytes(8));
$sessionDir = $spoolRoot . '/.fbb-sessions';
mkdir($sessionDir, 0700, true);
$now = time();
$idle = ['phase' => 'idle', 'pending_queue_ids' => []];
$cases = [
    'empty' => $idle,
    'active' => ['active' => true] + $idle,
    'pending' => ['pending_queue_ids' => ['20261208172100-1234567890abcdef']] + $idle,
    'payload' => ['binary_payload_base64' => 'AA=='] + $idle,
    'partial-command' => ['line_buffer' => 'Rg=='] + $idle,
    'newly-written' => $idle,
];
$paths = [];
try {
    foreach ($cases as $name => $state) {
        $paths[$name] = $sessionDir . '/' . hash('sha256', $name) . '.json';
        file_put_contents($paths[$name], json_encode($state));
        touch($paths[$name], $name === 'newly-written' ? $now : $now - 180);
    }
    $restart = $paths['empty'] . '.restart';
    file_put_contents($restart, 'checkpoint');
    $paths['checkpoint'] = $restart;
    expect(CM_FIDO_AX25_FBB_Receiver::cleanupEmptySessions($spoolRoot, $now) === 1
        && !is_file($paths['empty']), 'housekeeping clears an old empty FBB session');
    unset($paths['empty']);
    expect(count(array_filter($paths, 'is_file')) === count($paths),
        'housekeeping retains active state, spool references, partial bytes, recent state and restart checkpoints');
} finally {
    foreach ($paths as $path) {
        if (is_file($path)) {
            unlink($path);
        }
    }
    rmdir($sessionDir);
    rmdir($spoolRoot);
}
