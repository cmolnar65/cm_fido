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

require_once __DIR__ . '/../worker/class-cm-fido-aprs-weather.php';
$file = tempnam(sys_get_temp_dir(), 'cm-fido-wx-');
$now = time();
$settings = ['weather_file' => $file, 'weather_latitude' => '39.75', 'weather_longitude' => '-105.125', 'weather_interval' => 5];
try {
    file_put_contents($file, "Jan 22 2012 14:10\r\n203/006g007t032r000P000p000h00b10171\r\n");
    touch($file, $now - 60);
    $weather = new CM_FIDO_APRS_Weather('KO4YAW-7', $settings, [4]);
    expect($weather->frame(1, 240, $now) === null, 'unselected weather ports do not create beacons');
    $beacon = $weather->frame(4, 240, $now);
    $packet = $beacon === null ? null : CM_FIDO_APRS_Decoder::decode(cm_fido_ax25_inspect_frame($beacon));
    expect(($packet['type'] ?? '') === 'weather' && $packet['fields']['timestamp'] === gmdate('dHi', $now - 60) . 'z'
        && $packet['fields']['latitude'] === 39.75 && $packet['fields']['longitude'] === -105.125,
        'LinBPQ weather file produces a timestamped APRS beacon at the configured position');
    expect($weather->frame(4, 240, $now + 299) === null, 'the beacon interval limits transmission');
    expect($weather->frame(4, 240, $now + 901) === null, 'stale data does not produce a weather beacon');
    expect($weather->internetBeacon($now) === null, 'existing settings leave APRS-IS weather off');
    $internetSettings = ['is_weather_enabled' => 1, 'is_weather_interval' => 10] + $settings;
    $internetWeather = new CM_FIDO_APRS_Weather('KO4YAW-11', $internetSettings, []);
    $reading = '297/007g013t033h20b10140L189';
    file_put_contents($file, "Dec 12 2026 21:44\n" . $reading . "\n");
    touch($file, $now - 60);
    $expected = 'KO4YAW-11>APRS,TCPIP*:@' . gmdate('dHi', $now - 60) . 'z3945.00N/10507.50W_' . $reading . "\r\n";
    expect($internetWeather->internetBeacon($now) === $expected, 'APRS-IS weather preserves the supplied LinBPQ reading and mtime without RF ports');
    expect($internetWeather->internetBeacon($now + 599) === null
        && $internetWeather->internetBeacon($now + 600) === $expected, 'APRS-IS weather honors its own interval');
    expect($internetWeather->internetBeacon($now + 1800) === null, 'APRS-IS skips stale weather');
    file_put_contents($file, "TempIn 23\nTempEx 18\nWindHi 7\nWindAv 3\nWindDr 200\nBarmPs 30167\nHumdEx 100\nRnFall 0.25\nDailyRnFall 0.10\n");
    touch($file, $now);
    $weather = new CM_FIDO_APRS_Weather('KO4YAW', $settings, [4, 5]);
    $beacon = $weather->frame(4, 240, $now);
    $packet = $beacon === null ? null : CM_FIDO_APRS_Decoder::decode(cm_fido_ax25_inspect_frame($beacon));
    expect(($packet['fields']['weather']['temperature_f'] ?? null) == 64
        && $packet['fields']['weather']['humidity_pct'] === 100 && $packet['fields']['weather']['rain_24h_in'] === 0.25,
        'LinBPQ wview weather fields convert into APRS units');
    expect($weather->frame(5, 16, $now) === null, 'weather beacon cannot exceed KISS PACLEN');
    file_put_contents($file, "Not a weather reading\n");
    $weather = new CM_FIDO_APRS_Weather('KO4YAW', $settings, [4]);
    expect($weather->frame(4, 240, $now) === null, 'malformed files do not produce RF data');
    $internetWeather = new CM_FIDO_APRS_Weather('KO4YAW-11', $internetSettings, []);
    expect($internetWeather->internetBeacon($now) === null, 'malformed files do not produce APRS-IS weather');
} finally {
    unlink($file);
}
