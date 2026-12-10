<?php
declare(strict_types=1);

define('ABSPATH', __DIR__);
require_once __DIR__ . '/../includes/class-cm-fido-packet-mail-settings.php';
require_once __DIR__ . '/../worker/class-cm-fido-netrom-terminal-circuit.php';

function cm_fido_axip_encode_address(string $call, bool $last): string
{
    return cm_fido_ax25_encode_address($call, $last);
}

function cm_fido_axip_decode_address(string $field): ?string
{
    return cm_fido_ax25_decode_address($field);
}

function cm_fido_axip_crc(string $body): int
{
    $crc = 0xffff;
    foreach (str_split($body) as $byte) {
        $crc ^= ord($byte);
        for ($bit = 0; $bit < 8; $bit++) {
            $crc = ($crc >> 1) ^ (($crc & 1) ? 0x8408 : 0);
        }
    }
    return $crc;
}

// Exercise the BPQ records with an in-memory circuit and presence store.
final class CM_FIDO_AX25_Link_Engine
{
    public static array $sent = [];
    public static array $netromSent = [];
    private bool $connected = false;

    public function __construct(private string $local, ...$args) {}
    public function connectPeer($peer, $send, $log): bool
    {
        $body = cm_fido_ax25_encode_address($peer, false, true)
            . cm_fido_ax25_encode_address($this->local, true) . "\x3f";
        $send($peer, $body . pack('v', cm_fido_axip_crc($body) ^ 0xffff));
        return true;
    }
    public function isConnecting($peer): bool { return !$this->connected; }
    public function isConnected($peer): bool { return $this->connected; }
    public function handle($frame, $peer, $send, $log, $receive, $netrom): void
    {
        $this->connected = true;
        if (isset($frame['netrom'])) {
            $netrom($peer, $frame['netrom']);
        } else {
            $receive($peer, $frame['data'] ?? '');
        }
    }
    public function tick(...$args): void {}
    public function queueTerminalNetrom($peer, $packet): bool
    {
        if (strlen($packet) > 179) {
            return false;
        }
        self::$netromSent[$peer][] = $packet;
        return true;
    }
    public function terminalQueueReady($peer): bool { return true; }
    public function sendApplication($peer, $bytes): bool
    {
        self::$sent[$peer] = (self::$sent[$peer] ?? '') . $bytes;
        return true;
    }
    public function releaseTerminalPeer(...$args): void { $this->connected = false; }
    public function forgetTemporaryPeer(...$args): void {}
}

final class CM_FIDO_Packet_Chat
{
    public static array $present = [];
    public static array $messages = [];
    public static bool $store = true;
    public static array $local = [];

    public static function touch($session, $actor, $label, $topic, $node, $identity): void
    {
        self::$present[$session] = [$label, $topic, $node, $identity];
    }
    public static function leave($session): void { unset(self::$present[$session]); }
    public static function send(...$message): ?string
    {
        if (!self::$store) {
            return 'Storage unavailable';
        }
        self::$messages[] = $message;
        return null;
    }
    public static function topic($topic): string { return strtolower($topic); }
    public static function linkCursor(): int { return 0; }
    public static function linkMessages($cursor): array { return []; }
    public static function presence($localOnly): array { return self::$local; }
    public static function wireIdentity($profile, $call): string { return ($profile['name'] ?? $call) . ' -'; }
}

require __DIR__ . '/../worker/class-cm-fido-bpq-chat-link.php';

function check(bool $condition, string $description): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: $description\n");
        exit(1);
    }
    echo "PASS: $description\n";
}

$chat = new CM_FIDO_BPQ_Chat_Link('N0HUB-2', 'HUB', ['N0ONE-2' => 'IN', 'N0TWO-2' => 'OUT'],
    static function (): bool { return true; }, static function (): void {});

function receive(CM_FIDO_BPQ_Chat_Link $chat, string $peer, string $data, int $control = 0): void
{
    $chat->handle(['address_count' => 2, 'control' => $control, 'data' => $data], $peer);
}

