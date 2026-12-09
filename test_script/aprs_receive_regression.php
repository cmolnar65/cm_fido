<?php
declare(strict_types=1);

require_once __DIR__ . '/../worker/cm-fido-ax25-frame.php';
require_once __DIR__ . '/../worker/class-cm-fido-aprs-receiver.php';

function expect(bool $ok, string $label): void
{
    if (!$ok) {
        fwrite(STDERR, "FAIL: $label\n");
        exit(1);
    }
    echo "PASS: $label\n";
}

function frame(string $payload, string $destination = 'APRS', string $path = '', int $control = 0x03): array
{
    $raw = cm_fido_ax25_encode_address($destination, false, true) . cm_fido_ax25_encode_address('KO4YAW-7', $path === '');
    if ($path !== '') {
        $raw .= cm_fido_ax25_encode_address($path, true, true);
    }
    return cm_fido_ax25_inspect_frame($raw . chr($control) . "\xF0" . $payload);
}

function base91(int $number): string
{
    $out = '';
    for ($i = 0; $i < 4; ++$i) {
        $out = chr(33 + ($number % 91)) . $out;
        $number = intdiv($number, 91);
    }
    return $out;
}

$position = frame('!3950.00N/10455.00W>Colorado');
$packet = CM_FIDO_APRS_Decoder::decode($position);
expect($packet['type'] === 'position' && $packet['fields']['latitude'] === 39.833333
    && $packet['fields']['longitude'] === -104.916667, 'uncompressed position and western hemisphere decode');
$compressed = '!/' . base91((int) (380926 * (90 - 40))) . base91((int) (190463 * (180 - 105))) . '>!!!Compressed';
$packet = CM_FIDO_APRS_Decoder::decode(frame($compressed));
expect($packet['fields']['latitude'] === 40.0 && $packet['fields']['longitude'] === -105.0, 'compressed Base91 position decodes');
$packet = CM_FIDO_APRS_Decoder::decode(frame('@082224z3950.  N/10455.  W>Approximate'));
expect($packet['fields']['ambiguity'] === 2 && $packet['fields']['timestamp'] === '082224z', 'timestamp and position ambiguity are retained');
$packet = CM_FIDO_APRS_Decoder::decode(frame(';CAMERA   _082224z3950.00N/10455.00W>Closed'));
expect($packet['type'] === 'object' && $packet['fields']['object_name'] === 'CAMERA' && !$packet['fields']['active'], 'killed object is preserved with its state');
$packet = CM_FIDO_APRS_Decoder::decode(frame('!3950.00N/10455.00W_270/010g015t-05h00b10132'));
expect($packet['type'] === 'weather' && $packet['fields']['weather']['temperature_f'] == -5
    && $packet['fields']['weather']['wind_speed_mph'] === 11.51
    && $packet['fields']['weather']['humidity_pct'] === 100 && $packet['fields']['weather']['pressure_hpa'] === 1013.2,
    'position weather includes wind, negative temperature, humidity and pressure');
$packet = CM_FIDO_APRS_Decoder::decode(frame('_12090345c180s020g030t031'));
expect($packet['type'] === 'weather' && !isset($packet['fields']['latitude']), 'positionless weather decodes without inventing coordinates');
expect(CM_FIDO_APRS_Decoder::decode(frame('!9999.99N/19900.00W>'))['type'] === 'malformed', 'malformed APRS is retained for diagnosis');
expect(CM_FIDO_APRS_Decoder::decode(frame(':OTHER    :test{01'))['type'] === 'unsupported', 'unimplemented APRS types stay available for diagnostics');
expect(CM_FIDO_APRS_Decoder::decode(frame('Mail For: KO4YAW', 'MAIL')) === null
    && CM_FIDO_APRS_Decoder::decode(frame('!3950.00N/10455.00W>', 'APRS', '', 0)) === null,
    'Mail For and connected-mode data are outside APRS intake');

final class CM_FIDO_APRS
{
    public static function receive_ports(): array { return [1, 4]; }
    public static function station_table(): string { return 'stations'; }
    public static function packet_table(): string { return 'packets'; }
}

define('ARRAY_A', 'ARRAY_A');
function wp_json_encode($value, int $options = 0): string { return json_encode($value, $options); }
function wp_check_invalid_utf8(string $value, bool $strip): string { return $value; }

$wpdb = new class {
    public array $packets = [];
    public array $station = [];
    public function prepare(string $query, ...$args): array { return [$query, $args]; }
    public function query($query): int { return 1; }
    public function get_var($query): int { return 1; }
    public function get_row(array $query, $output): array
    {
        [, [$port, $hash, $after]] = $query;
        $matches = array_filter($this->packets, static fn(array $row): bool => $row['packet_hash'] === $hash && $row['received_at'] >= $after);
        return ['heard' => count($matches), 'same_port' => in_array($port, array_column($matches, 'port'), true)];
    }
    public function insert(string $table, array $row): int { $this->packets[] = $row; return 1; }
    public function update(string $table, array $changes, array $where): int
    {
        $this->station = array_replace($this->station, $changes);
        return 1;
    }
};
$rx = new CM_FIDO_APRS_Receiver(static function (): void {});
expect(!$rx->receive(5, $position) && $wpdb->packets === [], 'unselected ports do not capture APRS');
expect($rx->receive(1, $position) && $rx->receive(1, $position) && count($wpdb->packets) === 1,
    'identical receptions on the same port collapse within the duplicate window');
expect($rx->receive(4, frame('!3950.00N/10455.00W>Colorado', 'APRS', 'WIDE1-1'))
    && count($wpdb->packets) === 2 && $wpdb->packets[1]['is_duplicate'] === 1
    && $wpdb->packets[1]['digipeater_path'] === 'WIDE1-1' && $wpdb->station['last_port'] === 4,
    'another reception port and path are retained without another position event');
expect($rx->receive(4, frame('>082224zWorks')) && $wpdb->station['status_text'] === 'Works'
    && $wpdb->station['latitude'] === 39.833333, 'status updates preserve the most recent position');
