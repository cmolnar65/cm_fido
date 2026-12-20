<?php
declare(strict_types=1);

// Outside WordPress, only the standalone CLI worker/test may load this library.
if (!defined('ABSPATH')) {
    if (PHP_SAPI !== 'cli') {
        exit;
    }
}

/** Decode receive-side APRS fields from validated AX.25 UI frames. */
final class CM_FIDO_APRS_Decoder
{
    public static function decode(array $frame): ?array
    {
        if (((int) $frame['control'] & 0xef) !== 0x03
            || in_array($frame['destination'], ['MAIL', 'ID', 'NODES'], true)) {
            return null;
        }
        $offset = (int) $frame['address_count'] * 7 + 1;
        if (substr($frame['frame'], $offset, 1) !== "\xF0") {
            return null;
        }
        $payload = substr($frame['frame'], $offset + 1);
        return self::payload($frame['destination'], $payload);
    }

    public static function payload(string $destination, string $payload): ?array
    {
        if ($payload === '' || strlen($payload) > 4095) {
            return null;
        }

        $data = ['type' => 'unsupported', 'raw' => $payload, 'fields' => []];
        $report = rtrim($payload, "\r\n");
        $identifier = $report[0] ?? '';
        $fromAprsDestination = preg_match('/^AP[A-Z0-9]{1,4}(?:-[0-9]{1,2})?$/D', $destination) === 1;

        if (strpos('!=/@', $identifier) !== false && $identifier !== '') {
            $body = substr($report, 1);
            $stamp = '';
            if ($identifier === '/' || $identifier === '@') {
                $stamp = substr($body, 0, 7);
                if (!self::timestamp($stamp)) {
                    return $fromAprsDestination ? array_replace($data, ['type' => 'malformed']) : null;
                }
                $body = substr($body, 7);
            }
            $fields = self::position($body);
            if ($fields === null) {
                return $fromAprsDestination ? array_replace($data, ['type' => 'malformed']) : null;
            }
            $data['type'] = ($fields['symbol_code'] === '_' && !empty($fields['weather'])) ? 'weather' : 'position';
            $data['fields'] = $fields + ['timestamp' => $stamp];
        } elseif ($identifier === ';') {
            if (!preg_match('/^;([ -~]{9})([\x2A_])([0-9]{6}[zh\/])(.*)$/D', $report, $match)
                || trim($match[1]) === '' || !self::timestamp($match[3])) {
                return $fromAprsDestination ? array_replace($data, ['type' => 'malformed']) : null;
            }
            $fields = self::position($match[4]);
            if ($fields === null) {
                return array_replace($data, ['type' => 'malformed']);
            }
            $data['type'] = 'object';
            $data['fields'] = $fields + ['object_name' => rtrim($match[1]), 'active' => $match[2] === '*', 'timestamp' => $match[3]];
        } elseif ($identifier === '>' && $fromAprsDestination) {
            $status = substr($report, 1);
            $stamp = substr($status, 0, 7);
            $stamp = self::timestamp($stamp) ? $stamp : '';
            $data['type'] = 'status';
            $data['fields'] = ['status' => substr($status, strlen($stamp)), 'timestamp' => $stamp];
        } elseif ($identifier === '_' && preg_match('/^_([0-9]{8})(.*)$/D', $report, $match)) {
            $stamp = $match[1];
            $weather = self::weather($match[2]);
            if ($weather === [] || !checkdate((int) substr($stamp, 0, 2), (int) substr($stamp, 2, 2), 2000)
                || (int) substr($stamp, 4, 2) > 23 || (int) substr($stamp, 6, 2) > 59) {
                return $fromAprsDestination ? array_replace($data, ['type' => 'malformed']) : null;
            }
            $data['type'] = 'weather';
            $data['fields'] = ['weather' => $weather, 'timestamp' => $match[1]];
        } elseif (!$fromAprsDestination) {
            return null;
        }
        return $data;
    }

    private static function timestamp(string $value): bool
    {
        if (!preg_match('/^([0-9]{2})([0-9]{2})([0-9]{2})([zh\/])$/D', $value, $parts)) {
            return false;
        }
        return $parts[4] === 'h' ? (int) $parts[1] <= 23 && (int) $parts[2] <= 59 && (int) $parts[3] <= 59
            : (int) $parts[1] >= 1 && (int) $parts[1] <= 31 && (int) $parts[2] <= 23 && (int) $parts[3] <= 59;
    }