$chat->tick();
receive($chat, 'N0ONE-2', '', 0x2f);
receive($chat, 'N0TWO-2', '', 0x63);
receive($chat, 'N0ONE-2', "*RTL\r");
// LinBPQ 6.0.26.1 emits a mixed-case SID. Hold OK until *RTL is sent.
receive($chat, 'N0TWO-2', '[BPQChat');
$chat->tick();
check(!isset(CM_FIDO_AX25_Link_Engine::$sent['N0TWO-2']), 'An incomplete SID does not send *RTL');
receive($chat, 'N0TWO-2', "Server-6.0.26.1]\r");
$chat->tick();
check((CM_FIDO_AX25_Link_Engine::$sent['N0TWO-2'] ?? '') === "*RTL\r",
    'Fido sends *RTL after the complete mixed-case LinBPQ SID and before receiving OK');
check($chat->route('N0TWO-2') === null, 'Outbound peer is not linked before OK');
receive($chat, 'N0TWO-2', "\0OK\r\n");
check($chat->route('N0ONE-2') !== null && $chat->route('N0TWO-2') !== null, 'Inbound and outbound peers link simultaneously');

// LinBPQ's initial state can include a notice for its receiving node.
receive($chat, 'N0ONE-2', "\x01NN0ONE-2 N0HUB-2 HUB\r\x01JN0ONE-2 N0ALFA Alice CO\r\x01TN0ONE-2 N0ALFA Colorado\r");
receive($chat, 'N0TWO-2', "\x01JN0TWO-2 N0BETA Bob NY\r");
receive($chat, 'N0ONE-2', "\x01DN0ONE-2 N0ALFA Hello world\r\x01DN0ONE-2 N0ALFA Hello world\r");
receive($chat, 'N0TWO-2', "\x01SN0TWO-2 N0BETA N0ALFA Private reply\r");
for ($i = 0; $i < 8; $i++) {
    $chat->tick();
}
$sent = CM_FIDO_AX25_Link_Engine::$sent;
check(str_contains($sent['N0TWO-2'], "\x01NN0HUB-2 N0ONE-2 ") &&
    str_contains($sent['N0TWO-2'], "\x01JN0ONE-2 N0ALFA Alice CO\r\x01TN0ONE-2 N0ALFA colorado\r"),
    'The relay advertises the remote node, user, and topic');
check(count(CM_FIDO_Packet_Chat::$messages) === 1 &&
    substr_count($sent['N0TWO-2'], "\x01DN0ONE-2 N0ALFA Hello world\r") === 1 &&
    !str_contains($sent['N0ONE-2'], 'Hello world'), 'Topic data is displayed and relayed once with no echo');
check(str_contains($sent['N0ONE-2'], "\x01SN0TWO-2 N0BETA N0ALFA Private reply\r") &&
    !str_contains($sent['N0TWO-2'], 'Private reply'), 'Direct messages go only to the recipient branch');

receive($chat, 'N0TWO-2', "\x01NN0TWO-2 N0ONE-2 DUP\r\x01DN0ONE-2 N0ALFA Wrong branch\r");
check(count(CM_FIDO_Packet_Chat::$messages) === 1, 'Duplicate routes cannot inject records for another branch');
$chat->transportClosed('N0ONE-2');
check($chat->route('N0ONE-2') === null && $chat->route('N0TWO-2') !== null &&
    array_column(CM_FIDO_Packet_Chat::$present, 0) === ['N0BETA'],
    'Disconnect withdraws the matching branch and preserves the other peer');

check($chat->peerStatus()['N0ONE-2']['stage'] === 'Waiting for inbound' &&
    $chat->peerStatus()['N0ONE-2']['last_failure'] === 'linked: transport_closed',
    'Status retains the disconnected peer and its last reason');

$first = new CM_FIDO_BPQ_Chat_Link('N0AAA-2', 'ALFA', ['N0ZZZ-2' => 'OUT'],
    static function (): bool { return true; }, static function (): void {});
$second = new CM_FIDO_BPQ_Chat_Link('N0ZZZ-2', 'ZULU', ['N0AAA-2' => 'OUT'],
    static function (): bool { return true; }, static function (): void {});
