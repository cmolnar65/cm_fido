<?php
declare(strict_types=1);
define('ABSPATH', __DIR__);
require_once __DIR__ . '/../includes/class-cm-fido-aprs-gateway.php';
require_once __DIR__ . '/../worker/class-cm-fido-aprs-igate.php';
require_once __DIR__ . '/../worker/class-cm-fido-aprs-mail-notice.php';
require_once __DIR__ . '/../includes/class-cm-fido-aprs-messages.php';

function check(bool $condition, string $label): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: $label\n");
        exit(1);
    }
    echo "PASS: $label\n";
}

function packet(string $data, array $path = []): array
{
    return cm_fido_ax25_inspect_frame(CM_FIDO_APRS_Transmit::frame('K1ABC-9', $data, 240, $path));
}

$direct = ':N0XYZ-7  :Hello{123';
$gated = 'K1ABC-9>APRS,TCPIP*,qAC,FIRST:' . $direct;
check(CM_FIDO_APRS_IGate::rfPacket(packet($direct))['source'] === 'K1ABC-9', 'Direct RF APRS message is eligible');
foreach (['TCPIP', 'TCPXX', 'NOGATE', 'RFONLY'] as $token) {
    check(CM_FIDO_APRS_IGate::rfPacket(packet($direct, [$token])) === null, "$token blocks the RF uplink");
}
check(CM_FIDO_APRS_IGate::rfPacket(packet('?APRS?')) === null, 'Generic RF query is suppressed');
check(CM_FIDO_APRS_IGate::rfPacket(packet('}' . $gated)) === null, 'Internet-origin third-party frame cannot loop back');
check(CM_FIDO_APRS_IGate::rfPacket(packet('}N0XYZ-7>APRS:>RF relay'))['source'] === 'N0XYZ-7', 'RF-only third-party wrapper is stripped');
$repeated = packet($direct, ['WIDE1-1']);
$repeated['frame'][20] = chr(ord($repeated['frame'][20]) | 0x80);
check(CM_FIDO_APRS_IGate::rfPacket($repeated)['digipeaters'] === ['WIDE1-1*'], 'Uplink preserves the repeated flag');
check(CM_FIDO_APRS_IGate::parse($gated . "\r\n# forged") === null, 'Multi-line TNC2 injection is rejected');
$fromIs = CM_FIDO_APRS_IGate::parse($gated);
check(CM_FIDO_APRS_IGate::downlinkTarget($fromIs, 'OTHER-7') === 'N0XYZ-7', 'Downlink recognizes an addressed station message');
check(CM_FIDO_APRS_IGate::downlinkTarget($fromIs, 'FIRST') === '', 'Downlink excludes our own ingress');
$fromIs['payload'] = '>Status';
check(CM_FIDO_APRS_IGate::downlinkTarget($fromIs, 'OTHER-7') === '', 'Internet status is excluded from RF');
$settings = CM_FIDO_APRS_Gateway::sanitize(
    ['is_uplink' => [1, 4, 5, 6], 'is_downlink' => [1, 4, 5, 6], 'mail_notice_port' => 4],
    [1 => ['enabled' => true, 'transmit' => true], 4 => ['enabled' => true, 'transmit' => false],
        5 => ['enabled' => true, 'transmit' => true], 6 => ['enabled' => false, 'transmit' => false]]
);
check($settings['is_uplink'] === [4, 5] && $settings['is_downlink'] === [5] && $settings['mail_notice_port'] === 0,
    'Listen-only channels can gate up and cannot transmit');
check(CM_FIDO_APRS_Gateway::sanitize(['is_filter' => "m/25\r\nuser other"], []) === null, 'Login rejects injected commands');
check($settings['is_beacon_enabled'] === 0 && $settings['is_beacon_interval'] === 30,
    'Internet beacon defaults to off and a 30-minute interval');
$beaconSettings = CM_FIDO_APRS_Gateway::sanitize(['is_beacon_enabled' => '1', 'is_beacon_interval' => '5'], []);
check($beaconSettings['is_beacon_enabled'] === 1 && $beaconSettings['is_beacon_interval'] === 5
    && CM_FIDO_APRS_Gateway::sanitize(['is_beacon_interval' => '4'], []) === null
    && CM_FIDO_APRS_Gateway::sanitize(['is_beacon_interval' => '1441'], []) === null,
    'Internet beacon saves independently and validates its interval');
