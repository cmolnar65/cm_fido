<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    defined('ABSPATH') || exit;
}

require_once __DIR__ . '/cm-fido-ax25-frame.php';

final class CM_FIDO_APRS_Transmit
{
    private array $nextBeacon = [];

    public function __construct(private string $source, private array $settings, private array $ports)
    {
    }

    public static function configured(string $nodeCall): self
    {
        $settings = CM_FIDO_APRS::settings();
        return new self($settings['callsign'] ?: $nodeCall, $settings, CM_FIDO_APRS::transmit_ports());
    }

    public static function call(string $value): string
    {
        $value = preg_replace('/-0$/D', '', strtoupper(trim($value)));
        return preg_match('/^[A-Z0-9]{1,6}(?:-(?:[1-9]|1[0-5]))?$/D', $value) ? $value : '';
    }

    public static function frame(string $source, string $payload, int $limit, array $path = []): ?string
    {
        $source = self::call($source);
        if ($source === '' || $payload === '' || strlen($payload) > min(240, $limit) || count($path) > 8) {
            return null;
        }
        $header = cm_fido_ax25_encode_address('APRS', false, true) . cm_fido_ax25_encode_address($source, !$path);
        foreach (array_values($path) as $i => $digi) {
            $call = self::call($digi);
            if ($call === '') {
                return null;
            }
            $header .= cm_fido_ax25_encode_address($call, $i === count($path) - 1);
        }
        return $header . "\x03\xF0" . $payload;
    }

    public static function coordinate(string $value, int $maximum, string $positive, string $negative): ?string
    {
        if ($value === '' || !is_numeric($value) || abs((float) $value) > $maximum) {
            return null;
        }
        $number = (float) $value;
        $hundredths = (int) round(abs($number) * 6000);
        return sprintf('%0' . ($maximum === 90 ? '2' : '3') . 'd%02d.%02d%s',
            intdiv($hundredths, 6000), intdiv($hundredths % 6000, 100), $hundredths % 100,
            $number < 0 ? $negative : $positive);
    }

    public function beaconEnabled(int $port): bool
    {
        return !empty($this->settings['beacon_enabled']) && isset($this->settings['beacon_ports'][$port])
            && in_array($port, $this->ports, true);
    }

    public function beacon(int $port, int $limit, int $now, bool $force = false): ?string
    {
        $setting = $this->settings['beacon_ports'][$port] ?? null;
        if (!$this->beaconEnabled($port) || (!$force && ($this->nextBeacon[$port] ?? 0) > $now)) {
            return null;
        }
        $this->nextBeacon[$port] = $now + min(1440, max(5, (int) $setting['interval'])) * 60;
        $payload = self::positionPayload($this->settings);
        $path = $setting['path'] === '' ? [] : explode(',', $setting['path']);
        return $payload === null ? null : self::frame($this->source, $payload, $limit, $path);
    }

    public static function internetBeacon(string $call, array $settings): ?string
    {
        if (empty($settings['is_beacon_enabled']) || self::call($call) !== $call || $call === '') {
            return null;
        }
        $payload = self::positionPayload($settings);
        return $payload === null ? null : $call . '>APRS,TCPIP*:' . $payload . "\r\n";
    }

    private static function positionPayload(array $settings): ?string
    {
        $lat = self::coordinate((string) ($settings['beacon_latitude'] ?? ''), 90, 'N', 'S');
        $lon = self::coordinate((string) ($settings['beacon_longitude'] ?? ''), 180, 'E', 'W');
        $symbol = (string) ($settings['beacon_symbol'] ?? '');
        $comment = (string) ($settings['beacon_comment'] ?? '');
        if ($lat === null || $lon === null || strlen($comment) > 43 || preg_match('/[^\x20-\x7e]/', $comment)
            || !preg_match('~^[\/\\\\0-9A-Z][!-\x7e]$~D', $symbol)) {
            return null;
        }
        return '!' . $lat . $symbol[0] . $lon . $symbol[1] . $comment;
    }
}
