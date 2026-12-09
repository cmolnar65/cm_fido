<?php
declare(strict_types=1);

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

    public function beacon(int $port, int $limit, int $now): ?string
    {
        $setting = $this->settings['beacon_ports'][$port] ?? null;
        if (empty($this->settings['beacon_enabled']) || $setting === null || !in_array($port, $this->ports, true)
            || ($this->nextBeacon[$port] ?? 0) > $now) {
            return null;
        }
        $this->nextBeacon[$port] = $now + min(1440, max(5, (int) $setting['interval'])) * 60;
        $lat = self::coordinate((string) $this->settings['beacon_latitude'], 90, 'N', 'S');
        $lon = self::coordinate((string) $this->settings['beacon_longitude'], 180, 'E', 'W');
        $symbol = (string) $this->settings['beacon_symbol'];
        if ($lat === null || $lon === null || !preg_match('~^[\/\\\\0-9A-Z][!-\x7e]$~D', $symbol)) {
            return null;
        }
        $path = $setting['path'] === '' ? [] : explode(',', $setting['path']);
        return self::frame($this->source, '!' . $lat . $symbol[0] . $lon . $symbol[1] . $this->settings['beacon_comment'],
            $limit, $path);
    }
}