$weatherSettings = CM_FIDO_APRS_Gateway::sanitize(['is_weather_enabled' => '1', 'is_weather_interval' => '15'], []);
check($settings['is_weather_enabled'] === 0 && $settings['is_weather_interval'] === 30
    && $weatherSettings['is_weather_enabled'] === 1 && $weatherSettings['is_weather_interval'] === 15
    && $weatherSettings['is_beacon_enabled'] === 0
    && CM_FIDO_APRS_Gateway::sanitize(['is_weather_interval' => '1441'], []) === null,
    'APRS-IS weather has its own opt-in setting and validated interval');
check(CM_FIDO_APRS_Mail_Notice::target('K1ABC-9', '0') === 'K1ABC'
    && CM_FIDO_APRS_Mail_Notice::target('K1ABC-9', '') === 'K1ABC-9'
    && CM_FIDO_APRS_Mail_Notice::target('K1ABC-9', '15') === 'K1ABC-15'
    && CM_FIDO_APRS_Mail_Notice::target('K1ABC-9', '16') === '', 'Notice honors the validated SSID override');

final class CM_FIDO_APRS
{
    public static function settings(): array { return ['mail_notice_port' => 5]; }
    public static function transmit_ports(): array { return [5]; }
    public static function receive_ports(): array { return [4, 5]; }
    public static function packet_table(): string { return 'wp_aprs_packets'; }
    public static function station_table(): string { return 'wp_aprs_stations'; }
}

final class CM_FIDO_Packet_Bulletins
{
    public static function deferred_table(): string { return 'wp_packet_mail'; }
}

$wpdb = new class {
    public string $prefix = 'wp_';
    public string $usermeta = 'wp_usermeta';
    public bool $claimed = false;
    public function prepare(string $query, ...$args): string { return $query; }
    public function get_row(string $query): ?object
    {
        check(!preg_match('/\b(raw_message|subject|from_field)\b/', $query), 'Notice lookup selects no private mail content');
        return $this->claimed ? null : (object) ['id' => 12, 'callsign' => 'N0XYZ', 'aprs_mail_for_ssid' => '7',
            'notice_key' => hash('sha256', 'mail:12')];
    }
    public function query(string $query): int
    {
        if (str_starts_with($query, 'INSERT IGNORE')) {
            $this->claimed = true;
            return 1;
        }
        return 0;
    }
    public function delete(string $table, array $where): void { $this->claimed = false; }
};
$notice = new CM_FIDO_APRS_Mail_Notice('K1ABC-9');
$send = static function (string $frame): bool {
    $message = CM_FIDO_APRS_Messages::decode(cm_fido_ax25_inspect_frame($frame));
    check($message['target'] === 'N0XYZ-7' && $message['body'] === 'New packet mail at K1ABC-9'
        && $message['id'] === '', 'Mail notice carries a generic body and requests no acknowledgment');
    return true;
};
check(!$notice->tick(4, 240, $send, 1000), 'Wrong port cannot send a notice');
check(!$notice->tick(5, 240, static fn(string $frame): bool => false, 1000) && !$wpdb->claimed,
    'Failed transport releases the notice for retry');
check($notice->tick(5, 240, $send, 1010) && $wpdb->claimed, 'A successful notice is recorded');
check(!$notice->tick(5, 240, $send, 1020), 'Claimed mail is not announced again');


// Focused simulated downlink exchange, using the same persisted queue contract.
if (!defined('ARRAY_A')) {
    define('ARRAY_A', 'ARRAY_A');
}
function wp_json_encode($value, int $flags = 0): string { return json_encode($value, $flags); }

$ports = [4 => ['enabled' => true, 'transmit' => false], 5 => ['enabled' => true, 'transmit' => true]];
check($settings['is_associated_position'] === 0 && $settings['is_downlink_paths'] === [],
    'Existing installations default to direct downlink and no associated position');
$rfSettings = CM_FIDO_APRS_Gateway::sanitize([
    'is_enabled' => 1, 'is_downlink' => [5], 'is_associated_position' => 1,
    'is_downlink_paths' => [4 => 'WIDE2-2', 5 => 'wide1-1, WIDE2-1'],
], $ports);
check($rfSettings['is_associated_position'] === 1 && $rfSettings['is_downlink_paths'] === [5 => 'WIDE1-1,WIDE2-1'],
    'Position opt-in and normalized per-port path save only on transmit-capable ports');
