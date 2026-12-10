<?php
declare(strict_types=1);

// Exercise the BPQ records with an in-memory circuit and presence store.
final class CM_FIDO_AX25_Link_Engine
{
    public static array $sent = [];
    private bool $connected = false;

    public function __construct(...$args) {}
    public function connectPeer($peer, ...$args): bool { return true; }
    public function isConnecting($peer): bool { return !$this->connected; }
    public function isConnected($peer): bool { return $this->connected; }
    public function handle($frame, $peer, $send, $log, $receive): void
    {
        $this->connected = true;
        $receive($peer, $frame['data']);
    }
    public function tick(...$args): void {}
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
    static function (): void {}, static function (): void {});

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
    static function (): void {}, static function (): void {});
$second = new CM_FIDO_BPQ_Chat_Link('N0ZZZ-2', 'ZULU', ['N0AAA-2' => 'OUT'],
    static function (): void {}, static function (): void {});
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
    static function (): void {}, static function (): void {});
$test->tick();
receive($test, 'N0ERR-2', '', 0x63);
receive($test, 'N0ERR-2', "Please enter your Name\r");
check($test->peerStatus()['N0ERR-2']['last_failure'] === 'sid: remote_refusal',
    'Refusal reports the stage that was waiting for the SID');

$relay = new CM_FIDO_BPQ_Chat_Link('N0HUB-2', 'HUB', ['N0ONE-2' => 'IN', 'N0TWO-2' => 'IN'],
    static function (): void {}, static function (): void {});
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
