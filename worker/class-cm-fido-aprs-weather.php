<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    defined('ABSPATH') || exit;
}

require_once __DIR__ . '/class-cm-fido-aprs-transmit.php';
require_once __DIR__ . '/class-cm-fido-aprs-decoder.php';

/** Read a regular weather file and build opted-in APRS UI beacons. */
final class CM_FIDO_APRS_Weather
{
    private const MAX_FILE = 4096;
    private array $due = [];
    private int $internetDue = 0;

    public function __construct(private string $source, private array $settings, private array $ports)
    {
    }

    public static function configured(string $nodeCall): self
    {
        $settings = CM_FIDO_APRS::settings();
        $source = trim((string) $settings['callsign']) ?: $nodeCall;
        return new self(strtoupper($source), $settings, CM_FIDO_APRS::weather_ports());
    }

    public function beaconEnabled(int $port): bool
    {
        return in_array($port, $this->ports, true);
    }

    public function frame(int $port, int $limit = 240, ?int $now = null, bool $force = false): ?string
    {
        $now = $now ?? time();
        if (!$this->beaconEnabled($port) || (!$force && $now < ($this->due[$port] ?? 0))
            || !preg_match('/^[A-Z0-9]{1,6}(?:-(?:[0-9]|1[0-5]))?$/D', $this->source)) {
            return null;
        }
        $interval = min(1440, max(5, (int) $this->settings['weather_interval'])) * 60;
        $this->due[$port] = $now + $interval;
        $payload = $this->observation($now, $interval)['payload'] ?? null;
        return $payload === null ? null : CM_FIDO_APRS_Transmit::frame($this->source, $payload, $limit);
    }

    public function internetBeacon(int $now): ?string
    {
        if (empty($this->settings['is_weather_enabled']) || $now < $this->internetDue
            || $this->source === '' || CM_FIDO_APRS_Transmit::call($this->source) !== $this->source) {
            return null;
        }
        $interval = min(1440, max(5, (int) ($this->settings['is_weather_interval'] ?? 30))) * 60;
        $this->internetDue = $now + $interval;
        $payload = $this->observation($now, $interval)['payload'] ?? null;
        return $payload === null ? null : $this->source . '>APRS,TCPIP*:' . $payload . "\r\n";
    }

    public function observation(int $now, int $interval): ?array
    {
        $file = $this->readWeatherFile($now, $interval);
        if ($file === null) {
            return null;
        }
        $lat = CM_FIDO_APRS_Transmit::coordinate((string) $this->settings['weather_latitude'], 90, 'N', 'S');
        $lon = CM_FIDO_APRS_Transmit::coordinate((string) $this->settings['weather_longitude'], 180, 'E', 'W');
        if ($lat === null || $lon === null) {
            return null;
        }
        $payload = '@' . gmdate('dHi', $file['mtime']) . 'z' . $lat . '/' . $lon . '_' . $file['body'];
        $decoded = CM_FIDO_APRS_Decoder::payload('APRS', $payload);
        return ($decoded['type'] ?? '') === 'weather'
            ? ['payload' => $payload, 'time' => $file['mtime'], 'weather' => $decoded['fields']['weather']]
            : null;
    }

    public function js8Report(int $now, string $location): ?string
    {
        $interval = min(1440, max(5, (int) ($this->settings['weather_interval'] ?? 30))) * 60;
        $file = $this->readWeatherFile($now, $interval);
        if ($file === null) {
            return null;
        }
        $timestamp = $file['mtime'];
        if (preg_match('/\A\s*([A-Za-z]{3} +[0-9]{1,2} +[0-9]{4} +[0-9]{2}:[0-9]{2})[ \t]*(?:\r\n|\r|\n)/', $file['contents'], $date)) {
            $observation = DateTimeImmutable::createFromFormat('!M j Y H:i', $date[1], new DateTimeZone('UTC'));
            if ($observation === false || DateTimeImmutable::getLastErrors() !== false) {
                return null;
            }
            $timestamp = $observation->getTimestamp();
            if ($timestamp < $now - 3 * $interval || $timestamp > $now + 300) {
                return null;
            }
        }
        $fields = CM_FIDO_APRS_Decoder::weather($file['body']);
        if ($fields === []) {
            return null;
        }
        $format = static fn(string $key, int $decimals = 0): string => isset($fields[$key])
            ? number_format((float) $fields[$key], $decimals, '.', '') : 'N/A';
        $direction = isset($fields['wind_direction_deg'])
            ? ['N', 'NNE', 'NE', 'ENE', 'E', 'ESE', 'SE', 'SSE', 'S', 'SSW', 'SW', 'WSW', 'W', 'WNW', 'NW', 'NNW']
                [(int) round($fields['wind_direction_deg'] / 22.5) % 16] : 'N/A';
        $wind = $format('wind_speed_mph') . (isset($fields['wind_gust_mph']) ? 'G' . $format('wind_gust_mph') : '');
        return 'WX' . ($location === '' ? '' : ' ' . $location) . ' OBS ' . gmdate('d/Hi', $timestamp) . 'Z '
            . (isset($fields['temperature_f']) ? $format('temperature_f') . 'F' : 'TEMP N/A')
            . ' WIND ' . $direction . ' ' . $wind . ' MPH RH ' . $format('humidity_pct') . '% '
            . $format('pressure_hpa', 1) . ' HPA RAIN 1H ' . $format('rain_hour_in', 2) . (isset($fields['rain_hour_in']) ? ' IN' : '')
            . ' TODAY ' . $format('rain_since_midnight_in', 2) . ' IN SOLAR ' . $format('solar_w_m2') . ' W/M2';
    }