foreach (['WIDE1-1*', 'TCPIP', 'TCPXX', 'NOGATE', 'RFONLY', 'WIDE1-16', "WIDE1-1\r\n", 'WIDE1-1,,WIDE2-1',
    implode(',', array_fill(0, 9, 'WIDE1-1'))] as $invalid) {
    // Leading/trailing spaces are allowed, but control characters are not a path.
    check(CM_FIDO_APRS_Gateway::sanitize(['is_downlink_paths' => [5 => $invalid]], $ports) === null,
        'Invalid downlink path rejected: ' . json_encode($invalid));
}
$clock = gmmktime(12, 0, 0, 12, 23, 2026);
$positionRow = [
    'source_call' => 'K1ABC-9', 'destination_call' => 'APRS', 'digipeater_path' => 'TCPIP*,qAC,FIRST',
    'raw_payload' => '!3950.00N/10445.00W>Position', 'received_at' => gmdate('Y-m-d H:i:s', $clock),
];
$pos = CM_FIDO_APRS_IGate::associatedPosition($positionRow, 'K1ABC-9', 'OTHER-7', $clock);
check($pos !== null, 'Fresh valid APRS-IS station position is eligible for association');
check(CM_FIDO_APRS_IGate::associatedPosition(array_replace($positionRow, ['raw_payload' => '!3950.00N/10445.00W>Different comment']),
    'K1ABC-9', 'OTHER-7', $clock)['position_key'] === $pos['position_key'], 'Unchanged coordinates suppress comment-only repeats');
foreach ([
    ['source_call' => 'K1ABC-8'], ['digipeater_path' => 'NOGATE,qAC,FIRST'],
    ['digipeater_path' => 'TCPIP*,qAC,OTHER-7'], ['digipeater_path' => str_repeat('A', 80)],
    ['raw_payload' => '!bad'], ['raw_payload' => '>status'], ['raw_payload' => ';OBJECT   *231200z3950.00N/10445.00W>'],
    ['raw_payload' => '/230900z3950.00N/10445.00W>Old timestamp'],
    ['received_at' => gmdate('Y-m-d H:i:s', $clock - 1801)],
] as $invalid) {
    check(CM_FIDO_APRS_IGate::associatedPosition(array_replace($positionRow, $invalid), 'K1ABC-9', 'OTHER-7', $clock) === null,
        'Ineligible or stale associated position rejected: ' . json_encode($invalid));
}
check(CM_FIDO_APRS_IGate::associatedPosition(array_replace($positionRow,
    ['raw_payload' => '/231159z3950.00N/10445.00W>Recent UTC timestamp']), 'K1ABC-9', 'OTHER-7', $clock) !== null,
    'Recent timestamped UTC position is eligible');
$wpdb = new class {
    public string $prefix = 'wp_';
    public string $last_error = '';
    public array $args = [];
    public array $queue = [];
    public ?array $position = null;
    public bool $senderHeard = false;
    public int $targetPort = 5;
    public function prepare(string $query, ...$args): string { $this->args = $args; return $query; }
    public function get_var(string $query) {
        return str_starts_with($query, 'SELECT 1') ? ($this->senderHeard ? 1 : null) : $this->targetPort;
    }
    public function get_row(string $query, $mode = null) {
        if (str_contains($query, 'p.source_call')) { return $this->position; }
        $cutoff = end($this->args);
        $eligible = array_filter($this->queue, static fn($row) => !$row['claimed'] && $row['expires'] > $cutoff && $row['port'] === 5);
        uasort($eligible, static fn($a, $b) => $a['expires'] <=> $b['expires']);
        return $eligible ? (object) reset($eligible) : null;
    }
    public function query(string $query): int {
        if (!str_starts_with($query, 'INSERT IGNORE')) { return 1; }
        [, $key, $port, $packet, $expires] = $this->args;
        if (isset($this->queue[$key])) { return 0; }
        $this->queue[$key] = ['packet_key' => $key, 'port' => $port, 'packet' => $packet,
            'expires' => $expires, 'claimed' => str_contains($query, 'expires,claimed') ? 1 : 0];
        return 1;
    }
    public function update(string $table, array $set, array $where): int {
        if (!isset($this->queue[$where['packet_key']]) || $this->queue[$where['packet_key']]['claimed']) { return 0; }
        $this->queue[$where['packet_key']]['claimed'] = 1;
        return 1;
    }
    public function delete(string $table, array $where): int {
        unset($this->queue[$where['packet_key']]);
        return 1;
    }
};
$gate = new CM_FIDO_APRS_IGate($rfSettings);
$frames = [];
$sendRf = static function (string $frame) use (&$frames): bool {
    $frames[] = cm_fido_ax25_inspect_frame($frame);
    return true;
};
$positionPacket = CM_FIDO_APRS_IGate::parse('K1ABC-9>APRS,TCPIP*,qAC,FIRST:' . $positionRow['raw_payload']);
$gate->fromInternet($positionPacket, 'OTHER-7', $clock);
check(!$wpdb->queue, 'A standalone position never queues RF transmission');
$msg = CM_FIDO_APRS_IGate::parse($gated);
$gate->fromInternet($msg, 'OTHER-7', $clock);
$gate->tickRf(5, 240, $sendRf, $clock, 'OTHER-7');
check(count($frames) === 1 && $frames[0]['digipeaters'] === ['WIDE1-1', 'WIDE2-1'],
    'Message uses configured outer RF path');
