<?php
declare(strict_types=1);

define('ABSPATH', '/tmp/');
require_once __DIR__ . '/../includes/class-cm-fido-aprs-tx-settings.php';
require_once __DIR__ . '/../includes/class-cm-fido-aprs-messages.php';
require_once __DIR__ . '/../worker/class-cm-fido-aprs-messenger.php';
require_once __DIR__ . '/../worker/class-cm-fido-aprs-decoder.php';

function expect(bool $ok, string $label): void
{
    if (!$ok) {
        fwrite(STDERR, "FAIL: $label\n");
        exit(1);
    }
    echo "PASS: $label\n";
}
function parse_frame(string $src, string $payload): ?array
{
    return CM_FIDO_APRS_Messages::decode(cm_fido_ax25_inspect_frame(CM_FIDO_APRS_Transmit::frame($src, $payload, 240)));
}

$settings = CM_FIDO_APRS_TX_Settings::sanitize([
    'beacon_enabled' => 1, 'beacon_latitude' => '40', 'beacon_longitude' => '-105',
    'beacon_symbol' => '/>', 'beacon_comment' => 'Fido', 'message_ports' => ['4', '5'],
    'beacon_ports' => [4 => ['enabled' => 1, 'interval' => 10, 'path' => 'WIDE1-1, WIDE2-1'],
        5 => ['enabled' => 1, 'interval' => 10]],
], [4 => ['transmit' => true], 5 => ['transmit' => false]]);
expect($settings['message_ports'] === [4] && array_keys($settings['beacon_ports']) === [4], 'listen-only ports cannot be saved as transmit ports');
$tx = new CM_FIDO_APRS_Transmit('KO4YAW-7', $settings, [4]);
expect($tx->beacon(5, 240, 1000) === null, 'station beacon skips the unavailable port');
$frame = cm_fido_ax25_inspect_frame($tx->beacon(4, 240, 1000));
$position = CM_FIDO_APRS_Decoder::decode($frame);
expect($frame['digipeaters'] === ['WIDE1-1', 'WIDE2-1'] && $position['fields']['comment'] === 'Fido'
    && $position['fields']['latitude'] === 40.0 && $position['fields']['longitude'] === -105.0, 'station beacon encodes the configured position, symbol, comment, and path');
expect($tx->beacon(4, 240, 1599) === null && $tx->beacon(4, 240, 1600) !== null, 'station beacon honors its port interval');
expect(CM_FIDO_APRS_Transmit::frame('KO4YAW', str_repeat('X', 81), 80) === null, 'transmit respects the port PACLEN');

expect(CM_FIDO_APRS_Transmit::internetBeacon('KO4YAW-7', $settings) === null,
    'existing settings leave Internet beaconing off');
$internetSettings = ['is_beacon_enabled' => 1, 'beacon_enabled' => 0, 'beacon_ports' => []] + $settings;
expect(CM_FIDO_APRS_Transmit::internetBeacon('KO4YAW-7', $internetSettings)
    === "KO4YAW-7>APRS,TCPIP*:!4000.00N/10500.00W>Fido\r\n",
    'Internet beacon uses the login callsign, position, symbol and comment without an RF port');
expect(CM_FIDO_APRS_Transmit::internetBeacon('KO4YAW-7', ['beacon_comment' => "bad\r\n"] + $internetSettings) === null
    && CM_FIDO_APRS_Transmit::internetBeacon('KO4YAW-7', ['beacon_latitude' => ''] + $internetSettings) === null,
    'Internet beacon rejects invalid saved position and comment data');

$body = str_repeat('x', 67);
$message = parse_frame('K0ABC', CM_FIDO_APRS_Messages::payload('KO4YAW', $body, 'a123b'));
expect($message['id'] === 'a123b' && $message['body'] === $body && $message['target'] === 'KO4YAW', 'a full-length message round-trips with its text and case-sensitive ID');
expect(parse_frame('K0ABC', ':KO4YAW   :acka123b')['receipt'] === 'ack'
    && parse_frame('K0ABC', ':KO4YAW   :reja123b')['receipt'] === 'rej', 'acknowledgments and rejections decode separately');
