<?php
declare(strict_types=1);

defined('ABSPATH') || exit;
require_once __DIR__ . '/class-cm-fido-js8-groups.php';

final class CM_FIDO_JS8_Received
{
    public const MAX_STATIONS = 512;
    public const MAX_ACTIVITY = 2048;
    private const GRID = '[A-R]{2}[0-9]{2}(?:[A-X]{2}(?:[0-9]{2})?)?';
    private const CALL = '(?=[A-Z0-9\/]*[0-9])[A-Z0-9]{3,8}(?:\/[A-Z0-9]{1,8}){0,2}';

    // Inclusive lower and upper amateur-band edges, in Hz. This is a display
    // classification, not an authorization to transmit at any frequency.
    public const BANDS = [
        '2200m' => [135700, 137800, '#795548'], '630m' => [472000, 479000, '#827717'],
        '160m' => [1800000, 2000000, '#a16207'], '80m' => [3500000, 4000000, '#dc2626'],
        '60m' => [5250000, 5450000, '#92400e'], '40m' => [7000000, 7300000, '#16a34a'],
        '30m' => [10100000, 10150000, '#0891b2'], '20m' => [14000000, 14350000, '#2563eb'],
        '17m' => [18068000, 18168000, '#db2777'], '15m' => [21000000, 21450000, '#0d9488'],
        '12m' => [24890000, 24990000, '#6366f1'], '10m' => [28000000, 29700000, '#64748b'],
        '6m' => [50000000, 54000000, '#854d0e'], '2m' => [144000000, 148000000, '#475569'],
    ];

    public static function band(?int $frequency): string
    {
        foreach (self::BANDS as $band => [$low, $high]) {
            if ($frequency !== null && $frequency >= $low && $frequency <= $high) {
                return $band;
            }
        }
        return 'unknown';
    }

    public static function bandArgument(string $value): ?string
    {
        $value = strtolower(trim($value));
        return $value === '' || $value === 'all' ? 'all'
            : (isset(self::BANDS[$value]) || $value === 'unknown' ? $value : null);
    }

    public static function observationKey(array $row): string
    {
        return $row['call'] . ':' . self::band($row['dial'] ?? $row['frequency'] ?? null);
    }