$first->tick(['N0ZZZ-2' => true]);
check($first->peerStatus()['N0ZZZ-2']['stage'] === 'Waiting to retry', 'Stopped MAP stays idle');
$first->tick();
$second->tick();
receive($first, 'N0ZZZ-2', '', 0x3f);
receive($second, 'N0AAA-2', '', 0x3f);
check($first->peerStatus()['N0ZZZ-2']['stage'] === 'Waiting for SID' &&
    $second->peerStatus()['N0AAA-2']['stage'] === 'Waiting for *RTL',
    'Simultaneous outbound opens select opposite handshake roles');
$second->tick();
receive($first, 'N0ZZZ-2', CM_FIDO_AX25_Link_Engine::$sent['N0AAA-2']);
$first->tick();
receive($second, 'N0AAA-2', CM_FIDO_AX25_Link_Engine::$sent['N0ZZZ-2']);
$second->tick();
receive($first, 'N0ZZZ-2', "OK\r");
check($first->route('N0ZZZ-2') !== null && $second->route('N0AAA-2') !== null,
    'Simultaneous open completes both application handshakes');

$test = new CM_FIDO_BPQ_Chat_Link('N0HUB-2', 'HUB', ['N0ERR-2' => 'OUT'],
    static function (): bool { return true; }, static function (): void {});
$test->tick();
receive($test, 'N0ERR-2', '', 0x63);
receive($test, 'N0ERR-2', "Please enter your Name\r");
check($test->peerStatus()['N0ERR-2']['last_failure'] === 'sid: remote_refusal',
    'Refusal reports the stage that was waiting for the SID');

$relay = new CM_FIDO_BPQ_Chat_Link('N0HUB-2', 'HUB', ['N0ONE-2' => 'IN', 'N0TWO-2' => 'IN'],
    static function (): bool { return true; }, static function (): void {});
foreach (['N0ONE-2', 'N0TWO-2'] as $peer) {
    receive($relay, $peer, '', 0x3f);
    receive($relay, $peer, "*RTL\r");
}
receive($relay, 'N0ONE-2', "\x01JN0ONE-2 N0ALFA Alice CO\r");
$relay->tick();
receive($relay, 'N0ONE-2', "\x01IN0ONE-2 N0ALFA Alice Denver\r");
CM_FIDO_Packet_Chat::$store = false;
receive($relay, 'N0ONE-2', "\x01DN0ONE-2 N0ALFA Delivered through hub\r");
for ($i = 0; $i < 8; $i++) {
    $relay->tick();
}
check(str_contains(CM_FIDO_AX25_Link_Engine::$sent['N0TWO-2'], "\x01IN0ONE-2 N0ALFA Alice Denver\r"),
    'Name and QTH updates reach the other branch');
check(str_contains(CM_FIDO_AX25_Link_Engine::$sent['N0TWO-2'], "\x01DN0ONE-2 N0ALFA Delivered through hub\r"),
    'Transit delivery survives local storage failure');

require __DIR__ . '/../worker/class-cm-fido-packet-map-reporter.php';
$location = new ReflectionMethod(CM_FIDO_Packet_Map_Reporter::class, 'locationPayload');
$position = new ReflectionMethod(CM_FIDO_Packet_Map_Reporter::class, 'chatPosition');
foreach ([
    'DM79' => '39.500000,-105.000000',
    'DM79OQ' => '39.687500,-104.791667',
    'DM79OQ75' => '39.689583,-104.770833',
    '39.25 -104.75' => '39.250000,-104.750000',
    '99 100' => '',
] as $input => $expected) {
    check($position->invoke(null, $location->invoke(null, $input)) === $expected, "Chat Map position for $input");
}
check($location->invoke(null, 'DM79OQ75') === ['locator' => 'DM79OQ75'],
    'Packet Nodes retains its Maidenhead locator payload');

