<?php
declare(strict_types=1);

defined('ABSPATH') || exit;

final class CM_FIDO_JS8_PSK_Reporter
{
    public const HOOK = 'cm_fido_js8_psk_reporter_refresh';
    private const OPTION = 'cm_fido_js8_psk_reporter_cache';
    private const SCHEDULE = 'cm_fido_js8_psk_reporter_tick';
    private const ENDPOINT = 'https://retrieve.pskreporter.info/query';

    public static function init(): void
    {
        add_filter('cron_schedules', [self::class, 'schedules']);
        add_action('init', [self::class, 'schedule']);
        add_action(self::HOOK, [self::class, 'refresh']);
    }

    public static function schedules(array $schedules): array
    {
        $schedules[self::SCHEDULE] = ['interval' => 60, 'display' => __('JS8 Reporter cache check', 'anything-goes-bbs')];
        return $schedules;
    }

    public static function interval($value): int
    {
        return is_scalar($value) && preg_match('/\A[0-9]{1,8}\z/D', (string) $value)
            ? max(6, min(1440, (int) $value)) : 6;
    }

    private static function enabled(array $settings): bool
    {
        return !empty($settings['enable_packet_mail']) && !empty($settings['js8_psk_reporter']);
    }

    public static function schedule(): void
    {
        $scheduled = wp_next_scheduled(self::HOOK);
        $enabled = self::enabled((array) get_option(CM_FIDO_Settings::OPTION_NAME, []));
        if ($enabled && !$scheduled) {
            wp_schedule_event(time() + 60, self::SCHEDULE, self::HOOK);
        } elseif (!$enabled && $scheduled) {
            wp_clear_scheduled_hook(self::HOOK);
        }
    }

    public static function station(): string
    {
        return CM_FIDO_JS8_Queries::station();
    }