check(str_contains($frames[0]['frame'], '}K1ABC-9>APRS,TCPIP,OTHER-7*:' . $direct), 'Inner third-party path is preserved independently');
$wpdb->position = $positionRow; // A companion position may arrive after the message.
$gate->tickRf(5, 240, $sendRf, $clock + 9, 'OTHER-7');
check(count($frames) === 1, 'Associated position respects existing RF pacing');
$gate->tickRf(5, 240, $sendRf, $clock + 10, 'OTHER-7');
check(count($frames) === 2 && $frames[1]['digipeaters'] === $frames[0]['digipeaters']
    && str_contains($frames[1]['frame'], $positionRow['raw_payload']), 'Associated position uses the same outer RF path');
$msg['payload'] = ':N0XYZ-7  :Again{124';
$gate->fromInternet($msg, 'OTHER-7', $clock + 20);
$gate->tickRf(5, 240, $sendRf, $clock + 20, 'OTHER-7');
$gate->tickRf(5, 240, $sendRf, $clock + 30, 'OTHER-7');
check(count($frames) === 3, 'Unchanged position is not transmitted again after another message');
$msg['payload'] = ':N0XYZ-7  :Failed{125';
$gate->fromInternet($msg, 'OTHER-7', $clock + 40);
$gate->tickRf(5, 240, static fn(string $frame): bool => false, $clock + 40, 'OTHER-7');
check(!array_filter($wpdb->queue, static fn($row) => !$row['claimed']), 'Failed message submission does not schedule a position');
$msg['payload'] = ':N0XYZ-7  :Disabled{126';
$disabled = new CM_FIDO_APRS_IGate(array_replace($rfSettings, ['is_associated_position' => 0, 'is_downlink_paths' => []]));
$disabled->fromInternet($msg, 'OTHER-7', $clock + 50);
$disabled->tickRf(5, 240, $sendRf, $clock + 50, 'OTHER-7');
check(count($frames) === 4 && $frames[3]['digipeaters'] === []
    && !array_filter($wpdb->queue, static fn($row) => !$row['claimed']), 'Disabled option preserves message-only direct downlink');
$msg['payload'] = ':N0XYZ-7  :Moved{127';
$wpdb->position = array_replace($positionRow, ['raw_payload' => '!3951.00N/10445.00W>Moved']);
$gate->fromInternet($msg, 'OTHER-7', $clock + 60);
$gate->tickRf(5, 240, $sendRf, $clock + 60, 'OTHER-7');
$wpdb->senderHeard = true;
$gate->tickRf(5, 240, $sendRf, $clock + 70, 'OTHER-7');
check(count($frames) === 5, 'New local RF reception of sender suppresses scheduled position');

$wpdb->senderHeard = false;
$msg['payload'] = ':N0XYZ-7  :Online{128';
$gate->fromInternet($msg, 'OTHER-7', $clock + 80);
$gate->tickRf(5, 240, $sendRf, $clock + 80, 'OTHER-7');
$wpdb->targetPort = 0;
$gate->tickRf(5, 240, $sendRf, $clock + 90, 'OTHER-7');
check(count($frames) === 6, 'Recipient no longer eligible on selected port suppresses associated position');
$wpdb->targetPort = 5;
$msg['payload'] = ':N0XYZ-7  :Updated{129';
$gate->fromInternet($msg, 'OTHER-7', $clock + 100);
$gate->tickRf(5, 240, $sendRf, $clock + 100, 'OTHER-7');
$gate->tickRf(5, 240, static fn(string $frame): bool => false, $clock + 110, 'OTHER-7');
$msg['payload'] = ':N0XYZ-7  :Retry{130';
$gate->fromInternet($msg, 'OTHER-7', $clock + 120);
$gate->tickRf(5, 240, $sendRf, $clock + 120, 'OTHER-7');
$gate->tickRf(5, 240, $sendRf, $clock + 130, 'OTHER-7');
check(count($frames) === 9 && str_contains($frames[8]['frame'], 'Moved'),
    'Failed position submission releases reservation; later eligible message can gate changed position');