$sendFrame = static function (string $peer, string $bytes) use (&$frames): bool {
    $frames[] = [$peer, $bytes];
    return true;
};
$ignoreLog = static function (): void {};
$frames = [];
$parsed = CM_FIDO_Packet_Mail_Settings::chat_link_peers("N0CHT-4 OUT VIA N0HOP-7|C 1 N0DST-7|CHAT\nN0DIG-4 OUT DIGI N0DGI-1,N0DGZ-2");
check(is_array($parsed) && $parsed['N0CHT-4']['map'] === 'N0HOP-7' && $parsed['N0DIG-4']['map'] === 'N0DGI-1',
    'Peer settings preserve the Chat callsign and select the first-hop MAP');
check(CM_FIDO_Packet_Mail_Settings::chat_link_peers("N0CHT-4 IN VIA N0HOP-7|CHAT") === null
    && CM_FIDO_Packet_Mail_Settings::chat_link_peers("N0CHT-4 OUT VIA N0HOP-7|BYE") === null,
    'Settings reject inbound scripts and commands outside the connection subset');

$routed = new CM_FIDO_BPQ_Chat_Link('N0HUB-2', 'HUB', $parsed, $sendFrame, $ignoreLog);
$routed->tick();
receive($routed, 'N0CHT-4', '', 0x63);
$routed->tick();
check(CM_FIDO_AX25_Link_Engine::$sent['N0HOP-7'] === "C 1 N0DST-7\r", 'Connect script starts on its first-hop circuit');
receive($routed, 'N0CHT-4', "N0HOP-7} *** Connected to N0DST-7\r");
$routed->tick();
check(str_ends_with(CM_FIDO_AX25_Link_Engine::$sent['N0HOP-7'], "CHAT\r"), 'A remote connection advances to the CHAT step');
receive($routed, 'N0CHT-4', "N0DST-7} Connected to CHAT\r[BPQChatServer-6.0.25.40]\r");
$routed->tick();
check(str_ends_with(CM_FIDO_AX25_Link_Engine::$sent['N0HOP-7'], "*RTL\r"), 'Routed Chat sends the peer login after the SID');
receive($routed, 'N0CHT-4', "OK\r");
check($routed->route('N0CHT-4') !== null && $routed->route('N0HOP-7') === null,
    'Script completion publishes the application identity instead of the physical hop');

[$map, $wire] = $frames[1];
$digis = cm_fido_ax25_inspect_frame(substr($wire, 0, -2));
check($map === 'N0DGI-1' && $digis['destination'] === 'N0DIG-4'
    && $digis['digipeaters'] === ['N0DGI-1', 'N0DGZ-2'] && cm_fido_axip_crc($wire) === 0xf0b8,
    'Digipeated SABM carries the configured address chain and valid FCS');
$reply = cm_fido_ax25_encode_address('N0HUB-2', false)
    . cm_fido_ax25_encode_address('N0DIG-4', false, true)
    . cm_fido_ax25_encode_address('N0DGZ-2', false, true)
    . cm_fido_ax25_encode_address('N0DGI-1', true, true) . "\x73";
$frame = cm_fido_ax25_inspect_frame($reply);
check($routed->receivePeer($frame) === 'N0DIG-4' && $routed->receiveMap('N0DIG-4') === 'N0DGI-1',
    'Reverse digipeater path resolves to the verified first-hop MAP');
$frame['frame'][27] = chr(ord($frame['frame'][27]) & 0x7f);
$routed->handle($frame, 'N0DIG-4');
check($routed->peerStatus()['N0DIG-4']['stage'] === 'AX.25 connecting', 'A partial digipeater path cannot open Chat');
$routed->handle(cm_fido_ax25_inspect_frame($reply), 'N0DIG-4');
check($routed->peerStatus()['N0DIG-4']['stage'] === 'Waiting for SID', 'A completed digipeater path opens Chat');

$netrom = new CM_FIDO_BPQ_Chat_Link('N0HUB-2', 'HUB',
    CM_FIDO_Packet_Mail_Settings::chat_link_peers('N0NRM-4 OUT NETROM N0RTE-7'), $sendFrame, $ignoreLog);
