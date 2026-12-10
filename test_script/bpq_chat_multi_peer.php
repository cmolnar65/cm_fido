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

    public static function touch($session, $actor, $label, $topic, $node): void
    {
        self::$present[$session] = [$label, $topic, $node];
    }
    public static function leave($session): void { unset(self::$present[$session]); }
    public static function send(...$message): ?string
    {
        self::$messages[] = $message;
        return null;
    }
    public static function topic($topic): string { return strtolower($topic); }
    public static function linkCursor(): int { return 0; }
    public static function linkMessages($cursor): array { return []; }
    public static function presence($localOnly): array { return []; }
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
receive($chat, 'N0TWO-2', "OK\r");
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
