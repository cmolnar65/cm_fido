<?php
declare(strict_types=1);

require_once __DIR__ . '/../worker/class-cm-fido-convers-codec.php';
define('ABSPATH', __DIR__);
require_once __DIR__ . '/../includes/class-cm-fido-packet-mail-settings.php';

final class CM_FIDO_External_Service_Defaults
{
    public static function enabledByDefault(): bool { return false; }
}
final class CM_FIDO_Terminal_Colors
{
    public const DEFAULTS = [];
}
final class CM_FIDO_Packet_Chat
{
    public static function topic(string $topic): ?string
    {
        $topic = trim($topic);
        if (!preg_match('/^[^\\p{C}]{1,32}$/uD', $topic)) {
            return null;
        }
        return function_exists('mb_strtolower') ? mb_strtolower($topic, 'UTF-8') : strtolower($topic);
    }
}

$count = 0;
function check_convers(bool $ok, string $label): void
{
    global $count;
    if (!$ok) {
        fwrite(STDERR, "FAIL: $label\n");
        exit(1);
    }
    $count++;
    echo "PASS: $label\n";
}
function rejects_convers(callable $fn, string $exception, string $label): void
{
    try {
        $fn();
    } catch (Throwable $error) {
        check_convers($error instanceof $exception, $label);
        return;
    }
    check_convers(false, $label);
}

$prefix = "/\xff\x80";
$codec = new CM_FIDO_Convers_Codec();
$host = $prefix . "HOST remote JNOS2 up\n";
check_convers($codec->feed(substr($host, 0, 2)) === [], 'Partial record is buffered');
check_convers($codec->feed(substr($host, 2, -1)) === [], 'Record without newline is buffered');
$events = $codec->feed("\n");
check_convers(count($events) === 1 && $events[0]['type'] === 'HOST'
    && $events[0]['host'] === 'remote' && $events[0]['version'] === 'JNOS2'
    && $events[0]['features'] === 'up', 'Fragmented HOST preserves host and features');

$events = $codec->feed($prefix . "USER xx9xxx remote 0 -1 100\r\n"
    . $prefix . "CMSG xx9xxx 100 Hello group\n"
    . $prefix . "UMSG xx9xxx ko4yaw Hello direct\n"
    . $prefix . "USER xx9xxx remote 0 100 200\n"
    . $prefix . "USER xx9xxx remote 0 200 -1\n");
check_convers(count($events) === 5, 'Combined records and CRLF decode in order');
check_convers($events[0]['type'] === 'USER' && $events[0]['from_channel'] === -1
    && $events[0]['to_channel'] === 100, 'USER join decodes channel');
check_convers($events[1]['type'] === 'CMSG' && $events[1]['channel'] === 100
    && $events[1]['from'] === 'xx9xxx' && $events[1]['text'] === 'Hello group', 'CMSG preserves source, channel and body');
check_convers($events[2]['type'] === 'UMSG' && $events[2]['to'] === 'ko4yaw'
    && $events[2]['text'] === 'Hello direct', 'UMSG preserves destination and body');
check_convers($events[3]['from_channel'] === 100 && $events[3]['to_channel'] === 200,
    'USER channel change retains both channels');
check_convers($events[4]['to_channel'] === -1, 'USER departure decodes');
$events = $codec->feed($prefix . "PING -1\n" . $prefix . "LOOP a b c\n" . $prefix . "UNKNOWN x\n");
check_convers(array_column($events, 'type') === ['PING', 'LOOP', 'UNKNOWN'], 'Control and unknown records stay distinct');
check_convers(CM_FIDO_Convers_Codec::record('HOST', ['local', 'ANYGO', 'up'])
    === $prefix . "HOST local ANYGO up\n", 'Outbound HOST uses JNOS host framing');
check_convers(CM_FIDO_Convers_Codec::record('CMSG', ['ko4yaw', '100', 'Hello'])
    === $prefix . "CMSG ko4yaw 100 Hello\n", 'Outbound CMSG framing is correct');
check_convers(CM_FIDO_Convers_Codec::record('UMSG', ['ko4yaw', 'xx9xxx', 'Hello'])
    === $prefix . "UMSG ko4yaw xx9xxx Hello\n", 'Outbound UMSG framing is correct');

foreach ([
    ["not a host record\n", 'Plain input is rejected'],
    [$prefix . "USER x h 0 -1 32768\n", 'Out-of-range channel is rejected'],
    [$prefix . "USER x h 0 -2 1\n", 'Invalid departure channel is rejected'],
    [$prefix . "CMSG x 100 bad\x01text\n", 'Control byte in message is rejected'],
    [$prefix . "UMSG x\n", 'Incomplete directed message is rejected'],
    [$prefix . str_repeat('X', 253) . "\n", 'Overlength record is rejected'],
] as [$wire, $label]) {
    rejects_convers(static fn() => (new CM_FIDO_Convers_Codec())->feed($wire), UnexpectedValueException::class, $label);
}
rejects_convers(static fn() => (new CM_FIDO_Convers_Codec())->feed(str_repeat('X', 256)),
    UnexpectedValueException::class, 'Unterminated overlength input is rejected');
rejects_convers(static fn() => CM_FIDO_Convers_Codec::record('CMSG', ['x', '1', "bad\rdata"]),
    InvalidArgumentException::class, 'Outbound control byte is rejected');
rejects_convers(static fn() => CM_FIDO_Convers_Codec::record('CMSG', ['x', '1', str_repeat('x', 256)]),
    InvalidArgumentException::class, 'Outbound overlength record is rejected');
rejects_convers(static fn() => CM_FIDO_Convers_Codec::record('UNSUPPORTED', []),
    InvalidArgumentException::class, 'Unsupported outbound command is rejected');

$defaults = CM_FIDO_Packet_Mail_Settings::defaults();
check_convers(empty($defaults['convers_enabled']) && empty($defaults['convers_bridge_bpq']),
    'Convers and BPQ bridge default to disabled');
$peers = CM_FIDO_Packet_Mail_Settings::convers_peers("peer.example 3600\n192.0.2.1 3600");
check_convers(count($peers ?? []) === 2 && ($peers['peer.example:3600']['port'] ?? null) === 3600,
    'Multiple outbound peers parse');
check_convers(CM_FIDO_Packet_Mail_Settings::convers_peers("peer 0") === null,
    'Invalid peer port is rejected');
check_convers(CM_FIDO_Packet_Mail_Settings::convers_peers("peer 3600\nPEER 3600") === null,
    'Duplicate peer endpoints are rejected');
$channels = CM_FIDO_Packet_Mail_Settings::convers_channels("100 Regional\n200 Weather");
check_convers(($channels[100] ?? null) === 'regional' && ($channels[200] ?? null) === 'weather',
    'Numeric channels map to normalized topics');
check_convers(CM_FIDO_Packet_Mail_Settings::convers_channels("100 General\n101 General") === null,
    'Duplicate topic mappings are rejected');
check_convers(CM_FIDO_Packet_Mail_Settings::convers_channels("32768 General") === null,
    'Out-of-range mapping is rejected');
echo "PASS $count Convers codec and settings checks\n";