$netrom->tick();
receive($netrom, 'N0NRM-4', '', 0x63);
$netrom->tick();
$request = CM_FIDO_AX25_Link_Engine::$netromSent['N0RTE-7'][0];
check(ord($request[19]) === 1 && cm_fido_axip_decode_address(substr($request, 7, 7)) === 'N0NRM-4',
    'NET/ROM connection request targets the Chat application over its neighbour');
$prefix = cm_fido_axip_encode_address('N0NRM-4', false) . cm_fido_axip_encode_address('N0HUB-2', false)
    . "\x10" . substr($request, 15, 2);
$deliverNetrom = static function (string $packet) use ($netrom): void {
    $netrom->handle(['address_count' => 2, 'control' => 0, 'netrom' => $packet], 'N0NRM-4');
};
$deliverNetrom($prefix . "\x12\x34\x02\x01");
$deliverNetrom($prefix . "\x00\x00\x05[BPQChatServer-6.0.26.1]\r");
$netrom->tick();
$netrom->tick();
check((bool) array_filter(CM_FIDO_AX25_Link_Engine::$netromSent['N0RTE-7'],
    static fn(string $packet): bool => substr($packet, 20) === "*RTL\r"), 'NET/ROM carries the Chat login in L4 information');
$deliverNetrom($prefix . "\x01\x01\x05OK\r");
$netrom->tick();
check($netrom->route('N0NRM-4') !== null, 'NET/ROM Chat becomes linked after its peer responds');

$bothPeers = CM_FIDO_Packet_Mail_Settings::chat_link_peers('N0BTH-4 BOTH');
check(($bothPeers['N0BTH-4']['direction'] ?? '') === 'BOTH'
    && CM_FIDO_Packet_Mail_Settings::chat_link_peers("N0BTH-4 IN\nN0BTH-4 OUT") === null,
    'BOTH uses one peer record and legacy duplicate rows are still rejected');
check(CM_FIDO_Packet_Mail_Settings::chat_link_peers('N0BTH-4 BOTH NETROM N0HOP-7') === null
    && CM_FIDO_Packet_Mail_Settings::chat_link_peers('N0BTH-4 BOTH DIGI N0HOP-7') !== null,
    'BOTH supports digipeated paths and keeps outbound-only transports explicit');

$frames = [];
$both = new CM_FIDO_BPQ_Chat_Link('N0HUB-2', 'HUB', $bothPeers, $sendFrame, $ignoreLog);
receive($both, 'N0BTH-4', '', 0x3f);
receive($both, 'N0BTH-4', "*RTL\r");
$both->tick();
check($both->peerStatus()['N0BTH-4']['stage'] === 'Linked' && $frames === [],
    'BOTH accepts inbound and does not dial while linked');
$both->transportClosed('N0BTH-4');
$both->tick();
check($both->peerStatus()['N0BTH-4']['stage'] === 'Listening and waiting to retry' && $frames === [],
    'BOTH listens during outbound retry backoff');
receive($both, 'N0BTH-4', '', 0x3f);
receive($both, 'N0BTH-4', "*RTL\r");
check($both->peerStatus()['N0BTH-4']['stage'] === 'Linked', 'BOTH accepts a reconnect during backoff');

$both->transportClosed('N0BTH-4');
$both->retryOutbound(['N0BTH-4' => true]);
$both->tick(['N0BTH-4' => true]);
check($frames === [], 'A stopped BOTH MAP does not dial');
$both->retryOutbound();
$both->tick();
$both->tick();
check(count($frames) === 1 && $both->peerStatus()['N0BTH-4']['stage'] === 'AX.25 connecting',
    'BOTH initiates one outbound attempt and keeps the same circuit while connecting');
receive($both, 'N0BTH-4', '', 0x73);
receive($both, 'N0BTH-4', "[BPQChatServer-6.0.25.40]\r");
$both->tick();
check(str_ends_with(CM_FIDO_AX25_Link_Engine::$sent['N0BTH-4'], "*RTL\r"), 'BOTH sends the outbound Chat login');
receive($both, 'N0BTH-4', "OK\r");
check($both->peerStatus()['N0BTH-4']['stage'] === 'Linked', 'BOTH completes the outbound Chat handshake');