    /** Re-key old callsign-only snapshots without discarding valid observations. */
    public static function normalizeObservations(array $rows): array
    {
        $result = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !is_string($row['call'] ?? null) || !self::hearingCall($row['call'])
                || !is_int($row['time'] ?? null)) {
                continue;
            }
            foreach (['dial', 'frequency'] as $field) {
                if (isset($row[$field]) && !is_int($row[$field])) {
                    $row[$field] = null;
                }
            }
            $key = self::observationKey($row);
            if ($row['time'] >= ($result[$key]['time'] ?? 0)) {
                $result[$key] = $row;
            }
        }
        uasort($result, static fn(array $a, array $b): int => $a['time'] <=> $b['time']);
        return array_slice($result, -self::MAX_STATIONS, null, true);
    }

    public static function currentRadios(): array
    {
        $status = CM_FIDO_KISS_Port_Settings::liveStatus();
        $radios = [];
        foreach (self::receivePorts() as $number => $card) {
            $row = $status[$number] ?? [];
            $dial = $row['dial'] ?? null;
            if (($row['connection_state'] ?? '') === 'connected' && is_int($dial) && $dial > 0
                && (int) ($row['dial_time'] ?? 0) >= time() - 45
                && ($row['host'] ?? null) === ($card['host'] ?? null) && ($row['tcpport'] ?? null) === ($card['tcpport'] ?? null)
                && ($row['driver'] ?? 'js8') === ($card['driver'] ?? 'js8')) {
                $radios[$number] = ['band'=>self::band($dial), 'dial'=>$dial];
            }
        }
        return $radios;
    }

    public static function currentBands(): array
    {
        return array_filter(array_map(static fn(array $radio): string => $radio['band'], self::currentRadios()),
            static fn(string $band): bool => $band !== 'unknown');
    }

    public static function ports(): array
    {
        return array_filter(CM_FIDO_KISS_Port_Settings::ports(), static fn(array $port): bool =>
            !empty($port['enabled']) && in_array($port['driver'] ?? '', ['js8', 'js8modem'], true));
    }

    /** Passive views may include JS8Net without making it eligible for TX/mail pickup. */
    public static function receivePorts(): array
    {
        return array_filter(CM_FIDO_KISS_Port_Settings::ports(), static fn(array $port): bool =>
            !empty($port['enabled']) && in_array($port['driver'] ?? '', ['js8', 'js8net', 'js8modem'], true));
    }

    public static function path(int $port): string
    {
        return CM_FIDO_KISS_Port_Settings::js8StateDirectory() . '/received-port-' . $port . '.json';
    }

    public static function read(int $port): array
    {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read a bounded local worker snapshot.
        $raw = @file_get_contents(self::path($port), false, null, 0, 262144);
        $rows = is_string($raw) ? json_decode($raw, true) : null;
        return is_array($rows) ? self::normalizeObservations($rows) : [];
    }

    public static function activityPath(int $port): string
    {
        return CM_FIDO_KISS_Port_Settings::js8StateDirectory() . '/activity-port-' . $port . '.json';
    }

    public static function hearingPath(int $port): string
    {
        return CM_FIDO_KISS_Port_Settings::js8StateDirectory() . '/hearing-port-' . $port . '.json';
    }

    public static function readHearing(int $port): array
    {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read a bounded local worker snapshot.
        $raw = @file_get_contents(self::hearingPath($port), false, null, 0, 1048576);
        $rows = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($rows)) {
            return [];
        }
        return self::normalizeObservations(array_filter($rows, static fn($row): bool =>
            is_array($row) && is_int($row['time'] ?? null) && is_string($row['to'] ?? null)
            && array_key_exists('dial', $row) && ($row['dial'] === null || is_int($row['dial']))
            && is_array($row['heard'] ?? null)
            && count(array_filter($row['heard'], 'is_string')) === count($row['heard'])));
    }

    public static function hearingReport(array $message, int $now): ?array
    {
        $params = $message['params'] ?? null;
        if (($message['type'] ?? '') !== 'RX.DIRECTED' || !is_array($params)
            || self::field($params, 'CMD') !== 'HEARING') {
            return null;
        }
        $call = self::field($params, 'FROM');
        $to = self::field($params, 'TO');
        $text = $params['TEXT'] ?? $message['value'] ?? null;
        if (!self::hearingCall($call) || !self::hearingCall($to) || !is_string($text) || strlen($text) > 2048) {
            return null;
        }

        $modem = !empty($message['observation_only']) && isset($params['OBS_TYPE']);
        $partial = false;
        if ($modem) {
            // Only assembled modem observations provide a reliable text boundary.
            if ($params['OBS_TYPE'] !== 'RX.INCOMPLETE') { return null; }
            $complete = !empty($params['STRUCTURALLY_COMPLETE'])
                && ($params['MODEM_REASON'] ?? '') === 'integrity_not_available';
            $partial = !$complete;
            if ($partial && !in_array($params['MODEM_REASON'] ?? '', ['missing_slot', 'timeout', 'superseded', 'buffer_limit'], true)) {
                return null;
            }
        }
        $prefix = '(?:' . preg_quote($call, '~') . ':\s+)?' . preg_quote($to, '~') . '\s+HEARING\s+';
        $end = !empty($message['observation_only']) ? '\s*\z' : '\s+♢\s*\z';
        if ($partial) {
            // Only whitespace-terminated calls are known to end before the
            // missing part; a final unterminated token may be a fragment.
            if (!preg_match('~\A' . $prefix . '(.*)\z~uD', ltrim($text), $matches)) { return null; }
            preg_match_all('~(?:\A|\s)(' . self::CALL . ')(?=\s)~i', $matches[1], $calls);
            $heard = array_map('strtoupper', $calls[1]);
        } else {
            if (!preg_match('~\A' . $prefix . '(.+?)' . $end . '~uD', trim($text), $matches)) {
                return null;
            }
            $heard = preg_split('/\s+/', trim($matches[1]));
        }
        if ($heard === [] || count($heard) > 64 || count(array_filter($heard, [self::class, 'hearingCall'])) !== count($heard)) {
            return null;
        }
        $dial = $params['DIAL'] ?? null;
        $report = ['call' => $call, 'to' => $to, 'time' => $now, 'heard' => array_values(array_unique($heard)),
            'dial' => is_int($dial) && $dial > 0 ? $dial : null];
        if ($partial) { $report['partial'] = true; }
        return $report;
    }

    public static function hearingCall(string $call): bool
    {
        return preg_match('~\A' . self::CALL . '\z~D', $call) === 1;
    }

    /** Latest unexpired report per callsign, even if it was heard on a different port from the grid. */
    public static function hearingReports(int $now, string $band = 'all', bool $perBand = false): array
    {
        $reports = [];
        foreach (self::receivePorts() as $number => $port) {
            $cutoff = self::activityCutoff($port, $now);
            foreach (self::readHearing((int) $number) as $key => $row) {
                if ($band !== 'all' && self::band($row['dial']) !== $band) {
                    continue;
                }
                $key = $perBand ? $key : $row['call'];
                if ($row['time'] >= $cutoff && $row['time'] > ($reports[$key]['time'] ?? 0)) {
                    $reports[$key] = $row + ['port' => (int) $number];
                }
            }
        }
        return $reports;
    }

    public static function activityCutoff(array $port, int $now): int
    {
        return $now - max(1, min(168, (int) ($port['js8_history_hours'] ?? 24))) * 3600;
    }

    public static function readActivity(int $port): array
    {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read a bounded local worker snapshot.
        $raw = @file_get_contents(self::activityPath($port), false, null, 0, 3145728);
        $rows = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($rows)) {
            return [];
        }
        $rows = array_values(array_filter(array_slice($rows, -self::MAX_ACTIVITY), static fn($row): bool =>
            is_array($row) && is_string($row['call'] ?? null) && is_int($row['time'] ?? null)
            && is_string($row['text'] ?? null)));
        foreach ($rows as &$row) {
            if (!is_int($row['dial'] ?? null)) {
                $row['dial'] = null;
            }
            if (!is_int($row['frequency'] ?? null)) {
                $row['frequency'] = null;
            }
        }
        unset($row);
        return $rows;
    }

    public static function spot(array $message, int $now): ?array
    {
        $params = is_array($message['params'] ?? null) ? $message['params'] : [];
        $type = $message['type'] ?? '';
        $call = '';
        $grid = '';
        $to = '';
        if ($type === 'RX.DIRECTED' || $type === 'RX.SPOT') {
            $call = self::field($params, $type === 'RX.SPOT' ? 'CALL' : 'FROM');
            $to = self::field($params, 'TO');
            $grid = self::field($params, 'GRID');
            if ($grid === '' && $type === 'RX.DIRECTED' && self::field($params, 'CMD') === 'GRID') {
                if (preg_match('/\AGRID\s+(' . self::GRID . ')(?![A-Z0-9])/D',
                    ltrim(substr(self::field($params, 'TEXT'), strlen($to))), $match)) {
                    $grid = $match[1];
                }
            }
        } elseif ($type === 'RX.ACTIVITY' && is_string($message['value'] ?? null)) {
            $value = trim((string) preg_replace('/[^\x20-\x7e]/', ' ', $message['value']));
            if (preg_match('/\A(' . self::CALL . '):\s+(@HB)\s+HEARTBEAT\s+(' . self::GRID . ')(?![A-Z0-9])/iD',
                $value, $match)) {
                [, $call, $to, $grid] = array_map('strtoupper', $match);
            }
        }
        if (!preg_match('/\A' . self::CALL . '\z/D', $call) || !preg_match('/\A' . self::GRID . '\z/D', $grid)) {
            return null;
        }
        if (!preg_match('/\A(?:' . self::CALL . '|@[A-Z0-9]{1,16})\z/D', $to)) {
            $to = '';
        }
        $frequency = $params['FREQ'] ?? null;
        if (!is_int($frequency) && is_int($params['DIAL'] ?? null) && is_int($params['OFFSET'] ?? null)) {
            $frequency = $params['DIAL'] + $params['OFFSET'];
        }
        return ['call' => $call, 'to' => $to, 'grid' => $grid, 'time' => $now,
            'snr' => is_int($params['SNR'] ?? null) ? $params['SNR'] : null,
            'frequency' => is_int($frequency) && $frequency > 0 ? $frequency : null,
            'dial' => is_int($params['DIAL'] ?? null) && $params['DIAL'] > 0 ? $params['DIAL'] : null];
    }

    private static function field(array $params, string $key): string
    {
        return is_string($params[$key] ?? null) ? strtoupper(trim($params[$key])) : '';
    }

    public static function center(string $grid): ?array
    {
        $grid = strtoupper(trim($grid));
        if (!preg_match('/\A' . self::GRID . '\z/D', $grid)) {
            return null;
        }
        $lon = (ord($grid[0]) - 65) * 20 + (int) $grid[2] * 2 - 180;
        $lat = (ord($grid[1]) - 65) * 10 + (int) $grid[3] - 90;
        $width = 2;
        $height = 1;
        if (strlen($grid) >= 6) {
            $width /= 24;
            $height /= 24;
            $lon += (ord($grid[4]) - 65) * $width;
            $lat += (ord($grid[5]) - 65) * $height;
        }
        if (strlen($grid) === 8) {
            $width /= 10;
            $height /= 10;
            $lon += (int) $grid[6] * $width;
            $lat += (int) $grid[7] * $height;
        }
        return [$lat + $height / 2, $lon + $width / 2];
    }

    /** Great-circle distance between validated grid centers (latitude, longitude). */
    public static function distanceKm(?array $from, ?array $to): ?float
    {
        if ($from === null || $to === null) {
            return null;
        }
        $lat1 = deg2rad($from[0]);
        $lat2 = deg2rad($to[0]);
        $deltaLon = deg2rad($to[1] - $from[1]);
        $a = sin(($lat2 - $lat1) / 2) ** 2
            + cos($lat1) * cos($lat2) * sin($deltaLon / 2) ** 2;
        // Roundoff can otherwise take asin outside its valid range at antipodes.
        return 6371.0088 * 2 * asin(sqrt(max(0.0, min(1.0, $a))));
    }

    public static function distanceDisplay(?array $from, ?array $to): string
    {
        $km = self::distanceKm($from, $to);
        if ($km === null) {
            return '';
        }
        /* translators: 1: approximate distance in miles, 2: approximate distance in kilometers. */
        return sprintf(__('%1$s mi / %2$s km', 'anything-goes-bbs'),
            number_format_i18n($km / 1.609344, 0), number_format_i18n($km, 0));
    }

    public static function distanceLabel(string $display): string
    {
        /* translators: %s: approximate distance in miles and kilometers. */
        return $display === '' ? '' : sprintf(__('Approx. distance: %s', 'anything-goes-bbs'), $display);
    }

    public static function enqueue(): void
    {
        wp_enqueue_style('cm-fido-js8-leaflet', CM_FIDO_URL . 'assets/leaflet/leaflet.css', [], '1.9.4');
        wp_enqueue_script('cm-fido-js8-leaflet', CM_FIDO_URL . 'assets/leaflet/leaflet.js', [], '1.9.4', true);
        wp_enqueue_style('cm-fido-js8-received', CM_FIDO_URL . 'assets/cm-fido-js8-received.css',
            ['cm-fido-js8-leaflet'], (string) filemtime(CM_FIDO_DIR . 'assets/cm-fido-js8-received.css'));
        wp_enqueue_script('cm-fido-js8-received', CM_FIDO_URL . 'assets/cm-fido-js8-received.js',
            ['cm-fido-js8-leaflet'], (string) filemtime(CM_FIDO_DIR . 'assets/cm-fido-js8-received.js'), true);
    }

    private static function remoteSnrLabel(int $snr): string
    {
        /* translators: %s is the signal-to-noise ratio reported by the remote station, in dB. */
        return sprintf(__('Remote SNR: %s dB', 'anything-goes-bbs'), number_format_i18n($snr));
    }

    public static function render(?array $versions = null): void
    {
        $stations = [];
        $activity = [];
        $now = time();
        $hearing = self::hearingReports($now, 'all', true);
        $localCall = strtoupper(CM_FIDO_JS8_Queries::station());
        foreach (self::receivePorts() as $number => $port) {
            $cutoff = self::activityCutoff($port, $now);
            $portActivity = self::readActivity((int) $number);
            foreach ($portActivity as $row) {
                if ($row['time'] >= $cutoff) {
                    $activity[$number . ':' . self::observationKey($row)][] = $row;
                }
            }
            foreach (self::read((int) $number) as $spot) {
                if (!is_array($spot) || !is_int($spot['time'] ?? null) || $spot['time'] < $now - 86400
                    || !is_string($spot['call'] ?? null) || !is_string($spot['grid'] ?? null)) {
                    continue;
                }
                $center = self::center($spot['grid']);
                $call = $spot['call'];
                $key = $number . ':' . self::observationKey($spot);
                if ($center === null || ($stations[$key]['time'] ?? 0) >= $spot['time']) {
                    continue;
                }
                $stations[$key] = $spot + ['center' => $center];
                $stations[$key]['port'] = (int) $number;
            }
            // Activity can identify a station even when no grid has been received.
            // Keep any known same-band position and never infer a location.
            foreach ($portActivity as $row) {
                $call = strtoupper($row['call']);
                if ($row['time'] < max($cutoff, $now - 86400) || $row['time'] > $now + 60
                    || !self::hearingCall($call) || $call === $localCall) {
                    continue;
                }
                $row['call'] = $call;
                $key = $number . ':' . self::observationKey($row);
                if (!empty($stations[$key]['grid']) || ($stations[$key]['time'] ?? 0) >= $row['time']) {
                    continue;
                }
                $stations[$key] = [
                    'call' => $call, 'port' => (int) $number, 'time' => $row['time'],
                    'grid' => '', 'center' => null,
                    'to' => '', 'snr' => null, 'dial' => $row['dial'], 'frequency' => $row['frequency'],
                ];
            }
        }
        $user = get_current_user_id();
        uasort($stations, static fn(array $a, array $b): int => $b['time'] <=> $a['time']);
        if ($versions === null) {
            echo '<main class="cm-fido-packet-home"><div class="cm-fido-packet-content">';
            echo '<p><a class="cm-fido-packet-back" href="' . esc_url(CM_FIDO_BBS_URL::url('packet/')) . '">'
                . esc_html__('Return to Packet Station', 'anything-goes-bbs') . '</a></p>';
            echo '<h1>' . esc_html__('JS8 Received Map', 'anything-goes-bbs') . '</h1>';
            echo '<p><a href="' . esc_url(CM_FIDO_BBS_URL::url('help/js8/')) . '">' . esc_html__('JS8 help', 'anything-goes-bbs') . '</a></p>';
            echo '<p>' . esc_html__('Station cards include heard callsigns without a grid when retained activity is available. Markers require a known grid. Time and band filters apply to local stations and PSK Reporter observations. Distances are approximate great-circle distances between reported Maidenhead grid centers.', 'anything-goes-bbs') . '</p>';
            $notice = $user > 0 ? get_transient('cm_fido_js8_query_notice_' . $user) : false;
            if (is_string($notice)) {
                delete_transient('cm_fido_js8_query_notice_' . $user);
                echo '<p id="js8-notice" role="status">' . esc_html($notice) . '</p>';
            }
        }
        self::renderTransmitStatus($user);
        if ($versions === null) { CM_FIDO_JS8_Web::outbox($user); }
        $operator = CM_FIDO_JS8_Queries::operator($user, 0);
        $station = CM_FIDO_JS8_Queries::station();
        $queryPorts = CM_FIDO_JS8_Web::ports($user);
        $settings = (array) get_option(CM_FIDO_Packet_Mail_Settings::OPTION_NAME, []);
        $locator = strtoupper(trim((string) ($settings['locator'] ?? '')));
        $localGrid = self::center($locator);
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only lookup.
        $routeTarget = isset($_GET['js8_route']) && is_string($_GET['js8_route'])
            ? sanitize_text_field(wp_unslash($_GET['js8_route'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only lookup.
        $routeTarget = strtoupper(substr(trim($routeTarget), 0, 34));
        if ($versions === null) {
            $local = $localGrid;
            if ($local === null && preg_match('/\A([+-]?\d+(?:\.\d+)?)\s*:\s*([+-]?\d+(?:\.\d+)?)\z/D', $locator, $match)) {
                $latitude = (float) $match[1];
                $longitude = (float) $match[2];
                if (abs($latitude) <= 90 && abs($longitude) <= 180) {
                    $local = [$latitude, $longitude];
                }
            }
            echo '<p><label>' . esc_html__('Heard within', 'anything-goes-bbs') . ' <select id="cm-fido-js8-window" data-now="' . esc_attr((string) $now) . '">';
            foreach ([1800 => __('30 minutes', 'anything-goes-bbs'), 3600 => __('1 hour', 'anything-goes-bbs'),
                7200 => __('2 hours', 'anything-goes-bbs'), 21600 => __('6 hours', 'anything-goes-bbs'),
                43200 => __('12 hours', 'anything-goes-bbs'), 86400 => __('24 hours', 'anything-goes-bbs')] as $seconds => $label) {
                echo '<option value="' . esc_attr((string) $seconds) . '"' . ($seconds === 86400 ? ' selected' : '') . '>' . esc_html($label) . '</option>';
            }
            echo '</select></label></p>';
            echo '<fieldset id="cm-fido-js8-band-filter"><legend>' . esc_html__('Show bands', 'anything-goes-bbs') . '</legend>';
            foreach (self::BANDS + ['unknown' => [0, 0, '#777777']] as $band => $definition) {
                $label = $band === 'unknown' ? __('Unknown / other', 'anything-goes-bbs') : $band;
                echo '<label><input type="checkbox" class="cm-fido-js8-band" value="' . esc_attr($band)
                    . '" data-color="' . esc_attr($definition[2]) . '" checked> <span class="cm-fido-js8-band-dot" style="background:'
                    . esc_attr($definition[2]) . '"></span> ' . esc_html($label) . '</label> ';
            }
            echo '<button type="button" id="cm-fido-js8-all-bands">' . esc_html__('Select all', 'anything-goes-bbs')
                . '</button> <button type="button" id="cm-fido-js8-no-bands">' . esc_html__('Clear all', 'anything-goes-bbs')
                . '</button> <label><input type="checkbox" id="cm-fido-js8-current-only"> '
                . esc_html__('Current radio bands only', 'anything-goes-bbs') . '</label></fieldset>';
            echo '<p id="cm-fido-js8-current-label" aria-live="polite"></p>';
            echo '<div id="cm-fido-js8-map" style="height: min(60vh, 32rem); min-height: 18rem" aria-label="'
                . esc_attr__('Map of received JS8 stations', 'anything-goes-bbs') . '" data-view-station="'
                . esc_attr__('View station', 'anything-goes-bbs') . '"';
            if ($local !== null) {
                $call = trim((string) ($settings['nodecall'] ?? ''));
                $label = __('Local station', 'anything-goes-bbs') . ($call !== '' ? ' — ' . $call : '') . ' (' . $locator . ')';
                echo ' data-local-lat="' . esc_attr((string) $local[0]) . '" data-local-lon="'
                    . esc_attr((string) $local[1]) . '" data-local-label="' . esc_attr($label) . '"';
            }
            echo '></div>';
            echo '<p><label><input id="cm-fido-js8-psk-pins" type="checkbox" aria-controls="cm-fido-js8-map"> '
                . esc_html__('Show orange PSK Reporter pins', 'anything-goes-bbs') . '</label> · '
                . esc_html__('Band colors: locally heard RF stations. Purple: local station. Orange: PSK Reporter.', 'anything-goes-bbs') . '</p>';
            echo '<p><label><input id="cm-fido-js8-local-time" type="checkbox"> '
                . esc_html__('Show local times (browser time zone)', 'anything-goes-bbs') . '</label></p>';
            self::renderHeartbeatForm();
            CM_FIDO_JS8_Reachability::renderForm($routeTarget);
        }
        echo '<div id="cm-fido-js8-results">';
        $currentRadios = self::currentRadios();
        $currentBands = array_filter(array_map(static fn(array $radio): string => $radio['band'], $currentRadios), static fn(string $band): bool => $band !== 'unknown');
        echo '<div class="cm-fido-js8-current-data" hidden data-radios="' . esc_attr((string) wp_json_encode((object) $currentRadios)) . '" data-bands="' . esc_attr((string) wp_json_encode((object) $currentBands)) . '" data-unavailable="' . esc_attr__('Current radio band and frequency unavailable', 'anything-goes-bbs') . '"></div>';
        $pskPins = CM_FIDO_JS8_PSK_Reporter::mapMarkers(CM_FIDO_JS8_PSK_Reporter::cache(), $now, $localGrid);
        echo '<div class="cm-fido-js8-psk-data" hidden data-pins="' . esc_attr((string) wp_json_encode($pskPins)) . '"></div>';
        CM_FIDO_JS8_Web::routes($routeTarget, $station, $queryPorts, $currentRadios, $now);
        CM_FIDO_JS8_Reachability::renderReports($routeTarget, $now);
        self::renderGroups($now);
        if ($user > 0 && $queryPorts === []) {
            if ($operator === '') {
                $reason = __('Station queries require a verified account with an approved callsign.', 'anything-goes-bbs');
            } elseif ($operator !== $station) {
                $reason = __('Check your approved callsign and ask the sysop about cross-callsign access or blocks on a connected transmit port.', 'anything-goes-bbs');
            } else {
                $reason = __('Station queries require a connected JS8 port with Listen only turned off.', 'anything-goes-bbs');
            }
            echo '<p>' . esc_html($reason) . '</p>';
        }
        if ($stations === []) {
            echo '<p>' . esc_html__('No JS8 station activity has been received yet.', 'anything-goes-bbs') . '</p></div>' . ($versions === null ? '</div></main>' : '');
            return;
        }
        echo '<section class="cm-fido-js8-stations" aria-label="' . esc_attr__('Received stations', 'anything-goes-bbs') . '">';
        // Scope cached cards to this operator, available controls and nonce lifetime.
        $scope = hash('sha256', serialize([$user, $operator, $station, $localGrid, determine_locale(),
            wp_create_nonce('cm_fido_js8_query'), array_map(static fn(array $card): array =>
                [!empty($card['js8_relay']['via']), !empty($card['js8_relay']['automatic'])], $queryPorts)]));
        foreach ($stations as $key => $spot) {
            $band = self::band($spot['dial'] ?? $spot['frequency'] ?? null);
            $recent = $activity[$key] ?? [];
            if ($band !== 'unknown') {
                foreach ($activity[$spot['port'] . ':' . $spot['call'] . ':unknown'] ?? [] as $legacy) {
                    $legacy['text'] = __('Unknown band:', 'anything-goes-bbs') . ' ' . $legacy['text'];
                    unset($legacy['remote_snr']);
                    $recent[] = $legacy;
                }
            }
            usort($recent, static fn(array $a, array $b): int => $b['time'] <=> $a['time']);
            $report = $hearing[self::observationKey($spot)] ?? null;
            $version = substr(hash('sha256', $scope . serialize([$key, $spot, $recent, $report])), 0, 32);
            if (($versions[$key] ?? null) === $version) {
                echo '<template data-js8-card="' . esc_attr($key) . '"></template>';
                continue;
            }
            $heard = gmdate('Y-m-d H:i:s', $spot['time']);
            $frequency = $spot['frequency'] ?? null;
            $frequencyDisplay = is_int($frequency) && $frequency > 0
                ? number_format_i18n($frequency / 1000000, 6) . ' MHz' : __('Unavailable', 'anything-goes-bbs');
            /* translators: %s is the UTC receive timestamp. */
            $lastHeard = sprintf(__('Last Heard: %s UTC', 'anything-goes-bbs'), $heard);
            /* translators: %s is the received frequency in MHz or an unavailable label. */
            $frequencyLabel = sprintf(__('Frequency: %s', 'anything-goes-bbs'), $frequencyDisplay);
            $distance = self::distanceDisplay($localGrid, $spot['center']);
            $snr = $spot['snr'] ?? null;
            $snrDisplay = is_int($snr) ? number_format_i18n($snr) . ' dB' : __('Unavailable', 'anything-goes-bbs');
            /* translators: %s is the signal-to-noise ratio in dB or an unavailable label. */
            $snrLabel = sprintf(__('Local SNR: %s', 'anything-goes-bbs'), $snrDisplay);
            $remoteLabel = '';
            foreach ($recent as $entry) {
                if (is_int($entry['remote_snr'] ?? null)) {
                    $remoteLabel = self::remoteSnrLabel($entry['remote_snr']) . ' · ' . gmdate('Y-m-d H:i:s', $entry['time']) . ' UTC';
                    break;
                }
            }
            $history = array_map(static fn(array $row): array =>
                [gmdate('Y-m-d H:i:s', $row['time']) . ' UTC', $row['text']
                    . (is_int($row['remote_snr'] ?? null) ? ' · ' . self::remoteSnrLabel($row['remote_snr']) : ''), self::band($row['dial'] ?? $row['frequency'] ?? null), $row['time']],
                array_slice($recent, 0, 100));
            $hearingLabel = $report ? (!empty($report['partial']) ? __('Reported hearing (partial):', 'anything-goes-bbs') : __('Reported hearing:', 'anything-goes-bbs')) . ' ' . implode(', ', $report['heard']) : '';
            /* translators: %s: callsign to which the HEARING report was addressed. */
            $addressedTo = $report ? sprintf(__('Addressed to %s', 'anything-goes-bbs'), $report['to']) : '';
            $hearingTime = $report ? gmdate('Y-m-d H:i:s', $report['time']) . ' UTC'
                . ' · ' . $addressedTo
                . ($report['dial'] === null ? '' : ' · ' . number_format_i18n($report['dial'] / 1000000, 3) . ' MHz') : '';
            echo '<details name="cm-fido-js8-station" class="cm-fido-js8-station" data-version="' . esc_attr($version) . '" data-heard="' . esc_attr((string) $spot['time']) . '" data-call="' . esc_attr($spot['call'])
                . '" data-key="' . esc_attr($key) . '" data-band="' . esc_attr($band) . '" data-grid="' . esc_attr($spot['grid']) . '" data-hearing="' . esc_attr($hearingLabel) . '" data-hearing-time="' . esc_attr($hearingTime)
                . '" data-lat="' . esc_attr((string) ($spot['center'][0] ?? '')) . '" data-lon="' . esc_attr((string) ($spot['center'][1] ?? ''))
                . '" data-last-heard="' . esc_attr($lastHeard) . '" data-frequency="' . esc_attr($frequencyLabel)
                . '" data-distance="' . esc_attr(self::distanceLabel($distance))
                . '" data-snr="' . esc_attr($snrLabel) . '" data-remote-snr="' . esc_attr($remoteLabel)
                . '">';
            echo '<summary class="cm-fido-js8-station-summary' . ($distance !== '' ? ' cm-fido-js8-has-distance' : '') . '"><span class="cm-fido-js8-station-call">'
                . esc_html($spot['call']) . '</span>';
            $facts = [
                __('Band', 'anything-goes-bbs') => $band === 'unknown' ? __('Unknown / other', 'anything-goes-bbs') : $band,
                __('Frequency', 'anything-goes-bbs') => $frequencyDisplay,
                __('Grid', 'anything-goes-bbs') => $spot['grid'] !== '' ? $spot['grid'] : __('Unknown', 'anything-goes-bbs'),
                __('Addressed to', 'anything-goes-bbs') => $spot['to'] ?: '—',
                __('Port', 'anything-goes-bbs') => (string) $spot['port'],
            ];
            if ($distance !== '') {
                $facts[__('Distance', 'anything-goes-bbs')] = $distance;
            }
            $facts += [
                __('Local SNR', 'anything-goes-bbs') => is_int($snr) ? $snrDisplay : '—',
                __('Received', 'anything-goes-bbs') => $heard . ' UTC',
            ];
            foreach ($facts as $label => $value) {
                echo '<span class="cm-fido-js8-station-fact"><span>' . esc_html($label) . '</span>';
                if ($label === __('Received', 'anything-goes-bbs')) {
                    echo '<time class="cm-fido-js8-time" datetime="' . esc_attr(gmdate('c', $spot['time'])) . '">' . esc_html($value) . '</time>';
                } else {
                    echo '<strong>' . esc_html($value) . '</strong>';
                }
                echo '</span>';
            }
            echo '</summary><div class="cm-fido-js8-station-body">';
            if ($queryPorts !== [] && !in_array($spot['call'], [$operator, $station], true)) {
                echo '<p class="cm-fido-js8-band-warning" role="status">' . esc_html__('Check the radio before transmitting: the selected port may be on a different or unknown band. The BBS will not retune it.', 'anything-goes-bbs') . '</p>';
                self::renderQueryForm($spot['call'], $spot['port'], $operator, $queryPorts);
                self::renderQueryForm($spot['call'], $spot['port'], $operator, $queryPorts, true);
                echo '<a href="' . esc_url(add_query_arg('js8_route', $spot['call'], CM_FIDO_BBS_URL::url('packet/js8map/')) . '#js8-routes')
                    . '">' . esc_html__('Show Routes', 'anything-goes-bbs') . '</a>';
            }
            echo '<h2>' . esc_html__('Recent Activity', 'anything-goes-bbs') . '</h2>';
            /* translators: %s is a station callsign. */
            $activityLabel = sprintf(__('Recent activity for %s', 'anything-goes-bbs'), $spot['call']);
            echo '<div class="cm-fido-js8-activity" tabindex="0" role="region" aria-label="' . esc_attr($activityLabel) . '">';
            if ($history === []) {
                echo '<p>' . esc_html__('No recent activity recorded for this station.', 'anything-goes-bbs') . '</p>';
            } else {
                echo '<ul>';
                foreach ($history as [$time, $entry, $activityBand, $timestamp]) {
                    echo '<li data-heard="' . esc_attr((string) $timestamp) . '" data-band="' . esc_attr($activityBand) . '"><time class="cm-fido-js8-time">' . esc_html($time) . '</time><span>' . esc_html($entry) . '</span></li>';
                }
                echo '</ul>';
            }
            echo '</div></div></details>';
        }
        echo '</section></div>' . ($versions === null ? '</div></main>' : '');
    }

    private static function renderGroups(int $now): void
    {
        $rows = CM_FIDO_JS8_Groups::summaries($now);
        echo '<details class="cm-fido-js8-groups" open><summary>' . esc_html__('Heard Groups', 'anything-goes-bbs') . '</summary>';
        echo '<p>' . esc_html__('Passive observations by band and port, even without a grid. Stations listed sent traffic to the group; this does not establish membership. Subscription is local to the receiving port.', 'anything-goes-bbs') . '</p>';
        if (!$rows) {
            echo '<p>' . esc_html__('No groups heard in the retained history.', 'anything-goes-bbs') . '</p></details>';
            return;
        }
        echo '<div class="cm-fido-js8-group-table-scroll" tabindex="0" role="region" aria-label="' . esc_attr__('Heard groups table','anything-goes-bbs') . '"><table class="cm-fido-js8-groups-table"><thead><tr>';
        foreach ([__('Group','anything-goes-bbs'),__('Band / frequency','anything-goes-bbs'),__('Port','anything-goes-bbs'),
            __('Stations heard','anything-goes-bbs'),__('First heard','anything-goes-bbs'),__('Last heard','anything-goes-bbs'),
            __('Subscribed','anything-goes-bbs')] as $heading) {
            echo '<th scope="col">' . esc_html($heading) . '</th>';
        }
        echo '</tr></thead><tbody>';
        foreach ($rows as $row) {
            $hz = $row['dial'] ?? $row['frequency'] ?? null;
            $sub = $row['subscribed'] === null ? __('Unknown','anything-goes-bbs') : ($row['subscribed'] ? __('Yes','anything-goes-bbs') : __('No','anything-goes-bbs'));
            $senders = $row['senders'];
            arsort($senders);
            echo '<tr class="cm-fido-js8-group-row" data-band="' . esc_attr($row['band']) . '"><th scope="row">' . esc_html($row['group'])
                . '</th><td>' . esc_html($row['band'] . ($hz === null ? '' : ' / ' . sprintf('%.6f MHz',$hz/1000000)))
                . '</td><td>' . esc_html((string) $row['port']) . '</td><td><details class="cm-fido-js8-group-senders" data-key="'
                . esc_attr($row['port'] . ':' . $row['group'] . ':' . $row['band']) . '"><summary>' . esc_html((string) count($senders)) . '</summary><ul>';
            foreach ($senders as $call=>$time) {
                echo '<li>' . esc_html($call) . ' <time class="cm-fido-js8-time">' . esc_html(gmdate('Y-m-d H:i:s',$time) . ' UTC') . '</time></li>';
            }
            echo '</ul></details></td><td><time class="cm-fido-js8-time">' . esc_html(gmdate('Y-m-d H:i:s',$row['first']) . ' UTC')
                . '</time></td><td><time class="cm-fido-js8-time">' . esc_html(gmdate('Y-m-d H:i:s',$row['time']) . ' UTC')
                . '</time></td><td>' . esc_html($sub) . '</td></tr>';
        }
        echo '</tbody></table></div><p class="cm-fido-js8-groups-filter-empty" hidden>' . esc_html__('No heard groups match the selected bands.', 'anything-goes-bbs') . '</p></details>';
    }

    private static function renderHeartbeatForm(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }
        $ports = CM_FIDO_JS8_Queries::ports();
        if ($ports === []) {
            return;
        }
        echo '<form class="cm-fido-js8-heartbeat" method="post" action="' . esc_url(admin_url('admin-post.php')) . '">'
            . '<input type="hidden" name="action" value="cm_fido_rf_beacon">'
            . '<input type="hidden" name="beacon_type" value="heartbeat">'
            . '<input type="hidden" name="return_to_js8_map" value="1">';
        wp_nonce_field('cm_fido_rf_beacon', '_wpnonce', false);
        if (count($ports) === 1) {
            echo '<input type="hidden" name="beacon_port" value="' . esc_attr((string) array_key_first($ports)) . '">';
        } else {
            echo '<label>' . esc_html__('Heartbeat port', 'anything-goes-bbs') . ' <select name="beacon_port">';
            foreach (array_keys($ports) as $port) {
                echo '<option value="' . esc_attr((string) $port) . '">' . esc_html((string) $port) . '</option>';
            }
            echo '</select></label> ';
        }
        echo '<button type="submit">' . esc_html__('Send Heartbeat', 'anything-goes-bbs') . '</button></form>';
    }

    private static function renderTransmitStatus(int $user): void
    {
        echo '<div id="cm-fido-js8-tx-status" aria-live="polite">';
        $latest = CM_FIDO_JS8_Queries::latest($user);
        if ($latest !== []) {
            $labels = [
                'queued' => __('Queued by the BBS', 'anything-goes-bbs'),
                'deferred' => __('Deferred by directed receive protection', 'anything-goes-bbs'),
                'submitted' => __('Submitted to modem', 'anything-goes-bbs'),
                'started' => __('TX start observed', 'anything-goes-bbs'),
                'ended' => __('TX end observed', 'anything-goes-bbs'),
                'ack' => __('Directed ACK observed from destination', 'anything-goes-bbs'),
                'skipped' => __('Skipped by the JS8 worker', 'anything-goes-bbs'),
                'interrupted' => __('Connection interrupted', 'anything-goes-bbs'),
                'expired' => __('Queue window ended without a recorded submission', 'anything-goes-bbs'),
            ];
            /* translators: 1: destination callsign, 2: radio port. */
            $heading = sprintf(__('Latest Transmission to %1$s · Port %2$d', 'anything-goes-bbs'), $latest['destination'], $latest['port']);
            echo '<h2>' . esc_html($heading) . '</h2><ul>';
            foreach ($latest['events'] as $stage => $time) {
                if (isset($labels[$stage]) && is_int($time)) {
                    echo '<li>' . esc_html($labels[$stage]) . ' · <time class="cm-fido-js8-time">'
                        . esc_html(gmdate('Y-m-d H:i:s', $time) . ' UTC') . '</time></li>';
                }
            }
            echo '</ul><p>' . esc_html__('JS8Modem TX events use correlated request IDs. JS8Call TX events and RF ACKs do not provide message IDs; observations are correlated by port, time, and callsign where available.', 'anything-goes-bbs') . '</p>';
        }
        echo '</div>';
    }

    private static function renderQueryForm(string $call, int $heardPort, string $operator, array $ports, bool $message = false): void
    {
        if (!$ports) {
            return;
        }
        $preferredPort = isset($ports[$heardPort]) ? $heardPort : (int) array_key_first($ports);
        echo '<details class="cm-fido-js8-query"><summary>' . esc_html($message
            ? __('Send Message', 'anything-goes-bbs') : __('Send Query', 'anything-goes-bbs')) . '</summary>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">'
            . '<input type="hidden" name="action" value="cm_fido_js8_query">'
            . '<input type="hidden" name="destination" value="' . esc_attr($call) . '">';
        wp_nonce_field('cm_fido_js8_query', '_wpnonce', false);
        /* translators: %s is the verified account callsign. */
        echo '<p>' . esc_html(sprintf(__('Verified operator: %s', 'anything-goes-bbs'), $operator)) . '</p>';
        echo '<p><label>' . esc_html__('Port', 'anything-goes-bbs') . ' <select name="port">';
        foreach (array_keys($ports) as $port) {
            echo '<option value="' . esc_attr((string) $port) . '"' . selected($port, $preferredPort, false) . '>'
                . esc_html((string) $port) . '</option>';
        }
        echo '</select></label></p>';
        CM_FIDO_JS8_Web::methods($ports);
        echo '<p>' . esc_html__('Public RF station', 'anything-goes-bbs') . ' ' . esc_html(CM_FIDO_JS8_Queries::station()) . '</p>';
        if ($message) {
            echo '<p><label>' . esc_html__('Message type', 'anything-goes-bbs') . ' <select name="message_mode">'
                . '<option value="directed">' . esc_html__('Directed text', 'anything-goes-bbs') . '</option>'
                . '<option value="msg">MSG</option><option value="msg_to">MSG TO:</option>'
                . '</select></label></p>'
                . '<p><label>' . esc_html__('Recipient for MSG TO:', 'anything-goes-bbs') . ' <input name="recipient" maxlength="26" autocomplete="off"></label></p>'
                . '<p><label>' . esc_html__('Message', 'anything-goes-bbs') . ' <input name="message_body" maxlength="512" required></label></p>'
                . '<button type="submit">' . esc_html__('Transmit Message', 'anything-goes-bbs') . '</button></form></details>';
            return;
        }
        echo '<p><label>' . esc_html__('Query', 'anything-goes-bbs') . ' <select name="command">';
        foreach (CM_FIDO_JS8_Queries::COMMANDS as $command) {
            echo '<option>' . esc_html($command) . '</option>';
        }
        echo '</select></label></p><p class="cm-fido-js8-heard-call"><label>' . esc_html__('Callsign to look up', 'anything-goes-bbs')
            . ' <input name="heard_call" type="text" maxlength="26" autocomplete="off"></label></p>';
        echo '<button type="submit">' . esc_html__('Transmit Query', 'anything-goes-bbs') . '</button></form></details>';
    }
}