    public static function cache(): array
    {
        global $wpdb;
        // Persistent terminal workers can retain stale WordPress option caches across commands.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read shared settings and reports together across processes.
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT option_name,option_value FROM %i WHERE option_name IN (%s,%s,%s)',
            $wpdb->options, CM_FIDO_Settings::OPTION_NAME, CM_FIDO_Packet_Mail_Settings::OPTION_NAME, self::OPTION
        ), ARRAY_A);
        $options = array_column((array) $rows, 'option_value', 'option_name');
        $settings = (array) maybe_unserialize($options[CM_FIDO_Settings::OPTION_NAME] ?? '');
        if (!self::enabled($settings)) {
            return ['enabled' => false];
        }
        $packet = (array) maybe_unserialize($options[CM_FIDO_Packet_Mail_Settings::OPTION_NAME] ?? '');
        $row = (array) maybe_unserialize($options[self::OPTION] ?? '');
        return ($row['station'] ?? '') === CM_FIDO_JS8_Queries::stationCall($packet)
            ? ['enabled' => true] + $row : ['enabled' => true];
    }

    public static function due(array $row, int $now, int $minutes): bool
    {
        $interval = self::interval($minutes) * 60;
        $failures = max(0, min(4, (int) ($row['failures'] ?? 0)));
        $delay = max($interval, min(21600, $interval * (2 ** $failures)));
        return $now - (int) ($row['attempted'] ?? 0) >= $delay;
    }

    public static function refresh(): void
    {
        $settings = (array) get_option(CM_FIDO_Settings::OPTION_NAME, []);
        $station = self::station();
        if (!self::enabled($settings) || !CM_FIDO_JS8_Received::hearingCall($station) || CM_FIDO_JS8_Received::ports() === []) {
            return;
        }
        global $wpdb;
        $lock = 'cm_fido_psk_' . md5(DB_NAME . ':' . $wpdb->options);
        // Serialize the shared request across overlapping cron invocations.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Connection-scoped MySQL advisory lock must not be cached.
        if ((int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $lock)) !== 1) {
            return;
        }
        try {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read the latest shared cache after acquiring the cross-process lock.
            $raw = $wpdb->get_var($wpdb->prepare('SELECT option_value FROM %i WHERE option_name=%s', $wpdb->options, self::OPTION));
            $old = is_string($raw) ? (array) maybe_unserialize($raw) : [];
            $now = time();
            if (!self::due($old, $now, self::interval($settings['js8_psk_interval'] ?? null))) {
                return;
            }
            $row = ($old['station'] ?? '') === $station ? $old : ['station' => $station];
            $row['attempted'] = $now;
            $row['failures'] = min(4, (int) ($old['failures'] ?? 0) + 1);
            // Record the attempt before doing I/O so a terminated request still consumes its interval.
            if (!update_option(self::OPTION, $row, false)) {
                return;
            }
            if (!function_exists('simplexml_load_string')) {
                $row['error'] = 'xml';
                update_option(self::OPTION, $row, false);
                return;
            }
            $url = add_query_arg(['senderCallsign' => $station, 'mode' => 'JS8', 'flowStartSeconds' => -3600,
                'rptlimit' => 100, 'rronly' => 1, 'nolocator' => 1], self::ENDPOINT);
            $response = wp_safe_remote_get($url, ['timeout' => 8, 'redirection' => 0, 'limit_response_size' => 262144]);
            $spots = (int) wp_remote_retrieve_response_code($response) === 200
                ? self::parse(wp_remote_retrieve_body($response), $station, $now) : null;
            if ($spots === null) {
                $row['error'] = 'request';
            } else {
                $row['fetched'] = time();
                $row['map_history'] = self::mapHistory($row, $spots, $now);
                $row['spots'] = $spots;
                $row['failures'] = 0;
                unset($row['error']);
            }
            update_option(self::OPTION, $row, false);
        } finally {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Release the advisory lock on this database connection.
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
    }

    /** Accumulate scheduled responses for the map without extending route evidence. */
    public static function mapHistory(array $cache, array $fresh, int $now): array
    {
        $latest = [];
        foreach (array_merge($cache['map_history'] ?? $cache['spots'] ?? [], $fresh) as $spot) {
            if ($spot['time'] < $now - 86400) {
                continue;
            }
            // Keep a usable grid fix even when the newest report has no locator.
            $key = $spot['call'] . ':' . CM_FIDO_JS8_Received::band($spot['frequency'])
                . (empty($spot['grid']) ? ':no-grid' : '');
            if ($spot['time'] >= ($latest[$key]['time'] ?? 0)) {
                $latest[$key] = $spot;
            }
        }
        uasort($latest, static fn(array $a, array $b): int => $b['time'] <=> $a['time']);
        return array_slice(array_values($latest), 0, 4096);
    }

    public static function mapMarkers(array $cache, int $now, ?array $localGrid = null): array
    {
        $markers = [];
        foreach ($cache['map_history'] ?? $cache['spots'] ?? [] as $spot) {
            $call = $spot['call'];
            $band = CM_FIDO_JS8_Received::band($spot['frequency']);
            $key = $call . ':' . $band;
            $grid = $spot['grid'] ?? '';
            $center = CM_FIDO_JS8_Received::center($grid);
            if ($center === null || $spot['time'] < $now - 86400 || $spot['time'] <= ($markers[$key]['time'] ?? 0)) {
                continue;
            }
            $distance = CM_FIDO_JS8_Received::distanceDisplay($localGrid, $center);
            $markers[$key] = [
                'position' => $center, 'band' => $band, 'call' => $call,
                'time' => $spot['time'],
                'distance' => CM_FIDO_JS8_Received::distanceLabel($distance),
                'title' => $call . ' — ' . $grid,
                /* translators: 1: UTC reception timestamp, 2: frequency in MHz. */
                'detail' => sprintf(__('PSK Reporter: heard this BBS at %1$s UTC on %2$s MHz.', 'anything-goes-bbs'),
                    gmdate('Y-m-d H:i:s', $spot['time']), number_format_i18n($spot['frequency'] / 1000000, 6)) . ' · ' . $band
                    . (is_int($spot['snr'] ?? null) ? ' · SNR ' . $spot['snr'] . ' dB' : ''),
            ];
        }
        return array_values($markers);
    }

    public static function parse(string $xml, string $station, int $now): ?array
    {
        if ($xml === '' || stripos($xml, '<!DOCTYPE') !== false || !function_exists('simplexml_load_string')) {
            return null;
        }
        $root = @simplexml_load_string($xml, 'SimpleXMLElement', LIBXML_NONET);
        if ($root === false || $root->getName() !== 'receptionReports') {
            return null;
        }
        $spots = [];
        foreach ($root->receptionReport as $report) {
            $call = strtoupper((string) $report['receiverCallsign']);
            $mode = strtoupper((string) $report['mode']);
            $grid = strtoupper(trim((string) $report['receiverLocator']));
            $when = (int) $report['flowStartSeconds'];
            $frequency = (int) $report['frequency'];
            if (strtoupper((string) $report['senderCallsign']) !== $station || $call === $station
                || !CM_FIDO_JS8_Received::hearingCall($call) || ($mode !== '' && $mode !== 'JS8')
                || $when < $now - 3600 || $when > $now + 60 || $frequency <= 0) {
                continue;
            }
            $key = $call . ':' . $frequency;
            if ($when > ($spots[$key]['time'] ?? 0)) {
                $snr = (string) ($report['sNR'] ?? $report['snr'] ?? '');
                $spots[$key] = ['snr' => preg_match('/\A[+-]?[0-9]{1,2}\z/D', $snr) ? (int) $snr : null, 'call' => $call, 'time' => $when, 'frequency' => $frequency,
                    'grid' => CM_FIDO_JS8_Received::center($grid) === null ? '' : $grid];
            }
        }
        return array_values($spots);
    }
}