    private static function position(string $body): ?array
    {
        $ambiguity = 0;
        if (preg_match('/^([0-9]{2})([0-9 ]{2})\.([0-9 ]{2})([NS])([\/\\\\0-9A-Z])([0-9]{3})([0-9 ]{2})\.([0-9 ]{2})([EW])([!-~])(.*)$/D', $body, $m)) {
            $lat = self::coordinate($m[1], $m[2] . $m[3], $m[4], 90);
            $lon = self::coordinate($m[6], $m[7] . $m[8], $m[9], 180);
            if ($lat === null || $lon === null || $lat[1] !== $lon[1]) {
                return null;
            }
            [$latitude, $ambiguity] = $lat;
            [$longitude] = $lon;
            $table = $m[5];
            $symbol = $m[10];
            $comment = $m[11];
        } elseif (preg_match('/^([\/\\\\A-Za-j])([!-{]{4})([!-{]{4})([!-~])([ -{]{3})(.*)$/D', $body, $m)) {
            $latitude = 90 - self::base91($m[2]) / 380926;
            $longitude = -180 + self::base91($m[3]) / 190463;
            if (abs($latitude) > 90 || abs($longitude) > 180) {
                return null;
            }
            $table = $m[1];
            $symbol = $m[4];
            $comment = $m[6];
        } else {
            return null;
        }
        $fields = ['latitude' => round($latitude, 6), 'longitude' => round($longitude, 6),
            'symbol_table' => $table, 'symbol_code' => $symbol, 'ambiguity' => $ambiguity, 'comment' => $comment];
        if ($symbol === '_') {
            $fields['weather'] = self::weather($comment);
        }
        return $fields;
    }

    private static function coordinate(string $degrees, string $minutes, string $direction, int $limit): ?array
    {
        if (!preg_match('/^[0-9]* *$/D', $minutes)) {
            return null;
        }
        $ambiguity = substr_count($minutes, ' ');
        $low = (int) str_replace(' ', '0', $minutes) / 100;
        $width = $ambiguity === 4 ? 60 : ($ambiguity === 0 ? 0 : (10 ** $ambiguity) / 100);
        if ($low >= 60 || $low + $width > 60 || (int) $degrees > $limit
            || ((int) $degrees === $limit && $low + $width > 0)) {
            return null;
        }
        return [((int) $degrees + ($low + $width / 2) / 60) * (in_array($direction, ['S', 'W'], true) ? -1 : 1), $ambiguity];
    }

    private static function base91(string $value): int
    {
        $decoded = 0;
        for ($i = 0; $i < strlen($value); ++$i) {
            $decoded = $decoded * 91 + ord($value[$i]) - 33;
        }
        return $decoded;
    }

    public static function weather(string $data): array
    {
        $fields = [];
        if (preg_match('/^([0-9]{3}|\.{3})\/([0-9]{3}|\.{3})/', $data, $wind)) {
            if (ctype_digit($wind[1]) && (int) $wind[1] <= 360) {
                $fields['wind_direction_deg'] = (int) $wind[1];
            }
            if (ctype_digit($wind[2])) {
                $fields['wind_speed_mph'] = round((int) $wind[2] * 1.150779, 2);
            }
            $data = substr($data, 7);
        }
        $keys = [
            'c' => ['wind_direction_deg', 3, 1], 's' => ['wind_speed_mph', 3, 1],
            'g' => ['wind_gust_mph', 3, 1], 't' => ['temperature_f', 3, 1],
            'r' => ['rain_hour_in', 3, 100], 'p' => ['rain_24h_in', 3, 100],
            'P' => ['rain_since_midnight_in', 3, 100], 'h' => ['humidity_pct', 2, 1],
            'b' => ['pressure_hpa', 5, 10],
            'L' => ['solar_w_m2', 3, 1], 'l' => ['solar_w_m2', 3, 1],
        ];
        while ($data !== '' && isset($keys[$data[0]])) {
            $code = $data[0];
            [$key, $length, $divisor] = $keys[$code];
            $value = substr($data, 1, $length);
            if (strlen($value) !== $length || (!ctype_digit($value)
                && !($code === 't' && preg_match('/^-\d\d$/D', $value))
                && $value !== str_repeat('.', $length))) {
                break;
            }
            if ($value[0] !== '.' && ($code !== 'c' || (int) $value <= 360)) {
                $fields[$key] = $code === 'h' && $value === '00' ? 100 : (int) $value / $divisor + ($code === 'l' ? 1000 : 0);
            }
            $data = substr($data, $length + 1);
        }
        return $fields;
    }
}