    private function readWeatherFile(int $now, int $interval): ?array
    {
        $path = (string) ($this->settings['weather_file'] ?? '');
        clearstatcache(true, $path);
        if (!str_starts_with($path, '/') || !is_file($path)) {
            return null;
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Check weather file metadata and read from the same open local file.
        $stream = @fopen($path, 'rb');
        if ($stream === false) {
            return null;
        }
        try {
            $stat = fstat($stream);
            if ($stat === false || ($stat['mode'] & 0170000) !== 0100000 || $stat['size'] > self::MAX_FILE
                || $stat['mtime'] < $now - 3 * $interval || $stat['mtime'] > $now + 300) {
                return null;
            }
            $contents = stream_get_contents($stream, self::MAX_FILE + 1);
        } finally {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Check weather file metadata and read from the same open local file.
            fclose($stream);
        }
        if (!is_string($contents) || strlen($contents) > self::MAX_FILE) {
            return null;
        }
        $body = self::weather_body($contents);
        return $body === null ? null : ['body' => $body, 'mtime' => $stat['mtime'], 'contents' => $contents];
    }

    private static function weather_body(string $file): ?string
    {
        // LinBPQ accepts an APRS weather line, optionally preceded by a date.
        $n2 = '(?:[0-9]{2}|\.{2})';
        $n3 = '(?:[0-9]{3}|\.{3})';
        $n5 = '(?:[0-9]{5}|\.{5})';
        $pattern = '~^(?:' . $n3 . '/' . $n3 . ')?(?:[csgrpPLl]' . $n3
            . '|t(?:-\d\d|' . $n3 . ')|h' . $n2 . '|b' . $n5 . ')+(?:[A-Za-z][A-Za-z0-9]{0,7})?$~D';
        foreach (preg_split('/\r\n|\r|\n/', $file) ?: [] as $line) {
            $line = trim($line);
            if (preg_match($pattern, $line)) {
                return $line;
            }
        }
        // wview keys and units used by LinBPQ's WXFileName reader.
        preg_match_all('/^(TempEx|WindHi|WindAv|WindDr|BarmPs|HumdEx|RnFall|DailyRnFall)[ \t]+(-?[0-9]+(?:\.[0-9]+)?)[ \t]*\r?$/m', $file, $matches, PREG_SET_ORDER);
        $values = [];
        foreach ($matches as $match) {
            $values[$match[1]] = (float) $match[2];
        }
        if ($values === []) {
            return null;
        }
        $body = self::field($values, 'WindDr', 1, 3, 0, 360) . '/' . self::field($values, 'WindAv', 1, 3, 0, 999)
            . 'g' . self::field($values, 'WindHi', 1, 3, 0, 999);
        if (isset($values['TempEx'])) {
            $temperature = (int) round($values['TempEx'] * 1.8 + 32);
            if ($temperature >= -99 && $temperature <= 999) {
                $body .= 't' . sprintf('%03d', $temperature);
            }
        }
        $body .= 'P' . self::field($values, 'DailyRnFall', 100, 3, 0, 999)
            . 'p' . self::field($values, 'RnFall', 100, 3, 0, 999);
        $humidity = (int) round($values['HumdEx'] ?? -1);
        $body .= 'h' . ($humidity > 0 && $humidity <= 100 ? sprintf('%02d', $humidity % 100) : '..');
        $body .= 'b' . self::field($values, 'BarmPs', 0.338638866667, 5, 1, 99999);
        return $body;
    }

    private static function field(array $values, string $key, float $factor, int $length, int $min, int $max): string
    {
        $value = isset($values[$key]) ? round($values[$key] * $factor) : null;
        return $value !== null && $value >= $min && $value <= $max
            ? sprintf('%0' . $length . 'd', (int) $value) : str_repeat('.', $length);
    }
}
