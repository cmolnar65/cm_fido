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

$GLOBALS['conversFixtureConfig'] = [];
function get_option(string $key, $default = false)
{
    return $key === CM_FIDO_Packet_Mail_Settings::OPTION_NAME ? $GLOBALS['conversFixtureConfig'] : $default;
}

final class CM_FIDO_Packet_Chat
{
    public static array $presenceRows = [];
    public static array $received = [];
    public static array $queued = [];
    public static array $marks = [];
    public static bool $suppress = false;

    public static function touch(...$args): void {}
    public static function leave(...$args): void {}
    public static function send(...$args): ?string { self::$received[] = $args; return null; }
    public static function topic(string $value): string { return strtolower($value); }
    public static function linkCursor(): int { return 0; }
    public static function linkMessages(int $after): array
    {
        return array_values(array_filter(self::$queued, static fn(array $row): bool => $row['id'] > $after));
    }
    public static function presence(bool $localOnly): array
    {
        return array_values(array_filter(self::$presenceRows, static fn(array $row): bool => !$localOnly || $row['remote_node'] === ''));
    }
    public static function wireIdentity(array $profile, string $call): string { return $call . ' -'; }
    public static function bridgeSeen(...$args): bool { return self::$suppress; }
    public static function bridgeMark(...$args): void { self::$marks[] = $args; }
}
require_once __DIR__ . '/../worker/class-cm-fido-bpq-chat-link.php';

$count = 0;
function bridge_check(bool $ok, string $label): void
{
    global $count;
    if (!$ok) {
        fwrite(STDERR, "FAIL: $label\n");
        exit(1);
    }
    $count++;
    echo "PASS: $label\n";
}
function bridge_receive(CM_FIDO_BPQ_Chat_Link $link, string $data, int $control = 0): void
{
    $link->handle(['address_count' => 2, 'control' => $control, 'data' => $data], 'N0ONE-2');
}
function bridge_output(CM_FIDO_BPQ_Chat_Circuit $circuit): string
{
    $p = new ReflectionProperty($circuit, 'output');
    $value = (string) $p->getValue($circuit);
    $p->setValue($circuit, '');
    return $value;
}
function bridge_sync(CM_FIDO_BPQ_Chat_Circuit $circuit): void
{
    (new ReflectionMethod($circuit, 'sync'))->invoke($circuit);
}
function bridge_local_users(CM_FIDO_BPQ_Chat_Circuit $circuit): array
{
    return (new ReflectionProperty($circuit, 'localUsers'))->getValue($circuit);
}

$conversActor = 'c:' . str_repeat('a', 62);
$localActor = str_repeat('b', 64);
$foreignBpqActor = str_repeat('c', 64);
CM_FIDO_Packet_Chat::$presenceRows = [
    ['actor' => $localActor, 'label' => 'K0LOC', 'topic' => 'general', 'remote_node' => ''],
    ['actor' => $conversActor, 'label' => 'KO4YAW', 'topic' => 'general', 'remote_node' => 'CONVERS'],
    ['actor' => $foreignBpqActor, 'label' => 'N0OTH', 'topic' => 'general', 'remote_node' => 'N0OTH-2'],
];

$link = new CM_FIDO_BPQ_Chat_Link('N0HUB-2', 'HUB', ['N0ONE-2' => 'IN'],
    static function (): bool { return true; }, static function (): void {});
bridge_receive($link, '', 0x2f);
bridge_receive($link, "*RTL\r");
$circuit = $link->route('N0ONE-2');
bridge_check($circuit instanceof CM_FIDO_BPQ_Chat_Circuit, 'BPQ peer links in the offline fixture');
bridge_output($circuit);
bridge_sync($circuit);
$users = bridge_local_users($circuit);
bridge_check(isset($users[$localActor]) && !isset($users[$conversActor]),
    'Disabled bridge retains local BPQ Chat and excludes Convers presence');
bridge_check(!isset($users[$foreignBpqActor]), 'Disabled bridge excludes other remote BPQ identities');
bridge_output($circuit);

$GLOBALS['conversFixtureConfig'] = ['convers_enabled' => 1, 'convers_bridge_bpq' => 1];
bridge_sync($circuit);
$users = bridge_local_users($circuit);
$wire = bridge_output($circuit);
bridge_check(isset($users[$localActor], $users[$conversActor]) && !isset($users[$foreignBpqActor]),
    'Enabled bridge exports Convers presence and excludes remote BPQ presence');
bridge_check(str_contains($wire, "\x01JN0HUB-2 KO4YAW "), 'Convers user is announced to the BPQ peer');

bridge_receive($link, "\x01JN0ONE-2 N0REM Remote User\r\x01TN0ONE-2 N0REM general\r");
$remoteActor = hash('sha256', 'bpq-chat:N0ONE-2:N0REM');
CM_FIDO_Packet_Chat::$queued = [
    ['id' => 1, 'sender' => $conversActor, 'recipient' => '', 'topic' => 'general', 'body' => 'Hello BPQ'],
    ['id' => 2, 'sender' => $conversActor, 'recipient' => $remoteActor, 'topic' => 'general', 'body' => 'Direct hello'],
];
bridge_sync($circuit);
$wire = bridge_output($circuit);
bridge_check(str_contains($wire, "\x01DN0HUB-2 KO4YAW Hello BPQ\r"), 'Convers public message is exported to BPQ');
bridge_check(str_contains($wire, "\x01SN0HUB-2 KO4YAW N0REM Direct hello\r"), 'Convers direct message targets the BPQ user');
bridge_check(count(CM_FIDO_Packet_Chat::$marks) === 2
    && CM_FIDO_Packet_Chat::$marks[0] === ['KO4YAW', 'general', 'Hello BPQ']
    && CM_FIDO_Packet_Chat::$marks[1] === ['KO4YAW', 'general', 'Direct hello', 'N0REM'],
    'Exported public and direct messages create distinct echo marks');

CM_FIDO_Packet_Chat::$received = [];
bridge_receive($link, "\x01SN0ONE-2 N0REM KO4YAW Reply to Convers\r");
$received = CM_FIDO_Packet_Chat::$received;
bridge_check(count($received) === 1 && ($received[0][4] ?? '') === $conversActor
    && ($received[0][3] ?? '') === 'Reply to Convers', 'BPQ direct message resolves to the Convers actor');
CM_FIDO_Packet_Chat::$suppress = true;
bridge_receive($link, "\x01DN0ONE-2 N0REM Reflected message\r");
bridge_check(count(CM_FIDO_Packet_Chat::$received) === 1, 'Marked reflected BPQ message is suppressed');
CM_FIDO_Packet_Chat::$suppress = false;
bridge_receive($link, "\x01DN0ONE-2 N0REM New public message\r");
bridge_check(count(CM_FIDO_Packet_Chat::$received) === 2, 'Unmarked BPQ public message enters Chat');

$GLOBALS['conversFixtureConfig'] = ['convers_enabled' => 1, 'convers_bridge_bpq' => 0];
bridge_sync($circuit);
$users = bridge_local_users($circuit);
$wire = bridge_output($circuit);
bridge_check(!isset($users[$conversActor]) && isset($users[$localActor]), 'Disabling bridge withdraws Convers presence');
bridge_check(str_contains($wire, "\x01LN0HUB-2 KO4YAW "), 'BPQ peer receives the Convers user departure');

echo "PASS $count BPQ-Convers bridge checks\n";