expect(parse_frame('K0ABC', ':KO4YAW   :' . str_repeat('x', 68)) === null
    && parse_frame('K0ABC', ':KO4YAW   :extra{abc123') === null, 'invalid message lengths and IDs are rejected');

final class CM_FIDO_APRS
{
    public static function receive_ports(): array { return [4, 5]; }
    public static function message_ports(): array { return [4]; }
}
final class CM_FIDO_Packet_Users
{
    public static function terminal_profile(int $user): ?object
    {
        return $user === 7 ? (object) ['permit_email' => 1, 'callsign' => 'KO4YAW'] : null;
    }
}

$wpdb = new class {
    public string $prefix = 'wp_';
    public array $queries = [];
    public ?object $row = null;
    public function prepare(string $query, ...$args): array
    {
        $values = [];
        $query = preg_replace_callback('/%[isd]/', static function (array $match) use (&$args, &$values): string {
            $value = array_shift($args);
            if ($match[0] === '%i') {
                return (string) $value;
            }
            $values[] = $value;
            return $match[0];
        }, $query);
        return [$query, $values];
    }
    public function get_col($query): array { return $query[1][0] === 'KO4YAW' ? [7] : []; }
    public function get_var($query): int { return 0; }
    public function get_row($query): ?object
    {
        return $this->row && (int) $this->row->next_attempt <= (int) $query[1][1] ? $this->row : null;
    }
    public function query($query): int { $this->queries[] = $query; return 1; }
    public function insert(string $table, array $row): int { $this->row = (object) (['id' => 1, 'attempts' => 0, 'map_peer' => ''] + $row); return 1; }
    public function update(string $table, array $changes, array $where): int
    {
        foreach ($changes as $field => $value) {
            $this->row->$field = $value;
        }
        return 1;
    }
};

$rx = new CM_FIDO_APRS_Messenger();
$incoming = cm_fido_ax25_inspect_frame(CM_FIDO_APRS_Transmit::frame('K0ABC', ':KO4YAW   :Hello{A1', 240));
$rx->receive(5, $incoming);
expect(count($wpdb->queries) === 1 && str_contains($wpdb->queries[0][0], "'inbound'"), 'receive-only ports store messages but never queue an acknowledgment');
$rx->receive(4, $incoming);
expect(count($wpdb->queries) === 3 && str_contains($wpdb->queries[2][0], "'ack'"), 'a writable receiving port queues a numbered message acknowledgment');
expect(!CM_FIDO_APRS_Messages::queue(8, 'K0ABC', 'Hello', 4)
    && !CM_FIDO_APRS_Messages::queue(7, 'K0ABC', 'Hello', 5)
    && CM_FIDO_APRS_Messages::queue(7, 'K0ABC', 'Hello', 4), 'outbox requires an approved identity and an eligible port');
$now = time();
$frames = [];
$send = static function (string $frame) use (&$frames): bool { $frames[] = $frame; return true; };
$rx->tick(4, 240, $send, $now);
expect($wpdb->row->state === 'awaiting_ack' && CM_FIDO_APRS_Messages::decode(cm_fido_ax25_inspect_frame($frames[0]))['id'] === $wpdb->row->wire_id,
    'transmission reserves the retry turn and puts the stored ID on the wire');
$rx->tick(4, 240, $send, $now + 29);
expect(count($frames) === 1, 'the retry waits for the acknowledgment window');
$rx->tick(4, 240, $send, $now + 35);
expect(count($frames) === 2 && $frames[0] === $frames[1], 'retry preserves the original message and ID');
$ack = cm_fido_ax25_inspect_frame(CM_FIDO_APRS_Transmit::frame('K0ABC', ':KO4YAW   :ack' . $wpdb->row->wire_id, 240));
$rx->receive(4, $ack);
$last = end($wpdb->queries);
expect($last[1] === ['delivered', $last[1][1], 'KO4YAW', 'K0ABC', $wpdb->row->wire_id]
    && str_contains($last[0], "state='awaiting_ack'"), 'receipt matches both station identities and the exact wire ID');
